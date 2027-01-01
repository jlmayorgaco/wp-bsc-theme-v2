<?php
/**
 * DEM-04. Local only: fixture coupons and orders are created and deleted here.
 * BSC_LOCAL_INTEGRATION=1 php tests/influencer-codes-integration.php
 */
if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}

defined( 'DISABLE_WP_CRON' ) || define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'local_only' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
ob_start();
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
require_once get_template_directory() . '/admin/bsc-influencer-codes.php';

function infl_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL ' . $label );
	}
	echo "PASS $label\n";
}

$orders  = array();
$coupons = array();
$suffix  = strtolower( wp_generate_password( 6, false, false ) );
$a       = 'dem04a' . $suffix;
$b       = 'dem04b' . $suffix;
$plain   = 'dem04c' . $suffix;

/** Pedido de prueba pagado con Wompi usando un código. */
$make_order = static function ( string $code, string $status, float $price, int $created, array $opts = array() ) use ( &$orders ): WC_Order {
	$order = wc_create_order();
	$orders[] = $order->get_id();
	$order->add_product( wc_get_product( $GLOBALS['infl_product'] ), 1, array( 'subtotal' => $price, 'total' => $price ) );
	$order->set_payment_method( $opts['method'] ?? 'wompi' );
	$order->calculate_totals( false );
	$order->apply_coupon( $code );
	$order->set_date_created( $created );
	if ( ! empty( $opts['paid'] ) ) {
		$order->set_date_paid( $opts['paid_at'] ?? $created );
		$order->set_transaction_id( 'tx-' . $order->get_id() );
		$order->update_meta_data( '_bsc_wompi_approved_id', 'tx-' . $order->get_id() );
	}
	if ( isset( $opts['points'] ) ) {
		$order->update_meta_data( '_bsc_bp_points_awarded', $opts['points'] );
	}
	$order->set_status( $status );
	$order->save();
	return $order;
};

// Producto propio de la prueba: los pedidos de fixture reducen su stock, nunca el de un producto real.
$fixture_product = new WC_Product_Simple();
$fixture_product->set_name( 'DEM-04 fixture ' . $suffix );
$fixture_product->set_regular_price( '100000' );
$fixture_product->set_status( 'publish' );
$fixture_product->set_manage_stock( true );
$fixture_product->set_stock_quantity( 1000 );
$fixture_product->save();
$GLOBALS['infl_product'] = $fixture_product->get_id();
require_once ABSPATH . 'wp-admin/includes/user.php';

try {
	// --- Creación -------------------------------------------------------
	$tomorrow = ( new DateTimeImmutable( 'tomorrow', wp_timezone() ) )->format( 'Y-m-d' );
	$id_a     = bsc_influencer_create( array( 'name' => 'Ana Prueba', 'handle' => '@ana_p', 'code' => strtoupper( $a ), 'type' => 'percent', 'amount' => 10, 'expiry' => $tomorrow, 'usage_limit' => 50, 'usage_limit_per_user' => 2 ) );
	infl_check( is_int( $id_a ), 'crea código de influencer' );
	$coupons[] = $id_a;
	$ca        = new WC_Coupon( $id_a );
	infl_check( $a === $ca->get_code() && 'percent' === $ca->get_discount_type() && 50 === $ca->get_usage_limit() && 2 === $ca->get_usage_limit_per_user(), 'tipo, límites y código en minúsculas' );
	infl_check( 'yes' === $ca->get_meta( '_bsc_influencer' ) && 'Ana Prueba' === $ca->get_meta( '_bsc_influencer_name' ) && 'ana_p' === $ca->get_meta( '_bsc_influencer_handle' ), 'guarda nombre y usuario' );
	infl_check( $ca->get_date_expires() && $ca->get_date_expires()->getTimestamp() > time(), 'vigencia hasta el final del día' );
	infl_check( bsc_influencer_create( array( 'name' => 'X', 'code' => $a, 'amount' => 5 ) ) instanceof WP_Error, 'rechaza código repetido' );
	infl_check( bsc_influencer_create( array( 'name' => 'X', 'code' => 'zz' . $suffix, 'type' => 'percent', 'amount' => 150 ) ) instanceof WP_Error, 'rechaza porcentaje mayor a 100' );
	infl_check( bsc_influencer_create( array( 'name' => '', 'code' => 'zz' . $suffix, 'amount' => 5 ) ) instanceof WP_Error, 'exige nombre' );
	infl_check( bsc_influencer_create( array( 'name' => 'X', 'code' => 'zz' . $suffix, 'amount' => 5, 'expiry' => '2026-13-40' ) ) instanceof WP_Error, 'rechaza fecha inválida' );
	$id_b = bsc_influencer_create( array( 'name' => 'Beto', 'code' => $b, 'type' => 'fixed_cart', 'amount' => 5000 ) );
	$coupons[] = $id_b;
	infl_check( is_int( $id_b ) && 'fixed_cart' === ( new WC_Coupon( $id_b ) )->get_discount_type(), 'crea código fijo sin vigencia' );

	// Cupón normal que luego se marca.
	$plain_coupon = new WC_Coupon();
	$plain_coupon->set_code( $plain );
	$plain_coupon->set_discount_type( 'percent' );
	$plain_coupon->set_amount( 5 );
	$plain_coupon->save();
	$coupons[] = $plain_coupon->get_id();
	infl_check( ! in_array( $plain_coupon->get_id(), bsc_influencer_coupon_ids(), true ), 'un cupón normal no entra al informe' );
	bsc_influencer_mark( $plain_coupon, 'Carla', '@carla' );
	infl_check( in_array( $plain_coupon->get_id(), bsc_influencer_coupon_ids(), true ), 'marcar un cupón existente lo incluye' );
	bsc_influencer_mark( new WC_Coupon( $plain_coupon->get_id() ), '', '', false );
	infl_check( ! in_array( $plain_coupon->get_id(), bsc_influencer_coupon_ids(), true ), 'desmarcar lo saca del informe' );

	// --- Informe ---------------------------------------------------------
	$day      = 86400;
	$base     = ( new DateTimeImmutable( '2026-06-15 12:00:00', wp_timezone() ) )->getTimestamp();
	$o1       = $make_order( $a, 'processing', 100000, $base, array( 'paid' => true, 'points' => 100 ) );
	$o2       = $make_order( $a, 'completed', 200000, $base + $day, array( 'paid' => true, 'points' => 200 ) );
	$o_pend   = $make_order( $a, 'pending', 300000, $base, array() );
	$o_cancel = $make_order( $a, 'cancelled', 300000, $base, array( 'paid' => true ) );
	$o_nopaid = $make_order( $a, 'processing', 300000, $base, array() );                 // sin pago aprobado
	$o_cod    = $make_order( $a, 'processing', 300000, $base, array( 'paid' => true, 'method' => 'cod' ) );
	$o_out    = $make_order( $a, 'processing', 400000, $base + 40 * $day, array( 'paid' => true, 'points' => 400 ) ); // fuera de rango
	$o_b      = $make_order( $b, 'shipped', 50000, $base, array( 'paid' => true, 'points' => 50 ) );

	$range = bsc_influencer_parse_range( '2026-06-14', '2026-06-20' );
	infl_check( $range['to_ts'] - $range['from_ts'] === 7 * $day - 1, 'el rango incluye el último día completo' );
	$ra = bsc_influencer_code_report( $a, $range['from_ts'], $range['to_ts'] );
	$sum_total = (float) $o1->get_total() + (float) $o2->get_total();
	$sum_disc  = 0.0;
	foreach ( array( $o1, $o2 ) as $o ) {
		foreach ( $o->get_items( 'coupon' ) as $item ) {
			$sum_disc += (float) $item->get_discount() + (float) $item->get_discount_tax();
		}
	}
	infl_check( 2 === $ra['orders'], 'cuenta solo pedidos pagados por Wompi en estados de pago y rango (' . $ra['orders'] . ')' );
	infl_check( abs( $ra['revenue'] - $sum_total ) < 0.01 && $ra['revenue'] > 0, 'ventas = total final pagado' );
	infl_check( abs( $ra['discount'] - $sum_disc ) < 0.01 && abs( $sum_disc - 30000 ) < 1, 'descuento otorgado (10 % de 300.000)' );
	infl_check( 300 === $ra['points'], 'suma Bubble Points otorgados' );
	$rb = bsc_influencer_code_report( $b, $range['from_ts'], $range['to_ts'] );
	infl_check( 1 === $rb['orders'] && 50 === $rb['points'], 'el estado "enviado" cuenta como pagado y los códigos no se mezclan' );
	$wide = bsc_influencer_code_report( $a, $range['from_ts'], $range['to_ts'] + 60 * $day );
	infl_check( 3 === $wide['orders'] && 700 === $wide['points'], 'un rango más amplio incluye el pedido posterior' );
	infl_check( 0 === bsc_influencer_code_report( $a, 0, 86400 )['orders'], 'rango sin pedidos devuelve cero' );
	$late = $make_order( $b, 'completed', 80000, $range['to_ts'], array( 'paid' => true, 'paid_at' => $range['to_ts'] + 1, 'points' => 75 ) );
	$closing = bsc_influencer_code_report( $b, $range['from_ts'], $range['to_ts'] );
	$next = bsc_influencer_code_report( $b, $range['to_ts'] + 1, $range['to_ts'] + $day );
	infl_check( $closing === $rb && 1 === $next['orders'] && 75 === $next['points'] && (float) $late->get_total() === $next['revenue'], 'un pago a medianoche de Bogotá entra una sola vez en la fecha del pago' );

	$rows = bsc_influencer_report_rows( $range['from_ts'], $range['to_ts'] );
	$mine = array_values( array_filter( $rows, static fn( $r ) => in_array( $r['code'], array( $a, $b ), true ) ) );
	infl_check( 2 === count( $mine ) && 'Vigente' === $mine[0]['state'], 'filas del informe con estado vigente' );

	// --- CSV --------------------------------------------------------------
	$h = fopen( 'php://memory', 'w+' );
	bsc_influencer_write_csv( $h, array( array_merge( $mine[0], array( 'name' => '=HYPERLINK("x")' ) ) ), $range );
	rewind( $h );
	$csv = stream_get_contents( $h );
	infl_check( str_starts_with( $csv, "\xEF\xBB\xBF" ) && str_contains( $csv, "Ventas COP" ) && str_contains( $csv, "'=HYPERLINK" ), 'CSV con encabezados y celdas protegidas de fórmulas' );

	// --- Permisos -----------------------------------------------------------
	wp_set_current_user( 0 );
	infl_check( ! bsc_influencer_user_can_manage(), 'visitante sin permiso' );
	$customer = wp_insert_user( array( 'user_login' => 'dem04_' . $suffix, 'user_pass' => wp_generate_password(), 'user_email' => 'dem04_' . $suffix . '@example.invalid', 'role' => 'customer' ) );
	wp_set_current_user( $customer );
	infl_check( ! bsc_influencer_user_can_manage(), 'cliente sin permiso' );
	wp_set_current_user( 0 );
	wp_delete_user( $customer );

	// --- Cupón vencido: WooCommerce lo rechaza y el carrito sigue entero ---
	$exp_code   = 'dem04x' . $suffix;
	$exp_coupon = new WC_Coupon();
	$exp_coupon->set_code( $exp_code );
	$exp_coupon->set_discount_type( 'percent' );
	$exp_coupon->set_amount( 10 );
	$exp_coupon->set_date_expires( time() - 3600 );
	$exp_coupon->save();
	$coupons[] = $exp_coupon->get_id();
	bsc_influencer_mark( $exp_coupon, 'Vencida', '' );
	$rows = bsc_influencer_report_rows( $range['from_ts'], $range['to_ts'] );
	$exp_row = array_values( array_filter( $rows, static fn( $r ) => $exp_code === $r['code'] ) );
	infl_check( 'Vencido' === ( $exp_row[0]['state'] ?? '' ), 'el informe marca el código vencido' );

	add_filter( 'woocommerce_persistent_cart_enabled', '__return_false' );
	wc_load_cart();
	WC()->cart->empty_cart( false );
	$product_id = $GLOBALS['infl_product'];
	infl_check( $product_id > 0, 'hay un producto para probar el carrito' );
	WC()->cart->add_to_cart( $product_id );
	$before = WC()->cart->get_cart_contents_count();
	wc_clear_notices();
	$applied = WC()->cart->apply_coupon( $exp_code );
	$notices = wc_get_notices( 'error' );
	infl_check( false === $applied && ! empty( $notices ) && array() === WC()->cart->get_applied_coupons(), 'el cupón vencido no se aplica y WooCommerce avisa' );
	infl_check( $before > 0 && $before === WC()->cart->get_cart_contents_count(), 'el carrito conserva sus productos' );
	WC()->cart->calculate_totals();
	infl_check( (float) WC()->cart->get_discount_total() === 0.0, 'sin descuento del cupón vencido' );
	// Un cupón vigente sí aplica.
	wc_clear_notices();
	infl_check( true === WC()->cart->apply_coupon( $a ), 'el cupón vigente sí se aplica' );
	WC()->cart->empty_cart( false );
	wc_clear_notices();
} finally {
	foreach ( $orders as $id ) {
		$o = wc_get_order( $id );
		if ( $o ) {
			$o->delete( true );
		}
	}
	foreach ( $coupons as $id ) {
		wp_delete_post( $id, true );
	}
	if ( $fixture_product->get_id() ) {
		echo 'Stock consumido por los fixtures: ' . ( 1000 - (int) wc_get_product( $fixture_product->get_id() )->get_stock_quantity() ) . "\n";
		wp_delete_post( $fixture_product->get_id(), true );
	}
	global $wpdb;
	if ( isset( $customer ) && is_int( $customer ) && get_userdata( $customer ) ) {
		wp_set_current_user( 0 );
		wp_delete_user( $customer );
	}
	$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_items WHERE order_item_name LIKE %s", 'dem04%' . $wpdb->esc_like( $suffix ) ) );
	echo "Fixtures eliminados. Ítems de cupón residuales: $left\n";
}
echo "OK\n";
