<?php
/**
 * Reserva única de contacto comercial entre correo y chat.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\ContactReservations;
use InvalidArgumentException;
use Throwable;

/**
 * Una reserva por motivo, persona y período, compartida por todos los canales. Quien la gana puede contactar; quien no, cede.
 * Antes de reservar y otra vez después, la evidencia se lee del servidor (baja, compra, incidencia, permiso efectivo): ante
 * cualquier duda o fallo de lectura el contacto comercial se bloquea. Una baja que llega entre la lectura y la reserva libera
 * lo reservado. El resultado del envío cierra la reserva: `sent` la consume, `released` (fallo inequívoco antes de salir) la
 * devuelve y `reconcile` (resultado ambiguo o excepción tras enviar) la retiene hasta conciliarla. Nunca decide el modelo.
 *
 * La referencia (`motivo:persona:período`) la construye el tema, que no conoce el módulo. La persona es una clave seudónima
 * (HMAC del correo), nunca el correo.
 */
final class ReserveContact {
	/** La reserva es de quien la pidió: puede contactar. */
	public const RESERVED = 'reserved';
	/** Otro canal tiene la reserva abierta. */
	public const TAKEN = 'taken';
	/** Otro canal ya contactó en este período. */
	public const ALREADY_SENT = 'already_sent';
	/** Un envío anterior quedó incierto: no se reenvía hasta conciliar. */
	public const RECONCILE = 'reconcile';
	/** Baja vigente. */
	public const WITHDRAWN = 'withdrawn';
	/** Compra posterior: el trabajo se cancela. */
	public const PURCHASED = 'purchased';
	/** Incidencia abierta: promociones suspendidas. */
	public const ISSUE_OPEN = 'issue_open';
	/** Sin autorización efectiva comprobada. Los fallos técnicos son `ERROR`, no esto. */
	public const NO_AUTHORIZATION = 'no_authorization';
	/** Fallo técnico (lectura, reserva, evidencia incompleta u origen ausente): temporal, nunca una baja ni una falta de permiso. */
	public const ERROR = 'error';
	/** Otra promoción de la misma persona en los últimos 7 días móviles, de cualquier motivo y canal. */
	public const WEEKLY_LIMIT = 'weekly_limit';
	/** Referencia o canal mal formados. */
	public const INVALID = 'invalid';
	/** Recompra o reactivación mientras la persona tiene una recuperación abierta en la tienda o el chat (SEG01). */
	public const RECOVERY_OPEN = 'recovery_open';

	/** Evidencia opcional del registro compartido de recuperaciones (SEG01): ausente, no cambia nada. */
	private const OPTIONAL_FACTS = array( 'object_sent', 'object_busy', 'recovery_open' );

	/** Motivos comerciales que reservan contacto. */
	private const PURPOSES = array( 'cart', 'repurchase', 'inactive' );
	/** Días móviles del límite de una promoción por persona (AUTOMATIZACIONES). */
	private const WINDOW_DAYS = 7;

	/**
	 * Tokens de las reservas ganadas por este proceso, por referencia y canal.
	 *
	 * @var array<string,string>
	 */
	private array $held = array();

	/**
	 * Inyecta el almacén y la lectura de evidencia.
	 *
	 * @param ContactReservations $reservations Almacén de reservas.
	 * @param ContactFacts        $facts Evidencia vigente.
	 */
	public function __construct( private readonly ContactReservations $reservations, private readonly ContactFacts $facts ) {}

	/**
	 * Descompone una referencia `motivo:persona:período`.
	 *
	 * @param string $ref Referencia.
	 * @return array{purpose:string,person:string,period:string}|null Nulo si está mal formada.
	 */
	public static function parse( string $ref ): ?array {
		if ( 1 !== preg_match( '/^([a-z]{3,12}):([0-9a-f]{64}):(\d{4}-W(?:0[1-9]|[1-4]\d|5[0-3]))$/D', $ref, $m ) || ! in_array( $m[1], self::PURPOSES, true ) ) {
			return null;
		}
		return array(
			'purpose' => $m[1],
			'person'  => $m[2],
			'period'  => $m[3],
		);
	}

	/**
	 * Clave de la reserva: depende solo del motivo, la persona y el período, nunca del canal.
	 *
	 * @param string $ref Referencia válida.
	 * @return string 64 caracteres hexadecimales.
	 * @throws InvalidArgumentException Si la referencia no es válida.
	 */
	public static function key( string $ref ): string {
		$parts = self::parse( $ref );
		if ( null === $parts ) {
			throw new InvalidArgumentException( 'invalid_contact_ref' );
		}
		return hash( 'sha256', $parts['purpose'] . '|' . $parts['person'] . '|' . $parts['period'] );
	}

	/**
	 * Intenta reservar el contacto para un canal. Verifica, reserva y vuelve a verificar.
	 *
	 * La segunda comprobación, con la reserva tomada, repite la evidencia y además niega si la persona (o un alias suyo)
	 * ya tiene otra reserva comercial abierta, enviada o en conciliación en los últimos 7 días móviles, de cualquier motivo y
	 * canal. Dos motivos simultáneos de una misma persona pueden negarse entre sí: se pierde un intento, nunca se duplica.
	 *
	 * @param string              $ref Referencia `motivo:persona:período`.
	 * @param string              $channel Canal que quiere contactar (`email`, `whatsapp`...).
	 * @param array<string,mixed> $subject `email`, `user_id`, `origin_at` (obligatorio, UTC), `origin_order_id` y `aliases`.
	 * @return string Una de las constantes de resultado. Solo `RESERVED` autoriza a contactar.
	 */
	public function reserve( string $ref, string $channel, array $subject = array() ): string {
		$parts = self::parse( $ref );
		if ( null === $parts || 1 !== preg_match( '/^[a-z]{3,12}$/D', $channel ) ) {
			return self::INVALID;
		}
		$slot    = $ref . '|' . $channel;
		$subject = self::subject( $parts['person'], $subject );
		if ( null === $subject ) {
			return self::ERROR; // Sin origen o con alias dudosos no se puede juzgar la compra posterior.
		}
		$blocked = $this->blocker( $parts, $channel, $subject );
		if ( null !== $blocked ) {
			$this->drop( $slot, $ref, 'released' );
			return $blocked;
		}
		if ( isset( $this->held[ $slot ] ) ) {
			return self::RESERVED; // Idempotente dentro del mismo proceso y canal.
		}
		$token = self::token();
		$key   = self::key( $ref );
		try {
			$claim = $this->reservations->claim( $key, $channel, $token, $parts['person'] );
		} catch ( Throwable ) {
			return self::ERROR; // Sin poder reservar no se contacta.
		}
		if ( ContactReservations::WON !== $claim ) {
			return match ( $claim ) {
				ContactReservations::SENT      => self::ALREADY_SENT,
				ContactReservations::RECONCILE => self::RECONCILE,
				default                        => self::TAKEN,
			};
		}
		$this->held[ $slot ] = $token;
		// Segunda revisión con la reserva en la mano: una baja, compra o incidencia que llegó en medio gana la carrera.
		$blocked = $this->blocker( $parts, $channel, $subject );
		if ( null === $blocked ) {
			try {
				$blocked = $this->reservations->recent( $subject['aliases'], $key, self::WINDOW_DAYS ) ? self::WEEKLY_LIMIT : null;
			} catch ( Throwable ) {
				$blocked = self::ERROR;
			}
		}
		if ( null !== $blocked ) {
			$this->drop( $slot, $ref, 'released' );
			return $blocked;
		}
		return self::RESERVED;
	}

	/**
	 * Cierra la reserva con el resultado del envío.
	 *
	 * @param string $ref Referencia.
	 * @param string $channel Canal.
	 * @param string $outcome `sent`, `failed` (no salió), `aborted` (se abandonó antes de enviar) o `ambiguous` (pudo haber salido).
	 * @return string `sent`, `released`, `reconcile` o `not_held` si este proceso no tiene la reserva.
	 */
	public function finish( string $ref, string $channel, string $outcome ): string {
		$state = match ( $outcome ) {
			'sent'                => 'sent',
			'failed', 'aborted', 'released' => 'released',
			default               => 'reconcile', // Cualquier cosa distinta de un éxito o un fallo claro se concilia.
		};
		$slot = $ref . '|' . $channel;
		if ( ! isset( $this->held[ $slot ] ) ) {
			return 'not_held';
		}
		try {
			$ok = $this->reservations->settle( self::key( $ref ), $this->held[ $slot ], $state );
		} catch ( Throwable ) {
			return 'reconcile'; // La base falló al cerrar: la reserva queda abierta y el barrido la concilia.
		}
		unset( $this->held[ $slot ] );
		return $ok ? $state : 'not_held';
	}

	/**
	 * Pasa a conciliación las reservas que nadie cerró (proceso caído tras reservar).
	 *
	 * @param int $seconds Antigüedad mínima, de 60 a 86400.
	 * @return int Reservas cambiadas.
	 * @throws InvalidArgumentException Si el límite es inválido.
	 */
	public function reconcile_stale( int $seconds = 900 ): int {
		if ( $seconds < 60 || $seconds > 86400 ) {
			throw new InvalidArgumentException( 'invalid_stale_seconds' );
		}
		return $this->reservations->expire_stale( $seconds );
	}

	/**
	 * Motivo de bloqueo según la evidencia vigente, o nulo si puede contactar. Una lectura fallida o dudosa bloquea.
	 *
	 * @param array{purpose:string,person:string,period:string} $parts Referencia.
	 * @param string                                            $channel Canal.
	 * @param array<string,mixed>                               $subject Sujeto normalizado.
	 */
	private function blocker( array $parts, string $channel, array $subject ): ?string {
		try {
			$facts = $this->facts->facts( $parts['purpose'], $parts['person'], $channel, $subject );
		} catch ( Throwable ) {
			return self::ERROR;
		}
		foreach ( array( 'authorized', 'withdrawn', 'purchased', 'issue_open' ) as $key ) {
			if ( ! isset( $facts[ $key ] ) || ! is_bool( $facts[ $key ] ) ) {
				return self::ERROR;
			}
		}
		foreach ( self::OPTIONAL_FACTS as $key ) {
			if ( array_key_exists( $key, $facts ) && ! is_bool( $facts[ $key ] ) ) {
				return self::ERROR;
			}
		}
		return match ( true ) {
			true === $facts['withdrawn']  => self::WITHDRAWN,
			true === $facts['purchased']  => self::PURCHASED,
			true === $facts['issue_open'] => self::ISSUE_OPEN,
			true !== $facts['authorized'] => self::NO_AUTHORIZATION,
			// El mismo pedido ya se recuperó (o se está recuperando) por otro canal: nunca dos avisos por el mismo objeto.
			true === ( $facts['object_sent'] ?? false ) => self::ALREADY_SENT,
			true === ( $facts['object_busy'] ?? false ) => self::TAKEN,
			true === ( $facts['recovery_open'] ?? false ) => self::RECOVERY_OPEN,
			default                       => null,
		};
	}

	/**
	 * Devuelve la reserva propia si la había tomado este proceso.
	 *
	 * @param string $slot Referencia y canal.
	 * @param string $ref Referencia.
	 * @param string $state Estado de cierre.
	 */
	private function drop( string $slot, string $ref, string $state ): void {
		if ( isset( $this->held[ $slot ] ) ) {
			try {
				$this->reservations->settle( self::key( $ref ), $this->held[ $slot ], $state );
			} catch ( Throwable ) {
				unset( $state ); // Queda abierta: el barrido la concilia en lugar de liberarla a ciegas.
			}
			unset( $this->held[ $slot ] );
		}
	}

	/**
	 * Normaliza el sujeto. Nulo si falta el instante de origen o si un alias no es una clave válida.
	 *
	 * @param string              $person Persona de la referencia.
	 * @param array<string,mixed> $subject Sujeto recibido.
	 * @return array{email:string,user_id:int,origin_at:int,origin_order_id:int,aliases:list<string>}|null
	 */
	private static function subject( string $person, array $subject ): ?array {
		$origin  = $subject['origin_at'] ?? null;
		$aliases = $subject['aliases'] ?? array( $person );
		if ( ! is_int( $origin ) || $origin < 1 || ! is_array( $aliases ) || count( $aliases ) > 4 ) {
			return null;
		}
		$aliases[] = $person;
		foreach ( $aliases as $alias ) {
			if ( ! is_string( $alias ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $alias ) ) {
				return null;
			}
		}
		return array(
			'email'           => is_string( $subject['email'] ?? null ) ? strtolower( trim( $subject['email'] ) ) : '',
			'user_id'         => is_int( $subject['user_id'] ?? null ) ? max( 0, $subject['user_id'] ) : 0,
			'origin_at'       => $origin,
			'origin_order_id' => is_int( $subject['origin_order_id'] ?? null ) ? max( 0, $subject['origin_order_id'] ) : 0,
			'aliases'         => array_values( array_unique( $aliases ) ),
		);
	}

	/** Identificador de 36 caracteres para el titular. */
	private static function token(): string {
		$h = bin2hex( random_bytes( 16 ) );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}
}
