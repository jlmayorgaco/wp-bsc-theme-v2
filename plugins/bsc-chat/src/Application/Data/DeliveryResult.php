<?php
/**
 * Resultado de una solicitud de entrega.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Data;

use BSC\Chat\Domain\Inbox\Delivery;
use InvalidArgumentException;

/** Resultado de una solicitud de entrega sin datos privados. */
final readonly class DeliveryResult {
	/**
	 * Construye un resultado compatible con el estado de entrega.
	 *
	 * @param Delivery    $delivery Estado de entrega.
	 * @param string|null $remote_id Identificador confirmado por el proveedor.
	 * @throws InvalidArgumentException Si el resultado es incoherente.
	 */
	public function __construct( public Delivery $delivery, public ?string $remote_id = null ) {
		if ( ! in_array( $delivery, array( Delivery::Sent, Delivery::Failed, Delivery::Pending, Delivery::Uncertain ), true )
			|| ( Delivery::Sent === $delivery ) !== ( null !== $remote_id )
			|| ( null !== $remote_id && 1 !== preg_match( '#^[a-zA-Z0-9_.:/+=-]{1,300}$#D', $remote_id ) ) ) {
			throw new InvalidArgumentException( 'invalid_delivery_result' );
		}
	}
}
