<?php
/**
 * Cola duradera sobre la tabla de trabajos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\JobQueue;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Las escrituras condicionales arbitran entre trabajadores.
 *
 * `jobs.version` cuenta cambios de reserva, salvo en `assistant.turn`: ahí guarda la versión del hilo con la que se encoló
 * el turno (`EventStore::turn`) y la cola no la toca. Las reservas se arbitran con `state`, `lease_id` y `lease_until`.
 */
final class Outbox implements JobQueue {
	/**
	 * Tabla de trabajos del sitio.
	 *
	 * @var string
	 */
	private readonly string $table;

	/**
	 * Configura el almacén y su reloj.
	 *
	 * @param wpdb  $db Conexión de WordPress.
	 * @param Clock $clock Reloj UTC.
	 * @throws InvalidArgumentException Si el prefijo es inválido.
	 */
	public function __construct( private readonly wpdb $db, private readonly Clock $clock ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $db->prefix ) || strlen( $db->prefix . 'bsc_chat_jobs' ) > 64 ) {
			throw new InvalidArgumentException( 'invalid_table_prefix' );
		}
		$this->table = $db->prefix . 'bsc_chat_jobs';
	}

	/** Revisión por CLI sin mensajes, destinatarios ni credenciales. Incluye entradas sin hilo. */
	public function incidents( array $kinds ): array {
		$p    = $this->db->prefix . 'bsc_chat_';
		$list = implode( ',', array_fill( 0, count( $kinds ), '%s' ) );
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT j.id,j.version,j.kind,j.state,j.attempts,j.last_reason,i.channel,
					GREATEST(0,TIMESTAMPDIFF(SECOND,j.created_at,UTC_TIMESTAMP())) age_s
				FROM `{$this->table}` j LEFT JOIN `{$p}threads` t ON t.id=j.thread_id
				LEFT JOIN `{$p}identities` i ON i.id=t.identity_id
				WHERE j.state IN ('failed','uncertain') AND j.kind IN ({$list})
				ORDER BY j.created_at,j.id LIMIT 50",
				...$kinds
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'incidents_unavailable' );
		}
		return array_map(
			static function ( array $row ): array {
				$row['channel'] = match ( $row['kind'] ) {
					'meta_ingest_whatsapp'  => 'whatsapp',
					'meta_ingest_instagram' => 'instagram',
					'web_ingest'            => 'web',
					default                 => $row['channel'] ?? 'unknown',
				};
				if ( ! preg_match( '/^[a-z][a-z_.-]{1,63}$/D', (string) $row['last_reason'] ) ) {
					$row['last_reason'] = 'unknown';
				}
				return $row;
			},
			$rows
		);
	}

	/** Solo un fallo definitivo, sin reenvío ni destrucción de la evidencia. */
	public function acknowledge( string $id, int $version, string $connection, array $kinds ): void {
		$this->validate_id( $id );
		$list = implode( ',', array_fill( 0, count( $kinds ), '%s' ) );
		$sql  = $this->db->prepare(
			"UPDATE `{$this->table}` SET state='reviewed',version=version+IF(kind='assistant.turn',0,1)
			WHERE id=%s AND version=%d AND state='failed' AND CONNECTION_ID()=%d AND kind IN ({$list})",
			$id, $version, $connection, ...$kinds
		);
		if ( $version < 1 || 1 !== $this->db->query( $sql ) ) {
			throw new RuntimeException( 'incident_changed' );
		}
	}

	/**
	 * Reserva un trabajo pendiente mediante una escritura condicional.
	 *
	 * @param string $job_id Identificador del trabajo.
	 * @return string|null Token o null si no está disponible.
	 * @throws InvalidArgumentException Si el identificador es inválido.
	 * @throws RuntimeException Si falla la escritura.
	 * @throws \Random\RandomException Si falla la fuente aleatoria.
	 */
	public function claim( string $job_id ): ?string {
		$this->validate_id( $job_id );
		$token = $this->token();
		$now   = $this->clock->now();
		$sql   = $this->db->prepare(
			"UPDATE `{$this->table}` SET state='leased',lease_id=%s,lease_until=%s,attempts=attempts+1,version=version+IF(kind='assistant.turn',0,1) WHERE id=%s AND state='pending' AND due_at<=%s",
			$token,
			$this->date( $now->modify( '+60 seconds' ) ),
			$job_id,
			$this->date( $now )
		);
		return 1 === $this->write( $sql ) ? $token : null;
	}

	/**
	 * Registra el inicio del transporte bajo una reserva vigente.
	 *
	 * @param string $job_id Identificador del trabajo.
	 * @param string $token Token de reserva.
	 * @throws InvalidArgumentException Si el identificador es inválido.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function begin_transport( string $job_id, string $token ): bool {
		$this->validate_id( $job_id );
		return 1 === $this->write(
			$this->db->prepare(
				"UPDATE `{$this->table}` SET state='in_flight',version=version+IF(kind='assistant.turn',0,1) WHERE id=%s AND lease_id=%s AND state='leased' AND lease_until>%s",
				$job_id,
				$token,
				$this->date( $this->clock->now() )
			)
		);
	}

	/**
	 * Finaliza o reprograma el trabajo reservado.
	 *
	 * @param string $job_id Identificador del trabajo.
	 * @param string $token Token de reserva.
	 * @param string $outcome Resultado de la ejecución.
	 * @throws InvalidArgumentException Si el identificador o resultado es inválido.
	 * @throws RuntimeException Si falla el almacenamiento.
	 */
	public function finish( string $job_id, string $token, string $outcome ): bool {
		$this->validate_id( $job_id );
		if ( ! in_array( $outcome, array( 'done', 'failed', 'retry', 'uncertain' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_job_outcome' );
		}
		$now   = $this->clock->now();
		$stamp = $this->date( $now );
		$row   = $this->db->get_var(
			$this->db->prepare( "SELECT attempts FROM `{$this->table}` WHERE id=%s AND lease_id=%s AND state IN ('leased','in_flight') AND lease_until>%s", $job_id, $token, $stamp )
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'job_read_failed' );
		}
		if ( null === $row ) {
			return false;
		}
		$attempts = (int) $row;
		$state    = $outcome;
		$delay    = 0;
		if ( 'retry' === $outcome ) {
			$state = $attempts >= 4 ? 'failed' : 'pending';
			$delay = array(
				1 => 30,
				2 => 120,
				3 => 600,
			)[ $attempts ] ?? 600;
		}
		return 1 === $this->write(
			$this->db->prepare(
				"UPDATE `{$this->table}` SET state=%s,due_at=%s,lease_id=NULL,lease_until=NULL,last_reason=%s,version=version+IF(kind='assistant.turn',0,1) WHERE id=%s AND lease_id=%s AND state IN ('leased','in_flight') AND lease_until>%s",
				$state,
				$this->date( $now->modify( '+' . $delay . ' seconds' ) ),
				$outcome,
				$job_id,
				$token,
				$stamp
			)
		);
	}

	/**
	 * Recupera reservas vencidas y aparta transportes ambiguos.
	 *
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function recover( bool $unthreaded_only = false ): int {
		$stamp = $this->date( $this->clock->now() );
		$scope = $unthreaded_only ? ' AND thread_id IS NULL' : '';
		$count = 0;
		foreach ( array(
			'leased'    => 'IF(attempts>=4,\'failed\',\'pending\')',
			'in_flight' => "'uncertain'",
		) as $from => $state ) {
			$count += $this->write(
				$this->db->prepare(
					"UPDATE `{$this->table}` SET state={$state},lease_id=NULL,lease_until=NULL,last_reason='lease_expired',version=version+IF(kind='assistant.turn',0,1) WHERE state=%s AND lease_until<=%s{$scope}",
					$from,
					$stamp
				)
			);
		}
		return $count;
	}

	/**
	 * Obtiene referencias vencidas para el barrido del planificador.
	 *
	 * @param int $limit Máximo de trabajos por barrido.
	 * @return list<string> Identificadores pendientes.
	 * @throws InvalidArgumentException Si el límite es inválido.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function due_ids( int $limit = 100 ): array {
		if ( $limit < 1 || $limit > 1000 ) {
			throw new InvalidArgumentException( 'invalid_job_limit' );
		}
		$sql  = $this->db->prepare(
			"SELECT id FROM `{$this->table}` WHERE state='pending' AND due_at<=%s ORDER BY due_at,id LIMIT {$limit}",
			$this->date( $this->clock->now() )
		);
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'job_read_failed' );
		}
		return array_values( array_column( $rows, 'id' ) );
	}

	/**
	 * Formatea instantes independientemente de la zona del reloj.
	 *
	 * @param DateTimeImmutable $time Instante.
	 */
	private function date( DateTimeImmutable $time ): string {
		return $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
	}

	/**
	 * Genera un token independiente para cada reserva.
	 *
	 * @throws \Random\RandomException Si falla la fuente aleatoria.
	 */
	private function token(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 15 ) | 64 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 63 ) | 128 );
		$hex      = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
	}

	/**
	 * Valida el identificador antes de consultar.
	 *
	 * @param string $id Identificador.
	 * @throws InvalidArgumentException Si el identificador es inválido.
	 */
	private function validate_id( string $id ): void {
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id ) ) {
			throw new InvalidArgumentException( 'invalid_job_id' );
		}
	}

	/**
	 * Ejecuta una escritura y exige confirmación del servidor.
	 *
	 * @param string $sql Consulta preparada.
	 * @throws RuntimeException Si falla MySQL.
	 */
	private function write( string $sql ): int {
		$result = $this->db->query( $sql );
		if ( false === $result ) {
			throw new RuntimeException( 'job_write_failed' );
		}
		return (int) $result;
	}
}
