<?php
/**
 * Public commercial offer.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use InvalidArgumentException;

/** A snapshot of a store offer for one exact sellable option. */
final readonly class ProductOffer {
	/**
	 * Construct a public offer.
	 *
	 * @param int         $product_id Parent or simple product ID.
	 * @param int|null    $variation_id Exact variation ID.
	 * @param string|null $variant_key Public presentation identifier.
	 * @param string      $stock_source Store-defined source identifier.
	 * @param bool        $available Whether the store permits purchase.
	 * @param Money       $price Current public unit price.
	 * @param string      $label Public product label.
	 * @param string      $url Public product URL.
	 * @param bool        $requires_variation Whether the parent requires a variation.
	 * @throws InvalidArgumentException For inconsistent offer data.
	 */
	public function __construct(
		public int $product_id,
		public ?int $variation_id,
		public ?string $variant_key,
		public string $stock_source,
		public bool $available,
		public Money $price,
		public string $label,
		public string $url,
		public bool $requires_variation = false
	) {
		$valid_url = str_starts_with( $url, 'https://' )
			&& false !== filter_var( $url, FILTER_VALIDATE_URL )
			&& ! preg_match( '~^https://[^/?#]*@|[\\\\\s]~', $url );
		if ( $product_id < 1 || ( null !== $variation_id && ( $variation_id < 1 || $variation_id === $product_id ) )
			|| ( $requires_variation && null === $variation_id )
			|| ( null !== $variant_key && ( '' === trim( $variant_key ) || 1 !== preg_match( '/^.{1,128}$/uD', $variant_key ) ) )
			|| '' === trim( $stock_source ) || 'COP' !== $price->currency
			|| '' === trim( $label ) || 1 !== preg_match( '/^.{1,128}$/uD', $label )
			|| ! $valid_url ) {
			throw new InvalidArgumentException( 'invalid_offer' );
		}
	}
}
