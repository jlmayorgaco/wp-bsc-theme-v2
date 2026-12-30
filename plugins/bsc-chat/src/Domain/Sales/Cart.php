<?php
/**
 * Immutable commercial quote.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use InvalidArgumentException;

/** A versioned quote whose shipping is calculated at checkout. */
final readonly class Cart {
	public const MAX_LINES = 20;

	/**
	 * Shipping is determined by WooCommerce at checkout.
	 *
	 * @var string
	 */
	public string $delivery_cost;

	/**
	 * Construct a quote and verify that the subtotal fits in an integer.
	 *
	 * @param string     $id Cart identifier.
	 * @param string     $thread_id Conversation identifier.
	 * @param int        $version Quote revision.
	 * @param CartLine[] $lines Immutable offer snapshots.
	 * @throws InvalidArgumentException For invalid identity, version or lines.
	 */
	public function __construct(
		public string $id,
		public string $thread_id,
		public int $version,
		public array $lines
	) {
		if ( '' === trim( $id ) || '' === trim( $thread_id ) || $version < 1 || ! array_is_list( $lines ) || array() === $lines || count( $lines ) > self::MAX_LINES ) {
			throw new InvalidArgumentException( 'invalid_cart' );
		}
		$this->delivery_cost = 'checkout';
		$seen                = array();
		foreach ( $lines as $line ) {
			if ( ! $line instanceof CartLine ) {
				throw new InvalidArgumentException( 'invalid_line' );
			}
			// A repeated variation could bypass the per-line quantity limit.
			$offer  = $line->offer;
			$option = null === $offer->variation_id ? 'matrix:' . ( $offer->variant_key ?? '' ) : 'wc:' . $offer->variation_id;
			$key    = $offer->product_id . ':' . $option;
			if ( isset( $seen[ $key ] ) ) {
				throw new InvalidArgumentException( 'duplicate_line' );
			}
			$seen[ $key ] = true;
		}
		$this->subtotal();
	}

	/**
	 * Sum the quoted lines.
	 *
	 * @throws \OverflowException When the subtotal exceeds integer capacity.
	 */
	public function subtotal(): Money {
		$total = new Money( 0, 'COP', true );
		foreach ( $this->lines as $line ) {
			$total = $total->plus( $line->subtotal() );
		}
		return $total;
	}
}
