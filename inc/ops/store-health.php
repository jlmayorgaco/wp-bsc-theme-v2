<?php
/**
 * OPS-01: alertas operativas de «Salud de la tienda».
 *
 * Solo lectura sobre pedidos, inventario y tareas. Se recalculan con WP-Cron cada 15 minutos
 * y a demanda desde el panel. Las alertas se ven en BSC Admin; este módulo no envía correos
 * ni mensajes. El filtro/acción `bsc_store_health_new_alerts` queda para una notificación futura.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

const BSC_STORE_HEALTH_SNAPSHOT = 'bsc_store_health_snapshot';
const BSC_STORE_HEALTH_BUCKETS  = 'bsc_checkout_error_buckets';
const BSC_STORE_HEALTH_HOOK     = 'bsc_store_health_refresh';
const BSC_STORE_HEALTH_LOCK     = 'bsc_store_health_running';
const BSC_WOMPI_OPEN_BUCKETS     = 'bsc_wompi_open_failure_buckets';

add_filter( 'cron_schedules', 'bsc_store_health_cron_schedules' );
add_action( BSC_STORE_HEALTH_HOOK, 'bsc_store_health_cron_run' );
add_action( 'init', 'bsc_store_health_ensure_schedule', 20 );
add_action( 'woocommerce_after_checkout_validation', 'bsc_store_health_record_checkout_error', 20, 2 );

/** Intervalo de 15 minutos para el recálculo. */
function bsc_store_health_cron_schedules( $schedules ) {
	$schedules                      = is_array( $schedules ) ? $schedules : array();
	$schedules['bsc_fifteen_minutes'] = array(
		'interval' => 15 * MINUTE_IN_SECONDS,
		'display'  => 'Cada 15 minutos (BSC)',
	);
	return $schedules;
}

function bsc_store_health_ensure_schedule(): void {
	// Solo en administración o en WP-Cron: el front público no paga lecturas de opciones.
	if ( ! is_admin() && ! wp_doing_cron() ) {
		return;
	}
	if ( ! bsc_store_health_component_enabled( 'master' ) ) {
		if ( wp_next_scheduled( BSC_STORE_HEALTH_HOOK ) ) {
			wp_clear_scheduled_hook( BSC_STORE_HEALTH_HOOK );
		}
		return;
	}
	if ( ! wp_next_scheduled( BSC_STORE_HEALTH_HOOK ) ) {
		wp_schedule_event( time() + MINUTE_IN_SECONDS, 'bsc_fifteen_minutes', BSC_STORE_HEALTH_HOOK );
	}
}

function bsc_store_health_cron_run(): void {
	if ( bsc_store_health_component_enabled( 'master' ) ) {
		bsc_store_health_run( 'cron' );
	}
}

/** Umbrales: archivo editable, filtro opcional, enteros positivos. */
function bsc_store_health_config(): array {
	$file   = __DIR__ . '/store-health-config.php';
	$config = is_readable( $file ) ? require $file : array();
	$config = apply_filters( 'bsc_store_health_config', is_array( $config ) ? $config : array() );
	$clean  = array();
	foreach ( (array) $config as $key => $value ) {
		$clean[ sanitize_key( (string) $key ) ] = max( 1, (int) $value );
	}
	return $clean;
}

function bsc_store_health_cfg( array $config, string $key, int $fallback ): int {
	return isset( $config[ $key ] ) ? (int) $config[ $key ] : $fallback;
}

/** Componentes con interruptor propio. `master` apaga todo el módulo. */
function bsc_store_health_components(): array {
	return array(
		'wompi_payment'  => 'Pagos Wompi sin pedido pagado',
		'stuck_orders'   => 'Pedidos detenidos',
		'stock'          => 'Inventario negativo o inconsistente',
		'scheduler'      => 'Tareas programadas vencidas o fallidas',
		'shipping_guide' => 'Guía de envío incierta',
		'checkout_errors' => 'Errores de checkout',
		'measurement_gap' => 'Compras sin medir o duplicadas en GA4 y Meta',
		'wompi_open'     => 'Wompi no abrió en el pago',
	);
}

function bsc_store_health_component_enabled( string $id ): bool {
	// WEB-04: el conteo de fallos al abrir Wompi empieza apagado hasta que el negocio lo active.
	return 1 === (int) get_option( 'bsc_ops_check_' . sanitize_key( $id ) . '_enabled', 'wompi_open' === $id ? 0 : 1 );
}

/* ---------- Conteo agregado de errores de checkout (sin datos personales) ---------- */

function bsc_store_health_record_checkout_error( $data, $errors ): void {
	if ( ! $errors instanceof WP_Error || ! $errors->has_errors() || ! bsc_store_health_component_enabled( 'checkout_errors' ) ) {
		return;
	}
	$buckets = get_option( BSC_STORE_HEALTH_BUCKETS, array() );
	$buckets = is_array( $buckets ) ? $buckets : array();
	$key     = gmdate( 'YmdH' );
	$buckets[ $key ] = (int) ( $buckets[ $key ] ?? 0 ) + 1;
	krsort( $buckets );
	update_option( BSC_STORE_HEALTH_BUCKETS, array_slice( $buckets, 0, 48, true ), false );
}

/* ---------- WEB-04: conteo agregado de fallos al abrir Wompi (sin datos personales) ---------- */

function bsc_wompi_open_failure_labels(): array {
	return array(
		'timeout'        => 'Wompi tardó demasiado en cargar',
		'load_error'     => 'El script de Wompi no cargó (bloqueado o sin conexión)',
		'unavailable'    => 'Wompi cargó sin el widget de pago',
		'open_error'     => 'El widget no abrió (error o ventana bloqueada)',
		'check_status'   => 'Wompi no respondió y se ofreció consultar el estado',
		'return_unknown' => 'La vuelta de Wompi llegó sin estado verificable',
	);
}

/** Guarda solo motivo, tipo de dispositivo y hora. Nunca pedido, cliente, IP ni respuesta del proveedor. */
function bsc_store_health_record_wompi_open( string $reason, string $device ): void {
	if ( ! isset( bsc_wompi_open_failure_labels()[ $reason ] ) || ! bsc_store_health_component_enabled( 'wompi_open' ) ) {
		return;
	}
	$key = $reason . '|' . ( 'mobile' === $device ? 'mobile' : 'desktop' );
	$write = static function () use ( $key ) {
		$buckets = get_option( BSC_WOMPI_OPEN_BUCKETS, array() );
		$buckets = is_array( $buckets ) ? $buckets : array();
		$hour    = gmdate( 'YmdH' );
		$row     = is_array( $buckets[ $hour ] ?? null ) ? $buckets[ $hour ] : array();
		$row[ $key ] = (int) ( $row[ $key ] ?? 0 ) + 1;
		$buckets[ $hour ] = $row;
		krsort( $buckets );
		update_option( BSC_WOMPI_OPEN_BUCKETS, array_slice( $buckets, 0, 48, true ), false );
	};
	class_exists( 'BSC_DB_Lock' ) ? BSC_DB_Lock::run( 'wompi-open-count', $write, 1 ) : $write();
}

/* ---------- Utilidades ---------- */

function bsc_store_health_result( string $id, string $status, string $summary, array $extra = array() ): array {
	$titles = bsc_store_health_components();
	return array_merge(
		array(
			'id'      => $id,
			'title'   => $titles[ $id ] ?? $id,
			'status'  => $status,
			'count'   => 0,
			'summary' => $summary,
			'items'   => array(),
			'url'     => '',
			'action'  => '',
		),
		$extra
	);
}

function bsc_store_health_scheduler_count( array $args ): ?int {
	try {
		if ( ! class_exists( 'ActionScheduler' ) || ! ActionScheduler::is_initialized() ) {
			return null;
		}
		$count = ActionScheduler::store()->query_actions( $args, 'count' );
		return is_numeric( $count ) ? (int) $count : null;
	} catch ( Throwable $error ) {
		return null;
	}
}

/** Pedidos por consulta; devuelve ids y total sin cargar datos de clientes. */
function bsc_store_health_orders( array $args, int $limit ): array {
	$result = wc_get_orders(
		array_merge(
			array(
				'limit'    => $limit,
				'paginate' => true,
				'return'   => 'ids',
				'orderby'  => 'date',
				'order'    => 'ASC',
			),
			$args
		)
	);
	if ( is_object( $result ) && isset( $result->orders ) ) {
		return array( array_map( 'intval', (array) $result->orders ), (int) $result->total );
	}
	return array( array(), 0 );
}

/* ---------- Comprobaciones ---------- */

function bsc_store_health_check_wompi( array $cfg ): array {
	$limit = bsc_store_health_cfg( $cfg, 'sample_limit', 10 );
	$items = array();

	// Aprobado en Wompi (id verificado por el servidor) pero el pedido no quedó pagado.
	list( $orphan_ids, $orphans ) = bsc_store_health_orders(
		array(
			'status'     => array( 'pending', 'failed', 'cancelled', 'on-hold' ),
			'meta_query' => array( array( 'key' => '_bsc_wompi_approved_id', 'compare' => 'EXISTS' ) ),
		),
		$limit
	);
	foreach ( $orphan_ids as $id ) {
		$items[] = sprintf( 'Pedido #%d: Wompi aprobó el pago y el pedido no está pagado.', $id );
	}

	// Conciliación que pide revisión humana (varias aprobaciones o anulación).
	list( $review_ids, $review ) = bsc_store_health_orders(
		array( 'status' => 'any', 'meta_query' => array( array( 'key' => '_bsc_payment_review_required', 'compare' => 'EXISTS' ) ) ),
		$limit
	);
	foreach ( $review_ids as $id ) {
		$items[] = sprintf( 'Pedido #%d: la conciliación pide revisión.', $id );
	}

	// PENDING de banco que superó todos los reintentos de conciliación.
	$window    = defined( 'BSC_WOMPI_RETRY_DELAYS' ) ? array_sum( BSC_WOMPI_RETRY_DELAYS ) : DAY_IN_SECONDS;
	list( $stale_ids, $stale ) = bsc_store_health_orders(
		array(
			'status'     => 'pending',
			'meta_query' => array( array( 'key' => '_bsc_wompi_pending_at', 'value' => time() - $window, 'compare' => '<', 'type' => 'NUMERIC' ) ),
		),
		$limit
	);
	foreach ( $stale_ids as $id ) {
		$items[] = sprintf( 'Pedido #%d: cobro PENDING sin resolver tras agotar los reintentos.', $id );
	}

	$failed_retries = bsc_store_health_scheduler_count(
		array(
			'hook'             => 'bsc_wompi_retry_transaction',
			'status'           => 'failed',
			'modified'         => new DateTime( '@' . ( time() - bsc_store_health_cfg( $cfg, 'failed_actions_window_h', 24 ) * HOUR_IN_SECONDS ) ),
			'modified_compare' => '>=',
		)
	);
	if ( $failed_retries ) {
		$items[] = sprintf( '%d reintentos de conciliación fallaron.', $failed_retries );
	}

	$total  = $orphans + $review + $stale + (int) $failed_retries;
	$status = $orphans > 0 ? 'critical' : ( $total > 0 ? 'warning' : 'ok' );
	$text   = 0 === $total
		? 'Todos los pagos aprobados tienen su pedido pagado.'
		: sprintf( '%d sin pedido pagado, %d en revisión, %d PENDING agotados, %d reintentos fallidos.', $orphans, $review, $stale, (int) $failed_retries );

	return bsc_store_health_result( 'wompi_payment', $status, $text, array( 'count' => $total, 'items' => array_slice( $items, 0, $limit ), 'url' => admin_url( 'admin.php?page=bsc-orders' ), 'action' => 'Ver pedidos' ) );
}

function bsc_store_health_check_stuck_orders( array $cfg ): array {
	$limit    = bsc_store_health_cfg( $cfg, 'sample_limit', 10 );
	$now      = time();
	$pending  = bsc_store_health_orders( array( 'status' => 'pending', 'date_created' => '<' . ( $now - bsc_store_health_cfg( $cfg, 'pending_order_minutes', 180 ) * MINUTE_IN_SECONDS ) ), $limit );
	$on_hold  = bsc_store_health_orders( array( 'status' => 'on-hold', 'date_created' => '<' . ( $now - bsc_store_health_cfg( $cfg, 'on_hold_order_minutes', 720 ) * MINUTE_IN_SECONDS ) ), $limit );
	$total    = $pending[1] + $on_hold[1];
	$items    = array();
	foreach ( $pending[0] as $id ) {
		$items[] = sprintf( 'Pedido #%d: pendiente de pago más de %d min.', $id, bsc_store_health_cfg( $cfg, 'pending_order_minutes', 180 ) );
	}
	foreach ( $on_hold[0] as $id ) {
		$items[] = sprintf( 'Pedido #%d: en espera más de %d min.', $id, bsc_store_health_cfg( $cfg, 'on_hold_order_minutes', 720 ) );
	}
	$status = 0 === $total ? 'ok' : ( $total >= bsc_store_health_cfg( $cfg, 'stuck_orders_critical', 10 ) ? 'critical' : 'warning' );
	$text   = 0 === $total ? 'Sin pedidos detenidos.' : sprintf( '%d pendientes y %d en espera superan el plazo.', $pending[1], $on_hold[1] );
	return bsc_store_health_result( 'stuck_orders', $status, $text, array( 'count' => $total, 'items' => array_slice( $items, 0, $limit ), 'url' => admin_url( 'admin.php?page=bsc-orders' ), 'action' => 'Ver pedidos' ) );
}

/** Lee la matriz de opciones tal como está guardada, sin recortar negativos. */
function bsc_store_health_raw_matrix( int $product_id ): array {
	$raw = get_post_meta( $product_id, '_bsc_variant_matrix', true );
	if ( is_string( $raw ) && '' !== $raw ) {
		$decoded = json_decode( $raw, true );
		$raw     = is_array( $decoded ) ? $decoded : array();
	}
	return is_array( $raw ) ? $raw : array();
}

/** Motivos de inconsistencia de un producto con matriz de opciones frente a su padre. */
function bsc_store_health_product_stock_issues( int $product_id ): array {
	$issues = array();
	$matrix = bsc_store_health_raw_matrix( $product_id );
	$bodega = 0;
	$tienda = 0;
	foreach ( $matrix as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$b = (int) ( $row['stock_bodega'] ?? 0 );
		$t = (int) ( $row['stock_tienda'] ?? 0 );
		if ( $b < 0 || $t < 0 ) {
			$issues['negative'] = 'stock negativo en una opción';
		}
		$enabled = ! array_key_exists( 'enabled', $row ) || filter_var( $row['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) !== false;
		if ( $enabled ) {
			$bodega += max( 0, $b );
			$tienda += max( 0, $t );
		}
	}
	if ( ! $matrix ) {
		return $issues;
	}
	foreach ( array( '_stock_bodega' => $bodega, '_stock_tienda' => $tienda ) as $meta => $expected ) {
		if ( metadata_exists( 'post', $product_id, $meta ) && (int) get_post_meta( $product_id, $meta, true ) !== $expected ) {
			$issues[ $meta ] = 'el stock del producto no coincide con la suma de sus opciones';
		}
	}
	$status = (string) get_post_meta( $product_id, '_stock_status', true );
	if ( in_array( $status, array( 'instock', 'outofstock' ), true ) && ( ( $bodega + $tienda ) > 0 ) !== ( 'instock' === $status ) ) {
		$issues['status'] = 'el estado de disponibilidad no coincide con el stock de las opciones';
	}
	return $issues;
}

function bsc_store_health_check_stock( array $cfg ): array {
	global $wpdb;
	$scan   = bsc_store_health_cfg( $cfg, 'scan_limit', 2000 );
	$limit  = bsc_store_health_cfg( $cfg, 'sample_limit', 10 );
	$flagged = array();

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lectura agregada de solo ids.
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status = %s AND p.post_type = %s ORDER BY m.post_id ASC LIMIT %d", '_bsc_variant_matrix', 'publish', 'product', $scan ) );
	foreach ( (array) $ids as $id ) {
		$issues = bsc_store_health_product_stock_issues( (int) $id );
		if ( $issues ) {
			$flagged[ (int) $id ] = array_values( $issues );
		}
	}
	// Stock nativo de WooCommerce por debajo de cero con gestión activa.
	$negative = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT s.post_id FROM {$wpdb->postmeta} s INNER JOIN {$wpdb->postmeta} g ON g.post_id = s.post_id AND g.meta_key = '_manage_stock' AND g.meta_value = 'yes' INNER JOIN {$wpdb->posts} p ON p.ID = s.post_id WHERE s.meta_key = '_stock' AND CAST(s.meta_value AS SIGNED) < 0 AND p.post_status = %s AND p.post_type IN ('product','product_variation') LIMIT %d", 'publish', $scan ) );
	// phpcs:enable
	foreach ( (array) $negative as $id ) {
		$flagged[ (int) $id ][] = 'stock de WooCommerce por debajo de cero';
	}

	$items = array();
	foreach ( array_slice( $flagged, 0, $limit, true ) as $id => $reasons ) {
		$items[] = sprintf( 'Producto #%d: %s.', $id, implode( '; ', array_unique( $reasons ) ) );
	}
	$count  = count( $flagged );
	$status = 0 === $count ? 'ok' : 'warning';
	foreach ( $flagged as $reasons ) {
		if ( in_array( 'stock negativo en una opción', $reasons, true ) || in_array( 'stock de WooCommerce por debajo de cero', $reasons, true ) ) {
			$status = 'critical';
			break;
		}
	}
	return bsc_store_health_result( 'stock', $status, 0 === $count ? 'El stock de las opciones coincide con el del producto.' : sprintf( '%d productos con stock negativo o inconsistente.', $count ), array( 'count' => $count, 'items' => $items, 'url' => admin_url( 'admin.php?page=bsc-products' ), 'action' => 'Ver productos' ) );
}

function bsc_store_health_check_scheduler( array $cfg ): array {
	$now     = time();
	$minutes = bsc_store_health_cfg( $cfg, 'cron_overdue_minutes', 15 );
	$cutoff  = $now - $minutes * MINUTE_IN_SECONDS;
	$items   = array();

	$overdue = 0;
	$hooks   = array();
	$crons   = _get_cron_array();
	foreach ( is_array( $crons ) ? $crons : array() as $timestamp => $events ) {
		if ( (int) $timestamp > $cutoff ) {
			break;
		}
		foreach ( (array) $events as $hook => $jobs ) {
			$overdue += count( (array) $jobs );
			$hooks[ sanitize_key( (string) $hook ) ] = true;
		}
	}
	if ( $overdue ) {
		$items[] = sprintf( '%d eventos de WP-Cron con más de %d min de retraso (%s).', $overdue, $minutes, implode( ', ', array_slice( array_keys( $hooks ), 0, 5 ) ) );
	}

	$failed  = bsc_store_health_scheduler_count(
		array(
			'status'           => 'failed',
			'modified'         => new DateTime( '@' . ( $now - bsc_store_health_cfg( $cfg, 'failed_actions_window_h', 24 ) * HOUR_IN_SECONDS ) ),
			'modified_compare' => '>=',
		)
	);
	$pending = bsc_store_health_scheduler_count( array( 'status' => 'pending', 'date' => new DateTime( '@' . $cutoff ), 'date_compare' => '<=' ) );
	if ( $failed ) {
		$items[] = sprintf( '%d acciones fallidas de Action Scheduler en %d h.', $failed, bsc_store_health_cfg( $cfg, 'failed_actions_window_h', 24 ) );
	}
	if ( $pending ) {
		$items[] = sprintf( '%d acciones pendientes con más de %d min de retraso.', $pending, $minutes );
	}

	$failed_n  = (int) $failed;
	$late_n    = $overdue + (int) $pending;
	$critical  = $failed_n >= bsc_store_health_cfg( $cfg, 'failed_actions_critical', 10 ) || $late_n >= bsc_store_health_cfg( $cfg, 'overdue_events_critical', 20 );
	$warning   = $failed_n >= bsc_store_health_cfg( $cfg, 'failed_actions_warning', 1 ) || $late_n > 0;
	$status    = $critical ? 'critical' : ( $warning ? 'warning' : 'ok' );
	$unknown   = null === $failed ? ' Action Scheduler no respondió; solo se revisó WP-Cron.' : '';
	$text      = 'ok' === $status ? 'Las tareas corren al día.' . $unknown : sprintf( '%d vencidas y %d fallidas.', $late_n, $failed_n ) . $unknown;
	return bsc_store_health_result( 'scheduler', $status, $text, array( 'count' => $late_n + $failed_n, 'items' => $items, 'url' => admin_url( 'admin.php?page=wc-status&tab=action-scheduler' ), 'action' => 'Ver tareas' ) );
}

function bsc_store_health_check_shipping( array $cfg ): array {
	if ( ! function_exists( 'bsc_shipment_current_state' ) ) {
		return bsc_store_health_result( 'shipping_guide', 'unavailable', 'El seguimiento de envíos no está disponible.' );
	}
	$limit = bsc_store_health_cfg( $cfg, 'sample_limit', 10 );
	$hours = bsc_store_health_cfg( $cfg, 'shipping_guide_hours', 72 );
	$now   = time();
	list( $ids ) = bsc_store_health_orders(
		array(
			'status'     => 'any',
			'meta_query' => array( array( 'key' => BSC_SHIPMENT_STATE_META, 'value' => array( 'guide_created', 'novelty' ), 'compare' => 'IN' ) ),
		),
		bsc_store_health_cfg( $cfg, 'scan_limit', 2000 )
	);
	$items = array();
	$count = 0;
	foreach ( $ids as $id ) {
		$order = wc_get_order( $id );
		if ( ! $order instanceof WC_Order ) {
			continue;
		}
		$reason = '';
		foreach ( bsc_shipment_get_cases( $order ) as $case ) {
			if ( 'open' === ( $case['status'] ?? '' ) && (int) ( $case['due'] ?? 0 ) > 0 && (int) $case['due'] < $now ) {
				$reason = 'caso de envío con plazo vencido';
				break;
			}
		}
		if ( '' === $reason && 'guide_created' === bsc_shipment_current_state( $order ) ) {
			$last = 0;
			foreach ( bsc_shipment_get_events( $order ) as $event ) {
				$last = max( $last, (int) ( $event['occurred_at'] ?? 0 ) );
			}
			if ( $last > 0 && $last < $now - $hours * HOUR_IN_SECONDS ) {
				$reason = sprintf( 'guía creada hace más de %d h sin movimiento', $hours );
			}
		}
		if ( '' !== $reason ) {
			++$count;
			if ( count( $items ) < $limit ) {
				$items[] = sprintf( 'Pedido #%d: %s.', $id, $reason );
			}
		}
	}
	return bsc_store_health_result( 'shipping_guide', 0 === $count ? 'ok' : 'warning', 0 === $count ? 'Sin guías inciertas.' : sprintf( '%d envíos con estado incierto.', $count ), array( 'count' => $count, 'items' => $items, 'url' => admin_url( 'admin.php?page=bsc-orders' ), 'action' => 'Ver pedidos' ) );
}

function bsc_store_health_check_checkout_errors( array $cfg ): array {
	$window  = bsc_store_health_cfg( $cfg, 'checkout_error_window_min', 60 );
	$buckets = get_option( BSC_STORE_HEALTH_BUCKETS, array() );
	$hours   = max( 1, (int) ceil( $window / 60 ) );
	$errors  = 0;
	for ( $i = 0; $i < $hours; $i++ ) {
		$errors += (int) ( ( is_array( $buckets ) ? $buckets : array() )[ gmdate( 'YmdH', time() - $i * HOUR_IN_SECONDS ) ] ?? 0 );
	}
	list( , $failed ) = bsc_store_health_orders( array( 'status' => 'failed', 'date_modified' => '>' . ( time() - $window * MINUTE_IN_SECONDS ) ), 1 );
	$spike  = bsc_store_health_cfg( $cfg, 'checkout_error_spike', 20 );
	$fspike = bsc_store_health_cfg( $cfg, 'checkout_failed_orders', 5 );
	$status = ( $errors >= 2 * $spike || $failed >= 2 * $fspike ) ? 'critical' : ( ( $errors >= $spike || $failed >= $fspike ) ? 'warning' : 'ok' );
	$items  = array();
	if ( $errors ) {
		$items[] = sprintf( '%d errores de validación en el checkout (umbral %d).', $errors, $spike );
	}
	if ( $failed ) {
		$items[] = sprintf( '%d pedidos fallidos en la ventana (umbral %d).', $failed, $fspike );
	}
	return bsc_store_health_result( 'checkout_errors', $status, 'ok' === $status ? 'Sin pico de errores en el checkout.' : 'Hay un pico de errores en el checkout.', array( 'count' => $errors + $failed, 'items' => $items, 'url' => admin_url( 'admin.php?page=bsc-monitoring' ), 'action' => 'Ver monitoreo' ) );
}

/* ---------- Ejecución y estado ---------- */

function bsc_store_health_check_wompi_open( array $cfg ): array {
	$hours    = min( 48, bsc_store_health_cfg( $cfg, 'wompi_open_window_h', 24 ) );
	$buckets  = get_option( BSC_WOMPI_OPEN_BUCKETS, array() );
	$buckets  = is_array( $buckets ) ? $buckets : array();
	$labels   = bsc_wompi_open_failure_labels();
	$reasons  = array();
	$total    = 0;
	$mobile   = 0;
	for ( $i = 0; $i < $hours; $i++ ) {
		$row = $buckets[ gmdate( 'YmdH', time() - $i * HOUR_IN_SECONDS ) ] ?? array();
		foreach ( is_array( $row ) ? $row : array() as $key => $count ) {
			list( $reason, $device ) = array_pad( explode( '|', (string) $key, 2 ), 2, '' );
			if ( ! isset( $labels[ $reason ] ) ) {
				continue;
			}
			$reasons[ $reason ] = ( $reasons[ $reason ] ?? 0 ) + (int) $count;
			$total  += (int) $count;
			$mobile += 'mobile' === $device ? (int) $count : 0;
		}
	}
	$warning  = bsc_store_health_cfg( $cfg, 'wompi_open_warning', 3 );
	$critical = bsc_store_health_cfg( $cfg, 'wompi_open_critical', 10 );
	$status   = $total >= $critical ? 'critical' : ( $total >= $warning ? 'warning' : 'ok' );
	arsort( $reasons );
	$items = array();
	foreach ( $reasons as $reason => $count ) {
		$items[] = sprintf( '%s: %d', $labels[ $reason ], $count );
	}
	$text = 0 === $total
		? sprintf( 'Sin fallos al abrir Wompi en %d h.', $hours )
		: sprintf( '%d fallos al abrir Wompi en %d h (%d en móvil).', $total, $hours, $mobile );
	return bsc_store_health_result( 'wompi_open', $status, $text, array( 'count' => $total, 'items' => $items, 'url' => admin_url( 'admin.php?page=bsc-orders' ), 'action' => 'Ver pedidos' ) );
}

function bsc_store_health_status_severity( string $status ): int {
	return array( 'critical' => 3, 'warning' => 2, 'ok' => 1 )[ $status ] ?? 0;
}

/**
 * Calcula todas las alertas activas y guarda la foto del estado.
 *
 * @param string $source `cron` o `manual`.
 */
function bsc_store_health_run( string $source = 'manual' ): array {
	if ( get_transient( BSC_STORE_HEALTH_LOCK ) ) {
		return bsc_store_health_snapshot();
	}
	set_transient( BSC_STORE_HEALTH_LOCK, 1, 2 * MINUTE_IN_SECONDS );
	try {
		$cfg      = bsc_store_health_config();
		$previous = bsc_store_health_snapshot();
		$runners  = array(
			'wompi_payment'   => 'bsc_store_health_check_wompi',
			'stuck_orders'    => 'bsc_store_health_check_stuck_orders',
			'stock'           => 'bsc_store_health_check_stock',
			'scheduler'       => 'bsc_store_health_check_scheduler',
			'shipping_guide'  => 'bsc_store_health_check_shipping',
			'checkout_errors' => 'bsc_store_health_check_checkout_errors',
			'measurement_gap' => 'bsc_measurement_gap_health_check',
			'wompi_open'      => 'bsc_store_health_check_wompi_open',
		);
			$runners  = (array) apply_filters( 'bsc_store_health_checks', $runners );
		$checks   = array();
		foreach ( $runners as $id => $callback ) {
			if ( ! bsc_store_health_component_enabled( $id ) ) {
				$checks[ $id ] = bsc_store_health_result( $id, 'disabled', 'Alerta desactivada.' );
				continue;
			}
			try {
				$checks[ $id ] = ! class_exists( 'WooCommerce' ) && 'scheduler' !== $id
					? bsc_store_health_result( $id, 'unavailable', 'WooCommerce no está activo.' )
					: $callback( $cfg );
			} catch ( Throwable $error ) {
				// Un fallo de lectura se muestra como alerta propia; no detiene a las demás ni a la tienda.
				$checks[ $id ] = bsc_store_health_result( $id, 'warning', 'No se pudo calcular esta alerta.', array( 'items' => array( get_class( $error ) ) ) );
			}
		}

		$worst = 'ok';
		foreach ( $checks as $check ) {
			if ( bsc_store_health_status_severity( $check['status'] ) > bsc_store_health_status_severity( $worst ) ) {
				$worst = $check['status'];
			}
		}
		$snapshot = array( 'generated_at' => time(), 'source' => 'cron' === $source ? 'cron' : 'manual', 'overall' => $worst, 'checks' => $checks );
		update_option( BSC_STORE_HEALTH_SNAPSHOT, $snapshot, false );

		$was = array();
		foreach ( (array) ( $previous['checks'] ?? array() ) as $id => $check ) {
			if ( in_array( $check['status'] ?? '', array( 'warning', 'critical' ), true ) ) {
				$was[ $id ] = true;
			}
		}
		$new = array();
		foreach ( $checks as $id => $check ) {
			if ( in_array( $check['status'], array( 'warning', 'critical' ), true ) && ! isset( $was[ $id ] ) ) {
				$new[ $id ] = $check;
			}
		}
		if ( $new ) {
			/**
			 * Alertas que se encienden por primera vez. Punto de enganche para una notificación futura.
			 * Este módulo no envía nada por sí mismo.
			 *
			 * @param array $new      Alertas nuevas indexadas por id.
			 * @param array $snapshot Estado completo.
			 */
			do_action( 'bsc_store_health_new_alerts', $new, $snapshot );
		}
		return $snapshot;
	} finally {
		delete_transient( BSC_STORE_HEALTH_LOCK );
	}
}

function bsc_store_health_snapshot(): array {
	$snapshot = get_option( BSC_STORE_HEALTH_SNAPSHOT, array() );
	return is_array( $snapshot ) ? $snapshot : array();
}

/** Alertas activas (atención o crítico) de la última foto. */
function bsc_store_health_active_alerts(): array {
	$active = array();
	foreach ( (array) ( bsc_store_health_snapshot()['checks'] ?? array() ) as $id => $check ) {
		if ( in_array( $check['status'] ?? '', array( 'warning', 'critical' ), true ) ) {
			$active[ $id ] = $check;
		}
	}
	return $active;
}

/**
 * Interruptores que ya existen y apagan un módulo sin tocar código.
 * Se leen con el mismo valor por defecto que usa cada módulo.
 */
function bsc_store_health_kill_switches(): array {
	$switches = array(
		array( 'bsc_abandoned_cart_enabled', 1, 'Recuperación de carritos', 'Deja de registrar y recordar carritos abandonados.' ),
		array( 'bsc_merchant_feed_enabled', 1, 'Catálogo de Google Merchant Center', 'Deja de publicar el catálogo para Google.' ),
		array( 'bsc_meta_catalog_enabled', 0, 'Catálogo de Meta', 'Deja de publicar el catálogo para Meta.' ),
		array( 'bsc_reviews_enabled', 0, 'Reseñas y valoraciones', 'Oculta formularios y estrellas en la tienda.' ),
		array( 'bsc_skin_guide_enabled', 0, 'Guía de piel', 'El shortcode [bsc_guia_piel] deja de mostrar contenido.' ),
		array( 'bsc_repurchase_simulation_enabled', 0, 'Simulación de recompra', 'Apaga la simulación interna de recompra.' ),
		array( 'bsc_wompi_merchant_cache_enabled', 1, 'Caché de monedas de Wompi en el checkout', 'El checkout vuelve a consultar a Wompi en cada carga (más lento si Wompi tarda). Se cambia por opción, no desde Configuración.' ),
		array( 'bsc_measurement_gap_enabled', 0, 'Medición de brechas de analítica', 'Apaga la conciliación de compras con GA4 y Meta y su aviso en Salud de la tienda.' ),
	);
	$rows = array();
	foreach ( $switches as list( $option, $default, $label, $effect ) ) {
		$rows[] = array(
			'option' => $option,
			'label'  => $label,
			'effect' => $effect,
			'on'     => 1 === (int) get_option( $option, $default ),
		);
	}
	return apply_filters( 'bsc_store_health_kill_switches', $rows );
}
