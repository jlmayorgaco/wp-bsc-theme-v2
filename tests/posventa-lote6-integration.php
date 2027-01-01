<?php
/**
 * Lote 6 (#188, #189, #190, #191): cantidad contada, guías de prueba desde picking, suspensión de promociones por
 * reclamo, tope de unidades devueltas y cierre bloqueado por pendientes.
 *
 * Uso: BSC_LOCAL_INTEGRATION=1 php tests/posventa-lote6-integration.php (WordPress local, HPOS).
 * Correo y red bloqueados; solo responde el simulador `carrier-sandbox.invalid`. Datos sintéticos que se borran.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['bsc_l6_sandbox_calls']                           = 0;
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]      = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array(
	'function'      => static function ( $pre, $args, $url ) {
		if ( 'carrier-sandbox.invalid' === strtolower( (string) parse_url( (string) $url, PHP_URL_HOST ) ) && false !== $pre ) {
			++$GLOBALS['bsc_l6_sandbox_calls'];
			return $pre;
		}
		return new WP_Error( 'blocked', 'Red bloqueada en la prueba.' );
	},
	'accepted_args' => 3,
);
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
require_once get_template_directory() . '/admin/bsc-access-page.php';
require_once get_template_directory() . '/admin/bsc-orders-page.php';
require_once get_template_directory() . '/admin/bsc-picking-page.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

foreach ( array( BSC_LABEL_ENABLED_OPTION, BSC_LABEL_SANDBOX_OPTION, BSC_LABEL_SANDBOX_STATE, BSC_CLAIM_HOLD_OPTION ) as $name ) {
	if ( false !== get_option( $name ) ) {
		echo "Abortado: la opción $name ya existe en esta base.\n";
		exit( 3 );
	}
}

$ok  = 0;
$bad = 0;
$c   = function ( $r, $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};

$suffix = strtolower( wp_generate_password( 6, false ) );
$email  = "lote6-{$suffix}@example.invalid";
$sku    = 'SYN-L6-' . strtoupper( $suffix );
$orders = array();
$pid    = 0;
$user   = 0;
$other  = null;
$held   = '';

try {
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	wp_set_current_user( (int) $admin[0] );
	$user = (int) wp_insert_user( array( 'user_login' => "lote6_{$suffix}", 'user_pass' => wp_generate_password(), 'user_email' => $email, 'role' => 'customer' ) );

	$product = new WC_Product_Simple();
	$product->set_name( 'Sintético lote 6' );
	$product->set_status( 'private' );
	$product->set_regular_price( '10000' );
	$product->set_sku( $sku );
	$pid = $product->save();
	update_post_meta( $pid, '_stock_bodega', 10 );
	update_post_meta( $pid, '_stock_tienda', 0 );
	BSC_Stock::sync_stock_status( $pid );

	// Pedido pagado de dos unidades; solo el principal tiene cuenta y correo.
	$make_order = static function ( int $customer = 0, string $billing = '' ) use ( &$orders, &$pid ): int {
		$o = wc_create_order( array( 'customer_id' => $customer ) );
		$o->set_payment_method( 'wompi' );
		$o->set_currency( 'COP' );
		$o->add_product( wc_get_product( $pid ), 2 );
		$o->set_billing_email( $billing );
		$o->set_shipping_address_1( 'Calle Sintética 1' );
		$o->set_shipping_city( 'Bogotá' );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_id( 'flat_rate' );
		$o->add_item( $shipping );
		$o->calculate_totals();
		$o->save();
		$order_id = $o->get_id();
		$orders[] = $order_id;
		BSC_Order_Stock::allocate( $order_id, true );
		$o = wc_get_order( $order_id );
		$o->set_date_paid( time() );
		$o->set_transaction_id( 'syn-lote6-' . $order_id );
		$o->update_meta_data( '_bsc_wompi_approved_id', 'syn-lote6-' . $order_id );
		$o->set_status( 'processing' );
		$o->save();
		return $order_id;
	};
	$id = $make_order( $user, $email );
	bsc_bp_award_order_points( $id, 'lote6_fixture' );
	$fresh = static fn(): WC_Order => bsc_label_fresh_order( $id );
	$item  = array_values( bsc_picking_goods_items( $fresh() ) )[0]->get_id();

	// #188: la cantidad contada debe coincidir.
	$c( 'quantity' === bsc_picking_verify_line( $fresh(), $item, $sku, 1 )['code'] && ! bsc_picking_release( $fresh() )['ok'], 'cantidad distinta detiene la salida' );
	$c( 'verified' === bsc_picking_verify_line( $fresh(), $item, $sku, 2 )['code'] && bsc_picking_release( $fresh() )['ok'], 'cantidad correcta permite autorizar' );

	// #189: la pantalla usa el backend, apagado por defecto.
	$c( '' === bsc_picking_guides_render( $fresh() ), 'emisión apagada: no hay sección de guías' );
	$c( 'guide_off' === bsc_picking_guides_handle( $fresh(), 'guide_issue', array( 'parcel' => 1 ) ), 'emisión apagada: el paso no emite' );
	update_option( BSC_LABEL_ENABLED_OPTION, '1', false );
	update_option( BSC_LABEL_SANDBOX_OPTION, '1', false );
	update_option( BSC_LABEL_SANDBOX_STATE, array(), false );
	$c( 'guide_parcels_saved' === bsc_picking_guides_handle( $fresh(), 'parcels', array( 'parcel_count' => 2 ) ), 'declara dos paquetes' );
	// La copia se carga cuando el metadato de paquetes ya existe: así, guardar sobre ella lo sobrescribiría.
	$c( 'guide_quoted' === bsc_picking_guides_handle( $fresh(), 'guide_quote', array( 'parcel' => 1 ) ), 'cotiza el paquete 1' );
	$stale = $fresh();
	$c( 'guide_issued' === bsc_picking_guides_handle( $fresh(), 'guide_issue', array( 'parcel' => 1 ) ), 'emite la guía del paquete 1' );
	$c( 'guide_quoted' === bsc_picking_guides_handle( $stale, 'guide_quote', array( 'parcel' => 2 ) ) && 'issued' === ( bsc_label_get_parcel( $fresh(), 1 )['state'] ?? '' ), 'cotizar con una copia antigua no borra la guía del otro paquete' );
	$c( 'guide_replayed' === bsc_picking_guides_handle( $fresh(), 'guide_issue', array( 'parcel' => 1 ) ) && 1 === bsc_carrier_sandbox_state()['issued'], 'doble clic: una sola guía' );

	// Otra conexión retiene el candado del pedido.
	$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$held  = 'bsc:' . hash( 'sha224', $wpdb->prefix . ':carrier-label-order:' . $id );
	$c( '1' === (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $held ) ), 'otra conexión toma el candado del pedido' );
	$calls = $GLOBALS['bsc_l6_sandbox_calls'];
	$c( 'guide_busy' === bsc_picking_guides_handle( $fresh(), 'guide_issue', array( 'parcel' => 2 ) ) && 'guide_busy' === bsc_picking_guides_handle( $fresh(), 'guide_quote', array( 'parcel' => 2 ) ) && $calls === $GLOBALS['bsc_l6_sandbox_calls'], 'pedido ocupado: no emite ni cotiza, sin llamar al simulador' );
	$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $held ) );
	$held = '';

	$c( 'guide_issued' === bsc_picking_guides_handle( $fresh(), 'guide_issue', array( 'parcel' => 2 ) ) && 2 === bsc_carrier_sandbox_state()['issued'], 'segundo paquete: su propia guía' );
	$c( 'guide_parcels_bad' === bsc_picking_guides_handle( $fresh(), 'guide_issue', array( 'parcel' => 3 ) ), 'paquete no declarado: rechazado' );
	$c( 'guide_parcels_bad' === bsc_picking_guides_handle( $fresh(), 'parcels', array( 'parcel_count' => 1 ) ), 'no baja de un paquete con guía' );
	$c( true === ( bsc_label_get_parcel( $fresh(), 1 )['test'] ?? null ) && str_contains( bsc_picking_guides_render( $fresh() ), '<strong>PRUEBA</strong>' ), 'la guía queda marcada como prueba' );
	wp_set_current_user( $user );
	$c( 'denied' === bsc_picking_guides_handle( $fresh(), 'guide_issue', array( 'parcel' => 1 ) ), 'un cliente no opera guías' );
	wp_set_current_user( (int) $admin[0] );

	// #190: estado consultable y bloqueo.
	$c( false === bsc_claim_status( $user, $email )['open'], 'sin reclamos: estado cerrado' );
	$case = bsc_shipment_add_event( $fresh(), 'novelty', time(), array( 'case_type' => 'damage', 'actor' => (int) $admin[0] ) )['case_id'];
	$state = bsc_claim_status( $user, $email );
	$c( $state['open'] && ! $state['suspended'] && array( 'shipment_case' ) === $state['reasons'], 'caso de envío abierto, bloqueo apagado' );
	$c( false === has_filter( 'bsc_cart_reminder_allowed', 'bsc_claim_hold_reminder' ), 'apagado: no engancha filtros' );
	update_option( BSC_CLAIM_HOLD_OPTION, '1', false );
	bsc_claim_hold_register();
	$subject = array( 'user_id' => $user, 'email' => $email );
	$facts   = array( 'issue_open' => false );
	$c( bsc_claim_status( $user, $email )['suspended'], 'encendido: suspendido' );
	$c( true === apply_filters( 'bsc_contact_gate_facts', $facts, $subject )['issue_open'], 'la puerta de contacto ve el reclamo' );
	$c( 'issue_open' === bsc_claim_hold_reminder( true, 'ref', 'email', 'repurchase', $subject ), 'recordatorio comercial suspendido' );
	$c( false === bsc_claim_hold_cart( true, array( 'customer_id' => $user, 'email' => $email ) ), 'carrito suspendido' );
	$c( 'denied' === bsc_claim_hold_reminder( 'denied', 'ref', 'email', 'cart', $subject ), 'no cambia una negativa previa' );

	// #191: una devolución legítima no se cuenta dos veces. Pedidos aparte para no repetir reembolsos en el principal.
	$return_units = static function ( int $order_id, int $qty ) {
		$line = array_values( wc_get_order( $order_id )->get_items() )[0];
		return wc_create_refund(
			array(
				'order_id'      => $order_id,
				'amount'        => 0,
				'restock_items' => true,
				'line_items'    => array( $line->get_id() => array( 'qty' => $qty, 'refund_total' => 0 ) ),
			)
		);
	};
	$refund_count = static fn( int $order_id ): int => count( wc_get_orders( array( 'type' => 'shop_order_refund', 'parent' => $order_id, 'limit' => -1, 'return' => 'ids' ) ) );
	$stock        = static function () use ( &$pid ): int {
		wp_cache_delete( $pid, 'post_meta' );
		return (int) BSC_Stock::get_total_stock( $pid );
	};
	$whole = $make_order();
	$c( ! is_wp_error( $return_units( $whole, 2 ) ) && 1 === $refund_count( $whole ), '2 de 2 unidades en un solo reembolso: aceptado' );
	$split = $make_order();
	$c( ! is_wp_error( $return_units( $split, 1 ) ) && ! is_wp_error( $return_units( $split, 1 ) ) && 2 === $refund_count( $split ), '1 y luego 1 de 2: ambos aceptados' );
	$before = $stock();
	$c( is_wp_error( $return_units( $split, 1 ) ), 'una tercera unidad con monto 0: rechazada' );
	$c( 2 === $refund_count( $split ) && $before === $stock(), 'el rechazo no cambia reembolsos ni stock' );

	// #191: tope de unidades y cierre bloqueado por pendientes.
	$refund = static fn( int $qty ) => wc_create_refund(
		array(
			'order_id'      => $id,
			'amount'        => 0,
			'restock_items' => true,
			'line_items'    => array( $item => array( 'qty' => $qty, 'refund_total' => 0 ) ),
		)
	);
	$c( is_wp_error( $refund( 3 ) ) && array() === $fresh()->get_refunds(), 'devolver más de lo despachado: rechazado' );
	$c( ! is_wp_error( $refund( 1 ) ), 'devolución parcial válida' );
	$c( is_wp_error( $refund( 2 ) ) && 1 === count( $fresh()->get_refunds() ), 'el acumulado tampoco puede exceder' );
	$blocked = BSC_Return_Case::close( $id );
	$c( is_wp_error( $blocked ) && 'return_case_pending' === $blocked->get_error_code(), 'caso de envío abierto impide cerrar' );
	bsc_shipment_close_case( $fresh(), $case );
	$c( false === bsc_claim_status( $user, $email )['open'], 'cerrar el caso libera las promociones' );
	$closed = BSC_Return_Case::close( $id );
	$c( is_array( $closed ) && 'closed' === $closed['status'], 'sin pendientes el caso se cierra' );

	// #190/#366: una solicitud del formulario suspende hasta que se responde.
	$rows   = bsc_contact_get_messages();
	$claim  = wp_generate_uuid4();
	$rows[] = array( 'id' => $claim, 'name' => 'Prueba', 'email' => $email, 'message' => 'Reclamo sintético.', 'type' => 'reclamo', 'status' => 'new', 'date' => bsc_contact_now() );
	bsc_contact_save_messages( $rows );
	$c( array( 'contact_request' ) === bsc_claim_status( 0, $email )['reasons'], 'reclamo del formulario suspende' );
	bsc_contact_update_status( $claim, 'answered' );
	$c( false === bsc_claim_status( 0, $email )['open'], 'al responder se libera' );
} catch ( Throwable $e ) {
	$c( false, 'Excepción: ' . get_class( $e ) . ' ' . $e->getMessage() );
} finally {
	if ( $other instanceof wpdb ) {
		if ( '' !== $held ) {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $held ) );
		}
		$other->close();
	}
	foreach ( array( BSC_LABEL_ENABLED_OPTION, BSC_LABEL_SANDBOX_OPTION, BSC_LABEL_SANDBOX_STATE, BSC_CLAIM_HOLD_OPTION ) as $name ) {
		delete_option( $name );
	}
	$rows = get_option( 'bsc_contact_messages', array() );
	update_option( 'bsc_contact_messages', array_values( array_filter( (array) $rows, static fn( $r ) => ( $r['email'] ?? '' ) !== $email ) ), false );
	foreach ( $orders as $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			foreach ( wc_get_order_notes( array( 'order_id' => $order_id ) ) as $note ) {
				wc_delete_order_note( $note->id );
			}
			foreach ( $order->get_refunds() as $r ) {
				$r->delete( true );
			}
			$order->delete( true );
		}
	}
	if ( $user > 0 ) {
		global $wpdb;
		$wpdb->delete( bsc_bp_table(), array( 'user_id' => $user ) );
		wp_delete_user( $user );
	}
	if ( $pid ) {
		wp_delete_post( $pid, true );
	}
}
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
