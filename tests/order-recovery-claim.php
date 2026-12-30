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
$variant_price = 185000;
$variant_stock = 2;
$authorized_email = '';
function sanitize_email( string $email ): string { return $email; }
function bsc_abandoned_cart_authorized_email( int $customer_id ): string { return 22 === $customer_id ? (string) $GLOBALS['authorized_email'] : ''; }
function bsc_product_has_saved_variant_matrix( int $product_id ): bool { return 42 === $product_id; }
function bsc_get_selected_product_variant_options( int $product_id, array $data ): array {
	return 42 === $product_id && 'small' === ( $data['bsc_product_variant_key'] ?? '' )
		? array( 'invalid' => false, 'variant_key' => 'small', 'price' => $GLOBALS['variant_price'], 'stock_total' => $GLOBALS['variant_stock'] )
		: array( 'invalid' => true, 'variant_key' => '', 'price' => '', 'stock_total' => 0 );
}
function wc_get_product( int $id ): WC_Product { return new WC_Product(); }
class WC_Product {
	public function is_purchasable(): bool { return true; }
	public function is_in_stock(): bool { return true; }
	public function get_parent_id(): int { return 0; }
	public function get_price(): string { return '185000'; }
	public function managing_stock(): bool { return false; }
	public function has_enough_stock( int $quantity ): bool { return true; }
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
	public array $refunds = array();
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
	public function get_qty_refunded_for_item( int $item_id ): int { return (int) ( $this->refunds[ $item_id ] ?? 0 ); }
	public function get_billing_email(): string { return 'synthetic@example.invalid'; }
}
class WC_Order_Item_Product {
	public function __construct( public int $product, public int $variation, public int $quantity, public string $variant, public array $meta = array() ) {}
	public function get_id(): int { return 1; }
	public function get_product_id(): int { return $this->product; }
	public function get_variation_id(): int { return $this->variation; }
	public function get_quantity(): int { return $this->quantity; }
	public function get_subtotal(): string { return (string) ( 185000 * $this->quantity ); }
	public function get_meta( string $key, bool $single = true ): string { return '_bsc_product_variant_key' === $key ? $this->variant : (string) ( $this->meta[ $key ] ?? '' ); }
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
order_claim_check( ! bsc_order_recovery_current_email_consent( $order ), 'missing real consent provider result defaults to no consent' );
$authorized_email = 'synthetic@example.invalid';
order_claim_check( bsc_order_recovery_current_email_consent( $order ), 'current consent is tied to the order account email' );
$current_quote = bsc_order_recovery_current_quote( $order, static function ( WC_Order $candidate, array $lines ): array {
	return array( 'shipping_valid' => true, 'currency' => 'COP', 'total_minor' => 185000 );
} );
order_claim_check( bsc_order_recovery_quote_matches( $order, $current_quote ), 'Woo and BSC adapter resolves current product and variant quote read-only' );
$variant_stock = 0;
$out_of_stock_quote = bsc_order_recovery_current_quote( $order, static fn(): array => array( 'shipping_valid' => true, 'currency' => 'COP', 'total_minor' => 185000 ) );
order_claim_check( false === $out_of_stock_quote['stock_valid'], 'current BSC variant stock is required' );
$order->items = array( new WC_Order_Item_Product( 42, 0, 1, 'small', array( '_bsc_stock_allocated_at' => 'synthetic', '_bsc_stock_bodega_qty' => '1' ) ) );
$reserved_quote = bsc_order_recovery_current_quote( $order, static fn(): array => array( 'shipping_valid' => true, 'currency' => 'COP', 'total_minor' => 185000 ) );
order_claim_check( true === $reserved_quote['stock_valid'], 'current BSC stock check credits this order’s active reservation' );
$order->items = array( new WC_Order_Item_Product( 42, 0, 1, 'small' ) );
$variant_stock = 2;
$variant_price = 186000;
$changed_price_quote = bsc_order_recovery_current_quote( $order, static fn(): array => array( 'shipping_valid' => true, 'currency' => 'COP', 'total_minor' => 186000 ) );
order_claim_check( false === $changed_price_quote['stock_valid'], 'changed BSC variant price blocks the old order quote' );
$variant_price = 185000;
$shipping_unknown = bsc_order_recovery_current_quote( $order, static fn(): array => array( 'shipping_valid' => false, 'currency' => 'COP', 'total_minor' => 185000 ) );
order_claim_check( false === $shipping_unknown['stock_valid'], 'missing current shipping quote fails closed' );
$inspected = bsc_order_recovery_inspect( $order, static fn(): array => array( 'shipping_valid' => true, 'currency' => 'COP', 'total_minor' => 185000 ) );
order_claim_check( array( 'eligible' => true, 'reason' => 'eligible' ) === $inspected, 'CLI inspection result reveals policy only' );
$raced_inspection = bsc_order_recovery_inspect( $order, static function ( WC_Order $candidate ): array {
	$candidate->paid = (object) array();
	return array( 'shipping_valid' => true, 'currency' => 'COP', 'total_minor' => 185000 );
} );
order_claim_check( array( 'eligible' => false, 'reason' => 'payment_approved' ) === $raced_inspection, 'payment approval during quote resolution wins the race' );
$order->paid = null;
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
order_claim_check( ! bsc_order_recovery_verify_claim( $token, $order, 22, true, $quote, $now + 90 ), 'late gateway transaction blocks a previously issued claim' );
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
