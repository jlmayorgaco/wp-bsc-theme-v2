<?php
defined( 'ABSPATH' ) || exit;

add_action( 'wp_ajax_bsc_redeem_points', 'bsc_bp_ajax_redeem_points' );

function bsc_bp_ajax_redeem_points() {
	check_ajax_referer( 'bsc_redeem_points', 'nonce' );
	if ( function_exists( 'bsc_rate_limit' ) ) {
		bsc_rate_limit( 'bubble_points_redeem', 5, 10 * MINUTE_IN_SECONDS );
	}

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => 'Debes iniciar sesión.' ) );
	}

	// La web y el chat comparten la misma transacción, bloqueo por usuario y control de reintentos.
	$points = isset( $_POST['points'] ) && is_scalar( $_POST['points'] ) ? (string) wp_unslash( $_POST['points'] ) : '';
	$id     = isset( $_POST['request_id'] ) && is_string( $_POST['request_id'] ) ? wp_unslash( $_POST['request_id'] ) : '';
	if ( ! preg_match( '/^[1-9][0-9]*$/D', $points ) || ! wp_is_uuid( $id ) ) {
		wp_send_json_error( array( 'message' => 'Revisa los puntos y vuelve a abrir el canje.' ), 400 );
	}

	$result = bsc_bp_redeem_for_request( get_current_user_id(), (int) $points, strtolower( $id ), null, 'coupon_redeem' );
	if ( empty( $result['ok'] ) ) {
		$messages = array(
			'invalid_tier'        => 'Datos inválidos para redención.',
			'insufficient_points' => 'No tienes puntos suficientes.',
			'request_conflict'    => 'La solicitud corresponde a otro canje. Vuelve a abrir el canje.',
		);
		$error = $result['error'] ?? '';
		wp_send_json_error(
			array( 'message' => $messages[ $error ] ?? 'No se pudo completar el canje. Intenta nuevamente.' ),
			in_array( $error, array( 'invalid_tier', 'insufficient_points' ), true ) ? 200 : 409
		);
	}

	wp_send_json_success(
		array(
			'message'      => $result['replay'] ? 'Este canje ya se completó.' : 'Cupón creado correctamente.',
			'coupon_code'  => $result['coupon_code'],
			'coupon_value' => $result['coupon_value'],
			'points_used'  => $result['points_used'],
			'balance_left' => $result['balance'],
		)
	);
}

/**
 * Convert currency (COP) to Bubble Points
 * Rule: $75,000 COP = 1,000 points
 */
function currency_to_points( $currency ) {
	return floor( ( $currency * 1000 ) / 75000 );
}

/**
 * Convert Bubble Points to currency (COP)
 * Rule: 1,000 points = $75,000 COP
 */
function points_to_currency( $points ) {
	return (int) round( ( $points * 75000 ) / 1000 );
}
