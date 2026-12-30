<?php
/**
 * Autonomía por intención y canal (ADM02): controlador con un almacén en memoria y concurrencia sobre MySQL desechable.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\AutonomyPolicy;
use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Http\AutonomyController;
use BSC\Chat\Http\Errors;
use BSC\Chat\Infrastructure\Db\AutonomyStore;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Ports\AutonomyStore as AutonomyStorePort;
use BSC\Chat\Ports\UnitOfWork as UnitOfWorkPort;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once __DIR__ . '/../Fakes/FixedClock.php';
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Superficie mínima de wpdb respaldada por una conexión MySQL real. */
final class ADM02Connection {
	/**
	 * Guarda la conexión.
	 *
	 * @param mysqli $connection Conexión aislada.
	 * @param string $prefix Prefijo exclusivo.
	 */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/**
	 * Escapa los valores como texto.
	 *
	 * @param string $sql Consulta con marcadores.
	 * @param string ...$values Valores.
	 */
	public function prepare( string $sql, string ...$values ): string {
		$quoted = array_map( fn( string $value ): string => "'" . $this->connection->real_escape_string( $value ) . "'", $values );
		return sprintf( $sql, ...$quoted );
	}

	/**
	 * Ejecuta una escritura o un comando.
	 *
	 * @param string $sql Consulta preparada.
	 */
	public function query( string $sql ): int|bool {
		$result = $this->connection->query( $sql );
		if ( $result instanceof mysqli_result ) {
			$result->free();
			return true;
		}
		return true === $result && preg_match( '/^(INSERT|UPDATE|DELETE)\b/i', $sql ) ? $this->connection->affected_rows : $result;
	}

	/**
	 * Lee filas asociativas.
	 *
	 * @param string $sql Consulta preparada.
	 * @param string $format Formato solicitado.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$result = $this->connection->query( $sql );
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}

	/**
	 * Lee un valor escalar.
	 *
	 * @param string $sql Consulta.
	 */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}
class_alias( ADM02Connection::class, 'wpdb' );

/** Unidad de trabajo sin transacción para el almacén en memoria. */
final class ADM02Work implements UnitOfWorkPort {
	/**
	 * Ejecuta la operación.
	 *
	 * @param callable $operation Operación.
	 */
	public function run( callable $operation ): mixed {
		return $operation();
	}

	/**
	 * Ejecuta la operación.
	 *
	 * @param callable $operation Operación.
	 */
	public function run_or_join( callable $operation ): mixed {
		return $operation();
	}
}

/** Almacén de niveles en memoria. */
final class ADM02Store implements AutonomyStorePort {
	/** @var array<string,AutonomyLevel> */
	public array $levels = array();
	/** @var array<string,array{accepted:int,edited:int,discarded:int}> */
	public array $stats = array();
	/** @var list<array<string,mixed>> */
	public array $changes = array();

	public function level( string $intent, string $channel ): ?AutonomyLevel {
		return $this->levels[ $intent . ':' . $channel ] ?? null;
	}

	public function lock( string $intent, string $channel, DateTimeImmutable $at ): AutonomyLevel {
		return $this->level( $intent, $channel ) ?? AutonomyLevel::Suggest;
	}

	public function last_auto_demotion( string $intent, string $channel ): ?DateTimeImmutable {
		return null;
	}

	public function set_level( string $intent, string $channel, AutonomyLevel $from, AutonomyLevel $to, int $actor, string $reason, DateTimeImmutable $at ): bool {
		if ( ( $this->level( $intent, $channel ) ?? AutonomyLevel::Suggest ) !== $from ) {
			return false;
		}
		$this->levels[ $intent . ':' . $channel ] = $to;
		$this->changes[]                          = array(
			'intent'     => $intent,
			'channel'    => $channel,
			'from'       => $from->value,
			'to'         => $to->value,
			'reason'     => $reason,
			'actor'      => $actor,
			'actor_name' => 0 === $actor ? null : 'Ana Prueba',
			'at'         => '2026-12-19T12:00:00Z',
		);
		return true;
	}

	public function track( string $id, string $intent, string $channel, DateTimeImmutable $at ): void {}

	public function decide( string $id, string $outcome, DateTimeImmutable $at ): ?array {
		return null;
	}

	public function stats( string $intent, string $channel, DateTimeImmutable $since ): array {
		return $this->stats[ $intent . ':' . $channel ] ?? array(
			'accepted'  => 0,
			'edited'    => 0,
			'discarded' => 0,
		);
	}

	public function recent( string $intent, string $channel, int $limit ): array {
		return array();
	}
}

/**
 * Falla si la condición no se cumple.
 *
 * @param bool   $ok Condición.
 * @param string $message Diagnóstico.
 * @throws RuntimeException Si falla.
 */
function adm02_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Código público con que termina una operación del controlador.
 *
 * @param callable $call Operación.
 */
function adm02_code( callable $call ): string {
	try {
		$call();
		return 'ok';
	} catch ( Errors $error ) {
		return (string) ( new ReflectionProperty( $error, 'code_name' ) )->getValue( $error );
	}
}

/**
 * Compara un valor con el esperado.
 *
 * @param mixed  $actual Valor.
 * @param mixed  $expected Esperado.
 * @param string $label Descripción.
 */
function adm02_same( mixed $actual, mixed $expected, string $label ): void {
	adm02_check( $actual === $expected, $label . ': ' . json_encode( $actual ) . ' en lugar de ' . json_encode( $expected ) );
}

const ADM02_THRESHOLDS = array(
	'min_sample'   => 20,
	'min_rate'     => 80,
	'window_days'  => 30,
	'sample_every' => 5,
);

/**
 * Controlador con almacén en memoria.
 *
 * @param ADM02Store $store Almacén.
 * @param string[]   $capabilities Capacidades del actor.
 * @param int        $team Equipo del actor.
 * @return array{0:AutonomyController,1:AutonomyPolicy}
 */
function adm02_memory( ADM02Store $store, array $capabilities = array( 'bsc_chat_configure' ), int $team = 7 ): array {
	$clock   = new FixedClock( new DateTimeImmutable( '2026-12-19T12:00:00+00:00' ) );
	$policy  = new AutonomyPolicy( $store, $clock, 20, 80, 5, 30, null, 5, new ADM02Work() );
	$ledger  = static function ( int $limit ) use ( $store ): array {
		$versions = array();
		foreach ( $store->changes as $change ) {
			$key              = $change['intent'] . ':' . $change['channel'];
			$versions[ $key ] = ( $versions[ $key ] ?? 0 ) + 1;
		}
		return array(
			'versions' => $versions,
			'changes'  => array_slice( array_reverse( $store->changes ), 0, $limit ),
		);
	};
	$example = static fn(): array => array_fill(
		0,
		5,
		array(
			'text'    => str_repeat( 'é', 400 ),
			'outcome' => 'accepted',
			'at'      => '2026-12-18T10:00:00Z',
		)
	);
	$actor   = static fn( int $user ) => new Actor( $user, $team, $capabilities );
	return array( new AutonomyController( $policy, $store, $clock, $ledger, $example, array( 'whatsapp', 'instagram', 'web' ), ADM02_THRESHOLDS, $actor, 1, 7, 'whatsapp' ), $policy );
}

/**
 * Celda de la matriz por intención y canal.
 *
 * @param array<string,mixed> $matrix Matriz.
 * @param string              $intent Intención.
 * @param string              $channel Canal.
 * @return array<string,mixed>
 * @throws RuntimeException Si no existe.
 */
function adm02_cell( array $matrix, string $intent, string $channel ): array {
	foreach ( $matrix['intents'] as $row ) {
		if ( $row['intent'] === $intent ) {
			foreach ( $row['cells'] as $cell ) {
				if ( $cell['channel'] === $channel ) {
					return $cell;
				}
			}
		}
	}
	throw new RuntimeException( 'sin celda ' . $intent . ':' . $channel );
}

/**
 * Cuerpo válido de un cambio, con las variaciones indicadas.
 *
 * @param array<string,mixed> $over Cambios.
 * @return array<string,mixed>
 */
function adm02_body( array $over = array() ): array {
	return array_merge(
		array(
			'intent'    => 'explore',
			'channel'   => 'web',
			'level'     => 'template',
			'version'   => 0,
			'confirmed' => true,
		),
		$over
	);
}

/**
 * Estadísticas sintéticas de una celda.
 *
 * @param int $accepted Aceptadas.
 * @param int $edited Editadas.
 * @param int $discarded Descartadas.
 * @return array{accepted:int,edited:int,discarded:int}
 */
function adm02_stats( int $accepted, int $edited = 0, int $discarded = 0 ): array {
	return array(
		'accepted'  => $accepted,
		'edited'    => $edited,
		'discarded' => $discarded,
	);
}

/** Reglas del controlador con un almacén en memoria y la política real de IA15. */
function adm02_memory_suite(): void {
	$store                        = new ADM02Store();
	$store->stats['explore:web']  = adm02_stats( 30 );
	$store->stats['stock:web']    = adm02_stats( 12 );
	$store->stats['greeting:web'] = adm02_stats( 18, 5, 2 );
	[ $controller ]               = adm02_memory( $store );
	$matrix                       = $controller->matrix( 5 );
	$allowed                      = array_values( array_map( static fn( array $row ): string => $row['intent'], array_filter( $matrix['intents'], static fn( array $row ): bool => $row['allowed'] ) ) );
	$locked                       = array_values( array_map( static fn( array $row ): string => $row['intent'], array_filter( $matrix['intents'], static fn( array $row ): bool => ! $row['allowed'] ) ) );
	sort( $locked );
	adm02_same( $allowed, AutonomyPolicy::ALLOWED, 'permitidas' );
	adm02_same( $locked, array( 'buy', 'decline_offer', 'human', 'lower_spend', 'other', 'pause', 'price_concern' ), 'bloqueadas' );
	adm02_same( array_sum( array_map( static fn( array $row ): int => $row['allowed'] ? 0 : count( $row['cells'] ), $matrix['intents'] ) ), 0, 'celdas bloqueadas' );
	$explore = adm02_cell( $matrix, 'explore', 'web' );
	adm02_same( array( $explore['level'], $explore['version'], $explore['sample'], $explore['rate'], $explore['raise_blocked'] ), array( 'suggest', 0, 30, 100, null ), 'celda explore' );
	adm02_same( adm02_cell( $matrix, 'stock', 'web' )['raise_blocked'], 'insufficient_sample', 'stock sin muestra' );
	$greeting = adm02_cell( $matrix, 'greeting', 'web' );
	adm02_same( array( $greeting['sample'], $greeting['rate'], $greeting['raise_blocked'] ), array( 25, 72, 'rate_below_threshold' ), 'saludo con tasa baja' );
	adm02_same( $matrix['thresholds'], ADM02_THRESHOLDS + array( 'max_consecutive_auto' => 4 ), 'umbrales' );

	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body( array( 'intent' => 'human', 'level' => 'drafted' ) ) ) ), 'invalid_request', 'human a drafted' );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body( array( 'intent' => 'buy' ) ) ) ), 'invalid_request', 'buy a template' );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body( array( 'intent' => 'health' ) ) ) ), 'invalid_request', 'salud no existe' );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body( array( 'channel' => 'sms' ) ) ) ), 'invalid_request', 'canal desconocido' );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body( array( 'level' => 'full' ) ) ) ), 'invalid_request', 'nivel desconocido' );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body( array( 'confirmed' => false ) ) ) ), 'invalid_request', 'subida sin confirmar' );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body( array( 'intent' => 'stock' ) ) ) ), 'conflict', 'sin muestra' );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body( array( 'intent' => 'greeting' ) ) ) ), 'conflict', 'tasa baja' );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body( array( 'version' => 4 ) ) ) ), 'conflict', 'versión obsoleta' );
	adm02_same( count( $store->changes ), 0, 'nada se escribió con los rechazos' );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body() ) ), 'ok', 'subida válida' );
	adm02_same( $store->levels['explore:web'], AutonomyLevel::Template, 'nivel tras subir' );
	$change = $store->changes[0];
	adm02_same( array( $change['intent'], $change['channel'], $change['from'], $change['to'], $change['reason'], $change['actor'] ), array( 'explore', 'web', 'suggest', 'template', 'manual', 5 ), 'historial' );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body() ) ), 'conflict', 'repetir con la versión vieja' );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body( array( 'level' => 'suggest', 'confirmed' => false, 'version' => 1 ) ) ) ), 'ok', 'bajar sin confirmar' );
	adm02_same( array( $store->levels['explore:web'], count( $store->changes ) ), array( AutonomyLevel::Suggest, 2 ), 'nivel y cambios tras bajar' );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body( array( 'intent' => 'human', 'level' => 'suggest', 'confirmed' => false ) ) ) ), 'ok', 'bloqueada ya en sugerencia' );
	adm02_same( count( $store->changes ), 2, 'sin escritura al repetir el mismo nivel' );

	[ $reader ] = adm02_memory( new ADM02Store(), array( 'bsc_chat_read' ) );
	adm02_same( adm02_code( fn() => $reader->matrix( 5 ) ), 'forbidden', 'lectura sin capacidad' );
	adm02_same( adm02_code( fn() => $reader->change( 5, adm02_body() ) ), 'forbidden', 'escritura sin capacidad' );
	adm02_same( adm02_code( fn() => $reader->examples( 5, array( 'intent' => 'explore', 'via' => 'web' ) ) ), 'forbidden', 'ejemplos sin capacidad' );
	[ $foreign ] = adm02_memory( new ADM02Store(), array( 'bsc_chat_configure' ), 9 );
	adm02_same( adm02_code( fn() => $foreign->matrix( 5 ) ), 'forbidden', 'equipo ajeno' );

	// Ejemplos: tres, de 280 caracteres, solo para intenciones permitidas y canales conocidos.
	$result = $controller->examples( 5, array( 'intent' => 'explore', 'via' => 'web' ) );
	adm02_same( array( count( $result['examples'] ), mb_strlen( $result['examples'][0]['text'] ), array_keys( $result['examples'][0] ), array_keys( $result ) ), array( 3, 280, array( 'text', 'outcome', 'at' ), array( 'intent', 'channel', 'examples' ) ), 'ejemplos' );
	adm02_same( adm02_code( fn() => $controller->examples( 5, array( 'intent' => 'human', 'via' => 'web' ) ) ), 'invalid_request', 'ejemplos de intención bloqueada' );
	adm02_same( adm02_code( fn() => $controller->examples( 5, array( 'intent' => 'explore', 'via' => 'sms' ) ) ), 'invalid_request', 'ejemplos de canal desconocido' );
	adm02_same( adm02_code( fn() => $controller->examples( 5, array( 'intent' => 'explore' ) ) ), 'invalid_request', 'ejemplos sin canal' );

	// El aviso de la pantalla coincide con lo que acepta IA15 en los bordes de muestra y tasa.
	$cases = array(
		'none'  => array( adm02_stats( 0 ), 'insufficient_sample' ),
		'short' => array( adm02_stats( 19 ), 'insufficient_sample' ),
		'exact' => array( adm02_stats( 20 ), null ),
		'edge'  => array( adm02_stats( 16, 4 ), null ),
		'under' => array( adm02_stats( 79, 21 ), 'rate_below_threshold' ),
	);
	foreach ( $cases as $name => [ $stats, $expected ] ) {
		$one                       = new ADM02Store();
		$one->stats['explore:web'] = $stats;
		[ $screen, $policy ]       = adm02_memory( $one );
		$shown                     = adm02_cell( $screen->matrix( 5 ), 'explore', 'web' )['raise_blocked'];
		$ia15                      = null;
		try {
			$policy->change( 'explore', 'web', AutonomyLevel::Template, 5 );
		} catch ( OperationRejected $error ) {
			$ia15 = $error->reason;
		}
		adm02_same( array( $shown, $ia15 ), array( $expected, $expected ), 'pantalla frente a IA15: ' . $name );
	}

	// Los descriptores nuevos declaran lo esperado y no traen manejador.
	$routes = require __DIR__ . '/../../routes/autonomy.php';
	adm02_same(
		array_map( static fn( array $route ): array => array( $route['operation'], $route['method'], $route['path'], $route['capability'] ), $routes ),
		array(
			array( 'Autonomy_matrix', 'GET', '/autonomy', 'bsc_chat_configure' ),
			array( 'Autonomy_examples', 'GET', '/autonomy/examples', 'bsc_chat_configure' ),
			array( 'Autonomy_change', 'POST', '/autonomy/levels', 'bsc_chat_configure' ),
		),
		'rutas'
	);
	adm02_same( count( array_filter( $routes, static fn( array $route ): bool => isset( $route['handler'] ) ) ), 0, 'rutas sin manejador' );
	// APP05: la vista PHP se retiró. La pantalla vive en la aplicación y la navegación la conserva con su sección y permiso.
	$screen = \BSC\Chat\Admin\Screens::by_section( 'asistente', false )['bsc-chat-autonomy'] ?? array();
	adm02_same( array( $screen['section'] ?? '', $screen['capability'] ?? '' ), array( 'asistente', 'bsc_chat_configure' ), 'pantalla' );
	adm02_check( ! is_file( __DIR__ . '/../../views/autonomy.php' ) && ! is_file( __DIR__ . '/../../screens/autonomy.php' ), 'la vista PHP retirada no debe existir' );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "ADM02 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );

/**
 * Abre una conexión propia con la configuración desechable.
 *
 * @param string $prefix Prefijo exclusivo.
 */
function adm02_connect( string $prefix ): ADM02Connection {
	[ , $port ] = explode( ':', (string) getenv( 'BSC_CHAT_TEST_DB_HOST' ) );
	$link       = mysqli_connect( '127.0.0.1', (string) getenv( 'BSC_CHAT_TEST_DB_USER' ), (string) getenv( 'BSC_CHAT_TEST_DB_PASSWORD' ), (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ), (int) $port );
	if ( ! $link instanceof mysqli ) {
		fwrite( STDERR, "ADM02 sin conexión.\n" );
		exit( 1 );
	}
	$connection = new ADM02Connection( $link, $prefix );
	$connection->query( "SET time_zone = '+00:00'" );
	return $connection;
}

$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = adm02_connect( $prefix );
$other  = adm02_connect( $prefix );
$tables = array( 'autonomy_levels', 'autonomy_changes', 'autonomy_outcomes' );
$owned  = false;
$exit   = 0;
try {
	adm02_memory_suite();

	adm02_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'Prefijo ocupado.' );
	$found = Schema::discover_migrations( dirname( __DIR__, 2 ), array() );
	foreach ( $tables as $table ) {
		adm02_check( isset( $found['templates'][ $table ] ), 'Falta la plantilla ' . $table );
		$sql = strtr(
			$found['templates'][ $table ],
			array(
				'{prefix}'  => $prefix,
				'{charset}' => 'utf8mb4',
				'{collate}' => 'utf8mb4_unicode_ci',
			)
		);
		$sql = preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $sql, 1 );
		adm02_check( true === $db->query( $sql ), 'No se pudo crear ' . $table );
		$owned = true;
	}

	// Dos conexiones reales, cada una con su almacén y su política, sobre las mismas tablas.
	$clock    = new FixedClock( new DateTimeImmutable( '2026-12-17T12:00:00Z' ) );
	$work_a   = new UnitOfWork( $db );
	$store_a  = new AutonomyStore( $db, $work_a );
	$policy_a = new AutonomyPolicy( $store_a, $clock, 5, 80, 3, 30, null, 5, $work_a );
	$work_b   = new UnitOfWork( $other );
	$store_b  = new AutonomyStore( $other, $work_b );
	$policy_b = new AutonomyPolicy( $store_b, $clock, 5, 80, 3, 30, null, 5, $work_b );
	$serial   = 0;
	$seed     = static function ( string $intent, string $channel, int $count ) use ( $store_a, $clock, &$serial ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			$id = AutonomyPolicy::suggestion_id( 'adm02', ++$serial );
			$store_a->track( $id, $intent, $channel, $clock->now() );
			$store_a->decide( $id, 'accepted', $clock->now() );
		}
	};
	$rows     = static fn( string $intent, string $channel ): int => (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_autonomy_changes` WHERE intent=%s AND channel=%s", $intent, $channel ) );
	$level    = static fn( string $intent, string $channel ): string => (string) $db->get_var( $db->prepare( "SELECT level FROM `{$prefix}bsc_chat_autonomy_levels` WHERE intent=%s AND channel=%s", $intent, $channel ) );

	// Historial de la conexión A, con un gancho que ejecuta otra persona (conexión B) justo tras el control de versión.
	$hook   = null;
	$ledger = static function ( int $limit ) use ( $db, $prefix, &$hook ): array {
		$versions = array();
		foreach ( $db->get_results( "SELECT intent,channel,COUNT(*) AS total FROM `{$prefix}bsc_chat_autonomy_changes` GROUP BY intent,channel" ) as $row ) {
			$versions[ $row['intent'] . ':' . $row['channel'] ] = (int) $row['total'];
		}
		$run  = $hook;
		$hook = null;
		if ( null !== $run ) {
			$run();
		}
		return array(
			'versions' => $versions,
			'changes'  => array(),
		);
	};
	$actor      = static fn( int $user_id ) => new Actor( $user_id, 7, array( 'bsc_chat_configure' ) );
	$controller = new AutonomyController(
		$policy_a,
		$store_a,
		$clock,
		$ledger,
		static fn(): array => array(),
		array( 'whatsapp', 'instagram', 'web' ),
		array(
			'min_sample'   => 5,
			'min_rate'     => 80,
			'window_days'  => 30,
			'sample_every' => 5,
		),
		$actor,
		1,
		7,
		'whatsapp'
	);

	// 1. Otra persona sube la celda entre la lectura de la versión y el cambio: la segunda recibe 409 y no escribe.
	$seed( 'explore', 'web', 6 );
	$hook = static fn() => $policy_b->change( 'explore', 'web', AutonomyLevel::Template, 9 );
	adm02_same( adm02_code( fn() => $controller->change( 5, adm02_body( array( 'level' => 'drafted' ) ) ) ), 'conflict', 'subida sobre un estado que no se vio' );
	adm02_same( array( $level( 'explore', 'web' ), $rows( 'explore', 'web' ) ), array( 'template', 1 ), 'solo cambió la primera persona' );
	adm02_same( (string) $db->get_var( "SELECT actor_id FROM `{$prefix}bsc_chat_autonomy_changes` WHERE intent='explore'" ), '9', 'autor del único cambio' );

	// 2. Una bajada que otra persona convirtió en subida no se salta la confirmación.
	$seed( 'greeting', 'web', 6 );
	$policy_a->change( 'greeting', 'web', AutonomyLevel::Template, 9 );
	$policy_a->change( 'greeting', 'web', AutonomyLevel::Drafted, 9 );
	adm02_same( $level( 'greeting', 'web' ), 'drafted', 'preparación' );
	$hook = static fn() => $policy_b->change( 'greeting', 'web', AutonomyLevel::Suggest, 9 );
	adm02_same(
		adm02_code(
			fn() => $controller->change(
				5,
				adm02_body(
					array(
						'intent'    => 'greeting',
						'level'     => 'template',
						'version'   => 2,
						'confirmed' => false,
					)
				)
			)
		),
		'conflict',
		'bajada que ya es subida'
	);
	adm02_same( array( $level( 'greeting', 'web' ), $rows( 'greeting', 'web' ) ), array( 'suggest', 3 ), 'no se escribió la subida' );

	// 3. La política decide la confirmación con el nivel bloqueado y no cambia sin el parámetro nuevo.
	adm02_same(
		adm02_code(
			fn() => $controller->change(
				5,
				adm02_body(
					array(
						'intent'    => 'greeting',
						'level'     => 'template',
						'version'   => 3,
						'confirmed' => false,
					)
				)
			)
		),
		'invalid_request',
		'subida sin confirmar con el nivel vigente'
	);
	try {
		$policy_a->change( 'greeting', 'web', AutonomyLevel::Template, 9, null, false );
		throw new RuntimeException( 'subió sin confirmar' );
	} catch ( OperationRejected $error ) {
		adm02_same( $error->reason, 'confirmation_required', 'motivo sin confirmar' );
	}
	try {
		$policy_a->change( 'greeting', 'web', AutonomyLevel::Template, 9, AutonomyLevel::Drafted );
		throw new RuntimeException( 'aceptó un nivel esperado que no era el vigente' );
	} catch ( OperationRejected $error ) {
		adm02_same( $error->reason, 'level_changed', 'motivo de nivel esperado' );
	}
	adm02_same( array( $level( 'greeting', 'web' ), $rows( 'greeting', 'web' ) ), array( 'suggest', 3 ), 'sin escrituras tras los rechazos' );
	adm02_same( $policy_a->change( 'greeting', 'web', AutonomyLevel::Template, 9, AutonomyLevel::Suggest, true ), AutonomyLevel::Template, 'nivel esperado correcto' );
	// Compatibilidad: sin los parámetros nuevos funciona como en IA15.
	adm02_same( $policy_a->change( 'greeting', 'web', AutonomyLevel::Drafted, 9 ), AutonomyLevel::Drafted, 'compatibilidad con IA15' );
	adm02_same( $rows( 'greeting', 'web' ), 5, 'dos cambios más' );

	echo "ADM02 OK: controlador, permisos, lista permitida, versión, confirmación y conflicto entre dos conexiones reales.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'ADM02 falló: ' . ( $error instanceof RuntimeException ? $error->getMessage() : get_class( $error ) . ' ' . $error->getMessage() ) . "\n" );
	$exit = 1;
} finally {
	if ( $owned ) {
		foreach ( $tables as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
	}
	$left = $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" );
	if ( '0' !== $left ) {
		fwrite( STDERR, "ADM02 dejó tablas residuales.\n" );
		$exit = 1;
	}
	$other->connection->close();
	$db->connection->close();
}
exit( $exit );
