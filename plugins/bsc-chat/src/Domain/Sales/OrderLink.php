<?php
/**
 * Vínculo entre un carrito del chat y el checkout de la tienda.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use InvalidArgumentException;

/**
 * Carrito y versión que una clienta aplicó en su sesión, más el intento de checkout que los usa.
 * No contiene precios, datos de envío ni de la persona: Woo calcula y valida eso.
 */
final readonly class OrderLink {
	public const MARK_CART    = '_bsc_chat_cart_id';
	public const MARK_VERSION = '_bsc_chat_cart_version';
	public const MARK_THREAD  = '_bsc_chat_thread_id';
	public const MARK_ATTEMPT = '_bsc_chat_attempt';

	/**
	 * Valida las referencias; un vínculo mal formado nunca llega a una consulta ni a una marca.
	 *
	 * @param string                                                                              $cart_id Carrito del chat.
	 * @param int                                                                                 $cart_version Versión cotizada que se aplicó.
	 * @param string                                                                              $thread_id Conversación.
	 * @param string                                                                              $link_id Enlace de compra aplicado, o vacío si viene de las marcas.
	 * @param string                                                                              $session Huella de la sesión de tienda (sha256 en hexadecimal).
	 * @param array<int,array{product_id:int,variation_id:?int,variant_key:?string,quantity:int}> $lines Líneas cotizadas, vacías si viene de las marcas.
	 * @param string                                                                              $attempt Identificador del intento de checkout, o vacío antes de reservar.
	 * @throws InvalidArgumentException Si alguna referencia no es válida.
	 */
	public function __construct(
		public string $cart_id,
		public int $cart_version,
		public string $thread_id,
		public string $link_id,
		public string $session,
		public array $lines = array(),
		public string $attempt = ''
	) {
		$ref = '/^[A-Za-z0-9-]{1,36}$/D';
		if ( 1 !== preg_match( $ref, $cart_id ) || $cart_version < 1 || 1 !== preg_match( $ref, $thread_id )
			|| ( '' !== $link_id && 1 !== preg_match( $ref, $link_id ) ) || ( '' !== $attempt && 1 !== preg_match( $ref, $attempt ) )
			|| 1 !== preg_match( '/^[0-9a-f]{64}$/D', $session ) || ! array_is_list( $lines ) ) {
			throw new InvalidArgumentException( 'invalid_order_link' );
		}
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) || ( $line['product_id'] ?? 0 ) < 1 || ( $line['quantity'] ?? 0 ) < 1 ) {
				throw new InvalidArgumentException( 'invalid_order_link' );
			}
		}
	}

	/**
	 * Mismo vínculo con el intento indicado.
	 *
	 * @param string $attempt Identificador del intento.
	 */
	public function attempt( string $attempt ): self {
		return new self( $this->cart_id, $this->cart_version, $this->thread_id, $this->link_id, $this->session, $this->lines, $attempt );
	}

	/**
	 * Huella que identifica al dueño del intento: la sesión y el intento juntos. Dos peticiones de la misma
	 * sesión tienen huellas distintas, así que una no puede liberar ni confirmar el intento de la otra.
	 */
	public function owner(): string {
		return hash( 'sha256', 'bsc-chat-attempt|' . $this->session . '|' . $this->attempt );
	}

	/**
	 * Indica si ambos vínculos hablan del mismo checkout: un carrito y una versión.
	 *
	 * @param OrderLink $other Otro vínculo.
	 */
	public function same_checkout( OrderLink $other ): bool {
		return $this->cart_id === $other->cart_id && $this->cart_version === $other->cart_version;
	}

	/**
	 * Comprueba que el carrito de la tienda aún contiene lo cotizado. Puede contener más (carrito combinado),
	 * nunca menos de una línea cotizada.
	 *
	 * @param array<int,array{product_id:int,variation_id:?int,variant_key:?string,quantity:int}> $store_lines Líneas del carrito de la tienda.
	 */
	public function is_covered_by( array $store_lines ): bool {
		if ( array() === $this->lines ) {
			return true;
		}
		$held = array();
		foreach ( $store_lines as $row ) {
			$key          = self::key( $row );
			$held[ $key ] = ( $held[ $key ] ?? 0 ) + (int) $row['quantity'];
		}
		foreach ( $this->lines as $line ) {
			if ( ( $held[ self::key( $line ) ] ?? 0 ) < $line['quantity'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Clave de producto, variación y variante.
	 *
	 * @param array{product_id:int,variation_id:?int,variant_key:?string,quantity:int} $row Línea.
	 */
	private static function key( array $row ): string {
		return (int) $row['product_id'] . ':' . ( $row['variation_id'] ?? '' ) . ':' . ( $row['variant_key'] ?? '' );
	}
}
