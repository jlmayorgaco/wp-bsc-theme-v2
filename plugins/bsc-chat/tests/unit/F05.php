<?php
/** Security primitives, using synthetic keys and an atomic store double. */
declare(strict_types=1);

use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Security\Redaction;
use BSC\Chat\Infrastructure\Security\RateLimiter;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

foreach ( array( 'Encryption', 'Redaction', 'RateLimiter' ) as $class ) {
	require_once dirname( __DIR__, 2 ) . '/src/Infrastructure/Security/' . $class . '.php';
}

function check_f05( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function rejects_f05( callable $operation ): void {
	try {
		$operation();
	} catch ( RuntimeException | InvalidArgumentException $error ) {
		return;
	}
	throw new RuntimeException( 'Se esperaba rechazo' );
}

try {
	$old = str_repeat( 'a', 32 );
	$new = str_repeat( 'b', 32 );
	$hash = str_repeat( 'c', 32 );
	$previous = new Encryption( 'v1', array( 'v1' => $old ), $hash );
	$current = new Encryption( 'v2', array( 'v1' => $old, 'v2' => $new ), $hash );
	$context = 'account:1:message';
	$cipher = $previous->encrypt( 'synthetic message', $context );
	check_f05( 'synthetic message' === $current->decrypt( $cipher, $context ), 'Rotación' );
	$fresh = $current->encrypt( 'synthetic message', $context );
	check_f05( str_starts_with( $fresh, 'v2.' ), 'Versión activa' );
	check_f05( $fresh !== $current->encrypt( 'synthetic message', $context ), 'Nonce único' );
	rejects_f05( static fn() => $previous->decrypt( $fresh, $context ) );
	rejects_f05( static fn() => $current->decrypt( $cipher, 'account:2:message' ) );
	rejects_f05( static fn() => $current->decrypt( $cipher . '!', $context ) );
	$parts = explode( '.', $cipher, 2 );
	$bytes = hex2bin( $parts[1] );
	$bytes[0] = chr( ord( $bytes[0] ) ^ 1 );
	rejects_f05( static fn() => $current->decrypt( $parts[0] . '.' . bin2hex( $bytes ), $context ) );
	rejects_f05( static fn() => $current->decrypt( 'v1.AA==', $context ) );
	rejects_f05( static fn() => $current->encrypt( 'synthetic', '' ) );
	rejects_f05( static fn() => new Encryption( 'v1', array( 'v1' => $old ), $old ) );
	check_f05( $current->fingerprint( 'contact', 'account:1' ) !== $current->fingerprint( 'contact', 'account:2' ), 'Alcance' );
	check_f05( $current->fingerprint( 'contact', 'account:1' ) === $previous->fingerprint( 'contact', 'account:1' ), 'HMAC estable' );
	check_f05( 32 === strlen( $current->fingerprint( 'contact', 'account:1' ) ), 'Digest binario' );
	rejects_f05( static fn() => $current->fingerprint( '', 'account:1' ) );
	rejects_f05( static fn() => $current->fingerprint( 'contact', '' ) );
	$redacted = Redaction::error( 'rate_limited', array( 'email' => 'sentinel@example.test', 'token' => 'secret-sentinel', 'account_id' => 1 ) );
	check_f05( ! str_contains( json_encode( $redacted, JSON_THROW_ON_ERROR ), 'sentinel' ), 'Redacción' );
	check_f05( 'unknown' === Redaction::error( 'secret-sentinel', array() )['code'], 'Código cerrado' );
	$job_id = '00000000-0000-4000-8000-000000000001';
	check_f05( array( 'job_id' => $job_id ) === Redaction::job_args( $job_id ), 'Cola solo por referencia' );
	foreach ( array( 'sentinel@example.test', 'secret-sentinel', $job_id . "\n" ) as $input ) {
		rejects_f05( static fn() => Redaction::job_args( $input ) );
	}
	rejects_f05( static fn() => serialize( $current ) );
	check_f05( ! str_contains( print_r( $current, true ), $old ), 'Depuración de claves' );
	$counts = array();
	$consume = static function ( string $account, string $sender, int $limit, int $seconds ) use ( &$counts ): bool {
		$key = $account . ':' . $sender;
		$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
		return $counts[ $key ] <= $limit;
	};
	$limiter = new RateLimiter( $consume, $current, 2, 60 );
	check_f05( $limiter->allow( 1, 'sentinel@example.test' ), 'Primer acceso' );
	check_f05( $limiter->allow( 1, 'sentinel@example.test' ), 'Segundo acceso' );
	check_f05( ! $limiter->allow( 1, 'sentinel@example.test' ), 'Límite' );
	check_f05( $limiter->allow( 2, 'sentinel@example.test' ), 'Cuenta independiente' );
	check_f05( ! str_contains( implode( ',', array_keys( $counts ) ), 'sentinel' ), 'Claves seudónimas' );
	check_f05( ! $limiter->allow( 0, 'sender' ) && ! $limiter->allow( 1, '' ), 'Entrada inválida' );
	$failed_store = new RateLimiter( static function (): bool {
		throw new RuntimeException( 'secret-sentinel' );
	}, $current, 2, 60 );
	check_f05( ! $failed_store->allow( 1, 'sender' ), 'Fallo cerrado' );
	rejects_f05( static fn() => new RateLimiter( $consume, $current, 0, 60 ) );
	echo "F05 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
