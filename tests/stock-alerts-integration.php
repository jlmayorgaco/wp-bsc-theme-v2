<?php
/** AUT-02: alertas internas de stock y demanda. Datos sintéticos; restaura las opciones que toca. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
// Correo y red bloqueados antes de cargar WordPress.
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };
$keys  = array( BSC_STOCK_ALERTS_OPTION, BSC_STOCK_FAILED_OPTION, 'bsc_stock_alerts_config' );
$saved = array();
foreach ( $keys as $k ) { $saved[ $k ] = get_option( $k, '__none__' ); }
try {
update_option( 'bsc_stock_alerts_config', array( 'enabled' => true, 'minimum' => 3, 'window_days' => 7, 'views' => 10, 'failed' => 1, 'searches' => 5, 'owner' => 'Compras' ) );
delete_option( BSC_STOCK_ALERTS_OPTION );
$row = static fn( $stock, $views = 0, $failed = 0, $active = true ) => array( 'name' => 'Producto de prueba', 'stock' => $stock, 'active' => $active, 'views' => $views, 'failed' => $failed );
$run = static fn( array $rows, int $searches = 0 ) => bsc_stock_alerts_run( array( 'rows' => $rows, 'no_result_searches' => $searches ), '2030-01-01 08:00' );

$quote = array( 'price' => 4000000, 'cost' => 2000000, 'variable' => 300, 'logistics' => 400, 'fx' => 1, 'lead' => 4, 'expires' => '2030-01-31', 'supplier' => 'Proveedor privado' );
$cases = array(
	'P1' => $row( 0, 12 ), 'P2' => $row( 0, 12 ), 'P3' => $row( 0, 12 ), 'P4' => $row( 0, 12 ),
	'P5' => $row( 0, 0, 1 ), 'P6' => $row( 0, 0 ) + array( 'people' => 1 ),
);
$quotes = array( 'P2' => $quote, 'P3' => array( 'lead' => 12 ) + $quote, 'P4' => array( 'price' => 9999999, 'expires' => '2029-12-31' ) + $quote );
$ordered = bsc_stock_alerts_evaluate( $cases, array(), bsc_stock_alerts_config(), '2030-01-01 08:00', array( 'quotes' => $quotes ) );
$c( array( 'P5', 'P6', 'P3', 'P2', 'P1', 'P4' ) === array_keys( $ordered['open'] ), 'intentos y personas antes que vistas, desempate por margen y plazo, sin premiar cotizaciones vencidas' );
$c( ! str_contains( wp_json_encode( $ordered ), 'Proveedor privado' ) && ! str_contains( wp_json_encode( $ordered ), '4000000' ), 'el informe compartido no almacena datos de compra ni proveedores' );
$quotes['P1'] = array( 'cost' => 'incompleto' ) + $quote;
$fallback = bsc_stock_alerts_evaluate( $cases, $ordered['open'], bsc_stock_alerts_config(), '2030-01-01 08:00', array( 'quotes' => $quotes ) );
$c( $ordered === $fallback, 'un dato de compras inválido no interrumpe ni altera las alertas de stock' );

$r = $run( array( 'P900001' => $row( 20 ) ) );
$c( ! $r['open'], 'stock sano: sin alertas' );
$r = $run( array( 'P900001' => $row( 2 ) ) );
$c( 'bajo_minimo' === ( $r['open']['P900001']['kind'] ?? '' ) && 1 === count( $r['open'] ), 'cae bajo el mínimo: una alerta' );
$c( '2030-01-01 08:00' === $r['open']['P900001']['data_date'] && 'Compras' === $r['open']['P900001']['owner'] && '' !== $r['open']['P900001']['action'], 'alerta con fecha, responsable y acción' );
$r = $run( array( 'P900001' => $row( 1 ) ) );
$c( 1 === count( $r['open'] ), 'sigue una sola alerta por referencia' );
$r = $run( array( 'P900001' => $row( 0, 25, 2 ) ) );
$a = $r['open']['P900001'];
$c( 'demanda_sin_stock' === $a['kind'] && 1 === count( $r['open'] ) && '2030-01-01 08:00' === $a['opened'], 'agotado con demanda: misma alerta escala' );
$c( str_contains( $a['reason'], 'no personas ni ventas' ) && str_contains( $a['reason'], 'rechazados' ), 'distingue interés, intento y venta' );
$r = $run( array( 'P900001' => $row( 0 ), 'P900002' => $row( 0, 0, 0, false ) ) );
$c( 'agotado' === $r['open']['P900001']['kind'] && ! isset( $r['open']['P900002'] ), 'agotado sin demanda; referencia inactiva no alerta' );
// Error de sincronización: no cierra nada por falta de dato.
$r = bsc_stock_alerts_run( array( 'rows' => array(), 'no_result_searches' => 0 ), '2030-01-02 08:00' );
$c( isset( $r['open'][ BSC_STOCK_ALERTS_SYNC ] ) && isset( $r['open']['P900001'] ) && ! $r['closed'], 'error de lectura: alerta propia y no cierra las demás' );
// Reposición: se cierra sola, también la de sincronización.
$r = $run( array( 'P900001' => $row( 30 ) ) );
$c( ! $r['open'] && isset( $r['closed']['P900001'] ) && isset( $r['closed'][ BSC_STOCK_ALERTS_SYNC ] ), 'reposición: cierra sola' );
$c( count( bsc_stock_alerts_open() ) === 0, 'bsc_stock_alerts_open() vacío tras recuperar' );
$r = $run( array( 'P900001' => $row( 30 ) ), 9 );
$c( isset( $r['open'][ BSC_STOCK_ALERTS_SEARCH ] ) && ! str_contains( wp_json_encode( $r['open'][ BSC_STOCK_ALERTS_SEARCH ] ), 'query' ), 'búsquedas sin resultado: alerta agregada sin textos' );
$r = $run( array( 'P900001' => $row( 30 ) ), 1 );
$c( ! $r['open'], 'búsquedas bajan del umbral: cierra' );
// Registro de intentos rechazados por falta de stock.
delete_option( BSC_STOCK_FAILED_OPTION );
do_action( 'bsc_stock_allocation_failed', 900001, '' );
$log = get_option( BSC_STOCK_FAILED_OPTION );
$c( 1 === ( $log[ wp_date( 'Y-m-d' ) ]['P900001'] ?? 0 ), 'intento rechazado se cuenta por referencia y día' );
// DW-07: el almacén recibe peticiones de agotados agregadas; antes del primer registro son desconocidas.
$slots = array( 'P900001' => array(), 'P900002' => array( 'views' => 4 ) );
$s = bsc_stock_alerts_dw_signals( $slots, '2030-01-05', array() );
$c( $s === $slots, 'DW-07 sin registro de intentos: peticiones desconocidas, no cero' );
$hist = array( '2030-01-04' => array( 'P900001' => 2 ), '2030-01-05' => array( 'P900001' => 3, 'P900003-Bmini' => 1, 'bad ref' => 9, 'P900004' => -2 ) );
$s = bsc_stock_alerts_dw_signals( $slots, '2030-01-03', $hist );
$c( $s === $slots, 'DW-07 día anterior al primer registro sigue desconocido' );
$s = bsc_stock_alerts_dw_signals( $slots, '2030-01-05', $hist );
$c( 3 === $s['P900001']['unavailable_requests'] && 0 === $s['P900002']['unavailable_requests'] && 4 === $s['P900002']['views']
	&& 1 === $s['P900003-Bmini']['unavailable_requests'] && 0 === $s['P900004']['unavailable_requests'] && ! isset( $s['bad ref'] ),
	'DW-07 conteo del día por referencia, cero conocido y vistas intactas' );
$s = bsc_stock_alerts_dw_signals( $slots, '2030-01-06', $hist );
$c( 0 === $s['P900001']['unavailable_requests'], 'DW-07 día sin intentos tras el primer registro: cero' );
$keys_out = array();
foreach ( bsc_stock_alerts_dw_signals( $slots, '2030-01-05', $hist ) as $info ) { $keys_out = array_merge( $keys_out, array_keys( $info ) ); }
$c( ! array_diff( array_unique( $keys_out ), array( 'views', 'unavailable_requests' ) ), 'DW-07 señal sin textos ni datos de clientes' );
$hooked = apply_filters( 'bsc_dw_inventory_signals', array( 'P900001' => array() ), wp_date( 'Y-m-d' ) );
$c( 1 === ( $hooked['P900001']['unavailable_requests'] ?? null ), 'DW-07 filtro del almacén conectado al registro real de intentos' );
// La lectura real del inventario no falla (solo lectura).
$real = bsc_stock_alerts_collect();
$c( is_array( $real['rows'] ) && $real['rows'], 'lectura real del inventario (DW-07) devuelve referencias' );
if ( ! function_exists( 'bsc_get_report_tabs' ) ) {
	require_once get_template_directory() . '/admin/bsc-reports-page.php';
}
$pages = bsc_get_report_tabs();
$c( isset( $pages['alertas'] ), 'pestaña Alertas de stock registrada' );
ob_start(); bsc_reports_tab_alertas(); $html = ob_get_clean();
$c( str_contains( $html, 'Alertas de stock y demanda' ), 'la pestaña se dibuja' );

// La página de Configuración dibuja el bloque sin errores (regresión: constantes sin comillas).
$admin_ids = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
if ( $admin_ids ) {
	wp_set_current_user( (int) $admin_ids[0] );
	delete_option( 'bsc_stock_alerts_config' );
	if ( ! function_exists( 'bsc_render_settings_page' ) ) {
		require_once get_template_directory() . '/admin/bsc-admin-menu.php';
	}
	require_once ABSPATH . "wp-admin/includes/template.php"; require_once ABSPATH . "wp-admin/includes/misc.php";
	ob_start();
	try { bsc_render_settings_page(); $page = ob_get_clean(); } catch ( Throwable $e ) { ob_end_clean(); $page = ""; }
	$c( str_contains( $page, 'name="bsc_stock_alerts_enabled"' ) && ! str_contains( $page, 'name="bsc_stock_alerts_enabled" value="1" checked' ), 'Configuración dibuja las alertas, apagadas por defecto' );
	wp_set_current_user( 0 );
}
} finally {
	foreach ( $keys as $k ) { '__none__' === $saved[ $k ] ? delete_option( $k ) : update_option( $k, $saved[ $k ], false ); }
}
echo "$ok pass, $bad fail" . PHP_EOL;
exit( $bad ? 1 : 0 );
