<?php
/**
 * Perfil de piel cifrado en la base del sitio.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Loyalty\SkinProfile;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\SkinProfileStore as SkinProfileStorePort;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Una fila por clienta verificada. El contenido solo existe cifrado y atado a ella. */
final class SkinProfileStore implements SkinProfileStorePort {
	/**
	 * Prefijo de las tablas del chat.
	 *
	 * @var string
	 */
	private readonly string $prefix;

	/**
	 * Recibe la conexión, la transacción compartida y el cifrado del sitio.
	 *
	 * @param wpdb       $db Conexión WordPress.
	 * @param UnitOfWork $work Transacción compartida.
	 * @param Encryption $crypto Cifrado del sitio.
	 * @throws RuntimeException Si la conexión no es la de la transacción.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, private readonly Encryption $crypto ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,49}$/D', $db->prefix ) ) {
			throw new RuntimeException( 'invalid_database' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Lee el estado y el perfil.
	 *
	 * @inheritDoc
	 * @param array<string,mixed> $scope Ámbito resuelto por el servidor.
	 */
	public function read( array $scope ): ?array {
		return $this->work->run_or_join(
			function () use ( $scope ): ?array {
				$row = $this->authorized( $scope );
				return null === $row ? null : $this->decode( $row, (int) $scope['customer'] );
			}
		);
	}

	/**
	 * Guarda el perfil con control de versión.
	 *
	 * @inheritDoc
	 * @param array<string,mixed> $scope Ámbito resuelto por el servidor.
	 * @param int                 $revision Versión que se quiere modificar.
	 * @param SkinProfile         $profile Perfil validado.
	 * @param string              $policy Política aceptada.
	 */
	public function save( array $scope, int $revision, SkinProfile $profile, string $policy ): ?int {
		return $this->work->run_or_join(
			function () use ( $scope, $revision, $profile, $policy ): ?int {
				$row = $this->authorized( $scope );
				if ( null === $row ) {
					return null;
				}
				$current = (int) ( $row['revision'] ?? 0 );
				if ( $current !== $revision ) {
					throw new OperationRejected( 'conflict' );
				}
				$customer = (int) $scope['customer'];
				$cipher   = $this->crypto->encrypt( $profile->to_stored(), 'skin:' . $customer . ':' . ( $current + 1 ) );
				if ( strlen( $cipher ) > 1024 ) {
					throw new RuntimeException( 'profile_too_large' );
				}
				$table = $this->prefix . 'skin_profile';
				$conn  = $this->work->connection_id();
				if ( null === $row['revision'] ) {
					$sql = $this->db->prepare( "INSERT INTO `{$table}` (customer_id,state,policy_version,profile_cipher,revision,granted_at,updated_at) SELECT %d,'granted',%s,%s,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() WHERE CONNECTION_ID()=%d", $customer, $policy, $cipher, $conn );
				} else {
					$sql = $this->db->prepare(
						"UPDATE `{$table}` SET granted_at=IF(state='granted',granted_at,UNIX_TIMESTAMP()),state='granted',policy_version=%s,profile_cipher=%s,revision=revision+1,updated_at=UNIX_TIMESTAMP() WHERE customer_id=%d AND revision=%d AND CONNECTION_ID()=%d",
						$policy,
						$cipher,
						$customer,
						$current,
						$conn
					);
				}
				if ( 1 !== $this->db->query( $sql ) ) {
					$this->fail( false );
				}
				return $current + 1;
			}
		);
	}

	/**
	 * Retira la autorización y vacía el contenido.
	 *
	 * @inheritDoc
	 * @param array<string,mixed> $scope Ámbito resuelto por el servidor.
	 */
	public function withdraw( array $scope ): ?int {
		return $this->work->run_or_join(
			function () use ( $scope ): ?int {
				$row = $this->authorized( $scope );
				if ( null === $row ) {
					return null;
				}
				$current = (int) ( $row['revision'] ?? 0 );
				if ( null === $row['revision'] || 'withdrawn' === $row['state'] ) {
					return $current;
				}
				$sql = $this->db->prepare(
					"UPDATE `{$this->prefix}skin_profile` SET state='withdrawn',profile_cipher='',granted_at=0,revision=revision+1,updated_at=UNIX_TIMESTAMP() WHERE customer_id=%d AND revision=%d AND CONNECTION_ID()=%d",
					(int) $scope['customer'],
					$current,
					$this->work->connection_id()
				);
				if ( 1 !== $this->db->query( $sql ) ) {
					throw new RuntimeException( 'profile_write_failed' );
				}
				return $current + 1;
			}
		);
	}

	/**
	 * Perfil de una titular para la exportación.
	 *
	 * @inheritDoc
	 * @param int $customer Cuenta de la titular.
	 * @throws RuntimeException Si la lectura falla o el sobre no se puede descifrar.
	 */
	public function export_customer( int $customer ): ?array {
		if ( $customer < 1 ) {
			return null;
		}
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT revision,profile_cipher FROM `{$this->prefix}skin_profile` WHERE customer_id=%d AND state='granted' AND OCTET_LENGTH(profile_cipher)>0",
				$customer
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'profile_read_failed' );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		$profile = $this->open( $row['profile_cipher'], $customer, (int) $row['revision'] );
		if ( null === $profile ) {
			return null;
		}
		return array(
			'revision' => (int) $row['revision'],
			'profile'  => $profile->to_array(),
		);
	}

	/**
	 * Borra la fila de una titular.
	 *
	 * @inheritDoc
	 * @param int $customer Cuenta de la titular.
	 */
	public function erase_customer( int $customer ): int {
		return $this->work->run_or_join(
			function () use ( $customer ): int {
				$result = $this->db->query(
					$this->db->prepare( "DELETE FROM `{$this->prefix}skin_profile` WHERE customer_id=%d AND CONNECTION_ID()=%d", $customer, $this->work->connection_id() )
				);
				if ( false === $result ) {
					throw new RuntimeException( 'profile_write_failed' );
				}
				return (int) $result;
			}
		);
	}

	/**
	 * Bloquea la identidad y su fila de perfil, y comprueba que la clienta esté verificada en ese hilo.
	 *
	 * @param array<string,mixed> $scope Ámbito resuelto por el servidor.
	 * @return array<string,mixed>|null
	 * @throws RuntimeException Si la lectura falla.
	 */
	private function authorized( array $scope ): ?array {
		if ( ! isset( $scope['thread'], $scope['team'], $scope['channel'], $scope['account'], $scope['customer'] )
			|| ! is_string( $scope['thread'] ) || ! is_string( $scope['account'] ) || '' === $scope['account']
			|| ! in_array( $scope['channel'], array( 'whatsapp', 'instagram', 'web' ), true )
			|| ! is_int( $scope['team'] ) || $scope['team'] < 1 || ! is_int( $scope['customer'] ) || $scope['customer'] < 1 ) {
			return null;
		}
		$p   = $this->prefix;
		$key = bin2hex( $this->crypto->fingerprint( $scope['account'], 'account:' . $scope['channel'] ) );
		// El bloqueo de la identidad también serializa la creación y el borrado de privacidad.
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT s.revision,s.state,s.policy_version,s.profile_cipher FROM `{$p}identities` i
				JOIN `{$p}threads` t ON t.identity_id=i.id
				LEFT JOIN `{$p}skin_profile` s ON s.customer_id=i.customer_id
				WHERE t.id=%s AND t.team_id=%d AND i.channel=%s AND i.account_key=UNHEX(%s) AND i.customer_id=%d AND i.verified_at<=UTC_TIMESTAMP(6) FOR UPDATE",
				$scope['thread'],
				$scope['team'],
				$scope['channel'],
				$key,
				$scope['customer']
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			$this->fail( true );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Convierte la fila en estado legible. Sin autorización vigente no se descifra nada.
	 *
	 * @param array<string,mixed> $row Fila de la consulta.
	 * @param int                 $customer Clienta verificada.
	 * @return array{revision:int,authorized:bool,policy:string,profile:?SkinProfile}
	 */
	private function decode( array $row, int $customer ): array {
		$authorized = 'granted' === ( $row['state'] ?? null ) && '' !== (string) $row['profile_cipher'];
		return array(
			'revision'   => (int) ( $row['revision'] ?? 0 ),
			'authorized' => $authorized,
			'policy'     => (string) ( $row['policy_version'] ?? '' ),
			'profile'    => $authorized ? $this->open( (string) $row['profile_cipher'], $customer, (int) $row['revision'] ) : null,
		);
	}

	/**
	 * Descifra y valida un sobre atado a la clienta y a la versión de la fila.
	 *
	 * @param string $cipher Sobre cifrado.
	 * @param int    $customer Clienta a la que está atado.
	 * @param int    $revision Versión de la fila que lo contiene.
	 * @return SkinProfile|null Null si ya no queda nada vigente del vocabulario.
	 * @throws RuntimeException Si el sobre no es auténtico o su formato no es un perfil.
	 */
	private function open( string $cipher, int $customer, int $revision ): ?SkinProfile {
		$plain = $this->crypto->decrypt( $cipher, 'skin:' . $customer . ':' . $revision );
		try {
			return SkinProfile::from_stored( $plain );
		} catch ( InvalidArgumentException ) {
			throw new RuntimeException( 'decryption_failed' );
		}
	}

	/**
	 * Traduce el error de MySQL de la última consulta: clave duplicada o interbloqueo es un conflicto de versión.
	 *
	 * @param bool $reading Si falló una lectura y no una escritura.
	 * @throws OperationRejected Con `conflict` si otra operación ganó.
	 * @throws RuntimeException En cualquier otro caso.
	 */
	private function fail( bool $reading ): never {
		if ( 1 === preg_match( '/duplicate entry|deadlock/i', (string) $this->db->last_error ) ) {
			throw new OperationRejected( 'conflict' );
		}
		throw new RuntimeException( $reading ? 'profile_read_failed' : 'profile_write_failed' );
	}
}
