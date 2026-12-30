<?php
/**
 * Pasos de migración reanudables sobre tablas existentes, contra un MySQL desechable.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Infrastructure\Db\Migrations;
use BSC\Chat\Infrastructure\Db\Schema;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

require_once __DIR__ . '/../../src/Infrastructure/Db/Schema.php';
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * Superficie mínima de wpdb sobre una conexión MySQL real e independiente, con registro de ALTER y fallo inyectable.
 */
final class DB05Connection {
	public string $charset = 'utf8mb4';
	public string $collate = 'utf8mb4_unicode_ci';
	public string $options;
	public string $last_error = '';
	/** Cuántos ALTER TABLE se enviaron. */
	public int $alters = 0;
	/** Si es true, todo ALTER falla (simula un servidor que no puede hacerlo en línea). */
	public bool $fail_alter = false;
	private bool $suppressed = false;

	public function __construct( private mysqli $connection, public string $prefix ) {
		$this->options = $prefix . 'options';
	}

	public function suppress_errors( bool $value ): bool {
		$previous         = $this->suppressed;
		$this->suppressed = $value;
		return $previous;
	}

	public function prepare( string $sql, string ...$values ): string {
		$quoted = array_map(
			fn( string $value ): string => "'" . $this->connection->real_escape_string( $value ) . "'",
			$values
		);
		return sprintf( $sql, ...$quoted );
	}

	public function query( string $sql ): int|bool {
		if ( str_starts_with( $sql, 'ALTER TABLE' ) && str_contains( $sql, 'ALGORITHM=INPLACE' ) ) {
			++$this->alters;
			if ( $this->fail_alter ) {
				$this->last_error = 'query failed';
				return false;
			}
		}
		$result           = $this->connection->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( $result instanceof mysqli_result ) {
			$result->free();
			return true;
		}
		if ( true === $result && preg_match( '/^(INSERT|UPDATE|DELETE)\b/i', $sql ) ) {
			return $this->connection->affected_rows;
		}
		return $result;
	}

	/** @return array<int,array<string,mixed>> */
	public function get_results( string $sql, string $format ): array {
		$result           = $this->connection->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}

	public function get_var( string $sql ): ?string {
		$rows  = $this->get_results( $sql, ARRAY_A );
		$value = isset( $rows[0] ) ? reset( $rows[0] ) : null;
		return null === $value ? null : (string) $value;
	}
}
class_alias( DB05Connection::class, 'wpdb' );

function db05_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** Escribe un archivo de migración de prueba en una raíz temporal. */
function db05_file( string $root, string $name, string $body ): void {
	if ( ! is_dir( $root . '/migrations' ) ) {
		mkdir( $root . '/migrations', 0700, true );
	}
	file_put_contents( $root . '/migrations/' . $name, "<?php\nreturn " . $body . ";\n" );
}

/** @param array<string,mixed> $steps */
function db05_steps( array $steps ): string {
	return var_export( array( '@steps' => $steps ), true );
}

function db05_has_index( DB05Connection $db, string $table, string $name ): bool {
	return '0' !== $db->get_var( "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$table}' AND INDEX_NAME='{$name}'" );
}

function db05_has_column( DB05Connection $db, string $table, string $name ): bool {
	return '0' !== $db->get_var( "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$table}' AND COLUMN_NAME='{$name}'" );
}

/** @return array<string,mixed> */
function db05_registry( DB05Connection $db ): array {
	$value = $db->get_var( "SELECT option_value FROM `{$db->options}` WHERE option_name='bsc_chat_schema_steps'" );
	return null === $value ? array() : (array) json_decode( $value, true );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "DB05 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}

mysqli_report( MYSQLI_REPORT_OFF );
$connections = array();
$prefixes    = array();
$roots       = array();
$exit_code   = 0;
try {
	$connect = static function () use ( $user, $pass, $name, $endpoint, &$connections ): mysqli {
		$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
		db05_check( $connection instanceof mysqli, 'No se pudo conectar al MySQL aislado.' );
		$connections[] = $connection;
		db05_check( true === $connection->query( "SET time_zone = '+00:00'" ), 'No se pudo fijar UTC.' );
		return $connection;
	};
	$site = static function ( string $tag ) use ( $connect, &$prefixes ): DB05Connection {
		$prefix     = 't' . $tag . bin2hex( random_bytes( 4 ) ) . '_';
		$prefixes[] = $prefix;
		$db         = new DB05Connection( $connect(), $prefix );
		db05_check( true === $db->query( "CREATE TABLE `{$db->options}` (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL) ENGINE=InnoDB" ), 'No se pudo crear options.' );
		return $db;
	};
	$clock  = static fn(): int => 1767323045; // 2026-01-02T03:04:05Z, reloj fijo.
	$real   = dirname( __DIR__, 2 );
	$jobs   = 'bsc_chat_jobs';
	$insert = static function ( DB05Connection $db, string $n ) use ( $jobs ): void {
		$id = sprintf( '00000000-0000-0000-0000-%012d', (int) $n );
		db05_check( 1 === $db->query( "INSERT INTO `{$db->prefix}{$jobs}` (id,dedupe_key,kind,ref_id,state,due_at,created_at) VALUES ('{$id}',UNHEX(SHA2('clave-{$n}',256)),'prueba','{$id}','pending',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))" ), 'No se pudo insertar un trabajo.' );
	};
	$snapshot = static fn( DB05Connection $db ): string => (string) $db->get_var( "SELECT GROUP_CONCAT(CONCAT(id,':',HEX(dedupe_key),':',ref_id) ORDER BY id) FROM `{$db->prefix}{$jobs}`" );

	// 1. Base nueva: la tabla nace con el índice, los pasos quedan anotados y no se envía ningún ALTER.
	$fresh = $site( 'a' );
	$a     = new Schema( $fresh, null, $clock );
	db05_check( ! $a->ready(), 'Una base vacía no está lista.' );
	$a->migrate();
	db05_check( $a->ready() && array() === $a->pending(), 'La base nueva debe quedar lista y sin pasos pendientes.' );
	db05_check( db05_has_index( $fresh, $fresh->prefix . $jobs, 'by_ref' ), 'La tabla nueva debe nacer con by_ref.' );
	db05_check( 0 === $fresh->alters, 'Una base nueva no necesita ALTER.' );
	$registry = db05_registry( $fresh );
	db05_check( array( '022:jobs_ref_id_index' => '2026-01-02T03:04:05Z', '023:notify_subs_secret' => '2026-01-02T03:04:05Z' ) === $registry['done'] && null === $registry['failed'], 'El registro debe anotar el paso con el reloj fijo.' );

	// 2. Tabla vieja poblada, sin el índice ni registro: el módulo sigue listo y la migración lo añade sin tocar filas ni claves.
	$old = $site( 'b' );
	$b   = new Schema( $old, null, $clock );
	$b->migrate();
	db05_check( true === $old->query( "ALTER TABLE `{$old->prefix}{$jobs}` DROP INDEX by_ref" ) && false !== $old->query( "DELETE FROM `{$old->options}` WHERE option_name='bsc_chat_schema_steps'" ), 'No se pudo preparar la tabla vieja.' );
	$old->alters = 0;
	for ( $i = 1; $i <= 5; ++$i ) {
		$insert( $old, (string) $i );
	}
	$before = $snapshot( $old );
	db05_check( $b->ready(), 'Durante el despliegue la tabla vieja debe seguir lista (forma anterior).' );
	db05_check( array( '022:jobs_ref_id_index', '023:notify_subs_secret' ) === $b->pending(), 'El paso debe figurar pendiente.' );
	db05_check( array() !== db05_registry( $fresh )['done'] && array() === db05_registry( $old ), 'El registro es por sitio.' );
	db05_check( array( '022:jobs_ref_id_index', '023:notify_subs_secret' ) === ( new Schema( $old ) )->pending(), 'Otro sitio no debe ver como hecho lo del primero.' );
	$b->migrate();
	db05_check( db05_has_index( $old, $old->prefix . $jobs, 'by_ref' ) && 1 === $old->alters, 'Debe añadirse by_ref con un solo ALTER.' );
	db05_check( $b->ready() && array() === $b->pending() && $before === $snapshot( $old ), 'Filas y claves de deduplicación deben conservarse.' );
	db05_check( false === $old->query( "INSERT INTO `{$old->prefix}{$jobs}` (id,dedupe_key,kind,ref_id,state,due_at,created_at) VALUES ('00000000-0000-0000-0000-000000000099',UNHEX(SHA2('clave-1',256)),'x','y','pending',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))" ), 'La clave job_once debe seguir vigente.' );
	// Repetición: sin ALTER y sin cambiar el registro.
	$registry = db05_registry( $old );
	$old->alters = 0;
	$b->migrate();
	$b->migrate();
	db05_check( 0 === $old->alters && $registry === db05_registry( $old ), 'Repetir no debe tener efecto.' );

	// 3. Interrupción entre columna e índice, dos procesos y reanudación.
	$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bsc_db05_' . bin2hex( random_bytes( 4 ) );
	mkdir( $root . '/migrations', 0700, true );
	$roots[] = $root;
	$main    = $site( 'c' );
	$other   = new DB05Connection( $connect(), $main->prefix );
	$empty   = new Schema( $main, $root, $clock );
	$empty->migrate(); // Forma anterior: sin archivos de pasos en esta raíz.
	for ( $i = 1; $i <= 3; ++$i ) {
		$insert( $main, (string) $i );
	}
	$before = $snapshot( $main );
	db05_file(
		$root,
		'900_nota.php',
		db05_steps(
			array(
				'nota_columna' => array(
					'table'      => 'jobs',
					'add_column' => 'nota VARCHAR(20) NULL',
				),
				'nota_indice'  => array(
					'table'     => 'jobs',
					'add_index' => 'KEY by_nota (nota)',
				),
			)
		)
	);
	$schema = new Schema( $main, $root, $clock );
	$rival  = new Schema( $other, $root, $clock );
	db05_check( $schema->ready() && 2 === count( $schema->pending() ), 'Con pasos pendientes la tabla anterior sigue lista.' );
	$stopped = false;
	try {
		$schema->migrate(
			null,
			function ( string $key ) use ( $rival, &$stopped ): void {
				$blocked = false;
				try {
					$rival->migrate();
				} catch ( RuntimeException $error ) {
					$blocked = 'Chat migration lock unavailable.' === $error->getMessage();
				}
				db05_check( $blocked, 'El segundo proceso debe respetar el bloqueo.' );
				$stopped = '900:nota_columna' === $key;
				throw new RuntimeException( 'Interrupción sintética.' );
			}
		);
	} catch ( RuntimeException $error ) {
		db05_check( 'Interrupción sintética.' === $error->getMessage() && $stopped, 'La interrupción debía ocurrir tras la columna.' );
	}
	db05_check( db05_has_column( $main, $main->prefix . $jobs, 'nota' ) && ! db05_has_index( $main, $main->prefix . $jobs, 'by_nota' ), 'Debe quedar la columna sin el índice.' );
	db05_check( array( '900:nota_columna' ) === array_keys( db05_registry( $main )['done'] ), 'Solo la columna está anotada.' );
	// Mientras tanto, el código anterior (sin conocer la columna) sigue leyendo y escribiendo, y la forma nueva se considera lista.
	$insert( $main, '4' );
	db05_check( $schema->ready() && array( '900:nota_indice' ) === $schema->pending(), 'A mitad de camino el módulo sigue listo y queda un paso pendiente.' );
	db05_check( ( new Schema( $main, $root ) )->ready(), 'El esquema parcial no debe apagar el módulo.' );

	// Fallo del servidor en el siguiente paso: punto de reanudación, sin marcar completa.
	$main->fail_alter = true;
	try {
		$schema->migrate();
		throw new LogicException( 'La migración debía fallar.' );
	} catch ( RuntimeException $error ) {
		db05_check( 'Chat migration step failed: 900:nota_indice' === $error->getMessage(), 'El error debe nombrar el paso.' );
	}
	$main->fail_alter = false;
	$registry         = db05_registry( $main );
	db05_check( array( '900:nota_columna' ) === array_keys( $registry['done'] ) && array(
		'step' => '900:nota_indice',
		'code' => 'alter',
	) === $registry['failed'], 'El registro debe guardar el punto de reanudación sin marcar el paso.' );
	db05_check( '2' === $main->get_var( "SELECT option_value FROM `{$main->options}` WHERE option_name='bsc_chat_schema_version'" ), 'La versión publicada no debe cambiar por un fallo.' );

	// Muerte del proceso entre el ALTER y la anotación: el índice ya existe, el registro no.
	db05_check( true === $main->query( "ALTER TABLE `{$main->prefix}{$jobs}` ADD KEY by_nota (nota)" ), 'No se pudo simular el índice a medias.' );
	$main->alters = 0;
	$schema->migrate();
	db05_check( 0 === $main->alters, 'Reanudar no debe repetir un ALTER ya hecho.' );
	$registry = db05_registry( $main );
	db05_check( array( '900:nota_columna', '900:nota_indice' ) === array_keys( $registry['done'] ) && null === $registry['failed'], 'El esquema debe converger y limpiar el punto de reanudación.' );
	db05_check( $schema->ready() && array() === $schema->pending() && $rival->ready(), 'Ambos procesos ven el esquema convergido.' );
	$after = $snapshot( $main );
	db05_check( str_starts_with( $after, substr( $before, 0, 20 ) ) && substr_count( $after, ',' ) === 3, 'Las filas y claves previas deben conservarse.' );
	foreach ( explode( ',', $before ) as $row ) {
		db05_check( str_contains( $after, $row ), 'Una fila previa cambió.' );
	}
	// Dos relanzamientos seguidos tras converger: sin efectos.
	$registry     = db05_registry( $main );
	$main->alters = 0;
	$schema->migrate();
	$rival->migrate();
	db05_check( 0 === $main->alters + $other->alters && $registry === db05_registry( $main ), 'Relanzar tras converger no debe duplicar efectos.' );

	// 4. Deriva: la columna existe con otra definición; no se anota como hecha.
	db05_check( true === $main->query( "ALTER TABLE `{$main->prefix}{$jobs}` ADD COLUMN etiqueta VARCHAR(5) NULL" ), 'No se pudo simular la deriva.' );
	db05_file(
		$root,
		'901_etiqueta.php',
		db05_steps(
			array(
				'etiqueta' => array(
					'table'      => 'jobs',
					'add_column' => 'etiqueta VARCHAR(20) NULL',
				),
			)
		)
	);
	$drifted = new Schema( $main, $root, $clock );
	try {
		$drifted->migrate();
		throw new LogicException( 'La deriva debía bloquear la migración.' );
	} catch ( RuntimeException $error ) {
		db05_check( 'Chat migration step failed: 901:etiqueta' === $error->getMessage(), 'La deriva debe nombrar el paso.' );
	}
	$registry = db05_registry( $main );
	db05_check( ! isset( $registry['done']['901:etiqueta'] ) && array(
		'step' => '901:etiqueta',
		'code' => 'verify',
	) === $registry['failed'], 'La deriva no puede marcarse como completa.' );
	db05_check( ! str_contains( (string) $main->get_var( "SELECT option_value FROM `{$main->options}` WHERE option_name='bsc_chat_schema_steps'" ), 'ALTER' ), 'El registro no debe contener SQL ni mensajes del servidor.' );

	// 5. Archivos de paso rechazados: nada se aplica y se nombra el archivo.
	$bad = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bsc_db05_' . bin2hex( random_bytes( 4 ) );
	$roots[] = $bad;
	$cases   = array(
		'910_sin_valor.php'      => array(
			'a' => array(
				'table'      => 'jobs',
				'add_column' => 'x1 VARCHAR(5) NOT NULL',
			),
		),
		'911_unico.php'          => array(
			'a' => array(
				'table'     => 'jobs',
				'add_index' => 'UNIQUE KEY u1 (ref_id)',
			),
		),
		'912_tabla.php'          => array(
			'a' => array(
				'table'     => 'no_existe',
				'add_index' => 'KEY k1 (ref_id)',
			),
		),
		'913_columna_ausente.php' => array(
			'a' => array(
				'table'     => 'jobs',
				'add_index' => 'KEY k2 (no_existe)',
			),
		),
		'914_doble.php'          => array(
			'a' => array(
				'table'      => 'jobs',
				'add_column' => 'x2 VARCHAR(5) NULL',
				'add_index'  => 'KEY k3 (ref_id)',
			),
		),
		'915_repetida.php'       => array(
			'a' => array(
				'table'      => 'jobs',
				'add_column' => 'ref_id CHAR(36) NULL',
			),
		),
	);
	foreach ( $cases as $file => $steps ) {
		db05_file( $bad, $file, db05_steps( $steps ) );
	}
	$rejecting = new Schema( $main, $bad );
	db05_check( array_keys( $cases ) === array_keys( $rejecting->rejected() ), 'Todos los pasos incompatibles deben rechazarse.' );
	db05_check( ! $rejecting->ready(), 'Con un paso rechazado no hay esquema listo.' );

	// 6. Un paso no puede declararse dos veces dentro de Migrations::parse.
	$parsed = Migrations::parse( '022', array( 'ok' => array( 'table' => 'jobs', 'add_index' => 'KEY k (ref_id)' ) ) );
	db05_check( '022:ok' === $parsed[0]['key'] && 'k' === $parsed[0]['name'], 'parse debe construir la clave NNN:id.' );

	echo "DB05 OK: base nueva, tabla vieja poblada, interrupción y reanudación, dos procesos, deriva, rechazos y repetición.\n";
} catch ( Throwable $error ) {
	// Do not print database errors or connection credentials.
	fwrite( STDERR, 'DB05 falló: ' . ( $error instanceof RuntimeException ? $error->getMessage() : get_class( $error ) . ' ' . $error->getLine() ) . "\n" );
	$exit_code = 1;
} finally {
	if ( array() !== $connections ) {
		$cleaner = $connections[0];
		foreach ( $prefixes as $prefix ) {
			$rows = $cleaner->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME," . strlen( $prefix ) . ")='{$prefix}'" );
			if ( $rows instanceof mysqli_result ) {
				foreach ( $rows->fetch_all( MYSQLI_NUM ) as $row ) {
					$cleaner->query( 'DROP TABLE IF EXISTS `' . $row[0] . '`' );
				}
			}
		}
	}
	foreach ( $roots as $dir ) {
		foreach ( glob( $dir . '/migrations/*.php' ) ?: array() as $file ) {
			unlink( $file );
		}
		@rmdir( $dir . '/migrations' );
		@rmdir( $dir );
	}
	foreach ( $connections as $connection ) {
		$connection->close();
	}
}
exit( $exit_code );
