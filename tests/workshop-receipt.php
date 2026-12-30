<?php
/** Isolated test, run with php tests/workshop-receipt.php. */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
$actions = array();
$ga = $meta = false;
$wc = (object) array( 'session' => new class {
	public $values = array();
	public $started = false;
	public function get( $key ) { return $this->values[ $key ] ?? null; }
	public function set( $key, $value ) { $this->values[ $key ] = $value; }
	public function __unset( $key ) { unset( $this->values[ $key ] ); }
	public function has_session() { return $this->started; }
	public function set_customer_session_cookie( $active ) { $this->started = $active; }
} );
function WC() { return $GLOBALS['wc']; }
function add_action( $name, $callback ) { $GLOBALS['actions'][ $name ] = $callback; }
function bsc_ga4_has_consent() { return $GLOBALS['ga']; }
function bsc_meta_has_consent() { return $GLOBALS['meta']; }
function bsc_workshops_is_page() { return true; }
function is_cart() { return false; }
function bsc_ga4_json_tag( $id, $data ) { return json_encode( $data ); }
function receipt_check( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}
function receipt_read() {
	ob_start();
	$GLOBALS['actions']['wp_footer']();
	return ob_get_clean();
}
require dirname( __DIR__ ) . '/plugins/talleres/analytics.php';
bsc_workshops_track_result( 'waiting', 51 );
receipt_check( ! $wc->session->started && '' === receipt_read(), 'No session without consent' );
$ga = true;
foreach ( array( 'existing', 'closed', 'received', 'rate', 'full', 'invalid' ) as $status ) {
	bsc_workshops_track_result( $status, 51 );
	receipt_check( '' === receipt_read(), 'Unexpected event on ' . $status );
}
bsc_workshops_track_result( 'waiting', 51 );
receipt_check( $wc->session->started, 'New visitor can retrieve the receipt after redirect' );
$data = json_decode( receipt_read(), true );
receipt_check( 'generate_lead' === $data['event'] && $data['ga'] && ! $data['meta'], 'Only the requested channel' );
receipt_check( array( 'workshop_id' => '51', 'lead_source' => 'workshop_waitlist' ) === $data['data'], 'No personal data' );
receipt_check( '' === receipt_read(), 'No duplicate on reload' );
bsc_workshops_track_result( 'waiting', 51 );
$wc->session->values['bsc_workshop_receipt']['expires'] = time() - 1;
receipt_check( '' === receipt_read() && ! $wc->session->values, 'Discard expired receipt' );
echo "Workshop waitlist receipts OK\n";
