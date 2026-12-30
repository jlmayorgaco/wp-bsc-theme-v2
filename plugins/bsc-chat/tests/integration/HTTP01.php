<?php
/**
 * Pruebas REST y recibos sobre MySQL desechable.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $data, $flags, $depth ); }

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\TeamAccess;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

// Los descriptores de `routes/` terminan con `exit` sin ABSPATH: sin esta línea la suite salía en verde sin probar nada.
defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' );

foreach ( array( 'Ports/TeamAccess', 'Admin/Capabilities', 'Admin/TeamPolicy', 'Ports/UnitOfWork', 'Infrastructure/Db/UnitOfWork', 'Infrastructure/Security/Encryption', 'Application/Data/CommandInput', 'Application/OperationRejected', 'Http/Errors', 'Http/RequestGuard', 'Http/Routes' ) as $file ) {
	require_once __DIR__ . '/../../src/' . $file . '.php';
}

define( 'ARRAY_A', 'ARRAY_A' );

function wp_generate_uuid4(): string {
	$b = bin2hex( random_bytes( 16 ) );
	return substr( $b, 0, 8 ) . '-' . substr( $b, 8, 4 ) . '-' . substr( $b, 12, 4 ) . '-' . substr( $b, 16, 4 ) . '-' . substr( $b, 20 );
}
function get_current_user_id(): int {
	return 7;
}
function wp_validate_auth_cookie( string $cookie, string $scheme ): int {
	return $GLOBALS['http_cookie'] ? 7 : 0;
}
function wp_verify_nonce( string $nonce, string $action ): bool {
	return 'valid' === $nonce && 'wp_rest' === $action;
}
function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['http_routes'][ $args['methods'] . ' ' . $route ] = $args;
}
final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
}
final class Http01Response {
	public function __construct( public array $data, public int $status, public array $headers ) {}
}
class_alias( Http01Response::class, 'WP_REST_Response' );
final class WP_REST_Request {
	public function __construct( public string $body, public string $nonce, public string $key ) {}
	public function get_method(): string { return 'POST'; }
	public function get_header( string $name ): string {
		return match ( strtolower( $name ) ) {
			'x-wp-nonce' => $this->nonce,
			'idempotency-key' => $this->key,
			'content-type' => 'application/json',
			default => '',
		};
	}
	public function get_url_params(): array { return array( 'thread_id' => '11111111-1111-1111-1111-111111111111' ); }
	public function get_body(): string { return $this->body; }
	public function get_query_params(): array { return array(); }
	public function get_route(): string { return '/bsc-chat/v1/threads/11111111-1111-1111-1111-111111111111/messages'; }
}

/** Adaptador mínimo para ejecutar SQL real sin WordPress. */
final class Http01Db {
	public function __construct( public mysqli $connection, public string $prefix ) {}
	public function suppress_errors( bool $value ): bool { return false; }
	public function prepare( string $sql, int|string ...$values ): string {
		$index = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( array $match ) use ( &$index, $values ): string {
				$value = $values[ $index++ ];
				return '%d' === $match[0] ? (string) (int) $value : "'" . $this->connection->real_escape_string( (string) $value ) . "'";
			},
			$sql
		) ?? '';
	}
	public function query( string $sql ): int|bool {
		$result = $this->connection->query( $sql );
		return true === $result ? $this->connection->affected_rows : $result;
	}
	public function get_var( string $sql ): ?string {
		$result = $this->connection->query( $sql );
		return $result instanceof mysqli_result ? (string) $result->fetch_row()[0] : null;
	}
	public function get_row( string $sql, string $format ): ?array {
		$result = $this->connection->query( $sql );
		return $result instanceof mysqli_result ? $result->fetch_assoc() : null;
	}
}
class_alias( Http01Db::class, 'wpdb' );

function http01_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port )
	|| (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
	fwrite( STDERR, "HTTP01 requiere MySQL desechable.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $connection instanceof mysqli ) {
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$table = $prefix . 'bsc_chat_events';
$owned = false;
$exit = 0;
try {
	http01_check( $name === $connection->query( 'SELECT DATABASE()' )->fetch_row()[0], 'Base inesperada.' );
	$owned = $connection->query( "CREATE TABLE $table (id CHAR(36) PRIMARY KEY,dedupe_key BINARY(32) NOT NULL UNIQUE,kind VARCHAR(48) NOT NULL,actor_id BIGINT UNSIGNED,body_digest BINARY(32),payload_cipher MEDIUMBLOB,state VARCHAR(20),received_at DATETIME(6)) ENGINE=InnoDB" );
	http01_check( true === $owned, 'No se creó la tabla.' );
	$db = new Http01Db( $connection, $prefix );
	$access = new class implements TeamAccess {
		public bool $enabled = true;
		public function session_active( int $user_id ): bool { return $this->enabled && 7 === $user_id; }
		public function member( int $user_id, int $account, int $team, string $channel ): bool { return 1 === $account && 2 === $team && 'whatsapp' === $channel; }
		public function capable( int $user_id, string $capability ): bool { return 'bsc_chat_reply' === $capability; }
	};
	foreach ( array( 'offer_unavailable', 'price_changed' ) as $code ) {
		$business = Errors::response( new Errors( $code ) );
		http01_check( 422 === $business->data['status'] && 'bsc_chat_' . $code === $business->code, 'Motivo de compra.' );
	}
	$unexpected = Errors::response( new Errors( 'private_marker' ) );
	http01_check( 'bsc_chat_unavailable' === $unexpected->code && 503 === $unexpected->data['status'], 'Error desconocido.' );
	$guard = new RequestGuard( new TeamPolicy( $access ), $db, new UnitOfWork( $db ), new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) ) );
	$routes = new Routes( $guard );
	$count = 0;
	$team = 2;
	$routes->bind(
		'Inbox_send',
		static function () use ( &$team ): array { return array( 'account' => 1, 'team' => $team, 'channel' => 'whatsapp', 'assignee' => 7 ); },
		static function () use ( &$count ): array { return array( 'id' => ++$count, 'secret' => 'hidden' ); },
		static fn( array $raw ): array => array( 'id' => $raw['id'] ),
		static fn( array $query ): array => array()
	);
	$routes->register();
	$route = $GLOBALS['http_routes']['POST /threads/(?P<thread_id>[0-9a-fA-F-]{36})/messages'];
	$GLOBALS['http_cookie'] = true;
	$key = '22222222-2222-2222-2222-222222222222';
	$request = new WP_REST_Request( '{"version":1,"text":"synthetic"}', 'valid', $key );
	http01_check( true === $route['permission_callback']( $request ), 'Permiso válido.' );
	$first = $route['callback']( $request );
	$again = $route['callback']( $request );
	http01_check( 202 === $first->status && $first->data === $again->data && 1 === $count && ! isset( $first->data['secret'] ), 'Repetición o proyección.' );
	$reordered = $route['callback']( new WP_REST_Request( '{"text":"synthetic","version":1}', 'valid', $key ) );
	http01_check( $first->data === $reordered->data && 1 === $count, 'Orden de campos.' );
	$conflict = $route['callback']( new WP_REST_Request( '{"version":2,"text":"synthetic"}', 'valid', $key ) );
	http01_check( $conflict instanceof WP_Error && 409 === $conflict->data['status'] && isset( $conflict->data['request_id'] ), 'Conflicto.' );
	$access->enabled = false;
	$denied = $route['callback']( $request );
	http01_check( $denied instanceof WP_Error && 403 === $denied->data['status'], 'Revocación.' );
	$access->enabled = true;
	$team = 3;
	$denied = $route['callback']( $request );
	http01_check( $denied instanceof WP_Error && 403 === $denied->data['status'], 'Equipo ajeno.' );
	$team = 2;
	$GLOBALS['http_cookie'] = false;
	http01_check( $route['callback']( $request ) instanceof WP_Error, 'Cookie ausente.' );
	$GLOBALS['http_cookie'] = true;
	http01_check( $route['callback']( new WP_REST_Request( $request->body, '', $key ) ) instanceof WP_Error, 'Nonce ausente.' );
	http01_check( $route['callback']( new WP_REST_Request( '{"version":1,"text":"x","extra":1}', 'valid', $key ) ) instanceof WP_Error, 'Campo extra.' );
	http01_check( ! Routes::valid_body( 'CartInput', array( 'version' => 1, 'cart_version' => 0, 'lines' => array( array( 'product_id' => 1, 'quantity' => 21 ) ) ) ), 'Cantidad inválida.' );
	http01_check( ! Routes::valid_query( 'Inbox_list', array( 'limit' => 51 ) ) && ! Routes::valid_query( 'Inbox_list', array( 'extra' => 'x' ) ), 'Consulta inválida.' );
	$rollback_key = '33333333-3333-3333-3333-333333333333';
	try {
		$guard->command( 7, '/bsc-chat/v1/test', 'POST', $rollback_key, array( 'version' => 1 ), static function (): void {}, static function (): array { throw new RuntimeException( 'synthetic_failure' ); } );
		throw new LogicException( 'Fallo no propagado.' );
	} catch ( RuntimeException $error ) {
		http01_check( 'synthetic_failure' === $error->getMessage(), 'Error inesperado.' );
	}
	$result = $guard->command( 7, '/bsc-chat/v1/test', 'POST', $rollback_key, array( 'version' => 1 ), static function (): void {}, static fn(): array => array( 'status' => 200, 'data' => array( 'ok' => true ) ) );
	http01_check( true === $result['data']['ok'], 'Reintento tras rollback.' );
	echo "HTTP01 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'HTTP01: ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	if ( true === $owned && preg_match( '/^t[0-9a-f]{10}_bsc_chat_events$/D', $table ) ) {
		$connection->query( "DROP TABLE $table" );
	}
}
exit( $exit );
