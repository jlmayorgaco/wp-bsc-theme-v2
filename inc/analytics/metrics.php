<?php
/**
 * Lightweight ecommerce metrics for the BSC admin dashboard.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/channel-report.php';
require_once __DIR__ . '/daily-report.php';
require_once __DIR__ . '/search-journey.php';

function bsc_metrics_default_store(): array {
	return array(
		'days'         => array(),
		'product_days' => array(),
		'search_days'  => array(),
	);
}

function bsc_metrics_get_store(): array {
	$store = get_option( 'bsc_ecommerce_metrics', array() );

	if ( ! is_array( $store ) ) {
		return bsc_metrics_default_store();
	}

	return array_merge( bsc_metrics_default_store(), $store );
}

function bsc_metrics_save_store( array $store ): void {
	update_option( 'bsc_ecommerce_metrics', bsc_metrics_prune_store( $store ), false );
}

function bsc_metrics_retention_days(): int {
	return max( 30, (int) get_option( 'bsc_metrics_retention_days', 120 ) );
}

function bsc_metrics_prune_store( array $store ): array {
	$retention_days = bsc_metrics_retention_days();
	$cutoff         = strtotime( '-' . $retention_days . ' days', current_time( 'timestamp' ) );

	foreach ( array( 'days', 'product_days', 'search_days' ) as $bucket ) {
		if ( empty( $store[ $bucket ] ) || ! is_array( $store[ $bucket ] ) ) {
			$store[ $bucket ] = array();
			continue;
		}

		foreach ( array_keys( $store[ $bucket ] ) as $date ) {
			$date_timestamp = strtotime( (string) $date . ' 00:00:00' );
			if ( false === $date_timestamp || $date_timestamp < $cutoff ) {
				unset( $store[ $bucket ][ $date ] );
			}
		}
	}

	return $store;
}

function bsc_metrics_empty_counters(): array {
	return array(
		'view_item'                => 0,
		'view_item_list'           => 0,
		'view_cart'                => 0,
		'begin_checkout'           => 0,
		'add_to_cart'              => 0,
		'purchase'                 => 0,
		'purchase_revenue'         => 0.0,
		'search'                   => 0,
		'search_no_results'        => 0,
		'search_journey_search'    => 0,
		'search_reformulation'     => 0,
		'search_to_cart'           => 0,
		'abandoned_cart_capture'   => 0,
		'abandoned_cart_email'     => 0,
		'abandoned_cart_recovered' => 0,
		'abandoned_cart_converted' => 0,
		'abandoned_cart_order'     => 0,
		'abandoned_cart_paid'      => 0,
		'abandoned_cart_recovered_paid' => 0,
	);
}

function bsc_metrics_current_date(): string {
	return current_time( 'Y-m-d' );
}

function bsc_metrics_actor_hash(): string {
	$user_id = get_current_user_id();

	if ( $user_id > 0 ) {
		return 'u' . $user_id;
	}

	$ip = function_exists( 'bsc_get_request_ip' )
		? bsc_get_request_ip()
		: sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) );

	return 'ip' . md5( $ip );
}

function bsc_metrics_should_record_once( string $scope, int $ttl_seconds = 1800 ): bool {
	$scope = sanitize_key( $scope );

	if ( '' === $scope ) {
		return false;
	}

	$key = 'bsc_metrics_seen_' . md5( bsc_metrics_current_date() . '|' . $scope . '|' . bsc_metrics_actor_hash() );

	if ( get_transient( $key ) ) {
		return false;
	}

	set_transient( $key, 1, max( MINUTE_IN_SECONDS, $ttl_seconds ) );
	return true;
}

function bsc_metrics_is_probable_bot(): bool {
	$user_agent = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ) );

	if ( '' === $user_agent ) {
		return false;
	}

	return (bool) preg_match( '/bot|crawl|spider|slurp|facebookexternalhit|whatsapp|telegram|preview|headless/i', $user_agent );
}

function bsc_metrics_record_counter( string $counter, int $amount = 1 ): void {
	$counter = sanitize_key( $counter );
	if ( '' === $counter || $amount < 1 ) {
		return;
	}

	$store = bsc_metrics_get_store();
	$date  = bsc_metrics_current_date();

	if ( empty( $store['days'][ $date ] ) || ! is_array( $store['days'][ $date ] ) ) {
		$store['days'][ $date ] = bsc_metrics_empty_counters();
	} else {
		$store['days'][ $date ] = array_merge( bsc_metrics_empty_counters(), $store['days'][ $date ] );
	}

	$store['days'][ $date ][ $counter ] = (float) ( $store['days'][ $date ][ $counter ] ?? 0 ) + $amount;

	bsc_metrics_save_store( $store );
}

function bsc_metrics_record_product_event( int $product_id, string $event, int $amount = 1 ): void {
	$product_id = absint( $product_id );
	$event      = sanitize_key( $event );
	$amount     = max( 1, $amount );

	if ( $product_id < 1 || '' === $event ) {
		return;
	}

	$store = bsc_metrics_get_store();
	$date  = bsc_metrics_current_date();

	if ( empty( $store['product_days'][ $date ] ) || ! is_array( $store['product_days'][ $date ] ) ) {
		$store['product_days'][ $date ] = array();
	}

	if ( empty( $store['product_days'][ $date ][ $product_id ] ) || ! is_array( $store['product_days'][ $date ][ $product_id ] ) ) {
		$store['product_days'][ $date ][ $product_id ] = array(
			'views'       => 0,
			'add_to_cart' => 0,
		);
	}

	if ( 'view_item' === $event ) {
		$store['product_days'][ $date ][ $product_id ]['views'] += $amount;
	} elseif ( 'add_to_cart' === $event ) {
		$store['product_days'][ $date ][ $product_id ]['add_to_cart'] += $amount;
	}

	bsc_metrics_save_store( $store );
}

function bsc_metrics_normalize_query( string $query ): string {
	// Apply the same guard to historical search rows when rendering the dashboard.
	$decoded = rawurldecode( $query );
	if ( preg_match( '~@|(?:\d[\s().+-]*){7,}|https?://|(?:token|password|clave|nonce|key)=~i', $decoded ) ) {
		return '';
	}
	$query = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $query ) ) );
	$query = function_exists( 'mb_strtolower' ) ? mb_strtolower( $query, 'UTF-8' ) : strtolower( $query );

	$query = sanitize_text_field( $query );
	return function_exists( 'mb_strcut' ) ? mb_strcut( $query, 0, 120, 'UTF-8' ) : substr( $query, 0, 120 );
}

/** Optional browsing activity only. Accounting and stock do not depend on this preference. */
function bsc_metrics_activity_allowed(): bool {
	return 'granted' === ( $_COOKIE['bsc_analytics_consent'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Literal preference.
}

function bsc_metrics_record_search( string $query, int $results_count ): void {
	if ( ! bsc_metrics_activity_allowed() ) {
		return;
	}
	$normalized_query = bsc_metrics_normalize_query( $query );
	if ( strlen( $normalized_query ) < 2 ) {
		return;
	}

	if ( ! bsc_metrics_should_record_once( 'search_' . md5( $normalized_query ), 30 * MINUTE_IN_SECONDS ) ) {
		return;
	}

	$store       = bsc_metrics_get_store();
	$date        = bsc_metrics_current_date();
	$results     = max( 0, $results_count );
	$search_hash = md5( $normalized_query );

	if ( empty( $store['days'][ $date ] ) || ! is_array( $store['days'][ $date ] ) ) {
		$store['days'][ $date ] = bsc_metrics_empty_counters();
	} else {
		$store['days'][ $date ] = array_merge( bsc_metrics_empty_counters(), $store['days'][ $date ] );
	}

	++$store['days'][ $date ]['search'];
	if ( 0 === $results ) {
		++$store['days'][ $date ]['search_no_results'];
	}

	if ( empty( $store['search_days'][ $date ] ) || ! is_array( $store['search_days'][ $date ] ) ) {
		$store['search_days'][ $date ] = array();
	}

	if ( empty( $store['search_days'][ $date ][ $search_hash ] ) || ! is_array( $store['search_days'][ $date ][ $search_hash ] ) ) {
		$store['search_days'][ $date ][ $search_hash ] = array(
			'query'      => $normalized_query,
			'count'      => 0,
			'no_results' => 0,
			'last_at'    => '',
		);
	}

	++$store['search_days'][ $date ][ $search_hash ]['count'];
	if ( 0 === $results ) {
		++$store['search_days'][ $date ][ $search_hash ]['no_results'];
	}
	$store['search_days'][ $date ][ $search_hash ]['last_at'] = current_time( 'mysql' );

	bsc_metrics_save_store( $store );
}

function bsc_metrics_record_frontend_context(): void {
	if ( ! bsc_metrics_activity_allowed() || is_admin() || wp_doing_ajax() || ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	if ( bsc_metrics_is_probable_bot() ) {
		return;
	}

	if ( is_product() ) {
		$product = wc_get_product( get_the_ID() );
		if ( $product instanceof WC_Product ) {
			if ( ! bsc_metrics_should_record_once( 'view_item_' . $product->get_id(), 30 * MINUTE_IN_SECONDS ) ) {
				return;
			}

			bsc_metrics_record_counter( 'view_item' );
			bsc_metrics_record_product_event( $product->get_id(), 'view_item' );
		}
		return;
	}

	if ( is_cart() ) {
		if ( ! bsc_metrics_should_record_once( 'view_cart', 15 * MINUTE_IN_SECONDS ) ) {
			return;
		}

		bsc_metrics_record_counter( 'view_cart' );
		return;
	}

	if ( is_checkout() && ! is_wc_endpoint_url( 'order-received' ) && ! is_wc_endpoint_url( 'order-pay' )
		&& ! is_wc_endpoint_url( 'cancelled' ) && WC()->cart && ! WC()->cart->is_empty() ) {
		if ( ! bsc_metrics_should_record_once( 'begin_checkout', 15 * MINUTE_IN_SECONDS ) ) {
			return;
		}

		bsc_metrics_record_counter( 'begin_checkout' );
		return;
	}

	if ( is_shop() || is_product_category() || is_search() ) {
		if ( ! bsc_metrics_should_record_once( 'view_item_list_' . md5( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) ), 30 * MINUTE_IN_SECONDS ) ) {
			return;
		}

		bsc_metrics_record_counter( 'view_item_list' );
	}
}
add_action( 'wp', 'bsc_metrics_record_frontend_context', 30 );

function bsc_metrics_record_add_to_cart_from_hook( string $cart_item_key, int $product_id, int $quantity, int $variation_id = 0 ): void {
	if ( ! bsc_metrics_activity_allowed() ) {
		return;
	}
	$tracked_product_id = $variation_id > 0 ? ( wp_get_post_parent_id( $variation_id ) ?: $variation_id ) : $product_id;

	bsc_metrics_record_counter( 'add_to_cart' );
	bsc_metrics_record_product_event( $tracked_product_id, 'add_to_cart', max( 1, $quantity ) );
}
add_action( 'woocommerce_add_to_cart', 'bsc_metrics_record_add_to_cart_from_hook', 20, 4 );

function bsc_metrics_date_in_range( string $date, string $start_date, string $end_date ): bool {
	return $date >= $start_date && $date <= $end_date;
}

function bsc_metrics_get_abandoned_cart_snapshot(): array {
	$rows = get_option( 'bsc_abandoned_carts', array() );

	if ( ! is_array( $rows ) ) {
		$rows = array();
	}

	$snapshot = array(
		'active'    => 0,
		'reminded'  => 0,
		'recovered' => 0,
		'converted' => 0,
		'ordered' => 0,
		'legacy' => 0,
		'recovered_paid' => 0,
	);

	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}

		if ( empty( $row['converted_at'] ) && empty( $row['stopped_at'] ) && empty( $row['recovered_at'] ) ) {
			++$snapshot['active'];
		}

		if ( ! empty( $row['reminded_at'] ) ) {
			++$snapshot['reminded'];
		}

		if ( ! empty( $row['recovered_at'] ) ) {
			++$snapshot['recovered'];
		}

		if ( ! empty( $row['checkout_at'] ) ) {
			++$snapshot['ordered'];
		}
		if ( ! empty( $row['converted_at'] ) && ! empty( $row['checkout_at'] ) ) {
			++$snapshot['converted'];
			if ( ! empty( $row['recovered_at'] ) ) {
				++$snapshot['recovered_paid'];
			}
		} elseif ( ! empty( $row['converted_at'] ) ) {
			++$snapshot['legacy'];
		}
	}

	return $snapshot;
}

function bsc_metrics_order_records( array $args ): iterable {
	$page  = 1;
	$limit = 100;
	do {
		$records = wc_get_orders( $args + array( 'limit' => $limit, 'paged' => $page++, 'orderby' => 'ID', 'order' => 'ASC' ) );
		yield from $records;
	} while ( count( $records ) === $limit );
}

function bsc_metrics_period_sales( string $start_date, string $end_date ): array {
	$sales = array(
		'channels'         => array(),
		'wompi_daily'      => array(),
		'ga4_delivery'     => bsc_metrics_delivery_totals(),
		'payments_with_source' => 0,
		'web_created'      => 0,
		'web_shipped'      => 0,
		'web_unverified'   => 0,
		'paid_orders'      => 0,
		'paid_amount'      => 0.0,
		'checkout_orders'  => 0,
		'checkout_amount'  => 0.0,
		'web_refunds'      => 0,
		'web_refund_total' => 0.0,
		'web_net'          => 0.0,
		'refund_count'     => 0,
		'refund_amount'    => 0.0,
		'products'         => array(),
	);
	if ( ! function_exists( 'wc_get_orders' ) ) {
		return $sales;
	}

	$range    = $start_date . '...' . $end_date;
	$currency = get_woocommerce_currency();
	// A creation cohort is a current status snapshot. Payments and refunds below are period flows.
	foreach ( bsc_metrics_order_records( array( 'type' => 'shop_order', 'date_created' => $range ) ) as $order ) {
		if ( ! $order instanceof WC_Order || ! bsc_analytics_is_checkout_order( $order ) || $order->has_status( 'checkout-draft' ) ) {
			continue;
		}
		++$sales['web_created'];
		bsc_metrics_wompi_created( $sales, $order );
		bsc_count_web_channel( $sales, $order, 'created' );
		if ( $order->has_status( array( 'shipped', 'completed' ) ) ) {
			++$sales['web_shipped'];
		}
		if ( ( $order->get_date_paid() || $order->has_status( array( 'processing', 'preparing', 'shipped', 'completed', 'refunded' ) ) )
			&& ! bsc_analytics_order_is_paid( $order ) ) {
			++$sales['web_unverified'];
		}
	}
	foreach ( bsc_metrics_order_records( array( 'type' => 'shop_order', 'date_paid' => $range ) ) as $order ) {
		if ( ! $order instanceof WC_Order || ! bsc_analytics_order_is_paid( $order ) ) {
			continue;
		}
		$value = $currency === $order->get_currency() ? (float) $order->get_total() : 0.0;
		++$sales['paid_orders'];
		$sales['paid_amount'] += $value;
		if ( ! bsc_analytics_is_checkout_order( $order ) ) {
			continue;
		}
		++$sales['checkout_orders'];
		++$sales['ga4_delivery']['purchase'][ bsc_metrics_delivery_state( $order, $order ) ];
		$sales['checkout_amount'] += $value;
		bsc_count_web_channel( $sales, $order, 'payment', $value );
		foreach ( $order->get_items() as $item ) {
			$id = $item->get_product_id();
			if ( $id > 0 ) {
				$sales['products'][ $id ] ??= array( 'purchases' => 0, 'revenue' => 0.0 );
				$sales['products'][ $id ]['purchases'] += (int) $item->get_quantity();
				if ( $currency === $order->get_currency() ) {
					$sales['products'][ $id ]['revenue'] += (float) $item->get_total();
				}
			}
		}
	}

	foreach ( bsc_metrics_order_records( array( 'type' => 'shop_order_refund', 'date_created' => $range ) ) as $refund ) {
		if ( ! $refund instanceof WC_Order_Refund || (float) $refund->get_amount() <= 0 ) {
			continue;
		}
		$order = wc_get_order( $refund->get_parent_id() );
		if ( $order instanceof WC_Order && bsc_analytics_order_is_paid( $order ) ) {
			++$sales['refund_count'];
			if ( bsc_analytics_is_checkout_order( $order ) ) {
				++$sales['web_refunds'];
				++$sales['ga4_delivery']['refund'][ bsc_metrics_delivery_state( $refund, $order ) ];
				bsc_count_web_channel( $sales, $order, 'refund', $currency === $order->get_currency() ? (float) $refund->get_amount() : 0.0 );
				if ( $currency === $order->get_currency() ) {
					$sales['web_refund_total'] += (float) $refund->get_amount();
				}
			}
			if ( $currency === $order->get_currency() ) {
				$sales['refund_amount'] += (float) $refund->get_amount();
			}
		}
	}
	$sales['web_net'] = $sales['checkout_amount'] - $sales['web_refund_total'];
	uasort( $sales['channels'], static function ( array $a, array $b ): int {
		return ( $b['payments'] <=> $a['payments'] ) ?: ( $b['created'] <=> $a['created'] ) ?: strcmp( $a['channel'], $b['channel'] );
	} );
	return $sales;
}

function bsc_metrics_get_summary( string $start_date, string $end_date ): array {
	$store            = bsc_metrics_get_store();
	$counters         = bsc_metrics_empty_counters();
	$products         = array();
	$product_defaults = array( 'views' => 0, 'add_to_cart' => 0, 'purchases' => 0, 'revenue' => 0.0 );
	$searches         = array();

	foreach ( $store['days'] as $date => $day_counters ) {
		if ( ! is_array( $day_counters ) || ! bsc_metrics_date_in_range( (string) $date, $start_date, $end_date ) ) {
			continue;
		}

		foreach ( $counters as $counter => $current_value ) {
			$counters[ $counter ] = $current_value + (float) ( $day_counters[ $counter ] ?? 0 );
		}
	}

	foreach ( $store['product_days'] as $date => $day_products ) {
		if ( ! is_array( $day_products ) || ! bsc_metrics_date_in_range( (string) $date, $start_date, $end_date ) ) {
			continue;
		}

		foreach ( $day_products as $product_id => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$product_id = absint( $product_id );
			if ( $product_id < 1 ) {
				continue;
			}

			$products[ $product_id ] ??= $product_defaults;
			$products[ $product_id ]['views']       += (int) ( $row['views'] ?? 0 );
			$products[ $product_id ]['add_to_cart'] += (int) ( $row['add_to_cart'] ?? 0 );
		}
	}

	// Replace the old order-created counters with the paid orders stored by WooCommerce.
	$sales = bsc_metrics_period_sales( $start_date, $end_date );
	$counters['purchase']         = $sales['checkout_orders'];
	$counters['purchase_revenue'] = $sales['checkout_amount'];
	foreach ( $sales['products'] as $id => $row ) {
		$products[ $id ] = $row + ( $products[ $id ] ?? $product_defaults );
	}
	unset( $sales['products'] );

	foreach ( $store['search_days'] as $date => $day_searches ) {
		if ( ! is_array( $day_searches ) || ! bsc_metrics_date_in_range( (string) $date, $start_date, $end_date ) ) {
			continue;
		}

		foreach ( $day_searches as $hash => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$query = bsc_metrics_normalize_query( (string) ( $row['query'] ?? '' ) );
			if ( '' === $query ) {
				continue;
			}

			if ( empty( $searches[ $hash ] ) ) {
				$searches[ $hash ] = array(
					'query'      => $query,
					'count'      => 0,
					'no_results' => 0,
					'last_at'    => '',
				);
			}

			$searches[ $hash ]['count']      += (int) ( $row['count'] ?? 0 );
			$searches[ $hash ]['no_results'] += (int) ( $row['no_results'] ?? 0 );
			$searches[ $hash ]['last_at']     = max( $searches[ $hash ]['last_at'], (string) ( $row['last_at'] ?? '' ) );
		}
	}

	uasort(
		$products,
		static function ( array $a, array $b ): int {
			return $b['views'] <=> $a['views'];
		}
	);
	$top_products = array();
	foreach ( array_slice( $products, 0, 8, true ) as $id => $product ) {
		$top_products[] = $product + array(
			'product_id' => $id,
			'title'      => get_the_title( $id ),
			'edit_url'   => admin_url( 'admin.php?page=bsc-product-edit&id=' . $id ),
		);
	}

	$no_result_searches = array_filter(
		$searches,
		static fn( array $row ): bool => (int) $row['no_results'] > 0
	);
	uasort(
		$no_result_searches,
		static function ( array $a, array $b ): int {
			return $b['no_results'] <=> $a['no_results'];
		}
	);

	return array(
		'counters'           => $counters,
		'top_products'       => $top_products,
		'no_result_searches' => array_slice( array_values( $no_result_searches ), 0, 8 ),
		'abandoned_snapshot' => bsc_metrics_get_abandoned_cart_snapshot(),
		'sales'              => $sales,
	);
}

function bsc_metrics_rate( float $numerator, float $denominator ): float {
	if ( $denominator <= 0 ) {
		return 0.0;
	}

	return round( ( $numerator / $denominator ) * 100, 1 );
}
