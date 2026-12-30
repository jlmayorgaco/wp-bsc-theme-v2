<?php
/** Keep automatic order messages consistent with the latest order state. */
defined( 'ABSPATH' ) || exit;

function bsc_order_email_still_applies( WC_Order $order, string $status ): bool {
	if ( 'processing' === $status ) {
		// A payment can also move an order directly to completed.
		return $order->has_status( array( 'processing', 'preparing', 'shipped', 'completed' ) );
	}
	return $order->has_status( $status );
}

/** WooCommerce dereferences the parent even if it was deleted after the refund was queued. */
function bsc_validate_queued_wc_email( $allowed, $hook, $args ): bool {
	if ( ! $allowed ) {
		return false;
	}
	$refund = in_array( $hook, array( 'woocommerce_order_fully_refunded', 'woocommerce_order_partially_refunded' ), true );
	$failed = in_array( $hook, array( 'woocommerce_order_status_failed', 'woocommerce_order_status_pending_to_failed', 'woocommerce_order_status_on-hold_to_failed' ), true );
	if ( ! $refund && ! $failed ) {
		return true;
	}
	$id    = is_numeric( $args[0] ?? null ) ? (int) $args[0] : 0;
	$order = $id > 0 ? wc_get_order( $id ) : false;
	if ( ! $order instanceof WC_Order ) {
		return false;
	}
	if ( $failed ) {
		return $order->has_status( 'failed' );
	}
	if ( empty( $args[1] ) ) {
		return true; // The native template also supports an order-level refund without an individual refund ID.
	}
	$record = is_numeric( $args[1] ) && (int) $args[1] > 0 ? wc_get_order( (int) $args[1] ) : false;
	return $record instanceof WC_Order_Refund && $id === $record->get_parent_id();
}
add_filter( 'woocommerce_allow_send_queued_transactional_email', 'bsc_validate_queued_wc_email', 20, 3 );

/** Manual resends and unrelated mailers must keep their existing behavior. */
function bsc_automatic_wc_mail_event( $email ): array {
	if ( ! ( $email->object ?? null ) instanceof WC_Order || ! $email->object->get_id() ) {
		return array();
	}
	$id = (string) ( $email->id ?? '' );
	if ( ( 'customer_failed_order' === $id && doing_action( 'woocommerce_order_status_failed_notification' ) )
		|| ( 'failed_order' === $id && ( doing_action( 'woocommerce_order_status_pending_to_failed_notification' ) || doing_action( 'woocommerce_order_status_on-hold_to_failed_notification' ) ) ) ) {
		return array( '_bsc_failed_mail_receipts', $id . '|' . (string) $email->object->get_meta( '_bsc_failed_mail_episode' ) );
	}
	if ( in_array( $id, array( 'customer_refunded_order', 'customer_partially_refunded_order' ), true )
		&& ( doing_action( 'woocommerce_order_fully_refunded_notification' ) || doing_action( 'woocommerce_order_partially_refunded_notification' ) )
		&& ( $email->refund ?? null ) instanceof WC_Order_Refund && $email->refund->get_id() ) {
		return array( '_bsc_refund_mail_receipts', 'refund-' . $email->refund->get_id() );
	}
	return array();
}

/** Match WooCommerce's comma-separated recipients. Never persist addresses in these markers. */
function bsc_wc_unnotified_recipients( $to, string $event, array $sent ): array {
	$pending = array();
	foreach ( (array) $to as $line ) {
		foreach ( explode( ',', $line ) as $address ) {
			$address = trim( $address );
			if ( '' === $address ) {
				continue;
			}
			$key = wp_hash( $event . '|' . strtolower( $address ) );
			if ( ! in_array( $key, $sent, true ) ) {
				$pending[ $key ] = $address;
			}
		}
	}
	return $pending;
}

// Skip a normal replay before the template is rendered. Recheck under lock for concurrent workers.
function bsc_filter_wc_mail_recipients( $to, $order, $email ) {
	$event = bsc_automatic_wc_mail_event( $email );
	if ( ! $event || doing_action( 'woocommerce_email_sent' ) || ! $order instanceof WC_Order ) {
		return $to;
	}
	$sent = (array) $order->get_meta( $event[0], true );
	return implode( ', ', bsc_wc_unnotified_recipients( $to, $event[1], $sent ) );
}
foreach ( array( 'failed_order', 'customer_failed_order', 'customer_refunded_order', 'customer_partially_refunded_order' ) as $bsc_mail_id ) {
	add_filter( 'woocommerce_email_recipient_' . $bsc_mail_id, 'bsc_filter_wc_mail_recipients', 999, 3 );
}
unset( $bsc_mail_id );

function bsc_guard_wc_order_mail_callback( $callback, $email ) {
	$event = bsc_automatic_wc_mail_event( $email );
	if ( ! $event ) {
		return $callback;
	}
	$order_id = $email->object->get_id();
	return static function ( $to, ...$params ) use ( $order_id, $callback, $event ): bool {
		$result = BSC_DB_Lock::run( 'order-email:' . $order_id, static function () use ( $order_id, $callback, $event, $to, $params ): bool {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				return false;
			}
			if ( '_bsc_failed_mail_receipts' === $event[0] && ! $order->has_status( 'failed' ) ) {
				return false;
			}
			$order->read_meta_data( true );
			$sent    = array_filter( (array) $order->get_meta( $event[0], true ) );
			$pending = bsc_wc_unnotified_recipients( $to, $event[1], $sent );
			if ( ! $pending ) {
				return true;
			}
			$recipients = is_array( $to ) ? array_values( $pending ) : implode( ', ', $pending );
			if ( true !== $callback( $recipients, ...$params ) ) {
				return false; // A rejected transport must leave the notification retryable.
			}
			$order->update_meta_data( $event[0], array_slice( array_merge( $sent, array_keys( $pending ) ), -100 ) );
			$order->save_meta_data();
			return true;
		} );
		return true === $result;
	};
}
add_filter( 'woocommerce_mail_callback', 'bsc_guard_wc_order_mail_callback', PHP_INT_MAX, 2 );

/** A later failed payment attempt after a real status change is a new episode. */
function bsc_clear_wc_failed_mail_receipts( $order_id, $from, $to, $order ): void {
	if ( 'failed' !== $from || 'failed' === $to || ! $order instanceof WC_Order ) {
		return;
	}
	// Rotate the episode without waiting for a previous SMTP worker inside the payment callback.
	$order->update_meta_data( '_bsc_failed_mail_episode', wp_generate_uuid4() );
	$order->delete_meta_data( '_bsc_failed_mail_receipts' );
	$order->save_meta_data();
}
add_action( 'woocommerce_order_status_changed', 'bsc_clear_wc_failed_mail_receipts', 20, 4 );
