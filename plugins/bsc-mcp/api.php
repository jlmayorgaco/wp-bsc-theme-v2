<?php
/** HTTP boundary shared by the private API and the MCP endpoint.
 *
 * @package BSC
 */

namespace BSC\MCP;

defined( 'ABSPATH' ) || exit;

/** Authorization and HTTP transport for read-only report calls. */
final class Api {
	/** Register only the report allowlist and the MCP transport. */
	public static function register(): void {
		foreach ( array_keys( Reports::DESCRIPTIONS ) as $name ) {
			register_rest_route(
				ROUTE,
				'/' . $name,
				array(
					'methods'             => 'GET',
					'permission_callback' => array( self::class, 'authorize' ),
					'callback'            => static fn( $request ) => self::report( $name, $request ),
					'show_in_index'       => false,
				)
			);
		}
		register_rest_route(
			ROUTE,
			'/mcp',
			array(
				'methods'             => array( 'POST', 'GET' ),
				'permission_callback' => array( self::class, 'authorize' ),
				'callback'            => array( Mcp::class, 'handle' ),
				'show_in_index'       => false,
			)
		);
		add_filter( 'rest_post_dispatch', array( self::class, 'headers' ), 99, 3 );
	}

	/**
	 * Keep every report response out of shared caches, including errors.
	 *
	 * @param \WP_REST_Response $response Result to protect.
	 * @param \WP_REST_Server   $server Active REST server.
	 * @param \WP_REST_Request  $request Current request.
	 */
	public static function headers( $response, $server, $request ) {
		if ( str_starts_with( strtolower( $request->get_route() ), '/' . ROUTE . '/' ) ) {
			$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
			$response->header( 'Vary', 'Authorization, Origin' );
			if ( 401 === $response->get_status() ) {
				$response->header( 'WWW-Authenticate', 'Bearer realm="BSC MCP"' );
			}
		}
		return $response;
	}

	/**
	 * Require TLS and the dedicated desktop credential on every request.
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public static function authorize( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! is_ssl() || null !== $request->get_header( 'origin' ) ) {
			return new \WP_Error( 'bsc_forbidden', 'Acceso no permitido.', array( 'status' => 403 ) );
		}
		$hash = get_option( OPTION, '' );
		$auth = (string) $request->get_header( 'authorization' );
		if ( ! is_string( $hash ) || ! preg_match( '/^Bearer (bsc_[0-9a-f]{64})$/iD', $auth, $parts )
			|| ! hash_equals( $hash, hash( 'sha256', $parts[1] ) ) ) {
			return new \WP_Error( 'bsc_unauthorized', 'Credencial ausente o inválida.', array( 'status' => 401 ) );
		}
		if ( strlen( (string) $request->get_body() ) > 32768 ) {
			return new \WP_Error( 'bsc_too_large', 'Solicitud demasiado grande.', array( 'status' => 413 ) );
		}
		return true;
	}

	/** Count report calls only. WordPress may run permission_callback again for Allow headers. */
	private static function within_budget(): bool {
		$key   = 'bsc_mcp_budget_' . substr( get_option( OPTION, '' ), 0, 12 ) . '_' . intdiv( time(), 60 );
		$count = (int) get_transient( $key );
		if ( $count >= 60 ) {
			return false;
		}
		set_transient( $key, $count + 1, 65 );
		return true;
	}

	/**
	 * Log only the allowlisted report name and outcome.
	 *
	 * @param string $name Report key.
	 * @param array  $args Filters.
	 * @param bool   $rest Whether to parse GET parameter strings.
	 */
	public static function query( string $name, array $args, bool $rest ): array {
		$code = 200;
		try {
			if ( self::within_budget() ) {
				$result = Reports::run( $name, $args, $rest );
			} else {
				$code   = 429;
				$result = array( 'message' => 'Espera al siguiente minuto.' );
			}
		} catch ( \InvalidArgumentException $error ) {
			$code   = 400;
			$result = array( 'message' => 'Revisa los parámetros. Fechas válidas e inclusivas, máximo 93 días.' );
		} catch ( \OverflowException $error ) {
			$code   = 422;
			$result = array( 'message' => 'Más de 3000 registros. Reduce el período o revisa el tamaño del catálogo.' );
		} catch ( \Throwable $error ) {
			$code   = 503;
			$result = array( 'message' => 'Informe no disponible. Revisa WooCommerce y el tema BSC.' );
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Minimal operational audit.
		error_log( sprintf( '[bsc-mcp] %s %s %d', $rest ? 'rest' : 'mcp', isset( Reports::DESCRIPTIONS[ $name ] ) ? $name : 'unknown', $code ) );
		return array( $code, $result );
	}

	/**
	 * Process an authenticated GET.
	 *
	 * @param string           $name Report key.
	 * @param \WP_REST_Request $request Current request.
	 */
	private static function report( string $name, \WP_REST_Request $request ): \WP_REST_Response {
		$args = $request->get_query_params();
		unset( $args['rest_route'] );
		if ( '' !== (string) $request->get_body() ) {
			return new \WP_REST_Response( array( 'message' => 'Usa únicamente parámetros de consulta.' ), 400 );
		}
		list( $code, $data ) = self::query( $name, $args, true );
		return new \WP_REST_Response( $data, $code );
	}
}
