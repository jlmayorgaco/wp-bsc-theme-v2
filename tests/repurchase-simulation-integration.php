<?php
/** BSC-21: simulacion de recompra. Pedidos sinteticos que se borran al final; sin envios. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][]      = array( 'function' => static fn() => true, 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };
require_once get_template_directory() . '/admin/bsc-reports-page.php';
$D   = DAY_IN_SECONDS;
$now = 1800000000;

// 1. Apagada por defecto y sin pestana.
$c( false === bsc_repurchase_simulation_enabled() || (int) get_option( 'bsc_repurchase_simulation_enabled', 0 ) === 1, 'opcion definida' );
$orig = get_option( 'bsc_repurchase_simulation_enabled', null );
delete_option( 'bsc_repurchase_simulation_enabled' );
$c( ! bsc_repurchase_simulation_enabled(), 'apagada por defecto' );
$c( ! isset( bsc_get_report_tabs()['recompra'] ), 'sin pestana cuando esta apagada' );
update_option( 'bsc_repurchase_simulation_enabled', 1 );
$c( isset( bsc_get_report_tabs()['recompra'] ), 'pestana cuando se activa' );
null === $orig ? delete_option( 'bsc_repurchase_simulation_enabled' ) : update_option( 'bsc_repurchase_simulation_enabled', $orig );

// 2. Escenario puro. Producto 1: periodo 60 dias (varias personas recompran cada 60).
$P = array(); $oid = 0;
foreach ( array( 'a', 'b', 'c', 'd' ) as $p ) { // historial que fija el periodo del producto 1
	$P[] = array( 'person' => $p, 'product_id' => 1, 'ts' => $now - 400 * $D, 'order_id' => ++$oid );
	$P[] = array( 'person' => $p, 'product_id' => 1, 'ts' => $now - 340 * $D, 'order_id' => ++$oid );
}
// Candidatas: ultima compra hace 70 dias (toca) y sin otra compra reciente.
$P[] = array( 'person' => 'a', 'product_id' => 1, 'ts' => $now - 280 * $D, 'order_id' => ++$oid );
$P[] = array( 'person' => 'a', 'product_id' => 1, 'ts' => $now - 220 * $D, 'order_id' => ++$oid );
$P[] = array( 'person' => 'a', 'product_id' => 1, 'ts' => $now - 160 * $D, 'order_id' => ++$oid );
$P[] = array( 'person' => 'a', 'product_id' => 1, 'ts' => $now - 100 * $D, 'order_id' => ++$oid );
$P[] = array( 'person' => 'a', 'product_id' => 1, 'ts' => $now - 70 * $D, 'order_id' => ++$oid );
$P[] = array( 'person' => 'e', 'product_id' => 1, 'ts' => $now - 70 * $D, 'order_id' => ++$oid );  // candidata
$P[] = array( 'person' => 'f', 'product_id' => 1, 'ts' => $now - 70 * $D, 'order_id' => ++$oid );  // baja
$P[] = array( 'person' => 'g', 'product_id' => 1, 'ts' => $now - 70 * $D, 'order_id' => ++$oid );  // compra reciente de otro
$P[] = array( 'person' => 'g', 'product_id' => 2, 'ts' => $now - 5 * $D, 'order_id' => ++$oid );
$P[] = array( 'person' => 'h', 'product_id' => 1, 'ts' => $now - 70 * $D, 'order_id' => ++$oid );  // contacto reciente
$P[] = array( 'person' => 'i', 'product_id' => 1, 'ts' => $now - 70 * $D, 'order_id' => ++$oid, 'refunded' => true ); // devuelta
$P[] = array( 'person' => 'j', 'product_id' => 1, 'ts' => $now - 10 * $D, 'order_id' => ++$oid );  // aun no toca
$P[] = array( 'person' => 'k', 'product_id' => 1, 'ts' => $now - 400 * $D, 'order_id' => ++$oid ); // perdido
$ctx = array(
	'sellable'     => array( 1 => true, 2 => true ),
	'opted_out'    => array( 'f' => true ),
	'last_contact' => array( 'h' => $now - 5 * $D ),
	'consent'      => array(),
);
$r = bsc_repurchase_simulate( $P, $ctx, $now );
$c( 'simulation' === $r['mode'] && 0 === $r['contacts_sent'], 'modo simulacion, 0 contactos' );
$c( 60 === ( $r['by_product'][1]['periodo_dias'] ?? 0 ), 'periodo observado 60 dias (mediana)' );
$c( ! isset( $r['by_product'][2] ), 'producto 2 sin periodo no genera segmento' );
$c( 2 === $r['candidates'], 'candidatas: a y e (' . $r['candidates'] . ')' );
$c( 1 === $r['excluded']['baja'], 'baja excluida' );
$c( 1 === $r['excluded']['compra_reciente'], 'compra reciente excluida' );
$c( 1 === $r['excluded']['limite_de_frecuencia'], 'limite de frecuencia' );
$c( 1 === $r['excluded']['aun_no_toca'], 'aun no toca' );
$c( 1 === $r['lines_refunded'], 'linea devuelta contada una vez' );
$c( 0 === $r['contactable_now'] && 2 === $r['excluded']['sin_permiso'], 'sin proveedor de permiso nadie es contactable' );
$ctx['consent'] = array( 'a' => true, 'e' => true );
$r2 = bsc_repurchase_simulate( $P, $ctx, $now );
$c( 2 === $r2['contactable_now'], 'con permiso verificable son contactables' );
$ctx['sellable'][1] = false;
$r3 = bsc_repurchase_simulate( $P, $ctx, $now );
$c( 0 === $r3['candidates'] && $r3['excluded']['sin_existencias'] >= 2, 'sin existencias se excluye' );
$c( false === strpos( wp_json_encode( $r ), '@' ), 'sin correos en la salida' );

// 3. Pedidos reales sinteticos (se borran). La base local tiene pedidos de clientes: las
// aserciones se limitan a las personas sinteticas (sus claves anonimas) y nada se imprime.
$created     = array();
$prod        = null;
$out         = null;
$subs_before = get_option( 'bsc_newsletter_subscribers', null );
$filters     = array();
$sim         = function () {
	$keep = array();
	foreach ( array( 'u1', 'u2', 'u3' ) as $u ) {
		$keep[ 'e' . hash( 'sha256', "{$u}@bsc21.invalid" ) ] = true;
	}
	$now  = time();
	$data = bsc_repurchase_collect( $now, 24, 5000, (array) apply_filters( 'bsc_repurchase_simulation_options', array() ) );
	$mine = array_values( array_filter( $data['purchases'], static fn( $l ) => isset( $keep[ $l['person'] ] ) ) );
	foreach ( array( 'opted_out', 'pending', 'consent', 'last_contact', 'contact_log' ) as $k ) {
		$data['context'][ $k ] = array_intersect_key( (array) $data['context'][ $k ], $keep );
	}
	return bsc_repurchase_simulate( $mine, $data['context'], $now );
};
try {
	$prod = new WC_Product_Simple(); $prod->set_name( 'ZZ BSC21 sintetico' ); $prod->set_regular_price( '1000' ); $prod->set_status( 'publish' ); $prod->set_stock_status( 'instock' ); $prod->save();
	$out = new WC_Product_Simple(); $out->set_name( 'ZZ BSC21 agotado' ); $out->set_regular_price( '1000' ); $out->set_status( 'publish' ); $out->set_stock_status( 'outofstock' ); $out->save();
	$mk = function ( $email, $product, $days_ago, $status = 'completed' ) use ( &$created ) {
		$o = wc_create_order( array( 'status' => 'pending' ) );
		$created[] = $o->get_id();
		$o->set_billing_email( $email );
		$o->add_product( $product, 1 );
		$o->set_date_created( time() - $days_ago * DAY_IN_SECONDS );
		$o->calculate_totals();
		$o->set_status( $status );
		$o->save();
		return $o;
	};
	foreach ( array( 'u1', 'u2', 'u3' ) as $u ) {
		foreach ( array( 300, 240, 180, 120 ) as $d ) { $mk( "{$u}@bsc21.invalid", $prod, $d ); }
		$mk( "{$u}@bsc21.invalid", $out, 120 );
	}
	$mk( 'u3@bsc21.invalid', $prod, 70 ); // u3: de baja
	$mk( 'u1@bsc21.invalid', $prod, 70 );
	$mk( 'u2@bsc21.invalid', $prod, 70, 'pending' ); // no pagado y viejo: u2 queda con 120 dias (toca)
	update_option( 'bsc_newsletter_subscribers', array( array( 'email' => 'u3@bsc21.invalid', 'status' => 'discarded', 'date' => '' ) ), false );
	$pid  = $prod->get_id();
	$real = $sim();
	$c( 60 === ( $real['by_product'][ $pid ]['periodo_dias'] ?? 0 ), 'pedidos reales: periodo 60 (' . ( $real['by_product'][ $pid ]['periodo_dias'] ?? 'n/a' ) . ')' );
	$c( 2 === ( $real['by_product'][ $pid ]['personas'] ?? 0 ), 'u1 y u2 candidatas, u3 de baja (' . ( $real['by_product'][ $pid ]['personas'] ?? 0 ) . ')' );
	$c( ! isset( $real['by_product'][ $out->get_id() ] ), 'producto agotado no entra' );
	$c( 1 === $real['excluded']['baja'], 'baja del boletin excluida' );
	$c( 0 === $real['excluded']['pedido_pendiente'], 'pedido sin pagar viejo no excluye' );
	$c( 0 === $real['contacts_sent'] && 0 === $real['contactable_now'], 'sin permiso verificable no hay contactables' );
	$c( 2 === $real['links_checked'], 'enlaces de recompra revisados (' . $real['links_checked'] . ')' );
	$full = bsc_repurchase_run_simulation( time() );
	$c( 0 === $full['contacts_sent'] && 'simulation' === $full['mode'], 'simulacion completa: 0 contactos' );

	// 3b. Pedido pendiente reciente y reembolso.
	$open         = $mk( 'u2@bsc21.invalid', $prod, 2, 'pending' ); // u2 esta comprando ahora
	$refund_order = $mk( 'u1@bsc21.invalid', $prod, 65 );
	$item_id      = (int) current( array_keys( $refund_order->get_items() ) );
	$refund       = wc_create_refund( array( 'order_id' => $refund_order->get_id(), 'amount' => 0, 'line_items' => array( $item_id => array( 'qty' => 1, 'refund_total' => 0 ) ) ) );
	$c( ! is_wp_error( $refund ), 'reembolso sintetico creado' );
	$real2 = $sim();
	$c( 1 === $real2['excluded']['pedido_pendiente'], 'pedido sin pagar reciente excluye (' . $real2['excluded']['pedido_pendiente'] . ')' );
	$c( 1 === $real2['excluded']['devolucion'], 'producto reembolsado excluye (' . $real2['excluded']['devolucion'] . ')' );
	$c( 0 === $real2['candidates'], 'sin candidatas tras pendiente y reembolso' );
	foreach ( wc_get_order( $refund_order->get_id() )->get_refunds() as $rf ) { $rf->delete( true ); }
	$refund_order->delete( true );
	$open->delete( true );

	// 3c. Precio que sube mas del 10 %.
	$prod->set_regular_price( '1500' ); $prod->save();
	$real3 = $sim();
	$c( 0 === $real3['candidates'] && $real3['excluded']['precio_cambiado'] >= 2, 'precio 50 % mas alto excluye (' . $real3['excluded']['precio_cambiado'] . ')' );
	$prod->set_regular_price( '1000' ); $prod->save();

	// 3d. Tope compartido: un correo de inactividad de hace 3 dias cuenta.
	$last_u1 = wc_get_orders( array( 'billing_email' => 'u1@bsc21.invalid', 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC', 'status' => array( 'completed' ) ) );
	$last_u1[0]->update_meta_data( '_bsc_inactivity_5_month_email_sent_at', wp_date( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) );
	$last_u1[0]->save();
	$real4 = $sim();
	$c( 1 === $real4['excluded']['limite_de_frecuencia'] && 1 === $real4['candidates'], 'correo de otra campana cuenta para el tope compartido' );

	// 3e. Permiso por canal.
	$filters['consent'] = static fn( $ok, $uid, $email, $channel = '' ) => 'whatsapp' === $channel && str_ends_with( (string) $email, '@bsc21.invalid' );
	add_filter( 'bsc_repurchase_contact_consent', $filters['consent'], 10, 4 );
	$c( 0 === $sim()['contactable_now'], 'permiso de otro canal no habilita correo' );
	$filters['wa'] = static fn() => array( 'channel' => 'whatsapp' );
	add_filter( 'bsc_repurchase_simulation_options', $filters['wa'] );
	$real5 = $sim();
	$c( 1 === $real5['contactable_now'] && 0 === $real5['contacts_sent'] && 'whatsapp' === $real5['channel'], 'canal whatsapp con permiso: contactable, 0 enviados' );
	remove_filter( 'bsc_repurchase_simulation_options', $filters['wa'] );
	remove_filter( 'bsc_repurchase_contact_consent', $filters['consent'], 10 );

	ob_start(); bsc_reports_tab_recompra(); $html = ob_get_clean();
	$c( false === strpos( $html, 'bsc21.invalid' ) && false !== strpos( $html, 'Solo lectura' ) && false !== strpos( $html, 'pedido sin pagar' ) && false !== strpos( $html, 'Canal simulado' ), 'pestana sin datos personales y con las nuevas exclusiones' );
} finally {
	if ( isset( $filters['wa'] ) ) { remove_filter( 'bsc_repurchase_simulation_options', $filters['wa'] ); }
	if ( isset( $filters['consent'] ) ) { remove_filter( 'bsc_repurchase_contact_consent', $filters['consent'], 10 ); }
	foreach ( $created as $id ) {
		$o = wc_get_order( $id );
		if ( $o ) {
			foreach ( $o->get_refunds() as $rf ) { $rf->delete( true ); }
			$o->delete( true );
		}
	}
	if ( $prod ) { $prod->delete( true ); }
	if ( $out ) { $out->delete( true ); }
	null === $subs_before ? delete_option( 'bsc_newsletter_subscribers' ) : update_option( 'bsc_newsletter_subscribers', $subs_before, false );
}
$left = wc_get_orders( array( 'billing_email' => array( 'u1@bsc21.invalid', 'u2@bsc21.invalid', 'u3@bsc21.invalid' ), 'limit' => 1, 'status' => 'any' ) );
$c( ! $left, 'pedidos sinteticos borrados' );
echo "$ok pass, $bad fail" . PHP_EOL;
exit( $bad ? 1 : 0 );
