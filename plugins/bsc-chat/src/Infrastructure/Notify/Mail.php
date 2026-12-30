<?php
/**
 * Correo de avisos al equipo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Notify;

use Closure;
use Throwable;

/** Resuelve la dirección de la persona del equipo y delega el envío en un transporte inyectado. */
final readonly class Mail {
	/**
	 * Recibe la resolución de direcciones y el transporte (en WordPress, wp_mail).
	 *
	 * @param Closure $address (usuario) => dirección o nulo.
	 * @param Closure $deliver (destino, asunto, cuerpo) => bool.
	 */
	public function __construct( private Closure $address, private Closure $deliver ) {}

	/**
	 * Envía un correo al equipo; nunca lanza.
	 *
	 * @param int    $user Persona del equipo.
	 * @param string $subject Asunto de una sola línea.
	 * @param string $body Cuerpo en texto plano.
	 */
	public function send( int $user, string $subject, string $body ): bool {
		if ( '' === $subject || strlen( $subject ) > 200 || 0 !== preg_match( '/[\r\n\x00\x{2028}\x{2029}]/u', $subject ) || '' === $body || strlen( $body ) > 5000 || str_contains( $body, "\0" ) ) {
			return false;
		}
		try {
			$to = ( $this->address )( $user );
			if ( ! is_string( $to ) || strlen( $to ) > 254 || 1 === preg_match( '/[\x00-\x20\x7F,;<>]/', $to ) || false === filter_var( $to, FILTER_VALIDATE_EMAIL ) ) {
				return false;
			}
			return true === ( $this->deliver )( $to, $subject, $body );
		} catch ( Throwable ) {
			return false;
		}
	}
}
