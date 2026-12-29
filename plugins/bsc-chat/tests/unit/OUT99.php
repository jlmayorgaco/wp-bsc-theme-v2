<?php
/** Prueba local de evidencia comercial y reservas. */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
define( 'ARRAY_A', 'ARRAY_A' );
function get_userdata( int $id ): ?object {
	return 7 === $id ? (object) array( 'user_email' => 'test@example.invalid' ) : null;
}
class wpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $rows = array( array( 'identity_id' => '00000000-0000-0000-0000-000000000001', 'thread_id' => 'thread', 'team_id' => 1, 'state' => 'bot' ) );
	public string $expected_key = '';
	public string $proof = '';
	private bool $matched = false;
	public function prepare( string $sql, mixed ...$args ): string {
		if ( str_starts_with( $sql, 'SELECT i.id' ) ) { $this->matched = $this->expected_key === $args[2] && 1 === $args[3]; }
		return $sql;
	}
	public function get_results( string $sql, string $mode ): array { return $this->matched ? $this->rows : array(); }
	public function get_var( string $sql ): string { return $this->proof; }
}
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) { require_once $file; }
	}
} );
use BSC\Chat\Application\Outreach\ReserveContact;
use BSC\Chat\Domain\Outreach\Consent;
use BSC\Chat\Infrastructure\Meta\WabaTemplateGate;
use BSC\Chat\Infrastructure\Meta\TemplateRegistry;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\CommercialContactFacts;
use BSC\Chat\Ports\ConsentStore;
use BSC\Chat\Ports\ContactReservations;

function check_result( bool $ok, string $label ): void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
}
$consents = new class() implements ConsentStore {
	public ?Consent $current = null;
	public function assert_version( array $scope, int $version ): void {}
	public function transaction( callable $operation ): mixed { return $operation(); }
	public function list( array $scope ): array { return array(); }
	public function latest( array $scope, string $purpose ): ?Consent { return $this->current; }
	public function append( array $scope, Consent $consent, ?string $evidence ): void { $this->current = $consent; }
};
$db = new wpdb();
$person = str_repeat( 'a', 64 );
$account = 'account1';
$commerce = array( 'purchased' => false, 'issue_open' => false );
$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'a', 32 ) ), str_repeat( 'b', 32 ) );
$set = static function ( string $state, int $version ) use ( $consents, $db, $crypto ): void {
	$id = '00000000-0000-0000-0000-000000000001';
	$consents->current = new Consent( $id, 'whatsapp', 'marketing', $version, $state, 'test', 'v1', new DateTimeImmutable() );
	$db->proof = $crypto->encrypt( 'prueba', 'consent:' . $id . ':marketing:' . $version );
};
$db->expected_key = bin2hex( $crypto->fingerprint( $account, 'account:whatsapp' ) );
$db->rows[0]['profile_cipher'] = $crypto->encrypt( '["account1","sender1"]', 'identity:' . $db->rows[0]['identity_id'] );
$db->rows[0]['subject_key'] = $crypto->fingerprint( 'sender1', 'subject:whatsapp:' . $db->expected_key );
$facts = new CommercialContactFacts(
	$db, $crypto,
	$consents, static function () use ( &$account ) { return $account; },
	static function () use ( &$commerce ) { return $commerce; },
	static fn() => $person, 1
);
$reservations = new class() implements ContactReservations {
	public ?Closure $during = null;
	public bool $released = false;
	public function claim( string $key, string $channel, string $token, string $person ): string {
		if ( $this->during ) { ( $this->during )(); }
		return self::WON;
	}
	public function recent( array $persons, string $except_key, int $days ): bool { return false; }
	public function settle( string $key, string $token, string $state ): bool { $this->released = 'released' === $state; return true; }
	public function expire_stale( int $seconds ): int { return 0; }
};
$engine = new ReserveContact( $reservations, $facts );
$ref = 'cart:' . $person . ':2026-W01';
$subject = array( 'email' => 'test@example.invalid', 'user_id' => 7, 'origin_at' => 100, 'origin_order_id' => 0 );
check_result( ReserveContact::NO_AUTHORIZATION === $engine->reserve( $ref, 'whatsapp', $subject ), 'sin consentimiento' );
$set( 'granted', 1 );
$reservations->during = static function () use ( $set ) { $set( 'withdrawn', 2 ); };
check_result( ReserveContact::WITHDRAWN === $engine->reserve( $ref, 'whatsapp', $subject ) && $reservations->released, 'baja posterior' );
$set( 'granted', 3 );
$account = 'account2';
check_result( ReserveContact::WITHDRAWN === $engine->reserve( $ref, 'whatsapp', $subject ), 'cambio de cuenta' );
$account = 'account1';
$reservations->released = false;
$reservations->during = static function () use ( &$commerce ) { $commerce['purchased'] = true; };
check_result( ReserveContact::PURCHASED === $engine->reserve( $ref, 'whatsapp', $subject ) && $reservations->released, 'compra posterior' );
$commerce['purchased'] = false;
$reservations->during = static function () use ( &$commerce ) { $commerce['issue_open'] = true; };
check_result( ReserveContact::ISSUE_OPEN === $engine->reserve( $ref, 'whatsapp', $subject ), 'incidencia posterior' );
$commerce['issue_open'] = false;
$reservations->during = null;
$db->rows = array();
check_result( ReserveContact::WITHDRAWN === $engine->reserve( $ref, 'whatsapp', $subject ), 'cuenta no coincidente' );
$registry = new TemplateRegistry();
$registry->reserve( array( 'name' => 'workshop_seat_available', 'language' => 'es_CO', 'category' => 'UTILITY', 'draft_id' => 'draft', 'text' => 'Prueba', 'variables' => array() ), 100 );
$registry->submitted( 'workshop_seat_available', '123', 'APPROVED', 'UTILITY', 101 );
$gate = new WabaTemplateGate( static function () use ( $registry ) {
	$rows = $registry->export();
	$rows['workshop_seat_available']['send_allowed'] = true;
	return array( 'waba_id' => '123', 'checked_at' => time(), 'expires_at' => time() + 60, 'templates' => $rows );
} );
check_result( $gate->allows( '123', 'workshop_seat_available', 'es_CO', 'UTILITY' ), 'aprobada' );
check_result( ! $gate->allows( '456', 'workshop_seat_available', 'es_CO', 'UTILITY' ), 'otra WABA' );
check_result( 'applied' === $registry->apply_meta_status( 'workshop_seat_available', '123', 'PAUSED', null, null, 102 ), 'evento de pausa' );
check_result( 'stale' === $registry->apply_meta_status( 'workshop_seat_available', '123', 'APPROVED', null, null, 101 ), 'evento antiguo' );
check_result( ! $gate->allows( '123', 'workshop_seat_available', 'es_CO', 'UTILITY' ), 'pausada' );
echo "OUT99 OK\n";
