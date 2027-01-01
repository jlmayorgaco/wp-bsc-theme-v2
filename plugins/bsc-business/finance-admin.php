<?php
/** The private ledger is neither part of the storefront nor the general reports export. */
defined( 'ABSPATH' ) || exit;

function bsc_business_can_manage_finance(): bool {
	return bsc_business_can_view() && current_user_can( 'manage_options' ) && current_user_can( 'edit_others_shop_orders' );
}

function bsc_business_finance( array $report ): array {
	if ( ! bsc_business_can_manage_finance() || 'COP' !== ( $report['currency'] ?? '' ) || 'COP' !== get_woocommerce_currency() ) {
		return array();
	}
	$private = get_option( BSC_BUSINESS_PRIVATE, array() );
	return isset( $report['snapshot'] ) && ( $private['snapshot'] ?? null ) === $report['snapshot'] ? ( $private['finance'] ?? array() ) : array();
}

function bsc_business_finance_csv( string $kind, array $f, array $book, string $today, int $scenario ): void {
	nocache_headers();
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Type: text/csv; charset=UTF-8' );
	header( 'Content-Disposition: attachment; filename="bsc-' . sanitize_file_name( $kind . '-' . $today ) . '.csv"' );
	$out = fopen( 'php://output', 'w' );
	fwrite( $out, "\xEF\xBB\xBF" );
	$write = static function ( $row ) use ( $out ) {
		fputcsv( $out, bsc_csv_safe_row( $row ), ';', '"', '' );
	};
	if ( 'plan' === $kind ) {
		$write( array( 'referencia', 'producto', 'proveedor', 'estado', 'stock', 'demanda_30_dias', 'origen', 'dias_entrega', 'en_transito', 'fecha_llegada', 'objetivo', 'unidades', 'unitario_cop', 'inversion_cop', 'aporte_potencial_cop', 'escenario_pct', 'bodega', 'tienda', 'valor_stock_cop', 'sin_rotacion', 'estado_demanda', 'regla_actual_pide', 'comparacion', 'error_28_dias_pct', 'sesgo_28_dias_pct', 'dias_agotado_28', 'aprobacion', 'sim_agotado_sugerido_28', 'sim_agotado_regla_28', 'sim_capital_medio_sugerido_cop', 'sim_capital_medio_regla_cop' ) );
		foreach ( $f['rows'] as $ref => $r ) {
			$n = $f['plans'][ $scenario ]['buy'][ $ref ] ?? 0;
			$write( array(
				$ref, $r['name'], $r['supplier'] ?? '', isset( $r['qty'] ) && ! $n ? 'Sin asignación' : $r['reason'], $r['stock'],
				isset( $r['rate'] ) ? round( $r['rate'] * 30, 2 ) : '', ! isset( $r['rate'] ) ? '' : ( $r['manual'] ? 'Manual' : 'Historial' ),
				$r['lead'] ?? '', $r['incoming'] ?? '', $r['eta'] ?? '', $r['target'] ?? '', $n,
				isset( $r['cost'] ) ? $r['cost'] / 100 : '', $n * ( $r['cost'] ?? 0 ) / 100, $n * ( $r['unit_margin'] ?? 0 ) / 100, $scenario,
				$f['inventory'][ $ref ]['warehouse'], $f['inventory'][ $ref ]['store'],
				isset( $r['stock_value'] ) ? $r['stock_value'] / 100 : '', isset( $f['capital']['idle_refs'][ $ref ] ) ? 'Revisar' : '',
				BSC_Business_Replenishment::STATUS[ $r['status'] ?? 'unknown' ], null === ( $r['rule'] ?? null ) ? '' : ( $r['rule'] ? 'Sí' : 'No' ), $r['compare'] ?? '',
				isset( $r['backtest']['error'] ) ? $r['backtest']['error'] * 100 : '', isset( $r['backtest']['bias'] ) ? $r['backtest']['bias'] * 100 : '', $r['backtest']['stockout_days'] ?? '',
				$r['approval'] ?? '', $r['policy']['model']['stockout_days'] ?? '', $r['policy']['rule']['stockout_days'] ?? '',
				isset( $r['policy']['model'] ) ? $r['policy']['model']['capital'] / 100 : '', isset( $r['policy']['rule'] ) ? $r['policy']['rule']['capital'] / 100 : '',
			) );
		}
	} elseif ( 'service' === $kind ) {
		$write( array( 'referencia', 'producto', 'dias_ventana', 'dias_observados', 'dias_con_stock', 'dias_agotado', 'unidades_con_stock', 'stock_medio', 'rotacion_periodo', 'rotacion_30_dias', 'demanda_diaria', 'dias_perdidos', 'apto_ranking', 'stock_actual', 'dias_inventario', 'estado_demanda', 'dias_agotado_con_intentos', 'intentos_rechazados', 'unidades_perdidas_estimadas', 'ventas_perdidas_estimadas_cop', 'tipo_cifra_perdida' ) );
		$blank = static fn( $v, int $d = 3 ) => null === $v ? '' : ( is_float( $v ) ? round( $v, $d ) : $v );
		foreach ( $f['service']['rows'] ?? array() as $ref => $r ) {
			$r += array( 'stock' => null, 'days_inventory' => null, 'demand_status' => null, 'request_days' => null, 'requests' => null, 'lost_units' => null, 'lost_sales' => null );
			$write( array(
				$ref, $r['name'], $r['window'], $r['observed'], $r['available_days'], $r['out_days'], $r['units'],
				null === $r['avg_stock'] ? '' : round( $r['avg_stock'], 2 ), null === $r['rotation'] ? '' : round( $r['rotation'], 3 ),
				null === $r['rotation_30'] ? '' : round( $r['rotation_30'], 3 ), null === $r['rate'] ? '' : round( $r['rate'], 3 ),
				null === $r['lost_days'] ? '' : $r['lost_days'], $r['ranked'] ? 'si' : 'no',
				null === $r['stock'] ? 'desconocido' : $r['stock'], $blank( $r['days_inventory'], 1 ),
				BSC_Business_Replenishment::STATUS[ $r['demand_status'] ?? 'unknown' ], $blank( $r['request_days'] ), $blank( $r['requests'] ),
				$blank( $r['lost_units'], 2 ), $blank( $r['lost_sales'] ), ! $r['ranked'] ? 'muestra_insuficiente' : ( null === $r['lost_units'] ? 'sin_estimacion' : 'estimacion' ),
			) );
		}
	} elseif ( 'repurchase' === $kind ) {
		$c = $f['repurchase'];
		$write( array( 'cohorte', 'cuentas_nuevas', 'ventana_dias', 'cuentas_con_ventana_completa', 'recompraron', 'tasa_recompra_pct', 'estado', 'muestra_minima' ) );
		$states = array( 'ok' => 'medida', 'insufficient' => 'muestra_insuficiente', 'open' => 'en_observacion' );
		$rates = $c['cohort_rates'] ?? BSC_Business_Retention::cohort_rates( $c['cohorts'] ?? array(), $c['cohort_sizes'] ?? array() );
		foreach ( $rates as $r ) {
			$write( array( $r['cohort'], $r['size'], $r['window'], $r['eligible'], $r['repeat'], null === $r['rate'] ? '' : round( 100 * $r['rate'], 1 ), $states[ $r['status'] ], BSC_Business_Retention::MIN_COHORT ) );
		}
		// Same 28-day windows as the sales bridge: the buyer split adds up to its orders and paid amount.
		$write( array( 'ventana', 'pedidos_pagados', 'pedidos_de_cuentas', 'pedidos_sin_cuenta', 'pedidos_devueltos_completos', 'cobrado_cop', 'cuadra_con_puente' ) );
		foreach ( $c['windows'] ?? array() as $side => $w ) {
			$ok = $c['bridge_check'][ $side ]['matches'] ?? null;
			$write( array( 'current' === $side ? 'ultimos_28_dias' : '28_dias_previos', $w['orders'], $w['accounts'], $w['guests'], $w['refunded'], round( $w['paid'], 2 ), null === $ok ? '' : ( $ok ? 'si' : 'no' ) ) );
		}
	} elseif ( 'profit' === $kind ) {
		$write( array( 'pedido', 'fecha_pago', 'canal', 'medio', 'estado', 'cobro', 'reembolso', 'impuesto', 'impuesto_devuelto', 'ingreso_neto', 'costo_mercancia', 'costo_recuperado', 'guia', 'empaque', 'comision', 'otros', 'contribucion', 'diferencia_conciliacion', 'pendientes' ) );
		foreach ( $f['orders'] as $id => $r ) {
			$row = array( $id, $r['date'], $r['channel'], $r['method'], $r['state'] );
			foreach ( array( 'paid', 'returned', 'tax', 'tax_back', 'net', 'cogs', 'recovered', 'freight', 'packing', 'fee', 'other', 'margin', 'delta' ) as $key ) {
				$row[] = null === $r[ $key ] ? '' : $r[ $key ] / 100;
			}
			$row[] = implode( ', ', $r['missing'] );
			$write( $row );
		}
	} else {
		$write( BSC_Business_Inputs::headers( $kind ) );
		foreach ( BSC_Business_Inputs::targets( $kind, $f ) as $ref => $description ) {
			$write( array_merge( array( $ref, $description ), array_values( BSC_Business_Inputs::values( $kind, (string) $ref, $f, $book, $today ) ) ) );
		}
	}
	fclose( $out );
	exit;
}

function bsc_business_finance_action(): void {
	if ( ! bsc_business_can_manage_finance() ) {
		wp_die( 'Sin acceso a costos.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'bsc_finance' );
	bsc_business_load();
	$kind = sanitize_key( wp_unslash( $_POST['kind'] ?? '' ) );
	$op = sanitize_key( wp_unslash( $_POST['op'] ?? '' ) );
	$token = sanitize_key( wp_unslash( $_POST['preview'] ?? '' ) );
	$actor = get_current_user_id();
	$key = 'bsc_bi_preview_' . $actor . '_';
	$args = array( 'page' => 'bsc-reports', 'tab' => 'negocio', 'bi' => 'costs', 'kind' => $kind );
	$locked = false;
	$draft = array();
	try {
		$report = get_option( BSC_BUSINESS_CACHE, array() );
		$f = bsc_business_finance( $report );
		$now = current_datetime()->setTime( 0, 0 );
		$today = $now->format( 'Y-m-d' );
		if ( ! $f || $report['current']['to'] !== $now->modify( '-1 day' )->format( 'Y-m-d' ) || $report['timezone'] !== wp_timezone_string() ||
			sanitize_key( wp_unslash( $_POST['snapshot'] ?? '' ) ) !== $report['snapshot'] || BSC_Business_Ledger::revision() !== $f['revision'] ) {
			throw new InvalidArgumentException( 'El corte cambió o está desactualizado. Actualiza y vuelve a intentarlo.' );
		}
		$book = BSC_Business_Ledger::load( $report['previous']['from'] );
		if ( 'download' === $op && ( isset( BSC_Business_Inputs::TYPES[ $kind ] ) || in_array( $kind, array( 'profit', 'plan', 'service', 'repurchase' ), true ) ) ) {
			// Cohort counts only: the aggregate report never carries account identifiers.
			$f['repurchase'] = $report['insights']['customers'] ?? array();
			$scenario = absint( $_POST['scenario'] ?? 100 );
			if ( ! in_array( $scenario, array( 50, 100, 150 ), true ) ) {
				throw new InvalidArgumentException( 'Escenario desconocido.' );
			}
			bsc_business_finance_csv( $kind, $f, $book, $today, $scenario );
		}
		if ( ! isset( BSC_Business_Inputs::TYPES[ $kind ] ) ) {
			throw new InvalidArgumentException( 'Tipo incorrecto.' );
		}
		if ( 'confirm' === $op ) {
			$preview = get_transient( $key . $token );
			if ( ! $preview || $preview['snapshot'] !== $report['snapshot'] || $preview['kind'] !== $kind ) {
				throw new InvalidArgumentException( 'La vista previa caducó. Revisa la información de nuevo.' );
			}
			$locked = BSC_DB_Lock::acquire( BSC_BUSINESS_HOOK, 0 );
			if ( ! $locked ) {
				throw new InvalidArgumentException( 'Hay otro cálculo en curso. Vuelve a revisar los datos.' );
			}
			$args['saved'] = BSC_Business_Ledger::commit( $preview['changes'], $f['revision'], $actor );
			delete_transient( $key . $token );
			bsc_business_refresh();
			$args['bi'] = in_array( $kind, array( 'quote', 'budget' ), true ) ? 'imports' : 'profit';
		} elseif ( in_array( $op, array( 'upload', 'entry' ), true ) || ( 'invoice' === $op && 'cost' === $kind ) ) {
			$invoice = null;
			if ( 'invoice' === $op ) {
				$lines = wp_unslash( $_POST['lines'] ?? '' );
				if ( ! is_string( $lines ) || strlen( $lines ) > 262144 ) {
					throw new InvalidArgumentException( 'Pega las líneas de una factura de hasta 256 KB.' );
				}
				$draft = array( 'lines' => $lines );
				foreach ( array( 'date', 'code', 'currency', 'basis', 'fx', 'subtotal', 'shared' ) as $field ) {
					$draft[ $field ] = sanitize_text_field( wp_unslash( $_POST['invoice'][ $field ] ?? '' ) );
				}
				$result = BSC_Business_Inputs::invoice( $draft, $f, $book, $today );
				$invoice = $result['invoice'];
				$changes = $result['changes'];
			} elseif ( 'upload' === $op ) {
				$file = isset( $_FILES['data']['tmp_name'] ) ? $_FILES['data'] : array();
				if ( UPLOAD_ERR_OK !== ( $file['error'] ?? null ) || ! is_string( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) || $file['size'] > 4194304 ) {
					throw new InvalidArgumentException( 'Selecciona un CSV de hasta 4 MB.' );
				}
				$input = BSC_Business_Inputs::csv( fopen( $file['tmp_name'], 'rb' ), $kind );
			} else {
				$ref = sanitize_text_field( wp_unslash( $_POST['ref'] ?? '' ) );
				$values = array( $ref, '', sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) ) );
				foreach ( BSC_Business_Inputs::FIELDS[ $kind ] as $field => $_ ) {
					$values[] = sanitize_text_field( wp_unslash( $_POST['fields'][ $field ] ?? '' ) );
				}
				$input = array( $values );
				$args['ref'] = $ref;
			}
			if ( ! $invoice ) {
				$changes = BSC_Business_Inputs::changes( $kind, $input, $f, $book, $today );
			}
			if ( ! $changes ) {
				throw new InvalidArgumentException( 'No hay valores nuevos. Las filas vacías o idénticas se omiten.' );
			}
			$token = wp_generate_uuid4();
			$preview = array( 'snapshot' => $report['snapshot'], 'kind' => $kind, 'changes' => $changes, 'invoice' => $invoice, 'draft' => $draft );
			if ( ! set_transient( $key . $token, $preview, 900 ) ) {
				throw new RuntimeException( 'bi_preview' );
			}
			$args['preview'] = $token;
		} else {
			throw new InvalidArgumentException( 'Acción desconocida.' );
		}
	} catch ( Throwable $e ) {
		if ( $draft ) {
			$draft_id = wp_generate_uuid4();
			if ( set_transient( $key . $draft_id, array( 'draft' => $draft ), 900 ) ) {
				$args['draft'] = $draft_id;
			}
		}
		$message = $e instanceof InvalidArgumentException ? $e->getMessage() : 'No se pudo completar la operación. Revisa la base de datos y actualiza el informe.';
		set_transient( 'bsc_bi_error_' . $actor, $message, 180 );
	} finally {
		if ( $locked ) {
			BSC_DB_Lock::release( BSC_BUSINESS_HOOK );
		}
	}
	wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
	exit;
}
add_action( 'admin_post_bsc_business_finance', 'bsc_business_finance_action' );
