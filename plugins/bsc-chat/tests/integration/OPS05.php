<?php
/**
 * Conexión de campañas, reportes, automatizaciones y retiro de vínculos en `Module` (OPS05).
 *
 * En memoria: los descriptores (campañas con resultados, reportes y automatizaciones) son aceptados por `Routes::discover` y
 * resuelven su manejador; las banderas nuevas (`BSC_CHAT_CAMPAIGNS`, `BSC_CHAT_ANALYTICS`) nacen apagadas y un valor inválido las
 * deja apagadas; `CampaignOutcome` no inventa cifras (sin audiencia, sin salida o con la tienda caída); `EraseSubject` valida lo que
 * recibe; y las fuentes de la tienda fallan cerradas.
 *
 * Con el MySQL desechable de Docker (prefijo aleatorio, tablas eliminadas al final): el retiro de vínculos corta lo personal y deja
 * intactos cobros, créditos de venta y reportes agregados, es idempotente y no toca a otra persona; el borrado de privacidad llama al
 * corte dentro de su transacción y la revierte si el corte falla; las campañas pierden el vínculo de la identidad; los ajustes de
 * automatizaciones se versionan y rechazan una escritura vieja; y la pila de analítica de los reportes responde con datos sintéticos
 * antes y después, sin cambiar. Sin MySQL imprime `OPS05 SALTADO MySQL` y solo corre lo anterior.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
spl_autoload_register(
	static function ( string $name ) use ( $root ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) ) {
			$file = $root . '/' . ( str_starts_with( $name, 'BSC\\Chat\\Tests\\' ) ? 'tests/' . str_replace( '\\', '/', substr( $name, strlen( 'BSC\\Chat\\Tests\\' ) ) ) : 'src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once $root . '/tests/Fakes/FixedClock.php';
defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' );
defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );

use BSC\Chat\Application\Analytics\AssignOrderCredit;
use BSC\Chat\Application\Analytics\BuildReport;
use BSC\Chat\Application\Analytics\EraseSubject;
use BSC\Chat\Application\Analytics\LinkOrder;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\AutomationQueries;
use BSC\Chat\Application\Outreach\CampaignOutcome;
use BSC\Chat\Application\Outreach\CampaignResults;
use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\ControlGroup;
use BSC\Chat\Domain\Outreach\Segment;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\ReportsController;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\Analytics\AnalyticsErasureStore;
use BSC\Chat\Infrastructure\Analytics\MySqlAnalyticsStore;
use BSC\Chat\Infrastructure\Analytics\TouchReader;
use BSC\Chat\Infrastructure\Db\AutomationSettings;
use BSC\Chat\Infrastructure\Db\CampaignStore;
use BSC\Chat\Infrastructure\Db\FollowupStore;
use BSC\Chat\Infrastructure\Db\PrivacyStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\CampaignSources;
use BSC\Chat\Module;
use BSC\Chat\Ports\AnalyticsErasure;
use BSC\Chat\Ports\AnalyticsStore;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Doble de WordPress.
	 *
	 * @param mixed $value Valor.
	 * @param int   $flags Opciones.
	 */
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
		return json_encode( $value, $flags );
	}
}

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $what Descripción.
 */
function ops05_check( bool $ok, string $what ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'OPS05: ' . $what );
	}
}

/**
 * UUID v4 aleatorio.
 */
function ops05_uuid(): string {
	$hex = bin2hex( random_bytes( 16 ) );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
}

/**
 * Comprueba que algo lance lo esperado.
 *
 * @param callable $run Operación.
 * @param string   $class Clase de la excepción.
 * @param string   $reason Motivo o mensaje ('' = cualquiera).
 * @param string   $what Descripción.
 */
function ops05_throws( callable $run, string $class, string $reason, string $what ): void {
	try {
		$run();
	} catch ( Throwable $error ) {
		$got = $error instanceof OperationRejected ? $error->reason : $error->getMessage();
		ops05_check( $error instanceof $class && ( '' === $reason || $got === $reason ), $what . ' (llegó ' . get_class( $error ) . ': ' . $got . ')' );
		return;
	}
	throw new RuntimeException( 'OPS05: no lanzó: ' . $what );
}

/** Superficie mínima de `wpdb`: sobre MySQL real si hay conexión, o como doble que anota las consultas. */
class wpdb { // phpcs:ignore Generic.Classes.OpeningBraceSameLine,PEAR.Classes.ClassDeclaration -- Doble de prueba.
	public string $last_error = '';
	public string $charset    = 'utf8mb4';
	public string $collate    = 'utf8mb4_unicode_ci';
	public string $posts      = 'wp_posts';
	public string $postmeta   = 'wp_postmeta';
	/** @var list<string> */
	public array $log = array();
	/** @var list<string|int> Filas que devuelve `get_col` en modo doble. */
	public array $col = array();

	public function __construct( public ?mysqli $connection = null, public string $prefix = 'wp_' ) {}

	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ] ?? '';
				return '%d' === $m[0] ? (string) (int) $v : "'" . ( null === $this->connection ? addslashes( (string) $v ) : $this->connection->real_escape_string( (string) $v ) ) . "'";
			},
			$sql
		);
	}

	public function query( string $sql ): int|bool {
		$this->log[] = $sql;
		if ( null === $this->connection ) {
			return 1;
		}
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^\s*(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}

	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$this->log[] = $sql;
		if ( null === $this->connection ) {
			return array();
		}
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}

	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
	}

	public function get_col( string $sql ): array {
		$this->log[] = $sql;
		if ( null === $this->connection ) {
			return $this->col;
		}
		return array_map( static fn( array $row ): mixed => reset( $row ), $this->get_results( $sql ) );
	}
}

/** Almacén de campañas en memoria, solo con lo que lee `CampaignOutcome`. */
final class Ops05Campaigns implements BSC\Chat\Ports\CampaignStore {
	/** @var array<string,Campaign> */
	public array $campaigns = array();
	/** @var list<array<string,mixed>> */
	public array $members = array();

	public function transaction( callable $run ): mixed {
		return $run();
	}
	public function insert( Campaign $campaign ): void {
		$this->campaigns[ $campaign->id ] = $campaign;
	}
	public function update( Campaign $next, int $expected_version ): void {
		$this->campaigns[ $next->id ] = $next;
	}
	public function find( array $scope, string $id, bool $lock = false ): ?Campaign {
		return $this->campaigns[ $id ] ?? null;
	}
	public function list( array $scope, ?string $state, int $limit ): array {
		return array_values( $this->campaigns );
	}
	public function people( array $scope, int $limit, ?int $asked_since = null, ?array $only = null ): array {
		return array();
	}
	public function replace_members( array $scope, string $campaign_id, array $people, int $now ): int {
		return 0;
	}
	public function members( array $scope, string $campaign_id, ?string $state = null ): array {
		return $this->members;
	}
	public function mark_member( array $scope, string $campaign_id, string $identity_id, string $state, ?string $reason, ?string $job_id, int $now ): void {}
}

/** Corte de vínculos que anota lo que recibe. */
final class Ops05Erasure implements AnalyticsErasure {
	/** @var list<list<string>> */
	public array $calls = array();
	public function unlink_threads( array $thread_ids ): array {
		$this->calls[] = $thread_ids;
		return array(
			'episodes' => 0,
			'signals'  => 0,
			'touches'  => 0,
		);
	}
}

/**
 * Estado que cambia entre pruebas del módulo.
 *
 * @param string|null $mode Modo del módulo, o null para no tocarlo.
 * @param array<string,string|null> $env Variables de entorno (null las borra).
 */
function ops05_module_state( ?string $mode, array $env = array() ): void {
	if ( null !== $mode ) {
		( new ReflectionProperty( Module::class, 'mode' ) )->setValue( null, $mode );
	}
	foreach ( $env as $name => $value ) {
		putenv( null === $value ? $name : $name . '=' . $value );
	}
}

/**
 * Llama a un método privado estático del módulo.
 *
 * @param string $method Método.
 */
function ops05_module_call( string $method ): mixed {
	return ( new ReflectionMethod( Module::class, $method ) )->invoke( null );
}

$memory = array(
	'los descriptores nuevos los acepta Routes::discover y resuelven su manejador' => static function () use ( $root ): void {
		$found = Routes::discover( $root, true );
		ops05_check( array() === $found['rejected'], 'ningún descriptor rechazado: ' . json_encode( $found['rejected'] ) );
		foreach ( array( 'Reports_get', 'Reports_export', 'Campaigns_results', 'Campaigns_list', 'Campaigns_create', 'Campaigns_audience', 'Campaigns_schedule', 'Campaigns_cancel', 'Campaigns_get', 'Automations_list', 'Automations_update', 'Demand_lost', 'Demand_objections' ) as $operation ) {
			ops05_check( isset( $found['accepted'][ $operation ] ), 'aceptada: ' . $operation );
		}
		ops05_check( 'GET' === $found['accepted']['Campaigns_results']['method'] && '/campaigns/{campaign_id}/results' === $found['accepted']['Campaigns_results']['path'], 'resultados: GET /campaigns/{campaign_id}/results' );
		ops05_check( 'bsc_chat_followup' === $found['accepted']['Campaigns_results']['capability'], 'resultados con la capacidad de campañas' );
		ops05_check( 'bsc_chat_monitor' === $found['accepted']['Reports_get']['capability'] && 'bsc_chat_configure' === $found['accepted']['Reports_export']['capability'], 'consultar con monitor, exportar con configurar' );
		ops05_check( ReportsController::class === $found['accepted']['Reports_get']['handler']['class'], 'el manejador de reportes es ReportsController' );
		ops05_check( 'bsc_chat_configure' === $found['accepted']['Automations_update']['capability'] && 'bsc_chat_followup' === $found['accepted']['Automations_list']['capability'], 'automatizaciones: leer con seguimiento, cambiar con configurar' );
		// Sin resolvedor, un descriptor con manejador se rechaza: el módulo lo decide al construir Routes.
		$closed = Routes::discover( $root, false );
		ops05_check( isset( $closed['rejected']['reports.php'] ), 'sin resolvedor, reports.php consta como rechazado' );
	},
	'el módulo apagado no resuelve reportes y las banderas nuevas nacen apagadas' => static function (): void {
		ops05_module_state( 'off', array( 'BSC_CHAT_CAMPAIGNS' => '1', 'BSC_CHAT_ANALYTICS' => '1' ) );
		ops05_check( false === ops05_module_call( 'campaigns_on' ) && false === ops05_module_call( 'analytics_on' ), 'apagado: ninguna bandera cuenta' );
		ops05_throws( static fn() => Module::resolve( ReportsController::class ), RuntimeException::class, '', 'apagado, ReportsController no se resuelve' );
		ops05_module_state( 'simulation', array( 'BSC_CHAT_CAMPAIGNS' => null, 'BSC_CHAT_ANALYTICS' => null ) );
		ops05_check( false === ops05_module_call( 'campaigns_on' ) && false === ops05_module_call( 'analytics_on' ), 'sin variable, apagadas' );
		ops05_module_state( null, array( 'BSC_CHAT_CAMPAIGNS' => 'talvez', 'BSC_CHAT_ANALYTICS' => 'si' ) );
		ops05_check( false === ops05_module_call( 'campaigns_on' ) && false === ops05_module_call( 'analytics_on' ), 'un valor inválido deja la bandera apagada' );
		ops05_module_state( null, array( 'BSC_CHAT_CAMPAIGNS' => '1', 'BSC_CHAT_ANALYTICS' => '0' ) );
		ops05_check( true === ops05_module_call( 'campaigns_on' ) && false === ops05_module_call( 'analytics_on' ), 'cada bandera es independiente' );
		ops05_module_state( 'off', array( 'BSC_CHAT_CAMPAIGNS' => null, 'BSC_CHAT_ANALYTICS' => null ) );
	},
	'CampaignOutcome no inventa cifras' => static function (): void {
		$now      = 1_800_000_000;
		$store    = new Ops05Campaigns();
		$scope    = array(
			'account' => 1,
			'team'    => 2,
			'channel' => 'whatsapp',
		);
		$campaign = Campaign::create( ops05_uuid(), 2, 1, 'Prueba', new Segment( Segment::LAPSED, 60 ), 'Hola. Responde BAJA para no recibir más.', $now + 86400, 9, $now );
		$store->insert( $campaign );
		$sources  = static fn( array $customers, int $start, int $end ): array => array();
		$clock    = new FixedClock( new DateTimeImmutable( '@' . $now ) );
		$outcome  = new CampaignOutcome( $store, new CampaignResults(), new ControlGroup( str_repeat( 's', 32 ), 0 ), $clock, $sources );
		ops05_throws( static fn() => $outcome->handle( $scope, ops05_uuid() ), OperationRejected::class, 'not_found', 'campaña inexistente' );
		$none = $outcome->handle( $scope, $campaign->id );
		ops05_check( 'no_audience' === $none['reason'] && null === $none['groups'] && null === $none['lift'] && null === $none['significant'], 'sin audiencia: sin cifras, en null' );
		$store->members = array(
			array( 'identity_id' => 'i1', 'customer_id' => 11, 'state' => 'scheduled' ),
			array( 'identity_id' => 'i2', 'customer_id' => 12, 'state' => 'skipped' ),
		);
		$early = $outcome->handle( $scope, $campaign->id );
		ops05_check( 'not_started' === $early['reason'] && null === $early['groups'], 'campaña sin salir (borrador): sin cifras' );
		// Programada, con la hora de salida ya pasada.
		$scheduled = $campaign->with_audience( $now, 2 )->scheduled( $now );
		$store->insert( $scheduled );
		$late      = new CampaignOutcome( $store, new CampaignResults(), new ControlGroup( str_repeat( 's', 32 ), 0 ), new FixedClock( new DateTimeImmutable( '@' . ( $now + 3 * 86400 ) ) ), static fn( array $c, int $s, int $e ): array => array(
			array( 'customer' => 11, 'order' => '1', 'amount' => 50000, 'at' => $s + 3600 ),
			array( 'customer' => 11, 'order' => '1', 'amount' => 50000, 'at' => $s + 3600 ), // el mismo pedido dos veces cuenta una
			array( 'customer' => 99, 'order' => '2', 'amount' => 70000, 'at' => $s + 3600 ), // no es de la audiencia
			array( 'customer' => 11, 'order' => '3', 'amount' => 1000, 'at' => $s - 10 ), // antes de la salida
		) );
		$done = $late->handle( $scope, $campaign->id );
		ops05_check( 1 === $done['groups']['treatment']['size'] && 0 === $done['groups']['control']['size'], 'una persona tratada; la omitida no cuenta; control vacío' );
		ops05_check( 1 === $done['groups']['treatment']['orders'] && 50000 === $done['groups']['treatment']['revenue'] && 1 === $done['groups']['treatment']['buyers'], 'un pedido, un comprador, el importe entero' );
		ops05_check( null === $done['lift']['conversion_points'] && null === $done['significant'] && 'sample_too_small' === $done['reason'], 'sin control no hay aumento ni significancia' );
		ops05_check( 0 === $done['ignored']['outside'] && 1 === $done['ignored']['window'] && 1 === $done['ignored']['repeated'], 'lo anterior a la salida y lo repetido se descartan y se cuentan; lo ajeno ni entra' );
		ops05_check( false === $done['control_held'], 'se dice que no hubo grupo de control' );
		$down = new CampaignOutcome( $store, new CampaignResults(), new ControlGroup( str_repeat( 's', 32 ), 0 ), new FixedClock( new DateTimeImmutable( '@' . ( $now + 3 * 86400 ) ) ), static fn() => throw new RuntimeException( 'tienda caída' ) );
		ops05_throws( static fn() => $down->handle( $scope, $campaign->id ), OperationRejected::class, 'unavailable', 'la tienda caída no se vuelve cero' );
	},
	'EraseSubject valida lo que recibe y no llama sin hilos' => static function (): void {
		$erasure = new Ops05Erasure();
		$erase   = new EraseSubject( $erasure, new class() implements AnalyticsStore {
			public ?string $purged = null;
			public function put( string $table, array $fact ): void {}
			public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array {
				return array();
			}
			public function purge( string $now ): void {
				$this->purged = $now;
			}
		} );
		ops05_check( array( 'episodes' => 0, 'signals' => 0, 'touches' => 0 ) === $erase->unlink( array() ) && array() === $erasure->calls, 'sin hilos no consulta' );
		$thread = ops05_uuid();
		$erase->unlink( array( $thread, $thread ) );
		ops05_check( array( array( $thread ) ) === $erasure->calls, 'los hilos repetidos se unen' );
		ops05_throws( static fn() => $erase->unlink( array( "x' OR 1=1 --" ) ), InvalidArgumentException::class, 'invalid_thread', 'un identificador con forma de inyección' );
		ops05_throws( static fn() => $erase->unlink( array( strtoupper( $thread ) ) ), InvalidArgumentException::class, 'invalid_thread', 'solo UUID en minúsculas' );
		ops05_throws( static fn() => $erase->unlink( array_map( static fn() => ops05_uuid(), range( 1, EraseSubject::MAX_THREADS + 1 ) ) ), InvalidArgumentException::class, 'too_many_threads', 'tope de hilos' );
		ops05_check( 1 === count( $erasure->calls ), 'ninguna de las rechazadas llegó al almacén' );
	},
	'las fuentes de la tienda fallan cerradas' => static function (): void {
		$db      = new wpdb();
		$sources = new CampaignSources( $db );
		ops05_throws( static fn() => $sources->buyers( 0, null, null ), RuntimeException::class, 'orders_unavailable', 'sin WooCommerce no hay compradoras' );
		ops05_throws( static fn() => $sources->purchases( array( 1 ), 0, 10 ), RuntimeException::class, 'orders_unavailable', 'ni compras' );
		ops05_throws( static fn() => $sources->expiring( 0 ), RuntimeException::class, 'invalid_days', 'días inválidos' );
		ops05_throws( static fn() => $sources->expiring( 731 ), RuntimeException::class, 'invalid_days', 'días de más' );
		$db->col = array( '5', '0', '7', 'x' );
		ops05_check( array( 5, 7 ) === $sources->expiring( 30 ), 'cupones por vencer: solo cuentas válidas' );
		$sql = end( $db->log );
		ops05_check( str_contains( $sql, "post_type='shop_coupon'" ) && str_contains( $sql, '_bsc_bp_user_id' ) && ! str_contains( $sql, 'post_title' ), 'lee dueño y vencimiento, nunca el código del cupón' );
		$db->last_error = 'boom';
		ops05_throws( static fn() => $sources->expiring( 30 ), RuntimeException::class, 'coupon_read_failed', 'un error de la base cierra el paso' );
	},
);

$failed = 0;
$run    = static function ( array $cases, string $label ) use ( &$failed ): void {
	$names = array_keys( $cases );
	foreach ( array( $names, array_reverse( $names ) ) as $pass => $order ) {
		foreach ( $order as $name ) {
			try {
				$cases[ $name ]();
			} catch ( Throwable $error ) {
				++$failed;
				fwrite( STDERR, 'FALLA ' . $label . ' [' . ( 0 === $pass ? 'orden' : 'inverso' ) . '] ' . $name . ': ' . $error->getMessage() . "\n" );
			}
		}
	}
};
$run( $memory, 'memoria' );
if ( $failed > 0 ) {
	exit( 1 );
}
echo "OPS05 en memoria OK\n";

// ===== MySQL real con prefijo propio. Se omite solo sin base desechable autorizada. =====
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$dbn  = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$usr  = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pwd  = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint ) || (int) $endpoint[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $dbn ) || '' === $usr || 'root' === strtolower( $usr ) || false === $pwd || '' === $pwd || ! extension_loaded( 'mysqli' ) ) {
	echo "OPS05 SALTADO MySQL: falta base desechable autorizada.\n";
	echo "OPS05 OK\n";
	exit( 0 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$link = mysqli_connect( '127.0.0.1', $usr, $pwd, $dbn, (int) $endpoint[1] );
ops05_check( $link instanceof mysqli, 'conexión MySQL' );
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new wpdb( $link, $prefix );
$exit   = 0;
$map    = array(
	'{prefix}'  => $prefix,
	'{charset}' => 'utf8mb4',
	'{collate}' => 'utf8mb4_unicode_ci',
);
$made   = false;
if ( ! function_exists( 'get_user_by' ) ) {
	/**
	 * Doble de WordPress: solo conoce a una persona sintética.
	 *
	 * @param string $field Campo.
	 * @param string $value Correo.
	 */
	function get_user_by( string $field, string $value ): object|false {
		return 'sintetica@example.invalid' === $value ? (object) array( 'ID' => (int) ( $GLOBALS['ops05_user'] ?? 0 ) ) : false;
	}
}
try {
	ops05_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	// Todas las tablas del chat, de las migraciones con formato CREATE TABLE (001 y de la 004 en adelante).
	foreach ( glob( $root . '/migrations/*.php' ) ?: array() as $file ) {
		if ( preg_match( '/\/00[23]_/', $file ) ) {
			continue;
		}
		foreach ( require $file as $name => $ddl ) {
			if ( ! is_string( $ddl ) ) {
				continue; // Pasos sobre tablas existentes (DB05), no DDL de creación.
			}
			ops05_check( true === $db->query( strtr( $ddl, $map ) ), 'creación de ' . $name . ' (' . $db->last_error . ')' );
			$made = true;
		}
	}
	( new MySqlAnalyticsStore( $db ) )->migrate();
	ops05_check( 6 === (int) $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '{$prefix}bsc\\_bi\\_%'" ), 'las seis tablas de analítica' );
	( new MySqlAnalyticsStore( $db ) )->migrate(); // Reanudable.

	$crypto  = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$work    = new UnitOfWork( $db );
	$store   = new MySqlAnalyticsStore( $db );
	$clock   = new FixedClock( new DateTimeImmutable( '2026-12-20 12:00:00', new DateTimeZone( 'UTC' ) ) );
	$expires = '2027-06-01 00:00:00.000000';
	$scope   = array(
		'account' => 1,
		'team'    => 2,
		'channel' => 'whatsapp',
	);

	/**
	 * Siembra los hechos analíticos de una persona con dos hilos y un pedido pagado.
	 *
	 * @param int $order Pedido.
	 * @return array{threads:list<string>,episodes:list<string>}
	 */
	$seed = static function ( int $order ) use ( $store, $db, $prefix, $expires ): array {
		$threads  = array( ops05_uuid(), ops05_uuid() );
		$episodes = array();
		foreach ( $threads as $i => $thread ) {
			$episode    = ops05_uuid();
			$episodes[] = $episode;
			$at         = '2026-12-1' . ( 1 + $i ) . ' 15:00:00.000000';
			$store->put(
				'episodes',
				array(
					'id'         => $episode,
					'thread_id'  => $thread,
					'channel'    => 'whatsapp',
					'purpose'    => 'purchase',
					'started_at' => $at,
					'outcome'    => 'resolved',
					'expires_at' => $expires,
				)
			);
			$db->query( "UPDATE `{$prefix}bsc_bi_episodes` SET subject_key=UNHEX('" . hash( 'sha256', 'persona' . $order ) . "') WHERE id='{$episode}'" );
			$store->put(
				'signals',
				array(
					'event_key'   => hash( 'sha256', 'senal' . $episode ),
					'episode_id'  => $episode,
					'channel'     => 'whatsapp',
					'object_key'  => hash( 'sha256', 'objeto' . $episode ),
					'parent_key'  => hash( 'sha256', 'padre' . $episode ),
					'kind'        => 'message.in',
					'actor'       => 'customer',
					'occurred_at' => $at,
					'received_at' => $at,
					'expires_at'  => $expires,
				)
			);
			$store->put(
				'touches',
				array(
					'touch_key'   => hash( 'sha256', 'toque' . $episode ),
					'episode_id'  => $episode,
					'session_key' => hash( 'sha256', 'sesion' . $episode ),
					'evidence'    => 'session',
					'receipt_ref' => hash( 'sha256', 'comprobante' . $episode ),
					'occurred_at' => $at,
					'expires_at'  => $expires,
				)
			);
		}
		$store->put(
			'order_credit',
			array(
				'order_id'      => $order,
				'model_version' => 'last_touch_v1',
				'episode_id'    => $episodes[1],
				'evidence'      => 'session',
				'assigned_at'   => '2026-12-12 16:00:00.000000',
				'expires_at'    => $expires,
			)
		);
		$store->put(
			'movements',
			array(
				'evidence_key'  => hash( 'sha256', 'cobro' . $order ),
				'order_id'      => $order,
				'kind'          => 'payment',
				'amount_minor'  => 12000000,
				'currency'      => 'COP',
				'effective_at'  => '2026-12-12 16:00:00.000000',
				'received_at'   => '2026-12-12 16:00:00.000000',
			)
		);
		return array(
			'threads'  => $threads,
			'episodes' => $episodes,
		);
	};
	/**
	 * Huella de lo que no debe cambiar: cobros, créditos y conteos de episodios, señales y toques.
	 *
	 * @param list<int> $orders Pedidos.
	 */
	$ledger = static function ( array $orders ) use ( $db, $prefix ): string {
		$in = implode( ',', $orders );
		return hash(
			'sha256',
			json_encode(
				array(
					$db->get_results( "SELECT order_id,model_version,episode_id,evidence,assigned_at FROM `{$prefix}bsc_bi_order_credit` WHERE order_id IN ({$in}) ORDER BY order_id" ),
					$db->get_results( "SELECT HEX(evidence_key) k,order_id,kind,amount_minor,currency,effective_at FROM `{$prefix}bsc_bi_movements` WHERE order_id IN ({$in}) ORDER BY order_id" ),
					$db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_episodes`" ),
					$db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_signals`" ),
					$db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_touches`" ),
					$db->get_results( "SELECT purpose,channel,started_at,outcome,expires_at FROM `{$prefix}bsc_bi_episodes` ORDER BY started_at,purpose" ),
				)
			)
		);
	};
	/**
	 * Informe de servicio agregado, sin lo personal.
	 *
	 * @param AnalyticsStore $analytics Almacén.
	 */
	$report = static function ( AnalyticsStore $analytics ): string {
		$reader = new TouchReader( $analytics );
		$policy = new AttributionPolicy( array() );
		$assign = new AssignOrderCredit( $analytics, $policy, new LinkOrder( $analytics, $policy, $reader->for_episode( ... ), $reader->episode( ... ), $reader->credits( ... ) ) );
		$built  = ( new BuildReport( $analytics, $assign ) )->build( 'service', '2026-12-01', '2026-12-20', array( 'whatsapp', 'instagram' ), '2026-12-20 12:00:00.000000' );
		unset( $built['freshness'] );
		return hash( 'sha256', json_encode( $built ) );
	};
	/**
	 * Cuántas filas de una tabla conservan algo personal.
	 *
	 * @param list<string> $threads Hilos de la persona.
	 * @param list<string> $episodes Episodios.
	 * @return array{by_thread:int,subject:int,object:int,session:int}
	 */
	$linked = static function ( array $threads, array $episodes ) use ( $db, $prefix ): array {
		$t = "'" . implode( "','", $threads ) . "'";
		$e = "'" . implode( "','", $episodes ) . "'";
		return array(
			'by_thread' => (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_episodes` WHERE thread_id IN ({$t})" ),
			'subject'   => (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_episodes` WHERE id IN ({$e}) AND subject_key IS NOT NULL" ),
			'object'    => (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_signals` WHERE episode_id IN ({$e}) AND (object_key IS NOT NULL OR parent_key IS NOT NULL OR media_key IS NOT NULL)" ),
			'session'   => (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_touches` WHERE episode_id IN ({$e}) AND (session_key IS NOT NULL OR receipt_ref IS NOT NULL)" ),
		);
	};

	$real = array(
		'el retiro corta lo personal y deja la venta conciliada' => static function () use ( $seed, $store, $db, $ledger, $report, $linked ): void {
			$order  = random_int( 100000, 900000 );
			$other  = $order + 1;
			$mine   = $seed( $order );
			$theirs = $seed( $other );
			$before = $ledger( array( $order, $other ) );
			$read   = $report( $store );
			$kept   = $linked( $theirs['threads'], $theirs['episodes'] );
			ops05_check( 2 === $linked( $mine['threads'], $mine['episodes'] )['by_thread'] && 2 === $linked( $mine['threads'], $mine['episodes'] )['subject'], 'antes: hay vínculos' );
			$erase  = new EraseSubject( new AnalyticsErasureStore( $db ), $store );
			$done   = $erase->unlink( $mine['threads'] );
			ops05_check( array( 'episodes' => 2, 'signals' => 2, 'touches' => 2 ) === $done, 'cuenta lo cambiado: ' . json_encode( $done ) );
			ops05_check( array( 'by_thread' => 0, 'subject' => 0, 'object' => 0, 'session' => 0 ) === $linked( $mine['threads'], $mine['episodes'] ), 'después: ningún vínculo personal' );
			ops05_check( $before === $ledger( array( $order, $other ) ), 'cobros, créditos y conteos intactos: la venta sigue conciliada' );
			ops05_check( $kept === $linked( $theirs['threads'], $theirs['episodes'] ) && 2 === $kept['by_thread'], 'otra persona no cambia' );
			ops05_check( $read === $report( $store ), 'el informe agregado da lo mismo antes y después' );
			ops05_check( array( 'episodes' => 0, 'signals' => 0, 'touches' => 0 ) === $erase->unlink( $mine['threads'] ), 'repetir no cambia nada' );
			ops05_check( $before === $ledger( array( $order, $other ) ), 'la repetición tampoco toca la venta' );
			$tombs = array();
			foreach ( $store->read( 'episodes', '2026-12-01 00:00:00.000000', '2026-12-31 00:00:00.000000' ) as $row ) {
				if ( in_array( $row['id'], $mine['episodes'], true ) ) {
					$tombs[] = (string) $row['thread_id'];
				}
			}
			ops05_check( 2 === count( array_unique( $tombs ) ) && array() === array_intersect( $tombs, array_merge( $mine['threads'], $theirs['threads'] ) ), 'el hilo original no reaparece y cada episodio conserva un valor único' );
		},
		'la purga por vencimiento no toca cobros ni gasto' => static function () use ( $seed, $store, $db, $prefix ): void {
			$order = random_int( 100000, 900000 );
			$mine  = $seed( $order );
			$store->put(
				'ad_day',
				array(
					'account_id'    => 'act1',
					'ad_id'         => 'ad' . $order,
					'local_day'     => '2026-12-12',
					'timezone_name' => 'America/Bogota',
					'currency'      => 'COP',
					'adset_id'      => 'as1',
					'campaign_id'   => 'c1',
					'impressions'   => 10,
					'clicks'        => 1,
					'spend_minor'   => 500,
					'synced_at'     => '2026-12-13 00:00:00.000000',
				)
			);
			$payments = (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_movements`" );
			$spend    = (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_ad_day`" );
			( new EraseSubject( new AnalyticsErasureStore( $db ), $store ) )->purge( '2028-01-01 00:00:00.000000' );
			ops05_check( 0 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_episodes`" ) && 0 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_touches`" ), 'vencido: episodios y toques fuera' );
			ops05_check( $payments === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_movements`" ) && $spend === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_ad_day`" ), 'cobros y gasto se conservan' );
			ops05_check( $payments >= 1 && count( $mine['threads'] ) === 2, 'había cobros' );
		},
		'sin tablas de analítica el corte no estorba al borrado' => static function () use ( $link ): void {
			$empty = new wpdb( $link, 'x' . bin2hex( random_bytes( 5 ) ) . '_' );
			$erase = new EraseSubject( new AnalyticsErasureStore( $empty ), new MySqlAnalyticsStore( $empty ) );
			ops05_check( array( 'episodes' => 0, 'signals' => 0, 'touches' => 0 ) === $erase->unlink( array( ops05_uuid() ) ), 'sin tablas, no hay nada que cortar' );
			ops05_throws( static fn() => $erase->unlink( array( 'no-es-uuid' ) ), InvalidArgumentException::class, 'invalid_thread', 'pero un identificador inválido se rechaza igual' );
		},
		'las campañas pierden el vínculo de la identidad borrada' => static function () use ( $db, $work, $crypto, $prefix, $scope ): void {
			$campaigns = new CampaignStore( $db, $work, $crypto, static fn( int $account, string $channel ): string => 'proveedor-' . $account );
			$campaign  = Campaign::create( ops05_uuid(), 2, 1, 'Retiro', new Segment( Segment::LAPSED, 30 ), 'Hola. Responde BAJA para no recibir más.', time() + 86400, 9, time() );
			$campaigns->transaction( static fn() => $campaigns->insert( $campaign ) );
			$back = $campaigns->find( $scope, $campaign->id );
			ops05_check( null !== $back && 'Retiro' === $back->name && 'Hola. Responde BAJA para no recibir más.' === $back->body, 'el texto con tildes sobrevive al guardado' );
			$a         = array( 'identity_id' => ops05_uuid(), 'thread_id' => ops05_uuid(), 'customer_id' => 71 );
			$b         = array( 'identity_id' => ops05_uuid(), 'thread_id' => ops05_uuid(), 'customer_id' => 72 );
			$campaigns->transaction( static fn() => $campaigns->replace_members( $scope, $campaign->id, array( $a, $b ), time() ) );
			$campaigns->transaction( static fn() => $campaigns->mark_member( $scope, $campaign->id, $b['identity_id'], 'sent', 'delivered', null, time() ) );
			$released = $work->run( static fn() => $campaigns->release_identity( $a['identity_id'], time() ) );
			ops05_check( 1 === $released, 'una fila cambiada' );
			$rows = array();
			foreach ( $campaigns->members( $scope, $campaign->id ) as $row ) {
				$rows[ $row['identity_id'] ] = $row;
			}
			ops05_check( 0 === $rows[ $a['identity_id'] ]['customer_id'] && 'cancelled' === $rows[ $a['identity_id'] ]['state'] && 'erased' === $rows[ $a['identity_id'] ]['reason'], 'pendiente: sin cuenta, cancelada, con motivo' );
			ops05_check( '00000000-0000-0000-0000-000000000000' === $rows[ $a['identity_id'] ]['thread_id'], 'sin hilo' );
			ops05_check( 72 === $rows[ $b['identity_id'] ]['customer_id'] && 'sent' === $rows[ $b['identity_id'] ]['state'], 'otra persona no cambia' );
			ops05_check( 0 === $work->run( static fn() => $campaigns->release_identity( $a['identity_id'], time() ) ), 'repetir no cambia nada' );
			ops05_check( 1 === $work->run( static fn() => $campaigns->release_identity( $b['identity_id'], time() ) ) && 'sent' === $campaigns->members( $scope, $campaign->id, 'sent' )[0]['state'], 'ya enviada: pierde el vínculo y conserva el estado de envío' );
		},
		'el borrado de privacidad corta los vínculos en su transacción y se revierte si el corte falla' => static function () use ( $db, $work, $crypto, $prefix, $store, $seed, $ledger, $linked ): void {
			$order    = random_int( 100000, 900000 );
			$mine     = $seed( $order );
			$customer   = random_int( 1000000, 9000000 );
			$GLOBALS['ops05_user'] = $customer;
			$identities = array( ops05_uuid(), ops05_uuid() );
			$stamp      = gmdate( 'Y-m-d H:i:s' );
			// Una identidad por canal (un hilo por identidad), las dos de la misma cuenta de tienda.
			foreach ( $identities as $i => $identity ) {
				ops05_check( 1 === $db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_identities` (id,channel,account_key,subject_key,profile_cipher,customer_id,verified_at,created_at) VALUES (%s,%s,UNHEX(%s),UNHEX(%s),'x',{$customer},'{$stamp}','{$stamp}')", $identity, 0 === $i ? 'whatsapp' : 'instagram', bin2hex( random_bytes( 32 ) ), bin2hex( random_bytes( 32 ) ) ) ), 'identidad' );
				ops05_check( 1 === $db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_threads` (id,identity_id,team_id,state,last_inbound_at,last_activity_at) VALUES (%s,%s,2,'bot','{$stamp}','{$stamp}')", $mine['threads'][ $i ], $identity ) ), 'hilo' );
			}
			$identity = $identities[0];
			$before = $ledger( array( $order ) );
			// Corte que falla: el borrado completo se revierte y la identidad conserva su cuenta.
			$broken = new PrivacyStore( $db, $work, $crypto, null, null, static function (): void {
				throw new RuntimeException( 'corte caído' );
			} );
			ops05_throws( static fn() => $broken->erase( 'sintetica@example.invalid', 10 ), RuntimeException::class, 'corte caído', 'el corte caído detiene el borrado' );
			ops05_check( 2 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_identities` WHERE customer_id={$customer}" ), 'las identidades conservan su cuenta: nada se confirmó' );
			ops05_check( 2 === $linked( $mine['threads'], $mine['episodes'] )['by_thread'], 'ni se tocó la analítica' );
			// Corte real.
			$calls = array();
			$good  = new PrivacyStore(
				$db,
				$work,
				$crypto,
				null,
				null,
				static function ( string $id, array $threads ) use ( $store, $db, &$calls ): void {
					$calls[] = array( $id, $threads );
					( new EraseSubject( new AnalyticsErasureStore( $db ), $store ) )->unlink( $threads );
				}
			);
			ops05_check( 2 === $good->erase( 'sintetica@example.invalid', 10 ), 'dos identidades borradas' );
			$seen = array();
			foreach ( $calls as $call ) {
				$seen[ $call[0] ] = $call[1];
			}
			ops05_check( 2 === count( $calls ) && array( $mine['threads'][0] ) === ( $seen[ $identities[0] ] ?? null ) && array( $mine['threads'][1] ) === ( $seen[ $identities[1] ] ?? null ), 'el corte recibió cada identidad con su hilo' );
			ops05_check( array( 'by_thread' => 0, 'subject' => 0, 'object' => 0, 'session' => 0 ) === $linked( $mine['threads'], $mine['episodes'] ), 'sin vínculos personales tras el borrado' );
			ops05_check( $before === $ledger( array( $order ) ), 'cobros y créditos intactos tras el borrado' );
			ops05_check( 0 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_identities` WHERE customer_id={$customer}" ), 'las identidades perdieron su cuenta' );
			ops05_check( 1 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_movements` WHERE order_id={$order}" ), 'el cobro sigue asentado' );
		},
		'los ajustes de automatizaciones se versionan y rechazan una escritura vieja' => static function () use ( $db, $work, $crypto, $prefix ): void {
			$settings  = new AutomationSettings( $db, $work, static fn(): int => 9 );
			$followups = new FollowupStore( $db, $work, $crypto, static fn( int $id, string $channel ): string => 'proveedor-' . $id, static fn( array $s, array $job ): array => array(), 9 );
			$ascope    = array(
				'account' => 1,
				'team'    => 5 + random_int( 1, 100000 ),
				'channel' => 'whatsapp',
			);
			$queries   = new AutomationQueries(
				$followups,
				static fn( array $s ): array => $settings->read( $s ),
				static fn( array $s, array $state ) => $settings->save( $s, $state ),
				static fn( array $s, string $name ): ?string => 'ok_plantilla' === $name ? 'approved' : null,
				static fn( array $s, string $key ): int => 0
			);
			$first = $queries->list( $ascope );
			ops05_check( 1 === $first['version'] && 11 === count( $first['items'] ), 'sin fila: versión 1 y once automatizaciones' );
			foreach ( $first['items'] as $item ) {
				ops05_check( false === $item['enabled'], 'todas apagadas: ' . $item['key'] );
			}
			ops05_throws( static fn() => $queries->update( $ascope, 'cart', array( 'version' => 1, 'enabled' => true ) ), OperationRejected::class, 'conflict', 'sin plantilla aprobada no se enciende' );
			$one = $queries->update( $ascope, 'cart', array( 'version' => 1, 'template_name' => 'ok_plantilla', 'delay_minutes' => 90 ) );
			ops05_check( 2 === $one['version'] && 90 === $one['item']['delay_minutes'], 'primer guardado: versión 2' );
			ops05_throws( static fn() => $queries->update( $ascope, 'cart', array( 'version' => 1, 'delay_minutes' => 120 ) ), OperationRejected::class, 'conflict', 'la versión vieja no pisa' );
			$two = $queries->update( $ascope, 'cart', array( 'version' => 2, 'enabled' => true ) );
			ops05_check( 3 === $two['version'] && true === $two['item']['enabled'], 'con plantilla aprobada se enciende' );
			ops05_check( 3 === $queries->list( $ascope )['version'] && '90' === (string) $queries->list( $ascope )['items'][0]['delay_minutes'], 'la lista lee lo guardado' );
			// Una escritura que llegó tarde (versión 2 → 3 cuando alguien ya llegó a 3) la rechaza el almacén, no solo la consulta.
			ops05_throws( static fn() => $work->run( static fn() => $settings->save( $ascope, array( 'version' => 3, 'items' => array() ) ) ), OperationRejected::class, 'conflict', 'el almacén exige la versión anterior' );
			ops05_check( 3 === $settings->read( $ascope )['version'] && true === $settings->read( $ascope )['items']['cart']['enabled'], 'lo guardado no cambió' );
			// Otro equipo no ve ni cambia lo de este.
			$other = array_merge( $ascope, array( 'team' => $ascope['team'] + 1 ) );
			ops05_check( 1 === $queries->list( $other )['version'] && false === $queries->list( $other )['items'][0]['enabled'], 'otro equipo sigue en blanco' );
			$state = $db->get_row( "SELECT version,items_json,updated_by FROM `{$prefix}bsc_chat_automation_settings` WHERE team_id={$ascope['team']}" );
			ops05_check( 9 === (int) $state['updated_by'] && ! str_contains( (string) $state['items_json'], '@' ), 'guarda quién cambió y ningún dato de personas' );
		},
	);
	$run( $real, 'mysql' );
	if ( $failed > 0 ) {
		$exit = 1;
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'OPS05 FALLÓ: ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	if ( $made || true ) {
		$tables = $db->get_col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" );
		foreach ( $tables as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
		$left = (string) $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" );
		if ( '0' !== $left ) {
			fwrite( STDERR, "OPS05: quedaron {$left} tablas con el prefijo {$prefix}\n" );
			$exit = 1;
		}
	}
}
if ( 0 === $exit ) {
	echo "OPS05 MySQL OK\nOPS05 OK\n";
}
exit( $exit );
