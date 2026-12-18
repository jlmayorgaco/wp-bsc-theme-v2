<?php
/**
 * Auditoría de referencias por equipo.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Data\Change;
use BSC\Chat\Ports\AuditStore as AuditStorePort;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Registro incremental de referencias por equipo. */
final class AuditStore implements AuditStorePort {
	/**
	 * Tabla de cambios del sitio.
	 *
	 * @var string
	 */
	private readonly string $table;

	/**
	 * Vincula la conexión y los servicios del mismo sitio.
	 *
	 * @param wpdb       $db Conexión compartida.
	 * @param UnitOfWork $work Transacción compartida.
	 * @throws InvalidArgumentException Si la conexión o el prefijo son inválidos.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,49}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->table = $db->prefix . 'bsc_chat_changes';
	}

	/**
	 * Registra el cambio bajo el bloqueo del equipo hasta el commit.
	 *
	 * @param Change $change Referencia sin contenido privado.
	 * @throws RuntimeException Si falta la transacción o falla la escritura.
	 * @throws InvalidArgumentException Si los códigos no son referencias válidas.
	 */
	public function append( Change $change ): void {
		$this->work->lock( 'changes:' . $change->team_id );
		$connection = $this->work->connection_id();
		if ( ! preg_match( '/^[a-z0-9_.-]{1,32}$/D', $change->entity )
			|| ( null !== $change->reason && ! preg_match( '/^[a-z0-9_.-]{1,64}$/D', $change->reason ) )
			|| ( null !== $change->thread_id && ! preg_match( '/^[a-f0-9-]{36}$/D', $change->thread_id ) )
			|| ( null !== $change->ref_id && ! preg_match( '/^[a-f0-9-]{36}$/D', $change->ref_id ) ) ) {
			throw new InvalidArgumentException( 'invalid_change_reference' );
		}
		$thread = null === $change->thread_id ? 'NULL' : $this->db->prepare( '%s', $change->thread_id );
		$ref    = null === $change->ref_id ? 'NULL' : $this->db->prepare( '%s', $change->ref_id );
		$actor  = null === $change->actor_id ? 'NULL' : (string) $change->actor_id;
		$reason = null === $change->reason ? 'NULL' : $this->db->prepare( '%s', $change->reason );
		$date   = $change->recorded_at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
		$sql    = $this->db->prepare(
			"INSERT INTO `{$this->table}` (team_id,thread_id,entity,ref_id,version,actor_id,reason,recorded_at) SELECT %d,{$thread},%s,{$ref},%d,{$actor},{$reason},%s WHERE CONNECTION_ID() = {$connection}",
			$change->team_id,
			$change->entity,
			$change->version,
			$date
		);
		if ( 1 !== $this->db->query( $sql ) ) {
			throw new RuntimeException( 'change_insert_failed' );
		}
	}

	/**
	 * Lista los cambios posteriores al cursor visible del equipo.
	 *
	 * @param int $team_id Equipo autorizado.
	 * @param int $after Último cursor recibido.
	 * @param int $limit Máximo de referencias.
	 * @return list<array<string, mixed>> Referencias ordenadas.
	 * @throws InvalidArgumentException Si los límites son inválidos.
	 * @throws RuntimeException Si falla la consulta.
	 */
	public function since( int $team_id, int $after, int $limit = 100 ): array {
		if ( $team_id < 1 || $after < 0 || $limit < 1 || $limit > 500 ) {
			throw new InvalidArgumentException( 'invalid_change_cursor' );
		}
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT change_id,thread_id,entity,ref_id,version,actor_id,reason,recorded_at FROM `{$this->table}` WHERE team_id=%d AND change_id>%d ORDER BY change_id LIMIT %d",
				$team_id,
				$after,
				$limit
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'change_lookup_failed' );
		}
		return $rows;
	}
}
