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
use BSC\Chat\Ports\ReportsUnreadable;
use BSC\Chat\Ports\SkinProfileStore;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * Conserva identificadores seudónimos, permisos y enlaces contables.
 *
 * Además de los mensajes y la rutina, la exportación y el borrado incluyen el perfil de piel (IA18, por cuenta de la
 * titular) y las comparaciones del modo sombra (IA19, por identidad). El perfil y la sombra van al final de la
 * exportación, después de lo que ya exportaba OPS02, para que una página siga siendo estable. Sin esos almacenes
 * (argumentos opcionales) el comportamiento es el de siempre.
 *
 * DAT01: con un registro de bajas (`ErasureRegister`) cada borrado se anota fuera de la base antes de borrar, la exportación se
 * bloquea mientras haya bajas sin aplicar (copia restaurada o corte a mitad) y `reapply()` las repite solo sobre lo anterior
 * a cada baja: un mensaje o una verificación posteriores se conservan.
 */
final class PrivacyStore implements PrivacyStorePort, ReportsUnreadable {
	/** Comparaciones del modo sombra que se exportan por identidad. */
	private const SHADOW_LIMIT = 1000;

	/**
	 * Prefijo de tablas de chat.
	 *
	 * @var string
	 */
	private readonly string $prefix;

	/**
	 * Registro ya resuelto. Ver register().
	 *
	 * @var ErasureRegister|null
	 */
	private ?ErasureRegister $register;

	/**
	 * Eventos ilegibles del último borrado, por identificador.
	 *
	 * @var array<string,true>
	 */
	private array $skipped = array();

	/**
	 * Recibe la conexión y las claves privadas del sitio.
	 *
	 * @param wpdb                  $db Conexión WordPress.
	 * @param UnitOfWork            $work Transacción compartida. Debe ser la misma de los almacenes siguientes.
	 * @param Encryption            $crypto Cifrado de mensajes.
	 * @param SkinProfileStore|null $skin Perfil de piel de la titular (IA18).
	 * @param ShadowStore|null      $shadow Comparaciones del modo sombra (IA19).
	 * @param Closure|null          $unlink `fn( string $identity_id, list<string> $thread_ids ): void` (OPS05): corta los vínculos de la analítica y de las campañas de esa identidad. Si lanza, el borrado completo se revierte.
	 * @param ErasureRegister|null  $register Registro de bajas. Por omisión, el configurado por el sitio.
	 * @throws InvalidArgumentException Si la conexión es ajena al sitio.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly Encryption $crypto,
		private readonly ?SkinProfileStore $skin = null,
		private readonly ?ShadowStore $shadow = null,
		private readonly ?\Closure $unlink = null,
		?ErasureRegister $register = null
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,49}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->prefix   = $db->prefix . 'bsc_chat_';
		$this->register = $register;
	}

	/**
	 * Bajas anotadas fuera de la base, o null si el sitio no las activó. Se resuelve al usarlo: una ruta mal configurada hace
	 * fallar la solicitud de privacidad a la vista, en vez de dejar al chat fuera de las herramientas.
	 */
	private function register(): ?ErasureRegister {
		return $this->register ??= ErasureRegister::configured();
	}

	/** @inheritDoc */
	public function unreadable(): int {
		return count( $this->skipped );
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
		$this->register()?->assert_applied( $this->db );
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
	 * Revoca enlaces y elimina el contenido privado bajo bloqueo. Después repite las bajas que esta base no tenga aplicadas.
	 *
	 * @inheritDoc
	 * @param string $email Correo confirmado.
	 * @param int    $limit Límite de identidades.
	 */
	public function erase( string $email, int $limit ): int {
		$this->skipped = array();
		$register      = $this->register();
		$customer      = $this->customer( $email );
		$count         = 0;
		if ( $customer ) {
			$count = $this->work->run(
				function () use ( $customer, $limit, $register ): int {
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
					$ids      = array_map( 'strval', $ids );
					$subjects = ErasureRegister::subjects( $this->db, $ids );
					// La baja se anota antes de borrar: si algo se corta, la base queda sin marca y las lecturas se bloquean.
					$ref = null !== $register && ( array() !== $ids || $this->has_account_data( $customer ) )
						? $register->append( 'completo', ErasureRegister::now( $this->db ), $customer, $subjects )
						: null;
					$this->erase_account( $customer, null );
					foreach ( $ids as $id ) {
						$this->erase_identity( $id, $customer, null );
					}
					$this->scrub_unbound( $subjects, null );
					if ( null !== $ref ) {
						ErasureRegister::mark( $this->db, $this->work, $ref );
					}
					return count( $ids );
				}
			);
		}
		$this->reapply();
		if ( $this->unreadable() > 0 ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Alerta operativa sin datos personales.
			error_log( sprintf( 'bsc-chat privacidad: %d eventos de ingreso ilegibles quedan sin revisar', $this->unreadable() ) );
		}
		return $count;
	}

	/**
	 * Repite las bajas completas anotadas que esta base no tiene (copia restaurada o corte a mitad). Repetirlo no cambia nada.
	 * Cada baja va en su propia transacción y solo toca lo anterior a su fecha.
	 *
	 * @return int Bajas aplicadas.
	 */
	public function reapply(): int {
		$register = $this->register();
		if ( null === $register ) {
			return 0;
		}
		$done = 0;
		foreach ( $register->pending( $this->db ) as $entry ) {
			if ( 'completo' !== $entry['scope'] ) {
				continue;
			}
			$this->work->run(
				function () use ( $entry ): void {
					$this->erase_account( $entry['customer'], $entry['at'] );
					foreach ( ErasureRegister::identities( $this->db, $entry['subjects'] ) as $id ) {
						$this->erase_identity( $id, $entry['customer'], $entry['at'] );
					}
					$this->scrub_unbound( $entry['subjects'], $entry['at'] );
					ErasureRegister::mark( $this->db, $this->work, $entry['ref'] );
				}
			);
			++$done;
		}
		return $done;
	}

	/**
	 * Lo que es de la titular y no de una identidad: perfil de piel, solicitudes de dirección y encargos (CON04).
	 *
	 * @param int         $customer Cuenta.
	 * @param string|null $at Al reaplicar, solo lo anterior a la baja.
	 */
	private function erase_account( int $customer, ?string $at ): void {
		if ( $customer < 1 ) {
			return;
		}
		$p = $this->prefix;
		// El perfil de piel es de la titular: se borra una vez por solicitud, aunque no queden identidades. Se une a la transacción.
		if ( null !== $this->skin ) {
			$due = null === $at || null !== $this->db->get_var( $this->db->prepare( "SELECT customer_id FROM `{$p}skin_profile` WHERE customer_id=%d AND updated_at<=%d", $customer, self::unix( $at ) ) );
			if ( null !== $at && $this->db->last_error ) {
				throw new RuntimeException( 'privacy_read_failed' );
			}
			if ( $due ) {
				$this->skin->erase_customer( $customer );
			}
		}
		$old = null === $at ? '' : ' AND created_at<=' . self::unix( $at );
		$this->write( $this->db->prepare( "DELETE FROM `{$p}address_requests` WHERE customer_id=%d", $customer ) . $old );
		$this->write( $this->db->prepare( "DELETE FROM `{$p}special_orders` WHERE customer_id=%d", $customer ) . $old );
	}

	/**
	 * Si hay algo de la titular que anotar aunque no tenga identidades verificadas.
	 *
	 * @param int $customer Cuenta.
	 * @throws RuntimeException Si falla la lectura.
	 */
	private function has_account_data( int $customer ): bool {
		$p     = $this->prefix;
		$found = $this->db->get_var(
			$this->db->prepare(
				"SELECT EXISTS (SELECT 1 FROM `{$p}address_requests` WHERE customer_id=%d) OR EXISTS (SELECT 1 FROM `{$p}special_orders` WHERE customer_id=%d)",
				$customer,
				$customer
			)
		);
		if ( $this->db->last_error ) {
			throw new RuntimeException( 'privacy_read_failed' );
		}
		return '1' === (string) $found || ( null !== $this->skin && null !== $this->skin->export_customer( $customer ) );
	}

	/**
	 * Compacta una identidad. Al reaplicar una baja (`$at`) conserva lo posterior: mensajes nuevos y una verificación nueva.
	 *
	 * @param string      $id Identidad bloqueada.
	 * @param int         $customer Cuenta de la baja.
	 * @param string|null $at Fecha de la baja que se reaplica; null en una baja nueva.
	 */
	private function erase_identity( string $id, int $customer, ?string $at ): void {
		$p     = $this->prefix;
		$since = null === $at ? array( 'verified' => false, 'active' => false ) : ErasureRegister::since( $this->db, $id, $at );
		$cut   = fn( string $column ): string => null === $at ? '' : $this->db->prepare( " AND {$column}<=%s", $at );
		if ( ! $since['active'] ) {
			$this->shadow?->erase_identity( $id );
		}
		if ( null !== $this->unlink ) {
			$threads = $this->db->get_col( $this->db->prepare( "SELECT id FROM `{$p}threads` WHERE identity_id=%s", $id ) );
			if ( $this->db->last_error ) {
				throw new RuntimeException( 'privacy_read_failed' );
			}
			( $this->unlink )( (string) $id, array_map( 'strval', is_array( $threads ) ? $threads : array() ) );
		}
		$this->erase_web( $id, $at, $since['active'] );
		$linked = null === $at ? '' : ' AND l.linked_at<=' . self::unix( $at );
		$this->write( $this->db->prepare( "DELETE l FROM `{$p}thread_links` l INNER JOIN `{$p}threads` t ON t.id IN (l.thread_a,l.thread_b) WHERE t.identity_id=%s", $id ) . $linked );
		// Reposición y rutina no tienen fecha: al reaplicar solo se borran si la persona no volvió a escribir ni a verificarse.
		if ( ! $since['active'] ) {
			$this->write( $this->db->prepare( "DELETE FROM `{$p}restock` WHERE identity_id=%s", $id ) );
			$this->write( $this->db->prepare( "DELETE FROM `{$p}prefs` WHERE identity_id=%s AND customer_id=%d", $id, $customer ) );
		}
		if ( ! $since['verified'] ) {
			$this->write(
				$this->db->prepare(
					"UPDATE `{$p}links` l INNER JOIN `{$p}threads` t ON t.id=l.thread_id
					SET l.state='revoked',l.secret_cipher=NULL,l.session_key=NULL WHERE t.identity_id=%s AND l.purpose IN ('identity','wa_identity')",
					$id
				)
			);
		}
		$this->write(
			$this->db->prepare(
				"UPDATE `{$p}jobs` j INNER JOIN `{$p}threads` t ON t.id=j.thread_id
				SET j.state='cancelled',j.lease_id=NULL,j.lease_until=NULL,j.version=j.version+1,j.last_reason='privacy_erasure'
				WHERE t.identity_id=%s AND j.state IN ('pending','leased','held')",
				$id
			) . $cut( 'j.created_at' )
		);
		$this->write( $this->db->prepare( "DELETE m FROM `{$p}messages` m INNER JOIN `{$p}threads` t ON t.id=m.thread_id WHERE t.identity_id=%s", $id ) . $cut( 'm.created_at' ) );
		$this->write( $this->db->prepare( "UPDATE `{$p}events` e INNER JOIN `{$p}threads` t ON t.id=e.thread_id SET e.payload_cipher=NULL WHERE t.identity_id=%s", $id ) . $cut( 'e.received_at' ) );
		$this->write( $this->db->prepare( "UPDATE `{$p}consents` SET evidence_cipher=NULL WHERE identity_id=%s", $id ) . $cut( 'created_at' ) );
		// La huella seudónima conserva las bajas y permite rehidratar un ingreso auténtico.
		if ( ! $since['verified'] ) {
			$profile = $since['active'] ? '' : "profile_cipher='',";
			$this->write( $this->db->prepare( "UPDATE `{$p}identities` SET {$profile}customer_id=NULL,verified_at=NULL WHERE id=%s", $id ) );
		}
	}

	/**
	 * Canal web: una pestaña antigua lee su bandeja por sesión, así que las respuestas se borran y la sesión se revoca.
	 * La sesión se reconoce por su huella con clave, sin descifrar el perfil: sirve aunque la identidad ya esté compactada.
	 *
	 * @param string      $id Identidad.
	 * @param string|null $at Fecha de la baja que se reaplica.
	 * @param bool        $active Si la persona siguió escribiendo después.
	 * @throws RuntimeException Si falla la lectura.
	 */
	private function erase_web( string $id, ?string $at, bool $active ): void {
		$p   = $this->prefix;
		$row = $this->db->get_row( $this->db->prepare( "SELECT channel,HEX(account_key) AS account,HEX(subject_key) AS subject FROM `{$p}identities` WHERE id=%s", $id ), ARRAY_A );
		if ( $this->db->last_error ) {
			throw new RuntimeException( 'privacy_read_failed' );
		}
		if ( ! is_array( $row ) || 'web' !== $row['channel'] ) {
			return;
		}
		$sids = $this->db->get_col( "SELECT sid FROM `{$p}web_sessions` UNION SELECT sid FROM `{$p}web_outbox`" );
		if ( $this->db->last_error ) {
			throw new RuntimeException( 'privacy_read_failed' );
		}
		$label = 'subject:web:' . strtolower( (string) $row['account'] );
		$old   = null === $at ? '' : ' AND created_at<=' . self::unix( $at );
		foreach ( $sids as $sid ) {
			if ( bin2hex( $this->crypto->fingerprint( (string) $sid, $label ) ) !== strtolower( (string) $row['subject'] ) ) {
				continue;
			}
			$this->write( $this->db->prepare( "DELETE FROM `{$p}web_outbox` WHERE sid=%s", $sid ) . $old );
			if ( ! $active ) {
				$this->write( $this->db->prepare( "UPDATE `{$p}web_sessions` SET revoked=1 WHERE sid=%s", $sid ) );
			}
		}
	}

	/**
	 * Eventos de ingreso que no quedaron en ninguna conversación (pendientes, acuses y ecos): su contenido cifrado lleva el
	 * remitente y el texto. Se descifran por lotes, se comparan por huella y un pendiente se cancela para que no recree nada.
	 * Uno que no se pueda descifrar o interpretar puede ser de cualquiera: no detiene el borrado, no se toca y se cuenta.
	 *
	 * @param list<array{identity:string,channel:string,account:string,subject:string}> $subjects Huellas de la baja.
	 * @param string|null                                                                 $at Al reaplicar, solo lo recibido antes.
	 * @throws RuntimeException Si falla la lectura.
	 */
	private function scrub_unbound( array $subjects, ?string $at ): void {
		if ( array() === $subjects ) {
			return;
		}
		$p     = $this->prefix;
		$old   = null === $at ? '' : $this->db->prepare( ' AND e.received_at<=%s', $at );
		$after = '';
		do {
			$rows = $this->db->get_results(
				$this->db->prepare(
					"SELECT e.id,HEX(e.dedupe_key) AS fingerprint,e.payload_cipher FROM `{$p}events` e
					INNER JOIN `{$p}jobs` j ON j.ref_id=e.id AND j.kind IN ('meta_ingest_whatsapp','meta_ingest_instagram','web_ingest')
					WHERE e.thread_id IS NULL AND e.payload_cipher IS NOT NULL AND e.id>%s",
					$after
				) . $old . ' ORDER BY e.id LIMIT 500',
				ARRAY_A
			);
			if ( ! is_array( $rows ) || $this->db->last_error ) {
				throw new RuntimeException( 'privacy_read_failed' );
			}
			foreach ( $rows as $row ) {
				$after = (string) $row['id'];
				try {
					$theirs = $this->from_subject( (string) $row['payload_cipher'], strtolower( (string) $row['fingerprint'] ), $subjects );
				} catch ( Throwable $error ) {
					$this->skipped[ $after ] = true;
					continue;
				}
				if ( ! $theirs ) {
					continue;
				}
				$this->write( $this->db->prepare( "UPDATE `{$p}events` SET payload_cipher=NULL,state=IF(state='pending','processed',state) WHERE id=%s", $after ) );
				$this->write(
					$this->db->prepare(
						"UPDATE `{$p}jobs` SET state='cancelled',lease_id=NULL,lease_until=NULL,version=version+1,last_reason='privacy_erasure' WHERE ref_id=%s AND state IN ('pending','leased','held')",
						$after
					)
				);
			}
		} while ( 500 === count( $rows ) );
	}

	/**
	 * Si un evento de ingreso es de alguna de las identidades de la baja.
	 *
	 * @param string                                                                      $cipher Contenido cifrado.
	 * @param string                                                                      $key Clave de deduplicación hexadecimal.
	 * @param list<array{identity:string,channel:string,account:string,subject:string}> $subjects Huellas.
	 * @throws Throwable Si el contenido no se puede descifrar o interpretar.
	 */
	private function from_subject( string $cipher, string $key, array $subjects ): bool {
		$data    = json_decode( $this->crypto->decrypt( $cipher, 'event:' . $key ), true, 32, JSON_THROW_ON_ERROR );
		$web     = isset( $data['sid'] );
		$channel = $web ? 'web' : (string) ( $data['channel'] ?? '' );
		$sender  = (string) ( $web ? $data['sid'] : ( $data['sender'] ?? '' ) );
		if ( '' === $channel || '' === $sender ) {
			throw new RuntimeException( 'privacy_event_unreadable' );
		}
		foreach ( $subjects as $known ) {
			if ( $known['channel'] !== $channel ) {
				continue;
			}
			if ( ! $web && bin2hex( $this->crypto->fingerprint( (string) ( $data['account'] ?? '' ), 'account:' . $channel ) ) !== $known['account'] ) {
				continue;
			}
			if ( bin2hex( $this->crypto->fingerprint( $sender, 'subject:' . $channel . ':' . $known['account'] ) ) === $known['subject'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Segundos Unix de una fecha UTC de la base.
	 *
	 * @param string $at Fecha.
	 */
	private static function unix( string $at ): int {
		return ( new \DateTimeImmutable( $at, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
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
