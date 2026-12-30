<?php
/**
 * Exercise verification with isolated synthetic storage.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\VerifyCustomer;
use BSC\Chat\Http\VerificationPage;
use BSC\Chat\Ports\VerificationStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);

/** Assert a verification property. */
function sale06_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** Synthetic authenticated WordPress session. */
function is_user_logged_in(): bool {
	return true;
}

/** Synthetic session nonce. */
function wp_verify_nonce( string $nonce, string $action ): bool {
	return 'valid' === $nonce && 'bsc_chat_verify' === $action;
}

/** Synthetic account. */
function wp_get_current_user(): object {
	return (object) array( 'ID' => 42, 'user_email' => 'customer@example.test' );
}

/** Synthetic atomic store. Delivery is captured in memory only. */
final class Sale06Store implements VerificationStore {
	public string $token = '';
	public string $digest = '';
	public int $expires = 0;
	public int $links = 0;
	public int $deliveries = 0;
	public bool $used = false;

	public function issue( string $thread, int $version, string $digest, int $expires, string $token ): string {
		if ( 7 !== $version ) {
			throw new OperationRejected( 'conflict' );
		}
		$this->token = $token;
		$this->digest = $digest;
		$this->expires = $expires;
		$this->used = false;
		++$this->deliveries;
		return '00000000-0000-4000-8000-000000000002';
	}

	public function consume( string $digest, string $fingerprint, int $account, int $now ): bool {
		if ( $this->used || $now >= $this->expires || 42 !== $account || ! hash_equals( $this->digest, $digest )
			|| ! hash_equals( hash_hmac( 'sha256', 'customer@example.test', str_repeat( 'k', 32 ) ), $fingerprint ) ) {
			return false;
		}
		$this->used = true;
		++$this->links;
		return true;
	}
}

for ( $round = 0; $round < 2; ++$round ) {
	$now = 1000;
	$store = new Sale06Store();
	$verify = new VerifyCustomer( str_repeat( 'k', 32 ), static function () use ( &$now ): int { return $now; }, $store->issue(...), $store->consume(...) );
	$thread = '00000000-0000-4000-8000-000000000001';
	$receipt = $verify->request( $thread, 7 );
	$page = new VerificationPage( $verify );
	$form = array( 'nonce' => 'valid', 'token' => $store->token, 'consent' => 'yes' );
	sale06_check( ! $page->submit( 'GET', $form ) && ! $store->used, 'GET cannot consume' );
	sale06_check( ! $page->submit( 'POST', array_merge( $form, array( 'nonce' => 'invalid' ) ) ) && ! $store->used, 'CSRF rejected' );
	sale06_check( 'queued' === $receipt['state'] && ! isset( $receipt['token'] ), 'Public receipt' );
	sale06_check( hash( 'sha256', $store->token ) === $store->digest && 64 === strlen( $store->token ), 'Digest' );
	sale06_check( ! $verify->confirm( $store->token, 42, 'customer@example.test', false ), 'Consent required' );
	sale06_check( ! $verify->confirm( $store->token, 43, 'other@example.test', true ), 'Wrong account' );
	sale06_check( ! $verify->confirm( $store->token, 0, 'customer@example.test', true ), 'Login required' );
	sale06_check( ! $verify->confirm( 'phone', 42, 'customer@example.test', true ), 'Invalid token' );
	sale06_check( $verify->confirm( $store->token, 42, ' Customer@Example.test ', true ), 'Valid link' );
	sale06_check( ! $verify->confirm( $store->token, 42, 'customer@example.test', true ) && 1 === $store->links, 'Single use' );
	try {
		$verify->request( $thread, 6 );
		throw new RuntimeException( 'Expected conflict' );
	} catch ( OperationRejected $error ) {
		sale06_check( 'conflict' === $error->reason && 1 === $store->deliveries, 'Version conflict' );
	}
	$verify->request( $thread, 7 );
	$now = $store->expires;
	sale06_check( ! $verify->confirm( $store->token, 42, 'customer@example.test', true ), 'Expiry boundary' );
}

echo "SALE06 OK synthetic verification and adverse paths passed.\n";
