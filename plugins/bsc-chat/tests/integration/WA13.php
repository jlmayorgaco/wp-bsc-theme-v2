<?php
/** Concurrencia de cupón con el data store CPT real de Woo, sin cargar WordPress. */
declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) ||
	(int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user ||
	'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
	fwrite( STDERR, "WA13 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
$woo = __DIR__ . '/../../../../../../plugins/woocommerce/includes/data-stores/class-wc-coupon-data-store-cpt.php';
if ( ! is_file( $woo ) ) {
	fwrite( STDERR, "WA13 requiere el archivo fuente local de WooCommerce.\n" );
	exit( 1 );
}
// Solo permite incluir la clase fuente. No se carga wp-load.php ni la tienda.
define( 'ABSPATH', __DIR__ . '/no-wordpress/' );
class WC_Data_Store_WP {}
interface WC_Coupon_Data_Store_Interface {}
interface WC_Object_Data_Store_Interface {}
require_once $woo;
require_once __DIR__ . '/../../src/Infrastructure/Store/WaCouponReservation.php';

final class Wa13Db {
	public string $posts;
	public string $postmeta;
	public function __construct( private mysqli $conn, string $prefix ) {
		$this->posts = $prefix . 'posts';
		$this->postmeta = $prefix . 'postmeta';
	}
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
		if ( $r instanceof mysqli_result ) { $r->free(); return true; }
		return false === $r ? false : $this->conn->affected_rows;
	}
	public function get_var( string $sql ): ?string {
		$r = $this->conn->query( $sql );
		if ( ! $r instanceof mysqli_result ) { throw new RuntimeException( 'select_failed' ); }
		$row = $r->fetch_row();
		$r->free();
		return $row ? (string) $row[0] : null;
	}
}
function get_option( $key, $default = false ) { return 1; }
function apply_filters( $key, $value ) { return $value; }
function metadata_exists( $type, $id, $key ) { return true; }
function wp_generate_password( $length, $special = true ) { return substr( bin2hex( random_bytes( 8 ) ), 0, $length ); }
function wp_cache_delete( $key, $group ) { return true; }
function delete_post_meta( $id, $key ) {
	global $wpdb;
	return 1 === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s", $id, $key ) );
}
function wc_format_coupon_code( $code ) { return strtolower( $code ); }
function wc_is_same_coupon( $a, $b ) { return strtolower( $a ) === strtolower( $b ); }
// Adaptador mínimo de WC_Coupon. La reserva SQL la ejecuta la clase fuente real.
class WC_Coupon {
	public function __construct( $code ) {}
	public function get_id() { return 1; }
	public function get_code() { return 'promo'; }
	public function get_usage_limit() { return 1; }
	public function get_usage_limit_per_user() { return 0; }
	public function get_email_restrictions() { return array(); }
	public function get_meta_cache_key() { return 'coupon-1'; }
	public function get_data_store() { return new Wa13Native(); }
}
class Wa13Native extends WC_Coupon_Data_Store_CPT {
	public function get_current_class_name() { return WC_Coupon_Data_Store_CPT::class; }
}
// Adaptador de aplicación de pedido. Simula el registro del uso dentro de la transacción.
class Wa13Order {
	public function get_customer_id() { return 7; }
	public function apply_coupon( $coupon ) {
		global $wpdb, $results;
		if ( 0 !== (int) ( new Wa13Native() )->get_tentative_usage_count( 1 ) ) { return false; }
		if ( 1 !== $wpdb->query( "UPDATE {$wpdb->postmeta} SET meta_value=CAST(meta_value AS UNSIGNED)+1 WHERE post_id=1 AND meta_key='usage_count'" ) ) { return false; }
		return 1 === $wpdb->query( "INSERT INTO {$results} (winner) VALUES (1)" );
	}
}
function wa13_check( bool $ok, string $reason ): void { if ( ! $ok ) { throw new RuntimeException( $reason ); } }
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $conn instanceof mysqli ) { fwrite( STDERR, "WA13 no pudo conectar.\n" ); exit( 1 ); }
if ( false === $conn->query( 'SET SESSION innodb_lock_wait_timeout=5' ) ) {
	$conn->close();
	fwrite( STDERR, "WA13 no pudo limitar la espera de bloqueo.\n" );
	exit( 1 );
}
$worker = 'worker' === ( $argv[1] ?? '' );
$prefix = $worker ? ( $argv[2] ?? '' ) : 'wa13' . bin2hex( random_bytes( 6 ) ) . '_';
if ( ! preg_match( '/^wa13[0-9a-f]{12}_$/D', $prefix ) ) { exit( 1 ); }
$wpdb = new Wa13Db( $conn, $prefix );
$results = $prefix . 'results';
$owned = array();
$exit = 0;
try {
	if ( $worker ) {
		echo "ready\n";
		flush();
		wa13_check( "go\n" === fgets( STDIN ), 'barrier' );
		wa13_check( false !== $wpdb->query( 'START TRANSACTION' ), 'begin' );
		try {
			BSC\Chat\Infrastructure\Store\WaCouponReservation::apply( new Wa13Order(), 'promo', 7 );
			wa13_check( false !== $wpdb->query( 'COMMIT' ), 'commit' );
			echo "won\n";
		} catch ( RuntimeException $e ) {
			$wpdb->query( 'ROLLBACK' );
			wa13_check( 'coupon_limit_unavailable' === $e->getMessage(), 'unexpected_worker_failure' );
			echo "lost\n";
		}
	} else {
		wa13_check( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH(%s))=%s', $prefix, $prefix ) ), 'prefix_exists' );
		foreach ( array(
			$wpdb->posts => 'id BIGINT PRIMARY KEY',
			$wpdb->postmeta => 'meta_id BIGINT AUTO_INCREMENT PRIMARY KEY,post_id BIGINT NOT NULL,meta_key VARCHAR(255) NOT NULL,meta_value TEXT,KEY post_id (post_id)',
			$results => 'id BIGINT AUTO_INCREMENT PRIMARY KEY,winner INT NOT NULL',
		) as $table => $columns ) {
			wa13_check( false !== $wpdb->query( "CREATE TABLE {$table} ({$columns}) ENGINE=InnoDB" ), 'create' );
			$owned[] = $table;
		}
		wa13_check( 1 === $wpdb->query( "INSERT INTO {$wpdb->posts} VALUES (1)" ), 'post' );
		wa13_check( 1 === $wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id,meta_key,meta_value) VALUES (1,'usage_count','0')" ), 'count' );
		wa13_check( false !== $wpdb->query( 'START TRANSACTION' ), 'begin rollback' );
		BSC\Chat\Infrastructure\Store\WaCouponReservation::apply( new Wa13Order(), 'promo', 7 );
		wa13_check( false !== $wpdb->query( 'ROLLBACK' ), 'rollback' );
		wa13_check( '0' === $wpdb->get_var( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key='usage_count'" ) &&
			'0' === $wpdb->get_var( "SELECT COUNT(*) FROM {$results}" ), 'rollback persisted' );
		$children = array();
		try {
			for ( $i = 0; $i < 2; ++$i ) {
				$proc = proc_open( array( PHP_BINARY, __FILE__, 'worker', $prefix ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
				wa13_check( is_resource( $proc ), 'spawn' );
				$children[] = array( $proc, $pipes );
			}
			foreach ( $children as [ $proc, $pipes ] ) { wa13_check( "ready\n" === fgets( $pipes[1] ), 'ready' ); }
			foreach ( $children as [ $proc, $pipes ] ) { fwrite( $pipes[0], "go\n" ); fclose( $pipes[0] ); }
			$out = array();
			foreach ( $children as [ $proc, $pipes ] ) {
				$out[] = trim( stream_get_contents( $pipes[1] ) );
				fclose( $pipes[1] ); fclose( $pipes[2] );
				wa13_check( 0 === proc_close( $proc ), 'worker_exit' );
			}
			$children = array();
			sort( $out );
			wa13_check( array( 'lost', 'won' ) === $out, 'not_one_winner' );
			wa13_check( '1' === $wpdb->get_var( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key='usage_count'" ) &&
				'1' === $wpdb->get_var( "SELECT COUNT(*) FROM {$results}" ), 'duplicate_usage' );
			wa13_check( '0' === $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key<>'usage_count'" ), 'hold_not_released' );
		} finally {
			foreach ( $children as [ $proc, $pipes ] ) {
				if ( is_resource( $proc ) ) { proc_terminate( $proc ); }
				foreach ( $pipes as $pipe ) { if ( is_resource( $pipe ) ) { fclose( $pipe ); } }
				if ( is_resource( $proc ) ) { proc_close( $proc ); }
			}
		}
		echo "WA13 OK\n";
	}
} catch ( Throwable $e ) {
	fwrite( STDERR, 'WA13 falló: ' . $e->getMessage() . "\n" );
	$exit = 1;
} finally {
	if ( ! $worker ) {
		foreach ( array_reverse( $owned ) as $table ) { $wpdb->query( "DROP TABLE IF EXISTS {$table}" ); }
	}
	$conn->close();
}
exit( $exit );
