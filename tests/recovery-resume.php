<?php
/** Offline: reanudación de pedido con dobles sintéticos. Sin WordPress, red, correo ni cobros. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );

$settings = $metrics = $orders = $stored = array();
$authorized = 'synthetic@example.invalid';
$stock = true;
$paid = false;

function add_action( ...$args ) {}
function get_option( $name, $default = false ) { return $GLOBALS['settings'][ $name ] ?? $default; }
function wp_salt( $scheme = 'auth' ) { return 'synthetic-salt'; }
function sanitize_email( $value ) { return $value; }
function wc_get_price_decimals() { return 0; }
function bsc_abandoned_cart_authorized_email( int $id ): string { return 22 === $id ? $GLOBALS['authorized'] : ''; }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function wc_get_account_endpoint_url( $endpoint ) { return '/mi-cuenta/' . $endpoint . '/'; }
function bsc_metrics_record_counter( $key ) { $GLOBALS['metrics'][ $key ] = ( $GLOBALS['metrics'][ $key ] ?? 0 ) + 1; }
function bsc_analytics_order_is_paid( $order ) { return $GLOBALS['paid']; }
function wc_get_order( $id ) { return $GLOBALS['orders'][ $id ] ?? null; }
function wc_get_orders( $args ) { return array_values( $GLOBALS['orders'] ); }
function wc_get_product( $id ) { return new WC_Product(); }

final class BSC_DB_Lock {
	public static function run( $resource, $callback, $timeout = 0 ) { return $callback(); }
}
final class WC_Product {
	public function is_purchasable() { return true; }
	public function is_in_stock() { return $GLOBALS['stock']; }
	public function get_parent_id() { return 0; }
	public function get_price() { return '100'; }
	public function managing_stock() { return false; }
}
final class WC_Order_Item_Product {
	public function get_id() { return 1; }
	public function get_product_id() { return 42; }
	public function get_variation_id() { return 0; }
	public function get_quantity() { return 1; }
	public function get_subtotal() { return '100'; }
	public function get_meta( $key, $single = true ) { return ''; }
}
final class WC_Order {
	public string $status = 'pending';
	public array $meta = array();
	public function get_id() { return 7001; }
	public function get_customer_id() { return 22; }
	public function get_status() { return $this->status; }
	public function needs_payment() { return true; }
	public function get_date_paid() { return null; }
	public function get_transaction_id() { return ''; }
	public function get_meta( $key, $single = true ) { return (string) ( $this->meta[ $key ] ?? '' ); }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function save_meta_data() {}
	public function get_total() { return '100'; }
	public function get_currency() { return 'COP'; }
	public function get_order_key() { return 'wc_order_synthetic'; }
	public function get_items( $type = 'line_item' ) { return array( new WC_Order_Item_Product() ); }
	public function get_qty_refunded_for_item( $id ) { return 0; }
	public function get_billing_email() { return 'synthetic@example.invalid'; }
	public function get_checkout_payment_url() { return '/checkout/order-pay/7001/?key=synthetic'; }
}

require dirname( __DIR__ ) . '/inc/recovery-resume.php';

$checks = 0;
function resume_check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL $label\n" );
		exit( 1 );
	}
	++$GLOBALS['checks'];
	echo "PASS $label\n";
}

$now    = 1800000000;
$order  = new WC_Order();
$orders = array( 7001 => $order );
$total  = static fn(): array => array( 'shipping_valid' => true, 'currency' => 'COP', 'total_minor' => 100 );
$none   = static fn(): string => 'none';

resume_check( '' === bsc_order_resume_link( $order, 3600, $total, $now ), 'disabled by default: no link' );
$settings['bsc_order_resume_enabled'] = 'yes';
$link = bsc_order_resume_link( $order, 3600, $total, $now );
parse_str( (string) parse_url( $link, PHP_URL_QUERY ), $query );
$claim = (string) ( $query['bsc_resume_order'] ?? '' );
resume_check( '' !== $claim && ! str_contains( $link, 'example.invalid' ) && ! str_contains( $link, 'wc_order_synthetic' ), 'enabled: private link without email or order key' );

$open = static fn( int $viewer = 22, ?callable $status = null, ?int $at = null ): array
	=> bsc_order_resume_open( $GLOBALS['claim'], $viewer, $status ?? $GLOBALS['none'], $GLOBALS['total'], $at ?? $GLOBALS['now'] + 60 );

$first  = $open();
$second = $open();
resume_check( $first['ok'] && $second['url'] === $first['url'] && 1 === count( $orders ), 'double resume reuses the same order and payment page' );
resume_check( 2 === $metrics['order_resume_opened'] && 1 === $metrics['order_resume_unique'], 'retries are counted; the order counts once' );
resume_check( 'invalid_link' === $open( 23 )['reason'] && '' === $open( 23 )['url'], 'another account learns nothing' );
resume_check( 'invalid_link' === $open( 0 )['reason'], 'a guest cannot use the link' );
resume_check( ! $open( 22, null, $now + 3600 )['ok'], 'expired link' );

$authorized = '';
resume_check( 'no_consent' === $open()['reason'], 'withdrawn permission' );
$authorized = 'synthetic@example.invalid';
$stock = false;
resume_check( 'quote_changed' === $open()['reason'], 'out of stock' );
$stock = true;
resume_check( 'quote_changed' === bsc_order_resume_open( $claim, 22, $none, static fn(): array => array( 'shipping_valid' => true, 'currency' => 'COP', 'total_minor' => 120 ), $now + 60 )['reason'], 'changed total' );
foreach ( array( 'approved' => 'payment_approved', 'pending' => 'payment_uncertain', 'unavailable' => 'wompi_unavailable' ) as $state => $reason ) {
	resume_check( $reason === $open( 22, static fn(): string => $state )['reason'], "gateway $state blocks" );
}
$raced = $open( 22, static function ( WC_Order $candidate ): string {
	$candidate->status = 'processing';
	return 'none';
} );
resume_check( 'payment_approved' === $raced['reason'], 'payment confirmed during the gateway call wins' );
$order->status = 'pending';

bsc_order_resume_note_paid( 7001 );
resume_check( empty( $metrics['order_resume_paid'] ), 'unverified payment is not counted' );
$paid = true;
bsc_order_resume_note_paid( 7001 );
bsc_order_resume_note_paid( 7001 );
resume_check( 1 === $metrics['order_resume_paid'], 'recovered payment counted once' );

bsc_order_resume_on_withdrawn( array( 'user_id' => 22 ) );
resume_check( 'invalid_link' === $open()['reason'], 'opt-out revokes the issued link even if permission returns' );
parse_str( (string) parse_url( bsc_order_resume_link( $order, 3600, $total, $now ), PHP_URL_QUERY ), $query );
$claim = (string) $query['bsc_resume_order'];
resume_check( $open()['ok'], 'a newly issued link works after revocation' );
$settings['bsc_order_resume_enabled'] = 'no';
resume_check( 'disabled' === $open()['reason'], 'switching off voids every link' );

echo "Order resume checks passed: $checks\n";
