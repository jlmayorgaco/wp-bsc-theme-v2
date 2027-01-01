<?php
/**
 * OPS-01: alertas de «Salud de la tienda» con datos sintéticos.
 * Crea y borra sus propios pedidos y productos; restaura las opciones que toca.
 * Run: BSC_LOCAL_INTEGRATION=1 php tests/store-health-integration.php
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['bsc_mail']      = 0;
$GLOBALS['bsc_http']      = 0;
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]     = array( 'function' => static function () { ++$GLOBALS['bsc_mail']; return true; }, 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static function ( $pre ) { if ( false === $pre ) { ++$GLOBALS['bsc_http']; } return false === $pre ? new WP_Error( 'blocked', 'Local test only' ) : $pre; }, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][ PHP_INT_MAX ][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once get_template_directory() . '/admin/bsc-store-health-page.php';
if ( ! function_exists( 'bsc_enqueue_admin_ui_assets' ) ) {
	require_once get_template_directory() . '/admin/bsc-admin-ui.php';
}

$ok  = 0;
$bad = 0;
$c   = function ( $r, $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};

// Opciones que se restauran al final.
$option_keys = array( BSC_STORE_HEALTH_SNAPSHOT, BSC_STORE_HEALTH_BUCKETS, BSC_WOMPI_OPEN_BUCKETS, 'bsc_ops_check_master_enabled' );
foreach ( array_keys( bsc_store_health_components() ) as $id ) {
	$option_keys[] = 'bsc_ops_check_' . $id . '_enabled';
}
$saved = array();
foreach ( $option_keys as $key ) {
	$saved[ $key ] = get_option( $key, '__none__' );
}
$was_scheduled = (bool) wp_next_scheduled( BSC_STORE_HEALTH_HOOK );

// Para que la muestra no oculte los pedidos de prueba en una base con datos reales.
add_filter( 'bsc_store_health_config', static fn( $cfg ) => array_merge( $cfg, array( 'sample_limit' => 500, 'scan_limit' => 5000 ) ) );
$cfg = bsc_store_health_config();

$orders   = array();
$products = array();
$make_order = static function ( string $status, array $meta = array(), int $age_seconds = 0 ) use ( &$orders ): WC_Order {
	$order = wc_create_order();
	$order->set_payment_method( 'wompi' );
	$order->set_status( $status );
	if ( $age_seconds ) {
		$order->set_date_created( time() - $age_seconds );
	}
	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->save();
	$orders[] = $order->get_id();
	return $order;
};

try {
	// ---- Configuración editable ----
	$c( 180 === $cfg['pending_order_minutes'] && 15 === $cfg['cron_overdue_minutes'], 'umbrales por defecto vienen del archivo de configuración' );
	add_filter( 'bsc_store_health_config', $over = static fn( $v ) => array_merge( $v, array( 'pending_order_minutes' => 0, 'bogus' => -5 ) ), 99 );
	$cfg2 = bsc_store_health_config();
	$c( 1 === $cfg2['pending_order_minutes'] && 1 === $cfg2['bogus'], 'valores inválidos se normalizan a enteros positivos' );
	remove_filter( 'bsc_store_health_config', $over, 99 );

	// ---- Pagos Wompi sin pedido pagado ----
	$base   = bsc_store_health_check_wompi( $cfg );
	$orphan = $make_order( 'pending', array( '_bsc_wompi_approved_id' => '99-ops01-fixture' ) );
	$res    = bsc_store_health_check_wompi( $cfg );
	$c( 'critical' === $res['status'] && $res['count'] > $base['count'], 'pago aprobado con pedido sin pagar: alerta crítica' );
	$c( (bool) array_filter( $res['items'], static fn( $i ) => str_contains( $i, '#' . $orphan->get_id() ) ), 'la alerta nombra el pedido' );
	$orphan->set_status( 'processing' );
	$orphan->save();
	$res2 = bsc_store_health_check_wompi( $cfg );
	$c( ! array_filter( $res2['items'], static fn( $i ) => str_contains( $i, '#' . $orphan->get_id() . ':' ) ), 'al quedar pagado el pedido la alerta lo suelta' );
	$review = $make_order( 'processing', array( '_bsc_payment_review_required' => 'voided' ) );
	$res3   = bsc_store_health_check_wompi( $cfg );
	$c( (bool) array_filter( $res3['items'], static fn( $i ) => str_contains( $i, '#' . $review->get_id() ) ), 'conciliación en revisión aparece' );
	$old    = $make_order( 'pending', array( '_bsc_wompi_pending_id' => '99-ops01-pend', '_bsc_wompi_pending_at' => time() - 3 * DAY_IN_SECONDS ) );
	$res4   = bsc_store_health_check_wompi( $cfg );
	$c( (bool) array_filter( $res4['items'], static fn( $i ) => str_contains( $i, '#' . $old->get_id() ) ), 'PENDING sin resolver tras los reintentos aparece' );

	// ---- Pedidos detenidos ----
	$stuck_base = bsc_store_health_check_stuck_orders( $cfg );
	$stuck      = $make_order( 'pending', array(), 6 * HOUR_IN_SECONDS );
	$fresh      = $make_order( 'pending', array(), 5 * MINUTE_IN_SECONDS );
	$hold       = $make_order( 'on-hold', array(), 2 * DAY_IN_SECONDS );
	$res        = bsc_store_health_check_stuck_orders( $cfg );
	$c( $res['count'] === $stuck_base['count'] + 2, 'cuenta el pendiente y el en espera vencidos' );
	$joined = implode( ' ', $res['items'] );
	$c( str_contains( $joined, '#' . $stuck->get_id() . ':' ) && str_contains( $joined, '#' . $hold->get_id() . ':' ) && ! str_contains( $joined, '#' . $fresh->get_id() . ':' ), 'no marca el pedido reciente' );
	add_filter( 'bsc_store_health_config', $tight = static fn( $v ) => array_merge( $v, array( 'stuck_orders_critical' => 1 ) ), 99 );
	$c( 'critical' === bsc_store_health_check_stuck_orders( bsc_store_health_config() )['status'], 'el umbral crítico se ajusta por configuración' );
	remove_filter( 'bsc_store_health_config', $tight, 99 );

	// ---- Inventario ----
	$stock_base = bsc_store_health_check_stock( $cfg );
	$make_product = static function ( array $matrix, array $meta = array() ) use ( &$products ): int {
		$p = new WC_Product_Simple();
		$p->set_name( 'OPS01 inventario de prueba' );
		$p->set_status( 'publish' );
		$p->set_regular_price( '1000' );
		$id = $p->save();
		update_post_meta( $id, '_bsc_variant_matrix', wp_json_encode( $matrix ) );
		foreach ( $meta as $k => $v ) {
			update_post_meta( $id, $k, $v );
		}
		$products[] = $id;
		return $id;
	};
	$row = static fn( $b, $t, $en = true ) => array( 'key' => 'k' . $b . $t, 'color_name' => 'Rojo', 'size_name' => '', 'regular_price' => '1000', 'stock_bodega' => $b, 'stock_tienda' => $t, 'enabled' => $en );
	$neg = $make_product( array( $row( -2, 1 ) ), array( '_stock_bodega' => 0, '_stock_tienda' => 1, '_stock_status' => 'instock' ) );
	$res = bsc_store_health_check_stock( $cfg );
	$c( 'critical' === $res['status'] && (bool) array_filter( $res['items'], static fn( $i ) => str_contains( $i, '#' . $neg . ':' ) && str_contains( $i, 'negativo' ) ), 'stock negativo en una opción: crítico y nombra el producto' );
	$mismatch = $make_product( array( $row( 3, 2 ), $row( 1, 0, false ) ), array( '_stock_bodega' => 9, '_stock_tienda' => 2, '_stock_status' => 'instock' ) );
	$res      = bsc_store_health_check_stock( $cfg );
	$c( (bool) array_filter( $res['items'], static fn( $i ) => str_contains( $i, '#' . $mismatch . ':' ) && str_contains( $i, 'no coincide con la suma' ) ), 'matriz distinta del padre: inconsistente' );
	$status_bad = $make_product( array( $row( 0, 0 ) ), array( '_stock_bodega' => 0, '_stock_tienda' => 0, '_stock_status' => 'instock' ) );
	$res        = bsc_store_health_check_stock( $cfg );
	$c( (bool) array_filter( $res['items'], static fn( $i ) => str_contains( $i, '#' . $status_bad . ':' ) && str_contains( $i, 'disponibilidad' ) ), 'disponible sin stock en las opciones: inconsistente' );
	$good = $make_product( array( $row( 3, 2 ), $row( 1, 0, false ) ), array( '_stock_bodega' => 3, '_stock_tienda' => 2, '_stock_status' => 'instock' ) );
	$res  = bsc_store_health_check_stock( $cfg );
	$c( ! array_filter( $res['items'], static fn( $i ) => str_contains( $i, '#' . $good . ':' ) ), 'producto consistente no alerta (la opción deshabilitada no cuenta)' );
	$c( $res['count'] === $stock_base['count'] + 3, 'cuenta exactamente los tres productos con problema' );

	// ---- Tareas programadas ----
	$sched_base = bsc_store_health_check_scheduler( $cfg );
	// El resumen solo enumera los primeros cinco hooks. La base de ensayo puede tener tareas antiguas.
	$oldest = min( array_merge( array( time() - HOUR_IN_SECONDS ), array_keys( _get_cron_array() ) ) );
	wp_schedule_single_event( max( 1, $oldest - 1 ), 'bsc_ops01_fixture_hook' );
	$res = bsc_store_health_check_scheduler( $cfg );
	$c( $res['count'] === $sched_base['count'] + 1 && in_array( $res['status'], array( 'warning', 'critical' ), true ), 'evento de WP-Cron con más de 15 min de retraso' );
	$c( (bool) array_filter( $res['items'], static fn( $i ) => str_contains( $i, 'bsc_ops01_fixture_hook' ) ), 'nombra el hook vencido' );
	wp_clear_scheduled_hook( 'bsc_ops01_fixture_hook' );
	$c( bsc_store_health_check_scheduler( $cfg )['count'] === $sched_base['count'], 'al ejecutarse el evento la alerta baja' );
	if ( function_exists( 'as_schedule_single_action' ) && class_exists( 'ActionScheduler' ) && ActionScheduler::is_initialized() ) {
		$before = bsc_store_health_scheduler_count( array( 'status' => 'failed' ) );
		$id     = as_schedule_single_action( time() + DAY_IN_SECONDS, 'bsc_ops01_fixture_action', array(), 'bsc-ops01-test' );
		ActionScheduler::store()->mark_failure( $id );
		$after = bsc_store_health_scheduler_count( array( 'status' => 'failed' ) );
		$c( $after === $before + 1, 'Action Scheduler cuenta acciones fallidas' );
		$res = bsc_store_health_check_scheduler( $cfg );
		$c( $res['count'] >= $sched_base['count'] && in_array( $res['status'], array( 'warning', 'critical' ), true ), 'una acción fallida enciende la alerta de tareas' );
		ActionScheduler::store()->delete_action( $id );
	} else {
		$c( true, 'Action Scheduler no disponible: prueba omitida' );
	}

	// ---- Guía de envío incierta ----
	$ship_base = bsc_store_health_check_shipping( $cfg );
	$stale     = $make_order( 'processing' );
	bsc_shipment_add_event( $stale, 'guide_created', time() - 5 * DAY_IN_SECONDS );
	$recent = $make_order( 'processing' );
	bsc_shipment_add_event( $recent, 'guide_created', time() - HOUR_IN_SECONDS );
	$moving = $make_order( 'processing' );
	bsc_shipment_add_event( $moving, 'guide_created', time() - 6 * DAY_IN_SECONDS );
	bsc_shipment_add_event( $moving, 'in_transit', time() - HOUR_IN_SECONDS );
	$res = bsc_store_health_check_shipping( $cfg );
	$joined = implode( ' ', $res['items'] );
	$c( $res['count'] === $ship_base['count'] + 1 && str_contains( $joined, '#' . $stale->get_id() . ':' ), 'guía creada hace días sin movimiento: incierta' );
	$c( ! str_contains( $joined, '#' . $recent->get_id() . ':' ) && ! str_contains( $joined, '#' . $moving->get_id() . ':' ), 'guía reciente o en tránsito no alerta' );
	$overdue = $make_order( 'processing' );
	bsc_shipment_add_event( $overdue, 'novelty', time() - 3 * DAY_IN_SECONDS, array( 'case_type' => 'delay', 'due' => time() - DAY_IN_SECONDS ) );
	$res = bsc_store_health_check_shipping( $cfg );
	$c( str_contains( implode( ' ', $res['items'] ), '#' . $overdue->get_id() . ':' ), 'caso de novedad con plazo vencido: incierto' );

	// ---- Errores de checkout ----
	delete_option( BSC_STORE_HEALTH_BUCKETS );
	$errors = new WP_Error( 'billing_email_required', 'Falta el correo.' );
	for ( $i = 0; $i < 20; $i++ ) {
		bsc_store_health_record_checkout_error( array(), $errors );
	}
	bsc_store_health_record_checkout_error( array(), new WP_Error() );
	$buckets = get_option( BSC_STORE_HEALTH_BUCKETS );
	$c( 20 === ( $buckets[ gmdate( 'YmdH' ) ] ?? 0 ), 'cuenta solo validaciones con error, por hora' );
	$c( ! str_contains( wp_json_encode( $buckets ), 'correo' ), 'el conteo es agregado y no guarda textos ni datos' );
	$res = bsc_store_health_check_checkout_errors( $cfg );
	$c( 'warning' === $res['status'] && $res['count'] >= 20, 'pico de errores de validación: atención' );
	update_option( BSC_STORE_HEALTH_BUCKETS, array( gmdate( 'YmdH' ) => 45 ), false );
	$c( 'critical' === bsc_store_health_check_checkout_errors( $cfg )['status'], 'el doble del umbral es crítico' );
	update_option( BSC_STORE_HEALTH_BUCKETS, array( gmdate( 'YmdH', time() - 5 * HOUR_IN_SECONDS ) => 90 ), false );
	$c( 90 > bsc_store_health_check_checkout_errors( $cfg )['count'], 'errores fuera de la ventana no cuentan' );
	delete_option( BSC_STORE_HEALTH_BUCKETS );

	// ---- WEB-04: fallos al abrir Wompi (conteo agregado) ----
	delete_option( BSC_WOMPI_OPEN_BUCKETS );
	delete_option( 'bsc_ops_check_wompi_open_enabled' );
	bsc_store_health_record_wompi_open( 'load_error', 'mobile' );
	$c( false === get_option( BSC_WOMPI_OPEN_BUCKETS ), 'el conteo de Wompi empieza apagado y no guarda nada' );
	update_option( 'bsc_ops_check_wompi_open_enabled', 1, false );
	foreach ( array( 'load_error', 'load_error', 'timeout', 'check_status' ) as $reason ) {
		bsc_store_health_record_wompi_open( $reason, 'mobile' );
	}
	bsc_store_health_record_wompi_open( 'open_error', 'desktop' );
	bsc_store_health_record_wompi_open( 'cliente@example.invalid', 'mobile' );
	$res = bsc_store_health_check_wompi_open( $cfg );
	$c( 5 === $res['count'] && 'warning' === $res['status'] && str_contains( $res['summary'], '4 en móvil' ), 'cinco fallos en 24 h encienden atención y separan los de móvil' );
	$c( ! str_contains( wp_json_encode( get_option( BSC_WOMPI_OPEN_BUCKETS ) ), 'example' ), 'un motivo desconocido no se guarda' );
	$c( str_starts_with( $res['items'][0], 'El script de Wompi no cargó' ), 'el motivo más frecuente aparece primero' );
	update_option( BSC_WOMPI_OPEN_BUCKETS, array( gmdate( 'YmdH' ) => array( 'timeout|mobile' => 10 ), gmdate( 'YmdH', time() - 30 * HOUR_IN_SECONDS ) => array( 'timeout|mobile' => 50 ) ), false );
	$res = bsc_store_health_check_wompi_open( $cfg );
	$c( 'critical' === $res['status'] && 10 === $res['count'], 'diez fallos son críticos y los de fuera de la ventana no cuentan' );
	delete_option( BSC_WOMPI_OPEN_BUCKETS );
	$c( 'ok' === bsc_store_health_check_wompi_open( $cfg )['status'], 'sin fallos la alerta queda en orden' );

	// ---- Ejecución completa, aviso y sin envíos ----
	// El primer pago huérfano ya se regularizó. Crear otro sin depender de pedidos previos de la tienda.
	$make_order( 'pending', array( '_bsc_wompi_approved_id' => '99-ops01-snapshot' ) );
	$raised = array();
	add_action( 'bsc_store_health_new_alerts', $listener = static function ( $new ) use ( &$raised ) { $raised[] = array_keys( $new ); }, 10, 1 );
	delete_option( BSC_STORE_HEALTH_SNAPSHOT );
	delete_transient( BSC_STORE_HEALTH_LOCK );
	$snap = bsc_store_health_run( 'manual' );
	$c( count( $snap['checks'] ) === count( bsc_store_health_components() ) && 'critical' === $snap['overall'], 'la ejecución calcula todos los componentes y guarda el estado' );
	$c( $snap['generated_at'] === bsc_store_health_snapshot()['generated_at'] && 'manual' === $snap['source'], 'el estado guardado coincide' );
	$c( 1 === count( $raised ) && in_array( 'wompi_payment', $raised[0], true ) === ( 'critical' === $snap['checks']['wompi_payment']['status'] ), 'las alertas nuevas disparan la acción de notificación futura' );
	delete_transient( BSC_STORE_HEALTH_LOCK );
	bsc_store_health_run( 'cron' );
	$c( 1 === count( $raised ), 'una alerta que ya estaba encendida no se vuelve a anunciar' );
	remove_action( 'bsc_store_health_new_alerts', $listener, 10 );
	$c( 0 === $GLOBALS['bsc_mail'], 'no se envió ningún correo' );
	$c( 0 === $GLOBALS['bsc_http'], 'no hubo llamadas HTTP externas' );

	// Una alerta que falla no detiene a las demás.
	delete_transient( BSC_STORE_HEALTH_LOCK );
	add_filter( 'bsc_store_health_checks', $boom = static function ( $runners ) { $runners['stock'] = static function () { throw new RuntimeException( 'fallo simulado' ); }; return $runners; } );
	$snap = bsc_store_health_run( 'manual' );
	remove_filter( 'bsc_store_health_checks', $boom );
	$c( 'warning' === $snap['checks']['stock']['status'] && str_contains( $snap['checks']['stock']['summary'], 'No se pudo calcular' ), 'una alerta que falla se muestra como atención' );
	$c( 'ok' !== $snap['checks']['wompi_payment']['status'] || 'ok' !== $snap['checks']['stuck_orders']['status'], 'las demás alertas se calculan igual' );
	$c( false === get_transient( BSC_STORE_HEALTH_LOCK ), 'el candado de ejecución se libera' );

} finally {
	delete_transient( BSC_STORE_HEALTH_LOCK );
}

try {
	// ---- Interruptores por componente ----
	delete_transient( BSC_STORE_HEALTH_LOCK );
	update_option( 'bsc_ops_check_stock_enabled', 0, false );
	$snap = bsc_store_health_run( 'manual' );
	$c( 'disabled' === $snap['checks']['stock']['status'] && 'critical' === $snap['checks']['wompi_payment']['status'], 'un componente apagado no se calcula y los demás siguen' );
	update_option( 'bsc_ops_check_stock_enabled', 1, false );
	delete_transient( BSC_STORE_HEALTH_LOCK );

	// ---- Programación cada 15 minutos ----
	set_current_screen( 'dashboard' ); // La programación solo corre en administración o WP-Cron.
	wp_clear_scheduled_hook( BSC_STORE_HEALTH_HOOK );
	update_option( 'bsc_ops_check_master_enabled', 1, false );
	bsc_store_health_ensure_schedule();
	$c( false !== wp_next_scheduled( BSC_STORE_HEALTH_HOOK ) && 'bsc_fifteen_minutes' === wp_get_schedule( BSC_STORE_HEALTH_HOOK ), 'WP-Cron programa el recálculo' );
	$c( 900 === wp_get_schedules()['bsc_fifteen_minutes']['interval'], 'el intervalo es de 15 minutos' );
	update_option( BSC_STORE_HEALTH_SNAPSHOT, array( 'generated_at' => 123, 'overall' => 'ok', 'checks' => array() ), false );
	update_option( 'bsc_ops_check_master_enabled', 0, false );
	bsc_store_health_cron_run();
	bsc_store_health_ensure_schedule();
	$c( 123 === bsc_store_health_snapshot()['generated_at'] && false === wp_next_scheduled( BSC_STORE_HEALTH_HOOK ), 'con el módulo apagado no calcula y retira la programación' );
	set_current_screen( 'front' );
	update_option( 'bsc_ops_check_master_enabled', 1, false );

	// ---- Panel y aviso en BSC Admin ----
	$critical = array( 'wompi_payment' => bsc_store_health_result( 'wompi_payment', 'critical', 'Un pago sin pedido.', array( 'items' => array( 'Pedido #1: prueba.' ), 'url' => admin_url( 'admin.php?page=bsc-orders' ), 'action' => 'Ver pedidos' ) ) );
	update_option( BSC_STORE_HEALTH_SNAPSHOT, array( 'generated_at' => time(), 'source' => 'cron', 'overall' => 'critical', 'checks' => $critical ), false );
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	$c( ! empty( $admins ), 'hay un administrador local para probar la pantalla' );
	wp_set_current_user( 0 );
	ob_start(); bsc_store_health_admin_notice(); $c( '' === ob_get_clean(), 'sin sesión de administrador no se muestra el aviso' );
	wp_set_current_user( (int) $admins[0] );
	$_GET['page'] = 'bsc-orders';
	ob_start(); bsc_store_health_admin_notice(); $notice = ob_get_clean();
	$c( str_contains( $notice, 'notice-error' ) && str_contains( $notice, 'Pagos Wompi sin pedido pagado' ) && str_contains( $notice, 'bsc-store-health' ), 'el aviso crítico aparece en las pantallas BSC con enlace al panel' );
	$_GET['page'] = 'edit';
	ob_start(); bsc_store_health_admin_notice(); $c( '' === ob_get_clean(), 'el aviso no sale en pantallas ajenas a BSC' );
	$_GET['page'] = 'bsc-store-health';
	ob_start(); bsc_store_health_admin_notice(); $c( '' === ob_get_clean(), 'el panel no duplica el aviso' );
	update_option( BSC_STORE_HEALTH_SNAPSHOT, array( 'generated_at' => time(), 'overall' => 'ok', 'checks' => array( 'stock' => bsc_store_health_result( 'stock', 'ok', 'Bien.' ) ) ), false );
	$_GET['page'] = 'bsc-orders';
	ob_start(); bsc_store_health_admin_notice(); $c( '' === ob_get_clean(), 'sin alertas no hay aviso' );
	update_option( BSC_STORE_HEALTH_SNAPSHOT, array( 'generated_at' => time(), 'overall' => 'critical', 'checks' => $critical ), false );
	$_GET['page'] = 'bsc-store-health';
	ob_start(); bsc_store_health_render_page(); $html = ob_get_clean();
	$c( str_contains( $html, 'Salud de la tienda' ) && str_contains( $html, 'Recalcular ahora' ) && str_contains( $html, 'Un pago sin pedido.' ), 'el panel dibuja el estado y el botón de recalcular' );
	foreach ( bsc_store_health_components() as $label ) {
		$c( str_contains( $html, esc_html( $label ) ), 'el panel lista: ' . $label );
	}
	$c( str_contains( $html, 'name="bsc_ops_check[master]"' ) && str_contains( $html, 'name="bsc_ops_check[stock]"' ), 'el panel muestra los interruptores por componente' );
	$c( str_contains( $html, 'Caché de monedas de Wompi' ) && str_contains( $html, 'Recuperación de carritos' ) && str_contains( $html, 'bsc_store_health_nonce' ), 'el panel lista los interruptores existentes y usa nonce' );
	$c( ! preg_match( '/\sstyle=/i', $html ), 'el panel no usa estilos en línea' );
	$c( ! str_contains( $html, 'bsc-chat' ) && ! str_contains( strtolower( $html ), 'chat bsc' ), 'el panel no incluye partes del Chat BSC' );
	update_option( BSC_STORE_HEALTH_SNAPSHOT, array( 'generated_at' => time() - HOUR_IN_SECONDS, 'overall' => 'ok', 'checks' => array() ), false );
	ob_start(); bsc_store_health_render_page(); $c( str_contains( ob_get_clean(), 'más de 45 minutos' ), 'avisa cuando el último cálculo está desactualizado' );
	wp_set_current_user( 0 );
	unset( $_GET['page'] );
} finally {
	foreach ( $orders as $id ) {
		$order = wc_get_order( $id );
		if ( $order ) {
			$order->delete( true );
		}
	}
	foreach ( $products as $id ) {
		wp_delete_post( $id, true );
	}
	wp_clear_scheduled_hook( 'bsc_ops01_fixture_hook' );
	delete_transient( BSC_STORE_HEALTH_LOCK );
	foreach ( $saved as $key => $value ) {
		'__none__' === $value ? delete_option( $key ) : update_option( $key, $value, false );
	}
	wp_clear_scheduled_hook( BSC_STORE_HEALTH_HOOK );
	if ( $was_scheduled ) {
		wp_schedule_event( time() + 900, 'bsc_fifteen_minutes', BSC_STORE_HEALTH_HOOK );
	}
}
echo "$ok pass, $bad fail" . PHP_EOL;
exit( $bad ? 1 : 0 );
