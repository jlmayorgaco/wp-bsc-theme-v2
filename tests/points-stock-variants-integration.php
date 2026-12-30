<?php
/**
 * #327: Bubble Points ledger, last-unit stock races and presentation (BSC option matrix) carts.
 * Fixture product, users, coupon and orders only; everything is deleted at the end (HPOS-safe).
 * Run: BSC_LOCAL_INTEGRATION=1 php tests/points-stock-variants-integration.php
 * The multi-process race lives in tools/test-production-concurrency.js.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]     = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );
global $wpdb;
$ok = 0;
$bad = 0;
$c = static function ( $result, string $label ) use ( &$ok, &$bad ): void {
	echo ( $result ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	$result ? ++$ok : ++$bad;
};
$table     = bsc_bp_table();
$order_ids = array();
$coupon_ids = array();
$uid       = 0;
$pid       = 0;
$ledger    = static fn( int $order_id, string $reason ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE order_id = %d AND reason = %s", $order_id, $reason ) );
$stock_of  = static function ( int $product, string $key ): int {
	wp_cache_delete( $product, 'post_meta' );
	$s = BSC_Stock::get_variant_stock( $product, $key );
	return $s['bodega'] + $s['tienda'];
};
$paid_order = static function ( int $user, array $lines, float $shipping = 0, float $discount = 0 ) use ( &$order_ids ): WC_Order {
	$o = wc_create_order( array( 'customer_id' => $user ) );
	$o->set_payment_method( 'bacs' );
	$o->set_currency( 'COP' );
	foreach ( $lines as $line ) {
		$o->add_product( wc_get_product( $line[0] ), $line[1], isset( $line[2] ) ? array( 'subtotal' => $line[2], 'total' => $line[2] ) : array() );
	}
	if ( $shipping > 0 ) {
		$s = new WC_Order_Item_Shipping();
		$s->set_method_title( 'Envío' );
		$s->set_total( $shipping );
		$o->add_item( $s );
	}
	if ( $discount > 0 ) {
		$f = new WC_Order_Item_Fee();
		$f->set_name( 'Descuento' );
		$f->set_total( -$discount );
		$o->add_item( $f );
	}
	$o->calculate_totals( false );
	$o->save();
	$order_ids[] = $o->get_id();
	return $o;
};
$pay = static function ( WC_Order $o, string $status = 'processing' ): WC_Order {
	$o->set_date_paid( time() );
	$o->save();
	$o->update_status( $status );
	return wc_get_order( $o->get_id() );
};

try {
	// ---- Fixture product with two presentations (Rojo: 1 unit, Azul: 2) and a sold-out one (Verde: 0).
	$p = new WC_Product_Simple();
	$p->set_name( 'BSC #327 fixture' );
	$p->set_status( 'publish' );
	$p->set_catalog_visibility( 'hidden' );
	$p->set_regular_price( 100000 );
	$p->save();
	$pid    = $p->get_id();
	$errors = array();
	$matrix = bsc_sanitize_product_variant_matrix( array(
		array( 'color_name' => 'Rojo', 'regular_price' => '100000', 'stock_bodega' => 1, 'stock_tienda' => 0, 'enabled' => 1 ),
		array( 'color_name' => 'Azul', 'regular_price' => '100000', 'stock_bodega' => 2, 'stock_tienda' => 0, 'enabled' => 1 ),
		array( 'color_name' => 'Verde', 'regular_price' => '100000', 'stock_bodega' => 0, 'stock_tienda' => 0, 'enabled' => 1 ),
	), $errors );
	BSC_Stock::save_variant_matrix( $pid, $matrix );
	$key = array_column( $matrix, 'key', 'color_name' );
	$c( 3 === count( $key ) && 3 === count( array_unique( $key ) ), 'each presentation has its own key' );

	$uid = wp_insert_user( array( 'user_login' => 'bsc327_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'bsc327-' . wp_generate_password( 6, false, false ) . '@example.invalid', 'role' => 'customer' ) );

	// ================= Presentations: cart keys and per-presentation limits =================
	wc_load_cart();
	WC()->cart->empty_cart();
	$data = static fn( string $k, int $q = 1 ) => bsc_build_product_variant_cart_item_data( $pid, array( 'bsc_product_variant_key' => $k, 'quantity' => $q ) );
	$red  = $data( $key['Rojo'] );
	$blue = $data( $key['Azul'] );
	$c( is_array( $red ) && is_array( $blue ) && $red['bsc_product_options_key'] !== $blue['bsc_product_options_key'], 'different presentations produce different cart data' );
	$k1 = WC()->cart->add_to_cart( $pid, 1, 0, array(), $red );
	$k2 = WC()->cart->add_to_cart( $pid, 1, 0, array(), $blue );
	$c( $k1 && $k2 && $k1 !== $k2 && 2 === count( WC()->cart->get_cart() ), 'same product, different presentation = separate lines' );
	$k2b = WC()->cart->add_to_cart( $pid, 1, 0, array(), $data( $key['Azul'] ) );
	$c( $k2b === $k2 && 2 === (int) WC()->cart->get_cart()[ $k2 ]['quantity'] && 2 === count( WC()->cart->get_cart() ), 'same presentation merges into one line' );
	$over = $data( $key['Azul'] );
	$c( is_wp_error( $over ) && 'bsc_product_variant_out_of_stock' === $over->get_error_code(), 'a third Azul is refused: Azul only has 2' );
	$over = $data( $key['Rojo'] );
	$c( is_wp_error( $over ), 'a second Rojo is refused: Rojo only has 1, Azul stock does not help' );
	$c( 1 === bsc_cart_item_stock_total( WC()->cart->get_cart()[ $k1 ] ) && 2 === bsc_cart_item_stock_total( WC()->cart->get_cart()[ $k2 ] ), 'cart stock limit is per presentation, not the parent total' );
	$c( ! bsc_cart_item_has_enough_stock( WC()->cart->get_cart()[ $k1 ], 2, $k1 ) && bsc_cart_item_has_enough_stock( WC()->cart->get_cart()[ $k2 ], 2, $k2 ), 'quantity update respects each presentation limit' );
	$c( bsc_cart_item_stock_key( WC()->cart->get_cart()[ $k1 ] ) !== bsc_cart_item_stock_key( WC()->cart->get_cart()[ $k2 ] ), 'presentations draw from different stock pools' );
	WC()->cart->empty_cart();

	// Native add (form link / Store API) without a choice cannot bypass the matrix, and tampered keys are rejected.
	$c( '' !== bsc_cart_option_error( $pid, array(), 1 ), 'parent without presentation is refused' );
	$validate = static fn( array $line, int $qty = 1 ) => apply_filters( 'woocommerce_add_to_cart_validation', true, $pid, $qty, 0, array(), $line );
	$c( false === $validate( array() ), 'native add-to-cart validation (form link / Store API) refuses the parent without a presentation' );
	wc_clear_notices();
	$c( true === $validate( $red ), 'native validation accepts a valid in-stock presentation' );
	$c( false === $validate( $red, 2 ), 'native validation refuses more units than the presentation has' );
	wc_clear_notices();
	// A bare line that reached the cart another way is flagged before checkout.
	WC()->cart->add_to_cart( $pid, 1 );
	wc_clear_notices();
	do_action( 'woocommerce_check_cart_items' );
	$c( 1 === wc_notice_count( 'error' ), 'a cart line without presentation is flagged by the cart check' );
	WC()->cart->empty_cart();
	wc_clear_notices();
	$bogus = $data( 'does-not-exist' );
	$c( is_wp_error( $bogus ) && 'bsc_invalid_product_variant' === $bogus->get_error_code(), 'unknown presentation key is rejected' );

	// ================= Sold-out presentation is not purchasable =================
	$verde = $data( $key['Verde'] );
	$c( is_wp_error( $verde ), 'sold-out presentation cannot be added' );
	$public = array_column( bsc_get_product_variant_matrix_public_data( $pid ), 'key' );
	$c( in_array( $key['Rojo'], $public, true ) && ! in_array( $key['Verde'], $public, true ), 'sold-out presentation is invisible in the public matrix' );
	$c( '' !== bsc_cart_option_error( $pid, array( 'bsc_product_variant_key' => $key['Verde'], 'bsc_product_variant_price' => '100000' ), 1 ), 'a saved cart line of a sold-out presentation is flagged at checkout' );
	$c( 0 === bsc_cart_item_stock_total( array( 'product_id' => $pid, 'bsc_product_variant_key' => $key['Verde'] ) ), 'sold-out presentation limit is zero' );
	$c( in_array( 'bsc_validate_native_cart_option', array_map( static fn( $cb ) => $cb['function'], $GLOBALS['wp_filter']['woocommerce_add_to_cart_validation'][15] ?? array() ), true ), 'native add-to-cart validation is hooked' );

	// ================= Stock: two orders for the last unit =================
	$mk_variant_order = static function ( string $variant_key ) use ( $pid, $uid, &$order_ids ): WC_Order {
		$o = wc_create_order( array( 'customer_id' => $uid ) );
		$o->set_payment_method( 'wompi' );
		$o->set_currency( 'COP' );
		$item_id = $o->add_product( wc_get_product( $pid ), 1 );
		$item    = $o->get_item( $item_id );
		$item->add_meta_data( '_bsc_product_variant_key', $variant_key, true );
		$item->save();
		$o->calculate_totals( false );
		$o->save();
		$order_ids[] = $o->get_id();
		return $o;
	};
	$a = $mk_variant_order( $key['Rojo'] );
	$b = $mk_variant_order( $key['Rojo'] );
	$ra = BSC_Order_Stock::allocate( $a->get_id(), false );
	$rb = BSC_Order_Stock::allocate( $b->get_id(), false );
	$c( true === $ra && is_wp_error( $rb ), 'two orders for the last unit: exactly one reserves it' );
	$c( 0 === $stock_of( $pid, $key['Rojo'] ) && 2 === $stock_of( $pid, $key['Azul'] ), 'only that presentation was drained' );
	$c( true === BSC_Order_Stock::allocate( $a->get_id(), false ) && 0 === $stock_of( $pid, $key['Rojo'] ), 'repeating the reservation never deducts twice' );
	wc_get_order( $a->get_id() )->update_status( 'cancelled' );
	$c( 1 === $stock_of( $pid, $key['Rojo'] ), 'cancelling the winner returns the unit once' );
	wc_get_order( $a->get_id() )->update_status( 'cancelled' );
	BSC_Order_Stock::release( $a->get_id(), 'repeat', true );
	$c( 1 === $stock_of( $pid, $key['Rojo'] ), 'a second cancel/release does not restore it again' );
	$c( true === BSC_Order_Stock::allocate( $b->get_id(), false ) && 0 === $stock_of( $pid, $key['Rojo'] ), 'the loser can now reserve the freed unit' );
	$c( ! bsc_product_variant_is_publicly_available( bsc_find_product_variant_matrix_row( $pid, $key['Rojo'], '', '', '', true ) ), 'a drained presentation becomes unavailable' );
	$race = BSC_Stock::allocate_variant_and_deduct( $pid, $key['Rojo'], 1, 'race' );
	$c( is_wp_error( $race ) && 0 === $stock_of( $pid, $key['Rojo'] ), 'direct allocation of an exhausted presentation fails without going negative' );

	// ================= Bubble Points =================
	// Earn on the final paid total: products + shipping - discounts; free shipping counts 0.
	$o = $paid_order( $uid, array( array( $pid, 1, 100000 ) ), 15000, 20000 );
	$c( 95 === bsc_calculate_order_bubble_points( $o ), 'earn on products + shipping - discount = 95' );
	$o = $paid_order( $uid, array( array( $pid, 1, 100000 ) ), 0, 20000 );
	$c( 80 === bsc_calculate_order_bubble_points( $o ), 'free shipping adds nothing = 80' );
	$o = $paid_order( $uid, array( array( $pid, 1, 100000 ) ), 15000 );
	$c( 115 === bsc_calculate_order_bubble_points( $o ), 'paid shipping counts toward points = 115' );
	$o->calculate_totals( false );
	$c( 0 === bsc_bp_get_balance( $uid ), 'nothing credited before payment' );

	// Repeated and concurrent hooks award once.
	$o  = $paid_order( $uid, array( array( $pid, 1, 100000 ) ) );
	$id = $o->get_id();
	$o  = $pay( $o );
	do_action( 'woocommerce_payment_complete', $id );
	do_action( 'woocommerce_order_status_changed', $id, 'pending', 'processing', wc_get_order( $id ) );
	bsc_bp_award_order_points( $id );
	bsc_bp_award_order_points( wc_get_order( $id ), 'payment_complete' );
	$c( 100 === bsc_bp_get_balance( $uid ) && 1 === $ledger( $id, 'order_complete' ), 'payment_complete + status hooks + manual award = one credit of 100' );
	foreach ( array( 'preparing', 'shipped', 'completed' ) as $st ) {
		wc_get_order( $id )->update_status( $st );
	}
	$c( 100 === bsc_bp_get_balance( $uid ) && 1 === $ledger( $id, 'order_complete' ), 'moving through later paid statuses does not award again' );
	$sum = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(delta),0) FROM {$table} WHERE user_id = %d", $uid ) );
	$c( $sum === bsc_bp_get_balance( $uid ), 'balance equals the ledger sum' );

	// Cancel reverses, reinstating restores, never twice.
	wc_get_order( $id )->update_status( 'cancelled' );
	$c( 0 === bsc_bp_get_balance( $uid ), 'cancelling a paid order reverses its points' );
	bsc_bp_reconcile_order_points( $id, false );
	bsc_bp_reconcile_order_points( $id, false );
	$c( 0 === bsc_bp_get_balance( $uid ), 'repeating the reconciliation does not reverse twice' );
	$o = wc_get_order( $id );
	$o->set_date_paid( time() );
	$o->save();
	$o->update_status( 'processing' );
	$c( 100 === bsc_bp_get_balance( $uid ) && 1 === $ledger( $id, 'order_complete' ), 'reinstated order recovers its points without a second credit' );
	$c( bsc_bp_order_net_points( $id ) === bsc_bp_get_balance( $uid ), 'order net points match the balance' );

	// Refund: partial then total, retried.
	wc_create_refund( array( 'order_id' => $id, 'amount' => 40000, 'reason' => '#327' ) );
	bsc_bp_reconcile_order_points( $id, false );
	bsc_bp_reconcile_order_points( $id, false );
	$c( 60 === bsc_bp_get_balance( $uid ), 'partial refund of 40% leaves 60 points (retry safe)' );
	wc_create_refund( array( 'order_id' => $id, 'amount' => 60000, 'reason' => '#327' ) );
	bsc_bp_reconcile_order_points( $id, false );
	$c( 0 === bsc_bp_get_balance( $uid ), 'full refund leaves 0 points' );

	// Redemption: debit once, never below zero, tolerate refunds that create a debt.
	$o2 = $pay( $paid_order( $uid, array( array( $pid, 1, 100000 ) ), 0, 0 ) );
	$base = bsc_bp_get_balance( $uid );
	$neg  = bsc_bp_add_ledger_entry( $uid, -( $base + 1 ), 'redeem', null, array( 'event_key' => 'redeem:test327:over' ) );
	$c( empty( $neg['ok'] ) && 'insufficient_points' === $neg['error'] && $base === bsc_bp_get_balance( $uid ), 'redeeming more than the balance is refused and changes nothing' );
	$cid = wp_insert_post( array( 'post_title' => 'BSC327-' . wp_generate_password( 6, false ), 'post_status' => 'publish', 'post_type' => 'shop_coupon', 'post_author' => $uid ) );
	$coupon_ids[] = $cid;
	update_post_meta( $cid, '_bsc_bp_user_id', $uid );
	update_post_meta( $cid, '_bsc_bp_points_used', 60 );
	$d1 = bsc_bp_add_ledger_entry( $uid, -60, 'redeem', null, array( 'event_key' => 'redeem:coupon:' . $cid ) );
	$d2 = bsc_bp_add_ledger_entry( $uid, -60, 'redeem', null, array( 'event_key' => 'redeem:coupon:' . $cid ) );
	$c( ! empty( $d1['ok'] ) && ! empty( $d2['already_applied'] ) && $base - 60 === bsc_bp_get_balance( $uid ), 'the same redemption event debits once' );
	$tiers = bsc_bp_get_tiers();
	$c( ! empty( $tiers ) && $tiers[0]['points'] > 0 && $tiers[0]['price'] > 0, 'redemption tiers are configured' );
	// Refund after spending the points leaves a debt instead of failing.
	wc_create_refund( array( 'order_id' => $o2->get_id(), 'amount' => 100000, 'reason' => '#327' ) );
	bsc_bp_reconcile_order_points( $o2->get_id(), false );
	$c( -60 === bsc_bp_get_balance( $uid ), 'refund after redeeming records the debt (-60) rather than losing the reversal' );
	$sum = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(delta),0) FROM {$table} WHERE user_id = %d", $uid ) );
	$c( $sum === bsc_bp_get_balance( $uid ), 'balance still equals the ledger sum' );
	$c( empty( bsc_bp_reconciliation_report( array( 'user_id' => $uid ) )['anomalies'] ), 'reconciliation report is clean' );

	// Unpaid / failed Wompi orders do not earn.
	$u = $paid_order( $uid, array( array( $pid, 1, 100000 ) ) );
	$u->set_payment_method( 'wompi' );
	$u->save();
	$before = bsc_bp_get_balance( $uid );
	$u->update_status( 'processing' );
	$c( $before === bsc_bp_get_balance( $uid ), 'processing without paid date or Wompi transaction does not earn' );
} finally {
	$coupon_ids && array_map( static fn( $i ) => wp_delete_post( $i, true ), $coupon_ids );
	foreach ( $order_ids as $oid ) {
		wp_clear_scheduled_hook( 'bsc_expire_stock_reservation', array( $oid ) );
		$wpdb->delete( $table, array( 'order_id' => $oid ) );
		$ord = wc_get_order( $oid );
		if ( $ord ) {
			$ord->delete( true );
		}
	}
	if ( $uid ) {
		$wpdb->delete( $table, array( 'user_id' => $uid ) );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );
	}
	if ( $pid ) {
		wp_delete_post( $pid, true );
	}
	if ( function_exists( 'WC' ) && WC()->cart ) {
		WC()->cart->empty_cart();
	}
}
$c( ! $uid || ! get_userdata( $uid ), 'fixture user removed' );
$c( ! $pid || ! get_post( $pid ), 'fixture product removed' );
echo "{$ok} passed, {$bad} failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
