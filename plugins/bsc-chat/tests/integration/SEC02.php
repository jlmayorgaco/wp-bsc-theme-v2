<?php
/**
 * Secretos protegidos y rotación verificable (SEC02).
 *
 * Misma carcasa que SEC02 (módulo real en simulación, MySQL desechable, «raíz web» y archivo de entorno en un directorio
 * temporal, ninguna clave real). Añade lo que SEC02 no fija: un cambio que falla en cualquier punto conserva la versión
 * anterior y no filtra nada; sustituir, revocar y volver al valor previo; una clave centinela que no aparece en ninguna
 * superficie (respuestas, errores, registro, tablas, opciones, texto de excepciones); la clave de cifrado no se rota desde la
 * pantalla; el archivo local queda fuera del paquete; y solo las piezas previstas leen secretos.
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
final class Sec02Db {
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
class_alias( Sec02Db::class, 'wpdb' );

function sec02_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'SEC02: ' . $message );
	}
}
function sec02_same( mixed $actual, mixed $expected, string $message ): void {
	sec02_check( $actual === $expected, $message . ' — esperado ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ', llegó ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) );
}
function sec02_mysqli( string $host_port, string $name, string $user, string $pass ): mysqli {
	preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host_port, $port );
	mysqli_report( MYSQLI_REPORT_OFF );
	$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
	if ( ! $connection instanceof mysqli ) {
		throw new RuntimeException( 'SEC02: sin conexión a la base desechable' );
	}
	return $connection;
}

// ------------------------------------------------------------------ Raíz web simulada y archivo de entorno
$real_tmp = realpath( sys_get_temp_dir() );
if ( false === $real_tmp ) {
	fwrite( STDERR, "SEC02 requiere un directorio temporal.\n" );
	exit( 1 );
}
$tmp = str_replace( '\\', '/', $real_tmp ) . '/sec02-' . bin2hex( random_bytes( 5 ) );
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
function sec02_do( string $hook, mixed ...$args ): void {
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
function sec02_call( string $method, string $path, array $body = array(), array $params = array(), int $user = 7, string $nonce = 'valid', ?string $key = null ): WP_REST_Response|WP_Error {
	$GLOBALS['user'] = $user;
	$binding         = null;
	foreach ( $GLOBALS['routes'] as $route_key => $args ) {
		$shape = preg_replace( '/\(\?P<([a-z_]+)>[^)]*\)/', '{$1}', $route_key );
		if ( $method . ' ' . $path === $shape ) {
			$binding = $args;
			break;
		}
	}
	sec02_check( null !== $binding, 'ruta no registrada ' . $method . ' ' . $path );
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
function sec02_ok( WP_REST_Response|WP_Error $response, int $status = 200 ): array {
	sec02_check( $response instanceof WP_REST_Response && $status === $response->status, 'respuesta esperada ' . $status . ' y llegó ' . ( $response instanceof WP_Error ? $response->code . '/' . ( $response->data['status'] ?? '?' ) : (string) $response->status ) );
	return is_array( $response->data ) ? $response->data : array();
}
function sec02_error( WP_REST_Response|WP_Error $response, string $code, int $status, string $label = '' ): void {
	sec02_check( $response instanceof WP_Error && 'bsc_chat_' . $code === $response->code && $status === ( $response->data['status'] ?? 0 ), $label . ' error esperado ' . $code . '/' . $status . ' y llegó ' . ( $response instanceof WP_Error ? $response->code . '/' . ( $response->data['status'] ?? '?' ) : 'éxito' ) );
}
/** Una clave de ensayo nueva: se anota para buscarla después en todas partes. */
function sec02_key( string $label = 'k' ): string {
	$value             = 'sk-sec02-' . $label . '-' . bin2hex( random_bytes( 8 ) );
	$GLOBALS['used'][] = $value;
	return $value;
}
/** Estado de un proveedor en la respuesta de estado. */
function sec02_provider( array $status, string $id ): array {
	foreach ( $status['providers'] as $row ) {
		if ( $id === $row['id'] ) {
			return $row;
		}
	}
	throw new RuntimeException( 'SEC02: proveedor ausente ' . $id );
}
/** Simula una petición nueva: olvida lo que Secrets recordó. */
function sec02_request(): void {
	Secrets::reset();
}
function sec02_count( string $table, string $where = '1=1' ): int {
	$db = $GLOBALS['wpdb'];
	return (int) $db->get_var( "SELECT COUNT(*) FROM `{$db->prefix}bsc_chat_{$table}` WHERE {$where}" );
}
/** Vacía las tablas del prefijo, borra el archivo de entorno y deja el entorno como estaba. */
function sec02_reset(): void {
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
function sec02_content(): string {
	global $env_file;
	return is_file( $env_file ) ? (string) file_get_contents( $env_file ) : '';
}
function sec02_audit_reasons(): array {
	$db = $GLOBALS['wpdb'];
	return array_column( $db->get_results( "SELECT reason FROM `{$db->prefix}bsc_chat_changes` WHERE entity='provider_key' ORDER BY change_id" ), 'reason' );
}
/** Reinicia el módulo con el entorno actual y recoge las rutas. */
function sec02_boot(): void {
	putenv( 'BSC_CHAT_ENABLED=1' );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	sec02_do( 'after_setup_theme' );
	$GLOBALS['routes'] = array();
	sec02_do( 'rest_api_init' );
}

// ------------------------------------------------------------------ Base desechable
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "SEC02 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
$connection = sec02_mysqli( $host, $name, $user, $pass );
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
	sec02_check( true === $connection->query( "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" ), 'options' );
	$db              = new Sec02Db( $connection, $prefix );
	$GLOBALS['wpdb'] = $db;
	require dirname( __DIR__, 2 ) . '/index.php';
	Module::install();
	sec02_check( ( new Schema( $db ) )->ready(), 'esquema listo' );
	sec02_boot();
	sec02_same( Module::mode(), 'simulation', 'modo simulación' );
	sec02_same( null, Secrets::get( 'deepseek' ), 'sin archivo ni variable no hay clave' );


	/** Lista cerrada de lo que la respuesta puede decir de un proveedor: nunca el valor. */
	$provider_shape   = array( 'configured', 'connected', 'id', 'last4', 'name', 'source', 'updated_at', 'writable' );
	$encryption_shape = array( 'can_generate', 'configured', 'lost', 'mismatch', 'name', 'source', 'updated_at', 'usable' );

	$scenarios = array(
		// Sustituir, revocar y volver al valor previo con el flujo real (ruta → caso de uso → archivo → auditoría).
		'sustituir_revocar_volver' => static function () use ( $env_file ): void {
			$first  = sec02_key( 'v1' );
			$second = sec02_key( 'v2' );
			sec02_ok( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $first ), array( 'provider' => 'deepseek' ) ) );
			sec02_request();
			sec02_same( Secrets::get( 'deepseek' ), $first, 'la primera versión queda guardada' );
			$saved = sec02_ok( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $second ), array( 'provider' => 'deepseek' ) ) );
			sec02_same( sec02_provider( $saved, 'deepseek' )['last4'], substr( $second, -4 ), 'la respuesta confirma la nueva terminación' );
			sec02_request();
			sec02_same( Secrets::get( 'deepseek' ), $second, 'sustituida' );
			// Revocar: el proveedor queda sin clave y las demás intactas.
			$other = sec02_key( 'otra' );
			sec02_ok( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $other ), array( 'provider' => 'openai' ) ) );
			$gone = sec02_ok( sec02_call( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'deepseek' ) ) );
			sec02_same( array( sec02_provider( $gone, 'deepseek' )['configured'], sec02_provider( $gone, 'deepseek' )['last4'] ), array( false, null ), 'revocada' );
			sec02_request();
			sec02_same( array( Secrets::get( 'deepseek' ), Secrets::get( 'openai' ) ), array( null, $other ), 'revocar una no toca las otras' );
			sec02_check( ! str_contains( sec02_content(), $second ) && ! str_contains( sec02_content(), $first ), 'el archivo no conserva versiones viejas' );
			// Volver al valor previo: pegar otra vez la anterior la deja como vigente.
			sec02_ok( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $first ), array( 'provider' => 'deepseek' ) ) );
			sec02_request();
			sec02_same( Secrets::get( 'deepseek' ), $first, 'valor previo restaurado' );
			sec02_same( sec02_audit_reasons(), array( 'set.deepseek', 'set.deepseek', 'set.openai', 'delete.deepseek', 'set.deepseek' ), 'cada paso queda auditado sin valor' );
			// Revocar lo que ya no está no hace nada ni se audita.
			sec02_ok( sec02_call( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'gemini' ) ) );
			sec02_same( count( sec02_audit_reasons() ), 5, 'borrar lo inexistente no audita' );
		},

		// Un cambio que falla en la auditoría (la base) conserva la versión vigente, byte a byte, y no filtra el valor nuevo.
		'fallo_de_auditoria_conserva_version' => static function () use ( $env_file ): void {
			$old = sec02_key( 'vigente' );
			$new = sec02_key( 'nueva' );
			sec02_ok( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $old ), array( 'provider' => 'anthropic' ) ) );
			$before = sec02_content();
			$db     = $GLOBALS['wpdb'];
			$table  = $db->prefix . 'bsc_chat_changes';
			sec02_check( true === $db->connection->query( "RENAME TABLE `{$table}` TO `{$table}_x`" ), 'tabla de auditoría fuera de servicio' );
			try {
				sec02_error( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $new ), array( 'provider' => 'anthropic' ) ), 'unavailable', 503, 'sustitución sin auditoría' );
				sec02_error( sec02_call( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'anthropic' ) ), 'unavailable', 503, 'revocación sin auditoría' );
			} finally {
				sec02_check( true === $db->connection->query( "RENAME TABLE `{$table}_x` TO `{$table}`" ), 'tabla de auditoría restaurada' );
			}
			sec02_same( sec02_content(), $before, 'el archivo no cambió ni un byte' );
			sec02_request();
			sec02_same( Secrets::get( 'anthropic' ), $old, 'la versión vigente sigue siendo la anterior' );
			$status = sec02_ok( sec02_call( 'GET', '/providers' ) );
			sec02_same( array( sec02_provider( $status, 'anthropic' )['configured'], sec02_provider( $status, 'anthropic' )['last4'] ), array( true, substr( $old, -4 ) ), 'la pantalla sigue mostrando la terminación anterior' );
			sec02_same( sec02_audit_reasons(), array( 'set.anthropic' ), 'lo que falló no deja auditoría' );
			// Recuperación: con la auditoría de vuelta, el mismo cambio se completa.
			sec02_ok( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $new ), array( 'provider' => 'anthropic' ) ) );
			sec02_request();
			sec02_same( Secrets::get( 'anthropic' ), $new, 'el reintento sustituye' );
		},

		// El caso de uso solo conoce códigos: ni el texto de una excepción ajena ni el valor salen de él.
		'fallos_inesperados_sin_texto' => static function () use ( $env_file ): void {
			$value  = sec02_key( 'centinela-excepcion' );
			$thrown = array(
				'logic'   => new LogicException( 'detalle interno con ' . $value ),
				'runtime' => new RuntimeException( 'env_file_write_failed ' . $value ),
				'error'   => new TypeError( 'tipo ' . $value ),
				'args'    => new InvalidArgumentException( 'invalid_secret ' . $value ),
			);
			$state = array(
				'name'       => 'BSC_CHAT_DEEPSEEK_KEY',
				'configured' => false,
				'source'     => 'none',
				'last4'      => null,
				'updated_at' => null,
				'usable'     => true,
			);
			foreach ( $thrown as $label => $exception ) {
				$keys = new ProviderKeys(
					static fn( string $id ): array => $state,
					static fn(): array => array( 'path' => '/x/bsc-chat.env', 'reason' => null, 'writable' => true ),
					static function () use ( $exception ): bool {
						throw $exception;
					},
					static fn() => null
				);
				try {
					$keys->save( 7, 'deepseek', $value );
					sec02_check( false, 'tenía que rechazar (' . $label . ')' );
				} catch ( OperationRejected $rejected ) {
					$expected = 'args' === $label ? 'invalid_request' : 'unavailable';
					sec02_same( $rejected->reason, $expected, 'código para ' . $label );
					sec02_check( ! str_contains( (string) $rejected, $value ) && ! str_contains( $rejected->getMessage(), $value ), 'el rechazo no lleva el valor (' . $label . ')' );
					sec02_check( null === $rejected->getPrevious(), 'el rechazo no encadena la excepción original (' . $label . ')' );
				}
			}
		},

		// Archivo inaccesible a mitad de camino: nada cambia, y al volver todo sigue como estaba.
		'archivo_inaccesible_conserva' => static function () use ( $tmp, $env_file ): void {
			$old = sec02_key( 'estable' );
			sec02_ok( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $old ), array( 'provider' => 'gemini' ) ) );
			$before = sec02_content();
			putenv( 'BSC_CHAT_ENV_FILE=' . $tmp . '/root/no-existe/bsc-chat.env' );
			sec02_request();
			$new = sec02_key( 'perdida' );
			sec02_error( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $new ), array( 'provider' => 'gemini' ) ), 'unavailable', 503, 'carpeta ausente' );
			putenv( 'BSC_CHAT_ENV_FILE' );
			sec02_request();
			sec02_same( sec02_content(), $before, 'el archivo original no cambió' );
			sec02_same( Secrets::get( 'gemini' ), $old, 'la versión válida sigue vigente' );
			// Un valor mal formado se rechaza antes de tocar nada.
			sec02_error( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => 'corta' ), array( 'provider' => 'gemini' ) ), 'invalid_request', 400, 'formato' );
			sec02_error( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $new . '"' ), array( 'provider' => 'gemini' ) ), 'invalid_request', 400, 'comillas' );
			sec02_same( sec02_content(), $before, 'tras los rechazos sigue igual' );
		},

		// La clave de cifrado no se rota ni se reemplaza desde la pantalla y el intento no mueve nada.
		'cifrado_no_se_rota_desde_la_pantalla' => static function () use ( $env_file, $encryption_shape ): void {
			$witness = static fn(): mixed => $GLOBALS['options']['bsc_chat_key_witness'] ?? null;
			$mine    = $witness();
			$GLOBALS['used'][] = $GLOBALS['master_b64'];
			$candidate         = base64_encode( random_bytes( 48 ) );
			$GLOBALS['used'][] = $candidate;
			sec02_error( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $candidate ), array( 'provider' => 'encryption' ) ), 'invalid_request', 400, 'reemplazar la de cifrado' );
			sec02_error( sec02_call( 'DELETE', '/providers/{provider}', array( 'confirm' => true ), array( 'provider' => 'encryption' ) ), 'invalid_request', 400, 'borrar la de cifrado' );
			sec02_error( sec02_call( 'POST', '/providers/encryption/generate', array( 'confirm' => true ) ), 'conflict', 409, 'generar con una vigente' );
			sec02_check( ! is_file( $env_file ), 'ningún intento escribió el archivo' );
			sec02_same( $witness(), $mine, 'el testigo no cambió' );
			$status = sec02_ok( sec02_call( 'GET', '/providers' ) )['encryption'];
			$ek = array_keys( $status ); sort( $ek ); sec02_same( $ek, $encryption_shape, 'la clave de cifrado solo informa estado, nunca un valor ni su terminación' );
			sec02_check( ! array_key_exists( 'last4', $status ), 'sin terminación de la clave de cifrado' );
			// Cambiarla por fuera (error de rotación real) apaga el módulo sin tocar nada, y volver a la original lo reactiva.
			putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . $candidate );
			sec02_request();
			sec02_boot();
			sec02_check( ! isset( $GLOBALS['routes']['GET /threads'] ), 'con otra clave el módulo no arranca' );
			$status = sec02_ok( sec02_call( 'GET', '/providers' ) )['encryption'];
			sec02_same( array( $status['mismatch'], $status['can_generate'] ), array( true, false ), 'la pantalla avisa y no ofrece generar' );
			sec02_same( $witness(), $mine, 'el testigo sigue siendo el de la clave original' );
			putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . $GLOBALS['master_b64'] );
			sec02_request();
			sec02_boot();
			sec02_check( isset( $GLOBALS['routes']['GET /threads'] ), 'la clave original reactiva el módulo' );
		},

		// Clave centinela en todas las superficies: cada proveedor con un valor largo y uno corto.
		'centinela_en_toda_superficie' => static function () use ( $provider_shape, $encryption_shape ): void {
			$ids = array( 'deepseek', 'openai', 'anthropic', 'gemini', 'transcriber', 'meta_token', 'meta_app', 'meta_verify', 'meta_ig_token', 'meta_ig_app', 'meta_ig_verify' );
			foreach ( $ids as $id ) {
				$long = 'SEC02-' . strtoupper( $id ) . '-' . bin2hex( random_bytes( 10 ) );
				$GLOBALS['used'][] = $long;
				$GLOBALS['used'][] = substr( $long, 0, -4 );
				sec02_ok( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $long ), array( 'provider' => $id ) ) );
			}
			$short = 'cortaXY1234';
			sec02_check( 11 === strlen( $short ), 'valor corto de ensayo' );
			$GLOBALS['used'][] = $short;
			$status = sec02_ok( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $short ), array( 'provider' => 'gemini' ) ) );
			sec02_same( sec02_provider( $status, 'gemini' )['last4'], null, 'un valor de menos de 12 caracteres no enseña ni la terminación' );
			foreach ( $status['providers'] as $row ) {
				$keys = array_keys( $row );
				sort( $keys );
				sec02_same( $keys, $provider_shape, 'la fila de ' . $row['id'] . ' solo tiene los campos previstos' );
			}
			$keys = array_keys( $status['encryption'] );
			sort( $keys );
			sec02_same( $keys, $encryption_shape, 'estado de cifrado con los campos previstos' );
			sec02_same( array_keys( $status ), array( 'providers', 'encryption', 'file' ), 'las tres secciones' );
			// Errores: ninguno devuelve el valor probado.
			$probe = 'SEC02-ERR-' . bin2hex( random_bytes( 8 ) );
			$GLOBALS['used'][] = $probe;
			sec02_error( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $probe ), array( 'provider' => 'nope' ) ), 'invalid_request', 400, 'proveedor ajeno' );
			sec02_error( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $probe . ' ' ), array( 'provider' => 'openai' ) ), 'invalid_request', 400, 'espacios' );
			sec02_error( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $probe ), array( 'provider' => 'openai' ), 8 ), 'forbidden', 403, 'sin permiso' );
			sec02_error( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $probe ), array( 'provider' => 'openai' ), 7, 'bad' ), 'unauthenticated', 401, 'sin nonce válido' );
			// Variable del servidor: solo lectura, el valor tampoco aparece.
			$server = 'SEC02-ENV-' . bin2hex( random_bytes( 8 ) );
			$GLOBALS['used'][] = $server;
			putenv( 'BSC_CHAT_DEEPSEEK_KEY=' . $server );
			sec02_request();
			sec02_error( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => $probe ), array( 'provider' => 'deepseek' ) ), 'conflict', 409, 'la define el servidor' );
			$row = sec02_provider( sec02_ok( sec02_call( 'GET', '/providers' ) ), 'deepseek' );
			sec02_same( array( $row['source'], $row['writable'] ), array( 'env', false ), 'solo lectura' );
			// Opciones de WordPress: ni el testigo ni nada guarda una clave.
			sec02_check( ! str_contains( (string) json_encode( $GLOBALS['options'] ), $server ), 'las opciones no tienen la clave' );
			foreach ( $GLOBALS['options'] as $option => $stored ) {
				foreach ( array_unique( $GLOBALS['used'] ) as $secret ) {
					sec02_check( ! str_contains( (string) json_encode( $stored ), $secret ), 'la opción ' . $option . ' guarda una clave' );
				}
			}
		},

		// Solo las piezas previstas leen secretos: ni informes, ni exportaciones, ni auditoría, ni la API de la aplicación.
		'quien_lee_secretos' => static function (): void {
			$root    = dirname( __DIR__, 2 ) . '/src';
			$allowed = array( 'Infrastructure/AI/SpeechTranscriber.php', 'Module.php' );
			$readers = array();
			$walk    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $walk as $file ) {
				if ( 'php' !== $file->getExtension() ) {
					continue;
				}
				$rel = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
				$code = '';
				foreach ( token_get_all( (string) file_get_contents( $file->getPathname() ) ) as $token ) {
					if ( ! is_array( $token ) || ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
						$code .= is_array( $token ) ? $token[1] : $token;
					}
				}
				if ( 1 === preg_match( '/\bSecrets::(get|status)\s*\(/', $code ) ) {
					$readers[] = $rel;
				}
			}
			sort( $readers );
			sec02_same( $readers, $allowed, 'los únicos lectores de secretos (revisar a mano cualquier cambio de esta lista)' );
			foreach ( array( 'Admin/PrivacyExporter.php', 'Application/Operations/AuditQueries.php', 'Application/Analytics/BuildReport.php' ) as $exporter ) {
				$code = (string) file_get_contents( $root . '/' . $exporter );
				sec02_check( ! str_contains( $code, 'Secrets' ) && ! str_contains( $code, 'getenv' ), $exporter . ' no toca secretos' );
			}
		},

		// El archivo de claves no viaja en el paquete ni en el repositorio, y las pruebas lo mantienen fuera de la raíz web.
		'fuera_del_paquete' => static function () use ( $tmp, $env_file ): void {
			$theme = dirname( __DIR__, 4 );
			$js    = (string) file_get_contents( $theme . '/tools/bundle-theme.js' );
			sec02_check( 1 === preg_match( '#const denied = /(.+)/i;#', $js, $match ), 'el empaquetador declara su lista de exclusiones' );
			$pattern = '#' . str_replace( '#', '\#', str_replace( '\/', '/', $match[1] ) ) . '#i';
			foreach ( array( 'bsc-chat.env', 'plugins/bsc-chat/bsc-chat.env', '.env', 'config/prod.env', '.bsc-chat.env.abc123.tmp', 'wp-config-secretos.key' ) as $path ) {
				sec02_check( 1 === preg_match( $pattern, $path ), 'el paquete excluye ' . $path );
			}
			sec02_check( 0 === preg_match( $pattern, 'plugins/bsc-chat/src/Module.php' ), 'el paquete no excluye el código' );
			$tracked = array();
			if ( function_exists( 'exec' ) ) {
				exec( 'git -C ' . escapeshellarg( $theme ) . ' ls-files 2>&1', $tracked, $code );
				if ( 0 === $code ) {
					$leaked = array_values( array_filter( $tracked, static fn( string $file ): bool => 1 === preg_match( '/(^|\/)bsc-chat\.env(\.lock)?$|(^|\/)\.env(\.|$)/', $file ) ) );
					$empty  = array_values( array_filter( $leaked, static fn( string $file ): bool => 0 === (int) @filesize( $theme . "/" . $file ) ) );
					sec02_same( array_values( array_diff( $leaked, $empty ) ), array(), "el repositorio no versiona ningún archivo de claves con contenido" );
					if ( array() !== $empty ) {
						$GLOBALS["skipped"][] = "archivo de entorno versionado pero vacío: " . implode( ", ", $empty );
					}
				} else {
					$GLOBALS['skipped'][] = 'git ls-files no disponible';
				}
			}
			sec02_ok( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => sec02_key( 'paquete' ) ), array( 'provider' => 'openai' ) ) );
			$real = realpath( $env_file );
			sec02_check( false !== $real && ! str_starts_with( str_replace( '\\', '/', $real ), $tmp . '/root/wp/' ), 'el archivo de ensayo queda fuera de la raíz web' );
			// Dentro de la raíz pública no se escribe: el módulo lo rechaza y no deja nada.
			putenv( 'BSC_CHAT_ENV_FILE=' . $tmp . '/root/wp/wp-content/bsc-chat.env' );
			sec02_request();
			sec02_error( sec02_call( 'PUT', '/providers/{provider}', array( 'value' => sec02_key( 'publica' ) ), array( 'provider' => 'openai' ) ), 'unavailable', 503, 'ruta pública' );
			sec02_check( ! is_file( $tmp . '/root/wp/wp-content/bsc-chat.env' ), 'nada se escribió en la raíz pública' );
			putenv( 'BSC_CHAT_ENV_FILE' );
			sec02_request();
		},
	);


	$run_all = static function ( array $set ) use ( $db ): void {
		foreach ( $set as $label => $scenario ) {
			sec02_reset();
			$GLOBALS['user'] = 7;
			sec02_boot();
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
	sec02_reset();
	$haystacks = array(
		'respuestas' => implode( "\n", $GLOBALS['seen'] ),
		'registro de errores' => is_file( $log_file ) ? (string) file_get_contents( $log_file ) : '',
	);
	foreach ( $db->get_results( "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ) as $table_row ) {
		$haystacks[ 'tabla ' . $table_row['name'] ] = json_encode( $db->get_results( 'SELECT * FROM `' . $table_row['name'] . '`' ) );
	}
	sec02_check( count( $GLOBALS['used'] ) > 20, 'se probaron muchas claves distintas' );
	foreach ( $haystacks as $where => $text ) {
		foreach ( array_unique( $GLOBALS['used'] ) as $secret ) {
			sec02_check( ! str_contains( (string) $text, $secret ), 'una clave de ensayo apareció en: ' . $where );
		}
	}
	// Sin residuos: tras vaciar y repetir no quedan temporales ni archivos fuera de lo previsto.
	sec02_same( array_values( array_diff( scandir( dirname( $env_file ) ), array( '.', '..', 'wp', 'wp-evil', 'outside' ) ) ), array(), 'sin residuos tras limpiar' );
	sec02_same( array_values( array_diff( scandir( $tmp . '/root/wp' ), array( '.', '..', 'wp-content' ) ) ), array(), 'nada en la raíz web simulada' );
	sec02_same( array_values( array_diff( scandir( $tmp . '/root/wp/wp-content' ), array( '.', '..' ) ) ), array(), 'nada en wp-content simulado' );
	foreach ( $skipped as $why ) {
		echo 'SEC02 omitido: ', $why, "\n";
	}
	echo "SEC02 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'SEC02 FALLÓ: ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	if ( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ) ) {
		$result = $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_NUM ) : array() as $dropped ) {
			$connection->query( 'DROP TABLE IF EXISTS `' . $dropped[0] . '`' );
		}
		$left = $connection->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		if ( $left instanceof mysqli_result && 0 !== (int) $left->fetch_row()[0] ) {
			fwrite( STDERR, "SEC02: quedaron tablas del prefijo\n" );
			$exit = 1;
		}
	}
	// Se borra solo lo que esta suite creó dentro de su directorio temporal.
	if ( 1 === preg_match( '#/sec02-[0-9a-f]{10}$#D', $tmp ) && is_dir( $tmp ) ) {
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
			fwrite( STDERR, "SEC02: quedó el directorio temporal\n" );
			$exit = 1;
		}
	}
}
exit( $exit );
