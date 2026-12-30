<?php
/**
 * Pruebas sintéticas de operación y recuperación.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Operations\HealthQueries;
use BSC\Chat\Application\Operations\PauseChannel;
use BSC\Chat\Application\Operations\Reconcile;
use BSC\Chat\Http\ChannelsController;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\OpsController;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\Queue\Watchdog;
use BSC\Chat\Ports\OperationsStore;
use BSC\Chat\Ports\TeamAccess;

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
$src = dirname( __DIR__, 2 ) . '/src/';
spl_autoload_register(
	static function ( string $class ) use ( $src ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			require_once $src . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);

function ops01_check( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'ops01_assertion_failed' );
	}
}

final class Ops01Store implements OperationsStore {
	public array $states = array();
	public bool $connected = true;
	public bool $review = false;
	public int $lag = 0;
	public int $failed = 0;

	public function state( int $account, int $team, string $channel ): array {
		return $this->states[ "$account:$team:$channel" ] ?? array( 'version' => 1, 'paused' => true, 'checked_at' => '2026-01-01T00:00:00Z' );
	}

	public function metrics( int $account, int $team, string $channel ): array {
		return array(
			'queue_lag_seconds' => $this->lag,
			'failed_jobs' => $this->failed,
			'review' => $this->review,
			'connected' => $this->connected,
			'inbound' => true,
			'checked_at' => '2026-01-01T00:00:00Z',
		);
	}

	public function pause( int $account, int $team, string $channel, int $version, bool $paused, int $actor ): int {
		if ( $version !== $this->state( $account, $team, $channel )['version'] ) {
			throw new OperationRejected( 'conflict' );
		}
		$this->states[ "$account:$team:$channel" ] = array( 'version' => $version + 1, 'paused' => $paused, 'checked_at' => '2026-01-01T00:00:00Z' );
		return $version + 1;
	}
}

$store = new Ops01Store();
$calls = array();
$complete = true;
$task = static function ( int $account, int $team, string $channel, int $limit ) use ( &$calls, &$complete ): bool {
	$calls[] = array( $account, $team, $channel, $limit );
	return $complete;
};
$reconcile = new Reconcile( $task, $task, $task );
$pause = new PauseChannel( $store, $reconcile );
$health = new HealthQueries( $store );
ops01_check( $health->status( 1, 2, 'whatsapp', 'manual' )['outbound_paused'] );
$result = $pause->handle( 1, 2, 'whatsapp', 7, 1, false );
ops01_check( 'completed' === $result['state'] && 3 === count( $calls ) );
ops01_check( ! $store->state( 1, 2, 'whatsapp' )['paused'] );
$pause->handle( 1, 2, 'whatsapp', 7, 2, true );
ops01_check( $store->state( 1, 2, 'whatsapp' )['paused'] && 3 === count( $calls ) );
ops01_check( $health->channels( 1, 2, array( 'whatsapp' ) )['items'][0]['inbound'] );
$complete = false;
try {
	$pause->handle( 1, 2, 'whatsapp', 7, 3, false );
	throw new RuntimeException( 'resume_should_fail' );
} catch ( OperationRejected $error ) {
	ops01_check( 'conflict' === $error->reason );
}
ops01_check( $store->state( 1, 2, 'whatsapp' )['paused'] );
$complete = true;
$store->connected = false;
try {
	$pause->handle( 1, 2, 'whatsapp', 7, 3, false );
	throw new RuntimeException( 'disconnected_resume_should_fail' );
} catch ( OperationRejected $error ) {
	ops01_check( 'conflict' === $error->reason );
}
try {
	$pause->handle( 1, 2, 'whatsapp', 7, 2, false );
	throw new RuntimeException( 'stale_should_fail' );
} catch ( OperationRejected $error ) {
	ops01_check( 'conflict' === $error->reason );
}
$signals = array();
$watch = new Watchdog( $store, $reconcile, static function ( int $a, int $t, string $c, string $reason ) use ( &$signals ): void { $signals[] = $reason; } );
ops01_check( ! $watch->sweep( 1, 2, 'whatsapp', 10 ) && 'channel_unavailable' === end( $signals ) );
$store->connected = true;
$store->review = true;
$store->lag = 400;
ops01_check( ! $watch->sweep( 1, 2, 'whatsapp', 10 ) && 'queue_stalled' === end( $signals ) );
$store->failed = 1;
ops01_check( ! $watch->sweep( 1, 2, 'whatsapp', 10 ) && 'job_review' === end( $signals ) );
try {
	$reconcile->run( 1, 2, 'whatsapp', 1001 );
	throw new RuntimeException( 'limit_should_fail' );
} catch ( OperationRejected $error ) {
	ops01_check( 'invalid_request' === $error->reason );
}

$access = new class implements TeamAccess {
	public function session_active( int $user_id ): bool { return true; }
	public function member( int $user_id, int $account, int $team, string $channel ): bool { return 7 === $user_id && 1 === $account && 2 === $team && 'whatsapp' === $channel; }
	public function capable( int $user_id, string $capability ): bool { return 'bsc_chat_configure' === $capability; }
};
$policy = new TeamPolicy( $access );
$routes = ( new ReflectionClass( Routes::class ) )->newInstanceWithoutConstructor();
( new ChannelsController( $health, 1, 2, array( 'whatsapp', 'instagram' ), $policy ) )->bind( $routes );
( new OpsController( $health, $pause, 1, 2, 'whatsapp', 'manual' ) )->bind( $routes );
$bindings = ( new ReflectionProperty( Routes::class, 'bindings' ) )->getValue( $routes );
try {
	$bindings['Channels_status']['scope']( 7 );
	throw new RuntimeException( 'foreign_channel_should_fail' );
} catch ( Errors $error ) {}
try {
	$bindings['Ops_pause']['scope']( 7, array(), array( 'channel' => 'instagram' ) );
	throw new RuntimeException( 'foreign_pause_should_fail' );
} catch ( Errors $error ) {}
ops01_check( 'whatsapp' === $bindings['Ops_pause']['scope']( 7, array(), array( 'channel' => 'whatsapp' ) )['channel'] );
echo "OPS01 OK\n";
