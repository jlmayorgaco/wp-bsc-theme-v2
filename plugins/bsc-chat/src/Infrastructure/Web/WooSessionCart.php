<?php
/**
 * Carrito de WooCommerce de la visitante en una petición REST del chat web.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Web;

use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Store\WooCheckout;
use BSC\Chat\Ports\StoreCart;
use RuntimeException;

/**
 * Lo mismo que `WooCheckout` (carrito de la sesión de tienda, sin pedido ni cobro), con dos diferencias:
 *
 *  - En una petición REST WooCommerce no arranca el carrito ni la sesión (solo lo hace en páginas y en su
 *    Store API). Antes de cada operación se llama a `wc_load_cart()`, que los carga desde la cookie de sesión de
 *    la tienda que el navegador envía. Esa cookie es la única fuente de la sesión: ningún dato del cuerpo de
 *    la petición decide de quién es el carrito. Si WooCommerce no puede cargarlo, se falla cerrado.
 *  - Ofrece la lectura pública de un producto o una categoría para el contexto de página (`product_page`,
 *    `category_page`): solo la etiqueta, y solo de lo que la tienda muestra.
 *
 * No toca el checkout, no crea pedidos y no reserva existencias.
 */
final class WooSessionCart implements StoreCart {
	/**
	 * Conecta el carrito de la tienda.
	 *
	 * @param WooCheckout $inner Operaciones sobre `WC()->cart` (compartidas con el canje de enlaces).
	 */
	public function __construct( private readonly WooCheckout $inner = new WooCheckout() ) {}

	/**
	 * Identificador opaco de la sesión de tienda de la petición.
	 *
	 * @throws RuntimeException Con `store_unavailable` si WooCommerce no tiene carrito.
	 */
	public function session_key(): string {
		return $this->ready()->session_key();
	}

	/**
	 * Líneas actuales del carrito de la sesión de tienda.
	 *
	 * @return array<int,array{product_id:int,variation_id:?int,variant_key:?string,quantity:int,label:string}>
	 * @throws RuntimeException Con `store_unavailable` si WooCommerce no tiene carrito.
	 */
	public function lines(): array {
		return $this->ready()->lines();
	}

	/**
	 * Indica si la tienda puede vender la cantidad total.
	 *
	 * @param ProductOffer $offer Oferta vigente.
	 * @param int          $quantity Cantidad total que quedaría en el carrito.
	 */
	public function can_buy( ProductOffer $offer, int $quantity ): bool {
		return $this->ready()->can_buy( $offer, $quantity );
	}

	/**
	 * Líneas de la bolsa para el traspaso a WhatsApp: producto, cantidad y nombre, nada más.
	 *
	 * No incluye variación, notas, dirección ni token. Si la tienda no puede cargar el carrito devuelve una lista vacía: el
	 * traspaso sigue sin resumen en vez de fallar.
	 *
	 * @return list<array{product_id:int,quantity:int,label:string}>
	 */
	public function handoff_lines(): array {
		try {
			$lines = $this->ready()->lines();
		} catch ( RuntimeException $error ) {
			return array();
		}
		$out = array();
		foreach ( $lines as $line ) {
			$out[] = array(
				'product_id' => (int) $line['product_id'],
				'quantity'   => (int) $line['quantity'],
				'label'      => (string) $line['label'],
			);
		}
		return $out;
	}

	/** Copia restaurable del carrito completo. */
	public function snapshot(): mixed {
		return $this->ready()->snapshot();
	}

	/**
	 * Restaura una copia de snapshot().
	 *
	 * @param mixed $snapshot Copia previa.
	 */
	public function restore( mixed $snapshot ): void {
		$this->ready()->restore( $snapshot );
	}

	/**
	 * Marca «en curso» con la copia previa, antes del primer add().
	 *
	 * @param string $link_id Marca.
	 * @param mixed  $baseline Copia previa.
	 */
	public function begin( string $link_id, mixed $baseline ): void {
		$this->ready()->begin( $link_id, $baseline );
	}

	/**
	 * Copia previa guardada por begin(), o null.
	 *
	 * @param string $link_id Marca.
	 */
	public function pending( string $link_id ): mixed {
		return $this->ready()->pending( $link_id );
	}

	/**
	 * Suma la línea con las reglas del botón de la tienda.
	 *
	 * @param ProductOffer $offer Oferta vigente.
	 * @param int          $quantity Cantidad a sumar.
	 * @throws RuntimeException Si WooCommerce la rechaza.
	 */
	public function add( ProductOffer $offer, int $quantity ): void {
		$this->ready()->add( $offer, $quantity );
	}

	/**
	 * Marca en la sesión de tienda que la operación ya se aplicó.
	 *
	 * @param string $link_id Marca.
	 */
	public function mark_applied( string $link_id ): void {
		$this->ready()->mark_applied( $link_id );
	}

	/**
	 * Indica si esta sesión de tienda ya aplicó la operación.
	 *
	 * @param string $link_id Marca.
	 */
	public function applied( string $link_id ): bool {
		return $this->ready()->applied( $link_id );
	}

	/**
	 * Etiqueta de un producto que la tienda muestra, o null.
	 *
	 * Un borrador, un producto privado, con contraseña, oculto del catálogo, inexistente o una variación no cuentan.
	 *
	 * @param int $id Identificador de producto.
	 * @return array{label:string}|null
	 */
	public function product_page( int $id ): ?array {
		if ( $id < 1 || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product || $product->is_type( 'variation' ) || 'publish' !== $product->get_status() || ! $product->is_visible()
			|| ( function_exists( 'get_post_field' ) && '' !== (string) get_post_field( 'post_password', $id ) ) ) {
			return null;
		}
		return array( 'label' => (string) $product->get_name() );
	}

	/**
	 * Etiqueta de una categoría de productos, o null.
	 *
	 * @param int $id Identificador del término.
	 * @return array{label:string}|null
	 */
	public function category_page( int $id ): ?array {
		if ( $id < 1 || ! function_exists( 'get_term' ) ) {
			return null;
		}
		$term = get_term( $id, 'product_cat' );
		if ( ! is_object( $term ) || ( function_exists( 'is_wp_error' ) && is_wp_error( $term ) ) || 'product_cat' !== ( $term->taxonomy ?? '' ) || ! is_string( $term->name ?? null ) ) {
			return null;
		}
		return array( 'label' => $term->name );
	}

	/**
	 * Carga el carrito de la petición si WooCommerce aún no lo hizo.
	 *
	 * @throws RuntimeException Con `store_unavailable` si no hay forma de tenerlo (el adaptador interno lo lanza).
	 */
	private function ready(): WooCheckout {
		if ( function_exists( 'WC' ) && function_exists( 'wc_load_cart' ) && ( ! WC()->cart instanceof \WC_Cart || null === WC()->session ) ) {
			wc_load_cart();
		}
		return $this->inner;
	}
}
