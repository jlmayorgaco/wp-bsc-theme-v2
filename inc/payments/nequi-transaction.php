<?php
/**
 * Server-to-server Nequi requests. Never retry a POST, even after a timeout.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/** Select a fixed host from the active Wompi environment. */
function bsc_nequi_endpoint(): string {
	return 'test' === bsc_wompi_environment() ? 'https://sandbox.wompi.co/v1' : 'https://production.wompi.co/v1';
}

/** Get current document links and tokens from a merchant accepting Nequi in COP. */
function bsc_nequi_contracts(): array {
	$public = bsc_get_wompi_gateway_public_key( bsc_get_wompi_gateway() );
	$res    = wp_safe_remote_get(
		bsc_nequi_endpoint() . '/merchants/info',
		array(
			'timeout'     => 8,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => array( 'x-merchant-public-key' => $public ),
		)
	);
	if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
		return array();
	}
	$merchant = json_decode( wp_remote_retrieve_body( $res ) )->data ?? null;
	if ( empty( $merchant->active ) || ( $merchant->public_key ?? '' ) !== $public
		|| ! in_array( 'NEQUI', (array) ( $merchant->accepted_payment_methods ?? array() ), true )
		|| ! in_array( 'COP', (array) ( $merchant->accepted_currencies ?? array() ), true ) ) {
		return array();
	}
	$links  = array();
	$tokens = array();
	foreach ( array(
		'acceptance_token'     => 'presigned_acceptance',
		'accept_personal_auth' => 'presigned_personal_data_auth',
	) as $name => $prop ) {
		$link  = $merchant->{$prop}->permalink ?? null;
		$token = $merchant->{$prop}->acceptance_token ?? null;
		if ( ! is_string( $link ) || ! preg_match( '~^https://(?:[a-z0-9-]+\.)*wompi\.(?:com|co)/~i', $link ) || ! is_string( $token ) || '' === $token ) {
			return array();
		}
		$links[ $name ]  = $link;
		$tokens[ $name ] = $token;
	}
	return compact( 'links', 'tokens' );
}

/**
 * A pending/uncertain push also blocks the usual widget and payment retries.
 *
 * @param WC_Order $order Order to check.
 */
function bsc_nequi_waiting( WC_Order $order ): bool {
	$attempt = $order->get_meta( '_bsc_nequi_push', true );
	if ( ! is_array( $attempt ) || 'wompi' !== $order->get_payment_method() || ! $order->has_status( 'pending' )
		|| ! $order->needs_payment() || $order->get_date_paid() || $order->get_meta( '_bsc_wompi_approved_id', true )
		|| $order->get_meta( '_bsc_payment_review_required', true ) ) {
		return false;
	}
	// A later retry can move a declined order back to pending.
	if ( isset( $attempt['id'] ) ) {
		$seen = (array) $order->get_meta( '_bsc_wompi_events', true );
		foreach ( array( 'DECLINED', 'VOIDED', 'ERROR', 'APPROVED' ) as $status ) {
			if ( in_array( hash( 'sha256', $attempt['id'] . ':' . $status ), $seen, true ) ) {
				return false;
			}
		}
	}
	return true;
}

/**
 * Only trust a private response for this order, currency, amount and method.
 *
 * @param mixed    $tx    Provider transaction.
 * @param WC_Order $order Checkout order.
 */
function bsc_nequi_matches( $tx, WC_Order $order ): bool {
	return is_object( $tx ) && bsc_wompi_valid_transaction_id( $tx->id ?? null )
		&& 'NEQUI' === ( $tx->payment_method_type ?? null )
		&& bsc_wompi_transaction_matches_order( $tx, $order, false );
}

/**
 * Complete the original HPOS metadata row, including after a lost POST response.
 *
 * @param int    $id      Local order ID.
 * @param array  $attempt Original pre-send marker.
 * @param string $tx_id   Verified Nequi transaction ID.
 */
function bsc_nequi_record_id( int $id, array $attempt, string $tx_id ): void {
	BSC_DB_Lock::run(
		'payment-order:' . $id,
		static function () use ( $id, $attempt, $tx_id ) {
			$fresh = wc_get_order( $id );
			if ( ! $fresh instanceof WC_Order ) {
				return;
			}
			// The checkout object predates the reservation and may have cached empty metadata.
			$fresh->read_meta_data( true );
			if ( $attempt === $fresh->get_meta( '_bsc_nequi_push', true ) ) {
				$fresh->update_meta_data( '_bsc_nequi_push', $attempt + array( 'id' => $tx_id ) );
				$fresh->save_meta_data();
			}
		}
	);
}

/**
 * Request a single push after the WooCommerce gateway accepts the order.
 *
 * @param WC_Order $order  Checkout order.
 * @param array    $intent Server-side contracts and amount.
 * @param string   $phone  Ten-digit Nequi phone.
 */
function bsc_nequi_send( WC_Order $order, array $intent, string $phone ): string {
	$id        = $order->get_id();
	$url       = $order->get_checkout_order_received_url();
	$amount    = (int) round( (float) $order->get_total() * 100 );
	$env       = bsc_wompi_environment();
	$private   = Wompi_Portal_Pagos_Main::get_setting( 'test' === $env ? 'test_private_key' : 'private_key', '' );
	$integrity = bsc_get_wompi_gateway_integrity_key( bsc_get_wompi_gateway() );
	// Order stock has already been reserved in woocommerce_checkout_order_created.
	if ( ! bsc_nequi_enabled() || ! $order->has_status( 'pending' ) || 'COP' !== $order->get_currency()
		|| $amount < 1 || $amount !== $intent['cents'] || ! is_email( $order->get_billing_email() )
		|| ! str_starts_with( $private, 'prv_' . $env . '_' ) || '' === $integrity
		|| 'ok' !== bsc_wompi_issue_launch( $order ) ) {
		return $url;
	}
	// Persist uncertainty BEFORE the POST. A browser timeout must never resend it.
	$attempt = array(
		'env' => $env,
		'at'  => time(),
	);
	try {
		$stored = BSC_DB_Lock::run(
			'payment-order:' . $id,
			static function () use ( $id, $attempt, $order ) {
				$fresh = wc_get_order( $id );
				if ( ! $fresh instanceof WC_Order || 'wompi' !== $fresh->get_payment_method() || bsc_wompi_held( $fresh )
					|| ! $fresh->has_status( 'pending' ) || bsc_wompi_launch_nonce( $fresh ) !== bsc_wompi_launch_nonce( $order ) ) {
					return false;
				}
				$fresh->update_meta_data( '_bsc_nequi_push', $attempt );
				$fresh->save_meta_data();
				$fresh->read_meta_data( true );
				return $attempt === $fresh->get_meta( '_bsc_nequi_push', true );
			}
		);
		if ( true !== $stored ) {
			return $url;
		}
		wp_schedule_single_event( time() + 150, 'bsc_nequi_recheck', array( $id, $env ) );
		$payload  = $intent['tokens'] + array(
			'reference'           => (string) $id,
			'amount_in_cents'     => $amount,
			'currency'            => 'COP',
			'customer_email'      => $order->get_billing_email(),
			'signature'           => hash( 'sha256', $id . $amount . 'COP' . $integrity ),
			'payment_method_type' => 'NEQUI',
			'payment_method'      => array(
				'type'         => 'NEQUI',
				'phone_number' => $phone,
			),
		);
		$response = wp_safe_remote_post(
			bsc_nequi_endpoint() . '/transactions',
			array(
				'headers'     => array(
					'Authorization' => 'Bearer ' . $private,
					'Content-Type'  => 'application/json',
				),
				'body'        => wp_json_encode( $payload ),
				'timeout'     => 12,
				'sslverify'   => true,
				'redirection' => 0,
			)
		);
		$http     = (int) wp_remote_retrieve_response_code( $response );
		$tx       = json_decode( wp_remote_retrieve_body( $response ) )->data ?? null;
		if ( ! in_array( $http, array( 200, 201 ), true ) || ! bsc_nequi_matches( $tx, $order ) ) {
			bsc_wompi_log(
				'warning',
				'nequi_unconfirmed',
				array(
					'order_id'    => $id,
					'http_status' => $http,
				)
			);
			return $url;
		}
		// The authenticated creation gives us an ID. Only a private lookup or
		// the verified webhook may finalize payment and trigger fulfillment.
		bsc_wompi_schedule_reconciliation( $tx->id, $id );
		bsc_nequi_record_id( $id, $attempt, $tx->id );
		if ( 'PENDING' === ( $tx->status ?? '' ) ) {
			bsc_wompi_reconcile_transaction( $tx );
		} else {
			bsc_nequi_recheck( $id, $env );
		}
	} catch ( Throwable ) {
		bsc_wompi_log( 'error', 'nequi_check_required', array( 'order_id' => $id ) );
	}
	return $url;
}

/**
 * Resolve a lost creation response by reference, never by the amount alone.
 *
 * @param int    $id  Local order ID.
 * @param string $env Wompi environment at checkout.
 */
function bsc_nequi_recheck( int $id, string $env ): void {
	$order = wc_get_order( $id );
	if ( ! $order instanceof WC_Order || ! bsc_nequi_waiting( $order ) || bsc_wompi_environment() !== $env ) {
		return;
	}
	$attempt = $order->get_meta( '_bsc_nequi_push', true );
	if ( $env !== $attempt['env'] ) {
		return;
	}
	if ( isset( $attempt['id'] ) ) {
		$tx = bsc_get_wompi_transaction_for_return( $attempt['id'] );
	} else {
		$snapshot = bsc_wompi_snapshot( $order );
		if ( 'empty' === $snapshot['state'] && time() - $attempt['at'] >= 120 ) {
			// Do not redirect to a new payment. Release only after a private empty result.
			BSC_DB_Lock::run(
				'payment-order:' . $id,
				static function () use ( $id, $attempt ) {
					$fresh = wc_get_order( $id );
					if ( $fresh instanceof WC_Order && $fresh->get_meta( '_bsc_nequi_push', true ) === $attempt
						&& ! $fresh->get_meta( '_bsc_wompi_pending_id', true ) && bsc_nequi_waiting( $fresh ) ) {
						$fresh->delete_meta_data( '_bsc_nequi_push' );
						$fresh->save_meta_data();
					}
				}
			);
			return;
		}
		if ( 1 !== count( $snapshot['attempts'] ) ) {
			return;
		}
		$tx = reset( $snapshot['attempts'] );
	}
	if ( bsc_nequi_matches( $tx, $order ) ) {
		if ( ! isset( $attempt['id'] ) ) {
			bsc_nequi_record_id( $id, $attempt, $tx->id );
		}
		$result = bsc_wompi_reconcile_transaction( $tx );
		if ( ( 'PENDING' === $tx->status && empty( $attempt['id'] ) ) || is_wp_error( $result ) ) {
			bsc_wompi_schedule_reconciliation( $tx->id, $id );
		}
	}
}
add_action( 'bsc_nequi_recheck', 'bsc_nequi_recheck', 10, 2 );
