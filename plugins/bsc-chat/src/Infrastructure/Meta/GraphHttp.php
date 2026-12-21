<?php
/**
 * Cliente HTTP de producción para la Graph API de Meta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Único punto del módulo que puede salir a `graph.facebook.com` o `graph.instagram.com`.
 *
 * Es el cliente que el `Transport` recibe como `request` cuando el módulo está supervisado, la bandera de Meta está encendida y
 * están configuradas la cuenta, la versión y las claves. En simulación y en las pruebas nunca se construye con la función real:
 * se le inyecta un `$post` falso y no hay red. El token viaja solo en la cabecera `Authorization`, nunca en la URL ni en los
 * mensajes de error.
 */
final class GraphHttp {
	/** Respuesta más grande que se lee. Las de Graph para un envío miden cientos de bytes. */
	private const MAX_BODY = 65536;

	/** Segundos antes de dar la petición por incierta. */
	private const TIMEOUT = 10;

	/**
	 * Función de envío de WordPress o su sustituto de prueba.
	 *
	 * @var Closure(string,array<string,mixed>):mixed
	 */
	private Closure $post;

	/**
	 * Recibe, opcionalmente, un sustituto de `wp_remote_post`.
	 *
	 * @param callable|null $post Sustituto de prueba. Sin él se usa `wp_remote_post` de WordPress.
	 * @phpstan-param null|callable(string,array<string,mixed>):mixed $post
	 */
	public function __construct( ?callable $post = null ) {
		$this->post = null === $post
			? static function ( string $url, array $args ): mixed {
				if ( ! function_exists( 'wp_remote_post' ) ) {
					throw new RuntimeException( 'http_unavailable' );
				}
				return wp_remote_post( $url, $args );
			}
			: Closure::fromCallable( $post );
	}

	/**
	 * Envía el comando y devuelve estado y cuerpo decodificado.
	 *
	 * Una excepción significa «no sé si llegó» (red caída, tiempo agotado, respuesta ilegible): el `Transport` la trata como
	 * incierta y no repite sin conciliar.
	 *
	 * @param string              $url URL completa de un `/messages` de Graph.
	 * @param string              $token Token de acceso del servidor.
	 * @param array<string,mixed> $payload Cuerpo ya validado.
	 * @return array{status:int,body:array<string,mixed>}
	 * @throws InvalidArgumentException Si la URL no es un endpoint de mensajes de Graph.
	 * @throws RuntimeException Si no hay respuesta utilizable.
	 */
	public function __invoke( string $url, #[\SensitiveParameter] string $token, array $payload ): array {
		if ( 1 !== preg_match( '#^https://graph\.(?:facebook|instagram)\.com/v[0-9]{1,2}\.[0-9]{1,2}/[0-9]{1,30}/messages$#D', $url )
			|| '' === $token || 1 === preg_match( '/[\x00-\x20\x7F]/', $token ) ) {
			throw new InvalidArgumentException( 'invalid_graph_request' );
		}
		$json = json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			throw new InvalidArgumentException( 'invalid_graph_request' );
		}
		$response = ( $this->post )(
			$url,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'        => $json,
			)
		);
		if ( ! is_array( $response ) || ! is_int( $response['response']['code'] ?? null ) || ! is_string( $response['body'] ?? null ) ) {
			throw new RuntimeException( 'graph_unreachable' );
		}
		if ( strlen( $response['body'] ) > self::MAX_BODY ) {
			throw new RuntimeException( 'graph_response_too_large' );
		}
		$status = $response['response']['code'];
		$body   = json_decode( $response['body'], true, 16 );
		// Un cuerpo ilegible con éxito aparente no demuestra nada: el Transport lo deja incierto. Con error se clasifica por estado.
		return array(
			'status' => $status,
			'body'   => is_array( $body ) ? $body : array(),
		);
	}
}
