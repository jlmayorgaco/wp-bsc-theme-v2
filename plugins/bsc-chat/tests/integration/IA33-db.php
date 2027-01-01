<?php
/**
 * IA33. Purga real de referencias de foto y nota de voz en el hecho cifrado, sobre MySQL desechable.
 *
 * Ejercita `Module::media_purge` y `Module::media_source` sobre la tabla de eventos de la migración. Sin red ni datos reales.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\MediaReview;
use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Infrastructure\Meta\EventCodec;
use BSC\Chat\Module;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "IA33-db requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $value, $flags, $depth );
}

/** Lo justo de wpdb para leer y reescribir un evento. */
class wpdb {
	public function __construct( private mysqli $connection, public string $prefix ) {}
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%s/',
			function () use ( &$i, $args ): string {
				return "'" . $this->connection->real_escape_string( (string) $args[ $i++ ] ) . "'";
			},
			$sql
		);
	}
	public function query( string $sql ): int|bool {
		$result = $this->connection->query( $sql );
		return true === $result ? $this->connection->affected_rows : false !== $result;
	}
	public function get_row( string $sql, string $output ): ?array {
		$result = $this->connection->query( $sql );
		return $result instanceof mysqli_result ? $result->fetch_assoc() : null;
	}
}

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class_name, $prefix ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

$checks = 0;
$check  = static function ( bool $ok, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $ok ) {
		throw new RuntimeException( 'IA33-db: ' . $message );
	}
};

mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $connection instanceof mysqli ) {
	fwrite( STDERR, "IA33-db: sin conexión.\n" );
	exit( 1 );
}
$table_prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$table        = $table_prefix . 'bsc_chat_events';
putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 48 ) ) );

try {
	$tables = require dirname( __DIR__, 2 ) . '/migrations/001_tables.php';
	$check( true === $connection->query( strtr( $tables['events'], array( '{prefix}' => $table_prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'tabla de eventos' );
	$db              = new wpdb( $connection, $table_prefix );
	$GLOBALS['wpdb'] = $db;
	$invoke          = static fn( string $method, mixed ...$args ): mixed => ( new ReflectionMethod( Module::class, $method ) )->invoke( null, ...$args );
	$crypto          = $invoke( 'crypto' );

	$cases = array(
		'11111111-1111-4111-8111-111111111111' => array(
			'message.image',
			array(
				MediaReview::IMAGE_REF  => '1234567',
				MediaReview::IMAGE_MIME => 'image/png',
				MediaReview::IMAGE_SIZE => '20',
			),
		),
		'33333333-3333-4333-8333-333333333333' => array(
			EventCodec::VOICE_KIND,
			array(
				EventCodec::AUDIO_REF     => '7654321',
				EventCodec::AUDIO_SECONDS => '12.5',
			),
		),
	);
	foreach ( $cases as $id => list( $kind, $metadata ) ) {
		$fingerprint = hash( 'sha256', $id );
		$item        = new ChannelEvent( new InboundEvent( 'whatsapp', 'account', 'cliente', 'ia33-' . $id, 'm-' . $id, new DateTimeImmutable( '2027-01-01T12:00:00Z' ) ), $kind, null, false, true, $metadata + array( 'synthetic' => 'se conserva' ) );
		$cipher      = $crypto->encrypt( EventCodec::encode( $item ), 'event:' . $fingerprint );
		$check( 1 === $db->query( $db->prepare( "INSERT INTO `{$table}` (id,dedupe_key,kind,payload_cipher,state,received_at) VALUES (%s,UNHEX(%s),%s,UNHEX(%s),'processed',UTC_TIMESTAMP(6))", $id, $fingerprint, $kind, bin2hex( $cipher ) ) ), 'evento sintético' );
		$source = $invoke( 'media_source', $id );
		$check( is_array( $source ) && reset( $metadata ) === $source['ref'], 'antes de purgar hay referencia: ' . $kind );

		$invoke( 'media_purge', $id );
		$stored = (string) $db->get_row( $db->prepare( "SELECT payload_cipher FROM `{$table}` WHERE id=%s", $id ), ARRAY_A )['payload_cipher'];
		$plain  = $crypto->decrypt( $stored, 'event:' . $fingerprint );
		$clean  = EventCodec::decode( $plain );
		$check( $stored !== $cipher && array( 'synthetic' => 'se conserva' ) === $clean->metadata && $kind === $clean->kind, 'la reescritura cifrada quita solo el medio: ' . $kind );
		$check( ! str_contains( $plain, (string) reset( $metadata ) ) && null === $invoke( 'media_source', $id ), 'sin referencia recuperable: ' . $kind );

		$invoke( 'media_purge', $id );
		$check( (string) $db->get_row( $db->prepare( "SELECT payload_cipher FROM `{$table}` WHERE id=%s", $id ), ARRAY_A )['payload_cipher'] === $stored, 'repetir la purga no reescribe: ' . $kind );
	}
} finally {
	$connection->query( "DROP TABLE IF EXISTS `{$table}`" );
	$connection->close();
}

echo "IA33-db: $checks comprobaciones correctas.\n";
