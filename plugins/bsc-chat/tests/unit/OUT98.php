<?php
/** Destinatario efectivo y bajas en la reserva de salida. */
declare(strict_types=1);
if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) { exit( 1 ); }
define( 'ARRAY_A', 'ARRAY_A' );
class wpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $row = array();
	public array $args = array();
	public string $proof = '';
	public function prepare( string $sql, mixed ...$args ): string { $this->args = $args; return $sql; }
	public function get_row( string $sql, string $format ): ?array {
		return 'thread' === $this->args[0] && 1 === $this->args[1] && 'whatsapp' === $this->args[2]
			&& bin2hex( $this->row['account_key'] ) === $this->args[3] ? $this->row : null;
	}
	public function get_var( string $sql ): string { return $this->proof; }
}
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) { require_once $file; }
	}
} );
use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Outreach\Consent;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\CommercialDeliveryGuard;
use BSC\Chat\Infrastructure\Store\FollowupRecipient;
use BSC\Chat\Ports\ConsentStore;
function check_recipient( bool $ok, string $label ): void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
}
$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'a', 32 ) ), str_repeat( 'b', 32 ) );
$key = $crypto->fingerprint( 'account1', 'account:whatsapp' );
$db = new wpdb();
$db->row = array(
	'id' => 'identity', 'channel' => 'whatsapp', 'account_key' => $key,
	'subject_key' => $crypto->fingerprint( 'sender1', 'subject:whatsapp:' . bin2hex( $key ) ),
	'profile_cipher' => $crypto->encrypt( '["account1","sender1"]', 'identity:identity' ),
	'customer_id' => 7, 'verified_at' => '2020-01-01 00:00:00',
);
$account = 'account1';
$paused = false;
$recipient = new FollowupRecipient( $db, $crypto, static function () use ( &$account ) { return $account; }, static function () use ( &$paused ) { return $paused; } );
$scope = array( 'account' => 1, 'team' => 1, 'channel' => 'whatsapp' );
$identity = $recipient->resolve( $scope, 'thread' );
check_recipient( null !== $identity && 'sender1' === $identity->subject, 'destino válido' );
check_recipient( ! $recipient->matches( $scope, 'thread', new Identity( 'whatsapp', 'account1', 'sender2', 7, new DateTimeImmutable(), 'identity' ) ), 'otro destino' );
check_recipient( ! $recipient->matches( $scope, 'thread', new Identity( 'whatsapp', 'account2', 'sender1', 7, new DateTimeImmutable(), 'identity' ) ), 'otra cuenta' );
$account = 'account2';
check_recipient( null === $recipient->resolve( $scope, 'thread' ), 'cuenta cambiada' );
$account = 'account1';
$paused = true;
check_recipient( null === $recipient->resolve( $scope, 'thread' ), 'canal pausado' );
$paused = false;
$consents = new class() implements ConsentStore {
	public string $state = 'granted';
	public function assert_version( array $scope, int $version ): void {}
	public function transaction( callable $operation ): mixed { return $operation(); }
	public function list( array $scope ): array { return array(); }
	public function latest( array $scope, string $purpose ): ?Consent {
		return new Consent( '00000000-0000-0000-0000-000000000001', 'whatsapp', $purpose, 1, $this->state, 'test', 'v1', new DateTimeImmutable() );
	}
	public function append( array $scope, Consent $consent, ?string $evidence ): void {}
};
// La identidad del historial debe coincidir con la del hilo.
$db->row['id'] = '00000000-0000-0000-0000-000000000001';
$db->row['profile_cipher'] = $crypto->encrypt( '["account1","sender1"]', 'identity:' . $db->row['id'] );
$db->proof = $crypto->encrypt( 'prueba', 'consent:' . $db->row['id'] . ':marketing:1' );
$identity = $recipient->resolve( $scope, 'thread' );
$context = new MessageDeliveryContext(
	new Conversation( 'thread', $identity->id, 1 ), $identity,
	new Message( 1, 'bot', 'text', 'Prueba', Delivery::Pending ), 1, null, false, 'marketing', array(), array()
);
$guard = new CommercialDeliveryGuard( $db, $recipient, $consents, 1, $crypto );
check_recipient( $guard->allows( $context ), 'permiso vigente' );
$db->proof = 'cifrado inválido';
check_recipient( ! $guard->allows( $context ), 'prueba inválida' );
$db->proof = $crypto->encrypt( 'prueba', 'consent:' . $db->row['id'] . ':marketing:1' );
$consents->state = 'withdrawn';
check_recipient( ! $guard->allows( $context ), 'baja posterior' );
$consents->state = 'granted';
$paused = true;
check_recipient( ! $guard->allows( $context ), 'pausa posterior' );
echo "OUT98 OK\n";
