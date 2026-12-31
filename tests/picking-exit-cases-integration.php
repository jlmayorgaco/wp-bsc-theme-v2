<?php
/**
 * LOG-01: casos de salida de la bandeja de picking contra WooCommerce local (HPOS).
 * Entrada de taller sola, pedido mixto, pago incierto, cambio de dirección y escaneo erróneo.
 * Solo datos sintéticos; todo lo creado se borra al terminar, aunque falle. Sin correo ni red.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
require_once get_template_directory() . '/admin/bsc-access-page.php';
require_once get_template_directory() . '/admin/bsc-orders-page.php';
require_once get_template_directory() . '/admin/bsc-picking-page.php';

$ok  = 0;
$bad = 0;
$c   = function ( $r, $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};

$products = array();
$orders   = array();
$mails    = 0;
add_filter( 'pre_wp_mail', static function () use ( &$mails ) {
	++$mails;
	return true;
}, PHP_INT_MAX );

$make_product = function ( string $sku, string $loc, bool $workshop = false ) use ( &$products ) {
	$p = new WC_Product_Simple();
	$p->set_name( 'Sintético ' . $sku );
	$p->set_regular_price( '10000' );
	$p->set_sku( $sku );
	if ( $workshop ) {
		$p->set_virtual( true );
		$p->set_manage_stock( false );
		$p->update_meta_data( '_bsc_workshop_id', '990001' );
	} else {
		$p->set_manage_stock( true );
		$p->set_stock_quantity( 20 );
	}
	$id         = $p->save();
	$products[] = $id;
	if ( '' !== $loc ) {
		bsc_update_product_location_code( $id, $loc );
	}
	return $id;
};
// $lines: [ product_id => qty ]. $shipping: method id or '' for none.
$make_order = function ( array $lines, string $status = 'processing', bool $paid = true, string $shipping = 'flat_rate' ) use ( &$orders ) {
	$o = wc_create_order();
	$orders[] = $o->get_id();
	$o->set_payment_method( 'wompi' );
	foreach ( $lines as $pid => $qty ) {
		$o->add_product( wc_get_product( $pid ), $qty );
	}
	$o->set_shipping_address_1( 'Calle Sintética 1 # 2-3' );
	$o->set_shipping_city( 'Bogotá' );
	$o->set_billing_address_1( 'Calle Sintética 1 # 2-3' );
	if ( '' !== $shipping ) {
		$s = new WC_Order_Item_Shipping();
		$s->set_method_id( $shipping );
		$o->add_item( $s );
	}
	if ( $paid ) {
		$o->set_date_paid( time() );
		$o->set_transaction_id( 'syn-log01c-' . $o->get_id() );
		$o->update_meta_data( '_bsc_wompi_approved_id', 'syn-log01c-' . $o->get_id() );
	}
	$o->set_total( 10000 );
	$o->set_status( $status );
	$o->save();
	return wc_get_order( $o->get_id() );
};
$fresh   = fn( WC_Order $o ) => wc_get_order( $o->get_id() );
$stock   = fn( int $id ) => (int) wc_get_product( $id )->get_stock_quantity();
$line_of = function ( WC_Order $o, int $pid ) {
	foreach ( $o->get_items() as $item ) {
		if ( (int) $item->get_product_id() === $pid ) {
			return $item;
		}
	}
	return null;
};
$verify_all = function ( WC_Order $o ) use ( $fresh ) {
	foreach ( bsc_picking_goods_items( $o ) as $item ) {
		bsc_picking_verify_line( $fresh( $o ), $item->get_id(), (string) wc_get_product( $item->get_product_id() )->get_sku() );
	}
	return $fresh( $o );
};
$notes_with = fn( WC_Order $o, string $p ) => count( array_filter( wc_get_order_notes( array( 'order_id' => $o->get_id() ) ), fn( $n ) => str_contains( $n->content, $p ) ) );

$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) $admin[0] );

try {
	$c( function_exists( 'wc_get_container' ) && wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled(), 'HPOS activo' );
	$a  = $make_product( 'SYN-LOG01C-A', 'COD-M1-E1' );
	$b  = $make_product( 'SYN-LOG01C-B', 'COD-M2-E3' );
	$w  = $make_product( 'SYN-LOG01C-TALLER', '', true );

	// 1. Entrada de taller sola: ni bulto ni guía.
	$o1 = $make_order( array( $w => 1 ), 'processing', true, '' );
	$c( bsc_picking_item_is_workshop( array_values( $o1->get_items() )[0] ), 'entrada: el producto del taller marca la línea aunque la línea no traiga la marca' );
	$c( 'taller' === bsc_picking_order_kind( $o1 ), 'entrada sola: tipo taller' );
	$c( array() === bsc_picking_goods_items( $o1 ), 'entrada sola: sin mercancía para alistar' );
	$c( array( 'no_goods' ) === bsc_picking_blockers( $o1 ), 'entrada sola: único bloqueo «sin mercancía»' );
	$c( 'not_found' === bsc_picking_verify_line( $o1, array_values( $o1->get_items() )[0]->get_id(), 'SYN-LOG01C-TALLER' )['code'], 'entrada sola: la entrada no se escanea como mercancía' );
	$c( ! bsc_picking_release( $fresh( $o1 ) )['ok'] && ! bsc_picking_order_is_released( $fresh( $o1 ) ), 'entrada sola: no se autoriza salida' );
	$c( null === bsc_picking_authorized_parcel( $fresh( $o1 ) ), 'entrada sola: no hay bulto que pase a guía' );
	$o1b = $make_order( array( $a => 1 ), 'processing', true, '' );
	$i1b = array_values( $o1b->get_items() )[0];
	$i1b->update_meta_data( '_bsc_workshop_id', '990001' );
	$i1b->save();
	$c( 'taller' === bsc_picking_order_kind( $fresh( $o1b ) ) && null === bsc_picking_authorized_parcel( $fresh( $o1b ) ), 'entrada marcada en la línea (checkout): tampoco hay bulto' );

	// 2. Pedido mixto: solo la mercancía física forma el bulto.
	$o2 = $make_order( array( $w => 2, $a => 2, $b => 1 ) );
	$c( 'envio' === bsc_picking_order_kind( $o2 ), 'mixto: tipo envío' );
	$c( 2 === count( bsc_picking_goods_items( $o2 ) ), 'mixto: dos líneas de mercancía, la entrada queda fuera' );
	$c( 'not_found' === bsc_picking_verify_line( $o2, $line_of( $o2, $w )->get_id(), 'SYN-LOG01C-TALLER' )['code'], 'mixto: la entrada no se verifica en bodega' );
	$o2 = $verify_all( $o2 );
	$c( array() === bsc_picking_blockers( $o2 ), 'mixto: con la mercancía verificada no hay bloqueos' );
	$c( null === bsc_picking_authorized_parcel( $o2 ), 'mixto: sin autorizar no hay bulto' );
	$c( bsc_picking_release( $o2 )['ok'], 'mixto: se autoriza la salida' );
	$parcel = bsc_picking_authorized_parcel( $fresh( $o2 ) );
	$pids   = is_array( $parcel ) ? array_column( $parcel['lines'], 'quantity', 'product_id' ) : array();
	ksort( $pids );
	$want = array( $a => 2, $b => 1 );
	ksort( $want );
	$c( $want === $pids, 'mixto: el bulto lleva solo mercancía con sus cantidades' );
	$c( is_array( $parcel ) && ! in_array( $w, array_column( $parcel['lines'], 'product_id' ), true ), 'mixto: la entrada nunca pasa a guía' );
	$c( is_array( $parcel ) && array( 'SYN-LOG01C-A', 'SYN-LOG01C-B' ) === array_values( array_intersect( array( 'SYN-LOG01C-A', 'SYN-LOG01C-B' ), array_column( $parcel['lines'], 'code' ) ) ), 'mixto: el bulto trae el código verificado de cada línea' );
	$o2p = $make_order( array( $w => 1, $a => 1 ), 'processing', true, 'local_pickup' );
	$o2p = $verify_all( $o2p );
	$c( 'recogida' === bsc_picking_order_kind( $o2p ) && bsc_picking_release( $o2p )['ok'], 'mixto con recogida: se autoriza la entrega en tienda' );
	$c( null === bsc_picking_authorized_parcel( $fresh( $o2p ) ), 'mixto con recogida: no se genera bulto para guía' );
	$o2v = $make_order( array( $a => 1 ) );
	$o2v->update_meta_data( '_bsc_is_showroom_sale', '1' );
	$o2v->save();
	$o2v = $verify_all( $o2v );
	$c( bsc_picking_release( $o2v )['ok'] && null === bsc_picking_authorized_parcel( $fresh( $o2v ) ), 'venta física autorizada: no pasa a guía' );

	// 3. Pago incierto: nunca se autoriza ni pasa a guía.
	$uncertain = array(
		'en espera sin pago'       => $make_order( array( $a => 1 ), 'on-hold', false ),
		'pendiente sin pago'       => $make_order( array( $a => 1 ), 'pending', false ),
		'en proceso sin Wompi'     => $make_order( array( $a => 1 ), 'processing', false ),
	);
	$o3x = $make_order( array( $a => 1 ) );
	$o3x->update_meta_data( '_bsc_wompi_approved_id', 'otra-transaccion' );
	$o3x->save();
	$uncertain['aprobación Wompi distinta'] = $fresh( $o3x );
	$o3r = $make_order( array( $a => 1 ) );
	$o3r->update_meta_data( '_bsc_payment_review_required', 'voided' );
	$o3r->save();
	$uncertain['pago anulado en revisión'] = $fresh( $o3r );
	$queue = array_map( fn( $o ) => $o->get_id(), bsc_picking_get_orders( 200 ) );
	foreach ( $uncertain as $label => $o ) {
		$line = array_values( $o->get_items() )[0];
		$c(
			! in_array( $o->get_id(), $queue, true )
			&& array( 'payment' ) === bsc_picking_blockers( $o )
			&& 'payment' === bsc_picking_verify_line( $o, $line->get_id(), 'SYN-LOG01C-A' )['code']
			&& ! bsc_picking_release( $fresh( $o ) )['ok']
			&& null === bsc_picking_authorized_parcel( $fresh( $o ) ),
			"pago incierto ($label): fuera de la bandeja, sin verificar, sin salida ni bulto"
		);
	}
	// Autorizado y luego el pago queda en duda: la guía se detiene.
	$o3 = $verify_all( $make_order( array( $a => 1 ) ) );
	$c( bsc_picking_release( $o3 )['ok'] && null !== bsc_picking_authorized_parcel( $fresh( $o3 ) ), 'pago acreditado: bulto listo para guía' );
	$o3 = $fresh( $o3 );
	$o3->set_status( 'on-hold' );
	$o3->save();
	$c( ! bsc_picking_order_is_released( $fresh( $o3 ) ) && null === bsc_picking_authorized_parcel( $fresh( $o3 ) ), 'pago pasa a en espera tras autorizar: no pasa a guía' );

	// 4. Cambio de dirección después de preparar.
	$o4 = $verify_all( $make_order( array( $a => 1, $b => 1 ) ) );
	$o4->set_shipping_address_1( 'Carrera Sintética 9 # 8-7' );
	$o4->save();
	$o4 = $fresh( $o4 );
	$c( in_array( 'address_changed', bsc_picking_blockers( $o4 ), true ), 'dirección cambia con líneas ya verificadas: bloquea' );
	$c( ! bsc_picking_release( $o4 )['ok'] && null === bsc_picking_authorized_parcel( $fresh( $o4 ) ), 'dirección cambiada sin revisar: ni salida ni bulto' );
	ob_start();
	bsc_render_picking_page();
	$html = ob_get_clean();
	$c( str_contains( $html, 'value="address_review"' ) && str_contains( $html, 'revísala antes de autorizar' ), 'la bandeja pide revisar la dirección nueva' );
	$c( bsc_picking_review_address( $fresh( $o4 ) ) && 1 === $notes_with( $o4, 'revisó el cambio de dirección' ), 'la bodega confirma la revisión y queda nota' );
	$c( array() === bsc_picking_blockers( $fresh( $o4 ) ) && ! bsc_picking_review_address( $fresh( $o4 ) ), 'revisada: sin bloqueos y no se repite' );
	$c( bsc_picking_release( $fresh( $o4 ) )['ok'] && null !== bsc_picking_authorized_parcel( $fresh( $o4 ) ), 'tras revisar se autoriza con la dirección vigente' );
	$o4 = $fresh( $o4 );
	$o4->set_shipping_city( 'Medellín' );
	$o4->save();
	$o4 = $fresh( $o4 );
	$c( ! bsc_picking_order_is_released( $o4 ) && null === bsc_picking_authorized_parcel( $o4 ) && in_array( 'address_changed', bsc_picking_blockers( $o4 ), true ), 'dirección cambia tras autorizar: la guía se detiene hasta revisar' );
	bsc_picking_review_address( $o4 );
	$o4 = $fresh( $o4 );
	$c( ! bsc_picking_order_is_released( $o4 ) && '' === $o4->get_meta( BSC_PICKING_RELEASE_META, true ), 'la revisión retira la autorización anterior: hay que autorizar de nuevo' );
	$o4->update_meta_data( '_bsc_address_change_pending', '1700000000|5' );
	$o4->save();
	$c( in_array( 'address_change', bsc_picking_blockers( $fresh( $o4 ) ), true ) && ! bsc_picking_release( $fresh( $o4 ) )['ok'], 'cambio pedido por chat sin validar: bloquea la salida' );

	// 5. Escaneo erróneo: detiene la salida sin tocar inventario.
	$o5 = $make_order( array( $a => 1, $b => 2 ) );
	$before = array( $a => $stock( $a ), $b => $stock( $b ) );
	$reduced_before = (string) $o5->get_meta( '_order_stock_reduced', true );
	$items_before   = array_map( fn( $i ) => array( $i->get_quantity(), (string) $i->get_meta( '_reduced_stock', true ) ), array_values( $o5->get_items() ) );
	$o5 = $verify_all( $o5 );
	$c( bsc_picking_release( $o5 )['ok'], 'escaneo: pedido verificado y autorizado' );
	$lb = $line_of( $fresh( $o5 ), $b );
	$c( 'mismatch' === bsc_picking_verify_line( $fresh( $o5 ), $lb->get_id(), 'SYN-LOG01C-A' )['code'], 'código de otro producto: escaneo erróneo' );
	$o5 = $fresh( $o5 );
	$c( in_array( 'scan_error', bsc_picking_blockers( $o5 ), true ) && ! bsc_picking_order_is_released( $o5 ) && null === bsc_picking_authorized_parcel( $o5 ), 'escaneo erróneo tras autorizar: la salida se detiene' );
	$c( ! bsc_picking_release( $o5 )['ok'], 'con el error no se puede volver a autorizar' );
	$c( 'mismatch' === bsc_picking_verify_line( $o5, $lb->get_id(), '   ' )['code'] && 'mismatch' === bsc_picking_verify_line( $fresh( $o5 ), $lb->get_id(), 'COD-M2-E3' )['code'], 'código vacío o de ubicación en vez del SKU: también erróneo' );
	$o5 = $fresh( $o5 );
	$c( $before === array( $a => $stock( $a ), $b => $stock( $b ) ), 'el inventario de ambos productos no cambió' );
	$c( $reduced_before === (string) $o5->get_meta( '_order_stock_reduced', true ) && $items_before === array_map( fn( $i ) => array( $i->get_quantity(), (string) $i->get_meta( '_reduced_stock', true ) ), array_values( $o5->get_items() ) ), 'ni el pedido ni sus líneas registran movimiento de stock' );
	$c( 'processing' === $o5->get_status() && 2 === count( $o5->get_items() ), 'el pedido sigue en proceso con sus líneas' );
	$c( 'verified' === bsc_picking_verify_line( $o5, $lb->get_id(), 'syn-log01c-b' )['code'], 'escaneo correcto corrige la línea' );
	$o5 = $fresh( $o5 );
	$c( array() === bsc_picking_blockers( $o5 ) && ! bsc_picking_order_is_released( $o5 ), 'corregido: hay que autorizar otra vez' );
	$c( bsc_picking_release( $o5 )['ok'] && null !== bsc_picking_authorized_parcel( $fresh( $o5 ) ), 'nueva autorización: bulto listo' );
	$c( $before === array( $a => $stock( $a ), $b => $stock( $b ) ), 'todo el ciclo de picking dejó el inventario igual' );

	$c( 0 === $mails, 'no se intentó enviar ningún correo' );
} catch ( Throwable $e ) {
	$c( false, 'error inesperado: ' . get_class( $e ) );
} finally {
	foreach ( $orders as $id ) {
		$order = wc_get_order( $id );
		if ( $order instanceof WC_Order ) {
			$order->delete( true );
		}
	}
	foreach ( $products as $id ) {
		$product = wc_get_product( $id );
		if ( $product ) {
			$product->delete( true );
		}
	}
	$left_orders   = array_filter( $orders, fn( $id ) => wc_get_order( $id ) instanceof WC_Order );
	$left_products = array_filter( $products, fn( $id ) => null !== get_post( $id ) );
	$c( array() === $left_orders && array() === $left_products, 'limpieza: no quedan pedidos ni productos sintéticos' );
}
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
