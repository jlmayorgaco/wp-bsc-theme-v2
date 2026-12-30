<?php
/**
 * Concurrent public-form fixture, orchestrated by tools/test-form-concurrency.js.
 * Real handlers run in separate PHP processes against the local database; rows
 * use synthetic loadtest+*@example.invalid emails and are removed in cleanup.
 */
if ( PHP_SAPI !== 'cli' || getenv( 'BSC_LOCAL_INTEGRATION' ) !== '1' ) { exit( 1 ); }
ob_start();
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( wp_parse_url( home_url(), PHP_URL_HOST ) !== 'bsc.local' ) { exit( 1 ); }
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'pre_http_request', static function () { return new WP_Error( 'test_network_blocked' ); }, PHP_INT_MAX );
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', static function () { return static function () { throw new RuntimeException( 'bsc_ajax_done' ); }; } );

$mode  = $argv[1] ?? '';
$state = json_decode( getenv( 'BSC_TEST_STATE' ) ?: '{}', true );
$tag   = $state['tag'] ?? '';
$stores = array(
	'newsletter' => array( 'option' => 'bsc_newsletter_subscribers', 'field' => 'email' ),
	'contact'    => array( 'option' => 'bsc_contact_messages', 'field' => 'email' ),
	'creators'   => array( 'option' => 'bsc_creator_applications', 'field' => 'email' ),
);
function bsc_load_email( string $tag, int $n ): string { return 'loadtest+' . $tag . '-' . $n . '@example.invalid'; }
function bsc_load_count( string $option, string $tag ): int {
	wp_cache_delete( 'alloptions', 'options' ); wp_cache_delete( $option, 'options' );
	$rows = get_option( $option, array() );
	$n = 0;
	foreach ( is_array( $rows ) ? $rows : array() as $row ) { if ( is_array( $row ) && str_contains( (string) ( $row['email'] ?? '' ), 'loadtest+' . $tag . '-' ) ) { ++$n; } }
	return $n;
}
function bsc_load_users( string $tag ): array {
	global $wpdb;
	return $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_email LIKE %s", $wpdb->esc_like( 'loadtest+' . $tag . '-' ) . '%' ) );
}

if ( 'setup' === $mode ) {
	echo wp_json_encode( array( 'tag' => strtolower( wp_generate_password( 8, false ) ) ) ) . PHP_EOL;
} elseif ( 'worker' === $mode ) {
	$form = $argv[2] ?? ''; $i = (int) ( $argv[3] ?? 0 );
	// A distinct client address per worker keeps the per-IP rate limit out of the measurement.
	$_SERVER['REMOTE_ADDR'] = '10.99.' . ( crc32( $tag ) % 200 ) . '.' . ( $i + 1 );
	$_SERVER['HTTP_USER_AGENT'] = 'bsc-load-test';
	wp_load_alloptions(); bsc_newsletter_get_subscribers(); bsc_contact_get_messages(); // identical stale caches before release
	$nonce = wp_create_nonce( 'bsc_ajax_action' );
	$_POST = array( 'nonce' => $nonce ); $_REQUEST = $_POST;
	if ( 'newsletter' === $form ) {
		$_POST['email'] = bsc_load_email( $tag, $i % 6 ); // 8 workers, 6 unique addresses
	} elseif ( 'contact' === $form ) {
		$_POST += array( 'bsc_name' => 'Prueba carga', 'bsc_email' => bsc_load_email( $tag, $i ), 'bsc_message' => 'Mensaje de prueba de carga ' . $i );
	} elseif ( 'creators' === $form ) {
		$_POST += array( 'nombre' => 'Prueba carga', 'email' => bsc_load_email( $tag, $i ), 'instagram' => 'https://instagram.com/loadtest' . $i, 'tiktok' => 'https://tiktok.com/@loadtest' . $i, 'mensaje' => 'Solicitud de prueba ' . $i );
	}
	$_REQUEST = $_POST;
	while ( microtime( true ) < (float) $state['start'] ) { usleep( 5000 ); }
	$t = microtime( true ); $out = array();
	try {
		if ( 'newsletter' === $form ) { bsc_newsletter_subscribe(); }
		elseif ( 'contact' === $form ) { bsc_contact_form_submit(); }
		elseif ( 'creators' === $form ) { bsc_creator_apply(); }
		elseif ( in_array( $form, array( 'register', 'register_legacy' ), true ) ) {
			$email = bsc_load_email( $tag, 0 ); // every worker races for the same account
			if ( 'register' === $form ) {
				$r = bsc_register_customer( array( 'email' => $email, 'password' => wp_generate_password( 24 ), 'first_name' => 'Prueba' ) );
			} else { // the pre-fix sequence from page-register.php
				$r = email_exists( $email ) ? new WP_Error( 'email_exists' ) : wp_insert_user( array( 'user_login' => $email, 'user_pass' => wp_generate_password( 24 ), 'user_email' => $email, 'role' => 'customer' ) );
			}
			$out = array( 'success' => ! is_wp_error( $r ) );
		}
	} catch ( RuntimeException $e ) {
		if ( 'bsc_ajax_done' !== $e->getMessage() ) { throw $e; }
		$out = (array) json_decode( trim( ob_get_contents() ), true );
	}
	ob_end_clean();
	echo wp_json_encode( array( 'success' => ! empty( $out['success'] ), 'ms' => (int) round( ( microtime( true ) - $t ) * 1000 ) ) ) . PHP_EOL;
} elseif ( 'verify' === $mode ) {
	$r = array();
	foreach ( $stores as $name => $s ) { $r[ $name ] = bsc_load_count( $s['option'], $tag ); }
	$r['users'] = count( bsc_load_users( $tag ) );
	echo wp_json_encode( $r ) . PHP_EOL;
} elseif ( 'cleanup' === $mode ) {
	foreach ( $stores as $s ) {
		if ( ! bsc_form_data_lock() ) { fwrite( STDERR, "lock busy\n" ); continue; }
		$rows = get_option( $s['option'], array() );
		$keep = array_values( array_filter( is_array( $rows ) ? $rows : array(), static fn( $row ) => ! ( is_array( $row ) && str_contains( (string) ( $row['email'] ?? '' ), 'loadtest+' . $tag . '-' ) ) ) );
		if ( count( $keep ) !== count( $rows ) ) { update_option( $s['option'], $keep, false ); }
		BSC_DB_Lock::release( 'form-data' );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( bsc_load_users( $tag ) as $id ) { wp_delete_user( (int) $id ); }
	global $wpdb;
	for ( $i = 1; $i <= 12; $i++ ) {
		$_SERVER['REMOTE_ADDR'] = '10.99.' . ( crc32( $tag ) % 200 ) . '.' . $i;
		foreach ( array( 'newsletter', 'contact', 'creator' ) as $scope ) { delete_transient( bsc_rate_limit_key( $scope ) ); }
	}
}
