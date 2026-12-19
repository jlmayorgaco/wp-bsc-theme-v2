<?php
/**
 * Modo sombra contra MySQL desechable: el asistente prepara su respuesta junto a la de la asesora, no la envía y se
 * compara por intención. Redactor simulado, sin red.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Actions\CheckStock;
use BSC\Chat\Application\Actions\ExplainShipping;
use BSC\Chat\Application\Assistant\ComposeReply;
use BSC\Chat\Application\Assistant\GuardBudget;
use BSC\Chat\Application\Assistant\ShadowReport;
use BSC\Chat\Application\Assistant\ShadowRun;
use BSC\Chat\Application\Assistant\Tools\CatalogTool;
use BSC\Chat\Application\Assistant\Tools\KnowledgeTool;
use BSC\Chat\Application\Assistant\Tools\ShippingTool;
use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Application\Knowledge\FindAnswer;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Knowledge\Entry;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\HistoryContext;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\ShadowStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Db\UsageStore;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\KnowledgeStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\ReplyWriter;
use BSC\Chat\Ports\UsageStore as UsageStorePort;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $name ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) && ! str_starts_with( $name, 'BSC\\Chat\\Tests\\' ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once __DIR__ . '/../Fakes/FixedClock.php';
define( 'ARRAY_A', 'ARRAY_A' );

/**
 * Codifica JSON como WordPress.
 *
 * @param mixed $data Datos.
 * @param int   $flags Opciones.
 * @param int   $depth Profundidad.
 */
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

/** Adaptador CLI de una conexión real, con la forma de wpdb que usan los almacenes. */
class IA19Connection {
	public string $last_error = '';

	/**
	 * @param mysqli $connection Conexión aislada.
	 * @param string $prefix Prefijo exclusivo.
	 */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** @param string $sql Plantilla. @param string|int ...$args Valores. */
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
	}

	/** @param string $sql Consulta. */
	public function query( string $sql ): int|bool {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	/** @param string $sql Consulta. @param string $format Formato. @return array<string,mixed>|null */
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}

	/** @param string $sql Consulta. @return list<string> */
	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): string => (string) reset( $row ), $this->get_results( $sql ) );
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
	}
}
class_alias( IA19Connection::class, 'wpdb' );

/** Copia con las fuentes Markdown reales. */
final class IA19Copy implements ReplyComposer {
	public const MARKERS = array(
		'available' => array( 'product', 'price' ),
		'sold-out'  => array( 'product' ),
		'clarify'   => array(),
		'shipping'  => array(),
		'handoff'   => array(),
	);
	public function render( string $template, array $variables = array() ): string {
		if ( ! isset( self::MARKERS[ $template ] ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/' . $template . '.md' );
		foreach ( $variables as $name => $value ) {
			$text = str_replace( '{{' . $name . '}}', $value, $text );
		}
		return trim( $text );
	}
}

/** Redactor guionado: cada elemento es un paso o una excepción. */
final class IA19Writer implements ReplyWriter {
	public int $calls = 0;
	/** @var array{prompt_tokens:int,completion_tokens:int}|null */
	public ?array $tokens = array( 'prompt_tokens' => 100, 'completion_tokens' => 20 );
	/** @param list<array<string,mixed>|Throwable> $script */
	public function __construct( public array $script ) {}
	public function write( SafeContext $context, array $observations, string $guidance = '' ): array {
		++$this->calls;
		$step = array_shift( $this->script );
		if ( null === $step ) {
			throw new RuntimeException( 'writer_invalid' );
		}
		if ( $step instanceof Throwable ) {
			throw $step;
		}
		return $step;
	}
	public function usage(): ?array {
		return $this->tokens;
	}
}

/** Almacén de conocimiento vacío. */
final class IA19Knowledge implements KnowledgeStore {
	public function insert( Entry $entry ): int { throw new LogicException(); }
	public function delete_draft( int $team, int $id, int $version ): void { throw new LogicException(); }
	public function unlink_gaps( int $team, int $entry_id ): void { throw new LogicException(); }
	public function purge_gaps( int $before, int $limit ): int { throw new LogicException(); }
	public function update( Entry $entry ): void { throw new LogicException(); }
	public function find( int $team, int $id ): ?Entry { throw new LogicException(); }
	public function entries( int $team, ?string $topic, ?string $stage, int $now, int $after, int $limit ): array { throw new LogicException(); }
	public function live( int $team, int $now ): array { return array(); }
	public function record_gap( int $team, string $key, string $sample, string $topic, int $now ): void {}
	public function gaps( int $team, string $state, int $offset, int $limit ): array { throw new LogicException(); }
	public function gap( int $team, int $id ): ?array { throw new LogicException(); }
	public function close_gap( int $team, int $id, string $state, int $entry_id, int $actor, int $now ): bool { throw new LogicException(); }
}

/**
 * Comprueba una condición del contrato.
 *
 * @param bool   $ok Resultado esperado.
 * @param string $message Condición verificada.
 * @throws RuntimeException Si falla.
 */
function ia19_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'IA19: ' . $message );
	}
}

/** Genera un UUID v4 en minúsculas. */
function ia19_uuid(): string {
	$hex = bin2hex( random_bytes( 16 ) );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
}

/** @return array<string,mixed> */
function ia19_tool( string $name, array $args ): array {
	return array( 'kind' => 'tool', 'tool' => $name, 'args' => $args );
}

/** @return array<string,mixed> */
function ia19_reply( string $text ): array {
	return array( 'kind' => 'reply', 'text' => $text );
}

/** Guion del camino normal: consulta el catálogo y responde con precio por marcador. */
function ia19_script(): array {
	return array(
		ia19_tool( 'catalog', array( 'query' => 'Espuma Calmante' ) ),
		ia19_reply( '¡Claro! [[name:t1p1]] está disponible y cuesta [[price:t1p1]]. ¿Te la separo?' ),
	);
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "IA19 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connect = static function () use ( $user, $pass, $name, $port ): mysqli {
	$c = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
	if ( ! $c instanceof mysqli ) {
		fwrite( STDERR, "IA19 no pudo conectar.\n" );
		exit( 1 );
	}
	return $c;
};
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new IA19Connection( $connect(), $prefix );
$tables = array( 'identities', 'threads', 'events', 'messages', 'jobs', 'shadow_runs' );
$exit   = 0;
$root   = dirname( __DIR__, 2 );

try {
	ia19_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );

	// La migración 016 la acepta el descubridor del esquema y define una sola tabla sin columnas de texto.
	$known = ( require $root . '/migrations/001_tables.php' ) + ( require $root . '/migrations/004_preferences.php' ) + ( require $root . '/migrations/005_restock.php' );
	$found = Schema::discover_migrations( $root, $known );
	ia19_check( ! isset( $found['rejected']['016_shadow.php'] ), 'la migración 016 es aceptada: ' . ( $found['rejected']['016_shadow.php'] ?? '' ) );
	ia19_check( isset( $found['templates']['shadow_runs'] ), 'la migración define shadow_runs' );
	$ddl = ( require $root . '/migrations/001_tables.php' ) + array( 'shadow_runs' => $found['templates']['shadow_runs'] );
	foreach ( $tables as $table ) {
		ia19_check( true === $db->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'creación de ' . $table . ': ' . $db->last_error );
	}
	$p = $prefix . 'bsc_chat_';
	// Reanudable: una segunda ejecución de la plantilla no falla ni cambia nada (CREATE TABLE IF NOT EXISTS lo hace el instalador).
	$types = $db->get_col( "SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$p}shadow_runs'" );
	ia19_check( count( $types ) > 10 && array() === array_intersect( $types, array( 'text', 'mediumtext', 'longtext', 'blob', 'mediumblob', 'longblob', 'json' ) ), 'la tabla no puede guardar texto libre' );

	$clock  = new FixedClock( new DateTimeImmutable( '2026-03-02 15:00:00', new DateTimeZone( 'UTC' ) ) );
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$work   = new UnitOfWork( $db );
	$store  = new ShadowStore( $db, $work );
	$real   = new UsageStore( $db, $work, $crypto );
	$copy   = new IA19Copy();
	$budget = new GuardBudget( 5000000, 1000000, 10000, 270000, 1100000, 3, new DateTimeZone( 'America/Bogota' ) );
	$offers = array( 'espuma calmante' => new ProductOffer( 1, null, null, 'stock-1', true, new Money( 15000000, 'COP' ), 'Espuma Calmante', 'https://example.invalid/p/1' ) );
	$stock  = new CheckStock( static fn( string $query ): array => isset( $offers[ strtolower( $query ) ] ) ? array( $offers[ strtolower( $query ) ] ) : array(), $copy );
	$policy = array(
		'source'      => 'https://example.invalid/envios',
		'reviewed_by' => 'equipo',
		'reviewed_at' => '2026-01-01',
		'starts_on'   => '2026-01-01',
		'ends_on'     => '2026-12-31',
		'text'        => 'Enviamos a todo el país con transportadora aliada.',
	);
	$tools  = new ToolRegistry(
		new CatalogTool( $stock ),
		new KnowledgeTool( new FindAnswer( new IA19Knowledge(), $clock, new HistoryContext() ), 1, 0.6 ),
		new ShippingTool( new ExplainShipping( $copy, $policy, new DateTimeImmutable( '2026-03-02' ) ), $copy )
	);
	$guard  = static fn( string $text, array $results, string $context ): array => ( new GroundingGuard() )->check( $text, $results, $context );

	$enroll = static function ( int $customer, string $channel ) use ( $db, $p, $crypto ): array {
		$identity = ia19_uuid();
		$thread   = ia19_uuid();
		$key      = bin2hex( $crypto->fingerprint( 'cuenta-' . $identity, 'account:' . $channel ) );
		ia19_check( 1 === $db->query( "INSERT INTO `{$p}identities` (id,channel,account_key,subject_key,profile_cipher,customer_id,verified_at,created_at) VALUES ('{$identity}','{$channel}',UNHEX('{$key}'),UNHEX(SHA2('s{$identity}',256)),'x',{$customer},UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))" ), 'identidad: ' . $db->last_error );
		ia19_check( 1 === $db->query( "INSERT INTO `{$p}threads` (id,identity_id,team_id,state,last_activity_at) VALUES ('{$thread}','{$identity}',1,'open',UTC_TIMESTAMP(6))" ), 'hilo: ' . $db->last_error );
		return array( 'identity' => $identity, 'thread' => $thread );
	};
	$ana  = $enroll( 42, 'whatsapp' );
	$luz  = $enroll( 43, 'whatsapp' );
	$rows = static fn( string $where = '1=1' ): int => (int) $db->get_var( "SELECT COUNT(*) FROM `{$p}shadow_runs` WHERE {$where}" );
	$row  = static fn( string $thread, string $ref ): array => (array) $db->get_row( "SELECT * FROM `{$p}shadow_runs` WHERE thread_id='{$thread}' AND advisor_ref='{$ref}'" );

	/**
	 * Arma la sombra con un redactor simulado y las opciones dadas.
	 *
	 * @param IA19Writer          $writer Redactor.
	 * @param array<string,mixed> $o enabled, daily, thread, floor, compose.
	 */
	$make = static function ( IA19Writer $writer, array $o = array() ) use ( $store, $real, $clock, $budget, $tools, $guard, $copy ): ShadowRun {
		$compose = $o['compose'] ?? static function ( UsageStorePort $usage, string $thread, string $request, string $text, SafeContext $context, AutonomyLevel $level, ?Intent $intent ) use ( $writer, $tools, $guard, $copy, $clock, $budget ): array {
			$reply = new ComposeReply( $writer, $tools, $guard, $copy, $usage, $clock, $budget, new HistoryContext(), 'deepseek-flash', 'reply-1' );
			return $reply->handle( $thread, $request, $text, $context, $level, null, $intent );
		};
		$names   = array( 'espuma calmante', 'sérum glow' );
		return new ShadowRun(
			$store,
			$real,
			$clock,
			$budget,
			$o['enabled'] ?? static fn(): bool => true,
			$compose,
			static fn( string $text ): array => array_values( array_filter( $names, static fn( string $n ): bool => str_contains( mb_strtolower( $text ), $n ) ) ),
			$o['daily'] ?? 1000000,
			$o['thread'] ?? 500000,
			$o['floor'] ?? 0
		);
	};
	/** Una respuesta de la asesora que se compara con la del asistente. */
	$turn = static function ( ShadowRun $shadow, array $who, string $ref, string $advisor, bool $derived = false, Intent $intent = Intent::Stock, AutonomyLevel $level = AutonomyLevel::Drafted, string $text = 'cuánto cuesta la espuma calmante' ): array {
		return $shadow->run( $who['thread'], $ref, $text, new SafeContext( 'C: ' . $text ), $intent, $level, $advisor, $derived );
	};
	$reset = static function () use ( $db, $p ): void {
		$db->query( "DELETE FROM `{$p}shadow_runs`" );
		$db->query( "DELETE FROM `{$p}events`" );
		$db->query( "DELETE FROM `{$p}messages`" );
		$db->query( "DELETE FROM `{$p}jobs`" );
	};
	$no_outbound = static function ( string $label ) use ( $db, $p ): void {
		ia19_check( '0' === $db->get_var( "SELECT COUNT(*) FROM `{$p}messages`" ) && '0' === $db->get_var( "SELECT COUNT(*) FROM `{$p}jobs`" ), 'ni un mensaje ni un trabajo de salida: ' . $label );
	};

	$scenarios = array();

	$scenarios['camino normal: compara con la asesora y guarda solo métricas'] = static function () use ( $make, $turn, $reset, $ana, $row, $rows, $no_outbound, $db, $p ): void {
		$reset();
		$writer = new IA19Writer( ia19_script() );
		$shadow = $make( $writer );
		$out    = $turn( $shadow, $ana, 'm-1', 'Hola, la espuma calmante cuesta $150.000. ¿Te la separo?' );
		ia19_check( 'done' === $out['state'] && 2 === $writer->calls, 'corrida completa con dos llamadas al redactor: ' . json_encode( $out ) );
		ia19_check( ! array_key_exists( 'text', $out ), 'el resultado no devuelve texto' );
		$r = $row( $ana['thread'], 'm-1' );
		ia19_check( 'done' === $r['state'] && 'stock' === $r['intent'] && 'drafted' === $r['level'] && 'reply' === $r['status'], 'estado, intención y nivel: ' . json_encode( $r ) );
		ia19_check( 'price' === $r['assistant_act'] && 'price' === $r['advisor_act'] && '1' === $r['act_match'], 'misma intención de respuesta (precio)' );
		ia19_check( '0' === $r['assistant_derived'] && '0' === $r['advisor_derived'] && '1' === $r['derived_match'], 'ninguna derivó' );
		ia19_check( 'same' === $r['price_match'] && 'same' === $r['product_match'], 'mismo precio y mismo producto: ' . $r['price_match'] . '/' . $r['product_match'] );
		ia19_check( (int) $r['assistant_len'] === mb_strlen( '¡Claro! Espuma Calmante está disponible y cuesta $150.000. ¿Te la separo?' ) && (int) $r['advisor_len'] === mb_strlen( 'Hola, la espuma calmante cuesta $150.000. ¿Te la separo?' ), 'longitudes de ambas' );
		ia19_check( (int) $r['cost_micro'] > 0 && (int) $r['cost_micro'] <= 20000, 'costo contado (' . $r['cost_micro'] . ')' );
		ia19_check( 'catalog' === $r['tools'] && '' === $r['violations'] && '2026-03-02' === $r['period'], 'herramientas, violaciones y periodo' );
		$no_outbound( 'camino normal' );
		ia19_check( 1 === $rows(), 'una sola fila' );
		// La fila no contiene ni una palabra de ninguno de los dos textos.
		$dump = mb_strtolower( (string) json_encode( $r, JSON_UNESCAPED_UNICODE ) );
		foreach ( array( 'espuma', 'claro', 'separo', 'hola', 'cuesta', 'cuánto', 'calmante' ) as $needle ) {
			ia19_check( ! str_contains( $dump, $needle ), 'texto en la fila: ' . $needle );
		}
	};

	$scenarios['otra respuesta de la asesora: precio distinto y derivación distinta'] = static function () use ( $make, $turn, $reset, $ana, $row ): void {
		$reset();
		$writer = new IA19Writer( array_merge( ia19_script(), ia19_script(), array( ia19_reply( '[[name:zzz]]' ) ) ) );
		$shadow = $make( $writer );
		$turn( $shadow, $ana, 'm-2', 'La espuma calmante te sale en $140.000' );
		$r = $row( $ana['thread'], 'm-2' );
		ia19_check( 'different' === $r['price_match'] && 'same' === $r['product_match'] && '1' === $r['act_match'], 'precio distinto: ' . json_encode( $r ) );
		$turn( $shadow, $ana, 'm-3', 'Te paso con una compañera que te ayuda.', true );
		$r = $row( $ana['thread'], 'm-3' );
		ia19_check( '1' === $r['advisor_derived'] && '0' === $r['assistant_derived'] && '0' === $r['derived_match'] && 'handoff' === $r['advisor_act'] && '0' === $r['act_match'], 'la asesora derivó y el asistente no: ' . json_encode( $r ) );
		ia19_check( 'assistant_only' === $r['product_match'] && 'assistant_only' === $r['price_match'], 'solo el asistente cita producto e importe: ' . $r['product_match'] . '/' . $r['price_match'] );
		$turn( $shadow, $ana, 'm-4', 'Claro, te cuento más.' );
		$r = $row( $ana['thread'], 'm-4' );
		ia19_check( 'done' === $r['state'] && 'handoff' === $r['status'] && '1' === $r['assistant_derived'] && '0' === $r['advisor_derived'] && 'ungrounded' === $r['reason'], 'el asistente derivó por guardia: ' . json_encode( $r ) );
	};

	$scenarios['nunca envía ni crea sugerencia, aunque el nivel sea de sugerencia'] = static function () use ( $make, $turn, $reset, $ana, $no_outbound, $rows, $root ): void {
		$reset();
		foreach ( array( AutonomyLevel::Drafted, AutonomyLevel::Suggest ) as $i => $level ) {
			$shadow = $make( new IA19Writer( ia19_script() ) );
			$out    = $turn( $shadow, $ana, 'n-' . $i, 'Cuesta $150.000', false, Intent::Stock, $level );
			ia19_check( 'done' === $out['state'], 'corre con nivel ' . $level->value );
		}
		$no_outbound( 'dos niveles' );
		ia19_check( 2 === $rows(), 'dos filas de sombra' );
		$source = (string) file_get_contents( $root . '/src/Application/Assistant/ShadowRun.php' );
		foreach ( array( 'Outbox', 'ReplyQueue', 'ChatStore', 'MessageDeliveryStore', 'RecordSuggestionOutcome', 'ConversationStore', 'ChannelAdapter', 'JobQueue', 'wp_remote', 'Infrastructure', 'wpdb' ) as $forbidden ) {
			ia19_check( ! str_contains( $source, $forbidden ), 'ShadowRun no conoce ' . $forbidden );
		}
		$report = (string) file_get_contents( $root . '/src/Application/Assistant/ShadowReport.php' );
		ia19_check( ! str_contains( $report, 'Infrastructure' ) && ! str_contains( $report, 'wpdb' ), 'ShadowReport sin Infrastructure' );
	};

	$scenarios['interruptor apagado (por defecto): no llama al modelo ni escribe'] = static function () use ( $make, $turn, $reset, $ana, $rows, $no_outbound, $db, $p ): void {
		$reset();
		$writer = new IA19Writer( ia19_script() );
		$off    = $make( $writer, array( 'enabled' => static fn(): bool => false ) );
		$out    = $turn( $off, $ana, 'o-1', 'Cuesta $150.000' );
		ia19_check( 'off' === $out['state'] && 0 === $writer->calls && 0 === $rows(), 'apagado: sin llamada y sin fila' );
		ia19_check( '0' === $db->get_var( "SELECT COUNT(*) FROM `{$p}events`" ), 'apagado: sin reserva de presupuesto' );
		$broken = $make( $writer, array( 'enabled' => static fn(): bool => throw new RuntimeException( 'fallo' ) ) );
		ia19_check( 'off' === $turn( $broken, $ana, 'o-2', 'Cuesta $150.000' )['state'] && 0 === $writer->calls, 'un interruptor que falla cuenta como apagado' );
		$truthy = $make( $writer, array( 'enabled' => static fn(): mixed => 'yes' ) );
		ia19_check( 'off' === $turn( $truthy, $ana, 'o-3', 'Cuesta $150.000' )['state'], 'solo un true estricto lo enciende' );
		$no_outbound( 'apagado' );
	};

	$scenarios['tope agotado: se detiene sin llamar al modelo ni afectar la atención'] = static function () use ( $make, $turn, $reset, $ana, $luz, $row, $real, $budget, $clock, $db, $p ): void {
		$reset();
		$writer = new IA19Writer( ia19_script() );
		// El tope propio de sombra (5 000) es menor que una reserva (10 000): nunca alcanza.
		$shadow = $make( $writer, array( 'daily' => 5000 ) );
		$out    = $turn( $shadow, $ana, 'b-1', 'Cuesta $150.000' );
		ia19_check( 'budget' === $out['state'] && 0 === $writer->calls, 'tope propio agotado: sin llamada' );
		ia19_check( 'budget' === $row( $ana['thread'], 'b-1' )['state'] && '0' === $row( $ana['thread'], 'b-1' )['cost_micro'], 'queda registrado como detenido por presupuesto' );
		$period = $budget->period( $clock->now() );
		ia19_check( $real->reserve( $luz['thread'], 'real-1', $period, $budget->reservation, $budget->daily, $budget->thread, $budget->failures ), 'la atención real sigue reservando' );

		// El tope propio se va agotando con el gasto de sombra: dos corridas caben, la tercera no.
		$reset();
		$writer         = new IA19Writer( array_merge( ia19_script(), ia19_script(), ia19_script() ) );
		$writer->tokens = array( 'prompt_tokens' => 30000, 'completion_tokens' => 5000 );
		$shadow         = $make( $writer, array( 'daily' => 40050 ) );
		$states         = array();
		foreach ( array( 'c-1', 'c-2', 'c-3' ) as $ref ) {
			$states[] = $turn( $shadow, $ana, $ref, 'Cuesta $150.000' )['state'];
		}
		ia19_check( array( 'done', 'done', 'budget' ) === $states, 'el tope propio se agota con el gasto acumulado: ' . implode( ',', $states ) );
		ia19_check( 4 === $writer->calls, 'llamadas al redactor (2 + 2 y la tercera ni empieza): ' . $writer->calls );

		// Reserva para el texto real: con casi todo el tope diario consumido por la atención real, la sombra se detiene
		// y el texto real todavía puede reservar.
		$reset();
		for ( $i = 0; $i < 5; $i++ ) {
			ia19_check( $real->reserve( 'real-' . $i, 'r', $period, 990000, $budget->daily, $budget->thread, $budget->failures ), 'consumo real ' . $i );
		}
		$writer = new IA19Writer( ia19_script() );
		$shadow = $make( $writer, array( 'floor' => 100000 ) );
		$out    = $turn( $shadow, $ana, 'f-1', 'Cuesta $150.000' );
		ia19_check( 'budget' === $out['state'] && 0 === $writer->calls, 'la sombra cede ante el texto real' );
		ia19_check( $real->reserve( $luz['thread'], 'real-despues', $period, $budget->reservation, $budget->daily, $budget->thread, $budget->failures ), 'la reserva del texto real sigue disponible' );
		$free = $make( new IA19Writer( ia19_script() ), array( 'floor' => 0 ) );
		ia19_check( 'done' === $turn( $free, $ana, 'f-2', 'Cuesta $150.000' )['state'], 'con holgura la sombra sí corre (la prueba anterior era por la reserva)' );
		// El tope por conversación del texto real no lo consume la sombra, ni la sombra se frena por él.
		$reset();
		ia19_check( $real->reserve( $ana['thread'], 'r', $period, 990000, $budget->daily, $budget->thread, $budget->failures ), 'la conversación real casi agota su tope' );
		ia19_check( 'done' === $turn( $make( new IA19Writer( ia19_script() ) ), $ana, 'f-4', 'Cuesta $150.000' )['state'], 'la sombra tiene su propio tope por conversación' );
		ia19_check( ! $real->reserve( $ana['thread'], 'r2', $period, 20000, $budget->daily, $budget->thread, $budget->failures ), 'el tope real de esa conversación sigue siendo suyo' );
		// Sin tope configurado (por defecto) la sombra no gasta.
		$closed = $make( new IA19Writer( ia19_script() ), array( 'daily' => 0 ) );
		ia19_check( 'budget' === $turn( $closed, $ana, 'f-3', 'Cuesta $150.000' )['state'], 'tope en cero: nada' );
	};

	$scenarios['fallo del redactor: no rompe nada y no suspende la atención real'] = static function () use ( $make, $turn, $reset, $ana, $row, $db, $p, $no_outbound ): void {
		$reset();
		$writer = new IA19Writer( array( new RuntimeException( 'writer_unavailable' ) ) );
		$out    = $turn( $make( $writer ), $ana, 'w-1', 'Cuesta $150.000' );
		$r      = $row( $ana['thread'], 'w-1' );
		ia19_check( 'failed' === $out['state'] && 'failed' === $r['state'] && 'writer_unavailable' === $r['reason'], 'fallo del proveedor registrado: ' . json_encode( $r ) );
		ia19_check( '0' === $r['assistant_len'] && '0' === $r['act_match'] && '' === $r['assistant_act'], 'sin comparación cuando no hubo respuesta' );
		ia19_check( '0' === $db->get_var( "SELECT COUNT(*) FROM `{$p}events` WHERE state='uncertain'" ), 'el fallo de sombra no cuenta como fallo incierto del día' );
		// El componente que compone lanza algo inesperado: tampoco se propaga.
		$boom = $make( $writer, array( 'compose' => static function (): array { throw new Error( 'inesperado' ); } ) );
		$out  = $turn( $boom, $ana, 'w-2', 'Cuesta $150.000' );
		ia19_check( 'failed' === $out['state'] && 'failed' === $row( $ana['thread'], 'w-2' )['state'], 'un error del compositor se contiene' );
		$no_outbound( 'fallos' );
	};

	$scenarios['misma respuesta de la asesora dos veces: una sola corrida'] = static function () use ( $make, $turn, $reset, $ana, $rows, $db, $p ): void {
		$reset();
		$writer = new IA19Writer( array_merge( ia19_script(), ia19_script() ) );
		$shadow = $make( $writer );
		ia19_check( 'done' === $turn( $shadow, $ana, 'i-1', 'Cuesta $150.000' )['state'], 'primera' );
		$events = (int) $db->get_var( "SELECT COUNT(*) FROM `{$p}events`" );
		$again  = $turn( $shadow, $ana, 'i-1', 'Cuesta $150.000' );
		ia19_check( 'duplicate' === $again['state'] && 2 === $writer->calls && 1 === $rows(), 'la repetición no llama al modelo ni duplica la fila' );
		ia19_check( $events === (int) $db->get_var( "SELECT COUNT(*) FROM `{$p}events`" ), 'ni gasta presupuesto' );
		ia19_check( 'done' === $turn( $shadow, $ana, 'i-2', 'Cuesta $150.000' )['state'] && 2 === $rows(), 'otra respuesta del mismo hilo sí cuenta' );
		// Dos instancias (dos procesos) con la misma respuesta: gana una sola.
		$other = $make( new IA19Writer( ia19_script() ) );
		ia19_check( 'duplicate' === $turn( $other, $ana, 'i-2', 'Cuesta $150.000' )['state'], 'otra instancia ve el reclamo ya hecho' );
		ia19_check( 'invalid' === $turn( $shadow, $ana, '', 'x' )['state'] && 'invalid' === $turn( $shadow, array( 'thread' => "no válido'" ), 'i-9', 'x' )['state'], 'identificadores inválidos' );
		ia19_check( 2 === $rows(), 'los inválidos no escriben' );
	};

	$scenarios['retención corta y purga'] = static function () use ( $store, $make, $turn, $reset, $ana, $luz, $rows, $clock ): void {
		$reset();
		$now = $clock->now()->getTimestamp();
		ia19_check( 30 === ShadowStore::RETENTION_DAYS, 'retención de 30 días' );
		ia19_check( $store->claim( $ana['thread'], 'old-1', '2026-01-01', $now - 40 * 86400 ) && $store->claim( $ana['thread'], 'old-2', '2026-01-01', $now - 31 * 86400 ), 'dos filas viejas' );
		$shadow = $make( new IA19Writer( ia19_script() ) );
		$turn( $shadow, $luz, 'new-1', 'Cuesta $150.000' );
		ia19_check( 3 === $rows(), 'tres filas' );
		$cutoff = $now - ShadowStore::RETENTION_DAYS * 86400;
		ia19_check( 1 === $store->prune( $cutoff, 1 ), 'la purga respeta su límite' );
		ia19_check( 1 === $store->prune( $cutoff, 100 ) && 1 === $rows(), 'purga lo vencido y conserva lo reciente' );
		ia19_check( 0 === $store->prune( $cutoff, 100 ), 'segunda purga sin efecto' );
		// Una fila bloqueada en «running» también vence.
		ia19_check( $store->claim( $ana['thread'], 'stuck', '2026-01-01', $now - 45 * 86400 ) && 1 === $store->prune( $cutoff, 100 ), 'un reclamo huérfano vence igual' );
	};

	$scenarios['exportación y borrado por titular'] = static function () use ( $store, $make, $turn, $reset, $ana, $luz, $rows, $db, $p ): void {
		$reset();
		$shadow = $make( new IA19Writer( array_merge( ia19_script(), ia19_script(), ia19_script() ) ) );
		$turn( $shadow, $ana, 'e-1', 'Cuesta $150.000' );
		$turn( $shadow, $ana, 'e-2', 'Cuesta $140.000' );
		$turn( $shadow, $luz, 'e-3', 'Cuesta $150.000' );
		$export = $store->export_identity( $ana['identity'], 100 );
		ia19_check( 2 === count( $export ), 'exporta solo las filas de la titular' );
		$allowed = array( 'created_at', 'period', 'state', 'intent', 'level', 'status', 'reason', 'violations', 'tools', 'assistant_act', 'advisor_act', 'act_match', 'derived_match', 'assistant_derived', 'advisor_derived', 'price_match', 'product_match', 'assistant_len', 'advisor_len', 'cost_micro' );
		foreach ( $export as $item ) {
			ia19_check( array() === array_diff( array_keys( $item ), $allowed ), 'campos exportados: ' . implode( ',', array_keys( $item ) ) );
			ia19_check( array_key_exists( 'intent', $item ) && ! array_key_exists( 'thread_id', $item ), 'sin identificadores internos' );
		}
		ia19_check( 1 === count( $store->export_identity( $luz['identity'], 100 ) ) && array() === $store->export_identity( ia19_uuid(), 100 ), 'cada titular ve lo suyo; una desconocida, nada' );
		ia19_check( 1 === count( $store->export_identity( $ana['identity'], 1 ) ), 'la exportación respeta el límite' );
		ia19_check( 2 === $store->erase_identity( $ana['identity'] ) && 1 === $rows(), 'borra solo las de la titular' );
		ia19_check( 0 === $rows( "thread_id='{$ana['thread']}'" ) && 1 === $rows( "thread_id='{$luz['thread']}'" ), 'la otra titular conserva lo suyo' );
		ia19_check( 0 === $store->erase_identity( $ana['identity'] ), 'borrar dos veces no falla' );
		ia19_check( 1 === $db->query( "DELETE FROM `{$p}shadow_runs`" ), 'limpieza' );
	};

	$scenarios['informe por intención'] = static function () use ( $store, $make, $turn, $reset, $ana, $luz, $clock ): void {
		$reset();
		$script = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$script = array_merge( $script, ia19_script() );
		}
		$shadow = $make( new IA19Writer( $script ) );
		// Stock: mismo precio y mismo producto / precio distinto / la asesora derivó.
		$turn( $shadow, $ana, 'r-1', 'La espuma calmante cuesta $150.000' );
		$turn( $shadow, $ana, 'r-2', 'La espuma calmante cuesta $140.000' );
		$turn( $shadow, $luz, 'r-3', 'Te paso con una compañera', true );
		// Explore: una respuesta sin precio, con pregunta.
		$turn( $shadow, $luz, 'r-4', '¿Qué tipo de piel tienes?', false, Intent::Explore );
		// Nivel de plantilla: no llama al modelo y se cuenta aparte.
		$turn( $shadow, $luz, 'r-5', 'Hola, ¿en qué te ayudo?', false, Intent::Greet, AutonomyLevel::Template );
		// Presupuesto agotado.
		$capped = $make( new IA19Writer( array() ), array( 'daily' => 0 ) );
		$turn( $capped, $luz, 'r-6', 'Cuesta $150.000', false, Intent::Buy );

		$now    = $clock->now()->getTimestamp();
		$report = ( new ShadowReport( $store ) )->summarize( $now - 86400, $now + 86400 );
		ia19_check( 6 === $report['total']['runs'] && 4 === $report['total']['compared'], 'totales: ' . json_encode( $report['total'] ) );
		$by = array();
		foreach ( $report['intents'] as $line ) {
			$by[ $line['intent'] ] = $line;
		}
		ia19_check( array( 'buy', 'explore', 'greeting', 'stock' ) === array_keys( $by ), 'una línea por intención: ' . implode( ',', array_keys( $by ) ) );
		$stock = $by['stock'];
		ia19_check( 3 === $stock['runs'] && 3 === $stock['compared'], 'stock: tres corridas comparadas' );
		ia19_check( 2 === $stock['act_match'] && abs( $stock['act_match_rate'] - 0.667 ) < 0.001, 'stock: coincidencia de intención 2 de 3' );
		ia19_check( 2 === $stock['derived_match'] && 1 === $stock['advisor_derived'] && 0 === $stock['assistant_derived'], 'stock: derivación' );
		ia19_check( 1 === $stock['price_same'] && 1 === $stock['price_different'] && abs( $stock['price_same_rate'] - 0.5 ) < 0.001, 'stock: precios iguales y distintos' );
		ia19_check( $stock['assistant_len'] > 0 && $stock['advisor_len'] > 0 && null !== $stock['length_ratio'], 'stock: longitud' );
		ia19_check( $stock['cost_micro'] > 0 && $report['total']['cost_micro'] === $stock['cost_micro'] + $by['explore']['cost_micro'], 'costo por intención y total' );
		ia19_check( 1 === $by['explore']['compared'] && 0 === $by['explore']['act_match'], 'explore: la asesora pregunta y el asistente da precio, no coinciden' );
		ia19_check( 1 === $by['greeting']['skipped'] && 0 === $by['greeting']['compared'] && null === $by['greeting']['act_match_rate'], 'saludo: omitida por el nivel, sin tasa' );
		ia19_check( 1 === $by['buy']['budget'] && 0 === $by['buy']['compared'], 'compra: detenida por presupuesto' );
		ia19_check( 1 === $report['total']['budget'] && 1 === $report['total']['skipped'] && 0 === $report['total']['failed'], 'estados del total' );
		$empty = ( new ShadowReport( $store ) )->summarize( $now + 1000, $now + 2000 );
		ia19_check( 0 === $empty['total']['runs'] && array() === $empty['intents'] && null === $empty['total']['act_match_rate'], 'periodo vacío: sin división por cero' );
		try {
			( new ShadowReport( $store ) )->summarize( $now, $now );
			throw new RuntimeException( 'IA19: rango vacío aceptado' );
		} catch ( InvalidArgumentException $error ) {
			ia19_check( 'invalid_range' === $error->getMessage(), 'rango inválido' );
		}
	};

	$scenarios['archivos: LF y capas'] = static function () use ( $root ): void {
		foreach ( array( 'src/Application/Assistant/ShadowRun.php', 'src/Application/Assistant/ShadowReport.php', 'src/Infrastructure/Db/ShadowStore.php', 'src/Ports/ShadowStore.php', 'migrations/016_shadow.php', 'tests/integration/IA19.php' ) as $file ) {
			ia19_check( ! str_contains( (string) file_get_contents( $root . '/' . $file ), "\r" ), 'LF: ' . $file );
		}
	};

	// Dos pasadas, la segunda en orden inverso: sin dependencia del orden ni residuos.
	foreach ( array( $scenarios, array_reverse( $scenarios, true ) ) as $pass => $list ) {
		foreach ( $list as $label => $scenario ) {
			try {
				$scenario();
			} catch ( Throwable $failure ) {
				fwrite( STDERR, "FALLA (pasada {$pass}): {$label}\n" . $failure->getMessage() . "\n" );
				throw $failure;
			}
		}
	}
	echo "IA19 OK modo sombra: normal, sin envío, apagado, tope, fallo, idempotencia, retención, exportación, borrado e informe.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, get_class( $error ) . ': ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	foreach ( array_reverse( $tables ) as $table ) {
		$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
	}
	if ( '0' !== $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ) ) {
		fwrite( STDERR, "IA19 dejó residuos.\n" );
		$exit = 1;
	}
}
exit( $exit );
