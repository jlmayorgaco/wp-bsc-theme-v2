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

/** Order key plus the revocation epoch: changing the epoch voids every claim issued before. */
function bsc_order_recovery_claim_secret( WC_Order $order ): string {
	$epoch = (string) $order->get_meta( '_bsc_resume_epoch', true );
	return $order->get_order_key() . ( '' === $epoch ? '' : '|' . $epoch );
}

/** Create a short-lived, order-bound claim after current eligibility passes. */
function bsc_order_recovery_issue_claim( WC_Order $order, $consent, $quote, int $now, int $ttl = 3600 ): string {
	if ( '' !== bsc_order_recovery_eligibility( $order, $consent, $quote ) || $now < 1 || $ttl < 60 || $ttl > DAY_IN_SECONDS || ! function_exists( 'wp_salt' ) ) {
		return '';
	}
	$payload = 'v1.' . (int) $order->get_id() . '.' . (int) $order->get_customer_id() . '.' . ( $now + $ttl );
	$mac     = hash_hmac( 'sha256', $payload . '|' . bsc_order_recovery_claim_secret( $order ), wp_salt( 'auth' ) );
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
	$expected  = hash_hmac( 'sha256', $payload . '|' . bsc_order_recovery_claim_secret( $order ), wp_salt( 'auth' ) );
	if ( $now < 1 || $viewer_id < 1 || ! hash_equals( $expected, $matches[4] ) || $order_id !== (int) $order->get_id() || $owner_id !== $viewer_id
		|| $owner_id !== (int) $order->get_customer_id() || $expires <= $now || $expires - $now > DAY_IN_SECONDS ) {
		return false;
	}
	return '' === bsc_order_recovery_eligibility( $order, $consent, $quote );
}

/**
 * Resolve current product/variant prices and stock without changing the order or cart.
 *
 * The injected resolver is responsible for current taxes, discounts and shipping
 * using the order destination. It must be read-only and return `shipping_valid: true`,
 * the current currency and the full current total in minor units. Missing adapters
 * fail closed so the historical order total is never mistaken for a fresh quote.
 *
 * @return array{stock_valid:bool,currency:string,total_minor:int,lines:array<int,array{product_id:int,variation_id:int,quantity:int,variant_key:string}>}
 */
function bsc_order_recovery_current_quote( WC_Order $order, callable $resolve_total ): array {
	$invalid = array( 'stock_valid' => false, 'currency' => '', 'total_minor' => -1, 'lines' => array() );
	if ( ! function_exists( 'wc_get_product' ) || ! function_exists( 'wc_get_price_decimals' ) ) {
		return $invalid;
	}
	try {
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product || ! method_exists( $order, 'get_qty_refunded_for_item' ) ) {
				return $invalid;
			}
			$product_id   = (int) $item->get_product_id();
			$variation_id = (int) $item->get_variation_id();
			$quantity     = max( 0, (int) $item->get_quantity() + min( 0, (int) $order->get_qty_refunded_for_item( $item->get_id() ) ) );
			$variant_key  = (string) $item->get_meta( '_bsc_product_variant_key', true );
			if ( $quantity < 1 ) {
				continue;
			}
			$product = wc_get_product( $variation_id > 0 ? $variation_id : $product_id );
			if ( $product_id < 1 || ! $product instanceof WC_Product || ! $product->is_purchasable() || ! $product->is_in_stock()
				|| ( $variation_id > 0 && $product_id !== (int) $product->get_parent_id() ) ) {
				return $invalid;
			}

			$unit_price = $product->get_price();
			if ( '' !== $variant_key ) {
				if ( ! function_exists( 'bsc_get_selected_product_variant_options' ) ) {
					return $invalid;
				}
				$selection = bsc_get_selected_product_variant_options( $product_id, array( 'bsc_product_variant_key' => $variant_key ) );
				$reserved = 0;
				if ( $item->get_meta( '_bsc_stock_allocated_at', true ) && ! $item->get_meta( '_bsc_stock_released', true ) ) {
					$reserved = max( 0, (int) $item->get_meta( '_bsc_stock_bodega_qty', true ) ) + max( 0, (int) $item->get_meta( '_bsc_stock_tienda_qty', true ) );
				}
				if ( ! empty( $selection['invalid'] ) || $variant_key !== (string) ( $selection['variant_key'] ?? '' )
					|| ! is_numeric( $selection['price'] ?? null ) || (int) ( $selection['stock_total'] ?? 0 ) + $reserved < $quantity ) {
					return $invalid;
				}
				$unit_price = $selection['price'];
			} elseif ( function_exists( 'bsc_product_has_saved_variant_matrix' ) && bsc_product_has_saved_variant_matrix( $product_id ) ) {
				return $invalid;
			} elseif ( class_exists( 'BSC_Stock' ) && BSC_Stock::has_dual_stock( $product_id ) ) {
				$reserved = 0;
				if ( $item->get_meta( '_bsc_stock_allocated_at', true ) && ! $item->get_meta( '_bsc_stock_released', true ) ) {
					$reserved = max( 0, (int) $item->get_meta( '_bsc_stock_bodega_qty', true ) ) + max( 0, (int) $item->get_meta( '_bsc_stock_tienda_qty', true ) );
				}
				if ( BSC_Stock::get_total_stock( $product_id ) + $reserved < $quantity ) {
					return $invalid;
				}
			} elseif ( $product->managing_stock() && ! $product->has_enough_stock( $quantity ) ) {
				return $invalid;
			}

			if ( ! is_numeric( $unit_price ) || ! is_numeric( $item->get_subtotal() ) ) {
				return $invalid;
			}
			$price_factor = 10 ** max( 0, min( 6, (int) wc_get_price_decimals() ) );
			$stored_unit  = (int) round( (float) $item->get_subtotal() * $price_factor / max( 1, (int) $item->get_quantity() ) );
			$current_unit = (int) round( (float) $unit_price * $price_factor );
			if ( $stored_unit !== $current_unit ) {
				return $invalid;
			}
			$lines[] = array(
				'product_id'   => $product_id,
				'variation_id' => $variation_id,
				'quantity'     => $quantity,
				'variant_key'  => $variant_key,
			);
		}
		if ( ! $lines ) {
			return $invalid;
		}
		$totals = $resolve_total( $order, $lines );
		if ( ! is_array( $totals ) || true !== ( $totals['shipping_valid'] ?? null )
			|| ! is_string( $totals['currency'] ?? null ) || ! is_int( $totals['total_minor'] ?? null ) || $totals['total_minor'] < 1 ) {
			return $invalid;
		}
		return array(
			'stock_valid' => true,
			'currency'    => strtoupper( $totals['currency'] ),
			'total_minor' => $totals['total_minor'],
			'lines'       => $lines,
		);
	} catch ( Throwable ) {
		return $invalid;
	}
}

/** Ask the existing, account-bound cart email-consent provider; never infer permission from billing data. */
function bsc_order_recovery_current_email_consent( WC_Order $order ): bool {
	if ( ! function_exists( 'bsc_abandoned_cart_authorized_email' ) ) {
		return false;
	}
	try {
		$customer_id = (int) $order->get_customer_id();
		$authorized  = bsc_abandoned_cart_authorized_email( $customer_id );
		$billing     = strtolower( trim( sanitize_email( (string) $order->get_billing_email() ) ) );
		return '' !== $authorized && '' !== $billing && hash_equals( $authorized, $billing );
	} catch ( Throwable ) {
		return false;
	}
}

/** Read-only inspection result for an explicitly loaded private CLI integration. */
function bsc_order_recovery_inspect( WC_Order $order, callable $resolve_total ): array {
	$consent = bsc_order_recovery_current_email_consent( $order );
	$quote   = bsc_order_recovery_current_quote( $order, $resolve_total );
	$reason  = bsc_order_recovery_eligibility( $order, $consent, $quote );
	return array( 'eligible' => '' === $reason, 'reason' => '' === $reason ? 'eligible' : $reason );
}
