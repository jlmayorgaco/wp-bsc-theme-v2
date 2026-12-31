<?php
/**
 * Simulación determinista y sin efectos de umbrales de envío gratis (BSC-19, #97).
 *
 * Recibe una distribución agregada y anónima de carritos, las tarifas que paga el cliente y el
 * coste del transportista por zona, y un piso de margen. Compara umbrales candidatos sin leer
 * WooCommerce ni escribir opciones: nunca cambia el umbral ni las tarifas de la tienda.
 *
 * Reglas iguales al checkout (inc/woocommerce.php): el umbral es inclusivo y se compara con el
 * subtotal de mercancía después de descuentos. Con envío gratis el cliente no paga envío, pero la
 * tienda sigue pagando al transportista. La simulación es estática: no supone que los carritos
 * cambien de tamaño con otro umbral; eso solo se sabe midiendo conversión por zona.
 *
 * Cualquier entrada mal formada (zona desconocida, importes no enteros o negativos, descuento
 * mayor que el subtotal, claves no previstas) invalida la simulación completa: no hay resultados
 * parciales.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

const BSC_FREE_SHIPPING_SIM_MAX_CARTS      = 2000;
const BSC_FREE_SHIPPING_SIM_MAX_ZONES      = 20;
const BSC_FREE_SHIPPING_SIM_MAX_THRESHOLDS = 30;
const BSC_FREE_SHIPPING_SIM_MAX_COP        = 1000000000;

/** Importe en COP: entero, no negativo y acotado. Floats, cadenas y booleanos fallan. */
function bsc_free_shipping_sim_is_cop( $value ): bool {
	return is_int( $value ) && $value >= 0 && $value <= BSC_FREE_SHIPPING_SIM_MAX_COP;
}

/** Valida la entrada completa. Devuelve la lista de errores; vacía si es válida. */
function bsc_free_shipping_sim_errors( $input ): array {
	if ( ! is_array( $input ) ) {
		return array( 'input debe ser un objeto.' );
	}
	$errors  = array();
	$allowed = array( 'currency', 'current_threshold_cop', 'candidate_thresholds_cop', 'minimum_margin_rate', 'zones', 'carts' );
	foreach ( array_diff( array_keys( $input ), $allowed ) as $key ) {
		$errors[] = 'Clave no prevista: ' . (string) $key . '.';
	}
	if ( 'COP' !== ( $input['currency'] ?? null ) ) {
		$errors[] = 'currency debe ser COP.';
	}
	if ( ! bsc_free_shipping_sim_is_cop( $input['current_threshold_cop'] ?? null ) ) {
		$errors[] = 'current_threshold_cop debe ser un entero COP no negativo.';
	}
	$candidates = $input['candidate_thresholds_cop'] ?? null;
	if ( ! is_array( $candidates ) || ! array_is_list( $candidates ) || count( $candidates ) < 1 || count( $candidates ) > BSC_FREE_SHIPPING_SIM_MAX_THRESHOLDS ) {
		$errors[] = 'candidate_thresholds_cop debe ser una lista de 1 a ' . BSC_FREE_SHIPPING_SIM_MAX_THRESHOLDS . ' umbrales.';
	} else {
		foreach ( $candidates as $i => $value ) {
			if ( ! bsc_free_shipping_sim_is_cop( $value ) ) {
				$errors[] = "candidate_thresholds_cop[$i] debe ser un entero COP no negativo.";
			}
		}
	}
	$floor = $input['minimum_margin_rate'] ?? null;
	if ( ! ( is_int( $floor ) || is_float( $floor ) ) || ! is_finite( (float) $floor ) || $floor < 0 || $floor >= 1 ) {
		$errors[] = 'minimum_margin_rate debe ser un número en [0, 1).';
	}

	$zones = $input['zones'] ?? null;
	if ( ! is_array( $zones ) || array() === $zones || array_is_list( $zones ) || count( $zones ) > BSC_FREE_SHIPPING_SIM_MAX_ZONES ) {
		$errors[] = 'zones debe ser un objeto con 1 a ' . BSC_FREE_SHIPPING_SIM_MAX_ZONES . ' zonas.';
		$zones    = array();
	}
	foreach ( $zones as $name => $zone ) {
		if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9_-]{1,40}$/D', $name ) ) {
			$errors[] = 'Nombre de zona inválido.';
			continue;
		}
		if ( ! is_array( $zone ) || array() !== array_diff( array_keys( $zone ), array( 'charged_shipping_cop', 'carrier_cost_cop' ) )
			|| ! bsc_free_shipping_sim_is_cop( $zone['charged_shipping_cop'] ?? null ) || ! bsc_free_shipping_sim_is_cop( $zone['carrier_cost_cop'] ?? null ) ) {
			$errors[] = "zones.$name requiere solo charged_shipping_cop y carrier_cost_cop enteros COP.";
		}
	}

	$carts = $input['carts'] ?? null;
	if ( ! is_array( $carts ) || ! array_is_list( $carts ) || count( $carts ) < 1 || count( $carts ) > BSC_FREE_SHIPPING_SIM_MAX_CARTS ) {
		$errors[] = 'carts debe ser una lista de 1 a ' . BSC_FREE_SHIPPING_SIM_MAX_CARTS . ' grupos agregados.';
		$carts    = array();
	}
	$cart_keys = array( 'zone', 'count', 'subtotal_cop', 'discount_cop', 'cogs_cop' );
	foreach ( $carts as $i => $cart ) {
		if ( ! is_array( $cart ) || array() !== array_diff( array_keys( $cart ), $cart_keys ) ) {
			$errors[] = "carts[$i] solo admite zone, count, subtotal_cop, discount_cop y cogs_cop.";
			continue;
		}
		if ( ! is_string( $cart['zone'] ?? null ) || ! isset( $zones[ $cart['zone'] ] ) ) {
			$errors[] = "carts[$i].zone no es una zona declarada.";
		}
		if ( ! is_int( $cart['count'] ?? null ) || $cart['count'] < 1 || $cart['count'] > 100000 ) {
			$errors[] = "carts[$i].count debe ser un entero positivo.";
		}
		foreach ( array( 'subtotal_cop', 'discount_cop', 'cogs_cop' ) as $key ) {
			if ( ! bsc_free_shipping_sim_is_cop( $cart[ $key ] ?? null ) ) {
				$errors[] = "carts[$i].$key debe ser un entero COP no negativo.";
			}
		}
		if ( is_int( $cart['subtotal_cop'] ?? null ) && is_int( $cart['discount_cop'] ?? null ) && $cart['discount_cop'] > $cart['subtotal_cop'] ) {
			$errors[] = "carts[$i].discount_cop no puede superar subtotal_cop.";
		}
	}
	return $errors;
}

/**
 * Economía de un grupo de carritos idénticos con un umbral dado, por pedido.
 *
 * @return array{free:bool,revenue:int,contribution:int,absorbed:int,foregone:int}
 */
function bsc_free_shipping_sim_order( array $cart, array $zone, int $threshold ): array {
	$net     = $cart['subtotal_cop'] - $cart['discount_cop'];
	$free    = $net >= $threshold;
	$charged = $free ? 0 : $zone['charged_shipping_cop'];
	$revenue = $net + $charged;
	return array(
		'free'         => $free,
		'revenue'      => $revenue,
		'contribution' => $revenue - $cart['cogs_cop'] - $zone['carrier_cost_cop'],
		'absorbed'     => $free ? $zone['carrier_cost_cop'] : 0,
		'foregone'     => $free ? $zone['charged_shipping_cop'] : 0,
	);
}

/** Margen sobre ingreso; null si no hay ingreso (no puede aprobar el piso). */
function bsc_free_shipping_sim_rate( int $contribution, int $revenue ): ?float {
	return $revenue > 0 ? round( $contribution / $revenue, 4 ) : null;
}

/**
 * Compara umbrales candidatos sin efectos.
 *
 * Resultado válido: `ok`, `scenarios` (uno por umbral, ordenados y sin duplicados, siempre con el
 * umbral vigente), `thresholds_within_floor` y avisos de aprobación. Inválido: `ok => false` y
 * `errors`, sin escenarios.
 *
 * @param mixed $input Distribución agregada; ver docs/envio-gratis-simulacion.md.
 */
function bsc_free_shipping_simulate( $input ): array {
	$base = array(
		'mode'              => 'simulation',
		'rates_changed'     => false,
		'approval_required' => true,
		'approval_note'     => 'Simulación estática con los datos ingresados. Cambiar el umbral o las tarifas requiere aprobación documentada del negocio con costes reales por zona y medición posterior de margen y conversión.',
	);
	$errors = bsc_free_shipping_sim_errors( $input );
	if ( array() !== $errors ) {
		return $base + array( 'ok' => false, 'errors' => $errors );
	}

	$current    = $input['current_threshold_cop'];
	$floor      = (float) $input['minimum_margin_rate'];
	$thresholds = array_values( array_unique( array_merge( array( $current ), $input['candidate_thresholds_cop'] ) ) );
	sort( $thresholds, SORT_NUMERIC );
	$zones = $input['zones'];
	ksort( $zones, SORT_STRING );
	$orders = 0;
	foreach ( $input['carts'] as $cart ) {
		$orders += $cart['count'];
	}

	$scenarios = array();
	$within    = array();
	foreach ( $thresholds as $threshold ) {
		$totals  = array( 'orders' => 0, 'free_orders' => 0, 'newly_free_orders' => 0, 'no_longer_free_orders' => 0, 'absorbed_shipping_cop' => 0, 'foregone_shipping_revenue_cop' => 0, 'revenue_cop' => 0, 'contribution_cop' => 0, 'orders_below_floor' => 0 );
		$by_zone = array_fill_keys( array_keys( $zones ), $totals );
		$min_order_rate = null;
		foreach ( $input['carts'] as $cart ) {
			$zone     = $zones[ $cart['zone'] ];
			$count    = $cart['count'];
			$order    = bsc_free_shipping_sim_order( $cart, $zone, $threshold );
			$baseline = bsc_free_shipping_sim_order( $cart, $zone, $current );
			$rate     = bsc_free_shipping_sim_rate( $order['contribution'], $order['revenue'] );
			$row      = array(
				'orders'                        => $count,
				'free_orders'                   => $order['free'] ? $count : 0,
				'newly_free_orders'             => $order['free'] && ! $baseline['free'] ? $count : 0,
				'no_longer_free_orders'         => ! $order['free'] && $baseline['free'] ? $count : 0,
				'absorbed_shipping_cop'         => $order['absorbed'] * $count,
				'foregone_shipping_revenue_cop' => $order['foregone'] * $count,
				'revenue_cop'                   => $order['revenue'] * $count,
				'contribution_cop'              => $order['contribution'] * $count,
				'orders_below_floor'            => null === $rate || $rate < $floor ? $count : 0,
			);
			foreach ( $row as $key => $value ) {
				$totals[ $key ]                    += $value;
				$by_zone[ $cart['zone'] ][ $key ] += $value;
			}
			if ( null !== $rate ) {
				$min_order_rate = null === $min_order_rate ? $rate : min( $min_order_rate, $rate );
			}
		}

		$failing = array();
		foreach ( $by_zone as $name => &$zone_totals ) {
			if ( 0 === $zone_totals['orders'] ) {
				$zone_totals += array( 'margin_rate' => null, 'contribution_per_order_cop' => null, 'passes_margin_floor' => null );
				continue;
			}
			$zone_rate    = bsc_free_shipping_sim_rate( $zone_totals['contribution_cop'], $zone_totals['revenue_cop'] );
			$zone_passes  = null !== $zone_rate && $zone_rate >= $floor;
			$zone_totals += array(
				'margin_rate'                => $zone_rate,
				'contribution_per_order_cop' => intdiv( $zone_totals['contribution_cop'], $zone_totals['orders'] ),
				'passes_margin_floor'        => $zone_passes,
			);
			if ( ! $zone_passes ) {
				$failing[] = $name;
			}
		}
		unset( $zone_totals );

		$rate   = bsc_free_shipping_sim_rate( $totals['contribution_cop'], $totals['revenue_cop'] );
		$breaks = null === $rate || $rate < $floor || array() !== $failing;
		if ( ! $breaks ) {
			$within[] = $threshold;
		}
		$scenarios[] = array( 'threshold_cop' => $threshold, 'is_current' => $threshold === $current ) + $totals + array(
			'margin_rate'                => $rate,
			'contribution_per_order_cop' => intdiv( $totals['contribution_cop'], $totals['orders'] ),
			'min_order_margin_rate'      => $min_order_rate,
			'breaks_margin_floor'        => $breaks,
			'failing_zones'              => $failing,
			'by_zone'                    => $by_zone,
		);
	}

	return $base + array(
		'ok'                       => true,
		'currency'                 => 'COP',
		'current_threshold_cop'    => $current,
		'minimum_margin_rate'      => $floor,
		'order_count'              => $orders,
		'zones'                    => $zones,
		'scenarios'                => $scenarios,
		'thresholds_within_floor'  => $within,
		'limitations'              => array(
			'Estática: no modela cambios de tamaño de carrito ni de conversión al mover el umbral.',
			'El margen es ingreso de mercancía neto de descuento más envío cobrado, menos coste de mercancía y transportista. No incluye impuestos, pasarela ni devoluciones.',
			'Un pedido sin ingreso no puede cumplir el piso.',
		),
	);
}
