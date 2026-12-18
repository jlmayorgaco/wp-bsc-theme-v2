<?php
/**
 * Cancel a quote.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Ports\CartStore;

/** Cancel a quote and its associated work. */
final readonly class CancelCart {
	/**
	 * Initialize the cancellation service.
	 *
	 * @param CartStore $store Quote persistence.
	 */
	public function __construct( private CartStore $store ) {}

	/**
	 * Execute the requested operation.
	 *
	 * @param string $thread_id Conversation.
	 * @param int    $version Expected thread revision.
	 * @param int    $cart_version Expected quote revision.
	 */
	public function handle( string $thread_id, int $version, int $cart_version ): Cart {
		return $this->store->cancel( $thread_id, $version, $cart_version );
	}
}
