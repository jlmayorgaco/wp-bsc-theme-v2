<?php
/**
 * Conexión de las pantallas del asistente y de la privacidad del perfil (ADM19).
 *
 * Arranca el módulo real (simulación) sobre MySQL desechable, con dos conexiones reales y sin red. Cada escenario
 * parte de tablas vacías y no depende de otro: la suite corre en orden y luego en orden inverso, y al final no queda
 * ninguna tabla ni fila.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );

use BSC\Chat\Application\Assistant\AutonomyPolicy;
use BSC\Chat\Application\Knowledge\FindAnswer;
use BSC\Chat\Application\Loyalty\SaveSkinProfile;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Infrastructure\AI\HistoryContext;
use BSC\Chat\Infrastructure\Db\AutonomyStore;
use BSC\Chat\Infrastructure\Db\KnowledgeStore;
use BSC\Chat\Infrastructure\Db\PrivacyStore;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\ShadowStore;
use BSC\Chat\Infrastructure\Db\SkinProfileStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Module;
use BSC\Chat\Ports\SkinProfileStore as SkinProfileStorePort;
use BSC\Chat\Tests\Fakes\FixedClock;

// ------------------------------------------------------------------ Doble de WordPress
$GLOBALS['hooks']     = array();
$GLOBALS['routes']    = array();
$GLOBALS['scheduled'] = array();
$GLOBALS['options']   = array();
$GLOBALS['user']      = 7;
$GLOBALS['caps']      = array(
	5 => array( 'manage_privacy_options' ),
	7 => array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_assign', 'bsc_chat_configure', 'bsc_chat_monitor' ),
	8 => array( 'bsc_chat_read' ),
	9 => array(),
);
/** Categorías de producto del sitio de ensayo: una categoría, una marca y una con insulto no se usan. */
$GLOBALS['terms'] = array(
	11 => 'Protectores Solares',
	12 => 'COSRX',
	13 => 'Limpiadores',
);

function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['hooks'][ $hook ][] = array( $callback, $args );
	return true;
}
function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	return add_action( $hook, $callback, $priority, $args );
}
function adm19_do( string $hook, mixed ...$args ): void {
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
function get_userdata( int $id ): object|false {
	return 7 === $id ? (object) array( 'ID' => 7, 'display_name' => 'Ana Torres' ) : false;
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

/** Conexión real con la forma mínima de wpdb. */
final class Adm19Db {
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
class_alias( Adm19Db::class, 'wpdb' );

function adm19_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'ADM19: ' . $message );
	}
}
function adm19_same( mixed $actual, mixed $expected, string $message ): void {
	adm19_check( $actual === $expected, $message . ' — esperado ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ', llegó ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) );
}
/** Llama a la ruta registrada (método y ruta con `{marcadores}`) y devuelve la respuesta o el error de WordPress. */
function adm19_call( string $method, string $path, array $body = array(), array $query = array(), array $params = array(), int $user = 7, string $nonce = 'valid' ): WP_REST_Response|WP_Error {
	$GLOBALS['user'] = $user;
	$binding         = null;
	foreach ( $GLOBALS['routes'] as $key => $args ) {
		$shape = preg_replace( '/\(\?P<([a-z_]+)>[^)]*\)/', '{$1}', $key );
		if ( $method . ' ' . $path === $shape ) {
			$binding = $args;
			break;
		}
	}
	adm19_check( null !== $binding, 'ruta no registrada ' . $method . ' ' . $path );
	$route   = $path;
	foreach ( $params as $name => $value ) {
		$route = str_replace( '{' . $name . '}', (string) $value, $route );
	}
	$request = new WP_REST_Request( $method, '/bsc-chat/v1' . $route, array_map( 'strval', $params ), $body, $query, $nonce, wp_generate_uuid4() );
	$allowed = $binding['permission_callback']( $request );
	return true === $allowed ? $binding['callback']( $request ) : $allowed;
}
function adm19_ok( WP_REST_Response|WP_Error $response, int $status = 200 ): array {
	adm19_check( $response instanceof WP_REST_Response && $status === $response->status, 'respuesta esperada ' . $status . ' y llegó ' . ( $response instanceof WP_Error ? $response->code . '/' . ( $response->data['status'] ?? '?' ) : (string) $response->status ) );
	return is_array( $response->data ) ? $response->data : array();
}
function adm19_error( WP_REST_Response|WP_Error $response, string $code, int $status, string $label = '' ): void {
	adm19_check( $response instanceof WP_Error && 'bsc_chat_' . $code === $response->code && $status === ( $response->data['status'] ?? 0 ), $label . ' error esperado ' . $code . '/' . $status . ' y llegó ' . ( $response instanceof WP_Error ? $response->code . '/' . ( $response->data['status'] ?? '?' ) : 'éxito' ) );
}
function adm19_uuid(): string {
	return wp_generate_uuid4();
}
function adm19_count( string $table, string $where = '1=1' ): int {
	$db = $GLOBALS['wpdb'];
	return (int) $db->get_var( "SELECT COUNT(*) FROM `{$db->prefix}bsc_chat_{$table}` WHERE {$where}" );
}
/** Vacía todas las tablas del prefijo, salvo las opciones: cada escenario parte de cero. */
function adm19_reset(): void {
	$db     = $GLOBALS['wpdb'];
	$tables = $db->get_results( "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$db->prefix}bsc_chat_'))='{$db->prefix}bsc_chat_'" );
	foreach ( $tables as $table ) {
		$db->query( 'DELETE FROM `' . $table['name'] . '`' );
	}
	Module::override( 'clock', null );
}
function adm19_mysqli( string $host_port, string $name, string $user, string $pass ): mysqli {
	preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host_port, $port );
	mysqli_report( MYSQLI_REPORT_OFF );
	$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
	if ( ! $connection instanceof mysqli ) {
		throw new RuntimeException( 'ADM19: sin conexión a la base desechable' );
	}
	return $connection;
}
/** Una titular verificada con un hilo y la cuenta con la que se protege su perfil. */
function adm19_enroll( int $customer, string $channel, Encryption $crypto ): array {
	$db       = $GLOBALS['wpdb'];
	$p        = $db->prefix . 'bsc_chat_';
	$identity = adm19_uuid();
	$thread   = adm19_uuid();
	$account  = 'cuenta-' . $identity;
	$key      = bin2hex( $crypto->fingerprint( $account, 'account:' . $channel ) );
	adm19_check( 1 === $db->query( "INSERT INTO `{$p}identities` (id,channel,account_key,subject_key,profile_cipher,customer_id,verified_at,created_at) VALUES ('{$identity}','{$channel}',UNHEX('{$key}'),UNHEX(SHA2('s{$identity}',256)),'x',{$customer},UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))" ), 'identidad: ' . $db->last_error );
	adm19_check( 1 === $db->query( "INSERT INTO `{$p}threads` (id,identity_id,team_id,state,last_activity_at) VALUES ('{$thread}','{$identity}',1,'open',UTC_TIMESTAMP(6))" ), 'hilo: ' . $db->last_error );
	return array(
		'identity' => $identity,
		'thread'   => $thread,
		'scope'    => array(
			'thread'   => $thread,
			'team'     => 1,
			'channel'  => $channel,
			'account'  => $account,
			'customer' => $customer,
		),
	);
}

// ------------------------------------------------------------------ Base desechable
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "ADM19 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
$connection = adm19_mysqli( $host, $name, $user, $pass );
$second     = adm19_mysqli( $host, $name, $user, $pass );
$prefix     = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$exit       = 0;
foreach ( array( 'BSC_CHAT_ENABLED', 'BSC_CHAT_SIMULATE', 'BSC_CHAT_SUPERVISE', 'BSC_CHAT_DEEPSEEK_ENABLED', 'BSC_CHAT_META_ENABLED', 'BSC_CHAT_WHATSAPP_ACCOUNT', 'BSC_CHAT_INSTAGRAM_ACCOUNT' ) as $variable ) {
	putenv( $variable );
}
$master = random_bytes( 48 );
putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( $master ) );

try {
	adm19_check( true === $connection->query( "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" ), 'options' );
	$db              = new Adm19Db( $connection, $prefix );
	$db_b            = new Adm19Db( $second, $prefix );
	$GLOBALS['wpdb'] = $db;
	require dirname( __DIR__, 2 ) . '/index.php';
	require_once __DIR__ . '/../Fakes/FixedClock.php';
	$crypto = new Encryption( 'v1', array( 'v1' => hash_hkdf( 'sha256', $master, 32, 'bsc-chat/encrypt/v1' ) ), hash_hkdf( 'sha256', $master, 32, 'bsc-chat/fingerprint/v1' ) );
	Module::install();
	adm19_check( ( new Schema( $db ) )->ready(), 'esquema listo' );
	adm19_same( (string) $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$prefix}bsc_chat_autonomy_examples'" ), '1', 'la migración 015 crea autonomy_examples' );

	$boot = static function (): void {
		putenv( 'BSC_CHAT_ENABLED=1' );
		putenv( 'BSC_CHAT_SIMULATE=1' );
		adm19_do( 'after_setup_theme' );
		$GLOBALS['routes'] = array();
		adm19_do( 'rest_api_init' );
	};
	$boot();
	adm19_same( Module::mode(), 'simulation', 'modo simulación' );

	$work   = new UnitOfWork( $db );
	$clock  = new FixedClock( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
	$mind   = new HistoryContext();
	$store  = new AutonomyStore( $db, $work, $mind );
	$policy = new AutonomyPolicy( $store, $clock, 20, 80, 5, 30, null, 5, $work );

	/** Alta de desenlaces decididos para una celda, con el texto de cada sugerencia ya redactado por el almacén. */
	$seed = static function ( string $intent, string $channel, int $accepted, array $texts = array() ) use ( $store, $clock ): void {
		for ( $i = 0; $i < $accepted; $i++ ) {
			$id = AutonomyPolicy::suggestion_id( 'adm19-' . $intent . $channel . $i . random_int( 1, PHP_INT_MAX ), 2 );
			$store->track( $id, $intent, $channel, $clock->now() );
			$store->decide( $id, 'accepted', $clock->now() );
			if ( isset( $texts[ $i ] ) ) {
				$store->remember_example( $id, $texts[ $i ], $clock->now() );
			}
		}
	};

	// Cada ruta nueva: método, ruta, parámetros, cuerpo válido, consulta, capacidad que exige.
	$gap_id   = 1;
	$entry    = array(
		'topic'       => 'envios',
		'title'       => 'Envíos a San Andrés',
		'body'        => 'Enviamos a San Andrés por transportadora asociada en cuatro a seis días hábiles.',
		'source'      => '',
		'status'      => 'draft',
		'valid_from'  => '',
		'valid_until' => '',
	);
	$guide    = array(
		'tone'       => 'close',
		'emoji'      => 'none',
		'length'     => 'short',
		'highlight'  => array( 'texture' ),
		'priorities' => array( 11 ),
		'escalate'   => array(),
		'restrict'   => array( 'no_discounts' ),
		'situations' => array(),
		'avoid'      => array(),
		'ask'        => array( 'skin_type' ),
		'context'    => 'Cierra con una pregunta suave.',
	);
	$table    = array(
		array( 'GET', '/knowledge', array(), array(), 'bsc_chat_read' ),
		array( 'GET', '/knowledge/answer', array(), array( 'question' => '¿Envían a Cali?' ), 'bsc_chat_read' ),
		array( 'GET', '/knowledge/unanswered', array(), array(), 'bsc_chat_read' ),
		array( 'GET', '/knowledge/{entry_id}', array(), array(), 'bsc_chat_read', array( 'entry_id' => 1 ) ),
		array( 'POST', '/knowledge', $entry, array(), 'bsc_chat_configure' ),
		array( 'POST', '/knowledge/{entry_id}', $entry + array( 'version' => 1 ), array(), 'bsc_chat_configure', array( 'entry_id' => 1 ) ),
		array( 'DELETE', '/knowledge/{entry_id}', array( 'version' => 1 ), array(), 'bsc_chat_configure', array( 'entry_id' => 1 ) ),
		array( 'POST', '/knowledge/unanswered/{gap_id}', array( 'state' => 'dismissed' ), array(), 'bsc_chat_configure', array( 'gap_id' => $gap_id ) ),
		array( 'GET', '/autonomy', array(), array(), 'bsc_chat_configure' ),
		array( 'GET', '/autonomy/examples', array(), array( 'intent' => 'explore', 'via' => 'web' ), 'bsc_chat_configure' ),
		array( 'POST', '/autonomy/levels', array( 'intent' => 'explore', 'channel' => 'web', 'level' => 'suggest', 'version' => 0, 'confirmed' => false ), array(), 'bsc_chat_configure' ),
		array( 'GET', '/playbook', array(), array(), 'bsc_chat_configure' ),
		array( 'GET', '/playbook/{intent}', array(), array(), 'bsc_chat_configure', array( 'intent' => 'explore' ) ),
		array( 'POST', '/playbook/{intent}/draft', $guide + array( 'version' => 0 ), array(), 'bsc_chat_configure', array( 'intent' => 'explore' ) ),
		array( 'POST', '/playbook/{intent}/preview', $guide, array(), 'bsc_chat_configure', array( 'intent' => 'explore' ) ),
		array( 'POST', '/playbook/{intent}/publish', array( 'version' => 1 ), array(), 'bsc_chat_configure', array( 'intent' => 'explore' ) ),
		array( 'POST', '/playbook/{intent}/unpublish', array( 'number' => 1 ), array(), 'bsc_chat_configure', array( 'intent' => 'explore' ) ),
	);

	$scenarios = array(
		// ------------------------------------------------------ Las rutas nuevas solo existen con el módulo encendido
		'apagado'           => static function () use ( $boot, $table ): void {
			putenv( 'BSC_CHAT_ENABLED=0' );
			adm19_do( 'after_setup_theme' );
			adm19_same( Module::mode(), 'off', 'módulo apagado' );
			$GLOBALS['routes'] = array();
			adm19_do( 'rest_api_init' );
			adm19_same( $GLOBALS['routes'], array(), 'apagado: ninguna ruta, tampoco las de conocimiento, autonomía ni guías' );
			$filters = Module::privacy_exporters( array( 'otro' => 1 ) );
			adm19_same( $filters, array( 'otro' => 1 ), 'apagado: la privacidad no añade nada' );
			$boot();
			adm19_same( isset( $GLOBALS['routes']['POST /connection-check/verify'] ), true, 'comprobación explícita de acceso' );
			adm19_same( count( $GLOBALS['routes'] ), 99, 'encendido: 40 rutas previas más 8 de conocimiento, 3 de autonomía, 6 de guías, 4 de proveedores (ADM20) 14 de OPS04 y CAN04 (campo de pruebas, activación de canales y número público de WhatsApp, auditoría, acciones adicionales y seguimientos) y 13 de OPS05 (7 de campañas con resultados, 2 de reportes, 2 de automatizaciones y 2 de demanda perdida y objeciones) y 10 de guiones por etapa (IA27), verificación de acceso (OPS13)' );
			foreach ( $table as $row ) {
				$found = false;
				foreach ( array_keys( $GLOBALS['routes'] ) as $key ) {
					$found = $found || $row[0] . ' ' . $row[1] === preg_replace( '/\(\?P<([a-z_]+)>[^)]*\)/', '{$1}', $key );
				}
				adm19_check( $found, 'ruta registrada ' . $row[0] . ' ' . $row[1] );
			}
		},

		// ------------------------------------------------------ Permiso y nonce de cada ruta nueva
		'permisos'          => static function () use ( $table ): void {
			foreach ( $table as $row ) {
				[ $method, $path, $body, $query, $capability ] = array_slice( $row, 0, 5 );
				$params = $row[5] ?? array();
				$label  = $method . ' ' . $path;
				adm19_error( adm19_call( $method, $path, $body, $query, $params, 7, '' ), 'unauthenticated', 401, $label );
				adm19_error( adm19_call( $method, $path, $body, $query, $params, 7, 'falso' ), 'unauthenticated', 401, $label );
				adm19_error( adm19_call( $method, $path, $body, $query, $params, 9 ), 'forbidden', 403, $label );
				if ( 'bsc_chat_configure' === $capability ) {
					adm19_error( adm19_call( $method, $path, $body, $query, $params, 8 ), 'forbidden', 403, $label );
				} else {
					$reader = adm19_call( $method, $path, $body, $query, $params, 8 );
					adm19_check( ! ( $reader instanceof WP_Error && 'bsc_chat_forbidden' === $reader->code ), 'la lectura admite permiso de lectura: ' . $label );
				}
			}
			// La lectura con permiso de lectura sí responde.
			adm19_same( adm19_ok( adm19_call( 'GET', '/knowledge', array(), array(), array(), 8 ) )['items'] ?? null, array(), 'lectura de conocimiento con permiso de lectura' );
			adm19_same( count( adm19_ok( adm19_call( 'GET', '/playbook' ) )['items'] ), 7, 'lista de guías con permiso de configuración' );
		},

		// ------------------------------------------------------ IA13: pregunta sin respuesta → entrada publicada → grupo resuelto
		'conocimiento'      => static function () use ( $db, $clock, $mind ): void {
			$find = new FindAnswer( new KnowledgeStore( $db ), $clock, $mind );
			$miss = $find->find( 1, '¿Hacen envíos a San Andrés isla?', null, true );
			adm19_same( $miss['handoff'], true, 'sin entrada, la pregunta pasa a una persona' );
			$gaps = adm19_ok( adm19_call( 'GET', '/knowledge/unanswered' ) )['items'];
			adm19_same( count( $gaps ), 1, 'un grupo abierto' );
			$gap = (int) $gaps[0]['id'];
			$body = array(
				'topic'       => 'envios',
				'title'       => 'Envíos a San Andrés isla',
				'body'        => 'Sí hacemos envíos a San Andrés isla por transportadora asociada en cuatro a seis días hábiles.',
				'source'      => 'Política de envíos 2026',
				'status'      => 'published',
				'valid_from'  => gmdate( 'Y-m-d', time() - 86400 ),
				'valid_until' => '',
				'gap'         => $gap,
			);
			$created = adm19_ok( adm19_call( 'POST', '/knowledge', $body ), 201 );
			adm19_check( isset( $created['id'] ), 'entrada creada' );
			$answer = adm19_ok( adm19_call( 'GET', '/knowledge/answer', array(), array( 'question' => '¿Hacen envíos a San Andrés isla?' ), array(), 8 ) );
			adm19_same( $answer['found'], true, 'la publicada responde' );
			adm19_same( adm19_count( 'knowledge_gaps', "state='resolved'" ), 1, 'el grupo quedó resuelto por la entrada publicada' );
			adm19_same( count( adm19_ok( adm19_call( 'GET', '/knowledge/unanswered', array(), array( 'gap_state' => 'open' ) ) )['items'] ), 0, 'ya no queda abierto' );
			// Versión vieja: conflicto, no se pisa.
			adm19_error( adm19_call( 'POST', '/knowledge/{entry_id}', array_merge( $body, array( 'version' => 99 ) ), array(), array( 'entry_id' => $created['id'] ) ), 'conflict', 409 );
			// Un borrador no responde.
			$draft = adm19_ok( adm19_call( 'POST', '/knowledge', array_merge( $body, array( 'title' => 'Borrador', 'status' => 'draft', 'gap' => 0 ) ) ), 201 );
			adm19_check( isset( $draft['id'] ), 'borrador creado' );
		},

		// ------------------------------------------------------ La purga diaria de grupos cuelga de periodic()
		'purga_de_grupos'   => static function () use ( $db, $mind ): void {
			$t0    = new DateTimeImmutable( '2026-06-01T12:00:00+00:00' );
			$past  = new FixedClock( $t0 );
			$find  = new FindAnswer( new KnowledgeStore( $db ), $past, $mind );
			$ask   = static fn( string $text ) => $find->find( 1, $text, null, true );
			$ask( '¿Venden cremas para tatuajes recientes?' );
			adm19_same( adm19_count( 'knowledge_gaps' ), 1, 'un grupo abierto antiguo' );
			$late = new FixedClock( $t0->modify( '+100 days' ) );
			Module::override( 'clock', $late );
			adm19_do( 'bsc_chat_watchdog' );
			adm19_same( adm19_count( 'knowledge_gaps' ), 0, 'la purga diaria borra el grupo de una sola vez con más de 90 días' );
			// Otro grupo antiguo el mismo día: la purga ya corrió hoy y no vuelve a correr.
			$ask( '¿Tienen mascarillas de oro comestible?' );
			adm19_same( adm19_count( 'knowledge_gaps' ), 1, 'segundo grupo antiguo' );
			adm19_do( 'bsc_chat_watchdog' );
			adm19_same( adm19_count( 'knowledge_gaps' ), 1, 'el mismo día no se purga dos veces' );
			Module::override( 'clock', new FixedClock( $t0->modify( '+101 days' ) ) );
			adm19_do( 'bsc_chat_watchdog' );
			adm19_same( adm19_count( 'knowledge_gaps' ), 0, 'al día siguiente vuelve a correr' );
		},

		// ------------------------------------------------------ ADM02: los ejemplos están redactados
		'ejemplos'          => static function () use ( $db, $seed, $store ): void {
			$texts = array(
				'Hola Valentina, escríbeme al 3001234567 o a valentina.perez@example.com y te cuento.',
				'Claro, te sirve este serum. Mi correo es asesora@example.co y mi cel 300 765 4321.',
				'Vivo en la calle 45 # 12-30, apto 502. Tengo piel mixta y busco un protector.',
				'Recomiendo el limpiador suave; contacto https://wa.me/573001112233 hoy.',
			);
			foreach ( array( array( 'explore', 'web' ), array( 'explore', 'instagram' ), array( 'stock', 'web' ), array( 'compare_sizes', 'web' ) ) as $i => $cell ) {
				$seed( $cell[0], $cell[1], 1, array( $texts[ $i ] ) );
			}
			adm19_same( adm19_count( 'autonomy_examples' ), 4, 'cuatro ejemplos guardados, uno por celda' );
			adm19_check( 1 === adm19_count( 'autonomy_examples', "body LIKE '%limpiador suave%'" ), 'el contenido comercial se conserva' );
			$dump = json_encode( $db->get_results( 'SELECT * FROM `' . $db->prefix . 'bsc_chat_autonomy_examples`' ), JSON_UNESCAPED_UNICODE );
			foreach ( array( '3001234567', '300 765 4321', 'valentina.perez', 'example.com', 'asesora@', 'example.co', 'wa.me', '573001112233', 'calle 45', '12-30', 'Valentina' ) as $needle ) {
				adm19_check( false === stripos( (string) $dump, $needle ), 'sin redactar en la base: ' . $needle );
			}
			// Solo se conservan los tres más recientes de la celda.
			$seed( 'explore', 'web', 4, array( 'Te recomiendo la crema hidratante de la línea suave.', 'Este protector no deja residuo blanco.', 'La mascarilla sirve para piel mixta.', 'El tónico es suave para el uso diario.' ) );
			adm19_same( adm19_count( 'autonomy_examples', "intent='explore' AND channel='web'" ), 3, 'solo los tres más recientes por intención y canal' );
			adm19_same( adm19_count( 'autonomy_examples', "intent='explore' AND channel='instagram'" ), 1, 'otra celda no se toca' );
			adm19_same( adm19_count( 'autonomy_examples', "body LIKE '%Hola%'" ), 0, 'el más viejo salió' );
			// Salud, sin desenlace aceptado o sin minimizador: no se guarda.
			$before = adm19_count( 'autonomy_examples' );
			$id     = AutonomyPolicy::suggestion_id( 'adm19-pendiente', 2 );
			$store->track( $id, 'greeting', 'web', new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
			adm19_same( $store->remember_example( $id, 'Hola, bienvenida a BSC.', new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), false, 'una sugerencia sin decidir no es un ejemplo' );
			$bare = AutonomyPolicy::suggestion_id( 'adm19-sin-minimizador', 2 );
			$store->track( $bare, 'greeting', 'web', new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
			$store->decide( $bare, 'accepted', new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
			adm19_same( ( new AutonomyStore( $db, new UnitOfWork( $db ) ) )->remember_example( $bare, 'Hola, bienvenida a BSC.', new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), false, 'sin minimizador no guarda texto' );
			adm19_same( adm19_count( 'autonomy_examples' ), $before, 'ninguno de los dos casos guardó nada' );
			$route = adm19_ok( adm19_call( 'GET', '/autonomy/examples', array(), array( 'intent' => 'explore', 'via' => 'web' ) ) );
			adm19_same( count( $route['examples'] ), 3, 'la ruta devuelve tres ejemplos' );
			foreach ( $route['examples'] as $example ) {
				adm19_check( 1 !== preg_match( '/\d{7,}|@|https?:/', $example['text'] ), 'ejemplo sin datos de contacto: ' . $example['text'] );
				adm19_same( $example['outcome'], 'accepted', 'desenlace del ejemplo' );
			}
			adm19_error( adm19_call( 'GET', '/autonomy/examples', array(), array( 'intent' => 'human', 'via' => 'web' ) ), 'invalid_request', 400 );
			adm19_same( adm19_ok( adm19_call( 'GET', '/autonomy/examples', array(), array( 'intent' => 'greeting', 'via' => 'web' ) ) )['examples'], array(), 'celda sin ejemplos' );
		},

		// ------------------------------------------------------ ADM02: subir de nivel exige confirmación y detecta la carrera
		'subir_de_nivel'    => static function () use ( $db, $db_b, $store, $policy, $seed, $clock ): void {
			$seed( 'explore', 'web', 22, array( 'Te recomiendo el limpiador suave.', 'Claro, este protector sirve para piel mixta.', 'Este serum hidrata sin pesar.' ) );
			$matrix = adm19_ok( adm19_call( 'GET', '/autonomy' ) );
			adm19_same( $matrix['channels'], array( 'whatsapp', 'instagram', 'web' ), 'canales de la matriz' );
			$cell = null;
			foreach ( $matrix['intents'] as $row ) {
				foreach ( 'explore' === $row['intent'] ? $row['cells'] : array() as $candidate ) {
					$cell = 'web' === $candidate['channel'] ? $candidate : $cell;
				}
			}
			adm19_check( null !== $cell && 'suggest' === $cell['level'] && 0 === $cell['version'] && 22 === $cell['accepted'] && null === $cell['raise_blocked'], 'celda lista para subir: ' . json_encode( $cell ) );
			$body = array( 'intent' => 'explore', 'channel' => 'web', 'level' => 'template', 'version' => 0, 'confirmed' => false );
			adm19_error( adm19_call( 'POST', '/autonomy/levels', $body ), 'invalid_request', 400 );
			adm19_same( AutonomyLevel::Suggest, $store->level( 'explore', 'web' ) ?? AutonomyLevel::Suggest, 'sin confirmar no cambia' );
			adm19_same( adm19_count( 'autonomy_changes' ), 0, 'ni deja historial' );
			// Muestra insuficiente en otra celda: no se puede subir aunque se confirme.
			adm19_error( adm19_call( 'POST', '/autonomy/levels', array( 'intent' => 'stock', 'channel' => 'web', 'level' => 'template', 'version' => 0, 'confirmed' => true ) ), 'conflict', 409 );
			// Confirmada: surte efecto y queda en el historial con la persona.
			$done = adm19_ok( adm19_call( 'POST', '/autonomy/levels', array_merge( $body, array( 'confirmed' => true ) ) ) );
			adm19_same( $policy->level( 'explore', 'web' ), AutonomyLevel::Template, 'el siguiente turno lee el nivel nuevo' );
			adm19_same( $done['history'][0]['to'] ?? null, 'template', 'historial: nivel nuevo' );
			adm19_same( $done['history'][0]['actor_name'] ?? null, 'Ana Torres', 'historial: quién lo hizo' );
			adm19_same( $done['history'][0]['reason'] ?? null, 'manual', 'historial: motivo' );
			adm19_same( adm19_count( 'autonomy_changes' ), 1, 'un cambio en el historial' );
			// Repetir con la versión que ya no es la vigente: conflicto, nada se escribe.
			adm19_error( adm19_call( 'POST', '/autonomy/levels', array_merge( $body, array( 'level' => 'drafted', 'confirmed' => true ) ) ), 'conflict', 409 );
			adm19_same( $policy->level( 'explore', 'web' ), AutonomyLevel::Template, 'el conflicto no cambió el nivel' );
			// La versión de la celda sube con cada cambio.
			$version = 0;
			foreach ( adm19_ok( adm19_call( 'GET', '/autonomy' ) )['intents'] as $row ) {
				foreach ( 'explore' === $row['intent'] ? $row['cells'] : array() as $candidate ) {
					$version = 'web' === $candidate['channel'] ? $candidate['version'] : $version;
				}
			}
			adm19_same( $version, 1, 'versión de la celda' );
			// Bajar no pide confirmación.
			$down = adm19_ok( adm19_call( 'POST', '/autonomy/levels', array( 'intent' => 'explore', 'channel' => 'web', 'level' => 'suggest', 'version' => 1, 'confirmed' => false ) ) );
			adm19_same( $policy->level( 'explore', 'web' ), AutonomyLevel::Suggest, 'bajar se aplica' );
			adm19_same( count( $down['history'] ), 2, 'dos cambios en el historial' );

			// Carrera con expected_from sobre dos conexiones reales: otra persona sube entre la lectura y el cambio.
			$work_b   = new UnitOfWork( $db_b );
			$policy_b = new AutonomyPolicy( new AutonomyStore( $db_b, $work_b ), $clock, 20, 80, 5, 30, null, 5, $work_b );
			$policy_b->change( 'explore', 'web', AutonomyLevel::Template, 9, AutonomyLevel::Suggest, true );
			$thrown = null;
			try {
				$policy->change( 'explore', 'web', AutonomyLevel::Drafted, 7, AutonomyLevel::Suggest, true );
			} catch ( OperationRejected $error ) {
				$thrown = $error->reason;
			}
			adm19_same( $thrown, 'level_changed', 'expected_from detecta el cambio ajeno' );
			adm19_same( (string) $db->get_var( 'SELECT level FROM `' . $db->prefix . "bsc_chat_autonomy_levels` WHERE intent='explore' AND channel='web'" ), 'template', 'el nivel es el de la otra persona' );
			adm19_same( adm19_count( 'autonomy_changes', "actor_id='7' AND to_level='drafted'" ), 0, 'la carrera perdida no escribió' );
		},

		// ------------------------------------------------------ ADM18: guías con categorías y nombres retenidos
		'guias'             => static function () use ( $guide ): void {
			$list = adm19_ok( adm19_call( 'GET', '/playbook' ) );
			adm19_same( array_column( $list['items'], 'intent' ), array( 'stock', 'explore', 'price_concern', 'compare_sizes', 'lower_spend', 'buy', 'other' ), 'siete tipos de pregunta' );
			$one = adm19_ok( adm19_call( 'GET', '/playbook/{intent}', array(), array(), array( 'intent' => 'explore' ) ) );
			adm19_same( array( $one['draft'], $one['live'], $one['versions'], $one['history'] ), array( null, null, 0, array() ), 'sin borrador ni versión' );
			adm19_error( adm19_call( 'GET', '/playbook/{intent}', array(), array(), array( 'intent' => 'greeting' ) ), 'invalid_request', 400 );
			// Una categoría que no existe se rechaza al guardar.
			adm19_error( adm19_call( 'POST', '/playbook/{intent}/draft', array_merge( $guide, array( 'priorities' => array( 11, 999 ), 'version' => 0 ) ), array(), array( 'intent' => 'explore' ) ), 'invalid_request', 400 );
			adm19_same( adm19_count( 'playbook_drafts' ), 0, 'la categoría inexistente no dejó borrador' );
			$saved = adm19_ok( adm19_call( 'POST', '/playbook/{intent}/draft', array_merge( $guide, array( 'priorities' => array( 11, 12 ), 'version' => 0 ) ), array(), array( 'intent' => 'explore' ) ) );
			adm19_same( array( $saved['draft']['version'], $saved['draft']['priorities'], isset( $saved['draft']['intent'] ) ), array( 1, array( 11, 12 ), false ), 'borrador guardado' );
			// Otra persona guardó antes.
			adm19_error( adm19_call( 'POST', '/playbook/{intent}/draft', array_merge( $guide, array( 'version' => 0 ) ), array(), array( 'intent' => 'explore' ) ), 'conflict', 409 );
			// La vista previa respeta el nombre retenido: la marca viaja por ID, no como texto.
			$view = adm19_ok( adm19_call( 'POST', '/playbook/{intent}/preview', array_merge( $guide, array( 'priorities' => array( 11, 12 ) ) ), array(), array( 'intent' => 'explore' ) ) );
			adm19_same( array( $view['ok'], $view['withheld'] ), array( true, array( 12 ) ), 'la marca queda retenida' );
			adm19_check( str_contains( mb_strtolower( $view['block'], 'UTF-8' ), 'protectores solares' ) && ! str_contains( mb_strtolower( $view['block'], 'UTF-8' ), 'cosrx' ), 'la categoría viaja con nombre y la marca no' );
			adm19_same( adm19_count( 'playbook_drafts' ), 1, 'la vista previa no escribe' );
			// Publicar.
			$live = adm19_ok( adm19_call( 'POST', '/playbook/{intent}/publish', array( 'version' => 1 ), array(), array( 'intent' => 'explore' ) ) );
			adm19_same( array( $live['live']['number'], $live['versions'], $live['history'][0]['active'] ), array( 1, 1, true ), 'publicada' );
			// Una guía que no pasa la revisión se guarda como borrador, pero no se publica (422).
			$bad = adm19_ok( adm19_call( 'POST', '/playbook/{intent}/draft', array_merge( $guide, array( 'avoid' => array( 'visita https://ejemplo.com' ), 'version' => 1 ) ), array(), array( 'intent' => 'explore' ) ) );
			adm19_error( adm19_call( 'POST', '/playbook/{intent}/publish', array( 'version' => $bad['draft']['version'] ), array(), array( 'intent' => 'explore' ) ), 'offer_unavailable', 422 );
			adm19_same( adm19_count( 'playbook_versions' ), 1, 'el rechazo no publicó' );
			// Despublicar con el número que la persona vio.
			adm19_error( adm19_call( 'POST', '/playbook/{intent}/unpublish', array( 'number' => 7 ), array(), array( 'intent' => 'explore' ) ), 'conflict', 409 );
			$off = adm19_ok( adm19_call( 'POST', '/playbook/{intent}/unpublish', array( 'number' => 1 ), array(), array( 'intent' => 'explore' ) ) );
			adm19_same( $off['live'], null, 'despublicada' );
		},
	);
	$scenarios += array(
		// ------------------------------------------------------ OPS02: perfil de piel y modo sombra entran en la exportación y el borrado
		'privacidad'        => static function () use ( $db, $crypto ): void {
			$work   = new UnitOfWork( $db );
			$skin   = new SkinProfileStore( $db, $work, $crypto );
			$shadow = new ShadowStore( $db, $work );
			$wa     = adm19_enroll( 42, 'whatsapp', $crypto );
			$ig     = adm19_enroll( 42, 'instagram', $crypto );
			$other  = adm19_enroll( 43, 'whatsapp', $crypto );
			$app    = new SaveSkinProfile( $skin );
			adm19_same( $app->handle( $wa['scope'], 0, array( 'skin' => 'mixta', 'concerns' => array( 'manchas' ), 'avoid' => array( 'fragancia' ), 'budget' => 150000 ), true, 'v1' ), 1, 'perfil de Ana' );
			$app->handle( $other['scope'], 0, array( 'skin' => 'seca' ), true, 'v1' );
			for ( $i = 0; $i < 60; $i++ ) {
				adm19_check( $shadow->claim( $wa['thread'], 'ref-' . sprintf( '%03d', $i ), '2026-12-19', time() - $i ), 'sombra de Ana ' . $i );
			}
			adm19_check( $shadow->claim( $ig['thread'], 'ref-ig', '2026-12-19', time() ) && $shadow->claim( $other['thread'], 'ref-otra', '2026-12-19', time() ), 'sombra del segundo canal y de otra clienta' );
			// Un mensaje de la clienta: el perfil y la sombra van después de lo que ya exportaba OPS02.
			$message = adm19_uuid();
			$p       = $db->prefix . 'bsc_chat_';
			$cipher  = $db->connection->real_escape_string( $crypto->encrypt( 'Quiero un protector', 'message:' . $wa['thread'] . ':' . $message ) );
			adm19_check( 1 === $db->query( "INSERT INTO `{$p}messages` (id,thread_id,sequence_no,author,kind,body_cipher,delivery,created_at) VALUES ('{$message}','{$wa['thread']}',1,'customer','text','{$cipher}','accepted',UTC_TIMESTAMP(6))" ), 'mensaje: ' . $db->last_error );

			$GLOBALS['user'] = 5;
			$exporters       = Module::privacy_exporters( array() );
			$erasers         = Module::privacy_erasers( array() );
			adm19_check( isset( $exporters['bsc-chat'], $erasers['bsc-chat'] ), 'el exportador y el borrador siguen conectados' );
			$labels = array();
			$ids    = array();
			for ( $page = 1; $page < 10; $page++ ) {
				$result = ( $exporters['bsc-chat']['callback'] )( 'ana@example.test', $page );
				foreach ( $result['data'] as $item ) {
					$ids[]    = $item['item_id'];
					$labels[] = $item['data'][0]['name'];
				}
				if ( $result['done'] ) {
					break;
				}
			}
			$counts = array_count_values( $labels );
			adm19_same( $counts['Perfil de piel'] ?? 0, 1, 'el perfil de piel sale una sola vez' );
			adm19_same( $counts['Mensaje'] ?? 0, 1, 'el mensaje sigue saliendo' );
			adm19_same( $counts['Comparación del modo sombra'] ?? 0, 61, 'las 61 comparaciones de sus dos canales, ninguna ajena' );
			adm19_same( count( $ids ), count( array_unique( $ids ) ), 'ningún elemento se repite entre páginas' );
			$flat = json_encode( $result, JSON_UNESCAPED_UNICODE );
			adm19_check( false === str_contains( (string) $flat, 'seca' ), 'nada de la otra clienta' );
			// El contenido del perfil exportado es el guardado.
			$page_skin = null;
			for ( $page = 1; $page < 10 && null === $page_skin; $page++ ) {
				foreach ( ( $exporters['bsc-chat']['callback'] )( 'ana@example.test', $page )['data'] as $item ) {
					$page_skin = 'Perfil de piel' === $item['data'][0]['name'] ? json_decode( $item['data'][0]['value'], true ) : $page_skin;
				}
			}
			adm19_same( $page_skin['profile']['skin'] ?? null, 'mixta', 'el perfil exportado es el de Ana' );
			adm19_same( ( $exporters['bsc-chat']['callback'] )( 'nadie@example.test', 1 )['data'], array(), 'un correo sin cuenta no exporta nada' );

			// Borrado: el perfil una sola vez por solicitud, aunque haya dos identidades; la sombra de ambas.
			$erased = ( $erasers['bsc-chat']['callback'] )( 'ana@example.test', 1 );
			adm19_same( $erased['items_removed'], true, 'se borró algo' );
			adm19_same( adm19_count( 'skin_profile', 'customer_id=42' ), 0, 'el perfil de piel de Ana ya no existe' );
			adm19_same( adm19_count( 'skin_profile', 'customer_id=43' ), 1, 'el de otra clienta sigue' );
			adm19_same( adm19_count( 'shadow_runs', "thread_id IN ('{$wa['thread']}','{$ig['thread']}')" ), 0, 'la sombra de las dos identidades se borró' );
			adm19_same( adm19_count( 'shadow_runs', "thread_id='{$other['thread']}'" ), 1, 'la sombra de otra clienta sigue' );
			adm19_same( adm19_count( 'messages' ), 0, 'y el borrado de mensajes sigue funcionando' );
			// Sin identidades verificadas el perfil sigue borrándose: ya no hay nada que exportar.
			$late = adm19_enroll( 42, 'web', $crypto );
			$app->handle( $late['scope'], 0, array( 'skin' => 'seca' ), true, 'v1' );
			adm19_check( 1 === $db->query( "UPDATE `{$p}identities` SET customer_id=NULL, verified_at=NULL WHERE id='{$late['identity']}'" ), 'identidad desvinculada' );
			adm19_same( adm19_count( 'skin_profile', 'customer_id=42' ), 1, 'perfil huérfano de identidades verificadas' );
			$orphan = ( $erasers['bsc-chat']['callback'] )( 'ana@example.test', 1 );
			adm19_same( adm19_count( 'skin_profile', 'customer_id=42' ), 0, 'se borra aunque ya no tenga identidades verificadas' );
			adm19_same( $orphan['done'], true, 'sin identidades el borrado termina' );

			// Una sola vez por solicitud: con tres identidades verificadas el borrado del perfil se pide una vez.
			$spy = new class( $skin ) implements SkinProfileStorePort {
				public int $erased = 0;
				public int $exported = 0;
				public function __construct( private SkinProfileStore $inner ) {}
				public function read( array $scope ): ?array {
					return $this->inner->read( $scope );
				}
				public function save( array $scope, int $revision, BSC\Chat\Domain\Loyalty\SkinProfile $profile, string $policy ): ?int {
					return $this->inner->save( $scope, $revision, $profile, $policy );
				}
				public function withdraw( array $scope ): ?int {
					return $this->inner->withdraw( $scope );
				}
				public function export_customer( int $customer ): ?array {
					++$this->exported;
					return $this->inner->export_customer( $customer );
				}
				public function erase_customer( int $customer ): int {
					++$this->erased;
					return $this->inner->erase_customer( $customer );
				}
			};
			$three = array( adm19_enroll( 42, 'whatsapp', $crypto ), adm19_enroll( 42, 'instagram', $crypto ), adm19_enroll( 42, 'web', $crypto ) );
			unset( $three );
			$direct = new PrivacyStore( $db, $work, $crypto, $spy, $shadow );
			adm19_same( $direct->erase( 'ana@example.test', 50 ), 3, 'tres identidades compactadas' );
			adm19_same( $spy->erased, 1, 'el borrado del perfil ocurre una vez por solicitud' );
			adm19_same( $direct->erase( 'ana@example.test', 50 ), 0, 'sin identidades' );
			adm19_same( $spy->erased, 2, 'y una vez por cada solicitud, también sin identidades' );
			$direct->export( 'ana@example.test', 0, 50 );
			adm19_same( $spy->exported, 1, 'la exportación delega en export_customer una vez por página' );
			adm19_same( $direct->erase( 'nadie@example.test', 50 ), 0, 'correo desconocido' );
			adm19_same( $spy->erased, 2, 'un correo sin cuenta no toca el perfil de nadie' );
		},
	);

	foreach ( array( 'directo' => $scenarios, 'inverso' => array_reverse( $scenarios, true ) ) as $order => $run ) {
		foreach ( $run as $label => $scenario ) {
			adm19_reset();
			$GLOBALS['user'] = 7;
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $error->getMessage() . ' [escenario ' . $label . ', orden ' . $order . ']', 0, $error );
			}
		}
	}
	adm19_reset();
	$leftover = 0;
	foreach ( $db->get_results( "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}bsc_chat_'))='{$prefix}bsc_chat_'" ) as $table_row ) {
		$leftover += (int) $db->get_var( 'SELECT COUNT(*) FROM `' . $table_row['name'] . '`' );
	}
	adm19_same( $leftover, 0, 'ninguna fila residual tras ambas pasadas' );
	echo "ADM19 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'ADM19 FALLÓ: ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	// Sin residuos: solo se borran las tablas de este prefijo.
	if ( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ) ) {
		$result = $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_NUM ) : array() as $dropped ) {
			$connection->query( 'DROP TABLE IF EXISTS `' . $dropped[0] . '`' );
		}
		$left = $connection->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		if ( $left instanceof mysqli_result && 0 !== (int) $left->fetch_row()[0] ) {
			fwrite( STDERR, "ADM19: quedaron tablas del prefijo\n" );
			$exit = 1;
		}
	}
}
exit( $exit );
