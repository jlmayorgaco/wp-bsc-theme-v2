<?php
/** WEB-13 / WEB-15. Attribute a purchase line to the last eligible list in the consented episode. */
defined( 'ABSPATH' ) || exit;

/** Only a fixed list label survives. Never keep quiz answers, search terms or the referring URL. */
function bsc_product_list_origin( WC_Product $product ): string {
	if ( 'instock' !== $product->get_stock_status() || ! $product->is_purchasable() || ! bsc_product_is_publicly_listable( $product ) ) {
		return '';
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public navigation markers, no cart mutation.
	if ( isset( $_GET['bsc_alt'] ) ) {
		$source_id = bsc_product_alternative_origin( $product );
		$source    = $source_id ? wc_get_product( $source_id ) : false;
		if ( $source && 'publish' === $source->get_status() && ! post_password_required( $source_id ) ) {
			foreach ( bsc_product_alternatives( $source ) as $candidate ) {
				if ( $candidate->get_id() === $product->get_id() ) {
					return 'sold_out_alternatives';
				}
			}
		}
		return '';
	}
	if ( 'skin_guide' === ( $_GET['bsc_list'] ?? '' ) && bsc_skin_guide_enabled() ) {
		return 'skin_guide';
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$referrer = wp_get_raw_referer();
	if ( ! $referrer || wp_parse_url( $referrer, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
		return '';
	}
	$path = wp_parse_url( $referrer, PHP_URL_PATH );
	foreach ( $product->get_category_ids() as $id ) {
		$url = get_term_link( (int) $id, 'product_cat' );
		if ( ! is_wp_error( $url ) && $path && '/' !== $path && $path === wp_parse_url( $url, PHP_URL_PATH ) ) {
			return 'catalog';
		}
	}
	return '';
}

function bsc_product_list_episode(): string {
	return bsc_funnel_can_record() ? bsc_funnel_current_episode( false ) : '';
}

function bsc_product_list_visit( WC_Product $product ): void {
	$episode = bsc_product_list_episode();
	if ( ! $episode || bsc_analytics_sensitive_request() ) {
		return;
	}
	$list = bsc_product_list_origin( $product );
	if ( $list ) {
		set_transient( 'bsc_pick_' . $episode . '_' . $product->get_id(), $list, BSC_FUNNEL_IDLE_SECONDS );
	}
}

add_action( 'wp', static function (): void {
	if ( is_admin() || wp_doing_ajax() || ! function_exists( 'is_product' ) || ! is_product() || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		return;
	}
	$product = wc_get_product( get_queried_object_id() );
	if ( $product instanceof WC_Product ) {
		bsc_product_list_visit( $product );
	}
}, 33 );

/** Bind to the actual cart key only after WooCommerce accepted this product and variant. */
function bsc_product_list_cart( string $cart_key, int $product_id ): void {
	$episode = bsc_product_list_episode();
	if ( ! $episode ) {
		return;
	}
	$list = get_transient( 'bsc_pick_' . $episode . '_' . $product_id );
	if ( $list ) {
		set_transient( 'bsc_line_' . $episode . '_' . md5( $cart_key ), array( $product_id, $list ), BSC_FUNNEL_IDLE_SECONDS );
	}
}
add_action( 'woocommerce_add_to_cart', 'bsc_product_list_cart', 31, 2 );

function bsc_product_list_for_line( string $cart_key, int $product_id ): string {
	$episode = bsc_product_list_episode();
	$line    = $episode ? get_transient( 'bsc_line_' . $episode . '_' . md5( $cart_key ) ) : false;
	return is_array( $line ) && $product_id === ( $line[0] ?? null ) && in_array( $line[1] ?? '', array( 'skin_guide', 'sold_out_alternatives', 'catalog' ), true ) ? $line[1] : '';
}

add_action( 'woocommerce_cart_item_removed', static function ( string $key ): void {
	$episode = bsc_funnel_current_episode( false );
	if ( $episode ) {
		delete_transient( 'bsc_line_' . $episode . '_' . md5( $key ) );
	}
} );

add_action( 'woocommerce_checkout_create_order_line_item', static function ( $item, $key ): void {
	$list = bsc_product_list_for_line( $key, (int) $item->get_product_id() );
	if ( $list ) {
		$item->update_meta_data( '_bsc_item_list_id', $list );
	}
}, 32, 2 );
