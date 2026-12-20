<?php
/**
 * Almacén de solicitudes de cambio de dirección (NEG03, CON04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use wpdb;

/**
 * Las cuatro operaciones que `ChangeAddress` espera de su almacén, sobre la misma conexión que la unidad de trabajo.
 *
 * - Una sola fila por pedido (`order_fp`, huella con clave): la clave única decide, también entre dos conexiones.
 * - La dirección vive cifrada en `cipher` con el identificador de la fila como contexto. `address_fp` solo reconoce una repetición.
 * - Otra clienta sobre el mismo pedido lanza: nunca se pisa la solicitud de alguien más.
 * - `purge` y `resolve` borran: resolver una solicitud es minimizar el dato personal.
 */
final class AddressRequests {
	/**
	 * Recibe la conexión compartida.
	 *
	 * @param wpdb       $db Conexión de la transacción compartida.
	 * @param UnitOfWork $work Transacción compartida.
	 * @param Encryption $crypto Cifrado de la instalación.
	 * @throws InvalidArgumentException Si la conexión no es la de la transacción.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, private readonly Encryption $crypto ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
	}

	/**
	 * Operaciones como las espera `ChangeAddress`.
	 *
	 * @return array{save:Closure,for_thread:Closure,purge:Closure,resolve:Closure}
	 */
	public function ops(): array {
		return array(
			'save'       => $this->save( ... ),
			'for_thread' => $this->for_thread( ... ),
			'purge'      => $this->purge( ... ),
			'resolve'    => $this->resolve( ... ),
		);
	}

	/** Nombre completo de la tabla. */
	private function table(): string {
		return $this->db->prefix . 'bsc_chat_address_requests';
	}

	/**
	 * Huella hexadecimal con clave.
	 *
	 * @param string $value Valor.
	 * @param string $scope Contexto.
	 */
	private function fp( #[SensitiveParameter] string $value, string $scope ): string {
		return bin2hex( $this->crypto->fingerprint( $value, $scope ) );
	}

	/**
	 * Guarda la solicitud, la actualiza si es otra dirección del mismo pedido o la da por repetida.
	 *
	 * @param int               $order_id Pedido.
	 * @param string            $thread_id Hilo.
	 * @param int               $customer Clienta verificada.
	 * @param string            $address Dirección nueva.
	 * @param DateTimeImmutable $created Creación.
	 * @param DateTimeImmutable $expires Vencimiento (retención).
	 * @return array{outcome:string,id:int} `created`, `updated` o `duplicate`.
	 * @throws RuntimeException Si falla la escritura o el pedido es de otra clienta.
	 */
	public function save( int $order_id, string $thread_id, int $customer, #[SensitiveParameter] string $address, DateTimeImmutable $created, DateTimeImmutable $expires ): array {
		$table = $this->table();
		$okey  = $this->fp( (string) $order_id, 'address_request:order' );
		$afp   = $this->fp( $address, 'address_request:address' );
		$quiet = $this->db->suppress_errors( true );
		try {
			$done = $this->db->query(
				$this->db->prepare(
					"INSERT INTO `{$table}` (order_fp,order_id,thread_id,customer_id,address_fp,cipher,created_at,expires_at) VALUES (UNHEX(%s),%d,%s,%d,UNHEX(%s),'',%d,%d)",
					$okey,
					$order_id,
					$thread_id,
					$customer,
					$afp,
					$created->getTimestamp(),
					$expires->getTimestamp()
				)
			);
			$error = $this->db->last_error;
		} finally {
			$this->db->suppress_errors( $quiet );
		}
		if ( false !== $done ) {
			$id = (int) $this->db->insert_id;
			$this->seal( $id, $address );
			return array(
				'outcome' => 'created',
				'id'      => $id,
			);
		}
		if ( ! str_contains( $error, 'Duplicate entry' ) ) {
			throw new RuntimeException( 'address_store_failed' );
		}
		$mine = $this->db->get_row( $this->db->prepare( "SELECT id,customer_id,LOWER(HEX(address_fp)) AS fp FROM `{$table}` WHERE order_fp=UNHEX(%s) FOR UPDATE", $okey ), ARRAY_A );
		if ( ! is_array( $mine ) || (int) $mine['customer_id'] !== $customer ) {
			throw new RuntimeException( 'address_store_conflict' );
		}
		$id = (int) $mine['id'];
		if ( (string) $mine['fp'] === $afp ) {
			return array(
				'outcome' => 'duplicate',
				'id'      => $id,
			);
		}
		$updated = $this->db->query( $this->db->prepare( "UPDATE `{$table}` SET address_fp=UNHEX(%s),thread_id=%s,created_at=%d,expires_at=%d WHERE id=%d", $afp, $thread_id, $created->getTimestamp(), $expires->getTimestamp(), $id ) );
		if ( false === $updated ) {
			throw new RuntimeException( 'address_store_failed' );
		}
		$this->seal( $id, $address );
		return array(
			'outcome' => 'updated',
			'id'      => $id,
		);
	}

	/**
	 * Cifra la dirección con el identificador de la fila como contexto.
	 *
	 * @param int    $id Fila.
	 * @param string $address Dirección.
	 * @throws RuntimeException Si no se puede escribir.
	 */
	private function seal( int $id, #[SensitiveParameter] string $address ): void {
		$cipher = $this->crypto->encrypt( json_encode( array( 'address' => $address ), JSON_THROW_ON_ERROR ), 'address_request:' . $id );
		if ( false === $this->db->query( $this->db->prepare( "UPDATE `{$this->table()}` SET cipher=%s WHERE id=%d", $cipher, $id ) ) ) {
			throw new RuntimeException( 'address_store_failed' );
		}
	}

	/**
	 * Solicitudes vigentes de un hilo, con la dirección descifrada.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $limit Tope.
	 * @param int    $now Ahora (Unix).
	 * @return list<array{id:int,order_id:int,customer_id:int,address:string,created_at:string,expires_at:string}>
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function for_thread( string $thread_id, int $limit, int $now ): array {
		$rows = $this->db->get_results( $this->db->prepare( "SELECT id,order_id,customer_id,cipher,created_at,expires_at FROM `{$this->table()}` WHERE thread_id=%s AND expires_at>%d ORDER BY id LIMIT %d", $thread_id, $now, max( 1, $limit ) ), ARRAY_A );
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new RuntimeException( 'address_read_failed' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$data  = json_decode( $this->crypto->decrypt( (string) $row['cipher'], 'address_request:' . $row['id'] ), true );
			$out[] = array(
				'id'          => (int) $row['id'],
				'order_id'    => (int) $row['order_id'],
				'customer_id' => (int) $row['customer_id'],
				'address'     => is_array( $data ) ? (string) ( $data['address'] ?? '' ) : '',
				'created_at'  => gmdate( 'c', (int) $row['created_at'] ),
				'expires_at'  => gmdate( 'c', (int) $row['expires_at'] ),
			);
		}
		return $out;
	}

	/**
	 * Borra las solicitudes vencidas y devuelve los pedidos de las filas borradas.
	 *
	 * @param int $now Ahora (Unix).
	 * @param int $limit Lote.
	 * @return list<int>
	 */
	public function purge( int $now, int $limit ): array {
		$rows = $this->db->get_results( $this->db->prepare( "SELECT id,order_id FROM `{$this->table()}` WHERE expires_at<=%d ORDER BY id LIMIT %d", $now, max( 1, $limit ) ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( false !== $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE id=%d AND expires_at<=%d", (int) $row['id'], $now ) ) ) {
				$out[] = (int) $row['order_id'];
			}
		}
		return $out;
	}

	/**
	 * Borra una solicitud ya atendida y devuelve su pedido, o cero si no era de ese hilo.
	 *
	 * @param int    $id Solicitud.
	 * @param string $thread_id Hilo.
	 */
	public function resolve( int $id, string $thread_id ): int {
		$row = $this->db->get_row( $this->db->prepare( "SELECT order_id FROM `{$this->table()}` WHERE id=%d AND thread_id=%s FOR UPDATE", $id, $thread_id ), ARRAY_A );
		if ( ! is_array( $row ) || false === $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE id=%d", $id ) ) ) {
			return 0;
		}
		return (int) $row['order_id'];
	}

	/**
	 * Hilo de una solicitud, para que el oyente de bodega la resuelva sin conocerlo.
	 *
	 * @param int $id Solicitud.
	 * @return string|null Hilo, o nulo si la solicitud ya no existe.
	 */
	public function thread_of( int $id ): ?string {
		$thread = $this->db->get_var( $this->db->prepare( "SELECT thread_id FROM `{$this->table()}` WHERE id=%d", $id ) );
		return is_string( $thread ) && '' !== $thread ? $thread : null;
	}

	/**
	 * Exportación OPS02: las solicitudes de una clienta, con la dirección descifrada.
	 *
	 * @param int $customer Cliente de WooCommerce.
	 * @return list<array{order_id:int,address:string,created_at:string,expires_at:string}>
	 */
	public function export( int $customer ): array {
		if ( $customer < 1 ) {
			return array();
		}
		$rows = $this->db->get_results( $this->db->prepare( "SELECT id,order_id,cipher,created_at,expires_at FROM `{$this->table()}` WHERE customer_id=%d ORDER BY id LIMIT 200", $customer ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$data  = json_decode( $this->crypto->decrypt( (string) $row['cipher'], 'address_request:' . $row['id'] ), true );
			$out[] = array(
				'order_id'   => (int) $row['order_id'],
				'address'    => is_array( $data ) ? (string) ( $data['address'] ?? '' ) : '',
				'created_at' => gmdate( 'c', (int) $row['created_at'] ),
				'expires_at' => gmdate( 'c', (int) $row['expires_at'] ),
			);
		}
		return $out;
	}

	/**
	 * Borrado OPS02: todas las solicitudes de una clienta.
	 *
	 * @param int $customer Cliente de WooCommerce.
	 * @return int Filas borradas.
	 */
	public function erase( int $customer ): int {
		if ( $customer < 1 ) {
			return 0;
		}
		$done = $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE customer_id=%d", $customer ) );
		return false === $done ? 0 : (int) $done;
	}
}
