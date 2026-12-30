<?php
/**
 * Closed error projection for logs and responses.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Security;

use SensitiveParameter;

/** Projects errors onto a closed set of public codes. */
final class Redaction {
	private const CODES = array( 'rate_limited', 'unauthorized', 'invalid_request', 'unavailable', 'decryption_failed' );

	/**
	 * Discard untrusted context and return an approved code.
	 *
	 * @param string               $code    Untrusted error code.
	 * @param array<string, mixed> $context Untrusted context, deliberately excluded.
	 * @return array{code: string}
	 */
	public static function error( #[SensitiveParameter] string $code, #[SensitiveParameter] array $context ): array {
		unset( $context );
		return array( 'code' => in_array( $code, self::CODES, true ) ? $code : 'unknown' );
	}

	/**
	 * Send only the opaque job reference to Action Scheduler.
	 *
	 * @param string $job_id Identifier of a job already persisted by the application.
	 * @return array{job_id:string}
	 * @throws \InvalidArgumentException If the reference is not a UUID.
	 */
	public static function job_args( #[SensitiveParameter] string $job_id ): array {
		if ( ! preg_match( '/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $job_id ) ) {
			throw new \InvalidArgumentException( 'invalid_job_reference' );
		}
		return array( 'job_id' => $job_id );
	}
}
