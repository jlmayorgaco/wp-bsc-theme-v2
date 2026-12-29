<?php
/**
 * Prueba aislada del doble Meta, sin WordPress ni base de datos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Infrastructure\Meta\Signature;
use BSC\Chat\Infrastructure\Simulation\MetaSandbox;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
spl_autoload_register( static function ( string $class ) use ( $root ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
} );

function sandbox_check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
}

$id = '12345678-1234-4234-8234-123456789abc';
foreach ( array( 'whatsapp' => 'status.read', 'instagram' => 'message.echo' ) as $channel => $receipt ) {
	$result = MetaSandbox::exchange( $channel, '¿Hay crema?', 'Sí, disponible.', $id );
	sandbox_check( $result === array(
		'channel' => $channel, 'incoming' => '¿Hay crema?', 'reply' => 'Sí, disponible.',
		'status' => 'accepted', 'receipt' => $receipt, 'endpoint' => '/v22.0/{account-id}/messages',
	), $channel . ' exchange' );
	sandbox_check( MetaSandbox::exchange( $channel, '¿Hay crema?', 'Sí, disponible.', $id ) === $result, $channel . ' repeat' );
	$incomingOnly = MetaSandbox::exchange( $channel, 'Hola', '', $id );
	sandbox_check( 'received' === $incomingOnly['status'] && 'Hola' === $incomingOnly['incoming'] && '' === $incomingOnly['endpoint'], $channel . ' inbound only' );
	$outgoingOnly = MetaSandbox::exchange( $channel, '', 'Hola', $id );
	sandbox_check( 'accepted' === $outgoingOnly['status'] && '' === $outgoingOnly['incoming'] && 'Hola' === $outgoingOnly['reply'] && $receipt === $outgoingOnly['receipt'], $channel . ' outbound only' );
	foreach ( array( 'rate_limit' => 'pending', 'rejected' => 'failed', 'timeout' => 'uncertain', 'server_error' => 'uncertain' ) as $scenario => $status ) {
		$error = MetaSandbox::scenario( $channel, 'Hola', 'Hola de vuelta', $id, $scenario );
		sandbox_check( $error['status'] === $status && '' === $error['receipt'], $channel . ' ' . $scenario );
	}
}
$body = '{"object":"test"}';
$sig = 'sha256=' . hash_hmac( 'sha256', $body, 'test-only' );
sandbox_check( Signature::valid( $body, $sig, 'test-only' ) && ! Signature::valid( $body . ' ', $sig, 'test-only' ), 'signature' );
try {
	MetaSandbox::exchange( 'other', 'Hola', 'Hola', $id );
	throw new RuntimeException( 'invalid channel accepted' );
} catch ( InvalidArgumentException $expected ) {
	// Entrada rechazada.
}
echo "MetaSandbox OK\n";
