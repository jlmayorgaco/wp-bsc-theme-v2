<?php
/** Práctica integrada: aislamiento, reloj, traspaso y acuses sin red. */
declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Simulation\PracticeSession;
use BSC\Chat\Application\Simulation\Run;
use BSC\Chat\Infrastructure\Simulation\MetaSandbox;
use BSC\Chat\Infrastructure\Simulation\World;
use BSC\Chat\Tests\Fakes\FixedClock;

require_once dirname( __DIR__ ) . '/bootstrap.php';
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) { require_once $file; }
	}
} );
require_once __DIR__ . '/MetaSandbox.php';
require_once __DIR__ . '/Practice.php';

// Escenarios originales de SIM04.
$clock = new FixedClock( new DateTimeImmutable( '2026-12-20T12:00:00Z' ) );
$run   = Run::start( World::memory_store(), World::factory(), $clock, 'bsc.test', 7, 42, 'America/Bogota', $clock->now() );
$events_sent = 0;
$exchange = static function ( ...$args ) use ( &$events_sent ): array {
	++$events_sent;
	return MetaSandbox::exchange( ...$args );
};
$command = static function ( string $role, string $action, string $id, array $extra = array() ) use ( $run, $exchange ): array {
	return PracticeSession::command(
		$run,
		$extra + array(
			'event_id' => $id, 'expected_version' => $run->describe()['version'], 'role' => $role,
			'command' => 'practice', 'channel' => 'instagram', 'action' => $action,
		),
		$exchange
	);
};
$denied = static function ( callable $operation, string $reason = 'invalid_request' ): void {
	try { $operation(); } catch ( OperationRejected $error ) {
		practice_check( $error->reason === $reason, 'rechazo esperado' );
		return;
	}
	throw new RuntimeException( 'Se aceptó un comando no autorizado.' );
};
$denied( fn() => $command( 'customer', 'take', 'take-invalid' ) );
$denied( fn() => $command( 'agent', 'reset', 'reset-invalid' ) );
$denied( fn() => $command( 'customer', 'message', 'url', array( 'text' => 'https://example.invalid' ) ) );
$denied( fn() => $command( 'customer', 'message', 'phone', array( 'text' => '300 123 4567' ) ) );
$denied( fn() => $command( 'customer', 'message', 'address', array( 'text' => 'inbox@example.invalid' ) ) );
$first = $command( 'customer', 'message', 'a', array( 'text' => 'Quiero un protector solar' ) );
$again = $command( 'customer', 'message', 'a', array( 'text' => 'Quiero un protector solar', 'expected_version' => 0 ) );
practice_check( 1 === $events_sent && $again['event']['replayed'] && $first['result'] === $again['result'], 'reintento sin otra entrega' );
$denied( fn() => $command( 'customer', 'product', 'a' ), 'conflict' );
$denied( fn() => $command( 'customer', 'quote', 'stale', array( 'expected_version' => 0 ) ), 'conflict' );
$command( 'customer', 'human', 'b' );
// En pausa el texto se guarda una vez para la asesora, sin entrega ni respuesta.
$client_view = static fn(): array => PracticeSession::read( $run, array( 'channel' => 'instagram', 'role' => 'customer' ) )['result'];
$before      = $client_view()['messages'];
$sent_before = $events_sent;
$command( 'customer', 'message', 'c', array( 'text' => 'Precios' ) );
$held     = $client_view();
$replayed = $command( 'customer', 'message', 'c', array( 'text' => 'Precios', 'expected_version' => 0 ) );
practice_check( array_merge( $before, array( array( 'from' => 'customer', 'text' => 'Precios' ) ) ) === $held['messages'], 'un solo mensaje nuevo de la clienta' );
practice_check( $sent_before === $events_sent && 'agent' === $held['next_role'], 'pausa sin entrega y con turno de la asesora' );
practice_check( $replayed['event']['replayed'] && $held['messages'] === $client_view()['messages'], 'repetir el mensaje en pausa no lo duplica' );
$command( 'agent', 'take', 'd' );
$command( 'agent', 'note', 'e' );
$command( 'agent', 'reply', 'f' );
$command( 'agent', 'resume', 'g' );
$client = PracticeSession::read( $run, array( 'channel' => 'instagram', 'role' => 'customer' ) )['result'];
practice_check( ! in_array( 'note', array_column( $client['messages'], 'from' ), true ) && ! isset( $client['transport'] ), 'sin notas ni metadatos en vista clienta' );
foreach ( $run->events() as $entry ) {
	practice_check( array( 'channel' => 'instagram' ) === PracticeSession::public_event( $entry )['result'], 'diario sin contenido privado' );
}
foreach ( array( 'rate_limit' => 'pending', 'server_error' => 'uncertain', 'timeout' => 'uncertain', 'rejected' => 'failed' ) as $fault => $expected ) {
	$report = $command( 'supervisor', 'meta_' . $fault, 'err-' . $fault )['result'];
	practice_check( $report['transport']['status'] === $expected && 48000 === $report['total'], $fault );
}
$command( 'customer', 'product', 'wa', array( 'channel' => 'whatsapp' ) );
$command( 'supervisor', 'reset', 'reset-ig' );
$state = PracticeSession::states( $run->events() );
practice_check( ! $state['instagram']['messages'] && 2 === count( $state['whatsapp']['messages'] ), 'reinicio por canal' );
$run->end();
function sim04_check( bool $ok, string $label ): void {
	if ( ! $ok ) { throw new RuntimeException( 'SIM04: ' . $label ); }
}
function sim04_reject( callable $operation, string $reason = 'invalid_request' ): void {
	try { $operation(); } catch ( OperationRejected $error ) {
		sim04_check( $reason === $error->reason, 'motivo de rechazo: ' . $error->reason );
		return;
	}
	throw new RuntimeException( 'SIM04: comando aceptado sin permiso' );
}

/** Ejecuta dos historias intercaladas sobre un mismo diario. */
function sim04_scenario(): array {
	$clock = new FixedClock( new DateTimeImmutable( '2026-12-20T12:00:00Z' ) );
	$run = Run::start( World::memory_store(), World::factory(), $clock, 'bsc.test', 7, 42, 'America/Bogota', $clock->now() );
	$calls = 0;
	$exchange = static function ( ...$args ) use ( &$calls ): array {
		++$calls;
		return MetaSandbox::exchange( ...$args );
	};
	$command = static function ( string $channel, string $role, string $action, string $id, array $extra = array() ) use ( $run, $exchange ): array {
		return PracticeSession::command( $run, $extra + array(
			'event_id' => $id, 'expected_version' => $run->describe()['version'], 'role' => $role,
			'command' => 'practice', 'channel' => $channel, 'action' => $action,
		), $exchange );
	};
	$read = static fn( string $channel, string $role ): array => PracticeSession::read( $run, array( 'channel' => $channel, 'role' => $role ) )['result'];
	$denied = static fn( string $channel, string $role, string $action, string $id, array $extra = array() ) => $command( $channel, $role, $action, $id, $extra );
	sim04_reject( fn() => $denied( 'instagram', 'customer', 'take', 'bad-role' ) );
	sim04_reject( fn() => $denied( 'instagram', 'agent', 'reset', 'bad-reset' ) );
	sim04_reject( fn() => $denied( 'instagram', 'customer', 'message', 'bad-text', array( 'text' => 'inbox@example.invalid' ) ) );
	sim04_reject( fn() => $denied( 'instagram', 'customer', 'message', 'bad-phone', array( 'text' => '300 123 4567' ) ) );
	sim04_reject( fn() => $denied( 'instagram', 'customer', 'message', 'bad-url', array( 'text' => 'https://example.invalid' ) ) );
	$first = $command( 'instagram', 'customer', 'message', 'ig-first', array( 'text' => 'Quiero un protector solar' ) );
	$again = $command( 'instagram', 'customer', 'message', 'ig-first', array( 'text' => 'Quiero un protector solar', 'expected_version' => 0 ) );
	sim04_check( 1 === $calls && $again['event']['replayed'] && $first['result'] === $again['result'], 'reintento sin transporte' );
	sim04_reject( fn() => $command( 'instagram', 'customer', 'product', 'ig-first' ), 'conflict' );
	sim04_reject( fn() => $command( 'instagram', 'customer', 'quote', 'stale', array( 'expected_version' => 0 ) ), 'conflict' );
	$command( 'whatsapp', 'customer', 'add', 'wa-add' );
	$wa_before = $read( 'whatsapp', 'customer' );
	$command( 'instagram', 'customer', 'human', 'ig-human' );
	sim04_reject( fn() => $command( 'instagram', 'customer', 'product', 'paused' ) );
	$command( 'instagram', 'agent', 'take', 'ig-take' );
	$command( 'instagram', 'agent', 'note', 'ig-note' );
	$command( 'instagram', 'agent', 'reply', 'ig-reply' );
	$agent = $read( 'instagram', 'agent' );
	$customer = $read( 'instagram', 'customer' );
	sim04_check( in_array( 'note', array_column( $agent['messages'], 'from' ), true ), 'nota visible a asesora' );
	sim04_check( ! in_array( 'note', array_column( $customer['messages'], 'from' ), true ) && ! isset( $customer['transport'], $customer['activity'], $customer['timeline'] ), 'privacidad de clienta' );
	sim04_check( isset( $agent['activity'] ) && ! isset( $agent['timeline'] ), 'actividad solo asesora' );
	foreach ( $agent['activity'] as $activity ) {
		sim04_check( array_keys( $activity ) === array( 'channel', 'count' ) && is_int( $activity['count'] ), 'actividad agregada' );
		$states = PracticeSession::states( $run->events() );
		sim04_check( $activity['count'] === count( $states[ $activity['channel'] ]['messages'] ?? array() ), 'conteo por canal' );
	}
	$command( 'instagram', 'agent', 'resume', 'ig-resume' );
	$command( 'instagram', 'supervisor', 'reset', 'ig-reset' );
	sim04_check( array() === $read( 'instagram', 'customer' )['messages'] && $wa_before['messages'] === $read( 'whatsapp', 'customer' )['messages'], 'reinicio aislado por canal' );
	sim04_check( array() === $read( 'instagram', 'supervisor' )['timeline'], 'historia de Instagram reiniciada' );
	$command( 'instagram', 'customer', 'product', 'ig-new' );
	$command( 'whatsapp', 'customer', 'quote', 'wa-quote' );
	$command( 'whatsapp', 'customer', 'confirm', 'wa-confirm' );
	$command( 'whatsapp', 'customer', 'pay', 'wa-pay' );
	$paid = $read( 'whatsapp', 'supervisor' );
	sim04_check( 1 === $paid['ledger'] && 1 === $paid['confirmations'], 'asiento único' );
	$dupe = $command( 'whatsapp', 'supervisor', 'payment_duplicate', 'wa-duplicate' );
	sim04_check( 1 === $dupe['result']['ledger'] && 1 === $dupe['result']['confirmations'], 'acuse duplicado sin segundo asiento' );
	foreach ( array( 'whatsapp', 'instagram' ) as $channel ) {
		$sent = $read( $channel, 'supervisor' );
		sim04_check( 'accepted' === $sent['transport']['status'], 'envío aceptado ' . $channel );
		$reverse = $command( $channel, 'supervisor', 'receipts_reverse', 'receipt-' . $channel )['result'];
		sim04_check( 'status.read' === $reverse['transport']['receipt'] && $sent['ledger'] === $reverse['ledger'], 'acuse fuera de orden ' . $channel );
	}
	$before = $run->describe()['now'];
	$version = $run->describe()['version'];
	$advance = $run->advance( 'advance-day', $version, 86400 );
	$after = $run->describe()['now'];
	sim04_check( 86400 === ( new DateTimeImmutable( $after ) )->getTimestamp() - ( new DateTimeImmutable( $before ) )->getTimestamp(), 'avance virtual de un día' );
	$replay = $run->advance( 'advance-day', 0, 86400 );
	sim04_check( $replay['replayed'] && $run->describe()['now'] === $after, 'avance idempotente' );
	sim04_reject( fn() => $run->advance( 'advance-day', $version, 1 ), 'conflict' );
	$exports = array();
	foreach ( array( 'whatsapp', 'instagram' ) as $channel ) {
		$supervisor = $read( $channel, 'supervisor' );
		$agent = $read( $channel, 'agent' );
		$customer = $read( $channel, 'customer' );
		sim04_check( ! isset( $agent['timeline'] ) && ! isset( $customer['timeline'] ) && ! isset( $customer['activity'] ), 'proyecciones por rol' );
		foreach ( $supervisor['timeline'] as $i => $row ) {
			sim04_check( array_keys( $row ) === array( 'step', 'role', 'action', 'seconds', 'stage', 'ledger' ) && $i + 1 === $row['step'] && is_int( $row['ledger'] ), 'forma del timeline' );
		}
		$last = end( $supervisor['timeline'] );
		sim04_check( 'advance' === $last['action'] && 'system' === $last['role'] && 86400 === $last['seconds'], 'avance exportado' );
		$exports[ $channel ] = json_encode( $supervisor['timeline'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
		sim04_check( ! str_contains( $exports[ $channel ], 'Nota privada' ) && ! str_contains( $exports[ $channel ], 'ig-first' ), 'exportación sin texto ni IDs' );
	}
	foreach ( $run->events() as $event ) {
		if ( 'practice' === $event['kind'] ) {
			sim04_check( array_keys( PracticeSession::public_event( $event )['result'] ) === array( 'channel' ), 'diario público mínimo' );
		}
	}
	$run->end();
	return $exports;
}

sim04_check( sim04_scenario() === sim04_scenario(), 'exportación determinista' );
echo "SIM04 OK\n";
