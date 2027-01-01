<?php
/**
 * BI-05 (#159): recompra por cohorte y cuadre con el puente de ventas (BI-01) sobre pedidos HPOS reales.
 * Reloj fijo en 2031, fuera de todo pedido real: el corte solo ve los pedidos sintéticos de esta prueba.
 * Sin correo ni red; los hooks de estado se quitan para no encolar avisos. Todo lo creado se borra en finally.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
$GLOBALS['wp_filter'] = $GLOBALS['wp_filter'] ?? array();
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 1 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
bsc_business_load();

$ok = 0;
$bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };
// Side effects of paying an order (mail, GA4, recovery, stock, follow-ups) are outside this test.
foreach ( array( 'woocommerce_order_status_changed', 'woocommerce_order_status_processing', 'woocommerce_order_status_pending_to_processing',
	'woocommerce_payment_complete', 'woocommerce_new_order', 'woocommerce_update_order', 'woocommerce_order_refunded', 'woocommerce_refund_created' ) as $hook ) {
	remove_all_actions( $hook );
}
// Deterministic DW-07 log: no rejected attempts recorded.
add_filter( 'pre_option_' . BSC_STOCK_FAILED_OPTION, static fn() => array(), PHP_INT_MAX );

global $wpdb;
$tag = 'tbi05' . strtolower( wp_generate_password( 6, false, false ) );
$zone = wp_timezone();
$until = new DateTimeImmutable( '2031-03-01 00:00:00', $zone );
$at = static fn( int $days ) => $until->modify( "-$days days" )->setTime( 12, 0 );
$orders = array();
$users = array();
$stock_row = $until->format( 'Y-m-d' );
$preexisting = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bsc_bi_stock WHERE observed = %s", $stock_row ) );
$make = function ( int $customer, float $total, int $days_ago, array $meta = array() ) use ( &$orders, $at, $tag ): WC_Order {
	$o = wc_create_order( array( 'created_via' => 'checkout' ) );
	$orders[] = $o->get_id();
	$o->set_created_via( empty( $meta['_bsc_is_showroom_sale'] ) ? 'checkout' : 'admin' );
	$o->set_customer_id( $customer );
	$o->set_payment_method( 'bacs' );
	$o->set_currency( get_woocommerce_currency() );
	$o->set_total( $total );
	$o->set_date_created( $at( $days_ago )->getTimestamp() );
	$o->set_date_paid( $at( $days_ago )->getTimestamp() );
	$o->set_status( 'processing' );
	$o->update_meta_data( '_bsc_test_fixture', $tag );
	foreach ( $meta as $k => $v ) {
		$o->update_meta_data( $k, $v );
	}
	$o->save();
	return wc_get_order( $o->get_id() );
};

try {
	$c( '1' === get_option( 'bsc_bi_schema' ) && 'COP' === get_woocommerce_currency(), 'Esquema BI y moneda COP disponibles' );
	$c( '0' === (string) $preexisting, 'Sin observación de stock previa en la fecha fija' );
	foreach ( array( 'a', 'b' ) as $who ) {
		$id = wp_insert_user( array( 'user_login' => $tag . '_' . $who, 'user_pass' => wp_generate_password( 24 ), 'user_email' => $tag . '-' . $who . '@example.invalid', 'role' => 'customer' ) );
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( 'user_fixture' );
		}
		$users[ $who ] = $id;
	}
	// Prior window (28–55 days ago) and an older first purchase that opens a cohort.
	$make( $users['b'], 60000, 100 );
	$make( $users['a'], 80000, 40 );
	$make( 0, 10000, 40 );
	// Current window (last 28 days): two accounts, two guests (web and showroom), one full refund.
	$make( $users['a'], 100000, 5 );
	$make( $users['b'], 50000, 5 );
	$make( 0, 30000, 5 );
	$make( 0, 20000, 5, array( '_bsc_is_showroom_sale' => '1' ) );
	$back = $make( $users['a'], 40000, 5 );
	$refund = new WC_Order_Refund();
	$refund->set_parent_id( $back->get_id() );
	$refund->set_amount( 40000 );
	$refund->set_total( -40000 );
	$refund->set_currency( get_woocommerce_currency() );
	$refund->set_date_created( $at( 4 )->getTimestamp() );
	$refund->save();
	$orders[] = $refund->get_id();

	$private = array();
	$report = bsc_business_build( $until, $private );
	$cu = $report['insights']['customers'];
	$w = $cu['windows']['current'];
	$p = $cu['windows']['prior'];
	$c( 5 === $w['orders'] && 2 === $w['accounts'] && 2 === $w['guests'] && 1 === $w['refunded'], 'Ventana actual: 5 pedidos = 2 de cuentas + 2 sin cuenta + 1 devuelto' );
	$c( 2 === $p['orders'] && 1 === $p['accounts'] && 1 === $p['guests'], 'Ventana previa separada: 1 de cuenta + 1 sin cuenta' );
	$bridge = BSC_Business_Analysis::bridge( $report['previous']['channels'], $report['current']['channels'] );
	$c( $bridge['current']['orders'] === $w['orders'] && $bridge['prior']['orders'] === $p['orders'], 'Pedidos del reparto de compradoras = pedidos del puente en ambas ventanas' );
	$c( 200000 === $bridge['current']['net'] && abs( $w['paid'] - 240000 ) < 0.01 && 110000 === $bridge['observed_change'], 'Cobros cuadran: 240.000 cobrados, 200.000 netos, cambio 110.000' );
	$c( $cu['bridge_check']['current']['matches'] && $cu['bridge_check']['prior']['matches'], 'El corte guarda el cuadre con el puente' );
	$c( 4 === $w['channels']['web']['orders'] && 1 === $w['channels']['showroom']['orders'] && 1 === $bridge['channels']['showroom']['current']['orders'], 'Canales del reparto iguales a los del puente' );
	$c( 2 === $cu['accounts'] && 2 === array_sum( $cu['cohort_sizes'] ) && 3 === $cu['guest_orders'] && 1 === $cu['refunded_orders'], 'Cohortes solo con cuentas; invitadas y devoluciones aparte' );
	$rated = array_filter( $cu['cohort_rates'], static fn( $r ) => null !== $r['rate'] );
	$c( ! $rated && array_filter( $cu['cohort_rates'], static fn( $r ) => 'insufficient' === $r['status'] ), 'Con menos de ' . BSC_Business_Retention::MIN_COHORT . ' cuentas no hay tasa: muestra insuficiente' );
	$service = $private['finance']['service'] ?? null;
	$c( is_array( $service ) && 0 === $service['totals']['refs'] && null === $service['failed_by_stock'], 'Sin observaciones de stock en 2031 no se inventa rotación ni intentos' );
	// User IDs may coincide with the 30/60/90-day windows. Rename only those
	// known dimensions on a copy. Keep checking keys inside the cells and bridge.
	$anonymous = static function ( array $customers, array $channels, array $ids ) use ( $tag ): bool {
		foreach ( $customers['cohorts'] as $month => $windows ) {
			foreach ( $windows as $days => $cell ) {
				if ( in_array( $days, BSC_Business_Retention::WINDOWS, true ) ) {
					unset( $customers['cohorts'][ $month ][ $days ] );
					$customers['cohorts'][ $month ][ 'days_' . $days ] = $cell;
				}
			}
		}
		$json = wp_json_encode( array( $customers, $channels ) );
		return is_string( $json ) && 0 === preg_match( '/@|' . preg_quote( $tag, '/' ) . '|"(' . implode( '|', array_map( 'intval', $ids ) ) . ')"\s*:/', $json );
	};
	$c( $anonymous( $cu, $bridge, $users ), 'El agregado no lleva correos ni identificadores de cuentas' );
	$fixture = array( 'cohorts' => array( '2031-01' => array( 60 => array( 'eligible' => 2, 'repeat' => 1 ) ) ) );
	$c( $anonymous( $fixture, array(), array( 60 ) ), 'Una ventana de 60 días no se confunde con la cuenta 60' );
	$fixture['cohorts']['2031-01'][60]['users'] = array( 60 => 1 );
	$c( ! $anonymous( $fixture, array(), array( 60 ) ) && ! $anonymous( $cu, array( 60 => 1 ), array( 60 ) ), 'Se detecta la cuenta 60 dentro de la celda y del puente' );
} catch ( Throwable $e ) {
	$c( false, 'Excepción ' . get_class( $e ) . ': ' . $e->getMessage() );
} finally {
	foreach ( array_reverse( $orders ) as $id ) {
		$o = wc_get_order( $id );
		if ( $o ) {
			$o->delete( true );
		}
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d", $id ) ) as $note ) {
			wp_delete_comment( (int) $note, true );
		}
	}
	foreach ( $users as $id ) {
		wp_delete_user( $id );
	}
	if ( '0' === (string) $preexisting ) {
		$wpdb->delete( $wpdb->prefix . 'bsc_bi_stock', array( 'observed' => $stock_row ) );
	}
}
$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key = '_bsc_test_fixture' AND meta_value = %s", $tag ) )
	+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $tag ) . '%' ) )
	+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bsc_bi_stock WHERE observed = %s", $stock_row ) );
if ( $orders ) {
	$in = implode( ',', array_map( 'intval', $orders ) );
	$left += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE id IN ($in) OR parent_order_id IN ($in)" )
		+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID IN ($in) OR post_parent IN ($in)" )
		+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID IN ($in)" );
}
$c( 0 === $left, 'Limpieza total de pedidos, reembolso, usuarios y observación de stock' );
echo "$ok passed, $bad failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
