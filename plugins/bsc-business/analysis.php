<?php
/** Calculations over complete store-local calendar days. No network or database access. */
defined( 'ABSPATH' ) || exit;

final class BSC_Business_Analysis {
	public const CHANNELS = array( 'web', 'showroom', 'talleres', 'mixto', 'otros' );
	public const EVENTS   = array( 'view_item_list', 'view_item', 'add_to_cart', 'view_cart', 'begin_checkout', 'search', 'search_no_results', 'abandoned_cart_capture', 'abandoned_cart_email', 'abandoned_cart_recovered' );
	public const LEDGER   = array( 'orders' => 0, 'paid' => 0.0, 'refunds' => 0, 'returned' => 0.0 );
	public const WEB     = array( 'created' => 0, 'confirmed' => 0, 'failed' => 0, 'cancelled' => 0, 'unconfirmed' => 0 );
	public const DAYS     = 84;

	/** Prevent an inconsistent calculation from replacing a valid daily report. */
	public static function reconcile( array $report ): void {
		$bi = $report['insights'];
		$total = self::total( $report['days'] );
		$timed = array_sum( array_column( $bi['hours']['all'] ?? array(), 'orders' ) );
		if ( $total['orders'] !== $timed + $bi['missing_time'] ) {
			throw new RuntimeException( 'business_hour_totals' );
		}
		$sales = array_sum( array_column( $report['products'], 'line_sales' ) );
		$units = array_sum( array_column( $report['products'], 'units' ) );
		foreach ( $bi['ranks'] as $group ) {
			if ( $units !== array_sum( array_column( $group, 'units' ) ) ||
				abs( $sales - array_sum( array_column( $group, 'sales' ) ) ) > 0.01 ) {
				throw new RuntimeException( 'business_product_totals' );
			}
		}
	}

	public static function total( array $days, ?string $channel = null ): array {
		$total = self::LEDGER;
		foreach ( $days as $day ) {
			foreach ( $day['channels'] as $key => $row ) {
				if ( null !== $channel && $key !== $channel ) {
					continue;
				}
				foreach ( self::LEDGER as $measure => $_ ) {
					$total[ $measure ] += $row[ $measure ];
				}
			}
		}
		$total['net']    = $total['paid'] - $total['returned'];
		$total['ticket'] = $total['orders'] ? $total['paid'] / $total['orders'] : null;
		return $total;
	}

	public static function period( array $days ): array {
		$events = array_fill_keys( self::EVENTS, 0 );
		$checkout = self::WEB;
		$coverage = 0;
		foreach ( $days as $day ) {
			foreach ( self::WEB as $key => $_ ) {
				$checkout[ $key ] += $day['checkout'][ $key ];
			}
			if ( null !== $day['events'] ) {
				++$coverage;
				foreach ( $events as $key => $value ) {
					$events[ $key ] += $day['events'][ $key ];
				}
			}
		}
		$channels = array();
		foreach ( self::CHANNELS as $channel ) {
			$channels[ $channel ] = self::total( $days, $channel );
		}
		return array(
			'from'          => array_key_first( $days ),
			'to'            => array_key_last( $days ),
			'total'         => self::total( $days ),
			'channels'      => $channels,
			'checkout'      => $checkout,
			'observed_days' => $coverage,
			'events'        => $coverage ? $events : null,
		);
	}

	/** Exact change in cash: value order volume at the old ticket and ticket at current volume. */
	public static function drivers( array $current, array $prior ): ?array {
		if ( ! $current['orders'] || ! $prior['orders'] ) {
			return null;
		}
		$effects = array(
			'orders'  => ( $current['orders'] - $prior['orders'] ) * $prior['ticket'],
			'ticket'  => $current['orders'] * ( $current['ticket'] - $prior['ticket'] ),
			'refunds' => $prior['returned'] - $current['returned'],
		);
		uasort( $effects, static fn( $x, $y ) => abs( $y ) <=> abs( $x ) );
		return $effects;
	}

	/** Compare one-week-ahead estimates on the last four complete weeks without future data. */
	public static function forecast( array $weeks ): ?array {
		if ( 12 !== count( $weeks ) || array_sum( array_column( $weeks, 'orders' ) ) < 24 ||
			count( array_filter( array_column( $weeks, 'orders' ) ) ) < 8 ) {
			return null;
		}
		$result = self::project( array_column( $weeks, 'net' ) );
		$result['next_net'] = $result['estimate'];
		unset( $result['estimate'] );
		return $result;
	}

	/** Same rolling comparison for weekly sales volume, independently for each group. */
	public static function unit_forecast( array $weekly, int $orders ): ?array {
		if ( 12 !== count( $weekly ) || $orders < 24 || count( array_filter( $weekly ) ) < 8 ) {
			return null;
		}
		return self::project( $weekly );
	}

	private static function project( array $net ): array {
		$errors = array( 'media_4' => 0.0, 'ultima' => 0.0 );
		for ( $i = 8; $i < 12; ++$i ) {
			$errors['media_4'] += abs( $net[ $i ] - array_sum( array_slice( $net, $i - 4, 4 ) ) / 4 ) / 4;
			$errors['ultima'] += abs( $net[ $i ] - $net[ $i - 1 ] ) / 4;
		}
		$method = $errors['media_4'] <= $errors['ultima'] ? 'media_4' : 'ultima';
		return array(
			'method'   => $method,
			'estimate' => 'media_4' === $method ? array_sum( array_slice( $net, -4 ) ) / 4 : end( $net ),
			'mae'      => $errors[ $method ],
			'errors'   => $errors,
		);
	}

	/** Stock is a current snapshot. Avoid inferring how long an item has been unavailable. */
	public static function opportunities( array $products ): array {
		$groups = array();
		$out = array();
		$low = array();
		foreach ( $products as $id => $p ) {
			if ( ! $p['listed'] ) {
				continue;
			}
			if ( ! $p['available'] ) {
				$out[] = $id;
				continue;
			}
			if ( null === $p['stock'] || $p['stock'] <= 0 ) {
				continue;
			}
			if ( $p['stock'] <= 2 || $p['units'] >= 4 * $p['stock'] ) {
				$low[] = $id;
			} elseif ( $p['price'] > 0 ) {
				foreach ( $p['categories'] as $group ) {
					$groups[ $group ][] = $id;
				}
			}
		}
		$rank = static function ( int $a, int $b ) use ( $products ): int {
			$x = $products[ $a ];
			$y = $products[ $b ];
			return ( $y['units'] <=> $x['units'] ) ?: ( $y['views'] <=> $x['views'] ) ?: ( $a <=> $b );
		};
		usort( $out, $rank );
		usort( $low, $rank );
		$options = array();
		foreach ( $out as $id ) {
			$p = $products[ $id ];
			$matches = array();
			foreach ( $p['categories'] as $group ) {
				foreach ( $groups[ $group ] ?? array() as $other ) {
					$gap = abs( $products[ $other ]['price'] - $p['price'] );
					if ( $gap * 100 <= 15 * $p['price'] ) {
						$matches[ $other ] = $gap;
					}
				}
			}
			asort( $matches, SORT_NUMERIC );
			$options[ $id ] = array_slice( array_keys( $matches ), 0, 2 );
		}
		return array( 'out' => $out, 'low' => $low, 'options' => $options );
	}
}
