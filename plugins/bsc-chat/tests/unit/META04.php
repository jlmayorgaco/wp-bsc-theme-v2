<?php
/** Pruebas de Instagram. */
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
require_once $root . '/src/Ports/HumanAgentChannelAdapter.php';
require_once $root . '/src/Infrastructure/Meta/Transport.php';
require_once $root . '/src/Infrastructure/Meta/Instagram.php';

use BSC\Chat\Infrastructure\Meta\Instagram;
use BSC\Chat\Infrastructure\Meta\Transport;
use BSC\Chat\Tests\Fakes\FixedClock;

function check_meta04( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'Contrato META04 incumplido' );
	}
}

$transport = new Transport( 'instagram', 'v22.0', array( '10001' => array( 'destination' => '10001', 'token' => 'test' ) ), new FixedClock( new DateTimeImmutable( '2026-01-01T00:00:00Z' ) ), static function ( string $url, string $token, array $body ): array {
	check_meta04( 'https://graph.instagram.com/v22.0/10001/messages' === $url && 'test' === $token );
	check_meta04( '20001' === $body['recipient']['id'] && 'hola' === $body['message']['text'] );
	return array( 'status' => 200, 'body' => array( 'recipient_id' => '20001', 'message_id' => 'sent1' ) );
} );
$adapter = new Instagram( $transport );
$direct = json_decode( file_get_contents( $root . '/tests/fixtures/ig/direct.json' ), true, 512, JSON_THROW_ON_ERROR );
$comments = json_decode( file_get_contents( $root . '/tests/fixtures/ig/comments.json' ), true, 512, JSON_THROW_ON_ERROR );
$combined = $direct;
$combined['entry'][0]['changes'] = $comments['entry'][0]['changes'];
$events = $adapter->parse( $combined );
check_meta04( 4 === count( $events ) );
check_meta04( 'message.text' === $events[0]->kind && $events[0]->opens_turn );
check_meta04( 'story.reply' === $events[1]->kind && ! $events[1]->opens_turn );
check_meta04( 'message.echo' === $events[2]->kind && ! $events[2]->opens_turn );
check_meta04( 'comment' === $events[3]->kind && ! $events[3]->opens_turn && 'p1' === $events[3]->metadata['parent_id'] );
check_meta04( '20002' === $events[1]->event->sender && '10001' === $events[3]->event->account );
check_meta04( 'story1' === $events[1]->metadata['story_id'] && null === $events[2]->text );
$direct['entry'][0]['messaging'][] = $direct['entry'][0]['messaging'][0];
$direct['entry'][0]['messaging'][] = array( 'sender' => array( 'id' => '20004' ), 'recipient' => array( 'id' => '10001' ), 'timestamp' => 1767225600000, 'postback' => array( 'mid' => 'unknown1', 'text' => 'privado' ) );
$events = $adapter->parse( $direct );
check_meta04( 4 === count( $events ) && 'unsupported' === $events[3]->kind && null === $events[3]->text );
$reaction = array( 'sender' => array( 'id' => '20005' ), 'recipient' => array( 'id' => '10001' ), 'timestamp' => 1767225600000, 'reaction' => array( 'mid' => 'm1', 'action' => 'react' ) );
$direct['entry'][0]['messaging'][] = $reaction;
$direct['entry'][0]['messaging'][] = $reaction;
$direct['entry'][0]['messaging'][0]['message']['referral'] = array( 'ad_id' => 'ad1' );
$direct['entry'][0]['messaging'][1]['message']['reply_to']['story'] = array();
$direct['entry'][] = array( 'id' => '10002', 'messaging' => $direct['entry'][0]['messaging'] );
$direct['entry'][0]['messaging'][] = array( 'sender' => array( 'id' => '20006' ), 'recipient' => array( 'id' => '10002' ), 'timestamp' => 1767225600000, 'message' => array( 'mid' => 'bad', 'text' => 'privado' ) );
$events = $adapter->parse( $direct );
check_meta04( 5 === count( $events ) && 'ad1' === $events[0]->metadata['ad_id'] && 'story.reply' === $events[1]->kind );
check_meta04( 'reaction' === $events[4]->kind && 'm1' === $events[4]->metadata['message_id'] && ! $events[4]->opens_turn );
try {
	$adapter->parse( array( 'object' => 'other', 'entry' => array() ) );
	throw new RuntimeException( 'Se aceptó un lote inválido' );
} catch ( InvalidArgumentException $expected ) {
}
$direct['entry'][0]['messaging'][0]['message']['mid'] = 'm/abc+=';
$direct['entry'][0]['messaging'][0]['timestamp'] = '1767225600000';
check_meta04( 'm/abc+=' === $adapter->parse( $direct )[0]->event->message_id );
check_meta04( 'sent1' === $adapter->send( '10001', '20001', 'hola' )->remote_id );
check_meta04( 'failed' === $adapter->send( '10002', '20001', 'hola' )->delivery->value );
echo "META04 OK\n";
