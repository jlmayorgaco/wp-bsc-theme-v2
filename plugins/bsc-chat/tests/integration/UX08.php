<?php
/**
 * UX08: la cola de atención de Inicio sale del servidor y solo cuenta lo que la persona puede ver.
 *
 * Usa MySQL desechable con el esquema real: InboxRevision::attention (COUNT y MIN en una consulta, el mismo que cablea
 * Module::revision_reader) y la lista real (InboxQueries + InboxReader) para el siguiente chat. Compara contra un oráculo en SQL: cifra de espera, hilo más antiguo con desempate
 * estable por identificador, pospuestos fuera, «con asesora» acotado a lo visible y fallo de lectura sin cifra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\InboxQueries;
use BSC\Chat\Infrastructure\Db\InboxReader;
use BSC\Chat\Infrastructure\Db\InboxRevision;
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

/**
 * @param bool   $ok Condición esperada.
 * @param string $message Diagnóstico sin secretos ni datos personales.
 * @throws RuntimeException Si falla.
 */
function ux08_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** Conexión real con la forma mínima de wpdb y contador de consultas. */
final class Ux08Db {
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
class_alias( Ux08Db::class, 'wpdb' );

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "UX08 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $connection instanceof mysqli ) {
	fwrite( STDERR, "UX08 no pudo conectar.\n" );
	exit( 1 );
}
$connection->set_charset( 'utf8mb4' );
$connection->query( "SET time_zone = '+00:00'" );

$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Ux08Db( $connection, $prefix );
$crypto = new Encryption( 'v1', array( 'v1' => random_bytes( 32 ) ), random_bytes( 32 ) );
$exit   = 0;

/**
 * Ejecuta SQL de preparación y exige éxito.
 *
 * @param mysqli $link Conexión.
 * @param string $sql Sentencia.
 */
function ux08_exec( mysqli $link, string $sql ): void {
	ux08_check( true === $link->query( $sql ), 'SQL de preparación: ' . substr( $link->error, 0, 120 ) );
}

const UX08_BASE = 1767225600; // 2026-01-01T00:00:00Z.

try {
	ux08_exec( $connection, "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" );
	( new Schema( $db ) )->migrate();
	ux08_check( ( new Schema( $db ) )->ready(), 'esquema listo' );

	// 130 esperas con tres horas (muchas iguales), 1 pospuesta, 20 con asesora (10 de la 7 y 10 de la 5) y 6 con el bot.
	$ts   = static fn( int $unix ): string => gmdate( 'Y-m-d H:i:s', $unix ) . '.000000';
	$rows = array();
	for ( $i = 0; $i < 156; ++$i ) {
		$state = $i < 130 ? 'waiting' : ( $i < 150 ? 'human' : 'bot' );
		$rows[] = array( $i, $state, 'human' === $state ? ( 0 === $i % 2 ? 7 : 5 ) : null, 'waiting' === $state ? UX08_BASE - ( $i % 3 ) * 600 : null );
	}
	$ident   = array();
	$threads = array();
	foreach ( $rows as $r ) {
		$i        = $r[0];
		$identity = sprintf( 'a%07x-1111-4000-8000-%012d', $i, $i );
		$thread   = sprintf( '%08x-0000-4000-8000-%012d', $i, $i );
		$key      = bin2hex( $crypto->fingerprint( 'acct-wa', 'account:whatsapp' ) );
		$subject  = bin2hex( $crypto->fingerprint( 'sujeto-' . $i, 'subject:whatsapp' ) );
		$ident[]  = "('{$identity}','whatsapp',UNHEX('{$key}'),UNHEX('{$subject}'),'x',NULL,NULL,'" . $ts( UX08_BASE ) . "')";
		$owner    = null === $r[2] ? 'NULL' : (string) $r[2];
		$waiting  = null === $r[3] ? 'NULL' : "'" . $ts( $r[3] ) . "'";
		$reason   = 'waiting' === $r[1] ? "'handoff'" : 'NULL';
		$threads[] = "('{$thread}','{$identity}',1,'{$r[1]}',{$owner},1,1,0,{$reason},{$waiting},NULL,'" . $ts( UX08_BASE ) . "',NULL)";
	}
	ux08_exec( $connection, "INSERT INTO {$prefix}bsc_chat_identities (id,channel,account_key,subject_key,profile_cipher,customer_id,verified_at,created_at) VALUES " . implode( ',', $ident ) );
	ux08_exec( $connection, "INSERT INTO {$prefix}bsc_chat_threads (id,identity_id,team_id,state,owner_id,version,generation,sequence_no,reason,waiting_since,last_inbound_at,last_activity_at,resolved_at) VALUES " . implode( ',', $threads ) );
	$now = UX08_BASE + 3600;

	// Pospone la espera más antigua con el id menor: el siguiente chat no puede ser ese.
	$oracle = $connection->query( "SELECT id,UNIX_TIMESTAMP(waiting_since) AS since FROM {$prefix}bsc_chat_threads WHERE state='waiting' ORDER BY waiting_since ASC,id ASC" )->fetch_all( MYSQLI_ASSOC );
	$ties   = count( array_filter( $oracle, static fn( array $row ): bool => $row['since'] === $oracle[0]['since'] ) );
	ux08_check( $ties > 40, 'el caso tiene empates de hora: ' . $ties );
	$snoozed = $oracle[0]['id'];
	ux08_exec( $connection, "INSERT INTO {$prefix}bsc_chat_snoozes (thread_id,team_id,until_at,actor_id,created_at,woken_at,wake_reason) VALUES ('{$snoozed}',1," . ( $now + 7200 ) . ",7,{$now},NULL,NULL)" );

	$accounts = array(
		array(
			'channel' => 'whatsapp',
			'account' => 'acct-wa',
		),
	);
	$stack = static function ( int $actor_id, int $team = 1 ) use ( $db, $crypto, $accounts ): InboxQueries {
		$reader = static fn(): InboxReader => new InboxReader( $db, $crypto, $team, $actor_id, $accounts, static fn(): int => UX08_BASE + 3600 );
		$unused = static function (): array {
			throw new RuntimeException( 'attention_only' );
		};
		return new InboxQueries(
			static fn( int $t, int $u, ?string $id = null, ?array $page = null ): array => $reader()->threads( $t, $u, $id, null, $page ),
			$unused,
			$unused,
			$unused,
			str_repeat( 'k', 40 )
		);
	};
	$lead  = new Actor( 7, 1, array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign' ) );
	$agent = new Actor( 5, 1, array( 'bsc_chat_read', 'bsc_chat_reply' ) );
	$att   = static fn( Actor $who, int $team = 1, ?Ux08Db $on = null ): ?array => ( new InboxRevision( $on ?? $db, $crypto, $team, $who->id, $accounts, in_array( 'bsc_chat_assign', $who->capabilities, true ), static fn(): int => UX08_BASE + 3600 ) )->attention();
	$next  = static fn( Actor $who ): ?string => $stack( $who->id )->list( $who, 1, null, null, 'waiting' )['items'][0]['id'] ?? null;

	// Criterio 1 y 2: cifra del servidor, hilo más antiguo con desempate estable, pospuestos fuera.
	$expected = array_values( array_filter( $oracle, static fn( array $row ): bool => $row['id'] !== $snoozed ) );
	foreach ( array( 'con permiso de asignar' => $lead, 'sin permiso de asignar' => $agent ) as $label => $actor ) {
		$view = $att( $actor );
		ux08_check( null !== $view && 129 === $view['waiting'], "esperas ({$label})" );
		ux08_check( $next( $actor ) === $expected[0]['id'], "el siguiente es el más antiguo con id menor ({$label})" );
		ux08_check( $next( $actor ) !== $snoozed, "no ofrece un pospuesto ({$label})" );
		ux08_check( $view['oldest_seconds'] === $now - (int) $expected[0]['since'], "antigüedad ({$label}): {$view['oldest_seconds']}" );
		ux08_check( $att( $actor ) === $view, "lectura repetida igual ({$label})" );
	}

	// Privacidad: «con asesora» solo cuenta lo visible. La asesora sin permiso de asignar no ve las de otra.
	ux08_check( 20 === $att( $lead )['with_agent'], 'quien asigna ve las 20 con asesora' );
	ux08_check( 10 === $att( $agent )['with_agent'], 'quien no asigna cuenta solo las suyas (10)' );

	// Tras otra toma el contador se reconcilia.
	ux08_exec( $connection, "UPDATE {$prefix}bsc_chat_threads SET state='human',owner_id=5,waiting_since=NULL,reason=NULL,version=version+1 WHERE id='{$expected[0]['id']}'" );
	$after = $att( $agent );
	ux08_check( 128 === $after['waiting'] && $next( $agent ) === $expected[1]['id'] && 11 === $after['with_agent'], 'cifra y siguiente tras otra toma' );

	// Cero real.
	ux08_exec( $connection, "UPDATE {$prefix}bsc_chat_threads SET state='bot',waiting_since=NULL,reason=NULL,version=version+1 WHERE state='waiting'" );
	$zero = $att( $agent );
	ux08_check( null !== $zero && 0 === $zero['waiting'] && null === $zero['oldest_seconds'] && null === $next( $agent ), 'cero real' );

	// Otro equipo: nada.
	ux08_check( 0 === $att( new Actor( 7, 2, array( 'bsc_chat_read', 'bsc_chat_assign' ) ), 2 )['waiting'], 'otro equipo no cuenta hilos ajenos' );

	// Fallo de lectura: null, nunca cero.
	$broken = new Ux08Db( $connection, 'zz_sin_tabla_' );
	ux08_check( null === $att( $agent, 1, $broken ), 'un fallo de lectura no devuelve una cifra' );

	// Coste con 2.000 hilos más: una sola consulta agregada, sin mensajes, y la misma cifra que el oráculo.
	$more = array();
	$ids  = array();
	for ( $i = 1000; $i < 3000; ++$i ) {
		$identity = sprintf( 'b%07x-1111-4000-8000-%012d', $i, $i );
		$thread   = sprintf( '%08x-0000-4000-8000-%012d', $i, $i );
		$key      = bin2hex( $crypto->fingerprint( 'acct-wa', 'account:whatsapp' ) );
		$subject  = bin2hex( $crypto->fingerprint( 'sujeto-' . $i, 'subject:whatsapp' ) );
		$ids[]    = "('{$identity}','whatsapp',UNHEX('{$key}'),UNHEX('{$subject}'),'x',NULL,NULL,'" . $ts( UX08_BASE ) . "')";
		$wait     = 0 === $i % 2;
		$more[]   = "('{$thread}','{$identity}',1,'" . ( $wait ? 'waiting' : 'human' ) . "'," . ( $wait ? 'NULL' : '7' ) . ",1,1,0," . ( $wait ? "'handoff','" . $ts( UX08_BASE - ( $i % 50 ) * 60 ) . "'" : 'NULL,NULL' ) . ",NULL,'" . $ts( UX08_BASE ) . "',NULL)";
	}
	foreach ( array_chunk( $ids, 500 ) as $chunk ) {
		ux08_exec( $connection, "INSERT INTO {$prefix}bsc_chat_identities (id,channel,account_key,subject_key,profile_cipher,customer_id,verified_at,created_at) VALUES " . implode( ',', $chunk ) );
	}
	foreach ( array_chunk( $more, 500 ) as $chunk ) {
		ux08_exec( $connection, "INSERT INTO {$prefix}bsc_chat_threads (id,identity_id,team_id,state,owner_id,version,generation,sequence_no,reason,waiting_since,last_inbound_at,last_activity_at,resolved_at) VALUES " . implode( ',', $chunk ) );
	}
	$db->queries = 0;
	$t0          = microtime( true );
	$big         = $att( $agent );
	$ms          = ( microtime( true ) - $t0 ) * 1000;
	$truth       = $connection->query( "SELECT COUNT(*) FROM {$prefix}bsc_chat_threads WHERE state='waiting' AND team_id=1" )->fetch_row()[0];
	ux08_check( 1 === $db->queries, 'una sola consulta: ' . $db->queries );
	ux08_check( (int) $truth === $big['waiting'], "cifra con 2.000 hilos más: {$big['waiting']} frente a {$truth}" );
	ux08_check( $big['oldest_seconds'] === $now - ( UX08_BASE - 48 * 60 ), 'antigüedad con 2.000 hilos más' );
	fwrite( STDOUT, sprintf( "MEDIDA attention con %d hilos: consultas=1 tiempo=%.1f ms\n", 2156, $ms ) );
	fwrite( STDOUT, "UX08 ok\n" );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'UX08 falló: ' . $error->getMessage() . "\n" );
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
