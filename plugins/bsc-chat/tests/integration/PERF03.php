<?php
/**
 * PERF03: la bandeja pagina en SQL antes de leer y descifrar mensajes.
 *
 * Usa MySQL desechable con el esquema real, 2.000 hilos y 10.000 mensajes cifrados. Mide consultas y descifrados por
 * página con el camino real (InboxQueries + InboxReader) y compara el orden con un oráculo calculado en PHP.
 * Con `PERF03_MEDIR=1` solo imprime las cifras, sin aserciones (sirve para la comparación antes/después).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\InboxQueries;
use BSC\Chat\Infrastructure\Db\InboxReader;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Security\Encryption;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/' );
}
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/** @var bool $measure_only Solo imprime cifras. */
$measure_only = '1' === getenv( 'PERF03_MEDIR' );

/**
 * @param bool   $ok Condición esperada.
 * @param string $message Diagnóstico sin secretos ni datos personales.
 * @throws RuntimeException Si falla.
 */
function perf03_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** Descifrado contado: copia no final de Encryption, solo para medir. */
$source = (string) file_get_contents( __DIR__ . '/../../src/Infrastructure/Security/Encryption.php' );
$source = preg_replace( '/^<\?php\s*\/\*\*.*?\*\//s', '', $source, 1 );
$source = str_replace( 'final class Encryption {', 'class Encryption {', (string) $source );
eval( $source ); // phpcs:ignore Squiz.PHP.Eval -- Prueba local: hace la clase extensible para contar llamadas.
perf03_check( class_exists( Encryption::class, false ), 'copia medible de Encryption' );

/** Cifrado que cuenta cada descifrado. */
final class Perf03Crypto extends Encryption {
	public static int $decrypts = 0;
	public function decrypt( #[SensitiveParameter] string $envelope, string $context ): string {
		++self::$decrypts;
		return parent::decrypt( $envelope, $context );
	}
}

/** Conexión real con la forma mínima de wpdb y contador de consultas. */
final class Perf03Db {
	public string $last_error = '';
	public string $options;
	public string $charset    = 'utf8mb4';
	public string $collate    = 'utf8mb4_unicode_ci';
	public int $queries       = 0;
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
		++$this->queries;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r );
	}
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		++$this->queries;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}
	public function get_var( string $sql ): ?string {
		$row = $this->get_row( $sql );
		return null === $row ? null : (string) reset( $row );
	}
}
class_alias( Perf03Db::class, 'wpdb' );

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "PERF03 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $connection instanceof mysqli ) {
	fwrite( STDERR, "PERF03 no pudo conectar.\n" );
	exit( 1 );
}
$connection->set_charset( 'utf8mb4' );
$connection->query( "SET time_zone = '+00:00'" );

$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Perf03Db( $connection, $prefix );
$crypto = new Perf03Crypto( 'v1', array( 'v1' => random_bytes( 32 ) ), random_bytes( 32 ) );
$exit   = 0;

/**
 * Ejecuta SQL de preparación y exige éxito.
 *
 * @param string $sql Sentencia.
 */
function perf03_exec( mysqli $link, string $sql ): void {
	perf03_check( true === $link->query( $sql ), 'SQL de preparación: ' . substr( $link->error, 0, 120 ) );
}

const PERF03_BASE = 1767225600; // 2026-01-01T00:00:00Z.

/**
 * Siembra 2.000 hilos y 10.000 mensajes. Idempotente: INSERT IGNORE por clave natural.
 *
 * @param mysqli      $link Conexión.
 * @param Encryption  $crypto Cifrado.
 * @param string      $p Prefijo de tablas.
 * @param int         $total Hilos.
 */
function perf03_seed( mysqli $link, Encryption $crypto, string $p, int $total ): void {
	$ident   = array();
	$threads = array();
	$msgs    = array();
	$ts      = static fn( int $unix ): string => gmdate( 'Y-m-d H:i:s', $unix ) . '.000000';
	for ( $i = 0; $i < $total; ++$i ) {
		$prefix8  = $i < 51 ? sprintf( 'feed%04x', $i ) : sprintf( '%08x', $i );
		$identity = $prefix8 . '-1111-4000-8000-' . sprintf( '%012d', $i );
		$thread   = sprintf( '%08x-0000-4000-8000-%012d', $i, $i );
		$channel  = 3 === $i % 4 ? 'instagram' : 'whatsapp';
		$account  = 'instagram' === $channel ? 'acct-ig' : 'acct-wa';
		$key      = bin2hex( $crypto->fingerprint( $account, 'account:' . $channel ) );
		$subject  = bin2hex( $crypto->fingerprint( 'sujeto-' . $i, 'subject:' . $channel ) );
		$ident[]  = "('{$identity}','{$channel}',UNHEX('{$key}'),UNHEX('{$subject}'),'x',NULL,NULL,'" . $ts( PERF03_BASE ) . "')";
		$state    = array( 'waiting', 'bot', 'human', 'human', 'resolved' )[ $i % 5 ];
		// Invariantes de Conversation: dueño solo en `human`; espera con fecha y motivo; resuelto con fecha.
		$owner    = 'human' === $state ? ( 0 === intdiv( $i, 5 ) % 2 ? '7' : '5' ) : 'NULL';
		$waiting  = 'waiting' === $state ? "'" . $ts( PERF03_BASE - ( $i % 7 ) * 60 ) . "'" : 'NULL';
		$reason   = 'waiting' === $state ? "'handoff'" : 'NULL';
		$resolved = 'resolved' === $state ? "'" . $ts( PERF03_BASE ) . "'" : 'NULL';
		$last     = $ts( PERF03_BASE + 100000 - intdiv( $i, 10 ) );
		$threads[] = "('{$thread}','{$identity}',1,'{$state}',{$owner},1,1,5,{$reason},{$waiting},NULL,'{$last}',{$resolved})";
		$plan     = array(
			array( 'customer', 'text', 'received', 'Hola, busco un serum' ),
			array( 'agent', 'text', 'accepted', 'Claro, te cuento las opciones' ),
			array( 'customer', 'text', 'received', 'Cuánto cuesta el envío' ),
			array( 'agent', 'note', 'internal', 'nota privada con dato sensible' ),
			array( 'customer', 'text', 'received', 'Gracias, quedo atenta' ),
		);
		foreach ( $plan as $n => $row ) {
			$sequence = $n + 1;
			$mid      = sprintf( '%08x-2222-4000-8000-%012d', $i, $sequence );
			$cipher   = $crypto->encrypt( $row[3], 'message:' . $thread . ':' . $mid );
			$msgs[]   = "('{$mid}','{$thread}',{$sequence},'{$row[0]}'," . ( 'agent' === $row[0] ? '7' : 'NULL' ) . ",'{$row[1]}','{$cipher}','{$row[2]}','" . $ts( PERF03_BASE ) . "')";
		}
	}
	foreach ( array_chunk( $ident, 500 ) as $chunk ) {
		perf03_exec( $link, "INSERT IGNORE INTO {$p}bsc_chat_identities (id,channel,account_key,subject_key,profile_cipher,customer_id,verified_at,created_at) VALUES " . implode( ',', $chunk ) );
	}
	foreach ( array_chunk( $threads, 500 ) as $chunk ) {
		perf03_exec( $link, "INSERT IGNORE INTO {$p}bsc_chat_threads (id,identity_id,team_id,state,owner_id,version,generation,sequence_no,reason,waiting_since,last_inbound_at,last_activity_at,resolved_at) VALUES " . implode( ',', $chunk ) );
	}
	foreach ( array_chunk( $msgs, 500 ) as $chunk ) {
		perf03_exec( $link, "INSERT IGNORE INTO {$p}bsc_chat_messages (id,thread_id,sequence_no,author,actor_id,kind,body_cipher,delivery,created_at) VALUES " . implode( ',', $chunk ) );
	}
}

/**
 * Vuelve a cargar el contenido real, sin la ayuda de la bandeja.
 *
 * @param string $p Prefijo.
 * @return list<array<string,mixed>>
 */
function perf03_all( mysqli $link, string $p ): array {
	$result = $link->query( "SELECT t.id,t.state,t.owner_id,t.waiting_since,t.last_activity_at,i.channel,i.id AS identity_id FROM {$p}bsc_chat_threads t JOIN {$p}bsc_chat_identities i ON i.id=t.identity_id WHERE t.team_id=1" );
	return $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_ASSOC ) : array();
}

/**
 * Orden esperado, calculado en PHP: espera ascendente y después actividad descendente; id como desempate.
 *
 * @param list<array<string,mixed>> $rows Hilos.
 * @return list<string>
 */
function perf03_oracle( array $rows, Actor $actor, ?string $channel = null, ?string $state = null, bool $mine = false, ?string $query = null ): array {
	$out = array();
	foreach ( $rows as $row ) {
		$owner = null === $row['owner_id'] ? null : (int) $row['owner_id'];
		$name  = InboxReader::alias( (string) $row['identity_id'], (string) $row['channel'] );
		if ( ( null !== $owner && $owner !== $actor->id && ! in_array( 'bsc_chat_assign', $actor->capabilities, true ) )
			|| ( null !== $channel && $row['channel'] !== $channel ) || ( null !== $state && $row['state'] !== $state )
			|| ( $mine && $owner !== $actor->id ) || ( null !== $query && false === mb_stripos( $name, $query ) ) ) {
			continue;
		}
		$out[] = $row;
	}
	usort(
		$out,
		static function ( array $a, array $b ): int {
			$wa = 'waiting' === $a['state'];
			$wb = 'waiting' === $b['state'];
			if ( $wa !== $wb ) {
				return $wa ? -1 : 1;
			}
			$order = $wa ? strcmp( (string) $a['waiting_since'], (string) $b['waiting_since'] ) : strcmp( (string) $b['last_activity_at'], (string) $a['last_activity_at'] );
			return 0 !== $order ? $order : strcmp( $a['id'], $b['id'] );
		}
	);
	return array_column( $out, 'id' );
}

/**
 * Cuenta una página: consultas del lector y descifrados.
 *
 * @param callable $call Lectura.
 * @return array{page:array<string,mixed>,queries:int,decrypts:int}
 */
function perf03_measure( Perf03Db $db, callable $call ): array {
	$db->queries              = 0;
	Perf03Crypto::$decrypts   = 0;
	$page                     = $call();
	return array(
		'page'     => $page,
		'queries'  => $db->queries,
		'decrypts' => Perf03Crypto::$decrypts,
	);
}

try {
	perf03_exec( $connection, "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" );
	( new Schema( $db ) )->migrate();
	perf03_check( ( new Schema( $db ) )->ready(), 'esquema listo' );

	$total = 2000;
	perf03_seed( $connection, $crypto, $prefix, $total );
	perf03_seed( $connection, $crypto, $prefix, $total ); // Repetir la siembra no duplica nada.
	$count = static fn( string $table, string $where = '1=1' ): int => (int) $connection->query( "SELECT COUNT(*) FROM {$prefix}bsc_chat_{$table} WHERE {$where}" )->fetch_row()[0];
	perf03_check( 2000 === $count( 'threads' ) && 10000 === $count( 'messages' ) && 2000 === $count( 'identities' ), 'siembra idempotente: 2.000 hilos y 10.000 mensajes' );

	$accounts = array(
		array(
			'channel' => 'whatsapp',
			'account' => 'acct-wa',
		),
		array(
			'channel' => 'instagram',
			'account' => 'acct-ig',
		),
	);
	$cursor_key = str_repeat( 'k', 40 );
	/** Arma el camino real como Module::routes: lector acotado + consultas, con ventana y nombres como dobles de una llamada. */
	$stack = static function ( int $actor_id, int $team = 1 ) use ( $db, $crypto, $accounts, $cursor_key ): InboxQueries {
		$reader = static fn(): InboxReader => new InboxReader( $db, $crypto, $team, $actor_id, $accounts );
		return new InboxQueries(
			static fn( int $t, int $u, ?string $id = null, ?array $page = null ): array => $reader()->threads( $t, $u, $id, null, $page ),
			static fn( int $t, string $id, ?int $before, int $limit, bool $notes ): array => $reader()->messages( $t, $id, $before, $limit, $notes ),
			static fn( int $t, int $after, int $limit, bool $can_notes ): array => $reader()->changes( $t, $after, $limit, $can_notes ),
			static fn( int $t ): array => array(),
			$cursor_key,
			static fn( array $channels ): array => array(),
			static fn( array $ids ): array => array()
		);
	};
	$lead  = new Actor( 7, 1, array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_assign' ) );
	$agent = new Actor( 5, 1, array( 'bsc_chat_read', 'bsc_chat_reply' ) );
	$queries = $stack( 7 );

	// ---------------------------------------------------------- Medición: consultas y descifrados por página.
	$cases = array(
		'A primera página (50), sin filtros'                    => static fn() => $queries->list( $lead, 50 ),
		'B búsqueda «instagram» (500 coincidencias), pág. 1' => static fn() => $queries->list( $lead, 50, null, null, null, 'instagram' ),
		'C estado waiting + canal whatsapp'                     => static fn() => $queries->list( $lead, 50, null, 'whatsapp', 'waiting' ),
	);
	$figures = array();
	foreach ( $cases as $label => $call ) {
		$m                = perf03_measure( $db, $call );
		$figures[ $label ] = $m;
		fwrite( STDOUT, sprintf( "MEDIDA %-56s consultas=%d descifrados=%d filas=%d\n", $label, $m['queries'], $m['decrypts'], count( $m['page']['items'] ) ) );
	}
	$first = $figures['A primera página (50), sin filtros']['page'];
	$m2    = perf03_measure( $db, static fn() => $queries->list( $lead, 50, $first['next_cursor'] ?? null ) );
	fwrite( STDOUT, sprintf( "MEDIDA %-56s consultas=%d descifrados=%d filas=%d\n", 'D segunda página por cursor', $m2['queries'], $m2['decrypts'], count( $m2['page']['items'] ) ) );
	if ( $measure_only ) {
		exit( 0 );
	}

	// ---------------------------------------------------------- Criterio 1: máximo 50 vistas previas descifradas.
	foreach ( $figures as $label => $m ) {
		perf03_check( $m['decrypts'] <= 50, "descifra a lo sumo 50 vistas previas ({$label}): {$m['decrypts']}" );
		perf03_check( 1 === $m['queries'], "una consulta del lector por página ({$label}): {$m['queries']}" );
	}
	perf03_check( 50 === $m2['decrypts'] && 1 === $m2['queries'], 'segunda página: 50 descifrados y 1 consulta' );
	$feed = $figures['B búsqueda «instagram» (500 coincidencias), pág. 1']['page'];
	perf03_check( 50 === count( $feed['items'] ) && isset( $feed['next_cursor'] ), 'las coincidencias de más de una página dejan cursor' );
	$feed2 = $queries->list( $lead, 50, null, null, null, 'instagram', false );
	perf03_check( $feed2 === $feed, 'la misma consulta devuelve lo mismo' );
	// UX07: el alias («Clienta de Instagram · Menta 42») sale del id; buscar por canal recorre todas las páginas sin repetir.
	$names  = array_column( $feed['items'], 'display_name' );
	$cursor = $feed['next_cursor'];
	while ( null !== $cursor ) {
		$tail = perf03_measure( $db, static fn() => $queries->list( $lead, 50, $cursor, null, null, 'instagram' ) );
		perf03_check( $tail['decrypts'] <= 50 && 1 === $tail['queries'], 'cada página de la búsqueda descifra a lo sumo 50 con una consulta' );
		$names  = array_merge( $names, array_column( $tail['page']['items'], 'display_name' ) );
		$cursor = $tail['page']['next_cursor'] ?? null;
	}
	perf03_check( 500 === count( $names ), 'las 500 coincidencias en las páginas' );
	perf03_check( 500 === count( array_filter( $names, static fn( string $n ): bool => str_starts_with( $n, 'Clienta de Instagram · ' ) ) ), 'todas con alias de Instagram, sin «Contacto»' );
	perf03_check( 0 === count( $queries->list( $lead, 50, null, null, null, 'nota privada' )['items'] ), 'el texto de mensajes y notas no se busca' );

	// ---------------------------------------------------------- Criterio 2: orden estable, sin duplicados, aislamiento.
	$rows = perf03_all( $connection, $prefix );
	$walk = static function ( InboxQueries $q, Actor $who, ?string $channel = null, ?string $state = null, bool $mine = false, ?string $text = null, int $size = 50 ) use ( $db ): array {
		$ids    = array();
		$cursor = null;
		$worst  = 0;
		do {
			$m      = perf03_measure( $db, static fn() => $q->list( $who, $size, $cursor, $channel, $state, $text, $mine ) );
			$worst  = max( $worst, $m['decrypts'] );
			perf03_check( $m['decrypts'] <= $size, 'cada página descifra a lo sumo su tamaño' );
			perf03_check( 1 === $m['queries'], 'cada página cuesta una consulta del lector' );
			foreach ( $m['page']['items'] as $item ) {
				$ids[] = $item['id'];
			}
			$cursor = $m['page']['next_cursor'] ?? null;
		} while ( null !== $cursor );
		return array( $ids, $worst );
	};
	$combos = array(
		array( $lead, null, null, false, null ),
		array( $lead, 'whatsapp', 'waiting', false, null ),
		array( $lead, 'instagram', null, false, null ),
		array( $lead, null, 'human', true, null ),
		array( $agent, null, null, false, null ),
		array( $agent, null, 'resolved', false, 'clienta' ),
	);
	foreach ( $combos as $n => $combo ) {
		[ $who, $channel, $state, $mine, $text ] = $combo;
		[ $ids ]                                  = $walk( $stack( $who->id ), $who, $channel, $state, $mine, $text );
		$expected                                 = perf03_oracle( $rows, $who, $channel, $state, $mine, $text );
		perf03_check( count( $ids ) === count( array_unique( $ids ) ), "combinación {$n}: sin duplicados" );
		perf03_check( $ids === $expected, "combinación {$n}: mismo orden y mismos hilos que el oráculo (" . count( $ids ) . ' de ' . count( $expected ) . ')' );
	}
	[ $ids_small ] = $walk( $queries, $lead, null, null, false, null, 7 );
	perf03_check( $ids_small === perf03_oracle( $rows, $lead ), 'páginas de 7 recorren los mismos hilos en el mismo orden' );

	// Altas y movimientos concurrentes entre dos páginas: nada se repite ni se pierde de lo aún no visto.
	$page1   = $queries->list( $lead, 50 );
	$seen    = array_column( $page1['items'], 'id' );
	$pending = array_values( array_diff( perf03_oracle( $rows, $lead ), $seen ) );
	perf03_seed( $connection, $crypto, $prefix, 2001 ); // Alta nueva: el hilo 2000, con la actividad más antigua del lote.
	perf03_exec( $connection, "UPDATE {$prefix}bsc_chat_threads SET last_activity_at='" . gmdate( 'Y-m-d H:i:s', PERF03_BASE + 500000 ) . ".000000' WHERE id='" . $seen[ count( $seen ) - 1 ] . "' AND state<>'waiting'" );
	perf03_exec( $connection, "UPDATE {$prefix}bsc_chat_threads SET last_activity_at='" . gmdate( 'Y-m-d H:i:s', PERF03_BASE + 500001 ) . ".000000' WHERE id='" . $pending[ 100 ] . "' AND state<>'waiting'" );
	$rest   = array();
	$cursor = $page1['next_cursor'];
	do {
		$next   = $queries->list( $lead, 50, $cursor );
		$rest   = array_merge( $rest, array_column( $next['items'], 'id' ) );
		$cursor = $next['next_cursor'] ?? null;
	} while ( null !== $cursor );
	perf03_check( 0 === count( array_intersect( $seen, $rest ) ), 'las páginas siguientes no repiten filas ya entregadas aunque una se movió' );
	perf03_check( count( $rest ) === count( array_unique( $rest ) ), 'sin duplicados tras altas concurrentes' );
	$moved = $pending[ 100 ];
	$lost  = array_diff( $pending, $rest );
	perf03_check( array() === array_diff( $lost, array( $moved ) ) && count( $lost ) <= 1, 'solo se omite lo que subió por delante del cursor' );
	perf03_check( 2001 === $count( 'threads' ), 'el alta concurrente quedó sembrada' );
	$connection->query( "UPDATE {$prefix}bsc_chat_threads SET last_activity_at='" . gmdate( 'Y-m-d H:i:s', PERF03_BASE + 100000 ) . ".000000' WHERE id IN ('" . $seen[ count( $seen ) - 1 ] . "','" . $moved . "')" );

	// Reanudar tras una interrupción: otro lector y otras consultas con el mismo cursor continúan igual.
	$resumed = $stack( 7 )->list( $lead, 50, $page1['next_cursor'] );
	$again   = $queries->list( $lead, 50, $page1['next_cursor'] );
	perf03_check( $resumed === $again, 'un cursor guardado reanuda con una instancia nueva' );

	// Cursor ligado al filtro, al equipo y a la persona.
	$base = $queries->list( $lead, 10 );
	foreach ( array(
		'otro canal' => static fn() => $queries->list( $lead, 10, $base['next_cursor'], 'whatsapp' ),
		'otro estado' => static fn() => $queries->list( $lead, 10, $base['next_cursor'], null, 'human' ),
		'otra búsqueda' => static fn() => $queries->list( $lead, 10, $base['next_cursor'], null, null, 'clienta' ),
		'solo propios' => static fn() => $queries->list( $lead, 10, $base['next_cursor'], null, null, null, true ),
		'otra persona' => static fn() => $stack( 5 )->list( $agent, 10, $base['next_cursor'] ),
		'otro equipo' => static fn() => $stack( 7, 2 )->list( new Actor( 7, 2, array( 'bsc_chat_read', 'bsc_chat_assign' ) ), 10, $base['next_cursor'] ),
		'cursor alterado' => static fn() => $queries->list( $lead, 10, $base['next_cursor'] . 'x' ),
	) as $label => $call ) {
		try {
			$call();
			perf03_check( false, "cursor ajeno aceptado: {$label}" );
		} catch ( InvalidArgumentException $error ) {
			perf03_check( 'invalid_cursor' === $error->getMessage(), "rechazo con motivo estable: {$label}" );
		}
	}
	perf03_check( array() === $stack( 7, 2 )->list( new Actor( 7, 2, array( 'bsc_chat_read', 'bsc_chat_assign' ) ), 10 )['items'], 'otro equipo no ve hilos del equipo 1' );

	// Recuento de no leídos: cuenta mensajes públicos del cliente; las notas (aun con autor erróneo) no suman.
	$probe = sprintf( '%08x-0000-4000-8000-%012d', 4, 4 );
	perf03_exec( $connection, "INSERT INTO {$prefix}bsc_chat_messages (id,thread_id,sequence_no,author,actor_id,kind,body_cipher,delivery,created_at) VALUES ('" . sprintf( '%08x-3333-4000-8000-%012d', 4, 6 ) . "','{$probe}',6,'customer',NULL,'note','x','internal','" . gmdate( 'Y-m-d H:i:s', PERF03_BASE ) . ".000000')" );
	$item = $queries->get( $lead, $probe );
	perf03_check( 3 === $item['unread'], 'unread cuenta 3 mensajes de cliente y excluye la nota: ' . $item['unread'] );

	// Datos sensibles fuera de la evidencia: la vista previa pública es el último mensaje no interno.
	perf03_check( 'Gracias, quedo atenta' === ( $item['preview'] ?? '' ), 'la vista previa es el último mensaje público' );
	fwrite( STDOUT, "PERF03 ok\n" );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'PERF03 falló: ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	$tables = $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '{$prefix}%'" );
	if ( $tables instanceof mysqli_result ) {
		foreach ( $tables->fetch_all() as $table ) {
			$connection->query( 'DROP TABLE IF EXISTS `' . $table[0] . '`' );
		}
	}
}
exit( $exit );
