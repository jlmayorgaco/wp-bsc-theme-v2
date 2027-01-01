<?php
/**
 * LOG-03: historial de envío, casos y visibilidad de la guía contra el WooCommerce local (HPOS).
 * Usuarios y pedidos sintéticos; sin correo ni red; todo se elimina al terminar, aunque falle.
 * Uso: BSC_LOCAL_INTEGRATION=1 php tests/shipment-tracking-integration.php
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
// Correo y red bloqueados antes de cargar WordPress.
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]      = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 1 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );

final class Log03_Ajax_Reply extends RuntimeException {}
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', static fn() => static function () { throw new Log03_Ajax_Reply(); }, PHP_INT_MAX );

$ok  = 0;
$bad = 0;
$c   = function ( $r, $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};
$ajax = static function ( string $handler, array $post ): array {
	$_POST    = $post;
	$_REQUEST = $post;
	ob_start();
	try {
		$handler();
	} catch ( Log03_Ajax_Reply $e ) { // wp_send_json_* terminó la respuesta.
	} finally {
		$out = (string) ob_get_clean();
		$_POST = $_REQUEST = array();
	}
	return (array) json_decode( $out, true );
};

$suffix   = strtolower( wp_generate_password( 6, false ) );
$users    = array();
$orders   = array();
$mk_user  = static function ( string $name, string $role = 'customer' ) use ( $suffix, &$users ): int {
	$id = wp_insert_user( array( 'user_login' => "log03_{$name}_{$suffix}", 'user_pass' => wp_generate_password(), 'user_email' => "log03-{$name}-{$suffix}@example.invalid", 'role' => $role ) );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( 'No se pudo crear el usuario sintético' );
	}
	$users[] = $id;
	return $id;
};
$prev_owner_option = get_option( 'bsc_shipment_case_default_owner', false );
$prev_user        = get_current_user_id();

try {
	$c( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'HPOS activo en el WooCommerce local' );

	$buyer   = $mk_user( 'buyer' );
	$other   = $mk_user( 'other' );
	$manager = $mk_user( 'manager', 'shop_manager' );

	$order = wc_create_order( array( 'customer_id' => $buyer ) );
	$order->update_meta_data( '_bsc_tracking_code', 'TESTGUIA123' );
	$order->update_meta_data( '_bsc_tracking_link', 'https://example.invalid/track/TESTGUIA123' );
	$order->save();
	$id       = $order->get_id();
	$orders[] = $id;
	$fresh    = static fn() => wc_get_order( $id );
	$t        = 1700000000;

	// Estado: duplicados y antiguos no retroceden.
	$r = bsc_shipment_add_event( $order, 'guide_created', $t, array( 'actor' => $manager ) );
	$c( $r['applied'] && 'guide_created' === bsc_shipment_current_state( $fresh() ), 'guía creada aplicada' );
	$r = bsc_shipment_add_event( $fresh(), 'in_transit', $t + 3600 );
	$c( $r['applied'] && 'in_transit' === bsc_shipment_current_state( $fresh() ), 'en tránsito aplicado' );
	$n = count( bsc_shipment_get_events( $fresh() ) );
	$r = bsc_shipment_add_event( $fresh(), 'in_transit', $t + 3600, array( 'note' => 'reintento del webhook' ) );
	$c( 'duplicate' === $r['result'] && count( bsc_shipment_get_events( $fresh() ) ) === $n && 'in_transit' === bsc_shipment_current_state( $fresh() ), 'evento duplicado se ignora (aunque traiga otra nota)' );
	$r  = bsc_shipment_add_event( $fresh(), 'picked_up', $t + 1800 );
	$ev = bsc_shipment_get_events( $fresh() );
	$c( ! $r['applied'] && 'in_transit' === bsc_shipment_current_state( $fresh() ) && count( $ev ) === $n + 1 && false === end( $ev )['applied'], 'evento antiguo se conserva en el historial sin retroceder' );
	$r = bsc_shipment_add_event( $fresh(), 'guide_created', $t + 3600 );
	$c( ! $r['applied'] && 'in_transit' === bsc_shipment_current_state( $fresh() ), 'evento con la misma hora que el vigente no lo reemplaza' );
	$r = bsc_shipment_add_event( $fresh(), 'guide_created', $t + 7200 );
	$c( $r['applied'] && 'guide_created' === bsc_shipment_current_state( $fresh() ), 'un evento más nuevo aplica (manda la marca de tiempo)' );

	// Casos con dueño y plazo.
	$r     = bsc_shipment_add_event( $fresh(), 'novelty', $t + 9000, array( 'case_type' => 'damage', 'actor' => $manager ) );
	$cases = bsc_shipment_get_cases( $fresh() );
	$c( $r['applied'] && '' !== $r['case_id'] && 1 === count( $cases ) && 'damage' === $cases[0]['type'] && $cases[0]['owner'] === $manager && $cases[0]['due'] > time(), 'daño abre caso con dueño y plazo' );
	$c( bsc_shipment_order_has_open_claim( $fresh() ) && '1' === $fresh()->get_meta( '_bsc_open_claim' ), 'reclamo abierto marcado' );
	bsc_shipment_add_event( $fresh(), 'novelty', $t + 9500, array( 'case_type' => 'damage' ) );
	$c( 1 === count( bsc_shipment_get_cases( $fresh() ) ), 'no duplica caso abierto del mismo tipo' );
	// Evento automático (sin actor, como el del bot o la transportadora): el caso igual queda con dueño.
	$r     = bsc_shipment_add_event( $fresh(), 'novelty', $t + 9600, array( 'case_type' => 'delay' ) );
	$delay = bsc_shipment_get_cases( $fresh() )[1] ?? array();
	$c( 'delay' === ( $delay['type'] ?? '' ) && bsc_shipment_can_own_case( (int) $delay['owner'] ) && (int) $delay['due'] > time(), 'demora automática abre caso con un gestor como dueño y plazo' );
	update_option( 'bsc_shipment_case_default_owner', $manager, false );
	$r       = bsc_shipment_add_event( $fresh(), 'novelty', $t + 9700, array( 'case_type' => 'missing', 'actor' => $buyer ) );
	$missing = bsc_shipment_get_cases( $fresh() )[2] ?? array();
	$c( 'missing' === ( $missing['type'] ?? '' ) && $manager === (int) $missing['owner'], 'faltante: un comprador no queda de dueño, se usa el responsable por defecto' );
	$c( array( 'damage', 'delay', 'missing' ) === array_column( bsc_shipment_get_cases( $fresh() ), 'type' ), 'demora, daño y faltante abren casos' );

	bsc_shipment_add_event( $fresh(), 'delivered', $t + 20000 );
	$r = bsc_shipment_add_event( $fresh(), 'in_transit', $t + 30000 );
	$c( ! $r['applied'] && 'delivered' === bsc_shipment_current_state( $fresh() ), 'estado final no retrocede aunque el evento sea más nuevo' );
	$r = bsc_shipment_add_event( $fresh(), 'delivered', $t + 20000 );
	$c( 'duplicate' === $r['result'] && 'delivered' === bsc_shipment_current_state( $fresh() ), 'entrega repetida es duplicado' );
	$c( is_wp_error( bsc_shipment_add_event( $fresh(), 'bogus', $t ) ) && is_wp_error( bsc_shipment_add_event( $fresh(), 'in_transit', 0 ) ), 'estado o fecha inválidos rechazados' );

	// Daño reportado después de la entrega y faltante con fecha antigua: abren caso sin mover el estado.
	$o2       = wc_create_order( array( 'customer_id' => $buyer ) );
	$o2->save();
	$id2      = $o2->get_id();
	$orders[] = $id2;
	bsc_shipment_add_event( $o2, 'delivered', $t + 5000, array( 'actor' => $manager ) );
	$r  = bsc_shipment_add_event( wc_get_order( $id2 ), 'novelty', $t + 6000, array( 'case_type' => 'damage' ) );
	$r2 = bsc_shipment_add_event( wc_get_order( $id2 ), 'novelty', $t + 100, array( 'case_type' => 'missing' ) );
	$r3 = bsc_shipment_add_event( wc_get_order( $id2 ), 'novelty', $t + 200, array( 'case_type' => 'other' ) );
	$c( ! $r['applied'] && ! $r2['applied'] && '' !== $r['case_id'] && '' !== $r2['case_id'] && 'delivered' === bsc_shipment_current_state( wc_get_order( $id2 ) ), 'daño tras la entrega y faltante antiguo abren caso sin retroceder' );
	$c( '' === $r3['case_id'] && 2 === count( bsc_shipment_get_cases( wc_get_order( $id2 ) ) ), 'una novedad genérica antigua no abre caso' );
	$dup = bsc_shipment_add_event( wc_get_order( $id2 ), 'novelty', $t + 6000, array( 'case_type' => 'damage' ) );
	$c( 'duplicate' === $dup['result'] && 2 === count( bsc_shipment_get_cases( wc_get_order( $id2 ) ) ), 'novedad duplicada no abre otro caso' );

	// Visibilidad de la guía.
	$o = $fresh();
	$c( str_contains( bsc_shipment_render_customer_panel( $o, $buyer ), 'TESTGUIA123' ), 'comprador ve la guía' );
	$c( str_contains( bsc_shipment_render_customer_panel( $o, $buyer ), 'https://example.invalid/track/TESTGUIA123' ), 'comprador ve el enlace de seguimiento' );
	$c( '' === bsc_shipment_render_customer_panel( $o, $other ), 'otro usuario no ve la guía' );
	$c( '' === bsc_shipment_render_customer_panel( $o, $other, 'wc_order_incorrecta' ), 'otro usuario con llave incorrecta no ve la guía' );
	$c( '' === bsc_shipment_render_customer_panel( $o, 0 ), 'visitante sin llave no ve la guía' );
	$c( '' === bsc_shipment_render_customer_panel( $o, 0, 'wc_order_incorrecta' ), 'llave incorrecta no ve la guía' );
	$c( str_contains( bsc_shipment_render_customer_panel( $o, 0, $o->get_order_key() ), 'TESTGUIA123' ), 'llave correcta ve la guía' );
	$panel = bsc_shipment_render_customer_panel( $o, $buyer );
	$c( ! str_contains( $panel, 'Caso' ) && ! str_contains( $panel, 'damage' ) && ! str_contains( $panel, 'responsable' ), 'el comprador no ve casos internos' );
	// Como woocommerce/myaccount/view-order.php: sin la tabla de detalles de WooCommerce.
	$view = static function ( int $uid ) use ( $id ): string {
		wp_set_current_user( $uid );
		$had = has_action( 'woocommerce_view_order', 'woocommerce_order_details_table' );
		remove_action( 'woocommerce_view_order', 'woocommerce_order_details_table', 10 );
		ob_start();
		do_action( 'woocommerce_view_order', $id );
		$out = (string) ob_get_clean();
		if ( false !== $had ) {
			add_action( 'woocommerce_view_order', 'woocommerce_order_details_table', 10 );
		}
		wp_set_current_user( 0 );
		return $out;
	};
	$seen_other = $view( $other );
	$seen_buyer = $view( $buyer );
	$c( str_contains( $seen_buyer, 'TESTGUIA123' ) && ! str_contains( $seen_other, 'TESTGUIA123' ), 'en Mi cuenta solo el dueño con sesión ve la guía' );

	// Pedido de invitado con la guía guardada como lo hace Pedidos BSC (postmeta).
	$guest    = wc_create_order();
	$guest->save();
	$gid      = $guest->get_id();
	$orders[] = $gid;
	update_post_meta( $gid, '_bsc_tracking_code', 'TESTGUIA456' );
	update_post_meta( $gid, '_bsc_tracking_link', 'javascript:alert(1)' );
	$g = wc_get_order( $gid );
	$c( '' === bsc_shipment_render_customer_panel( $g, 0 ) && '' === bsc_shipment_render_customer_panel( $g, $other ), 'invitado o usuario sin llave no ve la guía de un pedido de invitado' );
	$gp = bsc_shipment_render_customer_panel( $g, 0, $g->get_order_key() );
	$c( str_contains( $gp, 'TESTGUIA456' ) && ! str_contains( $gp, 'javascript' ), 'la guía guardada desde Pedidos BSC se ve con la llave y un enlace no http se descarta' );

	// Sin bot: el caso se atiende manualmente desde Pedidos BSC (AJAX del admin, sin Chat BSC ni red).
	wp_set_current_user( $manager );
	$nonce = wp_create_nonce( 'bsc_admin_orders' );
	$cell  = bsc_shipment_render_admin_cell( $fresh() );
	$c( 3 === substr_count( $cell, 'bsc-shipment-close-case' ) && str_contains( $cell, 'responsable: ' ) && ! str_contains( $cell, 'sin asignar' ) && str_contains( $cell, 'plazo: ' ), 'el admin ve los casos abiertos con responsable, plazo y botón de cierre' );
	$res = $ajax( 'bsc_ajax_add_shipment_event', array( 'action' => 'bsc_add_shipment_event', 'nonce' => $nonce, 'order_id' => $id2, 'state' => 'novelty', 'case_type' => 'delay', 'note' => 'registro manual' ) );
	$c( ! empty( $res['success'] ) && '' !== ( $res['data']['case_id'] ?? '' ) && $manager === (int) ( bsc_shipment_get_cases( wc_get_order( $id2 ) )[2]['owner'] ?? 0 ), 'registro manual de demora desde el admin abre caso con el gestor como dueño' );
	$case_id = bsc_shipment_get_cases( wc_get_order( $id2 ) )[0]['id'];
	$res     = $ajax( 'bsc_ajax_close_shipment_case', array( 'action' => 'bsc_close_shipment_case', 'nonce' => $nonce, 'order_id' => $id2, 'case_id' => $case_id ) );
	$c( ! empty( $res['success'] ) && 'closed' === bsc_shipment_get_cases( wc_get_order( $id2 ) )[0]['status'], 'cierre manual del caso desde el admin' );
	$res = $ajax( 'bsc_ajax_close_shipment_case', array( 'action' => 'bsc_close_shipment_case', 'nonce' => $nonce, 'order_id' => $id2, 'case_id' => $case_id ) );
	$c( empty( $res['success'] ), 'cerrar dos veces el mismo caso se rechaza' );
	$res = $ajax( 'bsc_ajax_close_shipment_case', array( 'action' => 'bsc_close_shipment_case', 'nonce' => 'nonce-falso', 'order_id' => $id2, 'case_id' => 'x' ) );
	$c( empty( $res['success'] ), 'sin nonce válido no se opera el caso' );
	wp_set_current_user( $buyer );
	$res = $ajax( 'bsc_ajax_add_shipment_event', array( 'action' => 'bsc_add_shipment_event', 'nonce' => wp_create_nonce( 'bsc_admin_orders' ), 'order_id' => $id, 'state' => 'delivered' ) );
	$c( empty( $res['success'] ), 'un cliente no puede registrar eventos' );
	wp_set_current_user( 0 );
	$c( ! bsc_admin_action_allowed( 'bsc_add_shipment_event' ) && ! bsc_admin_action_allowed( 'bsc_close_shipment_case' ), 'visitante sin permiso en acciones de envío' );
	$case_id = bsc_shipment_get_cases( $fresh() )[0]['id'];
	$c( bsc_shipment_close_case( $fresh(), $case_id ) && bsc_shipment_order_has_open_claim( $fresh() ), 'cerrar un caso deja los otros abiertos' );
} catch ( Throwable $e ) {
	$c( false, 'excepción: ' . get_class( $e ) . ' ' . $e->getMessage() );
} finally {
	wp_set_current_user( $prev_user );
	$_POST = $_REQUEST = array();
	foreach ( $orders as $oid ) {
		$doomed = wc_get_order( $oid );
		if ( $doomed ) {
			$doomed->delete( true );
		}
		delete_post_meta( $oid, '_bsc_tracking_code' );
		delete_post_meta( $oid, '_bsc_tracking_link' );
	}
	foreach ( $users as $uid ) {
		wp_delete_user( $uid );
	}
	if ( false === $prev_owner_option ) {
		delete_option( 'bsc_shipment_case_default_owner' );
	} else {
		update_option( 'bsc_shipment_case_default_owner', $prev_owner_option, false );
	}
	$left = array_merge( array_filter( $orders, static fn( $oid ) => (bool) wc_get_order( $oid ) ), array_filter( $users, static fn( $uid ) => (bool) get_userdata( $uid ) ) );
	$c( ! $left && $prev_owner_option === get_option( 'bsc_shipment_case_default_owner', false ), 'datos sintéticos eliminados' );
}
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
