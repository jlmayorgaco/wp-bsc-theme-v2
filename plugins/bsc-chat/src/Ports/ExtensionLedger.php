<?php
/**
 * Durable record of extension action requests (OPS06).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/**
 * Remembers each request key and each preview token so a repetition recovers its result without a second effect.
 *
 * **Own connection, outside the receipt transaction.** Every panel POST runs inside `RequestGuard::command` and
 * `UnitOfWork::run`; when the use case throws (an uncertain result is reported as `OperationRejected`) that
 * transaction is rolled back. A ledger that shares its connection would lose the reservation exactly when it matters,
 * and a retry would apply the action again. Implementations must therefore use their own connection in autocommit
 * mode, so `claim()`, `settle()` and `release()` are committed immediately and survive the rollback of the outer
 * transaction. The ledger must not join `UnitOfWork`.
 *
 * `claim()` must be atomic: a unique key on the request hash and another on the token hash, in a single INSERT.
 * Entries are never deleted when the feature is turned off: `recent()` keeps them readable for reconciliation.
 */
interface ExtensionLedger {
	/**
	 * Reserve a request hash and spend its preview token in one atomic step. False if either already exists.
	 *
	 * @param string $hash HMAC of actor, action and request key.
	 * @param string $digest Digest of the action, its normalized input and the version the preview saw.
	 * @param string $token_hash SHA-256 of the preview token. A token is single use.
	 */
	public function claim( string $hash, string $digest, string $token_hash ): bool;

	/**
	 * Whether a preview token was already spent (even by a request whose result is still uncertain).
	 *
	 * @param string $token_hash SHA-256 of the preview token.
	 */
	public function token_used( string $token_hash ): bool;

	/**
	 * Read an existing entry.
	 *
	 * @param string $hash HMAC of actor, action and request key.
	 * @return array{digest:string,result:array<string,mixed>|null}|null Null result means still in flight or uncertain.
	 */
	public function recall( string $hash ): ?array;

	/**
	 * Store the verified outcome of a claimed request.
	 *
	 * @param string              $hash HMAC of actor, action and request key.
	 * @param array<string,mixed> $result Public result.
	 */
	public function settle( string $hash, array $result ): void;

	/**
	 * Free a claim, and its token, when the action is known to have had no effect, so it can be retried.
	 *
	 * @param string $hash HMAC of actor, action and request key.
	 */
	public function release( string $hash ): void;

	/**
	 * Latest outcomes, newest first, for the screen and for reconciliation.
	 *
	 * @param int $limit Maximum rows.
	 * @return list<array{action:string,reference:string,status:string,at:int}>
	 */
	public function recent( int $limit ): array;
}
