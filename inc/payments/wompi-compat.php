<?php
/**
 * Wompi gateway compatibility fixes.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

add_action( 'woocommerce_receipt_wompi', 'bsc_render_wompi_receipt', 0 );
add_action( 'template_redirect', 'bsc_maybe_complete_wompi_return', 5 );
add_filter( 'woocommerce_gateway_title', 'bsc_filter_wompi_gateway_title', 20, 2 );
add_filter( 'woocommerce_gateway_icon', 'bsc_filter_wompi_gateway_icon', 20, 2 );
add_filter( 'woocommerce_gateway_description', 'bsc_filter_wompi_gateway_description', 20, 2 );

/**
 * Check whether a gateway ID belongs to Wompi.
 *
 * @param mixed $gateway_id Gateway ID.
 * @return bool
 */
function bsc_is_wompi_gateway_id( $gateway_id ): bool {
	return in_array( (string) $gateway_id, array( 'wompi', 'wompi_wwp' ), true );
}

/**
 * Keep Wompi branding out of customer-facing payment method labels.
 *
 * @return bool
 */
function bsc_should_hide_wompi_gateway_branding(): bool {
	return ! is_admin() || wp_doing_ajax();
}

/**
 * Replace the Wompi checkout label with a generic customer-facing label.
 *
 * @param string $title      Gateway title.
 * @param string $gateway_id Gateway ID.
 * @return string
 */
function bsc_filter_wompi_gateway_title( $title, $gateway_id ): string {
	if ( bsc_should_hide_wompi_gateway_branding() && bsc_is_wompi_gateway_id( $gateway_id ) ) {
		return __( 'Pago en línea', 'bsc-2-0' );
	}

	return (string) $title;
}

/**
 * Remove the Wompi logo from customer-facing gateway output.
 *
 * @param string $icon       Gateway icon HTML.
 * @param string $gateway_id Gateway ID.
 * @return string
 */
function bsc_filter_wompi_gateway_icon( $icon, $gateway_id ): string {
	if ( bsc_should_hide_wompi_gateway_branding() && bsc_is_wompi_gateway_id( $gateway_id ) ) {
		return '';
	}

	return (string) $icon;
}

/**
 * Remove the default "Pay via Wompi gateway" checkout description.
 *
 * @param string $description Gateway description.
 * @param string $gateway_id  Gateway ID.
 * @return string
 */
function bsc_filter_wompi_gateway_description( $description, $gateway_id ): string {
	if ( bsc_should_hide_wompi_gateway_branding() && bsc_is_wompi_gateway_id( $gateway_id ) ) {
		return '';
	}

	return (string) $description;
}

function bsc_wompi_waiting_for_bank( WC_Order $order ): bool {
	return 'wompi' === $order->get_payment_method() && $order->needs_payment()
		&& bsc_wompi_valid_transaction_id( (string) $order->get_meta( '_bsc_wompi_pending_id', true ) );
}

function bsc_wompi_order_status_url( WC_Order $order ): string {
	return add_query_arg( 'bsc_wompi_check', '1', $order->get_checkout_order_received_url() );
}

/** The payment page shows fixed help only. Never interpolate provider messages. */
function bsc_wompi_failure_guidance( WC_Order $order ): string {
	return match ( $order->get_meta( '_bsc_wompi_failure_category', true ) ) {
		'authentication' => 'No se pudo verificar tu identidad. Completa la verificación en la app de tu banco o elige otro medio disponible en Wompi.',
		'restricted'     => 'Tu banco indicó que la tarjeta está restringida. Consulta con el emisor o elige otra tarjeta, PSE o Nequi si están disponibles.',
		'unavailable'    => 'Esa opción de pago no está disponible. Puedes elegir otro medio en Wompi sin volver a llenar tus datos de envío.',
		'user_rejected'  => 'La solicitud de pago fue rechazada desde el medio de pago. Si querías comprar, revisa la solicitud de autorización en tu banco.',
		'method_error'   => 'El medio de pago informó un error.',
		'voided'         => 'Wompi informó que este intento fue anulado.',
		'declined'       => 'El medio de pago rechazó la transacción. Tu banco puede confirmar el motivo.',
		default          => 'Wompi no confirmó el pago de tu pedido.',
	};
}

/**
 * Render Wompi checkout using one WidgetCheckout instance.
 *
 * The official plugin renders both a data-render script and a WidgetCheckout
 * instance. BSC uses the custom WidgetCheckout path so the order-pay page owns
 * a single widget bootstrap and keeps the payment retry button predictable.
 *
 * @param int $order_id WooCommerce order ID.
 * @return void
 */
function bsc_render_wompi_receipt( int $order_id ): void {
	bsc_remove_official_wompi_receipt_callback();

	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order ) {
		wc_print_notice( __( 'No pudimos encontrar el pedido para iniciar el pago.', 'bsc-2-0' ), 'error' );
		return;
	}

	if ( ! $order->needs_payment() || bsc_wompi_waiting_for_bank( $order ) || ( function_exists( 'bsc_wompi_held' ) && bsc_wompi_held( $order ) ) ) {
		// Never reopen a second widget for an active bank transfer.
		?>
		<div class="bsc-wompi-receipt">
			<p><?php echo esc_html( $order->needs_payment() ? 'Estamos verificando tu pago. No pagues de nuevo. Si ves un débito, contáctanos con el número del pedido.' : 'Este pedido ya no requiere un pago.' ); ?></p>
			<a class="button alt bsc-wompi-receipt__button" href="<?php echo esc_url( bsc_wompi_order_status_url( $order ) ); ?>">Consultar estado del pedido</a>
		</div>
		<?php
		return;
	}

	$gateway = bsc_get_wompi_gateway();
	if ( ! $gateway ) {
		wc_print_notice( __( 'El pago en linea no esta disponible en este momento.', 'bsc-2-0' ), 'error' );
		return;
	}
	$reservation = BSC_Order_Stock::allocate( $order_id, false );
	if ( is_wp_error( $reservation ) ) {
		wc_print_notice( $reservation->get_error_message(), 'error' );
		return;
	}

	bsc_remove_official_wompi_receipt_callback();

	$public_key    = bsc_get_wompi_gateway_public_key( $gateway );
	$integrity_key = bsc_get_wompi_gateway_integrity_key( $gateway );

	if ( '' === $public_key || '' === $integrity_key || ( function_exists( 'bsc_wompi_event_secret' ) && '' === bsc_wompi_event_secret() ) ) {
		wc_print_notice( __( 'No pudimos iniciar el pago en linea en este momento.', 'bsc-2-0' ), 'error' );
		return;
	}

	$amount_in_cents = max( 0, (int) round( (float) $order->get_total() * 100 ) );
	$currency        = $order->get_currency();
	$signature       = hash( 'sha256', "{$order_id}{$amount_in_cents}{$currency}{$integrity_key}" );
	$redirect_url    = add_query_arg( 'bsc_wompi_return', '1', $order->get_checkout_order_received_url() );

	$wompi_data = array(
		'currency'        => $currency,
		'amountInCents'   => $amount_in_cents,
		'reference'       => (string) $order_id,
		'publicKey'       => $public_key,
		'signature'       => $signature,
		'redirectUrl'     => $redirect_url,
		'statusUrl'       => bsc_wompi_order_status_url( $order ),
		'checkoutBaseUrl' => 'https://checkout.wompi.co',
	);

	// Install recovery controls before requesting the gateway, even if its CDN hangs.
	if ( function_exists( 'bsc_wompi_launch_nonce' ) ) {
		$wompi_data['control'] = array(
			'url' => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( bsc_wompi_launch_nonce( $order ) ),
			'page' => time(),
			'measure' => 'granted' === ( $_COOKIE['bsc_analytics_consent'] ?? '' ),
			'retry' => 'failed' === $order->get_status() || (bool) $order->get_meta( '_bsc_wompi_launch_at', true ),
			'count' => function_exists( 'bsc_wompi_counts_open_failures' ) && bsc_wompi_counts_open_failures(),
		);
	}
	wp_register_script( 'bsc-wompi-widget', false, array(), null, true );
	wp_enqueue_script( 'bsc-wompi-widget' );
	wp_add_inline_script( 'bsc-wompi-widget', 'window.bscWompiData = ' . wp_json_encode( $wompi_data ) . ';', 'before' );
	wp_add_inline_script( 'bsc-wompi-widget', bsc_get_wompi_widget_inline_script() );

	$help_url = function_exists( 'bsc_get_whatsapp_url' )
		? bsc_get_whatsapp_url( 'payment' ) . rawurlencode( ' Pedido #' . $order->get_order_number() )
		: '';
	echo bsc_wompi_receipt_markup( $wompi_data['statusUrl'], $help_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
}

/** Payment controls. The WhatsApp exit asks for a link to this same order, never a new checkout. */
function bsc_wompi_receipt_markup( string $status_url, string $help_url ): string {
	ob_start();
	?>
	<div id="wompi-button" class="wompi-button-holder bsc-wompi-receipt">
		<p id="bsc-wompi-status" role="status" aria-live="polite" aria-atomic="true">Estamos preparando el pago con Wompi.</p>
		<p id="bsc-wompi-review" hidden><a href="<?php echo esc_url( $status_url ); ?>">Consultar estado del pedido</a></p>
		<button type="button" class="button alt bsc-wompi-receipt__button" data-bsc-wompi-open aria-describedby="bsc-wompi-status">Pagar ahora</button>
		<div id="bsc-wompi-web" hidden>
			<p>También puedes continuar con este pedido en la página de Wompi.</p>
			<button type="button" class="button alt">Abrir Wompi en esta pestaña</button>
		</div>
		<?php if ( '' !== $help_url ) : ?>
			<p id="bsc-wompi-help" hidden>¿Sigue sin abrir? <a href="<?php echo esc_url( $help_url ); ?>" target="_blank" rel="noopener">Pide por WhatsApp un enlace de pago para este pedido</a>. No hagas un pedido nuevo.</p>
		<?php endif; ?>
		<p>Si el pago no abre desde Instagram, usa el menú para abrir esta página en Safari o Chrome. Si ya autorizaste un pago, verifica el cargo antes de volver a intentarlo.</p>
		<noscript>Activa JavaScript y vuelve a cargar esta página para pagar el mismo pedido.</noscript>
	</div>
	<?php
	return (string) ob_get_clean();
}

/**
 * Remove the official Wompi receipt renderer after the gateway registers it.
 *
 * @return void
 */
function bsc_remove_official_wompi_receipt_callback(): void {
	global $wp_filter;

	$hook_name = 'woocommerce_receipt_wompi';
	if ( empty( $wp_filter[ $hook_name ] ) || ! $wp_filter[ $hook_name ] instanceof WP_Hook ) {
		return;
	}

	foreach ( $wp_filter[ $hook_name ]->callbacks as $priority => $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$function = $callback['function'] ?? null;
			if ( ! is_array( $function ) || 'generate_wompi_widget' !== ( $function[1] ?? null ) ) {
				continue;
			}

			$object = $function[0] ?? null;
			if ( ! is_object( $object ) || ! is_a( $object, 'Wompi_Portal_Pagos_Gateway_Custom' ) ) {
				continue;
			}

			remove_action( $hook_name, array( $object, 'generate_wompi_widget' ), (int) $priority );
		}
	}
}

/**
 * Get the active Wompi gateway instance.
 *
 * @return WC_Payment_Gateway|null
 */
function bsc_get_wompi_gateway(): ?WC_Payment_Gateway {
	if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
		return null;
	}

	$gateways = WC()->payment_gateways()->payment_gateways();
	$gateway  = $gateways['wompi'] ?? null;

	return $gateway instanceof WC_Payment_Gateway ? $gateway : null;
}

/**
 * Get the configured Wompi public key from the gateway.
 *
 * @param WC_Payment_Gateway $gateway Wompi gateway.
 * @return string
 */
function bsc_get_wompi_gateway_public_key( WC_Payment_Gateway $gateway ): string {
	if ( isset( $gateway->public_key ) && is_string( $gateway->public_key ) ) {
		return trim( $gateway->public_key );
	}

	if ( class_exists( 'Wompi_Portal_Pagos_Main' ) ) {
		$testmode = Wompi_Portal_Pagos_Main::get_setting( 'testmode' );
		$key_name = 'yes' === $testmode ? 'test_public_key' : 'public_key';
		return trim( (string) Wompi_Portal_Pagos_Main::get_setting( $key_name, '' ) );
	}

	return '';
}

/**
 * Get the configured Wompi integrity key from the gateway.
 *
 * @param WC_Payment_Gateway $gateway Wompi gateway.
 * @return string
 */
function bsc_get_wompi_gateway_integrity_key( WC_Payment_Gateway $gateway ): string {
	if ( isset( $gateway->integrity_key ) && is_string( $gateway->integrity_key ) ) {
		return trim( $gateway->integrity_key );
	}

	if ( class_exists( 'Wompi_Portal_Pagos_Main' ) ) {
		$testmode = Wompi_Portal_Pagos_Main::get_setting( 'testmode' );
		$key_name = 'yes' === $testmode ? 'test_integrity_key' : 'integrity_key';
		return trim( (string) Wompi_Portal_Pagos_Main::get_setting( $key_name, '' ) );
	}

	return '';
}

/**
 * Return the Wompi checkout bootstrap script.
 *
 * @return string
 */
function bsc_get_wompi_widget_inline_script(): string {
	return <<<'JS'
(function () {
	var data = window.bscWompiData || {};
	var busy = false;
	var buttons;
	var status;
	var attempt = 0;
	var offerStatus = false;
	var webCheckout;
	var started = false;
	var sequence = 0;

	function control(step) {
		var body = new URLSearchParams({
			action: 'bsc_wompi_control', nonce: data.control.nonce, order: data.reference,
			page: String(data.control.page), seq: String(++sequence), step: step
		});
		return window.fetch(data.control.url, {
			method: 'POST', body: body, credentials: 'same-origin', cache: 'no-store',
			referrerPolicy: 'no-referrer', keepalive: step !== 'launch'
		}).then(function (res) { return res.json(); });
	}

	function authorize(open) {
		if (!data.control) { open(); return; }
		busy = true;
		buttons.forEach(function (b) { b.disabled = true; });
		status.textContent = 'Comprobando que no haya otro pago en curso…';
		var done = false;
		function stop() {
			if (done) return;
			done = true;
			report('check_status', 'No abras otro pago todavía. Consulta el estado del pedido. Si ya ves un débito, contáctanos antes de reintentar.', true);
		}
		var timer = window.setTimeout(stop, 15000);
		try {
			control('launch').then(function (res) {
				if (done) return;
				window.clearTimeout(timer);
				if (!res.success || !res.data || res.data.state !== 'ok') { stop(); return; }
				done = true;
				open();
			}).catch(stop);
		} catch (error) { stop(); }
	}

	var FAILURES = ['timeout', 'load_error', 'unavailable', 'open_error', 'check_status'];

	function report(state, message, locked) {
		busy = locked;
		var review = document.getElementById('bsc-wompi-review');
		if (review) review.hidden = state !== 'closed' && state !== 'open_error';
		var help = document.getElementById('bsc-wompi-help');
		if (help) help.hidden = state !== 'closed' && FAILURES.indexOf(state) === -1;
		offerStatus = state === 'check_status';
		if (webCheckout) {
			// Only offer a handoff if the initial script failed before any widget opened.
			webCheckout.hidden = started || ['timeout', 'load_error', 'unavailable'].indexOf(state) === -1;
		}
		buttons.forEach(function (button) {
			button.disabled = locked && !offerStatus;
			button.textContent = offerStatus ? 'Consultar estado del pedido' : (locked ? 'Procesando…' : 'Reintentar pago');
		});
		if (status) {
			status.textContent = message;
			status.dataset.state = state;
		}
		// Without analytics consent, only a fixed failure state is sent, for an aggregate count.
		if (data.control && (data.control.measure || (data.control.count && FAILURES.indexOf(state) > -1))) {
			try { control(state).catch(function () {}); } catch (ignore) {}
		}
		// The public event contains only the state, never an order key or provider payload.
		document.dispatchEvent(new CustomEvent('bsc:wompi', { detail: { state: state } }));
	}

	function continueOnWompi() {
		if (busy || started || webCheckout.hidden) return;
		authorize(handoff);
	}

	function handoff() {
		var target = new URL('https://checkout.wompi.co/p/');
		target.searchParams.set('public-key', data.publicKey);
		target.searchParams.set('currency', data.currency);
		target.searchParams.set('amount-in-cents', data.amountInCents);
		target.searchParams.set('reference', data.reference);
		target.searchParams.set('signature:integrity', data.signature);
		target.searchParams.set('redirect-url', data.redirectUrl);
		started = true;
		++attempt;
		report('web_checkout', 'Abriendo tu pedido en Wompi…', true);
		window.location.href = target.toString();
	}

	function requestCheckout() {
		if (busy) return;
		var current = ++attempt;
		if (typeof window.WidgetCheckout === 'function') {
			authorize(function () { openCheckout(current); });
			return;
		}
		report('loading', 'Estamos conectando con Wompi…', true);
		var script = document.createElement('script');
		script.src = 'https://checkout.wompi.co/widget.js';
		script.async = true;
		script.referrerPolicy = 'origin';
		var timer = window.setTimeout(function () { finish('timeout'); }, 15000);

		function finish(error) {
			if (current !== attempt || !script.onload) return;
			script.onload = script.onerror = null;
			window.clearTimeout(timer);
			if (error || typeof window.WidgetCheckout !== 'function') {
				script.remove();
				report(error || 'unavailable', 'No pudimos conectar con Wompi. Revisa tu conexión y reintenta aquí sin crear otro pedido.', false);
				return;
			}
			authorize(function () { openCheckout(current); });
		}
		script.onload = function () { finish(); };
		script.onerror = function () { finish('load_error'); };
		try {
			document.head.appendChild(script);
		} catch (error) {
			finish('load_error');
		}
	}

	function createCheckout() {
		if (typeof window.WidgetCheckout !== 'function') {
			return null;
		}

		return new window.WidgetCheckout({
			currency: data.currency,
			amountInCents: data.amountInCents,
			reference: data.reference,
			publicKey: data.publicKey,
			signature: { integrity: data.signature },
			redirectUrl: data.redirectUrl
		});
	}

	function openCheckout(current) {
		report('opening', 'Abriendo Wompi…', true);
		var settled = false;
		var waitingTimer;
		try {
			var checkout = createCheckout();
			started = true;
			checkout.open(function (result) {
				if (settled || current !== attempt) return;
				settled = true;
				window.clearTimeout(waitingTimer);
				var transaction = result && result.transaction;
				if (!transaction || !transaction.id) {
					report('closed', 'Wompi se cerró sin confirmar el pago. Si autorizaste un cargo, consulta el estado. Si no lo hiciste, espera 90 segundos antes de reintentar.', false);
					return;
				}
				var redirectUrl = data.redirectUrl;

				if (redirectUrl) {
					report('return', 'Estamos verificando el pago. No cierres esta página.', true);
					window.location.href = appendReturnParams(redirectUrl, transaction || {});
				}
			});
			if (!settled) {
				report('waiting', 'Completa el pago en Wompi. Si no aparece, abre esta página en un navegador externo.', true);
				if (data.statusUrl) {
					waitingTimer = window.setTimeout(function () {
						if (settled || current !== attempt) return;
						// The widget may still be processing. Offer a status check, never a second payment.
						report('check_status', 'Si Wompi no responde, consulta el estado del pedido. Si ya autorizaste el pago, espera la confirmación de tu banco.', true);
					}, 20000);
				}
			}
		} catch (error) {
			if (settled) return;
			settled = true;
			report('open_error', 'No pudimos abrir Wompi. Puedes reintentar con este mismo pedido.', false);
		}
	}

	function appendReturnParams(url, transaction) {
		try {
			var target = new URL(url, window.location.href);
			target.searchParams.set('bsc_wompi_return', '1');

			if (transaction.id) {
				target.searchParams.set('bsc_wompi_transaction_id', transaction.id);
			}

			if (transaction.status) {
				target.searchParams.set('bsc_wompi_status', transaction.status);
			}

			return target.toString();
		} catch (error) {
			return url;
		}
	}

	function boot() {
		buttons = document.querySelectorAll('[data-bsc-wompi-open]');
		status = document.getElementById('bsc-wompi-status');
		webCheckout = document.getElementById('bsc-wompi-web');
		if (webCheckout) {
			webCheckout.querySelector('button').addEventListener('click', continueOnWompi);
			window.addEventListener('pageshow', function (event) {
				if (event.persisted && started && data.statusUrl) {
					report('check_status', 'Consulta el estado de tu pedido antes de volver a pagar.', true);
				}
			});
		}
		buttons.forEach(function (button) {
			button.addEventListener('click', function (event) {
				event.preventDefault();
				if (offerStatus) {
					window.location.href = data.statusUrl;
					return;
				}
				requestCheckout();
			});
		});

		if (data.control && data.control.retry) {
			status.textContent = 'Tu pedido está guardado. Si no autorizaste ningún cobro ni ves un débito, puedes continuar con el mismo pedido.';
			buttons.forEach(function (b) { b.textContent = 'Continuar con mi pedido'; });
			return;
		}
		requestCheckout();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot, { once: true });
	} else {
		boot();
	}
}());
JS;
}

/** Confirm an authenticated order return using the private API, with durable recovery. */
function bsc_maybe_complete_wompi_return(): void {
	if ( is_admin() ) {
		return;
	}

	$order_id       = absint( get_query_var( 'order-received' ) );
	$transaction_id = bsc_get_wompi_return_query_value( array( 'bsc_wompi_transaction_id', 'id', 'transaction_id' ) );
	$order_key      = bsc_get_wompi_return_query_value( array( 'key' ) );

	$check_status = '1' === bsc_get_wompi_return_query_value( array( 'bsc_wompi_check' ) );
	if ( ! $order_id || ! $order_key || ( ! $check_status && ! bsc_wompi_valid_transaction_id( $transaction_id ) ) ) {
		return;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order || 'wompi' !== $order->get_payment_method() ) {
		return;
	}

	if ( ! hash_equals( $order->get_order_key(), $order_key ) ) {
		return;
	}
	$pending_id = (string) $order->get_meta( '_bsc_wompi_pending_id', true );
	if ( $check_status ) {
		// Only a previously verified transaction can be checked from the order status link.
		if ( ! bsc_wompi_waiting_for_bank( $order ) ) {
			return;
		}
		$transaction_id = $pending_id;
	}

	// The return is a fallback. Neither the URL status nor an admin status verifies a payment.
	try {
		$transaction = bsc_get_wompi_transaction_for_return( $transaction_id );
		if ( ! $transaction ) {
			bsc_wompi_schedule_reconciliation( $transaction_id, $order_id );
			bsc_wompi_count_unknown_return();
			bsc_wompi_log(
				'warning',
				'return_api_unavailable',
				array(
					'order_id'       => $order_id,
					'transaction_id' => $transaction_id,
				)
			);
			return;
		}
		if ( ! bsc_wompi_transaction_matches_order( $transaction, $order, false ) ) {
			bsc_wompi_log(
				'warning',
				'return_transaction_mismatch',
				array(
					'order_id'       => $order_id,
					'transaction_id' => $transaction_id,
				)
			);
			return;
		}
		if ( 'PENDING' === ( $transaction->status ?? '' ) ) {
			// Persist the verified pending transfer immediately, even before its webhook arrives.
			bsc_wompi_schedule_reconciliation( $transaction_id, $order_id );
			bsc_wompi_reconcile_transaction( $transaction, $order_key );
		} elseif ( in_array( $transaction->status ?? '', array( 'APPROVED', 'DECLINED', 'ERROR', 'VOIDED' ), true ) ) {
			// The first private lookup can already be final, before a pending marker or webhook.
			$result = bsc_wompi_reconcile_transaction( $transaction, $order_key );
			if ( is_wp_error( $result ) && 503 === bsc_wompi_error_http_status( $result ) ) {
				bsc_wompi_schedule_reconciliation( $transaction_id, $order_id );
			}
			bsc_wompi_log(
				is_wp_error( $result ) ? 'error' : 'info',
				is_wp_error( $result ) ? $result->get_error_code() : 'return_reconciled',
				array(
					'order_id'       => $order_id,
					'transaction_id' => $transaction_id,
				)
			);
		}
	} catch ( Throwable $error ) {
		bsc_wompi_schedule_reconciliation( $transaction_id, $order_id );
		bsc_wompi_count_unknown_return();
		bsc_wompi_log(
			'error',
			'return_processing_failed',
			array(
				'order_id'       => $order_id,
				'transaction_id' => $transaction_id,
			)
		);
	}
}

/** WEB-04: the customer came back, but the payment could not be verified yet. Aggregate count only. */
function bsc_wompi_count_unknown_return(): void {
	if ( function_exists( 'bsc_wompi_counts_open_failures' ) && bsc_wompi_counts_open_failures() ) {
		bsc_store_health_record_wompi_open( 'return_unknown', function_exists( 'wp_is_mobile' ) && wp_is_mobile() ? 'mobile' : 'desktop' );
	}
}

/**
 * Read the first scalar return parameter.
 *
 * @param array $keys Accepted query parameter names.
 * @return string
 */
function bsc_get_wompi_return_query_value( array $keys ): string {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Wompi cannot send a WP nonce; the caller verifies the order key and authoritative API data.
	foreach ( $keys as $key ) {
		if ( empty( $_GET[ $key ] ) || is_array( $_GET[ $key ] ) ) {
			continue;
		}

		return sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) );
	}

	return '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
}

/**
 * Fetch a matching transaction with private-key authentication.
 *
 * @param string $transaction_id Transaction to query.
 * @return object|null
 */
function bsc_get_wompi_transaction_for_return( string $transaction_id ): ?object {
	if ( ! bsc_wompi_valid_transaction_id( $transaction_id ) || ! class_exists( 'Wompi_Portal_Pagos_API' ) ) {
		return null;
	}

	$response = Wompi_Portal_Pagos_API::instance()->request(
		'GET',
		'/transactions/' . rawurlencode( $transaction_id ),
		null,
		true
	);

	if ( ! is_object( $response ) || empty( $response->data ) || ! is_object( $response->data ) || ( $response->data->id ?? null ) !== $transaction_id ) {
		return null;
	}

	return $response->data;
}

/**
 * Check exact reference, amount and currency against an order.
 *
 * @param object|null $transaction Authoritative API transaction.
 * @param WC_Order    $order Expected order.
 * @param bool        $require_approved Whether a final approval is required.
 * @return bool
 */
function bsc_wompi_transaction_matches_order( ?object $transaction, WC_Order $order, bool $require_approved = true ): bool {
	if ( ! $transaction || ( isset( $transaction->payment_link_id ) && '' !== $transaction->payment_link_id ) ) {
		return false;
	}

	if ( $require_approved && ( $transaction->status ?? '' ) !== 'APPROVED' ) {
		return false;
	}

	if ( ! is_scalar( $transaction->reference ?? null ) || (string) $transaction->reference !== (string) $order->get_id() ) {
		return false;
	}

	$expected_amount = max( 0, (int) round( (float) $order->get_total() * 100 ) );
	if ( ! is_numeric( $transaction->amount_in_cents ?? null ) || (float) $transaction->amount_in_cents !== (float) $expected_amount ) {
		return false;
	}

	$currency = $transaction->currency ?? '';
	if ( $currency !== $order->get_currency() ) {
		return false;
	}

	return true;
}

/**
 * Persist the transaction ID before payment hooks, including missing billing fields.
 *
 * @param WC_Order $order Target order.
 * @param object   $transaction Verified API transaction.
 * @return bool
 */
function bsc_update_order_from_wompi_transaction( WC_Order $order, object $transaction ): bool {
	$order->set_transaction_id( (string) ( $transaction->id ?? '' ) );

	if ( empty( $order->get_billing_email() ) && ! empty( $transaction->customer_email ) ) {
		$order->set_billing_email( sanitize_email( (string) $transaction->customer_email ) );
	}

	if (
		empty( $order->get_billing_first_name() )
		&& ! empty( $transaction->customer_data )
		&& is_object( $transaction->customer_data )
		&& ! empty( $transaction->customer_data->full_name )
	) {
		$order->set_billing_first_name( sanitize_text_field( (string) $transaction->customer_data->full_name ) );
	}

	if (
		empty( $order->get_billing_phone() )
		&& ! empty( $transaction->customer_data )
		&& is_object( $transaction->customer_data )
		&& ! empty( $transaction->customer_data->phone_number )
	) {
		$order->set_billing_phone( sanitize_text_field( (string) $transaction->customer_data->phone_number ) );
	}

	if ( class_exists( 'Wompi_Portal_Pagos_Main' ) && ! empty( $transaction->payment_method_type ) ) {
		$order->update_meta_data(
			Wompi_Portal_Pagos_Main::FIELD_PAYMENT_METHOD_TYPE,
			sanitize_text_field( (string) $transaction->payment_method_type )
		);
	}

	return (bool) $order->save();
}
