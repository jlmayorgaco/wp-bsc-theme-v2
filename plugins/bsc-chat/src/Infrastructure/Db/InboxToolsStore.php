<?php
/**
 * Persistencia de las herramientas de la bandeja: respuestas rápidas, etiquetas, filtros, pospuestos y cola.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Inbox\Tags;
use BSC\Chat\Application\OperationRejected;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * Consultas preparadas sobre las tablas de la migración 011 y lecturas de los hilos.
 *
 * Los métodos tienen la forma de los cierres que reciben QuickReplies, Tags y Snooze: Module los entrega tal cual.
 * Todas las horas son segundos Unix UTC.
 */
final class InboxToolsStore {
	/** Posposiciones que lee cada pasada del despertador. */
	public const WAKE_LIMIT = 100;

	/**
	 * Prefijo de las tablas del módulo.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Etiquetas leídas por hilo en esta instancia: la base de comparación de la escritura siguiente.
	 *
	 * @var array<string,list<string>>
	 */
	private array $seen = array();

	/**
	 * Usa la conexión del sitio.
	 *
	 * @param wpdb $db Conexión del sitio.
	 * @throws InvalidArgumentException Si el prefijo no es válido.
	 */
	public function __construct( private readonly wpdb $db ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_tools_connection' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Responsable de un hilo del equipo, o nulo si no existe en él.
	 *
	 * @param string $thread Hilo.
	 * @param int    $team Equipo.
	 * @return array{owner:?int}|null
	 */
	public function thread_scope( string $thread, int $team ): ?array {
		$table = $this->prefix . 'threads';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT owner_id FROM `{$table}` WHERE id=%s AND team_id=%d", $thread, $team ), ARRAY_A );
		if ( 1 !== count( $rows ) ) {
			return null;
		}
		return array( 'owner' => null === $rows[0]['owner_id'] ? null : (int) $rows[0]['owner_id'] );
	}

	// ------------------------------------------------------------------ Respuestas rápidas.

	/**
	 * Respuestas rápidas del equipo.
	 *
	 * @param int $team Equipo.
	 * @return list<array{id:string,shortcut:string,body:string,version:int,updated_by:int,updated_at:int}>
	 */
	public function replies( int $team ): array {
		$table = $this->prefix . 'quick_replies';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT id,shortcut,body,version,updated_by,updated_at FROM `{$table}` WHERE team_id=%d ORDER BY shortcut LIMIT 500", $team ), ARRAY_A );
		$out   = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'         => (string) $row['id'],
				'shortcut'   => (string) $row['shortcut'],
				'body'       => (string) $row['body'],
				'version'    => (int) $row['version'],
				'updated_by' => (int) $row['updated_by'],
				'updated_at' => (int) $row['updated_at'],
			);
		}
		return $out;
	}

	/**
	 * Guarda una respuesta nueva (versión 1) o una edición: la edición solo se aplica si la fila sigue en la versión anterior.
	 *
	 * @param int                                                                                          $team Equipo.
	 * @param array{id:string,shortcut:string,body:string,version:int,updated_by:int,updated_at:int} $row Fila.
	 * @throws OperationRejected Si el atajo ya existe o la versión cambió entre la lectura y la escritura.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function put_reply( int $team, array $row ): void {
		$table = $this->prefix . 'quick_replies';
		if ( 1 === $row['version'] ) {
			$sql = $this->db->prepare(
				"INSERT INTO `{$table}` (id,team_id,shortcut,body,version,updated_by,updated_at) VALUES (%s,%d,%s,%s,1,%d,%d)",
				$row['id'],
				$team,
				$row['shortcut'],
				$row['body'],
				$row['updated_by'],
				$row['updated_at']
			);
		} else {
			$sql = $this->db->prepare(
				"UPDATE `{$table}` SET shortcut=%s, body=%s, version=%d, updated_by=%d, updated_at=%d WHERE id=%s AND team_id=%d AND version=%d",
				$row['shortcut'],
				$row['body'],
				$row['version'],
				$row['updated_by'],
				$row['updated_at'],
				$row['id'],
				$team,
				$row['version'] - 1
			);
		}
		$result = $this->db->query( $sql );
		if ( false === $result ) {
			throw new OperationRejected( str_contains( $this->db->last_error, 'Duplicate entry' ) ? 'duplicate_shortcut' : 'unavailable' );
		}
		if ( 1 !== (int) $result ) {
			throw new OperationRejected( 'version_conflict' );
		}
	}

	/**
	 * Borra una respuesta del equipo.
	 *
	 * @param int    $team Equipo.
	 * @param string $id Respuesta.
	 * @return bool Verdadero si existía.
	 */
	public function remove_reply( int $team, string $id ): bool {
		$table = $this->prefix . 'quick_replies';
		return 1 === $this->write( $this->db->prepare( "DELETE FROM `{$table}` WHERE id=%s AND team_id=%d", $id, $team ) );
	}

	// ------------------------------------------------------------------ Etiquetas y filtros.

	/**
	 * Etiquetas de un hilo. Recuerda lo leído para que la escritura siguiente aplique solo las diferencias.
	 *
	 * @param string $thread Hilo.
	 * @param int    $team Equipo.
	 * @return list<array{tag:string,label:string}>
	 */
	public function thread_tags( string $thread, int $team ): array {
		$table = $this->prefix . 'thread_tags';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT tag,label FROM `{$table}` WHERE thread_id=%s AND team_id=%d ORDER BY created_at,tag", $thread, $team ), ARRAY_A );
		$list  = array_values( array_map( static fn( array $row ): array => array( 'tag' => (string) $row['tag'], 'label' => (string) $row['label'] ), $rows ) );
		$this->seen[ $thread ] = array_column( $list, 'tag' );
		return $list;
	}

	/**
	 * Guarda las etiquetas finales del hilo aplicando, por fila y con el hilo bloqueado, solo lo que cambió respecto de lo leído.
	 *
	 * Dos altas simultáneas se conservan las dos y el máximo por hilo se comprueba con el hilo bloqueado. No abre transacción:
	 * quien llama debe estar dentro de una (`UnitOfWork::run_or_join`), porque el bloqueo de fila solo vale dentro de una transacción.
	 *
	 * @param string                               $thread Hilo.
	 * @param int                                  $team Equipo.
	 * @param list<array{tag:string,label:string}> $tags Etiquetas finales.
	 * @param int                                  $now Segundos Unix.
	 * @throws OperationRejected Si el alta supera el máximo por hilo.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function put_thread_tags( string $thread, int $team, array $tags, int $now ): void {
		$table   = $this->prefix . 'thread_tags';
		$locked  = $this->prefix . 'threads';
		$wanted  = array_column( $tags, 'tag' );
		$base    = $this->seen[ $thread ] ?? null;
		unset( $this->seen[ $thread ] );
		// Sin transacción propia: un COMMIT implícito confirmaría la del guardia de idempotencia. El bloqueo de fila vale dentro
		// de la transacción de quien llama (Module la abre o se une a la del guardia con UnitOfWork::run_or_join).
		$found = $this->db->get_results( $this->db->prepare( "SELECT id FROM `{$locked}` WHERE id=%s AND team_id=%d FOR UPDATE", $thread, $team ), ARRAY_A );
		if ( 1 !== count( $found ) ) {
			throw new RuntimeException( 'tools_thread_missing' );
		}
		$current = array_column( $this->db->get_results( $this->db->prepare( "SELECT tag FROM `{$table}` WHERE thread_id=%s AND team_id=%d FOR UPDATE", $thread, $team ), ARRAY_A ), 'tag' );
		$base    = $base ?? $current;
		foreach ( array_diff( $base, $wanted ) as $gone ) {
			$this->write( $this->db->prepare( "DELETE FROM `{$table}` WHERE thread_id=%s AND team_id=%d AND tag=%s", $thread, $team, $gone ) );
			$current = array_diff( $current, array( $gone ) );
		}
		foreach ( $tags as $item ) {
			if ( in_array( $item['tag'], $base, true ) || in_array( $item['tag'], $current, true ) ) {
				continue;
			}
			if ( count( $current ) >= Tags::MAX_PER_THREAD ) {
				throw new OperationRejected( 'limit_reached' );
			}
			$this->write( $this->db->prepare( "INSERT IGNORE INTO `{$table}` (thread_id,tag,label,team_id,created_at) VALUES (%s,%s,%s,%d,%d)", $thread, $item['tag'], $item['label'], $team, $now ) );
			$current[] = $item['tag'];
		}
	}

	/**
	 * Etiquetas en uso en el equipo.
	 *
	 * @param int $team Equipo.
	 * @return list<array{tag:string,label:string}>
	 */
	public function tag_catalog( int $team ): array {
		$table = $this->prefix . 'thread_tags';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT tag,MIN(label) AS label FROM `{$table}` WHERE team_id=%d GROUP BY tag ORDER BY tag LIMIT 500", $team ), ARRAY_A );
		return array_values( array_map( static fn( array $row ): array => array( 'tag' => (string) $row['tag'], 'label' => (string) $row['label'] ), $rows ) );
	}

	/**
	 * Filtros guardados de una persona.
	 *
	 * @param int $team Equipo.
	 * @param int $user Persona.
	 * @return list<array{name:string,filter:array<string,mixed>}>
	 */
	public function filters( int $team, int $user ): array {
		$table = $this->prefix . 'saved_filters';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT name,filter_json FROM `{$table}` WHERE team_id=%d AND user_id=%d ORDER BY created_at,name_key", $team, $user ), ARRAY_A );
		$out   = array();
		foreach ( $rows as $row ) {
			$filter = json_decode( (string) $row['filter_json'], true );
			if ( is_array( $filter ) ) {
				$out[] = array(
					'name'   => (string) $row['name'],
					'filter' => $filter,
				);
			}
		}
		return $out;
	}

	/**
	 * Reemplaza los filtros de la persona por nombre: guarda los nuevos o editados y borra los que ya no están.
	 *
	 * @param int                                                 $team Equipo.
	 * @param int                                                 $user Persona.
	 * @param list<array{name:string,filter:array<string,mixed>}> $filters Filtros finales.
	 * @param int                                                 $now Segundos Unix.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function put_filters( int $team, int $user, array $filters, int $now ): void {
		$table = $this->prefix . 'saved_filters';
		$keys  = array();
		foreach ( $filters as $item ) {
			$key    = Tags::key( $item['name'] );
			$keys[] = $this->db->prepare( '%s', $key );
			$this->write(
				$this->db->prepare(
					"INSERT INTO `{$table}` (id,team_id,user_id,name_key,name,filter_json,created_at) VALUES (%s,%d,%d,%s,%s,%s,%d) ON DUPLICATE KEY UPDATE name=VALUES(name), filter_json=VALUES(filter_json)",
					self::uuid(),
					$team,
					$user,
					$key,
					$item['name'],
					Tags::encode_filter( $item['filter'] ),
					$now
				)
			);
		}
		$not = array() === $keys ? '' : ' AND name_key NOT IN (' . implode( ',', $keys ) . ')';
		$this->write( $this->db->prepare( "DELETE FROM `{$table}` WHERE team_id=%d AND user_id=%d", $team, $user ) . $not );
	}

	// ------------------------------------------------------------------ Pospuestos.

	/**
	 * Pospone un hilo. Reemplaza una posposición anterior, también la ya despertada.
	 *
	 * @param string $thread Hilo.
	 * @param int    $team Equipo.
	 * @param int    $until Hora de regreso.
	 * @param int    $actor Persona.
	 * @param int    $now Ahora.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function snooze( string $thread, int $team, int $until, int $actor, int $now ): void {
		$table = $this->prefix . 'snoozes';
		$this->write(
			$this->db->prepare(
				"INSERT INTO `{$table}` (thread_id,team_id,until_at,actor_id,created_at,woken_at,wake_reason) VALUES (%s,%d,%d,%d,%d,NULL,NULL) ON DUPLICATE KEY UPDATE team_id=VALUES(team_id), until_at=VALUES(until_at), actor_id=VALUES(actor_id), created_at=VALUES(created_at), woken_at=NULL, wake_reason=NULL",
				$thread,
				$team,
				$until,
				$actor,
				$now
			)
		);
	}

	/**
	 * Cierra la posposición activa de forma condicional. Gana una sola causa.
	 *
	 * Con motivo `time` exige además el `until` leído y que ya haya vencido: una posposición nueva no se toca.
	 *
	 * @param string   $thread Hilo.
	 * @param int      $team Equipo.
	 * @param string   $reason `time`, `message` o `manual`.
	 * @param int      $now Ahora.
	 * @param int|null $until Hora de regreso leída (solo con `time`).
	 * @return bool Si la cerró.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function release( string $thread, int $team, string $reason, int $now, ?int $until ): bool {
		if ( ! in_array( $reason, array( 'time', 'message', 'manual' ), true ) ) {
			return false;
		}
		$table = $this->prefix . 'snoozes';
		$sql   = $this->db->prepare( "UPDATE `{$table}` SET woken_at=%d, wake_reason=%s WHERE thread_id=%s AND team_id=%d AND woken_at IS NULL", $now, $reason, $thread, $team );
		if ( 'time' === $reason ) {
			if ( null === $until ) {
				return false;
			}
			$sql .= $this->db->prepare( ' AND until_at=%d AND until_at<=%d', $until, $now );
		}
		return 1 === $this->write( $sql );
	}

	/**
	 * Hilos del equipo que siguen pospuestos a la hora dada.
	 *
	 * @param int $team Equipo.
	 * @param int $now Ahora.
	 * @return list<string>
	 */
	public function hidden( int $team, int $now ): array {
		$table = $this->prefix . 'snoozes';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT thread_id FROM `{$table}` WHERE team_id=%d AND woken_at IS NULL AND until_at>%d LIMIT 5000", $team, $now ), ARRAY_A );
		return array_values( array_map( static fn( array $row ): string => (string) $row['thread_id'], $rows ) );
	}

	/**
	 * Posposiciones activas cuya hora ya llegó: hilo => hora de regreso.
	 *
	 * @param int $team Equipo.
	 * @param int $now Ahora.
	 * @param int $limit Máximo de filas.
	 * @return array<string,int>
	 */
	public function due( int $team, int $now, int $limit ): array {
		$table = $this->prefix . 'snoozes';
		$limit = max( 1, min( 500, $limit ) );
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT thread_id,until_at FROM `{$table}` WHERE team_id=%d AND woken_at IS NULL AND until_at<=%d ORDER BY until_at,thread_id LIMIT {$limit}", $team, $now ), ARRAY_A );
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['thread_id'] ] = (int) $row['until_at'];
		}
		return $out;
	}

	/**
	 * Esperas sin responsable de la más antigua a la más reciente, sin los chats pospuestos.
	 *
	 * Excluye los pospuestos en SQL: con el límite aplicado después, muchos pospuestos al frente no dejan sin repartir las esperas reales.
	 *
	 * @param int $team Equipo.
	 * @param int $limit Máximo de filas.
	 * @param int $now Segundos Unix.
	 * @return list<array{id:string,since:int,channel:string}>
	 */
	public function waiting( int $team, int $limit, int $now ): array {
		$threads    = $this->prefix . 'threads';
		$identities = $this->prefix . 'identities';
		$snoozes    = $this->prefix . 'snoozes';
		$limit      = max( 1, min( 500, $limit ) );
		$rows       = $this->db->get_results(
			$this->db->prepare(
				"SELECT t.id AS id, t.waiting_since AS since, i.channel AS channel FROM `{$threads}` t JOIN `{$identities}` i ON i.id=t.identity_id WHERE t.team_id=%d AND t.state='waiting' AND t.owner_id IS NULL AND t.waiting_since IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `{$snoozes}` z WHERE z.thread_id=t.id AND z.woken_at IS NULL AND z.until_at>%d) ORDER BY t.waiting_since ASC, t.id ASC LIMIT {$limit}",
				$team,
				$now
			),
			ARRAY_A
		);
		$out        = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'      => (string) $row['id'],
				'since'   => ( new \DateTimeImmutable( (string) $row['since'], new \DateTimeZone( 'UTC' ) ) )->getTimestamp(),
				'channel' => (string) $row['channel'],
			);
		}
		return $out;
	}

	// ------------------------------------------------------------------ Cola de atención.

	/**
	 * Atención del equipo para el Centro de control: esperas sin pospuestos y chats con responsable.
	 *
	 * La antigüedad se calcula en la base con UTC, así no depende de la zona horaria de la sesión.
	 *
	 * @param int $team Equipo.
	 * @param int $now Ahora.
	 * @return array{waiting:int,oldest_seconds:int|null,with_agent:int}
	 */
	public function attention( int $team, int $now ): array {
		$threads = $this->prefix . 'threads';
		$snoozes = $this->prefix . 'snoozes';
		$row     = $this->db->get_row(
			$this->db->prepare(
				"SELECT SUM(t.state='waiting' AND s.thread_id IS NULL) AS waiting, MAX(CASE WHEN t.state='waiting' AND s.thread_id IS NULL THEN TIMESTAMPDIFF(SECOND, t.waiting_since, UTC_TIMESTAMP()) END) AS oldest_age, SUM(t.state='human' AND t.owner_id IS NOT NULL) AS with_agent
				FROM `{$threads}` t LEFT JOIN `{$snoozes}` s ON s.thread_id=t.id AND s.woken_at IS NULL AND s.until_at>%d WHERE t.team_id=%d AND t.state IN ('waiting','human')",
				$now,
				$team
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'attention_unavailable' );
		}
		$waiting = (int) ( $row['waiting'] ?? 0 );
		return array(
			'waiting'        => $waiting,
			'oldest_seconds' => 0 === $waiting || null === ( $row['oldest_age'] ?? null ) ? null : max( 0, (int) $row['oldest_age'] ),
			'with_agent'     => (int) ( $row['with_agent'] ?? 0 ),
		);
	}

	/**
	 * Ejecuta una escritura y falla si la base la rechaza.
	 *
	 * @param string $sql Consulta preparada.
	 * @return int Filas afectadas.
	 * @throws RuntimeException Si la escritura falla.
	 */
	private function write( string $sql ): int {
		try {
			$result = $this->db->query( $sql );
		} catch ( Throwable $error ) {
			throw new RuntimeException( 'tools_write_failed', 0, $error );
		}
		if ( false === $result ) {
			throw new RuntimeException( 'tools_write_failed' );
		}
		return (int) $result;
	}

	/** UUID versión 4. */
	private static function uuid(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 15 ) | 64 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 63 ) | 128 );
		$hex      = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
	}
}
