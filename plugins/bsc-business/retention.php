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
	/** Minimum accounts with the full window before a cohort repurchase rate is shown. */
	public const MIN_COHORT = 10;
	public const WINDOWS = array( 30, 60, 90 );

	/**
	 * Repurchase rate per cohort and window. The denominator is the accounts that already had the
	 * whole window; below MIN_COHORT the rate is withheld ("Muestra insuficiente"), not rounded to zero.
	 *
	 * @param array<string,array<int,array{eligible:int,repeat:int}>> $cohorts Month => window => counts.
	 * @param array<string,int>                                         $sizes   Month => new accounts.
	 * @return list<array{cohort:string,size:int,window:int,eligible:int,repeat:int,rate:?float,status:string}>
	 */
	public static function cohort_rates( array $cohorts, array $sizes ): array {
		$rows = array();
		foreach ( $cohorts as $month => $windows ) {
			foreach ( self::WINDOWS as $length ) {
				$cell = $windows[ $length ] ?? array( 'eligible' => 0, 'repeat' => 0 );
				$status = ! $cell['eligible'] ? 'open' : ( $cell['eligible'] < self::MIN_COHORT ? 'insufficient' : 'ok' );
				$rows[] = array(
					'cohort' => (string) $month, 'size' => (int) ( $sizes[ $month ] ?? 0 ), 'window' => $length,
					'eligible' => (int) $cell['eligible'], 'repeat' => (int) $cell['repeat'],
					'rate' => 'ok' === $status ? $cell['repeat'] / $cell['eligible'] : null, 'status' => $status,
				);
			}
		}
		return $rows;
	}

	/**
	 * Every paid order of a window is an account order, a guest order or one refunded to zero.
	 * Orders and paid amount per channel must match the bridge rows (BI-01) of the same window.
	 *
	 * @param array $window  Insights window: orders, accounts, guests, refunded, channels[ch]{orders,paid}.
	 * @param array $channels Bridge input for the window: channel => {orders, paid|sales}.
	 */
	public static function bridge_check( array $window, array $channels ): array {
		$diff = array();
		if ( $window['orders'] !== $window['accounts'] + $window['guests'] + $window['refunded'] ) {
			$diff[] = 'clases';
		}
		$orders = 0;
		$paid = 0.0;
		foreach ( array_unique( array_merge( array_keys( $channels ), array_keys( $window['channels'] ) ) ) as $ch ) {
			$row = $channels[ $ch ] ?? array( 'orders' => 0, 'paid' => 0.0 );
			$mine = $window['channels'][ $ch ] ?? array( 'orders' => 0, 'paid' => 0.0 );
			$sales = (float) ( $row['paid'] ?? $row['sales'] ?? 0 );
			$orders += (int) $row['orders'];
			$paid += $sales;
			if ( (int) $row['orders'] !== $mine['orders'] || abs( $sales - $mine['paid'] ) > 0.01 ) {
				$diff[] = (string) $ch;
			}
		}
		if ( $orders !== $window['orders'] || abs( $paid - $window['paid'] ) > 0.01 ) {
			$diff[] = 'total';
		}
		return array( 'matches' => ! $diff, 'differences' => $diff, 'orders' => $orders, 'paid' => round( $paid, 2 ) );
	}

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
	 * @param int|null                $stock    Current sellable stock; null is unknown, never zero.
	 * @param array<string,int>|null  $requests Day => purchase attempts rejected for lack of stock (DW-07).
	 *                                          Only days the log covers are present; null when there is no log.
	 * @param float|null              $price    Average paid price per unit in COP, for the money estimate.
	 */
	public static function service( array $observed, array $sales, int $window, ?int $stock = null, ?array $requests = null, ?float $price = null ): array {
		$available = 0;
		$out = 0;
		$units = 0;
		$stock_sum = 0.0;
		$asked = null;
		$attempts = null;
		foreach ( $observed as $day => $level ) {
			if ( ! is_numeric( $level ) ) {
				continue;
			}
			if ( $level > 0 ) {
				++$available;
				$stock_sum += $level;
				$units += (int) ( $sales[ $day ] ?? 0 );
			} else {
				++$out;
				if ( null !== $requests && array_key_exists( $day, $requests ) ) {
					$asked = ( $asked ?? 0 ) + ( $requests[ $day ] > 0 ? 1 : 0 );
					$attempts = ( $attempts ?? 0 ) + max( 0, (int) $requests[ $day ] );
				}
			}
		}
		$seen = $available + $out;
		// OPS-02 reading of the same evidence: censored when the stock-outs hide part of the demand.
		$status = class_exists( 'BSC_Business_Replenishment' ) ?
			BSC_Business_Replenishment::status( array( 'observed' => $seen, 'days' => $available ), $stock ) : null;
		$row = array(
			'observed' => $seen, 'window' => $window, 'available_days' => $available, 'out_days' => $out,
			'units' => $units, 'avg_stock' => $available ? $stock_sum / $available : null,
			'rotation' => null, 'rotation_30' => null, 'rate' => null, 'lost_days' => null, 'ranked' => false,
			'stock' => $stock, 'days_inventory' => null, 'demand_status' => $status,
			'request_days' => $asked, 'requests' => $attempts,
			'lost_units' => null, 'lost_sales' => null, 'estimate' => true,
		);
		if ( $available < self::MIN_DAYS ) {
			// Too little exposure: no rotation, no demand rate, no lost-sales estimate and no ranking.
			return $row;
		}
		$row['rate'] = $units / $available;
		$row['rotation'] = $units / $row['avg_stock'];
		$row['rotation_30'] = $row['rotation'] * 30 / $available;
		$row['ranked'] = true;
		// Unknown stock stays unknown. Without sales there is no rate to divide by.
		if ( null !== $stock && $row['rate'] > 0 ) {
			$row['days_inventory'] = max( 0, $stock ) / $row['rate'];
		}
		// Out days are lost service when the reference sold while available or a rejected attempt shows demand.
		$row['lost_days'] = $units > 0 ? $out : ( $asked ? $asked : ( $out ? null : 0 ) );
		// OPS-02 censored-demand method: on a stock-out day the demand is the rate measured on days with stock.
		if ( ! $out ) {
			$row['lost_units'] = 0.0;
			$row['lost_sales'] = 0;
		} elseif ( $row['rate'] > 0 ) {
			$row['lost_units'] = round( $row['rate'] * $out, 2 );
			$row['lost_sales'] = null === $price ? null : (int) round( $row['lost_units'] * $price );
		}
		return $row;
	}

	/**
	 * Summarise every reference.
	 *
	 * @param array<string,int|null> $stock   Ref => current stock (missing or null = unknown).
	 * @param array<string,float>    $prices  Ref => average paid COP per unit.
	 * @param array                  $signals DW-07 rejected attempts: ['from' => first logged day, 'log' => day => ref => n].
	 */
	public static function summary( array $history, array $units, array $names, int $window, array $stock = array(), array $prices = array(), array $signals = array() ): array {
		$rows = array();
		$totals = array(
			'refs' => 0, 'ranked' => 0, 'with_loss' => 0, 'lost_days' => 0, 'unobserved' => 0, 'unknown_stock' => 0,
			'estimated_refs' => 0, 'lost_units' => 0.0, 'lost_sales' => 0, 'unpriced_refs' => 0, 'censored' => 0,
		);
		$from = isset( $signals['from'] ) && is_string( $signals['from'] ) ? $signals['from'] : null;
		$log = is_array( $signals['log'] ?? null ) ? $signals['log'] : array();
		$failed = null;
		foreach ( $names as $ref => $name ) {
			$obs = $history[ $ref ] ?? array();
			if ( ! $obs ) {
				++$totals['unobserved'];
				continue;
			}
			$requests = null;
			if ( null !== $from ) {
				$requests = array();
				foreach ( array_keys( $obs ) as $day ) {
					if ( $day >= $from ) {
						$requests[ $day ] = (int) ( $log[ $day ][ $ref ] ?? 0 );
					}
				}
			}
			$current = isset( $stock[ $ref ] ) ? (int) $stock[ $ref ] : null;
			$row = self::service( $obs, $units[ $ref ] ?? array(), $window, $current, $requests, $prices[ $ref ] ?? null ) + array( 'name' => $name );
			$rows[ $ref ] = $row;
			++$totals['refs'];
			$totals['ranked'] += (int) $row['ranked'];
			$totals['unknown_stock'] += (int) ( null === $current );
			$totals['censored'] += (int) ( 'censored' === $row['demand_status'] );
			if ( null !== $row['requests'] ) {
				$failed = ( $failed ?? 0 ) + $row['requests'];
			}
			if ( $row['lost_days'] ) {
				++$totals['with_loss'];
				$totals['lost_days'] += $row['lost_days'];
			}
			if ( $row['lost_units'] ) {
				++$totals['estimated_refs'];
				$totals['lost_units'] += $row['lost_units'];
				if ( null === $row['lost_sales'] ) {
					++$totals['unpriced_refs'];
				} else {
					$totals['lost_sales'] += $row['lost_sales'];
				}
			}
		}
		$totals['lost_units'] = round( $totals['lost_units'], 2 );
		uasort( $rows, static fn( $a, $b ) => array( (int) $b['ranked'], $b['rotation'] ?? -1 ) <=> array( (int) $a['ranked'], $a['rotation'] ?? -1 ) );
		// Rejected attempts on observed stock-out days; null without a DW-07 log, never zero.
		return array( 'rows' => $rows, 'totals' => $totals, 'failed_by_stock' => $failed, 'requests_from' => $from, 'window' => $window );
	}
}
