<?php
/**
 * Local fixture test: a reused pending order must reserve BSC stock only once.
 * Run: BSC_LOCAL_INTEGRATION=1 php tests/order-stock-reuse.php (local WordPress only).
 * Set BSC_STOCK_REUSE_WITHOUT_FIX=1 to unhook the fix and watch the double deduction.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 'Set BSC_LOCAL_INTEGRATION=1 in a local WordPress installation.' );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 'Local site required.' );
}
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );
if ( '1' === getenv( 'BSC_STOCK_REUSE_WITHOUT_FIX' ) ) {
	remove_action( 'woocommerce_remove_order_items', array( 'BSC_Order_Stock', 'order_items_removed' ), 5 );
}
$checks   = 0;
$failures = array();
function reuse_check( $condition, string $label ): void {
	global $checks, $failures;
	++$checks;
	echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $condition ) {
		$failures[] = $label;
	}
}
function reuse_stock( int $id ): int {
	wp_cache_delete( $id, 'post_meta' );
	return BSC_Stock::get_total_stock( $id );
}
$created = array();
$product = new WC_Product_Simple();
$product->set_name( 'BSC stock reuse disposable fixture' );
$product->set_status( 'private' );
$product->set_regular_price( 10000 );
$product->save();
$pid = $product->get_id();
update_post_meta( $pid, '_stock_bodega', 3 );
update_post_meta( $pid, '_stock_tienda', 2 );
BSC_Stock::sync_stock_status( $pid );
try {
	$order     = wc_create_order();
	$created[] = $order->get_id();
	$order->set_payment_method( 'wompi' );
	$order->set_currency( 'COP' );
	$order->add_product( wc_get_product( $pid ), 2 );
	$order->calculate_totals();
	$order->save();
	$id = $order->get_id();
	reuse_check( true === BSC_Order_Stock::allocate( $id, false ), 'first checkout reserves' );
	reuse_check( 3 === reuse_stock( $pid ), 'stock 5 -> 3 after the first reservation' );

	// WooCommerce reuses order_awaiting_payment exactly like this: drop the lines, add new ones, run the checkout hooks again.
	$order = wc_get_order( $id );
	$order->remove_order_items();
	reuse_check( 5 === reuse_stock( $pid ), 'removing the lines gives their reservation back' );
	$order->add_product( wc_get_product( $pid ), 2 );
	$order->calculate_totals();
	$order->save();
	reuse_check( true === BSC_Order_Stock::allocate( $id, false ), 'retried checkout reserves' );
	reuse_check( 3 === reuse_stock( $pid ), 'reused order deducts stock once (5 -> 3, not 1)' );
	reuse_check( true === BSC_Order_Stock::allocate( $id, false ) && 3 === reuse_stock( $pid ), 'repeating the reservation is idempotent' );

	// A second reuse still nets a single deduction.
	$order = wc_get_order( $id );
	$order->remove_order_items();
	$order->add_product( wc_get_product( $pid ), 1 );
	$order->calculate_totals();
	$order->save();
	BSC_Order_Stock::allocate( $id, false );
	reuse_check( 4 === reuse_stock( $pid ), 'second reuse with one unit nets one unit' );

	// Cancelling gives the last reservation back exactly once.
	wc_get_order( $id )->update_status( 'cancelled' );
	reuse_check( 5 === reuse_stock( $pid ), 'cancelling restores the remaining reservation' );

	// A paid order never gets its stock returned by removing lines from it.
	$paid = wc_create_order();
	$created[] = $paid->get_id();
	$paid->set_payment_method( 'wompi' );
	$paid->add_product( wc_get_product( $pid ), 2 );
	$paid->calculate_totals();
	$paid->save();
	BSC_Order_Stock::allocate( $paid->get_id(), false );
	$paid = wc_get_order( $paid->get_id() );
	$paid->set_date_paid( time() );
	$paid->save();
	$before = reuse_stock( $pid );
	$paid->remove_order_items();
	reuse_check( $before === reuse_stock( $pid ), 'a paid order keeps its stock when lines are removed' );
} finally {
	foreach ( $created as $order_id ) {
		wp_clear_scheduled_hook( 'bsc_expire_stock_reservation', array( $order_id ) );
		$o = wc_get_order( $order_id );
		if ( $o ) {
			$o->delete( true );
		}
	}
	wp_delete_post( $pid, true );
}
echo wp_json_encode( array( 'checks' => $checks, 'failures' => $failures ) ) . PHP_EOL;
exit( $failures ? 1 : 0 );
