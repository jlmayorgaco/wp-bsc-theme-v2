<?php
/**
 * Checkout stays in the WooCommerce session unless a first-party provider confirms
 * a specific cart email permission and a shared contact gate is installed.
 */

defined( 'ABSPATH' ) || exit;

function bsc_abandoned_cart_has_provider(): bool {
	return has_filter( 'bsc_abandoned_cart_email_consent' )
		&& has_filter( 'bsc_cart_reminder_allowed' )
		&& has_action( 'bsc_cart_reminder_outcome' );
}

/**
 * This is a read-only consent check. Reserving a contact belongs to the shared
 * reminder gate immediately before sending. A billing field is not permission.
 */
function bsc_abandoned_cart_authorized_email( int $customer_id ): string {
	if ( $customer_id < 1 || ! bsc_abandoned_cart_is_enabled() || ! bsc_abandoned_cart_has_provider() ) {
		return '';
	}

	$customer = get_userdata( $customer_id );
	$email    = $customer ? strtolower( sanitize_email( $customer->user_email ) ) : '';
	if ( ! is_email( $email ) ) {
		return '';
	}

	try {
		return true === apply_filters( 'bsc_abandoned_cart_email_consent', false, $customer_id, $email ) ? $email : '';
	} catch ( Throwable $error ) {
		return '';
	}
}

/** Require proof tied to the account and the same address at capture and contact. */
function bsc_abandoned_cart_has_permission( array $row ): bool {
	if ( empty( $row['authorized_at'] ) || empty( $row['email'] ) || empty( $row['items'] )
		|| ! empty( $row['converted_at'] ) || ! empty( $row['recovered_at'] ) || ! empty( $row['stopped_at'] )
		|| ! bsc_abandoned_cart_prune_rows( array( $row ) ) ) {
		return false;
	}

	$email = bsc_abandoned_cart_authorized_email( (int) ( $row['customer_id'] ?? 0 ) );
	return '' !== $email && hash_equals( $email, (string) $row['email'] );
}

function bsc_abandoned_cart_can_contact( bool $eligible, array $row ): bool {
	return $eligible && bsc_abandoned_cart_has_permission( $row ) && ! bsc_abandoned_cart_has_open_payment_order( $row ) && bsc_abandoned_cart_available_items( $row ) !== array();
}
add_filter( 'bsc_abandoned_cart_contact_eligible', 'bsc_abandoned_cart_can_contact', PHP_INT_MAX, 2 );

/**
 * Suppress cart contact while this account has any current pending or on-hold WooCommerce order.
 *
 * A failed or unavailable order query is treated as an exclusion: the caller
 * must never infer that an account has no order from an incomplete read.
 */
function bsc_abandoned_cart_has_open_payment_order( array $row ): bool {
	$customer_id = (int) ( $row['customer_id'] ?? 0 );
	if ( $customer_id < 1 || ! function_exists( 'wc_get_orders' ) ) {
		return true;
	}
	try {
		$orders = wc_get_orders(
			array(
				'customer_id' => $customer_id,
				'status'      => array( 'pending', 'on-hold' ),
				'limit'       => 20,
				'return'      => 'objects',
			)
		);
		if ( ! is_array( $orders ) ) {
			return true;
		}
		return ! empty( $orders );
	} catch ( Throwable ) {
		return true;
	}
	return false;
}

/**
 * Rebuild the whole selection at today's prices. Do not substitute a parent
 * product for a missing size or shade, or combine different inventory pools.
 */
function bsc_abandoned_cart_available_items( array $row ): array {
	if ( ! is_array( $row['items'] ?? null ) || ! function_exists( 'wc_get_product' ) ) {
		return array();
	}

	$lines = array();
	$units = array();
	foreach ( $row['items'] as $item ) {
		if ( ! is_array( $item ) || ! is_numeric( $item['unit_price'] ?? null ) ) {
			return array();
		}
		$id        = (int) ( $item['product_id'] ?? 0 );
		$variation = (int) ( $item['variation_id'] ?? 0 );
		$quantity  = (int) ( $item['quantity'] ?? 0 );
		$key       = (string) ( $item['bsc_product_variant_key'] ?? '' );
		$product   = wc_get_product( $variation ?: $id );
		if ( $id < 1 || $quantity < 1 || $variation < 0 || ! $product instanceof WC_Product
			|| ! $product->is_purchasable() || ! $product->is_in_stock()
			|| ( $variation && $id !== (int) $product->get_parent_id() )
			|| ( $product->is_sold_individually() && $quantity > 1 ) ) {
			return array();
		}

		$options = bsc_build_product_variant_cart_item_data( $id, array(
			'bsc_product_variant_key' => $key,
			'quantity'                => $quantity,
		) );
		if ( is_wp_error( $options ) || $key !== (string) ( $options['bsc_product_variant_key'] ?? '' ) ) {
			return array();
		}

		$price = $options['bsc_product_variant_price'] ?? $product->get_price();
		if ( ! is_numeric( $price ) || (float) $price !== (float) $item['unit_price'] ) {
			return array();
		}

		$line = array(
			'product_id'   => $id,
			'variation_id' => $variation,
			'variation'    => is_array( $item['variation'] ?? null ) ? $item['variation'] : array(),
			'quantity'     => $quantity,
			'data'         => $product,
			'options'      => $options,
		) + $options;
		$pool = bsc_cart_item_stock_key( $line );
		$units[ $pool ] = ( $units[ $pool ] ?? 0 ) + $quantity;
		if ( ! bsc_cart_item_has_enough_stock( $line, $units[ $pool ] )
			|| ! $product->has_enough_stock( $units[ $pool ] ) ) {
			return array();
		}
		$lines[] = $line;
	}
	return $lines;
}
