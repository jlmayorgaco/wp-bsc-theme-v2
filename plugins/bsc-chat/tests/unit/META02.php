<?php
/** Pruebas locales del contrato de canal. */
declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/tests/bootstrap.php';
require_once $root . '/src/Domain/Inbox/Delivery.php';
require_once $root . '/src/Application/Data/InboundEvent.php';
require_once $root . '/src/Application/Data/DeliveryResult.php';
require_once $root . '/src/Ports/ChannelAdapter.php';
require_once $root . '/src/Ports/RichChannelAdapter.php';
require_once $root . '/src/Infrastructure/Meta/Transport.php';

use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Infrastructure\Meta\Transport;
use BSC\Chat\Tests\Fakes\FixedClock;

function check_meta02( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'Contrato META02 incumplido' );
	}
}

$clock = new FixedClock( new DateTimeImmutable( '2026-01-01T00:00:00Z' ) );
$reply = array( 'status' => 200, 'body' => array( 'message_id' => 'remote-test' ) );
$calls = 0;
$transport = new Transport( 'whatsapp', 'v22.0', array( 'account-test' => array( 'destination' => '12345', 'token' => 'opaque-test' ) ), $clock,
	static function ( string $url, string $token, array $payload ) use ( &$reply, &$calls ): array {
		++$calls;
		check_meta02( 'https://graph.facebook.com/v22.0/12345/messages' === $url && 'opaque-test' === $token );
		return $reply;
	}
);
$fixture = json_decode( file_get_contents( $root . '/tests/fixtures/channel-contract.json' ), true, 512, JSON_THROW_ON_ERROR );
$event = $transport->normalize( $fixture );
check_meta02( 'account-test' === $event->account && '2026-01-01T00:00:00+00:00' === $event->occurred_at->format( DATE_ATOM ) );
$result = $transport->send( 'account-test', 'sender-test', 'hola' );
check_meta02( Delivery::Sent === $result->delivery && 'remote-test' === $result->remote_id );
foreach ( array( array( 400, Delivery::Failed ), array( 429, Delivery::Pending ), array( 0, Delivery::Uncertain ), array( 302, Delivery::Failed ), array( 200, Delivery::Uncertain ) ) as [$status, $expected] ) {
	$reply = array( 'status' => $status, 'body' => array() );
	check_meta02( $expected === $transport->send( 'account-test', 'sender-test', 'hola' )->delivery );
}
$reply = array( 'status' => 200, 'body' => array( 'message_id' => 'remote-test', 'unexpected' => true ) );
check_meta02( Delivery::Uncertain === $transport->send( 'account-test', 'sender-test', 'hola' )->delivery );
$instagram = new Transport( 'instagram', 'v22.0', array( '12345' => array( 'destination' => '12345', 'token' => 'opaque' ) ), $clock,
	static fn() => array( 'status' => 200, 'body' => array( 'message_id' => 'ig-1' ) )
);
check_meta02( 'ig-1' === $instagram->send( '12345', 'sender-test', 'hola' )->remote_id );
$before = $calls;
check_meta02( Delivery::Failed === $transport->send( 'other-account', 'sender-test', 'hola' )->delivery && $before === $calls );
$reply = array( 'status' => 200, 'location' => 'https://invalid.test', 'body' => array( 'message_id' => 'remote-test' ) );
check_meta02( Delivery::Uncertain === $transport->send( 'account-test', 'sender-test', 'hola' )->delivery );
$missing = new Transport( 'whatsapp', 'v22.0', array( 'account-test' => array( 'destination' => '12345', 'token' => '' ) ), $clock,
	static function ( string $url, string $token, array $payload ): array {
		throw new RuntimeException( 'No debe invocarse' );
	}
);
check_meta02( Delivery::Failed === $missing->send( 'account-test', 'sender-test', 'hola' )->delivery );
$timeout = new Transport( 'whatsapp', 'v22.0', array( 'account-test' => array( 'destination' => '12345', 'token' => 'opaque' ) ), $clock,
	static function ( string $url, string $token, array $payload ): array {
		throw new RuntimeException( 'timeout' );
	}
);
check_meta02( Delivery::Uncertain === $timeout->send( 'account-test', 'sender-test', 'hola' )->delivery );
try {
	$transport->normalize( $fixture + array( 'url' => 'https://invalid.test' ) );
	throw new RuntimeException( 'Se aceptó un destino del cliente' );
} catch ( InvalidArgumentException $expected ) {
}
echo "META02 OK\n";
