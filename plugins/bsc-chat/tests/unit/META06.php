<?php
/** Pruebas de la política de salida. */
declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/src/Ports/Clock.php';
require_once $root . '/src/Application/Data/InboundEvent.php';
require_once $root . '/src/Ports/ChannelPolicy.php';
require_once $root . '/src/Ports/ChannelCapabilities.php';
require_once $root . '/src/Infrastructure/Meta/ChannelPolicy.php';

use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Ports\Clock;

function check_meta06( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'Contrato META06 incumplido' );
	}
}

$clock = new class implements Clock {
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-01-02T00:00:00Z' );
	}
};
$config = array( 'whatsapp' => array( 'account-a' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array( 'order' => array( 'order_ready' ) ) ) ) );
$policy = new ChannelPolicy( $clock, $config );
$grant = array( 'channel' => 'whatsapp', 'account' => 'account-a', 'sender' => 'sender-a', 'purpose' => 'service', 'granted' => true );
$event = new InboundEvent( 'whatsapp', 'account-a', 'sender-a', 'event-a', 'message-a', new DateTimeImmutable( '2026-01-01T00:00:01Z' ) );
$entry = array( 'event' => $event, 'kind' => 'message.text', 'echo' => false, 'private' => true );
$decision = $policy->decide( 'whatsapp', 'account-a', 'sender-a', 'service', null, $grant, array( $entry ) );
check_meta06( $decision['allowed'] && 'window_open' === $decision['reason'] && 'v1' === $decision['version'] );

$make_entry = static function ( string $time, string $account = 'account-a', string $sender = 'sender-a', string $channel = 'whatsapp' ): array {
	return array(
		'event' => new InboundEvent( $channel, $account, $sender, 'event-test', 'message-test', new DateTimeImmutable( $time ) ),
		'kind' => 'message.text', 'echo' => false, 'private' => true,
	);
};
foreach ( array( '2026-01-01T00:00:00Z' => false, '2025-12-31T23:59:59Z' => false, '2026-01-01T00:00:01Z' => true, '2026-01-02T00:00:01Z' => false ) as $time => $allowed ) {
	$result = $policy->decide( 'whatsapp', 'account-a', 'sender-a', 'service', null, $grant, array( $make_entry( $time ) ) );
	check_meta06( $allowed === $result['allowed'] );
}
$fresh = $make_entry( '2026-01-01T23:59:59Z' );
foreach ( array( 'message.image', 'message.audio' ) as $kind ) {
	$media = array( 'kind' => $kind ) + $fresh;
	check_meta06( $policy->decide( 'whatsapp', 'account-a', 'sender-a', 'service', null, $grant, array( $media ) )['allowed'] );
	check_meta06( ! ChannelPolicy::opens_window( 'instagram', $kind ) );
	foreach ( array( array( 'echo' => true ), array( 'private' => false ), $make_entry( '2026-01-01T00:00:00Z' ) ) as $change ) {
		$invalid = array( 'kind' => $kind ) + $change + $media;
		check_meta06( ! $policy->decide( 'whatsapp', 'account-a', 'sender-a', 'service', null, $grant, array( $invalid ) )['allowed'] );
	}
}
foreach ( array( array( 'echo' => true ), array( 'private' => false ), array( 'kind' => 'read' ), array( 'kind' => 'comment' ), array( 'kind' => 'reaction' ) ) as $change ) {
	$result = $policy->decide( 'whatsapp', 'account-a', 'sender-a', 'service', null, $grant, array( $change + $fresh ) );
	check_meta06( ! $result['allowed'] && 'window_closed' === $result['reason'] );
}
foreach ( array( $make_entry( '2026-01-01T23:59:59Z', 'account-b' ), $make_entry( '2026-01-01T23:59:59Z', 'account-a', 'sender-b' ), $make_entry( '2026-01-01T23:59:59Z', 'account-a', 'sender-a', 'instagram' ) ) as $other ) {
	check_meta06( ! $policy->decide( 'whatsapp', 'account-a', 'sender-a', 'service', null, $grant, array( $other ) )['allowed'] );
}
$result = $policy->decide( 'whatsapp', 'account-a', 'sender-a', 'order', 'order_ready', array( 'purpose' => 'order' ) + $grant, array() );
check_meta06( $result['allowed'] && 'template_approved' === $result['reason'] );
check_meta06( ! $policy->decide( 'whatsapp', 'account-a', 'sender-a', 'order', 'order_ready', $grant, array() )['allowed'] );
check_meta06( ! $policy->decide( 'whatsapp', 'account-a', 'sender-a', 'order', 'ORDER_READY', array( 'purpose' => 'order' ) + $grant, array() )['allowed'] );
$result = $policy->decide( 'whatsapp', 'account-b', 'sender-a', 'service', null, $grant, array( $fresh ) );
check_meta06( ! $result['allowed'] && $result['suggest_review'] && 'unknown_policy' === $result['reason'] );
$instagram = new ChannelPolicy( $clock, array( 'instagram' => array( 'account-a' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array() ) ) ) );
$ig_grant = array( 'channel' => 'instagram' ) + $grant;
$ig_event = $make_entry( '2026-01-01T00:00:00Z', 'account-a', 'sender-a', 'instagram' );
check_meta06( ! $instagram->decide( 'instagram', 'account-a', 'sender-a', 'service', null, $ig_grant, array( $ig_event ) )['allowed'] );
check_meta06( ! $instagram->decide( 'instagram', 'account-a', 'sender-a', 'human', null, array( 'purpose' => 'human' ) + $ig_grant, array( $ig_event ) )['allowed'] );
echo "META06 OK\n";
