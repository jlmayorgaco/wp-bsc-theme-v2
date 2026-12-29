<?php
/** Strip leaked citation tokens from product copy without changing other content. */
defined( 'ABSPATH' ) || exit;

function bsc_clean_product_description( $text ) {
	if ( ! is_string( $text ) || false === stripos( $text, 'oaicite:' ) ) {
		return $text;
	}
	$token = ':?contentReference\[oaicite:\d+\]\{index=\d+\}';
	// Consume the extra separator before punctuation without flattening formatted copy.
	$text = preg_replace( '~\h*' . $token . '\h*(?=[.,;:!?]|</(?:p|li|div|h[2-6])>|\R|$)~iu', '', $text ) ?? $text;
	$text = preg_replace( '/(?<=\h)' . $token . '\h+/iu', '', $text ) ?? $text;
	return preg_replace( '/' . $token . '/i', '', $text ) ?? $text;
}

// WooCommerce feeds, schema and the Store API use these getters. The product page uses the_excerpt().
add_filter( 'woocommerce_product_get_description', 'bsc_clean_product_description' );
add_filter( 'woocommerce_product_get_short_description', 'bsc_clean_product_description' );
add_filter( 'woocommerce_product_variation_get_description', 'bsc_clean_product_description' );
add_filter( 'woocommerce_product_variation_get_short_description', 'bsc_clean_product_description' );
add_filter( 'get_the_excerpt', static function ( $text, $post ) {
	return $post instanceof WP_Post && 'product' === $post->post_type ? bsc_clean_product_description( $text ) : $text;
}, 20, 2 );

// Clean the source on the next normal edit, without bulk rewriting existing products.
add_filter( 'wp_insert_post_data', static function ( $data ) {
	if ( in_array( $data['post_type'] ?? '', array( 'product', 'product_variation' ), true ) ) {
		foreach ( array( 'post_content', 'post_excerpt' ) as $field ) {
			if ( isset( $data[ $field ] ) ) {
				$data[ $field ] = bsc_clean_product_description( $data[ $field ] );
			}
		}
	}
	return $data;
} );

// Clean only imported fields, before WooCommerce serializes variation descriptions to meta.
function bsc_clean_imported_product_copy( $product, array $data ) {
	if ( ! $product instanceof WC_Product ) {
		return $product;
	}
	foreach ( array( 'description', 'short_description' ) as $field ) {
		if ( ! array_key_exists( $field, $data ) ) {
			continue;
		}
		$original = $product->{ 'get_' . $field }( 'edit' );
		$clean    = bsc_clean_product_description( $original );
		if ( $clean !== $original ) {
			$product->{ 'set_' . $field }( $clean );
		}
	}
	return $product;
}
add_filter( 'woocommerce_product_import_pre_insert_product_object', 'bsc_clean_imported_product_copy', 20, 2 );
