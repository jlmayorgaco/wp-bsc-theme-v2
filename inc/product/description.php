<?php
/** Strip leaked citation tokens from product copy without changing other content. */
defined( 'ABSPATH' ) || exit;

function bsc_clean_product_description( $text ) {
	if ( ! is_string( $text ) || ! str_contains( $text, 'contentReference[' ) ) {
		return $text;
	}
	return preg_replace( '/:contentReference\[oaicite:\d+\]\{index=\d+\}/', '', $text ) ?? $text;
}

// WooCommerce feeds, schema and the Store API use these getters. The product page uses the_excerpt().
add_filter( 'woocommerce_product_get_description', 'bsc_clean_product_description' );
add_filter( 'woocommerce_product_get_short_description', 'bsc_clean_product_description' );
add_filter( 'get_the_excerpt', static function ( $text, $post ) {
	return $post instanceof WP_Post && 'product' === $post->post_type ? bsc_clean_product_description( $text ) : $text;
}, 20, 2 );

// Clean the source on the next normal edit, without bulk rewriting existing products.
add_filter( 'wp_insert_post_data', static function ( $data ) {
	if ( 'product' === ( $data['post_type'] ?? '' ) ) {
		foreach ( array( 'post_content', 'post_excerpt' ) as $field ) {
			if ( isset( $data[ $field ] ) ) {
				$data[ $field ] = bsc_clean_product_description( $data[ $field ] );
			}
		}
	}
	return $data;
} );
