<?php
/**
 * Persistencia de solicitudes de reposición.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);
namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\RestockStore as Store;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Solicitudes cifradas bajo el mismo bloqueo que la agenda. */
final readonly class RestockStore implements Store {
	/**
	 * Tabla de suscripciones del sitio.
	 *
	 * @var string
	 */
	private string $table;
	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param wpdb       $db Conexión WordPress.
	 * @param UnitOfWork $work Transacción compartida.
	 * @param Encryption $crypto Cifrado del sitio.
	 * @throws InvalidArgumentException Si no se puede completar la operación.
	 */
	public function __construct( private wpdb $db, private UnitOfWork $work, private Encryption $crypto ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_restock_connection' );
		}
		$this->table = $db->prefix . 'bsc_chat_restock';
	}

	/**
	 * Serializa la operación con la agenda de contactos.
	 *
	 * @param callable $run Operación atómica.
	 */
	public function transaction( callable $run ): mixed {
		return $this->work->run_or_join(
			function () use ( $run ) {
				$this->work->lock( 'followups' );
				return $run();
			}
		);
	}

	/**
	 * Vincula el cifrado al ámbito y a la solicitud.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Identificador de la solicitud.
	 */
	private function context( array $scope, string $id ): string {
		return 'restock:' . $scope['account'] . ':' . $scope['team'] . ':' . $scope['channel'] . ':' . $id;
	}

	/**
	 * Obtiene la suscripción en su ámbito original.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Identificador de la solicitud.
	 * @return array<string,mixed>|null
	 * @throws RuntimeException Si no se puede completar la operación.
	 */
	public function find( array $scope, string $id ): ?array {
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT payload,identity_id,product_id FROM `{$this->table}` WHERE account_id=%d AND team_id=%d AND channel=%s AND id=%s FOR UPDATE",
				$scope['account'],
				$scope['team'],
				$scope['channel'],
				$id
			),
			ARRAY_A
		);
		if ( $this->db->last_error ) {
			throw new RuntimeException( 'restock_read_failed' );
		}
		if ( null === $row ) {
			return null;
		}
		$data = json_decode( $this->crypto->decrypt( $row['payload'], $this->context( $scope, $id ) ), true, 16, JSON_THROW_ON_ERROR );
		if ( $data['id'] !== $id || $data['identity_id'] !== $row['identity_id'] || $data['product_id'] !== (int) $row['product_id'] ) {
			throw new RuntimeException( 'restock_integrity_failed' );
		}
		return $data;
	}

	/**
	 * Guarda la solicitud cifrada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param array<string,mixed>                        $watch Suscripción de la variante.
	 * @throws RuntimeException Si no se puede completar la operación.
	 */
	public function save( array $scope, array $watch ): void {
		$cipher = $this->crypto->encrypt( wp_json_encode( $watch, JSON_THROW_ON_ERROR ), $this->context( $scope, $watch['id'] ) );
		$conn   = $this->work->connection_id();
		$sql    = $this->db->prepare(
			"INSERT INTO `{$this->table}` (account_id,team_id,channel,id,identity_id,product_id,payload) SELECT %d,%d,%s,%s,%s,%d,%s WHERE CONNECTION_ID()={$conn} ON DUPLICATE KEY UPDATE payload=VALUES(payload)",
			$scope['account'],
			$scope['team'],
			$scope['channel'],
			$watch['id'],
			$watch['identity_id'],
			$watch['product_id'],
			$cipher
		);
		if ( false === $this->db->query( $sql ) ) {
			throw new RuntimeException( 'restock_write_failed' );
		}
	}
}
