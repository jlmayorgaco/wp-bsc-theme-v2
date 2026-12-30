<?php
/** Offline, synthetic order resume checks. No WooCommerce installation or order writes. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
function wp_salt( string $scheme = 'auth' ): string {
	return 'synthetic-salt-' . $scheme;
}
function wc_get_price_decimals(): int {
	return 0;
}
class WC_Order {
	public int $id = 7001;
	public int $customer = 22;
	public string $status = 'pending';
	public bool $needs_payment = true;
	public ?object $paid = null;
	public string $transaction = '';
	public array $meta = array();
	public string $total = '185000';
	public string $currency = 'COP';
	public string $key = 'wc_order_key_synthetic';
	public array $items = array();
	public function get_id(): int { return $this->id; }
	public function get_customer_id(): int { return $this->customer; }
	public function get_status(): string { return $this->status; }
	public function needs_payment(): bool { return $this->needs_payment; }
	public function get_date_paid(): ?object { return $this->paid; }
	public function get_transaction_id(): string { return $this->transaction; }
	public function get_meta( string $key, bool $single = true ): string { return (string) ( $this->meta[ $key ] ?? '' ); }
	public function get_total(): string { return $this->total; }
	public function get_currency(): string { return $this->currency; }
	public function get_order_key(): string { return $this->key; }
	public function get_items( string $type = 'line_item' ): array { return $this->items; }
}
class WC_Order_Item_Product {
	public function __construct( public int $product, public int $variation, public int $quantity, public string $variant ) {}
	public function get_product_id(): int { return $this->product; }
	public function get_variation_id(): int { return $this->variation; }
	public function get_quantity(): int { return $this->quantity; }
	public function get_meta( string $key, bool $single = true ): string { return '_bsc_product_variant_key' === $key ? $this->variant : ''; }
}
require dirname( __DIR__ ) . '/inc/recovery-order-claim.php';

$checks = 0;
function order_claim_check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL $label\n" );
		exit( 1 );
	}
	++$GLOBALS['checks'];
	echo "PASS $label\n";
}

$order = new WC_Order();
$order->items = array( new WC_Order_Item_Product( 42, 0, 1, 'small' ) );
$quote = array(
	'stock_valid' => true,
	'currency' => 'COP',
	'total_minor' => 185000,
	'lines' => array( array( 'product_id' => 42, 'variation_id' => 0, 'quantity' => 1, 'variant_key' => 'small' ) ),
);
$now = 1800000000;
order_claim_check( '' === bsc_order_recovery_eligibility( $order, true, $quote ), 'current pending order and current quote are eligible' );
order_claim_check( 'no_consent' === bsc_order_recovery_eligibility( $order, 'yes', $quote ), 'non-boolean or absent consent fails closed' );
$bad_quote = $quote;
$bad_quote['stock_valid'] = false;
order_claim_check( 'quote_changed' === bsc_order_recovery_eligibility( $order, true, $bad_quote ), 'stock uncertainty blocks recovery' );
$bad_quote = $quote;
$bad_quote['total_minor']++;
order_claim_check( ! bsc_order_recovery_quote_matches( $order, $bad_quote ), 'changed total blocks recovery' );
$bad_quote = $quote;
$bad_quote['lines'][0]['variant_key'] = 'large';
order_claim_check( ! bsc_order_recovery_quote_matches( $order, $bad_quote ), 'changed product selection blocks recovery' );
$bad_quote = $quote;
$bad_quote['lines'][0]['quantity'] = '1';
order_claim_check( ! bsc_order_recovery_quote_matches( $order, $bad_quote ), 'incorrect quote types fail closed' );
$token = bsc_order_recovery_issue_claim( $order, true, $quote, $now );
order_claim_check( '' !== $token, 'short-lived private claim can be issued after validation' );
order_claim_check( bsc_order_recovery_verify_claim( $token, $order, 22, true, $quote, $now + 60 ), 'owner can verify current pending order claim' );
$tampered = substr( $token, 0, -1 ) . ( '0' === substr( $token, -1 ) ? '1' : '0' );
order_claim_check( ! bsc_order_recovery_verify_claim( $tampered, $order, 22, true, $quote, $now + 60 ), 'tampered claim signature is rejected' );
order_claim_check( ! bsc_order_recovery_verify_claim( $token, $order, 23, true, $quote, $now + 60 ), 'different account cannot verify the claim' );
order_claim_check( ! bsc_order_recovery_verify_claim( $token, $order, 22, false, $quote, $now + 60 ), 'withdrawn consent blocks an issued claim' );
order_claim_check( ! bsc_order_recovery_verify_claim( $token, $order, 22, true, $bad_quote, $now + 60 ), 'changed quote blocks an issued claim' );
order_claim_check( ! bsc_order_recovery_verify_claim( $token, $order, 22, true, $quote, $now + 3600 ), 'expired claim is rejected' );
$order->paid = (object) array();
order_claim_check( 'payment_approved' === bsc_order_recovery_eligibility( $order, true, $quote ), 'payment race is rechecked and approved payment is excluded' );
order_claim_check( ! bsc_order_recovery_verify_claim( $token, $order, 22, true, $quote, $now + 90 ), 'issued claim cannot resume after payment confirms' );
$order->paid = null;
$order->status = 'processing';
order_claim_check( 'payment_approved' === bsc_order_recovery_eligibility( $order, true, $quote ), 'paid status blocks claim even if date metadata is stale' );
$order->status = 'pending';
$order->meta['_bsc_wompi_pending_id'] = 'synthetic-transaction';
order_claim_check( 'payment_uncertain' === bsc_order_recovery_eligibility( $order, true, $quote ), 'pending gateway transaction is treated as uncertain' );
$order->meta = array( '_bsc_payment_review_required' => 'voided' );
order_claim_check( 'payment_uncertain' === bsc_order_recovery_eligibility( $order, true, $quote ), 'manual payment review blocks recovery' );
$order->meta = array();
$order->transaction = 'synthetic-transaction';
order_claim_check( 'payment_uncertain' === bsc_order_recovery_eligibility( $order, true, $quote ), 'transaction reference blocks recovery' );
$order->transaction = '';
$order->status = 'on-hold';
order_claim_check( 'payment_uncertain' === bsc_order_recovery_eligibility( $order, true, $quote ), 'on-hold order is treated as uncertain' );
$order->status = 'pending';
$order->meta['_bsc_wompi_pending_id'] = 'synthetic-transaction';
order_claim_check( '' === bsc_order_recovery_issue_claim( $order, true, $quote, $now, 3600 ), 'claim is not issued for uncertain payment' );
order_claim_check( '' === bsc_order_recovery_issue_claim( $order, true, $quote, $now, 90000 ), 'claim lifetime cannot exceed one day' );

echo "Order recovery claim checks passed: {$checks}\n";
