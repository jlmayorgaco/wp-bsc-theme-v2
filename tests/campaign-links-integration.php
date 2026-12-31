<?php
/** Local WooCommerce: campaign links (DEM-03). Fixtures are created and deleted; option restored. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
defined( 'DISABLE_WP_CRON' ) || define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
function check_campaign( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

// Normalization and validation.
check_campaign( 'dia-de-la-madre-2026' === bsc_campaign_normalize( '  Día de la Madre 2026! ' ), 'normalize: lowercase, no accents, hyphens' );
check_campaign( '' !== bsc_campaign_name_error( '' ) && '' !== bsc_campaign_name_error( 'ab' ), 'validation: empty and short names rejected' );
check_campaign( '' !== bsc_campaign_name_error( bsc_campaign_normalize( 'promo 300 123 4567' ) ), 'validation: phone-shaped name rejected (order filter would drop it)' );
check_campaign( '' === bsc_campaign_name_error( 'catalogo-dic' ), 'validation: ordinary name accepted' );
foreach ( array( 'campaign', 'content' ) as $field ) {
	foreach ( array( 'prueba@example.invalid', 'oferta 300-111-2222', 'qa%40example.invalid' ) as $private ) {
		$input = array( 'channel' => 'instagram', 'campaign' => 'prueba', 'destination' => 'home' );
		$input[ $field ] = $private;
		check_campaign( is_string( bsc_campaign_make_link( $input ) ), "reject private $field before normalization" );
	}
}

// URL: only this site, tracking tags replaced.
$utm = array( 'source' => 'instagram', 'medium' => 'social', 'campaign' => 'catalogo-dic', 'content' => '' );
$url = bsc_campaign_build_url( home_url( '/shop/?utm_source=old' ), $utm );
check_campaign( str_contains( $url, 'utm_source=instagram' ) && ! str_contains( $url, 'old' ) && ! str_contains( $url, 'utm_content' ), 'url: tags added, old replaced, no empty content' );
check_campaign( '' === bsc_campaign_build_url( 'https://example.org/', $utm ), 'url: external destination rejected' );

$original = get_option( BSC_CAMPAIGN_LINKS_OPTION, null );
$product  = $sold = null;
$orders   = array();
try {
	update_option( BSC_CAMPAIGN_LINKS_OPTION, array(), false );

	$product = new WC_Product_Simple();
	$product->set_name( 'DEM03 fixture disponible' );
	$product->set_regular_price( '10000' );
	$product->set_manage_stock( false );
	$product->set_stock_status( 'instock' );
	$product->set_status( 'publish' );
	$product->save();
	$sold = new WC_Product_Simple();
	$sold->set_name( 'DEM03 fixture agotado' );
	$sold->set_regular_price( '10000' );
	$sold->set_stock_status( 'outofstock' );
	$sold->set_status( 'publish' );
	$sold->save();

	$bad = bsc_campaign_make_link( array( 'channel' => 'instagram', 'campaign' => 'Prueba DEM03', 'destination' => 'product', 'destination_value' => (string) $sold->get_id() ) );
	check_campaign( is_string( $bad ), 'sold-out product cannot be a destination' );
	check_campaign( is_string( bsc_campaign_make_link( array( 'channel' => 'nope', 'campaign' => 'abc-def', 'destination' => 'home' ) ) ), 'unknown channel rejected' );

	$link = bsc_campaign_make_link( array( 'channel' => 'instagram', 'campaign' => 'Prueba DEM03', 'content' => 'Reel Uno', 'destination' => 'product', 'destination_value' => (string) $product->get_id() ) );
	check_campaign( is_array( $link ) && 'prueba-dem03' === $link['campaign'] && 'reel-uno' === $link['content'], 'available product link created' );
	check_campaign( str_contains( $link['url'], 'utm_source=instagram' ) && str_contains( $link['url'], 'utm_medium=social' ) && str_contains( $link['url'], 'utm_campaign=prueba-dem03' ) && str_contains( $link['url'], 'utm_content=reel-uno' ), 'url carries the UTM convention' );

	// The order attribution filter keeps these values for a consenting visitor.
	$_COOKIE['bsc_analytics_consent'] = 'granted';
	$kept = bsc_clean_order_attribution( array( 'source_type' => 'utm', 'utm_source' => $link['source'], 'utm_medium' => $link['medium'], 'utm_campaign' => $link['campaign'], 'utm_content' => $link['content'] ) );
	check_campaign( 4 === count( array_intersect_key( $kept, array_flip( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content' ) ) ) ), 'order attribution keeps generated UTM values' );
	unset( $_COOKIE['bsc_analytics_consent'] );
	check_campaign( array() === bsc_clean_order_attribution( array( 'utm_campaign' => $link['campaign'] ) ), 'without consent nothing is persisted' );

	bsc_campaign_store_link( $link );
	$route = bsc_campaign_make_link( array( 'channel' => 'google', 'campaign' => 'busqueda-dic', 'destination' => 'route', 'destination_value' => 'shop' ) );
	check_campaign( is_array( $route ) && str_contains( $route['url'], '/shop/' ) && 'cpc' === $route['medium'], 'route link with google preset' );
	check_campaign( is_string( bsc_campaign_make_link( array( 'channel' => 'google', 'campaign' => 'abc-def', 'destination' => 'route', 'destination_value' => 'wp-admin' ) ) ), 'unknown route rejected' );
	check_campaign( 1 === count( bsc_campaign_links() ), 'list stores created links' );

	// Cap.
	update_option( BSC_CAMPAIGN_LINKS_OPTION, array_fill( 0, BSC_CAMPAIGN_LINKS_LIMIT, $link ), false );
	bsc_campaign_store_link( $route );
	check_campaign( BSC_CAMPAIGN_LINKS_LIMIT === count( bsc_campaign_links() ) && 'busqueda-dic' === bsc_campaign_links()[0]['campaign'], 'list is capped, newest first' );
	update_option( BSC_CAMPAIGN_LINKS_OPTION, array( $link ), false );

	// Results: only Wompi-approved paid orders with matching attribution.
	$make = static function ( string $campaign, bool $approved, int $total, string $method = 'wompi', bool $consent = true ) use ( &$orders, $link ): WC_Order {
		$order = wc_create_order( array( 'created_via' => 'checkout' ) );
		$orders[] = $order->get_id();
		$order->set_payment_method( $method );
		$order->set_total( $total );
		parse_str( wp_parse_url( $link['url'], PHP_URL_QUERY ), $params );
		$params['utm_campaign'] = $campaign;
		$_COOKIE['bsc_analytics_consent'] = $consent ? 'granted' : 'denied';
		foreach ( $params + array( 'source_type' => 'utm' ) as $key => $value ) {
			$_POST[ 'wc_order_attribution_' . $key ] = $value;
		}
		do_action( 'woocommerce_checkout_order_created', $order );
		unset( $_COOKIE['bsc_analytics_consent'] );
		$_POST = array();
		if ( $approved ) {
			$transaction = 'DEM03-TX-' . $order->get_id();
			if ( 'wompi' === $method ) {
				$order->update_meta_data( '_bsc_wompi_approved_id', $transaction );
			}
			$order->set_transaction_id( $transaction );
			$order->set_date_paid( time() );
			$order->set_status( 'processing' );
		} else {
			$order->set_status( 'pending' );
		}
		$order->save();
		return wc_get_order( $order->get_id() );
	};
	$paid = $make( $link['campaign'], true, 50000 );
	check_campaign( $link['campaign'] === $paid->get_meta( '_wc_order_attribution_utm_campaign' ) && $link['content'] === $paid->get_meta( '_wc_order_attribution_utm_content' ), 'WooCommerce persists the generated campaign and content through the checkout hook' );
	$sales = array( 'payments_with_source' => 0 );
	bsc_count_web_channel( $sales, $paid, 'payment', (float) $paid->get_total() );
	check_campaign( 1 === $sales['payments_with_source'] && 50000.0 === ( $sales['channels']['instagram_social/unknown']['gross'] ?? null ), 'channel report includes the paid generated link' );
	$denied = $make( $link['campaign'], true, 80000, 'wompi', false );
	check_campaign( ! $denied->get_meta( '_wc_order_attribution_utm_campaign' ), 'denied consent leaves no campaign on the order' );
	$make( $link['campaign'], true, 60000, 'bacs' );
	$make( 'prueba-dem03', false, 70000 );
	$make( 'otra-campana', true, 90000 );
	$results = bsc_campaign_results( bsc_campaign_links() );
	$row     = $results['instagram|social|prueba-dem03'] ?? array( 'orders' => -1, 'revenue' => -1 );
	check_campaign( 1 === $row['orders'] && 50000.0 === (float) $row['revenue'], 'results count only the approved paid order of the campaign' );

	require_once ABSPATH . 'wp-admin/includes/user.php';
	check_campaign( 'influencer' === bsc_order_channel( 'utm', 'influencer', 'referral' )[0] && 'email' === bsc_order_channel( 'utm', 'email', 'email' )[0], 'channel report names the influencer and email presets' );

	// Capability, nonce and render.
	require_once get_template_directory() . '/admin/bsc-admin-ui.php';
	require_once get_template_directory() . '/admin/bsc-campaign-links-page.php';
	$manager = wp_insert_user( array( 'user_login' => 'dem03_mgr_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'shop_manager' ) );
	wp_set_current_user( $manager );
	ob_start();
	bsc_render_campaign_links_page();
	$html = (string) ob_get_clean();
	check_campaign( str_contains( $html, 'Enlaces de campaña' ) && str_contains( $html, 'bsc_campaign_nonce' ) && str_contains( $html, 'utm_campaign=prueba-dem03' ) && str_contains( $html, 'data-bsc-copy' ), 'page renders form with nonce, link list and copy button' );
	check_campaign( ! str_contains( $html, 'style="' ), 'page has no inline styles' );
	wp_set_current_user( 0 );
	wp_delete_user( $manager );
	check_campaign( false !== has_action( 'admin_init', 'bsc_campaign_links_handle_post' ) && false !== has_action( 'wp_ajax_bsc_campaign_product_search', 'bsc_campaign_links_ajax_product_search' ), 'handlers registered' );
	wp_set_current_user( 0 );
	check_campaign( ! bsc_campaign_links_user_can_manage(), 'visitor cannot manage campaign links' );
	$subscriber = wp_insert_user( array( 'user_login' => 'dem03_sub_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	wp_set_current_user( $subscriber );
	check_campaign( ! bsc_campaign_links_user_can_manage(), 'subscriber cannot manage campaign links' );
	wp_set_current_user( 0 );
	wp_delete_user( $subscriber );
} finally {
	foreach ( $orders as $id ) {
		$order = wc_get_order( $id );
		if ( $order ) {
			$order->delete( true );
		}
	}
	foreach ( array( $product, $sold ) as $fixture ) {
		if ( $fixture instanceof WC_Product ) {
			$fixture->delete( true );
		}
	}
	if ( null === $original ) {
		delete_option( BSC_CAMPAIGN_LINKS_OPTION );
	} else {
		update_option( BSC_CAMPAIGN_LINKS_OPTION, $original, false );
	}
}
echo "OK\n";
