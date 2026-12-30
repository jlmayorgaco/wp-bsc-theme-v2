<?php
/** Forms: stored leads survive mail failures, repeated sign-ups and rate limits. Synthetic data only. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['bsc_mail_result'] = false;
$GLOBALS['bsc_mail_calls']  = 0;
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_wp_mail', static function () { ++$GLOBALS['bsc_mail_calls']; return $GLOBALS['bsc_mail_result']; }, PHP_INT_MAX );
add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
add_filter( 'wp_die_ajax_handler', static fn() => static function () { throw new RuntimeException( 'wp_die' ); }, PHP_INT_MAX );
function bsc_chk( bool $ok, string $label ): void {
	if ( ! $ok ) { throw new RuntimeException( 'FAIL ' . $label ); }
	echo "PASS $label\n";
}
function bsc_submit( string $fn, array $post ): array {
	$_POST = $post + array( 'nonce' => wp_create_nonce( 'bsc_ajax_action' ) );
	$_REQUEST = $_POST;
	ob_start();
	try { $fn(); } catch ( RuntimeException $e ) { /* wp_die after JSON */ }
	$out = ob_get_clean();
	$json = json_decode( (string) $out, true );
	return is_array( $json ) ? $json : array( 'success' => null, 'raw' => 'unparseable' );
}
function bsc_reset_rl(): void {
	foreach ( array( 'contact', 'contact_status', 'newsletter', 'creator' ) as $scope ) { delete_transient( bsc_rate_limit_key( $scope ) ); }
}
function bsc_clean(): void {
	foreach ( array( 'bsc_contact_messages' => 'email', 'bsc_newsletter_subscribers' => 'email', 'bsc_creator_applications' => 'email' ) as $opt => $col ) {
		$rows = get_option( $opt, array() );
		$rows = array_values( array_filter( is_array( $rows ) ? $rows : array(), static fn( $r ) => ! is_array( $r ) || false === strpos( (string) ( $r[ $col ] ?? '' ), '@example.invalid' ) ) );
		update_option( $opt, $rows, false );
	}
}
function bsc_count( string $opt, string $needle ): int {
	$n = 0;
	foreach ( (array) get_option( $opt, array() ) as $r ) { if ( is_array( $r ) && false !== stripos( (string) ( $r['email'] ?? '' ), $needle ) ) { ++$n; } }
	return $n;
}
wp_set_current_user( 0 );
$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
bsc_clean();
try {
	// Contact: mail failure keeps the lead, tells the person kindly, admin sees "fallo".
	bsc_reset_rl();
	$GLOBALS['bsc_mail_result'] = false;
	$r = bsc_submit( 'bsc_contact_form_submit', array( 'bsc_name' => 'Prueba QA', 'bsc_email' => 'qa-contact@example.invalid', 'bsc_message' => 'Mensaje de prueba sin datos reales.' ) );
	bsc_chk( true === ( $r['success'] ?? null ), 'Contact answers success when wp_mail fails' );
	bsc_chk( false !== stripos( (string) ( $r['data']['message'] ?? '' ), 'guardado' ) && false === stripos( (string) ( $r['data']['message'] ?? '' ), 'error' ), 'Contact failure copy is kind and honest' );
	$rows = array_values( array_filter( bsc_contact_get_messages(), static fn( $m ) => 'qa-contact@example.invalid' === $m['email'] ) );
	bsc_chk( 1 === count( $rows ) && false === $rows[0]['mail_sent'] && 'new' === $rows[0]['status'], 'Contact lead stored with mail_sent=false for the admin' );
	$ref = $r['data']['ref'];
	bsc_chk( wp_is_uuid( $ref, 4 ) && $ref === $rows[0]['id'] && str_contains( $r['data']['message'], $rows[0]['date'] ), 'Stored receipt with timestamp despite mail failure' );
	$lookup = array( 'ref' => $ref, 'email' => strtoupper( $rows[0]['email'] ) );
	$r = bsc_submit( 'bsc_contact_status', $lookup );
	bsc_chk( $r['success'] && array( 'message' ) === array_keys( $r['data'] ) && str_starts_with( $r['data']['message'], 'Recibido.' ), 'Lookup only returns public status' );
	$wrong = bsc_submit( 'bsc_contact_status', array( 'email' => 'other@example.invalid' ) + $lookup );
	$invalid = bsc_submit( 'bsc_contact_status', array( 'ref' => array() ) + $lookup );
	bsc_chk( ! $wrong['success'] && $wrong === $invalid, 'Same failure for incorrect email and invalid reference' );
	$all = bsc_contact_get_messages();
	$index = array_search( $ref, array_column( $all, 'id' ), true );
	$all[ $index ]['status'] = 'in_progress';
	bsc_contact_save_messages( $all );
	$r = bsc_submit( 'bsc_contact_status', $lookup );
	bsc_chk( $r['success'] && str_starts_with( $r['data']['message'], 'En seguimiento.' ), 'Admin change is visible' );
	// Contact: success marks mail_sent.
	bsc_reset_rl();
	$GLOBALS['bsc_mail_result'] = true;
	$r = bsc_submit( 'bsc_contact_form_submit', array( 'bsc_name' => 'Prueba QA', 'bsc_email' => 'qa-contact2@example.invalid', 'bsc_message' => 'Segundo mensaje de prueba.' ) );
	$rows = array_values( array_filter( bsc_contact_get_messages(), static fn( $m ) => 'qa-contact2@example.invalid' === $m['email'] ) );
	bsc_chk( true === $r['success'] && 1 === count( $rows ) && true === $rows[0]['mail_sent'], 'Contact success marks mail_sent=true' );
	// Contact: rate limit blocks the second hit inside the window but the first lead stays.
	$r = bsc_submit( 'bsc_contact_form_submit', array( 'bsc_name' => 'Prueba QA', 'bsc_email' => 'qa-contact3@example.invalid', 'bsc_message' => 'Tercer mensaje de prueba.' ) );
	bsc_chk( false === $r['success'] && 'rate_limited' === ( $r['data']['status'] ?? '' ) && 0 === bsc_count( 'bsc_contact_messages', 'qa-contact3@' ), 'Contact rate limit rejects and stores nothing' );
	// Contact: invalid data never stores.
	bsc_reset_rl();
	$r = bsc_submit( 'bsc_contact_form_submit', array( 'bsc_name' => 'Q', 'bsc_email' => 'x@example.invalid', 'bsc_message' => 'corto' ) );
	bsc_chk( false === $r['success'], 'Contact validation rejects short input' );

	// Newsletter: repeated sign-up (different case) stays single and releases the lock.
	bsc_reset_rl();
	$GLOBALS['bsc_mail_result'] = false;
	$r = bsc_submit( 'bsc_newsletter_subscribe', array( 'email' => 'qa-news@example.invalid' ) );
	bsc_chk( true === $r['success'] && 1 === bsc_count( 'bsc_newsletter_subscribers', 'qa-news@' ), 'Newsletter stores the lead even if wp_mail fails' );
	bsc_reset_rl();
	$r = bsc_submit( 'bsc_newsletter_subscribe', array( 'email' => 'QA-News@Example.invalid' ) );
	bsc_chk( true === $r['success'] && 1 === bsc_count( 'bsc_newsletter_subscribers', 'qa-news@' ), 'Newsletter does not duplicate the same address in another case' );
	bsc_reset_rl();
	$before = $GLOBALS['bsc_mail_calls'];
	bsc_submit( 'bsc_newsletter_subscribe', array( 'email' => 'qa-news@example.invalid' ) );
	bsc_chk( $before === $GLOBALS['bsc_mail_calls'], 'Repeated newsletter sign-up sends no new notification' );
	global $wpdb;
	bsc_chk( 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', 'bsc:' . hash( 'sha224', $wpdb->prefix . ':form-data' ) ) ), 'Form lock is released after a repeated sign-up' );
	$r = bsc_submit( 'bsc_newsletter_subscribe', array( 'email' => 'not-an-email' ) );
	bsc_chk( false === $r['success'], 'Newsletter rejects invalid email' );

	// Creators: persistence, mail flag, duplicate pending application.
	bsc_reset_rl();
	$GLOBALS['bsc_mail_result'] = false;
	$payload = array( 'nombre' => 'Creadora QA', 'email' => 'qa-creator@example.invalid', 'instagram' => 'https://www.instagram.com/qa', 'tiktok' => 'https://www.tiktok.com/@qa', 'mensaje' => 'Mensaje de prueba.' );
	$r = bsc_submit( 'bsc_creator_apply', $payload );
	bsc_chk( true === $r['success'] && 1 === bsc_count( 'bsc_creator_applications', 'qa-creator@' ), 'Creator application stored when wp_mail fails' );
	$stored = array_values( array_filter( (array) get_option( 'bsc_creator_applications', array() ), static fn( $a ) => 'qa-creator@example.invalid' === ( $a['email'] ?? '' ) ) );
	bsc_chk( false === $stored[0]['mail_sent'] && '' !== $stored[0]['id'], 'Creator row has id and mail_sent=false' );
	bsc_reset_rl();
	$GLOBALS['bsc_mail_result'] = true;
	$r = bsc_submit( 'bsc_creator_apply', $payload );
	bsc_chk( true === $r['success'] && 1 === bsc_count( 'bsc_creator_applications', 'qa-creator@' ), 'Pending application is not duplicated' );
	bsc_reset_rl();
	$r = bsc_submit( 'bsc_creator_apply', array( 'email' => 'qa-creator-b@example.invalid' ) + $payload );
	$stored = array_values( array_filter( (array) get_option( 'bsc_creator_applications', array() ), static fn( $a ) => 'qa-creator-b@example.invalid' === ( $a['email'] ?? '' ) ) );
	bsc_chk( 1 === count( $stored ) && true === $stored[0]['mail_sent'], 'Creator success marks mail_sent=true' );
	$r = bsc_submit( 'bsc_creator_apply', array( 'email' => 'qa-creator-c@example.invalid' ) + $payload );
	bsc_chk( false === $r['success'] && 0 === bsc_count( 'bsc_creator_applications', 'qa-creator-c@' ), 'Creator rate limit rejects and stores nothing' );
	bsc_reset_rl();
	$r = bsc_submit( 'bsc_creator_apply', array( 'instagram' => 'https://evil.example/instagram.com' ) + $payload );
	bsc_chk( false === $r['success'], 'Creator rejects non-Instagram host' );

	// Rate limiter: proxy header is ignored without trusted proxy; busy lock answers 503, not 429.
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9';
	bsc_chk( '203.0.113.77' === bsc_get_request_ip(), 'Spoofed forwarding header is ignored without a trusted proxy' );
	unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
	bsc_reset_rl();
	bsc_chk( bsc_rate_limit_passed( 'contact', 1, 60 ) && ! bsc_rate_limit_passed( 'contact', 1, 60 ), 'Limiter allows one and blocks the next' );
} finally {
	bsc_reset_rl();
	bsc_clean();
	echo ( 0 === bsc_count( 'bsc_contact_messages', '@example.invalid' ) + bsc_count( 'bsc_newsletter_subscribers', '@example.invalid' ) + bsc_count( 'bsc_creator_applications', '@example.invalid' ) ) ? "Cleanup OK\n" : "Cleanup INCOMPLETE\n";
}
