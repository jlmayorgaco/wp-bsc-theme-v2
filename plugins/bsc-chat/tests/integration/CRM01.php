<?php
declare(strict_types=1);

use BSC\Chat\Application\Loyalty\SaveRoutine;
use BSC\Chat\Application\Loyalty\CustomerSummary;
use BSC\Chat\Application\OperationRejected;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	}
} );
function crm01_check( bool $ok ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'CRM01 assertion failed' );
	}
}
for ( $round = 0; $round < 2; ++$round ) {
	$state = array( 'revision' => 0, 'profile' => null );
	$read = static function ( array $scope ) use ( &$state ): ?array {
		return 42 === $scope['customer'] ? $state : null;
	};
	$write = static function ( array $scope, int $revision, ?array $payload ) use ( &$state ): ?int {
		if ( 42 !== $scope['customer'] ) {
			return null;
		}
		if ( $revision !== $state['revision'] ) {
			throw new OperationRejected( 'conflict' );
		}
		$state = array( 'revision' => $revision + 1, 'profile' => $payload );
		return $revision + 1;
	};
	$save = new SaveRoutine( $write );
	$summary = new CustomerSummary( $read );
	$scope = array( 'customer' => 42 );
	crm01_check( 1 === $save->handle( $scope, 0, array( 'texture' => 'light', 'fragrance' => 'free' ), array( 1 ), array( 2 ), true ) );
	crm01_check( 'light' === $summary->handle( $scope )['profile']['preferences']['texture'] );
	crm01_check( 2 === $save->handle( $scope, 1, array( 'texture' => 'rich' ), array(), array( 2 ), true ) );
	foreach ( array(
		static fn() => $save->handle( $scope, 1, array(), array(), array(), true ),
		static fn() => $save->handle( $scope, 2, array( 'clinical' => 'private' ), array(), array(), true ),
		static fn() => $save->handle( $scope, 2, array(), array(), array(), false ),
		static fn() => $summary->handle( array( 'customer' => 43 ) ),
	) as $attack ) {
		try {
			$attack();
			throw new RuntimeException( 'Expected rejection' );
		} catch ( OperationRejected $expected ) {
			crm01_check( true );
		}
	}
	crm01_check( 3 === $save->handle( $scope, 2, array(), array(), array(), false, true ) );
	crm01_check( null === $summary->handle( $scope )['profile'] );
}
echo "CRM01 OK synthetic normal and adverse paths.\n";
