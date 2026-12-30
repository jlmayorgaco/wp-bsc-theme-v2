<?php
/**
 * Evento de canal preparado para el registro cifrado.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Data;

use InvalidArgumentException;

/** Separa el sobre del proveedor del texto privado y de su propósito. */
final readonly class ChannelEvent {
	/**
	 * Rechaza combinaciones que podrían iniciar una venta desde un acuse o comentario.
	 *
	 * @param InboundEvent         $event        Identidad verificada por el adaptador.
	 * @param string               $kind         Tipo del hecho normalizado.
	 * @param string|null          $text         Texto de cliente, solo para almacenamiento cifrado.
	 * @param bool                 $opens_turn   Indica un mensaje privado apto para el turno.
	 * @param bool                 $needs_review Requiere atención interna.
	 * @param array<string,string> $metadata     Referencias externas de la lista del adaptador.
	 * @throws InvalidArgumentException Si el hecho no es válido.
	 */
	public function __construct(
		public InboundEvent $event,
		public string $kind,
		#[\SensitiveParameter] public ?string $text = null,
		public bool $opens_turn = false,
		public bool $needs_review = false,
		public array $metadata = array()
	) {
		if ( ! preg_match( '/^[a-z][a-z0-9_.-]{0,47}$/D', $kind )
			|| ( $opens_turn && ( 'message.text' !== $kind || $needs_review || '' === trim( $text ?? '' ) ) )
			|| ( null !== $text && ( strlen( $text ) > 32768 || ! preg_match( '//u', $text ) ) ) ) {
			throw new InvalidArgumentException( 'invalid_channel_event' );
		}
	}
}
