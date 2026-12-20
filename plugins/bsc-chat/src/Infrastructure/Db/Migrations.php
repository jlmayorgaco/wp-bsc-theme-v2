<?php
/**
 * Pasos de migración pequeños, reanudables y compatibles sobre tablas que ya existen.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use Closure;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * Un archivo `migrations/NNN_nombre.php` puede declarar, además o en lugar de tablas nuevas, la clave `@steps`:
 *
 *     return array(
 *         '@steps' => array(
 *             'jobs_ref_id_index' => array( 'table' => 'jobs', 'add_index' => 'KEY by_ref (ref_id)' ),
 *             'jobs_note'         => array( 'table' => 'jobs', 'add_column' => 'note VARCHAR(64) NULL' ),
 *         ),
 *     );
 *
 * Un paso hace UNA sola alteración aditiva. Es compatible hacia atrás: la columna es NULL o con DEFAULT (el código anterior
 * sigue insertando sin ella) y el índice es un KEY simple (no puede fallar por datos duplicados). Nunca se elimina ni se
 * cambia nada. Cada paso se identifica por `NNN:id` y se anota en el registro del sitio (opción `bsc_chat_schema_steps`)
 * solo cuando la tabla ya cumple la definición. Si el proceso muere entre pasos, o entre la alteración y la anotación, el
 * siguiente `migrate()` inspecciona `information_schema`, no repite lo que ya está y anota lo que falta.
 *
 * La alteración usa `ALGORITHM=INPLACE, LOCK=NONE`: si el servidor no puede hacerla sin bloquear escrituras, falla en vez de
 * copiar la tabla (la tienda sigue vendiendo). Además limita la espera por el bloqueo de metadatos para no formar cola detrás
 * de una transacción larga.
 *
 * Un error deja `failed` en el registro con el paso y un código (`alter`, `verify`), sin mensajes del servidor ni datos
 * de personas, y no anota el paso como hecho: ese es el punto de reanudación. Un `migrate()` completo lo borra.
 */
final class Migrations {
	public const KEY = '@steps';

	private const OPTION = 'bsc_chat_schema_steps';

	/** Espera máxima, en segundos, por el bloqueo de metadatos durante una alteración. */
	private const LOCK_WAIT = 5;

	/**
	 * @param wpdb         $db Conexión del sitio.
	 * @param string       $lock Nombre del bloqueo nombrado que la conexión debe seguir teniendo al escribir el registro.
	 * @param Closure|null $clock Reloj opcional que devuelve segundos Unix.
	 */
	public function __construct( private readonly wpdb $db, private readonly string $lock = '', private readonly ?Closure $clock = null ) {}

	/**
	 * Valida la sintaxis de los pasos de un archivo.
	 *
	 * @param string $number Número de tres dígitos del archivo.
	 * @param mixed  $raw Valor de `@steps`.
	 * @return list<array{key:string,table:string,op:string,line:string,name:string}>
	 * @throws RuntimeException Si algún paso no cumple el formato.
	 */
	public static function parse( string $number, mixed $raw ): array {
		if ( ! is_array( $raw ) || array() === $raw ) {
			throw new RuntimeException( 'pasos de migración vacíos o inválidos' );
		}
		$steps = array();
		foreach ( $raw as $id => $spec ) {
			if ( ! is_string( $id ) || ! preg_match( '/^[a-z][a-z0-9_]{0,60}$/D', $id ) || ! is_array( $spec ) ) {
				throw new RuntimeException( 'identificador de paso inválido' );
			}
			$table = $spec['table'] ?? null;
			$op    = isset( $spec['add_column'] ) ? 'add_column' : 'add_index';
			$line  = $spec[ $op ] ?? null;
			if ( ! is_string( $table ) || ! preg_match( '/^[a-z][a-z0-9_]{0,40}$/D', $table ) || ! is_string( $line ) || count( $spec ) !== 2
				|| ( isset( $spec['add_column'] ) && isset( $spec['add_index'] ) ) ) {
				throw new RuntimeException( 'paso de migración fuera de formato' );
			}
			$line = trim( $line );
			if ( 'add_index' === $op ) {
				// Solo KEY simple: un UNIQUE podría fallar con datos existentes.
				$valid = (bool) preg_match( '/^KEY ([a-z_]+) \(([a-z_,]+)\)$/D', $line, $parts );
				$name  = $parts[1] ?? '';
			} else {
				$valid = (bool) preg_match( '/^([a-z_]+) [A-Z]/D', $line, $parts )
					&& ! str_contains( $line, 'AUTO_INCREMENT' ) && ! str_contains( $line, 'KEY' )
					&& ( str_contains( $line, ' DEFAULT ' ) || ( preg_match( '/(?<!NOT) NULL/', $line ) && ! str_contains( $line, 'NOT NULL' ) ) );
				$name  = $parts[1] ?? '';
			}
			if ( ! $valid || strlen( $line ) > 200 ) {
				throw new RuntimeException( 'paso de migración no compatible hacia atrás' );
			}
			$steps[] = array(
				'key'   => $number . ':' . $id,
				'table' => $table,
				'op'    => $op,
				'line'  => $line,
				'name'  => $name,
			);
		}
		return $steps;
	}

	/**
	 * Devuelve la plantilla con el paso añadido: la columna tras la última columna, el índice al final.
	 *
	 * @param string                                                           $ddl Plantilla en el formato de Schema.
	 * @param array{key:string,table:string,op:string,line:string,name:string} $step Paso.
	 */
	public static function merge( string $ddl, array $step ): ?string {
		$lines = explode( "\n", $ddl );
		if ( count( $lines ) < 3 ) {
			return null;
		}
		$head = array_shift( $lines );
		$tail = array_pop( $lines );
		$body = array_values( array_filter( array_map( static fn( string $line ): string => trim( $line, " \t\r," ), $lines ), static fn( string $line ): bool => '' !== $line ) );
		if ( 'add_index' === $step['op'] ) {
			$body[] = $step['line'];
		} else {
			$at = count( $body );
			foreach ( $body as $i => $line ) {
				if ( preg_match( '/^(PRIMARY KEY|UNIQUE KEY|KEY) /', $line ) ) {
					$at = $i;
					break;
				}
			}
			array_splice( $body, $at, 0, array( $step['line'] ) );
		}
		return $head . "\n" . implode( ",\n", $body ) . "\n" . $tail;
	}

	/**
	 * Estado del registro del sitio.
	 *
	 * @return array{done:array<string,string>,failed:array<string,string>|null}
	 * @throws RuntimeException Si no se puede leer.
	 */
	public function state(): array {
		$table = $this->db->options;
		$value = $this->db->get_var( $this->db->prepare( "SELECT option_value FROM `{$table}` WHERE option_name = %s", self::OPTION ) );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'Chat migration registry unavailable.' );
		}
		if ( null === $value ) {
			return array(
				'done'   => array(),
				'failed' => null,
			);
		}
		$data = json_decode( (string) $value, true );
		if ( ! is_array( $data ) || ! is_array( $data['done'] ?? null ) ) {
			throw new RuntimeException( 'Chat migration registry unreadable.' );
		}
		$failed = is_array( $data['failed'] ?? null ) ? array_map( 'strval', $data['failed'] ) : null;
		return array(
			'done'   => array_map( 'strval', $data['done'] ),
			'failed' => $failed,
		);
	}

	/**
	 * Aplica en orden los pasos pendientes de una tabla.
	 *
	 * @param string                $logical Nombre lógico de la tabla.
	 * @param list<array>           $steps Pasos de esa tabla, en orden.
	 * @param Closure(array):void   $verify Comprueba la tabla contra la definición hasta ese paso (tolerante a lo posterior).
	 * @param Closure(string):void  $after_step Aviso tras anotar cada paso, p. ej. para pruebas de interrupción.
	 * @throws RuntimeException Si un paso falla; queda anotado como punto de reanudación.
	 */
	public function apply( string $logical, array $steps, Closure $verify, ?Closure $after_step = null ): void {
		$table = $this->db->prefix . 'bsc_chat_' . $logical;
		foreach ( $steps as $step ) {
			if ( isset( $this->state()['done'][ $step['key'] ] ) ) {
				continue;
			}
			$code = 'alter';
			try {
				if ( ! $this->present( $table, $step ) ) {
					$this->alter( $table, $step );
				}
				$code = 'verify';
				if ( ! $this->present( $table, $step ) ) {
					throw new RuntimeException( 'step missing' );
				}
				$verify( $step );
			} catch ( Throwable $error ) {
				$this->write(
					static function ( array $state ) use ( $step, $code ): array {
						$state['failed'] = array(
							'step' => $step['key'],
							'code' => $code,
						);
						return $state;
					}
				);
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Identificador del propio módulo.
				throw new RuntimeException( 'Chat migration step failed: ' . $step['key'], 0, $error );
			}
			$at = gmdate( 'Y-m-d\TH:i:s\Z', null === $this->clock ? time() : (int) ( $this->clock )() );
			$this->write(
				static function ( array $state ) use ( $step, $at ): array {
					$state['done'][ $step['key'] ] = $at;
					if ( null !== $state['failed'] && ( $state['failed']['step'] ?? '' ) === $step['key'] ) {
						$state['failed'] = null;
					}
					return $state;
				}
			);
			if ( null !== $after_step ) {
				$after_step( $step['key'] );
			}
		}
	}

	/** Borra el punto de reanudación cuando una migración completa terminó bien. */
	public function settle(): void {
		if ( null !== $this->state()['failed'] ) {
			$this->write(
				static function ( array $state ): array {
					$state['failed'] = null;
					return $state;
				}
			);
		}
	}

	/**
	 * Inspecciona si la columna o el índice del paso ya existen.
	 *
	 * @param string                                                           $table Tabla.
	 * @param array{key:string,table:string,op:string,line:string,name:string} $step Paso.
	 */
	private function present( string $table, array $step ): bool {
		$sql = 'add_column' === $step['op']
			? 'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s'
			: 'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s';
		return (int) $this->db->get_var( $this->db->prepare( $sql, $table, $step['name'] ) ) > 0;
	}

	/**
	 * Ejecuta la alteración sin bloquear escrituras y con espera corta de metadatos.
	 *
	 * @param string                                                           $table Tabla.
	 * @param array{key:string,table:string,op:string,line:string,name:string} $step Paso.
	 * @throws RuntimeException Si el servidor no puede hacerla en línea.
	 */
	private function alter( string $table, array $step ): void {
		$previous = (int) $this->db->get_var( 'SELECT @@SESSION.lock_wait_timeout' );
		$this->db->query( 'SET SESSION lock_wait_timeout = ' . self::LOCK_WAIT );
		try {
			$what = 'add_column' === $step['op'] ? 'ADD COLUMN ' : 'ADD ';
			if ( false === $this->db->query( "ALTER TABLE `{$table}` {$what}{$step['line']}, ALGORITHM=INPLACE, LOCK=NONE" ) ) {
				throw new RuntimeException( 'alter failed' );
			}
		} finally {
			$this->db->query( 'SET SESSION lock_wait_timeout = ' . max( 1, $previous ) );
		}
	}

	/**
	 * Lee, transforma y guarda el registro mientras la conexión conserve el bloqueo nombrado.
	 *
	 * @param Closure(array):array $change Transformación del estado.
	 * @throws RuntimeException Si el bloqueo se perdió o el registro no se guardó.
	 */
	private function write( Closure $change ): void {
		if ( '' === $this->lock ) {
			throw new RuntimeException( 'Chat migration registry needs the migration lock.' );
		}
		$state = $change( $this->state() );
		$json  = (string) json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$table = $this->db->options;
		$sql   = $this->db->prepare(
			"INSERT INTO `{$table}` (option_name, option_value, autoload) SELECT %s, %s, 'no' WHERE IS_USED_LOCK(%s) = CONNECTION_ID() ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'",
			self::OPTION,
			$json,
			$this->lock
		);
		if ( false === $this->db->query( $sql ) || $this->state() !== $state ) {
			throw new RuntimeException( 'Chat migration registry could not be saved.' );
		}
	}
}
