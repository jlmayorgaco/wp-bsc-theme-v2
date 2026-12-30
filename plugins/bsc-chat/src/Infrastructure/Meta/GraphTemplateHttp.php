<?php
/**
 * GET restringido a la colección de plantillas de una WABA.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use Closure;
use RuntimeException;

/** Transporte de lectura. Solo se construye y ejecuta desde el comando autorizado. */
final class GraphTemplateHttp {
	private Closure $get;

	/** @param null|callable $get Sustituto de wp_remote_get para pruebas. */
	public function __construct( ?callable $get = null ) {
		$this->get = null === $get ? static function ( string $url, array $args ): mixed {
			if ( ! function_exists( 'wp_remote_get' ) ) {
				throw new RuntimeException( 'graph_http_unavailable' );
			}
			return wp_remote_get( $url, $args );
		} : Closure::fromCallable( $get );
	}

	/** @return array{status:int,body:array<string,mixed>} */
	public function __invoke( string $url, #[\SensitiveParameter] string $token ): array {
		if ( 1 !== preg_match( '#^https://graph\.facebook\.com/v[0-9]{1,2}\.[0-9]{1,2}/[0-9]{1,30}/message_templates\?[A-Za-z0-9%&=_+.\-]+$#D', $url )
			|| '' === $token || 1 === preg_match( '/[\x00-\x20\x7F]/', $token ) ) {
			throw new RuntimeException( 'invalid_graph_read' );
		}
		$response = ( $this->get )( $url, array(
			'timeout' => 10, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 262145,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ),
		) );
		if ( ! is_array( $response ) || ! is_int( $response['response']['code'] ?? null )
			|| ! is_string( $response['body'] ?? null ) || strlen( $response['body'] ) > 262144 ) {
			throw new RuntimeException( 'graph_read_unavailable' );
		}
		$body = json_decode( $response['body'], true, 24 );
		if ( ! is_array( $body ) ) {
			throw new RuntimeException( 'graph_read_invalid' );
		}
		return array( 'status' => $response['response']['code'], 'body' => $body );
	}
}
