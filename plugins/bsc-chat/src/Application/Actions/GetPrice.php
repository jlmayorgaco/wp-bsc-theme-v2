<?php
/**
 * Consulta pública de precio.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Actions;

use BSC\Chat\Domain\Sales\ProductOffer;
use InvalidArgumentException;

/** Comparte la resolución de ofertas con la consulta de disponibilidad. */
final readonly class GetPrice {
	/**
	 * Recibe la consulta de disponibilidad del turno.
	 *
	 * @param CheckStock $stock Consulta compartida.
	 */
	public function __construct( private CheckStock $stock ) {}

	/**
	 * Responde primero el precio de la presentación identificada.
	 *
	 * @param string|null             $query Referencia pública identificada.
	 * @param list<ProductOffer>|null $offers Resultado de lookup para esta referencia y turno.
	 * @throws InvalidArgumentException Si tampoco está disponible el mensaje de ayuda.
	 */
	public function handle( ?string $query, ?array $offers = null ): string {
		return $this->stock->handle( $query, $offers, true );
	}
}
