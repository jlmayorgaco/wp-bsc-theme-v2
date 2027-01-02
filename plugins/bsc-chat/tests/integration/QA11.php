<?php
/**
 * QA11: jornada completa del simulador, de extremo a extremo y determinista.
 *
 * Camino real: descriptor `routes/simulation.php` → Routes (sesión, nonce, capacidad, recibo HTTP) → SimulationController →
 * PracticeSession/ProjectViews → Run + World (adaptadores falsos) + MetaSandbox → PersistentStore sobre MySQL desechable.
 *
 * Una clienta ficticia entra por WhatsApp, conversa, arma el carrito, cotiza, autoriza datos ficticios, recibe un pago rechazado,
 * paga en Wompi simulado, recibe acuses duplicados y tardíos, se despacha, consulta el seguimiento, confirma la entrega y pide una
 * asesora en posventa. Por el camino: falla la conexión con Meta, se reinicia el proceso, se retira y devuelve el permiso, se adelanta
 * el reloj y se repiten comandos. Semilla 42, reloj real fijo, 09:00 de Bogotá.
 *
 * La jornada se ejecuta dos veces, cada una sobre tablas nuevas (estado limpio), y la huella de ambas debe coincidir. Invariantes:
 * cero efectos en proveedores (Meta del mundo, IA, correo, analítica, red), un solo cobro y una sola confirmación, registros sin
 * textos ni datos de contacto, conteos cuadrados entre la historia del chat, la bandeja y la tienda ficticia, y SQL solo sobre las
 * tablas de la prueba. Imprime la transcripción legible de la jornada como evidencia.
 *
 * Segunda pasada: un proceso hijo repite la jornada sin armar nada a mano. `Module::install()`, los ganchos reales y
 * `Module::resolve()` construyen el controlador y las rutas (dobles de WordPress en `tests/support/QA11Module.php`), y la
 * huella debe ser la misma. En ambas pasadas corren además las historias de simulador de `qa11_stories()`.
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
	return (int) $GLOBALS['qa11_user'];
}
function wp_validate_auth_cookie( string $cookie, string $scheme ): int {
	return (int) $GLOBALS['qa11_user'];
}
function wp_verify_nonce( string $nonce, string $action ): bool {
	return 'valid' === $nonce && 'wp_rest' === $action;
}
function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['qa11_routes'][ $args['methods'] . ' ' . $route ] = $args;
}
final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
}
final class Qa11Response {
	public function __construct( public mixed $data, public int $status, public array $headers = array() ) {}
}
class_alias( Qa11Response::class, 'WP_REST_Response' );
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

/** Adaptador mínimo para ejecutar SQL real sin WordPress. Anota cada sentencia para el centinela. */
final class Qa11Db {
	public string $options;
	public string $last_error = '';
	public string $charset    = 'utf8mb4';
	public string $collate    = 'utf8mb4_unicode_ci';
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
		$result      = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return true === $result ? $this->connection->affected_rows : $result;
	}
	public function get_var( string $sql ): ?string {
		$this->log[] = $sql;
		$result      = $this->connection->query( $sql );
		if ( ! $result instanceof mysqli_result ) {
			return null;
		}
		$row = $result->fetch_row();
		return null === $row || null === $row[0] ? null : (string) $row[0];
	}
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		$this->log[] = $sql;
		$result      = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $result instanceof mysqli_result ? $result->fetch_assoc() : null;
	}
	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): mixed => reset( $row ), $this->get_results( $sql ) );
	}
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$this->log[] = $sql;
		$result      = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_ASSOC ) : array();
	}
}
class_alias( Qa11Db::class, 'wpdb' );

$GLOBALS['qa11_pass'] = 0;
function qa11_check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
	++$GLOBALS['qa11_pass'];
	if ( $GLOBALS['qa11_verbose'] ?? false ) {
		$GLOBALS['qa11_lines'][] = 'PASS ' . $label;
	}
}

/**
 * Petición por el camino real: permiso y callback de la ruta registrada.
 *
 * @param array<string,mixed> $o `user`, `nonce`, `key`, `query`, `params`.
 */
function qa11_call( string $method, string $pattern, string $path, ?array $body, array $o = array() ): mixed {
	$route = $GLOBALS['qa11_routes'][ $method . ' ' . $pattern ] ?? null;
	qa11_check( null !== $route, 'ruta registrada: ' . $method . ' ' . $pattern );
	$GLOBALS['qa11_user'] = $o['user'] ?? 7;
	$raw                  = null === $body ? '' : json_encode( $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
	$headers              = array(
		'x-wp-nonce'      => $o['nonce'] ?? 'valid',
		'content-type'    => 'application/json',
		'idempotency-key' => wp_generate_uuid4(),
	);
	$request = new WP_REST_Request( $method, $path, $o['params'] ?? array(), $o['query'] ?? array(), $raw, $headers );
	$allowed = $route['permission_callback']( $request );
	if ( true !== $allowed ) {
		return $allowed;
	}
	return $route['callback']( $request );
}

function qa11_status( mixed $response ): string {
	return $response instanceof WP_Error ? $response->code . ' ' . $response->data['status'] : ( $response instanceof WP_REST_Response ? (string) $response->status : 'sin respuesta' );
}

function qa11_ok( mixed $response, int $status, string $label ): array {
	qa11_check( $response instanceof WP_REST_Response && $status === $response->status, $label . ' (' . qa11_status( $response ) . ')' );
	return (array) $response->data;
}

function qa11_error( mixed $response, int $status, string $label ): void {
	qa11_check( $response instanceof WP_Error && $status === $response->data['status'], $label . ' (' . qa11_status( $response ) . ')' );
}

/** Meta del mundo, IA, correo, analítica y red en cero. Woo y pagos solo cuentan el libro falso del proceso. */
function qa11_outside( array $effects ): bool {
	return 0 === $effects['meta'] + $effects['ai'] + $effects['mail'] + $effects['analytics'] + $effects['network'];
}

/**
 * Guion de la jornada. Cada paso: rol, tipo, valor y lo que debe quedar.
 * Tipos: `text` (frase libre de la clienta), `action` (botón del rol), `advance` (segundos), `reboot` (proceso nuevo), `revoke`
 * (retira el permiso a mitad de jornada), `replay` (repite el comando anterior con su `event_id`), `deny` (el rol no puede).
 *
 * @return list<array<string,mixed>>
 */
function qa11_journey(): array {
	return array(
		array( 'customer', 'text', 'Hola', 'browse', 0 ),
		array( 'customer', 'text', '¿Qué productos y precios tienen?', 'catalog', 0 ),
		array( 'customer', 'action', 'guest', 'catalog', 0 ),
		array( 'customer', 'text', 'Quiero un protector solar', 'cart', 48000 ),
		array( 'customer', 'text', 'Agrega una espuma limpiadora', 'cart', 80000 ),
		array( 'customer', 'action', 'quote', 'quoted', 80000 ),
		array( 'customer', 'action', 'confirm', 'wa_permission', 80000 ),
		array( 'customer', 'action', 'wa_consent', 'wa_consumer', 80000 ),
		array( 'customer', 'action', 'wa_consumer', 'wa_name', 80000 ),
		array( 'customer', 'action', 'wa_recipient', 'wa_delivery', 80000 ),
		array( 'customer', 'action', 'new_address', 'wa_summary', 92000 ),
		array( 'customer', 'action', 'wa_review', 'checkout', 92000 ),
		array( 'supervisor', 'action', 'meta_timeout', 'checkout', 92000 ),
		array( 'system', 'reboot', '', '', 0 ),
		array( 'customer', 'action', 'wompi', 'payment_pending', 92000 ),
		array( 'agent', 'deny', 'wompi_approved', '', 0 ),
		array( 'supervisor', 'action', 'payment_reject', 'payment_failed', 92000 ),
		array( 'customer', 'action', 'wompi', 'payment_pending', 92000 ),
		array( 'supervisor', 'action', 'wompi_approved', 'paid', 92000 ),
		array( 'supervisor', 'replay', 'wompi_approved', 'paid', 92000 ),
		array( 'supervisor', 'deny', 'wompi_approved', '', 0 ),
		array( 'supervisor', 'action', 'payment_duplicate', 'paid', 92000 ),
		array( 'supervisor', 'action', 'payment_late', 'paid', 92000 ),
		array( 'system', 'revoke', '', '', 0 ),
		array( 'system', 'advance', 86400, '', 0 ),
		array( 'customer', 'deny', 'dispatch', '', 0 ),
		array( 'supervisor', 'action', 'dispatch', 'shipped', 92000 ),
		array( 'customer', 'text', '¿Dónde está mi pedido?', 'shipped', 92000 ),
		array( 'system', 'advance', 172800, '', 0 ),
		array( 'customer', 'action', 'received', 'delivered', 92000 ),
		array( 'customer', 'text', 'Necesito hablar con una persona', 'delivered', 92000 ),
		array( 'customer', 'deny', 'tracking', '', 0 ),
		array( 'agent', 'action', 'take', 'delivered', 92000 ),
		array( 'agent', 'action', 'note', 'delivered', 92000 ),
		array( 'agent', 'action', 'reply', 'delivered', 92000 ),
		array( 'agent', 'action', 'resume', 'delivered', 92000 ),
		array( 'customer', 'action', 'tracking', 'delivered', 92000 ),
	);
}

/**
 * Historias de SIMULACION.md que el simulador sí puede ensayar, con el mismo controlador de la jornada. Cada una usa su
 * propia ejecución y la borra al terminar.
 *
 * @return array<string,mixed> Huella determinista, sin identificadores de ejecución.
 */
function qa11_stories( Closure $call, Closure $read, Closure $version, Closure $boot ): array {
	$RUN    = '/simulation/runs/(?P<run_id>[a-z0-9_]{36})';
	$create = static fn(): string => qa11_ok( qa11_call( 'POST', '/simulation/runs', '/simulation/runs', array( 'scenario' => 'tienda_minima' ) ), 201, 'historia: crear ejecución' )['run']['run_id'];
	$delete = static function ( string $id ) use ( $call, $RUN ): void {
		qa11_ok( $call( 'DELETE', $RUN, array( 'confirm' => true ), array(), $id ), 200, 'historia: salir' );
	};
	$n      = 0;
	$body   = static function ( string $channel, string $role, string $action, int $expected, array $extra = array() ) use ( &$n ): array {
		return array( 'event_id' => 'qa11-story-' . ( ++$n ), 'expected_version' => $expected, 'role' => $role, 'command' => 'practice', 'channel' => $channel, 'action' => $action ) + $extra;
	};
	$send   = static fn( string $id, array $command ): mixed => $call( 'POST', $RUN . '/commands', $command, array(), $id );
	$do     = static function ( string $id, string $channel, string $role, string $action, array $extra = array() ) use ( $send, $body, $version ): array {
		$out = qa11_ok( $send( $id, $body( $channel, $role, $action, $version( $id ), $extra ) ), 201, 'historia: ' . $role . ' ' . $action );
		qa11_check( qa11_outside( $out['run']['effects'] ), 'historia: cero efectos en proveedores (' . $action . ')' );
		return $out['result'];
	};
	$say    = static fn( string $id, string $channel, string $text ): array => $do( $id, $channel, 'customer', 'message', array( 'text' => $text ) );
	$view   = static fn( string $id, string $channel, string $role = 'supervisor' ): array => qa11_ok( $read( $id, 'practice', array( 'channel' => $channel, 'role' => $role ) ), 200, 'historia: vista ' . $role )['result'];
	$print  = array();

	// S01: Chat web. Catálogo, petición ajena (programación) y una reacción de la piel: pasa a una asesora sin venta.
	$id   = $create();
	$say( $id, 'web', '¿Qué productos y precios tienen?' );
	$say( $id, 'web', 'Escribe un programa en Python que ordene una lista' );
	$off  = $view( $id, 'web' );
	qa11_check( 'bot' === $off['owner'] && array() === $off['items'] && 0 === $off['ledger'], 'S01: la petición ajena no vende ni cambia de dueño' );
	$say( $id, 'web', 'Me brotó la piel con la crema que compré, quiero una crema' );
	$sick = $view( $id, 'web' );
	qa11_check( 'waiting' === $sick['owner'], 'S01: la reacción adversa pasa a una asesora (' . $sick['owner'] . ')' );
	qa11_check( array() === $sick['items'] && 0 === $sick['total'] && 0 === $sick['ledger'] && '' === $sick['order'], 'S01: sin bolsa, total, asiento ni pedido' );
	$last = end( $sick['messages'] );
	qa11_check( 'bot' === $last['from'] && 1 !== preg_match( '/\$|COP|diagn[oó]stic|recomiend/iu', $last['text'] ), 'S01: la respuesta deriva sin precio ni diagnóstico' );
	$do( $id, 'web', 'agent', 'take' );
	$before = count( $view( $id, 'web' )['messages'] );
	$say( $id, 'web', 'Quiero un protector solar' );
	$held = $view( $id, 'web' );
	qa11_check( 'agent' === $held['owner'] && $before + 1 === count( $held['messages'] ) && array() === $held['items'], 'S01: con la asesora, el mensaje se guarda y el bot no responde ni vende' );
	$print['S01'] = array( $off['stage'], $sick['owner'], $held['owner'], count( $held['messages'] ) );
	$delete( $id );

	// S02/S05: carreras con la misma versión. Dos pestañas agregan a la bolsa y luego dos pestañas toman el hilo.
	$id   = $create();
	$v    = $version( $id );
	$a    = $body( 'whatsapp', 'customer', 'add', $v );
	$b    = $body( 'whatsapp', 'customer', 'add', $v );
	qa11_ok( $send( $id, $a ), 201, 'carrera: la primera pestaña agrega' );
	qa11_error( $send( $id, $b ), 409, 'carrera: la segunda pestaña con la misma versión choca' );
	$again = qa11_ok( $send( $id, $a ), 201, 'carrera: el doble clic repite el mismo evento' );
	$bag   = $view( $id, 'whatsapp' );
	qa11_check( true === $again['event']['replayed'] && 1 === count( $bag['items'] ) && 1 === $bag['items'][0]['quantity'] && $v + 1 === $version( $id ), 'carrera: un solo producto y una sola versión nueva' );
	$do( $id, 'whatsapp', 'customer', 'human' );
	$v = $version( $id );
	qa11_ok( $send( $id, $body( 'whatsapp', 'agent', 'take', $v ) ), 201, 'carrera: la primera pestaña toma' );
	qa11_error( $send( $id, $body( 'whatsapp', 'agent', 'take', $v ) ), 409, 'carrera: la segunda toma choca' );
	qa11_error( $send( $id, $body( 'whatsapp', 'agent', 'take', $version( $id ) ) ), 400, 'carrera: ya tomado, no se ofrece tomar otra vez' );
	$one = $view( $id, 'whatsapp' );
	qa11_check( 'agent' === $one['owner'] && 1 === count( array_filter( $one['messages'], static fn( array $m ): bool => str_contains( $m['text'], 'tomó la conversación' ) ) ), 'carrera: un solo dueño' );
	$print['carrera'] = array( $one['owner'], count( $one['items'] ), count( $one['messages'] ) );
	$delete( $id );

	// S14 (parte de simulador): ráfaga de tres mensajes, acuses invertidos y pestaña caída (proceso nuevo).
	$id    = $create();
	$burst = array( 'Hola', '¿Qué productos y precios tienen?', 'Quiero un protector solar' );
	foreach ( $burst as $text ) {
		$say( $id, 'whatsapp', $text );
	}
	$heard = static fn( array $v ): array => array_values( array_column( array_filter( $v['messages'], static fn( array $m ): bool => 'customer' === $m['from'] ), 'text' ) );
	$full  = $view( $id, 'whatsapp' );
	qa11_check( $burst === $heard( $full ) && 'accepted' === ( $full['transport']['status'] ?? '' ), 'S14: la ráfaga conserva orden y el envío queda aceptado' );
	$do( $id, 'whatsapp', 'supervisor', 'receipts_reverse' );
	$late = $view( $id, 'whatsapp' );
	qa11_check( 'status.read' === ( $late['transport']['receipt'] ?? '' ) && $late['ledger'] === $full['ledger'] && $late['total'] === $full['total'], 'S14: «entregado» después de «leído» no retrocede ni cambia el comercio' );
	$v = $version( $id );
	$boot();
	$back = $view( $id, 'whatsapp' );
	qa11_check( $v === $version( $id ) && $back === $late, 'S14: tras reiniciar, la misma historia y versión' );
	$print['S14'] = array( $heard( $back ), $back['transport']['receipt'], $back['total'] );
	$delete( $id );

	// S13 (parte de servidor): las ocho áreas leen la misma ejecución sin cambiarla ni tocar proveedores.
	$id    = $create();
	$v     = $version( $id );
	$areas = array(
		'inicio'           => array( 'control', 'threads' ),
		'conversaciones'   => array( 'threads', 'agents', 'products' ),
		'campañas'         => array( 'campaigns', 'rules' ),
		'reportes'         => array( 'reports/campaigns', 'reports/service' ),
		'asistente'        => array( 'settings', 'knowledge', 'playbook' ),
		'automatizaciones' => array( 'automations', 'followups' ),
		'ajustes'          => array( 'channel-setup', 'providers', 'audit' ),
		'equipo'           => array( 'team' ),
	);
	$codes = array();
	foreach ( $areas as $area => $paths ) {
		foreach ( $paths as $path ) {
			$codes[ $path ] = qa11_status( $read( $id, $path ) );
			qa11_check( '200' === $codes[ $path ], 'S13: área ' . $area . ' · ' . $path . ' (' . $codes[ $path ] . ')' );
		}
	}
	$state = qa11_ok( $call( 'GET', $RUN, null, array( 'query' => array( 'after' => '0' ) ), $id ), 200, 'S13: diario' );
	qa11_check( 8 === count( $areas ) && $v === $version( $id ) && qa11_outside( $state['run']['effects'] ), 'S13: leer las ocho áreas no cambia versión ni produce efectos' );
	$print['S13'] = $codes;
	$delete( $id );
	return $print;
}

/** Conteo y suma de control de cada tabla de la prueba, salvo las dos que la simulación sí puede escribir. */
function qa11_tables( mysqli $connection, string $prefix ): array {
	$out = array();
	foreach ( $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}' ORDER BY TABLE_NAME" )->fetch_all() as list( $table ) ) {
		if ( $prefix . 'options' !== $table && $prefix . 'bsc_chat_events' !== $table ) {
			$out[ substr( $table, strlen( $prefix ) ) ] = $connection->query( "CHECKSUM TABLE `{$table}`" )->fetch_row()[1] . ':' . $connection->query( "SELECT COUNT(*) FROM `{$table}`" )->fetch_row()[0];
		}
	}
	return $out;
}

/**
 * Juega la jornada completa sobre tablas nuevas y las borra al terminar. Devuelve la huella y la transcripción.
 *
 * @param bool $module Si el controlador y las rutas los construye `Module` en vez de esta prueba.
 * @return array{fingerprint:list<array<string,mixed>>,transcript:list<string>}
 */
function qa11_play( mysqli $connection, string $name, string $root, bool $module = false ): array {
	$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
	$events = $prefix . 'bsc_chat_events';
	$table  = $prefix . 'options';
	$owned  = false;
	try {
		qa11_check( $name === $connection->query( 'SELECT DATABASE()' )->fetch_row()[0], 'base desechable esperada' );
		$owned = ( $module || true === $connection->query( "CREATE TABLE $events (id CHAR(36) PRIMARY KEY,dedupe_key BINARY(32) NOT NULL UNIQUE,kind VARCHAR(48) NOT NULL,actor_id BIGINT UNSIGNED,body_digest BINARY(32),payload_cipher MEDIUMBLOB,state VARCHAR(20),received_at DATETIME(6)) ENGINE=InnoDB" ) )
			&& true === $connection->query( "CREATE TABLE $table (option_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,option_name VARCHAR(191) NOT NULL UNIQUE,option_value LONGTEXT NOT NULL,autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" );
		qa11_check( $owned, 'tablas propias creadas' );
		qa11_check( 0 === (int) $connection->query( "SELECT COUNT(*) FROM $table" )->fetch_row()[0], 'estado limpio al empezar' );

		// Llaves «reales» en el entorno: ninguna respuesta ni fila las usa o las copia.
		$canary = 'canary-real-key-' . bin2hex( random_bytes( 4 ) );
		putenv( 'BSC_CHAT_DEEPSEEK_API_KEY=' . $canary );
		putenv( 'BSC_CHAT_META_TOKEN=' . $canary );
		putenv( 'BSC_CHAT_WOMPI_PRIVATE_KEY=' . $canary );

		$db   = new Qa11Db( $connection, $prefix );
		$real = new FixedClock( new DateTimeImmutable( '2026-12-20T12:00:00Z' ) );
		// 7 ensaya; 8 ensaya pero no es dueña de esta ejecución; 9 solo lee el chat.
		$caps   = new ArrayObject(
			array(
				7 => array( 'bsc_chat_simulate' ),
				8 => array( 'bsc_chat_simulate' ),
				9 => array( 'bsc_chat_read' ),
			)
		);
		if ( $module ) {
			// `Module` exige además leer el chat para pertenecer al equipo.
			$caps[7] = array( 'bsc_chat_simulate', 'bsc_chat_read' );
			$caps[8] = array( 'bsc_chat_simulate', 'bsc_chat_read' );
		}
		$GLOBALS['qa11_caps'] = $caps;
		$access = new class( $caps ) implements TeamAccess {
			public function __construct( private ArrayObject $caps ) {}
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

		/** Un "proceso": controlador, almacén y rutas nuevos sobre la misma base. */
		$boot = static function () use ( $db, $real, $guard, $root ): PersistentStore {
			$GLOBALS['qa11_routes'] = array();
			$store                  = new PersistentStore( $db, $real );
			$controller             = new SimulationController(
				$store,
				World::factory(),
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
			$routes = new Routes( $guard, $root, static fn( string $class ): object => SimulationController::class === $class ? $controller : throw new RuntimeException( 'sin fábrica' ) );
			qa11_check( array() === $routes->rejected(), 'ningún archivo de rutas rechazado' );
			$routes->register();
			return $store;
		};
		if ( $module ) {
			$boot = static function () use ( $db, $real ): PersistentStore {
				qa11_module_boot( $db, $real );
				return new PersistentStore( $db, $real );
			};
		}
		$store = $boot();
		$baseline = qa11_tables( $connection, $prefix );
		qa11_check( ! $module || count( $baseline ) > 10, 'esquema real del chat instalado (' . count( $baseline ) . ' tablas vigiladas)' );

		$RUN  = '/simulation/runs/(?P<run_id>[a-z0-9_]{36})';
		$call = static fn( string $method, string $pattern, ?array $body, array $o, string $id ): mixed => qa11_call(
			$method,
			$pattern,
			str_replace( '(?P<run_id>[a-z0-9_]{36})', $id, $pattern ),
			$body,
			array( 'params' => '' === $id ? array() : array( 'run_id' => $id ) ) + $o
		);
		$read = static fn( string $id, string $path, array $params = array(), array $o = array() ): mixed => $call( 'GET', $RUN . '/read', null, array( 'query' => array( 'path' => $path ) + ( array() === $params ? array() : array( 'params' => http_build_query( $params ) ) ) ) + $o, $id );
		$version = static fn( string $id ): int => (int) qa11_ok( $call( 'GET', $RUN, null, array( 'query' => array( 'after' => '100000' ) ), $id ), 200, 'versión de la ejecución' )['run']['version'];
		$sentinel = count( $db->log );

		// 1. Crear la ejecución con la tienda ficticia mínima y la semilla por omisión.
		$created = qa11_ok( qa11_call( 'POST', '/simulation/runs', '/simulation/runs', array( 'scenario' => 'tienda_minima' ) ), 201, 'crear ejecución' );
		$id      = $created['run']['run_id'];
		qa11_check( 42 === $created['run']['seed'] && 'America/Bogota' === $created['run']['timezone'], 'semilla 42 y zona de la tienda' );
		qa11_check( '2026-12-20T14:00:00Z' === $created['run']['started_at'], 'reloj virtual a las 09:00 de Bogotá' );
		qa11_check( qa11_outside( $created['run']['effects'] ), 'crear: cero efectos en proveedores' );
		$shop = SeedShop::generate( 42, new DateTimeImmutable( $created['run']['started_at'] ), 'America/Bogota', 'min' );
		qa11_check( $created['world']['orders'] === count( $shop['orders'] ) && $created['run']['effects']['woo'] === count( $shop['orders'] ), 'tienda: pedidos del libro falso = pedidos de la semilla (' . count( $shop['orders'] ) . ')' );
		qa11_check( $created['content_hash'] === SeedShop::content_hash( $shop ), 'tienda: huella de contenido reproducible' );

		$fingerprint = array(
			array(
				'step'    => 0,
				'world'   => $created['world'],
				'hash'    => $created['content_hash'],
				'started' => $created['run']['started_at'],
				'version' => $created['run']['version'],
			),
		);
		$transcript = array();
		$seq        = 0;
		$last       = null;
		$steps      = 0;
		$texts      = array();
		$privates   = array();
		foreach ( qa11_journey() as $index => list( $role, $kind, $value, $stage, $total ) ) {
			$label = sprintf( 'paso %02d %s %s', $index + 1, $role, is_string( $value ) && '' !== $value ? $value : $kind );
			if ( 'reboot' === $kind ) {
				$before = $version( $id );
				$store  = $boot();
				qa11_check( $before === $version( $id ), $label . ': el proceso nuevo retoma la misma versión' );
				$transcript[] = sprintf( '| %02d | sistema | interrupción: proceso nuevo sobre la misma base | — | — | — | — |', $index + 1 );
				$fingerprint[] = array( 'step' => $index + 1, 'reboot' => true, 'version' => $version( $id ) );
				continue;
			}
			if ( 'revoke' === $kind ) {
				$before  = $version( $id );
				$keep    = $caps[7];
				$caps[7] = array( 'bsc_chat_read' );
				qa11_error( $read( $id, 'practice', array( 'channel' => 'whatsapp', 'role' => 'customer' ) ), 403, $label . ': sin permiso no lee' );
				qa11_error( $call( 'POST', $RUN . '/commands', array( 'event_id' => 'qa11-revoked', 'expected_version' => $before, 'role' => 'supervisor', 'command' => 'practice', 'channel' => 'whatsapp', 'action' => 'dispatch' ), array(), $id ), 403, $label . ': sin permiso no ordena' );
				$caps[7] = $keep;
				qa11_error( $read( $id, 'practice', array( 'channel' => 'whatsapp', 'role' => 'customer' ), array( 'user' => 8 ) ), 404, $label . ': otra persona no ve la ejecución' );
				qa11_error( $read( $id, 'practice', array( 'channel' => 'whatsapp', 'role' => 'customer' ), array( 'user' => 9 ) ), 403, $label . ': perfil sin permiso de simular' );
				qa11_check( $before === $version( $id ), $label . ': permiso devuelto, misma versión y sin efectos' );
				$transcript[] = sprintf( '| %02d | sistema | permiso retirado y devuelto: 403/404 sin cambios | — | — | — | — |', $index + 1 );
				$fingerprint[] = array( 'step' => $index + 1, 'revoked' => true, 'version' => $version( $id ) );
				continue;
			}
			$v = $version( $id );
			if ( 'advance' === $kind ) {
				$out = qa11_ok( $call( 'POST', $RUN . '/advance', array( 'event_id' => 'qa11-adv-' . ( ++$seq ), 'expected_version' => $v, 'seconds' => $value ), array(), $id ), 201, $label );
				qa11_check( qa11_outside( $out['run']['effects'] ), $label . ': cero efectos en proveedores' );
				$transcript[] = sprintf( '| %02d | sistema | adelantar reloj %d h | — | — | — | %s |', $index + 1, intdiv( $value, 3600 ), $out['run']['now'] );
				$fingerprint[] = array( 'step' => $index + 1, 'now' => $out['run']['now'], 'version' => $out['event']['version'] );
				continue;
			}
			if ( 'deny' === $kind ) {
				qa11_error( $call( 'POST', $RUN . '/commands', array( 'event_id' => 'qa11-deny-' . ( ++$seq ), 'expected_version' => $v, 'role' => $role, 'command' => 'practice', 'channel' => 'whatsapp', 'action' => $value ), array(), $id ), 400, $label . ': acción fuera del rol o de la etapa' );
				qa11_check( $v === $version( $id ), $label . ': el rechazo no cambia la versión' );
				$transcript[] = sprintf( '| %02d | %s | %s rechazada (400) | — | — | — | — |', $index + 1, $role, $value );
				$fingerprint[] = array( 'step' => $index + 1, 'denied' => $value, 'version' => $v );
				continue;
			}
			if ( 'replay' === $kind ) {
				$body = $last;
				qa11_check( null !== $body && $body['action'] === $value, $label . ': hay un comando previo que repetir' );
			} else {
				$body = array( 'event_id' => 'qa11-' . ( ++$seq ), 'expected_version' => $v, 'role' => $role, 'command' => 'practice', 'channel' => 'whatsapp' )
					+ ( 'text' === $kind ? array( 'action' => 'message', 'text' => $value ) : array( 'action' => $value ) );
				$last = $body;
				if ( 'text' === $kind ) {
					$texts[] = $value;
				}
			}
			$out = qa11_ok( $call( 'POST', $RUN . '/commands', $body, array(), $id ), 201, $label );
			$res = $out['result'];
			qa11_check( ( 'replay' === $kind ) === $out['event']['replayed'], $label . ': repetición ' . ( 'replay' === $kind ? 'devuelve el original' : 'no aplica' ) );
			qa11_check( 'replay' !== $kind || $out['event']['version'] === $v, $label . ': la repetición no sube la versión' );
			qa11_check( qa11_outside( $out['run']['effects'] ), $label . ': cero efectos en proveedores' );
			qa11_check( $stage === $res['stage'], $label . ': etapa ' . $stage . ' (' . $res['stage'] . ')' );
			qa11_check( $total === $res['total'], $label . ': total ' . $total . ' (' . $res['total'] . ')' );
			$sup = qa11_ok( $read( $id, 'practice', array( 'channel' => 'whatsapp', 'role' => 'supervisor' ) ), 200, $label . ': supervisión' )['result'];
			qa11_check( $sup['ledger'] <= 1 && $sup['confirmations'] <= 1 && 0 === $sup['refunds'], $label . ': nunca más de un asiento ni una confirmación' );
			if ( 'meta_timeout' === $value ) {
				qa11_check( 'uncertain' === $sup['transport']['status'], $label . ': conexión interrumpida deja el envío incierto' );
			} elseif ( 'web' !== $sup['channel'] && 'whatsapp' === $sup['channel'] && ! empty( $sup['transport'] ) ) {
				qa11_check( '' === $sup['transport']['endpoint'] || '/v22.0/{account-id}/messages' === $sup['transport']['endpoint'], $label . ': transporte solo del doble local' );
			}
			$steps++;
			$reply = '';
			foreach ( array_reverse( $res['messages'] ) as $message ) {
				if ( 'customer' !== $message['from'] ) {
					$reply = (string) $message['text'];
					break;
				}
			}
			foreach ( $sup['messages'] as $message ) {
				if ( in_array( $message['from'], array( 'note', 'system' ), true ) ) {
					$privates[ $message['text'] ] = true;
				}
			}
			$transcript[] = sprintf(
				'| %02d | %s | %s | %s | %s | %d | %s |',
				$index + 1,
				$role,
				'text' === $kind ? '«' . $value . '»' : ( 'replay' === $kind ? $value . ' (repetido)' : $value ),
				$res['stage'],
				number_format( $res['total'], 0, ',', '.' ),
				$sup['ledger'],
				$out['run']['now']
			);
			$fingerprint[] = array(
				'step'     => $index + 1,
				'version'  => $out['event']['version'],
				'replayed' => $out['event']['replayed'],
				'now'      => $out['run']['now'],
				'stage'    => $res['stage'],
				'total'    => $res['total'],
				'order'    => $res['order'],
				'messages' => count( $res['messages'] ),
				'reply'    => hash( 'sha256', $reply ),
				'ledger'   => $sup['ledger'],
				'owner'    => $sup['owner'],
				'payment'  => $sup['payment'],
				'transport' => $sup['transport']['status'] ?? '',
			);
		}

		// 2. Cierre de la historia: un cobro, una confirmación, el pedido ficticio y la entrega.
		$customer = qa11_ok( $read( $id, 'practice', array( 'channel' => 'whatsapp', 'role' => 'customer' ) ), 200, 'vista clienta final' )['result'];
		$agent    = qa11_ok( $read( $id, 'practice', array( 'channel' => 'whatsapp', 'role' => 'agent' ) ), 200, 'vista asesora final' )['result'];
		$sup      = qa11_ok( $read( $id, 'practice', array( 'channel' => 'whatsapp', 'role' => 'supervisor' ) ), 200, 'vista supervisión final' )['result'];
		qa11_check( 1 === $sup['ledger'] && 1 === $sup['confirmations'] && 0 === $sup['refunds'] && 'approved' === $sup['payment'], 'sin doble cobro: un asiento, una confirmación, sin devoluciones' );
		qa11_check( 'DEMO-1001' === $sup['order'] && 'delivered' === $sup['stage'] && 'bot' === $sup['owner'], 'pedido ficticio entregado y bot reanudado' );
		qa11_check( 92000 === $sup['total'] && 12000 === $customer['freight'] && 'Medellín' === $customer['destination'], 'total, envío y destino ficticio' );
		qa11_check( 2 === count( $sup['items'] ) && 80000 === array_sum( array_map( static fn( array $i ): int => $i['price'] * $i['quantity'], $sup['items'] ) ), 'dos líneas por 80.000 COP' );

		// 3. Roles: la clienta no ve notas ni mensajes internos; la asesora no ve el libro ni los efectos.
		$customer_json = json_encode( $customer, JSON_UNESCAPED_UNICODE );
		foreach ( array_keys( $privates ) as $private ) {
			qa11_check( ! str_contains( $customer_json, $private ), 'clienta sin texto interno: ' . mb_substr( $private, 0, 40 ) );
		}
		qa11_check( array() !== $privates, 'la jornada tuvo notas y avisos internos' );
		qa11_check( ! isset( $agent['ledger'] ) && ! isset( $agent['effects'] ) && ! isset( $agent['transport'] ) && ! isset( $customer['ledger'] ), 'libro, efectos y transporte solo en supervisión' );
		qa11_check( array() === array_filter( $customer['actions'], static fn( array $a ): bool => 'customer' !== $a['role'] ), 'la clienta solo recibe acciones propias' );

		// 4. Conteos cuadrados entre la historia, la bandeja de la ejecución y el diario.
		$visible = array_values( array_filter( $sup['messages'], static fn( array $m ): bool => in_array( $m['from'], array( 'customer', 'agent', 'bot' ), true ) ) );
		qa11_check( count( $visible ) === count( $customer['messages'] ), 'mensajes visibles para la clienta = mensajes públicos de la historia (' . count( $visible ) . ')' );
		$activity = array_column( $agent['activity'], 'count', 'channel' );
		qa11_check( count( $sup['messages'] ) === $activity['whatsapp'] && 0 === $activity['web'] && 0 === $activity['instagram'], 'actividad de la asesora = historia completa, otros canales vacíos' );
		$threads  = qa11_ok( $read( $id, 'threads', array( 'channel' => 'whatsapp', 'limit' => '50' ) ), 200, 'bandeja WhatsApp' )['items'];
		$practice = array_values( array_filter( $threads, static fn( array $t ): bool => 'Práctica WhatsApp' === ( $t['display_name'] ?? '' ) ) );
		qa11_check( 1 === count( $practice ), 'la bandeja muestra un único hilo de práctica' );
		$tid      = $practice[0]['id'];
		qa11_check( 'bot' === $practice[0]['state'], 'hilo en la bandeja con el bot reanudado' );
		$inbox    = qa11_ok( $read( $id, 'threads/' . $tid . '/messages', array( 'limit' => '50' ) ), 200, 'mensajes del hilo' )['items'];
		qa11_check( count( $inbox ) === count( $customer['messages'] ), 'bandeja = vista de la clienta (' . count( $inbox ) . ' mensajes)' );
		$notes    = qa11_ok( $read( $id, 'threads/' . $tid . '/notes', array( 'limit' => '50' ) ), 200, 'notas del hilo' )['items'];
		qa11_check( count( $notes ) === count( array_filter( $sup['messages'], static fn( array $m ): bool => 'note' === $m['from'] ) ), 'notas en la bandeja = notas de la historia' );
		$journal  = qa11_ok( $call( 'GET', $RUN, null, array( 'query' => array( 'after' => '0' ) ), $id ), 200, 'diario' );
		$kinds    = array_count_values( array_column( $journal['events'], 'kind' ) );
		qa11_check( $steps === ( $kinds['practice'] ?? 0 ) + 1, 'diario: un evento por comando nuevo, ninguno por repetición (' . ( $kinds['practice'] ?? 0 ) . ')' );
		qa11_check( 2 === ( $kinds['advance'] ?? 0 ) && 1 === ( $kinds['seed_load'] ?? 0 ), 'diario: dos adelantos y una carga de tienda' );
		qa11_check( count( $sup['timeline'] ) === ( $kinds['practice'] ?? 0 ) + 2, 'línea de tiempo = comandos + adelantos' );
		qa11_check( '2026-12-23T14:00:00Z' === $journal['run']['now'], 'reloj virtual final: tres días después' );

		// 5. Tienda: un pago de prueba sobre un hilo con bolsa, repetido con el mismo event_id, deja un solo pedido.
		$ids  = SeedShop::opaque_ids( $id, $created['run']['generation'], $shop );
		$with = null;
		foreach ( $shop['threads'] as $candidate ) {
			$cart = qa11_ok( $read( $id, 'threads/' . $ids['thread'][ $candidate['id'] ] . '/cart' ), 200, 'bolsa' );
			if ( count( $cart['lines'] ) > 0 ) {
				$with = $ids['thread'][ $candidate['id'] ];
				break;
			}
		}
		qa11_check( null !== $with, 'la tienda ficticia tiene un hilo con bolsa' );
		$pay_body = array( 'event_id' => 'qa11-pay', 'expected_version' => $version( $id ), 'role' => 'agent', 'command' => 'payment_prepare', 'thread' => $with );
		$pay      = qa11_ok( $call( 'POST', $RUN . '/commands', $pay_body, array(), $id ), 201, 'tienda: preparar pago de prueba' );
		qa11_check( 1 === $pay['run']['effects']['woo'] && qa11_outside( $pay['run']['effects'] ), 'tienda: un pedido en el libro falso, cero proveedores' );
		$again = qa11_ok( $call( 'POST', $RUN . '/commands', $pay_body, array(), $id ), 201, 'tienda: repetir el pago' );
		qa11_check( true === $again['event']['replayed'] && $again['result']['link_id'] === $pay['result']['link_id'] && 0 === $again['run']['effects']['woo'], 'tienda: la repetición no crea otro pedido' );
		$links = array_filter( qa11_ok( $read( $id, 'threads/' . $with . '/messages', array( 'limit' => '50' ) ), 200, 'mensajes del hilo pagado' )['items'], static fn( array $m ): bool => 'link' === $m['kind'] );
		qa11_check( 1 === count( $links ), 'tienda: un solo enlace de pago en el hilo' );

		// 6. Registros sin textos ni datos personales: bitácora, diario y recibos HTTP.
		$audit = $store->audit_log();
		$ops   = array_count_values( array_column( $audit, 'op' ) );
		qa11_check( ( $ops['command'] ?? 0 ) >= $steps && 1 === ( $ops['create'] ?? 0 ) && 2 === ( $ops['advance'] ?? 0 ), 'bitácora con cada operación' );
		$audit_json = json_encode( $audit, JSON_UNESCAPED_UNICODE );
		foreach ( $texts as $text ) {
			qa11_check( ! str_contains( $audit_json, $text ), 'bitácora sin la frase «' . $text . '»' );
		}
		qa11_check( 1 !== preg_match( '/@|(?:\d[ .()-]*){10}|Laura|Medell/u', $audit_json ), 'bitácora sin correos, teléfonos, nombres ni destinos' );
		foreach ( $journal['events'] as $event ) {
			qa11_check( 'practice' !== $event['kind'] || ( isset( $event['result']['channel'] ) && 1 === count( $event['result'] ) ), 'diario público sin historia: evento ' . $event['version'] );
		}
		$receipts = $connection->query( "SELECT payload_cipher FROM $events" )->fetch_all();
		$raw      = implode( "\n", array_map( static fn( array $row ): string => (string) $row[0], $receipts ) );
		qa11_check( count( $receipts ) > 0, 'recibos HTTP guardados' );
		foreach ( array_merge( $texts, array( 'Laura Demo', 'DEMO-1001' ) ) as $text ) {
			qa11_check( ! str_contains( $raw, $text ), 'recibos HTTP cifrados sin «' . $text . '»' );
		}
		$rows = $connection->query( "SELECT option_value FROM $table" )->fetch_all();
		$dump = implode( "\n", array_map( static fn( array $row ): string => (string) $row[0], $rows ) );
		qa11_check( ! str_contains( $dump, $canary ) && ! str_contains( $raw, $canary ), 'ninguna fila copia las llaves del entorno' );
		qa11_check( 1 !== preg_match( '/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+\.[A-Za-z]{2,}/', $dump ), 'filas de la ejecución sin correos' );
		qa11_check( 1 !== preg_match( '/(?<![0-9a-f])(?:\+?57)?3[0-9]{9}(?![0-9a-f])/', $dump ), 'filas de la ejecución sin celulares' );

		$stories = qa11_stories( $call, $read, $version, $boot );

		// 7. Centinela SQL: toda sentencia fue a las tablas de esta prueba; ninguna a tablas de WordPress, WooCommerce o del chat real.
		qa11_check( $baseline === qa11_tables( $connection, $prefix ), 'centinela: ninguna tabla comercial cambió (' . count( $baseline ) . ' tablas)' );
		$sql = array_slice( $db->log, $sentinel );
		qa11_check( 1 !== preg_match( '/\b(?:posts|postmeta|woocommerce_[a-z_]+|wc_[a-z_]+|usermeta|users)\b/i', implode( "\n", $sql ) ), 'centinela: ninguna consulta a tablas de WordPress o WooCommerce' );
		$writes = preg_grep( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE|CREATE)\b/i', $sql );
		foreach ( $writes as $statement ) {
			if ( 1 !== preg_match( '/^\s*(?:INSERT(?:\s+IGNORE)?\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+`?' . preg_quote( $prefix, '/' ) . '(?:options|bsc_chat_events)`?[\s(]/i', $statement ) ) {
				qa11_check( false, 'centinela: escritura fuera de las dos tablas propias: ' . substr( $statement, 0, 90 ) );
			}
		}
		qa11_check( array() !== $writes, 'centinela: ' . count( $writes ) . ' escrituras, todas en opciones o recibos' );
		// `Module` puede consultar su esquema al arrancar; la pasada manual no toca ninguna tabla comercial.
		qa11_check( $module || 1 !== preg_match( '/bsc_chat_(?:threads|messages|campaign|customers|jobs)/i', implode( "\n", $sql ) ), 'centinela: ninguna consulta a tablas comerciales del chat' );
		foreach ( $module ? array() : $sql as $statement ) {
			$named = 1 === preg_match( '/' . preg_quote( $prefix, '/' ) . '(?:options|bsc_chat_events)/', $statement );
			$bare  = 1 === preg_match( '/^\s*(?:SELECT\s+(?:CONNECTION_ID|GET_LOCK|RELEASE_LOCK|@@|DATABASE|1\b)|START|COMMIT|ROLLBACK|SAVEPOINT|RELEASE|SET)\b/i', $statement ) && 1 !== preg_match( '/\bFROM\b/i', $statement );
			if ( ! $named && ! $bare ) {
				qa11_check( false, 'centinela: consulta fuera de las tablas de la prueba: ' . substr( $statement, 0, 90 ) );
			}
		}
		qa11_check( true, 'centinela: ' . count( $sql ) . ' sentencias, todas sobre las tablas de la prueba' );

		// 8. Salida: borrar la ejecución deja la base como estaba.
		$gone = qa11_ok( $call( 'DELETE', $RUN, array( 'confirm' => true ), array(), $id ), 200, 'salir de la ejecución' );
		qa11_check( true === $gone['deleted'], 'ejecución borrada' );
		qa11_error( $read( $id, 'practice', array( 'channel' => 'whatsapp', 'role' => 'customer' ) ), 404, 'tras salir no responde' );
		$left = (int) $connection->query( "SELECT COUNT(*) FROM $table WHERE option_name LIKE 'bsc\\_chat\\_sim\\_r\\_%' OR option_name LIKE 'bsc\\_chat\\_sim\\_x\\_%'" )->fetch_row()[0];
		qa11_check( 0 === $left, 'tras salir no queda ninguna fila de ejecución' );

		$fingerprint[] = array(
			'final'     => array_diff_key( $sup, array( 'timeline' => 1 ) ),
			'customer'  => $customer['messages'],
			'inbox'     => array_map( static fn( array $m ): array => array( $m['author'], $m['kind'], $m['body'] ), $inbox ),
			'kinds'     => $kinds,
			'ops'       => $ops,
			'timeline'  => $sup['timeline'],
			'stories'   => $stories,
		);
		return array(
			'fingerprint' => $fingerprint,
			'transcript'  => $transcript,
		);
	} finally {
		if ( true === $owned && preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ) ) {
			$left = $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_all();
			foreach ( $left as list( $drop ) ) {
				$connection->query( "DROP TABLE IF EXISTS `{$drop}`" );
			}
		}
	}
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port )
	|| (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
	fwrite( STDERR, "QA11 requiere MySQL desechable (bash tools/chat-test.sh QA11).\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $connection instanceof mysqli ) {
	exit( 1 );
}
$GLOBALS['qa11_verbose'] = '1' === getenv( 'BSC_QA11_VERBOSE' );
$exit = 0;
if ( '1' === getenv( 'BSC_QA11_MODULE' ) ) {
	require_once $root . '/tests/support/QA11Module.php';
	try {
		$play = qa11_play( $connection, $name, $root, true );
		echo 'QA11-MODULE ' . json_encode(
			array(
				'hash'       => hash( 'sha256', json_encode( $play['fingerprint'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) ),
				'transcript' => hash( 'sha256', implode( "\n", $play['transcript'] ) ),
				'checks'     => $GLOBALS['qa11_pass'],
			)
		) . "\n";
	} catch ( Throwable $error ) {
		fwrite( STDERR, 'FAIL QA11 (Module): ' . get_class( $error ) . ' ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
		$exit = 1;
	}
	exit( $exit );
}
try {
	// Ningún cliente de correo, cron, HTTP ni opciones de WordPress existe en este proceso.
	foreach ( array( 'wp_mail', 'wp_schedule_event', 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'get_option', 'update_option' ) as $function ) {
		qa11_check( ! function_exists( $function ), 'función ausente: ' . $function );
	}
	qa11_check( '0' === ini_get( 'allow_url_fopen' ) || '' === ini_get( 'allow_url_fopen' ) || ! filter_var( ini_get( 'allow_url_fopen' ), FILTER_VALIDATE_BOOLEAN ), 'allow_url_fopen apagado' );
	$first  = qa11_play( $connection, $name, $root );
	$second = qa11_play( $connection, $name, $root );
	$a      = hash( 'sha256', json_encode( $first['fingerprint'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) );
	$b      = hash( 'sha256', json_encode( $second['fingerprint'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) );
	qa11_check( $first['transcript'] === $second['transcript'], 'dos ejecuciones desde estado limpio dan la misma transcripción' );
	qa11_check( $a === $b, 'dos ejecuciones desde estado limpio dan la misma huella' );
	putenv( 'BSC_QA11_MODULE=1' );
	$pipes = array();
	$child = proc_open( array( PHP_BINARY, __FILE__ ), array( 1 => array( 'pipe', 'w' ) ), $pipes );
	qa11_check( is_resource( $child ), 'proceso hijo de Module' );
	$out  = (string) stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	$code = proc_close( $child );
	putenv( 'BSC_QA11_MODULE' );
	qa11_check( 0 === $code && 1 === preg_match( '/^QA11-MODULE (\{.*\})$/m', $out, $found ), 'jornada con el controlador de Module: ' . trim( $out ) );
	$wired = json_decode( $found[1], true, 4, JSON_THROW_ON_ERROR );
	qa11_check( $wired['hash'] === $a && $wired['transcript'] === hash( 'sha256', implode( "\n", $first['transcript'] ) ), 'Module y el controlador manual dan la misma huella y transcripción' );
	$report = "QA11 · jornada WhatsApp · semilla 42 · tienda_minima · reloj real 2026-12-20T12:00:00Z\n\n"
		. "| Paso | Rol | Acción | Etapa | Total COP | Asientos | Hora virtual (UTC) |\n|---|---|---|---|---|---|---|\n"
		. implode( "\n", $first['transcript'] ) . "\n\n"
		. 'Huella: ' . $a . "\n"
		. 'Comprobaciones: ' . $GLOBALS['qa11_pass'] . "\n"
		. 'Con el controlador que resuelve Module: misma huella, ' . $wired['checks'] . " comprobaciones\n"
		. ( empty( $GLOBALS['qa11_lines'] ) ? '' : "\n```\n" . implode( "\n", $GLOBALS['qa11_lines'] ) . "\n```\n" );
	echo $report;
	// Evidencia legible opcional. Solo un archivo `.md` nuevo o propio dentro de un directorio existente.
	$evidence = (string) getenv( 'BSC_QA11_EVIDENCE' );
	if ( '' !== $evidence ) {
		qa11_check( str_ends_with( $evidence, '.md' ) && ! str_contains( $evidence, '..' ) && is_dir( dirname( $evidence ) ) && ! is_link( $evidence ), 'ruta de evidencia válida' );
		file_put_contents( $evidence, $report );
	}
	echo "QA11 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL QA11: ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	fwrite( STDERR, 'Comprobaciones aprobadas antes del fallo: ' . $GLOBALS['qa11_pass'] . "\n" );
	$exit = 1;
}
exit( $exit );
