<?php
/**
 * Calificación de un toque al cerrar un hilo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

use InvalidArgumentException;

/** Valor cerrado de 1 a 5 que llega como respuesta de un botón. */
final readonly class Rating {
	public const MIN    = 1;
	public const MAX    = 5;
	public const PREFIX = 'rating:';

	/**
	 * Valida el rango.
	 *
	 * @param int $score Puntaje de 1 a 5.
	 * @throws InvalidArgumentException Si el puntaje no es un valor permitido.
	 */
	public function __construct( public int $score ) {
		if ( $score < self::MIN || $score > self::MAX ) {
			throw new InvalidArgumentException( 'invalid_rating' );
		}
	}

	/**
	 * Interpreta la carga de un botón. Cualquier otra forma se rechaza sin tolerar variantes.
	 *
	 * @param string $payload Carga recibida del canal.
	 * @return self Calificación válida.
	 * @throws InvalidArgumentException Si no es una de las cinco cargas cerradas.
	 */
	public static function from_payload( string $payload ): self {
		if ( 1 !== preg_match( '/^rating:([1-5])$/D', $payload, $m ) ) {
			throw new InvalidArgumentException( 'invalid_rating' );
		}
		return new self( (int) $m[1] );
	}

	/**
	 * Carga que identifica el botón de este valor.
	 *
	 * @return string Carga cerrada.
	 */
	public function payload(): string {
		return self::PREFIX . $this->score;
	}

	/**
	 * Cargas de los cinco botones.
	 *
	 * @return list<string> Opciones de un toque.
	 */
	public static function payloads(): array {
		return array_map( static fn( int $n ): string => self::PREFIX . $n, range( self::MIN, self::MAX ) );
	}

	/**
	 * Reconoce un motivo de espera que indica un reclamo. Es la regla de «reclamo abierto» de CX08.
	 *
	 * @param string|null $reason Motivo con el que el hilo pasó a espera.
	 * @return bool Si el código es complaint o empieza por complaint_.
	 */
	public static function is_complaint_reason( ?string $reason ): bool {
		return null !== $reason && 1 === preg_match( '/^complaint(?:_[a-z0-9_]{1,40})?$/D', $reason );
	}
}
