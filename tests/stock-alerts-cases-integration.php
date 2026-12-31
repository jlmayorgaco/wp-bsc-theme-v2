<?php
/**
 * AUT-02 con WooCommerce local: caída bajo mínimo, repetición sin duplicar, demanda sin existencias,
 * error de sincronización, reposición y nuevo incidente. Producto y pedido sintéticos; todo se borra.
 * Señales separadas: interés (vistas/búsquedas), persona (contacto con permiso, solo conteo) y venta (pedido pagado).
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['bsc_aut02_mail'] = 0;
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array( 'function' => static function () { ++$GLOBALS['bsc_aut02_mail']; return true; }, 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][ PHP_INT_MAX ][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };

$keys  = array( BSC_STOCK_ALERTS_OPTION, BSC_STOCK_FAILED_OPTION, 'bsc_stock_alerts_config' );
$saved = array();
foreach ( $keys as $k ) { $saved[ $k ] = get_option( $k, '__none__' ); }
$cron_before = wp_next_scheduled( BSC_STOCK_ALERTS_HOOK );
$product_id  = 0;
$order_id    = 0;
try {
	update_option( 'bsc_stock_alerts_config', array( 'enabled' => true, 'minimum' => 3, 'window_days' => 7, 'views' => 10, 'failed' => 1, 'searches' => 5, 'owner' => 'Compras' ), false );
	delete_option( BSC_STOCK_ALERTS_OPTION );
	delete_option( BSC_STOCK_FAILED_OPTION );

	$p = new WC_Product_Simple();
	$p->set_name( 'Producto sintético AUT-02' );
	$p->set_status( 'publish' );
	$p->set_regular_price( '1000' );
	$p->set_manage_stock( true );
	$p->set_stock_quantity( 10 );
	$product_id = $p->save();
	$ref        = 'P' . $product_id;
	// Solo la referencia sintética entra en la revisión; la lectura sigue siendo la real de DW-07.
	$only = static fn( $inv ) => array_intersect_key( (array) $inv, array( $ref => 1 ) );
	add_filter( 'bsc_stock_alerts_inventory', $only );
	$people = 0;
	add_filter( 'bsc_stock_alerts_people', static function ( $counts ) use ( &$people, $ref ) { return $people ? array( $ref => $people ) : $counts; } );
	$stock = static function ( int $n ) use ( $product_id ) { wc_update_product_stock( $product_id, $n, 'set' ); wc_delete_product_transients( $product_id ); };
	$run   = static fn( string $at ) => bsc_stock_alerts_run( null, $at );

	$r = $run( '2030-01-01 08:00' );
	$c( isset( $r['open'] ) && ! isset( $r['open'][ $ref ] ), 'stock sano (10): sin alerta' );

	// 1. Caída bajo el mínimo.
	$stock( 2 );
	$r = $run( '2030-01-01 09:00' );
	$a = $r['open'][ $ref ] ?? array();
	$c( 'bajo_minimo' === ( $a['kind'] ?? '' ) && 2 === ( $a['stock'] ?? null ), 'caída bajo mínimo abre alerta con el stock real de WooCommerce' );
	$c( 'Compras' === ( $a['owner'] ?? '' ) && '2030-01-01 09:00' === ( $a['data_date'] ?? '' ) && '' !== ( $a['action'] ?? '' ) && '' !== ( $a['reason'] ?? '' ), 'alerta con responsable, motivo, fecha del dato y acción' );
	$incident = (string) ( $a['incident'] ?? '' );
	$c( str_starts_with( $incident, $ref . '@2030-01-01 09:00#' ), 'alerta con identificador de incidente' );

	// 2. Repetir el evento no duplica.
	$r = $run( '2030-01-01 10:00' );
	$r = $run( '2030-01-01 11:00' );
	$state = get_option( BSC_STOCK_ALERTS_OPTION );
	$c( 1 === count( array_filter( $state['open'], static fn( $x ) => $x['ref'] === $ref ) ) && $incident === $r['open'][ $ref ]['incident'] && '2030-01-01 09:00' === $r['open'][ $ref ]['opened'], 'repetir la caída: una sola alerta, mismo incidente' );
	$c( '2030-01-01 11:00' === $r['open'][ $ref ]['data_date'] && ! $state['closed'], 'la fecha del dato se actualiza y no se cierra nada' );

	// 3. Venta: pedido pagado sintético (invitado, sin datos reales). Sin efectos laterales: ni puntos, ni GA4, ni descuento de stock, ni correos.
	foreach ( array( "woocommerce_order_status_changed", "woocommerce_order_status_processing", "woocommerce_order_status_pending_to_processing", "woocommerce_payment_complete", "woocommerce_new_order" ) as $hook ) {
		remove_all_actions( $hook );
	}
	$order = wc_create_order( array( 'created_via' => 'checkout' ) );
	$order->add_product( wc_get_product( $product_id ), 1 );
	$order->set_billing_email( 'aut02-sintetico@example.invalid' );
	$order->set_payment_method( 'bacs' );
	$order->calculate_totals( false );
	$order->set_date_paid( time() );
	$order->set_status( 'processing' );
	$order_id = $order->save();
	$stock( 2 );
	$r = $run( '2030-01-01 12:00' );
	$a = $r['open'][ $ref ];
	$c( 1 === ( $a['signals']['ventas'] ?? 0 ) && str_contains( $a['reason'], 'pedidos pagados' ), 'venta: el pedido pagado cuenta como venta, separada del interés' );
	$c( 0 === ( $a['signals']['personas'] ?? -1 ) && 0 === ( $a['signals']['interes'] ?? -1 ), 'una venta no se cuenta como persona ni como interés' );

	// 4. Demanda sin existencias: intento rechazado + personas con permiso.
	$stock( 0 );
	do_action( 'bsc_stock_allocation_failed', $product_id, '' );
	$people = 2;
	$r = $run( '2030-01-01 13:00' );
	$a = $r['open'][ $ref ];
	$c( 'demanda_sin_stock' === $a['kind'] && $incident === $a['incident'] && 3 === $a['severity'], 'agotado con demanda: motivo distinto, mismo incidente, escala' );
	$c( 2 === $a['signals']['personas'] && 1 === $a['signals']['intentos'] && str_contains( $a['reason'], 'persona(s) con permiso' ) && str_contains( $a['reason'], 'rechazados' ), 'distingue persona (contacto con permiso) e intento rechazado' );
	$json = wp_json_encode( get_option( BSC_STOCK_ALERTS_OPTION ) ) . wp_json_encode( get_option( BSC_STOCK_FAILED_OPTION ) );
	$c( ! str_contains( $json, 'example.invalid' ) && ! str_contains( $json, '"' . $order_id . '"' ) && ! str_contains( $json, 'order' ), 'sin datos identificables: ni correo ni pedido en las alertas' );
	$people = 0;
	$r = $run( '2030-01-01 13:30' );
	$c( 'demanda_sin_stock' === $r['open'][ $ref ]['kind'], 'intento rechazado basta para seguir como demanda' );

	// 5. Error de sincronización: lectura que falla.
	$boom = static function () { throw new RuntimeException( 'simulado' ); };
	add_filter( 'bsc_stock_alerts_inventory', $boom, 20 );
	$r = $run( '2030-01-02 08:00' );
	remove_filter( 'bsc_stock_alerts_inventory', $boom, 20 );
	$c( 'sync_error' === ( $r['open'][ BSC_STOCK_ALERTS_SYNC ]['kind'] ?? '' ) && 'Compras' === $r['open'][ BSC_STOCK_ALERTS_SYNC ]['owner'], 'error de sincronización: alerta propia con responsable' );
	$c( isset( $r['open'][ $ref ] ) && $incident === $r['open'][ $ref ]['incident'] && ! $r['closed'], 'sin dato fiable no se cierra la alerta del producto' );

	// 6. Reposición: cierra producto y sincronización.
	$stock( 20 );
	$r = $run( '2030-01-03 08:00' );
	$c( ! isset( $r['open'][ $ref ] ) && ! isset( $r['open'][ BSC_STOCK_ALERTS_SYNC ] ), 'reposición: sin alertas abiertas' );
	$c( $incident === ( $r['closed'][ $ref ]['incident'] ?? '' ) && '2030-01-03 08:00' === $r['closed'][ $ref ]['closed'] && isset( $r['closed'][ BSC_STOCK_ALERTS_SYNC ] ), 'cierre con fecha y mismo incidente' );

	// 7. Nueva caída: otro incidente.
	$stock( 1 );
	$r = $run( '2030-01-04 08:00' );
	$c( 'bajo_minimo' === ( $r['open'][ $ref ]['kind'] ?? '' ) && $incident !== $r['open'][ $ref ]['incident'], 'nueva caída tras recuperar: incidente nuevo' );

	// 8. Stock negativo: lo alerta OPS-01, no AUT-02 (sin duplicar).
	$stock( 20 );
	$run( '2030-01-05 08:00' );
	$health_before = function_exists( 'bsc_store_health_check_stock' ) ? (int) bsc_store_health_check_stock( array() )['count'] : -1;
	$stock( -1 );
	$r = $run( '2030-01-05 09:00' );
	$health_after = function_exists( 'bsc_store_health_check_stock' ) ? (int) bsc_store_health_check_stock( array() )['count'] : -1;
	$c( ! isset( $r['open'][ $ref ] ), 'stock negativo: AUT-02 no abre alerta propia' );
	$c( $health_after === $health_before + 1, 'stock negativo: Salud de la tienda (OPS-01) sí lo señala' );

	// Interfaz interna.
	$stock( 0 );
	$people = 1;
	$run( '2030-01-06 08:00' );
	ob_start(); bsc_reports_tab_alertas(); $html = ob_get_clean();
	$c( str_contains( $html, 'Interés · Personas · Ventas' ) && str_contains( $html, 'Producto sintético AUT-02' ) && str_contains( $html, 'bsc-store-health' ), 'pestaña muestra las tres señales y remite a Salud de la tienda' );
	$c( 0 === $GLOBALS['bsc_aut02_mail'], 'ningún correo enviado' );
} catch ( Throwable $e ) {
	$c( false, 'excepción: ' . $e->getMessage() );
} finally {
	if ( $order_id && ( $o = wc_get_order( $order_id ) ) ) {
		foreach ( wc_get_order_notes( array( "order_id" => $order_id ) ) as $note ) {
			wc_delete_order_note( $note->id );
		}
		$o->delete( true );
	}
	// Tareas en cola que WooCommerce haya dejado para el pedido sintético (importación de analítica, correos diferidos).
	global $wpdb;
	if ( $order_id && class_exists( 'ActionScheduler' ) ) {
		$pending = $wpdb->get_col( $wpdb->prepare( "SELECT action_id FROM {$wpdb->prefix}actionscheduler_actions WHERE status = 'pending' AND ( args LIKE %s OR args LIKE %s )", '%[' . $order_id . ',%', '%[' . $order_id . ']%' ) );
		foreach ( $pending as $action_id ) {
			ActionScheduler::store()->cancel_action( (int) $action_id );
		}
	}
	if ( $product_id && ( $pp = wc_get_product( $product_id ) ) ) {
		$pp->delete( true );
		wc_delete_product_transients( $product_id );
	}
	foreach ( $keys as $k ) { '__none__' === $saved[ $k ] ? delete_option( $k ) : update_option( $k, $saved[ $k ], false ); }
	if ( ! $cron_before ) {
		wp_clear_scheduled_hook( BSC_STOCK_ALERTS_HOOK );
	}
}
global $wpdb;
$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID IN (%d, %d)", $order_id, $product_id ) );
$queued = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE status = 'pending' AND ( args LIKE %s OR args LIKE %s )", '%[' . $order_id . ',%', '%[' . $order_id . ']%' ) );
$c( $order_id && $product_id && ! wc_get_order( $order_id ) && ! wc_get_product( $product_id ) && 0 === $left && 0 === $queued, 'limpieza: pedido, notas, tareas y producto borrados' );
$restored = true;
foreach ( $keys as $k ) { $restored = $restored && get_option( $k, '__none__' ) === $saved[ $k ]; }
$c( $restored && ( (bool) $cron_before === (bool) wp_next_scheduled( BSC_STOCK_ALERTS_HOOK ) ), 'limpieza: opciones y cron como estaban' );
echo "$ok pass, $bad fail" . PHP_EOL;
exit( $bad ? 1 : 0 );
