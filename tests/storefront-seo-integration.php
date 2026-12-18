<?php
/** Read-only checks against the local WooCommerce catalog, with BSC_LOCAL_INTEGRATION=1. */
if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

function bsc_storefront_assert( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

bsc_storefront_assert( '4006381333931' === bsc_seo_valid_gtin( '4006381333931' ) && '' === bsc_seo_valid_gtin( '4006381333932' ), 'GTIN check digit' );
bsc_storefront_assert( '' === bsc_seo_valid_gtin( '00000000' ) && '' === bsc_seo_valid_gtin( 'sku-123' ), 'Invalid identifier omitted' );
bsc_storefront_assert( 'áéí...' === bsc_seo_trim_text( 'áéíóú Bogotá', 6 ), 'Multibyte meta truncation' );
ob_start();
bsc_seo_print_json_ld( array( 'name' => 'Cuidado </script> para ti' ) );
$json = ob_get_clean();
bsc_storefront_assert( 1 === substr_count( $json, '</script>' ), 'JSON-LD preserves the script boundary' );
bsc_storefront_assert( ! isset( apply_filters( 'site_status_tests', array() )['direct']['bsc_admin_protection'] ), 'Anonymous users cannot access the admin health test' );
bsc_storefront_assert( ! bsc_admin_action_allowed( 'bsc_update_product_stock' ) && ! bsc_admin_action_allowed( 'bsc_save_tracking' ), 'Guest cannot edit stock or tracking' );

$ids = wc_get_products( array( 'status' => 'publish', 'limit' => -1, 'return' => 'ids' ) );
$checked = $options = $feed = $different = 0;
foreach ( array_chunk( $ids, 40 ) as $batch ) {
	_prime_post_caches( $batch );
	foreach ( $batch as $id ) {
		$product = wc_get_product( $id );
		if ( ! $product || 'hidden' === $product->get_catalog_visibility() || '' === $product->get_price() ) {
			continue;
		}
		$schema = bsc_seo_get_product_schema( $product );
		$lowest = bsc_get_product_lowest_available_price( $product );
		$expected = (float) ( $lowest['price'] ?? wc_get_price_to_display( $product ) );
		if ( abs( (float) $schema['offers']['price'] - $expected ) >= 0.5 || false !== strpos( $schema['description'], 'contentReference' ) ) {
			throw new RuntimeException( "Product schema mismatch for $id" );
		}
		if ( $lowest ) {
			++$options;
			$different += (int) ( abs( $expected - wc_get_price_to_display( $product ) ) >= 0.5 );
		}
		if ( $lowest && ! $product->is_type( 'variable' ) ) {
			ob_start();
			$included = bsc_merchant_center_write_item( $product );
			$xml = ob_get_clean();
			if ( $included ) {
				if ( ! preg_match( '/<g:sale_price>([0-9.]+)/', $xml, $m ) && ! preg_match( '/<g:price>([0-9.]+)/', $xml, $m ) ) {
					throw new RuntimeException( "Missing feed price for $id" );
				}
				if ( abs( (float) $m[1] - $expected ) >= 0.5 ) {
					throw new RuntimeException( "Feed mismatch for $id" );
				}
				++$feed;
			}
		}
		++$checked;
	}
}
bsc_storefront_assert( $checked > 0, "Verified $checked product offers, $options with available options, $different with a different parent price, $feed configurable feed items" );
