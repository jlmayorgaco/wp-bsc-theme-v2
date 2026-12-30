<?php
/**
 * Mensaje ordenado del hilo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

use InvalidArgumentException;

/** Mensaje del canal, evento del sistema o nota exclusiva del equipo. */
final readonly class Message {
	/**
	 * Construye un mensaje y valida su visibilidad.
	 *
	 * @param int      $sequence_no Posición en el hilo.
	 * @param string   $author      Autor del mensaje.
	 * @param string   $kind        Clase del contenido.
	 * @param string   $body        Contenido privado.
	 * @param Delivery $delivery    Estado de entrega.
	 * @param int|null $actor_id    Agente interno, cuando corresponda.
	 * @throws InvalidArgumentException Si los campos son incompatibles.
	 */
	public function __construct(
		public int $sequence_no,
		public string $author,
		public string $kind,
		public string $body,
		public Delivery $delivery,
		public ?int $actor_id = null
	) {
		if ( $sequence_no < 1 || '' === trim( $body ) || strlen( $body ) > 8000 || 1 !== preg_match( '/^.{1,2000}$/usD', $body )
			|| ! in_array( $author, array( 'agent', 'bot', 'customer', 'system' ), true )
			|| ! in_array( $kind, array( 'text', 'product', 'photo', 'note', 'event', 'link', 'template', 'unsupported' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_message' );
		}
		$private = in_array( $kind, array( 'note', 'event' ), true );
		if ( ( Delivery::Internal === $delivery ) !== $private
			|| ( 'note' === $kind && 'agent' !== $author )
			|| ( 'event' === $kind && 'system' !== $author )
			|| ( 'customer' === $author ) !== ( Delivery::Received === $delivery )
			|| ( null !== $actor_id && ( $actor_id < 1 || 'agent' !== $author ) ) ) {
			throw new InvalidArgumentException( 'invalid_message_visibility' );
		}
	}

	/**
	 * Indica si el mensaje solo pertenece al equipo.
	 */
	public function is_internal(): bool {
		return Delivery::Internal === $this->delivery;
	}

	/** Indica si el contenido pertenece al canal privado de notas. */
	public function is_note(): bool {
		return 'note' === $this->kind;
	}
}
