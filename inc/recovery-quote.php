<?php
/**
 * Current, read-only quote and last-moment payment check for a pending-order resume.
 *
 * Isolated like recovery-order-claim.php: not loaded by functions.php, no route,
 * hook, cron job or sender. It never creates a charge and never writes to an order.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/**
 * Recalculate discounts, shipping and tax for an order's lines at today's rules.
 *
 * Fails closed (`shipping_valid: false`) whenever any component cannot be proven:
 * refunds, unknown destination, an invalid/expired coupon, or tax settings this
 * adapter cannot reproduce. Prices of the lines were already compared with the
 * current catalog by bsc_order_recovery_current_quote().
 *
 * @param array<int,array<string,mixed>> $lines Lines from the current quote.
 * @return array{shipping_valid:bool,currency:string,total_minor:int}
 */
function bsc_order_recovery_readonly_totals( WC_Order $order, array $lines ): array {
	$invalid = array( 'shipping_valid' => false, 'currency' => '', 'total_minor' => -1 );
	foreach ( array( 'wc_get_price_decimals', 'get_option', 'bsc_get_bogota_shipping_price', 'bsc_get_other_shipping_price',
		'bsc_get_san_andres_shipping_price', 'bsc_is_san_andres_destination', 'bsc_is_bogota_or_cundinamarca_destination' ) as $required ) {
		if ( ! function_exists( $required ) ) {
			return $invalid;
		}
	}
	if ( ! class_exists( 'WC_Discounts' ) || ! class_exists( 'WC_Coupon' ) ) {
		return $invalid;
	}
	try {
		if ( (float) $order->get_total_refunded() > 0 || ! $lines ) {
			return $invalid;
		}
		$factor = 10 ** max( 0, min( 6, (int) wc_get_price_decimals() ) );

		// Goods, per line, in minor units, and the part of them that ships.
		$goods      = 0;
		$shippable  = 0;
		$line_bases = array();
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				return $invalid;
			}
			$product = $item->get_product();
			if ( ! $product instanceof WC_Product || ! is_numeric( $item->get_subtotal() ) ) {
				return $invalid;
			}
			$amount = (int) round( (float) $item->get_subtotal() * $factor );
			$goods += $amount;
			$line_bases[ $item_id ] = array( 'amount' => $amount, 'class' => (string) $item->get_tax_class(), 'ships' => $product->needs_shipping() );
			if ( $product->needs_shipping() ) {
				$shippable += $amount;
			}
		}

		// Discounts: every coupon must still be valid today for this very order.
		$discount_by_item = array();
		$free_coupon      = false;
		$discounts        = new WC_Discounts( $order );
		foreach ( $order->get_coupon_codes() as $code ) {
			$coupon = new WC_Coupon( (string) $code );
			if ( ! $coupon->get_id() ) {
				return $invalid;
			}
			$valid = $discounts->is_coupon_valid( $coupon );
			if ( true !== $valid ) {
				return $invalid;
			}
			if ( true !== $discounts->apply_coupon( $coupon ) ) {
				return $invalid;
			}
			$free_coupon = $free_coupon || $coupon->get_free_shipping();
		}
		foreach ( $discounts->get_discounts_by_item() as $item_id => $value ) {
			$discount_by_item[ $item_id ] = (int) round( (float) $value * $factor );
		}
		$discount_total = 0;
		$shippable_net  = 0;
		foreach ( $line_bases as $item_id => $base ) {
			$off = min( $base['amount'], (int) ( $discount_by_item[ $item_id ] ?? 0 ) );
			$discount_total += $off;
			$line_bases[ $item_id ]['net'] = $base['amount'] - $off;
			if ( $base['ships'] ) {
				$shippable_net += $base['amount'] - $off;
			}
		}

		// Shipping: free from the threshold on the shippable subtotal after discounts.
		$shipping = 0;
		if ( $shippable > 0 ) {
			$state = (string) $order->get_shipping_state();
			$city  = (string) $order->get_shipping_city();
			if ( '' === trim( $city ) && '' === trim( $state ) ) {
				return $invalid;
			}
			$threshold = max( 0, (int) get_option( 'bsc_free_shipping_threshold', 300000 ) );
			if ( $free_coupon || $shippable_net >= $threshold * $factor ) {
				$shipping = 0;
			} elseif ( bsc_is_san_andres_destination( $state, $city ) ) {
				$shipping = bsc_get_san_andres_shipping_price() * $factor;
			} elseif ( bsc_is_bogota_or_cundinamarca_destination( $state, $city ) ) {
				$shipping = bsc_get_bogota_shipping_price() * $factor;
			} else {
				$shipping = bsc_get_other_shipping_price() * $factor;
			}
		}

		// Tax: only the simple, verifiable settings are supported.
		$tax = 0;
		if ( function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() ) {
			if ( ! class_exists( 'WC_Tax' ) || ( function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax() ) ) {
				return $invalid;
			}
			$location = array(
				'country'  => (string) $order->get_shipping_country(),
				'state'    => (string) $order->get_shipping_state(),
				'postcode' => (string) $order->get_shipping_postcode(),
				'city'     => (string) $order->get_shipping_city(),
			);
			foreach ( $line_bases as $base ) {
				$rates = WC_Tax::find_rates( $location + array( 'tax_class' => $base['class'] ) );
				$tax  += (int) round( array_sum( WC_Tax::calc_tax( $base['net'], $rates, false ) ) );
			}
			if ( $shipping > 0 ) {
				$rates = WC_Tax::find_shipping_rates( $location );
				$tax  += (int) round( array_sum( WC_Tax::calc_tax( $shipping, $rates, false ) ) );
			}
		}

		$total = $goods - $discount_total + $shipping + $tax;
		if ( $total < 1 ) {
			return $invalid;
		}
		return array(
			'shipping_valid' => true,
			'currency'       => strtoupper( (string) $order->get_currency() ),
			'total_minor'    => $total,
		);
	} catch ( Throwable ) {
		return $invalid;
	}
}

/**
 * Ask Wompi, right now, for every transaction made against this order.
 *
 * Uses the gateway's existing API client. Returns one of: `none` (Wompi knows no
 * transaction), `final_failed` (all are DECLINED/VOIDED/ERROR), `approved`,
 * `pending`, or `unavailable` (API error, malformed or mismatched data, unknown status).
 */
function bsc_order_recovery_wompi_status( WC_Order $order ): string {
	if ( ! class_exists( 'Wompi_Portal_Pagos_API' ) || ! function_exists( 'bsc_wompi_valid_transaction_id' ) ) {
		return 'unavailable';
	}
	try {
		$order_id = (int) $order->get_id();
		if ( $order_id < 1 ) {
			return 'unavailable';
		}
		$response = Wompi_Portal_Pagos_API::instance()->request( 'GET', '/transactions?reference=' . rawurlencode( (string) $order_id ), null, true );
		if ( ! is_object( $response ) || ! isset( $response->data ) || ! is_array( $response->data ) ) {
			return 'unavailable';
		}
		$seen_failed = false;
		$pending     = false;
		foreach ( $response->data as $transaction ) {
			if ( ! is_object( $transaction ) || ! bsc_wompi_valid_transaction_id( $transaction->id ?? null )
				|| ! is_scalar( $transaction->reference ?? null ) || (string) $transaction->reference !== (string) $order_id
				|| ! is_string( $transaction->status ?? null ) ) {
				return 'unavailable';
			}
			if ( 'APPROVED' === $transaction->status ) {
				return 'approved';
			}
			if ( 'PENDING' === $transaction->status ) {
				$pending = true;
			} elseif ( in_array( $transaction->status, array( 'DECLINED', 'VOIDED', 'ERROR' ), true ) ) {
				$seen_failed = true;
			} else {
				return 'unavailable';
			}
		}
		return $pending ? 'pending' : ( $seen_failed ? 'final_failed' : 'none' );
	} catch ( Throwable ) {
		return 'unavailable';
	}
}

/**
 * Decide, as late as possible, whether a reminder for this order may leave.
 *
 * Reloads the order from storage, evaluates consent/quote/eligibility, queries
 * Wompi, then reloads and evaluates again: a payment that lands while the quote or
 * the HTTP call is in flight blocks the reminder. This never charges or sends.
 *
 * @param callable|null $reload  fn( int $order_id ): ?WC_Order, defaults to wc_get_order().
 * @param callable|null $status  fn( WC_Order ): string, defaults to the Wompi query.
 * @return array{send:bool,reason:string}
 */
function bsc_order_recovery_prepare_reminder( int $order_id, callable $resolve_total, ?callable $reload = null, ?callable $status = null ): array {
	$block  = static fn( string $reason ): array => array( 'send' => false, 'reason' => $reason );
	$reload = $reload ?? ( function_exists( 'wc_get_order' ) ? 'wc_get_order' : null );
	$status = $status ?? 'bsc_order_recovery_wompi_status';
	if ( $order_id < 1 || ! is_callable( $reload ) || ! is_callable( $status ) ) {
		return $block( 'state_unavailable' );
	}
	try {
		$order = $reload( $order_id );
		if ( ! $order instanceof WC_Order || (int) $order->get_id() !== $order_id ) {
			return $block( 'invalid_order' );
		}
		$inspection = bsc_order_recovery_inspect( $order, $resolve_total );
		if ( ! $inspection['eligible'] ) {
			return $block( (string) $inspection['reason'] );
		}
		$wompi = (string) $status( $order );
		if ( in_array( $wompi, array( 'approved', 'pending' ), true ) ) {
			return $block( 'approved' === $wompi ? 'payment_approved' : 'payment_uncertain' );
		}
		if ( ! in_array( $wompi, array( 'none', 'final_failed' ), true ) ) {
			return $block( 'wompi_unavailable' );
		}
		// The gateway call can be slow: look at the stored order once more.
		$fresh = $reload( $order_id );
		if ( ! $fresh instanceof WC_Order || (int) $fresh->get_id() !== $order_id ) {
			return $block( 'invalid_order' );
		}
		$final = bsc_order_recovery_inspect( $fresh, $resolve_total );
		return $final['eligible'] ? array( 'send' => true, 'reason' => 'eligible' ) : $block( (string) $final['reason'] );
	} catch ( Throwable ) {
		return $block( 'state_unavailable' );
	}
}
