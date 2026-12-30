<?php
/** LOG-01: bandeja de picking con pedidos sintéticos (se borran al terminar). */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
require_once get_template_directory() . '/admin/bsc-access-page.php';
require_once get_template_directory() . '/admin/bsc-orders-page.php';
require_once get_template_directory() . '/admin/bsc-picking-page.php';
$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };

$cleanup = array(); $products = array();
$make_product = function ( string $sku, string $loc ) use ( &$cleanup ) {
	$p = new WC_Product_Simple(); $p->set_name( 'Sintético ' . $sku ); $p->set_regular_price( '10000' ); $p->set_sku( $sku );
	$p->set_manage_stock( true ); $p->set_stock_quantity( 7 ); $id = $p->save();
	bsc_update_product_location_code( $id, $loc ); $cleanup[] = $id; return $id;
};
$make_order = function ( array $lines, string $status = 'processing', bool $paid = true ) use ( &$cleanup ) {
	$o = wc_create_order(); $o->set_payment_method( 'wompi' );
	foreach ( $lines as $pid => $qty ) { $o->add_product( wc_get_product( $pid ), $qty ); }
	$o->set_shipping_address_1( 'Calle 1 # 2-3' ); $o->set_shipping_city( 'Bogotá' ); $o->set_billing_address_1( 'Calle 1 # 2-3' );
	$s = new WC_Order_Item_Shipping(); $s->set_method_id( 'flat_rate' ); $o->add_item( $s );
	if ( $paid ) { $o->set_date_paid( time() ); $o->set_transaction_id( 'syn-1' ); $o->update_meta_data( '_bsc_wompi_approved_id', 'syn-1' ); }
	$o->set_total( 10000 ); $o->set_status( $status ); $o->save(); $cleanup[] = $o->get_id(); return $o;
};
$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) $admin[0] );

try {
	$a = $make_product( 'SYN-LOG01-A', 'COD-M1-E1' ); $b = $make_product( 'SYN-LOG01-B', 'COD-M2-E3' );
	$stock = fn( $id ) => wc_get_product( $id )->get_stock_quantity();

	// Entrada sola.
	$o1 = $make_order( array( $a => 1 ) );
	$c( bsc_picking_order_is_candidate( $o1 ), 'pedido acreditado entra a la bandeja' );
	$c( 'envio' === bsc_picking_order_kind( $o1 ), 'tipo envío' );
	$c( array( 'unverified' ) === bsc_picking_blockers( $o1 ), 'sin verificar no puede salir' );
	$line = array_values( bsc_picking_goods_items( $o1 ) )[0];
	$c( 'verified' === bsc_picking_verify_line( $o1, $line->get_id(), ' syn-log01-a ' )['code'], 'escaneo correcto (sin distinguir mayúsculas)' );
	$o1 = wc_get_order( $o1->get_id() );
	$c( array() === bsc_picking_blockers( $o1 ), 'verificada: sin bloqueos' );
	$c( ! bsc_picking_order_is_released( $o1 ), 'aún no autorizado' );
	$c( bsc_picking_release( $o1 )['ok'], 'autoriza salida' );
	$o1 = wc_get_order( $o1->get_id() );
	$c( bsc_picking_order_is_released( $o1 ), 'autorizado vigente para guía' );

	// Cambio de dirección tras autorizar invalida.
	$o1->set_shipping_address_1( 'Otra dirección 9' ); $o1->save();
	$c( ! bsc_picking_order_is_released( wc_get_order( $o1->get_id() ) ), 'cambio de dirección invalida la autorización' );
	// Marca del chat bloquea.
	$o1->update_meta_data( '_bsc_address_change_pending', '1700000000|5' ); $o1->save();
	$c( in_array( 'address_change', bsc_picking_blockers( wc_get_order( $o1->get_id() ) ), true ), 'cambio de dirección del chat bloquea' );

	// Pedido mixto con línea de taller.
	$o2 = $make_order( array( $a => 2, $b => 1 ) );
	$items = array_values( $o2->get_items() ); $items[0]->update_meta_data( '_bsc_workshop_id', '999' ); $items[0]->save();
	$o2 = wc_get_order( $o2->get_id() );
	$c( 1 === count( bsc_picking_goods_items( $o2 ) ), 'línea de taller no se alista' );
	$goods = array_values( bsc_picking_goods_items( $o2 ) );
	bsc_picking_verify_line( $o2, $goods[0]->get_id(), 'SYN-LOG01-B' );
	$c( array() === bsc_picking_blockers( wc_get_order( $o2->get_id() ) ), 'mixto: solo mercancía cuenta' );

	// Pedido de varias líneas: una sin verificar bloquea.
	$o3 = $make_order( array( $a => 1, $b => 1 ) );
	$l3 = array_values( $o3->get_items() );
	bsc_picking_verify_line( $o3, $l3[0]->get_id(), 'SYN-LOG01-A' );
	$c( ! bsc_picking_release( wc_get_order( $o3->get_id() ) )['ok'], 'una línea pendiente impide autorizar' );

	// Escaneo erróneo.
	$o4 = $make_order( array( $b => 1 ) ); $l4 = array_values( $o4->get_items() );
	$before = $stock( $b );
	$c( 'mismatch' === bsc_picking_verify_line( $o4, $l4[0]->get_id(), 'SYN-LOG01-A' )['code'], 'escaneo erróneo detectado' );
	$o4 = wc_get_order( $o4->get_id() );
	$c( in_array( 'scan_error', bsc_picking_blockers( $o4 ), true ) && ! bsc_picking_release( $o4 )['ok'], 'escaneo erróneo detiene la salida' );
	$c( $before === $stock( $b ), 'el inventario no cambió' );
	bsc_picking_verify_line( $o4, $l4[0]->get_id(), 'SYN-LOG01-B' );
	$c( array() === bsc_picking_blockers( wc_get_order( $o4->get_id() ) ), 'un escaneo correcto limpia el error' );

	// Cantidad cambiada tras verificar.
	$o4 = wc_get_order( $o4->get_id() ); $it = array_values( $o4->get_items() )[0]; $it->set_quantity( 3 ); $it->save();
	$c( in_array( 'unverified', bsc_picking_blockers( wc_get_order( $o4->get_id() ) ), true ), 'cambiar cantidad exige verificar de nuevo' );

	// Pago incierto.
	$o5 = $make_order( array( $a => 1 ), 'on-hold', false );
	$o6 = $make_order( array( $a => 1 ), 'pending', false );
	$o7 = $make_order( array( $a => 1 ), 'processing', false ); // en proceso pero sin aprobación Wompi
	$ids = array_map( fn( $o ) => $o->get_id(), bsc_picking_get_orders( 200 ) );
	$c( ! array_intersect( array( $o5->get_id(), $o6->get_id(), $o7->get_id() ), $ids ), 'pago incierto nunca aparece' );
	$c( array( 'payment' ) === bsc_picking_blockers( $o7 ) && ! bsc_picking_release( $o7 )['ok'], 'pago incierto no se autoriza' );
	$c( 'payment' === bsc_picking_verify_line( $o7, array_values( $o7->get_items() )[0]->get_id(), 'SYN-LOG01-A' )['code'], 'pago incierto no se verifica' );

	// Recogida, venta física, taller, encargo.
	$o8 = $make_order( array( $a => 1 ) ); $o8->update_meta_data( '_bsc_is_showroom_sale', '1' ); $o8->save();
	$c( 'venta_fisica' === bsc_picking_order_kind( $o8 ), 'venta física' );
	$o9 = $make_order( array( $a => 1 ) ); $o9->update_meta_data( '_bsc_special_order', '1' ); $o9->save();
	$c( 'encargo' === bsc_picking_order_kind( $o9 ), 'encargo' );
	$o10 = $make_order( array( $a => 1 ) ); $i10 = array_values( $o10->get_items() )[0]; $i10->update_meta_data( '_bsc_workshop_id', '1' ); $i10->save();
	$c( 'taller' === bsc_picking_order_kind( wc_get_order( $o10->get_id() ) ), 'taller' );
	$o11 = $make_order( array( $a => 1 ) ); foreach ( $o11->get_items( 'shipping' ) as $old ) { $o11->remove_item( $old->get_id() ); } $s = new WC_Order_Item_Shipping(); $s->set_method_id( 'local_pickup' ); $o11->add_item( $s ); $o11->save();
	$c( 'recogida' === bsc_picking_order_kind( wc_get_order( $o11->get_id() ) ), 'recogida' );

	// Permisos y render.
	wp_set_current_user( 0 );
	$c( ! bsc_picking_user_can(), 'sin sesión no opera la bandeja' );
	wp_set_current_user( (int) $admin[0] );
	$c( bsc_picking_user_can(), 'admin opera la bandeja' );
	ob_start(); bsc_render_picking_page(); $html = ob_get_clean();
	$c( str_contains( $html, 'bsc_picking_nonce' ) && str_contains( $html, 'COD-M1-E1' ) && str_contains( $html, '#' . $o3->get_order_number() ), 'la página muestra nonce, ubicación y pedido' );

	// Marcar / desmarcar encargo.
	$enc_notes = fn( $o, $p ) => count( array_filter( wc_get_order_notes( array( 'order_id' => $o->get_id() ) ), fn( $n ) => str_starts_with( $n->content, $p ) ) );
	$o12 = $make_order( array( $a => 1 ) );
	$c( bsc_picking_set_special_order( $o12, true ), 'equipo marca encargo' );
	$o12 = wc_get_order( $o12->get_id() );
	$c( 'encargo' === bsc_picking_order_kind( $o12 ) && '1' === (string) $o12->get_meta( '_bsc_special_order', true ), 'el pedido queda como encargo' );
	$notes = wc_get_order_notes( array( 'order_id' => $o12->get_id() ) );
	$c( 1 === count( array_filter( $notes, fn( $n ) => str_starts_with( $n->content, 'Encargo: marcado' ) ) ), 'nota de marcado' );
	ob_start(); bsc_render_picking_page(); $html = ob_get_clean();
	$c( str_contains( $html, 'bsc-picking__badge--encargo' ) && str_contains( $html, 'Quitar marca de encargo' ), 'la fila muestra insignia Encargo y botón' );
	$c( bsc_picking_set_special_order( $o12, true ) && 1 === $enc_notes( $o12, 'Encargo: marcado' ), 'marcar dos veces no duplica nota' );
	$c( bsc_picking_set_special_order( $o12, false ), 'equipo desmarca encargo' );
	$o12 = wc_get_order( $o12->get_id() );
	$c( 'envio' === bsc_picking_order_kind( $o12 ) && '' === (string) $o12->get_meta( '_bsc_special_order', true ), 'desmarcado vuelve a envío' );
	$c( 1 === $enc_notes( $o12, 'Encargo: desmarcado' ), 'nota de desmarcado' );
	// Casilla de la pantalla del pedido.
	ob_start(); bsc_picking_render_special_order_field( $o12 ); $field = ob_get_clean();
	$c( str_contains( $field, 'bsc_special_order_nonce' ) && str_contains( $field, 'name="bsc_special_order"' ), 'la pantalla del pedido muestra la casilla' );
	$_POST = array( 'bsc_special_order_present' => '1', 'bsc_special_order' => '1', 'bsc_special_order_nonce' => 'malo' );
	bsc_picking_save_special_order_field( $o12->get_id() );
	$c( '' === (string) wc_get_order( $o12->get_id() )->get_meta( '_bsc_special_order', true ), 'nonce inválido no guarda' );
	$_POST['bsc_special_order_nonce'] = wp_create_nonce( 'bsc_special_order' );
	bsc_picking_save_special_order_field( $o12->get_id() );
	$c( '1' === (string) wc_get_order( $o12->get_id() )->get_meta( '_bsc_special_order', true ), 'guardado de la casilla marca encargo' );
	unset( $_POST['bsc_special_order'] );
	bsc_picking_save_special_order_field( $o12->get_id() );
	$c( '' === (string) wc_get_order( $o12->get_id() )->get_meta( '_bsc_special_order', true ), 'casilla sin marcar desmarca' );
	// Sin permiso.
	$sub = wp_insert_user( array( 'user_login' => 'syn_log01_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'customer' ) );
	wp_set_current_user( (int) $sub );
	$c( ! bsc_picking_set_special_order( $o12, true ), 'sin permiso no marca encargo' );
	$_POST['bsc_special_order'] = '1'; $_POST['bsc_special_order_nonce'] = wp_create_nonce( 'bsc_special_order' );
	bsc_picking_save_special_order_field( $o12->get_id() );
	$c( '' === (string) wc_get_order( $o12->get_id() )->get_meta( '_bsc_special_order', true ), 'sin permiso la casilla no guarda' );
	wp_set_current_user( (int) $admin[0] );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( (int) $sub );
	$_POST = array();
} finally {
	// Orders live in HPOS tables: wp_delete_post() would leave them behind.
	foreach ( $cleanup as $id ) {
		$order = wc_get_order( $id );
		if ( $order instanceof WC_Order ) {
			$order->delete( true );
		} else {
			wp_delete_post( $id, true );
		}
	}
}
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
