<?php
/**
 * Contract of one internal extension action (OPS06).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/**
 * Adapter for one closed extension action.
 *
 * Implementations are injected into the registry; nothing the model or the URL sends selects a class. Every method
 * rejects with `OperationRejected` (`invalid_request`, `not_found` or `conflict`) and never trusts a client price,
 * stock or balance.
 */
interface ExtensionAction {
	/**
	 * Read the current state and describe what confirming would do. Writes nothing.
	 *
	 * @param array<string,mixed> $input Normalized fields: `reference`, optionally `quantity` and `option`.
	 * @return array{version:int,rows:list<array{label:string,value:string}>,effect:string}
	 */
	public function preview( array $input ): array;

	/**
	 * Apply the change once.
	 *
	 * Contract: (1) idempotent by `$key`: repeating it must not repeat the effect; (2) it must increment the version of
	 * the resource, so a preview taken before this change no longer matches; (3) it performs no external transport
	 * (HTTP to Meta, mail, push): it runs inside the receipt transaction of `RequestGuard`, so anything that must go
	 * out is enqueued on the durable queue and sent later, outside the request; (4) it writes only through the
	 * store's own services, never from a client-provided price, stock or balance.
	 *
	 * @param array<string,mixed> $input Same normalized fields the preview used.
	 * @param int                 $version Version of the resource the preview saw.
	 * @param string              $key Request key (UUID).
	 * @return array{reference:string,summary:string}
	 */
	public function apply( array $input, int $version, string $key ): array;

	/**
	 * Re-read the result from its source, independent of what apply() returned.
	 *
	 * @param string $reference Reference returned by apply().
	 */
	public function verify( string $reference ): bool;
}
