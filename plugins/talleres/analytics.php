<?php
/** One-shot booking receipts. No form fields or customer identifiers enter analytics. */
defined( 'ABSPATH' ) || exit;

function bsc_workshops_track_result( string $result, int $id, string $slot = '', int $seats = 0 ): void {
	$ga   = bsc_ga4_has_consent();
	$meta = bsc_meta_has_consent();
	if ( ( ! $ga && ! $meta ) || ! in_array( $result, array( 'cart', 'waiting' ), true ) ) {
		return;
	}
	try {
		if ( ! WC()->session ) {
			WC()->initialize_session();
		}
		$payload = array(
			'workshop_id' => (string) $id,
		);
		if ( 'cart' === $result ) {
			foreach ( WC()->cart->get_cart() as $line ) {
				if ( ( $line['bsc_workshop_slot'] ?? '' ) !== $slot || bsc_workshops_cart_id( $line ) !== $id ) {
					continue;
				}
				$item = bsc_ga4_get_product_item( $line['data'], $seats );
				$item['item_variant'] = $slot;
				$item['price'] = (float) wc_get_price_to_display( $line['data'] );
				$payload['items'] = array( $item );
				$payload['currency'] = get_woocommerce_currency();
				$payload['value'] = bsc_ga4_items_value( $payload['items'] );
				break;
			}
			if ( empty( $payload['items'] ) ) {
				return;
			}
		} else {
			$payload['lead_source'] = 'workshop_waitlist';
		}

		WC()->session->set( 'bsc_workshop_receipt', array(
			'event'   => 'cart' === $result ? 'add_to_cart' : 'generate_lead',
			'data'    => $payload,
			'ga'      => $ga,
			'meta'    => $meta,
			'expires' => time() + 5 * MINUTE_IN_SECONDS,
		) );
		if ( ! WC()->session->has_session() && ! headers_sent() ) {
			WC()->session->set_customer_session_cookie( true );
		}
	} catch ( Throwable $e ) {
		// A tracking failure must never interrupt a saved booking or a redirect.
		return;
	}
}

add_action( 'wp_enqueue_scripts', static function () {
	if ( ! bsc_workshops_is_page() && ! is_cart() ) {
		return;
	}
	$file = 'plugins/talleres/analytics.js';
	wp_enqueue_script( 'bsc-workshop-events', get_template_directory_uri() . '/' . $file, array( 'bsc-2-0-analytics' ), bsc_get_asset_version( $file ), true );
}, 25 );

add_action( 'wp_footer', static function () {
	if ( ( ! bsc_workshops_is_page() && ! is_cart() ) || ! WC()->session ) {
		return;
	}
	$receipt = WC()->session->get( 'bsc_workshop_receipt' );
	if ( ! is_array( $receipt ) || ( 'add_to_cart' === $receipt['event'] ) !== is_cart() ) {
		return;
	}
	WC()->session->__unset( 'bsc_workshop_receipt' );
	if ( $receipt['expires'] >= time() ) {
		echo bsc_ga4_json_tag( 'bsc-workshop-receipt', $receipt ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hex-escaped JSON.
	}
}, 14 );
