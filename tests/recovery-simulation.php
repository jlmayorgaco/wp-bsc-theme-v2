<?php
/** Offline policy regression using synthetic identities only; never contacts or loads WooCommerce. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/inc/recovery-simulation.php';

$now = 1800000000;
$orders = array(
	array( 'id' => 'order-pending', 'customer_id' => 7, 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => true, 'fingerprint' => 'items-a' ),
	array( 'id' => 'order-approved', 'customer_id' => 8, 'status' => 'processing', 'needs_payment' => true, 'payment_approved' => true, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'order-uncertain', 'customer_id' => 9, 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => true, 'transaction_id' => 'synthetic-tx' ),
	array( 'id' => 'order-on-hold', 'customer_id' => 15, 'status' => 'on-hold', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'order-invalid', 'customer_id' => 10, 'status' => 'failed', 'needs_payment' => false, 'valid' => false, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'order-no-consent', 'customer_id' => 11, 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => false ),
	array( 'id' => 'order-copy', 'customer_id' => 7, 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => true, 'fingerprint' => 'items-a' ),
);
$carts = array(
	array( 'id' => 'cart-order-overlap', 'customer_id' => 7, 'idle_hours' => 12, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'cart-eligible', 'customer_id' => 12, 'idle_hours' => 12, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'cart-duplicate', 'customer_id' => 12, 'idle_hours' => 13, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'cart-no-consent', 'customer_id' => 13, 'idle_hours' => 12, 'valid' => true, 'email_valid' => true, 'consent' => false ),
	array( 'id' => 'cart-too-new', 'customer_id' => 14, 'idle_hours' => 2, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'cart-already-reminded', 'customer_id' => 16, 'idle_hours' => 12, 'valid' => true, 'email_valid' => true, 'consent' => true, 'reminded' => true ),
	array( 'id' => 'cart-malformed', 'customer_id' => 17, 'idle_hours' => '12', 'valid' => true, 'email_valid' => true, 'consent' => 'yes' ),
	array( 'id' => 'cart-opted-out', 'customer_id' => 18, 'idle_hours' => 12, 'valid' => true, 'email_valid' => true, 'consent' => true, 'unsubscribed' => true ),
	'not-an-object',
);
$report = bsc_recovery_simulate( $carts, $orders, $now );
$by_id = array_column( $report['decisions'], 'decision', 'id' );
$later_paid = array_replace( $orders[1], array( 'customer_id' => 7 ) );
$collision = bsc_recovery_simulate( array( $carts[0] ), array( $orders[0], $later_paid ), $now );
$reminded = bsc_recovery_simulate( array(), array( $orders[0] + array( 'reminded' => true ) ), $now );
$checks = array(
	'a later approval suppresses both streams for the same identity' => 0 === $collision['eligible_orders'] && 0 === $collision['eligible_carts'],
	'frequency limit applies to orders' => 1 === ( $reminded['excluded']['frequency_limit'] ?? 0 ),
	'simulation never contacts' => 0 === $report['contacts_sent'],
	'one eligible order wins over a matching cart' => 1 === $report['eligible_orders'] && 'pending_order_exists' === $by_id['cart-order-overlap'],
	'approved payments are excluded' => 'payment_approved' === $by_id['order-approved'],
	'uncertain transactions are excluded' => 'payment_uncertain' === $by_id['order-uncertain'],
	'on hold orders are treated as uncertain' => 'payment_uncertain' === $by_id['order-on-hold'],
	'invalid orders are excluded' => 'invalid_order' === $by_id['order-invalid'],
	'missing consent excludes an order' => 'no_consent' === $by_id['order-no-consent'],
	'duplicate order is excluded' => 'duplicate_order' === $by_id['order-copy'],
	'cart consent and inactivity are required' => 'no_consent' === $by_id['cart-no-consent'] && 'not_inactive' === $by_id['cart-too-new'],
	'a reminder cannot exceed its frequency limit' => 'frequency_limit' === $by_id['cart-already-reminded'],
	'malformed and incorrectly typed fixtures fail closed' => 'invalid_candidate' === $by_id['cart-malformed'] && 'invalid_candidate' === $by_id['synthetic'],
	'latest opt-out blocks a contact' => 'unsubscribed' === $by_id['cart-opted-out'],
	'duplicate cart identity is counted once' => 1 === $report['eligible_carts'] && 'duplicate_cart' === $by_id['cart-duplicate'],
);
foreach ( $checks as $label => $passed ) {
	if ( ! $passed ) {
		fwrite( STDERR, "FAIL $label\n" );
		exit( 1 );
	}
	echo "PASS $label\n";
}
