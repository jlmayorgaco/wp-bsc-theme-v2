<?php
/**
 * Nequi is a checkout shortcut, not a second WooCommerce gateway.
 * Only the normal, validated Wompi checkout can initiate a push.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/nequi-transaction.php';

/** Enable by default only in Wompi's test environment. */
function bsc_nequi_enabled(): bool {
	if ( ! class_exists( 'Wompi_Portal_Pagos_Main' ) || ! class_exists( 'Wompi_Portal_Pagos_API' )
		|| ! function_exists( 'bsc_wompi_issue_launch' ) || 'COP' !== get_woocommerce_currency() ) {
		return false;
	}
	$test = 'test' === bsc_wompi_environment();
	if ( ! ( defined( 'BSC_NEQUI_PUSH_ENABLED' ) ? true === BSC_NEQUI_PUSH_ENABLED : $test ) ) {
		return false;
	}
	$prefix = $test ? 'test_' : '';
	foreach ( array( 'public_key', 'private_key', 'integrity_key', 'event_secret_key' ) as $field ) {
		if ( ! trim( (string) Wompi_Portal_Pagos_Main::get_setting( $prefix . $field, '' ) ) ) {
			return false;
		}
	}
	$env = bsc_wompi_environment();
	return str_starts_with( (string) Wompi_Portal_Pagos_Main::get_setting( $prefix . 'private_key' ), 'prv_' . $env . '_' )
		&& str_starts_with( (string) Wompi_Portal_Pagos_Main::get_setting( $prefix . 'public_key' ), 'pub_' . $env . '_' );
}

/** Render after WooCommerce's original submit control. */
function bsc_nequi_button(): void {
	if ( ! bsc_nequi_enabled() ) {
		return;
	}
	$cents = (int) round( (float) WC()->cart->get_total( 'edit' ) * 100 );
	require get_template_directory() . '/components/checkout/views/nequi-inline.php';
}

/** Use the same status reader on the inline checkout and the private receipt. */
function bsc_nequi_status_asset(): void {
	wp_enqueue_script( 'bsc-nequi-status', get_template_directory_uri() . '/js/nequi-status.js', array(), bsc_get_asset_version( 'js/nequi-status.js' ), true );
}

/** Restrict the payment button to the normal checkout. */
function bsc_nequi_assets(): void {
	if ( ! is_checkout() || is_wc_endpoint_url() || ! bsc_nequi_enabled() ) {
		return;
	}
	$uri = get_template_directory_uri();
	wp_enqueue_style( 'bsc-nequi', $uri . '/nequi-push.css', array(), bsc_get_asset_version( 'nequi-push.css' ) );
	bsc_nequi_status_asset();
	wp_enqueue_script( 'bsc-nequi', $uri . '/js/nequi-push.js', array( 'bsc-2-0-checkout', 'wc-checkout', 'bsc-nequi-status' ), bsc_get_asset_version( 'js/nequi-push.js' ), true );
}
add_action( 'wp_enqueue_scripts', 'bsc_nequi_assets', 35 );

/** Bind the provider contracts and displayed total to this cart and Woo session. */
function bsc_nequi_context(): string {
	return hash_hmac(
		'sha256',
		implode(
			'|',
			array(
				WC()->session->get_customer_id(),
				WC()->cart->get_cart_hash(),
				bsc_wompi_environment(),
				bsc_get_wompi_gateway_public_key( bsc_get_wompi_gateway() ),
			)
		),
		wp_salt( 'nonce' )
	);
}

/** Lazy lookup. Never send tokens, keys, customer data or a charge to the browser. */
function bsc_nequi_terms(): void {
	nocache_headers();
	check_ajax_referer( 'woocommerce-process_checkout', 'nonce' );
	if ( ! bsc_nequi_enabled() || ! WC()->cart || ! WC()->cart->needs_payment()
		|| ! isset( WC()->payment_gateways()->get_available_payment_gateways()['wompi'] )
		|| ! bsc_rate_limit_passed( 'nequi_terms', 20, 5 * MINUTE_IN_SECONDS ) ) {
		wp_send_json_error( null, 403 );
	}
	$cents = (int) round( (float) WC()->cart->get_total( 'edit' ) * 100 );
	if ( ! is_string( $_POST['cents'] ?? null ) || (string) $cents !== $_POST['cents'] || $cents < 1 ) {
		wp_send_json_error( null, 409 );
	}
	$contracts = bsc_nequi_contracts();
	if ( ! $contracts ) {
		wp_send_json_error( null, 503 );
	}
	$ticket = wp_generate_password( 40, false, false );
	$data   = array(
		'context' => bsc_nequi_context(),
		'cents'   => $cents,
		'tokens'  => $contracts['tokens'],
	);
	if ( ! set_transient( 'bsc_nequi_' . $ticket, $data, 10 * MINUTE_IN_SECONDS ) ) {
		wp_send_json_error( null, 503 );
	}
	wp_send_json_success(
		array(
			'ticket' => $ticket,
			'links'  => $contracts['links'],
		)
	);
}
add_action( 'wc_ajax_bsc_nequi_terms', 'bsc_nequi_terms' );

/**
 * A replay of the same checkout must not create a second order or payment.
 *
 * @param string $ticket One-time reference for the two provider contracts.
 * @param string $phone  Normalized payment phone, only used for the cooldown.
 */
function bsc_nequi_consume( string $ticket, string $phone ): ?array {
	$key = 'bsc_nequi_' . $ticket;
	// The phone lock also covers two tabs with independently issued tickets.
	$cooldown = 'bsc_nequi_sent_' . hash_hmac( 'sha256', $phone, wp_salt( 'nonce' ) );
	$result   = BSC_DB_Lock::run(
		$cooldown,
		static function () use ( $key, $cooldown ) {
			wp_cache_delete( '_transient_' . $key, 'options' );
			wp_cache_delete( '_transient_' . $cooldown, 'options' );
			$data = get_transient( $key );
			if ( ! is_array( $data ) || bsc_nequi_context() !== $data['context']
				|| (int) round( (float) WC()->cart->get_total( 'edit' ) * 100 ) !== $data['cents']
				|| get_transient( $cooldown ) || ! delete_transient( $key )
				|| ! set_transient( $cooldown, 1, MINUTE_IN_SECONDS ) ) {
				return null;
			}
			return $data;
		}
	);
	return is_array( $result ) ? $result : null;
}

/**
 * Accept the payment intent only on a validated classic checkout.
 *
 * @param array    $data   WooCommerce checkout fields.
 * @param WP_Error $errors Accumulated checkout errors.
 */
function bsc_nequi_validate( array $data, WP_Error $errors ): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before firing this hook.
	if ( ! isset( $_POST['bsc_nequi'] ) || $errors->has_errors() ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Same checkout nonce. Each value below must also match its exact format.
	$input = is_array( $_POST['bsc_nequi'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['bsc_nequi'] ) ) : array();
	$phone = is_string( $input['phone'] ?? null ) ? bsc_normalize_checkout_phone( $input['phone'] ) : '';
	if ( ! bsc_nequi_enabled() || 'wompi' !== ( $data['payment_method'] ?? '' ) || ! bsc_get_wompi_gateway()
		|| ! WC()->cart->needs_payment() || ! preg_match( '/^3[0-9]{9}$/D', $phone )
		|| '1' !== ( $input['terms'] ?? null ) || '1' !== ( $input['privacy'] ?? null )
		|| ! is_string( $input['ticket'] ?? null ) || ! preg_match( '/^[a-zA-Z0-9]{40}$/D', $input['ticket'] ) ) {
		$errors->add( 'nequi_invalid', 'Confirma tu celular de Nequi y las dos autorizaciones de Wompi.' );
		return;
	}
	$intent = bsc_rate_limit_passed( 'nequi_submit', 6, 5 * MINUTE_IN_SECONDS ) ? bsc_nequi_consume( $input['ticket'], $phone ) : null;
	if ( ! $intent ) {
		$errors->add( 'nequi_expired', 'Revisa si ya recibiste una solicitud en Nequi. Si no hay un pago en curso, espera un minuto y vuelve a confirmar tu pedido.' );
		return;
	}
	// This closure lives only for this checkout request. No second phone on the order.
	add_action(
		'woocommerce_checkout_order_processed',
		static function ( $id ) use ( $intent, $phone ) {
			add_filter(
				'woocommerce_payment_successful_result',
				static function ( $result, $order_id ) use ( $id, $intent, $phone ) {
					if ( (int) $id === (int) $order_id && 'success' === ( $result['result'] ?? '' ) ) {
						$order = wc_get_order( $order_id );
						if ( $order instanceof WC_Order && 'wompi' === $order->get_payment_method() ) {
							$result['redirect'] = bsc_nequi_send( $order, $intent, $phone );
							$fresh              = wc_get_order( $order_id );
							if ( $fresh instanceof WC_Order && $fresh->get_meta( '_bsc_nequi_push', true ) ) {
								// The private receipt is still the fallback when JS cannot take over.
								$result['bsc_nequi'] = bsc_nequi_status_config( $fresh );
								WC()->session->set( 'bsc_nequi_resume', array( $fresh->get_id(), time() ) );
							}
						}
					}
					return $result;
				},
				20,
				2
			);
		}
	);
}
add_action( 'woocommerce_after_checkout_validation', 'bsc_nequi_validate', 1000, 2 );

/** Restore a recent order after the mobile browser discards the waiting tab. */
function bsc_nequi_resume(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The order must also match the current WooCommerce session.
	$id = is_string( $_GET['bsc_nequi_wait'] ?? null ) ? absint( $_GET['bsc_nequi_wait'] ) : 0;
	if ( ! $id || ! is_checkout() || is_wc_endpoint_url() || ! WC()->session ) {
		return;
	}
	$resume = WC()->session->get( 'bsc_nequi_resume' );
	if ( ! is_array( $resume ) || ( $resume[0] ?? null ) !== $id || time() - (int) ( $resume[1] ?? 0 ) > HOUR_IN_SECONDS ) {
		return;
	}
	$order = wc_get_order( $id );
	if ( $order instanceof WC_Order && 'wompi' === $order->get_payment_method()
		&& (int) $order->get_customer_id() === get_current_user_id() && $order->get_meta( '_bsc_nequi_push', true ) ) {
		wp_safe_redirect( $order->get_checkout_order_received_url(), 303 );
		exit;
	}
}
add_action( 'template_redirect', 'bsc_nequi_resume', 2 );

/**
 * Scope read-only status checks to the submitted order.
 *
 * @param WC_Order $order Order awaiting confirmation.
 */
function bsc_nequi_status_config( WC_Order $order ): array {
	return array(
		'endpoint' => WC_AJAX::get_endpoint( 'bsc_nequi_status' ),
		'order'    => $order->get_id(),
		'number'   => $order->get_order_number(),
		'nonce'    => wp_create_nonce( 'nequi_status_' . bsc_wompi_launch_nonce( $order ) ),
	) + bsc_nequi_status_result( $order );
}

/**
 * Set up polling after the thank-you template has authenticated the order key.
 *
 * @param WC_Order $order Order awaiting confirmation.
 */
function bsc_nequi_pending_copy( WC_Order $order ): array {
	bsc_nequi_status_asset();
	wp_localize_script( 'bsc-nequi-status', 'bscNequiStatus', bsc_nequi_status_config( $order ) );
	if ( ! bsc_wompi_waiting_for_bank( $order ) ) {
		return array(
			'title'   => 'Verificando tu solicitud',
			'message' => 'Estamos consultando a Wompi. Si te llegó la solicitud, revísala en Nequi. No repitas el pago.',
		);
	}
	return array(
		'title'   => 'Aprueba el pago en Nequi',
		'message' => 'Abre la app Nequi y confirma la solicitud. Al volver aquí, actualizaremos el estado de tu pedido. No repitas el pago.',
	);
}

/** A scoped, read-only check. The browser cannot supply a payment status or transaction ID. */
function bsc_nequi_status(): void {
	nocache_headers();
	$id    = is_string( $_POST['order'] ?? null ) ? absint( $_POST['order'] ) : 0;
	$order = $id ? wc_get_order( $id ) : null;
	if ( ! $order instanceof WC_Order || 'wompi' !== $order->get_payment_method()
		|| ! check_ajax_referer( 'nequi_status_' . bsc_wompi_launch_nonce( $order ), 'nonce', false )
		|| ( $order->get_customer_id() && (int) $order->get_customer_id() !== get_current_user_id() ) ) {
		wp_send_json_error( null, 403 );
	}
	if ( bsc_nequi_waiting( $order ) && bsc_rate_limit_passed( 'nequi_check', 20, MINUTE_IN_SECONDS ) ) {
		try {
			bsc_nequi_recheck( $id, bsc_wompi_environment() );
			$order = wc_get_order( $id );
		} catch ( Throwable ) {
			wp_send_json_error( null, 503 );
		}
	}
	wp_send_json_success( bsc_nequi_status_result( $order ) );
}
add_action( 'wc_ajax_bsc_nequi_status', 'bsc_nequi_status' );

/**
 * Only a verified approval for this transaction can advance the inline checkout.
 *
 * @param WC_Order $order Fresh order from the private lookup.
 */
function bsc_nequi_status_result( WC_Order $order ): array {
	$attempt = $order->get_meta( '_bsc_nequi_push', true );
	$tx_id   = $order->get_meta( '_bsc_wompi_approved_id', true );
	if ( bsc_nequi_waiting( $order ) ) {
		return array( 'state' => bsc_wompi_waiting_for_bank( $order ) ? 'pending' : 'checking' );
	}
	if ( ! $order->get_meta( '_bsc_payment_review_required', true ) ) {
		if ( $order->is_paid() && $tx_id && $order->get_transaction_id() === $tx_id
			&& ( empty( $attempt['id'] ) || $tx_id === $attempt['id'] )
			&& bsc_wompi_environment() === $order->get_meta( '_bsc_wompi_approved_environment', true ) ) {
			return array( 'state' => 'approved' );
		}
		if ( $order->has_status( 'failed' ) && ! bsc_wompi_held( $order ) ) {
			return array(
				'state' => 'failed',
				'retry' => $order->get_checkout_payment_url(),
			);
		}
	}
	return array( 'state' => 'review' );
}
