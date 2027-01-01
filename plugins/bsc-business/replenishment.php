<?php
/**
 * OPS-02. Read-only reading of the replenishment suggestion: demand status, comparison with the
 * current low-stock rule and a look-back error. Nothing here creates orders or changes stock.
 */
defined( 'ABSPATH' ) || exit;

final class BSC_Business_Replenishment {
	/** Fewer observed days than this means the reference is new or has no usable history. */
	public const MIN_OBSERVED = 28;
	public const TEST_DAYS    = 28;
	/** Out-of-stock days inside the window from which the measured demand is flagged as censored. */
	public const CENSORED_DAYS = 7;
	/** Every suggested quantity waits for a person in purchasing. */
	public const APPROVAL = 'Pendiente de aprobación';

	public const STATUS = array(
		'measured' => 'Demanda medida',
		'censored' => 'Demanda censurada: medida solo en días con stock',
		'new'      => 'En revisión: referencia nueva',
		'stockout' => 'Agotado prolongado: demanda no medible',
		'unknown'  => 'Sin cifra de stock',
	);

	/** A long stock-out is missing evidence, not zero demand. */
	public static function status( array $demand, ?int $stock ): string {
		if ( null === $stock ) {
			return 'unknown';
		}
		if ( $demand['observed'] < self::MIN_OBSERVED ) {
			return 'new';
		}
		if ( $demand['days'] < 14 ) {
			return 'stockout';
		}
		return $demand['observed'] - $demand['days'] >= self::CENSORED_DAYS ? 'censored' : 'measured';
	}

	/** Current rule: reorder when stock is at or below the low-stock threshold. */
	public static function current_rule( ?int $stock, int $threshold ): ?bool {
		return null === $stock ? null : $stock <= max( 0, $threshold );
	}

	public static function compare( ?bool $rule, bool $model, string $status ): string {
		if ( null === $rule ) {
			return 'Sin cifra';
		}
		if ( ! in_array( $status, array( 'measured', 'censored' ), true ) && ! $model ) {
			return $rule ? 'Regla pide; falta evidencia' : 'Sin señal';
		}
		return $rule ? ( $model ? 'Ambas piden' : 'Solo la regla' ) : ( $model ? 'Solo el modelo' : 'Ninguna pide' );
	}

	/**
	 * Fit the rate on the days before the last TEST_DAYS observations, then compare it with what
	 * was sold on days with stock inside that window. Null when there was no usable training rate.
	 *
	 * @param array<string,int|null> $observations Date => stock at the observation.
	 * @param array<string,int>      $sales        Date => paid units.
	 */
	public static function backtest( array $observations, array $sales ): ?array {
		ksort( $observations );
		if ( count( $observations ) < self::MIN_OBSERVED ) {
			return null;
		}
		$test  = array_slice( $observations, -self::TEST_DAYS, null, true );
		$train = array_diff_key( $observations, $test );
		$fit   = BSC_Business_Purchasing::demand( $train, $sales );
		if ( null === $fit['rate'] ) {
			return null;
		}
		$expected = 0.0;
		$actual   = 0;
		$out      = 0;
		foreach ( $test as $day => $stock ) {
			if ( $stock > 0 ) {
				$expected += $fit['rate'];
				$actual   += $sales[ $day ] ?? 0;
			} else {
				++$out;
			}
		}
		return array(
			'expected' => round( $expected, 2 ), 'actual' => $actual, 'stockout_days' => $out,
			'error'    => $actual > 0 ? round( abs( $expected - $actual ) / $actual, 4 ) : null,
			'bias'     => $actual > 0 ? round( ( $expected - $actual ) / $actual, 4 ) : null,
		);
	}

	/**
	 * Replays the last TEST_DAYS under the suggested policy and under the current rule, starting from
	 * the stock observed on the first of those days. Demand on days with stock is what was sold; on
	 * stock-out days it is the rate fitted before the window (censored, counted as estimated).
	 * Simulated purchases are hypothetical: they only move numbers inside this function.
	 *
	 * The rule buys the purchase minimum when stock reaches the threshold. The model buys up to
	 * lead + review + safety days of demand when stock reaches lead + safety days. Both respect the
	 * minimum, the pack and, when given, a capital cap in hundredths of COP.
	 *
	 * @param array{lead:int,review:int,safety:int,pack:int,minimum:int,cost:int} $p
	 */
	public static function policy_backtest( array $observations, array $sales, array $p, int $threshold, ?int $cap = null ): ?array {
		ksort( $observations );
		if ( count( $observations ) < self::MIN_OBSERVED || $p['cost'] <= 0 || $p['pack'] <= 0 ) {
			return null;
		}
		$test = array_slice( $observations, -self::TEST_DAYS, null, true );
		$fit  = BSC_Business_Purchasing::demand( array_diff_key( $observations, $test ), $sales );
		$open = reset( $test );
		if ( null === $fit['rate'] || null === $open ) {
			return null;
		}
		$rate      = $fit['rate'];
		$demand    = array();
		$estimated = 0;
		foreach ( $test as $day => $stock ) {
			if ( null !== $stock && $stock > 0 ) {
				$demand[] = (float) ( $sales[ $day ] ?? 0 );
			} else {
				$demand[] = $rate;
				++$estimated;
			}
		}
		$minimum = max( $p['pack'], (int) ceil( $p['minimum'] / $p['pack'] ) * $p['pack'] );
		$run     = static function ( callable $order ) use ( $demand, $open, $p, $minimum, $cap ): array {
			$hand     = (float) max( 0, $open );
			$pipeline = array();
			$out      = array( 'stockout_days' => 0, 'lost_units' => 0.0, 'simulated_orders' => 0, 'spent' => 0, 'capped' => 0 );
			$held     = 0.0;
			foreach ( $demand as $i => $want ) {
				$hand += $pipeline[ $i ] ?? 0;
				$sold  = min( $hand, $want );
				if ( $want - $sold > 0.000001 || $hand <= 0 ) {
					++$out['stockout_days'];
				}
				$out['lost_units'] += $want - $sold;
				$hand              -= $sold;
				$held              += $hand;
				$position = $hand + array_sum( array_filter( $pipeline, static fn( $k ) => $k > $i, ARRAY_FILTER_USE_KEY ) );
				$qty      = $order( $position );
				if ( $qty <= 0 ) {
					continue;
				}
				$qty = max( $minimum, (int) ceil( $qty / $p['pack'] ) * $p['pack'] );
				if ( null !== $cap ) {
					$qty = min( $qty, intdiv( intdiv( max( 0, $cap - $out['spent'] ), $p['cost'] ), $p['pack'] ) * $p['pack'] );
					if ( $qty < $minimum ) {
						++$out['capped'];
						continue;
					}
				}
				$arrive              = $i + max( 1, $p['lead'] );
				$pipeline[ $arrive ] = ( $pipeline[ $arrive ] ?? 0 ) + $qty;
				$out['spent']       += $qty * $p['cost'];
				++$out['simulated_orders'];
			}
			$out['lost_units'] = round( $out['lost_units'], 2 );
			$out['avg_stock']  = round( $held / count( $demand ), 2 );
			$out['capital']    = (int) round( $held / count( $demand ) * $p['cost'] );
			return $out;
		};
		$model = $run(
			static function ( float $position ) use ( $rate, $p ): float {
				return $position <= $rate * ( $p['lead'] + $p['safety'] ) ? $rate * ( $p['lead'] + $p['review'] + $p['safety'] ) - $position : 0;
			}
		);
		$rule  = $run( static fn( float $position ): float => $position <= max( 0, $threshold ) ? 1 : 0 );
		return array(
			'days'          => count( $demand ), 'estimated_days' => $estimated, 'rate' => round( $rate, 4 ),
			'model'         => $model, 'rule' => $rule,
			'avoided'       => $rule['stockout_days'] - $model['stockout_days'],
			'extra_capital' => $model['capital'] - $rule['capital'],
		);
	}

	/**
	 * Adds the read-only fields to an evaluated row. A new reference keeps no automatic quantity:
	 * a figure fitted on less than MIN_OBSERVED days would be invented. Manual demand is a person's figure.
	 */
	public static function annotate( array $row, array $demand, array $observations, array $sales, int $threshold, ?array $quote = null ): array {
		$status = self::status( $demand, $row['stock'] );
		if ( 'new' === $status && isset( $row['qty'] ) && empty( $row['manual'] ) ) {
			unset( $row['qty'], $row['target'], $row['gap'] );
			$row['reason'] = self::STATUS['new'];
		}
		$rule   = self::current_rule( $row['stock'], $threshold );
		$policy = null;
		if ( $quote && ! empty( $row['cost'] ) && $row['cost'] > 0 ) {
			$policy = self::policy_backtest(
				$observations, $sales,
				array( 'lead' => (int) $quote['lead'], 'review' => (int) $quote['review'], 'safety' => (int) $quote['safety'], 'pack' => (int) $quote['pack'], 'minimum' => (int) $quote['minimum'], 'cost' => (int) $row['cost'] ),
				$threshold
			);
		}
		return $row + array(
			'status'   => $status,
			'rule'     => $rule,
			'compare'  => self::compare( $rule, isset( $row['qty'] ), $status ),
			'backtest' => self::backtest( $observations, $sales ),
			'policy'   => $policy,
			'approval' => isset( $row['qty'] ) ? self::APPROVAL : null,
		);
	}

	/** Aggregate counts for the summary line. */
	public static function summary( array $rows ): array {
		$out = array_fill_keys( array_keys( self::STATUS ), 0 ) + array(
			'only_model' => 0, 'only_rule' => 0, 'both' => 0, 'errors' => array(), 'pending' => 0,
			'policy_refs' => 0, 'model_stockout_days' => 0, 'rule_stockout_days' => 0, 'model_capital' => 0, 'rule_capital' => 0,
		);
		foreach ( $rows as $r ) {
			++$out[ $r['status'] ?? 'unknown' ];
			$key = array( 'Solo el modelo' => 'only_model', 'Solo la regla' => 'only_rule', 'Ambas piden' => 'both' )[ $r['compare'] ?? '' ] ?? null;
			if ( $key ) {
				++$out[ $key ];
			}
			if ( isset( $r['backtest']['error'] ) ) {
				$out['errors'][] = $r['backtest']['error'];
			}
			if ( self::APPROVAL === ( $r['approval'] ?? null ) ) {
				++$out['pending'];
			}
			if ( isset( $r['policy']['model'] ) ) {
				++$out['policy_refs'];
				foreach ( array( 'model', 'rule' ) as $side ) {
					$out[ $side . '_stockout_days' ] += $r['policy'][ $side ]['stockout_days'];
					$out[ $side . '_capital' ]       += $r['policy'][ $side ]['capital'];
				}
			}
		}
		sort( $out['errors'] );
		$n = count( $out['errors'] );
		$out['median_error'] = $n ? ( $out['errors'][ intdiv( $n - 1, 2 ) ] + $out['errors'][ intdiv( $n, 2 ) ] ) / 2 : null;
		unset( $out['errors'] );
		return $out;
	}
}
