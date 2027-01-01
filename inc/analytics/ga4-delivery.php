<?php
/**
 * Send confirmed sales and refunds to the existing GA4 web stream.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

const BSC_GA4_ORDER_CONTEXT = '_bsc_ga4_order_context';
const BSC_GA4_DELIVERED     = '_bsc_ga4_delivered';
const BSC_GA4_CAPTURE       = '_bsc_ga4_capture';
const BSC_GA4_PENDING       = '_bsc_ga4_pending_context';

function bsc_ga4_api_secret(): string {
	return trim( (string) ( defined( 'BSC_GA4_API_SECRET' ) ? BSC_GA4_API_SECRET : getenv( 'BSC_GA4_API_SECRET' ) ) );
}

function bsc_ga4_receipt_key(): string {
	$receipt = $_COOKIE['bsc_ga4_order_consent'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only the exact token format below is accepted.
	return is_string( $receipt ) && preg_match( '/^[a-f0-9]{32}$/D', $receipt ) ? 'bsc_ga4_consent_' . hash( 'sha256', $receipt ) : '';
}

function bsc_ga4_revoke_order_consent(): void {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_send_json_error( null, 405 );
	}
	$key = bsc_ga4_receipt_key();
	if ( $key && ! bsc_ga4_has_consent() ) {
		$result = BSC_DB_Lock::run( $key, static fn(): bool => 'granted' !== get_transient( $key )
			|| set_transient( $key, 'denied', 180 * DAY_IN_SECONDS ) || 'denied' === get_transient( $key ) );
		if ( true !== $result ) {
			wp_send_json_error( null, 503 );
		}
	}
	wp_send_json_success();
}
add_action( 'wp_ajax_bsc_ga4_revoke_order_consent', 'bsc_ga4_revoke_order_consent' );
add_action( 'wp_ajax_nopriv_bsc_ga4_revoke_order_consent', 'bsc_ga4_revoke_order_consent' );

function bsc_ga4_cookie_client(): string {
	$cookie = $_COOKIE['_ga'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only the numeric Google client ID is accepted.
	return is_string( $cookie ) && preg_match( '/^GA\d+\.\d+\.(\d{1,20}\.\d{1,20})$/D', $cookie, $matches ) ? $matches[1] : '';
}

function bsc_ga4_capture_order_context( WC_Order $order ): void {
	try {
		// WooCommerce can reuse an unpaid order. Never inherit a previous attempt's identifiers.
		$previous = $order->get_meta( BSC_GA4_PENDING, true );
		$order->delete_meta_data( BSC_GA4_ORDER_CONTEXT );
		$order->delete_meta_data( BSC_GA4_PENDING );
		$order->delete_meta_data( '_bsc_wompi_receipt_stage' );
		$order->delete_meta_data( '_bsc_wompi_browser_stage' );
		if ( is_string( $previous ) && str_starts_with( $previous, 'bsc_ga4_pending_' ) ) {
			delete_transient( $previous );
		}
		if ( ! bsc_ga4_live_payment( $order ) ) {
			$order->delete_meta_data( BSC_GA4_CAPTURE );
			return;
		}
		if ( ! bsc_ga4_has_consent() ) {
			$order->update_meta_data( BSC_GA4_CAPTURE, 'no_consent' );
			return;
		}
		$measurement = bsc_ga4_get_measurement_id();
		$key         = bsc_ga4_receipt_key();
		if ( ! $measurement || ! $key ) {
			$order->update_meta_data( BSC_GA4_CAPTURE, $measurement ? 'no_receipt' : 'no_stream' );
			return;
		}
		$result = BSC_DB_Lock::run( $key, static function () use ( $key ): string {
			if ( 'denied' === get_transient( $key ) ) {
				return 'revoked';
			}
			return ( set_transient( $key, 'granted', 180 * DAY_IN_SECONDS ) || 'granted' === get_transient( $key ) ) ? 'granted' : 'storage_error';
		}, 0 );
		if ( 'granted' !== $result ) {
			$order->update_meta_data( BSC_GA4_CAPTURE, 'revoked' === $result ? 'revoked' : 'storage_error' );
			return;
		}
		if ( bsc_is_wompi_gateway_id( $order->get_payment_method() ) ) {
			$order->update_meta_data( '_bsc_wompi_receipt_stage', 'checkout' );
		}
		$client  = $_POST['bsc_ga4_client_id'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Validated below on the WooCommerce checkout request.
		$session = $_POST['bsc_ga4_session_id'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Validated below on the WooCommerce checkout request.
		$context = array(
			'consent_key'    => $key,
			'measurement_id' => $measurement,
			'session_id'     => is_string( $session ) && preg_match( '/^[1-9]\d{0,11}$/D', $session ) ? (int) $session : 0,
		);
		$client = is_string( $client ) && preg_match( '/^\d{1,20}\.\d{1,20}$/D', $client ) ? $client : bsc_ga4_cookie_client();
		if ( '' === $client ) {
			$order->update_meta_data( BSC_GA4_CAPTURE, 'no_client' );
			if ( bsc_is_wompi_gateway_id( $order->get_payment_method() ) ) {
				// A slow Google tag can finish between the checkout POST and the payment page.
				$pending = 'bsc_ga4_pending_' . wp_generate_uuid4();
				if ( set_transient( $pending, $context, 30 * MINUTE_IN_SECONDS ) ) {
					$order->update_meta_data( BSC_GA4_PENDING, $pending );
				} else {
					$order->update_meta_data( BSC_GA4_CAPTURE, 'storage_error' );
				}
			}
			return;
		}
		$order->update_meta_data( BSC_GA4_ORDER_CONTEXT, $context + array( 'client_id' => $client ) );
		$order->delete_meta_data( BSC_GA4_CAPTURE );
	} catch ( Throwable $error ) {
		$order->update_meta_data( BSC_GA4_CAPTURE, 'storage_error' );
	}
}
add_action( 'woocommerce_checkout_create_order', 'bsc_ga4_capture_order_context' );

function bsc_ga4_matching_receipt( $context ): bool {
	return is_array( $context ) && ! empty( $context['consent_key'] ) && bsc_ga4_has_consent()
		&& $context['consent_key'] === bsc_ga4_receipt_key()
		&& ( $context['measurement_id'] ?? '' ) === bsc_ga4_get_measurement_id()
		&& 'granted' === get_transient( $context['consent_key'] );
}

function bsc_ga4_pending_context( WC_Order $order ): array {
	$token = $order->get_meta( BSC_GA4_PENDING, true );
	if ( ! is_string( $token ) || ! str_starts_with( $token, 'bsc_ga4_pending_' ) ) {
		return array();
	}
	$pending = get_transient( $token );
	return bsc_ga4_matching_receipt( $pending ) ? $pending : array();
}

/** Complete a late checkout lookup only from the original, still-consented browser. */
function bsc_ga4_complete_wompi_context( WC_Order $order ): void {
	try {
		$key = $_GET['key'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Validated against the actual order below.
		if ( ! is_string( $key ) || '' === $key || ! bsc_ga4_has_consent() || ! bsc_ga4_receipt_key() ) {
			return;
		}
		if ( ! hash_equals( $order->get_order_key(), $key )
			|| ! bsc_is_wompi_gateway_id( $order->get_payment_method() ) || ! bsc_ga4_live_payment( $order )
			|| $order->get_meta( BSC_GA4_ORDER_CONTEXT, true ) || $order->get_meta( BSC_GA4_DELIVERED, true ) ) {
			return;
		}
		$pending = bsc_ga4_pending_context( $order );
		$client  = bsc_ga4_cookie_client();
		if ( ! $pending || '' === $client ) {
			return;
		}
		$token = $order->get_meta( BSC_GA4_PENDING, true );
		$order->update_meta_data( BSC_GA4_ORDER_CONTEXT, $pending + array( 'client_id' => $client ) );
		$order->delete_meta_data( BSC_GA4_PENDING );
		$order->delete_meta_data( BSC_GA4_CAPTURE );
		$order->save_meta_data();
		delete_transient( $token );
	} catch ( Throwable $error ) {
		// Never block the Wompi widget or the order confirmation.
	}
}

function bsc_ga4_on_wompi_receipt( int $id ): void {
	try {
		$order = wc_get_order( $id );
		if ( $order instanceof WC_Order && $order->get_meta( BSC_GA4_PENDING, true ) ) {
			bsc_ga4_complete_wompi_context( $order );
			bsc_ga4_queue_purchase( $id );
		}
	} catch ( Throwable $error ) {
		// Payment remains available if the optional lookup fails.
	}
}
add_action( 'woocommerce_receipt_wompi', 'bsc_ga4_on_wompi_receipt', -5 );
add_action( 'woocommerce_receipt_wompi_wwp', 'bsc_ga4_on_wompi_receipt', -5 );

/** The server prepared the widget. This is not evidence that the browser loaded it. */
function bsc_ga4_wompi_rendered( int $id ): void {
	try {
		$key = $_GET['key'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Recommended -- Exact order key only.
		if ( ! is_string( $key ) || '' === $key || ! bsc_ga4_has_consent() || ! wp_script_is( 'bsc-wompi-widget', 'enqueued' ) ) {
			return;
		}
		$order = wc_get_order( $id );
		if ( ! $order instanceof WC_Order || ! hash_equals( $order->get_order_key(), $key ) || ! bsc_ga4_live_payment( $order )
			|| 'checkout' !== $order->get_meta( '_bsc_wompi_receipt_stage', true )
			|| ( ! bsc_ga4_matching_receipt( $order->get_meta( BSC_GA4_ORDER_CONTEXT, true ) ) && ! bsc_ga4_pending_context( $order ) ) ) {
			return;
		}
		$order->update_meta_data( '_bsc_wompi_receipt_stage', 'prepared' );
		$order->save_meta_data();
	} catch ( Throwable $error ) {
		// Never delay or change the redirect on failure.
	}
}
add_action( 'woocommerce_receipt_wompi', 'bsc_ga4_wompi_rendered', 5 );

function bsc_ga4_allow_browser_purchase( WC_Order $order ): bool {
	if ( ! bsc_ga4_has_consent() ) {
		return false;
	}
	$reason = $order->get_meta( BSC_GA4_CAPTURE, true );
	if ( $reason ) {
		// The Google tag may only become available when the confirmation page renders.
		return 'no_client' === $reason && (bool) bsc_ga4_pending_context( $order );
	}
	$context = $order->get_meta( BSC_GA4_ORDER_CONTEXT, true );
	return ! $context || bsc_ga4_matching_receipt( $context );
}

function bsc_ga4_live_payment( WC_Order $order ): bool {
	return ! bsc_is_wompi_gateway_id( $order->get_payment_method() ) || 'prod' === bsc_wompi_environment();
}

function bsc_ga4_order_trackable( WC_Order $order ): bool {
	return ! $order->get_meta( '_bsc_is_showroom_sale', true ) && bsc_analytics_is_checkout_order( $order )
		&& bsc_analytics_order_is_paid( $order ) && bsc_ga4_live_payment( $order );
}

function bsc_ga4_purchase_trackable( WC_Order $order ): bool {
	return bsc_ga4_order_trackable( $order ) && $order->get_date_paid()->getTimestamp() >= time() - 3 * DAY_IN_SECONDS;
}

function bsc_ga4_server_context( WC_Order $order ): array {
	$context = $order->get_meta( BSC_GA4_ORDER_CONTEXT, true );
	if ( ! is_array( $context ) || empty( $context['client_id'] ) || empty( $context['consent_key'] )
		|| bsc_ga4_get_measurement_id() !== ( $context['measurement_id'] ?? '' ) || '' === bsc_ga4_api_secret() ) {
		return array();
	}
	return 'granted' === get_transient( $context['consent_key'] ) ? $context : array();
}

function bsc_ga4_queue_event( string $event, int $id, int $attempt = 0 ): bool {
	$delays = array( 10, 120, 600, 3600 );
	if ( ! isset( $delays[ $attempt ] ) ) {
		return false;
	}
	$args = array( $event, $id, $attempt );
	$when = time() + $delays[ $attempt ];
	try {
		if ( function_exists( 'as_schedule_single_action' ) && ( as_has_scheduled_action( 'bsc_ga4_deliver_order_event', $args, 'bsc-ga4' )
			|| as_schedule_single_action( $when, 'bsc_ga4_deliver_order_event', $args, 'bsc-ga4', true ) ) ) {
			return true;
		}
	} catch ( Throwable $error ) {
		// Use the standard WordPress scheduler as a fallback.
	}
	try {
		return wp_next_scheduled( 'bsc_ga4_deliver_order_event', $args ) || wp_schedule_single_event( $when, 'bsc_ga4_deliver_order_event', $args );
	} catch ( Throwable $error ) {
		return false;
	}
}

function bsc_ga4_queue_purchase( int $id ): void {
	try {
		$order = wc_get_order( $id );
		if ( $order instanceof WC_Order && bsc_ga4_purchase_trackable( $order ) && bsc_ga4_server_context( $order ) && ! $order->get_meta( BSC_GA4_DELIVERED, true ) ) {
			bsc_ga4_queue_event( 'purchase', $id );
		}
	} catch ( Throwable $error ) {
		// Analytics must never change payment completion.
	}
}
add_action( 'woocommerce_payment_complete', 'bsc_ga4_queue_purchase', 90 );
add_action( 'woocommerce_order_status_changed', 'bsc_ga4_queue_purchase', 90 );
add_action( 'bsc_wompi_payment_verified', 'bsc_ga4_queue_purchase', 90 );

function bsc_ga4_queue_refund( int $order_id, int $refund_id ): void {
	try {
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order && bsc_ga4_order_trackable( $order ) && bsc_ga4_server_context( $order ) ) {
			bsc_ga4_queue_event( 'refund', $refund_id );
		}
	} catch ( Throwable $error ) {
		// Refunds stay independent of the analytics queue.
	}
}
add_action( 'woocommerce_order_refunded', 'bsc_ga4_queue_refund', 90, 2 );

function bsc_ga4_deliver_order_event( string $event, int $id, int $attempt ): void {
	$result = BSC_DB_Lock::run( 'ga4-' . $event . ':' . $id, static function () use ( $event, $id ): string {
		$record = wc_get_order( $id );
		if ( 'refund' === $event && $record instanceof WC_Order_Refund && (float) $record->get_amount() > 0 ) {
			$order = wc_get_order( $record->get_parent_id() );
			$date  = $record->get_date_created();
		} elseif ( 'purchase' === $event && $record instanceof WC_Order ) {
			$order = $record;
			$date  = $order->get_date_paid();
		} else {
			return 'skipped';
		}
		if ( ! $order instanceof WC_Order || ! bsc_ga4_order_trackable( $order ) || ! $date || $date->getTimestamp() < time() - 3 * DAY_IN_SECONDS ) {
			return 'skipped';
		}
		$record->read_meta_data( true );
		if ( $record->get_meta( BSC_GA4_DELIVERED, true ) ) {
			return 'skipped';
		}
		$context = bsc_ga4_server_context( $order );
		if ( ! $context ) {
			return 'skipped';
		}
		// A fast refund may run before the purchase worker. Never send it against an unknown sale.
		// For a late return the three-day window applies to the refund, not the original payment.
		if ( 'refund' === $event && 'accepted' !== $order->get_meta( BSC_GA4_DELIVERED, true ) ) {
			return bsc_ga4_purchase_trackable( $order ) ? 'retry' : 'missing_purchase';
		}

		$params = 'refund' === $event ? bsc_ga4_refund_payload( $order, $record ) : bsc_ga4_get_order_payload( $order );
		$session_age = $date->getTimestamp() - $context['session_id'];
		if ( 'purchase' === $event && $context['session_id'] && $session_age >= 0 && $session_age < DAY_IN_SECONDS ) {
			$params['session_id'] = $context['session_id'];
		}
		$url = add_query_arg(
			array( 'measurement_id' => $context['measurement_id'], 'api_secret' => bsc_ga4_api_secret() ),
			'https://www.google-analytics.com/mp/collect'
		);
		if ( 'granted' !== get_transient( $context['consent_key'] ) ) {
			return 'skipped';
		}
		$response = wp_remote_post(
			$url,
			array(
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'timeout'     => 10,
				'redirection' => 0,
				'body'        => wp_json_encode(
					array(
						'client_id'        => $context['client_id'],
						'timestamp_micros' => $date->getTimestamp() * 1000000,
						'consent'          => array( 'ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED' ),
						'events'           => array( array( 'name' => $event, 'params' => $params ) ),
					)
				),
			)
		);
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 200 && $status < 300 ) {
			$record->update_meta_data( BSC_GA4_DELIVERED, 'accepted' );
			$record->save_meta_data();
			return 'accepted';
		}

		if ( 429 === $status || ( 'purchase' === $event && ( ! $status || $status >= 500 ) ) ) {
			return 'retry';
		}
		if ( 'refund' === $event && ( ! $status || $status >= 500 ) ) {
			// The provider may have received the refund. An automatic retry could count it twice.
			$record->update_meta_data( BSC_GA4_DELIVERED, 'unconfirmed' );
			$record->save_meta_data();
			return 'unconfirmed';
		}
		return 'rejected';
	} );

	if ( 'accepted' === $result || 'skipped' === $result ) {
		return;
	}
	if ( 'retry' === $result || is_wp_error( $result ) ) {
		bsc_ga4_queue_event( $event, $id, $attempt + 1 );
	}
	wc_get_logger()->warning(
		'GA4 no confirmó la recepción del evento.',
		array( 'source' => 'bsc-ga4', 'event' => $event, 'id' => $id, 'attempt' => $attempt, 'result' => is_wp_error( $result ) ? $result->get_error_code() : $result )
	);
}
add_action( 'bsc_ga4_deliver_order_event', 'bsc_ga4_deliver_order_event', 10, 3 );
