<?php
/**
 * Versioned, resumable chat schema installation.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Infrastructure\DescriptorFiles;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use wpdb;

require_once __DIR__ . '/Migrations.php';

/**
 * Installs tables explicitly. Construction and readiness never install anything.
 *
 * Los archivos 001 a 005 son el catálogo histórico y se cargan por nombre. Cada
 * ticket nuevo agrega tablas con un archivo numerado `migrations/NNN_nombre.php`
 * (NNN desde 006, tres dígitos, un archivo por número, nombre `[a-z][a-z0-9_]*`)
 * sin editar esta clase. El archivo solo hace `return array( ... )`: no declara
 * funciones ni clases. Devuelve plantillas por nombre lógico de tabla:
 *
 *     return array(
 *         'reports' => 'CREATE TABLE {prefix}bsc_chat_reports (
 *           id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 *           state VARCHAR(16) NOT NULL,
 *           created_at DATETIME(6) NOT NULL,
 *           PRIMARY KEY (id),
 *           KEY by_state (state,created_at)
 *         ) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
 *     );
 *
 * Formato exacto. Cabecera `CREATE TABLE {prefix}bsc_chat_<nombre> (` y cierre
 * `) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}`. Una definición por
 * línea. Columnas únicas de tipo CHAR, VARCHAR o BINARY (con longitud), BIGINT,
 * SMALLINT o TINYINT (UNSIGNED opcional), DATETIME (precisión opcional), BLOB,
 * MEDIUMBLOB o MEDIUMTEXT, con NULL o NOT NULL, y opcionalmente AUTO_INCREMENT,
 * DEFAULT numérico y `CHARACTER SET ascii COLLATE ascii_bin` (solo CHAR y VARCHAR).
 * Una `PRIMARY KEY (...)` sin nombre y los índices `KEY nombre (...)` o
 * `UNIQUE KEY nombre (...)` con nombre único, sobre columnas que existan y que no
 * sean BLOB ni MEDIUMTEXT. No hay claves foráneas ni otra sintaxis.
 *
 * Los números 000 a 005 están reservados a los archivos históricos: otro archivo
 * con esos números se rechaza. Las migraciones deben ser compatibles y
 * reanudables: se ejecutan con CREATE TABLE IF NOT EXISTS y se verifican.
 *
 * Una migración descubierta que se rechaza NO se omite en silencio: ready() queda
 * en falso y migrate() lanza una excepción con el nombre del archivo, antes de
 * crear ninguna tabla. Así no quedan migraciones anteriores a medias ni se
 * instalan las posteriores sin la rechazada; se corrige o se retira el archivo y
 * se vuelve a ejecutar migrate(). rejected() lista los archivos y su motivo.
 */
final class Schema {
	public const VERSION = 2;
	private const OPTION = 'bsc_chat_schema_version';

	private const INDEX_LINE  = '/^(PRIMARY KEY|UNIQUE KEY|KEY)(?: ([a-z_]+))? \(([a-z_,]+)\)$/';
	private const COLUMN_LINE = '/^([a-z_]+) ((?:CHAR|VARCHAR|BINARY|BIGINT|SMALLINT|TINYINT|DATETIME|BLOB|MEDIUMBLOB|MEDIUMTEXT)(?:\([0-9]+\))?(?: UNSIGNED)?)(.*)$/';

	/** Primer número de migración que se descubre por archivo. */
	private const FIRST_DISCOVERED = 6;

	/**
	 * Archivos históricos 001 a 005, cargados por nombre.
	 *
	 * @var list<string>
	 */
	private const HISTORIC = array( '001_tables.php', '002_capabilities.php', '003_analytics.php', '004_preferences.php', '005_restock.php' );

	/** Tablas del catálogo histórico 001, 004 y 005. */
	private const CORE_TABLES = 15;

	/**
	 * Use the current site connection.
	 *
	 * @param wpdb        $db Database connection for this site.
	 * @param string|null $root Raíz del módulo con migraciones por descubrir. Por defecto, el módulo real.
	 */
	public function __construct( private readonly wpdb $db, private readonly ?string $root = null, private readonly ?\Closure $clock = null ) {}

	/** Un descriptor nuevo debe invalidar la caché aun sin cambiar la versión histórica del núcleo. */
	public static function cache_tag(): string {
		require_once dirname( __DIR__ ) . '/DescriptorFiles.php';
		$names = DescriptorFiles::names( dirname( __DIR__, 3 ), 'migrations' );
		return hash( 'sha256', self::VERSION . ':' . implode( '|', $names ) );
	}

	/** Nombres lógicos, sin prefijo ni información de otras tablas. Solo para el diagnóstico de un esquema incompleto. */
	public function missing_tables(): array {
		$required = array_keys( $this->catalog()['base'] );
		$names    = array_map( $this->table( ... ), $required );
		$slots    = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$existing = $this->db->get_col( $this->db->prepare(
			"SELECT TABLE_NAME AS id FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ({$slots})",
			...$names
		) );
		if ( ! is_array( $existing ) || '' !== (string) $this->db->last_error ) {
			throw new RuntimeException( 'schema_check_failed' );
		}
		return array_values( array_filter( $required, fn( string $name ): bool => ! in_array( $this->table( $name ), $existing, true ) ) );
	}

	/**
	 * Archivos de migración rechazados y su motivo.
	 *
	 * @return array<string,string> Motivo por nombre de archivo.
	 */
	public function rejected(): array {
		return self::discover_migrations( $this->root ?? dirname( __DIR__, 3 ), $this->core() )['rejected'];
	}

	/**
	 * Plantillas del catálogo histórico, sin resolver.
	 *
	 * @return array<string,string>
	 * @throws RuntimeException Si el catálogo no está completo.
	 */
	private function core(): array {
		$templates  = require dirname( __DIR__, 3 ) . '/migrations/001_tables.php';
		$templates += require dirname( __DIR__, 3 ) . '/migrations/004_preferences.php';
		$templates += require dirname( __DIR__, 3 ) . '/migrations/005_restock.php';
		if ( self::CORE_TABLES !== count( $templates ) ) {
			throw new RuntimeException( 'Incomplete chat schema.' );
		}
		return $templates;
	}

	/**
	 * Descubre las migraciones numeradas desde 006.
	 *
	 * Los números 000 a 005 están reservados a los cinco archivos históricos. Un
	 * archivo con otro nombre, un número reservado o inválido, o que no pasa la
	 * validación, se rechaza con su nombre.
	 *
	 * @param string               $root Raíz del módulo.
	 * @param array<string,string> $known Plantillas ya definidas, por nombre lógico.
	 * @return array{templates:array<string,string>,steps:list<array>,rejected:array<string,string>}
	 */
	public static function discover_migrations( string $root, array $known ): array {
		require_once dirname( __DIR__ ) . '/DescriptorFiles.php';
		$templates = array();
		$steps     = array();
		$rejected  = array();
		$numbers   = array();
		$state     = $known;
		foreach ( DescriptorFiles::names( $root, 'migrations' ) as $name ) {
			if ( in_array( $name, self::HISTORIC, true ) ) {
				continue;
			}
			try {
				$found                       = self::load_migration( $root, $name, $numbers, $state );
				$numbers[ $found['number'] ] = true;
				$templates                  += $found['templates'];
				$steps                       = array_merge( $steps, $found['steps'] );
				$state                       = $found['state'];
			} catch ( Throwable $error ) {
				$rejected[ $name ] = $error instanceof RuntimeException || $error instanceof InvalidArgumentException ? $error->getMessage() : 'no se pudo cargar la migración';
			}
		}
		return array(
			'templates' => $templates,
			'steps'     => $steps,
			'rejected'  => $rejected,
		);
	}

	/**
	 * Lee y valida un archivo de migración completo.
	 *
	 * @param string               $root Raíz del módulo.
	 * @param string               $name Nombre del archivo.
	 * @param array<string,bool>   $numbers Números ya usados.
	 * @param array<string,string> $known Plantillas ya definidas.
	 * @return array{number:string,templates:array<string,string>,steps:list<array>,state:array<string,string>}
	 * @throws RuntimeException Si el archivo no cumple el formato.
	 */
	private static function load_migration( string $root, string $name, array $numbers, array $known ): array {
		if ( ! preg_match( '/^(\d{3})_[a-z][a-z0-9_]*\.php$/D', $name, $match ) ) {
			throw new RuntimeException( 'nombre de archivo no permitido' );
		}
		if ( (int) $match[1] < self::FIRST_DISCOVERED ) {
			throw new RuntimeException( 'número de migración reservado a los archivos históricos' );
		}
		if ( isset( $numbers[ $match[1] ] ) ) {
			throw new RuntimeException( 'número de migración repetido' );
		}
		$found = DescriptorFiles::load( $root, 'migrations', $name );
		$steps = array();
		if ( is_array( $found ) && array_key_exists( Migrations::KEY, $found ) ) {
			$steps = Migrations::parse( $match[1], $found[ Migrations::KEY ] );
			unset( $found[ Migrations::KEY ] );
		}
		if ( ! is_array( $found ) || ( array() === $found && array() === $steps ) ) {
			throw new RuntimeException( 'el archivo debe devolver un array de plantillas' );
		}
		foreach ( $found as $logical => $ddl ) {
			if ( ! is_string( $logical ) || ! preg_match( '/^[a-z][a-z0-9_]{0,40}$/D', $logical ) || isset( $known[ $logical ] ) ) {
				throw new RuntimeException( 'nombre de tabla inválido o repetido' );
			}
			if ( ! is_string( $ddl ) || ! self::template_valid( $logical, $ddl ) ) {
				throw new RuntimeException( 'plantilla de tabla fuera de formato' );
			}
		}
		$state = $known + $found;
		foreach ( $steps as $step ) {
			$merged = isset( $state[ $step['table'] ] ) ? Migrations::merge( $state[ $step['table'] ], $step ) : null;
			if ( null === $merged || ! self::template_valid( $step['table'], $merged ) ) {
				throw new RuntimeException( 'paso de migración fuera de formato o sobre una tabla desconocida' );
			}
			$state[ $step['table'] ] = $merged;
		}
		return array(
			'number'    => $match[1],
			'templates' => $found,
			'steps'     => $steps,
			'state'     => $state,
		);
	}

	/**
	 * Comprueba que verify() podrá comparar la plantilla con la base.
	 *
	 * Exige columnas únicas con tipo y longitud que verify() entiende, una sola
	 * PRIMARY KEY sin nombre, índices con nombre único sobre columnas existentes
	 * y sin columnas BLOB o de texto largo, y una cola de columna limitada a
	 * NULL o NOT NULL, AUTO_INCREMENT, DEFAULT numérico y el juego ascii_bin.
	 *
	 * @param string $logical Nombre lógico de la tabla.
	 * @param string $ddl Plantilla.
	 */
	private static function template_valid( string $logical, string $ddl ): bool {
		$head = 'CREATE TABLE {prefix}bsc_chat_' . $logical . ' (';
		$tail = ') ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}';
		if ( ! str_starts_with( $ddl, $head ) || ! str_ends_with( $ddl, $tail ) || strlen( $ddl ) > 8000
			|| preg_match( '/[{}]/', str_replace( array( '{prefix}', '{charset}', '{collate}' ), '', $ddl ) ) ) {
			return false;
		}
		$body    = substr( $ddl, strlen( $head ), -strlen( $tail ) );
		$lines   = array_filter( array_map( static fn( string $line ): string => trim( $line, " \t\r," ), explode( "\n", $body ) ), static fn( string $line ): bool => '' !== $line );
		$columns = array();
		$indexes = array();
		$primary = false;
		foreach ( $lines as $line ) {
			if ( preg_match( self::INDEX_LINE, $line, $parts ) ) {
				$name    = $parts[2] ?? '';
				$cols    = explode( ',', $parts[3] );
				$is_pk   = 'PRIMARY KEY' === $parts[1];
				$invalid = count( $cols ) !== count( array_unique( $cols ) ) || count( $cols ) > 16;
				if ( $invalid || ( $is_pk ? '' !== $name || $primary : '' === $name || 'primary' === strtolower( $name ) || isset( $indexes[ $name ] ) ) ) {
					return false;
				}
				$primary                                     = $primary || $is_pk;
				$indexes[ '' === $name ? 'PRIMARY' : $name ] = $cols;
			} elseif ( preg_match( self::COLUMN_LINE, $line, $parts ) ) {
				$type = self::column_type( $parts[2], $parts[3] );
				if ( null === $type || isset( $columns[ $parts[1] ] ) ) {
					return false;
				}
				$columns[ $parts[1] ] = $type;
			} else {
				return false;
			}
		}
		if ( ! $primary || array() === $columns ) {
			return false;
		}
		foreach ( $indexes as $cols ) {
			foreach ( $cols as $col ) {
				if ( ! isset( $columns[ $col ] ) || in_array( $columns[ $col ], array( 'BLOB', 'MEDIUMBLOB', 'MEDIUMTEXT' ), true ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Tipo base de una columna si su definición es comprobable por verify().
	 *
	 * @param string $type Tipo con longitud y UNSIGNED.
	 * @param string $rest Resto de la definición.
	 * @return string|null Tipo base en mayúsculas o null si no es válida.
	 */
	private static function column_type( string $type, string $rest ): ?string {
		if ( ! preg_match( '/^([A-Z]+)(?:\(([0-9]+)\))?( UNSIGNED)?$/', $type, $parts ) ) {
			return null;
		}
		$base   = $parts[1];
		$length = isset( $parts[2] ) && '' !== $parts[2] ? (int) $parts[2] : null;
		$char   = in_array( $base, array( 'CHAR', 'VARCHAR' ), true );
		if ( in_array( $base, array( 'CHAR', 'VARCHAR', 'BINARY' ), true ) ? null === $length || $length < 1 || $length > ( 'VARCHAR' === $base ? 1024 : 255 )
			: ( 'DATETIME' === $base ? null !== $length && $length > 6 : null !== $length ) ) {
			return null;
		}
		if ( ! empty( $parts[3] ) && ! in_array( $base, array( 'BIGINT', 'SMALLINT', 'TINYINT' ), true ) ) {
			return null;
		}
		$nullable = substr_count( $rest, ' NOT NULL' ) + preg_match_all( '/(?<!NOT) NULL/', $rest );
		$clean    = preg_replace( '/ CHARACTER SET ascii COLLATE ascii_bin| NOT NULL| NULL| AUTO_INCREMENT| DEFAULT [0-9]+/', '', $rest );
		if ( 1 !== $nullable || '' !== $clean || substr_count( $rest, 'CHARACTER SET' ) > ( $char ? 1 : 0 )
			|| substr_count( $rest, 'AUTO_INCREMENT' ) > ( in_array( $base, array( 'BIGINT', 'SMALLINT', 'TINYINT' ), true ) ? 1 : 0 ) || substr_count( $rest, 'DEFAULT' ) > 1 ) {
			return null;
		}
		return $base;
	}

	/** Check both the recorded version and the actual table definitions. */
	public function ready(): bool {
		$previous = $this->db->suppress_errors( true );
		try {
			$this->settings();
			if ( (string) self::VERSION !== $this->version() ) {
				return false;
			}
			// Los pasos aún pendientes no se exigen: la tienda sigue funcionando con la forma anterior mientras se aplican.
			$done    = ( new Migrations( $this->db ) )->state()['done'];
			$catalog = $this->catalog();
			foreach ( $catalog['base'] as $name => $ddl ) {
				foreach ( $catalog['steps'][ $name ] ?? array() as $step ) {
					if ( isset( $done[ $step['key'] ] ) ) {
						$ddl = Migrations::merge( $ddl, $step ) ?? $ddl;
					}
				}
				$this->verify( $name, $ddl, true );
			}
			return true;
		} catch ( RuntimeException $error ) {
			return false;
		} finally {
			$this->db->suppress_errors( $previous );
		}
	}

	/**
	 * Claves de los pasos de migración aún sin anotar en el registro del sitio.
	 *
	 * @return list<string>
	 * @throws RuntimeException Si el catálogo o el registro no se pueden leer.
	 */
	public function pending(): array {
		$previous = $this->db->suppress_errors( true );
		try {
			$this->settings();
			$done    = ( new Migrations( $this->db ) )->state()['done'];
			$pending = array();
			foreach ( $this->catalog()['steps'] as $steps ) {
				foreach ( $steps as $step ) {
					if ( ! isset( $done[ $step['key'] ] ) ) {
						$pending[] = $step['key'];
					}
				}
			}
			return $pending;
		} finally {
			$this->db->suppress_errors( $previous );
		}
	}

	/**
	 * Run explicitly from an authorized installation operation.
	 *
	 * DDL implicitly commits in MySQL. Existing tables are verified on each
	 * attempt and the version is published only after all checks succeed.
	 *
	 * Las tablas nuevas se crean ya con su forma final; en las existentes cada paso de `@steps` se aplica,
	 * se verifica y se anota por separado (ver Migrations), así que una interrupción se reanuda sin repetir.
	 *
	 * @param callable(string):void|null $after_table Optional progress callback.
	 * @param callable(string):void|null $after_step Aviso tras anotar cada paso de migración (clave NNN:id).
	 * @throws RuntimeException When configuration, locking or verification fails.
	 */
	public function migrate( ?callable $after_table = null, ?callable $after_step = null ): void {
		$previous = $this->db->suppress_errors( true );
		$locked   = false;
		$lock     = '';
		try {
			$this->settings();
			$database = $this->db->get_var( 'SELECT DATABASE()' );
			if ( ! is_string( $database ) || '' === $database ) {
				throw new RuntimeException( 'Chat database unavailable.' );
			}
			// MySQL named locks are connection-scoped and limited to 64 bytes.
			$lock = 'bsc_chat_' . substr( hash( 'sha256', $database . ':' . $this->db->prefix ), 0, 48 );
			if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
				throw new RuntimeException( 'Chat migration lock unavailable.' );
			}
			$locked  = true;
			$version = $this->version();
			if ( null !== $version && ! in_array( $version, array( '1', (string) self::VERSION ), true ) ) {
				throw new RuntimeException( 'Unsupported chat schema version.' );
			}
			$catalog    = $this->catalog();
			$migrations = new Migrations( $this->db, $lock, null === $this->clock ? null : \Closure::fromCallable( $this->clock ) );
			foreach ( $this->definitions() as $name => $ddl ) {
				$this->assert_lock( $lock );
				$table = $this->table( $name );
				$sql   = preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $ddl, 1 );
				if ( null === $sql || false === $this->db->query( $sql ) ) {
					throw new RuntimeException( 'Chat table creation failed.' );
				}
				$this->assert_lock( $lock );
				if ( isset( $catalog['steps'][ $name ] ) ) {
					$migrations->apply(
						$name,
						$catalog['steps'][ $name ],
						function ( array $step ) use ( $name, $catalog ): void {
							// Hasta este paso; lo posterior (tabla recién creada con la forma final) se tolera.
							$partial = $catalog['base'][ $name ];
							foreach ( $catalog['steps'][ $name ] as $candidate ) {
								$partial = Migrations::merge( $partial, $candidate ) ?? $partial;
								if ( $candidate['key'] === $step['key'] ) {
									break;
								}
							}
							$this->verify( $name, $partial, true );
						},
						null === $after_step ? null : \Closure::fromCallable( $after_step )
					);
					$this->assert_lock( $lock );
				}
				$this->verify( $name, $ddl );
				if ( null !== $after_table ) {
					$after_table( $table );
				}
			}
			$migrations->settle();
			$this->assert_lock( $lock );
			$options = $this->options_table();
			$sql     = $this->db->prepare(
				"INSERT INTO `{$options}` (option_name, option_value, autoload) SELECT %s, %s, 'no' WHERE IS_USED_LOCK(%s) = CONNECTION_ID() ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'",
				self::OPTION,
				(string) self::VERSION,
				$lock
			);
			if ( false === $this->db->query( $sql ) || (string) self::VERSION !== $this->version() ) {
				throw new RuntimeException( 'Chat schema version could not be saved.' );
			}
			$this->assert_lock( $lock );
		} finally {
			if ( $locked ) {
				$this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
			$this->db->suppress_errors( $previous );
		}
	}

	/**
	 * Validate identifiers before any SQL runs.
	 *
	 * @throws RuntimeException When settings cannot be used safely.
	 */
	private function settings(): void {
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $this->db->prefix )
			|| strlen( $this->db->prefix . 'bsc_chat_identities' ) > 64
			|| ! preg_match( '/^[A-Za-z0-9_]+$/D', $this->db->charset )
			|| ( '' !== $this->db->collate && ! preg_match( '/^[A-Za-z0-9_]+$/D', $this->db->collate ) ) ) {
			throw new RuntimeException( 'Invalid chat database settings.' );
		}
		$this->options_table();
	}

	/**
	 * Validate the site options table identifier.
	 *
	 * @throws RuntimeException If the table name is invalid.
	 */
	private function options_table(): string {
		$table = $this->db->options;
		if ( $this->db->prefix . 'options' !== $table || ! preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $table ) ) {
			throw new RuntimeException( 'Invalid chat options table.' );
		}
		return $table;
	}

	/**
	 * Read the installed version directly, bypassing option caches.
	 *
	 * @throws RuntimeException When the stored version cannot be read.
	 */
	private function version(): ?string {
		$table = $this->options_table();
		$value = $this->db->get_var( $this->db->prepare( "SELECT option_value FROM `{$table}` WHERE option_name = %s", self::OPTION ) );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'Chat schema version unavailable.' );
		}
		return null === $value ? null : (string) $value;
	}

	/**
	 * Detect loss of the named lock after a reconnect.
	 *
	 * @param string $lock Connection-scoped lock name.
	 * @throws RuntimeException When the connection lost the lock.
	 */
	private function assert_lock( string $lock ): void {
		if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) ) ) {
			throw new RuntimeException( 'Chat migration lock lost.' );
		}
	}

	/**
	 * Prepare the complete, trusted versioned catalog.
	 *
	 * @return array<string,string>
	 * @throws RuntimeException When a template or collation is unavailable, or a discovered migration was rejected.
	 */
	private function definitions(): array {
		$catalog = $this->catalog();
		foreach ( $catalog['steps'] as $name => $steps ) {
			foreach ( $steps as $step ) {
				$catalog['base'][ $name ] = Migrations::merge( $catalog['base'][ $name ], $step ) ?? $catalog['base'][ $name ];
			}
		}
		return $catalog['base'];
	}

	/**
	 * Catálogo con la forma base de cada tabla y los pasos de migración por tabla, en orden.
	 *
	 * @return array{base:array<string,string>,steps:array<string,list<array>>}
	 * @throws RuntimeException When a template or collation is unavailable, or a discovered migration was rejected.
	 */
	private function catalog(): array {
		$templates = $this->core();
		$found     = self::discover_migrations( $this->root ?? dirname( __DIR__, 3 ), $templates );
		if ( array() !== $found['rejected'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Nombres de archivo del propio módulo; el mensaje no se imprime en HTML.
			throw new RuntimeException( 'Chat migration rejected: ' . implode( ', ', array_keys( $found['rejected'] ) ) );
		}
		$templates += $found['templates'];
		$by_table   = array();
		foreach ( $found['steps'] as $step ) {
			$by_table[ $step['table'] ][] = $step;
		}
		$charset = $this->db->charset;
		$collate    = $this->db->collate;
		if ( '' === $collate ) {
			// Resolve the server default for this WordPress charset.
			$rows    = $this->db->get_results( $this->db->prepare( 'SHOW COLLATION WHERE Charset = %s AND `Default` = %s', $charset, 'Yes' ), ARRAY_A );
			$collate = $rows[0]['Collation'] ?? '';
			if ( ! is_string( $collate ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $collate ) ) {
				throw new RuntimeException( 'Chat database collation unavailable.' );
			}
		}
		foreach ( $templates as &$ddl ) {
			$ddl = strtr(
				$ddl,
				array(
					'{prefix}'  => $this->db->prefix,
					'{charset}' => $charset,
					'{collate}' => $collate,
				)
			);
		}
		unset( $ddl );
		return array(
			'base'  => $templates,
			'steps' => $by_table,
		);
	}

	/**
	 * Build a table identifier from the trusted catalog.
	 *
	 * @param string $name Logical table name.
	 */
	private function table( string $name ): string {
		return $this->db->prefix . 'bsc_chat_' . $name;
	}

	/**
	 * Check storage, collation, columns and ordered indexes.
	 *
	 * @param string $name Logical table name.
	 * @param string $ddl Expected definition.
	 * @param bool   $tolerant Admite columnas añadidas que admiten NULL o tienen DEFAULT, y KEY no únicos: es la forma que deja un despliegue
	 *                         en curso o una versión posterior, y que el código previo sigue leyendo y escribiendo sin cambios.
	 * @throws RuntimeException If the schema has drifted.
	 */
	private function verify( string $name, string $ddl, bool $tolerant = false ): void {
		$table  = $this->table( $name );
		$status = $this->db->get_results(
			$this->db->prepare(
				'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$table
			),
			ARRAY_A
		);
		preg_match( '/COLLATE=([A-Za-z0-9_]+)$/', $ddl, $match );
		$table_collation = $match[1] ?? '';
		if ( 1 !== count( $status ) || 'InnoDB' !== $status[0]['ENGINE'] || $table_collation !== $status[0]['TABLE_COLLATION'] ) {
			throw new RuntimeException( 'Chat table properties differ.' );
		}
		$columns          = $this->db->get_results( "SHOW FULL COLUMNS FROM `{$table}`", ARRAY_A );
		$indexes          = $this->db->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		$expected_columns = array();
		$expected_indexes = array();
		foreach ( explode( "\n", $ddl ) as $line ) {
			$line = trim( $line, " \t\r," );
			if ( preg_match( self::INDEX_LINE, $line, $parts ) ) {
				$index_name                      = 'PRIMARY KEY' === $parts[1] ? 'PRIMARY' : $parts[2];
				$expected_indexes[ $index_name ] = array( 'KEY' !== $parts[1], explode( ',', $parts[3] ) );
			} elseif ( preg_match( self::COLUMN_LINE, $line, $parts ) ) {
				$expected_columns[ $parts[1] ] = array(
					strtolower( $parts[2] ),
					! str_contains( $parts[3], 'NOT NULL' ),
					str_contains( $parts[3], 'AUTO_INCREMENT' ),
					preg_match( '/DEFAULT ([0-9]+)/', $parts[3], $default ) ? $default[1] : null,
					str_contains( $parts[3], 'ascii_bin' ) ? 'ascii_bin' : (
						preg_match( '/^(CHAR|VARCHAR|MEDIUMTEXT)/', $parts[2] ) ? $table_collation : null
					),
				);
			}
		}
		$actual_columns = array();
		foreach ( $columns as $column ) {
			$type                               = preg_replace( '/\b(bigint|smallint|tinyint)\([0-9]+\)/', '$1', strtolower( $column['Type'] ) );
			$actual_columns[ $column['Field'] ] = array(
				$type,
				'YES' === $column['Null'],
				str_contains( $column['Extra'], 'auto_increment' ),
				null === $column['Default'] ? null : (string) $column['Default'],
				$column['Collation'],
			);
		}
		$actual_indexes = array();
		foreach ( $indexes as $index ) {
			$key                       = $index['Key_name'];
			$actual_indexes[ $key ][0] = '0' === (string) $index['Non_unique'];
			$actual_indexes[ $key ][1][ (int) $index['Seq_in_index'] - 1 ] = $index['Column_name'];
			if ( null !== $index['Sub_part'] ) {
				throw new RuntimeException( 'Chat index uses a prefix.' );
			}
		}
		if ( $tolerant ) {
			foreach ( $columns as $column ) {
				if ( ! isset( $expected_columns[ $column['Field'] ] ) && ( 'YES' === $column['Null'] || null !== $column['Default'] ) ) {
					unset( $actual_columns[ $column['Field'] ] );
				}
			}
			foreach ( $actual_indexes as $key => $index ) {
				if ( ! isset( $expected_indexes[ $key ] ) && 'PRIMARY' !== $key && ! $index[0] ) {
					unset( $actual_indexes[ $key ] );
				}
			}
		}
		ksort( $expected_indexes );
		ksort( $actual_indexes );
		if ( $expected_columns !== $actual_columns || $expected_indexes !== $actual_indexes ) {
			throw new RuntimeException( 'Chat table definition differs.' );
		}
	}
}
