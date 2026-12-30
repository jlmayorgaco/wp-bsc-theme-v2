<?php
/** Pruebas locales de WhatsApp. @package BSC\Chat */
declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/tests/bootstrap.php';
require_once $root . '/src/Domain/Inbox/Delivery.php';
require_once $root . '/src/Application/Data/InboundEvent.php';
require_once $root . '/src/Application/Data/ChannelEvent.php';
require_once $root . '/src/Application/Data/DeliveryResult.php';
require_once $root . '/src/Ports/ChannelAdapter.php';
require_once $root . '/src/Ports/RichChannelAdapter.php';
require_once $root . '/src/Ports/BatchAdapter.php';
require_once $root . '/src/Infrastructure/Meta/Transport.php';
require_once $root . '/src/Infrastructure/Meta/WhatsApp.php';

use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Infrastructure\Meta\Transport;
use BSC\Chat\Infrastructure\Meta\WhatsApp;
use BSC\Chat\Tests\Fakes\FixedClock;

function check_meta03( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'Contrato META03 incumplido' );
	}
}

$calls = array();
$transport = new Transport( 'whatsapp', 'v22.0', array(
	'1001' => array( 'destination' => '1001', 'token' => 'test-a' ),
	'1002' => array( 'destination' => '1002', 'token' => 'test-b' ),
), new FixedClock( new DateTimeImmutable( '2026-01-01T00:00:00Z' ) ),
	static function ( string $url, string $token, array $payload ) use ( &$calls ): array {
		$calls[] = array( $url, $token, $payload );
		return array( 'status' => 200, 'body' => array( 'messaging_product' => 'whatsapp', 'messages' => array( array( 'id' => 'sent-test' ) ) ) );
	}
);
$adapter = new WhatsApp( $transport );
$text = json_decode( file_get_contents( $root . '/tests/fixtures/wa/text.json' ), true, 512, JSON_THROW_ON_ERROR );
$status = json_decode( file_get_contents( $root . '/tests/fixtures/wa/status.json' ), true, 512, JSON_THROW_ON_ERROR );
$batch = array( 'entry' => array_merge( $text['entry'], $status['entry'] ) );
$events = $adapter->parse( $batch );
check_meta03( 3 === count( $events ) && $events[0]->opens_turn && $events[1]->opens_turn && ! $events[2]->opens_turn );
check_meta03( 'opaque-a' === $events[0]->event->sender && 'opaque-b' === $events[1]->event->sender && 'opaque-c' === $events[2]->event->sender );
check_meta03( '1002' === $events[2]->event->account && 'status.read' === $events[2]->kind && 'ad-a' === $events[0]->metadata['source_id'] );
check_meta03( ! isset( $events[0]->metadata['ctwa_clid'] ) );
check_meta03( $events[2]->event->event_id === $adapter->parse( $batch )[2]->event->event_id );
$changed = $text;
$changed['entry'][0]['changes'][0]['value']['messages'][0]['timestamp'] = '1735689609';
$changed['entry'][0]['changes'][0]['value']['messages'][0]['referral']['ctwa_clid'] = 'click-test';
$again = $adapter->parse( $changed )[0];
check_meta03( $events[0]->event->event_id === $again->event->event_id && 'click-test' === $again->metadata['ctwa_clid'] );
$changed['entry'][0]['changes'][0]['value']['messages'][0]['from'] = 'other-customer';
check_meta03( 'other-customer' === $adapter->parse( $changed )[0]->event->sender );
$changed['entry'][0]['changes'][0]['value']['messages'][0]['timestamp'] = '9999999999';
try {
	$adapter->parse( $changed );
	throw new RuntimeException( 'Fecha futura aceptada' );
} catch ( InvalidArgumentException $expected ) {
}
$text['entry'][0]['changes'][0]['value']['messages'][0]['type'] = 'image';
$unknown = $adapter->parse( $text )[0];
check_meta03( $unknown->needs_review && ! $unknown->opens_turn && null === $unknown->text );
check_meta03( Delivery::Sent === $adapter->send( '1002', 'opaque-c', 'Hola' )->delivery );
check_meta03( 'test-b' === $calls[0][1] && 'opaque-c' === $calls[0][2]['to'] );
check_meta03( 'https://graph.facebook.com/v22.0/1002/messages' === $calls[0][0] && 'whatsapp' === $calls[0][2]['messaging_product'] && 'Hola' === $calls[0][2]['text']['body'] );
check_meta03( Delivery::Failed === $adapter->send( '9999', 'opaque-c', 'Hola' )->delivery && 1 === count( $calls ) );
$status['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = '9999';
try {
	$adapter->parse( $status );
	throw new RuntimeException( 'Cuenta desconocida aceptada' );
} catch ( InvalidArgumentException $expected ) {
}
echo "META03 OK\n";
