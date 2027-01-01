<?php
/**
 * BSC-14: reanudar un pedido pendiente ya creado, sin duplicarlo ni iniciar cobros.
 *
 * Apagado de fábrica (`bsc_order_resume_enabled` = `no`). No envía correos ni mensajes: solo
 * emite un enlace cuando alguien lo pide y lo valida al abrirlo. Si todo sigue igual, lleva a la
 * página de pago que WooCommerce ya tiene para ese mismo pedido; la persona decide si paga.
 *
 * Reversión: poner la opción en `no` deja sin efecto todos los enlaces.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

function bsc_order_resume_enabled(): bool {
	return 'yes' === get_option( 'bsc_order_resume_enabled', 'no' );
}

/** El contrato y la cotización están aislados: se cargan solo cuando se usan. */
function bsc_order_resume_load(): void {
	require_once __DIR__ . '/recovery-order-claim.php';
	require_once __DIR__ . '/recovery-quote.php';
}

/**
 * Enlace privado y caducable para un pedido elegible; vacío si no lo es.
 *
 * Exige cuenta, permiso vigente, estado pendiente y precio, existencias y total sin cambios.
 */
function bsc_order_resume_link( WC_Order $order, int $ttl = 3600, ?callable $resolve_total = null, ?int $now = null ): string {
	if ( ! bsc_order_resume_enabled() ) {
		return '';
	}
	bsc_order_resume_load();
	$quote = bsc_order_recovery_current_quote( $order, $resolve_total ?? 'bsc_order_recovery_readonly_totals' );
	$claim = bsc_order_recovery_issue_claim( $order, bsc_order_recovery_current_email_consent( $order ), $quote, $now ?? time(), $ttl );

	return '' === $claim ? '' : add_query_arg( array( 'bsc_resume_order' => $claim ), wc_get_account_endpoint_url( 'orders' ) );
}

/** Anula todos los enlaces emitidos para un pedido. */
function bsc_order_resume_revoke( WC_Order $order ): void {
	$order->update_meta_data( '_bsc_resume_epoch', bin2hex( random_bytes( 8 ) ) );
	$order->save_meta_data();
}

/**
 * Decide si un enlace puede abrirse ahora. Lee el pedido antes y después de consultar la pasarela:
 * un pago que llega mientras tanto lo bloquea. No escribe nada.
 *
 * @param callable|null $status Estado en la pasarela, `fn( WC_Order ): string`.
 * @param callable|null $resolve_total Total vigente, ver bsc_order_recovery_current_quote().
 * @return array{ok:bool,reason:string,order_id:int,url:string}
 */
function bsc_order_resume_check( string $claim, int $viewer_id, ?callable $status = null, ?callable $resolve_total = null, ?int $now = null ): array {
	$block = static fn( string $reason ): array => array( 'ok' => false, 'reason' => $reason, 'order_id' => 0, 'url' => '' );
	if ( ! bsc_order_resume_enabled() ) {
		return $block( 'disabled' );
	}
	if ( $viewer_id < 1 || ! function_exists( 'wc_get_order' )
		|| ! preg_match( '/^v1\.([1-9][0-9]{0,18})\.[1-9][0-9]{0,18}\.[1-9][0-9]{0,18}\.[a-f0-9]{64}$/D', $claim, $matches ) ) {
		return $block( 'invalid_link' );
	}
	bsc_order_resume_load();
	$order_id      = (int) $matches[1];
	$status        = $status ?? 'bsc_order_recovery_wompi_status';
	$resolve_total = $resolve_total ?? 'bsc_order_recovery_readonly_totals';
	$now           = $now ?? time();

	$inspect = static function () use ( $claim, $order_id, $viewer_id, $resolve_total, $now ): array {
		$order = wc_get_order( $order_id );
		// A quien no es titular no se le revela nada sobre el pedido.
		if ( ! $order instanceof WC_Order || (int) $order->get_customer_id() !== $viewer_id ) {
			return array( null, 'invalid_link' );
		}
		$consent = bsc_order_recovery_current_email_consent( $order );
		$quote   = bsc_order_recovery_current_quote( $order, $resolve_total );
		if ( ! bsc_order_recovery_verify_claim( $claim, $order, $viewer_id, $consent, $quote, $now ) ) {
			$reason = bsc_order_recovery_eligibility( $order, $consent, $quote );
			return array( null, '' === $reason ? 'invalid_link' : $reason );
		}
		if ( function_exists( 'bsc_wompi_held' ) && bsc_wompi_held( $order ) ) {
			return array( null, 'payment_uncertain' );
		}
		return array( $order, '' );
	};

	try {
		list( $order, $reason ) = $inspect();
		if ( ! $order ) {
			return $block( $reason );
		}
		$gateway = (string) $status( $order );
		if ( ! in_array( $gateway, array( 'none', 'final_failed' ), true ) ) {
			$reasons = array( 'approved' => 'payment_approved', 'pending' => 'payment_uncertain' );
			return $block( $reasons[ $gateway ] ?? 'wompi_unavailable' );
		}
		list( $fresh, $reason ) = $inspect();
		if ( ! $fresh ) {
			return $block( $reason );
		}
		return array( 'ok' => true, 'reason' => 'eligible', 'order_id' => $order_id, 'url' => (string) $fresh->get_checkout_payment_url() );
	} catch ( Throwable $error ) {
		return $block( 'state_unavailable' );
	}
}

/** Valida, deja rastro agregado y marca el pedido una vez para medir los pagos recuperados. */
function bsc_order_resume_open( string $claim, int $viewer_id, ?callable $status = null, ?callable $resolve_total = null, ?int $now = null ): array {
	$result = bsc_order_resume_check( $claim, $viewer_id, $status, $resolve_total, $now );
	if ( 'disabled' === $result['reason'] ) {
		return $result;
	}
	try {
		if ( ! $result['ok'] ) {
			bsc_order_resume_count( 'order_resume_blocked' );
			bsc_order_resume_count( 'order_resume_blocked_' . $result['reason'] );
			return $result;
		}
		bsc_order_resume_count( 'order_resume_opened' );
		BSC_DB_Lock::run( 'order-resume:' . $result['order_id'], static function () use ( $result ): void {
			$order = wc_get_order( $result['order_id'] );
			if ( $order instanceof WC_Order && '' === (string) $order->get_meta( '_bsc_resume_opened_at', true ) ) {
				$order->update_meta_data( '_bsc_resume_opened_at', (string) time() );
				$order->save_meta_data();
				bsc_order_resume_count( 'order_resume_unique' );
			}
		} );
	} catch ( Throwable $error ) {
		unset( $error ); // La medición nunca impide pagar.
	}
	return $result;
}

function bsc_order_resume_count( string $counter ): void {
	if ( function_exists( 'bsc_metrics_record_counter' ) ) {
		bsc_metrics_record_counter( $counter );
	}
}

/** Un pago verificado de un pedido reanudado cuenta una sola vez, aunque lleguen varios avisos. */
function bsc_order_resume_note_paid( $order_id ): void {
	try {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
		if ( ! $order instanceof WC_Order || '' === (string) $order->get_meta( '_bsc_resume_opened_at', true )
			|| ! function_exists( 'bsc_analytics_order_is_paid' ) || ! bsc_analytics_order_is_paid( $order ) ) {
			return;
		}
		BSC_DB_Lock::run( 'order-resume:' . (int) $order_id, static function () use ( $order_id ): void {
			$fresh = wc_get_order( (int) $order_id );
			if ( $fresh instanceof WC_Order && '' === (string) $fresh->get_meta( '_bsc_resume_paid_counted', true ) ) {
				$fresh->update_meta_data( '_bsc_resume_paid_counted', '1' );
				$fresh->save_meta_data();
				bsc_order_resume_count( 'order_resume_paid' );
			}
		} );
	} catch ( Throwable $error ) {
		unset( $error ); // Nunca interrumpe el pago ni la conciliación.
	}
}
add_action( 'woocommerce_payment_complete', 'bsc_order_resume_note_paid', 27 );
add_action( 'bsc_wompi_payment_verified', 'bsc_order_resume_note_paid', 27 );
add_action( 'woocommerce_order_status_changed', 'bsc_order_resume_note_paid', 97 );

/** Una baja anula los enlaces de los pedidos pendientes de esa cuenta, aunque luego vuelva a dar permiso. */
function bsc_order_resume_on_withdrawn( $identity ): void {
	$user_id = is_array( $identity ) ? (int) ( $identity['user_id'] ?? 0 ) : 0;
	if ( $user_id < 1 || ! bsc_order_resume_enabled() || ! function_exists( 'wc_get_orders' ) ) {
		return;
	}
	try {
		foreach ( (array) wc_get_orders( array( 'customer_id' => $user_id, 'status' => array( 'pending' ), 'limit' => 20 ) ) as $order ) {
			if ( $order instanceof WC_Order ) {
				bsc_order_resume_revoke( $order );
			}
		}
	} catch ( Throwable $error ) {
		unset( $error ); // El permiso se vuelve a comprobar al abrir cualquier enlace.
	}
}
add_action( 'bsc_contact_withdrawn', 'bsc_order_resume_on_withdrawn', 10, 1 );

/** Siempre redirige antes de pintar la página: el enlace no llega a analítica ni queda en caché. */
function bsc_order_resume_route(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Enlace privado firmado.
	if ( ! isset( $_GET['bsc_resume_order'] ) || ! function_exists( 'wc_get_account_endpoint_url' ) ) {
		return;
	}
	$claim = is_string( $_GET['bsc_resume_order'] ) ? sanitize_text_field( wp_unslash( $_GET['bsc_resume_order'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	nocache_headers();
	if ( ! headers_sent() ) {
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow', true );
	}

	$viewer = get_current_user_id();
	$result = bsc_order_resume_open( $claim, $viewer );
	if ( $result['ok'] ) {
		wp_safe_redirect( $result['url'], 303 );
		exit;
	}
	if ( function_exists( 'wc_add_notice' ) ) {
		wc_add_notice(
			$viewer > 0
				? 'No pudimos abrir ese enlace. Revisa el estado de tu pedido aquí. Si ves un débito, no repitas el pago y contáctanos.'
				: 'Inicia sesión y abre Pedidos para revisar tu compra.',
			'notice'
		);
	}
	wp_safe_redirect( wc_get_account_endpoint_url( 'orders' ), 303 );
	exit;
}
add_action( 'template_redirect', 'bsc_order_resume_route', 5 );
