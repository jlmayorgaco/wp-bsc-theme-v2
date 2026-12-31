<?php
/**
 * LOG-04: devolución parcial y total repetidas afectan una sola vez stock y saldo de puntos,
 * el artículo dañado no vuelve al disponible y el caso se cierra con auditoría que se conserva.
 * Run: BSC_LOCAL_INTEGRATION=1 php tests/return-case-close-integration.php (WordPress local, HPOS).
 * Pedidos, reembolsos, producto, usuario y puntos sintéticos; todo se borra al final.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 'Set BSC_LOCAL_INTEGRATION=1 in a local WordPress installation.' );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][ PHP_INT_MAX ][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 'Local site required.' );
}
$mails = 0;
add_filter( 'pre_wp_mail', static function () use ( &$mails ) {
	++$mails;
	return true;
}, PHP_INT_MAX );
add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );
wp_set_current_user( 0 );

$checks   = 0;
$failures = array();
function rc_check( $condition, string $label ): void {
	global $checks, $failures;
	++$checks;
	echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $condition ) {
		$failures[] = $label;
	}
}
function rc_stock( int $id ): int {
	wp_cache_delete( $id, 'post_meta' );
	return BSC_Stock::get_total_stock( $id );
}
function rc_points( int $order_id, int $user_id ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(delta),0) FROM ' . bsc_bp_table() . " WHERE user_id = %d AND order_id = %d AND reason IN ('order_complete','order_refund','order_reconcile')", $user_id, $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Internal table name.
}
function rc_order( int $pid, int $qty, int $user ): int {
	$order = wc_create_order( array( 'customer_id' => $user ) );
	$order->set_payment_method( 'wompi' );
	$order->set_currency( 'COP' );
	$order->add_product( wc_get_product( $pid ), $qty );
	$order->calculate_totals();
	$order->save();
	BSC_Order_Stock::allocate( $order->get_id(), true );
	$order = wc_get_order( $order->get_id() );
	$order->set_date_paid( time() );
	$order->set_transaction_id( 'rc-fixture-' . $order->get_id() );
	$order->set_status( 'processing' );
	$order->save();
	bsc_bp_award_order_points( $order->get_id(), 'rc_fixture' );
	return $order->get_id();
}
function rc_line( int $order_id, int $qty, int $damaged = 0 ): array {
	$item = current( wc_get_order( $order_id )->get_items() );
	$line = array( 'qty' => $qty, 'refund_total' => $qty * 10000 );
	if ( $damaged ) {
		$line['bsc_damaged_qty'] = $damaged;
	}
	return array( $item->get_id() => $line );
}
function rc_refund( int $order_id, int $qty, bool $restock, float $amount, int $damaged = 0 ) {
	return wc_create_refund( array( 'order_id' => $order_id, 'amount' => $amount, 'restock_items' => $restock, 'line_items' => rc_line( $order_id, $qty, $damaged ) ) );
}
function rc_notes( int $order_id, string $needle ): int {
	return count( array_filter( wc_get_order_notes( array( 'order_id' => $order_id ) ), static fn( $n ) => false !== strpos( $n->content, $needle ) ) );
}

global $wpdb;
$orders  = array();
$product = new WC_Product_Simple();
$product->set_name( 'BSC return case disposable fixture' );
$product->set_status( 'private' );
$product->set_regular_price( 10000 );
$product->save();
$pid = $product->get_id();
update_post_meta( $pid, '_stock_bodega', 20 );
update_post_meta( $pid, '_stock_tienda', 0 );
BSC_Stock::sync_stock_status( $pid );
$user_id = wp_insert_user( array( 'user_login' => 'rc_fixture_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'rc-fixture-' . wp_generate_password( 6, false ) . '@example.invalid' ) );
try {
	rc_check( rc_is_hpos(), 'almacenamiento de pedidos HPOS activo' );
	$stock0 = rc_stock( $pid );

	// A: parcial y luego total, con reintentos de cada evento.
	$a = rc_order( $pid, 3, $user_id );
	$orders[] = $a;
	$awarded = rc_points( $a, $user_id );
	rc_check( $awarded > 0, 'el pedido sintético acredita Bubble Points' );
	rc_check( $stock0 - 3 === rc_stock( $pid ), 'la venta descuenta 3 unidades' );
	$r1 = rc_refund( $a, 1, true, 10000.0 );
	rc_check( ! is_wp_error( $r1 ), 'reembolso parcial creado' );
	$after_partial = rc_stock( $pid );
	$net_partial   = rc_points( $a, $user_id );
	rc_check( $stock0 - 2 === $after_partial, 'parcial: vuelve 1 unidad al disponible' );
	rc_check( (int) floor( $awarded * 2 / 3 ) === $net_partial, 'parcial: puntos netos proporcionales a lo no reembolsado' );
	BSC_Order_Stock::refund( $r1->get_id(), array( 'order_id' => $a, 'restock_items' => true, 'line_items' => rc_line( $a, 1 ) ) );
	do_action( 'woocommerce_order_refunded', $a, $r1->get_id() );
	bsc_bp_reconcile_order_points( $a, false );
	rc_check( $after_partial === rc_stock( $pid ), 'parcial repetido: el stock no sube otra vez' );
	rc_check( $net_partial === rc_points( $a, $user_id ), 'parcial repetido: los puntos no se descuentan otra vez' );

	$r2 = rc_refund( $a, 2, true, 20000.0 );
	rc_check( ! is_wp_error( $r2 ), 'reembolso total del resto creado' );
	rc_check( $stock0 === rc_stock( $pid ), 'total: el stock vuelve al inicial' );
	rc_check( 0 === rc_points( $a, $user_id ), 'total: el crédito de puntos queda en 0' );
	rc_check( 'refunded' === wc_get_order( $a )->get_status(), 'total: pedido en estado Reembolsado' );
	$again = rc_refund( $a, 2, true, 20000.0 );
	rc_check( is_wp_error( $again ), 'total repetido con monto: WooCommerce lo rechaza' );
	$retry = rc_refund( $a, 2, true, 0.0 );
	rc_check( $stock0 === rc_stock( $pid ), 'total reintentado sin monto: el stock no pasa del vendido' );
	rc_check( 0 === rc_points( $a, $user_id ), 'total reintentado: los puntos no bajan de 0' );
	rc_check( 30000.0 === (float) wc_get_order( $a )->get_total_refunded(), 'total reintentado: saldo reembolsado sigue en 30000' );

	$case = BSC_Return_Case::close( $a, array( 'reason' => 'fixture' ) );
	rc_check( is_array( $case ) && 'closed' === $case['status'], 'el caso A se cierra' );
	rc_check( is_array( $case ) && 0 === $case['points_net'] && 3 === $case['restocked'] && 30000.0 === $case['refunded'], 'la foto de cierre cuadra (puntos 0, 3 repuestas, 30000)' );
	rc_check( 1 === rc_notes( $a, 'Caso de devolución cerrado' ), 'el cierre deja una nota de auditoría' );
	$again = BSC_Return_Case::close( $a );
	rc_check( is_array( $again ) && $again['closed_at'] === $case['closed_at'], 'cerrar otra vez devuelve la misma foto' );
	rc_check( 1 === rc_notes( $a, 'Caso de devolución cerrado' ), 'cerrar otra vez no duplica la nota' );
	$fresh = BSC_Return_Case::get( wc_get_order( $a ) );
	rc_check( is_array( $fresh ) && $fresh['refund_ids'] === $case['refund_ids'], 'la auditoría persiste al recargar el pedido' );

	// B: devolución con una unidad dañada: se reembolsa pero no vuelve al disponible.
	$b = rc_order( $pid, 2, $user_id );
	$orders[] = $b;
	$sold = rc_stock( $pid );
	$rb = rc_refund( $b, 2, true, 20000.0, 1 );
	rc_check( ! is_wp_error( $rb ), 'reembolso con unidad dañada creado' );
	rc_check( $sold + 1 === rc_stock( $pid ), 'dañado: solo la unidad sana vuelve al disponible' );
	BSC_Order_Stock::refund( $rb->get_id(), array( 'order_id' => $b, 'restock_items' => true, 'line_items' => rc_line( $b, 2, 1 ) ) );
	rc_check( $sold + 1 === rc_stock( $pid ), 'dañado repetido: el stock no cambia' );
	rc_check( 1 === rc_notes( $b, 'marcadas como dañadas' ), 'dañado: una sola nota de auditoría' );
	rc_check( ! in_array( 'reembolso_sin_reposicion', wp_list_pluck( BSC_Returns_Reconciliation::analyze_order( wc_get_order( $b ) ), 'code' ), true ), 'dañado registrado: la conciliación no lo marca como hueco' );
	$case_b = BSC_Return_Case::close( $b );
	rc_check( is_array( $case_b ) && 1 === $case_b['damaged'] && 1 === $case_b['restocked'] && 0 === $case_b['points_net'], 'cierre B: 1 dañada, 1 repuesta, puntos 0' );

	// C: dañado sin reponer (restock apagado): no sube stock y queda registrado.
	$c = rc_order( $pid, 2, $user_id );
	$orders[] = $c;
	$sold      = rc_stock( $pid );
	$awarded_c = rc_points( $c, $user_id );
	$rc        = rc_refund( $c, 1, false, 10000.0, 1 );
	rc_check( $sold === rc_stock( $pid ), 'dañado sin reposición: el stock no sube' );
	$item = current( wc_get_order( $c )->get_items() );
	$item->read_meta_data( true );
	rc_check( array( 'refund:' . $rc->get_id() => 1 ) === (array) $item->get_meta( '_bsc_return_damaged', true ), 'dañado sin reposición: queda registrado en la línea' );
	rc_check( (int) floor( $awarded_c / 2 ) === rc_points( $c, $user_id ), 'parcial C: puntos netos de la mitad no reembolsada' );

	// D: con hallazgo de error (reembolso duplicado) el caso no se cierra.
	$d = rc_order( $pid, 2, $user_id );
	$orders[] = $d;
	wc_create_refund( array( 'order_id' => $d, 'amount' => 5000.0 ) );
	wc_create_refund( array( 'order_id' => $d, 'amount' => 5000.0 ) );
	$blocked = BSC_Return_Case::close( $d );
	rc_check( is_wp_error( $blocked ) && 'return_case_findings' === $blocked->get_error_code(), 'reembolso duplicado: el cierre se rechaza' );
	rc_check( null === BSC_Return_Case::get( wc_get_order( $d ) ), 'cierre rechazado: no queda foto' );

	// E: sin reembolsos no hay caso.
	$e = rc_order( $pid, 1, $user_id );
	$orders[] = $e;
	$none = BSC_Return_Case::close( $e );
	rc_check( is_wp_error( $none ) && 'return_case_no_refund' === $none->get_error_code(), 'pedido sin reembolso: no se cierra caso' );
	rc_check( array() === BSC_Return_Case::order_action( array(), wc_get_order( $a ) ), 'sin permisos no aparece la acción de cierre' );
	echo 'INFO correos interceptados sin enviar: ' . $mails . PHP_EOL;
} catch ( Throwable $t ) {
	rc_check( false, 'excepción: ' . $t->getMessage() );
} finally {
	$refund_ids = array();
	foreach ( $orders as $order_id ) {
		$o = wc_get_order( $order_id );
		if ( ! $o ) {
			continue;
		}
		foreach ( $o->get_refunds() as $refund ) {
			$refund_ids[] = (int) $refund->get_id();
		}
		foreach ( wc_get_order_notes( array( 'order_id' => $order_id ) ) as $note ) {
			wc_delete_order_note( $note->id );
		}
		foreach ( $refund_ids as $rid ) {
			$r = wc_get_order( $rid );
			if ( $r ) {
				$r->delete( true );
			}
		}
		$o->delete( true );
		foreach ( array( 'bsc_retry_stock_refund', 'bsc_bp_reconcile_order_points', 'bsc_expire_stock_reservation', 'bsc_sync_showroom_customer' ) as $hook ) {
			wp_clear_scheduled_hook( $hook, array( $order_id ) );
		}
	}
	wp_clear_scheduled_hook( 'bsc_retry_stock_refund' );
	$owners = array_merge( $orders, $refund_ids );
	if ( $owners ) {
		$in = implode( ',', array_map( 'intval', $owners ) );
		foreach ( $wpdb->get_col( "SELECT order_item_id FROM {$wpdb->prefix}woocommerce_order_items WHERE order_id IN ({$in})" ) as $item_id ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer list.
			wc_delete_order_item( (int) $item_id );
		}
		$left_items = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_items WHERE order_id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer list.
		$left_orders = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer list.
		$left_notes = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer list.
		rc_check( 0 === $left_items + $left_orders + $left_notes, 'limpieza: sin pedidos, reembolsos, líneas ni notas sintéticas' );
	}
	$wpdb->delete( bsc_bp_table(), array( 'user_id' => $user_id ) );
	delete_user_meta( $user_id, 'bsc_bubble_points' );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $user_id );
	wp_delete_post( $pid, true );
	rc_check( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . bsc_bp_table() . ' WHERE user_id = %d', $user_id ) ) && ! get_post( $pid ), 'limpieza: sin puntos ni producto sintéticos' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Internal table name.
}
echo wp_json_encode( array( 'checks' => $checks, 'failures' => $failures ) ) . PHP_EOL;
exit( $failures ? 1 : 0 );

function rc_is_hpos(): bool {
	return class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
}
