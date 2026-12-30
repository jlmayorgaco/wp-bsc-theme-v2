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

	public const STATUS = array(
		'measured' => 'Demanda medida',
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
		return $demand['days'] < 14 ? 'stockout' : 'measured';
	}

	/** Current rule: reorder when stock is at or below the low-stock threshold. */
	public static function current_rule( ?int $stock, int $threshold ): ?bool {
		return null === $stock ? null : $stock <= max( 0, $threshold );
	}

	public static function compare( ?bool $rule, bool $model, string $status ): string {
		if ( null === $rule ) {
			return 'Sin cifra';
		}
		if ( 'measured' !== $status && ! $model ) {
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

	/** Adds the read-only fields to an evaluated row. */
	public static function annotate( array $row, array $demand, array $observations, array $sales, int $threshold ): array {
		$status = self::status( $demand, $row['stock'] );
		$rule   = self::current_rule( $row['stock'], $threshold );
		return $row + array(
			'status'   => $status,
			'rule'     => $rule,
			'compare'  => self::compare( $rule, isset( $row['qty'] ), $status ),
			'backtest' => self::backtest( $observations, $sales ),
		);
	}

	/** Aggregate counts for the summary line. */
	public static function summary( array $rows ): array {
		$out = array_fill_keys( array_keys( self::STATUS ), 0 ) + array( 'only_model' => 0, 'only_rule' => 0, 'both' => 0, 'errors' => array() );
		foreach ( $rows as $r ) {
			++$out[ $r['status'] ?? 'unknown' ];
			$key = array( 'Solo el modelo' => 'only_model', 'Solo la regla' => 'only_rule', 'Ambas piden' => 'both' )[ $r['compare'] ?? '' ] ?? null;
			if ( $key ) {
				++$out[ $key ];
			}
			if ( isset( $r['backtest']['error'] ) ) {
				$out['errors'][] = $r['backtest']['error'];
			}
		}
		sort( $out['errors'] );
		$n = count( $out['errors'] );
		$out['median_error'] = $n ? ( $out['errors'][ intdiv( $n - 1, 2 ) ] + $out['errors'][ intdiv( $n, 2 ) ] ) / 2 : null;
		unset( $out['errors'] );
		return $out;
	}
}
