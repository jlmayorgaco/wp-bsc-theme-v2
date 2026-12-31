<?php
/**
 * RET-04: read-only reconciliation of one customer's Bubble Points against
 * their WooCommerce orders. Never writes to the ledger, balances or orders.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'bsc_bp_user_totals_reconciliation' ) ) {
	/**
	 * Compare what WooCommerce says a customer earned with the points ledger.
	 *
	 * Expected points per order = points of the paid total, reduced in proportion
	 * to refunds, and 0 when the order is not (or no longer) paid. Redemptions
	 * must equal the points recorded on the customer's published coupons. The
	 * stored balance must equal the ledger, and the ledger must equal
	 * expected earnings - redemptions + other manual movements. Cash totals
	 * (paid, refunded, net, points discount) cover every order with a payment date.
	 *
	 * @param int $user_id Customer ID.
	 * @param int $limit   Maximum orders inspected.
	 * @return array<string,mixed>
	 */
	function bsc_bp_user_totals_reconciliation( int $user_id, int $limit = 1000 ): array {
		global $wpdb;
		$out = array(
			'user_id'         => $user_id,
			'orders'          => 0,
			'paid_orders'     => 0,
			'paid_total'      => 0.0,
			'refunded_total'  => 0.0,
			'net_paid'        => 0.0,
			'points_discount' => 0.0,
			'expected_earned' => 0,
			'ledger_earned'   => 0,
			'redeemed'        => 0,
			'coupon_points'   => 0,
			'other'           => 0,
			'ledger_balance'  => 0,
			'stored_balance'  => 0,
			'truncated'       => false,
			'mismatches'      => array(),
			'matches'         => false,
		);
		if ( $user_id <= 0 || ! function_exists( 'wc_get_orders' ) ) {
			return $out;
		}
		$limit = max( 1, min( 5000, $limit ) );
		$table = bsc_bp_table();
		$order_reasons = "'order_complete','order_refund','order_reconcile'";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Internal ledger table; user_id is prepared.
		$ledger_orders = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT order_id, SUM(delta) AS net FROM {$table} WHERE user_id = %d AND order_id IS NOT NULL AND reason IN ({$order_reasons}) GROUP BY order_id", $user_id ) ) as $row ) {
			$ledger_orders[ (int) $row->order_id ] = (int) $row->net;
		}
		$out['redeemed']       = -(int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(delta),0) FROM {$table} WHERE user_id = %d AND reason = 'redeem'", $user_id ) );
		$out['other']          = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(delta),0) FROM {$table} WHERE user_id = %d AND reason NOT IN ({$order_reasons},'redeem')", $user_id ) );
		$out['ledger_balance'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(delta),0) FROM {$table} WHERE user_id = %d", $user_id ) );
		$out['coupon_points']  = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(CAST(used.meta_value AS SIGNED)),0) FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} owner ON owner.post_id = p.ID AND owner.meta_key = '_bsc_bp_user_id' AND owner.meta_value = %s
			INNER JOIN {$wpdb->postmeta} used ON used.post_id = p.ID AND used.meta_key = '_bsc_bp_points_used'
			WHERE p.post_type = 'shop_coupon' AND p.post_status IN ('publish','trash')",
			(string) $user_id
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$out['stored_balance'] = bsc_bp_get_balance( $user_id );

		$orders = wc_get_orders( array(
			'customer_id' => $user_id,
			'type'        => 'shop_order',
			'status'      => array_keys( wc_get_order_statuses() ),
			'limit'       => $limit,
			'orderby'     => 'ID',
			'order'       => 'ASC',
		) );
		$out['truncated'] = count( $orders ) >= $limit;
		$points_coupon    = array();
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			++$out['orders'];
			$id       = $order->get_id();
			$total    = (float) $order->get_total();
			$refunded = (float) $order->get_total_refunded();
			$expected = 0;
			if ( bsc_bp_order_is_awardable( $order ) && $total > 0 ) {
				$expected = (int) floor( bsc_bp_calculate_order_points( $order ) * max( 0, $total - $refunded ) / $total );
			}
			// Cash view: every order that was paid, even if later refunded or cancelled.
			if ( $order->get_date_paid( 'edit' ) ) {
				++$out['paid_orders'];
				$out['paid_total']     += $total;
				$out['refunded_total'] += $refunded;
				foreach ( $order->get_items( 'coupon' ) as $item ) {
					$code = wc_format_coupon_code( $item->get_code() );
					if ( ! isset( $points_coupon[ $code ] ) ) {
						$coupon_id              = wc_get_coupon_id_by_code( $code );
						$points_coupon[ $code ] = $coupon_id && '' !== (string) get_post_meta( $coupon_id, '_bsc_bp_points_used', true );
					}
					if ( $points_coupon[ $code ] ) {
						$out['points_discount'] += (float) $item->get_discount() + (float) $item->get_discount_tax();
					}
				}
			}
			$ledger = $ledger_orders[ $id ] ?? 0;
			unset( $ledger_orders[ $id ] );
			$out['expected_earned'] += $expected;
			$out['ledger_earned']   += $ledger;
			if ( $expected !== $ledger ) {
				$out['mismatches'][] = array(
					'type'     => ( 0 === $ledger && $expected > 0 ) ? 'missing_credit' : 'order_points_mismatch',
					'order_id' => $id,
					'expected' => $expected,
					'ledger'   => $ledger,
				);
			}
		}
		if ( ! $out['truncated'] ) {
			foreach ( $ledger_orders as $id => $net ) {
				$out['ledger_earned'] += $net;
				if ( 0 !== $net ) {
					$out['mismatches'][] = array( 'type' => 'ledger_without_order', 'order_id' => $id, 'expected' => 0, 'ledger' => $net );
				}
			}
		}
		$out['net_paid'] = $out['paid_total'] - $out['refunded_total'];

		if ( $out['redeemed'] !== $out['coupon_points'] ) {
			$out['mismatches'][] = array( 'type' => 'redeem_coupon_mismatch', 'expected' => $out['coupon_points'], 'ledger' => $out['redeemed'] );
		}
		if ( $out['stored_balance'] !== $out['ledger_balance'] ) {
			$out['mismatches'][] = array( 'type' => 'balance_mismatch', 'expected' => $out['ledger_balance'], 'ledger' => $out['stored_balance'] );
		}
		if ( ! $out['truncated'] && $out['ledger_balance'] !== $out['expected_earned'] - $out['coupon_points'] + $out['other'] ) {
			$out['mismatches'][] = array( 'type' => 'balance_formula', 'expected' => $out['expected_earned'] - $out['coupon_points'] + $out['other'], 'ledger' => $out['ledger_balance'] );
		}
		$out['matches'] = ! $out['mismatches'] && ! $out['truncated'];
		return $out;
	}
}
