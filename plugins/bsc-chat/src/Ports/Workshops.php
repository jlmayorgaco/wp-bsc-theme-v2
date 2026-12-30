<?php
/**
 * Workshop availability contract.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Sales\Money;

/** Read current workshop offers without holding seats. */
interface Workshops {
	/**
	 * List sessions that can accommodate the requested group.
	 *
	 * @param int $seats Number of participants.
	 * @return list<array{workshop_id:int,slot_key:string,label:string,start:int,available:int,seats:int,unit_price:Money,total:Money}>
	 */
	public function offers( int $seats ): array;
}
