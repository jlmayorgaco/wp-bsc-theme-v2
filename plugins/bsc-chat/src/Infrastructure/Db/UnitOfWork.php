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
		try {
			$this->assert_connection();
			$result = $operation();
			if ( $this->rollback_only ) {
				throw new RuntimeException( 'operation_aborted' );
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
