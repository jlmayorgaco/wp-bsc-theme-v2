<?php
/**
 * Almacén de la reserva única de contacto.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Ports\ContactReservations as ReservationsPort;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Una fila de `bsc_chat_events` (clase `contact.<canal>`) por motivo, persona y período: `dedupe_key` es único, así que no
 * hace falta tabla ni migración. Estados propios (`contact_held`, `contact_sent`, `contact_reconcile`, `contact_released`):
 * ningún procesador de eventos los toma (solo lee `pending` y `processed`). La reserva se toma con una única sentencia
 * `INSERT ... ON DUPLICATE KEY UPDATE`: InnoDB serializa a los competidores sobre la fila y solo una fila liberada cambia de
 * titular. Una reserva en conciliación no caduca. Sin datos personales: solo la clave y el identificador del titular.
 */
final class ContactReservations implements ReservationsPort {
	/** Días que se conserva una reserva cerrada antes de que la retención pueda borrarla (los períodos son semanales). */
	private const RETENTION_DAYS = 45;
	/** Días tras los que una conciliación se da por enviada, y días tras los que lo cerrado se purga. */
	private const RESOLVE_DAYS = 30;
	private const PURGE_DAYS   = 90;
	/** Días que se conserva el rastro de una resolución, y su clase y estado. */
	private const AUDIT_DAYS = 400;
	private const AUDIT_KIND = 'contact.resolved';
	private const ST_AUDIT   = 'contact_audit';
	/** Estados de la fila. */
	private const ST_HELD      = 'contact_held';
	private const ST_SENT      = 'contact_sent';
	private const ST_RECONCILE = 'contact_reconcile';
	private const ST_RELEASED  = 'contact_released';

	/**
	 * Tabla de eventos.
	 *
	 * @var string
	 */
	private readonly string $events;

	/**
	 * Inyecta la base de datos.
	 *
	 * @param wpdb $db Base de datos de WordPress.
	 */
	public function __construct( private readonly wpdb $db ) {
		$this->events = $db->prefix . 'bsc_chat_events';
	}

	/**
	 * Intenta tomar la reserva.
	 *
	 * @param string $key Clave de 64 caracteres hexadecimales.
	 * @param string $channel Canal que la pide.
	 * @param string $token Identificador de quien la pide.
	 * @param string $person Clave de persona de 64 caracteres hexadecimales.
	 * @return string `won`, `held`, `sent` o `reconcile`.
	 * @throws RuntimeException Si la clave, el canal o el titular no son válidos, o la base falla: el llamador no debe contactar.
	 */
	public function claim( string $key, string $channel, string $token, string $person ): string {
		self::assert_key( $key );
		self::assert_key( $person );
		self::assert_channel( $channel );
		self::assert_token( $token );
		$kind = 'contact.' . $channel;
		$done = $this->db->query(
			$this->db->prepare(
				"INSERT INTO `{$this->events}` (id,dedupe_key,kind,thread_id,body_digest,result_ref,state,received_at,occurred_at,expires_at) VALUES (%s,UNHEX(%s),%s,NULL,UNHEX(%s),%s,%s,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL %d DAY)) ON DUPLICATE KEY UPDATE kind=IF(state=%s,VALUES(kind),kind),body_digest=IF(state=%s,VALUES(body_digest),body_digest),result_ref=IF(state=%s,VALUES(result_ref),result_ref),occurred_at=IF(state=%s,VALUES(occurred_at),occurred_at),expires_at=IF(state=%s,VALUES(expires_at),expires_at),state=IF(state=%s,VALUES(state),state)",
				self::uuid(),
				$key,
				$kind,
				$person,
				$token,
				self::ST_HELD,
				self::RETENTION_DAYS,
				self::ST_RELEASED,
				self::ST_RELEASED,
				self::ST_RELEASED,
				self::ST_RELEASED,
				self::ST_RELEASED,
				self::ST_RELEASED
			)
		);
		if ( false === $done ) {
			throw new RuntimeException( 'contact_reservation_failed' );
		}
		$row = $this->db->get_row( $this->db->prepare( "SELECT state,result_ref FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) AND LEFT(kind,8)='contact.'", $key ) );
		if ( null === $row ) {
			throw new RuntimeException( 'contact_reservation_missing' );
		}
		return match ( (string) $row['state'] ) {
			self::ST_HELD      => $token === (string) $row['result_ref'] ? self::WON : self::HELD,
			self::ST_SENT      => self::SENT,
			self::ST_RECONCILE => self::RECONCILE,
			default            => throw new RuntimeException( 'contact_reservation_state' ),
		};
	}

	/**
	 * Indica si la persona o un alias suyo tiene otra reserva comercial reciente.
	 *
	 * @param string[] $persons Claves de persona de 64 caracteres hexadecimales.
	 * @param string   $except_key Clave de la reserva propia.
	 * @param int      $days Días móviles.
	 * @return bool
	 * @throws RuntimeException Si los datos no son válidos o la base falla: el llamador no debe contactar.
	 */
	public function recent( array $persons, string $except_key, int $days ): bool {
		self::assert_key( $except_key );
		if ( array() === $persons || count( $persons ) > 8 || $days < 1 || $days > 31 ) {
			throw new RuntimeException( 'invalid_contact_window' );
		}
		$marks = array();
		foreach ( $persons as $person ) {
			self::assert_key( (string) $person );
			$marks[] = 'UNHEX(%s)';
		}
		$sql = $this->db->prepare(
			"SELECT 1 FROM `{$this->events}` WHERE LEFT(kind,8)='contact.' AND state IN (%s,%s,%s) AND body_digest IN (" . implode( ',', $marks ) . ') AND dedupe_key<>UNHEX(%s) AND occurred_at >= DATE_SUB(UTC_TIMESTAMP(6),INTERVAL %d DAY) LIMIT 1',
			self::ST_HELD,
			self::ST_SENT,
			self::ST_RECONCILE,
			...array_merge( array_values( $persons ), array( $except_key, $days ) )
		);
		$row = $this->db->get_row( $sql );
		if ( '' !== (string) $this->db->last_error ) {
			throw new RuntimeException( 'contact_reservation_failed' );
		}
		return null !== $row;
	}

	/**
	 * Cierra la reserva si todavía es de ese titular.
	 *
	 * @param string $key Clave.
	 * @param string $token Titular.
	 * @param string $state `sent`, `released` o `reconcile`.
	 * @return bool Verdadero si cambió una fila.
	 * @throws InvalidArgumentException Si algún dato no es válido.
	 */
	public function settle( string $key, string $token, string $state ): bool {
		self::assert_key( $key );
		self::assert_token( $token );
		$target = match ( $state ) {
			'sent'      => self::ST_SENT,
			'released'  => self::ST_RELEASED,
			'reconcile' => self::ST_RECONCILE,
			default     => throw new InvalidArgumentException( 'invalid_contact_state' ),
		};
		// Una conciliación no caduca: la retención no puede liberar el motivo mientras no se resuelva.
		$expires = self::ST_RECONCILE === $target ? 'NULL' : 'expires_at';
		$done    = $this->db->query(
			$this->db->prepare(
				"UPDATE `{$this->events}` SET state=%s,occurred_at=UTC_TIMESTAMP(6),expires_at={$expires} WHERE dedupe_key=UNHEX(%s) AND LEFT(kind,8)='contact.' AND result_ref=%s AND state=%s",
				$target,
				$key,
				$token,
				self::ST_HELD
			)
		);
		return is_int( $done ) && $done > 0;
	}

	/**
	 * Pasa a conciliación las reservas abiertas hace más de `$seconds`.
	 *
	 * @param int $seconds Antigüedad mínima.
	 * @return int Reservas abiertas que pasaron a conciliación.
	 */
	public function expire_stale( int $seconds ): int {
		$done  = $this->db->query(
			$this->db->prepare(
				"UPDATE `{$this->events}` SET state=%s,expires_at=NULL WHERE LEFT(kind,8)='contact.' AND state=%s AND occurred_at < DATE_SUB(UTC_TIMESTAMP(6),INTERVAL %d SECOND)",
				self::ST_RECONCILE,
				self::ST_HELD,
				$seconds
			)
		);
		$count = is_int( $done ) ? $done : 0;

		// Una conciliación de más de 30 días se da por enviada (cuenta como contacto, lo conservador) y deja una fila de rastro.
		$old = $this->db->prepare( "FROM `{$this->events}` WHERE LEFT(kind,8)='contact.' AND kind<>%s AND state=%s AND occurred_at < DATE_SUB(UTC_TIMESTAMP(6),INTERVAL %d DAY)", self::AUDIT_KIND, self::ST_RECONCILE, self::RESOLVE_DAYS );
		$this->db->query(
			$this->db->prepare(
				"INSERT IGNORE INTO `{$this->events}` (id,dedupe_key,kind,thread_id,body_digest,state,received_at,occurred_at,expires_at) SELECT UUID(),UNHEX(SHA2(CONCAT('resolved|',HEX(dedupe_key)),256)),%s,NULL,body_digest,%s,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL %d DAY) {$old}",
				self::AUDIT_KIND,
				self::ST_AUDIT,
				self::AUDIT_DAYS
			)
		);
		$this->db->query( $this->db->prepare( "UPDATE `{$this->events}` SET state=%s,expires_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL %d DAY) WHERE LEFT(kind,8)='contact.' AND kind<>%s AND state=%s AND occurred_at < DATE_SUB(UTC_TIMESTAMP(6),INTERVAL %d DAY)", self::ST_SENT, self::RETENTION_DAYS, self::AUDIT_KIND, self::ST_RECONCILE, self::RESOLVE_DAYS ) );

		// Purga por lotes de lo cerrado hace más de 90 días. El rastro de las resoluciones sigue su propia retención.
		$this->db->query( $this->db->prepare( "DELETE FROM `{$this->events}` WHERE LEFT(kind,8)='contact.' AND kind<>%s AND state IN (%s,%s) AND occurred_at < DATE_SUB(UTC_TIMESTAMP(6),INTERVAL %d DAY) LIMIT 500", self::AUDIT_KIND, self::ST_RELEASED, self::ST_SENT, self::PURGE_DAYS ) );

		return $count;
	}

	/**
	 * Valida la clave.
	 *
	 * @param string $key Clave.
	 * @throws InvalidArgumentException Si no es hexadecimal de 64.
	 */
	private static function assert_key( string $key ): void {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/D', $key ) ) {
			throw new InvalidArgumentException( 'invalid_contact_key' );
		}
	}

	/**
	 * Valida el canal.
	 *
	 * @param string $channel Canal.
	 * @throws InvalidArgumentException Si no es una palabra corta.
	 */
	private static function assert_channel( string $channel ): void {
		if ( 1 !== preg_match( '/^[a-z]{3,12}$/D', $channel ) ) {
			throw new InvalidArgumentException( 'invalid_contact_channel' );
		}
	}

	/**
	 * Valida el titular.
	 *
	 * @param string $token Titular.
	 * @throws InvalidArgumentException Si no es un identificador de 36.
	 */
	private static function assert_token( string $token ): void {
		if ( 1 !== preg_match( '/^[0-9a-f-]{36}$/D', $token ) ) {
			throw new InvalidArgumentException( 'invalid_contact_token' );
		}
	}

	/** Identificador de 36 caracteres. */
	private static function uuid(): string {
		$h = bin2hex( random_bytes( 16 ) );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}
}
