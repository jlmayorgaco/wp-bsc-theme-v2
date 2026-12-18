<?php
/**
 * Private verification persistence.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use SensitiveParameter;

/** Atomic verification storage and delivery intent. */
interface VerificationStore {
	/**
	 * Persist a challenge and private delivery intent, checking the revision.
	 *
	 * @param string $thread Thread ID.
	 * @param int    $version Expected revision.
	 * @param string $digest Token digest in hex.
	 * @param int    $expires Expiration timestamp.
	 * @param string $token Raw token for encrypted delivery only.
	 * @return string Public receipt UUID.
	 */
	public function issue( string $thread, int $version, string $digest, int $expires, #[SensitiveParameter] string $token ): string;

	/**
	 * Atomically consume a matching challenge and link the account.
	 *
	 * @param string $digest Token digest in hex.
	 * @param string $fingerprint Email fingerprint in hex.
	 * @param int    $account Authenticated account ID.
	 * @param int    $now Current timestamp.
	 */
	public function consume( string $digest, string $fingerprint, int $account, int $now ): bool;
}
