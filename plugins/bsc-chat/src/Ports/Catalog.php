<?php
/**
 * Public catalog contract.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Sales\ProductOffer;

/** Read current public offers from the store. */
interface Catalog {
	/**
	 * Find an exact offer, including its variation when required.
	 *
	 * @param int         $product_id Parent or simple product ID.
	 * @param int|null    $variation_id Exact variation ID.
	 * @param string|null $variant_key Public presentation key when supplied.
	 * @throws \InvalidArgumentException For invalid identifiers.
	 */
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer;
}
