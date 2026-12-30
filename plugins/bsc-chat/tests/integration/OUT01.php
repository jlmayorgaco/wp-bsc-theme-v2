<?php
/**
 * Pruebas de permisos por finalidad.
 *
 * @package BSC_Chat
 */
declare(strict_types=1);

use BSC\Chat\Domain\Outreach\Consent;
use BSC\Chat\Application\Outreach\RecordConsent;
use BSC\Chat\Application\Outreach\WithdrawConsent;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConsentStore;

require_once dirname( __DIR__, 2 ) . '/src/Domain/Outreach/Consent.php';
require_once dirname( __DIR__, 2 ) . '/src/Ports/Clock.php';
require_once dirname( __DIR__, 2 ) . '/src/Ports/ConsentStore.php';
require_once dirname( __DIR__, 2 ) . '/src/Application/OperationRejected.php';
require_once dirname( __DIR__, 2 ) . '/src/Application/Outreach/RecordConsent.php';
require_once dirname( __DIR__, 2 ) . '/src/Application/Outreach/WithdrawConsent.php';

function expect_privacy( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'privacy_assertion_failed' );
	}
}

$date = new DateTimeImmutable( '2026-01-01T00:00:00Z' );
$grant = new Consent( '11111111-1111-1111-1111-111111111111', 'whatsapp', 'marketing', 1, 'granted', 'explicit_opt_in', 'v1', $date );
expect_privacy( $grant->allows( 'whatsapp', 'marketing' ) );
expect_privacy( ! $grant->allows( 'instagram', 'marketing' ) );
expect_privacy( ! $grant->allows( 'whatsapp', 'order_updates' ) );
$withdrawn = new Consent( $grant->identity_id, 'whatsapp', 'marketing', 2, 'withdrawn', 'privacy_request', 'v1', $date );
expect_privacy( ! $withdrawn->allows( 'whatsapp', 'marketing' ) );
echo "OUT01 domain OK\n";

/** Doble transaccional para reglas de aplicación. */
final class MemoryPrivacyStore implements ConsentStore {
	/** @var list<Consent> */
	public array $history = array();
	/** @var array<string,string> */
	public array $jobs = array( 'marketing' => 'leased', 'order_updates' => 'pending' );
	public bool $fail = false;

	public function transaction( callable $operation ): mixed {
		$history = $this->history;
		$jobs    = $this->jobs;
		try {
			return $operation();
		} catch ( Throwable $error ) {
			$this->history = $history;
			$this->jobs    = $jobs;
			throw $error;
		}
	}

	public function assert_version( array $scope, int $version ): void {
		if ( 7 !== $version || 'account-a' !== $scope['account'] || 'whatsapp' !== $scope['channel'] ) {
			throw new OperationRejected( 'conflict' );
		}
	}

	public function list( array $scope ): array {
		$this->assert_version( $scope, 7 );
		$items = array();
		foreach ( $this->history as $item ) {
			$items[ $item->purpose ] = $item;
		}
		return array_values( $items );
	}

	public function latest( array $scope, string $purpose ): ?Consent {
		$this->assert_version( $scope, 7 );
		foreach ( array_reverse( $this->history ) as $item ) {
			if ( $item->purpose === $purpose ) {
				return $item;
			}
		}
		return null;
	}

	public function append( array $scope, Consent $consent, ?string $evidence ): void {
		$this->history[] = $consent;
		if ( 'withdrawn' === $consent->state ) {
			$this->jobs[ $consent->purpose ] = 'cancelled';
			if ( $this->fail ) {
				throw new RuntimeException( 'simulated_failure' );
			}
		}
	}
}

$clock = new class implements Clock {
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-01-01T00:00:00Z' );
	}
};
$store = new MemoryPrivacyStore();
$scope = array(
	'thread_id'   => '22222222-2222-2222-2222-222222222222',
	'identity_id' => $grant->identity_id,
	'account'     => 'account-a',
	'channel'     => 'whatsapp',
	'team'        => 1,
);
$record = new RecordConsent(
	$store,
	$clock,
	static fn( array $s, string $purpose, string $policy, string $text, string $event ): bool =>
		$s === $scope && 'marketing' === $purpose && 'v1' === $policy && 'Texto mostrado' === $text && 'acceptance-1' === $event
);
$withdraw = new WithdrawConsent( $store, $clock );
$record->handle( $scope, 'marketing', 'v1', 'Texto mostrado', 'acceptance-1' );
expect_privacy( 1 === count( $store->history ) );
expect_privacy( ! $store->history[0]->allows( 'instagram', 'marketing' ) );
$store->fail = true;
try {
	$withdraw->handle( $scope, 'marketing', 7 );
	throw new LogicException( 'Expected failure' );
} catch ( RuntimeException $error ) {
	expect_privacy( 'simulated_failure' === $error->getMessage() );
}
expect_privacy( 1 === count( $store->history ) && 'leased' === $store->jobs['marketing'] );
$store->fail = false;
$withdraw->handle( $scope, 'marketing', 7 );
$withdraw->handle( $scope, 'marketing', 7 );
expect_privacy( 2 === count( $store->history ) && 'cancelled' === $store->jobs['marketing'] && 'pending' === $store->jobs['order_updates'] );
foreach ( array( array( 'account' => 'account-b' ), array( 'channel' => 'instagram' ) ) as $invalid ) {
	try {
		$withdraw->handle( array_merge( $scope, $invalid ), 'marketing', 7 );
		throw new LogicException( 'Expected denial' );
	} catch ( OperationRejected $error ) {
		expect_privacy( 2 === count( $store->history ) );
	}
}
try {
	$withdraw->handle( $scope, 'marketing', 6 );
	throw new LogicException( 'Expected conflict' );
} catch ( OperationRejected $error ) {
	expect_privacy( 2 === count( $store->history ) );
}
try {
	$record->handle( $scope, 'marketing', 'v1', '', 'acceptance' );
	throw new LogicException( 'Expected evidence requirement' );
} catch ( InvalidArgumentException $error ) {
	expect_privacy( 2 === count( $store->history ) );
}
foreach ( array( 'purchase', 'comment', 'email_opt_in' ) as $event ) {
	try {
		$record->handle( $scope, 'marketing', 'v1', 'Texto mostrado', $event );
		throw new LogicException( 'Expected explicit opt-in requirement' );
	} catch ( InvalidArgumentException $error ) {
		expect_privacy( 2 === count( $store->history ) );
	}
}
foreach ( array( array( 'channel' => 'instagram' ), array( 'account' => 'account-b' ) ) as $invalid ) {
	try {
		$record->handle( array_merge( $scope, $invalid ), 'marketing', 'v1', 'Texto mostrado', 'acceptance-1' );
		throw new LogicException( 'Expected scope requirement' );
	} catch ( InvalidArgumentException $error ) {
		expect_privacy( 2 === count( $store->history ) );
	}
}
try {
	$record->handle( $scope, 'order_updates', 'v1', 'Texto mostrado', 'acceptance-1' );
	throw new LogicException( 'Expected purpose requirement' );
} catch ( InvalidArgumentException $error ) {
	expect_privacy( 2 === count( $store->history ) );
}
echo "OUT01 OK\n";
