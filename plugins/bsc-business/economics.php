<?php
/** Order-cohort contribution before marketing. All internal amounts are in hundredths of COP. */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/assistance.php';

final class BSC_Business_Economics {
	private array $orders = array();
	private array $units = array();
	private array $merchandise = array();
	private array $methods = array();
	private int $excluded = 0;
	private string $today;
	private string $current;
	private string $from;

	public function __construct( private DateTimeImmutable $until, private array $book, private array $inventory ) {
		$this->today = $until->format( 'Y-m-d' );
		$this->current = $until->modify( '-28 days' )->format( 'Y-m-d' );
		$this->from = $until->modify( '-56 days' )->format( 'Y-m-d' );
	}

	public static function money( $amount ): int {
		return (int) round( (float) $amount * 100 );
	}

	public static function reference( int $id, string $matrix = '', int $variation = 0 ): string {
		return 'P' . $id . ( $matrix ? '-B' . $matrix : ( $variation ? '-V' . $variation : '' ) );
	}

	public static function inventory( array $catalog ): array {
		$items = array();
		foreach ( $catalog as $id => $p ) {
			$matrix = bsc_get_product_saved_variant_matrix( $id, true );
			$base = array( 'name' => $p['name'], 'active' => $p['listed'] );
			if ( $matrix ) {
				foreach ( $matrix as $v ) {
					$ref = self::reference( $id, $v['key'] );
					$items[ $ref ] = array(
						'name' => $p['name'] . ' · ' . trim( $v['color_name'] . ' ' . $v['size_name'] ),
						'stock' => $v['stock_bodega'] + $v['stock_tienda'], 'warehouse' => $v['stock_bodega'],
						'store' => $v['stock_tienda'], 'active' => $p['listed'] && $v['enabled'],
					);
				}
				continue;
			}
			$product = wc_get_product( $id );
			if ( $product && $product->is_type( 'variable' ) ) {
				foreach ( $product->get_children() as $child ) {
					$v = wc_get_product( $child );
					if ( ! $v ) {
						continue;
					}
					$items[ self::reference( $id, '', $child ) ] = array(
						'name' => wp_strip_all_tags( $v->get_name() ), 'warehouse' => null, 'store' => null,
						'stock' => $v->get_stock_managed_by_id() === $child ? $v->get_stock_quantity() : null,
						'active' => $p['listed'] && $v->is_purchasable(),
					);
				}
				continue;
			}
			$s = BSC_Stock::has_dual_stock( $id ) ? BSC_Stock::get_stock( $id ) : array();
			$items[ self::reference( $id ) ] = $base + array(
				'stock' => $p['stock'], 'warehouse' => $s['bodega'] ?? null, 'store' => $s['tienda'] ?? null,
			);
		}
		return $items;
	}

	public function payment( WC_Order $order, string $date, string $channel, float $refund ): void {
		if ( $date < $this->from || $date >= $this->today ) {
			return;
		}
		if ( in_array( $channel, array( 'talleres', 'mixto' ), true ) ) {
			++$this->excluded;
			return;
		}
		$rows = array();
		$native = 'yes' === get_option( 'woocommerce_feature_cost_of_goods_sold_enabled' );
		foreach ( $order->get_items() as $line ) {
			$id = (int) $line->get_product_id();
			$ref = self::reference( $id, sanitize_key( $line->get_meta( '_bsc_product_variant_key' ) ), (int) $line->get_variation_id() );
			$cost = $native && method_exists( $line, 'get_cogs_value' ) ? $line->get_cogs_value() : null;
			$rows[] = array(
				'ref' => $ref, 'qty' => (int) $line->get_quantity(), 'sales' => self::money( $line->get_total() ),
				'native' => $cost > 0 ? self::money( $cost ) : null,
			);
		}
		$method = $channel . '-' . ( sanitize_key( $order->get_payment_method() ) ?: 'otros' );
		$this->record( array(
			'id' => $order->get_id(), 'date' => $date, 'channel' => $channel, 'method' => $method,
			'assistance' => BSC_Business_Assistance::normalize( $order->get_meta( BSC_Business_Assistance::META, true ) ),
			'paid' => self::money( $order->get_total() ), 'tax' => self::money( $order->get_total_tax() ),
			'returned' => self::money( $refund ), 'shipping' => self::money( $order->get_shipping_total() ),
			'discount' => self::money( $order->get_discount_total() ),
			'wompi' => bsc_is_wompi_gateway_id( $order->get_payment_method() ),
		), $rows );
	}

	public function record( array $sale, array $lines ): void {
		$date = $sale['date'];
		if ( $date < $this->from || $date >= $this->today ) {
			return;
		}
		$id = $sale['id'];
		$method = $sale['method'];
		$this->methods[ $method ] = true;
		$missing = array();
		$merch = 0;
		$detail = array();
		if ( ! $lines ) {
			$missing[] = 'Líneas';
		}
		foreach ( $lines as $line ) {
			$ref = $line['ref'];
			$n = $line['qty'];
			$this->inventory[ $ref ] ??= array( 'name' => $ref . ' · Histórica', 'stock' => null, 'active' => false, 'warehouse' => null, 'store' => null );
			$known = BSC_Business_Ledger::at( $this->book['cost'][ $ref ] ?? array(), $date );
			$cost = $known ? $known['cost'] * $n : $line['native'];
			if ( null === $cost || $n <= 0 ) {
				$missing[] = $ref;
			} else {
				$merch += $cost;
			}
			$detail[] = $line + array( 'cost' => $cost, 'source' => $known['date'] ?? ( null === $cost ? 'Pendiente' : 'WooCommerce' ) );
			$this->units[ $ref ][ $date ] = ( $this->units[ $ref ][ $date ] ?? 0 ) + max( 0, $n );
			if ( $date >= $this->current ) {
				$this->merchandise[ $ref ] ??= array( 'sales' => 0, 'qty' => 0, 'known' => 0, 'cost' => 0 );
				$r = &$this->merchandise[ $ref ];
				$r['sales'] += $line['sales'];
				$r['qty'] += $n;
				if ( null !== $cost && $n > 0 ) {
					$r['known'] += $n;
					$r['cost'] += $cost;
				}
				unset( $r );
			}
		}
		$cogs = $missing ? null : $merch;
		$actual = $this->book['order'][ $id ][ $date ] ?? array();
		$rule = BSC_Business_Ledger::at( $this->book['rule'][ $method ] ?? array(), $date );
		$fees = array();
		$estimated = false;
		foreach ( array( 'freight' => 'Guía', 'packing' => 'Empaque', 'fee' => 'Comisión', 'other' => 'Otros' ) as $key => $label ) {
			$value = $actual[ $key ] ?? null;
			if ( null === $value && $rule ) {
				$estimated = true;
				$value = $rule[ $key ];
				if ( 'fee' === $key ) {
					$value += (int) round( $sale['paid'] * ( $rule['percent'] / 100 ) );
				}
			}
			$fees[ $key ] = $value;
			if ( null === $value ) {
				$missing[] = $label;
			}
		}
		// Never infer a physical stock return from a monetary refund.
		$tax_back = $sale['returned'] ? ( $actual['tax_back'] ?? null ) : 0;
		$recovered = $sale['returned'] ? ( $actual['recovered'] ?? null ) : 0;
		if ( $sale['returned'] && ( ( $actual['refund_at_entry'] ?? null ) !== $sale['returned'] || null === $tax_back ||
			null === $recovered || $tax_back > min( $sale['returned'], $sale['tax'] ) || ( null !== $cogs && $recovered > $cogs ) ) ) {
			$missing[] = 'Validar devolución';
			$tax_back = null;
			$recovered = null;
		}
		$net = null === $tax_back ? null : $sale['paid'] - $sale['returned'] - $sale['tax'] + $tax_back;
		$margin = $missing ? null : $net - $cogs + $recovered - array_sum( $fees );
		$state = $missing ? 'pending' : ( $estimated ? 'estimate' : 'actual' );
		$verified = $actual['verified'] ?? null;
		$delta = null === $verified ? null : $verified - ( $sale['paid'] - $sale['returned'] );
		$this->orders[ $id ] = $sale + $fees + compact( 'state', 'margin', 'net', 'delta', 'tax_back', 'recovered', 'cogs', 'detail' )
			+ array( 'missing' => array_values( array_unique( $missing ) ) );
	}

	public static function totals( array $orders ): array {
		$out = array( 'paid' => 0, 'covered' => 0, 'unmatched' => 0, 'unchecked' => 0, 'difference' => 0 );
		foreach ( array( 'actual', 'estimate', 'pending' ) as $key ) {
			$out[ $key ] = array( 'orders' => 0, 'paid' => 0, 'net' => 0, 'margin' => 0 );
		}
		foreach ( $orders as $row ) {
			$out['paid'] += $row['paid'];
			$group = $row['state'];
			++$out[ $group ]['orders'];
			$out[ $group ]['paid'] += $row['paid'];
			if ( null !== $row['margin'] ) {
				$out[ $group ]['net'] += $row['net'];
				$out[ $group ]['margin'] += $row['margin'];
				$out['covered'] += $row['paid'];
			}
			if ( null === $row['delta'] ) {
				++$out['unchecked'];
			} elseif ( 0 !== $row['delta'] ) {
				++$out['unmatched'];
				$out['difference'] += abs( $row['delta'] );
			}
		}
		foreach ( array( 'actual', 'estimate', 'pending' ) as $key ) {
			if ( ! $out[ $key ]['orders'] || 'pending' === $key ) {
				$out[ $key ]['margin'] = null;
				$out[ $key ]['net'] = null;
			}
		}
		return $out;
	}

	/** DW-07 log of purchase attempts rejected for lack of stock. Days before the first entry are unknown. */
	public static function stock_signals(): array {
		$log = defined( 'BSC_STOCK_FAILED_OPTION' ) && function_exists( 'get_option' ) ? get_option( BSC_STOCK_FAILED_OPTION, array() ) : array();
		$days = array_filter( array_keys( is_array( $log ) ? $log : array() ), static fn( $d ) => is_string( $d ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $d ) );
		return $days ? array( 'from' => min( $days ), 'log' => array_intersect_key( $log, array_flip( $days ) ) ) : array();
	}

	public function finish( array $history, int $budget ): array {
		$current = array_filter( $this->orders, fn( $o ) => $o['date'] >= $this->current );
		$previous = array_diff_key( $this->orders, $current );
		$channels = array();
		foreach ( array_unique( array_column( $current, 'channel' ) ) as $ch ) {
			$channels[ $ch ] = self::totals( array_filter( $current, static fn( $r ) => $r['channel'] === $ch ) );
		}
		uasort( $this->merchandise, static fn( $a, $b ) => $b['sales'] <=> $a['sales'] );
		$threshold = function_exists( 'get_option' ) ? (int) get_option( 'bsc_low_stock_threshold', 3 ) : 3;
		$rows = array();
		$capital = array( 'stock' => 0, 'priced' => 0, 'value' => 0, 'unknown' => 0, 'idle' => 0, 'idle_refs' => array() );
		foreach ( $this->inventory as $ref => $item ) {
			$demand = BSC_Business_Purchasing::demand( $history[ $ref ] ?? array(), $this->units[ $ref ] ?? array() );
			$quote = BSC_Business_Ledger::at( $this->book['quote'][ $ref ] ?? array(), $this->today );
			$rows[ $ref ] = BSC_Business_Replenishment::annotate(
				BSC_Business_Purchasing::evaluate( $item, $quote, $demand, $this->until ),
				$demand, $history[ $ref ] ?? array(), $this->units[ $ref ] ?? array(), $threshold, $quote ?: null
			);
			$cost = BSC_Business_Ledger::at( $this->book['cost'][ $ref ] ?? array(), $this->today );
			$rows[ $ref ]['stock_value'] = null;
			if ( null === $item['stock'] ) {
				++$capital['unknown'];
			} elseif ( $item['stock'] > 0 ) {
				$capital['stock'] += $item['stock'];
				if ( $cost ) {
					$value = $cost['cost'] * $item['stock'];
					$rows[ $ref ]['stock_value'] = $value;
					$capital['priced'] += $item['stock'];
					$capital['value'] += $value;
					if ( $demand['days'] >= 28 && ! array_sum( $this->units[ $ref ] ?? array() ) ) {
						$capital['idle'] += $value;
						$capital['idle_refs'][ $ref ] = $value;
					}
				}
			}
		}
		arsort( $capital['idle_refs'], SORT_NUMERIC );
		// Average paid COP per unit over the last 28 days values the lost-sales estimate; no price, no money.
		$prices = array();
		foreach ( $this->merchandise as $ref => $m ) {
			if ( $m['qty'] > 0 && $m['sales'] > 0 ) {
				$prices[ $ref ] = $m['sales'] / $m['qty'] / 100;
			}
		}
		$plans = array();
		if ( $budget > 0 ) {
			foreach ( array( 50, 100, 150 ) as $pct ) {
				$plans[ $pct ] = BSC_Business_Purchasing::allocate( $rows, intdiv( $budget * $pct, 100 ) );
			}
		}
		return array(
			'current' => self::totals( $current ), 'previous' => self::totals( $previous ),
			'assistance' => BSC_Business_Assistance::summary( $current ),
			'channels' => $channels, 'excluded' => $this->excluded, 'orders' => $this->orders,
			'items' => $this->merchandise, 'inventory' => $this->inventory, 'methods' => array_keys( $this->methods ),
			'service' => BSC_Business_Retention::summary(
				$history, $this->units, array_map( static fn( $i ) => $i['name'], $this->inventory ), BSC_Business_Purchasing::HISTORY,
				array_map( static fn( $i ) => $i['stock'], $this->inventory ), $prices, self::stock_signals()
			),
			'rows' => $rows, 'plans' => $plans, 'budget' => $budget, 'capital' => $capital,
		);
	}
}
