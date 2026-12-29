<?php
/**
 * Imagen y texto alternativo de un producto para su tarjeta en el chat web.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Web;

/** Lee de WooCommerce la imagen destacada del producto; sin tienda o sin imagen devuelve vacío. */
final class WooCardMedia {
	/**
	 * Imagen y texto alternativo del producto.
	 *
	 * @param int $product_id Producto o producto padre.
	 * @return array{image:?string,alt:?string}
	 */
	public function __invoke( int $product_id ): array {
		$none = array( 'image' => null, 'alt' => null );
		if ( ! function_exists( 'wc_get_product' ) || ! function_exists( 'wp_get_attachment_image_url' ) ) {
			return $none;
		}
		$product = wc_get_product( $product_id );
		$image   = is_object( $product ) && method_exists( $product, 'get_image_id' ) ? (int) $product->get_image_id() : 0;
		if ( $image < 1 ) {
			return $none;
		}
		$url = wp_get_attachment_image_url( $image, 'woocommerce_thumbnail' );
		$alt = function_exists( 'get_post_meta' ) ? get_post_meta( $image, '_wp_attachment_image_alt', true ) : '';
		return array(
			'image' => is_string( $url ) && '' !== $url ? $url : null,
			'alt'   => is_string( $alt ) && '' !== trim( $alt ) ? trim( $alt ) : null,
		);
	}
}
