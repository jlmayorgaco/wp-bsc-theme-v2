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
update_option( 'bsc_stock_alerts_config', array( 'enabled' => true, 'minimum' => 3, 'window_days' => 7, 'views' => 10, 'failed' => 1, 'searches' => 5, 'owner' => 'Compras' ) );
delete_option( BSC_STOCK_ALERTS_OPTION );
$row = static fn( $stock, $views = 0, $failed = 0, $active = true ) => array( 'name' => 'Producto de prueba', 'stock' => $stock, 'active' => $active, 'views' => $views, 'failed' => $failed );
$run = static fn( array $rows, int $searches = 0 ) => bsc_stock_alerts_run( array( 'rows' => $rows, 'no_result_searches' => $searches ), '2030-01-01 08:00' );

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
foreach ( $keys as $k ) { '__none__' === $saved[ $k ] ? delete_option( $k ) : update_option( $k, $saved[ $k ], false ); }
echo "$ok pass, $bad fail" . PHP_EOL;
exit( $bad ? 1 : 0 );
