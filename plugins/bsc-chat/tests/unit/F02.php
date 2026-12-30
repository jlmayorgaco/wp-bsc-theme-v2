<?php
/**
 * Verify the isolated test foundation.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Tests\Fakes\FixedClock;
use BSC\Chat\Tests\RejectingTransport;

require_once __DIR__ . '/../bootstrap.php';

function bsc_f02_check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
}

$clock = new FixedClock( new DateTimeImmutable( '2026-12-18T04:59:59Z' ) );
$bogota = new DateTimeZone( 'America/Bogota' );
bsc_f02_check( '2026-12-17' === $clock->now()->setTimezone( $bogota )->format( 'Y-m-d' ), 'before midnight' );
$clock->set( new DateTimeImmutable( '2026-12-18T05:00:00Z' ) );
bsc_f02_check( '2026-12-18' === $clock->now()->setTimezone( $bogota )->format( 'Y-m-d' ), 'after midnight' );
bsc_f02_check( 'UTC' === $clock->now()->getTimezone()->getName(), 'UTC clock' );

try {
	( new RejectingTransport() )->request( 'https://example.invalid/private', array( 'body' => 'synthetic-private' ) );
	bsc_f02_check( false, 'network must fail' );
} catch ( RuntimeException $error ) {
	bsc_f02_check( 'Network access is disabled in isolated tests.' === $error->getMessage(), 'redacted network error' );
}

$fixture = json_decode( file_get_contents( __DIR__ . '/../fixtures/base.json' ), true, 512, JSON_THROW_ON_ERROR );
bsc_f02_check( true === $fixture['synthetic'], 'synthetic fixture' );
foreach ( array( 'whatsapp', 'instagram', 'woo', 'wompi' ) as $channel ) {
	bsc_f02_check( isset( $fixture[ $channel ] ), 'fixture channel' );
}

echo "F02 OK\n";
