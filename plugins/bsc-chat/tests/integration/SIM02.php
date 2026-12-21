<?php
/**
 * SIM02: rutas REST de escenarios y comandos de simulación.
 *
 * Arranca el camino real: descriptor `routes/simulation.php` → Routes (sesión, nonce, capacidad, recibo HTTP) → SimulationController
 * → Run + World (adaptadores falsos) → PersistentStore sobre MySQL desechable. Sin WordPress, sin red y sin tablas comerciales:
 * la única tabla de datos es una `options` propia de la prueba.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Http\Routes;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Http\SimulationController;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Simulation\PersistentStore;
use BSC\Chat\Infrastructure\Simulation\SeedShop;
use BSC\Chat\Infrastructure\Simulation\World;
use BSC\Chat\Ports\TeamAccess;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/tests/bootstrap.php';
spl_autoload_register(
	static function ( string $class ) use ( $root ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
// Los descriptores de `routes/` terminan con `exit` sin ABSPATH.
defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}
function wp_generate_uuid4(): string {
	$b = bin2hex( random_bytes( 16 ) );
	return substr( $b, 0, 8 ) . '-' . substr( $b, 8, 4 ) . '-' . substr( $b, 12, 4 ) . '-' . substr( $b, 16, 4 ) . '-' . substr( $b, 20 );
}
function get_current_user_id(): int {
	return (int) $GLOBALS['sim02_user'];
}
function wp_validate_auth_cookie( string $cookie, string $scheme ): int {
	return (int) $GLOBALS['sim02_user'];
}
function wp_verify_nonce( string $nonce, string $action ): bool {
	return 'valid' === $nonce && 'wp_rest' === $action;
}
function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['sim02_routes'][ $args['methods'] . ' ' . $route ] = $args;
}
final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
}
final class Sim02Response {
	public function __construct( public mixed $data, public int $status, public array $headers ) {}
}
class_alias( Sim02Response::class, 'WP_REST_Response' );
final class WP_REST_Request {
	/**
	 * @param array<string,string> $params
	 * @param array<string,mixed>  $query
	 * @param array<string,string> $headers
	 */
	public function __construct( private string $method, private string $path, private array $params, private array $query, private string $body, private array $headers ) {}
	public function get_method(): string {
		return $this->method;
	}
	public function get_header( string $name ): string {
		return $this->headers[ strtolower( $name ) ] ?? '';
	}
	public function get_url_params(): array {
		return $this->params;
	}
	public function get_body(): string {
		return $this->body;
	}
	public function get_query_params(): array {
		return $this->query;
	}
	public function get_route(): string {
		return '/bsc-chat/v1' . $this->path;
	}
}

/** Adaptador mínimo para ejecutar SQL real sin WordPress. */
final class Sim02Db {
	public string $options;
	public function __construct( public mysqli $connection, public string $prefix ) {
		$this->options = $prefix . 'options';
	}
	public function suppress_errors( bool $value ): bool {
		return false;
	}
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
		if ( ! $result instanceof mysqli_result ) {
			return null;
		}
		$row = $result->fetch_row();
		return null === $row || null === $row[0] ? null : (string) $row[0];
	}
	public function get_row( string $sql, string $format ): ?array {
		$result = $this->connection->query( $sql );
		return $result instanceof mysqli_result ? $result->fetch_assoc() : null;
	}
	public function get_results( string $sql, string $format ): array {
		$result = $this->connection->query( $sql );
		return $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_ASSOC ) : array();
	}
}
class_alias( Sim02Db::class, 'wpdb' );

function sim02_check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
}

/**
 * Ejecuta una petición por el camino real: permiso y callback de la ruta registrada.
 *
 * @param array<string,mixed> $o `user`, `nonce`, `key`, `query`, `params`, `raw`.
 */
function sim02_call( string $method, string $pattern, string $path, ?array $body, array $o = array() ): mixed {
	$route = $GLOBALS['sim02_routes'][ $method . ' ' . $pattern ] ?? null;
	sim02_check( null !== $route, 'ruta registrada: ' . $method . ' ' . $pattern );
	$GLOBALS['sim02_user'] = $o['user'] ?? 7;
	$raw                   = $o['raw'] ?? ( null === $body ? '' : json_encode( $body, JSON_THROW_ON_ERROR ) );
	$headers               = array(
		'x-wp-nonce'      => $o['nonce'] ?? 'valid',
		'content-type'    => 'application/json',
		'idempotency-key' => $o['key'] ?? wp_generate_uuid4(),
	);
	$request               = new WP_REST_Request( $method, $path, $o['params'] ?? array(), $o['query'] ?? array(), $raw, $headers );
	$allowed               = $route['permission_callback']( $request );
	if ( true !== $allowed ) {
		return $allowed;
	}
	return $route['callback']( $request );
}

function sim02_ok( mixed $response, int $status, string $label ): array {
	sim02_check( $response instanceof WP_REST_Response && $status === $response->status, $label . ' (' . ( $response instanceof WP_Error ? $response->code . ' ' . $response->data['status'] : ( $response instanceof WP_REST_Response ? (string) $response->status : 'sin respuesta' ) ) . ')' );
	return (array) $response->data;
}

function sim02_error( mixed $response, int $status, string $label ): void {
	sim02_check( $response instanceof WP_Error && $status === $response->data['status'] && isset( $response->data['request_id'] ), $label . ' (' . ( $response instanceof WP_Error ? $response->code . ' ' . $response->data['status'] : 'sin error' ) . ')' );
}

/** Sin salida a proveedores: Meta, IA, correo, analítica y red en cero. Woo y pagos cuentan escrituras en el libro falso. */
function sim02_outside( array $effects ): bool {
	return 0 === $effects['meta'] + $effects['ai'] + $effects['mail'] + $effects['analytics'] + $effects['network'];
}

function sim02_rows( Sim02Db $db, string $kind ): int {
	return (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$db->options}` WHERE option_name LIKE %s", 'bsc\\_chat\\_sim\\_' . $kind . '\\_%' ) );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port )
	|| (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
	fwrite( STDERR, "SIM02 requiere MySQL desechable.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $connection instanceof mysqli ) {
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$events = $prefix . 'bsc_chat_events';
$table  = $prefix . 'options';
$owned  = false;
$exit   = 0;
try {
	sim02_check( $name === $connection->query( 'SELECT DATABASE()' )->fetch_row()[0], 'Base inesperada.' );
	$owned = true === $connection->query( "CREATE TABLE $events (id CHAR(36) PRIMARY KEY,dedupe_key BINARY(32) NOT NULL UNIQUE,kind VARCHAR(48) NOT NULL,actor_id BIGINT UNSIGNED,body_digest BINARY(32),payload_cipher MEDIUMBLOB,state VARCHAR(20),received_at DATETIME(6)) ENGINE=InnoDB" )
		&& true === $connection->query( "CREATE TABLE $table (option_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,option_name VARCHAR(191) NOT NULL UNIQUE,option_value LONGTEXT NOT NULL,autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" );
	sim02_check( $owned, 'No se crearon las tablas.' );

	// Llaves reales en el entorno: ninguna respuesta ni fila las usa o las copia.
	$canary = 'canary-real-key-' . bin2hex( random_bytes( 4 ) );
	putenv( 'BSC_CHAT_DEEPSEEK_API_KEY=' . $canary );
	putenv( 'BSC_CHAT_META_TOKEN=' . $canary );

	$db     = new Sim02Db( $connection, $prefix );
	$real   = new FixedClock( new DateTimeImmutable( '2026-12-20T12:00:00Z' ) );
	$caps   = array(
		7 => array( 'bsc_chat_simulate' ),
		8 => array( 'bsc_chat_simulate' ),
		9 => array( 'bsc_chat_read', 'bsc_chat_configure' ),
	);
	$access = new class( $caps ) implements TeamAccess {
		public function __construct( private array $caps ) {}
		public function session_active( int $user_id ): bool {
			return isset( $this->caps[ $user_id ] );
		}
		public function member( int $user_id, int $account, int $team, string $channel ): bool {
			return isset( $this->caps[ $user_id ] ) && 1 === $account && 1 === $team && 'whatsapp' === $channel;
		}
		public function capable( int $user_id, string $capability ): bool {
			return in_array( $capability, $this->caps[ $user_id ] ?? array(), true );
		}
	};
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$guard  = new RequestGuard( new TeamPolicy( $access ), $db, new UnitOfWork( $db ), $crypto );

	/** Arma "un proceso": controlador, almacén y rutas nuevos sobre la misma base. Se repite para simular una interrupción. */
	$boot = static function ( ?Closure $factory = null ) use ( $db, $real, $guard, $root ): array {
		$GLOBALS['sim02_routes'] = array();
		$store                   = new PersistentStore( $db, $real );
		$controller              = new SimulationController(
			$store,
			$factory ?? World::factory(),
			$real,
			static fn( int $actor ): array => $store->runs_of( 'site-1', $actor ),
			static function ( int $actor, string $operation, string $run_id, int $version, string $outcome ) use ( $store ): void {
				$store->audit( $actor, $operation, $run_id, $version, $outcome );
			},
			'site-1',
			'America/Bogota',
			1,
			1,
			'whatsapp'
		);
		$routes                  = new Routes( $guard, $root, static fn( string $class ): object => SimulationController::class === $class ? $controller : throw new RuntimeException( 'sin fábrica' ) );
		sim02_check( array() === $routes->rejected(), 'ningún archivo de rutas rechazado: ' . json_encode( $routes->rejected() ) );
		$routes->register();
		return array( $store, $routes );
	};
	list( $store, $routes ) = $boot();

	$RUNS = '/simulation/runs';
	$RUN  = '/simulation/runs/(?P<run_id>[a-z0-9_]{36})';
	$call = static fn( string $method, string $pattern, ?array $body, array $o = array(), string $id = '' ): mixed => sim02_call(
		$method,
		$pattern,
		str_replace( '(?P<run_id>[a-z0-9_]{36})', $id, $pattern ),
		$body,
		array( 'params' => '' === $id ? array() : array( 'run_id' => $id ) ) + $o
	);
	$seen = array();
	$note = static function ( array $data ) use ( &$seen ): array {
		$seen[] = json_encode( $data, JSON_THROW_ON_ERROR );
		return $data;
	};

	// 0. Descriptores: seis operaciones, todas con la capacidad propia.
	foreach ( array( 'Simulation_scenarios', 'Simulation_create', 'Simulation_read', 'Simulation_event', 'Simulation_advance', 'Simulation_delete' ) as $operation ) {
		$definition = $routes->operation( $operation );
		sim02_check( null !== $definition && 'bsc_chat_simulate' === $definition['capability'] && 'private' === $definition['access'], 'operación ' . $operation );
	}
	sim02_check( 8 === count( array_filter( array_keys( $GLOBALS['sim02_routes'] ), static fn( string $k ): bool => str_contains( $k, '/simulation/' ) ) ), 'seis rutas de SIM02 más lectura y comandos de SIM09' );

	// 1. SEC05: la capacidad se revisa antes que el cuerpo y el objeto, con la misma respuesta exista o no.
	$ghost = 'sim_' . str_repeat( 'a', 32 );
	$mine  = $note( sim02_ok( $call( 'POST', $RUNS, array( 'scenario' => 'tienda_minima' ), array( 'user' => 7 ) ), 201, 'crear (usuaria 7)' ) );
	$id    = $mine['run']['run_id'];
	$deny  = array();
	foreach ( array(
		array( 'GET', '/simulation/scenarios', null, '' ),
		array( 'POST', $RUNS, array( 'scenario' => 'tienda_minima' ), '' ),
		array( 'POST', $RUNS, array( 'basura' => 1 ), '' ),
		array( 'GET', $RUN, null, $id ),
		array( 'GET', $RUN, null, $ghost ),
		array( 'POST', $RUN . '/events', array( 'event_id' => 'x', 'expected_version' => 1, 'role' => 'customer', 'kind' => 'customer_message', 'thread' => 't001', 'script' => 'browse' ), $id ),
		array( 'POST', $RUN . '/events', array( 'cuerpo' => 'inválido' ), $ghost ),
		array( 'POST', $RUN . '/advance', array( 'event_id' => 'x', 'expected_version' => 1, 'seconds' => 60 ), $id ),
		array( 'DELETE', $RUN, array( 'confirm' => true ), $id ),
		array( 'DELETE', $RUN, array( 'confirm' => true ), $ghost ),
	) as $case ) {
		$response = $call( $case[0], $case[1], $case[2], array( 'user' => 9 ), $case[3] );
		sim02_error( $response, 403, 'sin la capacidad de simular: ' . $case[0] . ' ' . $case[1] );
		$deny[ $response->code . '|' . $response->message ] = true;
	}
	sim02_check( 1 === count( $deny ), 'misma respuesta exista o no el objeto y sea válido o no el cuerpo' );
	sim02_error( $call( 'GET', '/simulation/scenarios', null, array( 'nonce' => '' ) ), 401, 'sin nonce' );
	sim02_error( $call( 'GET', '/simulation/scenarios', null, array( 'nonce' => 'falso' ) ), 401, 'nonce falso' );
	sim02_check( 1 === sim02_rows( $db, 'r' ), 'las denegaciones no crearon nada' );

	// 2. Escenarios, eventos permitidos y caducidad.
	$catalog = $note( sim02_ok( $call( 'GET', '/simulation/scenarios', null ), 200, 'catálogo' ) );
	sim02_check( array( 'tienda_minima', 'tienda_completa' ) === array_column( $catalog['scenarios'], 'id' ), 'escenarios' );
	sim02_check( array( 'customer_message', 'agent_reply', 'agent_note', 'take_thread', 'release_thread', 'supervisor_review' ) === array_column( $catalog['events'], 'kind' ), 'eventos permitidos' );
	sim02_check( 1800 === $catalog['limits']['idle_seconds'] && 14400 === $catalog['limits']['max_seconds'] && 3 === $catalog['limits']['max_runs'] && in_array( 'browse', $catalog['scripts'], true ), 'caducidad y límites' );
	sim02_check( array( $id ) === array_column( $catalog['runs'], 'run_id' ), 'lista las ejecuciones vivas de la persona' );
	sim02_check( array() === sim02_ok( $call( 'GET', '/simulation/scenarios', null, array( 'user' => 8 ) ), 200, 'catálogo de otra persona' )['runs'], 'no lista las de otra persona' );
	sim02_error( $call( 'GET', '/simulation/scenarios', null, array( 'query' => array( 'x' => '1' ) ) ), 400, 'consulta desconocida' );

	// 3. Creación: semilla 42, 09:00 de Bogotá, tienda cargada, nada interceptado, sin secretos.
	sim02_check( 1 === preg_match( '/^sim_[0-9a-f]{32}$/D', $id ) && 42 === $mine['run']['seed'] && 1 === $mine['run']['version'], 'ejecución creada con semilla 42' );
	sim02_check( '2026-12-20T14:00:00Z' === $mine['run']['now'] && 'America/Bogota' === $mine['run']['timezone'] && '2026-12-20T12:30:00Z' === $mine['run']['expires_at'], 'reloj virtual 09:00 Bogotá y caducidad de 30 min' );
	sim02_check( 9 === count( $mine['run']['effects'] ) && sim02_outside( $mine['run']['effects'] ), 'nueve adaptadores; ninguno salió del mundo de ensayo' );
	sim02_check( 'tienda_minima' === $mine['scenario'] && 64 === strlen( $mine['content_hash'] ) && 'seed_load' === $mine['events'][0]['kind'] && 1 === $mine['cursor'], 'tienda ficticia cargada' );
	sim02_check( $mine['world']['orders'] > 0 && $mine['world']['charges'] > 0, 'pedidos y cobros ficticios en el mundo de la ejecución' );

	// Misma clave HTTP y mismo cuerpo: la misma ejecución, una sola fila. Otra clave: otra ejecución con los mismos datos comerciales.
	$key    = wp_generate_uuid4();
	$first  = sim02_ok( $call( 'POST', $RUNS, array( 'scenario' => 'tienda_minima', 'seed' => 7 ), array( 'key' => $key ) ), 201, 'crear con semilla propia' );
	$again  = sim02_ok( $call( 'POST', $RUNS, array( 'seed' => 7, 'scenario' => 'tienda_minima' ), array( 'key' => $key ) ), 201, 'repetir creación' );
	sim02_check( $first === $again && 2 === sim02_rows( $db, 'r' ) && 7 === $first['run']['seed'], 'repetir la creación no duplica la ejecución' );
	sim02_error( $call( 'POST', $RUNS, array( 'scenario' => 'tienda_minima', 'seed' => 8 ), array( 'key' => $key ) ), 409, 'misma clave con otro cuerpo' );
	$twin = $note( sim02_ok( $call( 'POST', $RUNS, array( 'scenario' => 'tienda_minima' ) ), 201, 'tercera ejecución' ) );
	sim02_check( $twin['run']['run_id'] !== $id && $twin['content_hash'] === $mine['content_hash'] && $twin['world'] === $mine['world'], 'misma semilla, mismos datos comerciales, ejecución distinta' );
	sim02_check( $first['content_hash'] !== $mine['content_hash'], 'otra semilla, otros datos' );
	sim02_error( $call( 'POST', $RUNS, array( 'scenario' => 'tienda_minima' ) ), 429, 'cuarta ejecución de la misma persona' );
	sim02_check( 3 === sim02_rows( $db, 'r' ), 'el rechazo no dejó filas' );
	foreach ( array(
		array( 'scenario' => 'otra' ),
		array( 'scenario' => 'tienda_minima', 'seed' => -1 ),
		array( 'scenario' => 'tienda_minima', 'seed' => 2147483648 ),
		array( 'scenario' => 'tienda_minima', 'destino' => 'https://example.com/hook' ),
		array( 'scenario' => 'https://example.com/x' ),
		array( 'scenario' => 'tienda_minima', 'seed' => '42' ),
		array(),
	) as $bad ) {
		sim02_error( $call( 'POST', $RUNS, $bad, array( 'user' => 8 ) ), 400, 'creación rechazada ' . json_encode( $bad ) );
	}
	sim02_error( $call( 'POST', $RUNS, null, array( 'user' => 8, 'raw' => '[]' ) ), 400, 'cuerpo no objeto' );
	sim02_error( $call( 'POST', $RUNS, null, array( 'user' => 8, 'raw' => '{"scenario":"tienda_minima"' ) ), 400, 'JSON truncado' );

	// 4. Lectura incremental con cursor, aislada por persona.
	$read = $note( sim02_ok( $call( 'GET', $RUN, null, array(), $id ), 200, 'leer' ) );
	sim02_check( 1 === $read['cursor'] && 1 === count( $read['events'] ) && 'seed_load' === $read['events'][0]['kind'], 'lectura completa' );
	$none = sim02_ok( $call( 'GET', $RUN, null, array( 'query' => array( 'after' => '1' ) ), $id ), 200, 'leer tras el cursor' );
	sim02_check( array() === $none['events'] && 1 === $none['cursor'], 'sin eventos nuevos el cursor no cambia' );
	foreach ( array( '-1', 'x', '1.5', '100001', '' ) as $after ) {
		sim02_error( $call( 'GET', $RUN, null, array( 'query' => array( 'after' => $after ) ), $id ), 400, 'cursor inválido ' . $after );
	}
	$foreign = $call( 'GET', $RUN, null, array( 'user' => 8 ), $id );
	$missing = $call( 'GET', $RUN, null, array( 'user' => 8 ), $ghost );
	sim02_error( $foreign, 404, 'ejecución ajena' );
	sim02_error( $missing, 404, 'ejecución inexistente' );
	sim02_check( $foreign->code === $missing->code && $foreign->message === $missing->message, 'ajena e inexistente son indistinguibles' );
	sim02_error( $call( 'GET', $RUN, null, array(), 'sim_' . str_repeat( 'A', 32 ) ), 400, 'identificador con mayúsculas (WordPress ni lo enruta)' );

	// 5. Eventos: misma clave y versión, misma secuencia. Otro actor, versión vieja o cuerpo distinto se rechazan.
	$threads = array_column( SeedShop::generate( 42, new DateTimeImmutable( '2026-12-20T14:00:00Z' ), 'America/Bogota', 'min' )['threads'], 'id' );
	$thread  = (string) $threads[0];
	$event   = static fn( string $event_id, int $version, string $role = 'customer', string $kind = 'customer_message', array $extra = array( 'script' => 'browse' ) ): array => array(
		'event_id'         => $event_id,
		'expected_version' => $version,
		'role'             => $role,
		'kind'             => $kind,
		'thread'           => $thread,
	) + $extra;
	$EV  = $RUN . '/events';
	$e1  = $note( sim02_ok( $call( 'POST', $EV, $event( 'm-1', 1 ), array(), $id ), 201, 'primer evento' ) );
	sim02_check( 2 === $e1['event']['version'] && false === $e1['event']['replayed'] && 'customer' === $e1['event']['role'] && $thread === $e1['event']['result']['thread'] && 6 === $e1['event']['result']['lines'], 'evento aplicado' );
	sim02_check( sim02_outside( $e1['run']['effects'] ), 'el evento no produjo efectos en proveedores' );
	$e1b = sim02_ok( $call( 'POST', $EV, $event( 'm-1', 1 ), array(), $id ), 201, 'repetir con otra clave HTTP' );
	sim02_check( true === $e1b['event']['replayed'] && 2 === $e1b['event']['version'] && $e1b['event']['result'] === $e1['event']['result'] && 2 === $e1b['run']['version'], 'misma clave y versión: mismo resultado, sin evento nuevo' );
	$key  = wp_generate_uuid4();
	$e2   = sim02_ok( $call( 'POST', $EV, $event( 'a-1', 2, 'agent', 'agent_reply', array( 'script' => 'paused' ) ), array( 'key' => $key ), $id ), 201, 'respuesta de la asesora' );
	$e2b  = sim02_ok( $call( 'POST', $EV, $event( 'a-1', 2, 'agent', 'agent_reply', array( 'script' => 'paused' ) ), array( 'key' => $key ), $id ), 201, 'repetir con la misma clave HTTP' );
	sim02_check( 3 === $e2['event']['version'] && $e2 === $e2b, 'recibo HTTP: respuesta idéntica' );
	$log = sim02_ok( $call( 'GET', $RUN, null, array(), $id ), 200, 'leer tras los eventos' );
	sim02_check( array( 'seed_load', 'customer_message', 'agent_reply' ) === array_column( $log['events'], 'kind' ) && array( 1, 2, 3 ) === array_column( $log['events'], 'version' ), 'secuencia estable sin duplicados' );
	$tail = sim02_ok( $call( 'GET', $RUN, null, array( 'query' => array( 'after' => '2' ) ), $id ), 200, 'cursor 2' );
	sim02_check( array( 3 ) === array_column( $tail['events'], 'version' ) && 3 === $tail['cursor'], 'lectura incremental' );
	sim02_error( $call( 'POST', $EV, $event( 'm-1', 1, 'customer', 'customer_message', array( 'script' => 'cart' ) ), array(), $id ), 409, 'misma event_id con otro cuerpo' );
	sim02_error( $call( 'POST', $EV, $event( 'm-2', 1 ), array(), $id ), 409, 'versión atrasada (firma vieja)' );
	sim02_error( $call( 'POST', $EV, $event( 'm-3', 99 ), array(), $id ), 409, 'versión adelantada' );
	sim02_error( $call( 'POST', $EV, $event( 'm-4', 3 ), array( 'user' => 8 ), $id ), 404, 'otro actor' );
	sim02_check( 3 === sim02_ok( $call( 'GET', $RUN, null, array(), $id ), 200, 'versión intacta' )['run']['version'], 'los rechazos no avanzan la versión' );
	foreach ( array(
		'rol que no corresponde' => $event( 'x-1', 3, 'customer', 'agent_note' ),
		'agente como clienta'    => $event( 'x-2', 3, 'agent', 'customer_message' ),
		'rol de sistema'         => $event( 'x-3', 3, 'system' ),
		'hilo fuera del mundo'   => array( 'thread' => 't999' ) + $event( 'x-4', 3 ),
		'hilo con URL'           => array( 'thread' => 'https://x.co' ) + $event( 'x-5', 3 ),
		'guion fuera del mundo'  => $event( 'x-6', 3, 'customer', 'customer_message', array( 'script' => 'no_existe' ) ),
		'guion con URL'          => $event( 'x-7', 3, 'customer', 'customer_message', array( 'script' => 'https://x.co/a' ) ),
		'sin guion'              => $event( 'x-8', 3, 'customer', 'customer_message', array() ),
		'guion donde no cabe'    => $event( 'x-9', 3, 'agent', 'take_thread' ),
		'kind desconocido'       => $event( 'x-10', 3, 'agent', 'run_php' ),
		'destino libre'          => $event( 'x-11', 3, 'customer', 'customer_message', array( 'script' => 'browse', 'to' => '573000000000' ) ),
		'texto libre'            => $event( 'x-12', 3, 'customer', 'customer_message', array( 'script' => 'browse', 'text' => 'hola' ) ),
		'event_id con espacios'  => $event( 'mal id!', 3 ),
		'event_id vacío'         => $event( '', 3 ),
		'versión negativa'       => $event( 'x-13', -1 ),
		'versión como texto'     => array( 'expected_version' => '3' ) + $event( 'x-14', 3 ),
		'sin hilo'               => array_diff_key( $event( 'x-15', 3 ), array( 'thread' => 1 ) ),
	) as $label => $bad ) {
		sim02_error( $call( 'POST', $EV, $bad, array(), $id ), 400, 'evento rechazado: ' . $label );
	}
	$release = sim02_ok( $call( 'POST', $EV, $event( 'r-1', 3, 'supervisor', 'supervisor_review', array() ), array(), $id ), 201, 'revisión de supervisión' );
	sim02_check( 4 === $release['event']['version'] && 0 === $release['event']['result']['lines'], 'evento sin guion' );

	// 6. Adelanto del reloj virtual: hacia adelante, deduplicado y sin retroceso.
	$ADV = $RUN . '/advance';
	$a1  = $note( sim02_ok( $call( 'POST', $ADV, array( 'event_id' => 'adv-1', 'expected_version' => 4, 'seconds' => 3600 ), array(), $id ), 201, 'adelantar una hora' ) );
	sim02_check( 5 === $a1['event']['version'] && '2026-12-20T15:00:00Z' === $a1['run']['now'] && 'advance' === $a1['event']['kind'] && 'system' === $a1['event']['role'], 'reloj adelantado' );
	$a1b = sim02_ok( $call( 'POST', $ADV, array( 'event_id' => 'adv-1', 'expected_version' => 4, 'seconds' => 3600 ), array(), $id ), 201, 'repetir adelanto' );
	sim02_check( true === $a1b['event']['replayed'] && '2026-12-20T15:00:00Z' === $a1b['run']['now'] && 5 === $a1b['run']['version'], 'el reintento no mueve dos veces' );
	sim02_error( $call( 'POST', $ADV, array( 'event_id' => 'adv-1', 'expected_version' => 4, 'seconds' => 7200 ), array(), $id ), 409, 'misma event_id con otros segundos' );
	sim02_error( $call( 'POST', $ADV, array( 'event_id' => 'adv-2', 'expected_version' => 4, 'seconds' => 60 ), array(), $id ), 409, 'adelanto con versión vieja' );
	foreach ( array( 0, -60, 31622401 ) as $seconds ) {
		sim02_error( $call( 'POST', $ADV, array( 'event_id' => 'adv-3', 'expected_version' => 5, 'seconds' => $seconds ), array(), $id ), 400, 'reloj regresivo o excesivo ' . $seconds );
	}
	sim02_error( $call( 'POST', $ADV, array( 'event_id' => 'adv-3', 'expected_version' => 5, 'seconds' => '60' ), array(), $id ), 400, 'segundos como texto' );
	sim02_error( $call( 'POST', $ADV, array( 'event_id' => 'adv-4', 'expected_version' => 5, 'seconds' => 60 ), array( 'user' => 8 ), $id ), 404, 'adelanto ajeno' );
	$a2 = sim02_ok( $call( 'POST', $ADV, array( 'event_id' => 'adv-2', 'expected_version' => 5, 'seconds' => 30 * 86400 ), array(), $id ), 201, 'adelantar un mes' );
	sim02_check( '2027-01-19T15:00:00Z' === $a2['run']['now'] && 6 === $a2['run']['version'], 'el reloj solo avanza' );

	// 7. Misma secuencia en otra ejecución con la misma semilla y los mismos comandos.
	$sequence = static function ( string $run_id ) use ( $call, $RUN ): array {
		$view = sim02_ok( $call( 'GET', $RUN, null, array(), $run_id ), 200, 'secuencia' );
		return array_map( static fn( array $e ): array => array( $e['version'], $e['now'], $e['role'], $e['kind'], $e['result'] ), $view['events'] );
	};
	$twin_id = $twin['run']['run_id'];
	sim02_ok( $call( 'POST', $EV, $event( 'm-1', 1 ), array(), $twin_id ), 201, 'gemela: evento 1' );
	sim02_ok( $call( 'POST', $EV, $event( 'a-1', 2, 'agent', 'agent_reply', array( 'script' => 'paused' ) ), array(), $twin_id ), 201, 'gemela: evento 2' );
	sim02_ok( $call( 'POST', $EV, $event( 'r-1', 3, 'supervisor', 'supervisor_review', array() ), array(), $twin_id ), 201, 'gemela: evento 3' );
	sim02_ok( $call( 'POST', $ADV, array( 'event_id' => 'adv-1', 'expected_version' => 4, 'seconds' => 3600 ), array(), $twin_id ), 201, 'gemela: adelanto' );
	sim02_ok( $call( 'POST', $ADV, array( 'event_id' => 'adv-2', 'expected_version' => 5, 'seconds' => 30 * 86400 ), array(), $twin_id ), 201, 'gemela: adelanto 2' );
	sim02_check( $sequence( $id ) === $sequence( $twin_id ), 'misma semilla y mismos comandos: misma secuencia, hora virtual y resultados' );
	sim02_check( 6 === count( $sequence( $id ) ), 'seis eventos' );

	// 8. Aislamiento: las filas son solo de la simulación y no hay secretos, destinos ni datos de clientas en las respuestas.
	sim02_check( 0 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE option_name NOT LIKE 'bsc\\_chat\\_sim\\_%'" ), 'solo filas bsc_chat_sim_*' );
	sim02_check( 0 === (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE option_value LIKE %s", '%' . $canary . '%' ) ), 'ninguna llave real en el almacén' );
	$kinds = $db->get_results( "SELECT DISTINCT kind FROM `{$events}`", ARRAY_A );
	sim02_check( array( array( 'kind' => 'http_command' ) ) === $kinds, 'solo recibos HTTP en la tabla de eventos' );
	$blob = implode( "\n", $seen );
	sim02_check( ! str_contains( $blob, $canary ) && ! str_contains( $blob, 'secret' ) && ! str_contains( $blob, '57000555' ) && ! str_contains( $blob, 'Lab Ficticio' ) && ! str_contains( $blob, 'http' ), 'respuestas sin secretos, teléfonos, marcas ni URL' );
	foreach ( ScenarioDataNames() as $person ) {
		sim02_check( ! str_contains( $blob, $person ), 'respuestas sin nombres de clientas' );
	}

	// 9. Borrado: idempotente en su efecto y solo de la propia ejecución.
	$delete = array( 'confirm' => true );
	sim02_error( $call( 'DELETE', $RUN, array( 'confirm' => false ), array(), $twin_id ), 400, 'borrar sin confirmar' );
	$foreign_delete = sim02_ok( $call( 'DELETE', $RUN, $delete, array( 'user' => 8 ), $twin_id ), 200, 'borrar la ajena' );
	sim02_check( false === $foreign_delete['deleted'] && 3 === sim02_rows( $db, 'r' ), 'otra persona no borra ni sabe si existe' );
	$key = wp_generate_uuid4();
	$del = sim02_ok( $call( 'DELETE', $RUN, $delete, array( 'key' => $key ), $twin_id ), 200, 'borrar' );
	sim02_check( true === $del['deleted'] && 2 === sim02_rows( $db, 'r' ) && 2 === sim02_rows( $db, 'x' ), 'ejecución borrada con sus dos filas' );
	sim02_check( $del === sim02_ok( $call( 'DELETE', $RUN, $delete, array( 'key' => $key ), $twin_id ), 200, 'repetir con la misma clave' ), 'mismo recibo' );
	sim02_check( false === sim02_ok( $call( 'DELETE', $RUN, $delete, array(), $twin_id ), 200, 'borrar otra vez' )['deleted'], 'segundo borrado: mismo estado final' );
	sim02_error( $call( 'GET', $RUN, null, array(), $twin_id ), 404, 'leer la borrada' );
	sim02_error( $call( 'POST', $EV, $event( 'late', 1 ), array(), $twin_id ), 404, 'evento tardío en la borrada' );
	sim02_check( 6 === count( $sequence( $id ) ), 'borrar la gemela no tocó la otra' );
	sim02_ok( $call( 'POST', $RUNS, array( 'scenario' => 'tienda_completa' ), array( 'user' => 8 ) ), 201, 'tienda completa' );

	// 10. Interrupción: un proceso nuevo retoma lo confirmado, sin repetir y con el evento a medias visible como pendiente.
	$claim = array( 'event_id' => 'crash-1', 'hash' => hash( 'sha256', 'customer|customer_message|' . json_encode( array( 'script' => 'cart', 'thread' => $thread ) ) ), 'role' => 'customer', 'kind' => 'customer_message', 'at' => '2026-12-20T14:00:00Z', 'data' => array( 'script' => 'cart', 'thread' => $thread ) );
	sim02_check( 'stored' === $store->append( $id, 1, 6, $claim, null )['status'], 'reclamo sin cerrar (caída entre reclamar y aplicar)' );
	list( $store, $routes ) = $boot();
	$resumed = sim02_ok( $call( 'GET', $RUN, null, array(), $id ), 200, 'leer en el proceso nuevo' );
	sim02_check( 7 === $resumed['run']['version'] && '2027-01-19T15:00:00Z' === $resumed['run']['now'] && sim02_outside( $resumed['run']['effects'] ) && 0 === $resumed['run']['effects']['woo'], 'hora y versión confirmadas; mundo nuevo sin efectos heredados' );
	$pending = sim02_ok( $call( 'POST', $EV, $event( 'crash-1', 6, 'customer', 'customer_message', array( 'script' => 'cart' ) ), array(), $id ), 201, 'reintentar el evento interrumpido' );
	sim02_check( true === $pending['event']['replayed'] && true === $pending['event']['pending'] && null === $pending['event']['result'] && 7 === $pending['run']['version'], 'evento interrumpido: pendiente, sin repetirse ni duplicarse' );
	$after = sim02_ok( $call( 'POST', $EV, $event( 'm-1', 1 ), array(), $id ), 201, 'evento viejo tras reiniciar el proceso' );
	sim02_check( true === $after['event']['replayed'] && 2 === $after['event']['version'] && 7 === $after['run']['version'], 'las claves de deduplicación sobreviven al proceso' );
	$rows_before = sim02_rows( $db, 'r' );
	list( $store, $routes ) = $boot( static fn( array $scope ): array => throw new RuntimeException( 'sin adaptadores' ) );
	sim02_error( $call( 'POST', $RUNS, array( 'scenario' => 'tienda_minima' ), array( 'user' => 7 ) ), 503, 'sin adaptadores falsos no hay ejecución' );
	sim02_check( $rows_before === sim02_rows( $db, 'r' ) && $rows_before === sim02_rows( $db, 'x' ), 'un arranque abortado no deja filas' );
	list( $store, $routes ) = $boot();

	// 11. Caducidad: 30 min sin actividad, renovación por uso, tope duro y limpieza.
	$real->set( new DateTimeImmutable( '2026-12-20T12:29:00Z' ) );
	$renew = sim02_ok( $call( 'GET', $RUN, null, array(), $id ), 200, 'leer a los 29 minutos' );
	sim02_check( '2026-12-20T12:59:00Z' === $renew['run']['expires_at'], 'usar la ejecución renueva la caducidad' );
	$real->set( new DateTimeImmutable( '2026-12-20T12:58:00Z' ) );
	$renew = sim02_ok( $call( 'GET', $RUN, null, array(), $id ), 200, 'leer a los 29 minutos de la última actividad' );
	sim02_check( '2026-12-20T13:28:00Z' === $renew['run']['expires_at'], 'renovación encadenada' );
	$real->set( new DateTimeImmutable( '2026-12-20T13:00:00Z' ) );
	$swept = sim02_ok( $call( 'GET', '/simulation/scenarios', null, array( 'user' => 8 ) ), 200, 'catálogo con ejecuciones caducadas' );
	sim02_check( array() === $swept['runs'], 'la persona 8 ya no tiene ejecuciones vivas' );
	sim02_check( 1 === sim02_rows( $db, 'r' ) && 1 === sim02_rows( $db, 'x' ), 'la limpieza borra las caducadas de todos y deja la vigente' );
	$real->set( new DateTimeImmutable( '2026-12-20T13:29:00Z' ) );
	sim02_error( $call( 'GET', $RUN, null, array(), $id ), 404, 'caducada por 31 minutos de inactividad' );
	sim02_check( 0 === sim02_rows( $db, 'r' ) && 0 === sim02_rows( $db, 'x' ), 'al caducar se limpia todo' );
	sim02_error( $call( 'POST', $EV, $event( 'm-1', 1 ), array(), $id ), 404, 'evento en la caducada' );
	sim02_error( $call( 'POST', $ADV, array( 'event_id' => 'adv-9', 'expected_version' => 1, 'seconds' => 60 ), array(), $id ), 404, 'adelanto en la caducada' );
	$real->set( new DateTimeImmutable( '2026-12-20T14:00:00Z' ) );
	$limit = sim02_ok( $call( 'POST', $RUNS, array( 'scenario' => 'tienda_minima' ) ), 201, 'crear para el tope duro' );
	$limit_id = $limit['run']['run_id'];
	for ( $minute = 20; $minute < 240; $minute += 20 ) {
		$real->set( ( new DateTimeImmutable( '2026-12-20T14:00:00Z' ) )->modify( '+' . $minute . ' minutes' ) );
		sim02_ok( $call( 'GET', $RUN, null, array(), $limit_id ), 200, 'uso continuo a los ' . $minute . ' minutos' );
	}
	$real->set( new DateTimeImmutable( '2026-12-20T18:00:00Z' ) );
	sim02_error( $call( 'GET', $RUN, null, array(), $limit_id ), 404, 'tope duro de 4 horas aunque haya actividad' );
	sim02_check( 0 === sim02_rows( $db, 'r' ), 'tope duro: limpio' );

	// 12. Bitácora: una entrada por operación aplicada, sin textos ni datos de clientas.
	$audit = $store->audit_log();
	$ops   = array_count_values( array_column( $audit, 'op' ) );
	sim02_check( ( $ops['create'] ?? 0 ) >= 4 && ( $ops['event'] ?? 0 ) >= 6 && ( $ops['advance'] ?? 0 ) >= 4 && ( $ops['delete'] ?? 0 ) >= 1, 'bitácora con crear, evento, adelanto y borrar: ' . json_encode( $ops ) );
	sim02_check( in_array( 'replayed', array_column( $audit, 'outcome' ), true ), 'las repeticiones constan como tales' );
	foreach ( $audit as $entry ) {
		sim02_check( array( 'at', 'actor', 'op', 'run', 'version', 'outcome' ) === array_keys( $entry ) && in_array( $entry['actor'], array( 7, 8 ), true ), 'forma de la entrada de bitácora' );
	}
	$text = json_encode( $audit );
	sim02_check( ! str_contains( $text, $canary ) && ! str_contains( $text, 'browse' ) && ! str_contains( $text, $thread ), 'bitácora sin guiones ni hilos ni secretos' );
	echo "SIM02 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'SIM02: ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( true === $owned && preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ) ) {
		$connection->query( "DROP TABLE IF EXISTS $events" );
		$connection->query( "DROP TABLE IF EXISTS $table" );
	}
}
exit( $exit );

/**
 * Nombres de pila y apellidos de la tienda ficticia: ninguno debe aparecer en las respuestas.
 *
 * @return list<string>
 */
function ScenarioDataNames(): array {
	return array_merge( \BSC\Chat\Infrastructure\Simulation\ScenarioData::FIRST, \BSC\Chat\Infrastructure\Simulation\ScenarioData::LAST );
}
