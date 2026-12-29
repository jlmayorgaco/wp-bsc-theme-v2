<?php
/** Conexión guiada con reloj, evidencia y proveedor dobles. */
declare(strict_types=1);
if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) { exit( 1 ); }
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		require_once dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	}
} );
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Operations\ConnectionCheck;
use BSC\Chat\Application\Operations\ChannelChecklist;
use BSC\Chat\Http\ChannelSetupController;

function ops13_check( bool $ok ): void {
	if ( ! $ok ) { throw new RuntimeException( 'ops13_assertion_failed' ); }
}
$now = 1000;
$records = array();
$calls = 0;
$result = array( 'identity' => 'wrong_account', 'credentials' => 'ok', 'permissions' => 'missing_permission', 'subscription' => 'unverified', 'template' => 'rejected' );
$check = new ConnectionCheck(
	static function ( array $scope, string $fp ) use ( &$records ): array { return $records[ $scope['channel'] . $scope['environment'] . $scope['purpose'] . $scope['account'] . $fp ] ?? array(); },
	static function ( array $scope, string $fp, array $rows ) use ( &$records ): void { $records[ $scope['channel'] . $scope['environment'] . $scope['purpose'] . $scope['account'] . $fp ] = $rows; },
	static fn(): array => array( 'environment' => array( 'at' => 1000, 'result' => 'ok' ), 'queue' => array( 'at' => 1000, 'result' => 'stopped' ) ),
	static function ( array $scope, string $fp ) use ( &$calls, &$result ): array { ++$calls; return $result; },
	static function () use ( &$now ): int { return $now; },
	100
);
$scope = array( 'channel' => 'whatsapp', 'environment' => 'local', 'purpose' => 'support', 'account' => 'account-1' );
$fp = ConnectionCheck::fingerprint( array( 'identity' => 'account-1', 'version' => 'v1', 'token' => 'synthetic' ), str_repeat( 'k', 32 ) );
$rotated = ConnectionCheck::fingerprint( array( 'identity' => 'account-1', 'version' => 'v1', 'token' => 'rotated' ), str_repeat( 'k', 32 ) );
foreach ( array( array( false, true ), array( true, false ) ) as $permissions ) {
	try { $check->verify_remote( $scope, $fp, ...$permissions ); throw new RuntimeException( 'expected_forbidden' ); }
	catch ( OperationRejected $error ) { ops13_check( 'forbidden' === $error->reason ); }
}
ops13_check( 0 === $calls );
$public = $check->verify_remote( $scope, $fp, true, true );
$states = array_column( $public['steps'], 'state', 'id' );
ops13_check( 'wrong_account' === $states['identity'] && 'missing_permission' === $states['permissions']
	&& 'stopped' === $states['queue'] && 'unverified' === $states['subscription'] && 'rejected' === $states['template'] && ! $public['ready'] );
ops13_check( ! str_contains( json_encode( $public, JSON_THROW_ON_ERROR ), $fp ) );
ops13_check( 'pending' === array_column( $check->inspect( $scope, $rotated, true )['steps'], 'state', 'id' )['identity'] );
$other = $scope; $other['environment'] = 'staging';
ops13_check( 'pending' === array_column( $check->inspect( $other, $fp, true )['steps'], 'state', 'id' )['identity'] );
$now = 1100;
ops13_check( 'expired' === array_column( $check->inspect( $scope, $fp, true )['steps'], 'state', 'id' )['identity'] );
$list = new ChannelChecklist( static fn(): ?string => null, static fn( string $id ): string => $id, static fn(): array => array() );
$controller = new ChannelSetupController( $list, 1, 2, array( 'whatsapp', 'instagram' ), static fn(): bool => true, null, $check,
	static fn( string $channel ): array => array( 'scope' => array_merge( $scope, array( 'channel' => $channel ) ), 'fingerprint' => $fp, 'remote_action' => false ) );
$method = new ReflectionMethod( $controller, 'checklist' );
$data = $method->invoke( $controller );
ops13_check( 3 === count( $data['channels'] ) && isset( $data['deepseek'] ) && ! $data['deepseek']['remote_action'] );
ops13_check( ! str_contains( json_encode( $data, JSON_THROW_ON_ERROR ), 'synthetic' ) );
echo "OPS13 OK\n";
