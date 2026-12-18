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
	 * Registra únicamente el último texto del autor esperado bajo la transacción activa.
	 *
	 * @param Conversation $thread Hilo actualizado.
	 * @param string       $author Autor interno esperado.
	 * @throws RuntimeException Si no hay una respuesta pendiente de esa revisión.
	 */
	private function queue( Conversation $thread, string $author ): void {
		$prefix     = $this->db->prefix . 'bsc_chat_';
		$connection = $this->work->connection_id();
		$hex        = bin2hex( random_bytes( 16 ) );
		$id         = substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
		$key        = hash( 'sha256', 'reply:' . $thread->id . ':' . $thread->sequence_no );
		$sql        = $this->db->prepare(
			"INSERT INTO `{$prefix}jobs` (id,dedupe_key,thread_id,kind,ref_id,generation,state,due_at,created_at)
			SELECT %s,UNHEX(%s),t.id,'message.send',m.id,t.generation,'pending',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
			FROM `{$prefix}messages` m JOIN `{$prefix}threads` t ON t.id=m.thread_id
			WHERE t.id=%s AND t.team_id=%d AND t.version=%d AND t.generation=%d AND m.sequence_no=%d
			AND m.author=%s AND m.kind='text' AND m.delivery='pending' AND CONNECTION_ID()={$connection}",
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
