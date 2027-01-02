<?php
/**
 * Distingue la respuesta desde la aplicación del canal del eco de un envío propio.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

/**
 * El proveedor devuelve como «eco» todo lo que sale de la cuenta: lo nuestro y lo que alguien escribe en la aplicación. Solo no
 * detiene la automatización lo que se puede demostrar propio; lo demás la detiene, y si queda un envío sin resolver se dice.
 */
final class NativeEcho {
	/** Alguien respondió desde la aplicación del canal. */
	public const NATIVE = 'native_reply';

	/** Podría ser el eco de un envío sin resolver. No se adivina: también detiene. */
	public const UNVERIFIED = 'echo_unverified';

	/** Segundos, antes o después de la hora del eco, en que un enlace aceptado todavía explica una plantilla. */
	public const TEMPLATE_MARGIN = 300;

	/**
	 * Indica si el motivo de un hilo lo puso un eco.
	 *
	 * @param string|null $reason Motivo guardado.
	 */
	public static function is_reason( ?string $reason ): bool {
		return self::NATIVE === $reason || self::UNVERIFIED === $reason;
	}

	/**
	 * Decide el motivo de parada de un eco.
	 *
	 * @param bool                                                              $known El ID del eco ya es el de un mensaje guardado.
	 * @param string|null                                                       $text Texto del eco.
	 * @param string|null                                                       $attachment Tipo de adjunto del eco.
	 * @param list<array{author:string,kind:string,body:string,delivery:string}> $open Envíos del hilo sin ID de proveedor (saliendo o inciertos).
	 * @param bool                                                              $card Un enlace del bot, saliendo o recién aceptado, explica una plantilla.
	 * @return string|null Motivo, o null si el eco es propio o no lo escribió una persona.
	 */
	public static function reason( bool $known, #[\SensitiveParameter] ?string $text, ?string $attachment, #[\SensitiveParameter] array $open, bool $card = false ): ?string {
		if ( $known ) {
			return null;
		}
		// Nuestra tarjeta vuelve como plantilla y sin ID guardado, pero el tipo no prueba quién la envió.
		if ( 'template' === $attachment ) {
			return $card ? null : self::UNVERIFIED;
		}
		$unsure = false;
		foreach ( $open as $send ) {
			if ( null !== $text && self::same( $send, $text ) ) {
				// Solo un envío que está saliendo explica un ID que aún no se ha guardado.
				if ( 'in_flight' === $send['delivery'] ) {
					return null;
				}
				$unsure = true;
			}
			// Un enlace o una ficha salen con un texto distinto del guardado: no hay con qué compararlos.
			if ( 'text' !== $send['kind'] ) {
				$unsure = true;
			}
		}
		return $unsure ? self::UNVERIFIED : self::NATIVE;
	}

	/**
	 * Compara el texto del eco con el de un envío.
	 *
	 * @param array{author:string,kind:string,body:string,delivery:string} $send Envío propio.
	 * @param string                                                      $text Texto del eco.
	 */
	private static function same( #[\SensitiveParameter] array $send, #[\SensitiveParameter] string $text ): bool {
		$body = trim( $send['body'] );
		$text = trim( $text );
		if ( $body === $text ) {
			return true;
		}
		if ( 'bot' !== $send['author'] || ! str_contains( $body, 'https://' ) ) {
			return false;
		}
		// La tarjeta de producto manda primero el texto sin la URL y con los espacios compactados.
		$plain = static fn( string $value ): string => trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '~https?://\S+~u', ' ', $value ) ) );
		return '' !== $plain( $body ) && $plain( $body ) === $plain( $text );
	}
}
