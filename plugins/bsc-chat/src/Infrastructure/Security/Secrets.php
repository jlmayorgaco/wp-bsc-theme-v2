<?php
/**
 * Read server-side credentials by approved identifier.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Security;

/** Restricts lookups to server-side settings known to the module. */
final class Secrets {
	private const SETTINGS = array(
		'deepseek'    => 'BSC_CHAT_DEEPSEEK_KEY',
		'meta_token'  => 'BSC_CHAT_META_TOKEN',
		'meta_app'    => 'BSC_CHAT_META_APP_SECRET',
		'meta_verify' => 'BSC_CHAT_META_VERIFY_TOKEN',
		'encryption'  => 'BSC_CHAT_ENCRYPTION_KEY',
		'transcriber' => 'BSC_CHAT_TRANSCRIBER_KEY',
	);

	/**
	 * Read a secret without accepting an environment variable name from callers.
	 *
	 * @param string $identifier Internal key in the allowlist.
	 */
	public static function get( string $identifier ): ?string {
		$name = self::setting_name( $identifier );
		if ( null === $name ) {
			return null;
		}
		$value = getenv( $name );
		return is_string( $value ) && '' !== trim( $value ) ? $value : null;
	}

	/**
	 * Resolve the label safe for diagnostics.
	 *
	 * @param string $identifier Internal key in the allowlist.
	 */
	public static function setting_name( string $identifier ): ?string {
		return self::SETTINGS[ $identifier ] ?? null;
	}
}
