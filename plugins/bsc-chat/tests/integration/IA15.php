<?php
/**
 * Niveles de autonomía por intención y canal sobre MySQL desechable.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\ActionRegistry;
use BSC\Chat\Application\Assistant\AutonomyPolicy;
use BSC\Chat\Application\Assistant\ProcessTurn;
use BSC\Chat\Application\Assistant\RecordSuggestionOutcome;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Db\AutonomyStore;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Ports\ContextBuilder;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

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
final class IA15Connection {
	/**
	 * @param mysqli $connection Conexión aislada.
	 * @param string $prefix Prefijo exclusivo.
	 */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** Fragmento de consulta tras el cual el hijo espera, para forzar el solapamiento de dos conexiones. */
	public string $pause = '';

	/** @var list<string> Errores de MySQL vistos por esta conexión. */
	public array $errors = array();

	/**
	 * Ejecuta una consulta, registra su error y espera si coincide con el punto de pausa.
	 *
	 * @param string $sql Consulta preparada.
	 */
	private function run( string $sql ): mysqli_result|bool {
		$result = $this->connection->query( $sql );
		if ( false === $result ) {
			$this->errors[] = $this->connection->errno;
		}
		if ( '' !== $this->pause && str_contains( $sql, $this->pause ) ) {
			usleep( 1_500_000 );
		}
		return $result;
	}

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
	 * Ejecuta una escritura.
	 *
	 * @param string $sql Consulta preparada.
	 */
	public function query( string $sql ): int|bool {
		$result = $this->run( $sql );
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
		$result = $this->run( $sql );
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
class_alias( IA15Connection::class, 'wpdb' );

/** Historial en memoria de un único hilo. */
final class IA15Threads implements ConversationStore {
	public Conversation $thread;
	public string $id = 'thread';
	/** @var list<Message> */
	public array $rows = array();
	public function __construct() {
		$this->reset();
	}
	public function reset( string $id = 'thread' ): void {
		$this->id     = $id;
		$this->thread = new Conversation( $id, 'identity', 1 );
		$this->rows   = array();
	}
	public function identity( Identity $identity ): Identity { throw new LogicException(); }
	public function thread( string $identity_id, int $team_id ): Conversation { return $this->thread; }
	public function get( string $id, int $team_id ): ?Conversation {
		return $this->id === $id && 1 === $team_id ? $this->thread : null;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->thread->assert_version( $expected );
		$this->thread = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->thread->assert_version( $expected );
		$this->rows[] = $message;
		return $this->thread = $this->thread->next_message();
	}
	/** @return list<Message> */
	public function messages( string $id, int $team_id, int $after ): array { return $this->rows; }
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void { throw new LogicException(); }
	public function read_position( string $id, int $team_id, int $agent_id ): int { return 0; }
}

/**
 * Falla si la condición esperada no se cumple.
 *
 * @param bool   $ok Condición.
 * @param string $message Diagnóstico sin datos personales.
 * @throws RuntimeException Si falla.
 */
function ia15_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Comprueba que la operación se rechaza con el motivo indicado.
 *
 * @param callable $operation Operación.
 * @param string   $reason Motivo esperado.
 */
function ia15_rejects( callable $operation, string $reason ): void {
	try {
		$operation();
	} catch ( OperationRejected $error ) {
		ia15_check( $reason === $error->reason, 'motivo inesperado: ' . $error->reason . ' en lugar de ' . $reason );
		return;
	}
	throw new RuntimeException( 'no se rechazó: ' . $reason );
}


/**
 * Abre una conexión propia con la configuración desechable.
 *
 * @param string $prefix Prefijo exclusivo.
 */
function ia15_connect( string $prefix ): IA15Connection {
	mysqli_report( MYSQLI_REPORT_OFF );
	[ , $port ] = explode( ':', (string) getenv( 'BSC_CHAT_TEST_DB_HOST' ) );
	$link       = mysqli_connect( '127.0.0.1', (string) getenv( 'BSC_CHAT_TEST_DB_USER' ), (string) getenv( 'BSC_CHAT_TEST_DB_PASSWORD' ), (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ), (int) $port );
	if ( ! $link instanceof mysqli ) {
		fwrite( STDERR, "IA15 hijo sin conexión.\n" );
		exit( 1 );
	}
	$db = new IA15Connection( $link, $prefix );
	$db->query( "SET time_zone = '+00:00'" );
	return $db;
}

/**
 * Lanza hijos con conexión propia, los sincroniza y recoge su salida.
 *
 * @param string       $prefix Prefijo.
 * @param list<string> $args Argumentos de cada hijo.
 * @return list<string>
 */
function ia15_race( string $prefix, array $args ): array {
	$procs = array();
	foreach ( $args as $arg ) {
		$p = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, ...explode( ',', $arg ) ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		ia15_check( is_resource( $p ) && "READY\n" === fgets( $pipes[1] ), 'Hijo no preparado' );
		$procs[] = array( $p, $pipes );
	}
	foreach ( $procs as [ , $pipes ] ) {
		fwrite( $pipes[0], "GO\n" );
		fflush( $pipes[0] );
	}
	$out = array();
	foreach ( $procs as [ $p, $pipes ] ) {
		$out[] = trim( (string) fgets( $pipes[1] ) );
		foreach ( $pipes as $pipe ) {
			fclose( $pipe );
		}
		ia15_check( 0 === proc_close( $p ), 'Hijo con error' );
	}
	return $out;
}

if ( isset( $argv[1] ) && '--child' === $argv[1] ) {
	$cdb    = ia15_connect( (string) $argv[2] );
	$cwork  = new UnitOfWork( $cdb );
	$cstore = new AutonomyStore( $cdb, $cwork );
	$cclock = new FixedClock( new DateTimeImmutable( (string) $argv[6] ) );
	$cpol   = new AutonomyPolicy( $cstore, $cclock, 5, 80, 3, 30, null, 5, $cwork );
	$crec   = new RecordSuggestionOutcome( $cstore, $cpol, $cwork, $cclock );
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	fgets( STDIN );
	try {
		if ( 'record' === $argv[3] ) {
			$cdb->pause = 'SELECT outcome FROM';
			$res        = $crec->record( AutonomyPolicy::suggestion_id( 'race', (int) $argv[5] ), 'discarded' );
		} else {
			$cdb->pause = 'autonomy_changes';
			$res        = $cstore->set_level( (string) $argv[4], 'racechan', AutonomyLevel::Template, AutonomyLevel::Suggest, 0, 'race', $cclock->now() ) ? 'applied' : 'stale';
		}
	} catch ( Throwable $e ) {
		$res = 'EXC ' . get_class( $e ) . ' ' . $e->getMessage();
	}
	fwrite( STDOUT, $res . '|' . implode( ',', $cdb->errors ) . "\n" );
	exit( 0 );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "IA15 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $connection instanceof mysqli ) {
	fwrite( STDERR, "IA15 no pudo conectar.\n" );
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new IA15Connection( $connection, $prefix );
$tables = array( 'autonomy_levels', 'autonomy_changes', 'autonomy_outcomes' );
$owned  = false;
$exit   = 0;
try {
	ia15_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'Prefijo ocupado.' );
	ia15_check( true === $db->query( "SET time_zone = '+00:00'" ), 'UTC no disponible.' );

	// La migración se descubre con el formato de F09 y define las tres tablas.
	$found = Schema::discover_migrations( dirname( __DIR__, 2 ), array() );
	ia15_check( ! isset( $found['rejected']['008_autonomy.php'] ), 'La migración 008 fue rechazada.' );
	foreach ( $tables as $table ) {
		ia15_check( isset( $found['templates'][ $table ] ), 'Falta la plantilla ' . $table );
		$sql = strtr( $found['templates'][ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) );
		$sql = preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $sql, 1 );
		ia15_check( true === $db->query( $sql ), 'No se pudo crear ' . $table );
		ia15_check( true === $db->query( $sql ), 'La migración no es reanudable: ' . $table );
		$owned = true;
	}

	$clock  = new FixedClock( new DateTimeImmutable( '2026-12-17T12:00:00Z' ) );
	$work   = new UnitOfWork( $db );
	$store  = new AutonomyStore( $db, $work );
	$notice = array();
	$policy = new AutonomyPolicy( $store, $clock, 5, 80, 3, 30, static function ( string $intent, string $channel, string $reason ) use ( &$notice ): void { $notice[] = $intent . '/' . $channel . '/' . $reason; }, 5, $work );
	$record = new RecordSuggestionOutcome( $store, $policy, $work, $clock );
	$serial = 0;
	// Registra una sugerencia y su desenlace, avanzando el reloj un minuto.
	$decide = static function ( string $intent, string $channel, string $outcome ) use ( $policy, $record, $clock, &$serial ): string {
		$id = AutonomyPolicy::suggestion_id( 'seed', ++$serial );
		$policy->track( $id, $intent, $channel );
		$clock->set( $clock->now()->modify( '+1 minute' ) );
		return $record->record( $id, $outcome );
	};

	// Normal: por defecto todo es sugerencia, incluso en un canal sin fila.
	ia15_check( AutonomyLevel::Suggest === $policy->level( 'explore', 'whatsapp' ), 'el defecto no es sugerencia' );

	// Adverso: sin muestra suficiente no se sube de nivel.
	foreach ( array( 'accepted', 'accepted', 'accepted', 'accepted' ) as $outcome ) {
		$decide( 'explore', 'whatsapp', $outcome );
	}
	ia15_rejects( static fn() => $policy->change( 'explore', 'whatsapp', AutonomyLevel::Template, 9 ), 'insufficient_sample' );
	ia15_check( AutonomyLevel::Suggest === $policy->level( 'explore', 'whatsapp' ), 'subió sin muestra' );

	// Adverso: muestra suficiente pero con aceptación baja (editadas no cuentan como aceptadas).
	$decide( 'stock', 'web', 'accepted' );
	$decide( 'stock', 'web', 'accepted' );
	$decide( 'stock', 'web', 'edited' );
	$decide( 'stock', 'web', 'edited' );
	$decide( 'stock', 'web', 'discarded' );
	ia15_rejects( static fn() => $policy->change( 'stock', 'web', AutonomyLevel::Template, 9 ), 'rate_below_threshold' );

	// Adverso: solo suben las intenciones de la lista de permitidas. Traspaso, compra, precio, gasto y
	// «otra» quedan fuera aun con muestra perfecta, y lo que no existe en el vocabulario es desconocido.
	foreach ( array( 'human', 'buy', 'other', 'price_concern', 'lower_spend', 'pause', 'decline_offer' ) as $locked ) {
		for ( $i = 0; $i < 5; $i++ ) {
			$decide( $locked, 'whatsapp', 'accepted' );
		}
		ia15_rejects( static fn() => $policy->change( $locked, 'whatsapp', AutonomyLevel::Template, 9 ), 'locked_intent' );
		ia15_check( AutonomyLevel::Suggest === $policy->level( $locked, 'whatsapp' ), 'intención bloqueada subió' );
	}
	// Una fila manipulada directamente en la base tampoco libera una intención bloqueada.
	$db->query( "INSERT INTO `{$prefix}bsc_chat_autonomy_levels` (intent,channel,level,changed_by,changed_at) VALUES ('human','whatsapp','drafted',1,'2026-12-17 12:00:00.000000')" );
	ia15_check( AutonomyLevel::Suggest === $policy->level( 'human', 'whatsapp' ), 'la fila manipulada liberó traspaso' );
	// Valores desconocidos o inválidos.
	ia15_rejects( static fn() => $policy->change( 'inventada', 'whatsapp', AutonomyLevel::Template, 9 ), 'unknown_intent' );
	ia15_rejects( static fn() => $policy->change( 'complaint', 'whatsapp', AutonomyLevel::Template, 9 ), 'unknown_intent' );
	foreach ( Intent::cases() as $case ) {
		ia15_check( in_array( $case->value, AutonomyPolicy::ALLOWED, true ) || AutonomyLevel::Suggest === AutonomyPolicy::fixed( AutonomyLevel::Drafted )->level( $case->value, 'whatsapp' ), 'una intención no permitida salió automática: ' . $case->value );
	}
	ia15_rejects( static fn() => $policy->change( 'explore', 'Web; DROP', AutonomyLevel::Template, 9 ), 'invalid_channel' );

	// Normal: con muestra y tasa suficientes sube, deja historial y solo para ese canal.
	for ( $i = 0; $i < 6; $i++ ) {
		$decide( 'explore', 'whatsapp', 'accepted' );
	}
	ia15_check( AutonomyLevel::Template === $policy->change( 'explore', 'whatsapp', AutonomyLevel::Template, 9 ), 'no subió con muestra suficiente' );
	ia15_check( AutonomyLevel::Template === $policy->level( 'explore', 'whatsapp' ) && AutonomyLevel::Suggest === $policy->level( 'explore', 'web' ), 'el nivel no es por canal' );
	$log = $db->get_results( "SELECT from_level,to_level,actor_id,reason FROM `{$prefix}bsc_chat_autonomy_changes` WHERE intent='explore'" );
	ia15_check( 1 === count( $log ) && 'suggest' === $log[0]['from_level'] && 'template' === $log[0]['to_level'] && '9' === $log[0]['actor_id'] && 'manual' === $log[0]['reason'], 'historial de subida' );

	// ProcessTurn: misma intención, canal en automático sale sin asesora; en sugerencia queda interna.
	$threads  = new IA15Threads();
	$context  = new class() implements ContextBuilder {
		public function build( string $text ): SafeContext { return new SafeContext( $text ); }
	};
	$queued   = 0;
	$handoffs = 0;
	$channel  = 'whatsapp';
	$actions  = new ActionRegistry( array( 'explore' => static fn( SafeContext $c, Conversation $t ): string => '¿Qué buscas en tu rutina?' ) );
	$turn     = new ProcessTurn(
		$threads, $work, $clock, $context, $actions,
		static fn( SafeContext $c ): Intent => Intent::Explore,
		static fn(): ?IntentClassifier => null,
		static fn(): bool => true,
		static function ( Conversation $t ) use ( &$queued ): void { ++$queued; },
		static function ( Conversation $t ) use ( &$handoffs ): void { ++$handoffs; },
		static function (): void {},
		$policy,
		static function ( Conversation $t ) use ( &$channel ): string { return $channel; }
	);
	ia15_check( 'pending' === $turn->handle( 'thread', 1, 1, 1, 'Rutina' ) && 1 === $queued && 0 === $handoffs, 'automático no salió sin asesora' );
	ia15_check( ConversationState::Bot === $threads->thread->state, 'automático cambió el estado' );
	$threads->reset();
	$channel = 'web';
	ia15_check( 'suggested' === $turn->handle( 'thread', 1, 1, 1, 'Rutina' ) && 1 === $queued && 1 === $handoffs, 'sugerencia no quedó interna' );
	ia15_check( 1 === count( $threads->rows ), 'mensaje de sugerencia' );
	$pending = $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_autonomy_outcomes` WHERE intent='explore' AND channel='web' AND outcome='pending'" );
	ia15_check( '1' === $pending, 'la sugerencia no quedó registrada como pendiente' );
	// El desenlace se identifica por hilo y secuencia del mensaje interno.
	$sid = AutonomyPolicy::suggestion_id( 'thread', 1 );
	ia15_check( 'recorded' === $record->record( $sid, 'edited' ), 'no registró desenlace' );
	ia15_check( 'duplicate' === $record->record( $sid, 'accepted' ), 'un segundo desenlace cambió el primero' );
	ia15_check( 'edited' === $db->get_var( "SELECT outcome FROM `{$prefix}bsc_chat_autonomy_outcomes` WHERE intent='explore' AND channel='web'" ), 'el primer desenlace no se conservó' );
	ia15_rejects( static fn() => $record->record( AutonomyPolicy::suggestion_id( 'nunca', 1 ), 'accepted' ), 'unknown_suggestion' );
	ia15_rejects( static fn() => $record->record( $sid, 'enviada' ), 'invalid_outcome' );

	// Una intención bloqueada con fila manipulada sigue siendo traspaso en el turno.
	$threads->reset();
	$bad = new ProcessTurn(
		$threads, $work, $clock, $context, new ActionRegistry( array( 'human' => static fn(): string => 'no debe salir' ) ),
		static fn( SafeContext $c ): Intent => Intent::Human,
		static fn(): ?IntentClassifier => null,
		static fn(): bool => true,
		static function ( Conversation $t ) use ( &$queued ): void { ++$queued; },
		static function ( Conversation $t ) use ( &$handoffs ): void { ++$handoffs; },
		static function (): void {},
		$policy,
		static fn(): string => 'whatsapp'
	);
	ia15_check( 'handoff' === $bad->handle( 'thread', 1, 1, 1, 'Quiero hablar con alguien' ) && 1 === $queued, 'traspaso salió automático' );

	// Racha de descartes: baja a sugerencia, registra el cambio y avisa una sola vez.
	ia15_check( array() === $notice, 'aviso previo inesperado' );
	ia15_check( 'recorded' === $decide( 'explore', 'whatsapp', 'discarded' ) && 'recorded' === $decide( 'explore', 'whatsapp', 'discarded' ), 'descartes previos' );
	ia15_check( AutonomyLevel::Template === $policy->level( 'explore', 'whatsapp' ), 'bajó antes de la racha' );
	ia15_check( 'demoted' === $decide( 'explore', 'whatsapp', 'discarded' ), 'la racha no bajó el nivel' );
	ia15_check( AutonomyLevel::Suggest === $policy->level( 'explore', 'whatsapp' ), 'el nivel sigue alto tras la racha' );
	ia15_check( array( 'explore/whatsapp/discard_streak' ) === $notice, 'el equipo no fue avisado' );
	$log = $db->get_results( "SELECT to_level,actor_id,reason FROM `{$prefix}bsc_chat_autonomy_changes` WHERE intent='explore' ORDER BY id DESC LIMIT 1" );
	ia15_check( 'suggest' === $log[0]['to_level'] && '0' === $log[0]['actor_id'] && 'discard_streak' === $log[0]['reason'], 'historial de bajada' );
	$decide( 'explore', 'whatsapp', 'discarded' );
	ia15_check( 1 === count( $notice ), 'avisó de nuevo sin nivel que bajar' );
	// Enfriamiento: tras la bajada solo cuenta la muestra posterior a ella, aunque la ventana aún tenga aceptadas antiguas.
	ia15_rejects( static fn() => $policy->change( 'explore', 'whatsapp', AutonomyLevel::Template, 9 ), 'insufficient_sample' );
	for ( $i = 0; $i < 3; $i++ ) {
		$decide( 'explore', 'whatsapp', 'accepted' );
	}
	ia15_rejects( static fn() => $policy->change( 'explore', 'whatsapp', AutonomyLevel::Template, 9 ), 'insufficient_sample' );
	$decide( 'explore', 'whatsapp', 'accepted' );
	ia15_check( AutonomyLevel::Template === $policy->change( 'explore', 'whatsapp', AutonomyLevel::Template, 9 ), 'no subió con muestra nueva posterior a la bajada' );
	ia15_check( AutonomyLevel::Suggest === $policy->change( 'explore', 'whatsapp', AutonomyLevel::Suggest, 9 ), 'bajar a mano debe permitirse' );

	// Tasa bajo el umbral sin racha: alternar descartes y aceptadas.
	for ( $i = 0; $i < 5; $i++ ) {
		$decide( 'compare_sizes', 'web', 'accepted' );
	}
	$policy->change( 'compare_sizes', 'web', AutonomyLevel::Drafted, 9 );
	ia15_check( AutonomyLevel::Drafted === $policy->level( 'compare_sizes', 'web' ), 'no subió a redactado' );
	$result = array();
	for ( $i = 0; $i < 6; $i++ ) {
		$result[] = $decide( 'compare_sizes', 'web', 'discarded' );
		$result[] = $decide( 'compare_sizes', 'web', 'accepted' );
	}
	ia15_check( in_array( 'demoted', $result, true ) && AutonomyLevel::Suggest === $policy->level( 'compare_sizes', 'web' ), 'la tasa baja no bajó el nivel' );
	ia15_check( 'compare_sizes/web/low_acceptance' === $notice[1], 'motivo de la tasa baja' );

	// Las salidas fuera de la ventana de 30 días no cuentan.
	$clock->set( $clock->now()->modify( '+40 days' ) );
	ia15_rejects( static fn() => $policy->change( 'compare_sizes', 'web', AutonomyLevel::Template, 9 ), 'insufficient_sample' );

	// Muestreo: en automático, solo con ProcessTurn::handle(), una racha de descartes de las sugerencias
	// muestreadas baja el nivel. Sin llamar a track() a mano: el turno registra lo que corresponde.
	$sc = 'telegram';
	for ( $i = 0; $i < 20; $i++ ) {
		$decide( 'explore', $sc, 'accepted' );
	}
	$policy->change( 'explore', $sc, AutonomyLevel::Template, 9 );
	$channel   = $sc;
	$automatic = 0;
	$discarded = 0;
	$result    = '';
	for ( $i = 0; $i < 60 && 'demoted' !== $result; $i++ ) {
		$name = 's' . $i;
		$threads->reset( $name );
		$turn_result = $turn->handle( $name, 1, 1, 1, 'Rutina' );
		if ( 'pending' === $turn_result ) {
			++$automatic;
			continue;
		}
		ia15_check( 'suggested' === $turn_result, 'turno inesperado: ' . $turn_result );
		$last   = end( $threads->rows );
		$result = $record->record( AutonomyPolicy::suggestion_id( $name, $last->sequence_no ), 'discarded' );
		++$discarded;
	}
	ia15_check( 'demoted' === $result && 3 === $discarded, 'la racha de descartes muestreados no bajó el nivel ' );
	ia15_check( $automatic >= 2 && $automatic <= 20, 'el muestreo no dejó salir turnos en automático' );
	ia15_check( AutonomyLevel::Suggest === $policy->level( 'explore', $sc ) && in_array( 'explore/telegram/discard_streak', $notice, true ), 'bajada o aviso' );
	$threads->reset( 'after' );
	ia15_check( 'suggested' === $turn->handle( 'after', 1, 1, 1, 'Rutina' ), 'tras la bajada el turno debe quedar como sugerencia' );
	ia15_check( $policy->sampled( 's1', 1 ) === $policy->sampled( 's1', 1 ) && false === ( new AutonomyPolicy() )->sampled( 's1', 1 ) && false === ( new AutonomyPolicy( $store, $clock, 5, 80, 3, 30, null, 0, $work ) )->sampled( 's1', 1 ), 'muestreo determinista y desactivable' );

	// El nivel de un canal con valores inválidos se rechaza en el almacén en lugar de truncarse.
	$hash = AutonomyPolicy::suggestion_id( 'v', 1 );
	ia15_rejects( static fn() => $store->track( $hash, 'explore', 'Web; DROP', $clock->now() ), 'invalid_channel' );
	ia15_rejects( static fn() => $store->track( $hash, 'explore', 'canalmuylargo1', $clock->now() ), 'invalid_channel' );
	ia15_rejects( static fn() => $store->track( $hash, 'x' . str_repeat( 'a', 40 ), 'web', $clock->now() ), 'unknown_intent' );
	ia15_rejects( static fn() => $store->level( 'explore', 'canalmuylargo1' ), 'invalid_channel' );
	$policy->track( $hash, 'explore', 'canalmuylargo1' );
	// Canal inválido en un turno real: degrada a sugerencia, no revierte el turno y no deja desenlace.
	$channel = 'canalmuylargo1';
	$threads->reset( 'badchan' );
	ia15_check( 'suggested' === $turn->handle( 'badchan', 1, 1, 1, 'Rutina' ), 'canal inválido debe terminar en sugerencia' );
	ia15_check( 1 === count( $threads->rows ) && ConversationState::Bot !== $threads->thread->state, 'el turno con canal inválido no dejó sugerencia y traspaso' );
	ia15_check( '0' === $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_autonomy_outcomes` WHERE channel='canalmuylargo1'" ), 'hay desenlace con canal inválido' );
	// Cobertura del muestreo: con N=4 y N=5 ningún hilo queda sin muestrear tras 2N turnos (dos secuencias por turno).
	foreach ( array( 4, 5 ) as $every ) {
		$sampler = new AutonomyPolicy( $store, $clock, 5, 80, 3, 30, null, $every, $work );
		for ( $t = 0; $t < 2000; $t++ ) {
			$hit = false;
			for ( $k = 1; $k <= 2 * $every && ! $hit; $k++ ) {
				$hit = $sampler->sampled( 'cover' . $t, 2 * $k );
			}
			ia15_check( $hit, "hilo sin muestrear con N={$every}" );
		}
	}
	ia15_check( AutonomyLevel::Suggest === $policy->level( 'explore', 'canalmuylargo1' ), 'canal inválido debe resolverse como sugerencia' );
	ia15_check( '0' === $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_autonomy_outcomes` WHERE suggestion_id='{$hash}'" ), 'se guardó un desenlace con canal inválido' );

	// Una fila con nivel inválido se lee como sugerencia y la aplicación puede corregirla.
	$db->query( "INSERT INTO `{$prefix}bsc_chat_autonomy_levels` (intent,channel,level,changed_by,changed_at) VALUES ('stock','sms','bogus',1,'2026-12-17 12:00:00.000000')" );
	ia15_check( null === $store->level( 'stock', 'sms' ) && AutonomyLevel::Suggest === $policy->level( 'stock', 'sms' ), 'nivel inválido no se leyó como sugerencia' );
	ia15_check( true === $store->set_level( 'stock', 'sms', AutonomyLevel::Suggest, AutonomyLevel::Template, 9, 'manual', $clock->now() ) && AutonomyLevel::Template === $store->level( 'stock', 'sms' ), 'no se corrigió la fila inválida' );
	ia15_check( false === $store->set_level( 'stock', 'sms', AutonomyLevel::Suggest, AutonomyLevel::Drafted, 9, 'manual', $clock->now() ), 'un cambio con nivel esperado viejo debe devolver false' );

	// Carreras con dos conexiones reales (procesos hijos). Cada hijo espera tras su lectura para forzar el solape.
	$base = $clock->now()->format( 'Y-m-d\TH:i:s\Z' );
	$moment = static fn( int $offset ): string => $clock->now()->modify( "+{$offset} seconds" )->format( 'Y-m-d\TH:i:s\Z' );
	// A) Dos descartes simultáneos que juntos completan la racha: debe bajar una sola vez.
	$race = 'racea';
	for ( $i = 0; $i < 20; $i++ ) {
		$decide( 'compare_sizes', $race, 'accepted' );
	}
	$policy->change( 'compare_sizes', $race, AutonomyLevel::Template, 9 );
	$decide( 'compare_sizes', $race, 'discarded' );
	foreach ( array( 1, 2 ) as $n ) {
		$store->track( AutonomyPolicy::suggestion_id( 'race', $n ), 'compare_sizes', $race, $clock->now() );
	}
	$clock->set( $clock->now()->modify( '+1 minute' ) );
	$outs = ia15_race( $prefix, array( "record,compare_sizes,1,{$moment( 5 )}", "record,compare_sizes,2,{$moment( 6 )}" ) );
	$kinds = array_map( static fn( string $o ): string => explode( '|', $o )[0], $outs );
	sort( $kinds );
	ia15_check( array( 'demoted', 'recorded' ) === $kinds, 'carrera de descartes: ' . implode( ' ; ', $outs ) );
	ia15_check( '' === explode( '|', $outs[0] )[1] && '' === explode( '|', $outs[1] )[1], 'error de MySQL en la carrera de descartes: ' . implode( ' ; ', $outs ) );
	ia15_check( AutonomyLevel::Suggest === $policy->level( 'compare_sizes', $race ), 'dos descartes concurrentes no bajaron el nivel' );
	ia15_check( '1' === $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_autonomy_changes` WHERE intent='compare_sizes' AND channel='{$race}' AND reason='discard_streak'" ), 'la bajada debe registrarse una sola vez' );

	// B) Fila ya existente y dos cambios a la vez: ni interbloqueo ni excepción, uno aplica y otro devuelve false.
	$store->set_level( 'compare_sizes', 'racechan', AutonomyLevel::Suggest, AutonomyLevel::Template, 9, 'manual', $clock->now() );
	$outs  = ia15_race( $prefix, array( "setlevel,compare_sizes,x,{$moment( 5 )}", "setlevel,compare_sizes,x,{$moment( 6 )}" ) );
	$kinds = array_map( static fn( string $o ): string => explode( '|', $o )[0], $outs );
	sort( $kinds );
	ia15_check( array( 'applied', 'stale' ) === $kinds, 'carrera de set_level: ' . implode( ' ; ', $outs ) );
	ia15_check( '' === explode( '|', $outs[0] )[1] && '' === explode( '|', $outs[1] )[1], 'error de MySQL (interbloqueo) en set_level: ' . implode( ' ; ', $outs ) );
	ia15_check( '1' === $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_autonomy_changes` WHERE intent='compare_sizes' AND channel='racechan' AND reason='race'" ), 'cambio duplicado en la carrera' );

	// Compatibilidad: el booleano anterior sigue habilitando el envío automático.
	$threads->reset();
	$legacy = new ProcessTurn(
		$threads, $work, $clock, $context, $actions,
		static fn( SafeContext $c ): Intent => Intent::Explore,
		static fn(): ?IntentClassifier => null,
		static fn(): bool => true,
		static function ( Conversation $t ) use ( &$queued ): void { ++$queued; },
		static function (): void { throw new LogicException(); },
		static function (): void {},
		true
	);
	$before = $queued;
	ia15_check( 'pending' === $legacy->handle( 'thread', 1, 1, 1, 'Rutina' ) && $queued === $before + 1, 'compatibilidad del booleano' );
	echo "IA15 OK: nivel por intención y canal, tope por muestra y tasa, intenciones bloqueadas, bajada automática, desenlaces idempotentes y migración reanudable.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'IA15 falló: ' . ( $error instanceof RuntimeException ? $error->getMessage() : get_class( $error ) . ' ' . $error->getMessage() ) . "\n" );
	$exit = 1;
} finally {
	if ( $owned ) {
		foreach ( $tables as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
	}
	$left = $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" );
	if ( '0' !== $left ) {
		fwrite( STDERR, "IA15 dejó tablas residuales.\n" );
		$exit = 1;
	}
	$db->connection->close();
}
exit( $exit );
