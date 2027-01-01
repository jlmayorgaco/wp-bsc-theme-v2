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

	/**
	 * Sales bridge in whole COP between two homogeneous windows, channel by channel.
	 * Same convention as drivers(): order change valued at the channel's old ticket, split into
	 * store-wide volume (old share) and mix (share shift); ticket takes the rest of the sales change.
	 * Channels missing in a window count as zero (new or gone). Percentages without a base are null.
	 * Optional sessions split each channel's order change into traffic and conversion.
	 */
	public static function bridge( array $prior, array $current ): array {
		$keys = array_values( array_unique( array_merge( array_keys( $prior ), array_keys( $current ) ) ) );
		$missing = array();
		$rows = array( 'prior' => array(), 'current' => array() );
		foreach ( array( 'prior' => $prior, 'current' => $current ) as $period => $channels ) {
			foreach ( $keys as $key ) {
				$rows[ $period ][ $key ] = self::bridge_row( $channels[ $key ] ?? null, $period . '.' . $key, $missing );
			}
		}
		$has_sessions = array_filter( array_merge( $rows['prior'], $rows['current'] ), static fn( $r ) => null !== $r['sessions'] );
		if ( ! $has_sessions ) {
			$missing = array_values( array_filter( $missing, static fn( $m ) => ! str_ends_with( $m, '.sessions' ) ) );
			$missing[] = 'sessions';
		}
		$all = array( 'prior' => 0, 'current' => 0 );
		foreach ( $rows as $period => $list ) {
			$all[ $period ] = array_sum( array_column( $list, 'orders' ) );
		}
		$o0 = $all['prior'];
		$o1 = $all['current'];
		$effects = array( 'volume' => 0, 'mix' => 0, 'ticket' => 0, 'refunds' => 0 );
		$channels = array();
		$raw = 0.0;
		foreach ( $keys as $key ) {
			$p = $rows['prior'][ $key ];
			$c = $rows['current'][ $key ];
			$s0 = (int) round( $p['sales'] );
			$s1 = (int) round( $c['sales'] );
			$change = $s1 - $s0;
			if ( $p['orders'] ) {
				$volmix = (int) round( ( $c['orders'] - $p['orders'] ) * $s0 / $p['orders'] );
				$volume = (int) round( $s0 * ( $o1 - $o0 ) / $o0 );
				$fx = array( 'volume' => $volume, 'mix' => $volmix - $volume, 'ticket' => $change - $volmix );
			} else {
				$volmix = $change;
				$fx = array( 'volume' => $o0 ? 0 : $change, 'mix' => $o0 ? $change : 0, 'ticket' => 0 );
			}
			$fx['refunds'] = (int) round( $p['returned'] ) - (int) round( $c['returned'] );
			$net = array( (int) round( $p['sales'] ) - (int) round( $p['returned'] ), $s1 - (int) round( $c['returned'] ) );
			if ( array_sum( $fx ) !== $net[1] - $net[0] ) {
				throw new RuntimeException( 'business_bridge_totals' );
			}
			$funnel = null;
			if ( null !== $p['sessions'] && null !== $c['sessions'] ) {
				if ( $p['orders'] ) {
					$traffic = (int) round( ( $c['sessions'] - $p['sessions'] ) * $s0 / $p['sessions'] );
				} else {
					$traffic = $p['sessions'] > 0 ? 0 : $volmix;
				}
				$funnel = array( 'traffic' => $traffic, 'conversion' => $volmix - $traffic, 'ticket' => $fx['ticket'], 'refunds' => $fx['refunds'] );
			}
			foreach ( $fx as $name => $value ) {
				$effects[ $name ] += $value;
			}
			$raw += ( $c['sales'] - $c['returned'] ) - ( $p['sales'] - $p['returned'] );
			$channels[ $key ] = array(
				'status'     => $p['orders'] ? ( $c['orders'] ? 'continuing' : 'gone' ) : ( $c['orders'] ? 'new' : 'inactive' ),
				'prior'      => self::bridge_metrics( $p, $o0 ),
				'current'    => self::bridge_metrics( $c, $o1 ),
				'change'     => $net[1] - $net[0],
				'change_pct' => self::bridge_pct( $net[1] - $net[0], $net[0] ),
				'orders_pct' => self::bridge_pct( $c['orders'] - $p['orders'], $p['orders'] ),
				'ticket_pct' => $p['orders'] && $c['orders'] ? self::bridge_pct( $s1 / $c['orders'] - $s0 / $p['orders'], $s0 / $p['orders'] ) : null,
				'effects'    => $fx,
				'funnel'     => $funnel,
			);
		}
		$net0 = array_sum( array_map( static fn( $ch ) => $ch['prior']['net'], $channels ) );
		$net1 = array_sum( array_map( static fn( $ch ) => $ch['current']['net'], $channels ) );
		$observed = round( $raw, 2 );
		$observed = floor( $observed ) === $observed ? (int) $observed : $observed;
		$residual = round( $observed - array_sum( $effects ), 2 );
		$residual = floor( $residual ) === $residual ? (int) $residual : $residual;
		return array(
			'currency'        => 'COP',
			'prior'           => array( 'orders' => $o0, 'net' => $net0 ),
			'current'         => array( 'orders' => $o1, 'net' => $net1 ),
			'observed_change' => $observed,
			'change_pct'      => self::bridge_pct( $net1 - $net0, $net0 ),
			'effects'         => $effects,
			'residual'        => $residual,
			'exact'           => 0 === $residual,
			'channels'        => $channels,
			'missing_sources' => $missing,
		);
	}

	/** Validate one channel window; accept period() rows ('paid') or explicit sales/ticket input. */
	private static function bridge_row( $row, string $label, array &$missing ): array {
		if ( null === $row ) {
			$missing[] = $label . ' (sin fila)';
			return array( 'orders' => 0, 'sales' => 0.0, 'returned' => 0.0, 'sessions' => null );
		}
		$fail = static function ( string $why ) use ( $label ): void {
			throw new InvalidArgumentException( $label . ': ' . $why );
		};
		$number = static function ( $value, string $field ) use ( $fail ): float {
			if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) || $value < 0 ) {
				$fail( $field . ' debe ser un número >= 0' );
			}
			return (float) $value;
		};
		if ( ! is_array( $row ) ) {
			$fail( 'se esperaba un objeto' );
		}
		$orders = $row['orders'] ?? null;
		if ( ! is_int( $orders ) || $orders < 0 ) {
			$fail( 'orders debe ser un entero >= 0' );
		}
		$ticket = isset( $row['ticket'] ) ? $number( $row['ticket'], 'ticket' ) : null;
		$sales = $row['sales'] ?? $row['paid'] ?? null;
		if ( null === $sales ) {
			if ( null === $ticket ) {
				$fail( 'falta sales o ticket' );
			}
			$sales = $orders * $ticket;
		} else {
			$sales = $number( $sales, 'sales' );
			if ( null !== $ticket && $orders && abs( $sales / $orders - $ticket ) > 1 ) {
				$fail( 'ticket no coincide con sales / orders' );
			}
		}
		if ( ! $orders && $sales > 0 ) {
			$fail( 'ventas sin pedidos' );
		}
		if ( array_key_exists( 'returned', $row ) ) {
			$returned = $number( $row['returned'], 'returned' );
		} else {
			$missing[] = $label . '.returned';
			$returned = 0.0;
		}
		$sessions = isset( $row['sessions'] ) ? $number( $row['sessions'], 'sessions' ) : null;
		if ( isset( $row['conversion'] ) ) {
			$rate = $number( $row['conversion'], 'conversion' );
			if ( $rate > 1 ) {
				$fail( 'conversion es una proporción entre 0 y 1' );
			}
			if ( null === $sessions ) {
				if ( ! $rate && $orders ) {
					$fail( 'conversion cero con pedidos' );
				}
				$sessions = $rate ? $orders / $rate : null;
			} elseif ( $sessions && abs( $orders / $sessions - $rate ) > 0.0005 ) {
				$fail( 'conversion no coincide con orders / sessions' );
			}
		}
		if ( null === $sessions ) {
			$missing[] = $label . '.sessions';
		} elseif ( $orders > $sessions + 1e-9 ) {
			$fail( 'más pedidos que sesiones' );
		}
		return array( 'orders' => $orders, 'sales' => $sales, 'returned' => $returned, 'sessions' => $sessions );
	}

	private static function bridge_metrics( array $row, int $all ): array {
		$sales = (int) round( $row['sales'] );
		$returned = (int) round( $row['returned'] );
		return array(
			'orders'     => $row['orders'],
			'sales'      => $sales,
			'returned'   => $returned,
			'net'        => $sales - $returned,
			'ticket'     => $row['orders'] ? $sales / $row['orders'] : null,
			'share'      => $all ? $row['orders'] / $all : null,
			'sessions'   => $row['sessions'],
			'conversion' => $row['sessions'] ? $row['orders'] / $row['sessions'] : null,
		);
	}

	/** Relative change only over a positive base; otherwise null ("sin base"). */
	private static function bridge_pct( float $change, float $base ): ?float {
		return $base > 0 ? $change / $base : null;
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
