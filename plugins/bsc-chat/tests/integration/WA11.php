<?php
/** Perfil de invitada con Woo, WP y transporte sustituidos por dobles locales. */
declare(strict_types=1);

use BSC\Chat\Infrastructure\Store\WooGuestProfile;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
spl_autoload_register( static function ( string $name ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $name, $prefix ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
	}
} );
function wa11_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'WA11: ' . $message );
	}
}
final class Wa11Db {
	public string $prefix = 'wa11_';
	public bool $active = false;
	private array $snapshot = array();
	public function prepare( string $sql, string ...$args ): string { return $sql; }
	public function get_var( string $sql ): string { return str_contains( $sql, 'CONNECTION_ID' ) ? '1' : '1'; }
	public function query( string $sql ): bool {
		if ( 'START TRANSACTION' === $sql ) {
			$this->active = true;
			$this->snapshot = array( $GLOBALS['orders'], $GLOBALS['users'] );
		} elseif ( 'COMMIT' === $sql ) {
			$this->active = false;
		} elseif ( 'ROLLBACK' === $sql ) {
			[ $GLOBALS['orders'], $GLOBALS['users'] ] = $this->snapshot;
			$this->active = false;
		}
		return true;
	}
}
class_alias( Wa11Db::class, 'wpdb' );
final class Wa11Order {
	public array $meta = array( '_bsc_chat_thread_id' => '11111111-1111-4111-8111-111111111111' );
	public int $customer = 0;
	public bool $paid = true;
	public string $email = 'guest@example.org';
	public function __construct( public int $id ) {}
	public function get_id(): int { return $this->id; }
	public function get_created_via(): string { return 'bsc-whatsapp'; }
	public function get_meta( string $key ): mixed { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( string $key, mixed $v ): void { $this->meta[ $key ] = $v; }
	public function delete_meta_data( string $key ): void { unset( $this->meta[ $key ] ); }
	public function get_customer_id(): int { return $this->customer; }
	public function set_customer_id( int $id ): void { $this->customer = $id; }
	public function is_paid(): bool { return $this->paid; }
	public function get_billing_email(): string { return $this->email; }
	public function save(): int {
		if ( $GLOBALS['fail_save'] ?? false ) { throw new RuntimeException( 'save failed' ); }
		$GLOBALS['orders'][ $this->id ] = clone $this;
		return $this->id;
	}
}
function wc_get_order( int $id ): ?Wa11Order { return isset( $GLOBALS['orders'][ $id ] ) ? clone $GLOBALS['orders'][ $id ] : null; }
function get_user_by( string $field, string|int $value ): object|false {
	foreach ( $GLOBALS['users'] as $user ) {
		if ( ( 'email' === $field && $user->user_email === $value ) || ( 'id' === $field && $user->ID === $value ) ) { return $user; }
	}
	return false;
}
function wp_insert_user( array $data ): int {
	wa11_check( array( '_bsc_checkout_account' => 'yes' ) === ( $data['meta_input'] ?? array() ), 'evitar bienvenida del tema y permisos comerciales' );
	$id = count( $GLOBALS['users'] ) + 1;
	$GLOBALS['users'][] = (object) array( 'ID' => $id, 'user_email' => $data['user_email'], 'roles' => array( $data['role'] ) );
	return $id;
}
function is_wp_error( mixed $value ): bool { return false; }
function user_can( object $user, string $cap ): bool { return in_array( 'administrator', $user->roles, true ) || in_array( $cap, $user->caps ?? array(), true ); }
function clean_user_cache( int $id ): void {}

$orders = array( 1 => new Wa11Order( 1 ) );
$users = array();
$db = new Wa11Db();
$mail = array();
$enabled = true;
$authorized = true;
$send_ok = true;
$profile = new WooGuestProfile( $db, str_repeat( 'k', 32 ), static function () use ( &$enabled ): bool { return $enabled; }, static function () use ( &$authorized ): bool { return $authorized; }, static function ( string $to, string $subject, string $body ) use ( $db, &$mail, &$send_ok ): bool {
	wa11_check( ! $db->active, 'envío después de commit' );
	$mail[] = $body;
	return $send_ok;
}, 'https://example.org/crear-perfil-compra/' );
$thread = '11111111-1111-4111-8111-111111111111';
$token = static function () use ( &$mail ): string { preg_match( '/#([1-9][0-9]*\.[a-f0-9]{64})/', end( $mail ), $m ); return $m[1] ?? ''; };
wa11_check( ! $profile->request( $thread, 1, false ) && ! $users && ! $mail, 'sin consentimiento' );
$enabled = false;
wa11_check( ! $profile->request( $thread, 1, true ), 'flag apagado' );
$enabled = true;
$authorized = false;
wa11_check( ! $profile->request( $thread, 1, true ), 'sin autorización' );
$authorized = true;
$orders[1]->paid = false;
wa11_check( ! $profile->request( $thread, 1, true ), 'sin pago' );
$orders[1]->paid = true;
wa11_check( $profile->request( $thread, 1, true ) && ! $profile->request( $thread, 1, true ) && 1 === count( $mail ), 'emisión única' );
$first = $token();
wa11_check( ! $profile->confirm( $first, false ), 'consentimiento de confirmación' );
$authorized = false;
wa11_check( ! $profile->confirm( $first, true ) && ! $users, 'autoridad retirada' );
$authorized = true;
$orders[1]->paid = false;
wa11_check( ! $profile->confirm( $first, true ) && ! $users, 'pago revertido' );
$orders[1]->paid = true;
$enabled = false;
wa11_check( ! $profile->confirm( $first, true ) && ! $users, 'flag retirado' );
$enabled = true;
$orders[1]->email = 'changed@example.org';
wa11_check( ! $profile->confirm( $first, true ) && ! $users, 'correo cambiado' );
$orders[1]->email = 'guest@example.org';
$GLOBALS['fail_save'] = true;
wa11_check( ! $profile->confirm( $first, true ) && ! $users && 0 === $orders[1]->customer, 'rollback de alta' );
$GLOBALS['fail_save'] = false;
wa11_check( $profile->confirm( $first, true ) && 1 === count( $users ) && 1 === $orders[1]->customer, 'alta única' );
wa11_check( ! $profile->confirm( $first, true ) && 1 === count( $users ), 'repetición' );
$orders[2] = new Wa11Order( 2 );
$orders[2]->email = 'guest@example.org';
wa11_check( $profile->request( $thread, 2, true ) && $profile->confirm( $token(), true ) && 1 === count( $users ) && 1 === $orders[2]->customer, 'cuenta existente verificada' );
$orders[3] = new Wa11Order( 3 );
$orders[3]->email = 'admin@example.org';
$users[] = (object) array( 'ID' => 2, 'user_email' => 'admin@example.org', 'roles' => array( 'administrator' ) );
wa11_check( $profile->request( $thread, 3, true ) && ! $profile->confirm( $token(), true ) && 0 === $orders[3]->customer, 'cuenta privilegiada rechazada' );
$orders[5] = new Wa11Order( 5 );
$orders[5]->email = 'mixed@example.org';
$users[] = (object) array( 'ID' => 3, 'user_email' => 'mixed@example.org', 'roles' => array( 'customer', 'shop_manager' ) );
wa11_check( $profile->request( $thread, 5, true ) && ! $profile->confirm( $token(), true ) && 0 === $orders[5]->customer, 'roles mezclados rechazados' );
$orders[6] = new Wa11Order( 6 );
$orders[6]->email = 'caps@example.org';
$users[] = (object) array( 'ID' => 4, 'user_email' => 'caps@example.org', 'roles' => array( 'customer' ), 'caps' => array( 'manage_woocommerce' ) );
wa11_check( $profile->request( $thread, 6, true ) && ! $profile->confirm( $token(), true ) && 0 === $orders[6]->customer, 'capacidad privilegiada rechazada' );
$orders[4] = new Wa11Order( 4 );
$send_ok = false;
wa11_check( ! $profile->request( $thread, 4, true ), 'fallo de envío' );
$failed = $token();
wa11_check( ! $profile->confirm( $failed, true ), 'enlace fallido revocado' );
$send_ok = true;
wa11_check( $profile->request( $thread, 4, true ), 'recuperación de envío' );
$orders[4]->meta['_bsc_chat_guest_expires'] = time() - 1;
wa11_check( ! $profile->confirm( $token(), true ), 'caducidad' );
echo "WA11 OK\n";
