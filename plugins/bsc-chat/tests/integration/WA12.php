<?php
/** Confirmación de perfil invitado con dobles WP/Woo y MySQL desechable. */
declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) { exit( 1 ); }
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) ||
	(int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user ||
	'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
	fwrite( STDERR, "WA12 requiere MySQL desechable autorizado.\n" ); exit( 1 );
}
define( 'ARRAY_A', 'ARRAY_A' );
spl_autoload_register( static function ( string $name ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $name, $prefix ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
	}
} );
final class Wa12Db {
	public string $last_error = '';
	public string $prefix;
	public function __construct( private mysqli $conn, string $prefix ) { $this->prefix = $prefix; }
	public function prepare( string $sql, mixed ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; }
		$i = 0;
		return (string) preg_replace_callback( '/%[sd]/', function ( array $m ) use ( &$i, $args ): string {
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : "'" . $this->conn->real_escape_string( (string) $v ) . "'";
		}, $sql );
	}
	public function query( string $sql ): int|bool {
		$r = $this->conn->query( $sql );
		$this->last_error = $this->conn->error;
		if ( $r instanceof mysqli_result ) { $r->free(); return true; }
		return false === $r ? false : $this->conn->affected_rows;
	}
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		$r = $this->conn->query( $sql );
		$this->last_error = $this->conn->error;
		if ( ! $r instanceof mysqli_result ) { return null; }
		$row = $r->fetch_assoc(); $r->free(); return $row ?: null;
	}
	public function get_var( string $sql ): ?string {
		$row = $this->get_row( $sql );
		return null === $row ? null : (string) reset( $row );
	}
}
class_alias( Wa12Db::class, 'wpdb' );
function wa12_check( bool $ok, string $reason ): void { if ( ! $ok ) { throw new RuntimeException( $reason ); } }
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $conn instanceof mysqli ) { fwrite( STDERR, "WA12 no pudo conectar.\n" ); exit( 1 ); }
$worker = 'worker' === ( $argv[1] ?? '' );
$prefix = $worker ? ( $argv[2] ?? '' ) : 'wa12' . bin2hex( random_bytes( 6 ) ) . '_';
if ( ! preg_match( '/^wa12[0-9a-f]{12}_$/D', $prefix ) ) { exit( 1 ); }
$wpdb = new Wa12Db( $conn, $prefix );
$owned = array();
$exit = 0;

use BSC\Chat\Application\Sales\GuestProfile;
use BSC\Chat\Infrastructure\Store\WooGuestProfile;

function is_wp_error( $value ): bool { return false; }
function get_user_by( $field, $value ) {
	global $wpdb;
	$sql = 'id' === $field ? $wpdb->prepare( "SELECT id,email FROM {$wpdb->prefix}users WHERE id=%d", $value )
		: $wpdb->prepare( "SELECT id,email FROM {$wpdb->prefix}users WHERE email=%s", $value );
	$row = $wpdb->get_row( $sql );
	return $row ? (object) array( 'ID' => (int) $row['id'], 'user_email' => $row['email'], 'roles' => array( 'customer' ) ) : false;
}
function user_can( $user, $cap ): bool { return false; }
function wp_insert_user( $data ) {
	global $wpdb;
	$email = (string) ( $data['user_email'] ?? '' );
	if ( ! filter_var( $email, FILTER_VALIDATE_EMAIL ) || get_user_by( 'email', $email ) ) { return false; }
	$r = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->prefix}users (email) VALUES (%s)", $email ) );
	return 1 === $r ? (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' ) : false;
}
function wp_generate_password( $length = 12, $special = true, $extra = false ): string { return substr( bin2hex( random_bytes( max( 16, $length ) ) ), 0, $length ); }
function add_filter( ...$args ): bool { return true; }
function remove_filter( ...$args ): bool { return true; }
function wc_get_order( $id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}orders WHERE id=%d", (int) $id ) );
	return $row ? new Wa12Order( $row ) : false;
}
final class Wa12Order {
	public function __construct( private array $row ) {}
	public function get_id(): int { return (int) $this->row['id']; }
	public function get_created_via(): string { return 'bsc-whatsapp'; }
	public function get_customer_id(): int { return (int) $this->row['customer']; }
	public function get_billing_email(): string { return $this->row['email']; }
	public function is_paid(): bool { return '1' === (string) $this->row['paid']; }
	public function get_status(): string { return $this->is_paid() ? 'processing' : 'pending'; }
	public function get_meta( $key, $single = true ) { return ( json_decode( $this->row['meta'], true ) ?: array() )[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ): void { $m = json_decode( $this->row['meta'], true ) ?: array(); $m[ $key ] = $value; $this->row['meta'] = json_encode( $m, JSON_THROW_ON_ERROR ); }
	public function delete_meta_data( $key ): void { $m = json_decode( $this->row['meta'], true ) ?: array(); unset( $m[ $key ] ); $this->row['meta'] = json_encode( $m, JSON_THROW_ON_ERROR ); }
	public function set_customer_id( $id ): void { $this->row['customer'] = (int) $id; }
	public function save(): int {
		global $wpdb;
		if ( 6 === $this->get_id() && $this->get_customer_id() > 0 ) { return 0; }
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}orders SET customer=%d,meta=%s WHERE id=%d", $this->row['customer'], $this->row['meta'], $this->row['id'] ) );
		return $this->get_id();
	}
	public function save_meta_data(): void { $this->save(); }
}

if ( ! $worker ) {
	wa12_check( GuestProfile::eligible( true, true, true, 0, true ), 'eligible' );
	foreach ( array(
		array( false, true, true, 0, true ), array( true, false, true, 0, true ),
		array( true, true, false, 0, true ), array( true, true, true, 9, true ),
		array( true, true, true, 0, false ),
	) as $args ) { wa12_check( ! GuestProfile::eligible( ...$args ), 'ineligible' ); }
	wa12_check( null === GuestProfile::parse( '1.bad' ) && null === GuestProfile::parse( '0.' . str_repeat( 'a', 64 ) ), 'token inválido' );
}

$thread = '11111111-1111-4111-8111-111111111111';
$other = '22222222-2222-4222-8222-222222222222';
$sent = array();
$service = new WooGuestProfile(
	$wpdb, str_repeat( 'k', 32 ), static fn(): bool => true,
	static fn( string $t, int $id ): bool => $thread === $t && in_array( $id, array( 1, 2, 3, 5, 6 ), true ),
	static function ( string $email, string $subject, string $body ) use ( &$sent ): bool {
		if ( ! preg_match( '/#([1-9][0-9]*\.[a-f0-9]{64})/', $body, $m ) ) { return false; }
		$sent[] = array( $email, $m[1] );
		return true;
	},
	'https://example.org/crear-perfil-compra/'
);
try {
	if ( $worker ) {
		echo "ready\n"; flush();
		$token = trim( (string) fgets( STDIN ) );
		wa12_check( "go\n" === fgets( STDIN ), 'barrier' );
		echo $service->confirm( $token, true ) ? "won\n" : "lost\n";
	} else {
		wa12_check( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH(%s))=%s', $prefix, $prefix ) ), 'prefix_exists' );
		foreach ( array(
			$prefix . 'users' => 'id BIGINT AUTO_INCREMENT PRIMARY KEY,email VARCHAR(254) NOT NULL,KEY email (email)',
			$prefix . 'orders' => 'id BIGINT PRIMARY KEY,customer BIGINT NOT NULL,email VARCHAR(254) NOT NULL,paid INT NOT NULL,meta TEXT NOT NULL',
		) as $table => $columns ) {
			wa12_check( false !== $wpdb->query( "CREATE TABLE {$table} ({$columns}) ENGINE=InnoDB" ), 'create' );
			$owned[] = $table;
		}
		foreach ( array( 1, 2, 3, 4, 5, 6 ) as $id ) {
			$meta = json_encode( array( '_bsc_chat_thread_id' => 4 === $id ? $other : $thread ), JSON_THROW_ON_ERROR );
			$email = 6 === $id ? 'rollback@example.org' : 'guest@example.org';
			wa12_check( 1 === $wpdb->query( $wpdb->prepare( "INSERT INTO {$prefix}orders (id,customer,email,paid,meta) VALUES (%d,%d,%s,1,%s)", $id, 3 === $id ? 99 : 0, $email, $meta ) ), 'fixture' );
		}
		wa12_check( ! $service->request( $thread, 1, false ) && ! $service->request( $other, 1, true ) &&
			! $service->request( $thread, 3, true ) && ! $service->request( $thread, 4, true ), 'unauthorized' );
		wa12_check( $service->request( $thread, 1, true ) && $service->request( $thread, 2, true ) && $service->request( $thread, 5, true ) && $service->request( $thread, 6, true ), 'request' );
		wa12_check( 4 === count( $sent ) && ! $service->request( $thread, 1, true ), 'duplicate_request' );
		wa12_check( ! $service->confirm( $sent[0][1], false ) && ! $service->confirm( '1.' . str_repeat( 'a', 64 ), true ), 'consent_or_token' );
		wa12_check( ! $service->confirm( '3.' . explode( '.', $sent[0][1], 2 )[1], true ) &&
			! $service->confirm( '4.' . explode( '.', $sent[0][1], 2 )[1], true ), 'token_otro_pedido' );
		$wpdb->query( "UPDATE {$prefix}orders SET paid=0 WHERE id=2" );
		wa12_check( ! $service->confirm( $sent[1][1], true ), 'pago_revertido' );
		$wpdb->query( "UPDATE {$prefix}orders SET paid=1 WHERE id=2" );
		// Cambiar correo o perder el pago invalida el desafío.
		$wpdb->query( "UPDATE {$prefix}orders SET email='changed@example.org' WHERE id=5" );
		wa12_check( ! $service->confirm( $sent[2][1], true ), 'changed_email' );
		wa12_check( ! $service->confirm( $sent[3][1], true ) &&
			'0' === $wpdb->get_var( "SELECT COUNT(*) FROM {$prefix}users" ) &&
			'0' === $wpdb->get_var( "SELECT customer FROM {$prefix}orders WHERE id=6" ), 'rollback' );
		$children = array();
		try {
			// Dos confirmaciones del mismo enlace y otra del segundo pedido con igual correo.
			foreach ( array( $sent[0][1], $sent[0][1], $sent[1][1] ) as $token ) {
				$proc = proc_open( array( PHP_BINARY, __FILE__, 'worker', $prefix ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
				wa12_check( is_resource( $proc ), 'spawn' );
				$children[] = array( $proc, $pipes, $token );
			}
			foreach ( $children as [ $proc, $pipes, $token ] ) { wa12_check( "ready\n" === fgets( $pipes[1] ), 'ready' ); }
			foreach ( $children as [ $proc, $pipes, $token ] ) { fwrite( $pipes[0], $token . "\ngo\n" ); fclose( $pipes[0] ); }
			$out = array();
			foreach ( $children as [ $proc, $pipes, $token ] ) {
				$out[] = trim( stream_get_contents( $pipes[1] ) );
				fclose( $pipes[1] ); fclose( $pipes[2] );
				wa12_check( 0 === proc_close( $proc ), 'worker_exit' );
			}
			$children = array();
			sort( $out );
			wa12_check( array( 'lost', 'won', 'won' ) === $out, 'confirmations:' . implode( ',', $out ) .
				':users=' . $wpdb->get_var( "SELECT COUNT(*) FROM {$prefix}users" ) .
				':linked=' . $wpdb->get_var( "SELECT COUNT(*) FROM {$prefix}orders WHERE customer>0 AND id IN (1,2)" ) );
		} finally {
			foreach ( $children as [ $proc, $pipes ] ) {
				if ( is_resource( $proc ) ) { proc_terminate( $proc ); }
				foreach ( $pipes as $pipe ) { if ( is_resource( $pipe ) ) { fclose( $pipe ); } }
				if ( is_resource( $proc ) ) { proc_close( $proc ); }
			}
		}
		$id = $wpdb->get_var( "SELECT id FROM {$prefix}users WHERE email='guest@example.org'" );
		wa12_check( null !== $id && '1' === $wpdb->get_var( "SELECT COUNT(*) FROM {$prefix}users" ) &&
			(string) $id === $wpdb->get_var( "SELECT customer FROM {$prefix}orders WHERE id=1" ) &&
			(string) $id === $wpdb->get_var( "SELECT customer FROM {$prefix}orders WHERE id=2" ) &&
			'99' === $wpdb->get_var( "SELECT customer FROM {$prefix}orders WHERE id=3" ) &&
			'0' === $wpdb->get_var( "SELECT customer FROM {$prefix}orders WHERE id=4" ) &&
			'0' === $wpdb->get_var( "SELECT customer FROM {$prefix}orders WHERE id=5" ), 'ownership' );
		echo "WA12 OK\n";
	}
} catch ( Throwable $e ) {
	fwrite( STDERR, 'WA12 falló: ' . $e->getMessage() . "\n" );
	$exit = 1;
} finally {
	if ( ! $worker ) { foreach ( array_reverse( $owned ) as $table ) { $wpdb->query( "DROP TABLE IF EXISTS {$table}" ); } }
	$conn->close();
}
exit( $exit );
