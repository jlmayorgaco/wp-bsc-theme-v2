<?php
/** Offline regression. No WordPress installation, HTTP requests, real addresses, orders or mail. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
$clock = 1800000000;
$hooks = $settings = $metrics = array();
$customer = 0;
$mail_attempts = $tests = 0;
$allowed = false;
$gate = true;
$pending_orders = array();
$before_reminder_send = null;
$notices = array();
$stock_cap = 3;

function add_action( $name, $fn, ...$rest ) { $GLOBALS['hooks'][ $name ][] = $fn; }
function add_filter( $name, $fn, ...$rest ) { add_action( $name, $fn ); }
function has_filter( $name, $fn = null ) {
	$list = $GLOBALS['hooks'][ $name ] ?? array();
	return $fn ? in_array( $fn, $list, true ) : (bool) $list;
}
function has_action( $name ) { return has_filter( $name ); }
function apply_filters( $name, $value, ...$args ) {
	foreach ( $GLOBALS['hooks'][ $name ] ?? array() as $fn ) {
		$value = $fn( $value, ...$args );
	}
	return $value;
}
function get_option( $name, $default = false ) { return $GLOBALS['settings'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload ) { $GLOBALS['settings'][ $name ] = $value; }
function current_time( $format ) { return 'mysql' === $format ? gmdate( 'Y-m-d H:i:s', $GLOBALS['clock'] ) : $GLOBALS['clock']; }
function get_current_user_id() { return $GLOBALS['customer']; }
function get_userdata( $id ) { return (object) array( 'user_email' => 'account' . $id . '@example.invalid' ); }
function sanitize_email( $v ) { return $v; }
function is_email( $v ) { return (bool) filter_var( $v, FILTER_VALIDATE_EMAIL ); }
function wp_cache_delete( ...$args ) {}
function wp_generate_password( ...$args ) { return str_repeat( 'a', 32 ); }
function check_ajax_referer( ...$args ) {}
function wp_send_json_success( $data ) { throw new CaptureResult( $data['captured'] ? 'yes' : 'no' ); }
function wp_strip_all_tags( $text ) { return strip_tags( $text ); }
function get_permalink( $id ) { return ''; }
function wp_get_attachment_image_url( ...$args ) { return ''; }
function wc_get_checkout_url() { return '/checkout/'; }
function wc_get_page_permalink( $page ) { return '/shop/'; }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function wc_price( $value ) { return (string) $value; }
function bsc_metrics_record_counter( $key ) { $GLOBALS['metrics'][] = $key; }
function bsc_send_email_from_template( ...$args ) { return true; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function WC() { return $GLOBALS['wc']; }
function wc_get_order( $id ) { return new WC_Order(); }
function wc_get_orders( $args ) {
	// La consulta de compras recientes es la única que filtra por fecha.
	return isset( $args['date_created'] ) ? ( $GLOBALS['recent_orders'] ?? array() ) : $GLOBALS['pending_orders'];
}
function wp_salt( $scheme = 'auth' ) { return 'synthetic-salt'; }
function wc_get_product( $id ) { return 42 === $id ? new WC_Product() : ( 43 === $id ? new WC_Product( false ) : false ); }
function wc_add_notice( $message, $type = 'success' ) { $GLOBALS['notices'][] = $message; }
function wc_notice_count( $type ) { return count( $GLOBALS['notices'] ); }
function bsc_get_free_shipping_progress_payload() { return array( 'message' => 'Te faltan 215 para el envío gratis.' ); }
function bsc_cart_item_stock_key( $line ) { return $line['bsc_product_variant_key']; }
function bsc_cart_item_has_enough_stock( $line, $qty ) { return $qty <= $GLOBALS['stock_cap']; }
function bsc_build_product_variant_cart_item_data( $id, $item ) {
	if ( 'small' !== $item['bsc_product_variant_key'] ) {
		return new WP_Error();
	}
	return array( 'bsc_product_variant_key' => 'small', 'bsc_product_variant_price' => 85 );
}
function bsc_marketing_reminder_context( ...$args ) { return array(); }
function bsc_marketing_reminder_send( $kind, $subject, $send ) {
	$decision = apply_filters( 'bsc_cart_reminder_allowed', true );
	if ( true !== $decision ) {
		return 'issue_open' === $decision ? 'suppressed' : 'blocked';
	}
	if ( is_callable( $GLOBALS['before_reminder_send'] ) ) {
		( $GLOBALS['before_reminder_send'] )();
	}
	$sent = $send(); // The template adapter is a local stub; no mail transport is invoked.
	if ( true === $sent ) {
		++$GLOBALS['mail_attempts'];
		return 'sent';
	}
	return 'failed';
}

final class CaptureResult extends RuntimeException {}
final class WP_Error {}
final class BSC_DB_Lock {
	public static function run( $resource, $callback, $timeout ) { return $callback(); }
}
final class WC_Order {
	public function get_meta( $key, $single ) { return ''; }
	public function get_items() { return array( new class {
		public function get_product_id() { return 42; }
		public function get_variation_id() { return 0; }
		public function get_meta( $key, $single ) { return $GLOBALS['option'] ?? 'small'; }
	} ); }
	public function get_customer_id() { return 12; }
	public function get_billing_email() { return 'different@example.invalid'; }
}
function bsc_analytics_is_checkout_order( $order ) { return true; }
function bsc_analytics_order_is_paid( $order ) { return ! empty( $GLOBALS['verified'] ); }
final class WC_Product {
	public function __construct( private bool $stocked = true ) {}
	public function get_parent_id() { return 0; }
	public function is_purchasable() { return true; }
	public function is_in_stock() { return $this->stocked; }
	public function is_sold_individually() { return false; }
	public function has_enough_stock( $quantity ) { return true; }
	public function get_name() { return 'Product'; }
	public function get_id() { return 42; }
	public function get_price() { return 120; }
	public function get_price_html() { return '85'; }
	public function get_image_id() { return 0; }
}
final class RecoveryTestCart {
	public array $lines = array();
	public int $fail_at = 0;
	public function get_cart() { return $this->lines; }
	public function is_empty() { return ! $this->lines; }
	public function get_total() { return '85'; }
	public function remove_cart_item( $key ) { unset( $this->lines[ $key ] ); }
	public function add_to_cart( $id, $qty, $variation, $attributes, $options ) {
		if ( count( $this->lines ) + 1 === $this->fail_at ) {
			return false;
		}
		$key = 'item' . count( $this->lines );
		$this->lines[ $key ] = $options + array( 'product_id' => $id, 'data' => new WC_Product(), 'quantity' => $qty );
		return $key;
	}
}

function expect_recovery( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$GLOBALS['tests'];
	echo "PASS $message\n";
}
function capture_test_cart(): bool {
	try {
		bsc_abandoned_cart_capture();
	} catch ( CaptureResult $result ) {
		return 'yes' === $result->getMessage();
	}
	throw new RuntimeException( 'Missing capture result' );
}

require dirname( __DIR__ ) . '/inc/abandoned-cart.php';
$cart = new RecoveryTestCart();
$wc = (object) array( 'cart' => $cart );
$cart->add_to_cart( 42, 1, 0, array(), array( 'bsc_product_variant_key' => 'small', 'bsc_product_variant_price' => 85 ) );
$_POST = array( 'email' => 'form@example.invalid', 'phone' => '000', 'name' => 'Form' );
expect_recovery( ! capture_test_cart() && ! bsc_abandoned_cart_get_rows(), 'Guest form data alone cannot create a record' );
$customer = 12;
expect_recovery( ! capture_test_cart(), 'No adapter means no capture for an account either' );

add_filter( 'bsc_abandoned_cart_email_consent', static function () {
	if ( 'exception' === $GLOBALS['allowed'] ) {
		throw new RuntimeException();
	}
	return $GLOBALS['allowed'];
} );
$allowed = true;
expect_recovery( ! capture_test_cart(), 'A permission check alone cannot bypass the shared contact gate' );
add_filter( 'bsc_cart_reminder_allowed', static fn() => $GLOBALS['gate'] );
add_action( 'bsc_cart_reminder_outcome', static function () {} );
foreach ( array( false, 'yes', 'exception' ) as $allowed ) {
	expect_recovery( ! capture_test_cart(), 'False, ambiguous or unavailable permission stops capture' );
}
$allowed = true;
expect_recovery( capture_test_cart(), 'Verified permission and the shared gate allow a snapshot' );
$row = bsc_abandoned_cart_get_rows()[0];
$token = $row['token'];
expect_recovery( 'account12@example.invalid' === $row['email'] && ! isset( $row['phone'] ) && ! isset( $row['name'] ), 'Checkout fields are ignored' );
expect_recovery( 'small' === $row['items'][0]['bsc_product_variant_key'] && 85.0 === $row['items'][0]['unit_price'], 'Snapshot records the actual selection and price' );
expect_recovery( bsc_abandoned_cart_can_contact( true, $row ), 'No current payment order leaves the cart eligible' );
$pending_orders = array( new WC_Order() );
expect_recovery( ! bsc_abandoned_cart_can_contact( true, $row ), 'An existing pending order suppresses cart contact' );
$pending_orders = false;
expect_recovery( ! bsc_abandoned_cart_can_contact( true, $row ), 'Unavailable current order list fails closed' );
$pending_orders = array();
expect_recovery( capture_test_cart() && 1 === count( bsc_abandoned_cart_get_rows() ), 'A second capture updates the same snapshot' );
$cart->lines = array();
$clock += 5 * HOUR_IN_SECONDS;
$allowed = false;
bsc_abandoned_cart_scheduled();
expect_recovery( ! $mail_attempts, 'Revocation before processing stops the reminder' );
$allowed = true;
bsc_abandoned_cart_scheduled();
expect_recovery( ! $mail_attempts && ! bsc_abandoned_cart_get_rows()[0]['token'], 'Granting a new permission does not revive a revoked snapshot' );
bsc_abandoned_cart_save_rows( array( $row ) );
foreach ( array( 'authorized_at' => '', 'email' => 'new@example.invalid', 'converted_at' => 'done', 'recovered_at' => 'done', 'updated_at' => '2001-01-01 00:00:00' ) as $field => $value ) {
	$test = array_merge( $row, array( $field => $value ) );
	expect_recovery( ! bsc_abandoned_cart_can_contact( true, $test ), "Reminder blocked for $field" );
}
foreach ( array( 'product_id' => 999, 'quantity' => 4, 'bsc_product_variant_key' => 'deleted', 'unit_price' => 35 ) as $field => $value ) {
	$test = $row;
	$test['items'][0][ $field ] = $value;
	expect_recovery( ! bsc_abandoned_cart_can_contact( true, $test ), "Unavailable selection blocked for $field" );
}
$test = $row;
$test['items'] = array_fill( 0, 4, $row['items'][0] );
expect_recovery( ! bsc_abandoned_cart_available_items( $test ), 'Combined quantities cannot exceed the stock pool' );
$gate = 'issue_open';
bsc_abandoned_cart_scheduled();
expect_recovery( ! $mail_attempts && ! empty( bsc_abandoned_cart_get_rows()[0]['suppressed_at'] ), 'A support issue suppresses contact' );
$gate = 'withdrawn';
bsc_abandoned_cart_scheduled();
$gate = true;
bsc_abandoned_cart_scheduled();
expect_recovery( ! $mail_attempts && ! empty( bsc_abandoned_cart_get_rows()[0]['stopped_at'] ), 'A permanent opt-out cannot rearm a previous snapshot' );
bsc_abandoned_cart_save_rows( array( $row ) );
bsc_abandoned_cart_cancel_empty();
bsc_abandoned_cart_scheduled();
expect_recovery( ! $mail_attempts && ! bsc_abandoned_cart_get_rows()[0]['token'], 'Removing the last item cancels the previous snapshot' );
bsc_abandoned_cart_save_rows( array( $row ) );
$gate = true;
expect_recovery( ! bsc_abandoned_cart_restore( $token ), 'An unsent token cannot be redeemed' );
$pending_orders = array();
$before_reminder_send = static function (): void { $GLOBALS['pending_orders'] = array( new WC_Order() ); };
bsc_abandoned_cart_scheduled();
expect_recovery( ! $mail_attempts && empty( bsc_abandoned_cart_get_rows()[0]['reminded_at'] ), 'A pending order arriving after the initial check blocks the send callback' );
$before_reminder_send = static function (): void { bsc_abandoned_cart_note_order( 9 ); };
$pending_orders = array();
bsc_abandoned_cart_scheduled();
expect_recovery( ! $mail_attempts && ! empty( bsc_abandoned_cart_get_rows()[0]['stopped_at'] ) && empty( bsc_abandoned_cart_get_rows()[0]['converted_at'] ), 'A pending order suppresses the callback without claiming payment' );
$before_reminder_send = null;
$metrics = array();
bsc_abandoned_cart_save_rows( array( $row ) );
bsc_abandoned_cart_scheduled();
expect_recovery( 1 === $mail_attempts, 'The offline sender is reached only once' );
$sent = bsc_abandoned_cart_get_rows()[0];
expect_recovery( ! bsc_abandoned_cart_restore( 'invalid' ), 'Invalid link ignored' );
$customer = 11;
expect_recovery( ! bsc_abandoned_cart_restore( $token ), 'A different account cannot redeem the link' );
$customer = 12;
$allowed = false;
expect_recovery( ! bsc_abandoned_cart_restore( $token ), 'Permission is checked again on recovery' );
$allowed = true;
$clock += 15 * DAY_IN_SECONDS;
expect_recovery( ! bsc_abandoned_cart_restore( $token ), 'Expiry is checked even before cron cleanup' );
$clock -= 15 * DAY_IN_SECONDS;
$test = $sent;
$test['items'][] = $sent['items'][0];
$cart->fail_at = 2;
bsc_abandoned_cart_save_rows( array( $test ) );
expect_recovery( ! bsc_abandoned_cart_restore( $token ) && $cart->is_empty(), 'A partial restore is rolled back' );
$cart->fail_at = 0;
$cart->lines = array();
// Vencimiento del enlace: pasado el plazo (7 días desde el envío) deja de servir y se anula.
bsc_abandoned_cart_save_rows( array( $sent ) );
$clock += 8 * DAY_IN_SECONDS;
expect_recovery( bsc_abandoned_cart_link_expired( $sent ) && ! bsc_abandoned_cart_restore( $token ) && '' === bsc_abandoned_cart_get_rows()[0]['token'], 'An expired link is refused and its token is cleared' );
$clock -= 8 * DAY_IN_SECONDS;
bsc_abandoned_cart_save_rows( array( $sent ) );
expect_recovery( ! bsc_abandoned_cart_link_expired( $sent ) && 7 === bsc_abandoned_cart_link_ttl_days(), 'A fresh link is valid for seven days by default' );
$no_issue = $sent;
$no_issue['reminded_at'] = '';
expect_recovery( bsc_abandoned_cart_link_expired( $no_issue ), 'A link without an issue date is never valid' );

// Consentimiento por canal: el del correo no abre WhatsApp y un canal desconocido se rechaza.
$wa = array_merge( $sent, array( 'channel' => 'whatsapp' ) );
expect_recovery( ! bsc_abandoned_cart_has_permission( $wa ), 'Email permission does not cover WhatsApp' );
add_filter( 'bsc_abandoned_cart_whatsapp_consent', static fn() => $GLOBALS['wa_ok'] );
$wa_ok = true;
expect_recovery( bsc_abandoned_cart_has_permission( $wa ) && ! bsc_abandoned_cart_has_permission( array_merge( $sent, array( 'channel' => 'sms' ) ) ), 'WhatsApp needs its own permission; unknown channels fail' );
$allowed = false;
expect_recovery( ! bsc_abandoned_cart_has_permission( $sent ) && bsc_abandoned_cart_has_permission( $wa ), 'Withdrawing email permission does not remove WhatsApp permission, nor the reverse' );
$allowed = true;
$wa_ok = false;
bsc_abandoned_cart_save_rows( array( $wa ) );
expect_recovery( ! bsc_abandoned_cart_restore( $token ) && $cart->is_empty(), 'A link sent by WhatsApp does not restore without WhatsApp permission' );
bsc_abandoned_cart_save_rows( array( $sent ) );

// Nueva cotización: lo agotado se descarta con aviso amable, el precio vigente manda y la compra no se restringe.
$mixed = $sent;
$gone  = $sent['items'][0];
$gone['product_id'] = 43;
$gone['name'] = 'Producto agotado';
$old_price = $sent['items'][0];
$old_price['unit_price'] = 70.0;
$old_price['name'] = 'Crema';
$mixed['items'] = array( $gone, $old_price );
bsc_abandoned_cart_save_rows( array( $mixed ) );
$notices = array();
expect_recovery( bsc_abandoned_cart_restore( $token ) && 1 === count( $cart->lines ), 'A sold-out item is dropped and the rest is restored' );
expect_recovery( 85 === $cart->lines['item0']['bsc_product_variant_price'], 'The current price replaces the stored one' );
$text = implode( ' | ', $notices );
expect_recovery( str_contains( $text, 'Producto agotado' ) && str_contains( $text, 'Lo sentimos' ) && str_contains( $text, 'Actualizamos el precio de: Crema' ) && str_contains( $text, 'envío gratis' ), 'Customer is told, in Spanish, about the sold-out item, the new price and shipping' );
expect_recovery( ! str_contains( $text, 'teléfono' ) && ! str_contains( $text, 'últim' ), 'Notices carry no pressure or forbidden wording' );
$cart->lines = array();
$mixed['items'] = array( $gone );
bsc_abandoned_cart_save_rows( array( $mixed ) );
$notices = array();
expect_recovery( ! bsc_abandoned_cart_restore( $token ) && $cart->is_empty() && '' !== bsc_abandoned_cart_get_rows()[0]['token'] && 1 === count( $notices ), 'If everything is sold out nothing is added, the token survives and one kind notice appears' );
$qty = $sent;
$qty['items'] = array( $sent['items'][0] );
$qty['items'][0]['quantity'] = 3;
$qty['items'][] = $qty['items'][0] + array();
$stock_cap = 4;
$report = bsc_abandoned_cart_requote_items( $qty );
expect_recovery( 4 === array_sum( array_column( $report['lines'], 'quantity' ) ) && 1 === count( $report['reduced'] ), 'Quantities are trimmed to the shared stock pool and reported' );
$stock_cap = 3;
bsc_abandoned_cart_save_rows( array( $sent ) );
bsc_abandoned_cart_save_rows( array( $sent ) );
expect_recovery( bsc_abandoned_cart_restore( $token ) && 85 === $cart->lines['item0']['bsc_product_variant_price'], 'Correct account restores exact option and price' );
expect_recovery( ! bsc_abandoned_cart_restore( $token ) && 1 === count( $cart->lines ), 'Existing session is left intact' );
$cart->lines = array();
expect_recovery( ! bsc_abandoned_cart_restore( $token ), 'Consumed token cannot be reused with an empty cart' );

$metrics = array();
bsc_abandoned_cart_note_order( 9 );
bsc_abandoned_cart_note_order( 9 );
bsc_abandoned_cart_mark_converted( 9 );
expect_recovery( array( 'abandoned_cart_order' ) === $metrics, 'A repeated checkout and an unverified payment count just one order' );
$verified = true;
bsc_abandoned_cart_mark_converted( 10 );
expect_recovery( empty( bsc_abandoned_cart_get_rows()[0]['converted_at'] ), 'An unrelated payment never claims another order' );
bsc_abandoned_cart_mark_converted( 9 );
bsc_abandoned_cart_mark_converted( 9 );
bsc_abandoned_cart_scheduled();
expect_recovery( 1 === $mail_attempts && array( 'abandoned_cart_order', 'abandoned_cart_paid', 'abandoned_cart_recovered_paid' ) === $metrics, 'Only a restored and verified cart counts once even after retries' );
$metrics = array();
$option = 'different';
bsc_abandoned_cart_save_rows( array( $row ) );
bsc_abandoned_cart_note_order( 11 );
bsc_abandoned_cart_mark_converted( 11 );
expect_recovery( ! $metrics && ! empty( bsc_abandoned_cart_get_rows()[0]['stopped_at'] ), 'Different items stop contact without attributing the purchase' );
$option = 'small';
bsc_abandoned_cart_save_rows( array( $row, $row ) );
bsc_abandoned_cart_note_order( 12 );
bsc_abandoned_cart_mark_converted( 12 );
expect_recovery( array( 'abandoned_cart_order', 'abandoned_cart_paid' ) === $metrics, 'Duplicate records cannot inflate payments or link recoveries' );
$cart->add_to_cart( 42, 1, 0, array(), array( 'bsc_product_variant_key' => 'small', 'bsc_product_variant_price' => 85 ) );
expect_recovery( ! capture_test_cart(), 'An old tab cannot rearm a converted cart' );
unset( $hooks['bsc_cart_reminder_allowed'] );
bsc_abandoned_cart_save_rows( array( $row ) );
expect_recovery( 0 === bsc_process_abandoned_carts() && 1 === $mail_attempts, 'Direct worker with no contact adapter remains inactive' );
$clock += 15 * DAY_IN_SECONDS;
bsc_abandoned_cart_scheduled();
expect_recovery( ! bsc_abandoned_cart_get_rows() && 1 === $mail_attempts, 'Retention cleanup continues without any provider' );
$date = static fn( $minutes ) => gmdate( 'Y-m-d H:i:s', $GLOBALS['clock'] - 8 * DAY_IN_SECONDS + $minutes * MINUTE_IN_SECONDS );
$base = array( 'updated_at' => $date( 0 ), 'measure_steps' => true );
bsc_abandoned_cart_save_rows( array(
	$base + array( 'checkout_at' => $date( 90 ), 'converted_at' => $date( 2000 ) ),
	$base + array( 'stopped_at' => $date( 10 ), 'emptied_at' => $date( 10 ) ),
	array( 'updated_at' => $date( 0 ) ),
	array( 'updated_at' => current_time( 'mysql' ), 'measure_steps' => true ),
) );
$windows = bsc_abandoned_cart_windows( '2000-01-01', '2099-01-01' );
expect_recovery( 2 === $windows['m30']['eligible'] && 1 === $windows['m30']['unlinked'] && 1 === $windows['m30']['emptied'], 'Immature and legacy snapshots stay out of the 30-minute window' );
expect_recovery( 1 === $windows['h24']['ordered'] && 1 === $windows['h24']['paid_later'] && ! $windows['h24']['paid'], 'A late payment never changes the 24-hour state' );
expect_recovery( 1 === $windows['d7']['paid'] && ! $windows['d7']['paid_later'], 'Seven-day window sees the verified late payment' );
// BSC-13: compra reciente, baja explícita y grupo de control.
add_filter( 'bsc_cart_reminder_allowed', static fn() => $GLOBALS['gate'] );
$clock    = 1800000000 + 5 * HOUR_IN_SECONDS;
$customer = 12;
$allowed  = true;
$gate     = true;
$verified = false;
$recent_orders = array( 99 );
expect_recovery( bsc_abandoned_cart_has_recent_purchase( $row ) && ! bsc_abandoned_cart_can_contact( true, $row ), 'A purchase after the snapshot suppresses the reminder' );
$recent_orders = false;
expect_recovery( bsc_abandoned_cart_has_recent_purchase( $row ), 'Unreadable purchase history fails closed' );
$recent_orders = array();
bsc_abandoned_cart_save_rows( array( $sent ) );
bsc_abandoned_cart_revoke_on_withdrawn( array( 'user_id' => 12 ) );
$cart->lines = array();
expect_recovery( '' === bsc_abandoned_cart_get_rows()[0]['token'] && ! bsc_abandoned_cart_restore( $token ), 'An opt-out revokes a delivered link, even if permission returns' );
bsc_abandoned_cart_save_rows( array( $row ) );
expect_recovery( '' === bsc_abandoned_cart_group( 12 ), 'Control group is off by default' );
$settings['bsc_abandoned_cart_control_percent'] = 50;
$group = bsc_abandoned_cart_group( 12 );
expect_recovery( in_array( $group, array( 'control', 'treatment' ), true ) && bsc_abandoned_cart_group( 12 ) === $group, 'Assignment is stable per account' );
$before  = $mail_attempts;
$metrics = array();
bsc_abandoned_cart_scheduled();
bsc_abandoned_cart_scheduled();
$assigned = bsc_abandoned_cart_get_rows()[0];
expect_recovery( $group === $assigned['group'] && 1 === count( array_keys( $metrics, 'abandoned_cart_group_' . $group, true ) ), 'Each snapshot is assigned and counted once' );
expect_recovery( $mail_attempts - $before === ( 'control' === $group ? 0 : 1 ), 'The control group is never contacted; treatment is contacted once' );
$report = bsc_abandoned_cart_experiment_report();
expect_recovery( false === $report['comparable'] && null === $report['groups']['control']['people'] && null === $report['margin'], 'Small or immature groups publish no figures' );
echo "Cart recovery checks passed: $tests\n";
