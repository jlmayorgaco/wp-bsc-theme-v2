<?php
/** SIM05 · Compra aislada con reloj fijo y transporte que rechaza cualquier llamada. */
declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Simulation\PracticeSession;
use BSC\Chat\Application\Simulation\Run;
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
function sim05_check( bool $condition, string $label ): void {
	if ( ! $condition ) { throw new RuntimeException( 'SIM05: ' . $label ); }
}
$clock = new FixedClock( new DateTimeImmutable( '2026-12-20T12:00:00Z' ) );
$run = Run::start( World::memory_store(), World::factory(), $clock, 'bsc.test', 7, 42, 'America/Bogota', $clock->now() );
$exchange = static function ( ...$args ): array { return \BSC\Chat\Infrastructure\Simulation\MetaSandbox::exchange( ...$args ); };
$i = 0;
$command = static function ( string $role, string $action, string $channel = 'web' ) use ( $run, $exchange, &$i ): array {
	return PracticeSession::command( $run, array(
		'event_id' => 'sim05-' . ++$i, 'expected_version' => $run->describe()['version'],
		'role' => $role, 'command' => 'practice', 'channel' => $channel, 'action' => $action,
	), $exchange )['result'];
};
$command( 'customer', 'product', 'instagram' );
foreach ( array( 'guest', 'add', 'add_second', 'quote' ) as $action ) { $state = $command( 'customer', $action ); }
sim05_check( 80000 === $state['total'] && 2 === count( $state['items'] ), 'dos líneas cotizadas' );
$state = $command( 'supervisor', 'price_change' );
sim05_check( 82000 === $state['total'] && 'cart' === $state['stage'], 'precio exige nueva cotización' );
$state = $command( 'supervisor', 'stock_error' );
sim05_check( 50000 === $state['total'] && 1 === count( $state['items'] ), 'agotado retirado' );
foreach ( array( 'quote', 'confirm', 'new_address', 'wompi' ) as $action ) { $state = $command( 'customer', $action ); }
$state = $command( 'supervisor', 'payment_reject' );
sim05_check( 'payment_failed' === $state['stage'] && 0 === $state['ledger'], 'rechazo sin asiento' );
$command( 'customer', 'wompi' );
$state = $command( 'supervisor', 'wompi_approved' );
sim05_check( 1 === $state['ledger'] && 1 === $state['confirmations'] && 62000 === $state['total'], 'aprobación y envío' );
foreach ( array( 'payment_duplicate', 'payment_late', 'dispatch' ) as $action ) { $state = $command( 'supervisor', $action ); }
$state = $command( 'customer', 'received' );
sim05_check( 'delivered' === $state['stage'], 'entrega' );
$state = $command( 'supervisor', 'refund' );
sim05_check( 'refunded' === $state['payment'] && 1 === $state['refunds'] && 1 === $state['ledger'] && 1 === $state['confirmations'], 'devolución única' );
try {
	$command( 'supervisor', 'refund' );
	throw new RuntimeException( 'SIM05: devolución repetida aceptada' );
} catch ( OperationRejected $error ) {
	sim05_check( 'invalid_request' === $error->reason, 'rechazo de duplicado' );
}
$command( 'supervisor', 'reset' );
$other = PracticeSession::read( $run, array( 'channel' => 'instagram', 'role' => 'customer' ) )['result'];
sim05_check( count( $other['messages'] ) > 0, 'reinicio conserva otro canal' );
$run->end();
echo "SIM05 OK\n";
