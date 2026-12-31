<?php
/**
 * Report Wompi purchases only after payment is verified and with advertising consent.
 *
 * @package BSC2
 */

use WooCommerce\Facebook\Events\Event;

defined( 'ABSPATH' ) || exit;

const BSC_META_PURCHASE_CONSENT = '_bsc_meta_purchase_consent';
const BSC_META_PURCHASE_SENT    = '_meta_purchase_tracked_server';

function bsc_meta_guard_wompi_purchases(): void {
	$purchase_hooks = array( 'woocommerce_new_order', 'woocommerce_process_shop_order_meta', 'woocommerce_checkout_update_order_meta', 'woocommerce_thankyou' );

	foreach ( $purchase_hooks as $hook ) {
		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$callback = $entry['function'];
				if ( ! is_array( $callback ) || ! $callback[0] instanceof WC_Facebookcommerce_EventsTracker || 'inject_purchase_event' !== $callback[1] ) {
					continue;
				}
				remove_action( $hook, $callback, $priority );
				add_action( $hook, static function ( $order_id, $order = null ) use ( $callback ): void {
					$purchase_order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
					if ( ! $purchase_order instanceof WC_Order || ! bsc_is_wompi_gateway_id( $purchase_order->get_payment_method() ) ) {
						$callback( $order_id, $order );
					}
				}, $priority, $entry['accepted_args'] );
			}
		}
	}
}
add_action( 'init', 'bsc_meta_guard_wompi_purchases', 100 );

function bsc_meta_purchase_consent_key(): string {
	$receipt = $_COOKIE['bsc_meta_purchase_consent'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only an exact random token is accepted.
	return is_string( $receipt ) && preg_match( '/^[a-f0-9]{32}$/D', $receipt ) ? 'bsc_meta_consent_' . hash( 'sha256', $receipt ) : '';
}

function bsc_meta_revoke_purchase_consent(): void {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_send_json_error( null, 405 );
	}
	$key = bsc_meta_purchase_consent_key();
	if ( '' !== $key && ! bsc_meta_has_consent() ) {
		$revoked = BSC_DB_Lock::run( $key, static function () use ( $key ): bool {
			delete_transient( 'bsc_return_' . $key );
			return 'granted' !== get_transient( $key ) || set_transient( $key, 'denied', WEEK_IN_SECONDS ) || 'denied' === get_transient( $key );
		} );
		if ( true !== $revoked ) {
			wp_send_json_error( null, 503 );
		}
	}
	wp_send_json_success();
}
add_action( 'wp_ajax_bsc_meta_revoke_purchase_consent', 'bsc_meta_revoke_purchase_consent' );
add_action( 'wp_ajax_nopriv_bsc_meta_revoke_purchase_consent', 'bsc_meta_revoke_purchase_consent' );

function bsc_meta_capture_purchase_consent( WC_Order $order ): void {
	if ( ! bsc_is_wompi_gateway_id( $order->get_payment_method() ) || ! function_exists( 'facebook_for_woocommerce' ) ) {
		return;
	}

	$key = bsc_meta_purchase_consent_key();
	if ( ! bsc_meta_has_consent() || '' === $key || 'prod' !== bsc_wompi_environment() ) {
		$order->delete_meta_data( BSC_META_PURCHASE_CONSENT );
		return;
	}

	// Wompi can confirm the transaction after the shopper leaves the site.
	try {
		$recorded = BSC_DB_Lock::run( $key, static function () use ( $key ): bool {
			return 'denied' !== get_transient( $key ) && ( set_transient( $key, 'granted', WEEK_IN_SECONDS ) || 'granted' === get_transient( $key ) );
		}, 0 );
	} catch ( Throwable $error ) {
		// Consent storage is optional. Never reuse consent on a failed checkout retry.
		$recorded = false;
	}
	if ( true !== $recorded ) {
		$order->delete_meta_data( BSC_META_PURCHASE_CONSENT );
		return;
	}
	$consent = array( 'key' => $key );
	foreach ( array( '_fbp', '_fbc' ) as $cookie ) {
		$value = $_COOKIE[ $cookie ] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Validate Meta's identifier format below.
		if ( is_string( $value ) && preg_match( '/^fb\.\d+\.\d+\.[A-Za-z0-9_-]{1,480}$/D', $value ) ) {
			$consent[ $cookie ] = $value;
		}
	}
	$order->update_meta_data( BSC_META_PURCHASE_CONSENT, $consent );
}
add_action( 'woocommerce_checkout_create_order', 'bsc_meta_capture_purchase_consent' );

// The order-pay page also serves existing orders and payment retries.
add_action( 'woocommerce_receipt_wompi', static function ( int $order_id ): void {
	$order = wc_get_order( $order_id );
	if ( $order instanceof WC_Order && $order->needs_payment() ) {
		bsc_meta_capture_purchase_consent( $order );
		$order->save_meta_data();
	}
}, 5 );

function bsc_meta_confirmed_purchase( int $order_id ): ?WC_Order {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order || ! bsc_is_wompi_gateway_id( $order->get_payment_method() ) || ! $order->get_date_paid()
		|| 'prod' !== bsc_wompi_environment()
		|| $order->get_date_paid()->getTimestamp() < time() - 2 * DAY_IN_SECONDS
		|| ! $order->has_status( array( 'processing', 'preparing', 'shipped', 'completed', 'on-hold' ) ) ) {
		return null;
	}
	$order->read_meta_data( true );
	$transaction = (string) $order->get_meta( '_bsc_wompi_approved_id', true );
	return '' !== $transaction && $transaction === $order->get_transaction_id()
		&& 'voided' !== $order->get_meta( '_bsc_payment_review_required', true )
		&& 'test' !== $order->get_meta( '_bsc_wompi_approved_environment', true ) ? $order : null;
}

function bsc_meta_purchase_has_consent( WC_Order $order ): bool {
	$consent = $order->get_meta( BSC_META_PURCHASE_CONSENT, true );
	return ! empty( $consent['key'] ) && 'granted' === get_transient( $consent['key'] );
}

function bsc_meta_purchase_event_id( WC_Order $order ): string {
	return (string) $order->get_meta( '_meta_event_id', true ) ?: hash_hmac( 'sha256', 'wompi-purchase:' . $order->get_id(), wp_salt( 'auth' ) );
}

function bsc_meta_purchase_data( WC_Order $order ): array {
	$contents = array();
	foreach ( $order->get_items() as $item ) {
		$product = $item->get_product();
		if ( $product instanceof WC_Product ) {
			$contents[] = array(
				'id'       => WC_Facebookcommerce_Utils::get_fb_retailer_id( $product ),
				'quantity' => (int) $item->get_quantity(),
			);
		}
	}
	return array(
		'content_ids'  => array_values( array_unique( array_column( $contents, 'id' ) ) ),
		'contents'     => $contents,
		'content_type' => 'product',
		'value'        => (float) $order->get_total(),
		'currency'     => $order->get_currency(),
	);
}

function bsc_meta_purchase_pixel(): string {
	if ( ! function_exists( 'facebook_for_woocommerce' ) || ! class_exists( 'WC_Facebookcommerce_Utils' ) ) {
		return '';
	}
	$plugin = facebook_for_woocommerce();
	return $plugin->get_connection_handler()->is_connected() ? (string) $plugin->get_integration()->get_facebook_pixel_id() : '';
}

function bsc_meta_queue_wompi_purchase( int $order_id, int $attempt = 0 ): void {
	$order = bsc_meta_confirmed_purchase( $order_id );
	if ( ! $order || ! bsc_meta_purchase_has_consent( $order ) || $order->get_meta( BSC_META_PURCHASE_SENT, true ) ) {
		return;
	}

	$delays = array( 10, 120, 600, 3600 );
	if ( ! isset( $delays[ $attempt ] ) ) {
		return;
	}
	$args = array( $order_id, $attempt );
	$when = time() + $delays[ $attempt ];
	try {
		if ( function_exists( 'as_schedule_single_action' ) && ( as_has_scheduled_action( 'bsc_meta_send_wompi_purchase', $args, 'bsc-meta' )
			|| as_schedule_single_action( $when, 'bsc_meta_send_wompi_purchase', $args, 'bsc-meta', true ) ) ) {
			return;
		}
	} catch ( Throwable $error ) {
		// Keep payment confirmation independent of analytics scheduling.
	}
	try {
		if ( wp_next_scheduled( 'bsc_meta_send_wompi_purchase', $args ) || wp_schedule_single_event( $when, 'bsc_meta_send_wompi_purchase', $args ) ) {
			return;
		}
	} catch ( Throwable $error ) {
		// Leave the verified payment saved when the fallback scheduler fails.
	}
	wc_get_logger()->warning( 'No se pudo programar el envío de Purchase.', array( 'source' => 'bsc-meta-purchase', 'order_id' => $order_id, 'attempt' => $attempt ) );
}
add_action( 'bsc_wompi_payment_verified', static function ( int $order_id ): void {
	try {
		bsc_meta_queue_wompi_purchase( $order_id );
	} catch ( Throwable $error ) {
		wc_get_logger()->warning( 'No se pudo preparar el envío de Purchase.', array( 'source' => 'bsc-meta-purchase', 'order_id' => $order_id ) );
	}
} );

function bsc_meta_send_wompi_purchase( int $order_id, int $attempt ): void {
	$result = BSC_DB_Lock::run( 'meta-purchase:' . $order_id, static function () use ( $order_id ): bool {
		$order = bsc_meta_confirmed_purchase( $order_id );
		if ( ! $order || ! bsc_meta_purchase_has_consent( $order ) || $order->get_meta( BSC_META_PURCHASE_SENT, true ) ) {
			return true;
		}
		try {
			$pixel = bsc_meta_purchase_pixel();
			if ( ! ctype_digit( $pixel ) || ! class_exists( Event::class ) ) {
				return false;
			}
			$event_id = bsc_meta_purchase_event_id( $order );
			$consent  = $order->get_meta( BSC_META_PURCHASE_CONSENT, true );
			$event    = new Event(
				array(
					'event_name'       => 'Purchase',
					'event_id'         => $event_id,
					'event_time'       => $order->get_date_paid()->getTimestamp(),
					'event_source_url' => wc_get_checkout_url(),
					'custom_data'      => bsc_meta_purchase_data( $order ),
					'user_data'        => array(
						'client_ip_address' => $order->get_customer_ip_address(),
						'client_user_agent' => $order->get_customer_user_agent(),
						'browser_id'        => $consent['_fbp'] ?? '',
						'click_id'          => $consent['_fbc'] ?? '',
					),
				)
			);
			// Authorize only this order's single Purchase request through the global consent gate.
			$allow = static function ( bool $allowed, string $request_pixel, $body ) use ( $order, $pixel, $event_id ): bool {
				$payload = is_string( $body ) ? json_decode( $body, true ) : $body;
				$events  = $payload['data'] ?? array();
				return $pixel === $request_pixel && is_array( $events ) && 1 === count( $events )
					&& 'Purchase' === ( $events[0]['event_name'] ?? '' ) && $event_id === ( $events[0]['event_id'] ?? '' )
					&& bsc_meta_purchase_has_consent( $order );
			};
			$blocking_request = static fn(): bool => false;
			add_filter( 'bsc_meta_allow_queued_purchase', $allow, 10, 3 );
			add_filter( 'wc_facebook_pixel_events_non_blocking', $blocking_request, PHP_INT_MAX );
			try {
				$response = facebook_for_woocommerce()->get_api()->send_pixel_events( $pixel, array( $event ) );
			} finally {
				remove_filter( 'bsc_meta_allow_queued_purchase', $allow, 10 );
				remove_filter( 'wc_facebook_pixel_events_non_blocking', $blocking_request, PHP_INT_MAX );
			}
			if ( ! $response || $response->has_api_error() || (int) $response->events_received < 1 ) {
				return false;
			}
			$order->update_meta_data( '_meta_event_id', $event_id );
			$order->update_meta_data( BSC_META_PURCHASE_SENT, true );
			$order->update_meta_data( BSC_META_PURCHASE_CONSENT, array( 'key' => $consent['key'] ) );
			$order->save_meta_data();
			return true;
		} catch ( Throwable $error ) {
			return false;
		}
	} );
	if ( true !== $result ) {
		wc_get_logger()->warning( 'Meta no confirmó la recepción de Purchase.', array( 'source' => 'bsc-meta-purchase', 'order_id' => $order_id, 'attempt' => $attempt ) );
		bsc_meta_queue_wompi_purchase( $order_id, $attempt + 1 );
	}
}
add_action( 'bsc_meta_send_wompi_purchase', 'bsc_meta_send_wompi_purchase', 10, 2 );

function bsc_meta_render_wompi_purchase( int $order_id ): void {
	try {
		bsc_meta_output_wompi_purchase( $order_id );
	} catch ( Throwable $error ) {
		// A plugin or scheduler outage must not hide the order confirmation.
		wc_get_logger()->warning( 'No se pudo preparar Purchase en la confirmación.', array( 'source' => 'bsc-meta-purchase', 'order_id' => $order_id ) );
	}
}

function bsc_meta_output_wompi_purchase( int $order_id ): void {
	if ( ! bsc_meta_has_consent() ) {
		return;
	}
	$order = bsc_meta_confirmed_purchase( $order_id );
	$key   = bsc_meta_purchase_consent_key();
	if ( ! $order || '' === $key || ( $order->get_meta( BSC_META_PURCHASE_CONSENT, true )['key'] ?? '' ) !== $key
		|| ! bsc_meta_purchase_has_consent( $order ) || $order->get_meta( '_meta_purchase_tracked_browser', true ) ) {
		return;
	}
	if ( bsc_analytics_sensitive_request() ) {
		// The authorized CAPI event can go now. The Pixel must wait for a page with no order key.
		bsc_meta_queue_wompi_purchase( $order_id );
		set_transient( 'bsc_return_' . $key, $order_id, 1800 );
		return;
	}
	if ( ! apply_filters( 'facebook_for_woocommerce_integration_pixel_enabled', true ) ) {
		return;
	}
	$pixel = bsc_meta_purchase_pixel();
	if ( ! ctype_digit( $pixel ) ) {
		return;
	}
	bsc_meta_queue_wompi_purchase( $order_id );
	wp_print_inline_script_tag(
		wp_json_encode(
			array(
				'pixel'    => $pixel,
				'event_id' => bsc_meta_purchase_event_id( $order ),
				'data'     => bsc_meta_purchase_data( $order ),
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		),
		array( 'type' => 'application/json', 'id' => 'bsc-meta-purchase' )
	);
	// A reloaded or bookmarked confirmation must not hand the same Purchase to the browser again.
	$order->update_meta_data( '_meta_purchase_tracked_browser', time() );
	$order->save_meta_data();
	delete_transient( 'bsc_return_' . $key );
}
add_action( 'woocommerce_thankyou', 'bsc_meta_render_wompi_purchase', 40 );

// Only the original, still-consenting browser on a non-cacheable storefront view can resume.
function bsc_meta_resume_wompi_purchase(): void {
	if ( ! bsc_meta_is_private_view() || ! bsc_meta_tracking_allowed() ) {
		return;
	}
	$key = bsc_meta_purchase_consent_key();
	if ( '' !== $key ) {
		$order_id = (int) get_transient( 'bsc_return_' . $key );
		if ( $order_id > 0 ) {
			bsc_meta_render_wompi_purchase( $order_id );
		}
	}
}
add_action( 'wp_footer', 'bsc_meta_resume_wompi_purchase', 14 );
