<?php
/** RET-04: benefit copy, receipt notes and read-only reconciliation. Synthetic data only; cleaned up. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };
global $wpdb;
$table = bsc_bp_table();
$strip = static fn( array $l ): string => html_entity_decode( wp_strip_all_tags( implode( ' ', $l ) ), ENT_QUOTES, 'UTF-8' );

// Pure rules.
$c( 0 === bsc_bp_points_for_total( 999 ) && 50 === bsc_bp_points_for_total( 50999.0 ), 'earn rule: 1 point per 1.000 COP, floored' );
// Owner rule: points come from the final paid total (products + shipping - free shipping - discounts).
$bp_order = new WC_Order();
$bp_fee = new WC_Order_Item_Fee(); $bp_fee->set_name( 'Productos' ); $bp_fee->set_total( 100000 ); $bp_order->add_item( $bp_fee );
$bp_ship = new WC_Order_Item_Shipping(); $bp_ship->set_method_title( 'Envío' ); $bp_ship->set_total( 15000 ); $bp_order->add_item( $bp_ship );
$bp_disc = new WC_Order_Item_Fee(); $bp_disc->set_name( 'Descuento' ); $bp_disc->set_total( -20000 ); $bp_order->add_item( $bp_disc );
$bp_order->calculate_totals( false );
$c( 95 === bsc_calculate_order_bubble_points( $bp_order ), 'points use final total: 100.000 + 15.000 shipping - 20.000 discount = 95 points' );
$bp_ship->set_total( 0 ); $bp_order->calculate_totals( false );
$c( 80 === bsc_calculate_order_bubble_points( $bp_order ), 'free shipping adds nothing: 100.000 - 20.000 = 80 points' );
// calculate_totals() saves the order; remove it (HPOS-safe).
if ( $bp_order->get_id() ) { $bp_order->delete( true ); }
$s = bsc_bp_tier_status( 0 );
$c( null === $s['affordable'] && 1000 === $s['next']['points'], 'no balance: next tier is 1.000 points' );
$s = bsc_bp_tier_status( 1500 );
$c( 1470 === $s['affordable']['points'] && 2130 === $s['next']['points'], 'balance 1.500: affordable 1.470, next 2.130' );
$s = bsc_bp_tier_status( 99999 );
$c( 9060 === $s['affordable']['points'] && null === $s['next'], 'balance above top tier has no next' );

// Keep the detailed explanation in the cart and out of the payment step.
$c( false !== has_action( 'woocommerce_cart_totals_after_order_total', 'bsc_bp_render_cart_benefits_row' ), 'cart includes the points breakdown' );
$c( false === has_action( 'woocommerce_review_order_after_order_total', 'bsc_bp_render_cart_benefits_row' ), 'checkout goes straight to payment' );

// Guest, no balance, with balance.
$guest = $strip( bsc_bp_benefit_lines( 0, 0, 40 ) );
$c( str_contains( $guest, '40 Bubble Points' ) && str_contains( $guest, 'inicia sesión o crea tu cuenta' ), 'guest sees earn rule and recovery path' );
$none = $strip( bsc_bp_benefit_lines( 1, 0, 40 ) );
$c( str_contains( $none, 'Todavía no tienes puntos' ) && str_contains( $none, 'Te faltan 1.000' ), 'account without balance sees shortfall' );
$with = $strip( bsc_bp_benefit_lines( 1, 1500, 40, 1000 ) );
$c( str_contains( $with, 'canjear un cupón de $ 110.000' ) && str_contains( $with, 'ya se descontaron' ), 'account with balance sees coupon impact and applied-coupon note' );
$c( ! str_contains( $guest . $none . $with, 'contra entrega' ), 'no cash on delivery wording' );

// Synthetic customer with a paid order, retry, partial and total refund, cancellation.
$uid = wp_insert_user( array( 'user_login' => 'ret04_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'ret04-' . wp_generate_password( 6, false, false ) . '@example.invalid', 'role' => 'customer' ) );
$order_ids = array();
$make = function ( int $user, float $amount ) use ( &$order_ids ) {
	$o = wc_create_order( array( 'customer_id' => $user ) );
	$fee = new WC_Order_Item_Fee(); $fee->set_name( 'RET04' ); $fee->set_total( $amount ); $o->add_item( $fee );
	$o->set_payment_method( 'bacs' ); $o->calculate_totals( false ); $o->set_date_paid( time() ); $o->save();
	$order_ids[] = $o->get_id();
	return $o;
};
try {
	$o = $make( $uid, 100000 );
	$o->set_status( 'processing' ); $o->save();
	bsc_bp_award_order_points( $o->get_id() ); bsc_bp_award_order_points( $o->get_id() );
	$c( 100 === bsc_bp_get_balance( $uid ), 'paid order credits 100 points' );
	$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE order_id = %d AND reason = 'order_complete'", $o->get_id() ) );
	$c( 1 === $n, 'repeated award creates a single credit' );
	$r = bsc_bp_reconciliation_report( array( 'user_id' => $uid ) );
	$c( ! $r['anomalies'], 'clean after credit' );
	$c( '' === bsc_bp_order_receipt_note( wc_get_order( $o->get_id() ) ), 'credited order needs no extra receipt note' );

	wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 25000, 'reason' => 'RET04 test' ) );
	bsc_bp_reconcile_order_points( $o->get_id(), false ); bsc_bp_reconcile_order_points( $o->get_id(), false );
	$c( 75 === bsc_bp_get_balance( $uid ), 'partial refund of 25% leaves 75 points' );
	$c( ! bsc_bp_reconciliation_report( array( 'user_id' => $uid ) )['anomalies'], 'clean after partial refund and retry' );
	$note = bsc_bp_order_receipt_note( wc_get_order( $o->get_id() ) );
	$c( str_contains( $note, 'devolución' ) && str_contains( $note, '75' ), 'receipt note explains refund adjustment' );

	wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 75000, 'reason' => 'RET04 test' ) );
	bsc_bp_reconcile_order_points( $o->get_id(), false );
	$c( 0 === bsc_bp_get_balance( $uid ), 'total refund leaves 0 points' );
	$c( ! bsc_bp_reconciliation_report( array( 'user_id' => $uid ) )['anomalies'], 'clean after total refund' );

	$o2 = $make( $uid, 50000 );
	$o2->set_status( 'processing' ); $o2->save(); bsc_bp_award_order_points( $o2->get_id() );
	$o2 = wc_get_order( $o2->get_id() ); $o2->set_status( 'cancelled' ); $o2->save();
	bsc_bp_reconcile_order_points( $o2->get_id(), false );
	$c( 0 === bsc_bp_get_balance( $uid ), 'cancelled paid order returns to 0' );
	$c( ! bsc_bp_reconciliation_report( array( 'user_id' => $uid ) )['anomalies'], 'clean after cancellation' );
	$c( str_contains( bsc_bp_order_receipt_note( wc_get_order( $o2->get_id() ) ), 'no suma' ), 'cancelled receipt note' );

	// Pending order: projected points before payment.
	$o3 = wc_create_order( array( 'customer_id' => $uid ) );
	$fee = new WC_Order_Item_Fee(); $fee->set_name( 'RET04' ); $fee->set_total( 30000 ); $o3->add_item( $fee ); $o3->calculate_totals( false ); $o3->set_status( 'pending' ); $o3->save();
	$order_ids[] = $o3->get_id();
	$c( str_contains( bsc_bp_order_receipt_note( $o3 ), '30 Bubble Points' ), 'pending order projects points after payment' );

	// Reconciliation is read-only and detects a drifted balance.
	$before = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE user_id = " . (int) $uid );
	update_user_meta( $uid, 'bsc_bubble_points', 999 );
	$r = bsc_bp_reconciliation_report( array( 'user_id' => $uid ) );
	$types = array_column( $r['anomalies'], 'type' );
	$c( in_array( 'balance_mismatch', $types, true ), 'drifted balance is detected' );
	$c( 999 === bsc_bp_get_balance( $uid ) && $before === $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE user_id = " . (int) $uid ), 'report did not change balance or ledger' );
	update_user_meta( $uid, 'bsc_bubble_points', 0 );

	// Guest order: points pending, no ledger rows.
	$g = $make( 0, 80000 );
	$g->set_status( 'processing' ); $g->save(); bsc_bp_award_order_points( $g->get_id() );
	$c( 80 === (int) wc_get_order( $g->get_id() )->get_meta( '_bsc_bp_guest_points', true ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE order_id = %d", $g->get_id() ) ), 'guest order keeps 80 pending points and no ledger row' );
} finally {
	foreach ( $order_ids as $id ) {
		$wpdb->delete( $table, array( 'order_id' => $id ) );
		$ord = wc_get_order( $id ); if ( $ord ) { $ord->delete( true ); }
	}
	$wpdb->delete( $table, array( 'user_id' => $uid ) );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $uid );
}
$c( ! get_userdata( $uid ), 'synthetic user removed' );
echo "{$ok} passed, {$bad} failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
