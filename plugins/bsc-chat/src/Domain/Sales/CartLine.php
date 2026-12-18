<?php
/**
 * Immutable cart line.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use InvalidArgumentException;

/** One available offer and its requested quantity. */
final readonly class CartLine {
	public const MAX_QUANTITY = 20;

	/**
	 * Construct a line.
	 *
	 * @param ProductOffer $offer Store offer.
	 * @param int          $quantity Requested units.
	 * @throws InvalidArgumentException For unavailable offers or invalid quantities.
	 */
	public function __construct( public ProductOffer $offer, public int $quantity ) {
		if ( ! $offer->available || $quantity < 1 || $quantity > self::MAX_QUANTITY ) {
			throw new InvalidArgumentException( 'invalid_line' );
		}
	}

	/**
	 * Calculate the line total.
	 *
	 * @throws \OverflowException When the total exceeds integer capacity.
	 */
	public function subtotal(): Money {
		return $this->offer->price->times( $this->quantity );
	}
}
