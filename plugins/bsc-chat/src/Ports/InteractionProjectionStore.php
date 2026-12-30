<?php
/**
 * Atomic replacement of one thread's derived episodes.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

interface InteractionProjectionStore {
	/**
	 * Reconstruye los episodios de un solo hilo bajo bloqueo.
	 *
	 * @param string   $thread_id Internal thread UUID.
	 * @param callable $build Callback returning episode facts, never a partial window.
	 */
	public function replace( string $thread_id, callable $build ): void;
}
