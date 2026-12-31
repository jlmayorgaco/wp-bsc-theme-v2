<?php
/** One optional, account-only reminder after an explicit, verified decline. */
defined( 'ABSPATH' ) || exit;

function bsc_wompi_reminders_enabled(): bool {
	return 'yes' === get_option( 'bsc_wompi_reminders_enabled', 'no' )
		&& 'prod' === bsc_wompi_environment() && bsc_abandoned_cart_has_provider()
		&& bsc_abandoned_cart_is_enabled() && function_exists( 'bsc_marketing_reminder_send' );
}

function bsc_wompi_reminder_consent_field(): void {
	if ( ! is_user_logged_in() || ! bsc_wompi_reminders_enabled() || ! bsc_abandoned_cart_authorized_email( get_current_user_id() ) ) {
		return;
	}
	?>
	<p><label><input type="checkbox" name="bsc_wompi_remind" value="1"> Si mi pago es rechazado, quiero recibir un solo recordatorio por correo para retomar este pedido. Es opcional.</label></p>
	<?php
}
add_action( 'woocommerce_checkout_after_customer_details', 'bsc_wompi_reminder_consent_field' );

function bsc_wompi_capture_permission( WC_Order $order ): void {
	// WooCommerce has already validated the checkout request. Renew on order reuse.
	$order->delete_meta_data( '_bsc_wompi_reminder_optin' );
	if ( '1' !== ( $_POST['bsc_wompi_remind'] ?? '' ) || ! is_user_logged_in()
		|| (int) $order->get_customer_id() !== get_current_user_id() || ! bsc_wompi_reminders_enabled() ) {
		return;
	}
	$email = bsc_abandoned_cart_authorized_email( get_current_user_id() );
	if ( $email && hash_equals( $email, strtolower( trim( $order->get_billing_email() ) ) ) ) {
		$order->update_meta_data( '_bsc_wompi_reminder_optin', array( 'at' => time(), 'account' => get_current_user_id(), 'version' => 1 ) );
	}
}
add_action( 'woocommerce_checkout_create_order', 'bsc_wompi_capture_permission', 30 );

function bsc_wompi_reminder_candidate( WC_Order $order, array $attempts ): bool {
	$permission = $order->get_meta( '_bsc_wompi_reminder_optin', true );
	$age = time() - (int) ( $permission['at'] ?? 0 );
	if ( ! $attempts || 1 !== ( $permission['version'] ?? 0 ) || ! $order->get_customer_id() || ( $permission['account'] ?? 0 ) !== $order->get_customer_id()
		|| $age < 4 * HOUR_IN_SECONDS || $age > DAY_IN_SECONDS || 'failed' !== $order->get_status()
		|| 'wompi' !== $order->get_payment_method() || bsc_wompi_held( $order )
		|| $order->get_meta( '_bsc_wompi_reminder_reserved', true )
		|| (int) $order->get_meta( '_bsc_wompi_launch_at', true ) > time() - HOUR_IN_SECONDS ) {
		return false;
	}
	foreach ( $attempts as $tx ) {
		if ( 'DECLINED' !== $tx->status || 'user_rejected' === bsc_wompi_failure_category( $tx ) ) {
			return false;
		}
	}
	return true;
}

/** Reject a later order under either the account or the billing email, even a guest order. */
function bsc_wompi_reminder_current( WC_Order $order, array $attempts ): bool {
	if ( ! bsc_wompi_reminders_enabled() || ! bsc_wompi_reminder_candidate( $order, $attempts )
		|| ! bsc_order_recovery_current_email_consent( $order ) || ! $order->get_date_created() ) {
		return false;
	}
	foreach ( array( 'customer_id' => $order->get_customer_id(), 'billing_email' => $order->get_billing_email() ) as $key => $value ) {
		$other = wc_get_orders( array(
			$key => $value, 'type' => 'shop_order', 'exclude' => array( $order->get_id() ),
			'date_created' => '>=' . $order->get_date_created()->getTimestamp(), 'limit' => 1, 'return' => 'ids',
		) );
		if ( array() !== $other ) {
			return false;
		}
	}
	$quote = bsc_order_recovery_current_quote( $order, 'bsc_order_recovery_readonly_totals' );
	return bsc_order_recovery_quote_matches( $order, $quote );
}

function bsc_wompi_remind( WC_Order $order, array $attempts ): void {
	if ( ! bsc_wompi_reminders_enabled() || ! bsc_wompi_reminder_candidate( $order, $attempts ) ) {
		return;
	}
	require_once dirname( __DIR__ ) . '/recovery-order-claim.php';
	require_once dirname( __DIR__ ) . '/recovery-quote.php';
	$id = $order->get_id();
	try {
		if ( ! bsc_wompi_reminder_current( $order, $attempts ) ) {
			return;
		}
		$email = strtolower( trim( $order->get_billing_email() ) );
		$subject = bsc_marketing_reminder_context( $email, $order->get_date_created()->getTimestamp(), $order->get_customer_id(), $id );
		if ( function_exists( 'bsc_recovery_tag' ) ) {
			$subject = bsc_recovery_tag( $subject, bsc_recovery_object( 'order', $id ) );
		}
		$outcome = bsc_marketing_reminder_send( 'cart', $subject, static function () use ( $id, $email ) {
			$latest = wc_get_order( $id );
			if ( ! $latest instanceof WC_Order ) {
				return false;
			}
			$now = bsc_wompi_snapshot( $latest );
			if ( 'failed' !== $now['state'] ) {
				return false;
			}
			$reserved = BSC_DB_Lock::run( 'payment-order:' . $id, static function () use ( $id, $now, $email ) {
				$fresh = wc_get_order( $id );
				if ( ! $fresh instanceof WC_Order || ! hash_equals( $email, strtolower( trim( $fresh->get_billing_email() ) ) ) ) {
					return false;
				}
				$fresh->read_meta_data( true );
				if ( ! bsc_wompi_reminder_current( $fresh, $now['attempts'] ) ) {
					return false;
				}
				// Reserve before dispatch. Never retry an ambiguous mail transport response.
				$fresh->update_meta_data( '_bsc_wompi_reminder_reserved', time() );
				$fresh->save_meta_data();
				$fresh->read_meta_data( true );
				return (bool) $fresh->get_meta( '_bsc_wompi_reminder_reserved', true );
			} );
			if ( true !== $reserved ) {
				return false;
			}
			// No order key, tracking token or direct payment form in email. Account login is required.
			$url = wc_get_account_endpoint_url( 'orders' );
			return wp_mail( $email, 'Puedes retomar tu pedido en Bubbles', "Si quieres continuar, ingresa a Mi cuenta y abre Pedidos. Puedes elegir otro medio disponible.\n\n" . $url . "\n\nSi ves un débito, evita repetir el pago y contáctanos. Nunca pediremos tu clave o código. Recibes este único aviso porque lo pediste al comprar." );
		} );
		bsc_wompi_log( 'info', 'reminder_' . $outcome, array( 'order_id' => $id ) );
	} catch ( Throwable ) {
		bsc_wompi_log( 'error', 'reminder_stopped', array( 'order_id' => $id ) );
	}
}
