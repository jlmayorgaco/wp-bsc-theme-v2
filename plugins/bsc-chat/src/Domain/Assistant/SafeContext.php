<?php
/**
 * Contexto mínimo autorizado para clasificación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

use InvalidArgumentException;

/** Entrada mínima permitida para clasificar un mensaje. */
final readonly class SafeContext {
	public const MAX_BYTES = 600;

	/**
	 * Recibe texto previamente autorizado y depurado por el llamador.
	 *
	 * Los filtros son una barrera adicional. No sustituyen la depuración de
	 * nombres, direcciones u otros datos personales en la capa de entrada.
	 *
	 * @param string $text Texto público autorizado.
	 * @throws InvalidArgumentException Si está vacío, excede el límite o contiene patrones privados.
	 */
	public function __construct( #[\SensitiveParameter] public string $text ) {
		if ( '' === trim( $text ) || strlen( $text ) > self::MAX_BYTES
			|| preg_match( '/@|https?:|(?:\d[\s().+-]*){7}/i', $text )
			|| preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text )
			|| 1 !== preg_match( '/[^\s\p{Z}\p{C}]/u', $text ) ) {
			throw new InvalidArgumentException( 'unsafe_or_empty_context' );
		}
	}
}
