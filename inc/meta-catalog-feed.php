<?php
/**
 * Meta (Facebook / Instagram Commerce Manager) product catalog feed.
 *
 * Reuses the Google Merchant Center offer builder so ids, item groups, prices and
 * exclusion rules stay identical across both catalogs. Nothing is sent to Meta:
 * the owner pastes the feed URL into Commerce Manager. Off by default.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

function bsc_meta_catalog_feed_url(): string {
	return add_query_arg( 'feed', 'bsc-meta-catalog', home_url( '/' ) );
}

function bsc_meta_catalog_is_enabled(): bool {
	return (bool) get_option( 'bsc_meta_catalog_enabled', 0 );
}

/** Meta uses spaced availability values, not the underscored Google ones. */
function bsc_meta_catalog_availability( string $google_availability ): string {
	return array(
		'in_stock'     => 'in stock',
		'backorder'    => 'available for order',
		'out_of_stock' => 'out of stock',
	)[ $google_availability ] ?? 'out of stock';
}

function bsc_meta_catalog_write_offer( WC_Product $product, ?WC_Product $parent, ?array $presentation = null ): void {
	$data = bsc_merchant_center_offer_data( $product, $parent, $presentation );

	echo "\t\t<item>\n";
	bsc_merchant_center_write_tag( 'g:id', $data['id'] );
	bsc_merchant_center_write_tag( 'g:title', $data['title'] );
	bsc_merchant_center_write_tag( 'g:description', $data['description'] );
	bsc_merchant_center_write_tag( 'g:availability', bsc_meta_catalog_availability( $data['availability'] ) );
	bsc_merchant_center_write_tag( 'g:condition', 'new' );
	bsc_merchant_center_write_tag( 'g:price', $data['price'] );
	bsc_merchant_center_write_url_tag( 'g:link', $data['link'] );
	bsc_merchant_center_write_url_tag( 'g:image_link', $data['images'][0] ?? '' );
	foreach ( array_slice( $data['images'], 1, 19 ) as $image_url ) {
		bsc_merchant_center_write_url_tag( 'g:additional_image_link', $image_url );
	}
	bsc_merchant_center_write_tag( 'g:brand', $data['brand'] );
	bsc_merchant_center_write_tag( 'g:sale_price', $data['sale_price'] );
	bsc_merchant_center_write_tag( 'g:item_group_id', $data['group_id'] );
	foreach ( $data['attrs'] as $attr ) {
		bsc_merchant_center_write_tag( 'g:' . $attr[0], $attr[1] );
	}
	bsc_merchant_center_write_tag( 'g:product_type', $data['product_type'] );
	bsc_merchant_center_write_tag( 'g:gtin', $data['gtin'] );
	bsc_merchant_center_write_tag( 'g:mpn', $data['mpn'] );
	echo "\t\t</item>\n";
}

function bsc_meta_catalog_write_item( WC_Product $product, ?WC_Product $parent = null ): bool {
	$offers = bsc_merchant_center_item_offers( $product, $parent );
	foreach ( $offers as $offer ) {
		bsc_meta_catalog_write_offer( $offer[0], $offer[1], $offer[2] );
	}
	return (bool) $offers;
}

function bsc_meta_catalog_build_feed_xml(): string {
	ob_start();
	echo '<?xml version="1.0" encoding="' . esc_attr( get_option( 'blog_charset' ) ) . "\"?>\n";
	echo '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
	echo "\t<channel>\n";
	bsc_merchant_center_write_tag( 'title', get_bloginfo( 'name' ) . ' - Catalogo para Meta' );
	bsc_merchant_center_write_url_tag( 'link', home_url( '/' ) );
	bsc_merchant_center_write_tag( 'description', 'Catalogo de productos BSC para Meta e Instagram.' );
	bsc_merchant_center_walk_products( 'bsc_meta_catalog_write_item' );
	echo "\t</channel>\n";
	echo "</rss>\n";

	return (string) ob_get_clean();
}

function bsc_meta_catalog_output_feed(): void {
	if ( ! bsc_meta_catalog_is_enabled() || ! class_exists( 'WooCommerce' ) ) {
		status_header( 404 );
		exit;
	}

	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}

	// Same invalidation version as the Google feed, so stock changes refresh both.
	$cache_key = 'bsc_meta_catalog_v1_' . substr( bsc_merchant_center_feed_cache_key(), -32 );
	$xml       = get_transient( $cache_key );
	$cache     = 'hit';

	if ( ! is_string( $xml ) || '' === $xml ) {
		$cache = 'miss';
		$xml   = bsc_meta_catalog_build_feed_xml();
		set_transient( $cache_key, $xml, 30 * MINUTE_IN_SECONDS );
	}

	status_header( 200 );
	header( 'Content-Type: application/rss+xml; charset=' . get_option( 'blog_charset' ), true );
	header( 'Cache-Control: public, max-age=900, s-maxage=1800', true );
	header( 'X-BSC-Feed-Cache: ' . $cache, true );
	echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Feed XML is escaped by the writer helpers during generation.
	exit;
}

add_action( 'init', static function (): void {
	add_feed( 'bsc-meta-catalog', 'bsc_meta_catalog_output_feed' );
} );
