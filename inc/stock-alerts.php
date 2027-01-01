<?php
/**
 * AUT-02: alertas internas por agotados y demanda sin atender.
 *
 * Solo para el equipo en el administrador. No escribe a clientes ni crea órdenes de compra.
 * Reutiliza la lectura de inventario de DW-07 (BSC_Business_Store::warehouse_inventory) y las
 * métricas agregadas de la tienda. Una alerta por referencia e incidente; se cierra sola al recuperarse.
 */
defined( 'ABSPATH' ) || exit;

const BSC_STOCK_ALERTS_OPTION = 'bsc_stock_alerts_v1';
const BSC_STOCK_FAILED_OPTION = 'bsc_stock_failed_log_v1';
const BSC_STOCK_ALERTS_HOOK   = 'bsc_stock_alerts_check';
const BSC_STOCK_ALERTS_SYNC   = '_sync';
const BSC_STOCK_ALERTS_SEARCH = '_busquedas';

function bsc_stock_alerts_config(): array {
	$saved = get_option( 'bsc_stock_alerts_config', array() );
	$saved = is_array( $saved ) ? $saved : array();
	return array(
		'enabled'      => ! empty( $saved['enabled'] ),
		'minimum'      => max( 0, (int) ( $saved['minimum'] ?? get_option( 'bsc_low_stock_threshold', 3 ) ) ),
		'window_days'  => max( 1, min( 30, (int) ( $saved['window_days'] ?? 7 ) ) ),
		'views'        => max( 1, (int) ( $saved['views'] ?? 10 ) ),
		'failed'       => max( 1, (int) ( $saved['failed'] ?? 1 ) ),
		'searches'     => max( 1, (int) ( $saved['searches'] ?? 5 ) ),
		'owner'        => sanitize_text_field( (string) ( $saved['owner'] ?? 'Compras' ) ) ?: 'Compras',
	);
}

/** Cuenta intentos de compra rechazados por falta de stock. Solo referencia y día, sin datos del cliente. */
add_action( 'bsc_stock_allocation_failed', 'bsc_stock_alerts_log_failed', 10, 2 );
function bsc_stock_alerts_log_failed( int $product_id, string $variant_key = '' ): void {
	if ( ! class_exists( 'BSC_Business_Economics' ) ) {
		bsc_business_load();
	}
	$ref = BSC_Business_Economics::reference( $product_id, sanitize_key( $variant_key ) );
	$day = wp_date( 'Y-m-d' );
	$log = get_option( BSC_STOCK_FAILED_OPTION, array() );
	$log = is_array( $log ) ? $log : array();
	$log[ $day ][ $ref ] = (int) ( $log[ $day ][ $ref ] ?? 0 ) + 1;
	krsort( $log );
	update_option( BSC_STOCK_FAILED_OPTION, array_slice( $log, 0, 30, true ), false );
}

/**
 * DW-07: entrega al almacén las peticiones de agotados del día como conteo por referencia.
 * Antes del primer día registrado la cifra es desconocida (null), nunca cero.
 */
add_filter( 'bsc_dw_inventory_signals', 'bsc_stock_alerts_dw_signals', 10, 2 );
function bsc_stock_alerts_dw_signals( $signals, $day, ?array $log = null ): array {
	$signals = is_array( $signals ) ? $signals : array();
	$log     = $log ?? get_option( BSC_STOCK_FAILED_OPTION, array() );
	$days    = array_filter( array_keys( is_array( $log ) ? $log : array() ), static fn( $d ) => is_string( $d ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $d ) );
	if ( ! is_string( $day ) || ! $days || min( $days ) > $day ) {
		return $signals;
	}
	foreach ( array_keys( $signals ) as $ref ) {
		$signals[ $ref ]['unavailable_requests'] = 0;
	}
	foreach ( (array) ( $log[ $day ] ?? array() ) as $ref => $n ) {
		if ( is_string( $ref ) && preg_match( '/^P\d+(-[BV][a-z0-9_-]+)?$/D', $ref ) ) {
			$signals[ $ref ]['unavailable_requests'] = max( 0, (int) $n );
		}
	}
	return $signals;
}

/**
 * Lógica pura. $rows: ref => name, stock (null = desconocido), active, views, failed, people, sales.
 * Señales separadas: views = interés (vistas de ficha), people = personas con permiso esperando aviso
 * (solo el conteo), sales = unidades en pedidos pagados. failed = intentos de compra rechazados por stock.
 * $open: alertas abiertas por clave. Devuelve las alertas abiertas y las cerradas en esta corrida.
 * Una alerta por referencia e incidente: el incidente nace al abrir y se conserva mientras siga abierto,
 * aunque cambie de tipo (bajo mínimo → agotado → agotado con demanda). Al cerrarse, la próxima caída es otro incidente.
 */
function bsc_stock_alerts_evaluate( array $rows, array $open, array $cfg, string $data_date, array $extra = array() ): array {
	$now_open = array();
	$closed   = array();
	$window   = $cfg['window_days'] . ' días';
	$classify = static function ( array $row ) use ( $cfg, $window ): ?array {
		if ( empty( $row['active'] ) || null === $row['stock'] ) {
			return null;
		}
		$stock  = (int) $row['stock'];
		$views  = (int) ( $row['views'] ?? 0 );
		$failed = (int) ( $row['failed'] ?? 0 );
		$people = (int) ( $row['people'] ?? 0 );
		$sales  = (int) ( $row['sales'] ?? 0 );
		if ( $stock <= 0 ) {
			if ( $failed >= $cfg['failed'] || $views >= $cfg['views'] || $people >= 1 ) {
				$why = array();
				if ( $failed >= $cfg['failed'] ) {
					$why[] = $failed . ' intento(s) de compra rechazados por falta de stock';
				}
				if ( $people >= 1 ) {
					$why[] = $people . ' persona(s) con permiso esperando aviso de reposición';
				}
				if ( $views >= $cfg['views'] ) {
					$why[] = $views . ' vistas de ficha en ' . $window . ' (señal de interés, no personas ni ventas)';
				}
				return array( 'kind' => 'demanda_sin_stock', 'severity' => 3, 'reason' => 'Agotado con demanda: ' . implode( '; ', $why ) . '.',
					'action' => 'Revisar con el proveedor si se puede reponer y definir si se ofrece alternativa o encargo.' );
			}
			return array( 'kind' => 'agotado', 'severity' => 2, 'reason' => 'Agotado: sin unidades vendibles en bodega ni tienda.',
				'action' => 'Confirmar el conteo físico y decidir si se repone.' );
		}
		if ( $stock <= $cfg['minimum'] ) {
			$sold = $sales > 0 ? ' Se vendieron ' . $sales . ' unidades del producto en pedidos pagados en ' . $window . '.' : '';
			return array( 'kind' => 'bajo_minimo', 'severity' => 1, 'reason' => 'Quedan ' . $stock . ' unidades vendibles, por debajo o igual al mínimo de ' . $cfg['minimum'] . '.' . $sold,
				'action' => 'Evaluar reposición antes de que se agote.' );
		}
		return null;
	};
	// Sufijo aleatorio corto: dos incidentes de la misma referencia en el mismo minuto no comparten identificador.
	$incident = static fn( string $ref, ?array $was ): string => (string) ( $was['incident'] ?? ( $ref . '@' . $data_date . '#' . bin2hex( random_bytes( 3 ) ) ) );
	$base     = static fn( string $ref, ?array $was ): array => array(
		'owner' => $cfg['owner'], 'data_date' => $data_date, 'opened' => $was['opened'] ?? $data_date, 'incident' => $incident( $ref, $was ),
	);
	$skipped = array();
	foreach ( $rows as $ref => $row ) {
		$ref = (string) $ref;
		// Stock negativo es un dato inconsistente: lo alerta Salud de la tienda (OPS-01). Aquí no se abre ni se cierra nada.
		if ( null !== $row['stock'] && (int) $row['stock'] < 0 ) {
			$skipped[ $ref ] = true;
			continue;
		}
		$hit = $classify( $row );
		if ( null === $hit ) {
			continue;
		}
		$was     = $open[ $ref ] ?? null;
		$signals = array(
			'interes' => (int) ( $row['views'] ?? 0 ), 'personas' => (int) ( $row['people'] ?? 0 ),
			'ventas' => (int) ( $row['sales'] ?? 0 ), 'intentos' => (int) ( $row['failed'] ?? 0 ),
		);
		$now_open[ $ref ] = $hit + array(
			'ref' => $ref, 'name' => (string) $row['name'], 'stock' => (int) $row['stock'], 'views' => $signals['interes'],
			'failed' => $signals['intentos'], 'signals' => $signals,
		) + $base( $ref, $was );
	}
	$none = array( 'interes' => 0, 'personas' => 0, 'ventas' => 0, 'intentos' => 0 );
	// Error de lectura del inventario: una sola alerta que no toca las demás.
	if ( ! empty( $extra['sync_error'] ) ) {
		$now_open[ BSC_STOCK_ALERTS_SYNC ] = array(
			'ref' => BSC_STOCK_ALERTS_SYNC, 'name' => 'Lectura de inventario', 'kind' => 'sync_error', 'severity' => 3,
			'reason' => 'No se pudo leer el inventario; las demás alertas pueden estar desactualizadas.',
			'action' => 'Reintentar la revisión y, si persiste, revisar el catálogo y el registro de errores.',
			'stock' => 0, 'views' => 0, 'failed' => 0, 'signals' => $none,
		) + $base( BSC_STOCK_ALERTS_SYNC, $open[ BSC_STOCK_ALERTS_SYNC ] ?? null );
	}
	$searches = (int) ( $extra['no_result_searches'] ?? 0 );
	if ( $searches >= $cfg['searches'] ) {
		$now_open[ BSC_STOCK_ALERTS_SEARCH ] = array(
			'ref' => BSC_STOCK_ALERTS_SEARCH, 'name' => 'Búsquedas sin resultado', 'kind' => 'busquedas_sin_resultado', 'severity' => 1,
			'reason' => $searches . ' búsquedas sin resultado en ' . $window . ' (señal de interés, no personas ni ventas).',
			'action' => 'Revisar los términos en Conversión y valorar si falta catálogo o sinónimos.',
			'stock' => 0, 'views' => 0, 'failed' => 0, 'signals' => array( 'interes' => $searches ) + $none,
		) + $base( BSC_STOCK_ALERTS_SEARCH, $open[ BSC_STOCK_ALERTS_SEARCH ] ?? null );
	}
	foreach ( $open as $key => $alert ) {
		if ( isset( $now_open[ $key ] ) ) {
			continue;
		}
		// Sin dato fiable no se cierra nada: solo se cierra con evidencia de recuperación.
		if ( ( ! empty( $extra['sync_error'] ) && BSC_STOCK_ALERTS_SYNC !== $key ) || isset( $skipped[ $key ] ) ) {
			$now_open[ $key ] = $alert;
			continue;
		}
		$closed[ $key ] = $alert + array( 'closed' => $data_date );
	}
	// Never persist the buying ledger, supplier names or financial amounts on the shared alerts panel.
	$rank = array();
	foreach ( $now_open as $ref => $alert ) {
		$quote = $extra['quotes'][ $ref ] ?? array();
		$priced = isset( $quote['price'], $quote['variable'], $quote['cost'], $quote['fx'], $quote['logistics'], $quote['lead'], $quote['expires'] )
			&& is_string( $quote['expires'] ) && $quote['expires'] >= substr( $data_date, 0, 10 )
			&& is_numeric( $quote['price'] ) && is_numeric( $quote['variable'] ) && is_numeric( $quote['logistics'] )
			&& is_numeric( $quote['cost'] ) && is_numeric( $quote['fx'] ) && is_numeric( $quote['lead'] )
			&& $quote['cost'] > 0 && $quote['fx'] > 0 && $quote['lead'] >= 0;
		$margin = $priced ? $quote['price'] - $quote['variable'] - (int) round( $quote['cost'] * $quote['fx'] ) - $quote['logistics'] : 0;
		$rank[ $ref ] = array(
			$alert['severity'], $alert['failed'], $alert['signals']['personas'] ?? 0,
			$alert['signals']['ventas'] ?? 0, $alert['views'],
			max( 0, $margin ), $margin > 0 ? (int) $quote['lead'] : 0,
		);
	}
	uksort( $now_open, static fn( $a, $b ) => $rank[ $b ] <=> $rank[ $a ] );
	return array( 'open' => $now_open, 'closed' => $closed );
}

function bsc_stock_alerts_collect(): array {
	$cfg  = bsc_stock_alerts_config();
	$from = wp_date( 'Y-m-d', strtotime( '-' . ( $cfg['window_days'] - 1 ) . ' days', current_time( 'timestamp' ) ) );
	bsc_business_load();
	/** Permite simular la lectura (incluido un fallo) con datos sintéticos en pruebas. */
	$stock = apply_filters( 'bsc_stock_alerts_inventory', BSC_Business_Store::warehouse_inventory() );
	if ( ! is_array( $stock ) ) {
		throw new RuntimeException( 'inventario_invalido' );
	}
	$store  = bsc_metrics_get_store();
	// Venta: unidades en pedidos pagados del checkout, por producto (misma regla que Conversión). Sin IDs de pedido ni clientes.
	$sales = array();
	if ( function_exists( 'bsc_metrics_period_sales' ) ) {
		foreach ( (array) ( bsc_metrics_period_sales( $from, wp_date( 'Y-m-d' ) )['products'] ?? array() ) as $product_id => $metrics ) {
			$sales[ (int) $product_id ] = (int) ( $metrics['purchases'] ?? 0 );
		}
	}
	/**
	 * Persona: conteo por referencia de contactos que pidieron aviso de reposición con permiso (por ejemplo, el chat).
	 * Solo números; nunca nombres, teléfonos ni identificadores.
	 */
	$people = apply_filters( 'bsc_stock_alerts_people', array(), $from );
	$people = is_array( $people ) ? $people : array();
	$views  = array();
	foreach ( $store['product_days'] as $day => $products ) {
		if ( $day < $from ) {
			continue;
		}
		foreach ( (array) $products as $product_id => $metrics ) {
			$views[ (int) $product_id ] = ( $views[ (int) $product_id ] ?? 0 ) + (int) ( $metrics['views'] ?? 0 );
		}
	}
	$failed_log = get_option( BSC_STOCK_FAILED_OPTION, array() );
	$failed     = array();
	foreach ( (array) $failed_log as $day => $refs ) {
		if ( $day >= $from ) {
			foreach ( (array) $refs as $ref => $n ) {
				$failed[ $ref ] = ( $failed[ $ref ] ?? 0 ) + (int) $n;
			}
		}
	}
	$rows = array();
	foreach ( $stock as $ref => $item ) {
		$product_id    = preg_match( '/^P(\d+)/', (string) $ref, $m ) ? (int) $m[1] : 0;
		$rows[ $ref ]  = array(
			'name' => $item['name'], 'stock' => $item['stock'], 'active' => $item['active'] ?? true,
			'views' => $views[ $product_id ] ?? 0, 'failed' => $failed[ $ref ] ?? 0,
			'people' => max( 0, (int) ( $people[ $ref ] ?? 0 ) ), 'sales' => $sales[ $product_id ] ?? 0,
		);
	}
	$no_result = 0;
	foreach ( $store['days'] as $day => $counters ) {
		if ( $day >= $from ) {
			$no_result += (int) ( $counters['search_no_results'] ?? 0 );
		}
	}
	$quotes = array();
	if ( get_option( 'bsc_bi_schema' ) && 'COP' === get_woocommerce_currency() ) {
		try {
			$today = wp_date( 'Y-m-d' );
			$book = BSC_Business_Ledger::load( $today );
			foreach ( array_intersect_key( $book['quote'] ?? array(), $rows ) as $ref => $history ) {
				$quotes[ $ref ] = BSC_Business_Ledger::at( $history, $today );
			}
		} catch ( Throwable $error ) {
			// Inventory alerts remain available when purchasing inputs are temporarily unavailable.
			$quotes = array();
		}
	}
	return array( 'rows' => $rows, 'no_result_searches' => $no_result, 'quotes' => $quotes );
}

/** Corre la revisión. $collected permite simularla con datos sintéticos. */
function bsc_stock_alerts_run( ?array $collected = null, ?string $data_date = null ): array {
	$cfg   = bsc_stock_alerts_config();
	$date  = $data_date ?? wp_date( 'Y-m-d H:i' );
	$state = get_option( BSC_STOCK_ALERTS_OPTION, array() );
	$state = is_array( $state ) ? $state : array();
	$open  = (array) ( $state['open'] ?? array() );
	$extra = array();
	try {
		$collected = $collected ?? bsc_stock_alerts_collect();
		if ( ! $collected['rows'] ) {
			throw new RuntimeException( 'inventario_vacio' );
		}
		$extra['no_result_searches'] = $collected['no_result_searches'] ?? 0;
		$extra['quotes'] = $collected['quotes'] ?? array();
		$rows = $collected['rows'];
	} catch ( Throwable $e ) {
		$rows  = array();
		$extra = array( 'sync_error' => true );
	}
	$result = bsc_stock_alerts_evaluate( $rows, $open, $cfg, $date, $extra );
	$closed = array_slice( array_merge( array_values( $result['closed'] ), (array) ( $state['closed'] ?? array() ) ), 0, 50 );
	update_option( BSC_STOCK_ALERTS_OPTION, array( 'open' => $result['open'], 'closed' => $closed, 'checked' => $date ), false );
	return $result;
}

add_action( 'init', static function (): void {
	if ( bsc_stock_alerts_config()['enabled'] && ! wp_next_scheduled( BSC_STOCK_ALERTS_HOOK ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'twicedaily', BSC_STOCK_ALERTS_HOOK );
	}
} );
add_action( BSC_STOCK_ALERTS_HOOK, static function (): void {
	if ( bsc_stock_alerts_config()['enabled'] ) {
		bsc_stock_alerts_run();
	}
} );

/** Alertas abiertas para quien las consuma (por ejemplo OPS-02). Solo lectura. */
function bsc_stock_alerts_open(): array {
	$state = get_option( BSC_STOCK_ALERTS_OPTION, array() );
	return is_array( $state ) ? (array) ( $state['open'] ?? array() ) : array();
}

add_action( 'admin_post_bsc_stock_alerts_check', static function (): void {
	if ( ! bsc_current_user_has_bsc_page_access( 'bsc-reports' ) ) {
		wp_die( 'Sin permisos.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'bsc_stock_alerts_check' );
	bsc_stock_alerts_run();
	wp_safe_redirect( add_query_arg( array( 'page' => 'bsc-reports', 'tab' => 'alertas' ), admin_url( 'admin.php' ) ) );
	exit;
} );

function bsc_reports_tab_alertas(): void {
	$cfg   = bsc_stock_alerts_config();
	$state = get_option( BSC_STOCK_ALERTS_OPTION, array() );
	$open  = (array) ( $state['open'] ?? array() );
	$kinds = array(
		'demanda_sin_stock' => 'Agotado con demanda', 'agotado' => 'Agotado', 'bajo_minimo' => 'Bajo el mínimo',
		'sync_error' => 'Error de lectura', 'busquedas_sin_resultado' => 'Búsquedas sin resultado',
	);
	echo '<h2>Alertas de stock y demanda</h2>';
	echo '<p>Dentro de cada nivel se priorizan intentos rechazados, personas en espera, unidades vendidas y vistas, en ese orden. En empate se revisa primero el mayor margen unitario positivo y luego el plazo más largo entre cotizaciones vigentes. Sin cotización se mantiene la alerta.</p>';
	echo '<p>Avisos internos para el equipo. No se envía nada a clientes ni se crean órdenes de compra. Las vistas y búsquedas son señales de interés; «personas» cuenta contactos con permiso que pidieron aviso; «ventas» son unidades en pedidos pagados. No se guardan datos de clientes.</p>';
	echo '<p>El stock negativo o inconsistente lo alerta <a href="' . esc_url( admin_url( 'admin.php?page=bsc-store-health' ) ) . '">Salud de la tienda</a>; aquí no se duplica.</p>';
	if ( ! $cfg['enabled'] ) {
		echo '<p><strong>La revisión automática está apagada.</strong> Se activa en BSC → Configuración.</p>';
	}
	echo '<p>Última revisión: ' . esc_html( (string) ( $state['checked'] ?? 'nunca' ) ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bsc_stock_alerts_check' );
	echo '<input type="hidden" name="action" value="bsc_stock_alerts_check"><button class="button button-primary">Revisar ahora</button></form>';
	if ( ! $open ) {
		echo '<p>No hay alertas abiertas.</p>';
	} else {
		echo '<table class="widefat striped"><thead><tr><th>Referencia</th><th>Tipo</th><th>Motivo</th><th>Interés · Personas · Ventas</th><th>Dato del</th><th>Responsable</th><th>Acción sugerida</th></tr></thead><tbody>';
		foreach ( $open as $alert ) {
			$s = (array) ( $alert['signals'] ?? array() );
			printf(
				'<tr><td>%s<br><small>%s</small></td><td>%s</td><td>%s</td><td>%s</td><td>%s<br><small>desde %s</small></td><td>%s</td><td>%s</td></tr>',
				esc_html( $alert['name'] ), esc_html( $alert['ref'] ), esc_html( $kinds[ $alert['kind'] ] ?? $alert['kind'] ),
				esc_html( $alert['reason'] ),
				esc_html( sprintf( '%d · %d · %d', (int) ( $s['interes'] ?? $alert['views'] ?? 0 ), (int) ( $s['personas'] ?? 0 ), (int) ( $s['ventas'] ?? 0 ) ) ),
				esc_html( $alert['data_date'] ), esc_html( (string) ( $alert['opened'] ?? $alert['data_date'] ) ), esc_html( $alert['owner'] ), esc_html( $alert['action'] )
			);
		}
		echo '</tbody></table>';
	}
	$closed = (array) ( $state['closed'] ?? array() );
	if ( $closed ) {
		echo '<h3>Cerradas recientemente</h3><ul>';
		foreach ( array_slice( $closed, 0, 10 ) as $alert ) {
			echo '<li>' . esc_html( $alert['name'] . ' · ' . ( $kinds[ $alert['kind'] ] ?? $alert['kind'] ) . ' · cerrada ' . $alert['closed'] ) . '</li>';
		}
		echo '</ul>';
	}
}
