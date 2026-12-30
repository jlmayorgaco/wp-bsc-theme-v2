<?php
/**
 * LOG-04: la conciliación de devoluciones detecta huecos y no escribe nada.
 * Run: BSC_LOCAL_INTEGRATION=1 php tests/returns-reconciliation-integration.php (local WordPress only).
 * Usa pedidos, producto y usuario sintéticos que se borran al final.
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
$checks = 0;
$failures = array();
function rr_check( $condition, string $label ): void {
	global $checks, $failures;
	++$checks;
	echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $condition ) {
		$failures[] = $label;
	}
}
function rr_codes( int $order_id ): array {
	return array_values( array_unique( wp_list_pluck( BSC_Returns_Reconciliation::analyze_order( wc_get_order( $order_id ) ), 'code' ) ) );
}
function rr_stock( int $id ): int {
	wp_cache_delete( $id, 'post_meta' );
	return BSC_Stock::get_total_stock( $id );
}
function rr_order( int $pid, int $qty, int $user = 0 ): int {
	$order = wc_create_order( array( 'customer_id' => $user ) );
	$order->set_payment_method( 'wompi' );
	$order->set_currency( 'COP' );
	$order->add_product( wc_get_product( $pid ), $qty );
	$order->calculate_totals();
	$order->save();
	BSC_Order_Stock::allocate( $order->get_id(), true );
	$order = wc_get_order( $order->get_id() );
	$order->set_date_paid( time() );
	$order->set_transaction_id( 'rr-fixture-' . $order->get_id() );
	$order->set_status( 'processing' );
	$order->save();
	return $order->get_id();
}
function rr_refund( int $order_id, int $qty, bool $restock, ?float $amount = null ) {
	$order = wc_get_order( $order_id );
	$item  = current( $order->get_items() );
	$args  = array( 'order_id' => $order_id, 'amount' => $amount ?? $qty * 10000, 'restock_items' => $restock );
	if ( null === $amount ) {
		$args['line_items'] = array( $item->get_id() => array( 'qty' => $qty, 'refund_total' => $qty * 10000 ) );
	}
	return wc_create_refund( $args );
}
$orders = array();
$product = new WC_Product_Simple();
$product->set_name( 'BSC returns reconciliation disposable fixture' );
$product->set_status( 'private' );
$product->set_regular_price( 10000 );
$product->save();
$pid = $product->get_id();
update_post_meta( $pid, '_stock_bodega', 10 );
update_post_meta( $pid, '_stock_tienda', 0 );
BSC_Stock::sync_stock_status( $pid );
$user_id = wp_insert_user( array( 'user_login' => 'rr_fixture_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'rr-fixture-' . wp_generate_password( 6, false ) . '@example.invalid' ) );
global $wpdb;
$ledger_ids = array();
try {
	$stock0 = rr_stock( $pid );
	// A: reembolso parcial con reposición: limpio, y repetir el hook no devuelve dos veces.
	$a = rr_order( $pid, 3 );
	$after_sale = rr_stock( $pid );
	$r = rr_refund( $a, 1, true );
	rr_check( ! is_wp_error( $r ), 'reembolso parcial creado' );
	rr_check( $after_sale + 1 === rr_stock( $pid ), 'reembolso parcial devuelve 1 unidad' );
	BSC_Order_Stock::refund( $r->get_id(), array( 'order_id' => $a, 'restock_items' => true, 'line_items' => array( current( wc_get_order( $a )->get_items() )->get_id() => array( 'qty' => 1 ) ) ) );
	rr_check( $after_sale + 1 === rr_stock( $pid ), 'repetir el evento no devuelve stock dos veces' );
	rr_check( array() === rr_codes( $a ), 'parcial con reposición: sin hallazgos' );
	$before = rr_stock( $pid );
	rr_codes( $a );
	rr_check( $before === rr_stock( $pid ), 'la conciliación no mueve stock' );

	// B: reembolso sin reposición (artículo dañado): se marca para revisar y el stock no sube.
	$b = rr_order( $pid, 2 );
	$sold = rr_stock( $pid );
	rr_refund( $b, 1, false );
	rr_check( $sold === rr_stock( $pid ), 'artículo dañado no vuelve al disponible' );
	rr_check( in_array( 'reembolso_sin_reposicion', rr_codes( $b ), true ), 'reembolso sin reposición señalado' );

	// C: reembolsos de monto igual seguidos: duplicado.
	$c = rr_order( $pid, 2 );
	rr_refund( $c, 0, false, 5000.0 );
	rr_refund( $c, 0, false, 5000.0 );
	rr_check( in_array( 'reembolso_duplicado', rr_codes( $c ), true ), 'reembolso duplicado señalado' );

	// D: reposición sin reembolso que la respalde.
	$d = rr_order( $pid, 2 );
	rr_refund( $d, 1, false );
	$order = wc_get_order( $d );
	$item  = current( $order->get_items() );
	$item->update_meta_data( '_bsc_stock_restore_events', array( 'refund:999999991' ) );
	$item->update_meta_data( '_bsc_stock_restored_bodega', 2 );
	$item->save();
	$codes = rr_codes( $d );
	rr_check( in_array( 'reposicion_sin_reembolso', $codes, true ), 'reposición sin reembolso señalada' );
	rr_check( in_array( 'reposicion_excede', $codes, true ), 'reposición mayor que lo reembolsado señalada' );

	// E: reembolso total con estado incoherente.
	$e = rr_order( $pid, 1 );
	rr_refund( $e, 1, true );
	$order = wc_get_order( $e );
	$order->set_status( 'processing' );
	$order->save();
	rr_check( in_array( 'estado_incoherente', rr_codes( $e ), true ), 'reembolso total con estado processing señalado' );
	$order->set_status( 'refunded' );
	$order->save();
	rr_check( ! in_array( 'estado_incoherente', rr_codes( $e ), true ), 'reembolso total con estado refunded: coherente' );

	// F: puntos.
	$f = rr_order( $pid, 2, $user_id );
	$wpdb->insert( bsc_bp_table(), array( 'user_id' => $user_id, 'delta' => 100, 'balance_after' => 100, 'reason' => 'order_complete', 'order_id' => $f, 'event_key' => 'rr-test:' . $f ) );
	$ledger_ids[] = (int) $wpdb->insert_id;
	rr_refund( $f, 1, true );
	bsc_bp_reconcile_order_points( $f, false );
	rr_check( ! in_array( 'puntos_desajustados', rr_codes( $f ), true ), 'puntos conciliados tras el reembolso: sin hallazgo' );
	$wpdb->insert( bsc_bp_table(), array( 'user_id' => $user_id, 'delta' => 40, 'balance_after' => 140, 'reason' => 'order_reconcile', 'order_id' => $f, 'event_key' => 'rr-test-extra:' . $f ) );
	$ledger_ids[] = (int) $wpdb->insert_id;
	rr_check( in_array( 'puntos_desajustados', rr_codes( $f ), true ), 'puntos de más señalados' );

	$orders = array( $a, $b, $c, $d, $e, $f );
	$rows = BSC_Returns_Reconciliation::scan( gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ), gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ) );
	$mine = array_filter( $rows, static fn( $r ) => in_array( $r['order_id'], $orders, true ) );
	rr_check( 6 === count( $mine ), 'scan encuentra los 6 pedidos sintéticos' );
	$agg = BSC_Returns_Reconciliation::aggregate( array_values( $mine ) );
	rr_check( 1 <= $agg['reembolso_duplicado']['orders'] && 1 <= $agg['puntos_desajustados']['orders'], 'agregado cuenta los hallazgos' );
	rr_check( false === strpos( wp_json_encode( $agg ), '@' ), 'el agregado no lleva datos personales' );
} finally {
	foreach ( $orders as $order_id ) {
		$o = wc_get_order( $order_id );
		if ( $o ) {
			$o->delete( true );
		}
	}
	foreach ( $ledger_ids as $lid ) {
		$wpdb->delete( bsc_bp_table(), array( 'id' => $lid ) );
	}
	$wpdb->delete( bsc_bp_table(), array( 'user_id' => $user_id ) );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $user_id );
	wp_delete_post( $pid, true );
}
echo wp_json_encode( array( 'checks' => $checks, 'failures' => $failures ) ) . PHP_EOL;
exit( $failures ? 1 : 0 );
