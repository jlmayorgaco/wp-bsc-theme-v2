<?php
/** Read-only checks using the Local catalog fixture and anonymous storefront. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
function bsc_check_search( bool $result, string $message ): void {
	if ( ! $result ) {
		throw new RuntimeException( $message );
	}
	echo "PASS $message\n";
}
wp_set_current_user( 0 );
$first = bsc_search_get_product_ids( 'skincare', 24, 1 );
bsc_check_search( $first['total'] > 120, 'The local group reaches products past the old limit' );
$pages = (int) ceil( $first['total'] / 24 );
$all   = $first['ids'];
for ( $page = 2; $page <= $pages; ++$page ) {
	$more = bsc_search_get_product_ids( 'skincare', 24, $page );
	bsc_check_search( $more['total'] === $first['total'] && count( $more['ids'] ) === min( 24, $first['total'] - count( $all ) ), 'Page ' . $page . ' has the expected products' );
	$all = array_merge( $all, $more['ids'] );
}
bsc_check_search( count( array_unique( $all ) ) === $first['total'], 'Pages neither truncate nor repeat IDs' );
bsc_check_search( ! bsc_search_get_product_ids( 'skincare', 24, $pages + 1 )['ids'], 'No phantom products' );
bsc_check_search( $all === bsc_search_get_product_ids( 'skin care', 10000, 1 )['ids'], 'Same order for both spellings' );
bsc_check_search( $all === bsc_search_filter_eligible_product_ids( $all, 0 ), 'Live stock for every result' );
foreach ( array( '345', 'crema', 'skincare', 'spf', 'Dr. Melaxin', '147' ) as $query ) {
	$menu = bsc_search_get_product_ids( $query, 8, 1, true );
	$full = bsc_search_get_product_ids( $query, 24, 1 );
	bsc_check_search( $menu['ids'] === array_slice( $full['ids'], 0, 8 ) && ! isset( $menu['unavailable'] ), 'Suggestions agree with full page for ' . $query );
}
$stock = bsc_search_get_product_ids( '345', 24, 1 );
bsc_check_search( ! $stock['ids'] && ! array_diff( array( 12303, 12315 ), $stock['unavailable'] ) && 2 === count( $stock['unavailable'] ), 'Local 345 matches public sold-out model titles, not barcodes' );
bsc_check_search( 4 === count( $stock['alternatives'] ) && $stock['alternatives'] === bsc_search_filter_eligible_product_ids( $stock['alternatives'] ), 'Alternative products have stock' );
$unknown = bsc_search_get_product_ids( 'sincoincidenciazzqa', 24, 1 );
bsc_check_search( 0 === $unknown['total'] && empty( $unknown['unavailable'] ), 'No alert for unknown text' );
$creams = array_map( 'get_the_title', bsc_search_get_product_ids( 'crema', 24, 1 )['ids'] );
bsc_check_search( (bool) preg_grep( '/cream/i', $creams ), 'Spanish word also finds English titles' );
bsc_check_search( bsc_search_get_product_ids( 'SPF', 24, 1 ) === bsc_search_get_product_ids( 'bloqueador', 24, 1 ), 'Sun protection intent' );
echo count( $all ) . " distinct local products, $pages pages.\n";
