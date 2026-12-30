<?php
/**
 * SIM09: las ocho secciones leen y escriben solo la ejecución de simulación del actor.
 *
 * Camino real: descriptor `routes/simulation.php` → Routes (sesión, nonce, capacidad, recibo HTTP) → SimulationController →
 * ProjectViews → Run + World (adaptadores falsos) → PersistentStore sobre MySQL desechable. Mide dos cosas: que cada área de la
 * aplicación recibe datos de la ejecución (y coherentes entre hilo, campaña e informe) y que ningún comando sale del mundo de ensayo
 * (consultas SQL solo a las tablas de la prueba, cero efectos en proveedores, sin secretos del entorno).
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
	return (int) $GLOBALS['sim09_user'];
}
function wp_validate_auth_cookie( string $cookie, string $scheme ): int {
	return (int) $GLOBALS['sim09_user'];
}
function wp_verify_nonce( string $nonce, string $action ): bool {
	return 'valid' === $nonce && 'wp_rest' === $action;
}
function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['sim09_routes'][ $args['methods'] . ' ' . $route ] = $args;
}
final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
}
final class Sim09Response {
	public function __construct( public mixed $data, public int $status, public array $headers ) {}
}
class_alias( Sim09Response::class, 'WP_REST_Response' );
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
final class Sim09Db {
	public string $options;
	/** @var list<string> */
	public array $log = array();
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
		$this->log[] = $sql;
		$result = $this->connection->query( $sql );
		return true === $result ? $this->connection->affected_rows : $result;
	}
	public function get_var( string $sql ): ?string {
		$this->log[] = $sql;
		$result = $this->connection->query( $sql );
		if ( ! $result instanceof mysqli_result ) {
			return null;
		}
		$row = $result->fetch_row();
		return null === $row || null === $row[0] ? null : (string) $row[0];
	}
	public function get_row( string $sql, string $format ): ?array {
		$this->log[] = $sql;
		$result = $this->connection->query( $sql );
		return $result instanceof mysqli_result ? $result->fetch_assoc() : null;
	}
	public function get_results( string $sql, string $format ): array {
		$this->log[] = $sql;
		$result = $this->connection->query( $sql );
		return $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_ASSOC ) : array();
	}
}
class_alias( Sim09Db::class, 'wpdb' );

function sim09_check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
}

/**
 * Ejecuta una petición por el camino real: permiso y callback de la ruta registrada.
 *
 * @param array<string,mixed> $o `user`, `nonce`, `key`, `query`, `params`, `raw`.
 */
function sim09_call( string $method, string $pattern, string $path, ?array $body, array $o = array() ): mixed {
	$route = $GLOBALS['sim09_routes'][ $method . ' ' . $pattern ] ?? null;
	sim09_check( null !== $route, 'ruta registrada: ' . $method . ' ' . $pattern );
	$GLOBALS['sim09_user'] = $o['user'] ?? 7;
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

function sim09_ok( mixed $response, int $status, string $label ): array {
	sim09_check( $response instanceof WP_REST_Response && $status === $response->status, $label . ' (' . ( $response instanceof WP_Error ? $response->code . ' ' . $response->data['status'] : ( $response instanceof WP_REST_Response ? (string) $response->status : 'sin respuesta' ) ) . ')' );
	return (array) $response->data;
}

function sim09_error( mixed $response, int $status, string $label ): void {
	sim09_check( $response instanceof WP_Error && $status === $response->data['status'] && isset( $response->data['request_id'] ), $label . ' (' . ( $response instanceof WP_Error ? $response->code . ' ' . $response->data['status'] : 'sin error' ) . ')' );
}

/** Sin salida a proveedores: Meta, IA, correo, analítica y red en cero. Woo y pagos cuentan escrituras en el libro falso. */
function sim09_outside( array $effects ): bool {
	return 0 === $effects['meta'] + $effects['ai'] + $effects['mail'] + $effects['analytics'] + $effects['network'];
}

function sim09_rows( Sim09Db $db, string $kind ): int {
	return (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$db->options}` WHERE option_name LIKE %s", 'bsc\\_chat\\_sim\\_' . $kind . '\\_%' ) );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port )
	|| (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
	fwrite( STDERR, "SIM09 requiere MySQL desechable.\n" );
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
	sim09_check( $name === $connection->query( 'SELECT DATABASE()' )->fetch_row()[0], 'Base inesperada.' );
	$owned = true === $connection->query( "CREATE TABLE $events (id CHAR(36) PRIMARY KEY,dedupe_key BINARY(32) NOT NULL UNIQUE,kind VARCHAR(48) NOT NULL,actor_id BIGINT UNSIGNED,body_digest BINARY(32),payload_cipher MEDIUMBLOB,state VARCHAR(20),received_at DATETIME(6)) ENGINE=InnoDB" )
		&& true === $connection->query( "CREATE TABLE $table (option_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,option_name VARCHAR(191) NOT NULL UNIQUE,option_value LONGTEXT NOT NULL,autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" );
	sim09_check( $owned, 'No se crearon las tablas.' );

	// Llaves reales en el entorno: ninguna respuesta ni fila las usa o las copia.
	$canary = 'canary-real-key-' . bin2hex( random_bytes( 4 ) );
	putenv( 'BSC_CHAT_DEEPSEEK_API_KEY=' . $canary );
	putenv( 'BSC_CHAT_META_TOKEN=' . $canary );

	$db     = new Sim09Db( $connection, $prefix );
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
		$GLOBALS['sim09_routes'] = array();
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
		sim09_check( array() === $routes->rejected(), 'ningún archivo de rutas rechazado: ' . json_encode( $routes->rejected() ) );
		$routes->register();
		return array( $store, $routes );
	};
	list( $store, $routes ) = $boot();

	$RUNS = '/simulation/runs';
	$RUN  = '/simulation/runs/(?P<run_id>[a-z0-9_]{36})';
	$call = static fn( string $method, string $pattern, ?array $body, array $o = array(), string $id = '' ): mixed => sim09_call(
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


	$VIEW = '/simulation/runs/(?P<run_id>[a-z0-9_]{36})/read';
	$CMD  = '/simulation/runs/(?P<run_id>[a-z0-9_]{36})/commands';
	$read = static fn( string $id, string $path, array $params = array(), array $o = array() ): mixed => $call( 'GET', $VIEW, null, array( 'query' => array( 'path' => $path ) + ( array() === $params ? array() : array( 'params' => http_build_query( $params ) ) ) ) + $o, $id );
	$data = static function ( mixed $response, string $label ) use ( $note ): array {
		return $note( sim09_ok( $response, 200, $label ) );
	};
	$seq  = 0;
	$cmd  = static function ( string $id, string $command, array $fields, int $version, array $o = array() ) use ( $call, &$seq, $CMD ): mixed {
		return $call( 'POST', $CMD, array( 'event_id' => 'c' . ( ++$seq ) . '-' . $command, 'expected_version' => $version, 'role' => 'agent', 'command' => $command ) + $fields, $o, $id );
	};
	$version = static fn( string $id ): int => (int) sim09_ok( $call( 'GET', '/simulation/runs/(?P<run_id>[a-z0-9_]{36})', null, array( 'query' => array( 'after' => '100000' ) ), $id ), 200, 'versión' )['run']['version'];

	// 0. Descriptores: lectura y comandos con la capacidad propia.
	foreach ( array( 'Simulation_view', 'Simulation_command' ) as $operation ) {
		$definition = $routes->operation( $operation );
		sim09_check( null !== $definition && 'bsc_chat_simulate' === $definition['capability'] && 'private' === $definition['access'], 'operación ' . $operation );
	}
	$sentinel = $db->log;

	// 1. Crear la ejecución y leer las ocho áreas con las rutas de producción.
	$mine = $note( sim09_ok( $call( 'POST', $RUNS, array( 'scenario' => 'tienda_completa' ) ), 201, 'crear' ) );
	$id   = $mine['run']['run_id'];
	$areas = array(
		'inicio'          => array( 'control', 'threads' ),
		'conversaciones'  => array( 'threads', 'agents', 'products' ),
		'campañas'        => array( 'campaigns', 'rules' ),
		'reportes'        => array( 'reports/campaigns', 'reports/hours', 'reports/products', 'reports/service', 'demand/lost', 'demand/objections' ),
		'asistente'       => array( 'settings', 'knowledge', 'knowledge/unanswered', 'playbook', 'autonomy', 'playground' ),
		'automatizaciones' => array( 'automations', 'followups', 'rules', 'extensions' ),
		'ajustes'         => array( 'channel-setup', 'providers', 'audit' ),
		'equipo'          => array( 'team' ),
	);
	$first = array();
	foreach ( $areas as $area => $paths ) {
		foreach ( $paths as $path ) {
			$body = $data( $read( $id, $path, str_starts_with( $path, 'demand/' ) ? array( 'from' => '2026-11-23', 'until' => '2026-12-21', 'days' => '28' ) : array() ), 'leer ' . $path . ' (' . $area . ')' );
			sim09_check( array() !== $body, 'respuesta no vacía: ' . $path );
			$first[ $path ] = $body;
		}
	}
	$text = json_encode( $first, JSON_UNESCAPED_UNICODE );
	sim09_check( ! str_contains( $text, $canary ) && 1 !== preg_match( '#https?://#i', $text ), 'sin secretos del entorno ni direcciones' );
	sim09_check( 1 !== preg_match( '/\bc[0-9]{2}\b|\bt[0-9]{3}\b/', json_encode( array_intersect_key( $first, array_flip( array( 'threads', 'campaigns' ) ) ) ) ), 'identificadores opacos, no las claves locales' );
	sim09_error( $read( $id, 'woocommerce/orders' ), 400, 'ruta sin proyección' );
	sim09_error( $read( $id, '../wp-config' ), 400, 'ruta con ..' );
	sim09_error( $read( $id, 'threads', array( 'json' => '[1,2]' ) ), 400, 'cuerpo JSON que no es objeto' );
	// Tipos equivocados dentro del JSON anidado: 400, nunca un TypeError convertido en 500.
	foreach ( array( 'playground/turn', 'settings/1/simulate', 'audit/privacy/review' ) as $typed ) {
		foreach ( array( '{"text":{"a":1},"message":[1],"channel":[],"id":{"x":[]},"setting":[[1]],"scope":{"a":{"b":1}}}', '{"text":7,"message":null,"channel":9,"id":true,"mode":[]}' ) as $shape ) {
			$answer = $read( $id, $typed, array( 'json' => $shape ) );
			$code   = $answer instanceof WP_Error ? (int) $answer->data['status'] : ( $answer instanceof WP_REST_Response ? $answer->status : 500 );
			sim09_check( in_array( $code, array( 200, 400, 404 ), true ), 'json de tipos erróneos en ' . $typed . ' no da 500 (' . $code . ')' );
		}
	}

	// 2. Mismo pedido, mismo importe: hilo, campaña e informe salen de la misma tienda.
	$shop   = SeedShop::generate( 42, new DateTimeImmutable( $mine['run']['started_at'] ), 'America/Bogota', 'full' );
	$derive = SeedShop::derive( $shop );
	$ref    = $derive['expected']['purchase_return'];
	$orders = array_filter( $shop['orders'], static fn( array $o ): bool => $o['number'] === $ref['order'] );
	$order  = array_values( $orders )[0];
	$ids    = SeedShop::opaque_ids( $id, $mine['run']['generation'], $shop );
	$thread = array_values( array_filter( $shop['threads'], static fn( array $t ): bool => $t['order'] === $ref['order'] ) );
	sim09_check( array() !== $thread, 'el pedido de referencia tiene un hilo' );
	$tid    = $ids['thread'][ $thread[0]['id'] ];
	$listed = $data( $read( $id, 'threads/' . $tid . '/orders' ), 'pedidos del hilo' );
	$found  = array_values( array_filter( $listed['items'], static fn( array $o ): bool => (string) $order['number'] === (string) $o['number'] ) );
	sim09_check( 1 === count( $found ) && $found[0]['total_cents'] === $order['total_cop'] * 100, 'importe del pedido en el hilo = ' . $order['total_cop'] );
	$campaigns = array_values( array_filter( $derive['projection']['campaigns']['items'], static fn( array $c ): bool => $c['gross_cop'] > 0 ) );
	foreach ( array_slice( $campaigns, 0, 3 ) as $campaign ) {
		$results = $data( $read( $id, 'campaigns/' . $ids['campaign'][ $campaign['id'] ] . '/results' ), 'resultados ' . $campaign['id'] );
		$flat    = json_encode( $results );
		sim09_check( str_contains( $flat, (string) ( $campaign['net_cop'] * 100 ) ) || str_contains( $flat, (string) ( $campaign['gross_cop'] * 100 ) ), 'la campaña ' . $campaign['id'] . ' repite el importe de sus pedidos (' . $campaign['gross_cop'] . ')' );
	}
	// El informe de campañas (últimas 4 semanas) repite, por campaña, el neto de sus pedidos: el mismo de la vista de resultados.
	$by_opaque = array_flip( $ids['campaign'] );
	$compared  = 0;
	foreach ( $first['reports/campaigns']['data']['campaigns'] as $row ) {
		$local = $by_opaque[ $row['campaign_id'] ] ?? null;
		$match = array_values( array_filter( $derive['projection']['campaigns']['items'], static fn( array $c ): bool => $c['id'] === $local ) );
		sim09_check( 1 === count( $match ) && $row['net_minor'] === $match[0]['net_cop'] * 100, 'el informe repite el neto de la campaña ' . ( $local ?? '?' ) );
		++$compared;
	}
	sim09_check( $compared >= 1, 'el informe trae campañas con pedidos' );

	// 3. Comandos: pausa, tomar un hilo, programar una campaña y preparar un pago de prueba. Solo cambian la ejecución.
	$before = $db->log;
	$v      = $version( $id );
	$paused = sim09_ok( $cmd( $id, 'pause', array( 'channel' => 'whatsapp', 'paused' => true, 'version' => 1 ), $v ), 201, 'pausar WhatsApp' );
	sim09_check( 'pause' === $paused['event']['kind'] || 'demo_command' === $paused['event']['kind'], 'evento de comando' );
	$control = $data( $read( $id, 'control' ), 'control tras pausar' );
	$channel = array_values( array_filter( $control['channels'], static fn( array $c ): bool => 'whatsapp' === $c['channel'] ) );
	sim09_check( 1 === count( $channel ) && true === $channel[0]['paused'], 'el canal queda pausado en la ejecución' );
	$take   = sim09_ok( $cmd( $id, 'thread_take', array( 'thread' => $tid ), $version( $id ) ), 201, 'tomar hilo' );
	$thread_after = $data( $read( $id, 'threads/' . $tid ), 'hilo tras tomarlo' );
	sim09_check( 'human' === $thread_after['state'], 'el hilo queda en atención humana' );
	$ready = array_values( array_filter( $data( $read( $id, 'campaigns' ), 'campañas' )['items'], static fn( array $c ): bool => 'ready' === $c['state'] ) );
	sim09_check( array() !== $ready, 'hay una campaña lista para programar' );
	$sched = sim09_ok( $cmd( $id, 'campaign_schedule', array( 'campaign' => $ready[0]['id'], 'version' => $ready[0]['version'] ), $version( $id ) ), 201, 'programar campaña' );
	sim09_check( 'scheduled' === $sched['result']['status'], 'respuesta de producción de programar' );
	$after = $data( $read( $id, 'campaigns/' . $ready[0]['id'] ), 'campaña tras programar' );
	sim09_check( 'scheduled' === $after['state'], 'la campaña queda programada' );
	sim09_error( $cmd( $id, 'campaign_schedule', array( 'campaign' => $ready[0]['id'], 'version' => 1 ), $version( $id ) ), 409, 'versión de la campaña atrasada' );
	// Pago de prueba: un hilo con bolsa.
	$with_cart = null;
	foreach ( $shop['threads'] as $candidate ) {
		$cart = sim09_ok( $read( $id, 'threads/' . $ids['thread'][ $candidate['id'] ] . '/cart' ), 200, 'bolsa' );
		if ( count( $cart['lines'] ) > 0 ) {
			$with_cart = array( $ids['thread'][ $candidate['id'] ], $cart );
			break;
		}
	}
	sim09_check( null !== $with_cart, 'algún hilo tiene bolsa' );
	$pay = sim09_ok( $cmd( $id, 'payment_prepare', array( 'thread' => $with_cart[0] ), $version( $id ) ), 201, 'preparar pago de prueba' );
	sim09_check( 1 === preg_match( '/^SIM-[0-9A-F]{8}$/D', $pay['result']['link_id'] ), 'referencia ficticia del pago' );
	sim09_check( sim09_outside( $pay['run']['effects'] ), 'ningún proveedor tocado: ' . json_encode( $pay['run']['effects'] ) );
	sim09_check( $pay['run']['effects']['woo'] >= 1, 'el pedido de prueba vive en el libro falso de la ejecución' );
	$msgs = $data( $read( $id, 'threads/' . $with_cart[0] . '/messages' ), 'mensajes del hilo' );
	sim09_check( str_contains( json_encode( $msgs ), $pay['result']['link_id'] ), 'el pago preparado aparece en el hilo' );

	// 4. Reglas de los comandos: repetición, versión, ejecución ajena, identificadores y comando desconocido.
	$again = sim09_ok( $call( 'POST', $CMD, array( 'event_id' => 'c' . $seq . '-payment_prepare', 'expected_version' => $version( $id ), 'role' => 'agent', 'command' => 'payment_prepare', 'thread' => $with_cart[0] ), array(), $id ), 201, 'repetir con otra clave HTTP y el mismo event_id' );
	sim09_check( true === $again['event']['replayed'] && $again['result']['link_id'] === $pay['result']['link_id'], 'el comando repetido devuelve el original, sin duplicar' );
	sim09_error( $cmd( $id, 'thread_take', array( 'thread' => $tid ), 1 ), 409, 'versión atrasada de la ejecución' );
	sim09_error( $cmd( $id, 'thread_take', array( 'thread' => 'sim-inexistente' ), $version( $id ) ), 400, 'hilo que no es de la ejecución' );
	sim09_error( $cmd( $id, 'borrar_tienda', array(), $version( $id ) ), 400, 'comando desconocido' );
	sim09_error( $cmd( $id, 'pause', array( 'channel' => 'telegram', 'paused' => true ), $version( $id ) ), 400, 'canal fuera de la lista' );
	sim09_error( $call( 'POST', $CMD, array( 'event_id' => 'x', 'expected_version' => 1, 'role' => 'agent', 'command' => 'pause', 'url' => 'http://x.invalid' ), array(), $id ), 400, 'campo no declarado (destinos o URL)' );
	sim09_error( $cmd( $id, 'thread_take', array( 'thread' => $tid ), $version( $id ), array( 'user' => 8 ) ), 404, 'ejecución de otra persona: comando' );
	sim09_error( $read( $id, 'threads', array(), array( 'user' => 8 ) ), 404, 'ejecución de otra persona: lectura' );
	sim09_error( $read( $id, 'threads', array(), array( 'user' => 9 ) ), 403, 'sin capacidad de simular' );
	sim09_error( $cmd( $id, 'pause', array( 'channel' => 'web', 'paused' => true ), $version( $id ), array( 'user' => 9 ) ), 403, 'sin capacidad de simular: comando' );

	// 5. Centinelas: toda consulta SQL fue a las tablas propias de la prueba; ninguna a tablas comerciales.
	$sql = implode( "\n", array_slice( $db->log, count( $sentinel ) ) );
	sim09_check( 1 !== preg_match( '/\b(?:posts|postmeta|woocommerce_[a-z_]+|wc_[a-z_]+|usermeta|users)\b/i', $sql ), 'ninguna consulta toca tablas de WordPress o WooCommerce' );
	sim09_check( 1 !== preg_match( '/bsc_chat_(?:threads|messages|campaign|customers|jobs)/i', $sql ), 'ninguna consulta toca las tablas comerciales del chat' );
	// Toda sentencia nombra solo las tablas de la prueba o es de control de la sesión SQL (sin tablas).
	foreach ( array_slice( $db->log, count( $sentinel ) ) as $statement ) {
		$named = 1 === preg_match( '/' . preg_quote( $prefix, '/' ) . '(?:options|bsc_chat_events)/', $statement );
		$bare  = 1 === preg_match( '/^\s*(?:SELECT\s+(?:CONNECTION_ID|GET_LOCK|RELEASE_LOCK|@@|DATABASE|1\b)|START|COMMIT|ROLLBACK|SAVEPOINT|RELEASE|SET)\b/i', $statement ) && 1 !== preg_match( '/\bFROM\b/i', $statement );
		sim09_check( $named || $bare, 'consulta fuera de las tablas de la prueba: ' . substr( $statement, 0, 90 ) );
	}

	// 6. Salida y purga: borrar la ejecución borra su demostración y deja de responder.
	$gone = sim09_ok( $call( 'DELETE', '/simulation/runs/(?P<run_id>[a-z0-9_]{36})', array( 'confirm' => true ), array(), $id ), 200, 'salir de la demostración' );
	sim09_check( true === $gone['deleted'], 'ejecución borrada' );
	sim09_error( $read( $id, 'threads' ), 404, 'tras salir: lectura 404' );
	sim09_error( $cmd( $id, 'pause', array( 'channel' => 'web', 'paused' => true ), 1 ), 404, 'tras salir: comando 404' );
	sim09_check( 0 === sim09_rows( $db, 'r' ), 'tras salir no queda ninguna fila de ejecución' );

	// 7. Caducidad: sin actividad la ejecución se pierde y no se recrea sola.
	$idle = sim09_ok( $call( 'POST', $RUNS, array( 'scenario' => 'tienda_minima' ) ), 201, 'crear para caducar' )['run']['run_id'];
	sim09_ok( $read( $idle, 'control' ), 200, 'leer antes de caducar' );
	$real->set( ( new DateTimeImmutable( '2026-12-20T12:00:00Z' ) )->modify( '+31 minutes' ) );
	sim09_error( $read( $idle, 'control' ), 404, 'caducada: lectura 404 (no cambia en silencio a otra fuente)' );
	sim09_check( 0 === sim09_rows( $db, 'r' ), 'caducada: limpia' );

	// 8. Bitácora: los comandos constan sin textos ni datos de clientas.
	$audit = $store->audit_log();
	$ops   = array_count_values( array_column( $audit, 'op' ) );
	sim09_check( ( $ops['command'] ?? 0 ) >= 4, 'bitácora con los comandos: ' . json_encode( $ops ) );
	sim09_check( ! str_contains( json_encode( $audit ), $canary ) && ! str_contains( json_encode( $audit ), $tid ), 'bitácora sin secretos ni hilos' );
	echo "SIM09 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'SIM09: ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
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
