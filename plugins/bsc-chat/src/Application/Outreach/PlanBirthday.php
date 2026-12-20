<?php
/**
 * Cumpleaños y cupón anual.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\ContactReservations;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Lo único que este caso de uso decide es CUÁNDO y A QUIÉN se le muestra el cupón de cumpleaños que ya emitió la tienda. No
 * crea cupones, no conoce el porcentaje ni la vigencia (los lee del cupón real) y no escribe nada en WooCommerce. El día y el mes
 * los da la persona de forma voluntaria; el año de nacimiento no se pide ni se guarda.
 *
 * Reglas del dominio (puras, sin base de datos): día local en Bogotá, 29 de febrero con una regla explícita de negocio, y el
 * cupón solo sirve si existe, es de este año, es de esa persona, no se usó y no venció.
 *
 * Contrato del libro (`$ledger`), un arreglo de funciones con estos nombres:
 *  - `birthday( int $user ): array{state:string,month:int,day:int}`; `state` es `none`, `valid` o `invalid`.
 *  - `subject( int $user ): ?array{email:string,person:string,aliases:list<string>}`; `person` y alias son claves de 64 hex.
 *  - `benefit( int $user ): array{email_year:string,chat_year:string,coupon:?array<string,mixed>}`; el cupón trae `code`,
 *    `year`, `source`, `email`, `user`, `expires_at` (UTC o nulo), `limit` y `used`. Lanza si no puede leer la tienda.
 *  - `save_birthday( int $user, int $month, int $day ): bool`; verdadero solo si el valor guardado se vuelve a leer igual.
 *  - `mark_chat( int $user, int $year ): bool`; marca anual propia del chat, distinta de la del correo.
 *  - `owner( string $thread ): ?int`; la cuenta verificada del hilo (nunca lo que la persona escriba).
 *
 * Antes de salir se vuelve a comprobar todo (día, cupón, marcas, permiso, baja, compra, incidencia y la reserva compartida con el
 * correo), y otra vez con la reserva en la mano. Ante cualquier duda no sale nada. Un tercero nunca recibe el código: toda
 * respuesta con código exige que el hilo pertenezca a la cuenta del cupón.
 */
final class PlanBirthday {
	/** 29 de febrero en año no bisiesto: se celebra el 28 de febrero. */
	public const FEB29_ON_FEB28 = 'feb28';
	/** 29 de febrero en año no bisiesto: se celebra el 1 de marzo. */
	public const FEB29_ON_MAR1 = 'mar1';

	private const ZONE     = 'America/Bogota';
	private const CHANNEL  = 'whatsapp';
	private const WINDOW   = 7;
	private const REQUIRED = array( 'birthday', 'subject', 'benefit', 'save_birthday', 'mark_chat', 'owner' );
	private const MONTHS   = array( 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre' );

	/**
	 * Reservas ganadas por este proceso, por clave.
	 *
	 * @var array<string,string>
	 */
	private array $held = array();

	/**
	 * Inyecta las dependencias.
	 *
	 * @param array<string,Closure> $ledger Libro de la persona, del cupón y del hilo (contrato en el docblock de la clase).
	 * @param ContactReservations   $reservations Reserva compartida entre canales y límite de 7 días.
	 * @param ContactFacts          $facts Permiso, baja, compra e incidencia, leídos por el servidor.
	 * @param ReplyComposer         $copy Textos de `messages/es_CO/birthday.md`.
	 * @param Clock                 $clock Reloj.
	 * @param string                $feb29_rule `feb28` o `mar1`. Sin valor por defecto: es una decisión de negocio.
	 * @throws InvalidArgumentException Si el libro está incompleto o la regla no es válida.
	 */
	public function __construct(
		private readonly array $ledger,
		private readonly ContactReservations $reservations,
		private readonly ContactFacts $facts,
		private readonly ReplyComposer $copy,
		private readonly Clock $clock,
		private readonly string $feb29_rule
	) {
		foreach ( self::REQUIRED as $name ) {
			if ( ! ( $ledger[ $name ] ?? null ) instanceof Closure ) {
				throw new InvalidArgumentException( 'incomplete_ledger' );
			}
		}
		if ( ! in_array( $feb29_rule, array( self::FEB29_ON_FEB28, self::FEB29_ON_MAR1 ), true ) ) {
			throw new InvalidArgumentException( 'invalid_feb29_rule' );
		}
	}

	/**
	 * Lee día y mes de un texto libre: «15/03», «15-03» o «15 de marzo». Con año, con día imposible o ambiguo devuelve nulo.
	 *
	 * @param string $text Lo que escribió la persona.
	 * @return array{month:int,day:int}|null
	 */
	public static function parse_month_day( string $text ): ?array {
		$text = mb_strtolower( trim( $text ), 'UTF-8' );
		if ( '' === $text || mb_strlen( $text, 'UTF-8' ) > 40 ) {
			return null;
		}
		$text = (string) preg_replace( '/[.!¡,]+$/u', '', $text );
		$day  = 0;
		$mon  = 0;
		if ( 1 === preg_match( '/^(\d{1,2})\s*[\/\-]\s*(\d{1,2})$/D', $text, $m ) ) {
			$day = (int) $m[1];
			$mon = (int) $m[2];
		} elseif ( 1 === preg_match( '/^(?:el\s+)?(\d{1,2})\s+de\s+([a-z]+)$/Du', $text, $m ) ) {
			$day = (int) $m[1];
			$at  = array_search( $m[2], self::MONTHS, true );
			$mon = false === $at ? 0 : $at + 1;
		}
		// El año 1904 es bisiesto: acepta el 29 de febrero y rechaza el 30 de febrero o el 31 de abril.
		return ( $mon >= 1 && $mon <= 12 && $day >= 1 && checkdate( $mon, $day, 1904 ) ) ? array(
			'month' => $mon,
			'day'   => $day,
		) : null;
	}

	/**
	 * Indica si hoy (día local) es el cumpleaños, aplicando la regla del 29 de febrero.
	 *
	 * @param int               $month Mes del cumpleaños.
	 * @param int               $day Día del cumpleaños.
	 * @param DateTimeImmutable $local Instante en hora local.
	 * @param string            $rule `feb28` o `mar1`.
	 */
	public static function falls_on( int $month, int $day, DateTimeImmutable $local, string $rule ): bool {
		$year = (int) $local->format( 'Y' );
		$m    = (int) $local->format( 'n' );
		$d    = (int) $local->format( 'j' );
		if ( 2 === $month && 29 === $day && ! checkdate( 2, 29, $year ) ) {
			return self::FEB29_ON_MAR1 === $rule ? ( 3 === $m && 1 === $d ) : ( 2 === $m && 28 === $d );
		}
		return $month === $m && $day === $d;
	}

	/**
	 * Pregunta por el día y el mes, solo si faltan y solo al dueño verificado del hilo.
	 *
	 * @param int    $user Cuenta.
	 * @param string $thread Hilo.
	 * @return array<string,mixed> `status` `ask`, `has_date` o `skip`/`error`.
	 */
	public function ask( int $user, string $thread ): array {
		$guard = $this->guard( $user, $thread );
		if ( null !== $guard ) {
			return $guard;
		}
		try {
			$state = $this->birthday( $user )['state'];
		} catch ( Throwable ) {
			return self::error( 'read_failed' );
		}
		if ( 'none' !== $state ) {
			return array(
				'status' => 'has_date',
				'text'   => '',
			);
		}
		return $this->say( 'ask', 'ask_date' );
	}

	/**
	 * Guarda día y mes que la persona dio por voluntad propia. Nunca pisa una fecha existente ni guarda año.
	 *
	 * @param int    $user Cuenta.
	 * @param string $thread Hilo.
	 * @param string $text Lo que escribió la persona.
	 * @param bool   $wants_to_join Verdadero solo si la persona dijo que quiere participar.
	 * @return array<string,mixed> `saved`, `exists`, `unclear`, `not_opted_in` o `skip`/`error`.
	 */
	public function learn( int $user, string $thread, string $text, bool $wants_to_join ): array {
		$guard = $this->guard( $user, $thread );
		if ( null !== $guard ) {
			return $guard;
		}
		if ( true !== $wants_to_join ) {
			return array(
				'status' => 'not_opted_in',
				'text'   => '',
			);
		}
		try {
			$current = $this->birthday( $user );
		} catch ( Throwable ) {
			return self::error( 'read_failed' );
		}
		if ( 'none' !== $current['state'] ) {
			return array(
				'status' => 'exists',
				'text'   => '',
			); // Cambiar una fecha ya registrada es de la cuenta, no del chat.
		}
		$parsed = self::parse_month_day( $text );
		if ( null === $parsed ) {
			return $this->say( 'unclear', 'unclear' );
		}
		try {
			$saved = true === $this->ledger['save_birthday']( $user, $parsed['month'], $parsed['day'] );
		} catch ( Throwable ) {
			$saved = false;
		}
		if ( ! $saved ) {
			return self::error( 'save_failed' );
		}
		return $this->say( 'saved', 'saved', array( 'date' => $parsed['day'] . ' de ' . self::MONTHS[ $parsed['month'] - 1 ] ) );
	}

	/**
	 * Responde a «¿tengo cupón de cumpleaños?». Solo al dueño verificado; el código solo sale si el cupón es de esa cuenta,
	 * es de este año, no se usó y no venció, y la persona no tiene baja ni incidencia abierta. No reserva ni cuenta como promoción.
	 *
	 * @param int    $user Cuenta.
	 * @param string $thread Hilo.
	 * @return array<string,mixed>
	 */
	public function benefit( int $user, string $thread ): array {
		$guard = $this->guard( $user, $thread );
		if ( null !== $guard ) {
			return $guard;
		}
		$now = $this->clock->now();
		try {
			$subject = $this->subject( $user, $now );
			if ( null === $subject ) {
				return self::error( 'no_subject' );
			}
			$blocked = $this->blocker( $subject, false );
			if ( null !== $blocked ) {
				return $blocked;
			}
			$check = $this->check_coupon( $user, $subject, $now, false );
		} catch ( Throwable ) {
			return self::error( 'read_failed' );
		}
		if ( 'ok' === $check['reason'] ) {
			return $this->say( 'benefit', 'benefit', $this->vars( $check, $now ) ) + array( 'expires_at' => $check['expires_at'] );
		}
		return match ( $check['reason'] ) {
			'coupon_used'    => $this->say( 'used', 'used' ),
			'coupon_expired' => $this->say( 'expired', 'expired' ),
			default          => $this->say( 'none', 'none' ),
		};
	}

	/**
	 * Decide si hoy se le escribe el saludo con el cupón. Verifica, reserva y vuelve a verificar con la reserva tomada.
	 *
	 * @param int    $user Cuenta.
	 * @param string $thread Hilo.
	 * @param string $channel Canal. Solo `whatsapp`: Instagram no ofrece recetas comerciales.
	 * @return array<string,mixed> `status` `send` (con `text`, `key`, `channel`, `user`, `year`), `skip`, `blocked` o `error`.
	 */
	public function before_send( int $user, string $thread, string $channel = self::CHANNEL ): array {
		$guard = $this->guard( $user, $thread );
		if ( null !== $guard ) {
			return $guard;
		}
		if ( self::CHANNEL !== $channel ) {
			return self::skip( 'channel_blocked' );
		}
		$now   = $this->clock->now();
		$local = $now->setTimezone( new DateTimeZone( self::ZONE ) );
		$year  = (int) $local->format( 'Y' );
		try {
			$subject = $this->subject( $user, $now );
			if ( null === $subject ) {
				return self::error( 'no_subject' );
			}
			$birthday = $this->birthday( $user );
			if ( 'valid' !== $birthday['state'] ) {
				return self::skip( 'no_birthday' );
			}
			if ( ! self::falls_on( $birthday['month'], $birthday['day'], $local, $this->feb29_rule ) ) {
				return self::skip( 'not_today' );
			}
			$check = $this->check_coupon( $user, $subject, $now, true );
			if ( 'ok' !== $check['reason'] ) {
				return self::skip( $check['reason'] );
			}
			$blocked = $this->blocker( $subject, true );
			if ( null !== $blocked ) {
				return $blocked;
			}
		} catch ( Throwable ) {
			return self::error( 'read_failed' );
		}
		$key = hash( 'sha256', 'birthday|' . $subject['person'] . '|' . $year );
		if ( isset( $this->held[ $key ] ) ) {
			return self::skip( 'in_progress' );
		}
		$token = self::token();
		try {
			$claim = $this->reservations->claim( $key, $channel, $token, $subject['person'] );
		} catch ( Throwable ) {
			return self::error( 'reserve_failed' );
		}
		if ( ContactReservations::WON !== $claim ) {
			return self::skip(
				match ( $claim ) {
					ContactReservations::SENT      => 'already_sent',
					ContactReservations::RECONCILE => 'reconcile',
					default                        => 'contact_busy',
				}
			);
		}
		$this->held[ $key ] = $token;
		// Segunda revisión con la reserva en la mano: lo que llegó en medio (compra, cupón usado, baja, correo) gana.
		try {
			$again = array(
				'reason'     => 'none',
				'code'       => '',
				'expires_at' => 0,
			);
			$stop  = $this->blocker( $subject, true );
			// El cupón y el reloj se leen de último: es lo más cercano al envío.
			if ( null === $stop ) {
				$now   = $this->clock->now();
				$local = $now->setTimezone( new DateTimeZone( self::ZONE ) );
				$again = $this->check_coupon( $user, $subject, $now, true );
				if ( 'ok' !== $again['reason'] ) {
					$stop = self::skip( $again['reason'] );
				} elseif ( ! self::falls_on( $birthday['month'], $birthday['day'], $local, $this->feb29_rule ) ) {
					$stop = self::skip( 'not_today' );
				} elseif ( $this->reservations->recent( $subject['aliases'], $key, self::WINDOW ) ) {
					$stop = self::skip( 'weekly_limit' );
				}
			}
		} catch ( Throwable ) {
			$stop = self::error( 'read_failed' );
		}
		if ( null !== $stop ) {
			$this->release( $key, 'released' );
			return $stop;
		}
		$reply = $this->say( 'greeting', 'greeting', $this->vars( $again, $now ) );
		if ( 'error' === $reply['status'] ) {
			$this->release( $key, 'released' );
			return $reply;
		}
		return array(
			'status'  => 'send',
			'text'    => $reply['text'],
			'key'     => $key,
			'channel' => $channel,
			'user'    => $user,
			'year'    => $year,
		);
	}

	/**
	 * Cierra la reserva con el resultado del envío.
	 *
	 * @param array<string,mixed> $result Lo devuelto por `before_send` con `status` `send`.
	 * @param string              $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `released`, `reconcile` o `not_held`.
	 */
	public function finished( array $result, string $outcome ): string {
		$key = $result['key'] ?? null;
		if ( 'send' !== ( $result['status'] ?? null ) || ! is_string( $key ) || ! isset( $this->held[ $key ] ) ) {
			return 'not_held';
		}
		$state = match ( $outcome ) {
			'sent'                  => 'sent',
			'failed', 'aborted'     => 'released',
			default                 => 'reconcile', // Ambiguo o desconocido: pudo haber salido, nadie reenvía.
		};
		try {
			$ok = $this->reservations->settle( $key, $this->held[ $key ], $state );
		} catch ( Throwable ) {
			return 'reconcile';
		}
		unset( $this->held[ $key ] );
		if ( ! $ok ) {
			return 'not_held';
		}
		if ( 'sent' === $state ) {
			// La reserva ya quedó en «enviada»: ese es el seguro. La marca del tema es informativa y no deshace el envío.
			$marked = false;
			try {
				$marked = true === $this->ledger['mark_chat']( (int) $result['user'], (int) $result['year'] );
			} catch ( Throwable ) {
				$marked = false;
			}
			unset( $marked );
		}
		return $state;
	}

	/**
	 * Cuenta y dueño del hilo. Un hilo ajeno o sin verificar no recibe nada, ni siquiera un motivo.
	 *
	 * @param int    $user Cuenta.
	 * @param string $thread Hilo.
	 * @return array<string,mixed>|null Resultado de rechazo, o nulo si todo cuadra.
	 */
	private function guard( int $user, string $thread ): ?array {
		if ( $user < 1 || 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread ) ) {
			return self::skip( 'invalid' );
		}
		try {
			$owner = $this->ledger['owner']( $thread );
		} catch ( Throwable ) {
			return self::error( 'read_failed' );
		}
		return ( is_int( $owner ) && $owner === $user ) ? null : self::skip( 'identity' );
	}

	/**
	 * Lee la fecha guardada y la normaliza.
	 *
	 * @param int $user Cuenta.
	 * @return array{state:string,month:int,day:int}
	 * @throws InvalidArgumentException Si el libro devuelve algo fuera de contrato.
	 */
	private function birthday( int $user ): array {
		$row = $this->ledger['birthday']( $user );
		if ( ! is_array( $row ) || ! in_array( $row['state'] ?? null, array( 'none', 'valid', 'invalid' ), true ) ) {
			throw new InvalidArgumentException( 'bad_birthday' );
		}
		if ( 'valid' === $row['state'] && ( ! is_int( $row['month'] ?? null ) || ! is_int( $row['day'] ?? null ) || ! checkdate( $row['month'], $row['day'], 1904 ) ) ) {
			throw new InvalidArgumentException( 'bad_birthday' );
		}
		return array(
			'state' => $row['state'],
			'month' => (int) ( $row['month'] ?? 0 ),
			'day'   => (int) ( $row['day'] ?? 0 ),
		);
	}

	/**
	 * Sujeto de la persona para la evidencia: el origen es el inicio del día local.
	 *
	 * @param int               $user Cuenta.
	 * @param DateTimeImmutable $now Instante.
	 * @return array{email:string,user_id:int,origin_at:int,origin_order_id:int,person:string,aliases:list<string>}|null
	 */
	private function subject( int $user, DateTimeImmutable $now ): ?array {
		$row = $this->ledger['subject']( $user );
		if ( ! is_array( $row ) || ! is_string( $row['email'] ?? null ) || ! is_string( $row['person'] ?? null ) || ! is_array( $row['aliases'] ?? null ) || count( $row['aliases'] ) > 4 ) {
			return null;
		}
		$aliases = array( $row['person'] );
		foreach ( $row['aliases'] as $alias ) {
			$aliases[] = $alias;
		}
		foreach ( $aliases as $alias ) {
			if ( ! is_string( $alias ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $alias ) ) {
				return null;
			}
		}
		$start = $now->setTimezone( new DateTimeZone( self::ZONE ) )->setTime( 0, 0 )->getTimestamp();
		return array(
			'email'           => strtolower( trim( $row['email'] ) ),
			'user_id'         => $user,
			'origin_at'       => $start,
			'origin_order_id' => 0,
			'person'          => $row['person'],
			'aliases'         => array_values( array_unique( $aliases ) ),
		);
	}

	/**
	 * Estado del cupón de este año.
	 *
	 * @param int                 $user Cuenta.
	 * @param array<string,mixed> $subject Sujeto.
	 * @param DateTimeImmutable   $now Instante.
	 * @param bool                $push Verdadero si es un envío por iniciativa nuestra: el correo o el chat ya enviados lo frenan.
	 * @return array{reason:string,code:string,expires_at:int}
	 * @throws InvalidArgumentException Si el libro devuelve algo fuera de contrato.
	 */
	private function check_coupon( int $user, array $subject, DateTimeImmutable $now, bool $push ): array {
		$none = array(
			'reason'     => 'no_coupon',
			'code'       => '',
			'expires_at' => 0,
		);
		$row  = $this->ledger['benefit']( $user );
		if ( ! is_array( $row ) || ! is_string( $row['email_year'] ?? null ) || ! is_string( $row['chat_year'] ?? null ) ) {
			throw new InvalidArgumentException( 'bad_benefit' );
		}
		$year = $now->setTimezone( new DateTimeZone( self::ZONE ) )->format( 'Y' );
		if ( $push && $row['chat_year'] === $year ) {
			return array( 'reason' => 'already_sent' ) + $none;
		}
		if ( $push && $row['email_year'] === $year ) {
			return array( 'reason' => 'email_sent' ) + $none; // El correo equivalente ya salió: no se duplica el beneficio.
		}
		$coupon = $row['coupon'] ?? null;
		if ( ! is_array( $coupon ) ) {
			return $none;
		}
		if ( ! is_string( $coupon['year'] ?? null ) || $coupon['year'] !== $year ) {
			return array( 'reason' => 'wrong_year' ) + $none;
		}
		$code = $coupon['code'] ?? null;
		if ( 'birthday' !== ( $coupon['source'] ?? null ) || ! is_string( $code ) || 1 !== preg_match( '/^[A-Z0-9][A-Z0-9-]{5,39}$/D', $code ) ) {
			return $none;
		}
		// De otra persona: ni se confirma que exista.
		if ( ( $coupon['user'] ?? null ) !== $user || ! is_string( $coupon['email'] ?? null ) || strtolower( $coupon['email'] ) !== $subject['email'] ) {
			return array( 'reason' => 'not_owner' ) + $none;
		}
		if ( ! is_int( $coupon['limit'] ?? null ) || ! is_int( $coupon['used'] ?? null ) || $coupon['limit'] < 1 || $coupon['used'] < 0 ) {
			throw new InvalidArgumentException( 'bad_coupon' );
		}
		$expires = $coupon['expires_at'] ?? null;
		if ( ! is_int( $expires ) || $expires < 1 ) {
			return array( 'reason' => 'coupon_expired' ) + $none; // Sin fecha de vencimiento no se muestra «cuándo vence».
		}
		if ( $coupon['used'] >= $coupon['limit'] ) {
			return array( 'reason' => 'coupon_used' ) + $none;
		}
		if ( $expires <= $now->getTimestamp() ) {
			return array( 'reason' => 'coupon_expired' ) + $none;
		}
		return array(
			'reason'     => 'ok',
			'code'       => $code,
			'expires_at' => $expires,
		);
	}

	/**
	 * Motivo de bloqueo según la evidencia vigente, o nulo. Una lectura fallida o incompleta bloquea.
	 *
	 * @param array<string,mixed> $subject Sujeto.
	 * @param bool                $with_purchase Si una compra posterior también frena (el saludo sí; la consulta no).
	 * @return array<string,mixed>|null
	 */
	private function blocker( array $subject, bool $with_purchase ): ?array {
		try {
			$facts = $this->facts->facts( 'birthday', $subject['person'], self::CHANNEL, $subject );
		} catch ( Throwable ) {
			return self::error( 'facts_failed' );
		}
		foreach ( array( 'authorized', 'withdrawn', 'purchased', 'issue_open' ) as $key ) {
			if ( ! isset( $facts[ $key ] ) || ! is_bool( $facts[ $key ] ) ) {
				return self::error( 'facts_incomplete' );
			}
		}
		return match ( true ) {
			true === $facts['withdrawn']                       => self::skip( 'withdrawn' ),
			true === $facts['issue_open']                      => self::skip( 'issue_open' ),
			$with_purchase && true === $facts['purchased']     => self::skip( 'purchased' ),
			true !== $facts['authorized']                      => array(
				'status' => 'blocked',
				'reason' => 'commercial_blocked',
			),
			default                                            => null,
		};
	}

	/**
	 * Devuelve la reserva propia.
	 *
	 * @param string $key Clave.
	 * @param string $state Estado de cierre.
	 */
	private function release( string $key, string $state ): void {
		if ( isset( $this->held[ $key ] ) ) {
			try {
				$this->reservations->settle( $key, $this->held[ $key ], $state );
			} catch ( Throwable ) {
				unset( $state ); // Queda abierta: el barrido la concilia en lugar de liberarla a ciegas.
			}
			unset( $this->held[ $key ] );
		}
	}

	/**
	 * Variables de los textos.
	 *
	 * @param array{reason:string,code:string,expires_at:int} $check Cupón verificado.
	 * @param DateTimeImmutable                               $now Instante.
	 * @return array<string,string>
	 */
	private function vars( array $check, DateTimeImmutable $now ): array {
		unset( $now );
		$end = ( new DateTimeImmutable( '@' . $check['expires_at'] ) )->setTimezone( new DateTimeZone( self::ZONE ) );
		return array(
			'code'    => $check['code'],
			'expires' => $end->format( 'j' ) . ' de ' . self::MONTHS[ (int) $end->format( 'n' ) - 1 ] . ' de ' . $end->format( 'Y' ),
		);
	}

	/**
	 * Compone un texto de `birthday.md` o devuelve error si la plantilla o la sección no están disponibles.
	 *
	 * La plantilla se compila entera: todos los marcadores llevan valor, vacío en las secciones que no los usan.
	 *
	 * @param string               $status Estado a devolver con el texto.
	 * @param string               $section Sección de la plantilla.
	 * @param array<string,string> $variables `code`, `expires` o `date`.
	 * @return array<string,string>
	 */
	private function say( string $status, string $section, array $variables = array() ): array {
		try {
			$text  = $this->copy->render(
				'birthday',
				$variables + array(
					'code'    => '',
					'expires' => '',
					'date'    => '',
				)
			);
			$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
			$found = null;
			for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
				if ( $parts[ $i ] === $section ) {
					$found = trim( $parts[ $i + 1 ] );
				}
			}
		} catch ( Throwable ) {
			return self::error( 'copy_failed' );
		}
		return ( null === $found || '' === $found ) ? self::error( 'section_missing' ) : array(
			'status' => $status,
			'text'   => $found,
		);
	}

	/**
	 * Resultado de no hacer nada.
	 *
	 * @param string $reason Motivo.
	 * @return array<string,string>
	 */
	private static function skip( string $reason ): array {
		return array(
			'status' => 'skip',
			'reason' => $reason,
		);
	}

	/**
	 * Fallo técnico y temporal.
	 *
	 * @param string $reason Motivo.
	 * @return array<string,string>
	 */
	private static function error( string $reason ): array {
		return array(
			'status' => 'error',
			'reason' => $reason,
		);
	}

	/** Identificador de 36 caracteres para el titular de la reserva. */
	private static function token(): string {
		$h = bin2hex( random_bytes( 16 ) );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}
}
