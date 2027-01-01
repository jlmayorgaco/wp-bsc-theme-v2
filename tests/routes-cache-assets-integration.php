<?php
/** Parking page, search cache and asset-loading checks (REQ-329). Local fixture only. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
function bsc_check_r329( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL ' . $message );
	}
	echo "PASS $message\n";
}
$theme = dirname( __DIR__ );

// 1. Parking page: never an indexable 200, robots.txt stays reachable.
$page = file_get_contents( $theme . '/woocommerce/coming-soon.php' );
bsc_check_r329( str_contains( $page, 'name="robots" content="noindex' ), 'Parking page carries meta noindex' );
$routing = file_get_contents( $theme . '/inc/routing/frontend-routing.php' );
bsc_check_r329( str_contains( $routing, 'status_header( 503 )' ) && str_contains( $routing, 'X-Robots-Tag: noindex' ), 'Parking response is 503 with noindex header' );
bsc_check_r329( has_action( 'template_redirect', 'bsc_maybe_render_parking_page' ) === 0, 'Parking guard runs on template_redirect only (no AJAX/REST/cron/admin)' );
bsc_check_r329( function_exists( 'bsc_is_parking_page_crawler_resource_request' ), 'robots.txt bypass exists' );
bsc_check_r329( ! bsc_is_parking_page_crawler_resource_request(), 'A normal request is not treated as robots.txt' );
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$user_id = get_current_user_id();
try {
	wp_set_current_user( 0 );
	bsc_check_r329( ! bsc_current_user_can_bypass_parking_page(), 'A visitor cannot bypass maintenance' );
	foreach ( array( '/login/', '/mi-cuenta/lost-password/', '/wp-login.php?action=rp', '/register/' ) as $path ) {
		$_SERVER['REQUEST_URI'] = $path;
		bsc_check_r329( bsc_is_parking_page_auth_request(), 'Account route stays available: ' . $path );
	}
	$_SERVER['REQUEST_URI'] = '/shop/';
	bsc_check_r329( ! bsc_is_parking_page_auth_request(), 'Shop is not an account route' );
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
	bsc_check_r329( bsc_current_user_can_bypass_parking_page(), 'An administrator can inspect the shop during maintenance' );
} finally {
	$_SERVER['REQUEST_URI'] = $uri;
	wp_set_current_user( $user_id );
}

// 2. Search cache version hooks.
foreach ( array( 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock', 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status', 'save_post_product', 'trashed_post', 'deleted_post' ) as $hook ) {
	bsc_check_r329( false !== has_action( $hook ) && isset( $GLOBALS['wp_filter'][ $hook ] ), "Search cache hooked to $hook" );
}

// 3. Sold-out products disappear at once from cached suggestions.
$original_version = get_option( 'bsc_search_cache_version', null );
$product          = new WC_Product_Simple();
$product->set_name( 'Fixture REQ329 Zzqx serum' );
$product->set_status( 'publish' );
$product->set_regular_price( '10000' );
$product->set_manage_stock( true );
$product->set_stock_quantity( 5 );
$product->set_stock_status( 'instock' );
$id = $product->save();
try {
	$before = bsc_get_search_cache_version();
	$cached = bsc_search_get_product_ids( 'zzqx', 8, 1, true )['ids'];
	bsc_check_r329( in_array( $id, $cached, true ), 'In-stock fixture is found' );
	$product = wc_get_product( $id );
	$product->set_stock_quantity( 0 );
	$product->save();
	bsc_check_r329( bsc_get_search_cache_version() > $before, 'Stock change bumps the cache version' );
	bsc_check_r329( ! in_array( $id, bsc_search_filter_eligible_product_ids( $cached ), true ), 'Cached IDs drop the sold-out product' );
	bsc_check_r329( ! in_array( $id, bsc_search_get_product_ids( 'zzqx', 8, 1, true )['ids'], true ), 'Fresh search hides the sold-out product' );
	$mid = bsc_get_search_cache_version();
	wp_trash_post( $id );
	bsc_check_r329( bsc_get_search_cache_version() > $mid, 'Trashing a product bumps the cache version' );
} finally {
	wp_delete_post( $id, true );
	if ( null === $original_version ) {
		delete_option( 'bsc_search_cache_version' );
	} else {
		update_option( 'bsc_search_cache_version', $original_version, false );
	}
}

// 4. Assets: no cdnfonts, heavy scripts conditional.
$enqueue = file_get_contents( $theme . '/inc/scripts/enqueue-scripts.php' );
$files   = array_merge( glob( $theme . '/*.php' ), glob( $theme . '/inc/**/*.php' ), glob( $theme . '/components/*.php' ), glob( $theme . '/scripts/*.php' ) );
foreach ( $files as $file ) {
	bsc_check_r329( ! str_contains( (string) file_get_contents( $file ), 'cdnfonts' ), 'No cdnfonts reference in ' . basename( $file ) );
}
// Only these scripts may load on every page; any other must sit inside a page condition (nested enqueue).
preg_match_all( '/^(\t*)wp_enqueue_script\(\s*\'([^\']+)\'/m', $enqueue, $calls, PREG_SET_ORDER );
$global = array();
foreach ( $calls as $call ) {
	if ( 1 === strlen( $call[1] ) ) {
		$global[] = $call[2];
	}
}
sort( $global );
bsc_check_r329( array( 'bsc-2-0-analytics', 'bsc-2-0-mobile-menu', 'bsc-2-0-navigation', 'bsc-2-0-search' ) === $global, 'Only navigation, mobile menu, search and analytics load globally (found: ' . implode( ',', $global ) . ')' );
echo "OK\n";
