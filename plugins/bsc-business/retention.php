<?php
/**
 * BI-05: pure helpers for repurchase spacing, rotation and lost service.
 * Aggregates only. Missing data is reported as null, never as zero.
 */
defined( 'ABSPATH' ) || exit;

final class BSC_Business_Retention {
	/** Minimum accounts with two or more purchase days before a typical gap is shown. */
	public const MIN_ACCOUNTS = 20;
	/** Minimum observed in-stock days before a rotation or demand rate is shown. */
	public const MIN_DAYS = 14;

	/** Nearest-rank percentile over a sorted list. */
	private static function percentile( array $sorted, float $p ): float {
		$rank = (int) ceil( $p * count( $sorted ) );
		return (float) $sorted[ max( 0, min( count( $sorted ) - 1, $rank - 1 ) ) ];
	}

	/**
	 * Days between consecutive purchase days. One entry per account so frequent buyers weigh once.
	 *
	 * @param array<int, int[]> $gaps_by_account Gaps in days for each account with 2+ purchase days.
	 */
	public static function spacing( array $gaps_by_account ): array {
		$gaps_by_account = array_values( array_filter( $gaps_by_account ) );
		$all = array_merge( array(), ...$gaps_by_account );
		$buckets = array( 'd30' => 0, 'd60' => 0, 'd90' => 0, 'over' => 0 );
		foreach ( $all as $gap ) {
			++$buckets[ $gap <= 30 ? 'd30' : ( $gap <= 60 ? 'd60' : ( $gap <= 90 ? 'd90' : 'over' ) ) ];
		}
		$out = array(
			'accounts' => count( $gaps_by_account ), 'gaps' => count( $all ), 'buckets' => $buckets,
			'median' => null, 'p25' => null, 'p75' => null, 'enough' => false,
		);
		if ( count( $gaps_by_account ) < self::MIN_ACCOUNTS ) {
			return $out;
		}
		sort( $all, SORT_NUMERIC );
		$n = count( $all );
		$out['median'] = ( $all[ intdiv( $n, 2 ) ] + $all[ intdiv( $n - 1, 2 ) ] ) / 2.0;
		$out['p25'] = self::percentile( $all, 0.25 );
		$out['p75'] = self::percentile( $all, 0.75 );
		$out['enough'] = true;
		return $out;
	}

	/**
	 * Rotation and lost service for one reference.
	 * Stock is observed once a day. Days without an observation stay unknown, not out of stock.
	 *
	 * @param array<string,int|float> $observed Day => sellable stock at the daily observation.
	 * @param array<string,int>       $sales    Day => units sold.
	 */
	public static function service( array $observed, array $sales, int $window ): array {
		$available = 0;
		$out = 0;
		$units = 0;
		$stock_sum = 0.0;
		foreach ( $observed as $day => $stock ) {
			if ( ! is_numeric( $stock ) ) {
				continue;
			}
			if ( $stock > 0 ) {
				++$available;
				$stock_sum += $stock;
				$units += (int) ( $sales[ $day ] ?? 0 );
			} else {
				++$out;
			}
		}
		$seen = $available + $out;
		$row = array(
			'observed' => $seen, 'window' => $window, 'available_days' => $available, 'out_days' => $out,
			'units' => $units, 'avg_stock' => $available ? $stock_sum / $available : null,
			'rotation' => null, 'rotation_30' => null, 'rate' => null, 'lost_days' => null, 'ranked' => false,
		);
		if ( $available < self::MIN_DAYS ) {
			// Too little exposure: no rotation, no demand rate and no ranking.
			return $row;
		}
		$row['rate'] = $units / $available;
		$row['rotation'] = $units / $row['avg_stock'];
		$row['rotation_30'] = $row['rotation'] * 30 / $available;
		$row['ranked'] = true;
		// Days out of stock only count as lost service when the reference sold while available.
		$row['lost_days'] = $units > 0 ? $out : ( $out ? null : 0 );
		return $row;
	}

	/** Summarise every reference. Failed orders by stock have no structured source, so they stay null. */
	public static function summary( array $history, array $units, array $names, int $window ): array {
		$rows = array();
		$totals = array( 'refs' => 0, 'ranked' => 0, 'with_loss' => 0, 'lost_days' => 0, 'unobserved' => 0 );
		foreach ( $names as $ref => $name ) {
			$obs = $history[ $ref ] ?? array();
			if ( ! $obs ) {
				++$totals['unobserved'];
				continue;
			}
			$row = self::service( $obs, $units[ $ref ] ?? array(), $window ) + array( 'name' => $name );
			$rows[ $ref ] = $row;
			++$totals['refs'];
			$totals['ranked'] += (int) $row['ranked'];
			if ( $row['lost_days'] ) {
				++$totals['with_loss'];
				$totals['lost_days'] += $row['lost_days'];
			}
		}
		uasort( $rows, static fn( $a, $b ) => array( (int) $b['ranked'], $b['rotation'] ?? -1 ) <=> array( (int) $a['ranked'], $a['rotation'] ?? -1 ) );
		return array( 'rows' => $rows, 'totals' => $totals, 'failed_by_stock' => null, 'window' => $window );
	}
}
