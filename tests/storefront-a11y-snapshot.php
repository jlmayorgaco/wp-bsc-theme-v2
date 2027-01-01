<?php
/**
 * ACC01: renders one storefront URL of the active theme to an HTML file for
 * tests/e2e/regression/storefront-a11y-audit.spec.js (BSC_A11Y_SNAPSHOTS).
 *
 * Usage: BSC_LOCAL_INTEGRATION=1 php tests/storefront-a11y-snapshot.php <key> <uri> <out-dir> [cart] [guide]
 *   cart  adds one in-stock simple product to an in-memory cart (no session row, no cookie).
 *   guide turns the skin guide on for this process only and shows it as the page content.
 * Keys used by the spec: inicio, categoria, busqueda, checkout, login, registro, contacto, guia.
 *
 * Guest only and read-only: mail, outbound HTTP and cron scheduling are blocked, analytics stay off
 * without a consent cookie, and redirects are reported instead of followed.
 */
if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) || count( $argv ) < 4 ) {
	exit( 1 );
}
$GLOBALS['bsc_snapshot'] = array(
	'key'   => preg_replace( '/[^a-z0-9-]/', '', strtolower( $argv[1] ) ),
	'uri'   => $argv[2],
	'out'   => rtrim( $argv[3], '/\\' ),
	'cart'  => in_array( 'cart', $argv, true ),
	'guide' => in_array( 'guide', $argv, true ),
);
$GLOBALS['wp_filter']['pre_wp_mail'][10][]        = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][10][]   = array( 'function' => static fn() => new WP_Error( 'bsc_blocked', 'blocked' ), 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_schedule_event'][10][] = array( 'function' => static fn() => false, 'accepted_args' => 1 );

$bsc_snapshot_query = (string) parse_url( $GLOBALS['bsc_snapshot']['uri'], PHP_URL_QUERY );
$_GET               = array();
parse_str( $bsc_snapshot_query, $_GET );
$_REQUEST                   = $_GET;
$_SERVER['REQUEST_URI']     = $GLOBALS['bsc_snapshot']['uri'];
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['HTTP_HOST']       = 'bsc.local';
$_SERVER['SERVER_NAME']     = 'bsc.local';
$_SERVER['PHP_SELF']        = '/index.php';
$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = dirname( __DIR__, 4 ) . '/index.php';

require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
add_filter( 'wp_using_themes', '__return_true' );
remove_action( 'template_redirect', 'bsc_maybe_render_parking_page', 0 );
add_filter( 'pre_option_woocommerce_coming_soon', static fn() => 'no' );
add_filter(
	'wp_redirect',
	static function ( $to ) {
		fwrite( STDERR, 'REDIRECT ' . wp_make_link_relative( (string) $to ) . "\n" );
		return false;
	}
);
if ( $GLOBALS['bsc_snapshot']['guide'] ) {
	add_filter( 'pre_option_bsc_skin_guide_enabled', static fn() => 1 );
	add_filter( 'the_content', static fn() => do_shortcode( '[bsc_guia_piel]' ), 99 );
}
if ( $GLOBALS['bsc_snapshot']['cart'] && function_exists( 'WC' ) && WC()->session ) {
	// The session would be written at shutdown; keep the cart in memory only.
	remove_action( 'shutdown', array( WC()->session, 'save_data' ), 20 );
	add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
	$bsc_snapshot_ids = wc_get_products( array( 'status' => 'publish', 'stock_status' => 'instock', 'type' => 'simple', 'limit' => 1, 'return' => 'ids' ) );
	if ( $bsc_snapshot_ids ) {
		WC()->cart->add_to_cart( $bsc_snapshot_ids[0], 1 );
	}
	remove_action( 'shutdown', array( WC()->session, 'save_data' ), 20 );
}

wp();
$GLOBALS['bsc_snapshot_html'] = '';
ob_start(
	static function ( string $chunk ): string {
		$GLOBALS['bsc_snapshot_html'] .= $chunk;
		return '';
	}
);
register_shutdown_function(
	static function (): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			remove_action( 'shutdown', array( WC()->session, 'save_data' ), 20 );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		$file = $GLOBALS['bsc_snapshot']['out'] . '/' . $GLOBALS['bsc_snapshot']['key'] . '.html';
		if ( '' !== $GLOBALS['bsc_snapshot_html'] ) {
			file_put_contents( $file, $GLOBALS['bsc_snapshot_html'] );
		}
		echo 'WROTE ' . basename( $file ) . ' ' . strlen( $GLOBALS['bsc_snapshot_html'] ) . " bytes\n";
	},
	0
);
require ABSPATH . WPINC . '/template-loader.php';
