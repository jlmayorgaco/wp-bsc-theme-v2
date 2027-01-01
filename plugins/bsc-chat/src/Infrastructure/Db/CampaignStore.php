<?php
/**
 * Campañas y audiencia en las tablas `campaigns` y `campaign_members`.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\CampaignBacklog;
use BSC\Chat\Ports\CampaignEditor;
use BSC\Chat\Ports\CampaignStore as Store;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Cada consulta lleva cuenta, equipo y canal: una campaña de otro ámbito no existe. Las escrituras exigen la transacción de la
 * unidad de trabajo y comprueban que la conexión sigue siendo la misma, igual que {@see FollowupStore}. «Quién puede recibir»
 * se decide en SQL con la última decisión de `marketing` de cada identidad (concedida y con evidencia): una baja, que añade
 * una decisión posterior, la excluye en la lectura siguiente.
 */
final class CampaignStore implements Store, CampaignEditor, CampaignBacklog {
	/** Filas por sentencia al guardar la audiencia. */
	private const CHUNK = 200;

	/**
	 * Prefijo de las tablas del módulo.
	 *
	 * @var string
	 */
	private readonly string $prefix;

	/**
	 * Recibe la conexión y la unidad de trabajo que la posee.
	 *
	 * @param wpdb       $db Conexión del sitio.
	 * @param UnitOfWork $work Unidad de trabajo.
	 * @param Encryption $crypto Claves del servidor (huella de la cuenta).
	 * @param Closure    $account Mapa de cuenta interna y canal a identificador del proveedor: `fn( int, string ): string`.
	 * @throws InvalidArgumentException Si la conexión o el prefijo no son válidos.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, private readonly Encryption $crypto, private readonly Closure $account ) {
		if ( ! $work->uses_connection( $db ) || 1 !== preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_campaign_connection' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Serializa los cambios de campañas entre procesos.
	 *
	 * @param callable $run Operación local breve.
	 */
	public function transaction( callable $run ): mixed {
		return $this->work->run_or_join(
			function () use ( $run ): mixed {
				$this->work->lock( 'campaigns' );
				return $run();
			}
		);
	}

	/**
	 * Inserta una campaña nueva.
	 *
	 * @param Campaign $campaign Campaña en borrador.
	 * @throws RuntimeException Si no se pudo escribir (incluye un identificador repetido).
	 */
	public function insert( Campaign $campaign ): void {
		// El nombre y el texto viajan en hexadecimal: la tabla mezcla columnas ASCII y utf8mb4 y wpdb rechazaría cualquier tilde en la consulta.
		$conn = $this->work->connection_id();
		$data = $campaign->to_array();
		$this->write(
			$this->db->prepare(
				"INSERT INTO {$this->prefix}campaigns (id,team_id,account_id,channel,name,state,version,segment_json,body,send_at,built_at,audience_size,created_by,created_at,updated_at)
				SELECT %s,%d,%d,%s,CONVERT(UNHEX(%s) USING utf8mb4),%s,%d,%s,CONVERT(UNHEX(%s) USING utf8mb4),%d," . $this->nullable( $data['built_at'] ) . ",%d,%d,%d,%d WHERE CONNECTION_ID()={$conn}",
				$data['id'],
				$data['team'],
				$data['account'],
				$data['channel'],
				bin2hex( $data['name'] ),
				$data['state'],
				$data['version'],
				wp_json_encode( $data['segment'], JSON_THROW_ON_ERROR ),
				bin2hex( $data['body'] ),
				$data['send_at'],
				$data['audience_size'],
				$data['created_by'],
				$data['created_at'],
				$data['updated_at']
			)
		);
	}

	/**
	 * Guarda el estado nuevo si la versión guardada es la esperada.
	 *
	 * @param Campaign $next Estado nuevo.
	 * @param int      $expected_version Versión leída.
	 * @throws OperationRejected `not_found` o `conflict`.
	 * @throws RuntimeException Si no se pudo escribir.
	 */
	public function update( Campaign $next, int $expected_version ): void {
		$conn  = $this->work->connection_id();
		$data  = $next->to_array();
		$count = $this->db->query(
			$this->db->prepare(
				"UPDATE {$this->prefix}campaigns SET state=%s,version=%d,built_at=" . $this->nullable( $data['built_at'] ) . ",audience_size=%d,updated_at=%d
				WHERE id=%s AND team_id=%d AND account_id=%d AND channel=%s AND version=%d AND CONNECTION_ID()={$conn}",
				$data['state'],
				$data['version'],
				$data['audience_size'],
				$data['updated_at'],
				$data['id'],
				$data['team'],
				$data['account'],
				$data['channel'],
				$expected_version
			)
		);
		if ( 1 === $count ) {
			return;
		}
		if ( false === $count || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'campaign_write_failed' );
		}
		$exists = $this->rows( $this->db->prepare( "SELECT id FROM {$this->prefix}campaigns WHERE id=%s AND team_id=%d AND account_id=%d AND channel=%s", $data['id'], $data['team'], $data['account'], $data['channel'] ) );
		throw new OperationRejected( array() === $exists ? 'not_found' : 'conflict' );
	}

	/**
	 * Guarda contenido, salida y estado si la versión guardada es la esperada.
	 *
	 * @param Campaign $next Campaña nueva.
	 * @param int      $expected_version Versión leída.
	 * @throws OperationRejected `not_found` o `conflict`.
	 * @throws RuntimeException Si no se pudo escribir.
	 */
	public function revise( Campaign $next, int $expected_version ): void {
		$conn  = $this->work->connection_id();
		$data  = $next->to_array();
		$count = $this->db->query(
			$this->db->prepare(
				"UPDATE {$this->prefix}campaigns SET name=CONVERT(UNHEX(%s) USING utf8mb4),segment_json=%s,body=CONVERT(UNHEX(%s) USING utf8mb4),send_at=%d,state=%s,version=%d,built_at=" . $this->nullable( $data['built_at'] ) . ",audience_size=%d,updated_at=%d
				WHERE id=%s AND team_id=%d AND account_id=%d AND channel=%s AND version=%d AND CONNECTION_ID()={$conn}",
				bin2hex( $data['name'] ),
				wp_json_encode( $data['segment'], JSON_THROW_ON_ERROR ),
				bin2hex( $data['body'] ),
				$data['send_at'],
				$data['state'],
				$data['version'],
				$data['audience_size'],
				$data['updated_at'],
				$data['id'],
				$data['team'],
				$data['account'],
				$data['channel'],
				$expected_version
			)
		);
		if ( 1 === $count ) {
			return;
		}
		if ( false === $count || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'campaign_write_failed' );
		}
		$exists = $this->rows( $this->db->prepare( "SELECT id FROM {$this->prefix}campaigns WHERE id=%s AND team_id=%d AND account_id=%d AND channel=%s", $data['id'], $data['team'], $data['account'], $data['channel'] ) );
		throw new OperationRejected( array() === $exists ? 'not_found' : 'conflict' );
	}

	/**
	 * Busca una campaña del ámbito.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Campaña.
	 * @param bool                                       $lock Bloquea la fila.
	 */
	public function find( array $scope, string $id, bool $lock = false ): ?Campaign {
		if ( 1 !== preg_match( '/^[0-9a-f-]{36}$/D', $id ) ) {
			return null;
		}
		$rows = $this->rows(
			$this->db->prepare(
				"SELECT * FROM {$this->prefix}campaigns WHERE id=%s AND team_id=%d AND account_id=%d AND channel=%s" . ( $lock ? ' FOR UPDATE' : '' ),
				$id,
				$scope['team'],
				$scope['account'],
				$scope['channel']
			)
		);
		return array() === $rows ? null : $this->campaign( $rows[0] );
	}

	/**
	 * Lista las campañas del ámbito.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string|null                                $state Filtro por estado.
	 * @param int                                        $limit Máximo.
	 * @return list<Campaign>
	 */
	public function list( array $scope, ?string $state, int $limit ): array {
		$where = null === $state ? '' : $this->db->prepare( ' AND state=%s', $state );
		$rows  = $this->rows(
			$this->db->prepare(
				"SELECT * FROM {$this->prefix}campaigns WHERE team_id=%d AND account_id=%d AND channel=%s{$where} ORDER BY created_at DESC,id LIMIT %d",
				$scope['team'],
				$scope['account'],
				$scope['channel'],
				max( 1, min( 100, $limit ) )
			)
		);
		return array_map( $this->campaign( ... ), $rows );
	}

	/**
	 * Campañas en pausa o canceladas que aún tienen personas por conciliar.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @return list<string>
	 */
	public function unsettled( array $scope ): array {
		$rows = $this->rows(
			$this->db->prepare(
				"SELECT c.id FROM {$this->prefix}campaigns c WHERE c.team_id=%d AND c.account_id=%d AND c.channel=%s AND c.state IN ('paused','cancelled')
				AND EXISTS (SELECT 1 FROM {$this->prefix}campaign_members m WHERE m.campaign_id=c.id AND m.state='scheduled') ORDER BY c.updated_at,c.id",
				$scope['team'],
				$scope['account'],
				$scope['channel']
			)
		);
		return array_map( static fn( array $row ): string => (string) $row['id'], $rows );
	}

	/**
	 * Personas con autorización de marketing vigente por el canal.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $limit Máximo.
	 * @param int|null                                   $asked_since Solo quien escribió desde ese instante UTC.
	 * @param list<string>|null                          $only Solo estas identidades (una lista vacía no devuelve a nadie).
	 * @return list<array{identity_id:string,thread_id:string,customer_id:int}>
	 * @throws InvalidArgumentException Si una identidad no tiene forma de UUID.
	 */
	public function people( array $scope, int $limit, ?int $asked_since = null, ?array $only = null ): array {
		$p      = $this->prefix;
		$filter = '';
		if ( null !== $only ) {
			if ( array() === $only ) {
				return array();
			}
			foreach ( $only as $id ) {
				if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f-]{36}$/D', $id ) ) {
					throw new InvalidArgumentException( 'invalid_identity' );
				}
			}
			$filter = ' AND i.id IN (' . implode( ',', array_fill( 0, count( $only ), '%s' ) ) . ')';
		}
		$asked = null === $asked_since ? '' : $this->db->prepare( ' AND t.last_inbound_at>=%s', gmdate( 'Y-m-d H:i:s', $asked_since ) );
		$sql   = "SELECT i.id AS identity_id,t.id AS thread_id,i.customer_id
			FROM {$p}identities i
			JOIN {$p}threads t ON t.identity_id=i.id
			JOIN {$p}consents c ON c.identity_id=i.id AND c.purpose='marketing' AND c.decision='granted' AND c.evidence_cipher IS NOT NULL
				AND c.version=(SELECT MAX(c2.version) FROM {$p}consents c2 WHERE c2.identity_id=i.id AND c2.purpose='marketing')
			WHERE t.team_id=%d AND i.channel=%s AND i.account_key=UNHEX(%s) AND i.verified_at IS NOT NULL AND i.customer_id>0{$asked}{$filter}
			ORDER BY i.customer_id,i.id LIMIT %d";
		$args  = array_merge( array( $scope['team'], $scope['channel'], $this->account_hash( $scope ) ), $only ?? array(), array( max( 1, $limit ) ) );
		$out   = array();
		foreach ( $this->rows( $this->db->prepare( $sql, ...$args ) ) as $row ) {
			$out[] = array(
				'identity_id' => (string) $row['identity_id'],
				'thread_id'   => (string) $row['thread_id'],
				'customer_id' => (int) $row['customer_id'],
			);
		}
		return $out;
	}

	/**
	 * Sustituye la audiencia guardada.
	 *
	 * @param array{account:int,team:int,channel:string}                       $scope Ámbito.
	 * @param string                                                           $campaign_id Campaña.
	 * @param list<array{identity_id:string,thread_id:string,customer_id:int}> $people Audiencia.
	 * @param int                                                              $now Instante UTC.
	 * @return int Personas guardadas.
	 * @throws OperationRejected `not_found`, o `conflict` si la campaña ya no admite audiencia.
	 * @throws RuntimeException Si no se pudo escribir.
	 */
	public function replace_members( array $scope, string $campaign_id, array $people, int $now ): int {
		$campaign = $this->find( $scope, $campaign_id, true );
		if ( null === $campaign ) {
			throw new OperationRejected( 'not_found' );
		}
		if ( ! in_array( $campaign->state, array( Campaign::DRAFT, Campaign::READY ), true ) ) {
			throw new OperationRejected( 'conflict' );
		}
		$conn = $this->work->connection_id();
		$t    = $this->prefix . 'campaign_members';
		$this->db->query( $this->db->prepare( "DELETE FROM {$t} WHERE campaign_id=%s AND CONNECTION_ID()={$conn}", $campaign_id ) );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'campaign_write_failed' );
		}
		foreach ( array_chunk( $people, self::CHUNK ) as $chunk ) {
			$selects = array();
			foreach ( $chunk as $i => $person ) {
				$alias     = 0 === $i ? array( ' AS id', ' AS campaign_id', ' AS identity_id', ' AS thread_id', ' AS customer_id', ' AS state', ' AS reason', ' AS job_id', ' AS updated_at' ) : array_fill( 0, 9, '' );
				$selects[] = $this->db->prepare(
					'SELECT %s' . $alias[0] . ',%s' . $alias[1] . ',%s' . $alias[2] . ',%s' . $alias[3] . ',%d' . $alias[4] . ",'pending'" . $alias[5] . ',NULL' . $alias[6] . ',NULL' . $alias[7] . ',%d' . $alias[8],
					self::uuid(),
					$campaign_id,
					$person['identity_id'],
					$person['thread_id'],
					$person['customer_id'],
					$now
				);
			}
			$this->write(
				"INSERT INTO {$t} (id,campaign_id,identity_id,thread_id,customer_id,state,reason,job_id,updated_at) SELECT * FROM (" . implode( ' UNION ALL ', $selects ) . ") m WHERE CONNECTION_ID()={$conn}",
				count( $chunk )
			);
		}
		return count( $people );
	}

	/**
	 * Personas de la audiencia.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $campaign_id Campaña.
	 * @param string|null                                $state Filtro por estado.
	 * @return list<array<string,mixed>>
	 */
	public function members( array $scope, string $campaign_id, ?string $state = null ): array {
		$where = null === $state ? '' : $this->db->prepare( ' AND m.state=%s', $state );
		$rows  = $this->rows(
			$this->db->prepare(
				"SELECT m.id,m.campaign_id,m.identity_id,m.thread_id,m.customer_id,m.state,m.reason,m.job_id
				FROM {$this->prefix}campaign_members m JOIN {$this->prefix}campaigns c ON c.id=m.campaign_id
				WHERE m.campaign_id=%s AND c.team_id=%d AND c.account_id=%d AND c.channel=%s{$where} ORDER BY m.customer_id,m.identity_id",
				$campaign_id,
				$scope['team'],
				$scope['account'],
				$scope['channel']
			)
		);
		foreach ( $rows as &$row ) {
			$row['customer_id'] = (int) $row['customer_id'];
		}
		return $rows;
	}

	/**
	 * Cambia el estado de una persona.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $campaign_id Campaña.
	 * @param string                                     $identity_id Identidad.
	 * @param string                                     $state Estado nuevo.
	 * @param string|null                                $reason Motivo.
	 * @param string|null                                $job_id Trabajo de la agenda.
	 * @param int                                        $now Instante UTC.
	 * @throws OperationRejected `not_found` si la persona no es de esa campaña.
	 * @throws RuntimeException Si no se pudo escribir.
	 */
	public function mark_member( array $scope, string $campaign_id, string $identity_id, string $state, ?string $reason, ?string $job_id, int $now ): void {
		$conn  = $this->work->connection_id();
		$count = $this->db->query(
			$this->db->prepare(
				"UPDATE {$this->prefix}campaign_members m JOIN {$this->prefix}campaigns c ON c.id=m.campaign_id
				SET m.state=%s,m.reason=" . $this->text( $reason ) . ',m.job_id=' . $this->text( $job_id ) . ",m.updated_at=%d
				WHERE m.campaign_id=%s AND m.identity_id=%s AND c.team_id=%d AND c.account_id=%d AND c.channel=%s AND CONNECTION_ID()={$conn}",
				$state,
				$now,
				$campaign_id,
				$identity_id,
				$scope['team'],
				$scope['account'],
				$scope['channel']
			)
		);
		if ( false === $count || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'campaign_write_failed' );
		}
		// MySQL cuenta solo las filas que cambian: si nada cambió, la persona debe existir.
		if ( 0 === $count && array() === $this->rows( $this->db->prepare( "SELECT id FROM {$this->prefix}campaign_members WHERE campaign_id=%s AND identity_id=%s", $campaign_id, $identity_id ) ) ) {
			throw new OperationRejected( 'not_found' );
		}
	}

	/**
	 * Retira el vínculo de una identidad con sus campañas (privacidad, OPS05).
	 *
	 * La persona sigue contada en la campaña (por su identidad seudónima) pero pierde la cuenta de la tienda y el hilo; si aún no
	 * se contactó, queda cancelada con el motivo `erased`. Repetirlo no cambia nada.
	 *
	 * @param string $identity_id Identidad.
	 * @param int    $now Instante UTC.
	 * @return int Filas cambiadas.
	 * @throws RuntimeException Si no se pudo escribir.
	 */
	public function release_identity( string $identity_id, int $now ): int {
		$conn  = $this->work->connection_id();
		$count = $this->db->query(
			$this->db->prepare(
				"UPDATE {$this->prefix}campaign_members SET customer_id=0,thread_id='00000000-0000-0000-0000-000000000000',
				reason=IF(state IN ('pending','scheduled'),'erased',reason),job_id=IF(state IN ('pending','scheduled'),NULL,job_id),state=IF(state IN ('pending','scheduled'),'cancelled',state),updated_at=%d
				WHERE identity_id=%s AND (customer_id<>0 OR thread_id<>'00000000-0000-0000-0000-000000000000') AND CONNECTION_ID()={$conn}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tabla propia con prefijo validado.
				$now,
				$identity_id
			)
		);
		if ( false === $count || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'campaign_write_failed' );
		}
		return (int) $count;
	}
	/**
	 * Convierte una fila en campaña.
	 *
	 * @param array<string,mixed> $row Fila.
	 * @throws RuntimeException Si el registro está dañado.
	 */
	private function campaign( array $row ): Campaign {
		try {
			return Campaign::from_array(
				array(
					'id'            => (string) $row['id'],
					'team'          => (int) $row['team_id'],
					'account'       => (int) $row['account_id'],
					'channel'       => (string) $row['channel'],
					'name'          => (string) $row['name'],
					'segment'       => json_decode( (string) $row['segment_json'], true, 4, JSON_THROW_ON_ERROR ),
					'body'          => (string) $row['body'],
					'send_at'       => (int) $row['send_at'],
					'state'         => (string) $row['state'],
					'version'       => (int) $row['version'],
					'built_at'      => null === $row['built_at'] ? null : (int) $row['built_at'],
					'audience_size' => (int) $row['audience_size'],
					'created_by'    => (int) $row['created_by'],
					'created_at'    => (int) $row['created_at'],
					'updated_at'    => (int) $row['updated_at'],
				)
			);
		} catch ( \Throwable ) {
			throw new RuntimeException( 'invalid_campaign_row' );
		}
	}

	/**
	 * Huella de la cuenta del canal, igual que la de la agenda.
	 *
	 * @param array<string,mixed> $scope Ámbito.
	 */
	private function account_hash( array $scope ): string {
		$provider = ( $this->account )( $scope['account'], $scope['channel'] );
		return bin2hex( $this->crypto->fingerprint( $provider, 'account:' . $scope['channel'] ) );
	}

	/**
	 * Entero o NULL como literal SQL seguro.
	 *
	 * @param int|null $value Valor.
	 */
	private function nullable( ?int $value ): string {
		return null === $value ? 'NULL' : (string) $value;
	}

	/**
	 * Texto o NULL como literal SQL preparado.
	 *
	 * @param string|null $value Valor.
	 */
	private function text( ?string $value ): string {
		return null === $value ? 'NULL' : $this->db->prepare( '%s', $value );
	}

	/**
	 * UUID v4.
	 */
	private static function uuid(): string {
		$hex = bin2hex( random_bytes( 16 ) );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
	}

	/**
	 * Distingue una consulta vacía de una fuente no disponible.
	 *
	 * @param string $sql Consulta preparada.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Si falló la lectura.
	 */
	private function rows( string $sql ): array {
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'campaign_read_failed' );
		}
		return array_values( $rows );
	}

	/**
	 * Propaga los errores para revertir toda la operación.
	 *
	 * @param string $sql Escritura preparada.
	 * @param int    $expected Filas que debe afectar.
	 * @throws RuntimeException Si se perdió la escritura.
	 */
	private function write( string $sql, int $expected = 1 ): void {
		$count = $this->db->query( $sql );
		if ( $expected !== $count ) {
			throw new RuntimeException( 'campaign_write_failed' );
		}
	}
}
