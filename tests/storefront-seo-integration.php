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
$missing = array( 'gtin' => '', 'mpn' => '' );
$fixture = new WC_Product_Simple();
bsc_storefront_assert( 'pending' === bsc_merchant_identifier_status( $fixture, $missing ), 'An unknown identifier stays pending' );
$fixture->update_meta_data( '_bsc_identifier_review', 'not_assigned' );
bsc_storefront_assert( 'not_assigned' === bsc_merchant_identifier_status( $fixture, $missing ), 'A reviewed absence can be published' );
bsc_storefront_assert( 'supplied' === bsc_merchant_identifier_status( $fixture, array( 'gtin' => '4006381333931', 'mpn' => '' ) ), 'A supplied identifier overrides the absence flag' );
$sitemap = 'Sitemap: ' . home_url( '/wp-sitemap.xml' );
$query_before_sitemap = $GLOBALS['wp_query'];
try {
	foreach ( array(
		array( 'sitemap', 'index', "\n", '' ),
		array( 'sitemap', 'posts', "\r\n", '' ),
		array( 'sitemap-stylesheet', 'index', "\n", '' ),
		array( 'sitemap', 'taxonomies', "\nWarning", "\nWarning" ),
		array( 'sitemap', 'posts', 'x', 'x' ),
		array( 'sitemap', 'posts', '', '' ),
		array( 'page_id', '1', "\n", "\n" ),
	) as $case ) {
		$GLOBALS['wp_query'] = new WP_Query();
		set_query_var( $case[0], $case[1] );
		ob_start();
		echo $case[2];
		bsc_seo_remove_sitemap_preamble();
		$actual = ob_get_clean();
		bsc_storefront_assert( $actual === $case[3], 'Only the isolated newline is removed for ' . $case[0] . ' / ' . $case[1] );
	}
	set_query_var( 'sitemap', 'index' );
	ob_start( static fn( $value ) => $value );
	echo "\n";
	bsc_seo_remove_sitemap_preamble();
	bsc_storefront_assert( "\n" === ob_get_clean(), 'Third-party output handlers are preserved' );
} finally {
	$GLOBALS['wp_query'] = $query_before_sitemap;
}
bsc_storefront_assert( 1 === substr_count( bsc_seo_filter_robots_txt( $sitemap . "\n", true ), $sitemap ), 'Keep a single sitemap directive when WordPress already supplied it' );
$custom = "User-agent: *\r\nDisallow: /cart/\r\nUser-agent: ExampleBot\r\nAllow: /\r\nSitemap: https://example.org/other.xml\r\n";
$mixed  = $custom . $sitemap . "\r\n  sItEmAp :\t" . home_url( '/wp-sitemap.xml' ) . " # duplicate\r\n";
$robots = bsc_seo_filter_robots_txt( $mixed, true );
bsc_storefront_assert( 1 === substr_count( $robots, home_url( '/wp-sitemap.xml' ) ) && str_contains( $robots, 'https://example.org/other.xml' ), 'Deduplicate the store index and preserve other providers' );
bsc_storefront_assert( 1 === substr_count( $robots, 'Disallow: /cart/' ) && ! str_contains( strstr( $robots, 'User-agent: ExampleBot' ), 'Disallow:' ), 'Storefront restrictions belong only to the wildcard group' );
bsc_storefront_assert( $robots === bsc_seo_filter_robots_txt( $robots, true ), 'Applying the robots filter twice is safe' );
bsc_storefront_assert( $mixed === bsc_seo_filter_robots_txt( $mixed, false ), 'Private site robots output stays unchanged' );
$shared = "User-agent: *\nUser-agent: ExampleBot\nAllow: /\n";
bsc_storefront_assert( str_starts_with( bsc_seo_filter_robots_txt( $shared, true ), $shared . "User-agent: *\n" ), 'Keep consecutive agent names together without changing their shared rules' );
bsc_storefront_assert( str_contains( bsc_seo_filter_robots_txt( "User-agent: ExampleBot\nAllow: /\n", true ), "User-agent: *\nDisallow: /cart/" ), 'Add a wildcard group when no default one exists' );
bsc_storefront_assert( ! isset( bsc_seo_hide_blog_post_sitemap( array( 'home_slide' => true ) )['home_slide'] ), 'Internal slides do not appear in sitemaps' );
$request = new WP();
$request->matched_rule = 'home_slide/([^/]+)/?$';
$request->matched_query = 'home_slide=internal-slide&page=';
bsc_seo_retire_slide_route( $request );
bsc_storefront_assert( array( 'error' => '404' ) === $request->query_vars, 'Stale slide rewrites no longer render the home page' );
$request->matched_query = 'attachment=hero-image';
$request->query_vars = array( 'attachment' => 'hero-image' );
bsc_seo_retire_slide_route( $request );
bsc_storefront_assert( ! isset( $request->query_vars['error'] ), 'The old slide prefix does not block image routes' );
$request->matched_rule = '';
$request->matched_query = '';
$request->query_vars = array( 'preview' => 'true', 'post_type' => 'home_slide' );
bsc_seo_retire_slide_route( $request );
bsc_storefront_assert( ! isset( $request->query_vars['error'] ), 'Direct previews do not match the legacy rewrite' );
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
		$o = $schema["offers"];
		$expected_rate = (float) $o["price"] >= 300000 ? 0 : max( bsc_get_other_shipping_price(), bsc_get_san_andres_shipping_price(), bsc_get_bogota_shipping_price() );
		if ( "OfferShippingDetails" !== $o["shippingDetails"]["@type"] || "CO" !== $o["shippingDetails"]["shippingDestination"]["addressCountry"] || (float) ( $o["shippingDetails"]["shippingRate"]["value"] ?? $o["shippingDetails"]["shippingRate"]["maxValue"] ) !== (float) $expected_rate || "MerchantReturnPolicy" !== $o["hasMerchantReturnPolicy"]["@type"] || "CO" !== $o["hasMerchantReturnPolicy"]["applicableCountry"] || isset( $o["priceValidUntil"] ) && ! $product->is_on_sale() ) {
			throw new RuntimeException( "Shipping or returns missing in offer for $id" );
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
				$prices = array();
				foreach ( explode( '<item>', $xml ) as $entry ) {
					if ( ! str_contains( $entry, '</item>' ) ) {
						continue;
					}
					if ( ! preg_match( '/<g:sale_price>([0-9.]+)/', $entry, $m ) && ! preg_match( '/<g:price>([0-9.]+)/', $entry, $m ) ) {
						throw new RuntimeException( "Missing feed price for $id" );
					}
					$prices[] = (float) $m[1];
				}
				if ( ! $prices || abs( min( $prices ) - $expected ) >= 0.5 ) {
					throw new RuntimeException( "Feed mismatch for $id" );
				}
				++$feed;
			}
		}
		++$checked;
	}
}
bsc_storefront_assert( $checked > 0, "Verified $checked product offers, $options with available options, $different with a different parent price, $feed configurable feed items" );

$org = bsc_seo_get_organization_schema();
bsc_storefront_assert( 'MerchantReturnPolicy' === ( $org['hasMerchantReturnPolicy']['@type'] ?? '' ) && 5 === $org['hasMerchantReturnPolicy']['merchantReturnDays'], 'Organization carries the return policy' );
bsc_storefront_assert( in_array( 'https://www.instagram.com/bubbles.skincare/', $org['sameAs'] ?? array(), true ) && in_array( 'https://www.tiktok.com/@bubblesskincare', $org['sameAs'] ?? array(), true ), 'Organization sameAs lists Instagram and TikTok' );
$free = bsc_seo_offer_shipping_details( 300000.0 );
$paid = bsc_seo_offer_shipping_details( 299999.0 );
bsc_storefront_assert( 0 === $free['shippingRate']['value'] && ! isset( $paid['shippingRate']['value'] ) && bsc_get_bogota_shipping_price() === $paid['shippingRate']['minValue'] && bsc_get_san_andres_shipping_price() === $paid['shippingRate']['maxValue'], 'Free shipping applies exactly from the threshold' );
