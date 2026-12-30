<?php
/**
 * OPS-01: el checkout no espera a Wompi para saber qué monedas acepta.
 *
 * La pasarela consulta `GET /v1/merchants/{llave pública}` en cada carga del checkout y, si Wompi
 * tarda o falla, oculta el pago. Aquí esa lectura se atiende desde un caché de 12 horas. Sin caché
 * se responde COP (la moneda de la tienda) y la lectura real se hace en segundo plano. Nunca
 * se toca el cobro, la firma ni las transacciones.
 *
 * Interruptor: opción `bsc_wompi_merchant_cache_enabled` (1 por defecto).
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

const BSC_WOMPI_MERCHANT_HOOK = 'bsc_wompi_refresh_merchant';

add_filter( 'pre_http_request', 'bsc_wompi_merchant_cache_serve', 5, 3 );
add_action( BSC_WOMPI_MERCHANT_HOOK, 'bsc_wompi_merchant_cache_refresh', 10, 1 );

function bsc_wompi_merchant_cache_enabled(): bool {
	return 1 === (int) get_option( 'bsc_wompi_merchant_cache_enabled', 1 );
}

/** Solo la lectura GET de datos del comercio en los dos dominios oficiales de Wompi. */
function bsc_wompi_is_merchant_lookup( string $url, array $args ): bool {
	if ( 'GET' !== strtoupper( (string) ( $args['method'] ?? 'GET' ) ) ) {
		return false;
	}
	$parts = wp_parse_url( $url );
	return is_array( $parts )
		&& in_array( $parts['host'] ?? '', array( 'production.wompi.co', 'sandbox.wompi.co' ), true )
		&& 1 === preg_match( '#^/v1/merchants/[A-Za-z0-9_]+$#', (string) ( $parts['path'] ?? '' ) );
}

function bsc_wompi_merchant_cache_key( string $url ): string {
	return 'bsc_wompi_merchant_' . md5( $url );
}

function bsc_wompi_merchant_cache_serve( $pre, $args, $url ) {
	if ( false !== $pre || ! is_array( $args ) || ! empty( $GLOBALS['bsc_wompi_merchant_bypass'] ) || ! bsc_wompi_merchant_cache_enabled() || ! bsc_wompi_is_merchant_lookup( (string) $url, $args ) ) {
		return $pre;
	}
	$currencies = get_transient( bsc_wompi_merchant_cache_key( (string) $url ) );
	if ( ! is_array( $currencies ) || ! $currencies ) {
		$currencies = array( 'COP' );
		if ( ! wp_next_scheduled( BSC_WOMPI_MERCHANT_HOOK, array( (string) $url ) ) ) {
			wp_schedule_single_event( time() + 5, BSC_WOMPI_MERCHANT_HOOK, array( (string) $url ) );
		}
	}
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'data' => array( 'accepted_currencies' => array_values( $currencies ) ) ) ),
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
		'filename' => null,
	);
}

/** Lectura real, fuera del checkout. Solo guarda una respuesta válida. */
function bsc_wompi_merchant_cache_refresh( $url = '' ): void {
	$url = is_string( $url ) ? $url : '';
	if ( '' === $url || ! bsc_wompi_is_merchant_lookup( $url, array( 'method' => 'GET' ) ) ) {
		return;
	}
	$GLOBALS['bsc_wompi_merchant_bypass'] = true;
	try {
		$response = wp_safe_remote_get( $url, array( 'timeout' => 10 ) );
	} finally {
		unset( $GLOBALS['bsc_wompi_merchant_bypass'] );
	}
	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return;
	}
	$body       = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$currencies = is_array( $body['data']['accepted_currencies'] ?? null ) ? $body['data']['accepted_currencies'] : array();
	$currencies = array_values( array_filter( $currencies, static fn( $code ) => is_string( $code ) && 1 === preg_match( '/^[A-Z]{3}$/', $code ) ) );
	if ( $currencies ) {
		set_transient( bsc_wompi_merchant_cache_key( $url ), $currencies, 12 * HOUR_IN_SECONDS );
	}
}
