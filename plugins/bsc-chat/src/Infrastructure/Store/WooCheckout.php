<?php
/**
 * Carrito de WooCommerce para el canje de enlaces.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\CheckoutData;
use BSC\Chat\Ports\StoreCart;
use RuntimeException;
use Throwable;
use WC_Cart;

/**
 * Adaptador sobre WC()->cart. No crea pedidos, no cobra y no reserva stock.
 * Lee el envío que WooCommerce ya calculó con los campos obligatorios de la tienda; la dirección nunca sale de aquí.
 */
final class WooCheckout implements StoreCart, CheckoutData {
	private const MARKER  = 'bsc_chat_applied_links';
	private const PENDING = 'bsc_chat_pending_links';
	private const SHIPPED = 'bsc_chat_shipping_seen';
	public const HOLD     = '_bsc_chat_shipping_hold';
	public const RELEASE  = '_bsc_chat_shipping_release';

	/** El descuento y sus restricciones los decide WooCommerce en la sesión de la compradora. */
	public function apply_coupon( #[\SensitiveParameter] string $code ): bool {
		if ( ! function_exists( 'wc_coupons_enabled' ) || ! wc_coupons_enabled() || strlen( $code ) > 96
			|| 1 !== preg_match( '/^[\p{L}\p{N}._-]{1,64}$/uD', $code ) ) {
			return false;
		}
		$cart = $this->cart();
		$code = wc_format_coupon_code( $code );
		if ( $cart->has_discount( $code ) ) {
			return true;
		}
		// Un cupón de uso individual podría retirar otro descuento sin consentimiento.
		$coupon = new \WC_Coupon( $code );
		if ( ! $coupon->get_id() || ! wc_is_same_coupon( $coupon->get_code(), $code )
			|| ( $coupon->get_individual_use() && array() !== $cart->get_applied_coupons() ) || ! $cart->apply_coupon( $code ) ) {
			return false;
		}
		$cart->calculate_totals();
		return $cart->has_discount( $code );
	}

	/**
	 * Obtiene el carrito vivo o falla de forma cerrada.
	 *
	 * @throws RuntimeException Si WooCommerce no inicializó carrito y sesión.
	 */
	private function cart(): WC_Cart {
		if ( ! function_exists( 'WC' ) || ! WC()->cart instanceof WC_Cart || null === WC()->session ) {
			throw new RuntimeException( 'store_unavailable' );
		}
		return WC()->cart;
	}

	/**
	 * Fuerza una cookie de sesión también para invitados y devuelve su identificador.
	 */
	public function session_key(): string {
		$this->cart();
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		return (string) WC()->session->get_customer_id();
	}

	/**
	 * Líneas actuales del carrito de la tienda.
	 *
	 * @return array<int,array{product_id:int,variation_id:?int,variant_key:?string,quantity:int,label:string}>
	 */
	public function lines(): array {
		$out = array();
		foreach ( $this->cart()->get_cart() as $item ) {
			$variation = (int) ( $item['variation_id'] ?? 0 );
			$key       = (string) ( $item['bsc_product_variant_key'] ?? '' );
			$out[]     = array(
				'product_id'   => (int) $item['product_id'],
				'variation_id' => $variation > 0 ? $variation : null,
				'variant_key'  => '' !== $key ? $key : null,
				'quantity'     => (int) $item['quantity'],
				'label'        => isset( $item['data'] ) && is_object( $item['data'] ) ? (string) $item['data']->get_name() : '',
			);
		}
		return $out;
	}

	/**
	 * Delega en las reglas de stock de WooCommerce y del inventario matriz de BSC.
	 *
	 * @param ProductOffer $offer Oferta vigente.
	 * @param int          $quantity Cantidad total.
	 */
	public function can_buy( ProductOffer $offer, int $quantity ): bool {
		$product = wc_get_product( $offer->variation_id ?? $offer->product_id );
		if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return false;
		}
		// Reserva dual: la web solo despacha desde bodega; lo que está en la tienda física no cuenta.
		$id = $offer->variation_id ?? $offer->product_id;
		if ( null === $offer->variant_key && class_exists( 'BSC_Stock' ) && \BSC_Stock::has_dual_stock( $id ) && (int) get_post_meta( $id, '_stock_bodega', true ) < $quantity ) {
			return false;
		}
		if ( null !== $offer->variant_key && function_exists( 'bsc_cart_item_has_enough_stock' ) ) {
			return bsc_cart_item_has_enough_stock(
				array(
					'product_id'              => $offer->product_id,
					'variation_id'            => 0,
					'data'                    => $product,
					'bsc_product_variant_key' => $offer->variant_key,
				),
				$quantity
			);
		}
		return $product->has_enough_stock( $quantity );
	}

	/**
	 * Copia del contenido y del marcador de enlaces aplicados.
	 */
	public function snapshot(): mixed {
		return array(
			'contents' => $this->cart()->get_cart_contents(),
			'marks'    => WC()->session->get( self::MARKER, array() ),
			'pending'  => WC()->session->get( self::PENDING, array() ),
		);
	}

	/**
	 * Restaura el carrito y los marcadores al estado previo.
	 *
	 * @param mixed $snapshot Copia de snapshot().
	 * @throws RuntimeException Si la copia no es válida.
	 */
	public function restore( mixed $snapshot ): void {
		if ( ! is_array( $snapshot ) || ! isset( $snapshot['contents'], $snapshot['marks'] ) ) {
			throw new RuntimeException( 'invalid_snapshot' );
		}
		$cart = $this->cart();
		$cart->set_cart_contents( $snapshot['contents'] );
		WC()->session->set( self::MARKER, $snapshot['marks'] );
		WC()->session->set( self::PENDING, $snapshot['pending'] ?? array() );
		$cart->calculate_totals();
		$cart->set_session();
	}

	/**
	 * Persiste al instante el marcador «en curso» con la copia previa.
	 *
	 * @param string $link_id Enlace.
	 * @param mixed  $baseline Copia de snapshot().
	 */
	public function begin( string $link_id, mixed $baseline ): void {
		$this->cart();
		$pending             = (array) WC()->session->get( self::PENDING, array() );
		$pending[ $link_id ] = $baseline;
		WC()->session->set( self::PENDING, $pending );
		if ( method_exists( WC()->session, 'save_data' ) ) {
			WC()->session->save_data();
		}
	}

	/**
	 * Copia previa de un canje sin terminar, o null.
	 *
	 * @param string $link_id Enlace.
	 */
	public function pending( string $link_id ): mixed {
		$this->cart();
		$pending = (array) WC()->session->get( self::PENDING, array() );
		return $pending[ $link_id ] ?? null;
	}

	/**
	 * Suma la línea con las mismas reglas que el botón de la tienda.
	 *
	 * @param ProductOffer $offer Oferta vigente.
	 * @param int          $quantity Cantidad a sumar.
	 * @throws RuntimeException Si WooCommerce la rechaza.
	 */
	public function add( ProductOffer $offer, int $quantity ): void {
		$data = array();
		if ( null !== $offer->variant_key ) {
			if ( ! function_exists( 'bsc_build_product_variant_cart_item_data' ) ) {
				throw new RuntimeException( 'variant_unsupported' );
			}
			$data = bsc_build_product_variant_cart_item_data(
				$offer->product_id,
				array(
					'bsc_product_variant_key' => $offer->variant_key,
					'quantity'                => (string) $quantity,
				)
			);
			if ( ! is_array( $data ) || array() === $data ) {
				throw new RuntimeException( 'variant_rejected' );
			}
		}
		$cart  = $this->cart();
		$added = $cart->add_to_cart( $offer->product_id, $quantity, $offer->variation_id ?? 0, array(), $data );
		if ( false === $added ) {
			throw new RuntimeException( 'add_rejected' );
		}
		// El precio que cobrará la tienda debe ser el que se mostró y aceptó; si difiere, se deshace por completo.
		if ( null === $offer->variant_key ) {
			$item = $cart->get_cart()[ $added ] ?? null;
			$unit = is_array( $item ) && isset( $item['data'] ) && is_object( $item['data'] ) ? $item['data']->get_price() : null;
			if ( null === $unit || (int) round( (float) $unit * 100 ) !== $offer->price->cents ) {
				throw new RuntimeException( 'price_changed' );
			}
		}
	}

	/**
	 * Guarda la marca en la sesión que también contiene el carrito.
	 *
	 * @param string $link_id Enlace.
	 */
	public function mark_applied( string $link_id ): void {
		$this->cart();
		$marks             = (array) WC()->session->get( self::MARKER, array() );
		$marks[ $link_id ] = true;
		WC()->session->set( self::MARKER, $marks );
		$pending = (array) WC()->session->get( self::PENDING, array() );
		unset( $pending[ $link_id ] );
		WC()->session->set( self::PENDING, $pending );
		$this->cart()->set_session();
	}

	/**
	 * Indica si esta sesión ya aplicó el enlace.
	 *
	 * @param string $link_id Enlace.
	 */
	public function applied( string $link_id ): bool {
		$this->cart();
		$marks = (array) WC()->session->get( self::MARKER, array() );
		return ! empty( $marks[ $link_id ] );
	}

	/**
	 * Tarifa de envío ya calculada por WooCommerce (con impuesto) y huella protegida del destino.
	 * No recalcula: durante el checkout WooCommerce actualiza cliente y totales antes de validar.
	 *
	 * @return array{cents:int,place:string}|null Null si no se puede leer.
	 */
	public function shipping(): ?array {
		try {
			$cart = $this->cart();
			if ( ! method_exists( $cart, 'needs_shipping' ) || ! $cart->needs_shipping() ) {
				return array(
					'cents' => 0,
					'place' => '',
				);
			}
			$totals = $cart->get_totals();
			$cents  = (int) round( ( (float) ( $totals['shipping_total'] ?? 0 ) + (float) ( $totals['shipping_tax'] ?? 0 ) ) * 100 );
			$woo    = WC();
			$place  = '';
			if ( is_object( $woo->customer ) ) {
				$parts = array(
					(string) $woo->customer->get_shipping_country(),
					(string) $woo->customer->get_shipping_state(),
					(string) $woo->customer->get_shipping_city(),
					(string) $woo->customer->get_shipping_postcode(),
					(string) $woo->customer->get_shipping_address_1(),
				);
				$place = hash_hmac( 'sha256', strtolower( trim( implode( '|', $parts ) ) ), 'bsc-chat-shipping|' . wp_salt( 'auth' ) );
			}
			return array(
				'cents' => max( 0, $cents ),
				'place' => $place,
			);
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Último envío visto por la sesión: solo centavos y huella, nunca la dirección.
	 *
	 * @param string $session Huella de la sesión de tienda.
	 * @return array{cents:int,place:string}|null
	 */
	public function seen( string $session ): ?array {
		$this->cart();
		$all = (array) WC()->session->get( self::SHIPPED, array() );
		$row = $all[ $session ] ?? null;
		return is_array( $row ) && isset( $row['cents'], $row['place'] ) && is_int( $row['cents'] ) && is_string( $row['place'] )
			? array(
				'cents' => $row['cents'],
				'place' => $row['place'],
			)
			: null;
	}

	/**
	 * Marca el pedido con la tarifa que espera revisión (solo centavos).
	 *
	 * @param int $order_id Pedido pendiente de pago.
	 * @param int $cents Tarifa en centavos.
	 */
	public function hold( int $order_id, int $cents ): void {
		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( is_object( $order ) && (string) $cents !== (string) $order->get_meta( self::HOLD ) ) {
			$order->update_meta_data( self::HOLD, (string) $cents );
			$order->save();
		}
	}

	/**
	 * Una persona autorizada liberó esta tarifa exacta.
	 *
	 * @param int $order_id Pedido pendiente de pago.
	 * @param int $cents Tarifa vigente en centavos.
	 */
	public function released( int $order_id, int $cents ): bool {
		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		return is_object( $order ) && (string) $cents === (string) $order->get_meta( self::RELEASE );
	}

	/**
	 * Recuerda el envío visto. Solo la última entrada por sesión.
	 *
	 * @param string $session Huella de la sesión de tienda.
	 * @param int    $cents Tarifa en centavos.
	 * @param string $place Huella protegida del destino.
	 */
	public function remember( string $session, int $cents, string $place ): void {
		$this->cart();
		WC()->session->set(
			self::SHIPPED,
			array(
				$session => array(
					'cents' => $cents,
					'place' => $place,
				),
			)
		);
	}
}
