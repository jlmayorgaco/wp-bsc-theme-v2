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
	 * Valida la referencia pública y el secreto de compra.
	 *
	 * @param string            $id Identificador público.
	 * @param DateTimeImmutable $expires_at Vencimiento UTC.
	 * @param string            $token Secreto aleatorio codificado.
	 * @throws InvalidArgumentException Si la operación no puede completarse en el ámbito indicado.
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
	 * Entrega el secreto solo para almacenamiento cifrado o transporte.
	 */
	public function token(): string {
		return $this->token;
	}

	/**
	 * Oculta el secreto en los volcados de depuración.
	 *
	 * @return array<string,never>
	 */
	public function __debugInfo(): array {
		return array();
	}

	/**
	 * Impide guardar el secreto por serialización accidental.
	 *
	 * @throws \RuntimeException Siempre, para evitar la exposición accidental del secreto.
	 */
	public function __serialize(): never {
		throw new \RuntimeException( 'link_serialization_forbidden' );
	}
}
