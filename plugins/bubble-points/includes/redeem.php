<?php
/**
 * Bubble Points order award hooks.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'bsc_bp_normalize_order_status' ) ) {
	/**
	 * Normalize WooCommerce status keys for comparisons.
	 *
	 * @param string $status Raw order status.
	 * @return string
	 */
	function bsc_bp_normalize_order_status( string $status ): string {
		return preg_replace( '/^wc-/', '', sanitize_key( $status ) );
	}
}

if ( ! function_exists( 'bsc_bp_awardable_order_statuses' ) ) {
	/**
	 * Get order statuses that should award Bubble Points.
	 *
	 * @return array
	 */
	function bsc_bp_awardable_order_statuses(): array {
		$statuses = apply_filters(
			'bsc_bp_awardable_order_statuses',
			array( 'processing', 'preparing', 'shipped', 'completed' )
		);

		return array_values(
			array_unique(
				array_filter(
					array_map(
						static function ( $status ): string {
							return bsc_bp_normalize_order_status( (string) $status );
						},
						(array) $statuses
					)
				)
			)
		);
	}
}

if ( ! function_exists( 'bsc_bp_order_is_awardable' ) ) {
	/**
	 * Check whether an order is in a points-awarding status.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	function bsc_bp_order_is_awardable( WC_Order $order ): bool {
		// WooCommerce can set date_paid when an admin manually moves an order to
		// processing. Wompi orders also need the verified payment transaction.
		if ( 'wompi' === $order->get_payment_method() && '' === trim( (string) $order->get_transaction_id() ) ) {
			return false;
		}

		return (bool) $order->get_date_paid( 'edit' ) && in_array(
			bsc_bp_normalize_order_status( $order->get_status() ),
			bsc_bp_awardable_order_statuses(),
			true
		);
	}
}

if ( ! function_exists( 'bsc_bp_calculate_order_points' ) ) {
	/**
	 * Calculate points earned by an order.
	 *
	 * @param WC_Order $order Order object.
	 * @return int
	 */
	function bsc_bp_calculate_order_points( WC_Order $order ): int {
		// Preserve the earning rule in effect when the guest purchase was paid.
		$guest_points = $order->get_meta( '_bsc_bp_guest_points', true );
		if ( '' !== $guest_points ) {
			return max( 0, (int) $guest_points );
		}
		if ( function_exists( 'bsc_calculate_order_bubble_points' ) ) {
			return max( 0, (int) bsc_calculate_order_bubble_points( $order ) );
		}

		return max( 0, (int) floor( (float) $order->get_total() / 1000 ) );
	}
}

if ( ! function_exists( 'bsc_bp_award_order_points' ) ) {
	/**
	 * Award Bubble Points for an order once and record the ledger entry.
	 *
	 * @param WC_Order|int $order_or_id Order object or ID.
	 * @param string       $source      Source context for the ledger metadata.
	 * @return array
	 */
	function bsc_bp_award_order_points( $order_or_id, string $source = 'order_status' ): array {
		if ( ! function_exists( 'wc_get_order' ) || ! function_exists( 'bsc_bp_add_ledger_entry' ) ) {
			return array(
				'ok'      => false,
				'error'   => 'dependencies_missing',
				'balance' => 0,
			);
		}

		$order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( absint( $order_or_id ) );
		if ( ! $order instanceof WC_Order ) {
			return array(
				'ok'      => false,
				'error'   => 'invalid_order',
				'balance' => 0,
			);
		}

		if ( ! bsc_bp_order_is_awardable( $order ) ) {
			return array(
				'ok'      => false,
				'error'   => 'ineligible_status',
				'balance' => bsc_bp_get_balance( (int) $order->get_user_id() ),
			);
		}

		$user_id = (int) $order->get_user_id();
		if ( $user_id <= 0 ) {
			// The billing email on the order is the guest identity. No spendable
			// balance exists until ownership of that email has been confirmed.
			$points = bsc_bp_calculate_order_points( $order );
			if ( '' === $order->get_meta( '_bsc_bp_guest_points', true ) ) {
				$order->update_meta_data( '_bsc_bp_guest_points', $points );
				$order->save_meta_data();
			}
			return array(
				'ok'            => true,
				'error'         => null,
				'pending_guest' => true,
				'points'        => $points,
				'balance'       => 0,
			);
		}

		$existing_points = (int) $order->get_meta( '_bsc_bp_points_awarded', true );
		if ( $existing_points > 0 ) {
			return array(
				'ok'              => true,
				'error'           => null,
				'already_awarded' => true,
				'points'          => $existing_points,
				'balance'         => bsc_bp_get_balance( $user_id ),
			);
		}

		$points = bsc_bp_calculate_order_points( $order );
		if ( $points <= 0 ) {
			return array(
				'ok'      => false,
				'error'   => 'no_points',
				'points'  => 0,
				'balance' => bsc_bp_get_balance( $user_id ),
			);
		}

		$result = bsc_bp_add_ledger_entry(
			$user_id,
			$points,
			'order_complete',
			$order->get_id(),
			array(
				'order_total' => $order->get_total(),
				'currency'    => $order->get_currency(),
				'status'      => $order->get_status(),
				'source'      => sanitize_key( $source ),
			)
		);

		if ( empty( $result['ok'] ) ) {
			return $result;
		}
		$points = isset( $result['delta'] ) ? (int) $result['delta'] : $points;

		$order->update_meta_data( '_bsc_bp_points_awarded', $points );
		$order->update_meta_data( '_bsc_bp_points_awarded_at', current_time( 'mysql' ) );
		$order->update_meta_data( '_bsc_bp_points_ledger_id', (int) ( $result['insert_id'] ?? 0 ) );
		$order->save_meta_data();

		$result['points'] = $points;

		return $result;
	}
}

if ( ! function_exists( 'bsc_bp_award_order_points_on_status_change' ) ) {
	/**
	 * Award points when an order enters an eligible status.
	 *
	 * @param int           $order_id   Order ID.
	 * @param string        $old_status Previous status.
	 * @param string        $new_status New status.
	 * @param WC_Order|null $order      Order object when provided by WooCommerce.
	 * @return void
	 */
	function bsc_bp_award_order_points_on_status_change( $order_id, $old_status, $new_status, $order = null ): void {
		if ( ! in_array( bsc_bp_normalize_order_status( (string) $new_status ), bsc_bp_awardable_order_statuses(), true ) ) {
			return;
		}

		bsc_bp_award_order_points(
			$order instanceof WC_Order ? $order : absint( $order_id ),
			'status_' . bsc_bp_normalize_order_status( (string) $new_status )
		);
	}
}

if ( ! function_exists( 'bsc_bp_award_order_points_on_payment_complete' ) ) {
	/**
	 * Award points after WooCommerce marks a payment complete.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	function bsc_bp_award_order_points_on_payment_complete( $order_id ): void {
		bsc_bp_award_order_points( absint( $order_id ), 'payment_complete' );
	}
}

add_action( 'woocommerce_order_status_changed', 'bsc_bp_award_order_points_on_status_change', 20, 4 );
add_action( 'woocommerce_payment_complete', 'bsc_bp_award_order_points_on_payment_complete', 20, 1 );

/** Reconcile the order's net benefit, including partial refunds and later reinstatement. */
function bsc_bp_reconcile_order_points( int $order_id, bool $schedule_retry = true ) {
	$reconciled = BSC_DB_Lock::run( 'points-order:' . $order_id, static function () use ( $order_id ) {
		global $wpdb;
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_user_id() ) {
			return;
		}
		$user_id = (int) $order->get_user_id();
		return bsc_bp_with_user_lock( $user_id, static function () use ( $order, $order_id, $user_id, $wpdb ) {
			$table = bsc_bp_table();
			$rows = $wpdb->get_row( $wpdb->prepare(
				"SELECT MAX(id) AS last_id, SUM(delta) AS net, SUM(CASE WHEN reason = 'order_complete' THEN delta ELSE 0 END) AS awarded FROM {$table} WHERE user_id = %d AND order_id = %d AND reason IN ('order_complete', 'order_refund', 'order_reconcile')",
				$user_id, $order_id
			) );
			$awarded = (int) ( $rows->awarded ?? 0 );
			if ( $awarded <= 0 ) {
				return;
			}
			$total = (float) $order->get_total();
			$target = $total > 0 ? (int) floor( $awarded * max( 0, $total - (float) $order->get_total_refunded() ) / $total ) : 0;
			if ( ! bsc_bp_order_is_awardable( $order ) ) {
				$target = 0;
			}
			$delta = $target - (int) ( $rows->net ?? 0 );
			if ( 0 === $delta ) {
				return;
			}
			$result = bsc_bp_add_ledger_entry( $user_id, $delta, 'order_reconcile', $order_id, array(
				'event_key' => 'reconcile:order:' . $order_id . ':after:' . (int) $rows->last_id . ':target:' . $target,
				'refunded_total' => $order->get_total_refunded(),
				'status' => $order->get_status(),
			), true );
			return $result;
		} );
	} );
	if ( $schedule_retry && ( is_wp_error( $reconciled ) || ( is_array( $reconciled ) && empty( $reconciled['ok'] ) ) ) ) {
		$order = wc_get_order( $order_id );
		if ( $order ) { $order->add_order_note( 'Conciliación de Bubble Points pendiente; se reintentará automáticamente.' ); }
		// WP-Cron deduplicates pending retries; this also handles failure to acquire either lock.
		wp_schedule_single_event( time() + 300, 'bsc_bp_reconcile_order_points', array( $order_id ) );
	}
	return $reconciled;
}
add_action( 'bsc_bp_reconcile_order_points', 'bsc_bp_reconcile_order_points' );
add_action( 'woocommerce_order_status_changed', 'bsc_bp_reconcile_order_points', 30, 1 );
add_action( 'woocommerce_payment_complete', 'bsc_bp_reconcile_order_points', 30, 1 );
add_action( 'woocommerce_order_refunded', 'bsc_bp_reconcile_order_points', 30, 1 );

if ( ! function_exists( 'bsc_bp_redeem_for_request' ) ) {
	/**
	 * VT11: redeem one configured tier for a verified customer, keyed by a request ID.
	 *
	 * Same coupon rules as the account page (fixed cart, single use, restricted to the
	 * account email, 60 days). Repeating a request ID returns the same coupon without a
	 * second debit; a request ID from another customer or tier is refused. When
	 * $expected_balance is given and the balance changed since the customer saw it,
	 * nothing is redeemed.
	 *
	 * @param int      $user_id          Verified customer.
	 * @param int      $points           Points of a tier in config/coupons.php.
	 * @param string   $request_id       UUID created by the server for this proposal.
	 * @param int|null $expected_balance Balance shown to the customer.
	 * @param string   $context          Ledger context.
	 * @return array{ok:bool,error?:string,coupon_id?:int,coupon_code?:string,coupon_value?:int,points_used?:int,balance?:int,replay?:bool}
	 */
	function bsc_bp_redeem_for_request( int $user_id, int $points, string $request_id, ?int $expected_balance = null, string $context = 'chat_redeem' ): array {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user || ! is_email( $user->user_email ) || ! class_exists( 'WC_Coupon' ) ) {
			return array( 'ok' => false, 'error' => 'invalid_user' );
		}
		$tiers  = require dirname( __DIR__ ) . '/config/coupons.php';
		$values = array_column( $tiers, 'price', 'points' );
		if ( ! isset( $values[ $points ] ) ) {
			return array( 'ok' => false, 'error' => 'invalid_tier' );
		}
		if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $request_id ) ) {
			return array( 'ok' => false, 'error' => 'invalid_request' );
		}
		$context = sanitize_key( $context );
		$result  = bsc_bp_with_user_lock( $user_id, static function () use ( $user, $user_id, $points, $values, $request_id, $expected_balance, $context ) {
			$existing = get_posts( array(
				'post_type'        => 'shop_coupon',
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
				'numberposts'      => 2,
				'fields'           => 'ids',
				'meta_key'         => '_bsc_bp_request_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Idempotency lookup.
				'meta_value'       => $request_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Idempotency lookup.
				'suppress_filters' => true,
				'no_found_rows'    => true,
			) );
			if ( $existing ) {
				$coupon_id = (int) $existing[0];
				if ( 1 !== count( $existing ) || 'publish' !== get_post_status( $coupon_id ) || $user_id !== (int) get_post_meta( $coupon_id, '_bsc_bp_user_id', true )
					|| $points !== (int) get_post_meta( $coupon_id, '_bsc_bp_points_used', true ) ) {
					return new WP_Error( 'request_conflict', 'La solicitud no corresponde a este canje.' );
				}
				$coupon = new WC_Coupon( $coupon_id );
				return array(
					'ok'           => true,
					'coupon_id'    => $coupon_id,
					// Same spelling as the first answer; WooCommerce codes are case-insensitive.
					'coupon_code'  => (string) get_post_field( 'post_title', $coupon_id, 'raw' ),
					'coupon_value' => (int) $coupon->get_amount(),
					'points_used'  => $points,
					'balance'      => bsc_bp_get_balance( $user_id ),
					'replay'       => true,
				);
			}
			$balance = bsc_bp_get_balance( $user_id );
			if ( null !== $expected_balance && $balance !== $expected_balance ) {
				return new WP_Error( 'balance_changed', 'El saldo cambió.' );
			}
			if ( $balance < $points ) {
				return new WP_Error( 'insufficient_points', 'No tienes puntos suficientes.' );
			}
			$coupon_value = (int) $values[ $points ];
			$coupon_code  = 'BSC_' . strtoupper( wp_generate_password( 8, false, false ) );
			$ledger       = BSC_DB_Lock::transaction( static function () use ( $user, $user_id, $points, $coupon_code, $coupon_value, $request_id, $context ) {
				$coupon_id = wp_insert_post( array(
					'post_title'   => $coupon_code,
					'post_content' => 'Cupón generado por redención de Bubble Points',
					'post_status'  => 'draft',
					'post_type'    => 'shop_coupon',
					'post_author'  => $user_id,
				) );
				if ( ! $coupon_id || is_wp_error( $coupon_id ) ) {
					return new WP_Error( 'coupon_create_failed', 'No se pudo crear el cupón.' );
				}
				$metadata = array(
					'discount_type'       => 'fixed_cart',
					'coupon_amount'       => $coupon_value,
					'individual_use'      => 'yes',
					'usage_limit'         => 1,
					'customer_email'      => array( sanitize_email( $user->user_email ) ),
					'date_expires'        => strtotime( '+60 days' ),
					'_bsc_bp_user_id'     => $user_id,
					'_bsc_bp_points_used' => $points,
					'_bsc_bp_request_id'  => $request_id,
					'_bsc_bp_context'     => $context,
				);
				foreach ( $metadata as $key => $value ) {
					if ( false === update_post_meta( $coupon_id, $key, $value ) ) {
						return new WP_Error( 'coupon_metadata_failed', 'No se pudo configurar el cupón.' );
					}
				}
				$entry = bsc_bp_add_ledger_entry( $user_id, -$points, 'redeem', null, array(
					'event_key'    => 'redeem:coupon:' . $coupon_id,
					'context'      => $context,
					'coupon_id'    => (int) $coupon_id,
					'coupon_code'  => $coupon_code,
					'points_used'  => $points,
					'coupon_value' => $coupon_value,
					'timestamp'    => current_time( 'mysql' ),
				) );
				if ( empty( $entry['ok'] ) ) {
					return new WP_Error( 'insufficient_points' === ( $entry['error'] ?? '' ) ? 'insufficient_points' : 'coupon_debit_failed', 'No se pudo descontar el saldo.' );
				}
				if ( false === update_post_meta( $coupon_id, '_bsc_bp_ledger_id', (int) $entry['insert_id'] ) ) {
					return new WP_Error( 'coupon_ledger_link_failed', 'No se pudo activar el cupón.' );
				}
				$published = wp_update_post( array( 'ID' => $coupon_id, 'post_status' => 'publish' ), true );
				if ( is_wp_error( $published ) || ! $published ) {
					return new WP_Error( 'coupon_publish_failed', 'No se pudo activar el cupón.' );
				}
				return array(
					'ok'           => true,
					'coupon_id'    => (int) $coupon_id,
					'coupon_code'  => $coupon_code,
					'coupon_value' => $coupon_value,
					'points_used'  => $points,
					'balance'      => (int) $entry['balance'],
					'replay'       => false,
				);
			} );
			if ( is_wp_error( $ledger ) ) {
				// The transaction rolled back: user meta written inside it is stale in the object cache.
				wp_cache_delete( $user_id, 'user_meta' );
			}
			return $ledger;
		} );
		if ( is_wp_error( $result ) ) {
			return array( 'ok' => false, 'error' => $result->get_error_code() );
		}
		return is_array( $result ) ? $result : array( 'ok' => false, 'error' => 'redeem_failed' );
	}
}
