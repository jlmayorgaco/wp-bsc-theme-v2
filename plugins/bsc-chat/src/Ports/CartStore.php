<?php
/**
 * Cart persistence contract.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Sales\Cart;

/** Persist quotes without reserving stock. */
interface CartStore {
	/**
	 * Read the active quote for a thread.
	 *
	 * @param string $thread_id Conversation.
	 */
	public function current( string $thread_id ): ?Cart;

	/**
	 * Replace a quote if both versions still match.
	 *
	 * @param Cart $cart New quote.
	 * @param int  $thread_version Expected thread version.
	 * @param int  $cart_version Expected previous quote version, or zero.
	 */
	public function replace( Cart $cart, int $thread_version, int $cart_version ): void;

	/**
	 * Cancel the quote and invalidate its links and pending work.
	 *
	 * @param string $thread_id Conversation.
	 * @param int    $thread_version Expected thread version.
	 * @param int    $cart_version Expected quote version.
	 */
	public function cancel( string $thread_id, int $thread_version, int $cart_version ): Cart;

	/**
	 * Read order IDs linked to this thread only.
	 *
	 * @param string $thread_id Authorized conversation.
	 * @param int    $offset Page offset.
	 * @param int    $limit Maximum IDs.
	 * @return int[]
	 */
	public function order_ids( string $thread_id, int $offset, int $limit ): array;
}
