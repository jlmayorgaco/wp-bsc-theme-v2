<?php
/**
 * MED-07: conciliación de compras con GA4 y Meta y aviso diario en Salud de la tienda.
 * Pedidos sintéticos en 2001 (sin pedidos reales ese año) con reloj fijo; todo se borra al final.
 * Run: BSC_LOCAL_INTEGRATION=1 php tests/measurement-gap-integration.php
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['bsc_mail'] = 0;
$GLOBALS['bsc_http'] = 0;
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]      = array( 'function' => static function () { ++$GLOBALS['bsc_mail']; return true; }, 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static function ( $pre ) { if ( false === $pre ) { ++$GLOBALS['bsc_http']; } return false === $pre ? new WP_Error( 'blocked', 'Local test only' ) : $pre; }, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][ PHP_INT_MAX ][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
$ok  = 0;
$bad = 0;
$c   = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };
$now = time(); $win = 24 * HOUR_IN_SECONDS;

// Clasificación por pedido.
$c( 'sent' === bsc_measurement_gap_classify_order( array( 'paid_ts' => $now - 7200, 'applicable' => true, 'sent' => true, 'copies' => 1 ), $now, $win ), 'enviado' );
$c( 'no_consent' === bsc_measurement_gap_classify_order( array( 'paid_ts' => $now - 7200, 'applicable' => false, 'sent' => false ), $now, $win ), 'sin permiso no es pérdida' );
$c( 'delayed' === bsc_measurement_gap_classify_order( array( 'paid_ts' => $now - 3600, 'applicable' => true, 'sent' => false ), $now, $win ), 'retrasado dentro de la ventana' );
$c( 'missing' === bsc_measurement_gap_classify_order( array( 'paid_ts' => $now - 2 * $win, 'applicable' => true, 'sent' => false ), $now, $win ), 'ausente tras la ventana' );
$c( 'duplicate' === bsc_measurement_gap_classify_order( array( 'paid_ts' => $now - 3600, 'applicable' => true, 'sent' => true, 'copies' => 2 ), $now, $win ), 'duplicado local' );
$c( 'blocked' === bsc_measurement_gap_classify_order( array( 'paid_ts' => $now - 2 * $win, 'applicable' => false, 'blocked' => true, 'sent' => false ), $now, $win ), 'permiso sin comprobante: debió enviarse, no es «sin permiso»' );
$c( 'delayed' === bsc_measurement_gap_classify_order( array( 'paid_ts' => $now - 600, 'applicable' => false, 'blocked' => true, 'sent' => false ), $now, $win ), 'bloqueado reciente aún espera' );

// Estado del día.
$day = fn( array $o ) => $o + array( 'paid' => 0, 'no_consent' => 0, 'sent' => 0, 'delayed' => 0, 'missing' => 0, 'blocked' => 0, 'duplicate' => 0, 'refunded' => 0 );
$c( 'no_traffic' === bsc_measurement_gap_day_status( $day( array() ), null, 10, 5 ), 'sin compras = sin tráfico, no pérdida' );
$c( 'ok' === bsc_measurement_gap_day_status( $day( array( 'paid' => 20, 'sent' => 20 ) ), 20, 10, 5 ), 'dentro de tolerancia' );
$c( 'ok' === bsc_measurement_gap_day_status( $day( array( 'paid' => 20, 'sent' => 20 ) ), 19, 10, 5 ), 'una de diferencia tolerada' );
$c( 'loss' === bsc_measurement_gap_day_status( $day( array( 'paid' => 20, 'sent' => 20 ) ), 10, 10, 5 ), 'pérdida de señal' );
$c( 'duplicate' === bsc_measurement_gap_day_status( $day( array( 'paid' => 20, 'sent' => 20 ) ), 30, 10, 5 ), 'recibido de más = duplicado' );
$c( 'missing' === bsc_measurement_gap_day_status( $day( array( 'paid' => 6, 'sent' => 5, 'missing' => 1 ) ), null, 10, 5 ), 'evento ausente sin cifra del proveedor' );
$c( 'missing' === bsc_measurement_gap_day_status( $day( array( 'paid' => 6, 'sent' => 5, 'blocked' => 1 ) ), null, 10, 5 ), 'envío bloqueado cuenta como ausente' );
$c( 'small_sample' === bsc_measurement_gap_day_status( $day( array( 'paid' => 2, 'sent' => 2 ) ), 0, 10, 5 ), 'muestra pequeña no alarma' );
$c( 'no_consent' === bsc_measurement_gap_day_status( $day( array( 'paid' => 3, 'no_consent' => 3 ) ), null, 10, 5 ), 'todo sin permiso' );
$c( 'unverified' === bsc_measurement_gap_day_status( $day( array( 'paid' => 6, 'sent' => 6 ) ), null, 10, 5 ), 'falta cargar lo recibido' );

// Umbral del aviso.
$row = fn( array $o ) => $day( $o ) + array( 'received' => null );
$c( '' === bsc_measurement_gap_day_alert( $row( array( 'paid' => 8, 'no_consent' => 8 ) ), 10, 5 ), 'aviso: todo sin permiso no avisa' );
$c( '' === bsc_measurement_gap_day_alert( $row( array() ), 10, 5 ), 'aviso: sin compras no avisa' );
$c( '' === bsc_measurement_gap_day_alert( $row( array( 'paid' => 20, 'sent' => 18, 'missing' => 2 ) ), 10, 5 ), 'aviso: 2 de 20 dentro del 10 %' );
$c( 'loss' === bsc_measurement_gap_day_alert( $row( array( 'paid' => 20, 'sent' => 17, 'missing' => 2, 'blocked' => 1 ) ), 10, 5 ), 'aviso: 3 de 20 supera el 10 %' );
$c( 'loss' === bsc_measurement_gap_day_alert( $row( array( 'paid' => 3, 'sent' => 2, 'missing' => 1 ) ), 10, 5 ), 'aviso: con pocas compras una pérdida ya supera la tolerancia' );
$c( '' === bsc_measurement_gap_day_alert( $row( array( 'paid' => 3, 'sent' => 2, 'missing' => 1 ) ), 50, 5 ), 'aviso: la tolerancia es configurable' );
$c( 'duplicate' === bsc_measurement_gap_day_alert( $row( array( 'paid' => 5, 'sent' => 4, 'duplicate' => 1 ) ), 10, 5 ), 'aviso: duplicado local' );
$c( 'duplicate' === bsc_measurement_gap_day_alert( array( 'received' => 30 ) + $day( array( 'paid' => 20, 'sent' => 20 ) ), 10, 5 ), 'aviso: el proveedor reporta de más' );
$c( 'loss' === bsc_measurement_gap_day_alert( array( 'received' => 10 ) + $day( array( 'paid' => 20, 'sent' => 20 ) ), 10, 5 ), 'aviso: el proveedor reporta de menos' );

// ---- Pedidos sintéticos con reloj fijo ----
$ids     = array();
$keys    = array();
$options = array( BSC_MEASUREMENT_RECEIVED, BSC_MEASUREMENT_RESOLUTIONS, BSC_MEASUREMENT_HEALTH, BSC_STORE_HEALTH_SNAPSHOT, 'bsc_measurement_gap_enabled', 'bsc_measurement_gap_tolerance', 'bsc_measurement_gap_window_hours', 'bsc_measurement_gap_min_sample' );
$saved   = array();
foreach ( $options as $o ) {
	$saved[ $o ] = get_option( $o, '__none__' );
}
$cron_before = array();
foreach ( (array) _get_cron_array() as $ts => $hooks ) {
	foreach ( (array) $hooks as $hook => $events ) {
		foreach ( array_keys( (array) $events ) as $sig ) {
			$cron_before[ "$hook|$sig" ] = true;
		}
	}
}
$tz    = wp_timezone();
$clock = ( new DateTimeImmutable( '2001-03-10 12:00:00', $tz ) )->getTimestamp();
$at    = fn( string $local ) => ( new DateTimeImmutable( '2001-03-' . $local, $tz ) )->getTimestamp();
$tx    = 0;
$make  = function ( int $paid_ts, array $meta, bool $refund = false, string $transaction = '' ) use ( &$ids, &$tx ) {
	$o = new WC_Order();
	$o->set_created_via( 'checkout' );
	$o->set_payment_method( 'wompi' );
	$transaction = $transaction ?: 'med07-fixture-' . ( ++$tx );
	$o->set_transaction_id( $transaction );
	$o->update_meta_data( '_bsc_wompi_approved_id', $transaction );
	$o->set_status( 'processing' );
	$o->set_total( 100000 );
	$o->set_date_paid( $paid_ts );
	foreach ( $meta as $k => $v ) { $o->update_meta_data( $k, $v ); }
	$o->save();
	$ids[] = $o->get_id();
	if ( $refund ) { wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 1000 ) ); }
	return wc_get_order( $o->get_id() );
};
$grant = function ( string $k ) use ( &$keys ) { set_transient( $k, 'granted', HOUR_IN_SECONDS ); $keys[] = $k; return $k; };
$ga    = fn( string $k, bool $sent = false ) => array( '_bsc_ga4_order_context' => array( 'consent_key' => $k ) ) + ( $sent ? array( '_bsc_ga4_delivered' => 'accepted' ) : array() );
$meta  = fn( string $k, string $flag = '' ) => array( '_bsc_meta_purchase_consent' => array( 'key' => $k ) ) + ( $flag ? array( $flag => true ) : array() );

try {
	update_option( 'bsc_measurement_gap_enabled', 1, false );
	update_option( 'bsc_measurement_gap_tolerance', 10, false );
	update_option( 'bsc_measurement_gap_window_hours', 24, false );
	update_option( 'bsc_measurement_gap_min_sample', 5, false );
	delete_option( BSC_MEASUREMENT_RECEIVED );
	delete_option( BSC_MEASUREMENT_RESOLUTIONS );
	delete_option( BSC_MEASUREMENT_HEALTH );
	$grant( 'bsc_med07_a' ); $grant( 'bsc_med07_b' );

	// Agregado (antiguo caso de la conciliación) con fechas fijas: 7 pedidos del 2001-03-05.
	$orders = array(
		$make( $at( '05 10:00' ), $ga( 'bsc_med07_a', true ) + $meta( 'bsc_med07_b', '_meta_purchase_tracked_server' ) ),
		$make( $at( '05 10:05' ), $ga( 'bsc_med07_a' ) + $meta( 'bsc_med07_b' ) ),
		$make( $at( '05 10:10' ), array() ),
		$make( $at( '05 10:15' ), $ga( 'bsc_med07_a', true ), true ),
		$make( $at( '05 10:20' ), $ga( 'bsc_med07_expired' ) ),
		$make( $at( '05 10:25' ), $ga( $grant( 'bsc_med07_denied' ) ) ),
		$make( $at( '05 10:30' ), array( '_bsc_ga4_capture' => 'no_client' ) + $meta( 'bsc_med07_b', '_meta_purchase_tracked_browser' ) ),
	);
	set_transient( 'bsc_med07_denied', 'denied', HOUR_IN_SECONDS );
	$r   = bsc_measurement_gap_aggregate( $orders, $clock, $win );
	$sum = fn( string $p, string $f ) => array_sum( array_column( $r[ $p ], $f ) );
	$c( 7 === $sum( 'ga4', 'paid' ) && 7 === $sum( 'meta', 'paid' ), 'cada proveedor ve los mismos 7 pagados' );
	$c( 2 === $sum( 'ga4', 'sent' ) && 2 === $sum( 'ga4', 'missing' ) && 1 === $sum( 'ga4', 'blocked' ) && 2 === $sum( 'ga4', 'no_consent' ), 'GA4: caducado ausente, sin identificador bloqueado, revocado o sin cookie sin permiso' );
	$c( 2 === $sum( 'meta', 'sent' ) && 1 === $sum( 'meta', 'missing' ) && 4 === $sum( 'meta', 'no_consent' ), 'Meta se cuenta aparte; el recibo del Pixel cuenta como enviado' );
	$c( 1 === $sum( 'ga4', 'refunded' ), 'devolución anotada, no es pérdida' );
	$c( 2 === count( array_keys( BSC_MEASUREMENT_PROVIDERS ) ) && ! isset( $r['total'] ), 'no hay total GA4 + Meta' );

	// Duplicado: dos pedidos enviados con el mismo pago; un reintento sobre el mismo pedido no duplica.
	$d1 = $make( $at( '07 09:00' ), $ga( 'bsc_med07_a', true ), false, 'med07-same-payment' );
	$d2 = $make( $at( '07 09:30' ), $ga( 'bsc_med07_a', true ), false, 'med07-same-payment' );
	$rd = bsc_measurement_gap_aggregate( array( $d1, $d2 ), $clock, $win );
	$c( 1 === $rd['ga4']['2001-03-07']['duplicate'] && 1 === $rd['ga4']['2001-03-07']['sent'], 'mismo pago enviado en dos pedidos = 1 duplicado' );
	$c( 0 === bsc_measurement_gap_aggregate( array( $d1 ), $clock, $win )['ga4']['2001-03-07']['duplicate'], 'un pedido con recibo único no es duplicado' );

	// Retrasado: pagado hace una hora del reloj fijo, sin envío todavía.
	$late = $make( $clock - HOUR_IN_SECONDS, $ga( 'bsc_med07_a' ) );
	$c( 1 === bsc_measurement_gap_aggregate( array( $late ), $clock, $win )['ga4'][ wp_date( 'Y-m-d', $clock ) ]['delayed'], 'evento retrasado dentro de la ventana no es ausente' );

	// ---- Aviso diario en Salud de la tienda ----
	$hc = bsc_measurement_gap_health_check( array(), $clock );
	$c( 'measurement_gap' === $hc['id'] && in_array( $hc['status'], array( 'warning', 'critical' ), true ), 'Salud de la tienda avisa de la brecha' );
	$all = implode( "\n", $hc['items'] );
	$c( str_contains( $all, 'GA4 2001-03-05: 3 de 5 compras con permiso debieron enviarse y no se enviaron (1 sin comprobante o identificador)' ), 'aviso GA4 con conteos de pérdida y bloqueo' );
	$c( str_contains( $all, '2 sin permiso no cuentan como pérdida' ), 'el aviso separa «sin permiso» de la pérdida' );
	$c( str_contains( $all, 'GA4 2001-03-07: 1 de 2 compras con permiso parecen duplicadas' ), 'aviso de duplicado' );
	$c( str_contains( $all, 'Meta 2001-03-05: 1 de 3' ), 'Meta avisa por separado' );
	$c( ! str_contains( $all, '2001-03-10' ), 'el día en curso y la ventana de espera no avisan' );
	$c( ! preg_match( '/@|#\d|med07-|bsc_med07/', $all . $hc['summary'] ), 'el aviso no lleva pedidos, pagos, claves ni contactos' );
	$c( 0 === $GLOBALS['bsc_http'] && 0 === $GLOBALS['bsc_mail'], 'sin llamadas externas ni correos' );

	// Foto diaria: reintentos del mismo día no cambian ni repiten el aviso.
	$extra = $make( $at( '06 08:00' ), $ga( 'bsc_med07_a' ) );
	$c( bsc_measurement_gap_health_check( array(), $clock + 900 ) === $hc, 'recálculo del mismo día reutiliza la foto' );
	$raised = 0;
	add_action( 'bsc_store_health_new_alerts', $listener = static function ( $new ) use ( &$raised ) { $raised += isset( $new['measurement_gap'] ) ? 1 : 0; } );
	add_filter( 'bsc_measurement_gap_now', $fixed = static fn() => $clock );
	delete_option( BSC_STORE_HEALTH_SNAPSHOT );
	delete_transient( BSC_STORE_HEALTH_LOCK );
	bsc_store_health_run( 'cron' );
	delete_transient( BSC_STORE_HEALTH_LOCK );
	bsc_store_health_run( 'cron' );
	$c( 1 === $raised, 'dos ejecuciones de Salud de la tienda anuncian el aviso una sola vez' );
	$snap = bsc_store_health_snapshot();
	$c( $snap['checks']['measurement_gap']['items'] === $hc['items'], 'la foto de Salud de la tienda guarda el aviso' );
	remove_filter( 'bsc_measurement_gap_now', $fixed );
	remove_action( 'bsc_store_health_new_alerts', $listener );

	// Al día siguiente se recalcula; resolver un día lo quita del aviso.
	$next = bsc_measurement_gap_health_check( array(), $clock + DAY_IN_SECONDS );
	$c( str_contains( implode( "\n", $next['items'] ), 'GA4 2001-03-06' ), 'al día siguiente se incluye lo nuevo' );
	$c( bsc_measurement_gap_record( 'ga4', '2001-03-07', null, 'Pedido duplicado por reintento de pago, anulado' ), 'registra resolución' );
	$res = bsc_measurement_gap_health_check( array(), $clock + DAY_IN_SECONDS );
	$c( ! str_contains( implode( "\n", $res['items'] ), 'GA4 2001-03-07' ) && str_contains( implode( "\n", $res['items'] ), 'GA4 2001-03-05' ), 'el día resuelto deja de avisar; los demás siguen' );

	$c( ! bsc_measurement_gap_record( 'ga4', '2001-02-30', 1, '' ), 'rechaza una fecha imposible' );
	$other = $make( $at( '04 08:00' ), $ga( 'bsc_med07_a', true ) );
	$other->set_payment_method( 'bacs' );
	$other->save();
	$c( ! bsc_measurement_gap_report( '2001-03-04', '2001-03-04', $clock ), 'el informe de Wompi excluye pagos de otras pasarelas' );
	$c( 'loss' === bsc_measurement_gap_day_status( $day( array( 'paid' => 5, 'sent' => 5 ) ), 4, 10, 5 ), 'una pérdida de cinco excede el diez por ciento' );
	$c( 'duplicate' === bsc_measurement_gap_day_status( $day( array( 'paid' => 5, 'sent' => 5 ) ), 6, 0, 5 ), 'la tolerancia cero detecta incluso un duplicado' );
	bsc_measurement_gap_record( 'meta', '2001-03-04', 3, '' );
	$empty_day = bsc_measurement_gap_report( '2001-03-04', '2001-03-04', $clock );
	$c( 'unexpected' === ( $empty_day['meta']['2001-03-04']['status'] ?? '' ) && empty( $empty_day['ga4'] ), 'compras informadas por Meta en día sin pagos' );
	$gap = bsc_measurement_gap_health_check( array(), $clock );
	$c( str_contains( implode( ' ', $gap['items'] ), 'Meta 2001-03-04 reporta 3 compras sin pagos' ), 'Salud avisa del exceso sin inventar ventas locales' );
	bsc_measurement_gap_record( 'meta', '2001-03-04', 0, '' );
	for ( $i = 0; $i < 5; ++$i ) {
		$make( $at( '03 09:00' ), $ga( 'bsc_med07_a', true ) );
	}
	bsc_measurement_gap_record( 'ga4', '2001-03-03', 0, '' );
	$gap = bsc_measurement_gap_health_check( array(), $clock );
	$c( 'critical' === $gap['status'] && str_contains( implode( ' ', $gap['items'] ), 'GA4 2001-03-03 recibió 0 de 5' ), 'distingue caída del proveedor de fallo local' );

	// Tolerancia y apagado.
	update_option( 'bsc_measurement_gap_tolerance', 100, false );
	$c( 'ok' === bsc_measurement_gap_health_check( array(), $clock )['status'], 'con tolerancia 100 % no avisa' );
	update_option( 'bsc_measurement_gap_enabled', 0, false );
	$c( 'disabled' === bsc_measurement_gap_health_check( array(), $clock )['status'], 'apagado por defecto: no calcula' );

	// Registro de lo recibido.
	$c( bsc_measurement_gap_record( 'ga4', '2001-03-01', 4, 'Cookies rechazadas' ), 'registra recibido y nota' );
	$c( ! bsc_measurement_gap_record( 'tiktok', '2001-03-01', 4, '' ) && ! bsc_measurement_gap_record( 'ga4', 'x', 4, '' ), 'rechaza proveedor o fecha inválidos' );
	$c( 4 === get_option( BSC_MEASUREMENT_RECEIVED )['ga4']['2001-03-01'] && 'Cookies rechazadas' === get_option( BSC_MEASUREMENT_RESOLUTIONS )['ga4']['2001-03-01']['note'], 'valores guardados' );
	$c( false === get_option( BSC_MEASUREMENT_HEALTH ), 'registrar invalida la foto del aviso' );
} finally {
	foreach ( $ids as $id ) {
		$o = wc_get_order( $id );
		if ( $o ) {
			foreach ( $o->get_refunds() as $rf ) { $rf->delete( true ); }
			$o->delete( true );
		}
	}
	foreach ( $keys as $k ) { delete_transient( $k ); }
	delete_transient( BSC_STORE_HEALTH_LOCK );
	foreach ( $saved as $o => $v ) { '__none__' === $v ? delete_option( $o ) : update_option( $o, $v, false ); }
	// Eventos que los pedidos sintéticos hayan programado.
	foreach ( (array) _get_cron_array() as $ts => $hooks ) {
		foreach ( (array) $hooks as $hook => $events ) {
			foreach ( (array) $events as $sig => $event ) {
				if ( ! isset( $cron_before[ "$hook|$sig" ] ) ) {
					wp_unschedule_event( $ts, $hook, $event['args'] ?? array() );
				}
			}
		}
	}
	$left = 0;
	foreach ( $ids as $id ) { $left += wc_get_order( $id ) ? 1 : 0; }
	$c( 0 === $left, 'limpieza: pedidos sintéticos borrados' );
}
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
