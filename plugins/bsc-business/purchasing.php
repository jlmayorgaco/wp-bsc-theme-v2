<?php
/** Conservative purchasing scenarios. Money is stored as integer hundredths of COP. */
defined( 'ABSPATH' ) || exit;

final class BSC_Business_Purchasing {
	public const HISTORY = 56;
	public const HORIZON = 90;

	/** Stock is measured at the daily observation. Sales on other days do not enter the rate. */
	public static function demand( array $observations, array $sales ): array {
		$days = 0;
		$units = 0;
		foreach ( $observations as $day => $stock ) {
			if ( $stock > 0 ) {
				++$days;
				$units += $sales[ $day ] ?? 0;
			}
		}
		return array(
			'observed' => count( $observations ), 'days' => $days, 'units' => $units,
			'rate' => $days >= 14 ? (float) $units / $days : null,
		);
	}

	/** A replenishment cannot capture sales missed while the shipment is in transit. */
	public static function evaluate( array $item, array $q, array $demand, DateTimeImmutable $today ): array {
		$base = array( 'demand' => $demand, 'stock' => $item['stock'], 'name' => $item['name'] );
		if ( ! $q ) {
			return $base + array( 'reason' => 'Sin cotización' );
		}
		$cost = (int) round( $q['cost'] * $q['fx'] ) + $q['logistics'];
		$margin = $q['price'] - $q['variable'] - $cost;
		$rate = null !== $q['monthly'] ? $q['monthly'] / 30 : $demand['rate'];
		$base += array(
			'supplier' => $q['supplier'], 'cost' => $cost, 'unit_margin' => $margin,
			'manual' => null !== $q['monthly'], 'rate' => $rate, 'lead' => $q['lead'],
			'incoming' => $q['incoming'], 'eta' => $q['eta'], 'pack' => $q['pack'],
			'minimum' => (int) ceil( $q['minimum'] / $q['pack'] ) * $q['pack'],
		);
		$stop = static fn( $reason ) => $base + array( 'reason' => $reason );
		if ( ! $item['active'] || null === $item['stock'] ) {
			return $stop( 'Revisar referencia o stock' );
		}
		if ( $q['expires'] < $today->format( 'Y-m-d' ) ) {
			return $stop( 'Cotización vencida' );
		}
		if ( $cost <= 0 || $margin <= 0 ) {
			return $stop( 'Sin margen positivo' );
		}
		if ( null === $rate ) {
			return $stop( 'Falta historial o demanda manual' );
		}
		if ( $rate <= 0 ) {
			return $stop( 'Sin demanda observada' );
		}
		if ( $q['lead'] >= self::HORIZON ) {
			return $stop( 'Entrega fuera de 90 días' );
		}
		$lead = $q['lead'];
		$stock = $item['stock'];
		$eta = null;
		if ( $q['incoming'] ) {
			if ( $q['eta'] <= $today->format( 'Y-m-d' ) ) {
				return $stop( 'Confirmar recepción pendiente' );
			}
			$eta = $today->diff( $today->modify( $q['eta'] ) )->days;
		}
		// Simulate only demand from today onward. A negative balance never becomes a backorder.
		$remaining = static function ( int $end ) use ( $stock, $rate, $eta, $q ): float {
			if ( null === $eta || $eta > $end ) {
				return max( 0, $stock - $rate * $end );
			}
			return max( 0, max( 0, $stock - $rate * $eta ) + $q['incoming'] - $rate * ( $end - $eta ) );
		};
		$at_arrival = $remaining( $lead );
		$end = min( self::HORIZON, $lead + $q['review'] + $q['safety'] );
		// If a shipment arrives after the new purchase, preserve the uncovered interval before it.
		$need = static function ( int $to ) use ( $at_arrival, $rate, $lead, $eta, $q ): float {
			$units = $rate * ( $to - $lead ) - $at_arrival;
			if ( null !== $eta && $eta > $lead && $eta < $to ) {
				$units -= min( $q['incoming'], $rate * ( $to - $eta ) );
			}
			return max( 0, $units );
		};
		$target = (int) ceil( $need( $end ) - 0.000001 );
		$capacity = (int) floor( $need( self::HORIZON ) + 0.000001 );
		$pack = $q['pack'];
		$qty = min( intdiv( $capacity, $pack ) * $pack, max( $base['minimum'], (int) ceil( $target / $pack ) * $pack ) );
		if ( ! $target ) {
			return $stop( 'Stock suficiente' );
		}
		if ( $qty < $base['minimum'] ) {
			return $stop( 'Mínimo supera demanda a 90 días' );
		}
		return $base + array(
			'reason' => 'Evaluar compra', 'qty' => $qty, 'target' => $target,
			'gap' => max( 0, (int) ceil( $rate * $lead - $stock - ( null !== $eta && $eta <= $lead ? $q['incoming'] : 0 ) + $at_arrival - 0.000001 ) ),
		);
	}

	/** Integer lots. Exact Pareto frontier with bounded work; fall back to a labelled feasible plan. */
	public static function allocate( array $rows, int $budget ): array {
		$empty = array( 'budget' => $budget, 'spent' => 0, 'margin' => 0, 'buy' => array(), 'method' => 'exact' );
		$items = array_filter( $rows, static fn( $r ) => isset( $r['qty'] ) && $r['minimum'] * $r['cost'] <= $budget );
		uasort( $items, static fn( $a, $b ) => ( $b['unit_margin'] / $b['cost'] <=> $a['unit_margin'] / $a['cost'] ) ?: ( $b['gap'] <=> $a['gap'] ) );
		$greedy = $empty;
		$full = true;
		foreach ( $items as $ref => $r ) {
			$can = intdiv( $budget - $greedy['spent'], $r['cost'] );
			$n = min( $r['qty'], intdiv( $can, $r['pack'] ) * $r['pack'] );
			if ( $n !== $r['qty'] ) {
				$full = false;
			}
			if ( $n >= $r['minimum'] ) {
				$greedy['buy'][ $ref ] = $n;
				$greedy['spent'] += $n * $r['cost'];
				$greedy['margin'] += $n * $r['unit_margin'];
			}
		}
		if ( $full ) {
			return $greedy;
		}
		$greedy['method'] = 'ratio';
		$states = array( 0 => array( 0, array() ) );
		$work = 0;
		foreach ( $items as $ref => $r ) {
			$next = $states;
			foreach ( $states as $spent => [ $value, $buy ] ) {
				$max = min( $r['qty'], intdiv( $budget - $spent, $r['cost'] ) );
				for ( $n = $r['minimum']; $n <= $max; $n += $r['pack'] ) {
					if ( ++$work > 60000 || count( $next ) > 2000 || count( $buy ) > 60 ) {
						return $greedy;
					}
					$amount = $spent + $r['cost'] * $n;
					$gain = $value + $r['unit_margin'] * $n;
					if ( $gain > ( $next[ $amount ][0] ?? -1 ) ) {
						$next[ $amount ] = array( $gain, $buy + array( $ref => $n ) );
					}
				}
			}
			ksort( $next, SORT_NUMERIC );
			$states = array();
			$best = -1;
			foreach ( $next as $spent => $state ) {
				if ( $state[0] > $best ) {
					$states[ $spent ] = $state;
					$best = $state[0];
				}
			}
		}
		$spent = array_key_last( $states );
		[ $margin, $buy ] = $states[ $spent ];
		return compact( 'spent', 'margin', 'buy' ) + $empty;
	}
}
