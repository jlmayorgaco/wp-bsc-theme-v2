<?php
/**
 * BSC-16: tiempo, errores y pagos por inicio de checkout, solo como cifras agregadas.
 *
 * Apagado de fábrica (`bsc_checkout_measurement_enabled` = `no`). Solo cuenta a quien dio permiso de
 * analítica. No guarda valores escritos, correos ni identificadores: sumas diarias y, en el pedido,
 * la hora de inicio y si la persona entró como invitada o con cuenta.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

function bsc_checkout_measurement_enabled(): bool {
	return 'yes' === get_option( 'bsc_checkout_measurement_enabled', 'no' );
}

function bsc_checkout_measurement_allowed(): bool {
	return bsc_checkout_measurement_enabled() && function_exists( 'bsc_metrics_record_counter' )
		&& function_exists( 'bsc_metrics_activity_allowed' ) && bsc_metrics_activity_allowed();
}

/** Códigos que se cuentan por separado; cualquier otro cae en `other`. Nunca se guarda el mensaje. */
function bsc_checkout_measurement_error_codes(): array {
	$codes = array( 'shipping', 'payment', 'terms', 'other' );
	foreach ( array( 'first_name', 'last_name', 'cedula', 'email', 'phone', 'state', 'city', 'address_1' ) as $field ) {
		$codes[] = 'billing_' . $field;
	}
	foreach ( array( 'first_name', 'last_name', 'state', 'city', 'address_1' ) as $field ) {
		$codes[] = 'shipping_' . $field;
	}
	return $codes;
}

/** `billing_phone_required` y `billing_phone_validation` cuentan como `billing_phone`. */
function bsc_checkout_measurement_error_code( string $code ): string {
	$code = (string) preg_replace( '/_(?:required|validation)$/', '', $code );
	return in_array( $code, bsc_checkout_measurement_error_codes(), true ) ? $code : 'other';
}

function bsc_checkout_measurement_time_bucket( int $seconds ): string {
	if ( $seconds < 120 ) {
		return 'under_2m';
	}
	if ( $seconds < 300 ) {
		return '2m_5m';
	}
	if ( $seconds < 900 ) {
		return '5m_15m';
	}
	return $seconds < 1800 ? '15m_30m' : 'over_30m';
}

/** Un inicio por sesión de WooCommerce hasta que exista un pedido. */
function bsc_checkout_measurement_start(): void {
	if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' )
		|| ! bsc_checkout_measurement_allowed() || ( function_exists( 'bsc_metrics_is_probable_bot' ) && bsc_metrics_is_probable_bot() )
		|| ! WC()->session || ! WC()->cart || WC()->cart->is_empty() || WC()->session->get( 'bsc_checkout_started' ) ) {
		return;
	}
	$buyer = get_current_user_id() > 0 ? 'account' : 'guest';
	WC()->session->set( 'bsc_checkout_started', array( time(), $buyer ) );
	bsc_metrics_record_counter( 'checkout_start_' . $buyer );
}
add_action( 'wp', 'bsc_checkout_measurement_start', 33 );

function bsc_checkout_measurement_errors( $data, $errors ): void {
	if ( ! $errors instanceof WP_Error || ! $errors->has_errors() || ! bsc_checkout_measurement_allowed() ) {
		return;
	}
	$seen = array();
	foreach ( $errors->get_error_codes() as $code ) {
		$seen[ bsc_checkout_measurement_error_code( (string) $code ) ] = true;
	}
	foreach ( array_keys( $seen ) as $code ) {
		bsc_metrics_record_counter( 'checkout_error_' . $code );
	}
}
add_action( 'woocommerce_after_checkout_validation', 'bsc_checkout_measurement_errors', 99, 2 );

/** Liga el inicio al pedido; no cuenta pedidos cuyo inicio no se vio. */
function bsc_checkout_measurement_order( $order_id ): void {
	try {
		if ( ! bsc_checkout_measurement_allowed() || ! WC()->session ) {
			return;
		}
		$start = WC()->session->get( 'bsc_checkout_started' );
		$order = wc_get_order( (int) $order_id );
		if ( ! is_array( $start ) || ! $order instanceof WC_Order || '' !== (string) $order->get_meta( '_bsc_checkout_started_at', true ) ) {
			return;
		}
		$buyer = 'account' === ( $start[1] ?? '' ) ? 'account' : 'guest';
		$order->update_meta_data( '_bsc_checkout_started_at', (string) (int) ( $start[0] ?? 0 ) );
		$order->update_meta_data( '_bsc_checkout_buyer', $buyer );
		$order->save_meta_data();
		WC()->session->set( 'bsc_checkout_started', null );
		bsc_metrics_record_counter( 'checkout_order_' . $buyer );
	} catch ( Throwable $error ) {
		unset( $error ); // La medición nunca interrumpe la compra.
	}
}
add_action( 'woocommerce_checkout_order_processed', 'bsc_checkout_measurement_order', 35 );

/** Pago verificado: una vez por pedido. El permiso se pidió al iniciar; el aviso puede llegar sin navegador. */
function bsc_checkout_measurement_paid( $order_id ): void {
	try {
		if ( ! bsc_checkout_measurement_enabled() || ! function_exists( 'bsc_metrics_record_counter' ) ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || '' === (string) $order->get_meta( '_bsc_checkout_started_at', true )
			|| ! bsc_analytics_order_is_paid( $order ) ) {
			return;
		}
		BSC_DB_Lock::run( 'checkout-measure:' . (int) $order_id, static function () use ( $order_id ): void {
			$fresh = wc_get_order( (int) $order_id );
			if ( ! $fresh instanceof WC_Order || '' !== (string) $fresh->get_meta( '_bsc_checkout_paid_counted', true ) ) {
				return;
			}
			$paid    = $fresh->get_date_paid();
			$started = (int) $fresh->get_meta( '_bsc_checkout_started_at', true );
			$buyer   = 'account' === $fresh->get_meta( '_bsc_checkout_buyer', true ) ? 'account' : 'guest';
			$fresh->update_meta_data( '_bsc_checkout_paid_counted', '1' );
			$fresh->save_meta_data();
			bsc_metrics_record_counter( 'checkout_paid_' . $buyer );
			if ( $paid && $started > 0 ) {
				bsc_metrics_record_counter( 'checkout_time_' . bsc_checkout_measurement_time_bucket( max( 0, $paid->getTimestamp() - $started ) ) );
			}
		} );
	} catch ( Throwable $error ) {
		unset( $error ); // Nunca interrumpe el pago.
	}
}
add_action( 'woocommerce_payment_complete', 'bsc_checkout_measurement_paid', 28 );
add_action( 'bsc_wompi_payment_verified', 'bsc_checkout_measurement_paid', 28 );
add_action( 'woocommerce_order_status_changed', 'bsc_checkout_measurement_paid', 98 );

/**
 * Sumas del periodo. La proporción mezcla fechas: un pago cuenta el día en que llega.
 *
 * @param array $days `days` del almacén de métricas.
 * @return array{starts:array<string,int>,orders:array<string,int>,paid:array<string,int>,paid_per_start:array<string,?float>,errors:array<string,int>,time_to_paid:array<string,int>}
 */
function bsc_checkout_measurement_report( array $days, string $from, string $to ): array {
	$sum = static function ( string $key ) use ( $days, $from, $to ): int {
		$total = 0;
		foreach ( $days as $date => $counters ) {
			if ( (string) $date >= $from && (string) $date <= $to ) {
				$total += (int) ( $counters[ $key ] ?? 0 );
			}
		}
		return $total;
	};
	$report = array( 'starts' => array(), 'orders' => array(), 'paid' => array(), 'paid_per_start' => array(), 'errors' => array(), 'time_to_paid' => array() );
	foreach ( array( 'guest', 'account' ) as $buyer ) {
		$report['starts'][ $buyer ]         = $sum( 'checkout_start_' . $buyer );
		$report['orders'][ $buyer ]         = $sum( 'checkout_order_' . $buyer );
		$report['paid'][ $buyer ]           = $sum( 'checkout_paid_' . $buyer );
		$report['paid_per_start'][ $buyer ] = $report['starts'][ $buyer ] > 0
			? round( 100 * $report['paid'][ $buyer ] / $report['starts'][ $buyer ], 1 ) : null;
	}
	foreach ( bsc_checkout_measurement_error_codes() as $code ) {
		$report['errors'][ $code ] = $sum( 'checkout_error_' . $code );
	}
	foreach ( array( 'under_2m', '2m_5m', '5m_15m', '15m_30m', 'over_30m' ) as $bucket ) {
		$report['time_to_paid'][ $bucket ] = $sum( 'checkout_time_' . $bucket );
	}
	return $report;
}
