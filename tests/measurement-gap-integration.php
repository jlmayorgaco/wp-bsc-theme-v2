<?php
/** MED-07: conciliación de compras con GA4 y Meta. Pedidos sintéticos, borrados al final. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };
$now = time(); $win = 24 * HOUR_IN_SECONDS;

// Clasificación por pedido.
$c( 'sent' === bsc_measurement_gap_classify_order( array( 'paid_ts' => $now - 7200, 'applicable' => true, 'sent' => true, 'copies' => 1 ), $now, $win ), 'enviado' );
$c( 'no_consent' === bsc_measurement_gap_classify_order( array( 'paid_ts' => $now - 7200, 'applicable' => false, 'sent' => false ), $now, $win ), 'sin permiso no es pérdida' );
$c( 'delayed' === bsc_measurement_gap_classify_order( array( 'paid_ts' => $now - 3600, 'applicable' => true, 'sent' => false ), $now, $win ), 'retrasado dentro de la ventana' );
$c( 'missing' === bsc_measurement_gap_classify_order( array( 'paid_ts' => $now - 2 * $win, 'applicable' => true, 'sent' => false ), $now, $win ), 'ausente tras la ventana' );
$c( 'duplicate' === bsc_measurement_gap_classify_order( array( 'paid_ts' => $now - 3600, 'applicable' => true, 'sent' => true, 'copies' => 2 ), $now, $win ), 'duplicado local' );

// Estado del día.
$day = fn( array $o ) => $o + array( 'paid' => 0, 'no_consent' => 0, 'sent' => 0, 'delayed' => 0, 'missing' => 0, 'duplicate' => 0, 'refunded' => 0 );
$c( 'no_traffic' === bsc_measurement_gap_day_status( $day( array() ), null, 10, 5 ), 'sin compras = sin tráfico, no pérdida' );
$c( 'ok' === bsc_measurement_gap_day_status( $day( array( 'paid' => 20, 'sent' => 20 ) ), 20, 10, 5 ), 'dentro de tolerancia' );
$c( 'ok' === bsc_measurement_gap_day_status( $day( array( 'paid' => 20, 'sent' => 20 ) ), 19, 10, 5 ), 'una de diferencia tolerada' );
$c( 'loss' === bsc_measurement_gap_day_status( $day( array( 'paid' => 20, 'sent' => 20 ) ), 10, 10, 5 ), 'pérdida de señal' );
$c( 'duplicate' === bsc_measurement_gap_day_status( $day( array( 'paid' => 20, 'sent' => 20 ) ), 30, 10, 5 ), 'recibido de más = duplicado' );
$c( 'missing' === bsc_measurement_gap_day_status( $day( array( 'paid' => 6, 'sent' => 5, 'missing' => 1 ) ), null, 10, 5 ), 'evento ausente sin cifra del proveedor' );
$c( 'small_sample' === bsc_measurement_gap_day_status( $day( array( 'paid' => 2, 'sent' => 2 ) ), 0, 10, 5 ), 'muestra pequeña no alarma' );
$c( 'no_consent' === bsc_measurement_gap_day_status( $day( array( 'paid' => 3, 'no_consent' => 3 ) ), null, 10, 5 ), 'todo sin permiso' );
$c( 'unverified' === bsc_measurement_gap_day_status( $day( array( 'paid' => 6, 'sent' => 6 ) ), null, 10, 5 ), 'falta cargar lo recibido' );

// Pedidos sintéticos: uno enviado a GA4 y Meta, uno ausente, uno retrasado, uno sin permiso, uno con devolución.
$ids = array(); $keys = array();
$make = function ( int $age, array $meta, bool $refund = false ) use ( &$ids ) {
	$o = new WC_Order(); $o->set_status( 'processing' ); $o->set_total( 100000 ); $o->set_date_paid( time() - $age );
	foreach ( $meta as $k => $v ) { $o->update_meta_data( $k, $v ); }
	$o->save(); $ids[] = $o->get_id();
	if ( $refund ) { wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 1000 ) ); }
	return wc_get_order( $o->get_id() );
};
$grant = function ( string $k ) use ( &$keys ) { set_transient( $k, 'granted', HOUR_IN_SECONDS ); $keys[] = $k; return $k; };
$orders = array(
	$make( 3 * 86400 + 100, array( '_bsc_ga4_order_context' => array( 'consent_key' => $grant( 'bsc_med07_a' ) ), '_bsc_ga4_delivered' => 'accepted', '_bsc_meta_purchase_consent' => array( 'key' => $grant( 'bsc_med07_b' ) ), '_meta_purchase_tracked_server' => true ) ),
	$make( 3 * 86400 + 200, array( '_bsc_ga4_order_context' => array( 'consent_key' => 'bsc_med07_a' ), '_bsc_meta_purchase_consent' => array( 'key' => 'bsc_med07_b' ) ) ),
	$make( 600, array( '_bsc_ga4_order_context' => array( 'consent_key' => 'bsc_med07_a' ) ) ),
	$make( 3 * 86400 + 300, array() ),
	$make( 3 * 86400 + 400, array( '_bsc_ga4_order_context' => array( 'consent_key' => 'bsc_med07_a' ), '_bsc_ga4_delivered' => 'accepted' ), true ),
	$make( 3 * 86400 + 500, array( '_bsc_ga4_order_context' => array( 'consent_key' => 'bsc_med07_expired' ) ) ),
	$make( 3 * 86400 + 600, array( '_bsc_ga4_order_context' => array( 'consent_key' => $grant( 'bsc_med07_denied' ) ) ) ),
);
set_transient( 'bsc_med07_denied', 'denied', HOUR_IN_SECONDS );
$r = bsc_measurement_gap_aggregate( $orders, $now, $win );
$sum = fn( string $p, string $f ) => array_sum( array_column( $r[ $p ], $f ) );
$c( 7 === $sum( 'ga4', 'paid' ) && 7 === $sum( 'meta', 'paid' ), 'cada proveedor ve los mismos 7 pagados' );
$c( 2 === $sum( 'ga4', 'sent' ) && 2 === $sum( 'ga4', 'missing' ) && 1 === $sum( 'ga4', 'delayed' ) && 2 === $sum( 'ga4', 'no_consent' ), 'GA4: permiso caducado cuenta como ausente; revocado, sin permiso' );
$c( 1 === $sum( 'meta', 'sent' ) && 1 === $sum( 'meta', 'missing' ) && 5 === $sum( 'meta', 'no_consent' ), 'Meta se cuenta aparte' );
$c( 1 === $sum( 'ga4', 'refunded' ), 'devolución anotada, no es pérdida' );
$c( 2 === count( array_keys( BSC_MEASUREMENT_PROVIDERS ) ) && ! isset( $r['total'] ), 'no hay total GA4 + Meta' );

// Registro de lo recibido y la resolución; se restaura.
$prev_r = get_option( BSC_MEASUREMENT_RECEIVED, null ); $prev_s = get_option( BSC_MEASUREMENT_RESOLUTIONS, null );
$c( bsc_measurement_gap_record( 'ga4', '2026-12-01', 4, 'Cookies rechazadas' ), 'registra recibido y nota' );
$c( ! bsc_measurement_gap_record( 'tiktok', '2026-12-01', 4, '' ) && ! bsc_measurement_gap_record( 'ga4', 'x', 4, '' ), 'rechaza proveedor o fecha inválidos' );
$c( 4 === get_option( BSC_MEASUREMENT_RECEIVED )['ga4']['2026-12-01'] && 'Cookies rechazadas' === get_option( BSC_MEASUREMENT_RESOLUTIONS )['ga4']['2026-12-01']['note'], 'valores guardados' );
foreach ( array( BSC_MEASUREMENT_RECEIVED => $prev_r, BSC_MEASUREMENT_RESOLUTIONS => $prev_s ) as $o => $v ) { null === $v ? delete_option( $o ) : update_option( $o, $v ); }

// Limpieza.
foreach ( $ids as $id ) { $o = wc_get_order( $id ); if ( $o ) { foreach ( $o->get_refunds() as $rf ) { $rf->delete( true ); } $o->delete( true ); } }
foreach ( $keys as $k ) { delete_transient( $k ); }
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
