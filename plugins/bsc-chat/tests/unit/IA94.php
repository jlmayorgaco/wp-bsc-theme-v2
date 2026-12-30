<?php
/** Evidencia web sin datos personales ni acceso a WordPress. */
declare(strict_types=1);
if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) { exit( 1 ); }
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) { require_once $file; }
	}
} );
use BSC\Chat\Infrastructure\Web\WebEvidence;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Domain\Inbox\Delivery;
function check_web_evidence( bool $ok ): void { if ( ! $ok ) { throw new RuntimeException( 'IA94: contrato incumplido' ); } }
$live = false; $data = array(); $now = 1760000000;
$service = new WebEvidence(
	static function () use ( &$live ): bool { return $live; },
	static function () use ( &$data ): array { return $data; },
	static function ( array $value ) use ( &$data ): void { $data = $value; },
	static function () use ( &$now ): int { return $now; }
);
$sent = new DeliveryResult( Delivery::Sent, 'web:0123456789abcdef:1' );
$service->received(); $service->accepted( $sent );
check_web_evidence( array() === $data && null === $service->facts( true )['last_inbound_at'] );
$live = true;
$service->accepted( new DeliveryResult( Delivery::Pending ) );
$service->accepted( new DeliveryResult( Delivery::Sent, 'other:1' ) );
check_web_evidence( array() === $data );
$service->received();
check_web_evidence( array( 'last_inbound_at' => $now ) === $data );
++ $now;
$service->accepted( $sent );
check_web_evidence( array( 'last_inbound_at' => $now - 1, 'last_outbound_at' => $now ) === $data );
$facts = $service->facts( true );
check_web_evidence( true === $facts['pause_covers'] && is_string( $facts['last_inbound_at'] ) && is_string( $facts['last_outbound_at'] ) );
$live = false;
check_web_evidence( null === $service->facts( true )['last_outbound_at'] );
$now += 86500;
check_web_evidence( null === $service->facts( true )['last_inbound_at'] && null === $service->facts( true )['last_outbound_at'] );
$live = true; $data['last_outbound_at'] = $now + 60;
check_web_evidence( null === $service->facts( true )['last_outbound_at'] );
echo "IA94 OK\n";
