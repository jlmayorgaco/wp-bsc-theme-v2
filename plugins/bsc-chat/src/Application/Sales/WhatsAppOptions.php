<?php
/** Referencias a opciones entregadas en este hilo de WhatsApp. */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\ProductOffer;

final class WhatsAppOptions {
	private const PREFIX = 'Opciones WA · ';

	/** @param list<ProductOffer> $offers */
	public static function remember( Conversation $thread, array $offers, int $now ): string {
		$lines = array();
		foreach ( $offers as $offer ) {
			$lines[] = array_filter( array(
				'product_id' => $offer->product_id, 'variation_id' => $offer->variation_id,
				'variant_key' => $offer->variant_key, 'quantity' => 1, 'price' => $offer->price->cents,
			), static fn( $value ): bool => null !== $value );
		}
		return self::PREFIX . json_encode( array( $thread->generation, $now, $lines ), JSON_THROW_ON_ERROR );
	}

	/** Solo una lista entregada, reciente y sin otra respuesta del bot puede dar contexto. */
	private static function options( Conversation $thread, int $now, \Closure $history ): ?array {
		$prompt = false;
		foreach ( array_reverse( $history() ) as $message ) {
			if ( ! $prompt && 'customer' === $message->author && 'text' === $message->kind ) {
				continue;
			}
			if ( ! $prompt ) {
				if ( 'bot' !== $message->author || 'text' !== $message->kind || ! in_array( $message->delivery, array( Delivery::Sent, Delivery::Delivered, Delivery::Read ), true ) ) {
					return null;
				}
				$prompt = true;
				continue;
			}
			if ( 'system' !== $message->author || 'event' !== $message->kind || ! str_starts_with( $message->body, self::PREFIX ) ) {
				return null;
			}
			$data = json_decode( substr( $message->body, strlen( self::PREFIX ) ), true, 8 );
			if ( ! is_array( $data ) || count( $data ) !== 3 || $thread->generation !== $data[0] || ! is_int( $data[1] ) || $now < $data[1] || $now - $data[1] > 900 || ! is_array( $data[2] ) || ! array_is_list( $data[2] ) ) {
				return null;
			}
			return $data[2];
		}
		return null;
	}

	/**
	 * Reconoce únicamente frases completas. Una mezcla de preguntas, negaciones o
	 * instrucciones desconocidas queda fuera de esta ruta.
	 */
	public static function selection( Conversation $thread, ?Cart $cart, string $text, int $now, \Closure $history ): ?array {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) || mb_strlen( $text ) > 180 || preg_match( '/[?¿]/u', $text ) ) {
			return null;
		}
		$plain = strtr( mb_strtolower( trim( $text ), 'UTF-8' ), array( 'á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u' ) );
		$plain = trim( (string) preg_replace( '/\s+/u', ' ', $plain ), " .,!¡" );
		// Errores frecuentes en ordinales. La frase completa aún debe coincidir.
		$plain = (string) preg_replace(
			array( '/\bprimreo\b/', '/\bsegudno\b/', '/\bsegndo\b/', '/\btercreo\b/' ),
			array( 'primero', 'segundo', 'segundo', 'tercero' ),
			$plain
		);
		$plain = (string) preg_replace( '/^(?:dale|listo|bueno)[, ]+/', '', $plain );
		$plain = (string) preg_replace( '/\s+(?:por favor|porfa|gracias)$/', '', $plain );
		$remove = 1 === preg_match( '/^(?:mejor )?(?:quita|quitar|quitame|saca|sacame) /', $plain );
		if ( $remove ) {
			$plain = (string) preg_replace( '/^(?:mejor )?(?:quita|quitar|quitame|saca|sacame) /', '', $plain );
		}
		if ( ! $remove ) {
		if ( ! $remove ) {
			$plain = (string) preg_replace( '/^(?:quiero|dame|agrega|agregame|añade|anade|me llevo|prefiero) /', '', $plain );
		}
		}
		$plain = (string) preg_replace( '/ al carrito$/', '', $plain );
		$parts = array();
		foreach ( preg_split( '/\s+y\s+/', $plain ) ?: array() as $part ) {
			if ( ! preg_match( '/^(?:(un|uno|una|dos|tres|[1-9]) (?:del |de la )?)?(?:(?:el|la|opcion) )?(primer[oa]?|segund[oa]|tercer[oa]?|[123]|ese|esa|este|esta|mas barat(?:o|a|ico|ica)|mas economic[oa]|mas asequible)$/D', $part, $m ) || ( $remove && '' !== ( $m[1] ?? '' ) ) ) {
				return null;
			}
			$quantity = match ( $m[1] ?? '' ) {
				'', 'un', 'uno', 'una' => 1, 'dos' => 2, 'tres' => 3, default => (int) $m[1],
			};
			$parts[] = array( $quantity, $m[2] );
		}
		if ( ! $parts || count( $parts ) > BuildSelection::MAX_LINES ) {
			return null;
		}
		$lines = self::options( $thread, $now, $history );
		if ( null === $lines || ! $lines ) {
			return null;
		}
		$chosen = array();
		foreach ( $parts as [ $quantity, $ref ] ) {
			$index = null;
			if ( in_array( $ref, array( 'ese', 'esa', 'este', 'esta' ), true ) ) {
				$index = 1 === count( $lines ) ? 0 : null;
			} elseif ( str_starts_with( $ref, 'mas ' ) ) {
				$prices = array_column( $lines, 'price' );
				if ( count( $prices ) === count( $lines ) && $prices && 1 === count( array_keys( $prices, min( $prices ), true ) ) ) {
					$index = array_search( min( $prices ), $prices, true );
				}
			} else {
				$index = match ( $ref[0] ) { 'p', '1' => 0, 's', '2' => 1, 't', '3' => 2, default => null };
			}
			if ( null === $index || ! isset( $lines[ $index ] ) || ! is_array( $lines[ $index ] ) ) {
				return null;
			}
			$line = $lines[ $index ];
			unset( $line['price'] );
			$line['quantity'] = $quantity;
			$key = json_encode( array( $line['product_id'], $line['variation_id'] ?? null, $line['variant_key'] ?? null ), JSON_THROW_ON_ERROR );
			if ( isset( $chosen[ $key ] ) ) {
				$line['quantity'] += $chosen[ $key ]['quantity'];
			}
			if ( $line['quantity'] > CartLine::MAX_QUANTITY ) {
				return null;
			}
			$chosen[ $key ] = $line;
		}
		if ( $remove ) {
			if ( null === $cart || $cart->thread_id !== $thread->id || count( $cart->lines ) < 2 || 1 !== count( $parts )
				|| preg_match( '/^(?:un|uno|una|dos|tres|[1-9]) /', $plain ) ) {
				return null;
			}
			$target = reset( $chosen );
			$matches = array();
			foreach ( $cart->lines as $i => $line ) {
				$offer = $line->offer;
				if ( $offer->product_id === $target['product_id'] && $offer->variation_id === ( $target['variation_id'] ?? null ) && $offer->variant_key === ( $target['variant_key'] ?? null ) ) {
					$matches[] = 'l' . ( $i + 1 );
				}
			}
			return 1 === count( $matches ) ? array( 'remove' => $matches ) : null;
		}
		$chosen = array_values( $chosen );
		return null === $cart ? array( 'quote' => $chosen )
			: array( 'add' => $chosen, 'cart' => $cart->id, 'version' => $cart->version );
	}
}
