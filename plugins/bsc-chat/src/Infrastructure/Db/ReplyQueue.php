<?php
/**
 * Intención duradera de entrega de una respuesta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Domain\Inbox\Conversation;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Inserta el trabajo dentro de la transacción que guardó el mensaje. */
final class ReplyQueue {
	/**
	 * Usa la conexión de la transacción del mensaje.
	 *
	 * @param wpdb       $db Conexión compartida.
	 * @param UnitOfWork $work Transacción compartida.
	 * @throws InvalidArgumentException Si el prefijo o la conexión son inválidos.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $db->prefix )
			|| strlen( $db->prefix . 'bsc_chat_messages' ) > 64 ) {
			throw new InvalidArgumentException( 'invalid_queue_connection' );
		}
	}

	/**
	 * Referencia solo un mensaje externo pendiente de la revisión confirmada.
	 *
	 * @param Conversation $thread Hilo devuelto por append.
	 * @throws RuntimeException Si no se pudo insertar la intención.
	 */
	public function enqueue( Conversation $thread ): void {
		$this->queue( $thread, 'agent' );
	}

	/**
	 * Registra un texto del bot con las mismas garantías que una respuesta humana.
	 *
	 * @param Conversation $thread Hilo tras guardar el texto.
	 */
	public function enqueue_bot( Conversation $thread ): void {
		$this->queue( $thread, 'bot' );
	}

	/**
	 * Registra la cortesía del bot tras un traspaso, ligada al evento entrante ya procesado.
	 *
	 * El hilo debe estar en espera con la revisión y la generación nuevas. El mensaje queda
	 * asociado al evento una sola vez, así que no puede haber dos cortesías por el mismo evento.
	 *
	 * @param Conversation $thread Hilo en espera tras guardar el texto y el traspaso.
	 * @param string       $event_id Evento entrante procesado del mismo hilo.
	 * @throws InvalidArgumentException Si el evento no tiene forma de identificador.
	 */
	public function enqueue_courtesy( Conversation $thread, string $event_id ): void {
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{36}$/D', $event_id ) ) {
			throw new InvalidArgumentException( 'invalid_event' );
		}
		$this->queue( $thread, 'bot', $event_id );
	}

	/**
	 * Registra la solicitud de calificación de un hilo resuelto.
	 *
	 * La clave de deduplicación depende solo del hilo: el índice único de la cola impide una segunda
	 * solicitud aunque dos conexiones compitan. Una repetición falla con reply_enqueue_failed.
	 *
	 * @param Conversation $thread Hilo resuelto tras guardar el texto del bot.
	 * @throws RuntimeException Si el hilo no está resuelto o ya tiene solicitud.
	 */
	public function enqueue_rating( Conversation $thread ): void {
		$this->queue( $thread, 'bot', null, true );
	}

	/**
	 * Indica si el hilo ya tiene su solicitud de calificación.
	 *
	 * @param Conversation $thread Hilo consultado.
	 * @return bool Si existe el trabajo único de calificación.
	 */
	public function has_rating( Conversation $thread ): bool {
		$key = hash( 'sha256', 'rating:' . $thread->id );
		return null !== $this->db->get_var( $this->db->prepare( "SELECT id FROM `{$this->db->prefix}bsc_chat_jobs` WHERE dedupe_key=UNHEX(%s) LIMIT 1", $key ) );
	}

	/**
	 * Registra únicamente el último texto del autor esperado bajo la transacción activa.
	 *
	 * @param Conversation $thread Hilo actualizado.
	 * @param string       $author Autor interno esperado.
	 * @param string|null  $event_id Evento entrante al que se liga una cortesía; nulo para una respuesta normal.
	 * @param bool         $rating Si es la solicitud de calificación de un hilo resuelto.
	 * @throws RuntimeException Si no hay una respuesta pendiente de esa revisión.
	 */
	private function queue( Conversation $thread, string $author, ?string $event_id = null, bool $rating = false ): void {
		$prefix     = $this->db->prefix . 'bsc_chat_';
		$connection = $this->work->connection_id();
		$hex        = bin2hex( random_bytes( 16 ) );
		$id         = substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
		$courtesy   = null !== $event_id;
		$key        = $rating ? hash( 'sha256', 'rating:' . $thread->id ) : hash( 'sha256', ( $courtesy ? 'courtesy:' : 'reply:' ) . $thread->id . ':' . $thread->sequence_no );
		$state_sql  = $rating ? " AND t.state='resolved'" : '';
		if ( $courtesy ) {
			// El evento debe existir, estar procesado y pertenecer al mismo hilo; el mensaje se liga una sola vez.
			$link = $this->db->prepare(
				"UPDATE `{$prefix}messages` m JOIN `{$prefix}threads` t ON t.id=m.thread_id
				SET m.event_id=%s
				WHERE t.id=%s AND t.team_id=%d AND t.version=%d AND t.generation=%d AND t.state='waiting' AND m.sequence_no=%d
				AND m.author='bot' AND m.kind='text' AND m.delivery='pending' AND m.event_id IS NULL
				AND EXISTS (SELECT 1 FROM `{$prefix}events` e WHERE e.id=%s AND e.thread_id=t.id AND e.state='processed')
				AND CONNECTION_ID()={$connection}",
				(string) $event_id,
				$thread->id,
				$thread->team_id,
				$thread->version,
				$thread->generation,
				$thread->sequence_no,
				(string) $event_id
			);
			if ( 1 !== $this->db->query( $link ) ) {
				throw new RuntimeException( 'reply_enqueue_failed' );
			}
		}
		$purpose = $courtesy || $rating ? ',purpose' : '';
		$kind = 'bot' === $author && ! $courtesy && ! $rating ? "m.kind IN ('text','link')" : "m.kind='text'";
		$value   = $courtesy ? ",'courtesy'" : ( $rating ? ",'rating'" : '' );
		$sql     = $this->db->prepare(
			"INSERT INTO `{$prefix}jobs` (id,dedupe_key,thread_id,kind{$purpose},ref_id,generation,state,due_at,created_at)
			SELECT %s,UNHEX(%s),t.id,'message.send'{$value},m.id,t.generation,'pending',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
			FROM `{$prefix}messages` m JOIN `{$prefix}threads` t ON t.id=m.thread_id
			WHERE t.id=%s AND t.team_id=%d AND t.version=%d AND t.generation=%d AND m.sequence_no=%d
			AND m.author=%s AND {$kind} AND m.delivery='pending'{$state_sql} AND CONNECTION_ID()={$connection}",
			$id,
			$key,
			$thread->id,
			$thread->team_id,
			$thread->version,
			$thread->generation,
			$thread->sequence_no,
			$author
		);
		if ( 1 !== $this->db->query( $sql ) ) {
			throw new RuntimeException( 'reply_enqueue_failed' );
		}
	}
}
