<?php
/**
 * Quote a workshop session.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Workshops;

use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Ports\Workshops;

/** Read a current quote for one session. */
final readonly class QuoteSeats {
	/**
	 * Inject the workshop catalog.
	 *
	 * @param Workshops $workshops Read-only workshop source.
	 */
	public function __construct( private Workshops $workshops ) {}

	/**
	 * Find the requested session without reserving seats.
	 *
	 * @param int    $workshop_id Workshop identifier.
	 * @param string $slot_key Session identifier.
	 * @param int    $seats Number of participants.
	 * @return array{workshop_id:int,slot_key:string,label:string,start:int,available:int,seats:int,unit_price:Money,total:Money}|null
	 */
	public function quote( int $workshop_id, string $slot_key, int $seats ): ?array {
		if ( $workshop_id < 1 || '' === $slot_key || $seats < 1 ) {
			return null;
		}
		foreach ( $this->workshops->offers( $seats ) as $offer ) {
			if ( $workshop_id === $offer['workshop_id'] && $slot_key === $offer['slot_key'] ) {
				return $offer;
			}
		}
		return null;
	}
}
