<?php
/**
 * Integer monetary values.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use InvalidArgumentException;
use OverflowException;

/** An immutable amount in the minor unit of a currency. */
final readonly class Money {
	/**
	 * Construct an amount.
	 *
	 * @param int    $cents Minor units.
	 * @param string $currency Three-letter currency code.
	 * @param bool   $zero_authorized Whether the store explicitly authorized zero.
	 * @throws InvalidArgumentException For invalid amounts or currency.
	 */
	public function __construct( public int $cents, public string $currency, bool $zero_authorized = false ) {
		if ( $cents < 0 || ( 0 === $cents && ! $zero_authorized ) || ! preg_match( '/^[A-Z]{3}$/D', $currency ) ) {
			throw new InvalidArgumentException( 'invalid_money' );
		}
	}

	/**
	 * Add amounts of the same currency.
	 *
	 * @param self $other Amount to add.
	 * @throws InvalidArgumentException For different currencies.
	 * @throws OverflowException When the sum exceeds integer capacity.
	 */
	public function plus( self $other ): self {
		if ( $this->currency !== $other->currency ) {
			throw new InvalidArgumentException( 'currency_mismatch' );
		}
		if ( $other->cents > PHP_INT_MAX - $this->cents ) {
			throw new OverflowException( 'money_overflow' );
		}
		return new self( $this->cents + $other->cents, $this->currency, true );
	}

	/**
	 * Multiply by a positive integer.
	 *
	 * @param int $quantity Multiplier.
	 * @throws InvalidArgumentException For a nonpositive multiplier.
	 * @throws OverflowException When the product exceeds integer capacity.
	 */
	public function times( int $quantity ): self {
		if ( $quantity < 1 ) {
			throw new InvalidArgumentException( 'invalid_quantity' );
		}
		if ( $this->cents > intdiv( PHP_INT_MAX, $quantity ) ) {
			throw new OverflowException( 'money_overflow' );
		}
		return new self( $this->cents * $quantity, $this->currency, true );
	}
}
