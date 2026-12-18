<?php
/**
 * Persistencia de privacidad sobre tablas del chat.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\PrivacyStore as PrivacyStorePort;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Conserva identificadores seudónimos, permisos y enlaces contables. */
final class PrivacyStore implements PrivacyStorePort {
	/**
	 * Prefijo de tablas de chat.
	 *
	 * @var string
	 */
	private readonly string $prefix;

	/**
	 * Recibe la conexión y las claves privadas del sitio.
	 *
	 * @param wpdb       $db Conexión WordPress.
	 * @param UnitOfWork $work Transacción compartida.
	 * @param Encryption $crypto Cifrado de mensajes.
	 * @throws InvalidArgumentException Si la conexión es ajena al sitio.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, private readonly Encryption $crypto ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,49}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Extrae mensajes externos vinculados a la cuenta.
	 *
	 * @inheritDoc
	 * @param string $email Correo confirmado.
	 * @param int    $offset Posición inicial.
	 * @param int    $limit Límite de filas.
	 * @return list<array{id:string,label:string,value:string}>
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function export( string $email, int $offset, int $limit ): array {
		$customer = $this->customer( $email );
		if ( ! $customer ) {
			return array();
		}
		$p    = $this->prefix;
		$sql  = $this->db->prepare(
			"SELECT m.id,m.thread_id,m.body_cipher,0 AS routine FROM `{$p}messages` m
			INNER JOIN `{$p}threads` t ON t.id=m.thread_id
			INNER JOIN `{$p}identities` i ON i.id=t.identity_id
			WHERE i.customer_id=%d AND i.verified_at <= UTC_TIMESTAMP(6)
			AND m.kind='text' AND m.delivery <> 'internal'
			UNION ALL
			SELECT r.identity_id,NULL,r.profile_cipher,1 FROM `{$p}prefs` r
			INNER JOIN `{$p}identities` i ON i.id=r.identity_id AND i.customer_id=r.customer_id
			WHERE r.customer_id=%d AND i.verified_at <= UTC_TIMESTAMP(6) AND OCTET_LENGTH(r.profile_cipher)>0
			ORDER BY routine,id LIMIT %d OFFSET %d",
			$customer,
			$customer,
			$limit,
			$offset
		);
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || $this->db->last_error ) {
			throw new RuntimeException( 'privacy_read_failed' );
		}
		$result = array();
		foreach ( $rows as $row ) {
			$routine  = (bool) $row['routine'];
			$context  = $routine ? 'routine:' . $row['id'] . ':' . $customer : 'message:' . $row['thread_id'] . ':' . $row['id'];
			$result[] = array(
				'id'    => $routine ? 'routine-' . $row['id'] : $row['id'],
				'label' => $routine ? 'Rutina y preferencias declaradas' : 'Mensaje',
				'value' => $this->crypto->decrypt( $row['body_cipher'], $context ),
			);
		}
		return $result;
	}

	/**
	 * Revoca enlaces y elimina el contenido privado bajo bloqueo.
	 *
	 * @inheritDoc
	 * @param string $email Correo confirmado.
	 * @param int    $limit Límite de identidades.
	 */
	public function erase( string $email, int $limit ): int {
		$customer = $this->customer( $email );
		if ( ! $customer ) {
			return 0;
		}
		return $this->work->run(
			function () use ( $customer, $limit ): int {
				$p   = $this->prefix;
				$ids = $this->db->get_col(
					$this->db->prepare(
						"SELECT id FROM `{$p}identities` WHERE customer_id=%d AND verified_at <= UTC_TIMESTAMP(6) ORDER BY id LIMIT %d FOR UPDATE",
						$customer,
						$limit
					)
				);
				if ( $this->db->last_error ) {
					throw new RuntimeException( 'privacy_read_failed' );
				}
				foreach ( $ids as $id ) {
					$this->write( $this->db->prepare( "DELETE FROM `{$p}restock` WHERE identity_id=%s", $id ) );
					$this->write( $this->db->prepare( "DELETE FROM `{$p}prefs` WHERE identity_id=%s AND customer_id=%d", $id, $customer ) );
					$this->write(
						$this->db->prepare(
							"UPDATE `{$p}links` l INNER JOIN `{$p}threads` t ON t.id=l.thread_id
							SET l.state='revoked',l.secret_cipher=NULL,l.session_key=NULL WHERE t.identity_id=%s AND l.purpose='identity'",
							$id
						)
					);
						$this->write(
							$this->db->prepare(
								"UPDATE `{$p}jobs` j INNER JOIN `{$p}threads` t ON t.id=j.thread_id
					SET j.state='cancelled',j.lease_id=NULL,j.lease_until=NULL,j.version=j.version+1,j.last_reason='privacy_erasure'
                    WHERE t.identity_id=%s AND j.state IN ('pending','leased','held')",
								$id
							)
						);
						$this->write(
							$this->db->prepare(
								"DELETE m FROM `{$p}messages` m INNER JOIN `{$p}threads` t ON t.id=m.thread_id WHERE t.identity_id=%s",
								$id
							)
						);
						$this->write(
							$this->db->prepare(
								"UPDATE `{$p}events` e INNER JOIN `{$p}threads` t ON t.id=e.thread_id SET e.payload_cipher=NULL WHERE t.identity_id=%s",
								$id
							)
						);
						$this->write(
							$this->db->prepare(
								"UPDATE `{$p}consents` SET evidence_cipher=NULL WHERE identity_id=%s",
								$id
							)
						);
						// La huella seudónima conserva las bajas y permite rehidratar un ingreso auténtico.
						$this->write(
							$this->db->prepare(
								"UPDATE `{$p}identities` SET profile_cipher='',customer_id=NULL,verified_at=NULL WHERE id=%s",
								$id
							)
						);
				}
				return count( $ids );
			}
		);
	}

	/**
	 * Purga mensajes antiguos de conversaciones resueltas.
	 *
	 * @inheritDoc
	 * @param string $before Fecha de corte UTC.
	 * @param int    $limit Límite de filas.
	 */
	public function prune( string $before, int $limit ): int {
		return $this->work->run(
			function () use ( $before, $limit ): int {
				$p   = $this->prefix;
				$ids = $this->db->get_col(
					$this->db->prepare(
						"SELECT m.id FROM `{$p}messages` m INNER JOIN `{$p}threads` t ON t.id=m.thread_id
				WHERE t.state='resolved' AND t.resolved_at<%s AND m.created_at<%s
                ORDER BY m.created_at,m.id LIMIT %d FOR UPDATE",
						$before,
						$before,
						$limit
					)
				);
				if ( $this->db->last_error ) {
					throw new RuntimeException( 'privacy_read_failed' );
				}
				$count = 0;
				foreach ( $ids as $id ) {
						$count += $this->write( $this->db->prepare( "DELETE FROM `{$p}messages` WHERE id=%s", $id ) );
				}
				return $count;
			}
		);
	}

	/**
	 * Resuelve la cuenta WordPress y exige después verified_at en cada consulta.
	 *
	 * @param string $email Correo confirmado por WordPress.
	 * @return int ID de cuenta o cero.
	 */
	private function customer( string $email ): int {
		$user = get_user_by( 'email', $email );
		return $user ? (int) $user->ID : 0;
	}

	/**
	 * Vincula cada escritura a la conexión transaccional.
	 *
	 * @param string $sql Consulta preparada.
	 * @return int Filas afectadas.
	 * @throws RuntimeException Si falla la escritura.
	 */
	private function write( string $sql ): int {
		// Una reconexión de wpdb no debe confirmar escrituras fuera de la transacción.
		$result = $this->db->query( $sql . ' AND CONNECTION_ID()=' . $this->work->connection_id() );
		if ( false === $result ) {
			throw new RuntimeException( 'privacy_write_failed' );
		}
		return $result;
	}
}
