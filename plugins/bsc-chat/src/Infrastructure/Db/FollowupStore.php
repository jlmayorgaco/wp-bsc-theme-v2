<?php
/**
 * Agenda cifrada de seguimientos en las tablas de eventos y trabajos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\FollowupRecipient;
use BSC\Chat\Ports\FollowupStore as Store;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Conserva la intención cifrada y consulta el estado vigente de la cola. */
final readonly class FollowupStore implements Store {
	/**
	 * Prefijo de las tablas del sitio.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Los hechos comerciales adicionales se resuelven localmente, sin transporte.
	 *
	 * @param wpdb        $db Conexión del sitio.
	 * @param UnitOfWork  $work Unidad de trabajo de la cola.
	 * @param Encryption  $crypto Claves del servidor.
	 * @param Closure     $account Mapa interno de cuenta a identificador del proveedor.
	 * @param Closure     $facts Exclusiones, plantilla, horario y situación de compra actuales.
	 * @param int|Closure $actor Responsable de los cambios de reglas, o una función sin argumentos que lo resuelve al guardar (OPS04: la persona se conoce al atender la petición, no al registrar la ruta).
	 * @phpstan-param Closure(int,string):string $account
	 * @phpstan-param Closure(array<string,mixed>,array<string,mixed>):array<string,mixed> $facts
	 * @throws InvalidArgumentException Si el sitio o la conexión no son válidos.
	 */
	public function __construct( private wpdb $db, private UnitOfWork $work, private Encryption $crypto, private Closure $account, private Closure $facts, private int|Closure $actor, private ?FollowupRecipient $recipient = null ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) || ( is_int( $actor ) && $actor < 0 ) ) {
			throw new InvalidArgumentException( 'invalid_followup_connection' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Serializa cambios de reglas y reservas de una persona en distintos canales.
	 *
	 * @param callable $run Operación local breve.
	 */
	public function transaction( callable $run ): mixed {
		return $this->work->run_or_join(
			function () use ( $run ): mixed {
				$this->work->lock( 'followups' );
				return $run();
			}
		);
	}

	/**
	 * Clave administrativa de la cuenta.
	 *
	 * @param array<string,mixed> $scope Ámbito autorizado.
	 */
	private function scope_key( array $scope ): string {
		return 'outreach:' . $scope['account'] . ':' . $scope['team'] . ':' . $scope['channel'];
	}

	/**
	 * Huella de cuenta idéntica a la de ChatStore.
	 *
	 * @param array<string,mixed> $scope Ámbito autorizado.
	 */
	private function account_hash( array $scope ): string {
		$provider = ( $this->account )( $scope['account'], $scope['channel'] );
		return bin2hex( $this->crypto->fingerprint( $provider, 'account:' . $scope['channel'] ) );
	}

	/**
	 * Devuelve la versión activa o la configuración inicial sin promociones.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @return array<string,mixed>
	 * @throws RuntimeException Si los datos son inválidos.
	 */
	public function rules( array $scope ): array {
		$table = $this->prefix . 'configs';
		$row   = $this->rows( $this->db->prepare( "SELECT config_json FROM `{$table}` WHERE active_scope=%s FOR UPDATE", $this->scope_key( $scope ) ) );
		if ( ! $row ) {
			return array(
				'version'       => 1,
				'cart_enabled'  => false,
				'delay_minutes' => 60,
				'max_per_cart'  => 1,
			);
		}
		$data = json_decode( $row[0]['config_json'], true, 8, JSON_THROW_ON_ERROR );
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( 'invalid_rules' );
		}
		return $data;
	}

	/**
	 * Publica reglas dentro de la transacción de UpdateRules.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $rules Reglas validadas.
	 * @throws OperationRejected Si se perdió la revisión o falta el autor.
	 */
	public function save_rules( array $scope, array $rules ): void {
		$table = $this->prefix . 'configs';
		$key   = $this->scope_key( $scope );
		$conn  = $this->work->connection_id();
		$actor = $this->actor instanceof Closure ? (int) ( $this->actor )() : $this->actor;
		if ( $actor < 1 || $rules['version'] !== $this->rules( $scope )['version'] + 1 ) {
			throw new OperationRejected( 'conflict' );
		}
		$this->write( $this->db->prepare( "UPDATE `{$table}` SET active_scope=NULL,state='archived' WHERE active_scope=%s AND CONNECTION_ID()={$conn}", $key ), false );
		$this->write( $this->db->prepare( "INSERT INTO `{$table}` (scope_key,version,state,active_scope,config_json,actor_id,created_at) SELECT %s,%d,'active',%s,%s,%d,UTC_TIMESTAMP(6) WHERE CONNECTION_ID()={$conn}", $key, $rules['version'], $key, wp_json_encode( $rules, JSON_THROW_ON_ERROR ), $actor ) );
	}

	/**
	 * Busca un trabajo autorizado, incluso si una baja lo canceló fuera de la agenda.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Trabajo.
	 * @return array<string,mixed>|null
	 */
	public function find( array $scope, string $id ): ?array {
		return $this->select( $scope, $this->db->prepare( 'j.id=%s', $id ), 1, true )[0] ?? null;
	}

	/**
	 * Busca por la clave original del comando sin conservarla en texto plano.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $key Clave estable.
	 * @return array<string,mixed>|null
	 */
	public function by_key( array $scope, string $key ): ?array {
		$hash = bin2hex( $this->crypto->fingerprint( $key, $this->scope_key( $scope ) ) );
		return $this->select( $scope, $this->db->prepare( 'j.dedupe_key=UNHEX(%s)', $hash ), 1, true )[0] ?? null;
	}

	/**
	 * Lista por fecha e ID con cursor autenticado para el ámbito y los filtros.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $query Filtros validados.
	 * @return array{items:list<array<string,mixed>>,next_cursor?:string}
	 * @throws OperationRejected Si el cursor o el tamaño de página son inválidos.
	 */
	public function jobs( array $scope, array $query ): array {
		if ( ( $query['channel'] ?? $scope['channel'] ) !== $scope['channel'] ) {
			return array( 'items' => array() );
		}
		$limit   = (int) ( $query['limit'] ?? 25 );
		$status  = $query['status'] ?? '';
		$context = $this->scope_key( $scope ) . ':cursor:' . $status;
		$where   = '' === $status ? '1=1' : $this->db->prepare( 'j.state=%s', self::job_state( $status ) );
		if ( $limit < 1 || $limit > 50 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( isset( $query['cursor'] ) ) {
			$parts = explode( '.', $query['cursor'] );
			if ( 3 !== count( $parts ) || ! ctype_digit( $parts[0] ) || ! preg_match( '/^[a-f0-9-]{36}$/D', $parts[1] )
				|| ! hash_equals( bin2hex( $this->crypto->fingerprint( $parts[0] . '.' . $parts[1], $context ) ), $parts[2] ) ) {
				throw new OperationRejected( 'invalid_request' );
			}
			$where .= $this->db->prepare( ' AND (j.due_at,j.id)>(%s,%s)', gmdate( 'Y-m-d H:i:s', (int) $parts[0] ), $parts[1] );
		}
		$items = $this->select( $scope, $where, $limit + 1, false );
		$page  = array( 'items' => array_slice( $items, 0, $limit ) );
		if ( count( $items ) > $limit ) {
			$last                = $items[ $limit - 1 ];
			$key                 = strtotime( $last['due_at'] ) . '.' . $last['id'];
			$page['next_cursor'] = $key . '.' . bin2hex( $this->crypto->fingerprint( $key, $context ) );
		}
		return $page;
	}

	/**
	 * Traduce los nombres públicos al estado de la cola.
	 *
	 * @param string $status Estado público.
	 * @throws OperationRejected Si se desconoce el estado.
	 */
	private static function job_state( string $status ): string {
		return match ( $status ) {
			'scheduled' => 'pending',
			'sent' => 'done',
			'blocked', 'held', 'cancelled', 'failed', 'uncertain' => $status,
			default => throw new OperationRejected( 'invalid_request' ),
		};
	}

	/**
	 * Exige equipo, canal, cuenta y ámbito antes de descifrar el contenido.
	 *
	 * @param array<string,mixed> $scope Ámbito autorizado.
	 * @param string              $where Predicado preparado internamente.
	 * @param int                 $limit Tamaño.
	 * @param bool                $lock Reserva para edición.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Si el registro está dañado.
	 */
	private function select( array $scope, string $where, int $limit, bool $lock ): array {
		$p      = $this->prefix;
		$tail   = $lock ? ' FOR UPDATE' : '';
		$tag    = hash( 'sha256', $this->scope_key( $scope ) );
		$sql    = $this->db->prepare(
			"SELECT j.id,j.thread_id,j.state,j.version,j.last_reason,e.payload_cipher,e.result_ref
			FROM {$p}jobs j JOIN {$p}events e ON e.id=j.ref_id AND e.thread_id=j.thread_id AND e.kind='outreach.plan' AND e.payload_cipher IS NOT NULL
			JOIN {$p}threads t ON t.id=j.thread_id JOIN {$p}identities i ON i.id=t.identity_id
			WHERE j.kind='followup' AND t.team_id=%d AND i.channel=%s AND i.account_key=UNHEX(%s) AND e.body_digest=UNHEX(%s)
			AND {$where} ORDER BY j.due_at,j.id LIMIT %d{$tail}",
			$scope['team'],
			$scope['channel'],
			$this->account_hash( $scope ),
			$tag,
			$limit
		);
		$result = array();
		foreach ( $this->rows( $sql ) as $row ) {
			$data = json_decode( $this->crypto->decrypt( $row['payload_cipher'], 'followup:' . $tag . ':' . $row['id'] ), true, 12, JSON_THROW_ON_ERROR );
			if ( ! is_array( $data ) || ( $data['id'] ?? null ) !== $row['id'] || $data['thread_id'] !== $row['thread_id'] ) {
				throw new RuntimeException( 'invalid_followup' );
			}
			if ( null !== $row['result_ref'] ) {
				$data['rules_version'] = (int) $row['result_ref'];
			}
			$data['version'] = (int) $row['version'];
			$data['status']  = match ( $row['state'] ) {
				'pending', 'leased' => 'scheduled',
				'done' => 'sent',
				'in_flight' => 'uncertain',
				default => $row['state'],
			};
			$data['reason'] = $row['last_reason'] ?? $data['reason'];
			$result[]       = $data;
		}
		return $result;
	}

	/**
	 * Crea una intención o cambia el estado sin sustituir su contenido original.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado.
	 * @param array<string,mixed>                        $job Trabajo validado.
	 * @throws OperationRejected Si la identidad es ajena o la versión ha cambiado.
	 */
	public function save_job( array $scope, array $job ): void {
		$p     = $this->prefix;
		$conn  = $this->work->connection_id();
		$state = self::job_state( $job['status'] );
		if ( $job['version'] > 1 ) {
			$current = $this->find( $scope, $job['id'] );
			if ( null === $current || $current['version'] + 1 !== $job['version'] || $current['thread_id'] !== $job['thread_id'] ) {
				throw new OperationRejected( 'conflict' );
			}
			$this->write(
				$this->db->prepare(
					"UPDATE {$p}jobs SET state=%s,last_reason=%s,version=version+1,lease_id=NULL,lease_until=NULL WHERE id=%s AND version=%d AND state IN ('pending','leased','held','blocked') AND CONNECTION_ID()={$conn}",
					$state,
					$job['reason'],
					$job['id'],
					$current['version']
				)
			);
			// El cupo semanal de un envío se cuenta desde que salió, no desde que se retuvo.
			$reserve = 'held' === $state || 'done' === $state ? ',occurred_at=UTC_TIMESTAMP(6)' : '';
			$this->write( $this->db->prepare( "UPDATE {$p}events SET result_ref=%s{$reserve} WHERE id=%s AND kind='outreach.plan' AND CONNECTION_ID()={$conn}", (string) $job['rules_version'], $job['id'] ), false );
			return;
		}
		$this->owner( $scope, $job['thread_id'] );
		$key     = $this->scope_key( $scope );
		$tag     = hash( 'sha256', $key );
		$dedupe  = bin2hex( $this->crypto->fingerprint( $job['command_key'], $key ) );
		$cipher  = $this->crypto->encrypt( wp_json_encode( $job, JSON_THROW_ON_ERROR ), 'followup:' . $tag . ':' . $job['id'] );
		$due     = ( new DateTimeImmutable( $job['due_at'] ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$purpose = 'marketing' === $job['purpose_class'] ? 'marketing' : 'order_updates';
		$this->write(
			$this->db->prepare(
				"INSERT INTO {$p}events (id,thread_id,dedupe_key,kind,payload_cipher,body_digest,state,received_at) SELECT %s,%s,UNHEX(%s),'outreach.plan',UNHEX(%s),UNHEX(%s),'stored',UTC_TIMESTAMP(6) WHERE CONNECTION_ID()={$conn}",
				$job['id'],
				$job['thread_id'],
				$dedupe,
				bin2hex( $cipher ),
				$tag
			)
		);
		$this->write(
			$this->db->prepare(
				"INSERT INTO {$p}jobs (id,thread_id,dedupe_key,kind,purpose,ref_id,state,due_at,created_at,last_reason) SELECT %s,%s,UNHEX(%s),'followup',%s,%s,%s,%s,UTC_TIMESTAMP(6),%s WHERE CONNECTION_ID()={$conn}",
				$job['id'],
				$job['thread_id'],
				$dedupe,
				$purpose,
				$job['id'],
				$state,
				$due,
				$job['reason']
			)
		);
	}

	/**
	 * Obtiene la identidad desde un hilo bloqueado, sin confiar en el solicitante.
	 *
	 * @param array<string,mixed> $scope Ámbito.
	 * @param string              $id Conversación.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si el hilo no pertenece al ámbito.
	 */
	private function owner( array $scope, string $id ): array {
		$p    = $this->prefix;
		$rows = $this->rows(
			$this->db->prepare(
				"SELECT i.id,i.customer_id,i.verified_at,t.state FROM {$p}identities i JOIN {$p}threads t ON i.id=t.identity_id WHERE t.id=%s AND t.team_id=%d AND i.channel=%s AND i.account_key=UNHEX(%s) FOR UPDATE",
				$id,
				$scope['team'],
				$scope['channel'],
				$this->account_hash( $scope )
			)
		);
		return $rows[0] ?? throw new OperationRejected( 'not_found' );
	}

	/**
	 * Vuelve a comprobar consentimiento, atención y cupo semanal antes del transporte.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $job Trabajo interno.
	 * @return array<string,mixed>
	 */
	public function evidence( array $scope, array $job ): array {
		$p = $this->prefix;
		$this->work->lock( 'followups' );
		$owner                    = $this->owner( $scope, $job['thread_id'] );
		$facts                    = ( $this->facts )( $scope, $job );
		// Sin identidad efectiva y cuenta activa comprobadas no hay evidencia suficiente.
		$recipient = $this->recipient?->resolve( $scope, $job['thread_id'] );
		if ( null === $recipient || $recipient->id !== $owner['id'] ) {
			$facts['evidence_complete'] = false;
		}
		$purpose                  = 'marketing' === $job['purpose_class'] ? 'marketing' : 'order_updates';
		$consent                  = $this->rows(
			$this->db->prepare(
				"SELECT decision,evidence_cipher IS NOT NULL AS proof FROM {$p}consents WHERE identity_id=%s AND purpose=%s ORDER BY version DESC LIMIT 1 FOR UPDATE",
				$owner['id'],
				$purpose
			)
		)[0] ?? array();
		$facts['withdrawn']       = 'withdrawn' === ( $consent['decision'] ?? null ) || true === ( $facts['withdrawn'] ?? false );
		// Un aviso que la clienta pidió (`seat_notice`) se apoya en esa petición explícita, que el servidor aporta en los hechos.
		$facts['consent_current'] = ( 'granted' === ( $consent['decision'] ?? null ) && 1 === (int) ( $consent['proof'] ?? 0 ) )
			|| ( 'seat_notice' === $job['purpose'] && true === ( $facts['explicit_request'] ?? false ) );
		$facts['human_clear']     = in_array( $owner['state'], array( 'bot', 'resolved' ), true ) && true === ( $facts['human_clear'] ?? false );
		$facts['person_linked']   = null !== $recipient && $recipient->id === $owner['id']
			&& null !== $recipient->verified_at && null !== $owner['verified_at'] && (int) $owner['customer_id'] > 0;
		if ( 'marketing' === $purpose && $facts['person_linked'] ) {
			// Una reserva incierta no se libera por un reintento. Se excluye el trabajo actual.
			$reserved                    = $this->rows(
				$this->db->prepare(
					"SELECT j.id FROM {$p}identities i JOIN {$p}threads t ON t.identity_id=i.id JOIN {$p}jobs j ON j.thread_id=t.id JOIN {$p}events e ON e.id=j.ref_id
				WHERE i.customer_id=%d AND i.verified_at IS NOT NULL AND j.id<>%s AND j.purpose='marketing' AND j.kind='followup'
				AND (j.state IN ('held','in_flight','uncertain') OR (j.state='done' AND e.occurred_at>UTC_TIMESTAMP(6)-INTERVAL 7 DAY)) FOR UPDATE",
					$owner['customer_id'],
					$job['id']
				)
			);
			$facts['promotion_count_7d'] = count( $reserved );
		}
		return $facts;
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
			throw new RuntimeException( 'followup_read_failed' );
		}
		return array_values( $rows );
	}

	/**
	 * Propaga los errores para revertir también la reserva o evento asociado.
	 *
	 * @param string $sql Escritura preparada.
	 * @param bool   $require_one Exige exactamente una fila modificada.
	 * @throws RuntimeException Si se perdió la escritura.
	 */
	private function write( string $sql, bool $require_one = true ): void {
		$count = $this->db->query( $sql );
		if ( false === $count || ( $require_one && 1 !== $count ) ) {
			throw new RuntimeException( 'followup_write_failed' );
		}
	}
}
