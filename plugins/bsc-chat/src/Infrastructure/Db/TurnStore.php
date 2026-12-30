<?php
/**
 * Persistencia de los turnos agrupados: espera, mensajes cubiertos y bloqueo por hilo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Inbox\ConversationTurn;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\Clock;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Cada mensaje de la clienta es un evento ya guardado (`bsc_chat_events`). El turno no copia nada: lee los eventos del hilo que aún
 * no tienen respuesta (`result_ref` nulo), los ordena con `ConversationTurn` y, al contestar, los marca con el trabajo que los cubrió.
 * Esa marca se escribe en la misma transacción que la respuesta: si dos trabajadores compiten o uno cae después de persistir, solo
 * uno puede marcarlos y el otro no duplica nada. Un mensaje descartado por una baja o una toma humana se marca `skipped` para que
 * no reaparezca en un turno posterior.
 */
final class TurnStore {
	/**
	 * Tabla de eventos.
	 *
	 * @var string
	 */
	private readonly string $events;
	/**
	 * Tabla de trabajos.
	 *
	 * @var string
	 */
	private readonly string $jobs;
	/**
	 * Tabla de hilos.
	 *
	 * @var string
	 */
	private readonly string $threads;
	/**
	 * Extrae el texto de un hecho descifrado.
	 *
	 * @var Closure(string,string):string
	 */
	private Closure $open;

	/**
	 * Usa la conexión de la unidad de trabajo.
	 *
	 * @param wpdb       $db         Conexión de WordPress.
	 * @param UnitOfWork $work       Unidad de trabajo compartida.
	 * @param Encryption $encryption Cifrado y huellas del registro de eventos.
	 * @param Clock      $clock      Reloj inyectado.
	 * @param callable   $open       Recibe el contenido descifrado y la hora, y devuelve el texto del mensaje.
	 * @phpstan-param callable(string,string):string $open
	 * @throws InvalidArgumentException Si el prefijo no es válido.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly Encryption $encryption,
		private readonly Clock $clock,
		callable $open
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $db->prefix ) || strlen( $db->prefix . 'bsc_chat_events' ) > 64 ) {
			throw new InvalidArgumentException( 'invalid_table_prefix' );
		}
		$this->events  = $db->prefix . 'bsc_chat_events';
		$this->jobs    = $db->prefix . 'bsc_chat_jobs';
		$this->threads = $db->prefix . 'bsc_chat_threads';
		$this->open    = Closure::fromCallable( $open );
	}

	/**
	 * Registra el turno del hilo con una espera, dentro de la transacción que guardó los mensajes.
	 *
	 * Reemplaza el turno pendiente anterior: cada mensaje nuevo reinicia la espera, con tope desde el primero sin contestar.
	 *
	 * @param Conversation   $thread Hilo actualizado.
	 * @param ChannelEvent[] $items  Mensajes nuevos.
	 * @param int            $wait   Silencio en segundos.
	 * @param int            $cap    Tope desde el primer mensaje sin contestar.
	 * @return array{job:string,due:DateTimeImmutable}
	 * @throws RuntimeException Si no se puede registrar.
	 */
	public function schedule( Conversation $thread, array $items, int $wait = ConversationTurn::WAIT, int $cap = ConversationTurn::CAP ): array {
		$conn = $this->work->connection_id();
		$last = end( $items );
		if ( false === $last || ! $thread->accepts_bot_reply( $thread->generation, $thread->version ) ) {
			throw new RuntimeException( 'invalid_turn' );
		}
		$first = $this->db->get_var( $this->db->prepare( "SELECT MIN(received_at) FROM `{$this->events}` WHERE thread_id=%s AND kind='message.text' AND state='processed' AND result_ref IS NULL", $thread->id ) );
		$due   = ConversationTurn::due( $this->clock->now(), is_string( $first ) && '' !== $first ? new DateTimeImmutable( $first, new DateTimeZone( 'UTC' ) ) : null, $wait, $cap );
		$job   = self::uuid();
		$moved = $this->db->prepare( "UPDATE `{$this->jobs}` SET state='cancelled',last_reason='superseded' WHERE thread_id=%s AND kind='assistant.turn' AND state='pending' AND CONNECTION_ID()={$conn}", $thread->id );
		$put   = $this->db->prepare(
			"INSERT INTO `{$this->jobs}` (id,dedupe_key,thread_id,kind,ref_id,generation,version,state,due_at,created_at)
			SELECT %s,UNHEX(%s),thread_id,'assistant.turn',id,%d,%d,'pending',%s,UTC_TIMESTAMP(6) FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) AND thread_id=%s AND CONNECTION_ID()={$conn}",
			$job,
			hash( 'sha256', 'turn:' . $thread->id . ':' . $thread->version ),
			$thread->generation,
			$thread->version,
			$due->format( 'Y-m-d H:i:s.u' ),
			$this->channel_key( $last ),
			$thread->id
		);
		if ( false === $this->db->query( $moved ) || 1 !== $this->db->query( $put ) ) {
			throw new RuntimeException( 'turn_write_failed' );
		}
		return array(
			'job' => $job,
			'due' => $due,
		);
	}

	/**
	 * Decide si un mensaje que `EventStore::fresh` rechazó por llegar fuera de orden aún cuenta para el turno.
	 *
	 * Uno dentro de la ventana de la ráfaga se acepta (su hora no se retrocede en el hilo). Uno viejo se marca `stale` para que no se
	 * mezcle después con un turno nuevo.
	 *
	 * @param Conversation $thread Hilo del remitente.
	 * @param ChannelEvent $item   Entrada ya asociada al hilo.
	 */
	public function late( Conversation $thread, ChannelEvent $item ): bool {
		$conn = $this->work->connection_id();
		$row  = $this->db->get_row( $this->db->prepare( "SELECT CAST(last_inbound_at AS CHAR) AS last_at,CAST(resolved_at AS CHAR) AS resolved FROM `{$this->threads}` WHERE id=%s AND team_id=%d", $thread->id, $thread->team_id ), ARRAY_A );
		if ( is_array( $row ) && ConversationTurn::is_late( self::moment( $row['last_at'] ?? null ), $item->event->occurred_at, self::moment( $row['resolved'] ?? null ) ) ) {
			return true;
		}
		$this->db->query( $this->db->prepare( "UPDATE `{$this->events}` SET result_ref='stale' WHERE dedupe_key=UNHEX(%s) AND result_ref IS NULL AND CONNECTION_ID()={$conn}", $this->channel_key( $item ) ) );
		return false;
	}

	/**
	 * Cierra lo que quedó sin responder cuando el hilo deja de ser del bot (espera, asesora, resolución o riesgo): ese texto es de
	 * la persona, no de un turno futuro. Dentro de la transacción de ingreso.
	 *
	 * @param string            $thread_id Hilo.
	 * @param ChannelEvent|null $keep      Entrada que sí puede abrir el siguiente turno (la que reabre un hilo resuelto).
	 */
	public function close( string $thread_id, ?ChannelEvent $keep = null ): void {
		$conn = $this->work->connection_id();
		$only = null === $keep ? '' : $this->db->prepare( ' AND dedupe_key<>UNHEX(%s)', $this->channel_key( $keep ) );
		$this->db->query( $this->db->prepare( "UPDATE `{$this->events}` SET result_ref='skipped' WHERE thread_id=%s AND kind='message.text' AND result_ref IS NULL AND CONNECTION_ID()={$conn}", $thread_id ) . $only );
	}

	/**
	 * Mensajes sin contestar del hilo, ya ordenados y unidos.
	 *
	 * @param string $thread_id Hilo.
	 * @return array{text:string,ids:list<string>,skipped:list<string>,last:string,interrupted:bool,dropped:int}|null Nulo si no queda nada por contestar.
	 * @throws RuntimeException Si no se puede leer.
	 */
	public function burst( string $thread_id ): ?array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT id,HEX(dedupe_key) AS k,payload_cipher,CAST(COALESCE(occurred_at,received_at) AS CHAR) AS at FROM `{$this->events}` WHERE thread_id=%s AND kind='message.text' AND state='processed' AND result_ref IS NULL ORDER BY received_at,id LIMIT 200",
				$thread_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'turn_read_failed' );
		}
		if ( array() === $rows ) {
			return null;
		}
		$lines = array();
		foreach ( $rows as $index => $row ) {
			if ( ! isset( $row['payload_cipher'] ) ) {
				continue;
			}
			$plain   = $this->encryption->decrypt( (string) $row['payload_cipher'], 'event:' . strtolower( (string) $row['k'] ) );
			$lines[] = array(
				'id'      => (string) $row['id'],
				'text'    => ( $this->open )( $plain, (string) $row['at'] ),
				'at'      => new DateTimeImmutable( (string) $row['at'], new DateTimeZone( 'UTC' ) ),
				'arrival' => $index,
			);
		}
		return array() === $lines ? null : ConversationTurn::fold( $lines );
	}

	/**
	 * Marca los mensajes que cubre la respuesta, dentro de su misma transacción y bajo un bloqueo por hilo.
	 *
	 * Si otro trabajador ya los cubrió, lanza y la transacción se revierte antes de escribir la respuesta.
	 *
	 * @param string       $thread_id Hilo.
	 * @param list<string> $ids       Eventos cubiertos.
	 * @param string       $token     Trabajo que responde.
	 * @throws RuntimeException `turn_already_covered` si alguno ya tenía respuesta.
	 */
	public function cover( string $thread_id, array $ids, string $token ): void {
		if ( array() === $ids ) {
			return;
		}
		$conn = $this->work->connection_id();
		$this->work->lock( 'turn:' . $thread_id );
		$marks = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$sql   = $this->db->prepare( "UPDATE `{$this->events}` SET result_ref=%s WHERE thread_id=%s AND kind='message.text' AND result_ref IS NULL AND CONNECTION_ID()={$conn} AND id IN ({$marks})", $token, $thread_id, ...$ids );
		if ( count( $ids ) !== $this->db->query( $sql ) ) {
			throw new RuntimeException( 'turn_already_covered' );
		}
	}

	/**
	 * Marca sin respuesta los mensajes de un turno invalidado (baja, toma humana, apagado), para que no reaparezcan.
	 *
	 * @param string       $thread_id Hilo.
	 * @param list<string> $ids       Eventos.
	 * @param string       $mark      `skipped` o el trabajo que ya respondió.
	 */
	public function release( string $thread_id, array $ids, string $mark = 'skipped' ): void {
		if ( array() === $ids ) {
			return;
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$this->db->query( $this->db->prepare( "UPDATE `{$this->events}` SET result_ref=%s WHERE thread_id=%s AND kind='message.text' AND result_ref IS NULL AND id IN ({$marks})", $mark, $thread_id, ...$ids ) );
	}

	/**
	 * Clave de deduplicación del hecho, igual que la de la recepción.
	 *
	 * @param ChannelEvent $item Entrada autenticada.
	 */
	private function channel_key( ChannelEvent $item ): string {
		$event = $item->event;
		$parts = array( $event->channel, $event->account, $event->event_id, $item->kind );
		$text  = '';
		foreach ( $parts as $part ) {
			$text .= pack( 'N', strlen( $part ) ) . $part;
		}
		return bin2hex( $this->encryption->fingerprint( $text, 'event_key' ) );
	}

	/**
	 * Convierte una marca de la base en fecha UTC.
	 *
	 * @param mixed $value Valor leído.
	 */
	private static function moment( mixed $value ): ?DateTimeImmutable {
		return is_string( $value ) && '' !== $value ? new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) ) : null;
	}

	/**
	 * Genera un UUID aleatorio de versión 4.
	 *
	 * @throws \Random\RandomException Si falla la fuente aleatoria.
	 */
	private static function uuid(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 15 ) | 64 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 63 ) | 128 );
		$hex      = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
	}
}
