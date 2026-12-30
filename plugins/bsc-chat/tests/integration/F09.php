<?php
/**
 * Pruebas de los puntos de extensión por descriptor: rutas, pantallas y migraciones.
 *
 * Trabaja sobre módulos sintéticos en directorios temporales que elimina al
 * terminar. La parte de migraciones se ejecuta además contra el MySQL desechable
 * cuando la configuración aislada está presente.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\Assets;
use BSC\Chat\Admin\Capabilities;
use BSC\Chat\Admin\Menu;
use BSC\Chat\Admin\Screens;
use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Module;
use BSC\Chat\Ports\TeamAccess;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$module = dirname( __DIR__, 2 );
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
foreach ( array( 'Ports/TeamAccess', 'Admin/Capabilities', 'Admin/TeamPolicy', 'Application/Data/CommandInput', 'Application/OperationRejected', 'Http/Errors', 'Http/RequestGuard', 'Http/PublicGuard', 'Http/RouteHandler', 'Http/ReportsController', 'Http/DemandController', 'Http/ScriptController', 'Http/Routes', 'Http/WebChatController', 'Http/WebCartController', 'Http/SimulationController', 'Http/PracticeAdviceController', 'Admin/Screens', 'Admin/App', 'Admin/Menu', 'Admin/Assets', 'Infrastructure/Db/Schema', 'Module' ) as $file ) {
	require_once $module . '/src/' . $file . '.php';
}

$GLOBALS['f09'] = array(
	'routes'   => array(),
	'menu'     => array(),
	'styles'   => array(),
	'scripts'  => array(),
	'caps'     => array(),
	'screen'   => null,
	'guard_ok' => true,
);

// Dobles mínimos de WordPress. Registran lo que el módulo les pide.
final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
}
final class WP_REST_Response {
	public function __construct( public array $data = array(), public int $status = 200, public array $headers = array() ) {}
}
final class WP_REST_Request {
	public function __construct( public string $method = 'GET', public string $body = '', public array $params = array(), public array $query = array() ) {}
	public function get_method(): string {
		return $this->method;
	}
	public function get_header( string $name ): string {
		return match ( strtolower( $name ) ) {
			'x-wp-nonce' => 'valid',
			'content-type' => 'application/json',
			default => '',
		};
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
		return '/bsc-chat/v1/demo';
	}
}
/** Conexión mínima: sin mysqli responde lo imprescindible para ready(); con mysqli ejecuta SQL real. */
class wpdb {
	public string $charset    = 'utf8mb4';
	public string $collate    = 'utf8mb4_unicode_ci';
	public string $options;
	public string $last_error = '';
	public function __construct( private ?mysqli $connection = null, public string $prefix = 'wp_' ) {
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
				return '%d' === $match[0] ? (string) (int) $value : "'" . ( $this->connection ? $this->connection->real_escape_string( (string) $value ) : addslashes( (string) $value ) ) . "'";
			},
			$sql
		) ?? '';
	}
	public function query( string $sql ): int|bool {
		if ( ! $this->connection ) {
			return true;
		}
		$result           = $this->connection->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( $result instanceof mysqli_result ) {
			$result->free();
			return true;
		}
		return true === $result && preg_match( '/^(INSERT|UPDATE|DELETE)\b/i', $sql ) ? $this->connection->affected_rows : $result;
	}
	public function get_results( string $sql, string $format ): array {
		if ( ! $this->connection ) {
			return array();
		}
		$result           = $this->connection->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}
	public function get_var( string $sql ): ?string {
		if ( ! $this->connection ) {
			return '2';
		}
		$rows  = $this->get_results( $sql, ARRAY_A );
		$value = isset( $rows[0] ) ? reset( $rows[0] ) : null;
		return null === $value ? null : (string) $value;
	}
}
class WooCommerce {}
function wp_generate_uuid4(): string {
	return '00000000-0000-4000-8000-000000000000';
}
function get_current_user_id(): int {
	return 7;
}
function wp_validate_auth_cookie( string $cookie, string $scheme ): int {
	return 7;
}
function wp_verify_nonce( string $nonce, string $action ): bool {
	return 'valid' === $nonce && 'wp_rest' === $action;
}
function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['f09']['routes'][ $args['methods'] . ' ' . $route ] = $args;
}
function current_user_can( string $capability ): bool {
	return in_array( $capability, $GLOBALS['f09']['caps'], true );
}
function add_submenu_page( string $parent, string $title, string $label, string $capability, string $slug, callable $callback ): string {
	$GLOBALS['f09']['menu'][ $slug ] = array( $parent, $title, $label, $capability, $callback );
	return 'hook_' . $slug;
}
function get_plugin_page_hook( string $slug, string $parent ): string {
	return isset( $GLOBALS['f09']['menu'][ $slug ] ) ? 'hook_' . $slug : '';
}
function get_current_screen(): ?object {
	return $GLOBALS['f09']['screen'];
}
function get_stylesheet_directory_uri(): string {
	return 'https://example.test/theme';
}
function wp_enqueue_style( string $handle, string $src, array $deps = array(), string $version = '' ): void {
	$GLOBALS['f09']['styles'][ $handle ] = array( $src, $deps );
}
function wp_enqueue_script( string $handle, string $src, array $deps = array(), string $version = '', bool $footer = false ): void {
	$GLOBALS['f09']['scripts'][ $handle ] = array( $src, $deps );
}
function rest_url( string $path ): string {
	return 'https://example.test/wp-json/' . $path;
}
function wp_create_nonce( string $action ): string {
	return 'nonce';
}
function admin_url( string $path = '' ): string {
	return 'https://example.test/wp-admin/' . $path;
}
function esc_url( string $value ): string {
	return $value;
}

function check_f09( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function wp_json_encode_f09( mixed $value ): string {
	return (string) json_encode( $value );
}

/** Crea un archivo del módulo sintético. */
function f09_write( string $root, string $relative, string $content ): void {
	$path = $root . '/' . $relative;
	if ( ! is_dir( dirname( $path ) ) ) {
		mkdir( dirname( $path ), 0777, true );
	}
	file_put_contents( $path, $content );
}

/** Descriptor PHP a partir de un array. */
function f09_php( array $value ): string {
	return "<?php\nreturn " . var_export( $value, true ) . ";\n";
}

/** Elimina un árbol temporal creado por esta prueba. */
function f09_remove( string $path ): void {
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( scandir( $path ) ?: array() as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		$child = $path . '/' . $entry;
		is_dir( $child ) && ! is_link( $child ) ? f09_remove( $child ) : unlink( $child );
	}
	rmdir( $path );
}

/** Todos los archivos indicados figuran rechazados, con motivo, y ningún otro. */
function f09_rejected_exactly( array $rejected, array $files, string $what ): void {
	foreach ( $files as $file ) {
		check_f09( isset( $rejected[ $file ] ) && is_string( $rejected[ $file ] ) && '' !== $rejected[ $file ], $what . ' rechazado con su nombre: ' . $file );
	}
	check_f09( count( $rejected ) === count( $files ), $what . ': rechazos de más: ' . implode( ', ', array_diff( array_keys( $rejected ), $files ) ) );
}

/** Guardia real con una política sintética, sin base de datos. */
function f09_guard( TeamAccess $access ): RequestGuard {
	$guard = ( new ReflectionClass( RequestGuard::class ) )->newInstanceWithoutConstructor();
	Closure::bind(
		function () use ( $access ): void {
			$this->policy = new TeamPolicy( $access );
		},
		$guard,
		RequestGuard::class
	)();
	return $guard;
}

/** Plantilla de tabla válida con cuerpo configurable. */
function f09_table( string $name, string $body = "id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n  PRIMARY KEY (id)" ): string {
	return "CREATE TABLE {prefix}bsc_chat_{$name} (\n  " . $body . "\n) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}";
}

$http = 'BSC\\Chat\\Http\\';

$exit  = 0;
$roots = array();
$mk    = static function ( string $label ) use ( &$roots ): string {
	$dir     = sys_get_temp_dir() . '/bsc_chat_f09_' . $label . bin2hex( random_bytes( 6 ) );
	$roots[] = $dir;
	mkdir( $dir, 0777, true );
	return $dir;
};
$connection = null;
$db_prefix  = '';
try {
	$root = $mk( '' );
	f09_write( $root, 'views/demo.php', "<?php\ndefined( 'ABSPATH' ) || exit;\necho 'vista-demo:' . \$mode;\n" );
	f09_write( $root, 'assets/css/demo.css', '.bsc-chat-demo{}' );
	f09_write( $root, 'assets/js/demo.js', '' );
	f09_write( $root, 'assets/js/demo-extra.js', '' );
	f09_write( $root, 'assets/css/a/x.css', '' );
	f09_write( $root, 'assets/css/b/x.css', '' );
	f09_write( $root, 'secreto.php', '<?php return 1;' );
	// Clases de ensayo bajo el espacio permitido.
	f09_write(
		$root,
		'support/F09Fixtures.php',
		"<?php\nnamespace BSC\\Chat\\Http;\n"
		. "final class F09Guard implements PublicGuard { public function allow( \\WP_REST_Request \$request ): bool { \$GLOBALS['f09']['allows'] = ( \$GLOBALS['f09']['allows'] ?? 0 ) + 1; return true === \$GLOBALS['f09']['guard_ok']; } }\n"
		. "final class F09BadGuard { public function allow( \\WP_REST_Request \$request ): bool { return true; } }\n"
		. "final class F09Handler implements RouteHandler {\n"
		. "\tpublic function scope( int \$actor, array \$params, array \$body ): array { return array( 'account' => 1, 'team' => 2, 'channel' => 'whatsapp', 'assignee' => null ); }\n"
		. "\tpublic function run( int \$actor, array \$params, array \$body, array \$query ): array { return compact( 'actor', 'params', 'body', 'query' ); }\n}\n"
		. "final class F09Plain {\n"
		. "\tpublic function open( int \$actor, array \$params, array \$body, array \$query ): array { return array( 'open' => true, 'actor' => \$actor, 'body' => \$body ); }\n"
		. "\tpublic static function fixed(): array { return array(); }\n\tprivate function hidden(): array { return array(); }\n}\n"
	);
	require_once $root . '/support/F09Fixtures.php';

	$base   = ( new ReflectionClassConstant( Routes::class, 'OPERATIONS' ) )->getValue();
	$access = new class implements TeamAccess {
		/** @var list<string> */
		public array $granted = array( 'bsc_chat_monitor' );
		public function session_active( int $user_id ): bool {
			return true;
		}
		public function member( int $user_id, int $account, int $team, string $channel ): bool {
			return true;
		}
		public function capable( int $user_id, string $capability ): bool {
			return in_array( $capability, $this->granted, true );
		}
	};
	$guard    = f09_guard( $access );
	// Los manejadores con dependencias (p. ej. ReportsController, OPS05) se resuelven sin ejecutar su constructor: aquí solo importa su tipo.
	$resolver = static fn( string $class ): object => ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();

	// ---------------------------------------------------------------- Rutas
	$plain = new Routes( $guard, $root );
	check_f09( array() === $plain->rejected(), 'Sin rutas no hay rechazos.' );
	check_f09( array_keys( $base ) === $plain->operation_ids(), 'Las operaciones existentes no cambian.' );
	foreach ( $base as $id => $tuple ) {
		check_f09( $plain->operation( $id ) === array_combine( array( 'method', 'path', 'capability', 'schema', 'status' ), $tuple ), 'Operación intacta ' . $id );
	}
	$default = new Routes( $guard, null, $resolver );
	// El módulo real puede declarar rutas propias: las iniciales van primero, intactas, y ninguna declarada se rechaza.
	$declared = $default->operation_ids();
	check_f09( array_keys( $base ) === array_slice( $declared, 0, count( $base ) ) && array() === $default->rejected(), 'Las rutas declaradas del módulo real son válidas y conservan las iniciales. ' . json_encode( $default->rejected() ) );
	foreach ( $base as $id => $tuple ) {
		check_f09( $default->operation( $id ) === array_combine( array( 'method', 'path', 'capability', 'schema', 'status' ), $tuple ), 'Operación real intacta ' . $id );
	}

	$demo_route = array(
		'operation'  => 'Demo_ping',
		'method'     => 'GET',
		'path'       => '/demo/ping',
		'capability' => 'bsc_chat_monitor',
		'schema'     => '',
		'status'     => 200,
	);
	$run_route  = array(
		'operation'  => 'Demo_run',
		'method'     => 'POST',
		'path'       => '/demo/{report_id}/run',
		'markers'    => array( 'report_id' => '[0-9]{1,6}' ),
		'capability' => 'bsc_chat_monitor',
		'body'       => array(
			'days' => array(
				'type' => 'int',
				'min'  => 1,
				'max'  => 90,
			),
			'kind' => array(
				'type'     => 'enum',
				'values'   => array( 'daily', 'weekly' ),
				'required' => false,
			),
		),
		'status'     => 202,
		'handler'    => array(
			'class'  => $http . 'F09Handler',
			'method' => 'run',
		),
	);
	$open_route = array(
		'operation' => 'Demo_open',
		'method'    => 'GET',
		'path'      => '/demo/open',
		'access'    => 'public',
		'guard'     => $http . 'F09Guard',
		'status'    => 200,
		'query'     => array(
			'cursor',
			'tag' => array(
				'type' => 'string',
				'max'  => 5,
			),
		),
		'handler'   => array(
			'class'  => $http . 'F09Plain',
			'method' => 'open',
		),
	);
	$note_route = array(
		'operation' => 'Demo_note',
		'method'    => 'POST',
		'path'      => '/demo/open/note',
		'access'    => 'public',
		'guard'     => $http . 'F09Guard',
		'body'      => array(
			'text' => array(
				'type' => 'string',
				'max'  => 20,
			),
		),
		'status'    => 201,
		'handler'   => array(
			'class'  => $http . 'F09Plain',
			'method' => 'open',
		),
	);

	// Camino normal: ruta de ensayo conectada con bind().
	f09_write( $root, 'routes/demo.php', f09_php( array( $demo_route ) ) );
	$routes = new Routes( $guard, $root );
	check_f09( array() === $routes->rejected() && 'bsc_chat_monitor' === $routes->operation( 'Demo_ping' )['capability'], 'La ruta de ensayo es válida y conserva su capacidad.' );
	check_f09( count( $base ) + 1 === count( $routes->operation_ids() ), 'La ruta se suma a las existentes.' );
	$routes->bind(
		'Demo_ping',
		static fn(): array => array(
			'account'  => 1,
			'team'     => 2,
			'channel'  => 'whatsapp',
			'assignee' => null,
		),
		static fn(): array => array( 'pong' => true ),
		static fn( array $raw ): array => $raw,
		static fn( array $query ): array => array()
	);
	$GLOBALS['f09']['routes'] = array();
	$routes->register();
	check_f09( array( 'GET /demo/ping' ) === array_keys( $GLOBALS['f09']['routes'] ), 'Solo se registra la ruta conectada.' );
	$route = $GLOBALS['f09']['routes']['GET /demo/ping'];
	check_f09( true === $route['permission_callback']( new WP_REST_Request() ), 'La persona con la capacidad entra.' );
	check_f09( array( 'pong' => true ) === $route['callback']( new WP_REST_Request() )->data, 'Responde con la proyección.' );
	$access->granted = array( 'bsc_chat_read' );
	$denied          = $route['permission_callback']( new WP_REST_Request() );
	check_f09( $denied instanceof WP_Error && 403 === $denied->data['status'], 'Sin la capacidad declarada se deniega.' );
	$access->granted = array( 'bsc_chat_monitor' );
	try {
		$routes->bind( 'Demo_ping', static fn() => array(), static fn() => array(), static fn() => array(), static fn() => array() );
		throw new LogicException( 'Doble conexión aceptada.' );
	} catch ( Errors $error ) {
		check_f09( true, 'Doble conexión rechazada.' );
	}
	unlink( $root . '/routes/demo.php' );
	$retired = new Routes( $guard, $root );
	check_f09( null === $retired->operation( 'Demo_ping' ) && array_keys( $base ) === $retired->operation_ids(), 'La ruta desaparece con su archivo.' );

	// Ruta privada con manejador, marcador propio y cuerpo declarado, sin llamar a bind().
	f09_write( $root, 'routes/privada.php', f09_php( array( $run_route ) ) );
	f09_write( $root, 'routes/publica.php', f09_php( array( $open_route, $note_route ) ) );
	$wired = new Routes( $guard, $root, $resolver );
	check_f09( array() === $wired->rejected(), 'Rutas con manejador y guardia válidas: ' . wp_json_encode_f09( $wired->rejected() ) );
	check_f09( array( 'Demo_run', 'Demo_open', 'Demo_note' ) === array_slice( $wired->operation_ids(), count( $base ) ), 'Se descubren las tres operaciones.' );
	check_f09( 'public' === $wired->operation( 'Demo_open' )['access'] && '' === $wired->operation( 'Demo_open' )['capability'], 'La pública no tiene capacidad.' );
	$GLOBALS['f09']['routes'] = array();
	$wired->register();
	check_f09( array( 'POST /demo/(?P<report_id>[0-9]{1,6})/run', 'GET /demo/open', 'POST /demo/open/note' ) === array_keys( $GLOBALS['f09']['routes'] ), 'Se registran con el patrón del marcador propio.' );
	$run = $GLOBALS['f09']['routes']['POST /demo/(?P<report_id>[0-9]{1,6})/run'];
	$ok  = new WP_REST_Request( 'POST', '{"days":7}', array( 'report_id' => '123' ) );
	check_f09( true === $run['permission_callback']( $ok ), 'Petición válida con capacidad.' );
	foreach ( array(
		'marcador fuera de patrón' => new WP_REST_Request( 'POST', '{"days":7}', array( 'report_id' => 'abc' ) ),
		'marcador ausente'         => new WP_REST_Request( 'POST', '{"days":7}' ),
		'campo extra'              => new WP_REST_Request( 'POST', '{"days":7,"x":1}', array( 'report_id' => '1' ) ),
		'falta campo requerido'    => new WP_REST_Request( 'POST', '{"kind":"daily"}', array( 'report_id' => '1' ) ),
		'fuera de rango'           => new WP_REST_Request( 'POST', '{"days":91}', array( 'report_id' => '1' ) ),
		'tipo incorrecto'          => new WP_REST_Request( 'POST', '{"days":"7"}', array( 'report_id' => '1' ) ),
		'enum desconocido'         => new WP_REST_Request( 'POST', '{"days":7,"kind":"x"}', array( 'report_id' => '1' ) ),
		'consulta no declarada'    => new WP_REST_Request( 'POST', '{"days":7}', array( 'report_id' => '1' ), array( 'limit' => '1' ) ),
	) as $label => $request ) {
		$result = $run['permission_callback']( $request );
		check_f09( $result instanceof WP_Error && 400 === $result->data['status'], 'Rechazada: ' . $label );
	}
	check_f09( true === $run['permission_callback']( new WP_REST_Request( 'POST', '{"days":1,"kind":"weekly"}', array( 'report_id' => '1' ) ) ), 'Campo opcional válido.' );
	$access->granted = array();
	$forbidden       = $run['permission_callback']( $ok );
	check_f09( $forbidden instanceof WP_Error && 403 === $forbidden->data['status'], 'La ruta con manejador exige su capacidad.' );
	$access->granted = array( 'bsc_chat_monitor' );
	try {
		$wired->bind( 'Demo_run', static fn() => array(), static fn() => array(), static fn() => array(), static fn() => array() );
		throw new LogicException( 'bind() sobre una operación con manejador.' );
	} catch ( Errors $error ) {
		check_f09( true, 'bind() rechazado cuando hay manejador.' );
	}

	// Ruta pública: la guardia decide; sin sesión de WordPress.
	$open = $GLOBALS['f09']['routes']['GET /demo/open'];
	$r463 = $open['permission_callback']( new WP_REST_Request( 'GET', '', array(), array( 'tag' => 'abc' ) ) ); check_f09( true === $r463, 'La guardia permite. ' . ( $r463 instanceof WP_Error ? $r463->code . json_encode( $r463->data ) : '' ) );
	$response = $open['callback']( new WP_REST_Request( 'GET', '', array(), array( 'cursor' => 'x', 'tag' => 'abc' ) ) );
	check_f09( $response instanceof WP_REST_Response && 200 === $response->status && 0 === $response->data['actor'], 'La pública responde sin persona autenticada.' );
	foreach ( array(
		'parámetro desconocido'  => array( 'limit' => '2' ),
		'parámetro propio largo' => array( 'tag' => 'abcdefg' ),
	) as $label => $query ) {
		$result = $open['permission_callback']( new WP_REST_Request( 'GET', '', array(), $query ) );
		check_f09( $result instanceof WP_Error && 400 === $result->data['status'], 'Consulta pública rechazada: ' . $label );
	}
	$GLOBALS['f09']['guard_ok'] = false;
	$blocked                    = $open['permission_callback']( new WP_REST_Request() );
	check_f09( $blocked instanceof WP_Error && 403 === $blocked->data['status'], 'La guardia puede denegar.' );
	$blocked = $open['callback']( new WP_REST_Request() );
	check_f09( $blocked instanceof WP_Error, 'La guardia también protege el callback.' );
	$GLOBALS['f09']['guard_ok'] = true;
	$note                       = $GLOBALS['f09']['routes']['POST /demo/open/note'];
	$created                    = $note['callback']( new WP_REST_Request( 'POST', '{"text":"hola"}' ) );
	check_f09( $created instanceof WP_REST_Response && 201 === $created->status && array( 'text' => 'hola' ) === $created->data['body'], 'POST público con cuerpo declarado.' );
	check_f09( $note['callback']( new WP_REST_Request( 'POST', '{"text":"' . str_repeat( 'x', 21 ) . '"}' ) ) instanceof WP_Error, 'Límite de longitud del cuerpo propio.' );

	// Sin resolvedor, o con un resolvedor que falla, las rutas de manejador no se registran.
	$none = new Routes( $guard, $root );
	f09_rejected_exactly( $none->rejected(), array( 'privada.php', 'publica.php' ), 'Sin resolvedor' );
	check_f09( null === $none->operation( 'Demo_open' ) && null === $none->operation( 'Demo_run' ), 'Sin resolvedor no hay operaciones con manejador.' );
	$wrong                    = new Routes( $guard, $root, static fn( string $class ): object => new stdClass() );
	$GLOBALS['f09']['routes'] = array();
	$wrong->register();
	check_f09( array() === $GLOBALS['f09']['routes'] && isset( $wrong->rejected()['privada.php'], $wrong->rejected()['publica.php'] ), 'Un resolvedor que devuelve otro tipo no registra nada y deja el motivo.' );
	$throwing                 = new Routes(
		$guard,
		$root,
		static function ( string $class ): object {
			throw new RuntimeException( 'sin servicio' );
		}
	);
	$GLOBALS['f09']['routes'] = array();
	$throwing->register();
	check_f09( array() === $GLOBALS['f09']['routes'], 'Un resolvedor que lanza no deja rutas abiertas.' );
	unlink( $root . '/routes/privada.php' );
	unlink( $root . '/routes/publica.php' );

	// Rutas con consulta propia y marcador por defecto.
	f09_write(
		$root,
		'routes/lista.php',
		f09_php(
			array(
				array_merge(
					$demo_route,
					array(
						'operation' => 'Demo_list',
						'path'      => '/demo/list/{thread_id}',
						'query'     => array(
							'limit',
							'cursor',
							'days'  => array(
								'type' => 'int',
								'min'  => 1,
								'max'  => 30,
							),
							'order' => array(
								'type'   => 'enum',
								'values' => array( 'asc', 'desc' ),
							),
							'flag'  => array( 'type' => 'bool' ),
						),
					)
				),
				array_merge(
					$demo_route,
					array(
						'operation' => 'Demo_item',
						'path'      => '/demo/items/{item}',
					)
				),
			)
		)
	);
	$listing = new Routes( $guard, $root );
	check_f09( array() === $listing->rejected() && 5 === count( $listing->operation( 'Demo_list' )['query'] ), 'Consulta propia declarada.' );
	$custom = ( new ReflectionProperty( Routes::class, 'extra' ) )->getValue( $listing )['Demo_list']['custom_query'];
	check_f09( Routes::valid_query( 'Demo_list', array( 'limit' => '5', 'days' => '30', 'order' => 'asc', 'flag' => 'true' ), array( 'limit', 'cursor' ), $custom ), 'Consulta propia válida.' );
	foreach ( array( array( 'days' => '31' ), array( 'days' => 'x' ), array( 'days' => '0' ), array( 'order' => 'up' ), array( 'flag' => 'maybe' ), array( 'state' => 'bot' ), array( 'unknown' => '1' ) ) as $bad_query ) {
		check_f09( ! Routes::valid_query( 'Demo_list', $bad_query, array( 'limit', 'cursor' ), $custom ), 'Consulta inválida ' . wp_json_encode_f09( $bad_query ) );
	}
	check_f09( ! Routes::valid_query( 'Inbox_list', array( 'limit' => 51 ) ) && Routes::valid_query( 'Inbox_list', array( 'limit' => '50', 'mine' => '1', 'state' => 'bot' ) ), 'Las consultas iniciales no cambian.' );
	$sample = array(
		'Inbox_list'     => array( 'cursor' => 'x', 'limit' => '1', 'channel' => 'whatsapp', 'state' => 'bot', 'query' => 'q', 'mine' => '1' ),
		'Inbox_history'  => array( 'before' => '3' ),
		'Followups_list' => array( 'status' => 'x' ),
	);
	foreach ( $sample as $operation => $query ) {
		check_f09( Routes::valid_query( $operation, $query ), 'Parámetros iniciales de ' . $operation );
	}
	unlink( $root . '/routes/lista.php' );

	// Casos adversos. Cada archivo se rechaza por su nombre y los demás siguen.
	$variant = static fn( string $operation, array $override ): array => array( array_merge( $demo_route, array( 'operation' => $operation, 'path' => '/demo/' . strtolower( substr( $operation, 5 ) ) ), $override ) );
	$post    = array(
		'method' => 'POST',
		'status' => 201,
	);
	$bad     = array(
		'capacidad.php'      => $variant( 'Demo_cap', array( 'capability' => 'manage_options' ) ),
		'duplicada.php'      => $variant( 'Demo_dup', array( 'path' => '/threads' ) ),
		'operacion.php'      => $variant( 'Inbox_list', array() ),
		'metodo.php'         => $variant( 'Demo_met', array( 'method' => 'TRACE' ) ),
		'subir.php'          => $variant( 'Demo_up', array( 'path' => '/demo/../settings' ) ),
		'marcador.php'       => $variant( 'Demo_mark', array( 'path' => '/demo/{Otro}' ) ),
		'extra.php'          => $variant( 'Demo_extra', array( 'callback' => 'system' ) ),
		'esquema.php'        => $variant( 'Demo_sch', array_merge( $post, array( 'schema' => 'Inventado' ) ) ),
		'estado.php'         => $variant( 'Demo_st', array( 'status' => 500 ) ),
		'consulta.php'       => $variant( 'Demo_q', array( 'query' => array( 'password' ) ) ),
		'normalizada.php'    => $variant( 'Demo_norm', array( 'path' => '/threads/{job_id}' ) ),
		'literal.php'        => $variant( 'Demo_lit', array( 'method' => 'POST', 'path' => '/settings/7/publish', 'schema' => 'Version' ) ),
		'webhook.php'        => $variant( 'Demo_hook', array( 'path' => '/webhooks/otro' ) ),
		'webhook-raiz.php'   => $variant( 'Demo_hook2', array( 'path' => '/webhooks' ) ),
		'cuerpo-doble.php'   => $variant( 'Demo_two', array_merge( $post, array( 'schema' => 'Version', 'body' => array( 'a' => array( 'type' => 'bool' ) ) ) ) ),
		'cuerpo-falta.php'   => $variant( 'Demo_none', $post ),
		'cuerpo-get.php'     => $variant( 'Demo_getb', array( 'body' => array( 'a' => array( 'type' => 'bool' ) ) ) ),
		'tipo.php'           => $variant( 'Demo_type', array_merge( $post, array( 'body' => array( 'a' => array( 'type' => 'float' ) ) ) ) ),
		'sin-max.php'        => $variant( 'Demo_nomax', array_merge( $post, array( 'body' => array( 'a' => array( 'type' => 'string' ) ) ) ) ),
		'rango.php'          => $variant( 'Demo_range', array_merge( $post, array( 'body' => array( 'a' => array( 'type' => 'int', 'min' => 5, 'max' => 2 ) ) ) ) ),
		'enum-vacio.php'     => $variant( 'Demo_enum', array_merge( $post, array( 'body' => array( 'a' => array( 'type' => 'enum', 'values' => array() ) ) ) ) ),
		'lista-items.php'    => $variant( 'Demo_items', array_merge( $post, array( 'body' => array( 'a' => array( 'type' => 'list', 'items' => 'object', 'max' => 3 ) ) ) ) ),
		'campo-nombre.php'   => $variant( 'Demo_field', array_merge( $post, array( 'body' => array( 'Mal Nombre' => array( 'type' => 'bool' ) ) ) ) ),
		'consulta-prop.php'  => $variant( 'Demo_qp', array( 'query' => array( 'limit' => array( 'type' => 'int', 'max' => 5 ) ) ) ),
		'consulta-tipo.php'  => $variant( 'Demo_qt', array( 'query' => array( 'tag' => array( 'type' => 'list', 'items' => 'int', 'max' => 5 ) ) ) ),
		'consulta-post.php'  => $variant( 'Demo_qpost', array_merge( $post, array( 'schema' => 'Version', 'query' => array( 'limit' ) ) ) ),
		'patron.php'         => $variant( 'Demo_pat', array( 'path' => '/demo/p/{id}', 'markers' => array( 'id' => '.*' ) ) ),
		'patron-rep.php'     => $variant( 'Demo_pat2', array( 'path' => '/demo/p2/{id}', 'markers' => array( 'id' => '(a|b)+' ) ) ),
		'marcador-sobra.php' => $variant( 'Demo_unused', array( 'markers' => array( 'id' => '[0-9]{1,3}' ) ) ),
		'marcador-base.php'  => $variant( 'Demo_builtin', array( 'path' => '/demo/b/{version}', 'markers' => array( 'version' => '[0-9]{1,3}' ) ) ),
		'marcador-doble.php' => $variant( 'Demo_twice', array( 'path' => '/demo/{id}/{id}' ) ),
		'publica-sin.php'    => $variant( 'Demo_pubn', array( 'access' => 'public', 'capability' => null ) ),
		'acceso.php'         => $variant( 'Demo_acc', array( 'access' => 'anonymous' ) ),
		'guardia-priv.php'   => $variant( 'Demo_gp', array( 'guard' => $http . 'F09Guard' ) ),
	);
	foreach ( $bad as $file => $descriptors ) {
		foreach ( $descriptors as $key => $descriptor ) {
			foreach ( $descriptor as $field => $field_value ) {
				if ( null === $field_value ) {
					unset( $descriptors[ $key ][ $field ] );
				}
			}
		}
		f09_write( $root, 'routes/' . $file, f09_php( $descriptors ) );
	}
	// Manejador y guardia no válidos (con resolvedor presente).
	$public_base   = array(
		'access'     => 'public',
		'capability' => null,
	);
	$handler_cases = array(
		'publica-sin-guardia.php' => array_merge( $public_base, array( 'handler' => $open_route['handler'] ) ),
		'guardia-ajena.php'       => array_merge( $public_base, array( 'guard' => 'Otro\\Espacio\\Guardia' ) ),
		'guardia-tipo.php'        => array_merge( $public_base, array( 'guard' => $http . 'F09BadGuard' ) ),
		'guardia-falta.php'       => array_merge( $public_base, array( 'guard' => $http . 'NoExiste' ) ),
		'manejador-ajeno.php'     => array( 'handler' => array( 'class' => 'Otro\\Espacio\\Manejador', 'method' => 'run' ) ),
		'manejador-falta.php'     => array( 'handler' => array( 'class' => $http . 'NoExiste', 'method' => 'run' ) ),
		'manejador-metodo.php'    => array( 'handler' => array( 'class' => $http . 'F09Handler', 'method' => 'nada' ) ),
		'manejador-tipo.php'      => array( 'handler' => array( 'class' => $http . 'F09Plain', 'method' => 'open' ) ),
		'manejador-estatico.php'  => array_merge( $public_base, array( 'guard' => $http . 'F09Guard', 'handler' => array( 'class' => $http . 'F09Plain', 'method' => 'fixed' ) ) ),
		'manejador-privado.php'   => array_merge( $public_base, array( 'guard' => $http . 'F09Guard', 'handler' => array( 'class' => $http . 'F09Plain', 'method' => 'hidden' ) ) ),
		'manejador-forma.php'     => array( 'handler' => array( 'class' => $http . 'F09Handler' ) ),
	);
	foreach ( $handler_cases as $file => $override ) {
		$descriptor = array_merge( $demo_route, array( 'operation' => 'Demo_h' . substr( md5( $file ), 0, 6 ), 'path' => '/demo/h' . substr( md5( $file ), 0, 6 ) ), $override );
		foreach ( $descriptor as $field => $field_value ) {
			if ( null === $field_value ) {
				unset( $descriptor[ $field ] );
			}
		}
		f09_write( $root, 'routes/' . $file, f09_php( array( $descriptor ) ) );
	}
	f09_write( $root, 'routes/roto.php', "<?php\nreturn array( ;\n" );
	f09_write( $root, 'routes/escalar.php', "<?php\nreturn 5;\n" );
	f09_write( $root, 'routes/vacio.php', "<?php\nreturn array();\n" );
	f09_write( $root, 'routes/Mala Ruta.php', f09_php( $variant( 'Demo_nm', array() ) ) );
	f09_write( $root, 'routes/notas.txt', 'no es un descriptor' );
	f09_write( $root, 'routes/mixta.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Demo_ok', 'path' => '/demo/ok' ) ), array_merge( $demo_route, array( 'operation' => 'Demo_bad', 'path' => '/demo/bad', 'capability' => 'inventada' ) ) ) ) );
	f09_write( $root, 'routes/a-primera.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Demo_first', 'path' => '/demo/shared' ) ) ) ) );
	f09_write( $root, 'routes/b-segunda.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Demo_second', 'path' => '/demo/shared' ) ) ) ) );
	f09_write( $root, 'routes/c-misma-operacion.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Demo_first', 'path' => '/demo/other' ) ) ) ) );
	// Un literal frente a un marcador de otro archivo, y uno que el patrón no acepta.
	f09_write( $root, 'routes/d-marcador.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Demo_marker', 'path' => '/demo/m/{item}' ) ) ) ) );
	f09_write( $root, 'routes/e-literal.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Demo_literal', 'path' => '/demo/m/fijo' ) ) ) ) );
	f09_write( $root, 'routes/f-numerica.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Demo_num', 'path' => '/demo/n/{n}', 'markers' => array( 'n' => '[0-9]{1,3}' ) ) ), array_merge( $demo_route, array( 'operation' => 'Demo_numlit', 'path' => '/demo/n/abc' ) ) ) ) );
	f09_write( $root, 'routes/g-igual-numero.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Demo_num7', 'path' => '/demo/n/7' ) ) ) ) );
	// Un literal que el patrón de la versión no acepta no es ambiguo.
	f09_write( $root, 'routes/h-no-ambigua.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Demo_draft', 'method' => 'POST', 'path' => '/settings/borrador/publish', 'schema' => 'Version', 'status' => 200 ) ) ) ) );
	// Salida impresa y función declarada en el descriptor.
	f09_write( $root, 'routes/i-salida.php', "<?php\necho 'RUIDO';\nfunction f09_declarada(): int { return 1; }\nreturn " . var_export( array( array_merge( $demo_route, array( 'operation' => 'Demo_noise', 'path' => '/demo/noise' ) ) ), true ) . ";\n" );
	// Una ruta válida con consulta.
	f09_write( $root, 'routes/lista.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Demo_list', 'path' => '/demo/list/{thread_id}', 'query' => array( 'limit', 'cursor' ) ) ) ) ) );

	ob_start();
	$mixed  = new Routes( $guard, $root, $resolver );
	$again  = new Routes( $guard, $root, $resolver );
	$output = ob_get_clean();
	check_f09( '' === $output, 'La salida de un descriptor no escapa.' );
	check_f09( $mixed->operation_ids() === $again->operation_ids() && null !== $mixed->operation( 'Demo_noise' ), 'Dos lecturas del mismo descriptor, aunque declare una función, no producen un fatal.' );
	$expected_bad = array_merge( array_keys( $bad ), array_keys( $handler_cases ), array( 'roto.php', 'escalar.php', 'vacio.php', 'Mala Ruta.php', 'mixta.php', 'b-segunda.php', 'c-misma-operacion.php', 'e-literal.php', 'g-igual-numero.php' ) );
	f09_rejected_exactly( $mixed->rejected(), $expected_bad, 'Ruta' );
	$ids = $mixed->operation_ids();
	check_f09( array_keys( $base ) === array_slice( $ids, 0, count( $base ) ), 'Las operaciones existentes conservan su orden.' );
	check_f09( array( 'Demo_first', 'Demo_marker', 'Demo_num', 'Demo_numlit', 'Demo_draft', 'Demo_noise', 'Demo_list' ) === array_slice( $ids, count( $base ) ), 'Solo se aceptan los descriptores válidos: ' . implode( ',', array_slice( $ids, count( $base ) ) ) );
	check_f09( null === $mixed->operation( 'Demo_ok' ), 'Un archivo mixto no se acepta a medias.' );
	check_f09( array( 'limit', 'cursor' ) === $mixed->operation( 'Demo_list' )['query'], 'Conserva los parámetros de consulta declarados.' );

	// Revisión F09 (1): un patrón de marcador que no compila se rechaza con el nombre del archivo.
	// Revisión F09 (2): la comparación de rutas no distingue mayúsculas, como WordPress.
	$rev = $mk( 'revision' );
	f09_write( $rev, 'routes/patron-roto.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Adv_x', 'path' => '/adv/{x}', 'markers' => array( 'x' => '[z-a]{1,5}' ) ) ) ) ) );
	f09_write( $rev, 'routes/mayusculas.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Adv_kind', 'path' => '/{kind}', 'markers' => array( 'kind' => '[A-Z]{1,9}' ) ) ) ) ) );
	f09_write( $rev, 'routes/patron-bueno.php', f09_php( array( array_merge( $demo_route, array( 'operation' => 'Adv_ok', 'path' => '/adv/ok/{y}', 'markers' => array( 'y' => '[a-z]{1,5}' ) ) ) ) ) );
	$review = new Routes( $guard, $rev, $resolver );
	f09_rejected_exactly( $review->rejected(), array( 'patron-roto.php', 'mayusculas.php' ), 'Revisión de rutas' );
	check_f09( null === $review->operation( 'Adv_x' ) && null === $review->operation( 'Adv_kind' ) && null !== $review->operation( 'Adv_ok' ), 'Solo queda la ruta con patrón válido.' );

	// Revisión F09 (3): pública con guardia válida, sin manejador y conectada con bind().
	$pub_only = $mk( 'publica-bind' );
	f09_write( $pub_only, 'routes/solo.php', f09_php( array( array( 'operation' => 'Demo_bound', 'method' => 'GET', 'path' => '/demo/bound', 'access' => 'public', 'guard' => $http . 'F09Guard', 'status' => 200 ) ) ) );
	$bound = new Routes( $guard, $pub_only, $resolver );
	$bound->bind( 'Demo_bound', static fn(): array => array(), static fn(): array => array( 'bound' => true ), static fn( array $raw ): array => $raw, static fn( array $query ): array => $query );
	$GLOBALS['f09']['routes'] = array();
	$bound->register();
	check_f09( array( 'GET /demo/bound' ) === array_keys( $GLOBALS['f09']['routes'] ) && array() === $bound->rejected(), 'La pública conectada con bind() se registra: ' . wp_json_encode_f09( $bound->rejected() ) );
	// Revisión F09 (4): la guardia se evalúa una vez por petición, también entre permiso y callback.
	$bound_route                = $GLOBALS['f09']['routes']['GET /demo/bound'];
	$GLOBALS['f09']['allows']   = 0;
	$request_once               = new WP_REST_Request();
	$pc = $bound_route['permission_callback']( $request_once ); check_f09( true === $pc, 'La guardia permite la petición. ' . ( $pc instanceof WP_Error ? $pc->code . json_encode( $pc->data ) : '' ) );
	$answer = $bound_route['callback']( $request_once );
	check_f09( $answer instanceof WP_REST_Response && 1 === $GLOBALS['f09']['allows'], 'La guardia se llama una sola vez por petición: ' . $GLOBALS['f09']['allows'] );
	$second = new WP_REST_Request();
	$bound_route['permission_callback']( $second );
	check_f09( 2 === $GLOBALS['f09']['allows'], 'Otra petición vuelve a evaluar la guardia.' );
	$GLOBALS['f09']['guard_ok'] = false;
	$GLOBALS['f09']['allows']   = 0;
	$request_denied             = new WP_REST_Request();
	$first_denial               = $bound_route['permission_callback']( $request_denied );
	$second_denial              = $bound_route['callback']( $request_denied );
	check_f09( $first_denial instanceof WP_Error && 403 === $first_denial->data['status'] && $second_denial instanceof WP_Error && 403 === $second_denial->data['status'] && 1 === $GLOBALS['f09']['allows'], 'Un rechazo también se memoriza dentro de la petición.' );
	$GLOBALS['f09']['guard_ok'] = true;
	check_f09( true === $bound_route['permission_callback']( new WP_REST_Request() ), 'La decisión de una petición no se reutiliza en otra.' );
	// Una pública con guardia que no se resuelve, conectada con bind(), no se registra y se rechaza.
	$no_guard = $mk( 'publica-sin-resolver' );
	f09_write( $no_guard, 'routes/solo.php', f09_php( array( array( 'operation' => 'Demo_bound', 'method' => 'GET', 'path' => '/demo/bound', 'access' => 'public', 'guard' => $http . 'F09Guard', 'status' => 200 ) ) ) );
	$unguarded = new Routes( $guard, $no_guard, static fn( string $class ): object => new stdClass() );
	$unguarded->bind( 'Demo_bound', static fn(): array => array(), static fn(): array => array(), static fn( array $raw ): array => $raw, static fn( array $query ): array => $query );
	$GLOBALS['f09']['routes'] = array();
	$unguarded->register();
	check_f09( array() === $GLOBALS['f09']['routes'] && isset( $unguarded->rejected()['solo.php'] ), 'Una pública sin guardia resoluble nunca queda abierta.' );

	// Raíz con corchetes y espacios, y enlaces simbólicos.
	$weird = $mk( '[a] b' );
	foreach ( array( 'views/demo.php', 'assets/css/demo.css', 'assets/js/demo.js' ) as $file ) {
		f09_write( $weird, $file, 'views/demo.php' === $file ? "<?php\ndefined( 'ABSPATH' ) || exit;\n" : '' );
	}
	f09_write( $weird, 'routes/demo.php', f09_php( array( $demo_route ) ) );
	f09_write( $weird, 'screens/demo.php', f09_php( array( 'title' => 'Demo', 'section' => 'informes', 'capability' => 'bsc_chat_monitor', 'view' => 'views/demo.php', 'assets' => array( 'styles' => array( 'assets/css/demo.css' ), 'scripts' => array() ) ) ) );
	f09_write( $weird, 'migrations/006_demo.php', f09_php( array( 'weird' => f09_table( 'weird' ) ) ) );
	check_f09( array( 'Demo_ping' ) === array_keys( Routes::discover( $weird )['accepted'] ), 'Rutas en una raíz con [ ] y espacios.' );
	check_f09( array( 'bsc-chat-demo' ) === array_keys( Screens::discover( $weird )['accepted'] ), 'Pantallas en una raíz con [ ] y espacios.' );
	check_f09( array( 'weird' ) === array_keys( Schema::discover_migrations( $weird, array() )['templates'] ), 'Migraciones en una raíz con [ ] y espacios.' );

	$links = $mk( 'enlaces' );
	f09_write( $links, 'views/demo.php', "<?php\n" );
	f09_write( $links, 'afuera.php', f09_php( array( $demo_route ) ) );
	f09_write( $links, 'afuera-pantalla.php', f09_php( array( 'title' => 'x', 'section' => 'informes', 'capability' => 'bsc_chat_monitor', 'view' => 'views/enlace.php', 'assets' => array() ) ) );
	f09_write( $links, 'afuera-migracion.php', f09_php( array( 'enlace' => f09_table( 'enlace' ) ) ) );
	foreach ( array( 'routes', 'screens', 'migrations' ) as $folder ) {
		mkdir( $links . '/' . $folder );
	}
	$can_link = @symlink( $links . '/afuera.php', $links . '/routes/enlace.php' );
	if ( $can_link ) {
		symlink( $links . '/afuera-pantalla.php', $links . '/screens/enlace.php' );
		symlink( $links . '/afuera-migracion.php', $links . '/migrations/006_enlace.php' );
		symlink( $links . '/views/demo.php', $links . '/views/enlace.php' );
		f09_write( $links, 'screens/vista.php', f09_php( array( 'title' => 'x', 'section' => 'informes', 'capability' => 'bsc_chat_monitor', 'view' => 'views/enlace.php', 'assets' => array() ) ) );
		f09_rejected_exactly( Routes::discover( $links )['rejected'], array( 'enlace.php' ), 'Enlace de ruta' );
		f09_rejected_exactly( Screens::discover( $links )['rejected'], array( 'enlace.php', 'vista.php' ), 'Enlace de pantalla' );
		f09_rejected_exactly( Schema::discover_migrations( $links, array() )['rejected'], array( '006_enlace.php' ), 'Enlace de migración' );
	} else {
		echo "F09 SALTADO enlaces simbólicos: este equipo no permite crear enlaces (symlink devolvió falso).\n";
	}

	// ------------------------------------------------------------ Pantallas
	$screen = array(
		'title'      => 'Informe de ensayo',
		'section'    => 'informes',
		'capability' => 'bsc_chat_monitor',
		'view'       => 'views/demo.php',
		'assets'     => array(
			'styles'  => array( 'assets/css/demo.css' ),
			'scripts' => array( 'assets/js/demo.js', 'assets/js/demo-extra.js' ),
		),
	);
	check_f09( 8 === count( Screens::SECTIONS ) && 'inicio' === Screens::SECTIONS[0], 'Ocho secciones de navegación, «inicio» primero.' );
	$real = Screens::discover( $module );
	check_f09( array() === $real['rejected'], 'Las pantallas reales declaradas son válidas.' );

	f09_write( $root, 'screens/demo.php', f09_php( $screen ) );
	$found = Screens::discover( $root );
	check_f09( array() === $found['rejected'] && array( 'bsc-chat-demo' ) === array_keys( $found['accepted'] ), 'El archivo demo.php deriva el slug bsc-chat-demo.' );
	check_f09( 'Informe de ensayo' === $found['accepted']['bsc-chat-demo']['label'] && 100 === $found['accepted']['bsc-chat-demo']['order'], 'Etiqueta y orden por defecto.' );

	putenv( 'BSC_CHAT_ENABLED=1' );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	Module::boot();
	check_f09( 'simulation' === Module::mode(), 'El módulo arranca en simulación.' );
	Screens::load( $root );
	$GLOBALS['f09']['caps'] = array( 'bsc_chat_read', 'bsc_chat_configure', 'bsc_chat_followup' );
	Menu::add_menu();
	// APP05: las tres pantallas PHP históricas se retiraron; la entrada es la aplicación y las declaradas por descriptor se registran ocultas.
	check_f09( array( 'bsc-chat' ) === array_keys( $GLOBALS['f09']['menu'] ), 'Sin la capacidad la pantalla nueva no aparece; solo la aplicación.' );
	$GLOBALS['f09']['menu'] = array();
	$GLOBALS['f09']['caps'] = array_merge( $GLOBALS['f09']['caps'], array( 'bsc_chat_monitor' ) );
	Menu::add_menu();
	check_f09( array( 'bsc-chat', 'bsc-chat-demo' ) === array_keys( $GLOBALS['f09']['menu'] ), 'La pantalla nueva aparece tras la aplicación.' );
	$entry = $GLOBALS['f09']['menu']['bsc-chat-demo'];
	check_f09( '' === $entry[0] && 'bsc_chat_monitor' === $entry[3] && 'Informe de ensayo' === $entry[1], 'Se registra oculta (sin menú padre) y con su capacidad (ADM21).' );
	check_f09( Capabilities::MENU_PARENT === $GLOBALS['f09']['menu']['bsc-chat'][0] && 'Chat BSC' === $GLOBALS['f09']['menu']['bsc-chat'][2] && 'bsc-chat' === Menu::entry(), 'La aplicación es la única entrada visible bajo BSC.' );
	check_f09( ! isset( $GLOBALS['f09']['menu'][ Menu::SLUG ], $GLOBALS['f09']['menu'][ Menu::ASSISTANT ], $GLOBALS['f09']['menu'][ Menu::FOLLOWUPS ] ), 'Las tres pantallas PHP históricas ya no se registran.' );
	ob_start();
	$entry[4]();
	check_f09( 'vista-demo:simulation' === ob_get_clean(), 'Renderiza la vista declarada.' );
	$GLOBALS['f09']['caps'] = array( 'bsc_chat_read' );
	ob_start();
	$entry[4]();
	check_f09( '' === ob_get_clean(), 'No renderiza sin la capacidad.' );

	// Recursos, con nombres únicos y en el orden declarado.
	$handle                   = static fn( string $path ): string => 'bsc-chat-demo-' . pathinfo( $path, PATHINFO_FILENAME ) . '-' . substr( hash( 'sha256', $path ), 0, 8 );
	$GLOBALS['f09']['caps']   = array( 'bsc_chat_monitor' );
	$GLOBALS['f09']['screen'] = (object) array( 'id' => 'hook_bsc-chat-demo' );
	Assets::enqueue();
	check_f09( array( 'bsc-chat-tokens', $handle( 'assets/css/demo.css' ) ) === array_keys( $GLOBALS['f09']['styles'] ), 'Hojas de la pantalla nueva.' );
	check_f09( array( $handle( 'assets/js/demo.js' ), $handle( 'assets/js/demo-extra.js' ) ) === array_keys( $GLOBALS['f09']['scripts'] ) && array( $handle( 'assets/js/demo.js' ) ) === $GLOBALS['f09']['scripts'][ $handle( 'assets/js/demo-extra.js' ) ][1], 'Scripts en el orden declarado.' );
	check_f09( 'bsc-chat-screen' === trim( Assets::body_class( '' ) ), 'Clase de aislamiento.' );
	$GLOBALS['f09']['styles']  = array();
	$GLOBALS['f09']['scripts'] = array();
	$GLOBALS['f09']['caps']    = array( 'bsc_chat_read' );
	Assets::enqueue();
	check_f09( array() === $GLOBALS['f09']['styles'] && array() === $GLOBALS['f09']['scripts'] && '' === trim( Assets::body_class( '' ) ), 'Sin capacidad no se cargan recursos.' );
	$GLOBALS['f09']['screen'] = (object) array( 'id' => 'otra' );
	$GLOBALS['f09']['caps']   = array( 'bsc_chat_monitor', 'bsc_chat_read' );
	Assets::enqueue();
	check_f09( array() === $GLOBALS['f09']['styles'], 'Otras pantallas no cargan recursos.' );
	// Las pantallas PHP históricas (Seguimiento y bandeja) se retiraron: ni su identificador de pantalla ni uno cualquiera encola recursos.
	$GLOBALS['f09']['caps'] = array( 'bsc_chat_followup', 'bsc_chat_configure', 'bsc_chat_read' );
	foreach ( array( 'hook_bsc-chat-followups', 'hook_bsc-chat-inbox', 'hook_bsc-chat-assistant' ) as $retired ) {
		$GLOBALS['f09']['styles']  = array();
		$GLOBALS['f09']['scripts'] = array();
		$GLOBALS['f09']['screen']  = (object) array( 'id' => $retired );
		Assets::enqueue();
		check_f09( array() === $GLOBALS['f09']['styles'] && array() === $GLOBALS['f09']['scripts'], 'Una pantalla retirada no encola nada: ' . $retired );
	}

	// Con el módulo apagado nada se monta, se muestra ni se encola, aunque haya pantallas descubiertas.
	putenv( 'BSC_CHAT_ENABLED=0' );
	Module::boot();
	check_f09( 'off' === Module::mode(), 'El módulo queda apagado.' );
	$GLOBALS['f09']['menu']    = array();
	$GLOBALS['f09']['styles']  = array();
	$GLOBALS['f09']['scripts'] = array();
	$GLOBALS['f09']['caps']    = array( 'bsc_chat_read', 'bsc_chat_monitor', 'bsc_chat_configure', 'bsc_chat_followup' );
	$GLOBALS['f09']['screen']  = (object) array( 'id' => 'hook_bsc-chat-demo' );
	Menu::add_menu();
	check_f09( array() === $GLOBALS['f09']['menu'], 'Apagado: el menú no monta pantallas.' );
	Assets::enqueue();
	check_f09( array() === $GLOBALS['f09']['styles'] && array() === $GLOBALS['f09']['scripts'] && '' === trim( Assets::body_class( '' ) ), 'Apagado: no se encolan recursos.' );
	ob_start();
	Menu::screen( 'bsc-chat-demo' );
	check_f09( '' === ob_get_clean(), 'Apagado: la vista no se muestra.' );
	putenv( 'BSC_CHAT_ENABLED=1' );
	Module::boot();

	// Orden, secciones y filtro por capacidad, con las tres históricas.
	foreach ( array(
		'panel'     => array( 'inicio', 'bsc_chat_monitor', 1 ),
		'early'     => array( 'conversaciones', 'bsc_chat_read', 5 ),
		'late'      => array( 'conversaciones', 'bsc_chat_read', 50 ),
		'promos'    => array( 'campanas', 'bsc_chat_followup', 100 ),
		'cuadrilla' => array( 'equipo', 'bsc_chat_assign', 100 ),
	) as $name => $data ) {
		f09_write(
			$root,
			'screens/' . $name . '.php',
			f09_php(
				array_merge(
					$screen,
					array(
						'section'    => $data[0],
						'capability' => $data[1],
						'order'      => $data[2],
						'assets'     => array(
							'styles'  => array(),
							'scripts' => array(),
						),
					)
				)
			)
		);
	}
	Screens::load( $root );
	check_f09( array() === Screens::rejected(), 'Los nombres panel, cuadrilla y promos no llevan prefijo: ' . wp_json_encode_f09( Screens::rejected() ) );
	$GLOBALS['f09']['caps'] = array( 'bsc_chat_read', 'bsc_chat_followup', 'bsc_chat_monitor', 'bsc_chat_assign' );
	check_f09( array( 'bsc-chat-early', Menu::SLUG, 'bsc-chat-late' ) === array_keys( Screens::by_section( 'conversaciones' ) ), 'Orden por `order` e históricas incluidas.' );
	check_f09( array( Menu::FOLLOWUPS, 'bsc-chat-extensions' ) === array_keys( Screens::by_section( 'automatizaciones' ) ), 'Seguimiento y Acciones internas pertenecen a Automatizaciones.' );
	check_f09( array() === Screens::by_section( 'asistente' ) && array( Menu::ASSISTANT, 'bsc-chat-knowledge', 'bsc-chat-playbook', 'bsc-chat-autonomy', 'bsc-chat-playground' ) === array_keys( Screens::by_section( 'asistente', false ) ), 'Se filtra por la capacidad de la persona.' );
	check_f09( array( 'inicio', 'conversaciones', 'campanas', 'automatizaciones', 'informes', 'equipo' ) === array_keys( Screens::navigation() ), 'La navegación va en el orden de PANEL con «inicio» primero y sin secciones vacías.' );
	check_f09( array( 'bsc-chat-reports', 'bsc-chat-demo' ) === array_keys( Screens::by_section( 'informes' ) ), 'Agrupa por sección (Reportes va primero por su orden).' );

	// Nombres de recursos únicos con archivos homónimos en carpetas distintas.
	f09_write( $root, 'screens/dup.php', f09_php( array_merge( $screen, array( 'assets' => array( 'styles' => array( 'assets/css/a/x.css', 'assets/css/b/x.css' ), 'scripts' => array() ) ) ) ) );
	Screens::load( $root );
	$GLOBALS['f09']['menu']   = array();
	$GLOBALS['f09']['styles'] = array();
	Menu::add_menu();
	$GLOBALS['f09']['screen'] = (object) array( 'id' => 'hook_bsc-chat-dup' );
	Assets::enqueue();
	check_f09( 3 === count( $GLOBALS['f09']['styles'] ), 'Dos hojas homónimas en carpetas distintas conservan nombres distintos.' );
	unlink( $root . '/screens/dup.php' );
	foreach ( array( 'panel', 'early', 'late', 'promos', 'cuadrilla' ) as $name ) {
		unlink( $root . '/screens/' . $name . '.php' );
	}

	// Al retirar el archivo la pantalla desaparece.
	unlink( $root . '/screens/demo.php' );
	Screens::load( $root );
	check_f09( array() === Screens::accepted(), 'La pantalla desaparece con su archivo.' );
	$GLOBALS['f09']['menu'] = array();
	$GLOBALS['f09']['caps'] = array( 'bsc_chat_read', 'bsc_chat_monitor' );
	Menu::add_menu();
	check_f09( array( 'bsc-chat' ) === array_keys( $GLOBALS['f09']['menu'] ), 'El menú ya no la ofrece.' );

	// Casos adversos de pantallas.
	$variants = array(
		'capacidad'   => array( 'capability' => 'manage_options' ),
		'seccion'     => array( 'section' => 'ventas' ),
		'vista-dots'  => array( 'view' => 'views/../secreto.php' ),
		'vista-abs'   => array( 'view' => '/etc/passwd' ),
		'vista-fuera' => array( 'view' => 'secreto.php' ),
		'vista-falta' => array( 'view' => 'views/no-existe.php' ),
		'vista-url'   => array( 'view' => 'http://example.test/views/demo.php' ),
		'vista-tipo'  => array( 'view' => 'views/demo.txt' ),
		'asset-dots'  => array( 'assets' => array( 'styles' => array( 'assets/../views/demo.php' ), 'scripts' => array() ) ),
		'asset-fuera' => array( 'assets' => array( 'styles' => array(), 'scripts' => array( 'views/demo.php' ) ) ),
		'asset-tipo'  => array( 'assets' => array( 'styles' => array( 'assets/js/demo.js' ), 'scripts' => array() ) ),
		'asset-falta' => array( 'assets' => array( 'styles' => array( 'assets/css/falta.css' ), 'scripts' => array() ) ),
		'asset-clave' => array( 'assets' => array( 'fonts' => array() ) ),
		'titulo'      => array( 'title' => '' ),
		'clave'       => array( 'callback' => 'system' ),
		'faltante'    => array( 'title' => null ),
		'orden'       => array( 'order' => 5000 ),
		'orden-tipo'  => array( 'order' => '5' ),
		'slug-ajeno'  => array( 'slug' => 'bsc-chat-otro' ),
	);
	foreach ( $variants as $name => $override ) {
		$descriptor = array_merge( $screen, $override );
		foreach ( $override as $key => $value ) {
			if ( null === $value ) {
				unset( $descriptor[ $key ] );
			}
		}
		f09_write( $root, 'screens/' . $name . '.php', f09_php( $descriptor ) );
	}
	foreach ( array( 'inbox', 'followups', 'assistant' ) as $reserved ) {
		f09_write( $root, 'screens/' . $reserved . '.php', f09_php( $screen ) );
	}
	f09_write( $root, 'screens/roto.php', "<?php\nreturn array( ;\n" );
	f09_write( $root, 'screens/escalar.php', "<?php\nreturn 'x';\n" );
	f09_write( $root, 'screens/BadName.php', f09_php( $screen ) );
	f09_write( $root, 'screens/bueno.php', f09_php( array_merge( $screen, array( 'slug' => 'bsc-chat-bueno' ) ) ) );
	f09_write( $root, 'screens/con-prefijo.php', f09_php( $screen ) );
	$found    = Screens::discover( $root );
	$expected = array_merge( array_map( static fn( string $name ): string => $name . '.php', array_keys( $variants ) ), array( 'inbox.php', 'followups.php', 'assistant.php', 'roto.php', 'escalar.php', 'BadName.php' ) );
	f09_rejected_exactly( $found['rejected'], $expected, 'Pantalla' );
	check_f09( array( 'bsc-chat-bueno', 'bsc-chat-con-prefijo' ) === array_keys( $found['accepted'] ), 'Solo quedan las pantallas válidas.' );

	// -------------------------------------------------------- Migraciones
	$core_templates = ( require $module . '/migrations/001_tables.php' ) + ( require $module . '/migrations/004_preferences.php' ) + ( require $module . '/migrations/005_restock.php' );
	$core           = array_keys( $core_templates );
	$definitions    = new ReflectionMethod( Schema::class, 'definitions' );
	$real_schema    = new Schema( new wpdb() );
	check_f09( array() === $real_schema->rejected(), 'Las migraciones reales descubiertas son válidas: ' . wp_json_encode_f09( $real_schema->rejected() ) );
	check_f09( array_slice( array_keys( $definitions->invoke( $real_schema ) ), 0, count( $core ) ) === $core, 'El esquema real conserva las tablas de las migraciones 001, 004 y 005 en su orden.' );
	if ( is_file( $module . '/migrations/008_autonomy.php' ) ) {
		$autonomy = Schema::discover_migrations( $module, $core_templates );
		check_f09( isset( $autonomy['templates']['autonomy_levels'], $autonomy['templates']['autonomy_changes'], $autonomy['templates']['autonomy_outcomes'] ) && ! isset( $autonomy['rejected']['008_autonomy.php'] ), '008_autonomy.php pasa el validador endurecido.' );
	}

	$tm = $mk( 'migraciones' );
	f09_write( $tm, 'migrations/006_demo.php', f09_php( array( 'demo' => f09_table( 'demo' ) ) ) );
	$schema = new Schema( new wpdb(), $tm );
	$list   = $definitions->invoke( $schema );
	check_f09( count( $core ) + 1 === count( $list ) && isset( $list['demo'] ) && str_contains( $list['demo'], 'wp_bsc_chat_demo' ) && ! str_contains( $list['demo'], '{' ), 'La migración numerada se suma con sus marcadores resueltos.' );
	check_f09( array() === $schema->rejected(), 'La migración válida no se rechaza.' );
	unlink( $tm . '/migrations/006_demo.php' );
	check_f09( count( $core ) === count( $definitions->invoke( new Schema( new wpdb(), $tm ) ) ), 'La tabla desaparece con su archivo.' );

	$cases = array(
		'006_demo.php'        => array( 'demo' => f09_table( 'demo' ) ),
		'006_repetida.php'    => array( 'repetida' => f09_table( 'repetida' ) ),
		'009_clave.php'       => array( 'identities' => f09_table( 'identities' ) ),
		'010_nombre.php'      => array( 'otra' => f09_table( 'distinta' ) ),
		'011_linea.php'       => array( 'linea' => f09_table( 'linea', "id CHAR(36) NOT NULL,\n  DROP TABLE wp_users,\n  PRIMARY KEY (id)" ) ),
		'012_motor.php'       => array( 'motor' => str_replace( 'ENGINE=InnoDB', 'ENGINE=MyISAM', f09_table( 'motor' ) ) ),
		'014_fantasma.php'    => array( 'fantasma' => f09_table( 'fantasma', "id CHAR(36) NOT NULL,\n  PRIMARY KEY (fantasma)" ) ),
		'015_sin_nombre.php'  => array( 'sinnombre' => f09_table( 'sinnombre', "id CHAR(36) NOT NULL,\n  estado VARCHAR(8) NOT NULL,\n  PRIMARY KEY (id),\n  KEY (estado)" ) ),
		'016_columnas.php'    => array( 'columnas' => f09_table( 'columnas', "id CHAR(36) NOT NULL,\n  id BIGINT UNSIGNED NOT NULL,\n  PRIMARY KEY (id)" ) ),
		'017_longitud.php'    => array( 'longitud' => f09_table( 'longitud', "id CHAR(36) NOT NULL,\n  nota VARCHAR NOT NULL,\n  PRIMARY KEY (id)" ) ),
		'018_sin_pk.php'      => array( 'sinpk' => f09_table( 'sinpk', "id CHAR(36) NOT NULL,\n  KEY por_id (id)" ) ),
		'019_dos_pk.php'      => array( 'dospk' => f09_table( 'dospk', "id CHAR(36) NOT NULL,\n  PRIMARY KEY (id),\n  PRIMARY KEY (id)" ) ),
		'020_pk_nombre.php'   => array( 'pknombre' => f09_table( 'pknombre', "id CHAR(36) NOT NULL,\n  PRIMARY KEY pk (id)" ) ),
		'021_indice_dup.php'  => array( 'indicedup' => f09_table( 'indicedup', "id CHAR(36) NOT NULL,\n  a CHAR(4) NOT NULL,\n  PRIMARY KEY (id),\n  KEY por_a (a),\n  KEY por_a (id)" ) ),
		'022_columna_idx.php' => array( 'columnaidx' => f09_table( 'columnaidx', "id CHAR(36) NOT NULL,\n  PRIMARY KEY (id),\n  KEY por_x (id,x)" ) ),
		'023_blob_idx.php'    => array( 'blobidx' => f09_table( 'blobidx', "id CHAR(36) NOT NULL,\n  datos BLOB NOT NULL,\n  PRIMARY KEY (id),\n  KEY por_datos (datos)" ) ),
		'024_cola.php'        => array( 'cola' => f09_table( 'cola', "id CHAR(36) NOT NULL,\n  nota VARCHAR(8) NOT NULL COMMENT 'x',\n  PRIMARY KEY (id)" ) ),
		'025_nulidad.php'     => array( 'nulidad' => f09_table( 'nulidad', "id CHAR(36),\n  PRIMARY KEY (id)" ) ),
		'026_tipo.php'        => array( 'tipo' => f09_table( 'tipo', "id CHAR(36) NOT NULL,\n  precio DECIMAL(10,2) NOT NULL,\n  PRIMARY KEY (id)" ) ),
		'027_indice_cols.php' => array( 'indicecols' => f09_table( 'indicecols', "id CHAR(36) NOT NULL,\n  PRIMARY KEY (id,id)" ) ),
		'028_mixta.php'       => array( 'm_ok' => f09_table( 'm_ok' ), 'm_mal' => 'DROP TABLE x' ),
		'029_valida.php'      => array( 'valida' => f09_table( 'valida', "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n  nota VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,\n  cantidad SMALLINT UNSIGNED NOT NULL DEFAULT 0,\n  creado DATETIME(6) NOT NULL,\n  PRIMARY KEY (id),\n  UNIQUE KEY por_nota (nota),\n  KEY por_creado (cantidad,creado)" ) ),
	);
	foreach ( $cases as $file => $templates ) {
		f09_write( $tm, 'migrations/' . $file, f09_php( $templates ) );
	}
	f09_write( $tm, 'migrations/030_cierre.php', "<?php\nreturn static function (): void {};\n" );
	f09_write( $tm, 'migrations/031_roto.php', "<?php\nreturn array( ;\n" );
	f09_write( $tm, 'migrations/sin-numero.php', f09_php( array( 'sin' => f09_table( 'sin' ) ) ) );
	f09_write( $tm, 'migrations/005_otra.php', f09_php( array( 'otra5' => f09_table( 'otra5' ) ) ) );
	f09_write( $tm, 'migrations/000_cero.php', f09_php( array( 'cero' => f09_table( 'cero' ) ) ) );
	f09_write( $tm, 'migrations/032_Mayus.php', f09_php( array( 'mayus' => f09_table( 'mayus' ) ) ) );
	// Los históricos por nombre no se vuelven a evaluar.
	f09_write( $tm, 'migrations/002_capabilities.php', '<?php return 1;' );
	$schema         = new Schema( new wpdb(), $tm );
	$wrong          = $schema->rejected();
	$bad_migrations = array( '006_repetida.php', '009_clave.php', '010_nombre.php', '011_linea.php', '012_motor.php', '014_fantasma.php', '015_sin_nombre.php', '016_columnas.php', '017_longitud.php', '018_sin_pk.php', '019_dos_pk.php', '020_pk_nombre.php', '021_indice_dup.php', '022_columna_idx.php', '023_blob_idx.php', '024_cola.php', '025_nulidad.php', '026_tipo.php', '027_indice_cols.php', '028_mixta.php', '030_cierre.php', '031_roto.php', 'sin-numero.php', '005_otra.php', '000_cero.php', '032_Mayus.php' );
	check_f09( ! isset( $wrong['006_demo.php'], $wrong['029_valida.php'], $wrong['002_capabilities.php'] ), 'La migración completa y los históricos no se rechazan.' );
	f09_rejected_exactly( $wrong, $bad_migrations, 'Migración' );
	$discovered = Schema::discover_migrations( $tm, $core_templates );
	check_f09( array( 'demo', 'valida' ) === array_keys( $discovered['templates'] ), 'Solo las migraciones válidas quedan en el catálogo.' );
	check_f09( ! $schema->ready(), 'Con una migración rechazada ready() es falso.' );
	try {
		$definitions->invoke( $schema );
		throw new LogicException( 'Migración rechazada omitida en silencio.' );
	} catch ( RuntimeException $error ) {
		check_f09( str_contains( $error->getMessage(), '006_repetida.php' ) && str_contains( $error->getMessage(), '000_cero.php' ), 'El fallo nombra los archivos rechazados.' );
	}

	// Revisión F09 (5): con una migración rechazada el módulo sigue arrancando, con sus rutas y pantallas.
	f09_write( $tm, 'views/demo.php', "<?php\ndefined( 'ABSPATH' ) || exit;\necho 'vista-demo:' . \$mode;\n" );
	f09_write( $tm, 'routes/demo.php', f09_php( array( $demo_route ) ) );
	f09_write( $tm, 'screens/demo.php', f09_php( array( 'title' => 'Informe', 'section' => 'informes', 'capability' => 'bsc_chat_monitor', 'view' => 'views/demo.php', 'assets' => array( 'styles' => array(), 'scripts' => array() ) ) ) );
	putenv( 'BSC_CHAT_ENABLED=1' );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	Module::boot();
	$broken = new Schema( new wpdb(), $tm );
	check_f09( 'simulation' === Module::mode() && ! $broken->ready() && isset( $broken->rejected()['006_repetida.php'], $broken->rejected()['000_cero.php'] ), 'El arranque sigue y el rechazo queda accesible con el nombre del archivo.' );
	$still = new Routes( $guard, $tm, $resolver );
	$still->bind( 'Demo_ping', static fn(): array => array( 'account' => 1, 'team' => 2, 'channel' => 'whatsapp', 'assignee' => null ), static fn(): array => array( 'pong' => true ), static fn( array $raw ): array => $raw, static fn( array $query ): array => array() );
	$GLOBALS['f09']['routes'] = array();
	$still->register();
	check_f09( array( 'GET /demo/ping' ) === array_keys( $GLOBALS['f09']['routes'] ) && true === $GLOBALS['f09']['routes']['GET /demo/ping']['permission_callback']( new WP_REST_Request() ), 'Las rutas funcionan con una migración rechazada.' );
	Screens::load( $tm );
	$GLOBALS['f09']['menu'] = array();
	$GLOBALS['f09']['caps'] = array( 'bsc_chat_read', 'bsc_chat_monitor' );
	Menu::add_menu();
	check_f09( isset( $GLOBALS['f09']['menu']['bsc-chat-demo'] ), 'Las pantallas se montan con una migración rechazada.' );
	Screens::load( $root );
	putenv( 'BSC_CHAT_ENABLED=0' );
	Module::boot();

	// ------------------------------------------- MySQL desechable (migrar, reanudar, verificar)
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' === getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) && preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint ) && preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
		&& '' !== $user && 'root' !== strtolower( $user ) && false !== $pass && '' !== $pass && extension_loaded( 'mysqli' ) ) {
		mysqli_report( MYSQLI_REPORT_OFF );
		$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
		check_f09( $connection instanceof mysqli, 'No se pudo conectar al MySQL aislado.' );
		$db_prefix = 'f09' . bin2hex( random_bytes( 4 ) ) . '_';
		$db        = new wpdb( $connection, $db_prefix );
		check_f09( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$db_prefix'))='$db_prefix'" ), 'Prefijo ocupado.' );
		check_f09( true === $db->query( "CREATE TABLE `{$db->options}` (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL) ENGINE=InnoDB" ), 'No se pudo crear options.' );
		$dm = $mk( 'mysql' );
		f09_write( $dm, 'migrations/006_informes.php', f09_php( array( 'f09_demo' => f09_table( 'f09_demo', "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n  nota VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,\n  cantidad SMALLINT UNSIGNED NOT NULL DEFAULT 0,\n  creado DATETIME(6) NOT NULL,\n  PRIMARY KEY (id),\n  UNIQUE KEY por_nota (nota),\n  KEY por_creado (cantidad,creado)" ) ) ) );
		$demo   = $db_prefix . 'bsc_chat_f09_demo';
		$exists = static fn( string $table ): bool => '1' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table'" );
		$mysql  = new Schema( $db, $dm );
		check_f09( ! $mysql->ready(), 'Una instalación vacía no está lista.' );
		$interrupted = false;
		try {
			$mysql->migrate(
				static function ( string $table ): void {
					throw new RuntimeException( 'Interrupción sintética.' );
				}
			);
		} catch ( RuntimeException $error ) {
			$interrupted = 'Interrupción sintética.' === $error->getMessage();
		}
		check_f09( $interrupted && ! $mysql->ready(), 'La interrupción no publica una versión completa.' );
		$mysql->migrate();
		check_f09( $mysql->ready() && $exists( $demo ), 'Reanudar deja lista la migración descubierta.' );
		$mysql->migrate();
		check_f09( $mysql->ready(), 'Repetir no altera nada.' );
		check_f09( true === $db->query( "DROP TABLE `{$demo}`" ) && ! $mysql->ready(), 'ready() detecta la tabla descubierta ausente.' );
		$mysql->migrate();
		check_f09( $mysql->ready() && $exists( $demo ), 'migrate() recrea la tabla ausente.' );
		check_f09( true === $db->query( "ALTER TABLE `{$demo}` DROP INDEX por_nota" ) && ! $mysql->ready(), 'verify() detecta un índice descubierto ausente.' );
		check_f09( true === $db->query( "DROP TABLE `{$demo}`" ), 'Se retira la tabla para la prueba siguiente.' );
		// Una migración rechazada bloquea migrate() antes de crear nada y deja ready() en falso.
		f09_write( $dm, 'migrations/007_mala.php', f09_php( array( 'mala' => f09_table( 'mala', "id CHAR(36) NOT NULL,\n  PRIMARY KEY (fantasma)" ) ) ) );
		check_f09( ! $mysql->ready() && array( '007_mala.php' ) === array_keys( $mysql->rejected() ), 'ready() es falso y rejected() nombra el archivo.' );
		$blocked = false;
		try {
			$mysql->migrate();
		} catch ( RuntimeException $error ) {
			$blocked = str_contains( $error->getMessage(), '007_mala.php' );
		}
		check_f09( $blocked && ! $exists( $demo ) && ! $exists( $db_prefix . 'bsc_chat_mala' ), 'migrate() falla con el nombre y no instala ni la válida posterior ni la rechazada.' );
		unlink( $dm . '/migrations/007_mala.php' );
		$mysql->migrate();
		check_f09( $mysql->ready() && $exists( $demo ), 'Corregido el archivo, la instalación se completa.' );
	} else {
		echo "F09 SALTADO MySQL: falta la configuración desechable (BSC_CHAT_TEST_DB_*). Usar bash tools/chat-test.sh.\n";
	}

	echo "F09 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'F09: ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( $connection instanceof mysqli && '' !== $db_prefix ) {
		$tables = $connection->query( 'SHOW TABLES' );
		foreach ( $tables instanceof mysqli_result ? $tables->fetch_all() : array() as $row ) {
			if ( str_starts_with( $row[0], $db_prefix ) ) {
				$connection->query( 'DROP TABLE IF EXISTS `' . $row[0] . '`' );
			}
		}
		$connection->close();
	}
	foreach ( $roots as $dir ) {
		if ( str_starts_with( basename( $dir ), 'bsc_chat_f09_' ) ) {
			f09_remove( $dir );
		}
	}
}
exit( $exit );
