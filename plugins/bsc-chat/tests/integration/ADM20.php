<?php
/**
 * Claves de proveedores desde wp-admin (ADM20).
 *
 * Arranca el módulo real (simulación) sobre MySQL desechable y una «raíz web» simulada dentro de un directorio temporal.
 * El archivo de entorno vive fuera de esa raíz. Ninguna clave es real: cada valor lleva una marca única que la prueba busca
 * en respuestas, auditoría, recibos de comandos y registro de errores. Cada escenario parte de cero y la suite corre en orden
 * directo, inverso y otra vez directo, sin dejar tablas, filas ni archivos.
 *
 * La concurrencia usa procesos reales con `proc_open`: cada hijo guarda claves con la pila completa (transacción, auditoría y
 * archivo) y pelea con el otro por las mismas claves y por la clave de cifrado.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ARRAY_A', 'ARRAY_A' );

use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Operations\ProviderKeys;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\EnvFile;
use BSC\Chat\Infrastructure\Security\Secrets;
use BSC\Chat\Module;

/** Conexión real con la forma mínima de wpdb. */
final class Adm20Db {
	public string $last_error = '';
	public string $options;
	public string $charset    = 'utf8mb4';
	public string $collate    = 'utf8mb4_unicode_ci';
	public function __construct( public mysqli $connection, public string $prefix ) {
		$this->options = $prefix . 'options';
	}
	public function suppress_errors( bool $value = true ): bool {
		return false;
	}
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		) ?? '';
	}
	public function query( string $sql ): int|bool {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r );
	}
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}
	/** @return list<string> */
	public function get_col( string $sql ): array {
		return array_column( $this->get_results( $sql ), 'id' );
	}
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}
	public function get_var( string $sql ): ?string {
		$row = $this->get_row( $sql );
		return null === $row ? null : (string) reset( $row );
	}
}
class_alias( Adm20Db::class, 'wpdb' );

function adm20_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'ADM20: ' . $message );
	}
}
function adm20_same( mixed $actual, mixed $expected, string $message ): void {
	adm20_check( $actual === $expected, $message . ' — esperado ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ', llegó ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) );
}
function adm20_mysqli( string $host_port, string $name, string $user, string $pass ): mysqli {
	preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host_port, $port );
	mysqli_report( MYSQLI_REPORT_OFF );
	$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
	if ( ! $connection instanceof mysqli ) {
		throw new RuntimeException( 'ADM20: sin conexión a la base desechable' );
	}
	return $connection;
}

// ------------------------------------------------------------------ Hijo de la prueba de concurrencia
if ( 'cli' === PHP_SAPI && '--child' === ( $argv[1] ?? '' ) ) {
	list( , , $label, $tmp, $prefix, $start, $rounds ) = $argv;
	define( 'ABSPATH', $tmp . '/root/wp/' );
	define( 'WP_CONTENT_DIR', $tmp . '/root/wp/wp-content' );
	require dirname( __DIR__, 2 ) . '/bootstrap.php';
	putenv( 'BSC_CHAT_ENCRYPTION_KEY' );
	putenv( 'BSC_CHAT_ENV_FILE' );
	$db    = new Adm20Db( adm20_mysqli( (string) getenv( 'BSC_CHAT_TEST_DB_HOST' ), (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ), (string) getenv( 'BSC_CHAT_TEST_DB_USER' ), (string) getenv( 'BSC_CHAT_TEST_DB_PASSWORD' ) ), $prefix );
	$work  = new UnitOfWork( $db );
	$audit = new AuditStore( $db, $work );
	$keys  = new ProviderKeys(
		static fn( string $id ): array => Secrets::status( $id ),
		static fn(): array => Secrets::location(),
		static fn( string $id, ?string $value, bool $create_only, ?Closure $before ): bool => Secrets::store( $id, $value, $create_only, $before, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ),
		static fn( int $actor, string $reason ) => $audit->append( new Change( 1, 'provider_key', 1, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), null, null, $actor, $reason ) )
	);
	while ( microtime( true ) < (float) $start ) {
		usleep( 500 );
	}
	$done = 0;
	for ( $i = 1; $i <= (int) $rounds; $i++ ) {
		$mine = 'A' === $label ? 'deepseek' : 'anthropic';
		$work->run( static fn() => $keys->save( 7, $mine, $label . '-own-' . $i . '-' . str_repeat( 'k', 12 ) ) );
		$work->run( static fn() => $keys->save( 7, 'openai', $label . '-shared-' . $i . '-' . str_repeat( 'k', 12 ) ) );
		$done += 2;
	}
	try {
		$work->run( static fn() => $keys->generate_encryption( 7 ) );
		echo 'generate=created', "\n";
	} catch ( OperationRejected $error ) {
		echo 'generate=', $error->reason, "\n";
	}
	echo 'saved=', $done, "\n";
	exit( 0 );
}

// ------------------------------------------------------------------ Raíz web simulada y archivo de entorno
$real_tmp = realpath( sys_get_temp_dir() );
if ( false === $real_tmp ) {
	fwrite( STDERR, "ADM20 requiere un directorio temporal.\n" );
	exit( 1 );
}
$tmp = str_replace( '\\', '/', $real_tmp ) . '/adm20-' . bin2hex( random_bytes( 5 ) );
foreach ( array( '/root/wp/wp-content', '/root/wp-evil', '/root/outside' ) as $dir ) {
	mkdir( $tmp . $dir, 0777, true );
}
define( 'ABSPATH', $tmp . '/root/wp/' );
define( 'WP_CONTENT_DIR', $tmp . '/root/wp/wp-content' );
$env_file = $tmp . '/root/bsc-chat.env';
$log_file = $tmp . '/php-errors.log';
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $log_file );

// ------------------------------------------------------------------ Doble de WordPress
$GLOBALS['hooks']   = array();
$GLOBALS['routes']  = array();
$GLOBALS['options'] = array();
$GLOBALS['user']    = 7;
$GLOBALS['seen']    = array();
$GLOBALS['multisite'] = false;
$GLOBALS['super']     = array( 7 );
$GLOBALS['used']    = array();
$GLOBALS['caps']    = array(
	7  => array( 'manage_options', 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_assign', 'bsc_chat_configure', 'bsc_chat_monitor' ),
	8  => array( 'bsc_chat_read' ),
	9  => array(),
	10 => array( 'bsc_chat_read', 'bsc_chat_configure' ),
	11 => array( 'manage_options' ),
);

function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['hooks'][ $hook ][] = array( $callback, $args );
	return true;
}
function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	return add_action( $hook, $callback, $priority, $args );
}
function adm20_do( string $hook, mixed ...$args ): void {
	foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $entry ) {
		call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
	}
}
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}
function wp_generate_uuid4(): string {
	$b = bin2hex( random_bytes( 16 ) );
	return substr( $b, 0, 8 ) . '-' . substr( $b, 8, 4 ) . '-4' . substr( $b, 13, 3 ) . '-a' . substr( $b, 17, 3 ) . '-' . substr( $b, 20, 12 );
}
function get_current_user_id(): int {
	return $GLOBALS['user'];
}
function wp_validate_auth_cookie( string $cookie, string $scheme ): int {
	return $GLOBALS['user'];
}
function wp_verify_nonce( string $nonce, string $action ): bool {
	return 'valid' === $nonce && 'wp_rest' === $action;
}
function wp_get_session_token(): string {
	return 'token';
}
final class WP_Session_Tokens {
	public static function get_instance( int $user ): self {
		return new self();
	}
	public function verify( string $token ): bool {
		return 'token' === $token;
	}
}
function user_can( int $user, string $capability ): bool {
	return in_array( $capability, $GLOBALS['caps'][ $user ] ?? array(), true );
}
function current_user_can( string $capability ): bool {
	return user_can( $GLOBALS['user'], $capability );
}
function get_users( array $args ): array {
	return array( (object) array( 'ID' => 7, 'display_name' => 'Ana' ) );
}
function is_multisite(): bool {
	return $GLOBALS['multisite'];
}
function is_super_admin( int $user = 0 ): bool {
	return in_array( $user, $GLOBALS['super'], true );
}
function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}
function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['routes'][ $args['methods'] . ' ' . $route ] = $args;
}
function add_submenu_page( string $parent, string $title, string $label, string $capability, string $slug, callable $callback ): string {
	return 'hook_' . $slug;
}
function get_current_screen(): object {
	return (object) array( 'id' => '' );
}
function get_stylesheet_directory_uri(): string {
	return 'https://theme.test';
}
function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), string $version = '' ): void {}
function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), string $version = '', bool $footer = false ): void {}
function as_enqueue_async_action( string $hook, array $args = array(), string $group = '', bool $unique = false ): int {
	return 1;
}
function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {}
function get_option( string $name, mixed $default = false ): mixed {
	return $GLOBALS['options'][ $name ] ?? $default;
}
function update_option( string $name, mixed $value ): bool {
	$GLOBALS['options'][ $name ] = $value;
	return true;
}
function delete_option( string $name ): bool {
	unset( $GLOBALS['options'][ $name ] );
	return true;
}
function as_has_scheduled_action( string $hook, ?array $args = null, string $group = '' ): bool {
	return false;
}
function as_schedule_recurring_action( int $when, int $interval, string $hook, array $args = array(), string $group = '' ): int {
	return 1;
}
/** Ninguna prueba puede salir a la red. */
function wp_remote_post(): never {
	throw new RuntimeException( 'network_forbidden' );
}
function wp_remote_request(): never {
	throw new RuntimeException( 'network_forbidden' );
}
final class WooCommerce {}
final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
}
final class WP_REST_Response {
	public function __construct( public mixed $data, public int $status, public array $headers = array() ) {}
}
final class WP_REST_Request {
	public function __construct( private string $method, private string $route, private array $params, private array $body, private array $query, private string $nonce, private string $key ) {}
	public function get_method(): string {
		return $this->method;
	}
	public function get_header( string $name ): string {
		return match ( strtolower( $name ) ) {
			'x-wp-nonce' => $this->nonce,
			'idempotency-key' => $this->key,
			'content-type' => 'application/json',
			default => '',
		};
	}
	public function get_url_params(): array {
		return $this->params;
	}
	public function get_body(): string {
		return 'GET' === $this->method ? '' : (string) json_encode( $this->body );
	}
	public function get_query_params(): array {
		return $this->query;
	}
	public function get_route(): string {
		return $this->route;
	}
}

/**
 * Llama a la ruta registrada y devuelve la respuesta o el error de WordPress. Todo lo que sale se anota para buscar claves.
 *
 * @param string|null $key Clave de idempotencia. Nulo genera una; cadena vacía no manda ninguna.
 */
function adm20_call( string $method, string $path, array $body = array(), array $params = array(), int $user = 7, string $nonce = 'valid', ?string $key = null ): WP_REST_Response|WP_Error {
	$GLOBALS['user'] = $user;
	$binding         = null;
	foreach ( $GLOBALS['routes'] as $route_key => $args ) {
		$shape = preg_replace( '/\(\?P<([a-z_]+)>[^)]*\)/', '{$1}', $route_key );
		if ( $method . ' ' . $path === $shape ) {
			$binding = $args;
			break;
		}
	}
	adm20_check( null !== $binding, 'ruta no registrada ' . $method . ' ' . $path );
	$route = $path;
	foreach ( $params as $name => $value ) {
		$route = str_replace( '{' . $name . '}', (string) $value, $route );
	}
	$request  = new WP_REST_Request( $method, '/bsc-chat/v1' . $route, array_map( 'strval', $params ), $body, array(), $nonce, $key ?? wp_generate_uuid4() );
	$allowed  = $binding['permission_callback']( $request );
	$response = true === $allowed ? $binding['callback']( $request ) : $allowed;
	// Lo que vuelve al navegador, completo, para buscar en él cualquier valor guardado.
	$GLOBALS['seen'][] = json_encode( $response instanceof WP_Error ? array( $response->code, $response->message, $response->data ) : array( $response->status, $response->data, $response->headers ), JSON_UNESCAPED_UNICODE );
	return $response;
}
function adm20_ok( WP_REST_Response|WP_Error $response, int $status = 200 ): array {
	adm20_check( $response instanceof WP_REST_Response && $status === $response->status, 'respuesta esperada ' . $status . ' y llegó ' . ( $response instanceof WP_Error ? $response->code . '/' . ( $response->data['status'] ?? '?' ) : (string) $response->status ) );
	return is_array( $response->data ) ? $response->data : array();
}
function adm20_error( WP_REST_Response|WP_Error $response, string $code, int $status, string $label = '' ): void {
	adm20_check( $response instanceof WP_Error && 'bsc_chat_' . $code === $response->code && $status === ( $response->data['status'] ?? 0 ), $label . ' error esperado ' . $code . '/' . $status . ' y llegó ' . ( $response instanceof WP_Error ? $response->code . '/' . ( $response->data['status'] ?? '?' ) : 'éxito' ) );
}
/** Una clave de ensayo nueva: se anota para buscarla después en todas partes. */
function adm20_key( string $label = 'k' ): string {
	$value             = 'sk-adm20-' . $label . '-' . bin2hex( random_bytes( 8 ) );
	$GLOBALS['used'][] = $value;
	return $value;
}
/** Estado de un proveedor en la respuesta de estado. */
function adm20_provider( array $status, string $id ): array {
	foreach ( $status['providers'] as $row ) {
		if ( $id === $row['id'] ) {
			return $row;
		}
	}
	throw new RuntimeException( 'ADM20: proveedor ausente ' . $id );
}
/** Simula una petición nueva: olvida lo que Secrets recordó. */
function adm20_request(): void {
	Secrets::reset();
}
function adm20_count( string $table, string $where = '1=1' ): int {
	$db = $GLOBALS['wpdb'];
	return (int) $db->get_var( "SELECT COUNT(*) FROM `{$db->prefix}bsc_chat_{$table}` WHERE {$where}" );
}
/** Vacía las tablas del prefijo, borra el archivo de entorno y deja el entorno como estaba. */
function adm20_reset(): void {
	global $env_file, $tmp;
	$db     = $GLOBALS['wpdb'];
	$tables = $db->get_results( "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$db->prefix}bsc_chat_'))='{$db->prefix}bsc_chat_'" );
	foreach ( $tables as $table ) {
		$db->query( 'DELETE FROM `' . $table['name'] . '`' );
	}
	foreach ( array( '', '.lock' ) as $suffix ) {
		if ( is_file( $env_file . $suffix ) ) {
			@chmod( $env_file . $suffix, 0600 );
			unlink( $env_file . $suffix );
		}
	}
	foreach ( array( $tmp . '/root', $tmp . '/root/wp-evil' ) as $folder ) {
		foreach ( scandir( $folder ) ?: array() as $leftover ) {
			if ( str_ends_with( $leftover, '.tmp' ) ) {
				unlink( $folder . '/' . $leftover );
			}
		}
	}
	foreach ( array( 'BSC_CHAT_ENV_FILE', 'BSC_CHAT_DEEPSEEK_KEY', 'BSC_CHAT_OPENAI_KEY', 'BSC_CHAT_ANTHROPIC_KEY', 'BSC_CHAT_GEMINI_KEY', 'BSC_CHAT_TRANSCRIBER_KEY' ) as $variable ) {
		putenv( $variable );
	}
	putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . $GLOBALS['master_b64'] );
	unset( $_SERVER['DOCUMENT_ROOT'], $GLOBALS['options']['bsc_chat_key_witness'] );
	$GLOBALS['multisite'] = false;
	$GLOBALS['super']     = array( 7 );
	foreach ( array( '/root/elsewhere' ) as $extra ) {
		if ( is_dir( $tmp . $extra ) ) {
			foreach ( scandir( $tmp . $extra ) ?: array() as $leftover ) {
				if ( ! in_array( $leftover, array( '.', '..' ), true ) ) {
					unlink( $tmp . $extra . '/' . $leftover );
				}
			}
			rmdir( $tmp . $extra );
		}
	}
	if ( is_dir( $env_file ) ) {
		rmdir( $env_file );
	}
	Module::override( 'clock', null );
	Secrets::reset();
}
/** Contenido del archivo de entorno o cadena vacía. */
function adm20_content(): string {
	global $env_file;
	return is_file( $env_file ) ? (string) file_get_contents( $env_file ) : '';
}
function adm20_audit_reasons(): array {
	$db = $GLOBALS['wpdb'];
	return array_column( $db->get_results( "SELECT reason FROM `{$db->prefix}bsc_chat_changes` WHERE entity='provider_key' ORDER BY change_id" ), 'reason' );
}
/** Reinicia el módulo con el entorno actual y recoge las rutas. */
function adm20_boot(): void {
	putenv( 'BSC_CHAT_ENABLED=1' );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	adm20_do( 'after_setup_theme' );
	$GLOBALS['routes'] = array();
	adm20_do( 'rest_api_init' );
}

// ------------------------------------------------------------------ Base desechable
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "ADM20 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
$connection = adm20_mysqli( $host, $name, $user, $pass );
$prefix     = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$exit       = 0;
foreach ( array( 'BSC_CHAT_ENABLED', 'BSC_CHAT_SIMULATE', 'BSC_CHAT_SUPERVISE', 'BSC_CHAT_DEEPSEEK_ENABLED', 'BSC_CHAT_META_ENABLED', 'BSC_CHAT_WHATSAPP_ACCOUNT', 'BSC_CHAT_INSTAGRAM_ACCOUNT', 'BSC_CHAT_ENV_FILE' ) as $variable ) {
	putenv( $variable );
}
$master                = random_bytes( 48 );
$GLOBALS['master_b64'] = base64_encode( $master );
putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . $GLOBALS['master_b64'] );
$skipped = array();

try {
	adm20_check( true === $connection->query( "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" ), 'options' );
	$db              = new Adm20Db( $connection, $prefix );
	$GLOBALS['wpdb'] = $db;
	require dirname( __DIR__, 2 ) . '/index.php';
	Module::install();
	adm20_check( ( new Schema( $db ) )->ready(), 'esquema listo' );
	adm20_boot();
	adm20_same( Module::mode(), 'simulation', 'modo simulación' );
	adm20_same( null, Secrets::get( 'deepseek' ), 'sin archivo ni variable no hay clave' );

	$scenarios = array(
		'guardar_y_leer'          => static function () use ( $env_file, $tmp ): void {
			$value  = adm20_key( 'deepseek' );
			$status = adm20_ok( adm20_call( 'GET', '/providers' ) );
			adm20_same( adm20_provider( $status, 'deepseek' )['configured'], false, 'sin clave al empezar' );
			adm20_same( adm20_provider( $status, 'deepseek' )['source'], 'none', 'origen ninguno' );
			adm20_same( $status['file']['writable'], true, 'el archivo por omisión se puede escribir' );
			adm20_same( $status['file']['reason'], null, 'sin motivo de rechazo' );
			adm20_same( array_column( $status['providers'], 'id' ), array( 'deepseek', 'openai', 'anthropic', 'gemini', 'transcriber', 'meta_token', 'meta_app', 'meta_verify', 'meta_ig_token', 'meta_ig_app', 'meta_ig_verify' ), 'la lista cerrada y su orden' );
			adm20_same( adm20_provider( $status, 'deepseek' )['name'], 'BSC_CHAT_DEEPSEEK_KEY', 'nombre de la variable' );
			adm20_same( adm20_provider( $status, 'openai' )['connected'], false, 'OpenAI aún no tiene adaptador' );
			adm20_same( adm20_provider( $status, 'deepseek' )['connected'], true, 'DeepSeek sí tiene adaptador' );
			adm20_same( array( $status['encryption']['configured'], $status['encryption']['source'] ), array( true, 'env' ), 'la clave de cifrado también se informa' );
			adm20_same( $status['encryption']['can_generate'], false, 'con la clave del servidor no se ofrece generar' );

			$saved = adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'deepseek' ) ) );
			$row   = adm20_provider( $saved, 'deepseek' );
			adm20_same( array( $row['configured'], $row['source'], $row['last4'], $row['writable'] ), array( true, 'file', substr( $value, -4 ), true ), 'estado tras guardar' );
			adm20_check( is_string( $row['updated_at'] ) && 1 === preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $row['updated_at'] ), 'fecha de actualización UTC' );
			adm20_check( ! str_contains( json_encode( $saved ), $value ), 'la respuesta no contiene la clave' );

			// Petición siguiente: la clave sale del archivo, que está fuera de la raíz web y con permisos 0600.
			adm20_request();
			adm20_same( Secrets::get( 'deepseek' ), $value, 'Secrets::get la lee en la petición siguiente' );
			adm20_same( 'BSC_CHAT_DEEPSEEK_KEY=' . $value, explode( "\n", adm20_content() )[1] ?? '', 'formato NOMBRE=valor' );
			$real = realpath( $env_file );
			adm20_check( false !== $real && ! str_starts_with( str_replace( '\\', '/', $real ), $tmp . '/root/wp/' ), 'el archivo queda fuera de la raíz web' );
			if ( '/' === DIRECTORY_SEPARATOR ) {
				adm20_same( substr( sprintf( '%o', fileperms( $env_file ) ), -4 ), '0600', 'permisos 0600' );
			}
			adm20_check( ! str_contains( (string) json_encode( adm20_ok( adm20_call( 'GET', '/providers' ) ) ), $value ), 'el estado nunca devuelve la clave' );
			// Guardar la misma clave otra vez no cambia nada ni deja otra auditoría.
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'deepseek' ) ) );
			adm20_same( adm20_audit_reasons(), array( 'set.deepseek' ), 'una sola auditoría por un cambio real' );
			// Reemplazar conserva las demás y cambia la fecha.
			$other = adm20_key( 'openai' );
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $other ), array( 'provider' => 'openai' ) ) );
			$again = adm20_key( 'deepseek2' );
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $again ), array( 'provider' => 'deepseek' ) ) );
			adm20_request();
			adm20_same( array( Secrets::get( 'deepseek' ), Secrets::get( 'openai' ) ), array( $again, $other ), 'reemplazar una clave conserva las demás' );
			adm20_same( adm20_audit_reasons(), array( 'set.deepseek', 'set.openai', 'set.deepseek' ), 'cada cambio queda auditado' );
		},
		'parseo_una_vez'          => static function () use ( $env_file ): void {
			$value = adm20_key( 'cache' );
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'transcriber' ) ) );
			adm20_same( Secrets::get( 'transcriber' ), $value, 'tras escribir, el proceso largo ve la clave nueva sin reiniciar la caché' );
			adm20_request();
			adm20_same( Secrets::get( 'transcriber' ), $value, 'primera lectura' );
			$changed = adm20_key( 'cache2' );
			file_put_contents( $env_file, "BSC_CHAT_TRANSCRIBER_KEY={$changed}\n" );
			adm20_same( Secrets::get( 'transcriber' ), $changed, 'un proceso largo ve el cambio de otro proceso sin reiniciar: la caché se invalida por fecha y tamaño' );
			adm20_request();
			adm20_same( Secrets::get( 'transcriber' ), $changed, 'la petición siguiente lee el archivo nuevo' );
		},
		'prioridad'               => static function () use ( $env_file ): void {
			$file   = adm20_key( 'file' );
			$server = adm20_key( 'server' );
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $file ), array( 'provider' => 'deepseek' ) ) );
			putenv( 'BSC_CHAT_DEEPSEEK_KEY=' . $server );
			adm20_request();
			adm20_same( Secrets::get( 'deepseek' ), $server, 'la variable del servidor gana al archivo' );
			$row = adm20_provider( adm20_ok( adm20_call( 'GET', '/providers' ) ), 'deepseek' );
			adm20_same( array( $row['source'], $row['writable'], $row['configured'], $row['last4'] ), array( 'env', false, true, substr( $server, -4 ) ), 'se muestra como solo lectura' );
			adm20_check( null === $row['updated_at'], 'una variable no tiene fecha de archivo' );
			$before = adm20_content();
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'x' ) ), array( 'provider' => 'deepseek' ) ), 'conflict', 409, 'guardar sobre una variable' );
			adm20_error( adm20_call( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'deepseek' ) ), 'conflict', 409, 'borrar una variable' );
			adm20_same( adm20_content(), $before, 'el archivo no cambió' );
			putenv( 'BSC_CHAT_DEEPSEEK_KEY=   ' );
			adm20_request();
			adm20_same( Secrets::get( 'deepseek' ), $file, 'una variable en blanco no cuenta: vuelve el archivo' );

			// Constante de PHP (wp-config): entre la variable y el archivo.
			$constant = 'const-adm20-' . bin2hex( random_bytes( 6 ) );
			$GLOBALS['used'][] = $constant;
			if ( ! defined( 'BSC_CHAT_GEMINI_KEY' ) ) {
				define( 'BSC_CHAT_GEMINI_KEY', $constant );
			}
			$known = (string) constant( 'BSC_CHAT_GEMINI_KEY' );
			file_put_contents( $env_file, adm20_content() . "BSC_CHAT_GEMINI_KEY=" . adm20_key( 'gfile' ) . "\n" );
			adm20_request();
			adm20_same( Secrets::get( 'gemini' ), $known, 'la constante gana al archivo' );
			$g = adm20_provider( adm20_ok( adm20_call( 'GET', '/providers' ) ), 'gemini' );
			adm20_same( array( $g['source'], $g['writable'] ), array( 'constant', false ), 'la constante es solo lectura' );
			putenv( 'BSC_CHAT_GEMINI_KEY=' . adm20_key( 'genv' ) );
			adm20_request();
			adm20_check( Secrets::get( 'gemini' ) !== $known && 'env' === Secrets::status( 'gemini' )['source'], 'la variable gana a la constante' );
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'x' ) ), array( 'provider' => 'gemini' ) ), 'conflict', 409, 'guardar sobre una constante' );
		},
		'nombres_fuera_de_la_lista' => static function () use ( $env_file ): void {
			$before = adm20_audit_reasons();
			foreach ( array( 'not_real', 'encryption', 'whatsapp_account', 'path' ) as $provider ) {
				adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'x' ) ), array( 'provider' => $provider ) ), 'invalid_request', 400, 'proveedor ' . $provider );
			}
			foreach ( array( 'DEEPSEEK', 'deep-seek', '../etc', 'ab', str_repeat( 'a', 21 ) ) as $provider ) {
				adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'x' ) ), array( 'provider' => $provider ) ), 'invalid_request', 400, 'marcador ' . $provider );
			}
			adm20_check( ! is_file( $env_file ), 'nada se escribió' );
			adm20_same( adm20_audit_reasons(), $before, 'nada se auditó' );
			// El archivo escrito a mano: solo cuentan los nombres de la lista y las líneas bien formadas.
			$good = adm20_key( 'good' );
			file_put_contents(
				$env_file,
				implode(
					"\n",
					array(
						'# comentario',
						'PATH=/usr/evil',
						'BSC_CHAT_DEEPSEEK_KEY = con-espacios-alrededor',
						'bsc_chat_deepseek_key=en-minuscula-no-vale',
						'BSC_CHAT_OPENAI_KEY=corta',
						'BSC_CHAT_ANTHROPIC_KEY="entre-comillas-12345"',
						'BSC_CHAT_META_APP_SECRET=' . $good,
						'BSC_CHAT_SOMETHING_ELSE=desconocida-12345678',
						'basura sin igual',
						'',
					)
				)
			);
			adm20_request();
			adm20_same( Secrets::get( 'meta_app' ), $good, 'la línea válida se lee' );
			foreach ( array( 'deepseek', 'openai', 'anthropic', 'PATH', 'something_else' ) as $id ) {
				adm20_same( Secrets::get( $id ), null, 'se ignora ' . $id );
			}
			adm20_same( getenv( 'PATH' ) === Secrets::get( 'PATH' ), false, 'un identificador arbitrario no lee variables' );
		},
		'valores_no_validos'      => static function () use ( $env_file ): void {
			$cases = array(
				'salto de línea'   => "abcdefgh\nBSC_CHAT_OPENAI_KEY=inyectada-12345",
				'retorno'          => "abcdefgh\rBSC_CHAT_OPENAI_KEY=inyectada-12345",
				'nulo'             => "abcdefgh\0ijkl",
				'tabulador'        => "abcd\tefgh",
				'espacio'          => 'abcd efgh',
				'espacio al final' => 'abcdefgh ',
				'comilla doble'    => 'abcd"efgh',
				'comilla simple'   => "abcd'efgh",
				'acento grave'     => 'abcd`efgh',
				'barra invertida'  => 'abcd\\efgh',
				'no ASCII'         => 'clave-con-ñandú',
				'muy corta'        => 'abcdefg',
				'vacía'            => '',
				'muy larga'        => str_repeat( 'a', 513 ),
			);
			foreach ( $cases as $label => $value ) {
				adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'openai' ) ), 'invalid_request', 400, $label );
			}
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => 12345678 ), array( 'provider' => 'openai' ) ), 'invalid_request', 400, 'número' );
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'x' ), 'extra' => 1 ), array( 'provider' => 'openai' ) ), 'invalid_request', 400, 'campo extra' );
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array(), array( 'provider' => 'openai' ) ), 'invalid_request', 400, 'sin valor' );
			adm20_check( ! is_file( $env_file ), 'ninguna escribió el archivo' );
			adm20_same( adm20_count( 'changes', "entity='provider_key'" ), 0, 'ninguna se auditó' );
			// Límites válidos: 8 y 512 caracteres, con = y símbolos permitidos.
			foreach ( array( 'abcdefg=', str_repeat( 'a', 512 ), 'A+b/c=d_e-f.g|h$1' ) as $edge ) {
				adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $edge ), array( 'provider' => 'openai' ) ) );
				adm20_request();
				adm20_same( Secrets::get( 'openai' ), $edge, 'valor límite aceptado y leído igual' );
			}
			$lines = array_values( array_filter( explode( "\n", adm20_content() ), static fn( string $l ): bool => '' !== $l && '#' !== $l[0] ) );
			adm20_same( count( $lines ), 1, 'una sola línea de clave, sin inyección' );
		},
		'ruta_dentro_de_la_raiz'  => static function () use ( $tmp, $env_file ): void {
			$root    = $tmp . '/root/wp';
			$content = $tmp . '/root/wp/wp-content';
			$bad     = array(
				'en ABSPATH'                  => $root . '/inside.env',
				'en wp-content'               => $content . '/inside.env',
				'con ..'                      => $content . '/../../wp/sub/../inside.env',
				'directorio de la raíz'       => $root . '/wp-content/plugins/../inside.env',
				'relativa'                    => 'bsc-chat.env',
				'nombre inválido'             => $tmp . '/root/espacio malo.env',
			);
			$value = adm20_key( 'raiz' );
			foreach ( $bad as $label => $path ) {
				putenv( 'BSC_CHAT_ENV_FILE=' . $path );
				adm20_request();
				$status = adm20_ok( adm20_call( 'GET', '/providers' ) );
				adm20_same( $status['file']['writable'], false, 'no escribible: ' . $label );
				adm20_check( in_array( $status['file']['reason'], array( 'inside_web_root', 'invalid_path' ), true ), 'motivo de rechazo: ' . $label . ' → ' . json_encode( $status['file']['reason'] ) );
				adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'deepseek' ) ), 'unavailable', 503, $label );
			}
			adm20_check( ! file_exists( $root . '/inside.env' ) && ! file_exists( $content . '/inside.env' ) && ! file_exists( $root . '/sub' ), 'nada se escribió dentro de la raíz' );
			// Un archivo ya existente dentro de la raíz tampoco se lee.
			file_put_contents( $root . '/inside.env', 'BSC_CHAT_DEEPSEEK_KEY=' . $value . "\n" );
			putenv( 'BSC_CHAT_ENV_FILE=' . $root . '/inside.env' );
			adm20_request();
			adm20_same( Secrets::get( 'deepseek' ), null, 'un archivo dentro de la raíz no se lee' );
			unlink( $root . '/inside.env' );
			// Un hermano con el mismo prefijo de texto NO es la raíz.
			putenv( 'BSC_CHAT_ENV_FILE=' . $tmp . '/root/wp-evil/bsc-chat.env' );
			adm20_request();
			adm20_same( adm20_ok( adm20_call( 'GET', '/providers' ) )['file']['writable'], true, 'wp-evil no es wp' );
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'deepseek' ) ) );
			adm20_check( is_file( $tmp . '/root/wp-evil/bsc-chat.env' ), 'se escribió en el hermano' );
			unlink( $tmp . '/root/wp-evil/bsc-chat.env' );
			@unlink( $tmp . '/root/wp-evil/bsc-chat.env.lock' );
			// Un enlace simbólico hacia la raíz se resuelve con realpath.
			$link = $tmp . '/root/outside/enlace';
			$made = @symlink( $content, $link );
			if ( ! $made && '\\' === DIRECTORY_SEPARATOR ) {
				// Sin privilegio para enlaces simbólicos, una unión de directorios (junction) resuelve igual con realpath.
				$output = array();
				$code   = 1;
				exec( 'mklink /J "' . str_replace( '/', '\\', $link ) . '" "' . str_replace( '/', '\\', $content ) . '" 2>&1', $output, $code );
				$made = 0 === $code && is_dir( $link );
			}
			if ( $made ) {
				putenv( 'BSC_CHAT_ENV_FILE=' . $link . '/inside.env' );
				adm20_request();
				adm20_same( adm20_ok( adm20_call( 'GET', '/providers' ) )['file']['writable'], false, 'el enlace a la raíz se rechaza' );
				adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'deepseek' ) ), 'unavailable', 503, 'enlace' );
				adm20_check( ! file_exists( $content . '/inside.env' ), 'nada se escribió a través del enlace' );
				@unlink( $link ) || @rmdir( $link );
			} else {
				$GLOBALS['skipped'][] = 'enlace simbólico: este sistema no permite crear enlaces simbólicos ni uniones de directorio';
			}
			adm20_check( ! is_file( $env_file ), 'el archivo por omisión no se creó' );
		},
		'archivo_no_escribible'   => static function () use ( $tmp, $env_file ): void {
			$value = adm20_key( 'ro' );
			// Directorio inexistente.
			$missing = $tmp . '/root/no-existe/bsc-chat.env';
			putenv( 'BSC_CHAT_ENV_FILE=' . $missing );
			adm20_request();
			$status = adm20_ok( adm20_call( 'GET', '/providers' ) );
			adm20_same( array( $status['file']['writable'], $status['file']['reason'], $status['file']['path'] ), array( false, 'directory_missing', $missing ), 'directorio ausente' );
			adm20_same( adm20_provider( $status, 'deepseek' )['writable'], false, 'ningún proveedor se puede guardar' );
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'deepseek' ) ), 'unavailable', 503, 'directorio ausente' );
			adm20_error( adm20_call( 'POST', '/providers/encryption/generate', array( 'confirm' => true ) ), 'conflict', 409, 'generar con la clave del servidor' );
			adm20_check( ! file_exists( dirname( $missing ) ), 'no se creó el directorio' );
			adm20_same( adm20_audit_reasons(), array(), 'sin auditoría de lo que no se hizo' );
			// Archivo de solo lectura.
			putenv( 'BSC_CHAT_ENV_FILE' );
			file_put_contents( $env_file, "BSC_CHAT_OPENAI_KEY=" . adm20_key( 'present' ) . "\n" );
			chmod( $env_file, 0444 );
			clearstatcache();
			if ( is_writable( $env_file ) ) {
				$GLOBALS['skipped'][] = 'archivo de solo lectura: el proceso lo puede escribir igual (superusuario)';
			} else {
				adm20_request();
				$before = file_get_contents( $env_file );
				$status = adm20_ok( adm20_call( 'GET', '/providers' ) );
				adm20_same( array( $status['file']['writable'], $status['file']['reason'] ), array( false, 'not_writable' ), 'archivo de solo lectura' );
				adm20_same( adm20_provider( $status, 'openai' )['configured'], true, 'la clave del archivo de solo lectura se sigue leyendo' );
				adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'deepseek' ) ), 'unavailable', 503, 'solo lectura' );
				adm20_error( adm20_call( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'openai' ) ), 'unavailable', 503, 'borrar en solo lectura' );
				adm20_same( file_get_contents( $env_file ), $before, 'el archivo quedó intacto' );
			}
			chmod( $env_file, 0600 );
			adm20_same( adm20_audit_reasons(), array(), 'tampoco se auditó' );
		},
		'borrar'                  => static function () use ( $env_file ): void {
			$a = adm20_key( 'a' );
			$b = adm20_key( 'b' );
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $a ), array( 'provider' => 'anthropic' ) ) );
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $b ), array( 'provider' => 'transcriber' ) ) );
			$after = adm20_ok( adm20_call( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'anthropic' ) ) );
			adm20_same( array( adm20_provider( $after, 'anthropic' )['configured'], adm20_provider( $after, 'anthropic' )['source'], adm20_provider( $after, 'anthropic' )['last4'] ), array( false, 'none', null ), 'borrada' );
			adm20_request();
			adm20_same( array( Secrets::get( 'anthropic' ), Secrets::get( 'transcriber' ) ), array( null, $b ), 'solo se borra la pedida' );
			adm20_check( ! str_contains( adm20_content(), 'ANTHROPIC' ), 'la línea y su fecha desaparecen del archivo' );
			// Borrar otra vez no hace nada ni deja auditoría.
			adm20_ok( adm20_call( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'anthropic' ) ) );
			adm20_same( adm20_audit_reasons(), array( 'set.anthropic', 'set.transcriber', 'delete.anthropic' ), 'una sola auditoría de borrado' );
			// Sin confirmación no se borra.
			adm20_error( adm20_call( 'DELETE', '/providers/{provider}', array( 'confirm' => false ), array( 'provider' => 'transcriber' ) ), 'invalid_request', 400, 'sin confirmar' );
			adm20_error( adm20_call( 'DELETE', '/providers/{provider}', array(), array( 'provider' => 'transcriber' ) ), 'invalid_request', 400, 'sin cuerpo' );
			adm20_error( adm20_call( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'encryption' ) ), 'invalid_request', 400, 'la clave de cifrado no se borra' );
			adm20_same( Secrets::get( 'transcriber' ), $b, 'sigue ahí' );
			// Al borrar la última clave el archivo queda válido y vacío de claves.
			adm20_ok( adm20_call( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'transcriber' ) ) );
			adm20_same( preg_match( '/^[A-Z]/m', adm20_content() ), 0, 'sin ninguna línea de clave' );
		},
		'clave_de_cifrado'        => static function () use ( $env_file ): void {
			// Con la clave en el servidor: solo lectura, no se ofrece generar y no se puede reemplazar.
			$status = adm20_ok( adm20_call( 'GET', '/providers' ) );
			adm20_same( array( $status['encryption']['configured'], $status['encryption']['source'], $status['encryption']['can_generate'], $status['encryption']['usable'] ), array( true, 'env', false, true ), 'clave presente en el servidor' );
			adm20_check( ! array_key_exists( 'last4', $status['encryption'] ), 'de la clave de cifrado no se muestra ni el final' );
			adm20_error( adm20_call( 'POST', '/providers/encryption/generate', array( 'confirm' => true ) ), 'conflict', 409, 'ya existe' );
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'x' ) ), array( 'provider' => 'encryption' ) ), 'invalid_request', 400, 'no se edita' );
			adm20_check( ! is_file( $env_file ), 'no se escribió nada' );

			// Instalación nueva: sin testigo de una clave anterior ni datos cifrados.
			unset( $GLOBALS['options']['bsc_chat_key_witness'] );
			// Sin la clave el módulo conserva solo estas rutas: no puede proteger los recibos de comandos con una clave que no tiene.
			putenv( 'BSC_CHAT_ENCRYPTION_KEY' );
			adm20_request();
			adm20_boot();
			adm20_check( isset( $GLOBALS['routes']['GET /providers'] ) && isset( $GLOBALS['routes']['POST /providers/encryption/generate'] ), 'sin clave de cifrado se registran las rutas de proveedores' );
			adm20_check( ! isset( $GLOBALS['routes']['GET /threads'] ), 'y ninguna otra' );
			$status = adm20_ok( adm20_call( 'GET', '/providers' ) );
			adm20_same( array( $status['encryption']['configured'], $status['encryption']['source'], $status['encryption']['can_generate'] ), array( false, 'none', true ), 'se ofrece generar' );
			adm20_error( adm20_call( 'POST', '/providers/encryption/generate', array( 'confirm' => false ) ), 'invalid_request', 400, 'sin confirmar' );
			adm20_error( adm20_call( 'POST', '/providers/encryption/generate', array() ), 'invalid_request', 400, 'sin cuerpo' );
			adm20_check( ! is_file( $env_file ), 'sin confirmar no se generó' );
			$generated = adm20_ok( adm20_call( 'POST', '/providers/encryption/generate', array( 'confirm' => true ) ) );
			adm20_same( array( $generated['encryption']['configured'], $generated['encryption']['source'], $generated['encryption']['can_generate'], $generated['encryption']['usable'] ), array( true, 'file', false, true ), 'generada' );
			adm20_request();
			$key = Secrets::get( 'encryption' );
			adm20_check( null !== $key, 'Secrets la lee en la petición siguiente' );
			$GLOBALS['used'][] = (string) $key;
			adm20_same( strlen( (string) base64_decode( (string) $key, true ) ), 32, 'son 32 bytes en base64' );
			adm20_check( ! str_contains( json_encode( $generated ), (string) $key ), 'la respuesta no la trae' );
			adm20_same( $GLOBALS['options']['bsc_chat_key_witness'] ?? null, hash_hmac( 'sha256', 'bsc-chat/key-witness/v1', (string) $key ), 'al generar queda el testigo, nunca la clave' );
			if ( '/' === DIRECTORY_SEPARATOR ) {
				adm20_same( substr( sprintf( '%o', fileperms( $env_file ) ), -4 ), '0600', 'permisos 0600' );
			}

			// Una sola vez: la segunda no la reemplaza.
			$content = adm20_content();
			adm20_error( adm20_call( 'POST', '/providers/encryption/generate', array( 'confirm' => true ) ), 'conflict', 409, 'segunda vez' );
			adm20_same( adm20_content(), $content, 'el archivo no cambió' );
			// Con la clave generada el módulo vuelve a tener todas sus rutas.
			adm20_boot();
			adm20_check( isset( $GLOBALS['routes']['GET /threads'] ), 'con la clave del archivo vuelven todas las rutas' );
			adm20_error( adm20_call( 'POST', '/providers/encryption/generate', array( 'confirm' => true ) ), 'conflict', 409, 'ya existe en el archivo' );
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'x' ) ), array( 'provider' => 'encryption' ) ), 'invalid_request', 400, 'tampoco se reemplaza' );
			adm20_same( adm20_audit_reasons(), array( 'generate.encryption' ), 'una sola auditoría' );
			// Una clave de cifrado inválida ya presente no se toca: se informa como inutilizable.
			file_put_contents( $env_file, "BSC_CHAT_ENCRYPTION_KEY=corta-corta\n" );
			adm20_request();
			$bad = adm20_ok( adm20_call( 'GET', '/providers' ) )['encryption'];
			adm20_same( array( $bad['configured'], $bad['usable'], $bad['can_generate'] ), array( true, false, false ), 'presente pero inutilizable' );
		},
		'sin_permiso'             => static function () use ( $env_file ): void {
			$value  = adm20_key( 'perm' );
			$before = adm20_audit_reasons();
			$calls  = array(
				array( 'GET', '/providers', array(), array() ),
				array( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'deepseek' ) ),
				array( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'deepseek' ) ),
				array( 'POST', '/providers/encryption/generate', array( 'confirm' => true ), array() ),
			);
			foreach ( $calls as $call ) {
				foreach ( array( 8 => 'solo lectura', 9 => 'sin permisos', 10 => 'configura pero no es administradora', 11 => 'administradora sin permisos del chat' ) as $user => $label ) {
					adm20_error( adm20_call( $call[0], $call[1], $call[2], $call[3], $user ), 'forbidden', 403, $call[0] . ' ' . $label );
				}
				adm20_error( adm20_call( $call[0], $call[1], $call[2], $call[3], 7, 'falso' ), 'unauthenticated', 401, $call[0] . ' nonce falso' );
				adm20_error( adm20_call( $call[0], $call[1], $call[2], $call[3], 7, '' ), 'unauthenticated', 401, $call[0] . ' sin nonce' );
			}
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'deepseek' ), 7, 'valid', '' ), 'invalid_request', 400, 'sin clave de idempotencia' );
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'deepseek' ), 7, 'valid', 'no-es-uuid' ), 'invalid_request', 400, 'clave de idempotencia inválida' );
			adm20_check( ! is_file( $env_file ), 'sin permiso no se escribió nada' );
			adm20_same( adm20_audit_reasons(), $before, 'ni se auditó' );
			// Permiso retirado a mitad de sesión: el mismo actor deja de poder.
			$GLOBALS['caps'][7] = array_values( array_diff( $GLOBALS['caps'][7], array( 'manage_options' ) ) );
			try {
				adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'deepseek' ) ), 'forbidden', 403, 'permiso retirado' );
			} finally {
				$GLOBALS['caps'][7][] = 'manage_options';
			}
			adm20_check( ! is_file( $env_file ), 'con el permiso retirado no se escribió nada' );
		},
		'idempotencia'            => static function (): void {
			$value = adm20_key( 'idem' );
			$key   = wp_generate_uuid4();
			$first = adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'openai' ), 7, 'valid', $key ) );
			// Entre la primera y la repetición alguien reemplaza la clave: repetir con la misma clave NO la pisa.
			$newer = adm20_key( 'idem2' );
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $newer ), array( 'provider' => 'openai' ) ) );
			$replay = adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'openai' ), 7, 'valid', $key ) );
			adm20_same( $replay, $first, 'la repetición devuelve el mismo resultado guardado' );
			adm20_request();
			adm20_same( Secrets::get( 'openai' ), $newer, 'la repetición no volvió a escribir' );
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'otra' ) ), array( 'provider' => 'openai' ), 7, 'valid', $key ), 'conflict', 409, 'misma clave con otro valor' );
			adm20_same( adm20_audit_reasons(), array( 'set.openai', 'set.openai' ), 'la repetición no audita otra vez' );
		},
		'sin_valor_en_ninguna_parte' => static function () use ( $tmp, $env_file ): void {
			$value = adm20_key( 'leak' );
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'anthropic' ) ) );
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value . "\n" ), array( 'provider' => 'anthropic' ) ), 'invalid_request', 400, 'rechazada' );
			putenv( 'BSC_CHAT_ENV_FILE=' . $tmp . '/root/no-existe/x.env' );
			adm20_request();
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => $value ), array( 'provider' => 'anthropic' ) ), 'unavailable', 503, 'no escribible' );
			putenv( 'BSC_CHAT_ENV_FILE' );
			adm20_request();
			// Auditoría: ninguna columna de ninguna fila.
			$db = $GLOBALS['wpdb'];
			foreach ( array( 'changes' ) as $table ) {
				$rows = json_encode( $db->get_results( "SELECT * FROM `{$db->prefix}bsc_chat_{$table}`" ) );
				adm20_check( ! str_contains( (string) $rows, $value ), 'la auditoría no tiene la clave' );
			}
			adm20_same( adm20_audit_reasons(), array( 'set.anthropic' ), 'solo el guardado correcto se audita' );
			$row = $db->get_results( "SELECT * FROM `{$db->prefix}bsc_chat_changes` WHERE entity='provider_key'" )[0];
			adm20_same( array( $row['team_id'], $row['actor_id'], $row['thread_id'], $row['ref_id'] ), array( '1', '7', null, null ), 'actor y equipo, sin hilo ni referencia' );
			adm20_check( 1 === preg_match( '/^[a-z0-9_.-]{1,64}$/D', (string) $row['reason'] ), 'la acción es un código' );
		},

		'archivo_ilegible'        => static function () use ( $env_file ): void {
			$names = array_map( static fn( string $id ): string => (string) Secrets::setting_name( $id ), Secrets::identifiers() );
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'dd' ) ), array( 'provider' => 'deepseek' ) ) );
			$file = EnvFile::locate( $names )['file'];
			adm20_same( count( $file->read() ), 1, 'legible al empezar' );
			// El archivo crece más allá de 64 KiB sin llamar a clearstatcache: la lectura no debe usar el tamaño viejo.
			file_put_contents( $env_file, '# ' . str_repeat( 'x', 70000 ) . "\n", FILE_APPEND );
			$big = (string) file_get_contents( $env_file );
			try {
				$file->read();
				throw new RuntimeException( 'ADM20: un archivo mayor de 64 KiB se leyó como vacío' );
			} catch ( RuntimeException $error ) {
				adm20_same( $error->getMessage(), 'env_file_unavailable', 'ilegible lanza' );
			}
			try {
				$file->update( static fn( array $c ): array => $c + array( 'BSC_CHAT_OPENAI_KEY' => adm20_key( 'bb' ) ), '2026-12-19T00:00:00Z' );
				throw new RuntimeException( 'ADM20: se reescribió a partir de una lectura fallida' );
			} catch ( RuntimeException $error ) {
				adm20_same( $error->getMessage(), 'env_file_unavailable', 'update no reescribe' );
			}
			adm20_same( (string) file_get_contents( $env_file ), $big, 'el archivo quedó intacto' );
			adm20_request();
			adm20_same( Secrets::get( 'deepseek' ), null, 'ilegible es «no disponible», no una clave' );
			$status = adm20_ok( adm20_call( 'GET', '/providers' ) );
			adm20_same( array( $status['file']['writable'], $status['file']['reason'], $status['encryption']['can_generate'] ), array( false, 'unreadable', false ), 'la pantalla lo dice y no ofrece generar' );
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'cc' ) ), array( 'provider' => 'openai' ) ), 'unavailable', 503, 'guardar con el archivo ilegible' );
			adm20_error( adm20_call( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'deepseek' ) ), 'unavailable', 503, 'borrar con el archivo ilegible' );
			adm20_same( (string) file_get_contents( $env_file ), $big, 'ninguna operación lo tocó' );
			// Sin clave de cifrado y con el archivo ilegible tampoco se ofrece generar.
			unset( $GLOBALS['options']['bsc_chat_key_witness'] );
			putenv( 'BSC_CHAT_ENCRYPTION_KEY' );
			adm20_request();
			adm20_boot();
			adm20_check( isset( $GLOBALS['routes']['POST /providers/encryption/generate'] ), 'las rutas de proveedores existen' );
			$status = adm20_ok( adm20_call( 'GET', '/providers' ) );
			adm20_same( array( $status['encryption']['configured'], $status['encryption']['can_generate'], $status['file']['reason'] ), array( false, false, 'unreadable' ), 'sin clave y sin poder leer: no se ofrece generar' );
			adm20_error( adm20_call( 'POST', '/providers/encryption/generate', array( 'confirm' => true ) ), 'unavailable', 503, 'generar con el archivo ilegible' );
			adm20_same( (string) file_get_contents( $env_file ), $big, 'el archivo sigue intacto' );
			// Una carpeta en el lugar del archivo también es ilegible.
			unlink( $env_file );
			mkdir( $env_file );
			adm20_request();
			adm20_same( adm20_ok( adm20_call( 'GET', '/providers' ) )['file']['reason'], 'unreadable', 'una carpeta en su lugar' );
			adm20_error( adm20_call( 'POST', '/providers/encryption/generate', array( 'confirm' => true ) ), 'unavailable', 503, 'generar sobre una carpeta' );
		},
		'testigo_de_la_clave'     => static function () use ( $env_file ): void {
			$witness = static fn(): mixed => $GLOBALS['options']['bsc_chat_key_witness'] ?? null;
			$mine    = hash_hmac( 'sha256', 'bsc-chat/key-witness/v1', $GLOBALS['master_b64'] );
			adm20_same( $witness(), $mine, 'el primer arranque con una clave válida deja el testigo (HMAC), no la clave' );
			adm20_check( ! str_contains( (string) $witness(), $GLOBALS['master_b64'] ), 'el testigo no contiene la clave' );
			$GLOBALS['used'][] = $GLOBALS['master_b64'];

			// La clave desaparece y hay testigo: está perdida, no se genera otra.
			putenv( 'BSC_CHAT_ENCRYPTION_KEY' );
			adm20_request();
			adm20_boot();
			$status = adm20_ok( adm20_call( 'GET', '/providers' ) )['encryption'];
			adm20_same( array( $status['configured'], $status['lost'], $status['mismatch'], $status['can_generate'] ), array( false, true, false, false ), 'clave perdida' );
			adm20_error( adm20_call( 'POST', '/providers/encryption/generate', array( 'confirm' => true ) ), 'conflict', 409, 'generar con testigo' );
			adm20_check( ! is_file( $env_file ), 'no se escribió ninguna clave' );
			adm20_same( $witness(), $mine, 'el testigo sigue siendo el original' );

			// Otra clave válida: no coincide, el módulo no arranca con ella y la pantalla avisa.
			$other = base64_encode( random_bytes( 48 ) );
			$GLOBALS['used'][] = $other;
			putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . $other );
			adm20_request();
			adm20_boot();
			adm20_check( ! isset( $GLOBALS['routes']['GET /threads'] ), 'con una clave que no coincide el módulo no arranca' );
			adm20_check( isset( $GLOBALS['routes']['GET /providers'] ), 'pero la pantalla de proveedores sí responde' );
			$status = adm20_ok( adm20_call( 'GET', '/providers' ) )['encryption'];
			adm20_same( array( $status['configured'], $status['mismatch'], $status['lost'], $status['can_generate'] ), array( true, true, false, false ), 'clave que no coincide' );
			adm20_error( adm20_call( 'POST', '/providers/encryption/generate', array( 'confirm' => true ) ), 'conflict', 409, 'generar con una clave que no coincide' );
			adm20_same( $witness(), $mine, 'el testigo no se sobrescribe' );

			// La clave original vuelve: arranca de nuevo.
			putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . $GLOBALS['master_b64'] );
			adm20_request();
			adm20_boot();
			adm20_check( isset( $GLOBALS['routes']['GET /threads'] ), 'con la clave original el módulo arranca' );
			adm20_same( adm20_ok( adm20_call( 'GET', '/providers' ) )['encryption']['mismatch'], false, 'sin aviso' );

			// Sin testigo pero con datos cifrados en las tablas: tampoco se genera.
			unset( $GLOBALS['options']['bsc_chat_key_witness'] );
			putenv( 'BSC_CHAT_ENCRYPTION_KEY' );
			$db = $GLOBALS['wpdb'];
			$id = wp_generate_uuid4();
			adm20_check( 1 === $db->query( "INSERT INTO `{$db->prefix}bsc_chat_identities` (id,channel,account_key,subject_key,profile_cipher,created_at) VALUES ('{$id}','whatsapp',UNHEX(SHA2('a',256)),UNHEX(SHA2('b',256)),'x',UTC_TIMESTAMP(6))" ), 'identidad de ensayo: ' . $db->last_error );
			adm20_request();
			adm20_boot();
			$status = adm20_ok( adm20_call( 'GET', '/providers' ) )['encryption'];
			adm20_same( array( $status['lost'], $status['can_generate'] ), array( true, false ), 'con datos cifrados y sin clave está perdida' );
			adm20_error( adm20_call( 'POST', '/providers/encryption/generate', array( 'confirm' => true ) ), 'conflict', 409, 'generar con datos cifrados' );
			$db->query( "DELETE FROM `{$db->prefix}bsc_chat_identities`" );
			// Instalación nueva (sin testigo ni datos): sí se puede.
			adm20_request();
			adm20_boot();
			adm20_same( adm20_ok( adm20_call( 'GET', '/providers' ) )['encryption']['can_generate'], true, 'instalación nueva' );
		},
		'columnas_cifradas'       => static function (): void {
			$listed = ( new ReflectionClassConstant( Module::class, 'ENCRYPTED_COLUMNS' ) )->getValue();
			$found  = array();
			foreach ( glob( dirname( __DIR__, 2 ) . '/migrations/*.php' ) ?: array() as $file ) {
				$tables = require $file;
				foreach ( is_array( $tables ) ? $tables : array() as $logical => $ddl ) {
					if ( is_string( $ddl ) && preg_match_all( '/^\s+([a-z_]*cipher|payload) (?:BLOB|MEDIUMBLOB|VARCHAR\(\d+\))/m', (string) $ddl, $columns ) ) {
						foreach ( $columns[1] as $column ) {
							$found[] = $logical . '.' . $column;
						}
					}
				}
			}
			$mine = array();
			foreach ( $listed as $logical => $columns ) {
				foreach ( $columns as $column ) {
					$mine[] = $logical . '.' . $column;
				}
			}
			sort( $found );
			sort( $mine );
			adm20_same( $mine, $found, 'la lista de columnas cifradas es la de las migraciones' );
			adm20_check( in_array( 'restock.payload', $mine, true ), 'incluye bsc_chat_restock.payload' );
		},
		'raiz_publica'            => static function () use ( $tmp, $env_file ): void {
			mkdir( $tmp . '/root/elsewhere' );
			// DOCUMENT_ROOT es la carpeta que contiene `wp`: el archivo por omisión (junto a wp) queda dentro.
			$_SERVER['DOCUMENT_ROOT'] = $tmp . '/root';
			adm20_request();
			$status = adm20_ok( adm20_call( 'GET', '/providers' ) );
			adm20_same( array( $status['file']['writable'], $status['file']['reason'] ), array( false, 'default_inside_web_root' ), 'la ruta por omisión dentro de la raíz pública no vale' );
			adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'pub' ) ), array( 'provider' => 'deepseek' ) ), 'unavailable', 503, 'por omisión dentro de la raíz pública' );
			adm20_check( ! is_file( $env_file ), 'no se escribió' );
			// Una ruta explícita dentro de la raíz pública, con barras invertidas y mayúsculas, tampoco.
			putenv( 'BSC_CHAT_ENV_FILE=' . $tmp . '/root/outside/x.env' );
			adm20_request();
			adm20_same( adm20_ok( adm20_call( 'GET', '/providers' ) )['file']['reason'], 'inside_web_root', 'ruta explícita dentro de la raíz pública' );
			// Casos de la sonda: con `..`, en mayúsculas, con punto o espacio final, relativa, UNC. Ninguna queda escribible.
			$_SERVER['DOCUMENT_ROOT'] = $tmp . '/root/wp';
			foreach ( array(
				'dotdot'    => $tmp . '/root/elsewhere/../wp/x.env',
				'upper'     => strtoupper( $tmp . '/root/wp' ) . '/x.env',
				'dot'       => $tmp . '/root/wp./x.env',
				'space'     => $tmp . '/root/wp /x.env',
				'relative'  => 'wp/x.env',
				'dot-rel'   => './x.env',
				'unc'       => '\\\\localhost\\C$\\x\\x.env',
				'extended'  => '\\\\?\\' . str_replace( '/', '\\', $tmp ) . '\\root\\wp\\x.env',
				'no-parent' => $tmp . '/root/nada/x.env',
			) as $label => $given ) {
				putenv( 'BSC_CHAT_ENV_FILE=' . $given );
				adm20_request();
				$status = adm20_ok( adm20_call( 'GET', '/providers' ) )['file'];
				adm20_same( $status['writable'], false, 'ruta ' . $label . ' no es escribible' );
				adm20_error( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'p' . $label ) ), array( 'provider' => 'deepseek' ) ), 'unavailable', 503, 'ruta ' . $label );
			}
			adm20_check( ! is_file( $tmp . '/root/wp/x.env' ) && ! is_file( $tmp . '/root/x.env' ), 'ninguna se escribió dentro de la raíz' );
			// Una ruta fuera de ella sí.
			putenv( 'BSC_CHAT_ENV_FILE=' . $tmp . '/root/elsewhere/x.env' );
			$_SERVER['DOCUMENT_ROOT'] = $tmp . '/root/wp';
			adm20_request();
			adm20_same( adm20_ok( adm20_call( 'GET', '/providers' ) )['file']['writable'], true, 'fuera de la raíz pública' );
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'pub2' ) ), array( 'provider' => 'deepseek' ) ) );
			// Sin DOCUMENT_ROOT (cron, CLI) no cambia nada.
			putenv( 'BSC_CHAT_ENV_FILE' );
			unset( $_SERVER['DOCUMENT_ROOT'] );
			adm20_request();
			adm20_same( adm20_ok( adm20_call( 'GET', '/providers' ) )['file']['writable'], true, 'sin DOCUMENT_ROOT vale la regla de siempre' );
		},
		'multisitio'              => static function () use ( $env_file ): void {
			$GLOBALS['multisite'] = true;
			adm20_ok( adm20_call( 'GET', '/providers' ) );
			adm20_ok( adm20_call( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'ms' ) ), array( 'provider' => 'deepseek' ) ) );
			$before = adm20_content();
			// Quien administra un sitio, pero no la red, no puede.
			$GLOBALS['super'] = array();
			foreach ( array(
				array( 'GET', '/providers', array(), array() ),
				array( 'PUT', '/providers/{provider}', array( 'value' => adm20_key( 'ms2' ) ), array( 'provider' => 'deepseek' ) ),
				array( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'deepseek' ) ),
				array( 'POST', '/providers/encryption/generate', array( 'confirm' => true ), array() ),
			) as $call ) {
				adm20_error( adm20_call( $call[0], $call[1], $call[2], $call[3] ), 'forbidden', 403, 'multisitio ' . $call[0] );
			}
			adm20_same( adm20_content(), $before, 'el archivo no cambió' );
			adm20_same( adm20_audit_reasons(), array( 'set.deepseek' ), 'solo se auditó lo permitido' );
		},
		'concurrencia'            => static function () use ( $tmp, $env_file, $prefix ): void {
			putenv( 'BSC_CHAT_ENCRYPTION_KEY' );
			adm20_request();
			$rounds = 12;
			$start  = microtime( true ) + 1.5;
			$procs  = array();
			$pipes  = array();
			foreach ( array( 'A', 'B' ) as $label ) {
				$procs[ $label ] = proc_open( array( PHP_BINARY, __FILE__, '--child', $label, $tmp, $prefix, (string) $start, (string) $rounds ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes[ $label ] );
				adm20_check( is_resource( $procs[ $label ] ), 'no arrancó el proceso ' . $label );
			}
			$out = array();
			foreach ( $procs as $label => $proc ) {
				$out[ $label ] = (string) stream_get_contents( $pipes[ $label ][1] );
				$err           = (string) stream_get_contents( $pipes[ $label ][2] );
				adm20_same( proc_close( $proc ), 0, 'el proceso ' . $label . ' terminó bien: ' . $err );
				adm20_check( str_contains( $out[ $label ], 'saved=' . ( 2 * $rounds ) ), 'el proceso ' . $label . ' guardó todo: ' . $out[ $label ] );
			}
			$created = substr_count( $out['A'] . $out['B'], 'generate=created' );
			$exists  = substr_count( $out['A'] . $out['B'], 'generate=conflict' );
			adm20_same( array( $created, $exists ), array( 1, 1 ), 'la clave de cifrado se genera una sola vez entre dos procesos' );
			adm20_request();
			$content = adm20_content();
			$lines   = array_values( array_filter( explode( "\n", $content ), static fn( string $l ): bool => '' !== $l ) );
			foreach ( $lines as $line ) {
				adm20_check( 1 === preg_match( '/^(?:# .*|# @updated BSC_CHAT_[A-Z_]+ \d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ|BSC_CHAT_[A-Z_]+=[\x21-\x7e]{8,512})$/D', $line ), 'línea corrupta: ' . substr( $line, 0, 20 ) );
			}
			adm20_same( Secrets::get( 'deepseek' ), 'A-own-' . $rounds . '-kkkkkkkkkkkk', 'ninguna actualización de A se perdió' );
			adm20_same( Secrets::get( 'anthropic' ), 'B-own-' . $rounds . '-kkkkkkkkkkkk', 'ninguna actualización de B se perdió' );
			adm20_check( in_array( Secrets::get( 'openai' ), array( 'A-shared-' . $rounds . '-kkkkkkkkkkkk', 'B-shared-' . $rounds . '-kkkkkkkkkkkk' ), true ), 'la clave compartida es el último valor de uno de los dos' );
			adm20_same( substr_count( $content, 'BSC_CHAT_ENCRYPTION_KEY=' ), 1, 'una sola clave de cifrado' );
			adm20_same( substr_count( $content, 'BSC_CHAT_OPENAI_KEY=' ), 1, 'una sola línea por clave' );
			adm20_check( 32 === strlen( (string) base64_decode( (string) Secrets::get( 'encryption' ), true ) ), 'la clave generada es válida' );
			adm20_same( adm20_count( 'changes', "entity='provider_key'" ), 4 * $rounds + 1, 'un cambio auditado por cada escritura real y la generación' );
			$tmp_files = array_merge( glob( dirname( $env_file ) . '/*.tmp' ) ?: array(), glob( dirname( $env_file ) . '/.*.tmp' ) ?: array() );
			adm20_same( $tmp_files, array(), 'sin temporales residuales' );
			adm20_same( array_diff( scandir( dirname( $env_file ) ), array( '.', '..', 'wp', 'wp-evil', 'outside', basename( $env_file ), basename( $env_file ) . '.lock' ) ), array(), 'solo el archivo y su cerrojo' );
		},
	);

	$run_all = static function ( array $set ) use ( $db ): void {
		foreach ( $set as $label => $scenario ) {
			adm20_reset();
			$GLOBALS['user'] = 7;
			adm20_boot();
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $error->getMessage() . ' [escenario ' . $label . ']', 0, $error );
			}
		}
	};
	$skipped = array();
	$GLOBALS['skipped'] = &$skipped;
	$run_all( $scenarios );
	$run_all( array_reverse( $scenarios, true ) );
	$run_all( $scenarios );

	// ------------------------------------------------------------------ Ninguna clave en ninguna parte
	adm20_reset();
	$haystacks = array(
		'respuestas' => implode( "\n", $GLOBALS['seen'] ),
		'registro de errores' => is_file( $log_file ) ? (string) file_get_contents( $log_file ) : '',
	);
	foreach ( $db->get_results( "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ) as $table_row ) {
		$haystacks[ 'tabla ' . $table_row['name'] ] = json_encode( $db->get_results( 'SELECT * FROM `' . $table_row['name'] . '`' ) );
	}
	adm20_check( count( $GLOBALS['used'] ) > 20, 'se probaron muchas claves distintas' );
	foreach ( $haystacks as $where => $text ) {
		foreach ( array_unique( $GLOBALS['used'] ) as $secret ) {
			adm20_check( ! str_contains( (string) $text, $secret ), 'una clave de ensayo apareció en: ' . $where );
		}
	}
	// Sin residuos: tras vaciar y repetir no quedan temporales ni archivos fuera de lo previsto.
	adm20_same( array_values( array_diff( scandir( dirname( $env_file ) ), array( '.', '..', 'wp', 'wp-evil', 'outside' ) ) ), array(), 'sin residuos tras limpiar' );
	adm20_same( array_values( array_diff( scandir( $tmp . '/root/wp' ), array( '.', '..', 'wp-content' ) ) ), array(), 'nada en la raíz web simulada' );
	adm20_same( array_values( array_diff( scandir( $tmp . '/root/wp/wp-content' ), array( '.', '..' ) ) ), array(), 'nada en wp-content simulado' );
	foreach ( $skipped as $why ) {
		echo 'ADM20 omitido: ', $why, "\n";
	}
	echo "ADM20 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'ADM20 FALLÓ: ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	if ( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ) ) {
		$result = $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_NUM ) : array() as $dropped ) {
			$connection->query( 'DROP TABLE IF EXISTS `' . $dropped[0] . '`' );
		}
		$left = $connection->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		if ( $left instanceof mysqli_result && 0 !== (int) $left->fetch_row()[0] ) {
			fwrite( STDERR, "ADM20: quedaron tablas del prefijo\n" );
			$exit = 1;
		}
	}
	// Se borra solo lo que esta suite creó dentro de su directorio temporal.
	if ( 1 === preg_match( '#/adm20-[0-9a-f]{10}$#D', $tmp ) && is_dir( $tmp ) ) {
		$walk = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tmp, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $walk as $item ) {
			if ( $item->isLink() || $item->isFile() ) {
				@chmod( $item->getPathname(), 0600 );
				@unlink( $item->getPathname() );
			} else {
				@rmdir( $item->getPathname() );
			}
		}
		@rmdir( $tmp );
		if ( is_dir( $tmp ) ) {
			fwrite( STDERR, "ADM20: quedó el directorio temporal\n" );
			$exit = 1;
		}
	}
}
exit( $exit );
