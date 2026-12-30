<?php
/** Contacto y agenda con reloj y fuentes sintéticas. */
declare(strict_types=1);
if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) { exit( 1 ); }
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		require_once dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	}
} );
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Infrastructure\Store\ContactFactsAdapter;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Domain\Outreach\ContactPolicy;

function cnx01_check( bool $ok ): void {
	if ( ! $ok ) { throw new RuntimeException( 'cnx01_assertion_failed' ); }
}
final class Cnx01Clock implements Clock {
	public int $time = 1768478400;
	public function now(): DateTimeImmutable { return new DateTimeImmutable( '@' . $this->time ); }
}
final class Cnx01Contacts implements ContactFacts {
	public array $data = array( 'authorized' => true, 'withdrawn' => false, 'purchased' => false, 'issue_open' => false );
	public function facts( string $purpose, string $person, string $channel, array $subject ): array { return $this->data; }
}
final class Cnx01Store implements FollowupStore {
	public array $rows = array();
	public function __construct( private ContactFactsAdapter $adapter ) {}
	public function transaction( callable $run ): mixed { return $run(); }
	private function key( array $scope, string $id ): string { return json_encode( $scope, JSON_THROW_ON_ERROR ) . $id; }
	public function find( array $scope, string $id ): ?array { return $this->rows[ $this->key( $scope, $id ) ] ?? null; }
	public function jobs( array $scope, array $query ): array { return array( 'items' => array_values( $this->rows ) ); }
	public function rules( array $scope ): array { return array( 'version' => 1, 'cart_enabled' => true ); }
	public function save_rules( array $scope, array $rules ): void {}
	public function save_job( array $scope, array $job ): void { $this->rows[ $this->key( $scope, $job['id'] ) ] = $job; }
	public function by_key( array $scope, string $key ): ?array {
		foreach ( $this->rows as $row ) {
			if ( ( $row['command_key'] ?? '' ) === $key && $this->find( $scope, $row['id'] ) === $row ) { return $row; }
		}
		return null;
	}
	public function evidence( array $scope, array $job ): array { return $this->adapter->for_job( $scope, $job ); }
}
$clock = new Cnx01Clock();
$contacts = new Cnx01Contacts();
$stale = false;
$foreign = false;
$subject = static function ( array $scope, array $job ) use ( $clock, &$stale, &$foreign ): array {
	return array(
		'scope' => $foreign ? array_merge( $scope, array( 'team' => 99 ) ) : $scope,
		'thread_id' => $job['thread_id'], 'purpose' => $job['purpose'], 'checked_at' => $clock->time - ( $stale ? 60 : 0 ),
		'person' => 'synthetic-person', 'contact_purpose' => 'cart',
		'subject' => array( 'origin_at' => $clock->time - 100, 'user_id' => 1, 'email' => 'test@example.invalid' ),
	);
};
$channel = static function ( array $scope, array $job ) use ( $clock ): array {
	return array( 'scope' => $scope, 'thread_id' => $job['thread_id'], 'purpose' => $job['purpose'], 'checked_at' => $clock->time,
		'evidence_complete' => true, 'exclusions_checked' => true, 'human_clear' => true, 'stock_available' => true,
		'contact_available' => true, 'channel_allowed' => true, 'template_allowed' => true, 'within_hours' => true,
		'person_linked' => true, 'promotion_count_7d' => 0 );
};
$adapter = new ContactFactsAdapter( $contacts, $subject, $channel, $clock );
$store = new Cnx01Store( $adapter );
$schedule = new ScheduleFollowup( $store, $clock, new ContactPolicy(), true );
$scope = array( 'account' => 1, 'team' => 2, 'channel' => 'whatsapp' );
$job = array( 'id' => '11111111-1111-4111-8111-111111111111', 'thread_id' => '22222222-2222-4222-8222-222222222222',
	'purpose' => 'cart', 'due_at' => gmdate( 'Y-m-d\TH:i:s\Z', $clock->time ) );
$first = $schedule->handle( $scope, $job, 'event-1' );
cnx01_check( $first['scheduled_at'] === $clock->time );
++ $clock->time;
cnx01_check( $first === $schedule->handle( $scope, $job, 'event-1' ) && 1 === count( $store->rows ) );
cnx01_check( 'held' === $schedule->due( $scope, $job['id'] )['status'] );
$contacts->data['withdrawn'] = true;
cnx01_check( 'permission_missing' === $schedule->due( $scope, $job['id'] )['reason'] );
$contacts->data['withdrawn'] = false;
$contacts->data['purchased'] = true;
// Un trabajo bloqueado no vuelve a activarse automáticamente.
cnx01_check( 'blocked' === $schedule->due( $scope, $job['id'] )['status'] );
$job['id'] = '33333333-3333-4333-8333-333333333333';
$schedule->handle( $scope, $job, 'event-2' );
cnx01_check( 'commerce_changed' === $schedule->due( $scope, $job['id'] )['reason'] );
$contacts->data['purchased'] = false;
$job['id'] = '44444444-4444-4444-8444-444444444444';
$schedule->handle( $scope, $job, 'event-3' );
$stale = true;
cnx01_check( 'evidence_missing' === $schedule->due( $scope, $job['id'] )['reason'] );
$stale = false; $foreign = true;
cnx01_check( false === $adapter->for_job( $scope, $job )['evidence_complete'] );
$foreign = false; unset( $contacts->data['authorized'] );
cnx01_check( false === $adapter->for_job( $scope, $job )['evidence_complete'] );
$contacts->data['authorized'] = false;
cnx01_check( false === $adapter->for_job( $scope, $job )['authorized'] );
$job['id'] = '55555555-5555-4555-8555-555555555555';
$schedule->handle( $scope, $job, 'event-4' );
cnx01_check( 'permission_missing' === $schedule->due( $scope, $job['id'] )['reason'] );
echo "CNX01 OK\n";
