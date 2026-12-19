<?php
/**
 * Persistencia de la base de conocimiento: entradas con versión y preguntas sin respuesta agrupadas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Knowledge\Entry;
use BSC\Chat\Ports\KnowledgeStore as KnowledgeStorePort;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * Consultas preparadas sobre las tablas de la migración 007, siempre acotadas por equipo.
 *
 * La edición es una escritura condicional a la versión leída: si otra conexión guardó antes, no cambia ninguna
 * fila y se rechaza con `version_conflict`. Contar una pregunta sin respuesta es un solo `INSERT … ON DUPLICATE
 * KEY UPDATE`, así que dos conexiones simultáneas suman ambas.
 */
final class KnowledgeStore implements KnowledgeStorePort {
	/** Grupos abiertos de preguntas sin respuesta por equipo. Los resueltos y descartados no cuentan. */
	public const MAX_GAPS = 2000;

	/**
	 * Prefijo de las tablas del módulo.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Usa la conexión del sitio.
	 *
	 * @param wpdb $db Conexión del sitio.
	 * @param int  $max_gaps Tope de grupos abiertos por equipo.
	 * @param int  $max_entries Tope de entradas por equipo.
	 * @throws InvalidArgumentException Si el prefijo o un tope no son válidos.
	 */
	public function __construct( private readonly wpdb $db, private readonly int $max_gaps = self::MAX_GAPS, private readonly int $max_entries = KnowledgeStorePort::MAX_ENTRIES ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) || $max_gaps < 1 || $max_entries < 1 ) {
			throw new InvalidArgumentException( 'invalid_knowledge_connection' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Guarda una entrada nueva, si el equipo no llegó a su tope.
	 *
	 * El contador del equipo se incrementa con un solo `INSERT … ON DUPLICATE KEY UPDATE` condicional: la fila queda
	 * bloqueada hasta confirmar la transacción de quien llama, así que dos altas simultáneas se serializan y no
	 * pasan del tope. Si la transacción se deshace, el contador también.
	 *
	 * @param Entry $entry Entrada con id cero y versión uno.
	 * @throws OperationRejected Con `limit_reached` si el equipo ya tiene el máximo.
	 * @throws RuntimeException Si no se pudo guardar.
	 */
	public function insert( Entry $entry ): int {
		$table   = $this->prefix . 'knowledge_entries';
		$teams   = $this->prefix . 'knowledge_teams';
		$counted = $this->write(
			$this->db->prepare(
				"INSERT INTO `{$teams}` (team_id,entries) VALUES (%d,1) ON DUPLICATE KEY UPDATE entries=IF(entries<%d,entries+1,entries)",
				$entry->team_id,
				$this->max_entries
			)
		);
		if ( 0 === $counted ) {
			throw new OperationRejected( 'limit_reached' );
		}
		$this->write(
			$this->db->prepare(
				"INSERT INTO `{$table}` (team_id,topic,title,body,source,status,valid_from,valid_until,version,created_by,updated_by,created_at,updated_at) VALUES (%d,%s,%s,%s,%s,%s,%d,%d,1,%d,%d,%d,%d)",
				$entry->team_id,
				$entry->topic,
				$entry->title,
				$entry->body,
				$entry->source,
				$entry->status,
				$entry->valid_from,
				$entry->valid_until,
				$entry->updated_by,
				$entry->updated_by,
				$entry->updated_at,
				$entry->updated_at
			)
		);
		$id = (int) $this->db->get_var( 'SELECT LAST_INSERT_ID()' );
		if ( $id < 1 ) {
			throw new RuntimeException( 'knowledge_write_failed' );
		}
		return $id;
	}

	/**
	 * Borra un borrador si nadie lo cambió desde la versión leída.
	 *
	 * @param int $team Equipo.
	 * @param int $id Identificador.
	 * @param int $version Versión que la persona leyó.
	 * @throws OperationRejected Con `not_found`, `not_draft` o `version_conflict`.
	 */
	public function delete_draft( int $team, int $id, int $version ): void {
		$table   = $this->prefix . 'knowledge_entries';
		$deleted = $this->write( $this->db->prepare( "DELETE FROM `{$table}` WHERE id=%d AND team_id=%d AND status='draft' AND version=%d", $id, $team, $version ) );
		if ( 1 !== $deleted ) {
			$current = $this->find( $team, $id );
			throw new OperationRejected( null === $current ? 'not_found' : ( 'draft' !== $current->status ? 'not_draft' : 'version_conflict' ) );
		}
		$teams = $this->prefix . 'knowledge_teams';
		$this->write( $this->db->prepare( "UPDATE `{$teams}` SET entries=entries-1 WHERE team_id=%d AND entries>0", $team ) );
	}

	/**
	 * Suelta el enlace de los grupos que apuntaban a una entrada que ya no existe.
	 *
	 * @param int $team Equipo.
	 * @param int $entry_id Entrada borrada.
	 */
	public function unlink_gaps( int $team, int $entry_id ): void {
		$table = $this->prefix . 'knowledge_gaps';
		$this->write( $this->db->prepare( "UPDATE `{$table}` SET entry_id=0 WHERE team_id=%d AND entry_id=%d", $team, $entry_id ) );
	}

	/**
	 * Borra grupos viejos.
	 *
	 * @param int $before Segundos Unix UTC.
	 * @param int $limit Máximo de filas por pasada.
	 * @return int Filas borradas.
	 */
	public function purge_gaps( int $before, int $limit ): int {
		$table = $this->prefix . 'knowledge_gaps';
		return $this->write(
			$this->db->prepare(
				"DELETE FROM `{$table}` WHERE (state IN ('resolved','dismissed') AND updated_at<%d) OR (state='open' AND hits=1 AND last_seen<%d) LIMIT " . max( 1, min( 5000, $limit ) ),
				$before,
				$before
			)
		);
	}

	/**
	 * Reemplaza una entrada si nadie la cambió desde la versión anterior.
	 *
	 * @param Entry $entry Entrada con la versión siguiente a la leída.
	 * @throws OperationRejected Con `version_conflict` si cambió, o `not_found` si no existe.
	 */
	public function update( Entry $entry ): void {
		$table   = $this->prefix . 'knowledge_entries';
		$changed = $this->write(
			$this->db->prepare(
				"UPDATE `{$table}` SET topic=%s, title=%s, body=%s, source=%s, status=%s, valid_from=%d, valid_until=%d, version=%d, updated_by=%d, updated_at=%d WHERE id=%d AND team_id=%d AND version=%d",
				$entry->topic,
				$entry->title,
				$entry->body,
				$entry->source,
				$entry->status,
				$entry->valid_from,
				$entry->valid_until,
				$entry->version,
				$entry->updated_by,
				$entry->updated_at,
				$entry->id,
				$entry->team_id,
				$entry->version - 1
			)
		);
		if ( 1 !== $changed ) {
			throw new OperationRejected( null === $this->find( $entry->team_id, $entry->id ) ? 'not_found' : 'version_conflict' );
		}
	}

	/**
	 * Lee una entrada del equipo.
	 *
	 * @param int $team Equipo.
	 * @param int $id Identificador.
	 */
	public function find( int $team, int $id ): ?Entry {
		$table = $this->prefix . 'knowledge_entries';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT * FROM `{$table}` WHERE id=%d AND team_id=%d", $id, $team ), ARRAY_A );
		return 1 === count( $rows ) ? $this->entry( $rows[0] ) : null;
	}

	/**
	 * Lista entradas por identificador ascendente.
	 *
	 * @param int         $team Equipo.
	 * @param string|null $topic Tema, o null para todos.
	 * @param string|null $stage `draft`, `published`, `live` o `expired`; null para todas.
	 * @param int         $now Segundos Unix UTC.
	 * @param int         $after Último identificador ya visto.
	 * @param int         $limit Máximo de filas.
	 * @return list<Entry>
	 */
	public function entries( int $team, ?string $topic, ?string $stage, int $now, int $after, int $limit ): array {
		$table = $this->prefix . 'knowledge_entries';
		$where = $this->db->prepare( 'team_id=%d AND id>%d', $team, $after );
		if ( null !== $topic ) {
			$where .= $this->db->prepare( ' AND topic=%s', $topic );
		}
		$where .= match ( $stage ) {
			'draft' => " AND status='draft'",
			'published' => " AND status='published'",
			'live' => $this->db->prepare( " AND status='published' AND valid_from<=%d AND (valid_until=0 OR valid_until>%d)", $now, $now ),
			'expired' => $this->db->prepare( " AND status='published' AND valid_until>0 AND valid_until<=%d", $now ),
			default => '',
		};
		$rows = $this->db->get_results( "SELECT * FROM `{$table}` WHERE {$where} ORDER BY id ASC LIMIT " . max( 1, min( 100, $limit ) ), ARRAY_A );
		return array_map( fn( array $row ): Entry => $this->entry( $row ), $rows );
	}

	/**
	 * Entradas publicadas y vigentes en un momento dado.
	 *
	 * @param int $team Equipo.
	 * @param int $now Segundos Unix UTC.
	 * @return list<Entry>
	 */
	public function live( int $team, int $now ): array {
		$table = $this->prefix . 'knowledge_entries';
		$rows  = $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM `{$table}` WHERE team_id=%d AND status='published' AND valid_from<=%d AND (valid_until=0 OR valid_until>%d) ORDER BY id ASC LIMIT " . ( self::MAX_ENTRIES * 2 ),
				$team,
				$now,
				$now
			),
			ARRAY_A
		);
		return array_map( fn( array $row ): Entry => $this->entry( $row ), $rows );
	}

	/**
	 * Cuenta una pregunta sin respuesta, agrupada por su clave.
	 *
	 * Un grupo que ya existe se actualiza con una sola consulta. Uno nuevo se inserta solo si el equipo tiene
	 * menos grupos abiertos que el tope (los resueltos y descartados no cuentan); si no cabe, reemplaza al abierto
	 * más viejo que solo se preguntó una vez, y si todos se repiten, la pregunta nueva se descarta.
	 *
	 * @param int    $team Equipo.
	 * @param string $key Clave del grupo.
	 * @param string $sample Texto ya redactado.
	 * @param string $topic Tema probable o vacío.
	 * @param int    $now Segundos Unix UTC.
	 * @throws InvalidArgumentException Si la clave no es una huella de 64 caracteres.
	 */
	public function record_gap( int $team, string $key, string $sample, string $topic, int $now ): void {
		$table = $this->prefix . 'knowledge_gaps';
		if ( ! preg_match( '/^[0-9a-f]{64}$/D', $key ) ) {
			throw new InvalidArgumentException( 'invalid_gap_key' );
		}
		$bump = $this->write( $this->db->prepare( "UPDATE `{$table}` SET hits=hits+1, last_seen=%d, state=IF(state='dismissed','dismissed','open') WHERE team_id=%d AND gap_key=%s", $now, $team, $key ) );
		if ( $bump > 0 ) {
			return;
		}
		$insert = "INSERT INTO `{$table}` (team_id,gap_key,sample,topic,hits,state,entry_id,first_seen,last_seen) SELECT %d,%s,%s,%s,1,'open',0,%d,%d FROM DUAL WHERE (SELECT COUNT(*) FROM `{$table}` WHERE team_id=%d AND state='open')<%d ON DUPLICATE KEY UPDATE hits=hits+1, last_seen=%d";
		$args   = array( $team, $key, $sample, $topic, $now, $now, $team, $this->max_gaps, $now );
		if ( $this->write( $this->db->prepare( $insert, ...$args ) ) > 0 ) {
			return;
		}
		$freed = $this->write( $this->db->prepare( "DELETE FROM `{$table}` WHERE team_id=%d AND state='open' AND hits=1 ORDER BY last_seen ASC, id ASC LIMIT 1", $team ) );
		if ( 1 === $freed ) {
			$this->write( $this->db->prepare( $insert, ...$args ) );
		}
	}

	/**
	 * Grupos de preguntas sin respuesta, de más a menos frecuentes.
	 *
	 * @param int    $team Equipo.
	 * @param string $state `open`, `resolved`, `dismissed` o `all`.
	 * @param int    $offset Posición inicial.
	 * @param int    $limit Máximo de filas.
	 * @return list<array{id:int,sample:string,topic:string,hits:int,state:string,entry_id:int,first_seen:int,last_seen:int}>
	 */
	public function gaps( int $team, string $state, int $offset, int $limit ): array {
		$table = $this->prefix . 'knowledge_gaps';
		$where = $this->db->prepare( 'team_id=%d', $team );
		if ( 'all' !== $state ) {
			$where .= $this->db->prepare( ' AND state=%s', $state );
		}
		$rows = $this->db->get_results( "SELECT id,sample,topic,hits,state,entry_id,first_seen,last_seen FROM `{$table}` WHERE {$where} ORDER BY hits DESC, id ASC LIMIT " . max( 1, min( 100, $limit ) ) . ' OFFSET ' . max( 0, $offset ), ARRAY_A );
		return array_map( static fn( array $row ): array => self::gap_row( $row ), $rows );
	}

	/**
	 * Un grupo de preguntas sin respuesta.
	 *
	 * @param int $team Equipo.
	 * @param int $id Identificador.
	 * @return array{id:int,sample:string,topic:string,hits:int,state:string,entry_id:int,first_seen:int,last_seen:int}|null
	 */
	public function gap( int $team, int $id ): ?array {
		$table = $this->prefix . 'knowledge_gaps';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT id,sample,topic,hits,state,entry_id,first_seen,last_seen FROM `{$table}` WHERE id=%d AND team_id=%d", $id, $team ), ARRAY_A );
		return 1 === count( $rows ) ? self::gap_row( $rows[0] ) : null;
	}

	/**
	 * Cambia el estado de un grupo.
	 *
	 * @param int    $team Equipo.
	 * @param int    $id Identificador.
	 * @param string $state `open`, `resolved` o `dismissed`.
	 * @param int    $entry_id Entrada que lo resolvió, o cero.
	 * @param int    $actor Persona que lo cambia.
	 * @param int    $now Segundos Unix UTC.
	 */
	public function close_gap( int $team, int $id, string $state, int $entry_id, int $actor, int $now ): bool {
		$table = $this->prefix . 'knowledge_gaps';
		$this->write( $this->db->prepare( "UPDATE `{$table}` SET state=%s, entry_id=%d, updated_by=%d, updated_at=%d WHERE id=%d AND team_id=%d", $state, $entry_id, $actor, $now, $id, $team ) );
		return null !== $this->gap( $team, $id );
	}

	/**
	 * Convierte una fila en entrada.
	 *
	 * @param array<string,mixed> $row Fila de la tabla.
	 */
	private function entry( array $row ): Entry {
		return new Entry(
			(int) $row['id'],
			(int) $row['team_id'],
			(string) $row['topic'],
			(string) $row['title'],
			(string) $row['body'],
			(string) $row['source'],
			(string) $row['status'],
			(int) $row['valid_from'],
			(int) $row['valid_until'],
			(int) $row['version'],
			(int) $row['updated_by'],
			(int) $row['updated_at']
		);
	}

	/**
	 * Convierte una fila de grupo con tipos estables.
	 *
	 * @param array<string,mixed> $row Fila de la tabla.
	 * @return array{id:int,sample:string,topic:string,hits:int,state:string,entry_id:int,first_seen:int,last_seen:int}
	 */
	private static function gap_row( array $row ): array {
		return array(
			'id'         => (int) $row['id'],
			'sample'     => (string) $row['sample'],
			'topic'      => (string) $row['topic'],
			'hits'       => (int) $row['hits'],
			'state'      => (string) $row['state'],
			'entry_id'   => (int) $row['entry_id'],
			'first_seen' => (int) $row['first_seen'],
			'last_seen'  => (int) $row['last_seen'],
		);
	}

	/**
	 * Ejecuta una escritura y devuelve las filas cambiadas.
	 *
	 * @param string $sql Consulta ya preparada.
	 * @throws RuntimeException Si la base rechaza la escritura.
	 */
	private function write( string $sql ): int {
		try {
			$result = $this->db->query( $sql );
		} catch ( Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Se encadena la excepción original; el mensaje es fijo y no se imprime en HTML.
			throw new RuntimeException( 'knowledge_write_failed', 0, $error );
		}
		if ( false === $result ) {
			throw new RuntimeException( 'knowledge_write_failed' );
		}
		return (int) $result;
	}
}
