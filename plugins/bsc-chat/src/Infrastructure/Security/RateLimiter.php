<?php
/**
 * Rate limiting backed by an injected persistent atomic counter.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Security;

use Closure;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/** Enforces an atomic, persistent rate limit per account and sender. */
final class RateLimiter {
	/**
	 * Atomic counter operation.
	 *
	 * @var Closure(string, string, int, int): bool
	 */
	private Closure $consume;

	/**
	 * The store must atomically consume a token for the account and sender pair
	 * across processes, using a persistent expiry in seconds. Return false on denial.
	 *
	 * @param callable(string, string, int, int): bool $consume    Atomic store operation.
	 * @param Encryption                               $encryption Fingerprint service.
	 * @param int                                      $limit      Maximum requests.
	 * @param int                                      $seconds    Window duration.
	 * @throws InvalidArgumentException When limits are invalid.
	 */
	public function __construct(
		callable $consume,
		private Encryption $encryption,
		private int $limit,
		private int $seconds
	) {
		if ( $limit < 1 || $seconds < 1 ) {
			throw new InvalidArgumentException( 'invalid_rate_configuration' );
		}
		$this->consume = Closure::fromCallable( $consume );
	}

	/**
	 * Consume a request allowance or deny on any store failure.
	 *
	 * @param int    $account Account identifier.
	 * @param string $sender  Sender identifier.
	 */
	public function allow( int $account, #[SensitiveParameter] string $sender ): bool {
		if ( $account < 1 || '' === $sender ) {
			return false;
		}
		try {
			$scope = 'rate:account:' . $account;
			$key   = $this->encryption->fingerprint( $sender, $scope );
			return true === ( $this->consume )( (string) $account, $key, $this->limit, $this->seconds );
		} catch ( Throwable $error ) {
			// A failed counter must never grant access or expose its exception.
			return false;
		}
	}
}
