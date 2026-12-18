<?php
/**
 * Preferencias cifradas por identidad y cuenta verificada.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use RuntimeException;
use wpdb;

/** Encrypted declarations scoped to one verified channel identity. */
final readonly class CustomerProfile {
	/**
	 * Prefijo de las tablas del sitio.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param wpdb       $db Conexión WordPress.
	 * @param UnitOfWork $work Transacción compartida.
	 * @param Encryption $crypto Cifrado del sitio.
	 * @throws RuntimeException Si no se puede completar la operación.
	 */
	public function __construct( private wpdb $db, private UnitOfWork $work, private Encryption $crypto ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,49}$/D', $db->prefix ) ) {
			throw new RuntimeException( 'invalid_database' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Devuelve la versión y la declaración del titular verificado.
	 *
	 * @param array<string,mixed> $scope Trusted server-resolved customer, thread, team, channel and account.
	 * @return array<string,mixed>|null
	 */
	public function read( array $scope ): ?array {
		return $this->work->run_or_join(
			function () use ( $scope ): ?array {
				$row = $this->authorized( $scope );
				return null === $row ? null : $this->decode( $row, $scope['customer'] );
			}
		);
	}

	/**
	 * Guarda la modificación dentro de la transacción vigente.
	 *
	 * @param array<string,mixed>      $scope Ámbito autorizado por el servidor.
	 * @param int                      $revision Versión que se desea modificar.
	 * @param array<string,mixed>|null $payload Null requests erasure.
	 * @throws OperationRejected Si no se puede completar la operación.
	 * @throws RuntimeException Si no se puede completar la operación.
	 */
	public function write( array $scope, int $revision, ?array $payload ): ?int {
		return $this->work->run_or_join(
			function () use ( $scope, $revision, $payload ): ?int {
				$row = $this->authorized( $scope );
				if ( null === $row ) {
						return null;
				}
				$current = (int) ( $row['revision'] ?? 0 );
				if ( $current !== $revision ) {
					throw new OperationRejected( 'conflict' );
				}
				$id       = $row['id'];
				$customer = (int) $scope['customer'];
				$cipher   = null === $payload ? '' : $this->crypto->encrypt( wp_json_encode( $payload, JSON_THROW_ON_ERROR ), 'routine:' . $id . ':' . $customer );
				$table    = $this->prefix . 'prefs';
				$conn     = $this->work->connection_id();
				if ( 0 === $current ) {
					$sql = $this->db->prepare( "INSERT INTO `{$table}` (identity_id,customer_id,profile_cipher,revision) SELECT %s,%d,%s,1 WHERE CONNECTION_ID()=%d", $id, $customer, $cipher, $conn );
				} else {
					$sql = $this->db->prepare( "UPDATE `{$table}` SET profile_cipher=%s,revision=revision+1 WHERE identity_id=%s AND customer_id=%d AND revision=%d AND CONNECTION_ID()=%d", $cipher, $id, $customer, $current, $conn );
				}
				if ( 1 !== $this->db->query( $sql ) ) {
					throw new RuntimeException( 'profile_write_failed' );
				}
				return $current + 1;
			}
		);
	}

	/**
	 * Bloquea la identidad y comprueba la cuenta verificada.
	 *
	 * @param array<string,mixed> $scope Ámbito autorizado por el servidor.
	 * @return array<string,mixed>|null
	 * @throws RuntimeException Si no se puede completar la operación.
	 */
	private function authorized( array $scope ): ?array {
		if ( ! isset( $scope['thread'], $scope['team'], $scope['channel'], $scope['account'], $scope['customer'] )
			|| ! is_string( $scope['thread'] ) || ! is_string( $scope['account'] ) || '' === $scope['account']
			|| ! in_array( $scope['channel'], array( 'whatsapp', 'instagram' ), true )
			|| ! is_int( $scope['team'] ) || $scope['team'] < 1 || ! is_int( $scope['customer'] ) || $scope['customer'] < 1 ) {
			return null;
		}
		$p   = $this->prefix;
		$key = bin2hex( $this->crypto->fingerprint( $scope['account'], 'account:' . $scope['channel'] ) );
		// Identity lock also serializes first creation and privacy erasure.
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT i.id,r.revision,r.profile_cipher FROM `{$p}identities` i
				JOIN `{$p}threads` t ON t.identity_id=i.id
				LEFT JOIN `{$p}prefs` r ON r.identity_id=i.id
				WHERE (r.customer_id IS NULL OR r.customer_id=i.customer_id) AND t.id=%s AND t.team_id=%d AND i.channel=%s AND i.account_key=UNHEX(%s) AND i.customer_id=%d AND i.verified_at<=UTC_TIMESTAMP(6) FOR UPDATE",
				$scope['thread'],
				$scope['team'],
				$scope['channel'],
				$key,
				$scope['customer']
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'profile_read_failed' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Recupera los datos vinculados a la cuenta.
	 *
	 * @param array<string,mixed> $row Fila cifrada.
	 * @param int                 $customer Titular verificado.
	 * @return array<string,mixed>
	 */
	private function decode( array $row, int $customer ): array {
		$revision = (int) ( $row['revision'] ?? 0 );
		$profile  = empty( $row['profile_cipher'] ) ? null : json_decode(
			$this->crypto->decrypt( $row['profile_cipher'], 'routine:' . $row['id'] . ':' . $customer ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		return array(
			'revision' => $revision,
			'profile'  => $profile,
		);
	}
}
