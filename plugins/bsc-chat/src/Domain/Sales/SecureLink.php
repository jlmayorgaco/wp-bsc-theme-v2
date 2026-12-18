<?php
/**
 * Enlace privado de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use DateTimeImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/** Secreto efímero que solo se utiliza al persistir o entregar. */
final readonly class SecureLink {
	/**
	 * Recibe los datos y dependencias de la operación.
	 *
	 * @param string            $id Identificador público.
	 * @param DateTimeImmutable $expires_at Vencimiento UTC.
	 * @param string            $token Secreto aleatorio codificado.
	 * @throws InvalidArgumentException Si falla la validación o la operación no es segura.
	 */
	public function __construct(
		public string $id,
		public DateTimeImmutable $expires_at,
		#[SensitiveParameter] private string $token
	) {
		if ( ! preg_match( '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $id ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			throw new InvalidArgumentException( 'invalid_link' );
		}
	}

	/**
	 * Return the secret for protected storage or delivery only.
	 */
	public function token(): string {
		return $this->token;
	}

	/**
	 * Valida los datos de la operación.
	 *
	 * @return array<string,never>
	 */
	public function __debugInfo(): array {
		return array();
	}

	/**
	 * Valida los datos de la operación.
	 *
	 * @throws \RuntimeException Always, to prevent accidental disclosure.
	 */
	public function __serialize(): never {
		throw new \RuntimeException( 'link_serialization_forbidden' );
	}
}
