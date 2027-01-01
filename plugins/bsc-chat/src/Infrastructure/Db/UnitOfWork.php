<?php
/**
 * Transacciones cortas sobre la conexión de WordPress.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Ports\UnitOfWork as UnitOfWorkPort;
use RuntimeException;
use Throwable;
use wpdb;

/** Controla la conexión que posee la transacción. */
final class UnitOfWork implements UnitOfWorkPort {
	/**
	 * Conexión de la transacción en curso.
	 *
	 * @var string|null
	 */
	private ?string $connection_id = null;

	/**
	 * Bloqueos de sesión retenidos hasta confirmar o revertir.
	 *
	 * @var array<string,true>
	 */
	private array $locks = array();

	/**
	 * Impide confirmar una operación interna fallida aunque el llamador capture la excepción.
	 *
	 * @var bool
	 */
	private bool $rollback_only = false;

	/**
	 * Recibe la conexión compartida con los almacenes.
	 *
	 * @param wpdb $db Conexión de WordPress.
	 */
	public function __construct( private readonly wpdb $db ) {}

	/**
	 * Comprueba que un almacén comparte la conexión transaccional.
	 *
	 * @param wpdb $db Conexión del almacén.
	 */
	public function uses_connection( wpdb $db ): bool {
		return $this->db === $db;
	}

	/**
	 * Ejecuta una operación sin efectos externos.
	 *
	 * @template T
	 * @param callable(): T $operation Operación transaccional.
	 * @return T
	 * @throws RuntimeException Si no se puede iniciar o confirmar la transacción.
	 * @throws Throwable Si falla la operación.
	 */
	public function run( callable $operation ): mixed {
		if ( null !== $this->connection_id ) {
			throw new RuntimeException( 'nested_transaction' );
		}
		$id = $this->db->get_var( 'SELECT CONNECTION_ID()' );
		if ( ! is_string( $id ) || ! ctype_digit( $id ) || false === $this->db->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'transaction_start_failed' );
		}
		$this->connection_id = $id;
		$guard               = $this->guard_writes();
		$errors              = null !== $guard ? self::error_count() : null;
		try {
			$this->assert_connection();
			$result = $operation();
			if ( $this->rollback_only ) {
				throw new RuntimeException( 'operation_aborted' );
			}
			if ( null !== $errors ) {
				$this->assert_writes( $errors );
			}
			$this->assert_connection();
			if ( false === $this->db->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'transaction_commit_failed' );
			}
			$this->assert_connection();
			return $result;
		} catch ( Throwable $error ) {
			$this->db->query( 'ROLLBACK' );
			throw $error;
		} finally {
			if ( null !== $guard ) {
				remove_filter( 'query', $guard, PHP_INT_MAX );
			}
			$this->connection_id = null;
			$this->rollback_only = false;
			$locks               = $this->locks;
			$this->locks         = array();
			foreach ( $locks as $name => $_held ) {
				$this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
		}
	}

	/**
	 * Reutiliza la transacción del comando autorizado, o inicia una independiente.
	 *
	 * @template T
	 * @param callable(): T $operation Escritura local que no abre otra transacción.
	 * @return T
	 * @throws Throwable Si falla una operación que debe ser atómica con el comando.
	 */
	public function run_or_join( callable $operation ): mixed {
		if ( null === $this->connection_id ) {
			return $this->run( $operation );
		}
		try {
			$this->assert_connection();
			return $operation();
		} catch ( Throwable $error ) {
			$this->rollback_only = true;
			throw $error;
		}
	}

	/**
	 * Serializa la asignación de cursores hasta que los cambios sean visibles.
	 *
	 * @param string $scope Recurso local sin datos personales.
	 * @throws RuntimeException Si se pierde la conexión o vence la espera.
	 */
	public function lock( string $scope ): void {
		$this->connection_id();
		$name = 'bsc_' . substr( hash( 'sha256', $this->db->prefix . ':' . $scope ), 0, 56 );
		if ( isset( $this->locks[ $name ] ) ) {
			return;
		}
		if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, 3)', $name ) ) ) {
			throw new RuntimeException( 'resource_lock_timeout' );
		}
		$this->locks[ $name ] = true;
		$this->assert_connection();
	}

	/**
	 * Obtiene el ID para condicionar escrituras ante reconexión automática.
	 *
	 * @return string ID de conexión validado.
	 * @throws RuntimeException Si no existe una transacción activa.
	 */
	public function connection_id(): string {
		if ( null === $this->connection_id ) {
			throw new RuntimeException( 'transaction_required' );
		}
		return $this->connection_id;
	}

	/**
	 * VT18: wpdb se reconecta solo cuando MySQL corta la conexión (error 2006) y repite la sentencia en la conexión nueva, en
	 * autocommit. Sin esta guarda, un corte a mitad del pedido del chat dejaba confirmado lo que seguía (un pedido huérfano de
	 * WooCommerce o el descuento de bodega sin pedido) aunque la transacción se perdiera. Mientras dure la transacción, cada
	 * escritura comprueba que sigue en la conexión original y viva; si no, se reemplaza por una sentencia que falla. Las lecturas
	 * no se tocan: la confirmación final ya detecta la reconexión.
	 *
	 * @return \Closure|null Filtro registrado, o null fuera de WordPress o sin mysqli.
	 */
	private function guard_writes(): ?\Closure {
		if ( ! function_exists( 'add_filter' ) || ! function_exists( 'mysqli_thread_id' ) || ! ( $this->db->dbh ?? null ) instanceof \mysqli ) {
			return null;
		}
		$guard = function ( $sql ) {
			if ( null === $this->connection_id || ! is_string( $sql ) || 1 !== preg_match( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql ) ) {
				return $sql;
			}
			$dbh = $this->db->dbh ?? null;
			if ( $dbh instanceof \mysqli && (string) mysqli_thread_id( $dbh ) === $this->connection_id && false !== mysqli_query( $dbh, 'DO 1' ) ) {
				return $sql;
			}
			return 'SELECT bsc_chat_transaction_connection_lost()';
		};
		add_filter( 'query', $guard, PHP_INT_MAX );
		return $guard;
	}

	/** Errores que wpdb lleva anotados en este proceso (`$EZSQL_ERROR`). */
	private static function error_count(): int {
		return is_array( $GLOBALS['EZSQL_ERROR'] ?? null ) ? count( $GLOBALS['EZSQL_ERROR'] ) : 0;
	}

	/**
	 * VT18: WooCommerce ignora una escritura rechazada (espera de bloqueo agotada, tabla bloqueada, disco lleno) y sigue; la
	 * transacción del chat confirmaba entonces un pedido sin sus metadatos. Una escritura fallida durante la transacción la
	 * revierte entera. Una clave duplicada no cuenta: deja la transacción intacta y varios almacenes la tratan como «ya existe».
	 *
	 * @param int $from Errores anotados al empezar.
	 * @throws RuntimeException Si falló una escritura.
	 */
	private function assert_writes( int $from ): void {
		foreach ( array_slice( (array) ( $GLOBALS['EZSQL_ERROR'] ?? array() ), $from ) as $error ) {
			$sql = (string) ( $error['query'] ?? '' );
			if ( 1 === preg_match( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql ) && ! str_contains( (string) ( $error['error_str'] ?? '' ), 'Duplicate entry' ) ) {
				throw new RuntimeException( 'transaction_write_failed' );
			}
		}
	}

	/**
	 * Comprueba que wpdb conserva la conexión original.
	 *
	 * @throws RuntimeException Si wpdb se reconectó o perdió la conexión.
	 */
	private function assert_connection(): void {
		if ( $this->connection_id !== $this->db->get_var( 'SELECT CONNECTION_ID()' ) ) {
			throw new RuntimeException( 'transaction_connection_lost' );
		}
	}
}
