<?php
/** Recuperación SQL aislada de OPS09. Solo CLI y MySQL desechable explícito. */
declare(strict_types=1);

use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\OperationsRecovery;
use BSC\Chat\Infrastructure\Db\Outbox;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Queue\Worker;
use BSC\Chat\Infrastructure\Queue\ActionScheduler;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) { exit( 1 ); }
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! extension_loaded( 'mysqli' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user )
	|| false === $pass || '' === $pass ) {
	throw new RuntimeException( 'ops09_disposable_database_required' );
}
define( 'ARRAY_A', 'ARRAY_A' );
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $connection instanceof mysqli ) { throw new RuntimeException( 'ops09_connection_failed' ); }
final class Ops09Db {
	public string $last_error = '';
	public function __construct( private mysqli $connection, public string $prefix ) {}
	public function prepare( string $sql, mixed ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback( '/%[sd]/', function ( array $m ) use ( &$i, $args ): string {
			$value = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $value : "'" . $this->connection->real_escape_string( (string) $value ) . "'";
		}, $sql );
	}
	public function query( string $sql ): int|bool {
		$r = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( $r instanceof mysqli_result ) { $r->free(); return true; }
		return false === $r ? false : $this->connection->affected_rows;
	}
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$r = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( ! $r instanceof mysqli_result ) { return array(); }
		$rows = $r->fetch_all( MYSQLI_ASSOC ); $r->free(); return $rows;
	}
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}
class_alias( Ops09Db::class, 'wpdb' );
function as_enqueue_async_action( string $hook, array $args, string $group ): int {
	$GLOBALS['ops09_scheduled'][] = array( $hook, $args, $group );
	return count( $GLOBALS['ops09_scheduled'] );
}
require_once __DIR__ . '/../Fakes/FixedClock.php';
$prefix = 'ops09' . bin2hex( random_bytes( 6 ) ) . '_';
$db = new Ops09Db( $connection, $prefix );
$owned = array();
$p = $prefix . 'bsc_chat_';
try {
	ops09_check( $name === $db->get_var( 'SELECT DATABASE()' ) );
	$definitions = array(
		'identities' => 'id INT PRIMARY KEY,channel VARCHAR(16),account_key BINARY(32)',
		'threads' => 'id CHAR(36) PRIMARY KEY,identity_id INT,team_id INT,version INT',
		'jobs' => 'id CHAR(36) PRIMARY KEY,thread_id CHAR(36),kind VARCHAR(32),ref_id CHAR(36),state VARCHAR(16),attempts INT,version INT,due_at DATETIME(6),lease_until DATETIME(6),lease_id CHAR(36),last_reason VARCHAR(64)',
		'messages' => 'id CHAR(36) PRIMARY KEY,thread_id CHAR(36),delivery VARCHAR(16)',
		'changes' => 'change_id BIGINT AUTO_INCREMENT PRIMARY KEY,team_id INT,thread_id CHAR(36),entity VARCHAR(32),ref_id CHAR(36),version INT,actor_id INT,reason VARCHAR(64),recorded_at DATETIME(6)',
	);
	foreach ( $definitions as $table => $definition ) {
		$name_table = $p . $table;
		ops09_check( false !== $db->query( "CREATE TABLE `{$name_table}` ({$definition}) ENGINE=InnoDB" ) );
		$owned[] = $name_table;
	}
	$key = str_repeat( 'a', 64 );
	$other = str_repeat( 'b', 64 );
	ops09_check( false !== $db->query( "INSERT INTO `{$p}identities` VALUES (1,'whatsapp',UNHEX('{$key}')),(2,'instagram',UNHEX('{$other}'))" ) );
	$thread = '11111111-1111-4111-8111-111111111111';
	$foreign = '22222222-2222-4222-8222-222222222222';
	ops09_check( false !== $db->query( "INSERT INTO `{$p}threads` VALUES ('{$thread}',1,2,1),('{$foreign}',2,3,1)" ) );
	$ids = array();
	for ( $i = 1; $i <= 6; ++$i ) {
		$id = sprintf( '00000000-0000-4000-8000-%012d', $i );
		$ids[] = $id;
		$t = 5 === $i ? $foreign : $thread;
		$state = in_array( $i, array( 1, 3, 6 ), true ) ? 'leased' : 'in_flight';
		$expiry = 3 === $i ? 'DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 1 HOUR)' : 'DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 HOUR)';
		$attempts = 6 === $i ? 4 : 1;
		ops09_check( false !== $db->query( "INSERT INTO `{$p}jobs` VALUES ('{$id}','{$t}','message.send','{$id}','{$state}',{$attempts},1,UTC_TIMESTAMP(6),{$expiry},NULL,NULL)" ) );
		ops09_check( false !== $db->query( "INSERT INTO `{$p}messages` VALUES ('{$id}','{$t}','in_flight')" ) );
	}
	$clock = new FixedClock( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
	$unthreaded = '00000000-0000-4000-8000-000000000007';
	ops09_check( false !== $db->query( "INSERT INTO `{$p}jobs` VALUES ('{$unthreaded}',NULL,'web_ingest','{$unthreaded}','in_flight',1,1,UTC_TIMESTAMP(6),DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 HOUR),NULL,NULL)" ) );
	$queue = new Outbox( $db, $clock );
	ops09_check( 1 === $queue->recover( true ) );
	ops09_check( 'in_flight' === $db->get_var( $db->prepare( "SELECT state FROM `{$p}jobs` WHERE id=%s", $ids[1] ) ) );
	$work = new UnitOfWork( $db );
	$recovery = new OperationsRecovery( $db, $work, new AuditStore( $db, $work ), $clock,
		static fn( int $account, string $channel ): string => 'whatsapp' === $channel ? $key : $other,
		static fn( int $order ): ?bool => null );
	$state = static fn( string $id ): ?string => $db->get_var( $db->prepare( "SELECT state FROM `{$p}jobs` WHERE id=%s", $id ) );
	ops09_check( ! $recovery->jobs( 1, 2, 'whatsapp', 100 ) );
	ops09_check( 'pending' === $state( $ids[0] ) && 'uncertain' === $state( $ids[1] ) );
	ops09_check( 'leased' === $state( $ids[2] ) && 'uncertain' === $state( $ids[3] ) && 'in_flight' === $state( $ids[4] ) );
	ops09_check( 'failed' === $state( $ids[5] ) );
	ops09_check( 'uncertain' === $db->get_var( $db->prepare( "SELECT delivery FROM `{$p}messages` WHERE id=%s", $ids[1] ) ) );
	ops09_check( '2' === $db->get_var( "SELECT COUNT(*) FROM `{$p}changes` WHERE reason='transport_abandoned'" ) );
	$recovery->jobs( 1, 2, 'whatsapp', 100 );
	ops09_check( '2' === $db->get_var( "SELECT COUNT(*) FROM `{$p}changes`" ) );
	$effects = 0;
	$worker = new Worker( $queue );
	$handler = static function ( string $id, callable $begin ) use ( &$effects ): string { $begin(); ++$effects; return 'done'; };
	ops09_check( array( $ids[0] ) === $queue->due_ids() );
	$scheduler = new ActionScheduler();
	$scheduler->enqueue( $ids[0] );
	$scheduler->enqueue( $ids[0] );
	ops09_check( 2 === count( $GLOBALS['ops09_scheduled'] ) );
	$worker->run( $ids[0], $handler );
	$worker->run( $ids[0], $handler );
	$worker->run( $ids[1], $handler );
	$worker->run( $ids[2], $handler );
	$worker->run( $ids[3], $handler );
	ops09_check( 1 === $effects && 'done' === $state( $ids[0] ) );
	echo "OPS09 SQL OK\n";
} finally {
	$cleanup_failed = false;
	foreach ( array_reverse( $owned ) as $table ) {
		if ( false === $db->query( "DROP TABLE `{$table}`" ) ) { $cleanup_failed = true; }
	}
	$connection->close();
	if ( $cleanup_failed ) { throw new RuntimeException( 'ops09_cleanup_failed' ); }
}
