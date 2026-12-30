<?php
/**
 * Fail-closed contract for a future pending-order resume flow.
 *
 * This file is intentionally not included by functions.php and registers no
 * route, hook, cron job, or sender. Integrators must supply a freshly calculated
 * quote and fresh channel consent every time they evaluate or verify a claim.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/**
 * Classify an order against its current WooCommerce state and a fresh quote.
 *
 * @param mixed $order WooCommerce order.
 * @param mixed $consent Strict boolean from the current email consent provider.
 * @param mixed $quote Freshly recalculated quote from the current catalog and shipping rules.
 */
function bsc_order_recovery_eligibility( $order, $consent, $quote ): string {
	if ( ! class_exists( 'WC_Order' ) || ! $order instanceof WC_Order ) {
		return 'invalid_order';
	}
	if ( true !== $consent ) {
		return 'no_consent';
	}
	if ( ! bsc_order_recovery_quote_matches( $order, $quote ) ) {
		return 'quote_changed';
	}
	try {
		if ( $order->get_id() < 1 || $order->get_customer_id() < 1 ) {
			return 'invalid_order';
		}
		if ( $order->get_date_paid() || in_array( $order->get_status(), array( 'processing', 'completed', 'preparing', 'shipped' ), true ) ) {
			return 'payment_approved';
		}
		if ( '' !== (string) $order->get_transaction_id()
			|| '' !== (string) $order->get_meta( '_bsc_wompi_pending_id', true )
			|| '' !== (string) $order->get_meta( '_bsc_payment_review_required', true ) || 'on-hold' === $order->get_status() ) {
			return 'payment_uncertain';
		}
		if ( 'pending' !== $order->get_status() || ! $order->needs_payment() ) {
			return 'invalid_order';
		}
		if ( ! is_numeric( $order->get_total() ) || (float) $order->get_total() <= 0 ) {
			return 'invalid_order';
		}
	} catch ( Throwable ) {
		return 'state_unavailable';
	}
	return '';
}

/**
 * Compare a current WooCommerce order with a quote recalculated now.
 *
 * The adapter must set `stock_valid` only after checking the BSC/Woo stock pools
 * and include the total after current discounts, tax and shipping.
 *
 * @param mixed $quote Fresh quote adapter result.
 */
function bsc_order_recovery_quote_matches( WC_Order $order, $quote ): bool {
	if ( ! is_array( $quote ) || true !== ( $quote['stock_valid'] ?? null )
		|| ! is_string( $quote['currency'] ?? null ) || ! is_int( $quote['total_minor'] ?? null )
		|| ! is_array( $quote['lines'] ?? null ) || ! array_is_list( $quote['lines'] ) ) {
		return false;
	}
	try {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
		$factor   = 10 ** max( 0, min( 6, (int) $decimals ) );
		$total    = (int) round( (float) $order->get_total() * $factor );
		if ( strtoupper( $quote['currency'] ) !== strtoupper( (string) $order->get_currency() ) || $quote['total_minor'] !== $total ) {
			return false;
		}
		$current = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) || ! method_exists( $item, 'get_variation_id' )
				|| ! method_exists( $item, 'get_quantity' ) || ! method_exists( $item, 'get_meta' ) ) {
				return false;
			}
			$current[] = array(
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'quantity'     => (int) $item->get_quantity(),
				'variant_key'  => (string) $item->get_meta( '_bsc_product_variant_key', true ),
			);
		}
		$quoted = array();
		foreach ( $quote['lines'] as $line ) {
			if ( ! is_array( $line ) || ! is_int( $line['product_id'] ?? null ) || ! is_int( $line['variation_id'] ?? null )
				|| ! is_int( $line['quantity'] ?? null ) || ! is_string( $line['variant_key'] ?? null )
				|| $line['product_id'] < 1 || $line['variation_id'] < 0 || $line['quantity'] < 1 ) {
				return false;
			}
			$quoted[] = array(
				'product_id'   => $line['product_id'],
				'variation_id' => $line['variation_id'],
				'quantity'     => $line['quantity'],
				'variant_key'  => $line['variant_key'],
			);
		}
		$sort = static function ( array &$lines ): void {
			usort( $lines, static fn( array $a, array $b ): int => array( $a['product_id'], $a['variation_id'], $a['variant_key'] ) <=> array( $b['product_id'], $b['variation_id'], $b['variant_key'] ) );
		};
		$sort( $current );
		$sort( $quoted );
		return $current === $quoted;
	} catch ( Throwable ) {
		return false;
	}
}

/** Create a short-lived, order-bound claim after current eligibility passes. */
function bsc_order_recovery_issue_claim( WC_Order $order, $consent, $quote, int $now, int $ttl = 3600 ): string {
	if ( '' !== bsc_order_recovery_eligibility( $order, $consent, $quote ) || $now < 1 || $ttl < 60 || $ttl > DAY_IN_SECONDS || ! function_exists( 'wp_salt' ) ) {
		return '';
	}
	$payload = 'v1.' . (int) $order->get_id() . '.' . (int) $order->get_customer_id() . '.' . ( $now + $ttl );
	$mac     = hash_hmac( 'sha256', $payload . '|' . $order->get_order_key(), wp_salt( 'auth' ) );
	return $payload . '.' . $mac;
}

/** Verify a claim, then repeat every mutable eligibility check against current state. */
function bsc_order_recovery_verify_claim( string $claim, WC_Order $order, int $viewer_id, $consent, $quote, int $now ): bool {
	if ( ! preg_match( '/^v1\.([1-9][0-9]*)\.([1-9][0-9]*)\.([1-9][0-9]*)\.([a-f0-9]{64})$/D', $claim, $matches )
		|| ! function_exists( 'wp_salt' ) ) {
		return false;
	}
	$order_id  = (int) $matches[1];
	$owner_id  = (int) $matches[2];
	$expires   = (int) $matches[3];
	$payload   = 'v1.' . $order_id . '.' . $owner_id . '.' . $expires;
	$expected  = hash_hmac( 'sha256', $payload . '|' . $order->get_order_key(), wp_salt( 'auth' ) );
	if ( $now < 1 || $viewer_id < 1 || ! hash_equals( $expected, $matches[4] ) || $order_id !== (int) $order->get_id() || $owner_id !== $viewer_id
		|| $owner_id !== (int) $order->get_customer_id() || $expires <= $now || $expires - $now > DAY_IN_SECONDS ) {
		return false;
	}
	return '' === bsc_order_recovery_eligibility( $order, $consent, $quote );
}
