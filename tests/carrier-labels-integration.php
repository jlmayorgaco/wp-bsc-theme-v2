<?php
/**
 * LOG-02: una guía por paquete contra el proveedor simulado. Pedidos y productos sintéticos que se borran al terminar.
 *
 * Correo y red bloqueados antes de cargar WordPress; solo responde el simulador `carrier-sandbox.invalid`, que está dentro del tema
 * y se intercepta con pre_http_request. Ninguna llamada sale del proceso.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
$GLOBALS['bsc_log02_http'] = array( 'sandbox' => 0, 'blocked' => 0 );
$GLOBALS['wp_filter']      = isset( $GLOBALS['wp_filter'] ) && is_array( $GLOBALS['wp_filter'] ) ? $GLOBALS['wp_filter'] : array();
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array(
	'function'      => static function ( $pre, $args, $url ) {
		if ( 'carrier-sandbox.invalid' === strtolower( (string) parse_url( (string) $url, PHP_URL_HOST ) ) && false !== $pre ) {
			++$GLOBALS['bsc_log02_http']['sandbox'];
			return $pre;
		}
		++$GLOBALS['bsc_log02_http']['blocked'];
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

$argv_test = $_SERVER['argv'] ?? array();
if ( 'child' === ( $argv_test[1] ?? '' ) ) {
	// Proceso hijo de la prueba de concurrencia: un solo clic sobre el pedido indicado.
	$r = bsc_label_issue( wc_get_order( (int) ( $argv_test[2] ?? 0 ) ), 1 );
	echo 'CHILD ' . wp_json_encode( is_wp_error( $r ) ? array( 'result' => $r->get_error_code() ) : array( 'result' => $r['result'], 'guide' => $r['guide'] ) ) . PHP_EOL;
	exit( 0 );
}

$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };

$options = array( BSC_LABEL_ENABLED_OPTION, BSC_LABEL_SANDBOX_OPTION, BSC_LABEL_SANDBOX_STATE );
foreach ( $options as $name ) {
	if ( false !== get_option( $name ) ) {
		echo "Abortado: la opción $name ya existe en esta base.\n";
		exit( 3 );
	}
}
$cleanup = array(); $other = null; $held = '';
$make_product = function ( string $sku, string $loc ) use ( &$cleanup ) {
	$p = new WC_Product_Simple(); $p->set_name( 'Sintético ' . $sku ); $p->set_regular_price( '10000' ); $p->set_sku( $sku );
	$p->set_manage_stock( true ); $p->set_stock_quantity( 9 ); $id = $p->save();
	bsc_update_product_location_code( $id, $loc ); $cleanup[] = $id; return $id;
};
$sku = 'SYN-LOG02-' . strtoupper( wp_generate_password( 5, false ) );
$make_order = function ( bool $release = true, string $method = 'flat_rate' ) use ( &$cleanup, &$pid, &$sku ) {
	$o = wc_create_order(); $o->set_payment_method( 'wompi' ); $o->add_product( wc_get_product( $pid ), 2 );
	$o->set_shipping_address_1( 'Calle Sintética 1 # 2-3' ); $o->set_shipping_city( 'Bogotá' ); $o->set_shipping_state( 'DC' ); $o->set_billing_address_1( 'Calle Sintética 1 # 2-3' );
	$s = new WC_Order_Item_Shipping(); $s->set_method_id( $method ); $s->set_total( '12000' ); $o->add_item( $s );
	$o->set_date_paid( time() ); $o->set_transaction_id( 'syn-log02' ); $o->update_meta_data( '_bsc_wompi_approved_id', 'syn-log02' );
	$o->update_meta_data( '_bsc_weight_grams', 1200 );
	$o->set_total( 32000 ); $o->set_status( 'processing' ); $o->save(); $cleanup[] = $o->get_id();
	if ( $release ) {
		$line = array_values( bsc_picking_goods_items( $o ) )[0];
		bsc_picking_verify_line( $o, $line->get_id(), $sku );
		bsc_picking_release( wc_get_order( $o->get_id() ) );
	}
	return wc_get_order( $o->get_id() );
};
$sim      = static fn(): array => bsc_carrier_sandbox_state();
$fault    = static function ( string $op, string ...$faults ): void { $s = bsc_carrier_sandbox_state(); foreach ( $faults as $f ) { $s['faults'][ $op ][] = $f; } update_option( BSC_LABEL_SANDBOX_STATE, $s, false ); };
$parcel   = static fn( int $id ): array => bsc_label_get_parcel( bsc_label_fresh_order( $id ), 1 );
$err      = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() : '';
$admin    = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) $admin[0] );

try {
	$pid = $make_product( $sku, 'COD-M9-E9' );

	// Apagado por defecto.
	$o = $make_order();
	$c( ! bsc_label_enabled() && 'bsc_label_off' === $err( bsc_label_issue( $o, 1 ) ), 'apagado por defecto: no emite' );
	$c( false === bsc_carrier_sandbox_http( false, array(), BSC_LABEL_SANDBOX_BASE . '/shipments' ), 'simulador apagado por defecto: no responde' );
	$c( 'bsc-orders' === bsc_admin_action_page( 'bsc_issue_carrier_label' ), 'la acción AJAX exige acceso a Pedidos BSC' );
	update_option( BSC_LABEL_ENABLED_OPTION, '1', false );
	update_option( BSC_LABEL_SANDBOX_OPTION, '1', false );
	update_option( BSC_LABEL_SANDBOX_STATE, array(), false );

	// Solo hosts reservados: una URL real se rechaza sin llamar.
	$real = static fn() => 'https://api.transportadora.example.com/v1';
	add_filter( 'bsc_carrier_labels_endpoint', $real );
	$before = $GLOBALS['bsc_log02_http'];
	$c( 'bsc_label_endpoint' === $err( bsc_label_issue( $o, 1 ) ) && $before === $GLOBALS['bsc_log02_http'], 'endpoint no reservado: rechazado sin petición HTTP' );
	remove_filter( 'bsc_carrier_labels_endpoint', $real );

	// Solo el bulto autorizado en picking pasa a guía.
	$na = $make_order( false );
	$c( 'bsc_label_not_authorized' === $err( bsc_label_issue( $na, 1 ) ) && 0 === $sim()['issued'], 'sin salida autorizada no pide guía' );
	$pk = $make_order( true, 'local_pickup' );
	$c( 'bsc_label_not_authorized' === $err( bsc_label_issue( $pk, 1 ) ), 'recogida en tienda no pide guía' );
	$c( 'bsc_label_parcel' === $err( bsc_label_issue( $o, 0 ) ), 'paquete inválido rechazado' );
	$c( function_exists( 'bsc_picking_authorized_parcel' ) || function_exists( 'bsc_picking_order_is_released' ), 'hay contrato de picking para el bulto (' . ( function_exists( 'bsc_picking_authorized_parcel' ) ? 'bsc_picking_authorized_parcel' : 'respaldo bsc_picking_order_is_released' ) . ')' );

	// Cotizar no emite.
	$q = bsc_label_quote( $o, 1 );
	$c( is_array( $q ) && $q['cost'] > 0 && 0 === $sim()['issued'] && '' === ( $parcel( $o->get_id() )['state'] ?? '' ), 'cotiza sin emitir ni cambiar el estado' );

	// Emisión normal y doble clic.
	$r1 = bsc_label_issue( $o, 1 );
	$p1 = $parcel( $o->get_id() );
	$c( is_array( $r1 ) && 'issued' === $r1['result'] && 1 === preg_match( '/^SBX[0-9A-F]{10}$/', $r1['guide'] ) && 1 === $sim()['issued'], 'emite una guía' );
	$c( 'BSC-' . $o->get_id() . '-P1-A1' === $p1['key'] && $p1['cost'] === $q['cost'] && $q['cost'] === (int) bsc_label_fresh_order( $o->get_id() )->get_meta( BSC_LABEL_FREIGHT_META, true ), 'referencia estable y flete cargado al pedido' );
	$c( '' === (string) bsc_label_fresh_order( $o->get_id() )->get_meta( '_bsc_tracking_code', true ), 'la guía de ensayo no se publica a la clienta' );
	$r2 = bsc_label_issue( $o, 1 );
	$c( is_array( $r2 ) && 'replayed' === $r2['result'] && $r2['guide'] === $r1['guide'] && 1 === $sim()['issued'], 'doble clic: misma guía, el operador no factura otra' );

	// Solicitud concurrente: otra conexión tiene el candado del paquete.
	$oc    = $make_order();
	$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$held  = 'bsc:' . hash( 'sha224', $wpdb->prefix . ':carrier-label:' . $oc->get_id() . ':1' );
	$c( '1' === (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $held ) ), 'otra conexión toma el candado del paquete' );
	$c( 'bsc_label_busy' === $err( bsc_label_issue( $oc, 1 ) ) && 1 === $sim()['issued'] && array() === $parcel( $oc->get_id() ), 'solicitud simultánea: «en curso», sin llamar al operador' );
	$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $held ) ); $held = '';
	$r = bsc_label_issue( $oc, 1 );
	$c( is_array( $r ) && 'issued' === $r['result'] && 2 === $sim()['issued'], 'liberado el candado, emite una sola' );

	// Dos procesos reales a la vez sobre el mismo paquete.
	$op = $make_order();
	$s  = $sim(); $s['delay_ms'] = 2500; update_option( BSC_LABEL_SANDBOX_STATE, $s, false );
	$runner = realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) );
	$cmd    = array_merge( array( PHP_BINARY, '-c', (string) php_ini_loaded_file() ), $runner && $runner !== realpath( __FILE__ ) ? array( $runner, get_stylesheet(), __FILE__ ) : array( __FILE__ ), array( 'child', (string) $op->get_id() ) );
	$procs  = array(); $outs = array();
	for ( $i = 0; $i < 2; $i++ ) {
		$procs[ $i ] = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes[ $i ] );
	}
	for ( $i = 0; $i < 2; $i++ ) {
		$outs[ $i ] = stream_get_contents( $pipes[ $i ][1] ); stream_get_contents( $pipes[ $i ][2] );
		fclose( $pipes[ $i ][1] ); fclose( $pipes[ $i ][2] ); proc_close( $procs[ $i ] );
	}
	$s = $sim(); $s['delay_ms'] = 0; update_option( BSC_LABEL_SANDBOX_STATE, $s, false );
	$results = array();
	foreach ( $outs as $out ) {
		$results[] = preg_match( '/^CHILD (.+)$/m', (string) $out, $m ) ? (string) ( json_decode( $m[1], true )['result'] ?? '' ) : 'sin_salida';
	}
	sort( $results );
	$c( 3 === $sim()['issued'] && 1 === count( array_keys( $results, 'issued', true ) ) && 1 === count( array_intersect( $results, array( 'bsc_label_busy', 'replayed' ) ) ), 'dos procesos a la vez: una sola guía (' . implode( ', ', $results ) . ')' );

	// Timeout después de solicitar, pero el operador sí la creó: se consulta y se adopta.
	$ot = $make_order();
	$fault( 'issue', 'timeout_applied' );
	$r = bsc_label_issue( $ot, 1 );
	$c( is_array( $r ) && 'adopted' === $r['result'] && 'issued' === $parcel( $ot->get_id() )['state'] && 4 === $sim()['issued'], 'timeout con guía creada: se consulta y se adopta, sin otra emisión' );
	$c( 'replayed' === bsc_label_issue( $ot, 1 )['result'] && 4 === $sim()['issued'], 'después de adoptar, otro clic no factura' );

	// Timeout y el operador no la procesó: queda pendiente; el siguiente intento consulta antes de pedirla con la misma referencia.
	$ol = $make_order();
	$fault( 'issue', 'timeout_lost' );
	$r = bsc_label_issue( $ol, 1 );
	$c( is_array( $r ) && 'pending' === $r['result'] && 'requested' === $parcel( $ol->get_id() )['state'] && 4 === $sim()['issued'], 'timeout sin guía: pendiente, sin reintento automático' );
	$http = $GLOBALS['bsc_log02_http']['sandbox'];
	$r    = bsc_label_issue( $ol, 1 );
	$c( is_array( $r ) && 'issued' === $r['result'] && 'BSC-' . $ol->get_id() . '-P1-A1' === $parcel( $ol->get_id() )['key'] && 5 === $sim()['issued'] && 2 === $GLOBALS['bsc_log02_http']['sandbox'] - $http, 'reintento: consulta primero y luego emite con la misma referencia' );

	// Un 5xx tampoco es concluyente: consulta, y si no existe queda pendiente.
	$o5 = $make_order();
	$fault( 'issue', 'error_500' );
	$c( 'pending' === bsc_label_issue( $o5, 1 )['result'] && 5 === $sim()['issued'], 'error 500 al emitir: se consulta y no se reintenta solo' );

	// Timeout y la consulta tampoco responde: revisión.
	$or = $make_order();
	$fault( 'issue', 'timeout_applied' ); $fault( 'lookup', 'timeout' );
	$r = bsc_label_issue( $or, 1 );
	$c( is_array( $r ) && 'review' === $r['result'] && 'review' === $parcel( $or->get_id() )['state'] && 6 === $sim()['issued'], 'timeout y consulta sin respuesta: en revisión' );
	$http = $GLOBALS['bsc_log02_http']['sandbox'];
	$c( 'bsc_label_review' === $err( bsc_label_issue( $or, 1 ) ) && 6 === $sim()['issued'] && $http === $GLOBALS['bsc_log02_http']['sandbox'], 'en revisión no se reintenta ni se consulta solo' );
	$notes = wc_get_order_notes( array( 'order_id' => $or->get_id() ) );
	$c( 1 === count( array_filter( $notes, static fn( $n ) => str_contains( $n->content, 'en revisión' ) ) ), 'una nota interna explica la revisión' );
	$real_guide = $sim()['shipments'][ 'BSC-' . $or->get_id() . '-P1-A1' ];
	$c( 'bsc_label_guide' === $err( bsc_label_resolve_review( bsc_label_fresh_order( $or->get_id() ), 1, 'adopt', 'x', 1 ) ), 'resolver con guía inválida se rechaza' );
	$r = bsc_label_resolve_review( bsc_label_fresh_order( $or->get_id() ), 1, 'adopt', $real_guide['guide'], $real_guide['cost'] );
	$c( is_array( $r ) && 'adopted' === $r['result'] && 'issued' === $parcel( $or->get_id() )['state'] && 6 === $sim()['issued'], 'revisión resuelta con la guía que confirma el operador' );

	// Solicitud previa sin terminar (proceso caído): el siguiente clic consulta y adopta lo que el operador ya creó.
	$oq = $make_order();
	$key = 'BSC-' . $oq->get_id() . '-P1-A1';
	bsc_label_save_parcel( $oq, 1, array( 'state' => 'requested', 'attempt' => 1, 'key' => $key ) );
	$s = $sim(); $s['shipments'][ $key ] = array( 'guide' => 'SBXCAIDA0001', 'cost' => 9500, 'reference' => $key ); $s['issued']++; update_option( BSC_LABEL_SANDBOX_STATE, $s, false );
	$r = bsc_label_issue( bsc_label_fresh_order( $oq->get_id() ), 1 );
	$c( is_array( $r ) && 'adopted' === $r['result'] && 'SBXCAIDA0001' === $r['guide'] && 7 === $sim()['issued'], 'solicitud previa sin respuesta: consulta y adopta, no emite otra' );

	// Revisión liberada: el operador confirma que no hay guía; nueva referencia.
	$ov = $make_order();
	$fault( 'issue', 'timeout_lost' ); $fault( 'lookup', 'error_500' );
	$c( 'review' === bsc_label_issue( $ov, 1 )['result'], 'consulta con error 500: en revisión' );
	$c( 'released' === bsc_label_resolve_review( bsc_label_fresh_order( $ov->get_id() ), 1, 'release' )['result'], 'revisión liberada por una persona' );
	$r = bsc_label_issue( bsc_label_fresh_order( $ov->get_id() ), 1 );
	$c( is_array( $r ) && 'issued' === $r['result'] && 'BSC-' . $ov->get_id() . '-P1-A2' === $r['key'] && 8 === $sim()['issued'], 'tras liberar, emite con una referencia nueva' );

	// Rechazo cierto del operador.
	$oj = $make_order();
	$fault( 'issue', 'reject' );
	$r = bsc_label_issue( $oj, 1 );
	$c( is_array( $r ) && 'rejected' === $r['result'] && 'out_of_coverage' === $parcel( $oj->get_id() )['reason'] && 8 === $sim()['issued'], 'rechazo del operador queda registrado' );
	$r = bsc_label_issue( bsc_label_fresh_order( $oj->get_id() ), 1 );
	$c( is_array( $r ) && 'issued' === $r['result'] && str_ends_with( $r['key'], '-A2' ), 'después del rechazo, nuevo intento con otra referencia' );

	// Autorización retirada entre el timeout y el reintento: no se pide la guía.
	$ox = $make_order();
	$fault( 'issue', 'timeout_lost' );
	bsc_label_issue( $ox, 1 );
	$ox = bsc_label_fresh_order( $ox->get_id() ); $ox->set_shipping_address_1( 'Otra dirección sintética 9' ); $ox->save();
	$n = $sim()['issued'];
	$c( 'bsc_label_not_authorized' === $err( bsc_label_issue( $ox, 1 ) ) && $n === $sim()['issued'] && 'requested' === $parcel( $ox->get_id() )['state'], 'autorización retirada: consulta, pero no reemite' );

	// Conciliación de la factura del operador (dato sintético).
	$p_o  = $parcel( $o->get_id() ); $p_oc = $parcel( $oc->get_id() ); $p_ot = $parcel( $ot->get_id() );
	$invoice = array(
		array( 'reference' => $p_o['key'], 'guide' => $p_o['guide'], 'amount' => $p_o['cost'] ),
		array( 'reference' => $p_oc['key'], 'guide' => $p_oc['guide'], 'amount' => $p_oc['cost'] + 2000 ),
		array( 'reference' => $p_ot['key'], 'guide' => 'SBXOTRA00001', 'amount' => $p_ot['cost'] ),
		array( 'reference' => 'BSC-999999999-P1-A1', 'guide' => 'SBXAJENA0001', 'amount' => 9000 ),
		array( 'reference' => $p_o['key'], 'guide' => $p_o['guide'], 'amount' => $p_o['cost'] ),
	);
	$rec = bsc_label_reconcile_invoice( $invoice );
	$c( array( 'match' => 1, 'amount_diff' => 1, 'guide_mismatch' => 1, 'unknown' => 1, 'duplicate' => 1 ) === $rec['counts'], 'conciliación: coincide, diferencia, otra guía, ajena y duplicada' );
	$c( 2000 === $rec['lines'][1]['diff'] && 'amount_diff' === ( $parcel( $oc->get_id() )['invoice']['status'] ?? '' ), 'diferencia de 2000 COP guardada en el paquete' );
	$count_notes = static fn( int $id ): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $id ) ), static fn( $n ) => str_contains( $n->content, 'Factura del operador' ) ) );
	$c( 1 === $count_notes( $oc->get_id() ) && 1 === $count_notes( $ot->get_id() ) && 0 === $count_notes( $o->get_id() ), 'nota interna solo donde hay diferencia' );
	$rec2 = bsc_label_reconcile_invoice( $invoice );
	$c( $rec2['counts'] === $rec['counts'] && 1 === $count_notes( $oc->get_id() ), 'repetir la conciliación no duplica notas' );
	$c( 'amount_diff' === bsc_label_reconcile_invoice( array( array( 'reference' => $p_oc['key'], 'guide' => $p_oc['guide'], 'amount' => $p_oc['cost'] + 2000 ) ), 1999 )['lines'][0]['status']
		&& 'match' === bsc_label_reconcile_invoice( array( array( 'reference' => $p_oc['key'], 'guide' => $p_oc['guide'], 'amount' => $p_oc['cost'] + 2000 ) ), 2000 )['lines'][0]['status'], 'tolerancia de conciliación' );

	$c( $GLOBALS['bsc_log02_http']['sandbox'] > 0, 'peticiones atendidas solo por el simulador: ' . $GLOBALS['bsc_log02_http']['sandbox'] . '; bloqueadas: ' . $GLOBALS['bsc_log02_http']['blocked'] );
} finally {
	if ( $other instanceof wpdb ) {
		if ( '' !== $held ) {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $held ) );
		}
		$other->close();
	}
	// Orders live in HPOS tables: wp_delete_post() would leave them behind.
	foreach ( $cleanup as $id ) {
		$order = wc_get_order( $id );
		if ( $order instanceof WC_Order ) {
			foreach ( wc_get_order_notes( array( 'order_id' => $id ) ) as $note ) {
				wc_delete_order_note( $note->id );
			}
			$order->delete( true );
		} else {
			wp_delete_post( $id, true );
		}
	}
	foreach ( $options as $name ) {
		delete_option( $name );
	}
	$left = 0;
	foreach ( $cleanup as $id ) {
		$left += wc_get_order( $id ) || get_post( $id ) ? 1 : 0;
	}
	foreach ( $options as $name ) {
		$left += false !== get_option( $name ) ? 1 : 0;
	}
	echo 'Limpieza: ' . count( $cleanup ) . " registros creados, $left restantes\n";
}
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
