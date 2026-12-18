<?php
/**
 * Exercise analytics on an isolated MySQL prefix.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Infrastructure\Analytics\MySqlAnalyticsStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
require_once __DIR__ . '/../../src/Ports/AnalyticsStore.php';
require_once __DIR__ . '/../../src/Infrastructure/Analytics/MySqlAnalyticsStore.php';
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Minimal WordPress database surface for the isolated connection. */
final class BI02Connection {
	public string $last_error = '';

	/**
	 * Connect the test adapter to its owned prefix.
	 * @param mysqli $connection Isolated connection.
	 * @param string $prefix Random table prefix.
	 */
	public function __construct( private mysqli $connection, public string $prefix ) {}

	/**
	 * Quote values using the connection character set.
	 * @param string $sql Query template.
	 * @param string ...$values Values to quote.
	 */
	public function prepare( string $sql, string ...$values ): string {
		return sprintf( $sql, ...array_map( fn( string $v ): string => "'" . $this->connection->real_escape_string( $v ) . "'", $values ) );
	}

	/**
	 * Execute a statement.
	 * @param string $sql SQL statement.
	 */
	public function query( string $sql ): bool {
		$result = $this->connection->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( $result instanceof mysqli_result ) {
			$result->free();
		}
		return false !== $result;
	}

	/**
	 * Fetch associative rows.
	 * @param string $sql SQL statement.
	 * @param string $format Requested format.
	 * @return array<int,array<string,mixed>>
	 */
	public function get_results( string $sql, string $format ): array {
		$result = $this->connection->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}

	/**
	 * Fetch one scalar.
	 * @param string $sql SQL statement.
	 */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql, ARRAY_A );
		$value = isset( $rows[0] ) ? reset( $rows[0] ) : null;
		return null === $value ? null : (string) $value;
	}
}

// Alias limitado a este proceso CLI para no declarar otra clase global de WordPress.
class_alias( BI02Connection::class, 'wpdb' );

/**
 * Assert a test condition.
 * @param bool   $condition Expected truth.
 * @param string $message Failure description.
 * @throws RuntimeException On failure.
 */
function bi02_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "BI02 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $connection instanceof mysqli ) {
	fwrite( STDERR, "BI02 no pudo conectar.\n" );
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db = new BI02Connection( $connection, $prefix );
$owned = false;
$exit_code = 0;
try {
	bi02_check( $name === $db->get_var( 'SELECT DATABASE()' ), 'Base inesperada.' );
	bi02_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'Prefijo ocupado.' );
	$owned = true;
	$store = new MySqlAnalyticsStore( $db );
	$store->migrate();
	$store->migrate();
	$time = '2026-11-03 12:00:00.000000';
	$expiry = '2026-11-04 12:00:00.000000';
	$episode = '00000000-0000-0000-0000-000000000001';
	$episode_fact = array( 'id' => $episode, 'thread_id' => $episode, 'channel' => 'web', 'purpose' => 'purchase', 'started_at' => $time, 'expires_at' => $expiry );
	$store->put( 'episodes', $episode_fact );
	$store->put( 'episodes', $episode_fact );
	$touch = array( 'touch_key' => str_repeat( 'c', 64 ), 'episode_id' => $episode, 'evidence' => 'session', 'occurred_at' => $time, 'expires_at' => $expiry );
	$store->put( 'touches', $touch );
	$store->put( 'touches', $touch );
	$credit = array( 'order_id' => 1, 'model_version' => 'v1', 'episode_id' => $episode, 'evidence' => 'session', 'assigned_at' => $time, 'expires_at' => $expiry );
	$store->put( 'order_credit', $credit );
	$store->put( 'order_credit', $credit );
	bi02_check( 1 === count( $store->read( 'order_credit', $time, $expiry, $episode, null, 'v1' ) ), 'Crédito duplicado.' );
	$ad = array( 'account_id' => '123', 'ad_id' => '456', 'local_day' => '2026-11-03', 'timezone_name' => 'America/Bogota', 'currency' => 'COP', 'adset_id' => '789', 'campaign_id' => '101', 'impressions' => 10, 'clicks' => 2, 'spend_minor' => 100, 'synced_at' => $time );
	$store->put( 'ad_day', $ad );
	$store->put( 'ad_day', array_merge( $ad, array( 'spend_minor' => 200 ) ) );
	$ads = $store->read( 'ad_day', '2026-11-03', '2026-11-04' );
	bi02_check( 1 === count( $ads ) && '200' === (string) $ads[0]['spend_minor'], 'Gasto diario duplicado.' );
	$signal = array( 'event_key' => str_repeat( 'a', 64 ), 'episode_id' => $episode, 'channel' => 'web', 'kind' => 'message.in', 'actor' => 'customer', 'occurred_at' => $time, 'received_at' => $time, 'expires_at' => $expiry );
	$store->put( 'signals', $signal );
	$store->put( 'signals', $signal );
	bi02_check( 1 === count( $store->read( 'signals', $time, $expiry, $episode ) ), 'Duplicado de señal.' );
	foreach ( array( array_merge( $signal, array( 'message' => 'private' ) ), array_merge( $signal, array( 'occurred_at' => '2026-02-30 12:00:00.000000' ) ), array_merge( $signal, array( 'currency' => 'XXX' ) ) ) as $invalid ) {
		$rejected = false;
		try {
			$store->put( 'signals', $invalid );
		} catch ( InvalidArgumentException $error ) {
			$rejected = true;
		}
		bi02_check( $rejected, 'Carga inválida aceptada.' );
	}
	$movement = array( 'evidence_key' => str_repeat( 'b', 64 ), 'order_id' => 1, 'kind' => 'payment', 'amount_minor' => 10000, 'currency' => 'COP', 'effective_at' => $time, 'received_at' => $time );
	$store->put( 'movements', $movement );
	$store->put( 'movements', $movement );
	$conflict = false;
	try {
		$store->put( 'movements', array_merge( $movement, array( 'amount_minor' => 20000 ) ) );
	} catch ( RuntimeException $error ) {
		$conflict = true;
	}
	bi02_check( $conflict, 'Conflicto monetario aceptado.' );
	$store->purge( $expiry );
	bi02_check( 0 === count( $store->read( 'signals', $time, $expiry ) ), 'Señal caducada presente.' );
	bi02_check( 0 === count( $store->read( 'episodes', $time, $expiry ) ) && 0 === count( $store->read( 'touches', $time, $expiry ) ), 'Vínculos caducados presentes.' );
	bi02_check( 1 === count( $store->read( 'movements', $time, $expiry ) ), 'Libro alterado por purga.' );
	echo "BI02 OK: instalación repetida, señales, validación, libro y purga.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'BI02 falló: ' . ( $error instanceof RuntimeException || $error instanceof InvalidArgumentException ? $error->getMessage() : get_class( $error ) ) . "\n" );
	$exit_code = 1;
} finally {
	if ( $owned ) {
		foreach ( array_keys( require __DIR__ . '/../../migrations/003_analytics.php' ) as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_bi_{$table}`" );
		}
	}
	$connection->close();
}
exit( $exit_code );
