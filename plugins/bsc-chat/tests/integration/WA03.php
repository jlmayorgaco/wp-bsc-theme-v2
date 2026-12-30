<?php
/** Identidad privada de WhatsApp con transporte y canje en memoria. */
declare(strict_types=1);

use BSC\Chat\Application\Sales\VerifyCustomer;
use BSC\Chat\Application\Sales\WhatsAppIdentity;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
spl_autoload_register( static function ( string $name ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $name, $prefix ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
	}
} );
function wa03_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'WA03: ' . $message );
	}
}
$key = str_repeat( 'k', 32 );
$challenges = array();
$mail = array();
$customer = null;
$issue = static function ( string $thread, int $version, string $email ) use ( &$challenges, $key ): ?array {
	if ( 7 !== $version || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
		return null;
	}
	$token = bin2hex( random_bytes( 32 ) );
	$challenges[ hash( 'sha256', $token ) ] = array( $thread, hash_hmac( 'sha256', strtolower( $email ), $key ) );
	return array( 'token' => $token, 'email' => $email );
};
$send = static function ( string $to, string $subject, string $body ) use ( &$mail ): bool {
	$mail[] = array( $to, $subject, $body );
	return true;
};
$identity = new WhatsAppIdentity( $issue, $send, 'https://example.org/verificar-whatsapp/' );
wa03_check( null === $identity->request( 'thread', 7, 'cliente@example.org' ), 'respuesta pública uniforme' );
wa03_check( 1 === count( $mail ) && str_contains( $mail[0][2], 'https://example.org/verificar-whatsapp/#' ), 'enlace privado enviado al doble' );
preg_match( '/#([a-f0-9]{64})/', $mail[0][2], $match );
$token = $match[1];
$verify = new VerifyCustomer(
	$key, static fn(): int => 1000,
	static fn(): never => throw new LogicException(),
	static function ( string $digest, string $fp, int $account, int $now ) use ( &$challenges, &$customer ): bool {
		$row = $challenges[ $digest ] ?? null;
		if ( null === $row || ! hash_equals( $row[1], $fp ) || $account < 1 || 1000 !== $now ) {
			return false;
		}
		unset( $challenges[ $digest ] );
		$customer = array( $row[0], $account );
		return true;
	}
);
wa03_check( ! $verify->confirm( $token, 12, 'otro@example.org', true ), 'correo distinto rechazado' );
wa03_check( ! $verify->confirm( $token, 12, 'cliente@example.org', false ), 'consentimiento obligatorio' );
wa03_check( $verify->confirm( $token, 12, 'cliente@example.org', true ), 'canje válido' );
wa03_check( array( 'thread', 12 ) === $customer, 'identidad asociada al hilo' );
wa03_check( ! $verify->confirm( $token, 12, 'cliente@example.org', true ), 'reutilización rechazada' );
$identity->request( 'thread', 8, 'cliente@example.org' );
$identity->request( 'thread', 7, 'correo inválido' );
( new WhatsAppIdentity( $issue, $send, 'http://example.org/' ) )->request( 'thread', 7, 'cliente@example.org' );
wa03_check( 1 === count( $mail ), 'entradas inválidas y HTTP no envían' );
( new WhatsAppIdentity( static fn(): never => throw new RuntimeException(), $send, 'https://example.org/' ) )->request( 'thread', 7, 'cliente@example.org' );
echo "WA03 OK\n";
