<?php
/** WooCommerce data adapter. The aggregate report never contains customer or order IDs. */
defined( 'ABSPATH' ) || exit;

final class BSC_Business_Store {
	/** Page only IDs in the active storage. Read monetary data through WooCommerce CRUD. */
	public static function changes( string $stamp, int $id, string $until, int $limit ): array {
		global $wpdb;
		$hpos = class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$table = $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts;
		$type = $hpos ? 'type' : 'post_type';
		$parent = $hpos ? 'parent_order_id' : 'post_parent';
		$modified = $hpos ? 'date_updated_gmt' : 'post_modified_gmt';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT ID AS source_id, $modified AS stamp, IF($type='shop_order_refund',$parent,ID) AS order_id
			 FROM $table WHERE $type IN ('shop_order','shop_order_refund')
			 AND ($modified > %s OR ($modified = %s AND ID > %d)) AND $modified < %s
			 ORDER BY $modified, ID LIMIT %d",
			$stamp, $stamp, $id, $until, $limit
		), ARRAY_A );
		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			throw new RuntimeException( 'dw_source_failed' );
		}
		return $rows;
	}

	public static function warehouse_inventory(): array {
		return BSC_Business_Economics::inventory( self::catalog() );
	}

	private const ITEM = array( 'units' => 0, 'web_units' => 0, 'line_sales' => 0.0, 'views' => 0, 'adds' => 0 );

	/** Woo objects also prime cache entries. Drop only request-local entries between pages. */
	public static function records( array $args ): iterable {
		$count = 0;
		foreach ( bsc_metrics_order_records( $args ) as $record ) {
			yield $record;
			if ( 0 === ++$count % 100 && function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		}
	}

	public static function channel( WC_Order $order ): string {
		$tickets = false;
		$goods = false;
		foreach ( $order->get_items() as $line ) {
			if ( $line->get_meta( '_bsc_workshop_id' ) ) {
				$tickets = true;
			} else {
				$goods = true;
			}
		}
		if ( $tickets ) {
			return $goods ? 'mixto' : 'talleres';
		}
		if ( $order->get_meta( '_bsc_is_showroom_sale', true ) ) {
			return 'showroom';
		}
		return bsc_analytics_is_checkout_order( $order ) ? 'web' : 'otros';
	}

	/** A single random key is used across all the monthly batches in an export. */
	public static function movements( DateTimeImmutable $start, DateTimeImmutable $until, string $key ): iterable {
		$range = $start->getTimestamp() . '...' . ( $until->getTimestamp() - 1 );
		$currency = get_woocommerce_currency();
		foreach ( array( 'shop_order' => 'date_paid', 'shop_order_refund' => 'date_created' ) as $type => $field ) {
			foreach ( self::records( array( 'type' => $type, $field => $range ) ) as $event ) {
				$row = self::event( $event, $currency, $key, $start->getTimezone() );
				if ( null !== $row ) {
					yield $row;
				}
			}
		}
	}

	/** One payment or refund. Never serialize the underlying order, addresses or metadata. */
	public static function event( $event, string $currency, string $key, DateTimeZone $zone ): ?array {
		$refund = $event instanceof WC_Order_Refund;
		$order = $refund ? wc_get_order( $event->get_parent_id() ) : $event;
		if ( ! $order instanceof WC_Order || ! bsc_analytics_order_is_paid( $order ) || $order->get_currency() !== $currency ) {
			return null;
		}
		$date = $refund ? $event->get_date_created() : $order->get_date_paid();
		if ( ! $date ) {
			return null;
		}
		$items = array();
		foreach ( $event->get_items() as $item ) {
			$items[] = array(
				'product' => (int) $item->get_product_id(), 'variation' => (int) $item->get_variation_id(),
				'quantity' => (int) $item->get_quantity(), 'subtotal' => (float) $item->get_subtotal(),
				'line_total' => (float) $item->get_total(), 'tax' => (float) $item->get_total_tax(),
				'workshop' => (bool) $item->get_meta( '_bsc_workshop_id' ),
			);
		}
		$account = $order->get_customer_id();
		$created = $order->get_date_created();
		return array(
			'event' => $refund ? 'refund' : 'payment',
			'order_key' => hash_hmac( 'sha256', 'order:' . $order->get_id(), $key ),
			'account_key' => $account > 0 ? hash_hmac( 'sha256', 'account:' . $account, $key ) : null,
			'order_created' => $created ? wp_date( 'Y-m-d H', $created->getTimestamp(), $zone ) : null,
			'event_hour' => wp_date( 'Y-m-d H', $date->getTimestamp(), $zone ),
			'timezone' => $zone->getName(), 'currency' => $currency, 'channel' => self::channel( $order ),
			'amount' => $refund ? -(float) $event->get_amount() : (float) $order->get_total(),
			'shipping' => (float) $event->get_shipping_total(), 'tax' => (float) $event->get_total_tax(),
			'discount' => $refund ? null : (float) $order->get_discount_total(),
			'items' => $items,
		);
	}

	private static function catalog(): array {
		$catalog = array();
		$page = 1;
		do {
			$ids = wc_get_products( array(
				'status' => 'publish', 'limit' => 100, 'page' => $page++,
				'return' => 'ids', 'orderby' => 'ID', 'order' => 'ASC',
			) );
			if ( $ids ) {
				update_meta_cache( 'post', $ids );
				update_object_term_cache( $ids, 'product' );
			}
			foreach ( $ids as $id ) {
				$p = wc_get_product( $id );
				if ( ! $p || $p->get_meta( '_bsc_workshop_id' ) ) {
					continue;
				}
				$categories = array();
				$routines = array();
				$brands = array();
				$terms = get_the_terms( $id, 'product_cat' );
				if ( is_array( $terms ) ) {
					foreach ( $terms as $term ) {
						if ( preg_match( '/^(?:sk|mk|hc)-rutina-[sp]\d+-/', $term->slug ) ) {
							$categories[] = $term->slug;
							$prefix = array( 'sk' => 'Piel', 'mk' => 'Maquillaje', 'hc' => 'Cabello' );
							$routines[ $term->slug ] = $prefix[ substr( $term->slug, 0, 2 ) ] . ' · ' . wp_strip_all_tags( $term->name );
						} elseif ( preg_match( '/^(?:sk|mk|hc)-marca-/', $term->slug ) ) {
							$brands[ $term->slug ] = wp_strip_all_tags( $term->name );
						}
					}
				}
				// One group per axis. Prefer a routine subcategory when both levels are assigned.
				uksort( $routines, static fn( $a, $b ) => ( preg_match( '/-c\d+-/', $b ) <=> preg_match( '/-c\d+-/', $a ) ) ?: strcmp( $a, $b ) );
				ksort( $brands );
				$dual = BSC_Stock::has_dual_stock( $id );
				$stock = $dual ? BSC_Stock::get_total_stock( $id ) : $p->get_stock_quantity();
				$catalog[ $id ] = self::ITEM + array(
					'name'       => wp_strip_all_tags( $p->get_name() ),
					'listed'     => 'hidden' !== $p->get_catalog_visibility() && $p->is_purchasable(),
					'available'  => $dual ? $stock > 0 : $p->is_in_stock(),
					'stock'      => $stock,
					'price'      => (float) $p->get_price(),
					'categories' => $categories,
					'category'   => $routines ? reset( $routines ) : 'Sin clasificar',
					'brand'      => $brands ? reset( $brands ) : 'Sin clasificar',
				);
			}
		} while ( 100 === count( $ids ) );
		return $catalog;
	}

	/** Half-open local date interval, converted to inclusive timestamps for WC queries. */
	public static function collect( DateTimeImmutable $start, DateTimeImmutable $until, bool $inventory = false, array &$private = array() ): array {
		$currency = get_woocommerce_currency();
		$metrics = bsc_metrics_get_store();
		$days = array();
		$products = $inventory ? self::catalog() : array();
		$economics = null;
		if ( $inventory && 'COP' === $currency ) {
			$inventory_rows = BSC_Business_Economics::inventory( $products );
			$since = $until->modify( '-' . BSC_Business_Purchasing::HISTORY . ' days' )->format( 'Y-m-d' );
			$today = $until->format( 'Y-m-d' );
			$book = BSC_Business_Ledger::load( $since );
			$economics = new BSC_Business_Economics( $until, $book, $inventory_rows );
		}
		$current = $inventory ? $until->modify( '-28 days' )->format( 'Y-m-d' ) : $start->format( 'Y-m-d' );
		$excluded = array( 'unverified' => 0, 'other_currency' => 0, 'unmatched_refund' => 0 );
		for ( $date = $start; $date < $until; $date = $date->modify( '+1 day' ) ) {
			$key = $date->format( 'Y-m-d' );
			$row = $metrics['days'][ $key ] ?? null;
			$events = null;
			if ( is_array( $row ) ) {
				$events = array();
				foreach ( BSC_Business_Analysis::EVENTS as $name ) {
					$events[ $name ] = (int) ( $row[ $name ] ?? 0 );
				}
			}
			$days[ $key ] = array(
				'channels' => array_fill_keys( BSC_Business_Analysis::CHANNELS, BSC_Business_Analysis::LEDGER ),
				'checkout' => BSC_Business_Analysis::WEB,
				'events'   => $events,
			);
			if ( $key >= $current ) {
				foreach ( $metrics['product_days'][ $key ] ?? array() as $id => $item ) {
					if ( (int) $id < 1 || ! is_array( $item ) ) {
						continue;
					}
					$products[ $id ] ??= self::ITEM;
					$products[ $id ]['views'] += (int) ( $item['views'] ?? 0 );
					$products[ $id ]['adds'] += (int) ( $item['add_to_cart'] ?? 0 );
				}
			}
		}
		unset( $metrics );
		$range = $start->getTimestamp() . '...' . ( $until->getTimestamp() - 1 );
		// Group payment outcomes by creation date separately from the cash ledger.
		foreach ( self::records( array( 'type' => 'shop_order', 'date_created' => $range ) ) as $order ) {
			if ( ! $order instanceof WC_Order || ! $order->get_date_created() || $order->get_currency() !== $currency ||
				(float) $order->get_total() <= 0 || $order->has_status( array( 'checkout-draft', 'trash' ) ) || 'web' !== self::channel( $order ) ) {
				continue;
			}
			$key = wp_date( 'Y-m-d', $order->get_date_created()->getTimestamp(), $start->getTimezone() );
			if ( ! isset( $days[ $key ] ) ) {
				continue;
			}
			$status = $order->get_status();
			$outcome = in_array( $status, array( 'cancelled', 'failed' ), true ) ? $status : 'unconfirmed';
			if ( bsc_analytics_order_is_paid( $order ) ) {
				$outcome = 'confirmed';
			}
			++$days[ $key ]['checkout']['created'];
			++$days[ $key ]['checkout'][ $outcome ];
		}
		$insights = $inventory ? new BSC_Business_Insights( $until ) : null;
		$history = $inventory ? $until->modify( '-' . BSC_Business_Insights::HISTORY . ' days' ) : $start;
		$history_range = $history->getTimestamp() . '...' . ( $until->getTimestamp() - 1 );
		$returned = array();
		foreach ( self::records( array( 'type' => 'shop_order_refund', 'date_created' => $history_range ) ) as $refund ) {
			if ( ! $refund instanceof WC_Order_Refund || ! $refund->get_date_created() ) {
				++$excluded['unmatched_refund'];
				continue;
			}
			$key = wp_date( 'Y-m-d', $refund->get_date_created()->getTimestamp(), $start->getTimezone() );
			$parent = wc_get_order( $refund->get_parent_id() );
			if ( ! $parent instanceof WC_Order || ! bsc_analytics_order_is_paid( $parent ) ) {
				++$excluded['unmatched_refund'];
				continue;
			}
			if ( $parent->get_currency() !== $currency ) {
				++$excluded['other_currency'];
				continue;
			}
			$amount = (float) $refund->get_amount();
			if ( $insights ) {
				$insights->refund( $key, $amount );
				$id = $refund->get_parent_id();
				$returned[ $id ] = ( $returned[ $id ] ?? 0 ) + $amount;
			}
			if ( isset( $days[ $key ] ) ) {
				$channel = self::channel( $parent );
				++$days[ $key ]['channels'][ $channel ]['refunds'];
				$days[ $key ]['channels'][ $channel ]['returned'] += $amount;
			}
		}
		$buyers = array();
		$pairs = array();
		$payment = array();
		$large_baskets = 0;
		foreach ( self::records( array( 'type' => 'shop_order', 'date_paid' => $history_range ) ) as $order ) {
			if ( ! $order instanceof WC_Order || ! bsc_analytics_order_is_paid( $order ) ) {
				++$excluded['unverified'];
				continue;
			}
			$key = wp_date( 'Y-m-d', $order->get_date_paid()->getTimestamp(), $start->getTimezone() );
			if ( $order->get_currency() !== $currency ) {
				++$excluded['other_currency'];
				continue;
			}
			$channel = isset( $days[ $key ] ) ? self::channel( $order ) : null;
			if ( $insights ) {
				$insights->payment( $order, $key, $channel, $returned[ $order->get_id() ] ?? 0.0, $products );
			}
			if ( $economics && null !== $channel ) {
				$economics->payment( $order, $key, $channel, $returned[ $order->get_id() ] ?? 0.0 );
			}
			if ( ! isset( $days[ $key ] ) ) {
				continue;
			}
			++$days[ $key ]['channels'][ $channel ]['orders'];
			$days[ $key ]['channels'][ $channel ]['paid'] += (float) $order->get_total();
			if ( $key < $current ) {
				continue;
			}
			if ( 'web' === $channel ) {
				$method = bsc_is_wompi_gateway_id( $order->get_payment_method() ) ? 'wompi' : 'otros';
				$payment[ $method ] = ( $payment[ $method ] ?? 0 ) + 1;
				// Only registered accounts. Do not hash, fetch or persist billing addresses.
				$customer = $order->get_customer_id();
				if ( $customer > 0 ) {
					$buyers[ $customer ] = ( $buyers[ $customer ] ?? 0 ) + 1;
				}
			}
			$basket = array();
			foreach ( $order->get_items() as $line ) {
				$id = (int) $line->get_product_id();
				if ( $id < 1 || $line->get_meta( '_bsc_workshop_id' ) || $line->get_quantity() <= 0 ) {
					continue;
				}
				$products[ $id ] ??= self::ITEM;
				$products[ $id ]['units'] += (int) $line->get_quantity();
				$products[ $id ]['line_sales'] += (float) $line->get_total();
				if ( 'web' === $channel ) {
					$products[ $id ]['web_units'] += (int) $line->get_quantity();
					$basket[ $id ] = true;
				}
			}
			// Limit quadratic work on wholesale baskets. Count each pair once per order.
			if ( count( $basket ) > 20 ) {
				++$large_baskets;
				continue;
			}
			$ids = array_keys( $basket );
			sort( $ids, SORT_NUMERIC );
			foreach ( $ids as $i => $first ) {
				foreach ( array_slice( $ids, $i + 1 ) as $second ) {
					$pair = $first . ':' . $second;
					$pairs[ $pair ] = ( $pairs[ $pair ] ?? 0 ) + 1;
				}
			}
		}

		$extra = array();
		if ( $insights ) {
			$extra['insights'] = $insights->finish( $private );
			if ( $economics ) {
				BSC_Business_Ledger::observe( $today, $inventory_rows );
				$budget = BSC_Business_Ledger::at( $book['budget']['COP'] ?? array(), $today );
				$private['finance'] = $economics->finish( BSC_Business_Ledger::history( $since, $today ), $budget['amount'] ?? 0 );
				$private['finance']['revision'] = BSC_Business_Ledger::revision();
			}
			foreach ( $extra['insights']['ranks']['product'] as $id => $_ ) {
				$products[ $id ] ??= self::ITEM;
			}
		}
		foreach ( $products as $id => &$product ) {
			$product += array(
				'name' => 'Producto #' . (int) $id, 'listed' => false, 'available' => false,
				'stock' => null, 'price' => null, 'categories' => array(),
				'category' => 'Sin clasificar', 'brand' => 'Sin clasificar',
			);
		}
		unset( $product );
		arsort( $pairs, SORT_NUMERIC );
		return $extra + array(
			'currency' => $currency,
			'days' => $days,
			'excluded' => $excluded,
			'detail_from' => $current,
			'products' => $products,
			'web_payments' => $payment,
			'web_accounts' => count( $buyers ),
			'web_repeat_accounts' => count( array_filter( $buyers, static fn( $n ) => $n >= 2 ) ),
			'large_baskets' => $large_baskets,
			'web_pairs' => array_slice( array_filter( $pairs, static fn( $n ) => $n >= 2 ), 0, 50, true ),
		);
	}
}
