<?php
/**
 * Authenticated encryption and scoped contact fingerprints.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Security;

use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

/** Protects content using versioned keys and separate fingerprint keys. */
final class Encryption {
	/** Encryption keys indexed by version.
	 *
	 * @var array<string, string>
	 */
	private array $keys;

	/**
	 * Configure the active and historical keys.
	 *
	 * @param string                $active   Active key version.
	 * @param array<string, string> $keys     Raw 32-byte keys indexed by version.
	 * @param string                $hash_key Separate fingerprint key.
	 * @throws RuntimeException When sodium is unavailable.
	 * @throws InvalidArgumentException When key configuration is invalid.
	 */
	public function __construct(
		private string $active,
		#[SensitiveParameter] array $keys,
		#[SensitiveParameter] private string $hash_key
	) {
		if ( ! function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ) {
			throw new RuntimeException( 'crypto_unavailable' );
		}
		if ( strlen( $hash_key ) !== 32 || ! isset( $keys[ $active ] ) ) {
			throw new InvalidArgumentException( 'invalid_key_configuration' );
		}
		foreach ( $keys as $version => $key ) {
			if ( ! is_string( $version ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,32}$/D', $version ) || ! is_string( $key ) || strlen( $key ) !== 32 || hash_equals( $key, $hash_key ) ) {
				throw new InvalidArgumentException( 'invalid_key_configuration' );
			}
		}
		$this->keys = $keys;
	}

	/**
	 * Encrypt content for a specific context.
	 *
	 * @param string $plaintext Content to protect.
	 * @param string $context   Associated context.
	 * @throws InvalidArgumentException When context is empty.
	 */
	public function encrypt( #[SensitiveParameter] string $plaintext, string $context ): string {
		if ( '' === $context ) {
			throw new InvalidArgumentException( 'invalid_context' );
		}
		$nonce  = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $plaintext, $this->active . ':' . $context, $nonce, $this->keys[ $this->active ] );
		return $this->active . '.' . bin2hex( $nonce . $cipher );
	}

	/**
	 * Decrypt content using its recorded key version.
	 *
	 * @param string $envelope Encrypted content.
	 * @param string $context  Associated context.
	 * @throws RuntimeException When authentication or decoding fails.
	 */
	public function decrypt( #[SensitiveParameter] string $envelope, string $context ): string {
		$parts = explode( '.', $envelope, 2 );
		if ( '' === $context || count( $parts ) !== 2 || ! isset( $this->keys[ $parts[0] ] ) ) {
			throw new RuntimeException( 'decryption_failed' );
		}
		$raw  = ctype_xdigit( $parts[1] ) && 0 === strlen( $parts[1] ) % 2 ? hex2bin( $parts[1] ) : false;
		$size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		if ( false === $raw || bin2hex( $raw ) !== $parts[1] || strlen( $raw ) < $size + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES ) {
			throw new RuntimeException( 'decryption_failed' );
		}
		$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $raw, $size ), $parts[0] . ':' . $context, substr( $raw, 0, $size ), $this->keys[ $parts[0] ] );
		if ( false === $plain ) {
			throw new RuntimeException( 'decryption_failed' );
		}
		return $plain;
	}

	/**
	 * Produce a binary fingerprint for exact lookup within a scope.
	 *
	 * @param string $value Value to fingerprint.
	 * @param string $scope Lookup scope.
	 * @throws InvalidArgumentException When value or scope is empty.
	 */
	public function fingerprint( #[SensitiveParameter] string $value, string $scope ): string {
		if ( '' === $scope || '' === $value ) {
			throw new InvalidArgumentException( 'invalid_scope' );
		}
		return hash_hmac( 'sha256', strlen( $scope ) . ':' . $scope . $value, $this->hash_key, true );
	}

	/**
	 * Hide key material from debug output.
	 *
	 * @return array<string, never>
	 */
	public function __debugInfo(): array {
		return array();
	}

	/**
	 * Prevent accidentally persisting key material with a queued object.
	 *
	 * @throws RuntimeException On every serialization attempt.
	 */
	public function __serialize(): never {
		throw new RuntimeException( 'crypto_serialization_forbidden' );
	}
}
