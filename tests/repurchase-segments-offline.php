<?php
/**
 * BSC-21: segmentos de reposicion, exclusiones, tope de frecuencia y enlace. Sin WordPress,
 * sin red y sin contactos: solo datos sinteticos y la funcion pura del modulo.
 *
 * Uso: php tests/repurchase-segments-offline.php
 */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
require dirname( __DIR__ ) . '/inc/repurchase-simulation.php';

$ok  = 0;
$bad = 0;
$c   = function ( $r, $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};
$D    = DAY_IN_SECONDS;
$now  = 1800000000;
$host = 'tienda.invalid';
$oid  = 0;

// Producto 1 fija un periodo de 60 dias con cuatro personas de historial (h1..h4).
$base = array();
foreach ( array( 'h1', 'h2', 'h3', 'h4' ) as $p ) {
	$base[] = array( 'person' => $p, 'product_id' => 1, 'ts' => $now - 400 * $D, 'order_id' => ++$oid, 'unit_price' => 1000 );
	$base[] = array( 'person' => $p, 'product_id' => 1, 'ts' => $now - 340 * $D, 'order_id' => ++$oid, 'unit_price' => 1000 );
}
// Producto 3: periodo 30 dias (tres intervalos de h1).
foreach ( array( 400, 370, 340, 310 ) as $d ) {
	$base[] = array( 'person' => 'h1', 'product_id' => 3, 'ts' => $now - $d * $D, 'order_id' => ++$oid, 'unit_price' => 500 );
}
$buy = function ( $person, $pid, $days, $extra = array() ) use ( &$oid, $now, $D ) {
	return array_merge( array( 'person' => $person, 'product_id' => $pid, 'ts' => $now - $days * $D, 'order_id' => ++$oid, 'unit_price' => 1 === $pid ? 1000 : 500 ), $extra );
};
$ctx_base = array(
	'sellable'      => array( 1 => true, 3 => true ),
	'current_price' => array( 1 => 1000, 3 => 500 ),
	'permalink'     => array( 1 => 'https://tienda.invalid/producto/uno/', 3 => 'https://tienda.invalid/?product=tres' ),
	'store_host'    => $host,
	'consent'       => array(),
);
$run = function ( array $extra_lines, array $ctx = array() ) use ( $base, $ctx_base, $now ) {
	return bsc_repurchase_simulate( array_merge( $base, $extra_lines ), array_replace_recursive( $ctx_base, $ctx ), $now );
};

// 1. Definicion del segmento: periodo observado y ventana desde la ultima compra pagada.
$r = $run( array( $buy( 'ok', 1, 70 ) ), array( 'consent' => array( 'ok' => array( 'email' => true ) ) ) );
$c( 60 === $r['by_product'][1]['periodo_dias'], 'periodo observado del producto 1: 60 dias' );
$c( 1 === $r['candidates'] && 1 === ( $r['segments']['de_46_a_90_dias'] ?? 0 ), 'compra pagada hace 70 dias entra en el segmento 46-90' );
$c( 1 === $r['contactable_now'] && 1 === $r['links_checked'], 'con permiso en el canal y enlace revisado' );
$c( 'simulation' === $r['mode'] && 0 === $r['contacts_sent'], 'modo simulacion y 0 contactos enviados' );
$c( 'email' === $r['channel'] && 2 === $r['definition']['cap_max_contacts'], 'el resumen declara canal y reglas' );
$r = $run( array( $buy( 'pronto', 1, 50 ) ) );
$c( 0 === $r['candidates'] && 1 === $r['excluded']['aun_no_toca'], 'antes del periodo aun no toca' );
$lost0 = $run( array() )['excluded']['cliente_perdido']; // El historial (h1..h4) ya esta perdido.
$r     = $run( array( $buy( 'lejos', 1, 190 ) ) );
$c( 0 === $r['candidates'] && $lost0 + 1 === $r['excluded']['cliente_perdido'], 'pasados 3 periodos es cliente perdido' );

// 2. Exclusiones.
$cases = array(
	'devolucion'        => array( array( $buy( 'x', 1, 70, array( 'returned' => true ) ) ), array() ),
	'baja'              => array( array( $buy( 'x', 1, 70 ) ), array( 'opted_out' => array( 'x' => true ) ) ),
	'compra_reciente'   => array( array( $buy( 'x', 1, 70 ), $buy( 'x', 9, 5 ) ), array() ),
	'pedido_pendiente'  => array( array( $buy( 'x', 1, 70 ) ), array( 'pending' => array( 'x' => true ) ) ),
	'sin_existencias'   => array( array( $buy( 'x', 1, 70 ) ), array( 'sellable' => array( 1 => false ) ) ),
	'precio_cambiado'   => array( array( $buy( 'x', 1, 70 ) ), array( 'current_price' => array( 1 => 1200 ) ) ),
	'enlace_no_valido'  => array( array( $buy( 'x', 1, 70 ) ), array( 'permalink' => array( 1 => 'https://otro.invalid/producto/uno/' ) ) ),
	'sin_permiso'       => array( array( $buy( 'x', 1, 70 ) ), array( 'consent' => array( 'x' => array( 'whatsapp' => true ) ) ) ),
);
foreach ( $cases as $key => $case ) {
	$r = $run( $case[0], $case[1] );
	$c( 1 === $r['excluded'][ $key ] && 0 === $r['contactable_now'], "exclusion $key" );
}
$r = $run( array( $buy( 'x', 1, 70, array( 'refunded' => true ) ), $buy( 'x', 1, 130 ) ) );
$c( 1 === $r['lines_refunded'] && 1 === $r['excluded']['devolucion'] && 0 === $r['candidates'], 'reembolso total: no cuenta como compra y excluye el producto' );
$r = $run( array( $buy( 'x', 1, 70 ) ), array( 'current_price' => array( 1 => 1050 ) ) );
$c( 1 === $r['candidates'], 'subida de precio dentro del 10 % no excluye' );
$r = $run( array( $buy( 'x', 1, 70 ) ), array( 'current_price' => array( 1 => 800 ) ) );
$c( 1 === $r['candidates'], 'una bajada de precio no excluye' );
$r = $run( array( $buy( 'x', 1, 70 ) ), array( 'consent' => array( 'x' => array( 'whatsapp' => true ) ), 'options' => array( 'channel' => 'whatsapp' ) ) );
$c( 1 === $r['contactable_now'] && 'whatsapp' === $r['channel'], 'el permiso se lee por canal' );
$r = $run( array( $buy( 'x', 1, 70 ) ), array( 'consent' => array( 'x' => true ) ) );
$c( 1 === $r['contactable_now'], 'permiso true heredado vale para el canal simulado' );

// 3. Tope de frecuencia compartido entre campanas.
$r = $run( array( $buy( 'x', 1, 70 ) ), array( 'contact_log' => array( 'x' => array( $now - 10 * $D ) ) ) );
$c( 1 === $r['excluded']['limite_de_frecuencia'], 'contacto de otra campana hace 10 dias bloquea' );
$r = $run( array( $buy( 'x', 1, 70 ) ), array( 'contact_log' => array( 'x' => array( $now - 40 * $D, $now - 80 * $D ) ) ) );
$c( 1 === $r['excluded']['limite_de_frecuencia'], 'dos contactos en 90 dias bloquean aunque el ultimo tenga mas de 30' );
$r = $run( array( $buy( 'x', 1, 70 ) ), array( 'contact_log' => array( 'x' => array( $now - 40 * $D, $now - 120 * $D ) ) ) );
$c( 1 === $r['candidates'], 'un contacto en la ventana y otro viejo no bloquean' );
$r = $run( array( $buy( 'x', 1, 70 ) ), array( 'last_contact' => array( 'x' => $now - 5 * $D ) ) );
$c( 1 === $r['excluded']['limite_de_frecuencia'], 'ultimo contacto heredado sigue contando' );

// 4. Una persona en dos segmentos recibe como maximo un contacto.
$r = $run( array( $buy( 'y', 1, 70 ), $buy( 'y', 3, 35 ) ), array( 'consent' => array( 'y' => true ) ) );
$c( 1 === $r['candidates'] && 1 === array_sum( $r['segments'] ), 'dos productos vencidos: un solo contacto' );
$c( isset( $r['by_product'][1] ) && ! isset( $r['by_product'][3] ), 'se elige el producto mas atrasado' );

// 5. Revision del enlace.
$link = bsc_repurchase_reorder_link( 'https://tienda.invalid/producto/uno/', 'de_46_a_90_dias' );
$c( 'https://tienda.invalid/producto/uno/?utm_source=bsc&utm_medium=recompra&utm_campaign=reposicion_de_46_a_90_dias' === $link, 'enlace con solo parametros de campana' );
$c( bsc_repurchase_link_is_safe( $link, $host ), 'enlace propio es seguro' );
$plain = bsc_repurchase_reorder_link( 'https://tienda.invalid/?product=tres', 'hasta_45_dias' );
$c( bsc_repurchase_link_is_safe( $plain, $host, 'https://tienda.invalid/?product=tres' ), 'enlace simple conserva ?product y es seguro' );
$unsafe = array(
	'correo'      => $link . '&utm_content=ana%40correo.invalid',
	'telefono'    => $link . '&utm_content=3001234567',
	'cupon'       => $link . '&coupon=VUELVE10',
	'precio'      => $link . '&price=900',
	'carrito'     => $link . '&add-to-cart=1',
	'usuario'     => $link . '&uid=7',
	'otro_host'   => 'https://otro.invalid/producto/uno/',
	'fragmento'   => $link . '#x',
	'sin_esquema' => 'javascript:alert(1)',
	'param_ajeno' => bsc_repurchase_reorder_link( 'https://tienda.invalid/?product=tres', 'x' ) . '&product=otro',
);
foreach ( $unsafe as $why => $url ) {
	$c( ! bsc_repurchase_link_is_safe( $url, $host, 'https://tienda.invalid/?product=tres' ), "enlace rechazado: $why" );
}

// 6. Resumen agregado, determinista y sin identificadores de persona.
$lines = array( $buy( 'persona_secreta', 1, 70 ), $buy( 'otra_secreta', 1, 75 ) );
$r1    = $run( $lines );
$r2    = $run( $lines );
$json  = json_encode( $r1 );
$c( $r1 === $r2, 'misma entrada, mismo resultado' );
$c( false === strpos( $json, 'secreta' ) && false === strpos( $json, '@' ), 'la salida no lleva claves de persona' );
$c( array( 1 ) === array_keys( $r1['by_product'] ) && 2 === $r1['by_product'][1]['personas'], 'por producto solo conteos' );
$c( 0 === $r1['contacts_sent'] && 0 === $r1['contactable_now'], 'sin proveedor de permiso nadie es contactable' );

echo "$ok pass, $bad fail" . PHP_EOL;
exit( $bad ? 1 : 0 );
