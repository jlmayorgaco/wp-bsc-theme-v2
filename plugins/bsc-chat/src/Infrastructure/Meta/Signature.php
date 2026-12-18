<?php
/**
 * Verificación de firmas de Meta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

/** Comprueba el HMAC sobre los bytes recibidos. */
final class Signature {
	/**
	 * Valida el HMAC del cuerpo original.
	 *
	 * @param string $body Bytes originales.
	 * @param string $header Cabecera del proveedor.
	 * @param string $secret Secreto de la aplicación.
	 */
	public static function valid( #[\SensitiveParameter] string $body, string $header, #[\SensitiveParameter] string $secret ): bool {
		if ( '' === $secret || 1 !== preg_match( '/^sha256=([a-f0-9]{64})$/D', $header, $matches ) ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $body, $secret ), $matches[1] );
	}
}
