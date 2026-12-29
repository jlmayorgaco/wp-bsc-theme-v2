<?php
/**
 * Resultado de revisar o canjear un enlace de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use InvalidArgumentException;

/** Resultado cerrado: la página solo decide qué mostrar a partir de este estado. */
final readonly class Redemption {
	public const UNAVAILABLE = 'unavailable';
	public const REVIEW      = 'review';
	public const CHOOSE      = 'choose';
	public const BLOCKED     = 'blocked';
	public const BUSY        = 'busy';
	public const FAILED      = 'failed';
	public const KEPT        = 'kept';
	public const APPLIED     = 'applied';

	/**
	 * Agrupa lo que la persona debe ver antes de aceptar.
	 *
	 * @param string                                                                                                     $status Una de las constantes de esta clase.
	 * @param array<int,array{label:string,quantity:int,quoted_cents:int,current_cents:int,available:bool,changed:bool}> $lines Líneas del chat con su precio actual.
	 * @param array<int,array{label:string,quantity:int}>                                                                $existing Líneas que ya estaban en la tienda.
	 * @param string                                                                                                     $fingerprint Huella de lo mostrado, para exigir aceptación nueva.
	 * @throws InvalidArgumentException Si el estado no existe.
	 */
	public function __construct(
		public string $status,
		public array $lines = array(),
		public array $existing = array(),
		public string $fingerprint = '',
		public bool $newly_applied = false
	) {
		if ( ! in_array( $status, array( self::UNAVAILABLE, self::REVIEW, self::CHOOSE, self::BLOCKED, self::BUSY, self::FAILED, self::KEPT, self::APPLIED ), true ) ) {
			throw new InvalidArgumentException( 'invalid_status' );
		}
	}

	/**
	 * Indica si alguna línea cambió de precio o disponibilidad desde la cotización.
	 */
	public function changed(): bool {
		foreach ( $this->lines as $line ) {
			if ( $line['changed'] ) {
				return true;
			}
		}
		return false;
	}
}
