<?php
/** LOG-03: historial de envío, casos y visibilidad de la guía. Pedidos sintéticos, se eliminan al terminar. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };

$buyer = wp_insert_user( array( 'user_login' => 'log03_buyer_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'log03-buyer-' . wp_generate_password( 6, false ) . '@example.invalid' ) );
$other = wp_insert_user( array( 'user_login' => 'log03_other_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'log03-other-' . wp_generate_password( 6, false ) . '@example.invalid' ) );
$order = wc_create_order( array( 'customer_id' => $buyer ) );
$order->update_meta_data( '_bsc_tracking_code', 'TESTGUIA123' );
$order->update_meta_data( '_bsc_tracking_link', 'https://example.invalid/track/TESTGUIA123' );
$order->save();
$id = $order->get_id();
$fresh = static fn() => wc_get_order( $id );
$t = 1700000000;

$r = bsc_shipment_add_event( $order, 'guide_created', $t, array( 'actor' => $buyer ) );
$c( $r['applied'] && 'guide_created' === bsc_shipment_current_state( $fresh() ), 'guía creada aplicada' );
$r = bsc_shipment_add_event( $fresh(), 'in_transit', $t + 3600 );
$c( $r['applied'] && 'in_transit' === bsc_shipment_current_state( $fresh() ), 'en tránsito aplicado' );
$n = count( bsc_shipment_get_events( $fresh() ) );
$r = bsc_shipment_add_event( $fresh(), 'in_transit', $t + 3600 );
$c( 'duplicate' === $r['result'] && count( bsc_shipment_get_events( $fresh() ) ) === $n && 'in_transit' === bsc_shipment_current_state( $fresh() ), 'evento duplicado se ignora' );
$r = bsc_shipment_add_event( $fresh(), 'picked_up', $t + 1800 );
$ev = bsc_shipment_get_events( $fresh() );
$c( ! $r['applied'] && 'in_transit' === bsc_shipment_current_state( $fresh() ) && count( $ev ) === $n + 1, 'evento antiguo se conserva sin retroceder' );
$r = bsc_shipment_add_event( $fresh(), 'guide_created', $t + 7200 );
$c( $r['applied'] && 'guide_created' === bsc_shipment_current_state( $fresh() ), 'un evento más nuevo aplica (manda la marca de tiempo)' );

$r = bsc_shipment_add_event( $fresh(), 'novelty', $t + 9000, array( 'case_type' => 'damage', 'actor' => $buyer ) );
$cases = bsc_shipment_get_cases( $fresh() );
$c( $r['applied'] && 1 === count( $cases ) && 'damage' === $cases[0]['type'] && $cases[0]['owner'] === $buyer && $cases[0]['due'] > time(), 'novedad abre caso con dueño y plazo' );
$c( bsc_shipment_order_has_open_claim( $fresh() ) && '1' === $fresh()->get_meta( '_bsc_open_claim' ), 'reclamo abierto marcado' );
bsc_shipment_add_event( $fresh(), 'novelty', $t + 9500, array( 'case_type' => 'damage' ) );
$c( 1 === count( bsc_shipment_get_cases( $fresh() ) ), 'no duplica caso abierto del mismo tipo' );
bsc_shipment_add_event( $fresh(), 'novelty', $t + 9600, array( 'case_type' => 'delay' ) );
bsc_shipment_add_event( $fresh(), 'novelty', $t + 9700, array( 'case_type' => 'missing' ) );
$types = array_column( bsc_shipment_get_cases( $fresh() ), 'type' );
$c( array( 'damage', 'delay', 'missing' ) === $types, 'demora, daño y faltante abren casos' );

bsc_shipment_add_event( $fresh(), 'delivered', $t + 20000 );
$r = bsc_shipment_add_event( $fresh(), 'in_transit', $t + 30000 );
$c( ! $r['applied'] && 'delivered' === bsc_shipment_current_state( $fresh() ), 'estado final no retrocede aunque el evento sea más nuevo' );
$case_id = bsc_shipment_get_cases( $fresh() )[0]['id'];
$c( bsc_shipment_close_case( $fresh(), $case_id ) && bsc_shipment_order_has_open_claim( $fresh() ), 'cerrar un caso deja los otros abiertos' );
$c( is_wp_error( bsc_shipment_add_event( $fresh(), 'bogus', $t ) ), 'estado inválido rechazado' );

// Visibilidad de la guía.
$o = $fresh();
$c( str_contains( bsc_shipment_render_customer_panel( $o, $buyer ), 'TESTGUIA123' ), 'comprador ve la guía' );
$c( '' === bsc_shipment_render_customer_panel( $o, $other ), 'otro usuario no ve la guía' );
$c( '' === bsc_shipment_render_customer_panel( $o, 0 ), 'visitante no ve la guía' );
$c( '' === bsc_shipment_render_customer_panel( $o, 0, 'wc_order_incorrecta' ), 'llave incorrecta no ve la guía' );
$c( str_contains( bsc_shipment_render_customer_panel( $o, 0, $o->get_order_key() ), 'TESTGUIA123' ), 'llave correcta ve la guía' );
$c( ! str_contains( bsc_shipment_render_customer_panel( $o, $buyer ), 'Caso' ) && ! str_contains( bsc_shipment_render_customer_panel( $o, $buyer ), 'damage' ), 'el comprador no ve casos internos' );

// Permisos AJAX: sin sesión no se permite.
$c( ! bsc_admin_action_allowed( 'bsc_add_shipment_event' ) && ! bsc_admin_action_allowed( 'bsc_close_shipment_case' ), 'visitante sin permiso en acciones de envío' );

$o->delete( true );
wp_delete_user( $buyer );
wp_delete_user( $other );
$c( ! get_userdata( $buyer ) && ! get_userdata( $other ) && ! wc_get_order( $id ), 'datos sintéticos eliminados' );
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
