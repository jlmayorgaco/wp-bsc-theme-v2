<?php
/** Contrato firmado de adjuntos de Instagram sin red. */
declare(strict_types=1);
if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) { exit( 1 ); }
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) { require_once $file; }
	}
} );
use BSC\Chat\Infrastructure\Meta\Instagram;
use BSC\Chat\Infrastructure\Meta\Transport;
use BSC\Chat\Infrastructure\Meta\Signature;
use BSC\Chat\Infrastructure\Meta\EventCodec;
use BSC\Chat\Ports\Clock;

function check_ig_media( bool $condition ): void {
	if ( ! $condition ) { throw new RuntimeException( 'IA91: contrato incumplido' ); }
}
$clock = new class implements Clock {
	public function now(): DateTimeImmutable { return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ); }
};
$transport = new Transport( 'instagram', 'v22.0', array( '123' => array( 'destination' => '123', 'token' => 'test-token' ) ), $clock, static function () { throw new RuntimeException( 'network forbidden' ); } );
$adapter = new Instagram( $transport );
foreach ( array( 'image', 'audio' ) as $type ) {
	$raw = json_encode( array( 'object' => 'instagram', 'entry' => array( array( 'id' => '123', 'messaging' => array( array(
		'sender' => array( 'id' => '456' ), 'recipient' => array( 'id' => '123' ), 'timestamp' => time() * 1000,
		'message' => array( 'mid' => 'mid.test', 'attachments' => array( array( 'type' => $type, 'payload' => array( 'url' => 'https://scontent.cdninstagram.com/private?secret=test' ) ) ) ),
	) ) ) ) ), JSON_THROW_ON_ERROR );
	$signature = 'sha256=' . hash_hmac( 'sha256', $raw, 'test-secret' );
	check_ig_media( Signature::valid( $raw, $signature, 'test-secret' ) );
	check_ig_media( ! Signature::valid( $raw . ' ', $signature, 'test-secret' ) );
	$events = $adapter->parse( json_decode( $raw, true, 16, JSON_THROW_ON_ERROR ) );
	check_ig_media( 1 === count( $events ) && 'message.attachment' === $events[0]->kind && $events[0]->needs_review && ! $events[0]->opens_turn );
	check_ig_media( array( 'attachment_type' => $type ) === $events[0]->metadata && null === EventCodec::voice_ref( $events[0] ) );
}
echo "IA91 OK\n";
