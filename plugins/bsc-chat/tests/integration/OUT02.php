<?php
/**
 * Pruebas de agenda con datos sintéticos.
 * @package BSC_Chat
 */
declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\CancelFollowup;
use BSC\Chat\Application\Outreach\OutreachQueries;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Application\Outreach\UpdateRules;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\FollowupStore;

$src = dirname( __DIR__, 2 ) . '/src/';
foreach ( array( 'Ports/Clock.php', 'Ports/FollowupStore.php', 'Application/OperationRejected.php', 'Domain/Outreach/ContactPolicy.php', 'Application/Outreach/ScheduleFollowup.php', 'Application/Outreach/CancelFollowup.php', 'Application/Outreach/UpdateRules.php', 'Application/Outreach/OutreachQueries.php' ) as $file ) {
	require_once $src . $file;
}

/** Reloj controlado. */
final class OutreachTestClock implements Clock {
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-12-18T12:00:00Z' );
	}
}

/** Doble local con aislamiento por cuenta, equipo y canal. */
final class OutreachTestStore implements FollowupStore {
	/** @var array<string,array<string,mixed>> */
	public array $rows = array();
	/** @var array<string,array<string,mixed>> */
	public array $settings = array();
	/** @var array<string,mixed> */
	public array $facts = array();

	/**
	 * @param callable $run Operación local.
	 */
	public function transaction( callable $run ): mixed {
		$rows = $this->rows;
		$settings = $this->settings;
		try {
			return $run();
		} catch ( Throwable $error ) {
			$this->rows = $rows;
			$this->settings = $settings;
			throw $error;
		}
	}

	/**
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 */
	private function key( array $scope ): string {
		return $scope['account'] . ':' . $scope['team'] . ':' . $scope['channel'];
	}

	public function find( array $scope, string $id ): ?array {
		return $this->rows[ $this->key( $scope ) . ':' . $id ] ?? null;
	}

	public function jobs( array $scope, array $query ): array {
		$items = array();
		foreach ( $this->rows as $key => $row ) {
			if ( str_starts_with( $key, $this->key( $scope ) . ':' )
				&& ( ! isset( $query['channel'] ) || $query['channel'] === $row['channel'] )
				&& ( ! isset( $query['status'] ) || $query['status'] === $row['status'] ) ) {
				$items[] = $row;
			}
		}
		return array( 'items' => $items );
	}

	public function rules( array $scope ): array {
		return $this->settings[ $this->key( $scope ) ] ?? array(
			'version' => 1, 'cart_enabled' => true, 'delay_minutes' => 30, 'max_per_cart' => 1,
		);
	}

	public function save_rules( array $scope, array $rules ): void {
		$this->settings[ $this->key( $scope ) ] = $rules;
	}

	public function save_job( array $scope, array $job ): void {
		$this->rows[ $this->key( $scope ) . ':' . $job['id'] ] = $job;
	}

	public function by_key( array $scope, string $key ): ?array {
		foreach ( $this->jobs( $scope, array() )['items'] as $job ) {
			if ( $key === $job['command_key'] ) {
				return $job;
			}
		}
		return null;
	}

	public function evidence( array $scope, array $job ): array {
		return $this->facts;
	}
}

/**
 * Comprueba una condición.
 *
 * @param bool $condition Resultado.
 */
function outreach_expect( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'outreach_assertion_failed' );
	}
}

/**
 * Comprueba el código de rechazo.
 *
 * @param callable $run Operación.
 * @param string $reason Código esperado.
 */
function outreach_reject( callable $run, string $reason ): void {
	try {
		$run();
	} catch ( OperationRejected $error ) {
		outreach_expect( $reason === $error->reason );
		return;
	}
	throw new RuntimeException( 'expected_rejection' );
}

$store = new OutreachTestStore();
$policy = new ContactPolicy();
$schedule = new ScheduleFollowup( $store, new OutreachTestClock(), $policy );
$cancel = new CancelFollowup( $store );
$update = new UpdateRules( $store );
$queries = new OutreachQueries( $store );
$scope = array( 'account' => 1, 'team' => 2, 'channel' => 'whatsapp' );
$other = array( 'account' => 1, 'team' => 3, 'channel' => 'whatsapp' );
$job = array(
	'id' => '11111111-1111-1111-1111-111111111111',
	'thread_id' => '22222222-2222-2222-2222-222222222222',
	'purpose' => 'cart',
	'due_at' => '2026-12-18T12:00:00Z',
);
$store->facts = array(
	'evidence_complete' => true, 'exclusions_checked' => true, 'authorized' => true,
	'consent_current' => true, 'withdrawn' => false, 'open_issue' => false, 'human_clear' => true,
	'purchased' => false, 'stock_available' => true, 'contact_available' => true,
	'channel_allowed' => true, 'template_allowed' => true, 'within_hours' => true,
	'person_linked' => true, 'promotion_count_7d' => 0,
);

$first = $schedule->handle( $scope, $job, 'cart-1' );
outreach_expect( 'scheduled' === $first['status'] );
outreach_expect( $first === $schedule->handle( $scope, $job, 'cart-1' ) );
outreach_expect( 1 === count( $queries->jobs( $scope, array() )['items'] ) );
outreach_expect( array() === $queries->jobs( $other, array() )['items'] );
outreach_expect( ! isset( $queries->jobs( $scope, array() )['items'][0]['fingerprint'] ) );
outreach_reject( fn() => $cancel->handle( $other, $job['id'], 1 ), 'not_found' );
$changed = $job;
$changed['purpose'] = 'payment';
outreach_reject( fn() => $schedule->handle( $scope, $changed, 'cart-1' ), 'conflict' );
outreach_reject( fn() => $cancel->handle( $scope, $job['id'], 9 ), 'conflict' );
$cancelled = $cancel->handle( $scope, $job['id'], 1 );
outreach_expect( 'cancelled' === $cancelled['status'] );
outreach_expect( $cancelled === $cancel->handle( $scope, $job['id'], 1 ) );

$rules = $queries->rules( $scope );
$rules['cart_enabled'] = false;
$new_rules = $update->handle( $scope, $rules );
outreach_expect( 2 === $new_rules['version'] );
outreach_reject( fn() => $update->handle( $scope, $rules ), 'conflict' );
$rules['delay_minutes'] = 1;
outreach_reject( fn() => $update->handle( $scope, $rules ), 'invalid_request' );

$job['id'] = '33333333-3333-3333-3333-333333333333';
$schedule->handle( $scope, $job, 'cart-2' );
outreach_expect( 'rule_disabled' === $schedule->due( $scope, $job['id'] )['reason'] );
$new_rules['cart_enabled'] = true;
$update->handle( $scope, $new_rules );
$job['id'] = '44444444-4444-4444-4444-444444444444';
$schedule->handle( $scope, $job, 'cart-3' );
outreach_expect( 'held' === $schedule->due( $scope, $job['id'] )['status'] );
$store->facts['open_issue'] = true;
outreach_expect( 'attention_pending' === $schedule->due( $scope, $job['id'] )['reason'] );
$store->facts['open_issue'] = false;

$policy_job = $first;
$valid = $store->facts;
$now = ( new OutreachTestClock() )->now()->getTimestamp();
foreach ( array_keys( $valid ) as $field ) {
	$missing = $valid;
	unset( $missing[ $field ] );
	outreach_expect( 'allowed' !== $policy->decide( $policy_job, $missing, $queries->rules( $scope ), $now ) );
}
foreach ( array(
	'withdrawn' => true, 'consent_current' => false, 'purchased' => true,
	'stock_available' => false, 'human_clear' => false, 'promotion_count_7d' => 1,
	'contact_available' => false, 'template_allowed' => false, 'within_hours' => false,
) as $field => $value ) {
	$bad = $valid;
	$bad[ $field ] = $value;
	outreach_expect( 'allowed' !== $policy->decide( $policy_job, $bad, $queries->rules( $scope ), $now ) );
}
$policy_job['channel'] = 'instagram';
outreach_expect( 'instagram_commercial_disabled' === $policy->decide( $policy_job, $valid, $queries->rules( $scope ), $now ) );
$policy_job['purpose'] = 'payment';
outreach_expect( 'unknown_purpose' === $policy->decide( $policy_job, $valid, $queries->rules( $scope ), $now ) );
$policy_job['purpose_class'] = 'service';
outreach_expect( 'allowed' === $policy->decide( $policy_job, $valid, $queries->rules( $scope ), $now ) );

$job['id'] = '55555555-5555-5555-5555-555555555555';
$job['due_at'] = '2026-12-19T12:00:00Z';
$schedule->handle( $scope, $job, 'future' );
outreach_reject( fn() => $schedule->due( $scope, $job['id'] ), 'not_due' );
$job['due_at'] = '2026-02-31T12:00:00Z';
outreach_reject( fn() => $schedule->handle( $scope, $job, 'bad-date' ), 'invalid_request' );
$job['id'] = 'invalid';
outreach_reject( fn() => $schedule->handle( $scope, $job, 'bad-id' ), 'invalid_request' );
echo "OUT02 OK\n";
