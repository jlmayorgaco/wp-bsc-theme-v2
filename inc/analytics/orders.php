<?php
/**
 * Payment and refund rules shared by the analytics integrations.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

function bsc_analytics_is_checkout_order( WC_Order $order ): bool {
	return in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true )
		|| (bool) $order->get_meta( '_bsc_metrics_purchase_recorded', true );
}

function bsc_analytics_order_is_paid( WC_Order $order ): bool {
	if ( 'shop_order' !== $order->get_type() || ! $order->get_date_paid() || (float) $order->get_total() <= 0
		|| 'test' === $order->get_meta( '_bsc_wompi_approved_environment', true )
		|| 'voided' === $order->get_meta( '_bsc_payment_review_required', true ) ) {
		return false;
	}
	$method = $order->get_payment_method();
	if ( bsc_is_wompi_gateway_id( $method ) ) {
		$approved = (string) $order->get_meta( '_bsc_wompi_approved_id', true );
		return '' !== $approved && $approved === $order->get_transaction_id();
	}
	// WooCommerce sets the payment date when it puts a COD order into processing.
	if ( 'cod' === $method && '' === (string) $order->get_transaction_id() ) {
		return false;
	}
	return $order->is_paid() || $order->has_status( array( 'preparing', 'shipped', 'refunded' ) );
}
