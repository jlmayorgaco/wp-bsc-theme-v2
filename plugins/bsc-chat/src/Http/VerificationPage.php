<?php
/**
 * Private verification page adapter.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Sales\VerifyCustomer;

/** Handle the web form after WordPress authentication. */
final readonly class VerificationPage {
	/**
	 * Asocia la confirmación con la cuenta autenticada.
	 *
	 * @param VerifyCustomer $verify Verification service.
	 */
	public function __construct( private VerifyCustomer $verify ) {}

	/** Render only. GET never verifies or consumes a challenge. */
	public function render(): void {
		include __DIR__ . '/../../views/verify.php';
	}

	/**
	 * Process an authenticated POST with a session nonce.
	 *
	 * @param string              $method Server request method.
	 * @param array<string,mixed> $post Unslashed form data.
	 * @return bool Whether the account was linked.
	 */
	public function submit( string $method, array $post ): bool {
		if ( 'POST' !== $method || ! is_user_logged_in() || ! isset( $post['nonce'], $post['token'], $post['consent'] )
			|| ! is_string( $post['nonce'] ) || ! is_string( $post['token'] ) || 'yes' !== $post['consent']
			|| ! wp_verify_nonce( $post['nonce'], 'bsc_chat_verify' ) ) {
			return false;
		}
		$user = wp_get_current_user();
		return $this->verify->confirm( $post['token'], (int) $user->ID, (string) $user->user_email, true );
	}
}
