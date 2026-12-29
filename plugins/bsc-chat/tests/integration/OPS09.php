<?php
/** Controles locales de salud y trabajo con dobles. */
declare(strict_types=1);

use BSC\Chat\Ports\JobQueue;
use BSC\Chat\Ports\OperationsStore;
use BSC\Chat\Infrastructure\Queue\Worker;
use BSC\Chat\Infrastructure\Queue\Watchdog;
use BSC\Chat\Application\Operations\Reconcile;
use BSC\Chat\Application\Operations\ControlSummary;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		require_once dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	}
} );
function ops09_check( bool $ok ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'ops09_assertion_failed' );
	}
}
final class Ops09Queue implements JobQueue {
	public string $state = 'pending';
	public int $attempts = 0;
	public int $now = 1000;
	public int $until = 0;
	public function claim( string $job_id ): ?string {
		if ( 'pending' !== $this->state || $this->now < $this->until ) {
			return null;
		}
		$this->state = 'leased';
		$this->until = $this->now + 60;
		++$this->attempts;
		return 'token';
	}
	public function begin_transport( string $job_id, string $token ): bool {
		if ( 'leased' !== $this->state || $this->now >= $this->until ) {
			return false;
		}
		$this->state = 'in_flight';
		return true;
	}
	public function finish( string $job_id, string $token, string $outcome ): bool {
		$this->state = 'retry' === $outcome ? ( $this->attempts >= 4 ? 'failed' : 'pending' ) : $outcome;
		$this->until = 'pending' === $this->state ? $this->now + 30 : 0;
		return true;
	}
	public function recover(): int {
		if ( $this->now < $this->until || ! in_array( $this->state, array( 'leased', 'in_flight' ), true ) ) {
			return 0;
		}
		$this->state = 'in_flight' === $this->state ? 'uncertain' : ( $this->attempts >= 4 ? 'failed' : 'pending' );
		$this->until = 0;
		return 1;
	}
}
$queue = new Ops09Queue();
$worker = new Worker( $queue );
$effects = 0;
$worker->run( 'id', static function ( string $id, callable $begin ) use ( &$effects ): string {
	$begin();
	++$effects;
	throw new RuntimeException( 'interrupted' );
} );
ops09_check( 'uncertain' === $queue->state );
$worker->run( 'id', static function () use ( &$effects ): string { ++$effects; return 'done'; } );
ops09_check( 1 === $effects );
$queue = new Ops09Queue();
$queue->claim( 'id' );
$queue->now += 61;
ops09_check( 1 === $queue->recover() && 'pending' === $queue->state );
$queue->claim( 'id' );
$queue->begin_transport( 'id', 'token' );
$queue->now += 61;
ops09_check( 1 === $queue->recover() && 'uncertain' === $queue->state );
$queue = new Ops09Queue();
$worker = new Worker( $queue );
for ( $i = 0; $i < 4; ++$i ) {
	$worker->run( 'id', static fn(): string => 'retry' );
	$queue->now += 61;
}
ops09_check( 'failed' === $queue->state && 4 === $queue->attempts );
final class Ops09Store implements OperationsStore {
	public function state( int $account, int $team, string $channel ): array {
		return array( 'version' => 1, 'paused' => 'whatsapp' === $channel, 'checked_at' => '2026-01-01T00:00:00Z' );
	}
	public function metrics( int $account, int $team, string $channel ): array {
		return array( 'queue_lag_seconds' => 301, 'failed_jobs' => 1, 'uncertain_jobs' => 1, 'retries' => 2, 'max_elapsed_s' => 301, 'last_execution' => null, 'review' => true, 'connected' => true, 'inbound' => true, 'checked_at' => '2026-01-01T00:00:00Z' );
	}
	public function pause( int $account, int $team, string $channel, int $version, bool $paused, int $actor ): int { return 2; }
}
$store = new Ops09Store();
$task = static fn(): bool => true;
$signals = array();
$watchdog = new Watchdog( $store, new Reconcile( $task, $task, $task ), static function ( int $a, int $t, string $c, string $reason ) use ( &$signals ): void { $signals[] = $reason; } );
ops09_check( ! $watchdog->sweep( 1, 2, 'whatsapp' ) && array( 'job_review' ) === $signals );
$summary = new ControlSummary( $store, static fn(): array => array( 'waiting' => 0, 'oldest_seconds' => null, 'with_agent' => 0 ), static fn(): array => array( 'spent_micro' => 0, 'cap_micro' => 0 ) );
$result = $summary->summarize( 1, 2, array( 'whatsapp', 'web' ), 'simulation', true );
ops09_check( 1 === $result['channels'][0]['uncertain_jobs'] && 2 === $result['channels'][1]['retries'] );
ops09_check( $result['channels'][0]['paused'] && ! $result['channels'][1]['paused'] );
echo "OPS09 OK\n";
if ( '1' === getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) ) {
	require __DIR__ . '/ops09-sql.php';
} else {
	echo "OPS09 SQL omitido, requiere MySQL desechable autorizado.\n";
}
