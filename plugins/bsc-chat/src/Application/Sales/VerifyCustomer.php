<?php
/**
 * Private customer verification.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\OperationRejected;
use Closure;
use SensitiveParameter;

/** Coordinate private challenges and explicit account linking. */
final readonly class VerifyCustomer {
	/**
	 * The issue port resolves the private destination from the thread, checks the
	 * revision, and commits the digest and encrypted delivery intent together.
	 * It returns a command receipt even when no destination is eligible.
	 * The consume port atomically checks expiry, digest, email fingerprint and
	 * unused state, then records the link and audit in the same transaction.
	 *
	 * @param string  $key Dedicated secret for email fingerprints.
	 * @param Closure $clock Unix time.
	 * @param Closure $issue Private challenge persistence and delivery intent.
	 * @param Closure $consume Atomic consumption and profile linking.
	 * @phpstan-param Closure():int $clock
	 * @phpstan-param Closure(string,int,string,int,string):string $issue Thread, revision, digest, expiry, raw token.
	 * @phpstan-param Closure(string,string,int,int):bool $consume Digest, email fingerprint, account ID, time.
	 * @throws OperationRejected Si la configuración no permite verificar.
	 */
	public function __construct( #[SensitiveParameter] private string $key, private Closure $clock, private Closure $issue, private Closure $consume ) {
		if ( strlen( $key ) < 32 ) {
			throw new OperationRejected( 'unavailable' );
		}
	}

	/**
	 * Request a challenge to the server-resolved private email destination.
	 *
	 * @param string $thread_id Thread identifier.
	 * @param int    $version Expected thread revision.
	 * @return array{id:string,state:string} Public command receipt.
	 * @throws OperationRejected Si el identificador o la revisión son inválidos.
	 */
	public function request( string $thread_id, int $version ): array {
		if ( $version < 1 || ! \BSC\Chat\Application\Data\CommandInput::uuid( $thread_id ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$token = bin2hex( random_bytes( 32 ) );
		$id    = ( $this->issue )( $thread_id, $version, hash( 'sha256', $token ), ( $this->clock )() + 900, $token );
		return array(
			'id'    => $id,
			'state' => 'queued',
		);
	}

	/**
	 * Confirm only for an authenticated account whose email matches the destination.
	 * Account ID and email must come from the authenticated server session.
	 *
	 * @param string $token Private challenge.
	 * @param int    $account_id Authenticated WordPress user ID.
	 * @param string $email Authenticated account email.
	 * @param bool   $consent Explicit profile linking choice.
	 * @return bool Whether the link was recorded.
	 */
	public function confirm( #[SensitiveParameter] string $token, int $account_id, #[SensitiveParameter] string $email, bool $consent ): bool {
		$email = strtolower( trim( $email ) );
		if ( ! $consent || $account_id < 1 || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			return false;
		}
		$fingerprint = hash_hmac( 'sha256', $email, $this->key );
		return ( $this->consume )( hash( 'sha256', $token ), $fingerprint, $account_id, ( $this->clock )() );
	}
}
