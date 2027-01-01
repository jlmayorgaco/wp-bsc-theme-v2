<?php
/**
 * Control de permisos y aislamiento de datos (QA07).
 *
 * Arranca el módulo real (simulación) sobre MySQL desechable y cruza cada ruta REST con roles sintéticos (anónimo, clienta,
 * asesora, supervisora, administradora), dos equipos y contactos de prueba. La matriz esperada vive en
 * `tests/fixtures/privacy/matrix.json`: una ruta nueva sin fila hace fallar la suite. Sin red y sin datos reales.
 *
 * Cada escenario parte de tablas vacías y no depende de otro: la suite corre en orden directo y en orden inverso, y al final
 * no queda ninguna fila ni tabla del prefijo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'QA07_SUITE', true );

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Module;
use BSC\Chat\Ports\ChannelAdapter;

// ------------------------------------------------------------------ Doble de WordPress
$GLOBALS['hooks']     = array();
$GLOBALS['routes']    = array();
$GLOBALS['scheduled'] = array();
$GLOBALS['options']   = array();
$GLOBALS['queue']     = array();
$GLOBALS['revoked']   = array();
$GLOBALS['user']      = 0;
$GLOBALS['caps']      = array();
$GLOBALS['terms']     = array( 11 => 'Protectores Solares', 12 => 'COSRX', 13 => 'Limpiadores' );

function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['hooks'][ $hook ][] = array( $callback, $args );
	return true;
}
function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	return add_action( $hook, $callback, $priority, $args );
}
function qa07_do( string $hook, mixed ...$args ): void {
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
		return 'token' === $token && ! isset( $GLOBALS['revoked'][ $GLOBALS['user'] ] );
	}
}
function user_can( int $user, string $capability ): bool {
	return in_array( $capability, $GLOBALS['caps'][ $user ] ?? array(), true );
}
function current_user_can( string $capability ): bool {
	return user_can( $GLOBALS['user'], $capability );
}
/** OPS10: el personal sintético está asignado al equipo 1 salvo que un escenario diga otra cosa (`false` es sin pertenencia). */
function get_user_option( string $option, int $user ): int|false {
	return 'bsc_chat_team_id' === $option ? ( $GLOBALS['qa07_teams'][ $user ] ?? 1 ) : false;
}
function get_users( array $args ): array {
	$found = array();
	foreach ( $GLOBALS['caps'] as $id => $caps ) {
		if ( in_array( $args['capability'] ?? '', $caps, true ) ) {
			$found[] = (object) array( 'ID' => $id, 'display_name' => 'Usuaria ' . $id );
		}
	}
	return $found;
}
function get_userdata( int $id ): object|false {
	return isset( $GLOBALS['caps'][ $id ] ) ? (object) array( 'ID' => $id, 'display_name' => 'Usuaria ' . $id ) : false;
}
function get_user_by( string $field, string $value ): object|false {
	return 'email' === $field && 'ana@example.test' === $value ? (object) array( 'ID' => 42 ) : false;
}
function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}
/** Solo entiende `include` y `fields` (`ids` o `id=>name`) sobre `product_cat`. */
function get_terms( array $args ): array|WP_Error {
	if ( 'product_cat' !== ( $args['taxonomy'] ?? '' ) ) {
		return new WP_Error( 'invalid_taxonomy' );
	}
	$found = array_intersect_key( $GLOBALS['terms'], array_flip( array_map( 'intval', (array) ( $args['include'] ?? array() ) ) ) );
	return 'id=>name' === ( $args['fields'] ?? '' ) ? $found : array_keys( $found );
}
function register_rest_route( string $namespace, string $route, array $args ): void {
	foreach ( array_is_list( $args ) ? $args : array( $args ) as $one ) {
		$GLOBALS['routes'][ $one['methods'] . ' ' . $route ] = $one;
	}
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
	$GLOBALS['queue'][] = $args[0];
	return 1;
}
function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {
	$GLOBALS['scheduled'] = array();
}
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
	return isset( $GLOBALS['scheduled'][ $hook ] );
}
function as_schedule_recurring_action( int $when, int $interval, string $hook, array $args = array(), string $group = '' ): int {
	$GLOBALS['scheduled'][ $hook ] = $interval;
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
	public function get_error_code(): string {
		return $this->code;
	}
}
final class WP_REST_Response {
	public function __construct( public mixed $data, public int $status, public array $headers = array() ) {}
	public function get_data(): mixed {
		return $this->data;
	}
	public function get_status(): int {
		return $this->status;
	}
}
final class WP_REST_Request {
	public function __construct( private string $method, private string $route, private array $params, private array $body, private array $query, private string $nonce, private string $key, private array $headers = array(), private ?string $raw = null ) {}
	public function get_method(): string {
		return $this->method;
	}
	public function get_header( string $name ): string {
		return match ( strtolower( $name ) ) {
			'x-wp-nonce' => $this->nonce,
			'idempotency-key' => $this->key,
			'content-type' => 'application/json',
			default => (string) ( $this->headers[ strtolower( $name ) ] ?? $this->headers[ $name ] ?? '' ),
		};
	}
	public function get_url_params(): array {
		return $this->params;
	}
	public function get_body(): string {
		return null !== $this->raw ? $this->raw : ( 'GET' === $this->method ? '' : (string) json_encode( $this->body ) );
	}
	public function get_query_params(): array {
		return $this->query;
	}
	public function get_route(): string {
		return $this->route;
	}
}

/** Conexión real con la forma mínima de wpdb. */
final class Qa07Db {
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
		// SEC01: cambia permisos o titular justo después de leer la bolsa, para probar que la respuesta se descarta.
		if ( isset( $GLOBALS['qa07_after_cart_read'] ) && str_contains( $sql, 'bsc_chat_carts' ) ) {
			$hook = $GLOBALS['qa07_after_cart_read'];
			unset( $GLOBALS['qa07_after_cart_read'] );
			$hook();
		}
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
class_alias( Qa07Db::class, 'wpdb' );

function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}
function home_url( string $path = '' ): string {
	return 'https://sitio.example.test' . $path;
}
function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component );
}

// ------------------------------------------------------------------ Ayudas
function qa07_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'QA07: ' . $message );
	}
}
function qa07_same( mixed $actual, mixed $expected, string $message ): void {
	qa07_check( $actual === $expected, $message . ' — esperado ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ', llegó ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) );
}
function qa07_uuid(): string {
	return wp_generate_uuid4();
}
function qa07_status( mixed $response ): int {
	if ( true === $response ) {
		return 200;
	}
	if ( $response instanceof WP_Error ) {
		return (int) ( $response->data['status'] ?? 0 );
	}
	return $response instanceof WP_REST_Response ? $response->status : 0;
}
/** Etiqueta legible de una respuesta: `ok`, `ok:202` o `código/estado`. */
function qa07_label( mixed $response ): string {
	if ( true === $response ) {
		return 'permitido';
	}
	return $response instanceof WP_Error ? $response->code . '/' . qa07_status( $response ) : 'respuesta/' . qa07_status( $response );
}
function qa07_table( string $name ): string {
	return $GLOBALS['wpdb']->prefix . 'bsc_chat_' . $name;
}
function qa07_count( string $table, string $where = '1=1' ): int {
	return (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM `' . qa07_table( $table ) . '` WHERE ' . $where );
}
/** Vacía todas las tablas del prefijo, salvo las opciones: cada escenario parte de cero. */
function qa07_reset(): void {
	$db     = $GLOBALS['wpdb'];
	$tables = $db->get_results( "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$db->prefix}bsc_chat_'))='{$db->prefix}bsc_chat_'" );
	foreach ( $tables as $table ) {
		$db->query( 'DELETE FROM `' . $table['name'] . '`' );
	}
	$GLOBALS['queue']   = array();
	$GLOBALS['revoked'] = array();
	$GLOBALS['caps']    = qa07_users();
	Module::override( 'clock', null );
}
function qa07_mysqli( string $host_port, string $name, string $user, string $pass ): mysqli {
	preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host_port, $port );
	mysqli_report( MYSQLI_REPORT_OFF );
	$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
	if ( ! $connection instanceof mysqli ) {
		throw new RuntimeException( 'QA07: sin conexión a la base desechable' );
	}
	return $connection;
}

/** Usuarias sintéticas: una por rol, dos asesoras del equipo A y una del equipo B. Las capacidades salen de la matriz. */
const QA07_USER = array(
	'cliente'          => 10,
	'asesora'          => 11,
	'asesora_b'        => 12,
	'supervisora'      => 13,
	'administradora'   => 14,
	'asesora_equipo_b' => 15,
	'privacidad'       => 16,
);
function qa07_users(): array {
	$roles = $GLOBALS['qa07_matrix']['roles'];
	return array(
		QA07_USER['cliente']          => $roles['cliente'],
		QA07_USER['asesora']          => $roles['asesora'],
		QA07_USER['asesora_b']        => $roles['asesora'],
		QA07_USER['supervisora']      => $roles['supervisora'],
		QA07_USER['administradora']   => $roles['administradora'],
		QA07_USER['asesora_equipo_b'] => $roles['asesora'],
		// Responsable de privacidad del sitio: solo los permisos de WordPress para exportar y borrar datos personales.
		QA07_USER['privacidad']       => array( 'manage_privacy_options' ),
	);
}
/** Usuaria con exactamente estas capacidades. */
function qa07_user_with( array $caps ): int {
	$id                  = 1000 + count( $GLOBALS['caps'] );
	$GLOBALS['caps'][ $id ] = $caps;
	return $id;
}

/** Ruta registrada por método y forma (`/threads/{thread_id}`). */
function qa07_binding( string $method, string $shape ): ?array {
	foreach ( $GLOBALS['routes'] as $key => $args ) {
		if ( $method . ' ' . $shape === qa07_shape( $key ) ) {
			return $args;
		}
	}
	return null;
}
/**
 * Pide una ruta registrada: primero el permiso y, si lo concede, el callback (solo si `$run`).
 *
 * @return true|WP_Error|WP_REST_Response
 */
function qa07_call( array $row, int $user, string $nonce = 'valid', ?array $body = null, array $query = array(), array $params = array(), bool $run = false, ?string $key = null ): mixed {
	$GLOBALS['user'] = $user;
	$binding         = qa07_binding( $row['method'], $row['path'] );
	qa07_check( null !== $binding, 'ruta no registrada ' . $row['method'] . ' ' . $row['path'] );
	// Los marcadores además del hilo (p. ej. `{event}`) toman su valor sintético: `Routes` los exige todos.
	foreach ( qa07_params( $row, '' ) as $name => $value ) {
		if ( 'thread_id' !== $name ) {
			$params += array( $name => $value );
		}
	}
	$route = $row['path'];
	foreach ( $params as $name => $value ) {
		$route = str_replace( '{' . $name . '}', (string) $value, $route );
	}
	$body    = $body ?? qa07_body( $row, $params );
	$request = new WP_REST_Request( $row['method'], '/bsc-chat/v1' . $route, array_map( 'strval', $params ), 'GET' === $row['method'] ? array() : $body, $query, $nonce, $key ?? qa07_uuid() );
	$allowed = $binding['permission_callback']( $request );
	if ( true !== $allowed || ! $run ) {
		return $allowed;
	}
	return $binding['callback']( $request );
}
function qa07_error( mixed $response, string $code, int $status, string $label ): void {
	qa07_check( $response instanceof WP_Error && 'bsc_chat_' . $code === $response->code && $status === ( $response->data['status'] ?? 0 ), $label . ': error esperado ' . $code . '/' . $status . ' y llegó ' . qa07_label( $response ) );
}
function qa07_ok( mixed $response, int $status, string $label ): array {
	qa07_check( $response instanceof WP_REST_Response && $status === $response->status, $label . ': respuesta esperada ' . $status . ' y llegó ' . qa07_label( $response ) );
	return is_array( $response->data ) ? $response->data : array();
}

/** Cuerpo válido de una operación, a partir de lo que declara el código (esquema inicial o campos propios del descriptor). */
function qa07_body( array $row, array $params = array() ): array {
	$info    = $GLOBALS['qa07_declared'][ $row['operation'] ] ?? null;
	$version = (int) ( $params['__version'] ?? 1 );
	if ( null === $info ) {
		return array();
	}
	if ( null !== $info['fields'] ) {
		return qa07_fields_body( $info['fields'] );
	}
	if ( '' === $info['schema'] ) {
		return array();
	}
	return qa07_schema_body( $info['schema'], $version, QA07_USER['asesora_b'] );
}
function qa07_query( array $row ): array {
	return match ( true ) {
		str_starts_with( $row['path'], '/demand/' ) => array( 'from' => '2026-12-01', 'until' => '2026-12-07' ),
		str_starts_with( $row['path'], '/reports/' ) => array( 'from' => '2026-12-01', 'until' => '2026-12-07' ),
		'Knowledge_answer' === $row['operation'] => array( 'question' => '¿Envían a Cali?' ),
		'Autonomy_examples' === $row['operation'] => array( 'intent' => 'explore', 'via' => 'web' ),
		default => array(),
	};
}
function qa07_params( array $row, string $thread ): array {
	preg_match_all( '/\{([a-z_]+)\}/', $row['path'], $found );
	$params = array();
	foreach ( $found[1] as $name ) {
		$params[ $name ] = qa07_marker( $name, $thread );
	}
	return $params;
}

// ------------------------------------------------------------------ Hilos de prueba
function qa07_event( string $sender, string $id, string $text ): ChannelEvent {
	return new ChannelEvent( new InboundEvent( 'whatsapp', 'bsc-simulacion-wa', $sender, $id, 'm-' . $id, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), 'message.text', $text, true );
}
/** Vacía la cola con el gancho real del módulo. */
function qa07_drain(): void {
	$guard = 0;
	while ( $GLOBALS['queue'] && $guard++ < 200 ) {
		$id = array_shift( $GLOBALS['queue'] );
		qa07_do( 'bsc_chat_job', $id );
	}
}
/**
 * Un hilo real: llega un mensaje, el módulo lo procesa y después se fija equipo, responsable y estado.
 *
 * @param int|null $owner Responsable o null.
 * @param int      $team Equipo del hilo: 1 es el equipo A (el del módulo) y 2 el equipo B.
 */
function qa07_thread( string $sender, string $text, ?int $owner = null, int $team = 1 ): string {
	$db   = $GLOBALS['wpdb'];
	$have = array_column( $db->get_results( 'SELECT id FROM `' . qa07_table( 'threads' ) . '`' ), 'id' );
	Module::receive( array( qa07_event( $sender, 'evt-' . $sender, $text ) ) );
	qa07_drain();
	$new = array_values( array_diff( array_column( $db->get_results( 'SELECT id FROM `' . qa07_table( 'threads' ) . '`' ), 'id' ), $have ) );
	qa07_same( count( $new ), 1, 'un hilo nuevo por mensaje' );
	$id    = $new[0];
	$state = null === $owner ? 'waiting' : 'human';
	$owner_sql = null === $owner ? 'NULL' : (string) $owner;
	$waiting = null === $owner ? 'COALESCE(waiting_since,UTC_TIMESTAMP(6))' : 'NULL';
	qa07_check( false !== $db->query( 'UPDATE `' . qa07_table( 'threads' ) . "` SET owner_id={$owner_sql}, state='{$state}', waiting_since={$waiting}, team_id={$team} WHERE id='{$id}'" ), 'ajustar el hilo' );
	return $id;
}
function qa07_version( string $thread ): int {
	return (int) $GLOBALS['wpdb']->get_var( 'SELECT version FROM `' . qa07_table( 'threads' ) . "` WHERE id='{$thread}'" );
}
/** Texto plano de un mensaje (solo para preparar y comprobar: pasa por el cifrado real del módulo). */
function qa07_note( string $thread, int $owner, string $text ): void {
	$row = array( 'operation' => 'Notes_create', 'method' => 'POST', 'path' => '/threads/{thread_id}/notes' );
	qa07_ok( qa07_call( $row, $owner, 'valid', array( 'version' => qa07_version( $thread ), 'text' => $text ), array(), array( 'thread_id' => $thread ), true ), 201, 'nota de preparación' );
}

/**
 * Comprueba un comportamiento que no debería darse. Si la matriz lo trae como hallazgo abierto, se exige que siga igual
 * (para que el hallazgo no quede olvidado cuando se corrija); si no, es un fallo.
 *
 * @param string $id Referencia del hallazgo en la matriz.
 * @param bool   $present El defecto se observó.
 * @param string $correct Lo que debería cumplirse.
 */
function qa07_finding( string $id, bool $present, string $correct ): void {
	$known = $GLOBALS['qa07_matrix']['known_findings'][ $id ] ?? null;
	$open  = is_array( $known ) && 'abierto' === ( $known['status'] ?? '' );
	if ( $open ) {
		qa07_check( $present, 'el hallazgo ' . $id . ' ya no se reproduce: retirarlo de la matriz (' . $correct . ')' );
		$GLOBALS['qa07_open_findings'][ $id ] = true;
		return;
	}
	qa07_check( ! $present, $correct . ' (si es un defecto nuevo, registrar el hallazgo en la matriz)' );
}
// ------------------------------------------------------------------ Base desechable
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "QA07 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
$connection = qa07_mysqli( $host, $name, $user, $pass );
$prefix     = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$exit       = 0;
foreach ( array( 'BSC_CHAT_ENABLED', 'BSC_CHAT_SIMULATE', 'BSC_CHAT_SUPERVISE', 'BSC_CHAT_DEEPSEEK_ENABLED', 'BSC_CHAT_META_ENABLED', 'BSC_CHAT_WHATSAPP_ACCOUNT', 'BSC_CHAT_INSTAGRAM_ACCOUNT', 'BSC_CHAT_WEB_ENABLED' ) as $variable ) {
	putenv( $variable );
}
$master = random_bytes( 48 );
putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( $master ) );
// El guardado de claves escribe un archivo privado: va a un directorio temporal propio, nunca al árbol del tema.
$env_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa07-' . bin2hex( random_bytes( 6 ) );
mkdir( $env_dir, 0700 );
putenv( 'BSC_CHAT_ENV_FILE=' . str_replace( '\\', '/', $env_dir ) . '/bsc-chat.env' );
foreach ( array( 'BSC_CHAT_DEEPSEEK_KEY', 'BSC_CHAT_OPENAI_KEY', 'BSC_CHAT_ANTHROPIC_KEY', 'BSC_CHAT_GEMINI_KEY', 'BSC_CHAT_TRANSCRIBER_KEY' ) as $variable ) {
	putenv( $variable );
}

try {
	qa07_check( true === $connection->query( "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" ), 'options' );
	$db              = new Qa07Db( $connection, $prefix );
	$GLOBALS['wpdb'] = $db;
	$plugin          = dirname( __DIR__, 2 );
	require $plugin . '/index.php';
	require_once __DIR__ . '/access-matrix.php';
	if ( true ) {
	/** Transporte que solo anota lo que recibe: nada sale a la red. */
	final class Qa07Transport implements ChannelAdapter {
		/** @var list<array{string,string,string}> */
		public array $sent = array();
		public function normalize( array $data ): InboundEvent {
			throw new LogicException( 'unused' );
		}
		public function send( string $account, string $sender, string $body ): DeliveryResult {
			$this->sent[] = array( $account, $sender, $body );
			return new DeliveryResult( Delivery::Sent, 'fake-' . count( $this->sent ) );
		}
	}
	}
	Module::install();
	qa07_check( ( new Schema( $db ) )->ready(), 'esquema listo' );

	$matrix                 = qa07_matrix_load( $plugin . '/tests/fixtures/privacy/matrix.json' );
	$GLOBALS['qa07_matrix'] = $matrix;
	$GLOBALS['caps']        = qa07_users();

	putenv( 'BSC_CHAT_ENABLED=1' );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	qa07_do( 'after_setup_theme' );
	qa07_same( Module::mode(), 'simulation', 'modo simulación' );
	$GLOBALS['routes'] = array();
	qa07_do( 'rest_api_init' );

	$transport = new Qa07Transport();
	Module::override( 'transport', $transport );
	Module::override( 'catalog', array( 'messages/es_CO/greeting.md' => array( 'text' => '¡Hola! Soy el asistente de BSC.' ) ) );

	// Lo que el código declara: operaciones iniciales y descriptores aceptados, con su esquema y campos propios.
	$operations = ( new ReflectionClassConstant( Routes::class, 'OPERATIONS' ) )->getValue();
	$found      = Routes::discover( $plugin, true );
	qa07_same( $found['rejected'], array(), 'ningún archivo de rutas rechazado' );
	$declared = array();
	foreach ( $operations as $id => $tuple ) {
		$declared[ $id ] = array( $tuple[0], $tuple[1], $tuple[2] );
		$GLOBALS['qa07_declared'][ $id ] = array( 'schema' => $tuple[3], 'fields' => null );
	}
	foreach ( $found['accepted'] as $id => $descriptor ) {
		$declared[ $id ] = array( $descriptor['method'], $descriptor['path'], 'public' === $descriptor['access'] ? '' : $descriptor['capability'] );
		$GLOBALS['qa07_declared'][ $id ] = array( 'schema' => $descriptor['schema'] ?? '', 'fields' => $descriptor['body'] ?? null );
	}
	$registered = array_map( 'qa07_shape', array_keys( $GLOBALS['routes'] ) );
	$contracts  = qa07_contract_caps( dirname( $plugin, 2 ) . '/docs/chat-bsc' );
	$rows       = $matrix['routes'];
	$private    = array_values( array_filter( $rows, static fn( array $r ): bool => true === $r['registered'] && 'private' === $r['access'] ) );
	$by_scope   = static fn( string $scope ): array => array_values( array_filter( $private, static fn( array $r ): bool => $scope === $r['scope'] ) );

	$scenarios = array(
		// ------------------------------------------------------ Cada ruta tiene fila, y la fila coincide con el código y el contrato
		'inventario'        => static function () use ( $matrix, $registered, $declared, $contracts, $rows ): void {
			$problems = qa07_inventory( $matrix, $registered, $declared, $contracts );
			qa07_same( $problems, array(), 'matriz frente a rutas, código y contratos' );
			qa07_same( count( $registered ), 112, 'rutas registradas por el arranque simulado' );
			qa07_same( count( $rows ), 142, 'filas: 112 registradas, 16 privadas sin conectar (8 de simulación y 1 de práctica IA), 10 públicas de la web y 4 webhooks' );
			// Las 40 operaciones del contrato inicial están en la matriz con la capacidad del YAML.
			$openapi = 0;
			foreach ( $contracts as $operation => $entries ) {
				foreach ( $entries as $entry ) {
					if ( 'openapi.yaml' === $entry['file'] ) {
						++$openapi;
						qa07_check( null !== array_values( array_filter( $rows, static fn( array $r ): bool => $r['operation'] === $operation ) )[0] ?? null, 'operación del contrato sin fila: ' . $operation );
					}
				}
			}
			qa07_same( $openapi, 40, 'operaciones de openapi.yaml' );
			// Las filas de hilo cumplen las reglas escritas aparte (responsable, lectura ajena, tomar).
			foreach ( $rows as $row ) {
				if ( 'thread' === $row['scope'] ) {
					$rules = qa07_thread_rules( $matrix, $row );
					foreach ( array( 'own', 'other', 'free' ) as $situation ) {
						qa07_same( $row[ $situation ] ?? null, $rules[ $situation ], $row['operation'] . ' ' . $situation . ': la fila contradice las reglas' );
					}
				} elseif ( 'global' === $row['scope'] ) {
					qa07_same( $row['allow'] ?? null, qa07_roles_with( $matrix, (string) $row['capability'], $row['requires'] ?? array() ), $row['operation'] . ': la fila contradice las capacidades de los roles' );
				}
			}
		},

		// ------------------------------------------------------ La matriz falla de verdad ante una ruta nueva o una capacidad cambiada
		'matriz_exigente'   => static function () use ( $matrix, $registered, $declared, $contracts ): void {
			$without = $matrix;
			$gone    = array_shift( $without['routes'] );
			$problem = qa07_inventory( $without, $registered, $declared, $contracts );
			qa07_check( array() !== $problem && str_contains( implode( '|', $problem ), $gone['method'] . ' ' . $gone['path'] ), 'sin la fila de ' . $gone['path'] . ' la matriz debe fallar' );
			$problem = qa07_inventory( $matrix, array_merge( $registered, array( 'POST /ruta-nueva-sin-fila' ) ), $declared, $contracts );
			qa07_check( array() !== $problem && str_contains( implode( '|', $problem ), 'POST /ruta-nueva-sin-fila' ), 'una ruta registrada nueva sin fila hace fallar la matriz' );
			$problem = qa07_inventory( $matrix, $registered, $declared + array( 'Nueva_operacion' => array( 'GET', '/nueva', 'bsc_chat_read' ) ), $contracts );
			qa07_check( array() !== $problem && str_contains( implode( '|', $problem ), 'Nueva_operacion' ), 'una operación declarada sin fila hace fallar la matriz' );
			$loose = $matrix;
			foreach ( $loose['routes'] as $i => $row ) {
				if ( 'Inbox_list' === $row['operation'] ) {
					$loose['routes'][ $i ]['capability'] = 'bsc_chat_monitor';
				}
			}
			$problem = qa07_inventory( $loose, $registered, $declared, $contracts );
			qa07_check( array() !== $problem && str_contains( implode( '|', $problem ), 'Inbox_list' ), 'una capacidad distinta de la del contrato hace fallar la matriz' );
			$missing = array_diff( $registered, array_map( static fn( array $r ): string => $r['method'] . ' ' . $r['path'], $matrix['routes'] ) );
			qa07_same( array_values( $missing ), array(), 'ninguna ruta registrada queda fuera de la matriz' );
		},

		// ------------------------------------------------------ Rutas no conectadas: no existen y no responden
		'no_conectadas'     => static function () use ( $rows ): void {
			foreach ( $rows as $row ) {
				if ( false === $row['registered'] ) {
					qa07_check( null === qa07_binding( $row['method'], $row['path'] ), 'no debe estar registrada: ' . $row['method'] . ' ' . $row['path'] );
				}
			}
			foreach ( array_keys( $GLOBALS['routes'] ) as $key ) {
				qa07_check( ! str_contains( $key, '/webhooks' ) && ! str_contains( $key, '/web/' ) && ! str_contains( $key, '/privacy' ), 'ninguna ruta pública ni de privacidad al arrancar: ' . $key );
			}
		},

		// ------------------------------------------------------ Rutas globales: cada rol, cada ruta
		'globales'          => static function () use ( $by_scope, $matrix ): void {
			$count = 0;
			$bad   = array();
			$soft  = static function ( callable $assert ) use ( &$bad ): void {
				try {
					$assert();
				} catch ( RuntimeException $error ) {
					$bad[] = $error->getMessage();
				}
			};
			foreach ( $by_scope( 'global' ) as $row ) {
				$label  = $row['operation'] . ' ' . $row['method'] . ' ' . $row['path'];
				$params = qa07_params( $row, '' );
				$query  = qa07_query( $row );
				$cap    = (string) $row['capability'];
				// Sin sesión, sin nonce o con nonce falso: 401 siempre, aunque la persona tenga todos los permisos.
				$soft( static fn() => qa07_error( qa07_call( $row, 0, 'valid', null, $query, $params ), 'unauthenticated', 401, $label . ' sin sesión' ) );
				$soft( static fn() => qa07_error( qa07_call( $row, 0, '', null, $query, $params ), 'unauthenticated', 401, $label . ' anónimo' ) );
				$soft( static fn() => qa07_error( qa07_call( $row, QA07_USER['administradora'], '', null, $query, $params ), 'unauthenticated', 401, $label . ' sin nonce' ) );
				$soft( static fn() => qa07_error( qa07_call( $row, QA07_USER['administradora'], 'falso', null, $query, $params ), 'unauthenticated', 401, $label . ' nonce falso' ) );
				foreach ( QA07_ROLES as $role ) {
					$result = qa07_call( $row, QA07_USER[ $role ], 'valid', null, $query, $params );
					if ( qa07_allows_global( $row, $role ) ) {
						$soft( static fn() => qa07_check( true === $result, $label . ': ' . $role . ' debe poder y llegó ' . qa07_label( $result ) ) );
					} else {
						$soft( static fn() => qa07_error( $result, 'forbidden', 403, $label . ' ' . $role ) );
					}
					++$count;
				}
				// Capacidad exacta: solo leer no basta, todas menos esa no bastan, leer más esa sí.
				$only_read = qa07_user_with( array( 'bsc_chat_read' ) );
				$but_cap   = qa07_user_with( array_values( array_diff( \BSC\Chat\Admin\Capabilities::ALL, array( $cap ) ) ) );
				$need      = $row['requires'] ?? array();
				$exact     = qa07_user_with( array_values( array_unique( array_merge( array( 'bsc_chat_read', $cap ), $need ) ) ) );
				$r1        = qa07_call( $row, $only_read, 'valid', null, $query, $params );
				if ( 'bsc_chat_read' === $cap ) {
					$soft( static fn() => qa07_check( true === $r1, $label . ': leer basta para ' . $cap . ' y llegó ' . qa07_label( $r1 ) ) );
				} else {
					$soft( static fn() => qa07_error( $r1, 'forbidden', 403, $label . ' solo lectura' ) );
				}
				$soft( static fn() => qa07_error( qa07_call( $row, $but_cap, 'valid', null, $query, $params ), 'forbidden', 403, $label . ' todas menos ' . $cap ) );
				foreach ( $need as $extra ) {
					$short = qa07_user_with( array_values( array_diff( array_merge( \BSC\Chat\Admin\Capabilities::ALL, $need ), array( $extra ) ) ) );
					$soft( static fn() => qa07_error( qa07_call( $row, $short, 'valid', null, $query, $params ), 'forbidden', 403, $label . ' sin ' . $extra ) );
				}
				$r3 = qa07_call( $row, $exact, 'valid', null, $query, $params );
				$soft( static fn() => qa07_check( true === $r3, $label . ': leer más ' . $cap . ' debe poder y llegó ' . qa07_label( $r3 ) ) );
			}
			qa07_same( $bad, array(), 'rutas globales con resultado distinto del esperado' );
			qa07_check( $count >= 4 * 50, 'se recorrieron las rutas globales: ' . $count );
		},
	);

	$scenarios += array(
		// ------------------------------------------------------ Rutas de hilo: de quién es el hilo decide quién entra
		'hilos'             => static function () use ( $by_scope, $matrix ): void {
			$threads = $by_scope( 'thread' );
			qa07_same( count( $threads ), 22, 'rutas de hilo recorridas' );
			$own = array();
			foreach ( array( 'asesora', 'supervisora', 'administradora' ) as $role ) {
				$own[ $role ] = qa07_thread( 'own-' . $role, 'Mensaje de prueba de ' . $role, QA07_USER[ $role ] );
			}
			$other = qa07_thread( 'ajeno', 'Mensaje de otra asesora', QA07_USER['asesora_b'] );
			$free  = qa07_thread( 'libre', 'Mensaje sin responsable', null );
			$bad   = array();
			$check = static function ( array $row, string $situation, string $role, string $thread ) use ( &$bad ): void {
				$label  = $row['operation'] . ' ' . $situation . ' ' . $role;
				$params = array( 'thread_id' => $thread, '__version' => qa07_version( $thread ) );
				$result = qa07_call( $row, QA07_USER[ $role ], 'valid', qa07_body( $row, $params ), qa07_query( $row ), array( 'thread_id' => $thread ) );
				try {
					if ( qa07_allows_thread( $row, $situation, $role ) ) {
						qa07_check( true === $result, $label . ': debe poder y llegó ' . qa07_label( $result ) );
					} elseif ( str_contains( $row['path'], '/cart' ) ) {
						// SEC01: la bolsa no distingue «sin permiso» de «no existe».
						qa07_error( $result, 'not_found', 404, $label );
					} else {
						// Sin la capacidad de la ruta, 403 antes de buscar el hilo (SEC05); con ella pero sin ser la responsable, también 403.
						qa07_error( $result, 'forbidden', 403, $label );
					}
				} catch ( RuntimeException $error ) {
					$bad[] = $error->getMessage();
				}
			};
			foreach ( $threads as $row ) {
				foreach ( array( 'asesora', 'supervisora', 'administradora' ) as $role ) {
					$check( $row, 'own', $role, $own[ $role ] );
				}
				foreach ( QA07_ROLES as $role ) {
					$check( $row, 'other', $role, $other );
					$check( $row, 'free', $role, $free );
				}
				// Sin sesión ni nonce, también sobre un hilo que existe.
				foreach ( array( array( 0, 'valid' ), array( 0, '' ), array( QA07_USER['administradora'], 'falso' ) ) as $case ) {
					try {
						qa07_error( qa07_call( $row, $case[0], $case[1], qa07_body( $row ), array(), array( 'thread_id' => $free ) ), 'unauthenticated', 401, $row['operation'] . ' sin sesión' );
					} catch ( RuntimeException $error ) {
						$bad[] = $error->getMessage();
					}
				}
			}
			qa07_same( $bad, array(), 'rutas de hilo con resultado distinto del esperado' );
		},

		// ------------------------------------------------------ Un hilo del equipo B no existe para nadie del equipo A, ni siquiera con su identificador
		'equipos'           => static function () use ( $by_scope, $matrix ): void {
			$team_b  = qa07_thread( 'equipo-b', 'Mensaje del equipo B', QA07_USER['asesora_equipo_b'], 2 );
			$ghost   = qa07_uuid();
			$bad     = array();
			foreach ( $by_scope( 'thread' ) as $row ) {
				foreach ( array( 'asesora_equipo_b', 'asesora', 'supervisora', 'administradora', 'cliente' ) as $role ) {
					$real = qa07_call( $row, QA07_USER[ $role ], 'valid', qa07_body( $row, array( '__version' => 1 ) ), array(), array( 'thread_id' => $team_b ) );
					$none = qa07_call( $row, QA07_USER[ $role ], 'valid', qa07_body( $row, array( '__version' => 1 ) ), array(), array( 'thread_id' => $ghost ) );
					try {
						// SEC05: sin la capacidad de la ruta el 403 llega antes de buscar el hilo (y es el mismo con un hilo inventado, se comprueba abajo); la bolsa responde 404 a todos.
						$lacks = ! in_array( $row['capability'], qa07_users()[ QA07_USER[ $role ] ] ?? array(), true ) && ! str_contains( $row['path'], '/cart' );
						$lacks ? qa07_error( $real, 'forbidden', 403, $row['operation'] . ' ' . $role . ' equipo B' ) : qa07_error( $real, 'not_found', 404, $row['operation'] . ' ' . $role . ' equipo B' );
						// Misma respuesta que un identificador inventado: no se puede saber si el hilo existe en otro equipo.
						qa07_check( $none instanceof WP_Error && $real->code === $none->code && $real->message === $none->message && array_diff_key( $real->data, array( 'request_id' => 1 ) ) === array_diff_key( $none->data, array( 'request_id' => 1 ) ), $row['operation'] . ' ' . $role . ': el hilo del equipo B se distingue de uno inexistente: ' . qa07_label( $real ) . ' frente a ' . qa07_label( $none ) . ' ' . json_encode( array( $real->data, $none->data ) ) );
					} catch ( RuntimeException $error ) {
						$bad[] = $error->getMessage();
					}
				}
			}
			qa07_same( $bad, array(), 'rutas de hilo frente a un hilo del equipo B' );
			qa07_same( qa07_count( 'messages', "thread_id='{$team_b}' AND author='agent'" ), 0, 'nadie escribió en el hilo del equipo B' );
		},

		// ------------------------------------------------------ Lectura cruzada: lista, cambios, historial y notas
		'lectura_cruzada'   => static function (): void {
			$a1 = qa07_thread( 'a1', 'Cliente A1 pregunta por un sérum', QA07_USER['asesora'] );
			$a2 = qa07_thread( 'a2', 'Cliente A2 pregunta por un protector', QA07_USER['asesora_b'] );
			$b1 = qa07_thread( 'b1', 'Cliente B1 pregunta por un tónico', QA07_USER['asesora_equipo_b'] );
			qa07_note( $a1, QA07_USER['asesora'], 'NOTA-PRIVADA-A1 llamar al 3105550101' );
			qa07_note( $a2, QA07_USER['asesora_b'], 'NOTA-PRIVADA-A2' );
			qa07_note( $b1, QA07_USER['asesora_equipo_b'], 'NOTA-PRIVADA-B1 llamar al 3105550102' );
			$GLOBALS['wpdb']->query( 'UPDATE `' . qa07_table( 'threads' ) . "` SET team_id=2 WHERE id='{$b1}'" );
			$list    = array( 'operation' => 'Inbox_list', 'method' => 'GET', 'path' => '/threads' );
			$changes = array( 'operation' => 'Inbox_changes', 'method' => 'GET', 'path' => '/changes' );
			$get     = array( 'operation' => 'Inbox_get', 'method' => 'GET', 'path' => '/threads/{thread_id}' );
			$history = array( 'operation' => 'Inbox_history', 'method' => 'GET', 'path' => '/threads/{thread_id}/messages' );
			$notes   = array( 'operation' => 'Notes_list', 'method' => 'GET', 'path' => '/threads/{thread_id}/notes' );
			$send    = array( 'operation' => 'Inbox_send', 'method' => 'POST', 'path' => '/threads/{thread_id}/messages' );
			$ids     = static fn( array $data ): array => array_column( $data['items'] ?? array(), 'id' );

			// La asesora A ve su hilo. El hilo de su compañera y el del equipo B no aparecen en su lista.
			$mine = qa07_ok( qa07_call( $list, QA07_USER['asesora'], 'valid', null, array(), array(), true ), 200, 'lista de la asesora' );
			qa07_same( $ids( $mine ), array( $a1 ), 'la asesora solo lista su hilo' );
			// La supervisora ve los hilos del equipo A y ninguno del B.
			$sup = qa07_ok( qa07_call( $list, QA07_USER['supervisora'], 'valid', null, array(), array(), true ), 200, 'lista de la supervisora' );
			$got = $ids( $sup );
			sort( $got );
			$want = array( $a1, $a2 );
			sort( $want );
			qa07_same( $got, $want, 'la supervisora lista los dos hilos del equipo A y ninguno del B' );
			$admin = qa07_ok( qa07_call( $list, QA07_USER['administradora'], 'valid', null, array(), array(), true ), 200, 'lista de la administradora' );
			qa07_check( ! in_array( $b1, $ids( $admin ), true ), 'ni la administradora lista el hilo del equipo B' );
			// Buscar por el texto del hilo ajeno no lo encuentra.
			$found = qa07_ok( qa07_call( $list, QA07_USER['administradora'], 'valid', null, array( 'query' => 'tónico' ), array(), true ), 200, 'búsqueda' );
			qa07_same( $ids( $found ), array(), 'buscar el texto del equipo B no devuelve nada' );

			// Cambios: ninguna entrada del hilo B ni de las notas de otra persona.
			foreach ( array( 'asesora', 'asesora_b', 'supervisora', 'administradora' ) as $role ) {
				$feed = qa07_ok( qa07_call( $changes, QA07_USER[ $role ], 'valid', null, array( 'limit' => '50' ), array(), true ), 200, 'cambios de ' . $role );
				$text = json_encode( $feed );
				qa07_check( ! str_contains( $text, $b1 ), 'cambios de ' . $role . ' sin el hilo del equipo B' );
				foreach ( $feed['items'] as $item ) {
					if ( 'note' === $item['entity'] ) {
						$owner = (string) $GLOBALS['wpdb']->get_var( 'SELECT owner_id FROM `' . qa07_table( 'threads' ) . "` WHERE id='{$item['thread_id']}'" );
						qa07_same( (string) QA07_USER[ $role ], $owner, 'cambios de ' . $role . ': solo avisos de nota de sus propios hilos' );
					}
				}
			}

			// Hilo ajeno del equipo B: ninguna lectura ni escritura, ni con el identificador a la mano.
			foreach ( array( 'asesora', 'supervisora', 'administradora', 'asesora_b' ) as $role ) {
				foreach ( array( $get, $history, $notes ) as $row ) {
					qa07_error( qa07_call( $row, QA07_USER[ $role ], 'valid', null, array(), array( 'thread_id' => $b1 ), true ), 'not_found', 404, $row['operation'] . ' ' . $role . ' sobre el equipo B' );
				}
				qa07_error( qa07_call( $send, QA07_USER[ $role ], 'valid', array( 'version' => 1, 'text' => 'intruso' ), array(), array( 'thread_id' => $b1 ), true ), 'not_found', 404, 'enviar ' . $role . ' al equipo B' );
			}
			qa07_same( qa07_count( 'messages', "thread_id='{$b1}' AND author='agent' AND kind<>'note'" ), 0, 'nadie respondió al hilo del equipo B' );

			// Notas: solo la responsable las lee. La supervisora y la administradora leen el historial sin notas.
			$own_notes = qa07_ok( qa07_call( $notes, QA07_USER['asesora'], 'valid', null, array(), array( 'thread_id' => $a1 ), true ), 200, 'notas de la responsable' );
			qa07_check( str_contains( json_encode( $own_notes ), 'NOTA-PRIVADA-A1' ), 'la responsable lee su nota' );
			foreach ( array( 'asesora_b', 'supervisora', 'administradora', 'cliente' ) as $role ) {
				qa07_error( qa07_call( $notes, QA07_USER[ $role ], 'valid', null, array(), array( 'thread_id' => $a1 ), true ), 'forbidden', 403, 'notas de A1 para ' . $role );
			}
			foreach ( array( 'supervisora', 'administradora' ) as $role ) {
				$page = qa07_ok( qa07_call( $history, QA07_USER[ $role ], 'valid', null, array(), array( 'thread_id' => $a1 ), true ), 200, 'historial de ' . $role );
				qa07_check( ! str_contains( json_encode( $page ), 'NOTA-PRIVADA' ) && ! str_contains( json_encode( $page ), '3105550101' ), 'el historial de ' . $role . ' no trae notas' );
			}
			$page = qa07_ok( qa07_call( $history, QA07_USER['asesora'], 'valid', null, array(), array( 'thread_id' => $a1 ), true ), 200, 'historial de la responsable' );
			qa07_check( ! str_contains( json_encode( $page ), 'NOTA-PRIVADA' ), 'el historial de la responsable tampoco mezcla las notas' );
			qa07_check( str_contains( json_encode( $page ), 'sérum' ) || str_contains( json_encode( $page ), 's\u00e9rum' ), 'el historial sí trae el mensaje de la clienta' );
			// Quien puede leer y asignar pero no tiene el permiso de notas: ni avisos de nota en los cambios, ni las notas por ninguna ruta.
			$no_notes = qa07_user_with( array( 'bsc_chat_read', 'bsc_chat_assign' ) );
			$feed     = qa07_ok( qa07_call( $changes, $no_notes, 'valid', null, array( 'limit' => '50' ), array(), true ), 200, 'cambios sin permiso de notas' );
			qa07_check( array() !== $feed['items'], 'hay cambios que mostrar a quien lee y asigna' );
			qa07_same( array_values( array_intersect( array_column( $feed['items'], 'entity' ), array( 'note' ) ) ), array(), 'sin el permiso de notas no hay avisos de nota en los cambios' );
			qa07_error( qa07_call( $notes, $no_notes, 'valid', null, array(), array( 'thread_id' => $a1 ), true ), 'forbidden', 403, 'notas sin el permiso de notas' );
			$page = qa07_ok( qa07_call( $history, $no_notes, 'valid', null, array(), array( 'thread_id' => $a1 ), true ), 200, 'historial sin permiso de notas' );
			qa07_same( qa07_leaks( $page, array( 'NOTA-PRIVADA' ) ), array(), 'el historial sin permiso de notas no trae notas' );
			// La responsable de un hilo con notas a la que luego se le retira el permiso de notas deja de ver sus propias notas.
			$former = qa07_user_with( array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes' ) );
			$mine_t = qa07_thread( 'retiro-notas', 'Mensaje de la clienta', $former );
			qa07_note( $mine_t, $former, 'NOTA-PRIVADA-RETIRO' );
			$GLOBALS['caps'][ $former ] = array( 'bsc_chat_read', 'bsc_chat_reply' );
			$feed = qa07_ok( qa07_call( $changes, $former, 'valid', null, array( 'limit' => '50' ), array(), true ), 200, 'cambios tras retirar notas' );
			qa07_check( in_array( $mine_t, array_column( $feed['items'], 'thread_id' ), true ), 'sigue viendo los cambios de su hilo' );
			qa07_same( array_values( array_intersect( array_column( $feed['items'], 'entity' ), array( 'note' ) ) ), array(), 'retirado el permiso, los avisos de nota desaparecen de los cambios' );
			qa07_error( qa07_call( $notes, $former, 'valid', null, array(), array( 'thread_id' => $mine_t ), true ), 'forbidden', 403, 'notas de su hilo sin el permiso' );
		},
	);

	$scenarios += array(
		// ------------------------------------------------------ Un recibo repetido no abre lo que el permiso ya cerró
		'recibos'           => static function (): void {
			$send   = array( 'operation' => 'Inbox_send', 'method' => 'POST', 'path' => '/threads/{thread_id}/messages' );
			$assign = array( 'operation' => 'Inbox_assign', 'method' => 'POST', 'path' => '/threads/{thread_id}/assign' );
			$get    = array( 'operation' => 'Inbox_get', 'method' => 'GET', 'path' => '/threads/{thread_id}' );
			$t      = qa07_thread( 'recibo', 'Quiero un sérum', QA07_USER['asesora'] );
			$params = array( 'thread_id' => $t );
			$count  = static fn(): int => qa07_count( 'messages', "thread_id='{$t}' AND author='agent' AND kind='text'" );
			$key    = qa07_uuid();
			$body   = array( 'version' => qa07_version( $t ), 'text' => 'Hola, te ayudo con el sérum' );
			$first  = qa07_ok( qa07_call( $send, QA07_USER['asesora'], 'valid', $body, array(), $params, true, $key ), 202, 'primer envío' );
			qa07_same( $count(), 1, 'un mensaje de la asesora' );
			// La misma persona repite la misma petición: mismo resultado y ningún mensaje de más.
			$again = qa07_ok( qa07_call( $send, QA07_USER['asesora'], 'valid', $body, array(), $params, true, $key ), 202, 'repetición' );
			qa07_same( $again, $first, 'la repetición devuelve el mismo recibo' );
			qa07_same( $count(), 1, 'la repetición no duplica el mensaje' );
			// Otra persona con la misma llave y el mismo cuerpo no recibe el recibo ajeno.
			foreach ( array( 'asesora_b', 'supervisora', 'administradora', 'cliente', 'asesora_equipo_b' ) as $role ) {
				$reply = qa07_call( $send, QA07_USER[ $role ], 'valid', $body, array(), $params, true, $key );
				qa07_error( $reply, 'forbidden', 403, 'recibo ajeno con la llave de otra persona (' . $role . ')' );
				qa07_check( ! str_contains( json_encode( $reply ), 'sérum' ), 'el error no devuelve el contenido del recibo' );
			}
			qa07_same( $count(), 1, 'ninguna repetición ajena escribió' );
			// Cambio de responsable con el panel abierto: la asesora anterior ya no entra, ni con su llave anterior.
			qa07_ok( qa07_call( $assign, QA07_USER['administradora'], 'valid', array( 'version' => qa07_version( $t ), 'assignee_id' => QA07_USER['asesora_b'] ), array(), $params, true ), 200, 'reasignación' );
			qa07_error( qa07_call( $send, QA07_USER['asesora'], 'valid', $body, array(), $params, true, $key ), 'forbidden', 403, 'la llave anterior no vale tras reasignar' );
			qa07_error( qa07_call( $send, QA07_USER['asesora'], 'valid', array( 'version' => qa07_version( $t ), 'text' => 'otra' ), array(), $params, true ), 'forbidden', 403, 'la asesora anterior no responde' );
			qa07_error( qa07_call( $get, QA07_USER['asesora'], 'valid', null, array(), $params, true ), 'forbidden', 403, 'la asesora anterior no lee el hilo' );
			$read = qa07_call( $get, QA07_USER['asesora_b'], 'valid', null, array(), $params, true );
			qa07_ok( $read, 200, 'la nueva responsable lee' );
			qa07_same( $read->headers['Cache-Control'] ?? null, 'no-store', 'las lecturas no se guardan en caché' );
			qa07_same( $count(), 1, 'nada se escribió tras reasignar' );
			// Cambio de equipo con el panel abierto: el hilo desaparece para todas, también con la llave vieja.
			$GLOBALS['wpdb']->query( 'UPDATE `' . qa07_table( 'threads' ) . "` SET team_id=2 WHERE id='{$t}'" );
			foreach ( array( 'asesora', 'asesora_b', 'supervisora', 'administradora' ) as $role ) {
				qa07_error( qa07_call( $get, QA07_USER[ $role ], 'valid', null, array(), $params, true ), 'not_found', 404, 'lectura tras el cambio de equipo (' . $role . ')' );
				qa07_error( qa07_call( $send, QA07_USER[ $role ], 'valid', $body, array(), $params, true, $key ), 'not_found', 404, 'llave vieja tras el cambio de equipo (' . $role . ')' );
			}
			qa07_same( $count(), 1, 'nada se escribió tras el cambio de equipo' );
		},

		// ------------------------------------------------------ Retiro de permisos con una tarea pendiente
		'retiro'            => static function (): void {
			$send    = array( 'operation' => 'Inbox_send', 'method' => 'POST', 'path' => '/threads/{thread_id}/messages' );
			$resolve = array( 'operation' => 'Inbox_resolve', 'method' => 'POST', 'path' => '/threads/{thread_id}/resolve' );
			$get     = array( 'operation' => 'Inbox_get', 'method' => 'GET', 'path' => '/threads/{thread_id}' );
			$notes   = array( 'operation' => 'Notes_list', 'method' => 'GET', 'path' => '/threads/{thread_id}/notes' );
			$list    = array( 'operation' => 'Inbox_list', 'method' => 'GET', 'path' => '/threads' );
			$t       = qa07_thread( 'retiro', 'Necesito ayuda con mi pedido', QA07_USER['asesora'] );
			$params  = array( 'thread_id' => $t );
			$key     = qa07_uuid();
			$body    = array( 'version' => qa07_version( $t ), 'text' => 'Te ayudo ahora' );
			qa07_ok( qa07_call( $send, QA07_USER['asesora'], 'valid', $body, array(), $params, true, $key ), 202, 'envío con tarea pendiente' );
			$pending = qa07_count( 'jobs', "state='pending'" );
			qa07_check( $pending >= 1, 'queda una tarea pendiente' );
			$state = $GLOBALS['wpdb']->get_row( 'SELECT state,version,owner_id FROM `' . qa07_table( 'threads' ) . "` WHERE id='{$t}'" );
			// 1) Se le retira poder responder y anotar, pero conserva leer.
			$GLOBALS['caps'][ QA07_USER['asesora'] ] = array( 'bsc_chat_read' );
			qa07_error( qa07_call( $resolve, QA07_USER['asesora'], 'valid', array( 'version' => qa07_version( $t ) ), array(), $params, true ), 'forbidden', 403, 'resolver sin responder' );
			qa07_error( qa07_call( $send, QA07_USER['asesora'], 'valid', array( 'version' => qa07_version( $t ), 'text' => 'otra' ), array(), $params, true ), 'forbidden', 403, 'responder sin permiso' );
			qa07_error( qa07_call( $send, QA07_USER['asesora'], 'valid', $body, array(), $params, true, $key ), 'forbidden', 403, 'la llave anterior no vale sin permiso' );
			qa07_error( qa07_call( $notes, QA07_USER['asesora'], 'valid', null, array(), $params, true ), 'forbidden', 403, 'notas sin permiso' );
			qa07_ok( qa07_call( $get, QA07_USER['asesora'], 'valid', null, array(), $params, true ), 200, 'leer sigue permitido' );
			// 2) Se le retira todo: ni leer ni listar.
			$GLOBALS['caps'][ QA07_USER['asesora'] ] = array();
			qa07_error( qa07_call( $get, QA07_USER['asesora'], 'valid', null, array(), $params, true ), 'forbidden', 403, 'sin permisos no lee' );
			qa07_error( qa07_call( $list, QA07_USER['asesora'], 'valid', null, array(), array(), true ), 'forbidden', 403, 'sin permisos no lista' );
			// 3) Se cierra su sesión aunque conserve los permisos.
			$GLOBALS['caps'][ QA07_USER['asesora'] ] = qa07_users()[ QA07_USER['asesora'] ];
			$GLOBALS['revoked'][ QA07_USER['asesora'] ] = true;
			qa07_error( qa07_call( $get, QA07_USER['asesora'], 'valid', null, array(), $params, true ), 'forbidden', 403, 'sesión cerrada no lee' );
			qa07_error( qa07_call( $send, QA07_USER['asesora'], 'valid', $body, array(), $params, true, $key ), 'forbidden', 403, 'sesión cerrada no repite' );
			qa07_error( qa07_call( $list, QA07_USER['asesora'], 'valid', null, array(), array(), true ), 'forbidden', 403, 'sesión cerrada no lista' );
			// Nada cambió en el hilo ni en la cola por los intentos rechazados.
			$after = $GLOBALS['wpdb']->get_row( 'SELECT state,version,owner_id FROM `' . qa07_table( 'threads' ) . "` WHERE id='{$t}'" );
			qa07_same( $after, $state, 'el hilo quedó como estaba' );
			qa07_same( qa07_count( 'jobs', "state='pending'" ), $pending, 'la cola quedó como estaba' );
			qa07_same( qa07_count( 'messages', "thread_id='{$t}' AND author='agent' AND kind='text'" ), 1, 'un solo mensaje de la asesora' );
		},
	);

	// Datos personales sintéticos. Ninguno es de una persona real: números del rango de pruebas y dominio example.test.
	$canary = array(
		'telefono' => '3105550177',
		'correo'   => 'valentina.canario@example.test',
		'nombre'   => 'Valentina Canario',
		'direccion' => 'Calle 77 # 12-34 Apto 501',
		'nota'     => 'NOTA-INTERNA-UNICA',
	);
	/** Busca el texto en todas las columnas de todas las tablas del módulo. Devuelve `tabla.columna` de cada coincidencia. */
	$scan_db = static function ( array $needles ): array {
		$db    = $GLOBALS['wpdb'];
		$found = array();
		$tables = $db->get_results( "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$db->prefix}bsc_chat_'))='{$db->prefix}bsc_chat_'" );
		foreach ( $tables as $table ) {
			foreach ( $db->get_results( 'SELECT * FROM `' . $table['name'] . '`' ) as $row ) {
				foreach ( $row as $column => $value ) {
					if ( is_string( $value ) && '' !== $value ) {
						foreach ( $needles as $needle ) {
							if ( false !== stripos( $value, $needle ) || false !== stripos( bin2hex( $value ), bin2hex( $needle ) ) ) {
								$found[ substr( $table['name'], strlen( $db->prefix . 'bsc_chat_' ) ) . '.' . $column ] = $needle;
							}
						}
					}
				}
			}
		}
		return $found;
	};

	$scenarios += array(
		// ------------------------------------------------------ Notas, trazas, informes y errores no llevan datos personales
		'saneamiento'       => static function () use ( $canary, $scan_db, $by_scope, $transport, $master, $pass ): void {
			$log = tempnam( sys_get_temp_dir(), 'qa07log' );
			$old = ini_set( 'error_log', $log );
			ini_set( 'log_errors', '1' );
			try {
				$pii   = array( $canary['telefono'], $canary['correo'], $canary['nombre'], $canary['direccion'] );
				$text  = "Hola, soy {$canary['nombre']}. Mi correo es {$canary['correo']}, mi celular {$canary['telefono']} y envío a {$canary['direccion']}.";
				$t     = qa07_thread( 'canario', $text, QA07_USER['asesora'] );
				$params = array( 'thread_id' => $t );
				qa07_note( $t, QA07_USER['asesora'], "{$canary['nota']} confirmar con {$canary['nombre']} al {$canary['telefono']}" );
				$send  = array( 'operation' => 'Inbox_send', 'method' => 'POST', 'path' => '/threads/{thread_id}/messages' );
				qa07_ok( qa07_call( $send, QA07_USER['asesora'], 'valid', array( 'version' => qa07_version( $t ), 'text' => 'Gracias, ya te ayudo.' ), array(), $params, true ), 202, 'respuesta a la clienta' );
				// La clienta escribe de nuevo: el asistente trabaja con el hilo, nunca con la nota.
				Module::receive( array( qa07_event( 'canario', 'evt-canario-2', 'Sigo esperando mi respuesta' ) ) );
				qa07_drain();

				// Controles positivos: el escáner y el detector sí encuentran texto cuando lo hay.
				qa07_same( $scan_db( array( 'whatsapp' ) )['identities.channel'] ?? null, 'whatsapp', 'el escáner encuentra texto en claro de la base' );
				qa07_same( qa07_leaks( array( 'a' => "x " . $canary['correo'] ), array( $canary['correo'], 'otro' ) ), array( $canary['correo'] ), 'el detector encuentra el texto' );
				qa07_check( qa07_count( 'messages', "thread_id='{$t}'" ) >= 4, 'hay mensajes, nota y respuesta guardados' );
				// 1) Nada en claro en ninguna tabla: mensajes y notas van cifrados, las claves van con huella.
				qa07_same( $scan_db( array_merge( $pii, array( $canary['nota'] ) ) ), array(), 'datos personales o texto de notas en claro en la base' );

				// 2) La nota no llega a la clienta ni al transporte.
				foreach ( $transport->sent as $sent ) {
					qa07_same( qa07_leaks( $sent, array_merge( $pii, array( $canary['nota'] ) ) ), array(), 'lo enviado por el transporte no incluye notas ni datos de otra persona' );
				}
				// 3) El historial de lectura (también el de la responsable) no mezcla la nota; las notas solo salen por su ruta.
				$history = array( 'operation' => 'Inbox_history', 'method' => 'GET', 'path' => '/threads/{thread_id}/messages' );
				foreach ( array( 'asesora', 'supervisora', 'administradora' ) as $role ) {
					$page = qa07_ok( qa07_call( $history, QA07_USER[ $role ], 'valid', null, array(), $params, true ), 200, 'historial de ' . $role );
					qa07_same( qa07_leaks( $page, array( $canary['nota'] ) ), array(), 'el historial de ' . $role . ' no trae la nota' );
				}

				// 4) Todas las lecturas globales que no son del chat (informes, auditoría, estado, campañas...) no llevan datos de la clienta.
				$skip  = array( 'Inbox_list', 'Inbox_changes' );
				$seen  = 0;
				foreach ( $by_scope( 'global' ) as $row ) {
					if ( 'GET' !== $row['method'] || in_array( $row['operation'], $skip, true ) ) {
						continue;
					}
					$params_row = qa07_params( $row, $t );
					$reply      = qa07_call( $row, QA07_USER['administradora'], 'valid', null, qa07_query( $row ), $params_row, true );
					if ( $reply instanceof WP_REST_Response ) {
						++$seen;
					}
					qa07_same( qa07_leaks( $reply instanceof WP_REST_Response ? $reply->data : $reply, array_merge( $pii, array( $canary['nota'], 'canario', $t, base64_encode( $master ), bin2hex( $master ), (string) $pass ) ) ), array(), $row['operation'] . ' no debe devolver datos de la clienta ni secretos' );
				}
				qa07_check( $seen >= 12, 'lecturas globales respondidas: ' . $seen );

				// 5) Los errores no repiten el cuerpo recibido.
				foreach ( array( array( 'asesora_b', 403 ), array( 'cliente', 403 ), array( 'asesora_equipo_b', 403 ) ) as $case ) {
					$bad = qa07_call( $send, QA07_USER[ $case[0] ], 'valid', array( 'version' => 1, 'text' => "intento de {$canary['nombre']} {$canary['correo']}" ), array(), $params, true );
					qa07_error( $bad, 'forbidden', $case[1], 'envío ajeno de ' . $case[0] );
					qa07_same( qa07_leaks( $bad, array( $canary['nombre'], $canary['correo'] ) ), array(), 'el error 403 no repite el cuerpo' );
				}
				$invalid = qa07_call( $send, QA07_USER['asesora'], 'valid', array( 'version' => 'x', 'text' => $canary['correo'] ), array(), $params, true );
				qa07_error( $invalid, 'invalid_request', 400, 'cuerpo inválido' );
				qa07_same( qa07_leaks( $invalid, array( $canary['correo'] ) ), array(), 'el error 400 no repite el cuerpo' );
				$gone = qa07_call( $send, QA07_USER['asesora'], 'valid', array( 'version' => 1, 'text' => $canary['telefono'] ), array(), array( 'thread_id' => qa07_uuid() ), true );
				qa07_same( qa07_leaks( $gone, array( $canary['telefono'] ) ), array(), 'el error 404 no repite el cuerpo' );

				// 6) La traza del servidor tampoco lleva datos personales ni notas.
				$trace = (string) file_get_contents( $log );
				qa07_same( qa07_leaks( $trace, array_merge( $pii, array( $canary['nota'] ) ) ), array(), 'el registro de errores del servidor no lleva datos personales' );
				// 7) Lo anterior no cambió lo almacenado.
				qa07_same( $scan_db( array_merge( $pii, array( $canary['nota'] ) ) ), array(), 'tras todas las consultas sigue sin haber datos en claro' );
			} finally {
				ini_set( 'error_log', false === $old ? '' : $old );
				@unlink( $log );
			}
		},

		// ------------------------------------------------------ Informes y exportación CSV: cifras agregadas, sin personas ni fórmulas
		'informes'          => static function () use ( $canary, $scan_db ): void {
			$pii = array( $canary['telefono'], $canary['correo'], $canary['nombre'], $canary['direccion'], 'canario' );
			$t   = qa07_thread( 'informe', "Soy {$canary['nombre']}, escribo a {$canary['correo']} o al {$canary['telefono']}", QA07_USER['asesora'] );
			qa07_note( $t, QA07_USER['asesora'], "{$canary['nota']} {$canary['correo']}" );
			$get    = array( 'operation' => 'Reports_get', 'method' => 'GET', 'path' => '/reports/{kind}' );
			$export = array( 'operation' => 'Reports_export', 'method' => 'GET', 'path' => '/reports/{kind}/export' );
			$audit  = array( 'operation' => 'Audit_list', 'method' => 'GET', 'path' => '/audit' );
			// Los días del informe son de Bogotá: con la fecha UTC, desde las 19:00 el «mañana» quedaría dos días adelante.
			$bogota = new DateTimeImmutable( 'today', new DateTimeZone( 'America/Bogota' ) );
			$range  = array( 'from' => $bogota->modify( '-6 days' )->format( 'Y-m-d' ), 'until' => $bogota->modify( '+1 day' )->format( 'Y-m-d' ) );
			foreach ( array( 'campaigns', 'service', 'products', 'hours', 'comments' ) as $kind ) {
				$p     = array( 'kind' => $kind );
				$query = $range + ( 'campaigns' === $kind ? array() : array( 'channel' => 'whatsapp' ) );
				// Quien solo lee o solo gestiona no exporta; quien monitorea y gestiona, sí.
				foreach ( array( 'asesora', 'supervisora', 'cliente' ) as $role ) {
					qa07_error( qa07_call( $export, QA07_USER[ $role ], 'valid', null, $query, $p, true ), 'forbidden', 403, 'exportar ' . $kind . ' con ' . $role );
				}
				// La supervisora consulta el informe, pero no tiene `configure` para exportarlo.
				$report = qa07_call( $get, QA07_USER['supervisora'], 'valid', null, $query, $p, true );
				qa07_ok( $report, 200, 'informe ' . $kind );
				qa07_same( qa07_leaks( $report->data, $pii ), array(), 'informe ' . $kind . ' sin datos personales' );
				qa07_same( qa07_leaks( $report->data, array( $t ) ), array(), 'informe ' . $kind . ' sin identificadores de hilo' );
				qa07_same( $report->headers['Cache-Control'] ?? null, 'no-store', 'informe ' . $kind . ' sin caché' );
				$file = qa07_call( $export, QA07_USER['administradora'], 'valid', null, $query, $p, true );
				qa07_ok( $file, 200, 'exportación ' . $kind );
				$csv = (string) ( $file->data['csv'] ?? '' );
				qa07_check( count( explode( "\r\n", rtrim( $csv, "\r\n" ) ) ) >= 2, 'el CSV de ' . $kind . ' trae encabezado y al menos una fila' );
				qa07_same( qa07_leaks( $csv, $pii ), array(), 'CSV ' . $kind . ' sin datos personales' );
				qa07_check( 1 !== preg_match( '/@|:\/\/|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-/i', $csv ), 'CSV ' . $kind . ' sin correos, enlaces ni identificadores' );
				foreach ( explode( "\r\n", rtrim( $csv, "\r\n" ) ) as $i => $line ) {
					foreach ( str_getcsv( $line, ',', '"', '' ) as $cell ) {
						qa07_check( 1 !== preg_match( '/^[=+@\t\r]/', (string) $cell ) && ( 1 !== preg_match( '/^-/', (string) $cell ) || is_numeric( $cell ) ), 'CSV ' . $kind . ' línea ' . $i . ': una celda empieza como fórmula: ' . $cell );
					}
				}
				qa07_same( 'text/csv; charset=utf-8', $file->data['content_type'] ?? null, 'tipo del CSV' );
			}
			// La exportación deja constancia sin datos personales; la lista de auditoría la ve solo quien gestiona.
			$trail = qa07_ok( qa07_call( $audit, QA07_USER['administradora'], 'valid', null, array(), array(), true ), 200, 'auditoría' );
			qa07_same( qa07_leaks( $trail, $pii ), array(), 'la auditoría no lleva datos personales' );
			foreach ( array( 'asesora', 'supervisora', 'cliente' ) as $role ) {
				qa07_error( qa07_call( $audit, QA07_USER[ $role ], 'valid', null, array(), array(), true ), 'forbidden', 403, 'auditoría para ' . $role );
			}
			qa07_same( $scan_db( $pii ), array(), 'nada en claro tras generar informes' );
		},
	);

	$scenarios += array(
		// ------------------------------------------------------ Borrado y exportación de una titular: solo quien administra la privacidad, solo esa persona
		'borrado'           => static function () use ( $canary, $scan_db ): void {
			$own   = array( $canary['telefono'], $canary['correo'], $canary['nombre'], $canary['direccion'], $canary['nota'] );
			$other = 'CANARIO-43-UNICO';
			$t42   = qa07_thread( 'c42', "Soy {$canary['nombre']}, mi correo {$canary['correo']}, mi celular {$canary['telefono']}, envío a {$canary['direccion']}", QA07_USER['asesora'] );
			// El detector busca subcadenas. «c43» también puede aparecer en el UUID aleatorio de la titular.
			$foreign_sender = 'remitente-externa-43-qa07';
			$t43   = qa07_thread( $foreign_sender, "Mensaje de otra clienta {$other}", QA07_USER['asesora_b'] );
			qa07_note( $t42, QA07_USER['asesora'], "{$canary['nota']} confirmar con {$canary['nombre']}" );
			$db = $GLOBALS['wpdb'];
			foreach ( array( $t42 => 42, $t43 => 43 ) as $thread => $customer ) {
				$identity = (string) $db->get_var( 'SELECT identity_id FROM `' . qa07_table( 'threads' ) . "` WHERE id='{$thread}'" );
				qa07_check( 1 === $db->query( 'UPDATE `' . qa07_table( 'identities' ) . "` SET customer_id={$customer}, verified_at=UTC_TIMESTAMP(6) WHERE id='{$identity}'" ), 'identidad verificada de la clienta ' . $customer );
			}
			$eraser   = Module::privacy_erasers( array() )['bsc-chat']['callback'] ?? null;
			$exporter = Module::privacy_exporters( array() )['bsc-chat']['callback'] ?? null;
			qa07_check( is_callable( $eraser ) && is_callable( $exporter ), 'el módulo registra exportador y borrador de privacidad' );
			$before = array( qa07_count( 'messages' ), qa07_count( 'threads' ), qa07_count( 'identities' ) );
			// Ni las asesoras, ni la supervisora, ni la administradora del chat, ni la clienta: solo quien tiene los permisos de privacidad de WordPress.
			foreach ( array( 'cliente', 'asesora', 'supervisora', 'administradora', 'asesora_equipo_b' ) as $role ) {
				$GLOBALS['user'] = QA07_USER[ $role ];
				foreach ( array( 'borrar' => $eraser, 'exportar' => $exporter ) as $what => $callback ) {
					try {
						$callback( 'ana@example.test', 1 );
						throw new LogicException( 'QA07: ' . $role . ' pudo ' . $what . ' datos personales' );
					} catch ( RuntimeException $error ) {
						qa07_same( $error->getMessage(), 'privacy_forbidden', $role . ' no puede ' . $what );
					}
				}
			}
			qa07_same( array( qa07_count( 'messages' ), qa07_count( 'threads' ), qa07_count( 'identities' ) ), $before, 'nada cambió tras los intentos rechazados' );
			$GLOBALS['user'] = QA07_USER['privacidad'];
			$export = $exporter( 'ana@example.test', 1 );
			qa07_same( qa07_leaks( $export, array( $other, $foreign_sender, $t43 ) ), array(), 'la exportación de una titular no incluye a otra' );
			qa07_same( qa07_leaks( $export, array( $canary['nota'] ) ), array(), 'la exportación no incluye las notas internas' );
			qa07_same( qa07_leaks( $export, array( $t43 ) ), array(), 'la exportación no incluye el hilo de otra clienta' );
			$unknown = $exporter( 'nadie@example.test', 1 );
			qa07_same( qa07_leaks( $unknown, array( $other, $canary['correo'], $t42, $t43 ) ), array(), 'un correo desconocido no exporta datos de nadie' );
			$erased = $eraser( 'ana@example.test', 1 );
			qa07_check( is_array( $erased ), 'el borrador responde' );
			// Solo desaparece lo de la titular. La huella seudónima del hilo queda a propósito (conserva las bajas): sin mensajes ni perfil ni vínculo.
			$identity42 = (string) $db->get_var( 'SELECT identity_id FROM `' . qa07_table( 'threads' ) . "` WHERE id='{$t42}'" );
			qa07_same( qa07_count( 'messages', "thread_id='{$t42}'" ), 0, 'los mensajes y notas de la titular se borraron' );
			qa07_same( qa07_count( 'identities', 'customer_id=42' ), 0, 'ya no hay identidad vinculada a la titular' );
			qa07_same( $db->get_row( 'SELECT profile_cipher, customer_id, verified_at FROM `' . qa07_table( 'identities' ) . "` WHERE id='{$identity42}'" ), array( 'profile_cipher' => '', 'customer_id' => null, 'verified_at' => null ), 'el perfil de la titular quedó vacío y sin vínculo' );
			qa07_same( qa07_count( 'events', "thread_id='{$t42}' AND payload_cipher IS NOT NULL" ), 0, 'los hechos de la titular perdieron su contenido' );
			qa07_same( qa07_count( 'jobs', "thread_id='{$t42}' AND state IN ('pending','leased','held')" ), 0, 'no queda trabajo pendiente de la titular' );
			qa07_same( qa07_count( 'threads', "id='{$t43}'" ), 1, 'el hilo de la otra clienta sigue' );
			qa07_check( qa07_count( 'messages', "thread_id='{$t43}'" ) >= 1, 'los mensajes de la otra clienta siguen' );
			qa07_same( qa07_count( 'identities', 'customer_id=43' ), 1, 'la identidad de la otra clienta sigue' );
			// Ningún residuo de su texto en ninguna tabla.
			qa07_same( $scan_db( $own ), array(), 'residuos de la titular tras el borrado' );
			// Repetir el borrado, o borrar un correo sin cuenta, no toca a nadie.
			$left = array( qa07_count( 'messages' ), qa07_count( 'threads' ), qa07_count( 'identities' ) );
			$eraser( 'ana@example.test', 1 );
			$eraser( 'nadie@example.test', 1 );
			qa07_same( array( qa07_count( 'messages' ), qa07_count( 'threads' ), qa07_count( 'identities' ) ), $left, 'borrar de nuevo o sin cuenta no toca a otras personas' );
			$GLOBALS['user'] = 0;
		},

		// ------------------------------------------------------ Webhooks: públicos por diseño, autenticados por firma; sin eco de datos
		'webhooks'          => static function () use ( $rows, $canary ): void {
			$saved             = $GLOBALS['routes'];
			$GLOBALS['routes'] = array();
			try {
				require_once dirname( __DIR__ ) . '/Fakes/FixedClock.php';
				$clock   = new \BSC\Chat\Tests\Fakes\FixedClock( new DateTimeImmutable( '2026-01-01T00:00:00Z' ) );
				$net     = static function (): array {
					throw new RuntimeException( 'network_forbidden' );
				};
				$wa      = new \BSC\Chat\Infrastructure\Meta\WhatsApp( new \BSC\Chat\Infrastructure\Meta\Transport( 'whatsapp', 'v22.0', array( 'phone-test' => array( 'destination' => '12345', 'token' => 'out-test' ) ), $clock, $net ) );
				$ig      = new \BSC\Chat\Infrastructure\Meta\Instagram( new \BSC\Chat\Infrastructure\Meta\Transport( 'instagram', 'v22.0', array( 'ig-test' => array( 'destination' => '54321', 'token' => 'out-ig' ) ), $clock, $net ) );
				$batches = array();
				$control = new \BSC\Chat\Http\WebhookController(
					array(
						'whatsapp'  => array( 'adapter' => $wa, 'accounts' => array( 'phone-test' => array( 'verify_token' => 'verify-wa', 'app_secret' => 'secret-wa', 'waba_id' => 'waba-test' ) ) ),
						'instagram' => array( 'adapter' => $ig, 'accounts' => array( 'ig-test' => array( 'verify_token' => 'verify-ig', 'app_secret' => 'secret-ig', 'waba_id' => null ) ) ),
					),
					static function ( array $events ) use ( &$batches ): void {
						$batches[] = $events;
					}
				);
				$control->register();
				// Las cuatro operaciones Meta_* de la matriz son exactamente las rutas que registra el controlador.
				$expected = array();
				foreach ( $rows as $row ) {
					if ( 'webhook' === $row['access'] ) {
						$expected[] = $row['method'] . ' ' . $row['path'];
					}
				}
				$actual = array_keys( $GLOBALS['routes'] );
				sort( $expected );
				sort( $actual );
				qa07_same( $actual, $expected, 'rutas de webhook registradas frente a la matriz' );
				foreach ( $GLOBALS['routes'] as $key => $args ) {
					qa07_same( $args['permission_callback'], '__return_true', $key . ': pública por diseño, la autenticación es la firma' );
				}
				$route = static function ( string $method, string $path, string $body = '', string $signature = '', array $query = array() ): WP_REST_Response {
					$binding = $GLOBALS['routes'][ $method . ' ' . $path ];
					return $binding['callback']( new WP_REST_Request( $method, '/bsc-chat/v1' . $path, array(), array(), $query, '', '', array( 'x-hub-signature-256' => $signature ), 'GET' === $method ? '' : $body ) );
				};
				$sign = static fn( string $body, string $secret ): string => 'sha256=' . hash_hmac( 'sha256', $body, $secret );
				$pii  = array( $canary['telefono'], $canary['correo'], $canary['nombre'], 'verify-wa', 'secret-wa', 'verify-ig', 'secret-ig' );

				// Verificación de la suscripción.
				$ok = $route( 'GET', '/webhooks/whatsapp', '', '', array( 'hub_mode' => 'subscribe', 'hub_verify_token' => 'verify-wa', 'hub_challenge' => '001234' ) );
				qa07_same( array( $ok->status, $ok->data ), array( 200, '001234' ), 'reto válido' );
				foreach ( array( array( 'verify-ig', 'token de otro canal' ), array( 'adivinado', 'token adivinado' ), array( '', 'token vacío' ) ) as $case ) {
					$no = $route( 'GET', '/webhooks/whatsapp', '', '', array( 'hub_mode' => 'subscribe', 'hub_verify_token' => $case[0], 'hub_challenge' => 'reto-secreto' ) );
					qa07_same( array( $no->status, $no->data ), array( 403, array( 'code' => 'forbidden' ) ), $case[1] );
					qa07_same( qa07_leaks( $no->data, array( 'verify-wa', 'reto-secreto' ) ), array(), $case[1] . ' no devuelve nada secreto' );
				}

				// Entrega de un lote con datos de la clienta en el texto.
				$batch = array(
					'object' => 'whatsapp_business_account',
					'entry'  => array( array( 'id' => 'waba-test', 'changes' => array( array( 'field' => 'messages', 'value' => array(
						'metadata' => array( 'phone_number_id' => 'phone-test' ),
						'messages' => array( array( 'id' => 'msg-qa07', 'from' => $canary['telefono'], 'timestamp' => '1767225500', 'type' => 'text', 'text' => array( 'body' => "{$canary['nombre']} {$canary['correo']}" ) ) ),
					) ) ) ) ),
				);
				$body = json_encode( $batch, JSON_THROW_ON_ERROR );
				$bad  = array(
					'sin firma'            => $route( 'POST', '/webhooks/whatsapp', $body, '' ),
					'firma de otra app'    => $route( 'POST', '/webhooks/whatsapp', $body, $sign( $body, 'secret-ig' ) ),
					'cuerpo alterado'      => $route( 'POST', '/webhooks/whatsapp', $body . ' ', $sign( $body, 'secret-wa' ) ),
					'firma mal formada'    => $route( 'POST', '/webhooks/whatsapp', $body, 'sha256=xyz' ),
					'cuenta ajena'         => $route( 'POST', '/webhooks/whatsapp', str_replace( 'phone-test', 'otra-cuenta', $body ), $sign( str_replace( 'phone-test', 'otra-cuenta', $body ), 'secret-wa' ) ),
					'canal equivocado'     => $route( 'POST', '/webhooks/instagram', $body, $sign( $body, 'secret-wa' ) ),
				);
				foreach ( $bad as $label => $response ) {
					qa07_same( array( $response->status, $response->data ), array( 403, array( 'code' => 'forbidden' ) ), $label );
					qa07_same( qa07_leaks( $response->data, $pii ), array(), $label . ' no repite datos' );
					qa07_same( $response->headers['Cache-Control'] ?? null, 'no-store', $label . ' sin caché' );
				}
				qa07_same( $batches, array(), 'ningún rechazo llegó a la cola' );
				$bad_json = $route( 'POST', '/webhooks/whatsapp', '{"texto":"' . $canary['correo'], $sign( '{"texto":"' . $canary['correo'], 'secret-wa' ) );
				qa07_same( array( $bad_json->status, $bad_json->data ), array( 400, array( 'code' => 'invalid_batch' ) ), 'JSON roto con firma válida' );
				$big = $route( 'POST', '/webhooks/whatsapp', str_repeat( 'x', 1048577 ), '' );
				qa07_same( array( $big->status, $big->data ), array( 413, array( 'code' => 'too_large' ) ), 'cuerpo demasiado grande' );
				$good = $route( 'POST', '/webhooks/whatsapp', $body, $sign( $body, 'secret-wa' ) );
				qa07_same( array( $good->status, $good->data ), array( 200, array( 'ok' => true ) ), 'entrega firmada' );
				qa07_same( count( $batches ), 1, 'solo la entrega firmada llegó a la cola' );
				qa07_same( qa07_leaks( $good->data, $pii ), array(), 'la respuesta de éxito no repite datos' );
			} finally {
				$GLOBALS['routes'] = $saved;
			}
		},
	);

	$scenarios += array(
		// ------------------------------------------------------ Acciones internas: la ruta pide leer, cada acción pide su propia capacidad
		'extensiones'       => static function (): void {
			$preview = array( 'operation' => 'Extensions_preview', 'method' => 'POST', 'path' => '/extensions/{action}/preview' );
			$confirm = array( 'operation' => 'Extensions_confirm', 'method' => 'POST', 'path' => '/extensions/{action}/confirm' );
			$list    = array( 'operation' => 'Extensions_list', 'method' => 'GET', 'path' => '/extensions' );
			$keys    = \BSC\Chat\Application\Extensions\ExtensionActions::KEYS;
			$bad     = array();
			foreach ( $keys as $action => $meta ) {
				$cap      = $meta['capability'];
				$only     = qa07_user_with( array( 'bsc_chat_read' ) );
				$others   = qa07_user_with( array_values( array_diff( \BSC\Chat\Admin\Capabilities::ALL, array( $cap ) ) ) );
				$holder   = qa07_user_with( array_values( array_unique( array( 'bsc_chat_read', $cap ) ) ) );
				$params   = array( 'action' => $action );
				$body     = array( 'reference' => 'REF-QA07' );
				$confirmb = $body + array( 'version' => 1, 'token' => 'token-falso', 'key' => qa07_uuid() );
				foreach ( array( 'solo lectura' => $only, 'todas menos ' . $cap => $others, 'cliente' => QA07_USER['cliente'] ) as $label => $user ) {
					foreach ( array( array( $preview, $body ), array( $confirm, $confirmb ) ) as $case ) {
						$result = qa07_call( $case[0], $user, 'valid', $case[1], array(), $params, true );
						try {
							// Sin la capacidad de la acción: 403 (o 403 de la ruta). Nunca una vista previa ni una confirmación.
							qa07_error( $result, 'forbidden', 403, $case[0]['operation'] . ' ' . $action . ' ' . $label );
						} catch ( RuntimeException $error ) {
							$bad[] = $error->getMessage();
						}
					}
				}
				// Quien tiene la capacidad no recibe un 403 (la acción puede estar apagada: 503).
				$ok = qa07_call( $preview, $holder, 'valid', $body, array(), $params, true );
				try {
					qa07_check( ! ( $ok instanceof WP_Error && 403 === qa07_status( $ok ) ), 'la acción ' . $action . ' debe admitir a quien tiene ' . $cap . ' y llegó ' . qa07_label( $ok ) );
				} catch ( RuntimeException $error ) {
					$bad[] = $error->getMessage();
				}
				// El catálogo solo muestra lo que la persona puede hacer.
				$shown = qa07_ok( qa07_call( $list, $only, 'valid', null, array(), array(), true ), 200, 'catálogo con solo lectura' );
				try {
					qa07_same( qa07_leaks( $shown, array( '"' . $action . '"' ) ), array(), 'el catálogo de quien solo lee no lista ' . $action );
				} catch ( RuntimeException $error ) {
					$bad[] = $error->getMessage();
				}
			}
			qa07_same( $bad, array(), 'acciones internas con permiso distinto del esperado' );
		},

		// ------------------------------------------------------ Lo personal de cada persona (filtros y avisos) no se cruza
		'herramientas'      => static function (): void {
			$save   = array( 'operation' => 'Filters_save', 'method' => 'POST', 'path' => '/filters' );
			$list   = array( 'operation' => 'Filters_list', 'method' => 'GET', 'path' => '/filters' );
			$delete = array( 'operation' => 'Filters_delete', 'method' => 'POST', 'path' => '/filters/delete' );
			qa07_ok( qa07_call( $save, QA07_USER['asesora'], 'valid', array( 'name' => 'Mis urgentes de Ana', 'state' => 'waiting' ), array(), array(), true ), 200, 'guardar filtro' );
			$mine   = qa07_ok( qa07_call( $list, QA07_USER['asesora'], 'valid', null, array(), array(), true ), 200, 'mis filtros' );
			$theirs = qa07_ok( qa07_call( $list, QA07_USER['asesora_b'], 'valid', null, array(), array(), true ), 200, 'filtros de otra asesora' );
			qa07_check( str_contains( json_encode( $mine ), 'urgentes de Ana' ), 'la dueña ve su filtro' );
			qa07_same( qa07_leaks( $theirs, array( 'urgentes de Ana' ) ), array(), 'otra asesora no ve el filtro ajeno' );
			qa07_ok( qa07_call( $delete, QA07_USER['asesora_b'], 'valid', array( 'name' => 'Mis urgentes de Ana' ), array(), array(), true ), 200, 'borrar el filtro de otra' );
			qa07_check( str_contains( json_encode( qa07_ok( qa07_call( $list, QA07_USER['asesora'], 'valid', null, array(), array(), true ), 200, 'mis filtros' ) ), 'urgentes de Ana' ), 'borrar «el mismo nombre» desde otra cuenta no toca el filtro ajeno' );
			$sub   = array( 'operation' => 'Notify_subscribe', 'method' => 'POST', 'path' => '/notify/subscriptions' );
			$unsub = array( 'operation' => 'Notify_unsubscribe', 'method' => 'POST', 'path' => '/notify/subscriptions/delete' );
			$endpoint = 'https://fcm.googleapis.com/fcm/send/suscripcion-de-ana';
			qa07_ok( qa07_call( $sub, QA07_USER['asesora'], 'valid', array( 'endpoint' => $endpoint, 'p256dh' => 'clave-publica-falsa', 'auth' => 'auth-falso' ), array(), array(), true ), 200, 'suscripción de Ana' );
			$before = qa07_count( 'notify_subs' );
			qa07_check( $before >= 1, 'la suscripción quedó guardada' );
			qa07_ok( qa07_call( $unsub, QA07_USER['asesora_b'], 'valid', array( 'endpoint' => $endpoint ), array(), array(), true ), 200, 'baja de otra persona' );
			qa07_same( qa07_count( 'notify_subs' ), $before, 'otra persona no puede dar de baja la suscripción ajena' );
			// Lo correcto es no guardar en claro ni el extremo ni las claves de la suscripción. Hallazgo QA07-H01 mientras siga abierto.
			$plain = (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM `' . qa07_table( 'notify_subs' ) . "` WHERE endpoint='{$endpoint}' OR client_key='clave-publica-falsa' OR auth_key='auth-falso'" );
			qa07_finding( 'QA07-H01', $plain > 0, 'el extremo y las claves de la suscripción push no se guardan en claro' );
		},

		// ------------------------------------------------------ Claves de proveedores: se guardan, nunca se devuelven
		'claves'            => static function () use ( $scan_db ): void {
			$secret = 'sk-qa07-CLAVE-FALSA-0123456789';
			$save   = array( 'operation' => 'Providers_save', 'method' => 'PUT', 'path' => '/providers/{provider}' );
			$status = array( 'operation' => 'Providers_status', 'method' => 'GET', 'path' => '/providers' );
			$audit  = array( 'operation' => 'Audit_list', 'method' => 'GET', 'path' => '/audit' );
			$saved  = qa07_call( $save, QA07_USER['administradora'], 'valid', array( 'value' => $secret ), array(), array( 'provider' => 'deepseek' ), true );
			qa07_check( $saved instanceof WP_REST_Response && 200 === $saved->status, 'la clave se guardó: ' . qa07_label( $saved ) );
			qa07_same( qa07_leaks( $saved->data, array( $secret ) ), array(), 'la respuesta de guardar no repite la clave' );
			$private_file = (string) getenv( 'BSC_CHAT_ENV_FILE' );
			qa07_check( str_contains( $private_file, 'qa07-' ) && is_file( $private_file ), 'la clave va al archivo privado temporal de la prueba, no al árbol del tema' );
			foreach ( array( 'administradora' ) as $role ) {
				$reply = qa07_call( $status, QA07_USER[ $role ], 'valid', null, array(), array(), true );
				qa07_same( qa07_leaks( $reply instanceof WP_REST_Response ? $reply->data : $reply, array( $secret ) ), array(), 'el estado no devuelve la clave' );
			}
			$trail = qa07_call( $audit, QA07_USER['administradora'], 'valid', null, array(), array(), true );
			qa07_same( qa07_leaks( $trail instanceof WP_REST_Response ? $trail->data : $trail, array( $secret ) ), array(), 'la auditoría no lleva la clave' );
			$stored = $GLOBALS['wpdb']->get_results( 'SELECT option_name,option_value FROM `' . $GLOBALS['wpdb']->options . '`' );
			qa07_check( array() !== $stored || array() !== $GLOBALS['options'], 'la clave quedó guardada en alguna opción' );
			qa07_same( qa07_leaks( array( $GLOBALS['options'], $stored ), array( $secret ) ), array(), 'la clave no se guarda en claro en las opciones' );
			qa07_same( $scan_db( array( $secret ) ), array(), 'la clave no se guarda en claro en las tablas del módulo' );
			// La supervisora y la asesora no la guardan ni con la capacidad de configurar sola.
			foreach ( array( 'asesora', 'supervisora', 'cliente' ) as $role ) {
				qa07_error( qa07_call( $save, QA07_USER[ $role ], 'valid', array( 'value' => $secret ), array(), array( 'provider' => 'deepseek' ), true ), 'forbidden', 403, 'guardar clave con ' . $role );
			}
			$cfg_only = qa07_user_with( array( 'bsc_chat_read', 'bsc_chat_configure' ) );
			qa07_error( qa07_call( $save, $cfg_only, 'valid', array( 'value' => $secret ), array(), array( 'provider' => 'deepseek' ), true ), 'forbidden', 403, 'configurar sin ser administradora del sitio no guarda claves' );
		},
	);

	$scenarios += array(
		// ------------------------------------------------------ Orden de las comprobaciones y pertenencia a equipo (límites del diseño actual)
		'sondeos'           => static function (): void {
			$get    = array( 'operation' => 'Inbox_get', 'method' => 'GET', 'path' => '/threads/{thread_id}' );
			$create = array( 'operation' => 'Knowledge_create', 'method' => 'POST', 'path' => '/knowledge' );
			$assign = array( 'operation' => 'Inbox_assign', 'method' => 'POST', 'path' => '/threads/{thread_id}/assign' );
			$agents = array( 'operation' => 'Inbox_agents', 'method' => 'GET', 'path' => '/agents' );
			$real   = qa07_thread( 'sondeo', 'Hola', QA07_USER['asesora'] );
			$ghost  = qa07_uuid();
			$cl     = QA07_USER['cliente'];
			// La clienta autenticada sin permisos: ¿distingue un hilo que existe de uno que no?
			$on_real  = qa07_status( qa07_call( $get, $cl, 'valid', null, array(), array( 'thread_id' => $real ) ) );
			$on_ghost = qa07_status( qa07_call( $get, $cl, 'valid', null, array(), array( 'thread_id' => $ghost ) ) );
			// ¿Una petición mal formada llega a validarse antes de comprobar el permiso?
			$valid_body = qa07_status( qa07_call( $create, $cl, 'valid', qa07_body( $create ), array(), array() ) );
			$empty_body = qa07_status( qa07_call( $create, $cl, 'valid', array( 'tema' => 1 ), array(), array() ) );
			qa07_same( array( $on_real, $valid_body ), array( 403, 403 ), 'la clienta sin permisos recibe 403 con un hilo existente y un cuerpo válido' );
			qa07_finding( 'QA07-H02', $on_ghost !== $on_real || $empty_body !== $valid_body, 'quien no tiene permiso recibe el mismo 403 con un objeto existente, inexistente o un cuerpo inválido' );

			// Asignar a una persona sin permisos del chat se rechaza siempre.
			qa07_error( qa07_call( $assign, QA07_USER['administradora'], 'valid', array( 'version' => qa07_version( $real ), 'assignee_id' => $cl ), array(), array( 'thread_id' => $real ), true ), 'forbidden', 403, 'asignar a la clienta' );
			// Con los mismos permisos, una asignación explícita a otro equipo prevalece.
			$GLOBALS['qa07_teams'][ QA07_USER['asesora_equipo_b'] ] = 2;
			$moved = qa07_call( $assign, QA07_USER['administradora'], 'valid', array( 'version' => qa07_version( $real ), 'assignee_id' => QA07_USER['asesora_equipo_b'] ), array(), array( 'thread_id' => $real ), true );
			$listed = str_contains( json_encode( qa07_ok( qa07_call( $agents, QA07_USER['supervisora'], 'valid', null, array(), array(), true ), 200, 'agentes' ) ), '"user_id":' . QA07_USER['asesora_equipo_b'] ) || str_contains( json_encode( qa07_ok( qa07_call( $agents, QA07_USER['supervisora'], 'valid', null, array(), array(), true ), 200, 'agentes' ) ), '"id":' . QA07_USER['asesora_equipo_b'] );
			// La bolsa de compra de un hilo ajeno: el contrato (Sales_quote) pide el permiso de venta y ser la responsable (SEC01: 404 uniforme).
			$quote   = array( 'operation' => 'Sales_quote', 'method' => 'GET', 'path' => '/threads/{thread_id}/cart' );
			$reader  = qa07_user_with( array( 'bsc_chat_read', 'bsc_chat_assign' ) );
			$other_t = qa07_thread( 'bolsa-ajena', 'Quiero comprar un protector', QA07_USER['asesora_b'] );
			$cart    = qa07_call( $quote, $reader, 'valid', null, array(), array( 'thread_id' => $other_t ) );
			qa07_finding( 'QA07-H04', true === $cart, 'quien solo puede leer y asignar no lee la bolsa de compra de un hilo ajeno' );
			qa07_error( $cart, 'not_found', 404, 'quien solo lee y asigna no lee la bolsa ajena' );
			qa07_error( qa07_call( $quote, QA07_USER['asesora'], 'valid', null, array(), array( 'thread_id' => $other_t ) ), 'not_found', 404, 'otra asesora sin asignar no lee la bolsa' );
			qa07_error( $moved, 'forbidden', 403, 'una asesora del equipo B no puede recibir hilos del equipo A' );
			qa07_finding( 'QA07-H03', $listed, 'una asesora del equipo B no puede figurar como candidata de hilos del equipo A' );
			// OPS10: con permisos pero sin pertenencia no se hereda el equipo 1: ni lista, ni lee, ni puede recibir.
			$GLOBALS['qa07_teams'][ QA07_USER['asesora_equipo_b'] ] = false;
			$list = array( 'operation' => 'Inbox_list', 'method' => 'GET', 'path' => '/threads' );
			qa07_error( qa07_call( $list, QA07_USER['asesora_equipo_b'], 'valid', null, array(), array(), true ), 'forbidden', 403, 'sin pertenencia no hay bandeja' );
			qa07_error( qa07_call( $assign, QA07_USER['administradora'], 'valid', array( 'version' => qa07_version( $real ), 'assignee_id' => QA07_USER['asesora_equipo_b'] ), array(), array( 'thread_id' => $real ), true ), 'forbidden', 403, 'sin pertenencia no recibe hilos' );
			unset( $GLOBALS['qa07_teams'] );
		},
	);

	// SEC01 suma sus escenarios a los de esta matriz: se ejecutan en ambos órdenes y con la misma base desechable.
	$scenarios += $GLOBALS['sec01_scenarios'] ?? array();
	foreach ( array( 'directo' => $scenarios, 'inverso' => array_reverse( $scenarios, true ) ) as $order => $run ) {
		foreach ( $run as $label => $scenario ) {
			qa07_reset();
			$GLOBALS['user'] = 0;
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $error->getMessage() . ' [escenario ' . $label . ', orden ' . $order . ']', 0, $error );
			}
		}
	}
	qa07_reset();
	$leftover = 0;
	foreach ( $db->get_results( "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}bsc_chat_'))='{$prefix}bsc_chat_'" ) as $table_row ) {
		$leftover += (int) $db->get_var( 'SELECT COUNT(*) FROM `' . $table_row['name'] . '`' );
	}
	qa07_same( $leftover, 0, 'ninguna fila residual tras ambas pasadas' );
	qa07_check( ! is_file( dirname( __DIR__ ) . '/bsc-chat.env' ), 'la prueba no dejó el archivo privado de claves en el árbol del tema' );
	// Un hallazgo abierto en la matriz que ninguna prueba reproduce es un hallazgo olvidado.
	$open = array_keys( array_filter( $matrix['known_findings'], static fn( array $f ): bool => 'abierto' === ( $f['status'] ?? '' ) ) );
	$seen = array_keys( $GLOBALS['qa07_open_findings'] ?? array() );
	sort( $open );
	sort( $seen );
	qa07_same( $seen, $open, 'hallazgos abiertos de la matriz frente a los reproducidos' );
	echo 'QA07 OK: ' . count( $matrix['routes'] ) . ' filas, ' . count( $registered ) . ' rutas registradas, hallazgos abiertos ' . ( array() === $open ? 'ninguno' : implode( ', ', $open ) ) . "\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'QA07 FALLÓ: ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	// Sin residuos: el directorio temporal de claves y las tablas de este prefijo.
	if ( isset( $env_dir ) && is_dir( $env_dir ) && str_starts_with( basename( $env_dir ), 'qa07-' ) ) {
		foreach ( glob( $env_dir . '/{,.}*', GLOB_BRACE ) ?: array() as $leftover_file ) {
			is_file( $leftover_file ) && unlink( $leftover_file );
		}
		rmdir( $env_dir );
	}
	if ( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ) ) {
		$result = $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_NUM ) : array() as $dropped ) {
			$connection->query( 'DROP TABLE IF EXISTS `' . $dropped[0] . '`' );
		}
		$left = $connection->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		if ( $left instanceof mysqli_result && 0 !== (int) $left->fetch_row()[0] ) {
			fwrite( STDERR, "QA07: quedaron tablas del prefijo\n" );
			$exit = 1;
		}
	}
}
exit( $exit );
