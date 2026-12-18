<?php
/**
 * Estado de entrega de un mensaje.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

use DomainException;

enum Delivery: string {
	case Pending   = 'pending';
	case Received  = 'received';
	case InFlight  = 'in_flight';
	case Sent      = 'accepted';
	case Delivered = 'delivered';
	case Read      = 'read';
	case Failed    = 'failed';
	case Uncertain = 'uncertain';
	case Internal  = 'internal';
	case Cancelled = 'cancelled';

	/**
	 * Aplica un recibo sin retroceder una entrega confirmada.
	 *
	 * @param Delivery $current Estado registrado antes del recibo.
	 * @param Delivery $receipt Estado recibido del proveedor.
	 * @return self Estado efectivo sin retrocesos.
	 * @throws DomainException Si el recibo no corresponde a una entrega externa.
	 */
	public static function apply_receipt( Delivery $current, Delivery $receipt ): Delivery {
		$rank = array(
			'pending'   => 0,
			'in_flight' => 1,
			'accepted'  => 2,
			'delivered' => 3,
			'read'      => 4,
		);
		if ( ! isset( $rank[ $current->value ] ) && ! in_array( $current, array( self::Failed, self::Uncertain ), true ) ) {
			throw new DomainException( 'not_external_delivery' );
		}
		if ( ! in_array( $receipt, array( self::Sent, self::Delivered, self::Read, self::Failed, self::Uncertain ), true ) ) {
			throw new DomainException( 'invalid_receipt' );
		}
		if ( self::Failed === $current && self::Uncertain === $receipt ) {
			return $current;
		}
		if ( in_array( $receipt, array( self::Failed, self::Uncertain ), true ) ) {
			return isset( $rank[ $current->value ] ) && $rank[ $current->value ] >= 2 ? $current : $receipt;
		}
		return ( $rank[ $receipt->value ] ?? -1 ) > ( $rank[ $current->value ] ?? -1 ) ? $receipt : $current;
	}
}
