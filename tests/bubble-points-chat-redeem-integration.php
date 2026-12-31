<?php
/**
 * VT11: canje de Bubble Points pedido desde el chat contra WooCommerce real (HPOS).
 * Personas, producto, pedidos y cupones sintéticos; todo se borra al final aunque falle.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
// Correo y red bloqueados antes de cargar WordPress.
$GLOBALS['wp_filter'] = isset( $GLOBALS['wp_filter'] ) && is_array( $GLOBALS['wp_filter'] ) ? $GLOBALS['wp_filter'] : array();
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]      = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Red bloqueada en la prueba.' ), 'accepted_args' => 1 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
require_once ABSPATH . 'wp-admin/includes/user.php';

use BSC\Chat\Infrastructure\Store\ChatPointsRedeemer;
use BSC\Chat\Infrastructure\Store\WaCouponReservation;

$ok  = 0;
$bad = 0;
$c   = function ( $r, $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};
global $wpdb;
$table    = bsc_bp_table();
$users    = array();
$orders   = array();
$products = array();
putenv( ChatPointsRedeemer::FLAG );
$debits = static fn( int $uid ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND reason = 'redeem'", $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$person = static function ( int $points ) use ( &$users ): int {
	$uid = wp_insert_user( array(
		'user_login' => 'vt11_' . wp_generate_password( 8, false, false ),
		'user_pass'  => wp_generate_password(),
		'user_email' => 'vt11-' . strtolower( wp_generate_password( 8, false, false ) ) . '@example.invalid',
		'role'       => 'customer',
	) );
	$users[] = (int) $uid;
	bsc_bp_add_ledger_entry( (int) $uid, $points, 'manual', null, array( 'event_key' => 'vt11:seed:' . $uid ) );
	return (int) $uid;
};
$chat_order = static function ( int $uid, int $product_id ) use ( &$orders ): WC_Order {
	$order = wc_create_order( array( 'customer_id' => $uid, 'created_via' => 'bsc-whatsapp' ) );
	$orders[] = $order->get_id();
	$order->add_product( wc_get_product( $product_id ), 1 );
	$order->set_billing_email( get_userdata( $uid )->user_email );
	$order->set_payment_method( 'wompi' );
	$order->calculate_totals( false );
	$order->save();
	return $order;
};
$apply = static function ( WC_Order $order, string $code, int $uid ): bool {
	$done = BSC_DB_Lock::transaction( static function () use ( $order, $code, $uid ) {
		try {
			WaCouponReservation::apply( $order, $code, $uid );
		} catch ( RuntimeException $error ) {
			return new WP_Error( 'vt11_coupon', $error->getMessage() );
		}
		$order->save();
		return true;
	} );
	return true === $done;
};

try {
	$tiers = require get_stylesheet_directory() . '/plugins/bubble-points/config/coupons.php';
	$c( 1000 === (int) $tiers[0]['points'] && 75000 === (int) $tiers[0]['price'], 'el primer tramo del programa es 1.000 puntos = $75.000' );

	// Escala del caso de la ficha (120 puntos y dos intentos de 100) al primer tramo real: 1.200 y dos de 1.000.
	$ana  = $person( 1200 );
	$bea  = $person( 5000 );
	$c( 1200 === bsc_bp_get_balance( $ana ), 'saldo sintético de 1.200 puntos' );
	$rid  = wp_generate_uuid4();
	$first = bsc_bp_redeem_for_request( $ana, 1000, $rid, 1200 );
	$c( ! empty( $first['ok'] ) && 75000 === $first['coupon_value'] && 200 === $first['balance'] && false === $first['replay'], 'canje de 1.000: cupón de $75.000 y saldo 200' );
	$coupon = new WC_Coupon( $first['coupon_code'] ?? '' );
	$c( $coupon->get_id() && 1 === $coupon->get_usage_limit() && 'fixed_cart' === $coupon->get_discount_type() && array( get_userdata( $ana )->user_email ) === $coupon->get_email_restrictions() && 'yes' === get_post_meta( $coupon->get_id(), 'individual_use', true ), 'cupón de un uso, de la titular y no acumulable' );
	$c( 'chat_redeem' === get_post_meta( $coupon->get_id(), '_bsc_bp_context', true ) && $rid === get_post_meta( $coupon->get_id(), '_bsc_bp_request_id', true ), 'el cupón guarda el origen y el identificador de solicitud' );

	$again = bsc_bp_redeem_for_request( $ana, 1000, $rid, 1200 );
	$c( ! empty( $again['ok'] ) && true === $again['replay'] && $again['coupon_code'] === $first['coupon_code'] && 200 === bsc_bp_get_balance( $ana ) && 1 === $debits( $ana ), 'reintento con el mismo identificador: mismo cupón, un solo débito' );

	$second = bsc_bp_redeem_for_request( $ana, 1000, wp_generate_uuid4(), 200 );
	$c( empty( $second['ok'] ) && 'insufficient_points' === $second['error'] && 200 === bsc_bp_get_balance( $ana ) && 1 === $debits( $ana ), 'segundo intento de 1.000 con 200: rechazado sin débito' );
	$stale = bsc_bp_redeem_for_request( $ana, 1000, wp_generate_uuid4(), 1200 );
	$c( empty( $stale['ok'] ) && 'balance_changed' === $stale['error'] && 1 === $debits( $ana ), 'propuesta con saldo viejo: no se canjea' );

	$foreign = bsc_bp_redeem_for_request( $bea, 1000, $rid, 5000 );
	$c( empty( $foreign['ok'] ) && 'request_conflict' === $foreign['error'] && 5000 === bsc_bp_get_balance( $bea ) && 0 === $debits( $bea ), 'otra cuenta con el identificador ajeno: rechazado' );
	$c( 'invalid_tier' === bsc_bp_redeem_for_request( $bea, 100, wp_generate_uuid4() )['error'] && 'invalid_request' === bsc_bp_redeem_for_request( $bea, 1000, 'abc' )['error'] && 'invalid_user' === bsc_bp_redeem_for_request( 0, 1000, wp_generate_uuid4() )['error'], 'tramo inventado, identificador inválido o sin cuenta: rechazado' );
	$c( 5000 === bsc_bp_get_balance( $bea ), 'los rechazos no tocan el saldo' );

	// Caso de uso del chat con el adaptador real. Bandera apagada por omisión.
	$who   = $bea;
	$use   = ChatPointsRedeemer::use_case( static function () use ( &$who ): ?int { return $who; }, static fn(): array => $tiers );
	$c( ! ChatPointsRedeemer::enabled() && 'off' === $use->propose( 1000, time() )['status'], 'BSC_CHAT_POINTS_REDEEM apagada por omisión: no hay canje' );
	putenv( ChatPointsRedeemer::FLAG . '=1' );
	$offer = $use->propose( 1000, time() );
	$c( 'review' === $offer['status'] && str_contains( $offer['text'], 'Saldo actual · 5.000' ) && str_contains( $offer['text'], 'Saldo previsto · 4.000' ) && 5000 === bsc_bp_get_balance( $bea ), 'propuesta con saldo del servidor, sin débito' );
	$done  = $use->accept( $offer['offer'], time() );
	$twice = $use->accept( $offer['offer'], time() );
	$c( 'redeemed' === $done['status'] && 'redeemed' === $twice['status'] && $done['code'] === $twice['code'] && $twice['replay'] && 4000 === bsc_bp_get_balance( $bea ) && 1 === $debits( $bea ), 'aceptación repetida en el chat: un solo canje' );
	$who = $ana;
	$c( 'verify' === $use->accept( $offer['offer'], time() )['status'] && 4000 === bsc_bp_get_balance( $bea ) && 200 === bsc_bp_get_balance( $ana ), 'otra clienta no puede aceptar la propuesta' );
	$who = null;
	$c( 'verify' === $use->propose( 1000, time() )['status'], 'sin verificación se ofrece verificar' );
	putenv( ChatPointsRedeemer::FLAG );

	// El cupón entra una sola vez al pedido del chat y la cancelación lo libera.
	$product = new WC_Product_Simple();
	$product->set_name( 'VT11 producto sintético' );
	$product->set_regular_price( '120000' );
	$product->set_status( 'private' );
	$product->save();
	$products[] = $product->get_id();
	$one = $chat_order( $ana, $product->get_id() );
	$c( $apply( $one, $first['coupon_code'], $ana ), 'el pedido del chat acepta el cupón del canje' );
	$one = wc_get_order( $one->get_id() );
	$c( 75000.0 === (float) $one->get_discount_total() && 45000.0 === (float) $one->get_total(), 'descuento $75.000 y total $45.000: el monto a cobrar es el confirmado' );
	$c( 1 === ( new WC_Coupon( $first['coupon_code'] ) )->get_usage_count(), 'uso del cupón registrado una vez' );
	$two = $chat_order( $ana, $product->get_id() );
	$c( ! $apply( $two, $first['coupon_code'], $ana ) && 0.0 === (float) wc_get_order( $two->get_id() )->get_discount_total(), 'un segundo pedido no puede usar el mismo cupón' );
	$c( ! $apply( $chat_order( $bea, $product->get_id() ), $first['coupon_code'], $bea ), 'otra cuenta no puede usar el cupón de la titular' );

	$one->update_status( 'cancelled', 'VT11 prueba' );
	$c( 0 === ( new WC_Coupon( $first['coupon_code'] ) )->get_usage_count() && 200 === bsc_bp_get_balance( $ana ), 'cancelación o caducidad: el cupón queda libre y el débito se conserva (regla vigente)' );
	$three = $chat_order( $ana, $product->get_id() );
	$c( $apply( $three, $first['coupon_code'], $ana ) && 1 === ( new WC_Coupon( $first['coupon_code'] ) )->get_usage_count(), 'el cupón liberado se usa en un pedido nuevo, otra vez una sola vez' );

	$report = bsc_bp_reconciliation_report( array( 'user_id' => $ana ) );
	$c( ! $report['anomalies'], 'conciliación de la titular sin diferencias' );
	$report = bsc_bp_reconciliation_report( array( 'user_id' => $bea ) );
	$c( ! $report['anomalies'], 'conciliación de la segunda persona sin diferencias' );
} catch ( Throwable $error ) {
	$c( false, 'excepción: ' . get_class( $error ) . ' ' . $error->getMessage() );
} finally {
	putenv( ChatPointsRedeemer::FLAG );
	foreach ( $orders as $id ) {
		$order = wc_get_order( $id );
		if ( $order ) {
			$order->delete( true );
		}
	}
	foreach ( $users as $uid ) {
		foreach ( get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_bsc_bp_user_id', 'meta_value' => $uid ) ) as $coupon_id ) { // phpcs:ignore WordPress.DB.SlowDBQuery
			wp_delete_post( $coupon_id, true );
		}
		$wpdb->delete( $table, array( 'user_id' => $uid ), array( '%d' ) );
		wp_delete_user( $uid );
	}
	foreach ( $products as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $orders as $id ) {
		wp_clear_scheduled_hook( 'bsc_bp_reconcile_order_points', array( $id ) );
	}
	$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE 'vt11\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$c( 0 === $left, 'limpieza: sin personas sintéticas' );
}
echo "VT11 integración: {$ok} PASS, {$bad} FAIL" . PHP_EOL;
exit( $bad ? 1 : 0 );
