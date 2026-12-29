<?php
/**
 * Tarjetas de producto en las respuestas del chat web (CX09).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Web;

use BSC\Chat\Domain\Inbox\RichMessage;
use BSC\Chat\Ports\Catalog;
use Closure;
use Throwable;

/**
 * Convierte el marcador cerrado `[[producto:ID]]` o `[[producto:ID:VARIACION]]` de una respuesta en una tarjeta.
 *
 * Quien redacta la respuesta (la IA o una asesora) solo aporta identificadores. El nombre, el precio, la disponibilidad, la
 * dirección y la imagen salen del catálogo en el momento de leer: un identificador que no existe, no está publicado, no es
 * visible o está agotado no produce tarjeta, y el marcador nunca llega a la visitante. Solo se pinta una tarjeta por
 * respuesta (la primera válida). Si no hay catálogo conectado, los marcadores se quitan y el texto sigue igual.
 *
 * La tarjeta pasa por `RichMessage`, que rechaza marcado, enlaces ajenos e imágenes ajenas. El mensaje lleva además el texto
 * equivalente completo (`text`) para un widget que no cargue `widget-cards.js`.
 */
final class ProductCards {
	/** Marcador cerrado: solo dígitos. */
	private const MARKER = '/\[\[producto:([1-9][0-9]{0,9})(?::([1-9][0-9]{0,9}))?\]\]/';

	/** Pregunta de una tarjeta cuando la respuesta no trae más texto. */
	private const LEAD = 'Te muestro este producto.';

	/**
	 * Conecta el catálogo y la fuente de imágenes.
	 *
	 * @param Catalog      $catalog Oferta vigente (publicada, visible y con stock).
	 * @param Closure      $media   `fn(int $product_id): array{image:?string,alt:?string}` con la imagen del producto, o vacío.
	 * @param list<string> $hosts   Hosts propios en minúsculas.
	 * @phpstan-param Closure(int):array{image:?string,alt:?string} $media
	 */
	public function __construct( private readonly Catalog $catalog, private readonly Closure $media, private readonly array $hosts ) {}

	/**
	 * Marcador de un producto, para quien redacta la respuesta.
	 *
	 * @param int      $product_id   Producto o producto padre.
	 * @param int|null $variation_id Variación exacta, si el producto la exige.
	 */
	public static function marker( int $product_id, ?int $variation_id = null ): string {
		return '[[producto:' . $product_id . ( null === $variation_id ? '' : ':' . $variation_id ) . ']]';
	}

	/**
	 * Quita los marcadores de un texto y ordena los espacios.
	 *
	 * @param string $text Texto de la respuesta.
	 */
	public static function strip( string $text ): string {
		$clean = preg_replace( self::MARKER, '', $text );
		$clean = preg_replace( "/[ \t]+\n/", "\n", (string) $clean );
		$clean = preg_replace( "/\n{3,}/", "\n\n", (string) $clean );
		return trim( (string) $clean );
	}

	/**
	 * Devuelve la respuesta sin marcadores y, si algún identificador es válido, con su tarjeta en `rich`.
	 *
	 * @param array{seq:int,text:string,at:int} $reply Respuesta de la bandeja.
	 * @return array<string,mixed> La misma respuesta; `text` es el texto equivalente y `rich` el mensaje con tarjeta.
	 */
	public function decorate( array $reply ): array {
		$text  = $reply['text'];
		$clean = self::strip( $text );
		$reply['text'] = $clean;
		if ( false === preg_match_all( self::MARKER, $text, $found, PREG_SET_ORDER ) || array() === $found ) {
			return $reply;
		}
		$question = '' === $clean ? self::LEAD : $clean;
		foreach ( $found as $match ) {
			try {
				$offer = $this->catalog->find( (int) $match[1], isset( $match[2] ) ? (int) $match[2] : null );
				if ( null === $offer || ! $offer->available ) {
					continue;
				}
				$media   = ( $this->media )( $offer->product_id );
				$message = RichMessage::build( 'web', $question, RichMessage::card_from_offer( $offer, $media['image'] ?? null ), array(), $this->hosts );
			} catch ( Throwable $error ) {
				continue;
			}
			$card = $message->card;
			if ( null === $card ) {
				continue;
			}
			$out = array(
				'name'       => $card['name'],
				'price'      => $card['available'] ? $card['price'] : null,
				'available'  => $card['available'],
				'url'        => $card['url'],
				'image'      => $card['image'],
				'product_id' => $offer->product_id,
			);
			if ( null !== $offer->variation_id ) {
				$out['variation_id'] = $offer->variation_id;
			}
			if ( null !== $offer->variant_key ) {
				$out['variant_key'] = $offer->variant_key;
				$out['variant']     = $offer->variant_key;
			}
			$alt = $media['alt'] ?? null;
			if ( is_string( $alt ) && '' !== trim( $alt ) && mb_strlen( $alt, 'UTF-8' ) <= 125 && 1 !== preg_match( '/[<>\p{C}]/u', $alt ) ) {
				$out['alt'] = trim( $alt );
			}
			$reply['text'] = $message->to_text();
			$reply['rich'] = array(
				'type'     => 'rich',
				'text'     => $message->to_text(),
				'question' => $message->text,
				'card'     => $out,
				'replies'  => array(),
			);
			return $reply;
		}
		return $reply;
	}
}
