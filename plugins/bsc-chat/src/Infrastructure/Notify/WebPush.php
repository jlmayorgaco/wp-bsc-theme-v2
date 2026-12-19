<?php
/**
 * Web Push hacia los navegadores del equipo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Notify;

use BSC\Chat\Application\OperationRejected;
use Closure;
use Throwable;

/**
 * Valida la carga y las suscripciones y delega la firma y el envío HTTP en un transporte
 * inyectado. Las claves VAPID viven en la configuración del servidor, nunca aquí.
 */
final readonly class WebPush {
	/** Vida máxima del mensaje en el servicio de push, en segundos. */
	public const TTL = 900;

	/** Hosts exactos de servicios push (FCM, Mozilla, Apple). */
	private const HOSTS = array( 'fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com' );

	/** Dominios cuyos subdominios son servicios push (Windows). */
	private const SUFFIXES = array( 'notify.windows.com' );

	private const KEYS = array( 'channel', 'reason', 'title', 'body', 'tag' );

	/**
	 * Recibe las suscripciones y el transporte.
	 *
	 * @param Closure $subscriptions (usuario) => list<string> con los endpoints de la persona.
	 * @param Closure $transport (endpoint, json, ttl) => int con el estado HTTP; firma con la clave del servidor.
	 * @param Closure $expire (usuario, endpoint) => void; retira una suscripción vencida.
	 */
	public function __construct( private Closure $subscriptions, private Closure $transport, private Closure $expire ) {}

	/**
	 * Envía el aviso a todos los dispositivos de la persona.
	 *
	 * @param int                  $user Persona del equipo.
	 * @param array<string,string> $payload Exactamente channel, reason, title, body y tag.
	 * @return bool Verdadero si al menos un dispositivo lo aceptó.
	 * @throws OperationRejected Si la carga trae campos no previstos.
	 */
	public function send( int $user, array $payload ): bool {
		if ( count( $payload ) !== count( self::KEYS ) || array_diff( self::KEYS, array_keys( $payload ) ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		foreach ( $payload as $value ) {
			if ( ! is_string( $value ) || strlen( $value ) > 200 ) {
				throw new OperationRejected( 'invalid_request' );
			}
		}
		$json = json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		try {
			$endpoints = ( $this->subscriptions )( $user );
		} catch ( Throwable ) {
			return false;
		}
		$accepted = false;
		foreach ( is_array( $endpoints ) ? $endpoints : array() as $endpoint ) {
			if ( ! self::allowed( $endpoint ) ) {
				continue;
			}
			try {
				$status = ( $this->transport )( $endpoint, $json, self::TTL );
				if ( 404 === $status || 410 === $status ) {
					( $this->expire )( $user, $endpoint );
				} elseif ( $status >= 200 && $status < 300 ) {
					$accepted = true;
				}
			} catch ( Throwable ) {
				continue;
			}
		}
		return $accepted;
	}

	/**
	 * Admite solo https hacia un servicio de push conocido: sin credenciales, sin IP literal
	 * y con puerto ausente o 443. Evita que una suscripción alcance la red interna.
	 *
	 * @param mixed $endpoint Dirección guardada por la suscripción.
	 */
	private static function allowed( mixed $endpoint ): bool {
		if ( ! is_string( $endpoint ) || strlen( $endpoint ) > 1000 || 1 === preg_match( '/[\x00-\x20\x7F\\\\]/', $endpoint ) ) {
			return false;
		}
		$parts = parse_url( $endpoint );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ! isset( $parts['host'] ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) && 443 !== $parts['port'] ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		if ( false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) || str_starts_with( $host, '[' ) ) {
			return false;
		}
		foreach ( self::HOSTS as $allowed ) {
			if ( $host === $allowed ) {
				return true;
			}
		}
		foreach ( self::SUFFIXES as $suffix ) {
			if ( str_ends_with( $host, '.' . $suffix ) && strlen( $host ) > strlen( $suffix ) + 1 ) {
				return true;
			}
		}
		return false;
	}
}
