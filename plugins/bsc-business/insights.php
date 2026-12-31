<?php
/** Streaming analysis of verified payments. All day offsets refer to store-local dates. */
defined( 'ABSPATH' ) || exit;

final class BSC_Business_Insights {
	public const HISTORY = 365;
	private const SALES = array( 'units' => 0, 'sales' => 0.0, 'orders' => 0, 'prior_units' => 0, 'prior_sales' => 0.0, 'prior_orders' => 0 );
	private array $months = array();
	private array $accounts = array();
	private array $largest = array();
	private array $ranks = array( 'product' => array(), 'category' => array(), 'brand' => array() );
	private array $hours = array();
	private array $pairs = array();
	private array $counts = array();
	private int $eligible = 0;
	private int $oversize = 0;
	private int $missing_time = 0;
	private int $guests = 0;
	private int $refunded = 0;
	private float $guest_net = 0.0;
	private array $ages = array();
	private array $windows = array();

	public function __construct( private DateTimeImmutable $until ) {
		$empty = array( 'orders' => 0, 'paid' => 0.0, 'accounts' => 0, 'guests' => 0, 'refunded' => 0, 'channels' => array() );
		$this->windows = array( 'current' => $empty, 'prior' => $empty );
		for ( $i = self::HISTORY; $i > 0; --$i ) {
			$date = $until->modify( "-$i days" )->format( 'Y-m-d' );
			$this->ages[ $date ] = $i - 1;
			$month = substr( $date, 0, 7 );
			$this->months[ $month ] ??= array( 'days' => 0, 'orders' => 0, 'paid' => 0.0, 'returned' => 0.0 );
			++$this->months[ $month ]['days'];
		}
	}

	public function refund( string $date, float $amount ): void {
		$this->months[ substr( $date, 0, 7 ) ]['returned'] += $amount;
	}

	/** Refunds here belong to the order, regardless of the day they were posted. */
	public function payment( WC_Order $order, string $date, ?string $channel, float $returned, array $catalog ): void {
		if ( ! isset( $this->ages[ $date ] ) ) {
			return;
		}
		$age = $this->ages[ $date ];
		$month = substr( $date, 0, 7 );
		$paid = (float) $order->get_total();
		$net = round( $paid - $returned, 6 );
		++$this->months[ $month ]['orders'];
		$this->months[ $month ]['paid'] += $paid;
		if ( $net <= 0 ) {
			++$this->refunded;
		}
		if ( $age < 56 ) {
			// Same 28-day windows as the sales bridge, so the buyer split can be reconciled with it.
			$channel ??= BSC_Business_Store::channel( $order );
			$w = &$this->windows[ $age < 28 ? 'current' : 'prior' ];
			++$w['orders'];
			$w['paid'] += $paid;
			++$w[ $net <= 0 ? 'refunded' : ( $order->get_customer_id() > 0 ? 'accounts' : 'guests' ) ];
			$w['channels'][ $channel ] ??= array( 'orders' => 0, 'paid' => 0.0 );
			++$w['channels'][ $channel ]['orders'];
			$w['channels'][ $channel ]['paid'] += $paid;
			unset( $w );
		}
		if ( $net > 0 ) {
			$customer = $order->get_customer_id();
			if ( $customer > 0 ) {
				$this->accounts[ $customer ] ??= array( 'net' => 0.0, 'orders' => 0, 'visits' => array() );
				$this->accounts[ $customer ]['net'] += $net;
				++$this->accounts[ $customer ]['orders'];
				$this->accounts[ $customer ]['visits'][ $date ] = $age;
			} else {
				++$this->guests;
				$this->guest_net += $net;
			}
			$minimum = count( $this->largest ) < 25 ? 0 : end( $this->largest )['net'];
			if ( $net > $minimum ) {
				$id = $order->get_id();
				$channel ??= BSC_Business_Store::channel( $order );
				$this->largest[ $id ] = compact( 'date', 'channel', 'paid', 'returned', 'net' ) + array(
					'discount' => (float) $order->get_discount_total(), 'items' => (int) $order->get_item_count(),
				);
				uasort( $this->largest, static fn( $a, $b ) => $b['net'] <=> $a['net'] );
				if ( count( $this->largest ) > 25 ) {
					array_pop( $this->largest );
				}
			}
		}
		if ( $age >= BSC_Business_Analysis::DAYS ) {
			return;
		}
		$channel ??= BSC_Business_Store::channel( $order );

		// Order creation approximates shopping time. Gateway settlement may happen hours later.
		$created = $order->get_date_created();
		$slot = null;
		if ( $created ) {
			$time = $this->until->setTimestamp( $created->getTimestamp() );
			$slot = 24 * ( (int) $time->format( 'N' ) - 1 ) + (int) $time->format( 'G' );
			foreach ( array( 'all', $channel ) as $scope ) {
				$this->hours[ $scope ][ $slot ] ??= array( 'orders' => 0, 'paid' => 0.0 );
				++$this->hours[ $scope ][ $slot ]['orders'];
				$this->hours[ $scope ][ $slot ]['paid'] += $paid;
			}
		} else {
			++$this->missing_time;
		}

		$basket = array();
		foreach ( $order->get_items() as $line ) {
			$id = (int) $line->get_product_id();
			if ( $id < 1 || $line->get_meta( '_bsc_workshop_id' ) || $line->get_quantity() <= 0 ) {
				continue;
			}
			$basket[ $id ] ??= array( 'units' => 0, 'sales' => 0.0 );
			$basket[ $id ]['units'] += (int) $line->get_quantity();
			$basket[ $id ]['sales'] += (float) $line->get_total();
		}
		$groups = array( 'product' => $basket );
		foreach ( $basket as $id => $line ) {
			foreach ( array( 'category', 'brand' ) as $axis ) {
				$key = $catalog[ $id ][ $axis ] ?? 'Sin clasificar';
				$groups[ $axis ][ $key ] ??= array( 'units' => 0, 'sales' => 0.0 );
				$groups[ $axis ][ $key ]['units'] += $line['units'];
				$groups[ $axis ][ $key ]['sales'] += $line['sales'];
			}
		}
		foreach ( $groups as $axis => $group ) {
			foreach ( $group as $key => $line ) {
				$this->record( $axis, $key, $line, $age, $slot );
			}
		}
		if ( 'web' === $channel && $basket ) {
			$this->basket( array_keys( $basket ) );
		}
	}

	private function record( string $axis, $key, array $line, int $age, ?int $slot ): void {
		$this->ranks[ $axis ][ $key ] ??= self::SALES + array(
			'weekly' => array_fill( 0, 12, 0 ), 'slots' => array(), 'orders_84' => 0, 'sales_84' => 0.0,
		);
		$row = &$this->ranks[ $axis ][ $key ];
		++$row['orders_84'];
		$row['sales_84'] += $line['sales'];
		$row['weekly'][ 11 - intdiv( $age, 7 ) ] += $line['units'];
		if ( null !== $slot ) {
			$row['slots'][ $slot ] = ( $row['slots'][ $slot ] ?? 0 ) + 1;
		}
		if ( $age < 56 ) {
			$prefix = $age < 28 ? '' : 'prior_';
			++$row[ $prefix . 'orders' ];
			$row[ $prefix . 'units' ] += $line['units'];
			$row[ $prefix . 'sales' ] += $line['sales'];
		}
	}

	private function basket( array $ids ): void {
		if ( count( $ids ) > 20 ) {
			++$this->oversize;
			return;
		}
		++$this->eligible;
		sort( $ids, SORT_NUMERIC );
		foreach ( $ids as $i => $id ) {
			$this->counts[ $id ] = ( $this->counts[ $id ] ?? 0 ) + 1;
			foreach ( array_slice( $ids, $i + 1 ) as $other ) {
				$key = $id . ':' . $other;
				$this->pairs[ $key ] = ( $this->pairs[ $key ] ?? 0 ) + 1;
			}
		}
	}

	private function associations(): array {
		arsort( $this->pairs, SORT_NUMERIC );
		$results = array();
		foreach ( $this->pairs as $key => $count ) {
			if ( $count < 2 || count( $results ) >= 100 ) {
				break;
			}
			[ $a, $b ] = array_map( 'intval', explode( ':', $key ) );
			$na = $this->counts[ $a ];
			$nb = $this->counts[ $b ];
			$lift = $count * $this->eligible / ( $na * $nb );
			$results[] = array(
				'a' => $a, 'b' => $b, 'orders' => $count, 'with_a' => $na, 'with_b' => $nb,
				'support' => $count / $this->eligible, 'b_given_a' => $count / $na, 'a_given_b' => $count / $nb,
				'lift' => $lift, 'candidate' => $count >= 5 && min( $na, $nb ) >= 10 && $this->eligible >= 50 && $lift >= 1.2,
			);
		}
		return $results;
	}

	private static function median( array $values ): float {
		sort( $values, SORT_NUMERIC );
		$n = count( $values );
		return ( $values[ intdiv( $n, 2 ) ] + $values[ intdiv( $n - 1, 2 ) ] ) / 2;
	}

	/** Use one interval estimate per account so frequent buyers do not dominate the baseline. */
	private function customers( array &$private ): array {
		$intervals = array();
		$cohorts = array();
		$sizes = array();
		$spacing = array();
		$segments = array();
		foreach ( $this->accounts as $id => &$buyer ) {
			ksort( $buyer['visits'] );
			$dates = array_keys( $buyer['visits'] );
			$ages = array_values( $buyer['visits'] );
			unset( $buyer['visits'] );
			$gaps = array();
			for ( $i = 1; $i < count( $ages ); ++$i ) {
				$gaps[] = $ages[ $i - 1 ] - $ages[ $i ];
			}
			if ( $gaps ) {
				$intervals[] = self::median( $gaps );
				$spacing[] = $gaps;
			}
			$buyer['first'] = $dates[0];
			$buyer['last'] = end( $dates );
			$buyer['recency'] = end( $ages );
			$buyer['days'] = count( $dates );
			$buyer['cycle'] = count( $gaps ) >= 2 ? self::median( $gaps ) : null;
			$cohort = substr( $dates[0], 0, 7 );
			$sizes[ $cohort ] = ( $sizes[ $cohort ] ?? 0 ) + 1;
			foreach ( array( 30, 60, 90 ) as $length ) {
				$cohorts[ $cohort ][ $length ] ??= array( 'eligible' => 0, 'repeat' => 0 );
				if ( $ages[0] >= $length ) {
					++$cohorts[ $cohort ][ $length ]['eligible'];
					if ( isset( $gaps[0] ) && $gaps[0] <= $length ) {
						++$cohorts[ $cohort ][ $length ]['repeat'];
					}
				}
			}
		}
		unset( $buyer );
		ksort( $cohorts );
		ksort( $sizes );
		$cycle = count( $intervals ) >= 20 ? self::median( $intervals ) : null;
		$fallback = function_exists( 'bsc_get_repurchase_inactivity_days' ) ? bsc_get_repurchase_inactivity_days() : 90;
		foreach ( $this->accounts as &$buyer ) {
			$days = $buyer['recency'];
			$baseline = $buyer['cycle'] ?? $cycle;
			$threshold = max( 30, null === $baseline ? $fallback : (int) ceil( 1.5 * $baseline ) );
			$buyer['threshold'] = $threshold;
			$segment = $days >= 2 * $threshold ? 'inactive' : ( $days >= $threshold ? 'cooling' : ( $buyer['days'] > 1 ? 'repeat' : 'single' ) );
			$buyer['segment'] = $segment;
			$segments[ $segment ] ??= array( 'accounts' => 0, 'net' => 0.0, 'orders' => 0 );
			++$segments[ $segment ]['accounts'];
			$segments[ $segment ]['net'] += $buyer['net'];
			$segments[ $segment ]['orders'] += $buyer['orders'];
		}
		unset( $buyer );
		uasort( $this->accounts, static fn( $a, $b ) => $b['net'] <=> $a['net'] );
		$private = array( 'accounts' => $this->accounts, 'orders' => $this->largest );
		return array(
			'accounts' => count( $this->accounts ), 'repeat' => count( $intervals ), 'cycle' => $cycle,
			'fallback_days' => max( 30, $fallback ), 'guest_orders' => $this->guests, 'guest_net' => $this->guest_net,
			'segments' => $segments, 'cohorts' => $cohorts, 'cohort_sizes' => $sizes,
			'cohort_rates' => BSC_Business_Retention::cohort_rates( $cohorts, $sizes ), 'min_cohort' => BSC_Business_Retention::MIN_COHORT,
			'windows' => $this->windows,
			'spacing' => BSC_Business_Retention::spacing( $spacing ), 'refunded_orders' => $this->refunded,
			'history_days' => self::HISTORY,
		);
	}

	/** Only the restricted, non-exported snapshot receives internal account and order IDs. */
	public function finish( array &$private ): array {
		foreach ( $this->ranks as &$group ) {
			foreach ( $group as &$row ) {
				$row['delta'] = $row['sales'] - $row['prior_sales'];
				$row['change'] = $row['prior_sales'] > 0 ? $row['delta'] / $row['prior_sales'] : null;
				$row['units_84'] = array_sum( $row['weekly'] );
				$row['forecast'] = BSC_Business_Analysis::unit_forecast( $row['weekly'], $row['orders_84'] );
				$row['trend'] = 'thin';
				if ( max( $row['orders'], $row['prior_orders'] ) >= 5 ) {
					$row['trend'] = null === $row['change'] ? ( $row['sales'] > 0 ? 'appeared' : 'thin' ) :
						( abs( $row['change'] ) < 0.2 ? 'steady' : ( $row['delta'] > 0 ? 'up' : 'down' ) );
				}
			}
			unset( $row );
			uasort( $group, static fn( $a, $b ) => $b['sales'] <=> $a['sales'] );
		}
		unset( $group );
		return array(
			'from' => array_key_first( $this->ages ), 'months' => $this->months,
			'ranks' => $this->ranks, 'hours' => $this->hours, 'missing_time' => $this->missing_time,
			'eligible' => $this->eligible, 'oversize' => $this->oversize, 'associations' => $this->associations(),
			'customers' => $this->customers( $private ),
		);
	}
}
