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
use BSC\Chat\Ports\SkinProfileStore;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Conserva identificadores seudónimos, permisos y enlaces contables.
 *
 * Además de los mensajes y la rutina, la exportación y el borrado incluyen el perfil de piel (IA18, por cuenta de la
 * titular) y las comparaciones del modo sombra (IA19, por identidad). El perfil y la sombra van al final de la
 * exportación, después de lo que ya exportaba OPS02, para que una página siga siendo estable. Sin esos almacenes
 * (argumentos opcionales) el comportamiento es el de siempre.
 */
final class PrivacyStore implements PrivacyStorePort {
	/** Comparaciones del modo sombra que se exportan por identidad. */
	private const SHADOW_LIMIT = 1000;

	/**
	 * Prefijo de tablas de chat.
	 *
	 * @var string
	 */
	private readonly string $prefix;

	/**
	 * Recibe la conexión y las claves privadas del sitio.
	 *
	 * @param wpdb                  $db Conexión WordPress.
	 * @param UnitOfWork            $work Transacción compartida. Debe ser la misma de los almacenes siguientes.
	 * @param Encryption            $crypto Cifrado de mensajes.
	 * @param SkinProfileStore|null $skin Perfil de piel de la titular (IA18).
	 * @param ShadowStore|null      $shadow Comparaciones del modo sombra (IA19).
	 * @param Closure|null          $unlink `fn( string $identity_id, list<string> $thread_ids ): void` (OPS05): corta los vínculos de la analítica y de las campañas de esa identidad. Si lanza, el borrado completo se revierte.
	 * @throws InvalidArgumentException Si la conexión es ajena al sitio.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly Encryption $crypto,
		private readonly ?SkinProfileStore $skin = null,
		private readonly ?ShadowStore $shadow = null,
		private readonly ?\Closure $unlink = null
	) {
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
		// Solo la última página llega al perfil y a la sombra: si la página está llena, aún quedan mensajes y rutina.
		if ( count( $result ) < $limit && ( null !== $this->skin || null !== $this->shadow ) ) {
			$base = count( $result ) > 0 || 0 === $offset ? $offset + count( $result ) : $this->base_total( $customer );
			array_push( $result, ...array_slice( $this->extras( $customer ), max( 0, $offset - $base ), $limit - count( $result ) ) );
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
				// El perfil de piel es de la titular, no de una identidad: se borra una vez por solicitud, fuera del bucle y aunque
				// ya no queden identidades verificadas. Se une a esta transacción.
				$this->skin?->erase_customer( $customer );
				// Posventa (CON04): las solicitudes de dirección y los encargos de la titular se borran con ella.
				$this->write( $this->db->prepare( "DELETE FROM `{$p}address_requests` WHERE customer_id=%d", $customer ) );
				$this->write( $this->db->prepare( "DELETE FROM `{$p}special_orders` WHERE customer_id=%d", $customer ) );
				foreach ( $ids as $id ) {
					$this->shadow?->erase_identity( (string) $id );
					if ( null !== $this->unlink ) {
						$threads = $this->db->get_col( $this->db->prepare( "SELECT id FROM `{$p}threads` WHERE identity_id=%s", $id ) );
						if ( $this->db->last_error ) {
							throw new RuntimeException( 'privacy_read_failed' );
						}
						( $this->unlink )( (string) $id, array_map( 'strval', is_array( $threads ) ? $threads : array() ) );
					}
					$this->write( $this->db->prepare( "DELETE l FROM `{$p}thread_links` l INNER JOIN `{$p}threads` t ON t.id IN (l.thread_a,l.thread_b) WHERE t.identity_id=%s", $id ) );
					$this->write( $this->db->prepare( "DELETE FROM `{$p}restock` WHERE identity_id=%s", $id ) );
					$this->write( $this->db->prepare( "DELETE FROM `{$p}prefs` WHERE identity_id=%s AND customer_id=%d", $id, $customer ) );
					$this->write(
						$this->db->prepare(
							"UPDATE `{$p}links` l INNER JOIN `{$p}threads` t ON t.id=l.thread_id
							SET l.state='revoked',l.secret_cipher=NULL,l.session_key=NULL WHERE t.identity_id=%s AND l.purpose IN ('identity','wa_identity')",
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
	 * Cuántos elementos exporta la consulta base (mensajes y rutina), para ubicar el perfil y la sombra a continuación.
	 *
	 * @param int $customer Cuenta de la titular.
	 * @throws RuntimeException Si falla la lectura.
	 */
	private function base_total( int $customer ): int {
		$p     = $this->prefix;
		$total = $this->db->get_var(
			$this->db->prepare(
				"SELECT (SELECT COUNT(*) FROM `{$p}messages` m INNER JOIN `{$p}threads` t ON t.id=m.thread_id INNER JOIN `{$p}identities` i ON i.id=t.identity_id
				WHERE i.customer_id=%d AND i.verified_at <= UTC_TIMESTAMP(6) AND m.kind='text' AND m.delivery <> 'internal')
				+ (SELECT COUNT(*) FROM `{$p}prefs` r INNER JOIN `{$p}identities` i ON i.id=r.identity_id AND i.customer_id=r.customer_id
				WHERE r.customer_id=%d AND i.verified_at <= UTC_TIMESTAMP(6) AND OCTET_LENGTH(r.profile_cipher)>0)",
				$customer,
				$customer
			)
		);
		if ( $this->db->last_error || ! is_string( $total ) || ! ctype_digit( $total ) ) {
			throw new RuntimeException( 'privacy_read_failed' );
		}
		return (int) $total;
	}

	/**
	 * Perfil de piel y comparaciones del modo sombra de la titular, en un orden fijo: el perfil y luego la sombra por identidad.
	 *
	 * @param int $customer Cuenta de la titular.
	 * @return list<array{id:string,label:string,value:string}>
	 * @throws RuntimeException Si falla una lectura o un perfil no se puede descifrar: la solicitud se reintenta, no se omite.
	 */
	private function extras( int $customer ): array {
		$items = array();
		$skin  = $this->skin?->export_customer( $customer );
		if ( null !== $skin ) {
			$items[] = array(
				'id'    => 'skin-' . $customer,
				'label' => 'Perfil de piel',
				'value' => self::encode( $skin ),
			);
		}
		if ( null !== $this->shadow ) {
			$p   = $this->prefix;
			$ids = $this->db->get_col( $this->db->prepare( "SELECT id FROM `{$p}identities` WHERE customer_id=%d AND verified_at <= UTC_TIMESTAMP(6) ORDER BY id", $customer ) );
			if ( $this->db->last_error ) {
				throw new RuntimeException( 'privacy_read_failed' );
			}
			foreach ( $ids as $id ) {
				foreach ( $this->shadow->export_identity( (string) $id, self::SHADOW_LIMIT ) as $number => $row ) {
					$items[] = array(
						'id'    => 'shadow-' . $id . '-' . $number,
						'label' => 'Comparación del modo sombra',
						'value' => self::encode( $row ),
					);
				}
			}
		}
		return $items;
	}

	/**
	 * Texto JSON de un elemento exportado.
	 *
	 * @param array<string,mixed> $data Datos del elemento.
	 * @throws RuntimeException Si no se puede codificar.
	 */
	private static function encode( array $data ): string {
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			throw new RuntimeException( 'privacy_encode_failed' );
		}
		return $json;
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
