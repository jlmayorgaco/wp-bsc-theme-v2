<?php
/**
 * Mensaje enriquecido neutro de canal.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use InvalidArgumentException;

/**
 * Una pregunta, una tarjeta de producto opcional y hasta tres respuestas rápidas cerradas.
 *
 * Los límites son los comunes a WhatsApp e Instagram: 3 respuestas y 20 caracteres por título. Cada canal los
 * codifica en `InteractiveCodec`. El precio y la disponibilidad llegan de la oferta de catálogo (CAT03) en el momento
 * de construir el mensaje, nunca de texto redactado. Los enlaces e imágenes solo pueden ser del dominio propio.
 */
final readonly class RichMessage {
	public const MAX_REPLIES = 3;
	public const MAX_TITLE   = 20;
	public const MAX_TEXT    = 500;
	public const MAX_NAME    = 80;
	public const MAX_URL     = 500;

	/**
	 * Construye un mensaje ya validado; usar `build()`.
	 *
	 * @param string                                                                        $ref     Referencia opaca del mensaje emitido.
	 * @param string                                                                        $text    Pregunta o texto principal.
	 * @param array{name:string,price:?string,available:bool,url:string,image:?string}|null $card    Tarjeta de producto.
	 * @param list<array{key:string,title:string}>                                          $replies Respuestas rápidas cerradas.
	 */
	private function __construct(
		public string $ref,
		public string $text,
		public ?array $card,
		public array $replies
	) {}

	/**
	 * Valida y construye el mensaje. Rechaza en lugar de recortar o limpiar a medias.
	 *
	 * @param string                                                                       $ref       Referencia opaca de este mensaje (letras, números y `_.:-`, hasta 64).
	 * @param string                                                                       $text      Pregunta o texto principal, hasta 500 caracteres.
	 * @param array{name:string,price:?Money,available:bool,url:string,image:?string}|null $card      Tarjeta; ver `card_from_offer()`.
	 * @param list<array{key:string,title:string}>                                         $replies   Respuestas rápidas, hasta 3, de hasta 20 caracteres.
	 * @param array                                                                        $own_hosts Nombres de host propios, en minúsculas.
	 * @throws InvalidArgumentException Con `invalid_message`, `invalid_card` o `invalid_replies`.
	 */
	public static function build( string $ref, string $text, ?array $card, array $replies, array $own_hosts ): self {
		$hosts = array();
		foreach ( $own_hosts as $host ) {
			if ( is_string( $host ) && 1 === preg_match( '/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/D', $host ) ) {
				$hosts[] = $host;
			}
		}
		if ( array() === $hosts || 1 !== preg_match( '/^[A-Za-z0-9_.:-]{1,64}$/D', $ref ) ) {
			throw new InvalidArgumentException( 'invalid_message' );
		}
		$clean = self::clean( $text, self::MAX_TEXT );
		if ( null === $clean ) {
			throw new InvalidArgumentException( 'invalid_message' );
		}
		return new self( $ref, $clean, null === $card ? null : self::check_card( $card, $hosts ), self::check_replies( $replies ) );
	}

	/**
	 * Arma los datos de tarjeta desde una oferta de catálogo, con precio y disponibilidad del momento.
	 *
	 * @param ProductOffer $offer Oferta de CAT03.
	 * @param string|null  $image URL de la imagen del producto, si la hay.
	 * @return array{name:string,price:?Money,available:bool,url:string,image:?string}
	 */
	public static function card_from_offer( ProductOffer $offer, ?string $image ): array {
		return array(
			'name'      => $offer->label,
			'price'     => $offer->price,
			'available' => $offer->available,
			'url'       => $offer->url,
			'image'     => $image,
		);
	}

	/**
	 * Identificador que viaja en el botón: solo este mensaje puede emitirlo y recibirlo.
	 *
	 * @param string $key Clave cerrada de la respuesta.
	 */
	public function wire_id( string $key ): string {
		return 'rm:' . $this->ref . ':' . $key;
	}

	/**
	 * Respuestas rápidas con su identificador de transporte.
	 *
	 * @return list<array{id:string,title:string}>
	 */
	public function wire_replies(): array {
		$out = array();
		foreach ( $this->replies as $reply ) {
			$out[] = array(
				'id'    => $this->wire_id( $reply['key'] ),
				'title' => $reply['title'],
			);
		}
		return $out;
	}

	/**
	 * Valida un identificador recibido. Devuelve la clave cerrada o null; nunca interpreta texto libre.
	 *
	 * @param string $wire_id Identificador recibido del canal.
	 */
	public function resolve( string $wire_id ): ?string {
		if ( strlen( $wire_id ) > 256 ) {
			return null;
		}
		foreach ( $this->replies as $reply ) {
			if ( hash_equals( $this->wire_id( $reply['key'] ), $wire_id ) ) {
				return $reply['key'];
			}
		}
		return null;
	}

	/**
	 * Línea de precio o estado de la tarjeta.
	 */
	public function status_label(): string {
		if ( null === $this->card ) {
			return '';
		}
		if ( ! $this->card['available'] ) {
			return 'Agotado';
		}
		return $this->card['price'] ?? 'Precio por confirmar';
	}

	/**
	 * Texto equivalente para canales sin formato interactivo. Las opciones se listan como información: lo que
	 * la clienta escriba entra por el flujo normal de mensajes, no se trata como una respuesta rápida.
	 */
	public function to_text(): string {
		$lines = array( $this->text );
		if ( null !== $this->card ) {
			$lines[] = $this->card['name'] . ' — ' . $this->status_label();
			$lines[] = $this->card['url'];
		}
		if ( array() !== $this->replies ) {
			$lines[] = 'Opciones: ' . implode( ' · ', array_column( $this->replies, 'title' ) );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Texto de una sola línea sin marcado, control ni formato.
	 *
	 * @param string $value Texto recibido.
	 * @param int    $max   Máximo de caracteres.
	 * @return string|null Texto recortado de espacios, o null si no cumple.
	 */
	private static function clean( string $value, int $max ): ?string {
		// El control se mira antes de recortar: trim() también quitaría un NUL o un salto al borde.
		if ( 1 !== preg_match( '//u', $value ) || 1 === preg_match( '/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $value ) ) {
			return null;
		}
		$value = trim( $value, ' ' );
		if ( '' === $value || mb_strlen( $value, 'UTF-8' ) > $max
			|| 1 === preg_match( '/<[A-Za-z\/!?]/', $value ) || str_contains( $value, '[[' ) || str_contains( $value, '{{' ) ) {
			return null;
		}
		return $value;
	}

	/**
	 * Valida la tarjeta. La imagen ajena se descarta; el enlace ajeno invalida la tarjeta.
	 *
	 * @param array<string,mixed> $card  Datos de tarjeta.
	 * @param array               $hosts Hosts propios.
	 * @return array{name:string,price:?string,available:bool,url:string,image:?string}
	 * @throws InvalidArgumentException Con `invalid_card`.
	 */
	private static function check_card( array $card, array $hosts ): array {
		$keys = array( 'name', 'price', 'available', 'url', 'image' );
		if ( count( $card ) !== count( $keys ) || array_diff( $keys, array_keys( $card ) ) ) {
			throw new InvalidArgumentException( 'invalid_card' );
		}
		$name  = is_string( $card['name'] ) ? self::clean( $card['name'], self::MAX_NAME ) : null;
		$price = $card['price'];
		$url   = is_string( $card['url'] ) && self::is_own( $card['url'], $hosts, false ) ? $card['url'] : null;
		if ( null === $name || null === $url || ! is_bool( $card['available'] ) || ( null !== $price && ! $price instanceof Money ) ) {
			throw new InvalidArgumentException( 'invalid_card' );
		}
		$image = is_string( $card['image'] ) && self::is_own( $card['image'], $hosts, true ) ? $card['image'] : null;
		return array(
			'name'      => $name,
			'price'     => null === $price ? null : self::format( $price ),
			'available' => $card['available'],
			'url'       => $url,
			'image'     => $image,
		);
	}

	/**
	 * Precio en pesos con el mismo formato de CAT03.
	 *
	 * @param Money $money Importe en unidades menores.
	 */
	private static function format( Money $money ): string {
		$text     = '$' . number_format( intdiv( $money->cents, 100 ), 0, ',', '.' );
		$fraction = $money->cents % 100;
		return 0 === $fraction ? $text : $text . ',' . str_pad( (string) $fraction, 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Comprueba que la URL es https, sin credenciales, puerto ni fragmento, y de un host propio.
	 *
	 * @param string $url   URL candidata.
	 * @param array  $hosts Hosts propios.
	 * @param bool   $image Si debe ser una imagen jpg o png.
	 */
	private static function is_own( string $url, array $hosts, bool $image ): bool {
		if ( strlen( $url ) > self::MAX_URL
			|| 1 !== preg_match( '#^https://([A-Za-z0-9.-]{1,253})(/[A-Za-z0-9._~%/+@:,;=!$&\'()*-]*)?(\?[A-Za-z0-9._~%/+@:,;=!$&\'()*?-]*)?$#D', $url, $parts ) ) {
			return false;
		}
		if ( ! in_array( strtolower( $parts[1] ), $hosts, true ) ) {
			return false;
		}
		return ! $image || 1 === preg_match( '/\.(jpe?g|png)$/iD', $parts[2] ?? '' );
	}

	/**
	 * Valida las respuestas rápidas cerradas.
	 *
	 * @param array<array-key,mixed> $replies Respuestas candidatas.
	 * @return list<array{key:string,title:string}>
	 * @throws InvalidArgumentException Con `invalid_replies`.
	 */
	private static function check_replies( array $replies ): array {
		if ( count( $replies ) > self::MAX_REPLIES || ! array_is_list( $replies ) ) {
			throw new InvalidArgumentException( 'invalid_replies' );
		}
		$out  = array();
		$seen = array();
		foreach ( $replies as $reply ) {
			$key   = is_array( $reply ) && is_string( $reply['key'] ?? null ) ? $reply['key'] : '';
			$title = is_array( $reply ) && is_string( $reply['title'] ?? null ) ? self::clean( $reply['title'], self::MAX_TITLE ) : null;
			if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,23}$/D', $key ) || null === $title || isset( $seen[ $key ] ) ) {
				throw new InvalidArgumentException( 'invalid_replies' );
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'key'   => $key,
				'title' => $title,
			);
		}
		return $out;
	}
}
