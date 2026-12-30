<?php
/** Pruebas del reloj de ventana de 24 horas. */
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
require_once $root . '/tests/Fakes/FixedClock.php';
require_once $root . '/src/Application/Inbox/WindowStatus.php';

use BSC\Chat\Application\Inbox\WindowStatus;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Tests\Fakes\FixedClock;

function check_cx07( bool $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'Contrato CX07 incumplido: ' . $what );
	}
}

$utc    = new DateTimeZone( 'UTC' );
$clock  = new FixedClock( new DateTimeImmutable( '2026-03-10T12:00:00Z' ) );
$rule   = array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array() );
$policy = new ChannelPolicy( $clock, array( 'whatsapp' => array( 'a' => $rule ), 'instagram' => array( 'a' => $rule ) ) );
$status = new WindowStatus( $policy, $clock);
$at     = static fn( string $t ): DateTimeImmutable => new DateTimeImmutable( $t, $utc );

// Normal: mensaje de hace 5 horas, quedan 19.
$r = $status->for_thread( 'whatsapp', 'a', 's', $at( '2026-03-10T07:00:00Z' ) );
check_cx07( 'open' === $r['state'] && 'text' === $r['can_send'] && 68400 === $r['seconds_left'] && '2026-03-11T07:00:00Z' === $r['closes_at'], 'normal' );

// A dos horas del cierre y un segundo antes de ese umbral.
$r = $status->for_thread( 'whatsapp', 'a', 's', $at( '2026-03-09T14:00:00Z' ) );
check_cx07( 'closing' === $r['state'] && 7200 === $r['seconds_left'] && 'text' === $r['can_send'], 'dos horas' );
$r = $status->for_thread( 'instagram', 'a', 's', $at( '2026-03-09T14:00:01Z' ) );
check_cx07( 'open' === $r['state'] && 7201 === $r['seconds_left'], 'sobre el umbral' );

// Vencida por canal.
$r = $status->for_thread( 'whatsapp', 'a', 's', $at( '2026-03-09T10:00:00Z' ) );
check_cx07( 'closed' === $r['state'] && 'template' === $r['can_send'] && 0 === $r['seconds_left'] && '2026-03-10T10:00:00Z' === $r['closes_at'], 'whatsapp vencida' );
$r = $status->for_thread( 'instagram', 'a', 's', $at( '2026-03-09T10:00:00Z' ) );
check_cx07( 'closed' === $r['state'] && 'none' === $r['can_send'] && 'window_closed' === $r['reason'] && '2026-03-10T10:00:00Z' === $r['closes_at'], 'instagram vencida' );

// Justo en el límite: a las 24 h exactas ya está cerrada; un segundo antes, abierta.
$r = $status->for_thread( 'whatsapp', 'a', 's', $at( '2026-03-09T12:00:00Z' ) );
check_cx07( 'closed' === $r['state'] && 'template' === $r['can_send'] && '2026-03-10T12:00:00Z' === $r['closes_at'], 'limite exacto' );
$r = $status->for_thread( 'whatsapp', 'a', 's', $at( '2026-03-09T12:00:01Z' ) );
check_cx07( 'closing' === $r['state'] && 1 === $r['seconds_left'] && 'text' === $r['can_send'], 'un segundo antes' );

// Cambio de día y zona: un instante con desfase se normaliza a UTC.
$clock->set( $at( '2026-03-11T00:30:00Z' ) );
$r = $status->for_thread( 'whatsapp', 'a', 's', new DateTimeImmutable( '2026-03-10T19:00:00-05:00' ) );
check_cx07( 'open' === $r['state'] && 84600 === $r['seconds_left'] && '2026-03-12T00:00:00Z' === $r['closes_at'], 'zona' );
$r = $status->for_thread( 'whatsapp', 'a', 's', $at( '2026-03-10T23:59:59Z' ) );
check_cx07( '2026-03-11T23:59:59Z' === $r['closes_at'] && 'open' === $r['state'], 'cambio de dia' );

// Sin mensaje de la clienta, mensaje en el futuro, cuenta sin política y web.
$clock->set( $at( '2026-03-10T12:00:00Z' ) );
check_cx07( 'closed' === $status->for_thread( 'instagram', 'a', 's', null )['state'] && 'none' === $status->for_thread( 'instagram', 'a', 's', null )['can_send'], 'sin mensaje' );
$r = $status->for_thread( 'whatsapp', 'a', 's', $at( '2026-03-10T12:00:01Z' ) );
check_cx07( 'closed' === $r['state'] && 'template' === $r['can_send'] && '2026-03-11T12:00:01Z' === $r['closes_at'], 'futuro' );
$r = $status->for_thread( 'whatsapp', 'otra', 's', $at( '2026-03-10T11:00:00Z' ) );
check_cx07( 'closed' === $r['state'] && 'none' === $r['can_send'], 'sin politica' );
$r = $status->for_thread( 'web', 'a', 's', null );
check_cx07( 'none' === $r['state'] && 'text' === $r['can_send'] && null === $r['closes_at'] && null === $r['seconds_left'], 'web' );
$r = $status->for_thread( 'web', 'a', 's', $at( '2020-01-01T00:00:00Z' ) );
check_cx07( 'none' === $r['state'] && 'text' === $r['can_send'], 'web antigua' );
try {
	$status->for_thread( 'sms', 'a', 's', null );
	check_cx07( false, 'canal desconocido' );
} catch ( InvalidArgumentException $e ) {
	check_cx07( 'invalid_channel' === $e->getMessage(), 'canal desconocido' );
}
echo "CX07 OK\n";
