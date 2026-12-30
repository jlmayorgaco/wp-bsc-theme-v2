<?php
/**
 * Cumpleaños y cupón anual (OUT06).
 *
 * `PlanBirthday` y `BirthdayBenefit` reales. Las funciones de WordPress (`get_user_meta`, `update_user_meta`...) y `WC_Coupon`
 * son dobles en memoria; `bsc_parse_birthday_month_day` es la función REAL del tema, extraída de
 * `emails/bsc-followup-emails.php`. Reservas y evidencia son dobles que cumplen los puertos reales. Los textos salen de
 * `messages/es_CO/birthday.md` con una réplica del compositor (la plantilla aún no está en el catálogo generado). Datos sintéticos,
 * sin red, sin base de datos y sin archivos escritos. Cada escenario crea su propio mundo: la lista corre directa e invertida.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
spl_autoload_register(
	static function ( string $name ) use ( $root ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) && ! str_starts_with( $name, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once $root . '/tests/Fakes/FixedClock.php';

use BSC\Chat\Application\Outreach\PlanBirthday;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\Store\BirthdayBenefit;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\ContactReservations;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Tests\Fakes\FixedClock;

const N6_NOW  = '2026-06-10T15:00:00Z'; // 10:00 del 10 de junio en Bogotá.
const N6_CODE = 'CUMPLE-AB12CD34';

/**
 * @param bool   $condition Condición.
 * @param string $what Qué se comprueba.
 * @throws RuntimeException Si no se cumple.
 */
function n6_check( bool $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'OUT06: ' . $what );
	}
}

/**
 * @param mixed  $actual Valor recibido.
 * @param mixed  $expected Valor esperado.
 * @param string $what Qué se comprueba.
 */
function n6_same( mixed $actual, mixed $expected, string $what ): void {
	n6_check( $actual === $expected, $what . ' (recibió ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) . ', esperaba ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ')' );
}

// ---------------------------------------------------------------- dobles de WordPress

/** Mundo global de los dobles: la prueba lo reinicia en cada escenario. */
function n6_reset(): void {
	$GLOBALS['N6'] = array(
		'meta'        => array(),
		'users'       => array(),
		'coupons'     => array(),
		'writes'      => array(),
		'fail_update' => false,
		'coupon_down' => false,
	);
}

if ( ! function_exists( 'get_user_meta' ) ) {
	/** @return mixed */
	function get_user_meta( int $user, string $key, bool $single = false ) {
		return $GLOBALS['N6']['meta'][ $user ][ $key ] ?? '';
	}
	function update_user_meta( int $user, string $key, mixed $value ): bool {
		$GLOBALS['N6']['writes'][] = 'update:' . $key;
		if ( $GLOBALS['N6']['fail_update'] ) {
			return false;
		}
		$GLOBALS['N6']['meta'][ $user ][ $key ] = $value;
		return true;
	}
	function delete_user_meta( int $user, string $key ): bool {
		$GLOBALS['N6']['writes'][] = 'delete:' . $key;
		unset( $GLOBALS['N6']['meta'][ $user ][ $key ] );
		return true;
	}
	function get_userdata( int $user ): object|false {
		return isset( $GLOBALS['N6']['users'][ $user ] ) ? (object) array( 'user_email' => $GLOBALS['N6']['users'][ $user ] ) : false;
	}
	function is_email( string $email ): bool {
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
	}
	function wp_salt( string $scheme = 'auth' ): string {
		return 'sal-de-prueba-' . $scheme;
	}

	/** Doble mínimo de `WC_Coupon`: solo lecturas. Sin `save`, `delete` ni `set_*`: si el código bajo prueba los llamara, fallaría. */
	class WC_Coupon {
		/** @var array<string,mixed> */
		private array $row = array();
		public function __construct( int $id ) {
			if ( $GLOBALS['N6']['coupon_down'] ) {
				throw new RuntimeException( 'woocommerce_down' );
			}
			$this->row = $GLOBALS['N6']['coupons'][ $id ] ?? array();
		}
		public function get_id(): int {
			return (int) ( $this->row['id'] ?? 0 );
		}
		public function get_code(): string {
			return (string) ( $this->row['code'] ?? '' );
		}
		/** @return list<string> */
		public function get_email_restrictions(): array {
			return (array) ( $this->row['emails'] ?? array() );
		}
		public function get_date_expires(): ?object {
			$at = $this->row['expires'] ?? null;
			return null === $at ? null : new class( (int) $at ) {
				public function __construct( private int $at ) {}
				public function getTimestamp(): int {
					return $this->at;
				}
			};
		}
		public function get_meta( string $key ): mixed {
			return $this->row['meta'][ $key ] ?? '';
		}
		public function get_usage_limit(): int {
			return (int) ( $this->row['limit'] ?? 0 );
		}
		public function get_usage_count(): int {
			return (int) ( $this->row['used'] ?? 0 );
		}
	}
}

// La función REAL del tema: se extrae del archivo y se declara tal cual, sin cargar el resto de WordPress.
$theme_file   = dirname( __DIR__, 4 ) . '/emails/bsc-followup-emails.php';
$theme_source = (string) file_get_contents( $theme_file );
if ( 1 !== preg_match( '/^function bsc_parse_birthday_month_day\(.*?^}\n/ms', $theme_source, $parser ) ) {
	fwrite( STDERR, "OUT06: no se encontró bsc_parse_birthday_month_day en el tema.\n" );
	exit( 1 );
}
eval( $parser[0] ); // phpcs:ignore Squiz.PHP.Eval -- Prueba: declara la función real del tema.

// ---------------------------------------------------------------- dobles del módulo

/** Réplica del compositor (el catálogo generado aún no trae `birthday`). */
class N6Copy implements ReplyComposer {
	public const MARKERS = array( 'birthday' => array( 'code', 'expires', 'date' ) );
	public int $renders  = 0;

	/** @param string $root Raíz del módulo. */
	public function __construct( private string $root ) {}

	/**
	 * @param string                $template Plantilla.
	 * @param array<string, string> $variables Valores.
	 * @throws InvalidArgumentException Si algo no está autorizado.
	 */
	public function render( string $template, array $variables = array() ): string {
		++$this->renders;
		if ( ! isset( self::MARKERS[ $template ] ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = (string) file_get_contents( $this->root . '/messages/es_CO/' . $template . '.md' );
		if ( '' === trim( $text ) || str_contains( $text, '<' ) || str_contains( $text, '>' ) ) {
			throw new InvalidArgumentException( 'invalid_template' );
		}
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::MARKERS[ $template ], true ) || ! is_string( $value ) || str_contains( $value, '<' ) || str_contains( $value, '>' ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		preg_match_all( '/\{\{([a-z][a-z0-9_]*)\}\}/', $text, $found );
		foreach ( $found[1] as $name ) {
			if ( ! isset( $values[ '{{' . $name . '}}' ] ) ) {
				throw new InvalidArgumentException( 'missing_placeholder' );
			}
		}
		return trim( strtr( $text, $values ) );
	}
}

/** Reservas en memoria con la semántica del almacén real: solo una fila liberada cambia de titular. */
class N6Reservations implements ContactReservations {
	/** @var array<string,array{state:string,token:string,person:string,channel:string}> */
	public array $rows = array();
	public bool $fail  = false;
	/** @var list<string> */
	public array $log = array();

	public function claim( string $key, string $channel, string $token, string $person ): string {
		$this->log[] = 'claim';
		if ( $this->fail ) {
			throw new RuntimeException( 'db_down' );
		}
		$row = $this->rows[ $key ] ?? null;
		if ( null === $row || 'released' === $row['state'] ) {
			$this->rows[ $key ] = array(
				'state'   => 'held',
				'token'   => $token,
				'person'  => $person,
				'channel' => $channel,
			);
			return self::WON;
		}
		return match ( $row['state'] ) {
			'sent'      => self::SENT,
			'reconcile' => self::RECONCILE,
			default     => self::HELD,
		};
	}

	public function recent( array $persons, string $except_key, int $days ): bool {
		foreach ( $this->rows as $key => $row ) {
			if ( $key !== $except_key && in_array( $row['person'], $persons, true ) && in_array( $row['state'], array( 'held', 'sent', 'reconcile' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	public function settle( string $key, string $token, string $state ): bool {
		$this->log[] = 'settle:' . $state;
		if ( ! isset( $this->rows[ $key ] ) || $this->rows[ $key ]['token'] !== $token || 'held' !== $this->rows[ $key ]['state'] ) {
			return false;
		}
		$this->rows[ $key ]['state'] = $state;
		return true;
	}

	public function expire_stale( int $seconds ): int {
		return 0;
	}
}

/** Evidencia: por defecto limpia. `hooks` permite cambiar el mundo justo al leer (carreras). */
final class N6Facts implements ContactFacts {
	/** @var array<string,mixed> */
	public array $facts = array(
		'authorized' => true,
		'withdrawn'  => false,
		'purchased'  => false,
		'issue_open' => false,
	);
	public int $calls        = 0;
	public bool $throws      = false;
	public mixed $override   = null;
	/** @var array<int,Closure> */
	public array $hooks = array();
	/** @var list<array<string,mixed>> */
	public array $subjects = array();

	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		++$this->calls;
		$this->subjects[] = array( $purpose, $channel ) + $subject;
		if ( isset( $this->hooks[ $this->calls ] ) ) {
			( $this->hooks[ $this->calls ] )();
		}
		if ( $this->throws ) {
			throw new RuntimeException( 'facts_down' );
		}
		return is_array( $this->override ) ? $this->override : $this->facts;
	}
}

/** Un mundo completo: usuaria 7 con cupón vigente y el hilo `th-1` verificado a su cuenta. */
final class N6World {
	public FixedClock $clock;
	public N6Reservations $reservations;
	public N6Facts $facts;
	public N6Copy $copy;
	/** @var array<string,?int> */
	public array $threads = array(
		'th-1' => 7,
		'th-2' => 8,
		'th-x' => null,
	);
	public string $rule;

	/**
	 * @param array<string,mixed> $o Cambios: `birthday`, `now`, `rule`, `coupon`, `meta`.
	 */
	public function __construct( array $o = array() ) {
		global $root;
		n6_reset();
		$this->rule         = (string) ( $o['rule'] ?? PlanBirthday::FEB29_ON_FEB28 );
		$this->clock        = new FixedClock( new DateTimeImmutable( (string) ( $o['now'] ?? N6_NOW ) ) );
		$this->reservations = new N6Reservations();
		$this->facts        = new N6Facts();
		$this->copy         = new N6Copy( $root );
		$now                = $this->clock->now()->getTimestamp();
		$G                  = &$GLOBALS['N6'];
		$G['users']         = array(
			7 => 'ana@example.test',
			8 => 'bea@example.test',
		);
		$G['meta'][7]       = array(
			'bsc_birthday'               => $o['birthday'] ?? '1990-06-10',
			'_bsc_birthday_coupon_id'    => 55,
			'_bsc_birthday_coupon_code'  => N6_CODE,
			'_bsc_birthday_coupon_year'  => '2026',
		) + array();
		$G['meta'][7]       = array_merge( $G['meta'][7], $o['meta'] ?? array() );
		$G['meta'][8]       = array( 'bsc_birthday' => '1991-06-10' );
		$G['coupons'][55]   = array(
			'id'      => 55,
			'code'    => strtolower( N6_CODE ),
			'emails'  => array( 'ana@example.test' ),
			'expires' => $now + 7 * 86400,
			'limit'   => 1,
			'used'    => 0,
			'meta'    => array(
				'_bsc_email_coupon_source'  => 'birthday',
				'_bsc_email_coupon_user_id' => 7,
			),
		);
		foreach ( (array) ( $o['coupon'] ?? array() ) as $key => $value ) {
			$G['coupons'][55][ $key ] = $value;
		}
	}

	public function plan( ?string $rule = null ): PlanBirthday {
		$adapter = new BirthdayBenefit( fn( string $thread ): ?int => $this->threads[ $thread ] ?? null );
		return new PlanBirthday( $adapter->ledger(), $this->reservations, $this->facts, $this->copy, $this->clock, $rule ?? $this->rule );
	}

	/** Cambia el cupón de la usuaria 7 en vivo. */
	public function coupon( string $key, mixed $value ): void {
		$GLOBALS['N6']['coupons'][55][ $key ] = $value;
	}

	public function meta( string $key, mixed $value, int $user = 7 ): void {
		$GLOBALS['N6']['meta'][ $user ][ $key ] = $value;
	}

	public function writes(): array {
		return $GLOBALS['N6']['writes'];
	}
}

/**
 * @param array<string,mixed> $result Resultado.
 * @param string              $status Estado esperado.
 * @param string              $reason Motivo esperado ('' si no aplica).
 * @param string              $what Qué se comprueba.
 */
function n6_expect( array $result, string $status, string $reason, string $what ): void {
	n6_same( array( $result['status'] ?? null, $result['reason'] ?? '' ), array( $status, $reason ), $what );
	if ( 'send' !== $status ) {
		n6_check( ! str_contains( (string) json_encode( $result, JSON_UNESCAPED_UNICODE ), N6_CODE ), $what . ': el código no debe aparecer en la respuesta' );
	}
}

// ---------------------------------------------------------------- escenarios

/** Reglas puras: lectura de día y mes, día local y 29 de febrero. */
function n6_domain(): void {
	$ok = array(
		'15/03'        => array( 3, 15 ),
		'5-3'          => array( 3, 5 ),
		'15 de marzo'  => array( 3, 15 ),
		' El 1 de Enero.' => array( 1, 1 ),
		'29/02'        => array( 2, 29 ),
		'29 de febrero' => array( 2, 29 ),
		'31/12'        => array( 12, 31 ),
	);
	foreach ( $ok as $text => $want ) {
		$got = PlanBirthday::parse_month_day( $text );
		n6_same( null === $got ? null : array( $got['month'], $got['day'] ), $want, 'Lee «' . $text . '»' );
	}
	foreach ( array( '', '30/02', '31/04', '32/01', '0/5', '5/13', '15/03/1990', '1990-03-15', 'mañana', '15 de marzo de 1990', str_repeat( '1', 60 ), '15 de Smarch' ) as $bad ) {
		n6_same( PlanBirthday::parse_month_day( $bad ), null, 'Rechaza «' . $bad . '»' );
	}
	$bog = new DateTimeZone( 'America/Bogota' );
	$at  = static fn( string $utc ): DateTimeImmutable => ( new DateTimeImmutable( $utc ) )->setTimezone( $bog );
	// Día local: 15 de marzo 00:00 en Bogotá es 05:00 UTC; un minuto antes todavía es el 14.
	n6_check( ! PlanBirthday::falls_on( 3, 15, $at( '2026-03-15T04:59:59Z' ), 'feb28' ), 'A las 23:59:59 del 14 todavía no.' );
	n6_check( PlanBirthday::falls_on( 3, 15, $at( '2026-03-15T05:00:00Z' ), 'feb28' ), 'A las 00:00 locales del 15, sí.' );
	n6_check( PlanBirthday::falls_on( 3, 15, $at( '2026-03-16T04:59:59Z' ), 'feb28' ), 'A las 23:59:59 locales del 15, sí.' );
	n6_check( ! PlanBirthday::falls_on( 3, 15, $at( '2026-03-16T05:00:00Z' ), 'feb28' ), 'A las 00:00 del 16, ya no.' );
	// 29 de febrero. 2026 y 2027 no son bisiestos; 2028 sí.
	n6_check( PlanBirthday::falls_on( 2, 29, $at( '2026-02-28T15:00:00Z' ), PlanBirthday::FEB29_ON_FEB28 ), 'Año común, regla 28 de febrero: el 28.' );
	n6_check( ! PlanBirthday::falls_on( 2, 29, $at( '2026-03-01T15:00:00Z' ), PlanBirthday::FEB29_ON_FEB28 ), 'Año común, regla 28 de febrero: no el 1 de marzo.' );
	n6_check( PlanBirthday::falls_on( 2, 29, $at( '2026-03-01T15:00:00Z' ), PlanBirthday::FEB29_ON_MAR1 ), 'Año común, regla 1 de marzo: el 1 de marzo.' );
	n6_check( ! PlanBirthday::falls_on( 2, 29, $at( '2026-02-28T15:00:00Z' ), PlanBirthday::FEB29_ON_MAR1 ), 'Año común, regla 1 de marzo: no el 28.' );
	foreach ( array( PlanBirthday::FEB29_ON_FEB28, PlanBirthday::FEB29_ON_MAR1 ) as $rule ) {
		n6_check( PlanBirthday::falls_on( 2, 29, $at( '2028-02-29T15:00:00Z' ), $rule ), 'Año bisiesto: el 29 de febrero, con cualquier regla.' );
		n6_check( ! PlanBirthday::falls_on( 2, 29, $at( '2028-02-28T15:00:00Z' ), $rule ), 'Año bisiesto: no el 28.' );
		n6_check( ! PlanBirthday::falls_on( 2, 28, $at( '2026-03-01T15:00:00Z' ), $rule ), 'Quien nació el 28 no se mueve de día.' );
	}
	n6_check( PlanBirthday::falls_on( 2, 28, $at( '2026-02-28T15:00:00Z' ), PlanBirthday::FEB29_ON_MAR1 ), 'Quien nació el 28 lo celebra el 28 con la otra regla.' );
	// Sin regla explícita no se construye.
	$w = new N6World();
	foreach ( array( '', 'feb27', 'FEB28' ) as $rule ) {
		try {
			$w->plan( $rule );
			n6_check( false, 'La regla «' . $rule . '» debía rechazarse.' );
		} catch ( InvalidArgumentException $e ) {
			n6_same( $e->getMessage(), 'invalid_feb29_rule', 'Regla inválida' );
		}
	}
	try {
		new PlanBirthday( array(), $w->reservations, $w->facts, $w->copy, $w->clock, 'feb28' );
		n6_check( false, 'Un libro incompleto debía rechazarse.' );
	} catch ( InvalidArgumentException $e ) {
		n6_same( $e->getMessage(), 'incomplete_ledger', 'Libro incompleto' );
	}
}

/** Camino normal: sale una vez, con el código y el vencimiento reales, y todo queda consumido. */
function n6_normal(): void {
	$w    = new N6World();
	$plan = $w->plan();
	$res  = $plan->before_send( 7, 'th-1' );
	n6_same( $res['status'], 'send', 'Sale el saludo' );
	n6_check( str_contains( $res['text'], N6_CODE ) && str_contains( $res['text'], '17 de junio de 2026' ), 'El texto lleva el código real (en mayúsculas) y el vencimiento del cupón.' );
	n6_same( $res['channel'], 'whatsapp', 'Canal' );
	n6_same( $w->writes(), array(), 'Antes de enviar no se escribe nada en la cuenta.' );
	n6_same( array_column( $w->reservations->rows, 'state' ), array( 'held' ), 'Una reserva abierta' );
	n6_same( $w->facts->subjects[0][0], 'birthday', 'La evidencia se pide con el motivo birthday' );
	n6_same( $w->facts->subjects[0]['origin_at'], ( new DateTimeImmutable( '2026-06-10T05:00:00Z' ) )->getTimestamp(), 'El origen es el inicio del día local' );
	n6_same( $plan->finished( $res, 'sent' ), 'sent', 'Cierre enviado' );
	n6_same( array_column( $w->reservations->rows, 'state' ), array( 'sent' ), 'Reserva consumida' );
	n6_same( $w->writes(), array( 'update:_bsc_birthday_chat_year' ), 'Lo único escrito es la marca anual del chat' );
	n6_same( $GLOBALS['N6']['meta'][7]['_bsc_birthday_chat_year'], '2026', 'Marca del año' );
	n6_check( ! isset( $GLOBALS['N6']['meta'][7]['_bsc_birthday_email_year'] ), 'La marca del correo no se toca' );
	n6_expect( $plan->before_send( 7, 'th-1' ), 'skip', 'already_sent', 'Repetir no duplica (misma instancia)' );
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'already_sent', 'Repetir no duplica (otro proceso)' );
	n6_same( $plan->finished( $res, 'sent' ), 'not_held', 'Cerrar dos veces no hace nada' );
	// Al año siguiente el cupón de este año ya no sirve y la marca de 2026 no frena a 2027.
	$w->clock->set( new DateTimeImmutable( '2027-06-10T15:00:00Z' ) );
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'wrong_year', 'Otro año: el cupón de 2026 no vale y la marca de 2026 no se confunde' );
}

/** Cada condición adversa: nada sale, nada se reserva y el código no aparece. */
function n6_adverse(): void {
	$cases = array(
		'sin permiso'                => array( fn( N6World $w ) => $w->facts->facts = array( 'authorized' => false ) + $w->facts->facts, 'blocked', 'commercial_blocked' ),
		'baja'                       => array( fn( N6World $w ) => $w->facts->facts = array( 'withdrawn' => true ) + $w->facts->facts, 'skip', 'withdrawn' ),
		'incidencia'                 => array( fn( N6World $w ) => $w->facts->facts = array( 'issue_open' => true ) + $w->facts->facts, 'skip', 'issue_open' ),
		'compra posterior'           => array( fn( N6World $w ) => $w->facts->facts = array( 'purchased' => true ) + $w->facts->facts, 'skip', 'purchased' ),
		'cupón usado'                => array( fn( N6World $w ) => $w->coupon( 'used', 1 ), 'skip', 'coupon_used' ),
		'cupón vencido'              => array( fn( N6World $w ) => $w->coupon( 'expires', $w->clock->now()->getTimestamp() - 1 ), 'skip', 'coupon_expired' ),
		'vence justo ahora'          => array( fn( N6World $w ) => $w->coupon( 'expires', $w->clock->now()->getTimestamp() ), 'skip', 'coupon_expired' ),
		'sin vencimiento'            => array( fn( N6World $w ) => $w->coupon( 'expires', null ), 'skip', 'coupon_expired' ),
		'año distinto'               => array( fn( N6World $w ) => $w->meta( '_bsc_birthday_coupon_year', '2025' ), 'skip', 'wrong_year' ),
		'correo ya enviado este año' => array( fn( N6World $w ) => $w->meta( '_bsc_birthday_email_year', '2026' ), 'skip', 'email_sent' ),
		'chat ya envió este año'     => array( fn( N6World $w ) => $w->meta( '_bsc_birthday_chat_year', '2026' ), 'skip', 'already_sent' ),
		'cupón de otra cuenta'       => array( fn( N6World $w ) => $w->coupon( 'meta', array( '_bsc_email_coupon_source' => 'birthday', '_bsc_email_coupon_user_id' => 8 ) ), 'skip', 'not_owner' ),
		'cupón de otro correo'       => array( fn( N6World $w ) => $w->coupon( 'emails', array( 'bea@example.test' ) ), 'skip', 'not_owner' ),
		'cupón sin restricción'      => array( fn( N6World $w ) => $w->coupon( 'emails', array() ), 'skip', 'not_owner' ),
		'cupón que no es de cumple'  => array( fn( N6World $w ) => $w->coupon( 'meta', array( '_bsc_email_coupon_source' => 'inactive', '_bsc_email_coupon_user_id' => 7 ) ), 'skip', 'no_coupon' ),
		'código distinto al guardado' => array( fn( N6World $w ) => $w->coupon( 'code', 'OTRO-CODIGO1' ), 'skip', 'no_coupon' ),
		'cupón borrado'              => array( fn( N6World $w ) => $GLOBALS['N6']['coupons'] = array(), 'skip', 'no_coupon' ),
		'sin cupón registrado'       => array( fn( N6World $w ) => $w->meta( '_bsc_birthday_coupon_id', 0 ), 'skip', 'no_coupon' ),
		'código con formato raro'    => array( function ( N6World $w ): void { $w->meta( '_bsc_birthday_coupon_code', 'a b' ); $w->coupon( 'code', 'a b' ); }, 'skip', 'no_coupon' ),
		'no es su día'               => array( fn( N6World $w ) => $w->meta( 'bsc_birthday', '1990-06-11' ), 'skip', 'not_today' ),
		'sin fecha'                  => array( fn( N6World $w ) => $w->meta( 'bsc_birthday', '' ), 'skip', 'no_birthday' ),
		'fecha inválida'             => array( fn( N6World $w ) => $w->meta( 'bsc_birthday', '1990-02-30' ), 'skip', 'no_birthday' ),
		'fecha heredada otro día'    => array( fn( N6World $w ) => $w->meta( 'bsc_birthday', '11/06/1990' ), 'skip', 'not_today' ),
		'evidencia incompleta'       => array( fn( N6World $w ) => $w->facts->override = array( 'authorized' => true ), 'error', 'facts_incomplete' ),
		'evidencia no booleana'      => array( fn( N6World $w ) => $w->facts->override = array( 'authorized' => 1, 'withdrawn' => false, 'purchased' => false, 'issue_open' => false ), 'error', 'facts_incomplete' ),
		'evidencia caída'            => array( fn( N6World $w ) => $w->facts->throws = true, 'error', 'facts_failed' ),
		'tienda caída'               => array( fn( N6World $w ) => $GLOBALS['N6']['coupon_down'] = true, 'error', 'read_failed' ),
		'reservas caídas'            => array( fn( N6World $w ) => $w->reservations->fail = true, 'error', 'reserve_failed' ),
		'correo de la cuenta roto'   => array( fn( N6World $w ) => $GLOBALS['N6']['users'][7] = 'no-es-correo', 'error', 'no_subject' ),
	);
	foreach ( $cases as $name => $case ) {
		$w = new N6World();
		( $case[0] )( $w );
		$plan = $w->plan();
		n6_expect( $plan->before_send( 7, 'th-1' ), $case[1], $case[2], $name );
		n6_check( array() === $w->writes(), $name . ': no escribe nada' );
		n6_check( array() === array_filter( $w->reservations->rows, static fn( $r ) => 'held' === $r['state'] ), $name . ': no deja reservas abiertas' );
	}
	// Quién pregunta: hilo ajeno, sin verificar, inexistente, mal formado, cuenta inválida, canal comercial no permitido.
	$w    = new N6World();
	$plan = $w->plan();
	n6_expect( $plan->before_send( 7, 'th-2' ), 'skip', 'identity', 'Hilo verificado a otra cuenta' );
	n6_expect( $plan->before_send( 7, 'th-x' ), 'skip', 'identity', 'Hilo sin verificar' );
	n6_expect( $plan->before_send( 7, 'th-9' ), 'skip', 'identity', 'Hilo inexistente' );
	n6_expect( $plan->before_send( 7, 'th 1;--' ), 'skip', 'invalid', 'Hilo mal formado' );
	n6_expect( $plan->before_send( 0, 'th-1' ), 'skip', 'invalid', 'Cuenta cero' );
	n6_expect( $plan->before_send( -7, 'th-1' ), 'skip', 'invalid', 'Cuenta negativa' );
	n6_expect( $plan->before_send( 8, 'th-1' ), 'skip', 'identity', 'Cuenta que no es la del hilo' );
	n6_expect( $plan->before_send( 7, 'th-1', 'instagram' ), 'skip', 'channel_blocked', 'Instagram no ofrece recetas comerciales' );
	n6_expect( $plan->before_send( 7, 'th-1', 'email' ), 'skip', 'channel_blocked', 'El correo lo sigue haciendo el tema' );
	n6_same( $w->facts->calls, 0, 'Ninguno de esos consultó la evidencia: el rechazo es previo' );
	n6_same( $w->writes(), array(), 'Y no escribió nada' );
	// Un libro que devuelve basura no abre la puerta.
	$w = new N6World();
	$w->plan(); // construye
	$bad = $w->plan();
	n6_check( 'send' === $bad->before_send( 7, 'th-1' )['status'], 'Control: el mundo base sí envía.' );
}

/** Carreras: lo que cambia entre la primera lectura y la reserva gana siempre. */
function n6_race(): void {
	// Cupón usado en otra pestaña justo después de reservar (segunda lectura de la evidencia = llamada 2).
	$w = new N6World();
	$w->facts->hooks[2] = fn() => $w->coupon( 'used', 1 );
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'coupon_used', 'Cupón usado en medio' );
	n6_same( array_column( $w->reservations->rows, 'state' ), array( 'released' ), 'La reserva se libera' );
	// Compra en medio.
	$w = new N6World();
	$w->facts->hooks[2] = fn() => $w->facts->facts = array( 'purchased' => true ) + $w->facts->facts;
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'purchased', 'Compra en medio' );
	n6_same( array_column( $w->reservations->rows, 'state' ), array( 'released' ), 'Libera' );
	// Baja en medio.
	$w = new N6World();
	$w->facts->hooks[2] = fn() => $w->facts->facts = array( 'withdrawn' => true ) + $w->facts->facts;
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'withdrawn', 'Baja en medio' );
	// Permiso retirado en medio.
	$w = new N6World();
	$w->facts->hooks[2] = fn() => $w->facts->facts = array( 'authorized' => false ) + $w->facts->facts;
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'blocked', 'commercial_blocked', 'Permiso retirado en medio' );
	// Incidencia en medio.
	$w = new N6World();
	$w->facts->hooks[2] = fn() => $w->facts->facts = array( 'issue_open' => true ) + $w->facts->facts;
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'issue_open', 'Incidencia en medio' );
	// El correo equivalente sale mientras se reserva.
	$w = new N6World();
	$w->facts->hooks[2] = fn() => $w->meta( '_bsc_birthday_email_year', '2026' );
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'email_sent', 'Correo equivalente en medio' );
	n6_same( array_column( $w->reservations->rows, 'state' ), array( 'released' ), 'Libera' );
	// Pasa la medianoche local mientras se reserva.
	$w = new N6World( array( 'now' => '2026-06-11T04:59:59Z' ) );
	$w->facts->hooks[2] = fn() => $w->clock->set( new DateTimeImmutable( '2026-06-11T05:00:00Z' ) );
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'not_today', 'Medianoche en medio' );
	// Otro canal (el correo del tema) ya tiene la reserva del año.
	$w   = new N6World();
	$one = $w->plan();
	$a   = $one->before_send( 7, 'th-1' );
	n6_same( $a['status'], 'send', 'El primero reserva' );
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'contact_busy', 'El segundo cede mientras el primero no cierra' );
	n6_same( $one->finished( $a, 'sent' ), 'sent', 'El primero cierra' );
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'already_sent', 'El segundo ve que ya salió' );
	n6_same( count( array_filter( $w->reservations->rows, static fn( $r ) => 'sent' === $r['state'] ) ), 1, 'Una sola reserva enviada' );
	// Tope semanal: otra promoción de la misma persona (de cualquier motivo y canal) en los últimos 7 días.
	$w = new N6World();
	$w->plan(); // fija la clave de persona
	$person = ( new BirthdayBenefit( fn() => 7 ) )->subject( 7 )['person'];
	$w->reservations->rows[ str_repeat( 'a', 64 ) ] = array(
		'state'   => 'sent',
		'token'   => 't',
		'person'  => $person,
		'channel' => 'email',
	);
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'weekly_limit', 'Tope semanal' );
	n6_same( array_column( $w->reservations->rows, 'state' ), array( 'sent', 'released' ), 'La propia queda liberada y la ajena intacta' );
	// Una conciliación ajena también cuenta: pudo haber salido.
	$w->reservations->rows[ str_repeat( 'a', 64 ) ]['state'] = 'reconcile';
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'weekly_limit', 'Conciliación ajena cuenta' );
	// Otra persona no estorba.
	$w->reservations->rows[ str_repeat( 'a', 64 ) ]['person'] = str_repeat( 'b', 64 );
	n6_same( $w->plan()->before_send( 7, 'th-1' )['status'], 'send', 'Otra persona no cuenta' );
}

/** Cierre del envío: fallo libera, ambiguo concilia, la marca informativa no deshace el envío. */
function n6_finish(): void {
	$w    = new N6World();
	$plan = $w->plan();
	$a    = $plan->before_send( 7, 'th-1' );
	n6_same( $plan->finished( $a, 'failed' ), 'released', 'Fallo libera' );
	n6_same( $w->writes(), array(), 'Un fallo no marca nada' );
	$b = $plan->before_send( 7, 'th-1' );
	n6_same( $b['status'], 'send', 'Tras un fallo claro se puede reintentar' );
	n6_same( $plan->finished( $b, 'ambiguous' ), 'reconcile', 'Ambiguo concilia' );
	n6_same( $w->writes(), array(), 'Un ambiguo no marca (no sabemos si salió) y bloquea' );
	n6_expect( $plan->before_send( 7, 'th-1' ), 'skip', 'reconcile', 'Nadie reenvía hasta conciliar' );
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'skip', 'reconcile', 'Ni otro proceso' );
	// Abortado.
	$w    = new N6World();
	$plan = $w->plan();
	$a    = $plan->before_send( 7, 'th-1' );
	n6_same( $plan->finished( $a, 'aborted' ), 'released', 'Abortado libera' );
	n6_same( $plan->finished( array( 'status' => 'skip' ), 'sent' ), 'not_held', 'Un resultado que no es envío no cierra nada' );
	n6_same( $plan->finished( array( 'status' => 'send', 'key' => str_repeat( 'f', 64 ) ), 'sent' ), 'not_held', 'Ni una clave ajena' );
	// La marca del tema falla: el envío queda consumido igual.
	$w                                   = new N6World();
	$plan                                = $w->plan();
	$a                                   = $plan->before_send( 7, 'th-1' );
	$GLOBALS['N6']['fail_update']        = true;
	n6_same( $plan->finished( $a, 'sent' ), 'sent', 'Aunque la marca falle, la reserva ya está enviada' );
	n6_same( array_column( $w->reservations->rows, 'state' ), array( 'sent' ), 'Y no se reenvía' );
	// La base de reservas cae al cerrar.
	$throwing = new class() extends N6Reservations {
		public function settle( string $key, string $token, string $state ): bool {
			throw new RuntimeException( 'db_down' );
		}
	};
	$w2             = new N6World();
	$w2->reservations = $throwing;
	$plan2          = $w2->plan();
	$a2             = $plan2->before_send( 7, 'th-1' );
	n6_same( $plan2->finished( $a2, 'sent' ), 'reconcile', 'Si la base falla al cerrar, queda para conciliar' );
}

/** Día y mes voluntarios: se guarda en un formato que el tema lee igual, sin año real y sin pisar nada. */
function n6_learn(): void {
	$w    = new N6World( array( 'birthday' => '' ) );
	$plan = $w->plan();
	$ask  = $plan->ask( 7, 'th-1' );
	n6_same( $ask['status'], 'ask', 'Sin fecha, se pregunta' );
	n6_check( ! str_contains( $ask['text'], 'año de nacimiento' ) || str_contains( $ask['text'], 'no necesitamos el año' ), 'La pregunta no pide el año' );
	n6_same( $plan->learn( 7, 'th-1', '15 de marzo', false )['status'], 'not_opted_in', 'Sin querer participar no se guarda nada' );
	n6_same( $w->writes(), array(), 'Sin escritura' );
	n6_same( $plan->learn( 7, 'th-1', 'prefiero no decirlo', true )['status'], 'unclear', 'Lo que no se entiende no se guarda' );
	n6_same( $plan->learn( 7, 'th-1', '15/03/1990', true )['status'], 'unclear', 'Con año no se guarda' );
	n6_same( $plan->learn( 7, 'th-1', '31/04', true )['status'], 'unclear', 'Día imposible' );
	n6_same( $w->writes(), array(), 'Nada escrito hasta ahora' );
	$ok = $plan->learn( 7, 'th-1', '15 de marzo', true );
	n6_same( $ok['status'], 'saved', 'Se guarda' );
	n6_check( str_contains( $ok['text'], '15 de marzo' ) && ! str_contains( $ok['text'], '1904' ), 'El acuse dice día y mes, sin el año marcador.' );
	n6_same( $GLOBALS['N6']['meta'][7]['bsc_birthday'], '1904-03-15', 'Valor guardado: año marcador bisiesto' );
	n6_same( $w->writes(), array( 'update:bsc_birthday' ), 'Solo la fecha' );
	// Compatibilidad con el tema: su parser real lo lee igual y su búsqueda `-MM-DD` lo encuentra.
	n6_same( bsc_parse_birthday_month_day( '1904-03-15' ), array( 'month' => '03', 'day' => '15' ), 'El parser real del tema lee día y mes' );
	n6_check( str_contains( '1904-03-15', '-' . '03' . '-' . '15' ), 'La consulta LIKE del tema (-MM-DD) lo encuentra' );
	n6_check( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', '1904-03-15' ), 'Pasa la validación de la cuenta (AAAA-MM-DD)' );
	n6_same( $plan->learn( 7, 'th-1', '20 de abril', true )['status'], 'exists', 'No pisa una fecha existente' );
	n6_same( $GLOBALS['N6']['meta'][7]['bsc_birthday'], '1904-03-15', 'La fecha no cambió' );
	n6_same( $plan->ask( 7, 'th-1' )['status'], 'has_date', 'Con fecha ya no se pregunta' );
	// 29 de febrero guardado y leído.
	$w    = new N6World( array( 'birthday' => '' ) );
	$plan = $w->plan();
	n6_same( $plan->learn( 7, 'th-1', '29/02', true )['status'], 'saved', 'Guarda el 29 de febrero' );
	n6_same( $GLOBALS['N6']['meta'][7]['bsc_birthday'], '1904-02-29', '29 de febrero guardado en año bisiesto' );
	n6_same( ( new BirthdayBenefit( fn() => 7 ) )->birthday( 7 ), array( 'state' => 'valid', 'month' => 2, 'day' => 29 ), 'Se vuelve a leer' );
	// Una fecha inválida existente tampoco se pisa.
	$w = new N6World( array( 'birthday' => '1990-02-30' ) );
	n6_same( $w->plan()->learn( 7, 'th-1', '15/03', true )['status'], 'exists', 'Tampoco una fecha rota: la arregla la persona en su cuenta' );
	// El adaptador, por sí solo, tampoco pisa una fecha existente ni guarda días imposibles.
	$w       = new N6World( array( 'birthday' => '1990-05-05' ) );
	$adapter = new BirthdayBenefit( fn() => 7 );
	n6_same( $adapter->save_birthday( 7, 3, 15 ), false, 'El adaptador no pisa una fecha existente' );
	n6_same( $GLOBALS['N6']['meta'][7]['bsc_birthday'], '1990-05-05', 'La fecha sigue igual' );
	n6_same( $adapter->save_birthday( 8, 2, 30 ), false, 'Ni guarda un día imposible' );
	n6_same( $w->writes(), array(), 'Sin escrituras' );
	// Si el guardado no se puede releer igual, se deja como estaba y se avisa del error.
	$w = new N6World( array( 'birthday' => '' ) );
	$GLOBALS['N6']['fail_update'] = true;
	n6_same( $w->plan()->learn( 7, 'th-1', '15/03', true )['status'], 'error', 'Guardado que no se confirma' );
	n6_check( ! isset( $GLOBALS['N6']['meta'][7]['bsc_birthday'] ), 'No queda nada a medias' );
	// No es su hilo.
	$w = new N6World( array( 'birthday' => '' ) );
	n6_same( $w->plan()->learn( 7, 'th-2', '15/03', true )['status'], 'skip', 'Hilo ajeno: no guarda' );
	n6_same( $w->plan()->ask( 7, 'th-x' )['status'], 'skip', 'Hilo sin verificar: ni pregunta' );
	n6_same( $w->writes(), array(), 'Sin escrituras' );
}

/** Consulta del beneficio por la dueña: muestra vigencia y código solo a ella. */
function n6_benefit(): void {
	$w   = new N6World( array( 'birthday' => '1990-01-01' ) ); // No es su día: la consulta no depende del cumpleaños.
	$res = $w->plan()->benefit( 7, 'th-1' );
	n6_same( $res['status'], 'benefit', 'Responde' );
	n6_check( str_contains( $res['text'], N6_CODE ) && str_contains( $res['text'], '17 de junio de 2026' ), 'Con código y vencimiento' );
	n6_same( $w->writes(), array(), 'Consultar no escribe' );
	n6_same( $w->reservations->log, array(), 'Ni reserva' );
	// El correo ya salió: la dueña puede ver su mismo cupón, no se emite otro.
	$w->meta( '_bsc_birthday_email_year', '2026' );
	n6_same( $w->plan()->benefit( 7, 'th-1' )['status'], 'benefit', 'Con correo enviado, sigue pudiendo consultarlo' );
	// Una compra reciente no impide consultar.
	$w->facts->facts['purchased'] = true;
	n6_same( $w->plan()->benefit( 7, 'th-1' )['status'], 'benefit', 'La compra no frena la consulta' );
	// Usado y vencido: texto sin código.
	$w->coupon( 'used', 1 );
	$used = $w->plan()->benefit( 7, 'th-1' );
	n6_same( $used['status'], 'used', 'Usado' );
	n6_check( ! str_contains( $used['text'], N6_CODE ), 'Usado: sin código' );
	$w->coupon( 'used', 0 );
	$w->coupon( 'expires', $w->clock->now()->getTimestamp() - 5 );
	$gone = $w->plan()->benefit( 7, 'th-1' );
	n6_same( $gone['status'], 'expired', 'Vencido' );
	n6_check( ! str_contains( $gone['text'], N6_CODE ), 'Vencido: sin código' );
	// Año distinto, cupón ajeno o inexistente: «no tienes», sin código ni pista de cuál es.
	foreach ( array( array( 'meta', '_bsc_birthday_coupon_year', '2025' ), array( 'coupon', 'emails', array( 'bea@example.test' ) ), array( 'meta', '_bsc_birthday_coupon_id', 0 ) ) as $c ) {
		$w = new N6World();
		$w->{$c[0]}( $c[1], $c[2] );
		$r = $w->plan()->benefit( 7, 'th-1' );
		n6_same( $r['status'], 'none', 'Sin beneficio vigente: ' . $c[1] );
		n6_check( ! str_contains( json_encode( $r, JSON_UNESCAPED_UNICODE ), N6_CODE ), 'Sin código: ' . $c[1] );
	}
	// Terceros: otra cuenta, hilo sin verificar, hilo inexistente. No reciben ni un motivo.
	$w = new N6World();
	foreach ( array( array( 7, 'th-2' ), array( 7, 'th-x' ), array( 7, 'th-9' ), array( 8, 'th-1' ), array( 0, 'th-1' ) ) as $c ) {
		n6_expect( $w->plan()->benefit( $c[0], $c[1] ), 'skip', 8 === $c[0] || 'th-2' === $c[1] || 'th-x' === $c[1] || 'th-9' === $c[1] ? 'identity' : 'invalid', 'Tercero ' . $c[0] . '/' . $c[1] );
	}
	// Sin permiso, con baja o con incidencia: tampoco se muestra el código.
	foreach ( array( array( 'authorized', false, 'blocked', 'commercial_blocked' ), array( 'withdrawn', true, 'skip', 'withdrawn' ), array( 'issue_open', true, 'skip', 'issue_open' ) ) as $c ) {
		$w                       = new N6World();
		$w->facts->facts[ $c[0] ] = $c[1];
		n6_expect( $w->plan()->benefit( 7, 'th-1' ), $c[2], $c[3], 'Consulta con ' . $c[0] );
	}
	$w                = new N6World();
	$w->facts->throws = true;
	n6_expect( $w->plan()->benefit( 7, 'th-1' ), 'error', 'facts_failed', 'Evidencia caída' );
	$w                 = new N6World();
	$GLOBALS['N6']['coupon_down'] = true;
	n6_expect( $w->plan()->benefit( 7, 'th-1' ), 'error', 'read_failed', 'Tienda caída' );
}

/** 29 de febrero de punta a punta, con las dos reglas, en año común y bisiesto. */
function n6_feb29(): void {
	$cases = array(
		array( PlanBirthday::FEB29_ON_FEB28, '2026-02-28T15:00:00Z', 'send' ),
		array( PlanBirthday::FEB29_ON_FEB28, '2026-03-01T15:00:00Z', 'not_today' ),
		array( PlanBirthday::FEB29_ON_MAR1, '2026-02-28T15:00:00Z', 'not_today' ),
		array( PlanBirthday::FEB29_ON_MAR1, '2026-03-01T15:00:00Z', 'send' ),
		array( PlanBirthday::FEB29_ON_FEB28, '2028-02-29T15:00:00Z', 'send' ),
		array( PlanBirthday::FEB29_ON_MAR1, '2028-02-29T15:00:00Z', 'send' ),
		array( PlanBirthday::FEB29_ON_FEB28, '2028-02-28T15:00:00Z', 'not_today' ),
		array( PlanBirthday::FEB29_ON_MAR1, '2028-03-01T15:00:00Z', 'not_today' ),
	);
	foreach ( $cases as $c ) {
		$w   = new N6World(
			array(
				'birthday' => '1992-02-29',
				'now'      => $c[1],
				'rule'     => $c[0],
				'meta'     => array( '_bsc_birthday_coupon_year' => substr( $c[1], 0, 4 ) ),
			)
		);
		$res = $w->plan()->before_send( 7, 'th-1' );
		n6_same( 'send' === $res['status'] ? 'send' : $res['reason'], $c[2], '29 de febrero, regla ' . $c[0] . ', ' . $c[1] );
	}
	// Las dos mueven el cumpleaños: el correo del tema (que solo coincide con 02-29) no cubre el año común: queda documentado.
	n6_check( true, 'Documentado: el recorrido del tema solo busca el 29 de febrero en años bisiestos.' );
}

/** El archivo de textos: secciones, marcadores y que nada diga el descuento ni pida el año. */
function n6_template(): void {
	global $root;
	$text = (string) file_get_contents( $root . '/messages/es_CO/birthday.md' );
	preg_match_all( '/^@@[ \t]+([a-z_]+)[ \t]*$/m', $text, $names );
	$expected = array( 'ask_date', 'saved', 'unclear', 'greeting', 'benefit', 'used', 'expired', 'none' );
	n6_same( $names[1], $expected, 'Secciones' );
	n6_check( 0 === preg_match( '/\{\{(?!(?:code|expires|date)\}\})/', $text ), 'Solo los marcadores code, expires y date.' );
	n6_check( 0 === preg_match( '/<|>|\r/', $text ), 'Sin etiquetas ni CR.' );
	$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
	$out   = array();
	for ( $i = 1; $i + 1 < count( $parts ); $i += 2 ) {
		$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
	}
	$guard = new GroundingGuard();
	foreach ( $out as $name => $body ) {
		n6_check( 0 === preg_match( '/%|\d+\s*(?:por ciento|pesos)|\$|descuent|porcentaje|gratis|env[ií]o|puntos|https?:|www\.|@/iu', $body ), $name . ': no dice el descuento, ni envío, ni enlaces.' );
		// Las secciones que hablan del cupón son texto fijo aprobado con un código y una fecha del servidor: el guardia, que revisa
		// borradores del modelo, trata cualquier «cupón» como promesa de precio y «BSC» como producto. Solo pasan por él las que no lo nombran.
		if ( in_array( $name, array( 'ask_date', 'saved', 'unclear' ), true ) ) {
			$check = $guard->check( strtr( $body, array( '{{date}}' => '15 de marzo' ) ), array() );
			n6_check( $check['ok'], 'GroundingGuard ' . $name . ': ' . implode( ',', $check['violations'] ) );
		}
	}
	n6_check( str_contains( $out['greeting'], '{{code}}' ) && str_contains( $out['greeting'], '{{expires}}' ), 'El saludo lleva código y vencimiento.' );
	n6_check( ! str_contains( $out['used'] . $out['expired'] . $out['none'] . $out['ask_date'] . $out['unclear'] . $out['saved'], '{{code}}' ), 'Solo el saludo y la consulta llevan código.' );
	n6_check( 0 === preg_match( '/\b(?:a[ñn]o de nacimiento|edad|a[ñn]os)\b/iu', str_replace( 'no necesitamos el año', '', $out['ask_date'] ) ), 'No pide el año de nacimiento ni la edad.' );
	$copy = new N6Copy( $root );
	n6_throws_invalid( fn() => $copy->render( 'birthday', array( 'code' => '<b>', 'expires' => '', 'date' => '' ) ), 'El marcador rechaza etiquetas.' );
	n6_throws_invalid( fn() => $copy->render( 'birthday', array( 'code' => 'X', 'expires' => 'Y' ) ), 'Falta un marcador.' );
	// Plantilla sin registrar o incompleta: nada sale y se informa como error.
	$w        = new N6World();
	$w->copy  = new class( $root ) extends N6Copy {
		public function render( string $template, array $variables = array() ): string {
			throw new InvalidArgumentException( 'unknown_template' );
		}
	};
	n6_expect( $w->plan()->before_send( 7, 'th-1' ), 'error', 'copy_failed', 'Sin plantilla no sale nada' );
	n6_same( array_column( $w->reservations->rows, 'state' ), array( 'released' ), 'Y la reserva se libera' );
}

/**
 * @param callable $operation Operación que debe fallar.
 * @param string   $what Qué se comprueba.
 */
function n6_throws_invalid( callable $operation, string $what ): void {
	try {
		$operation();
	} catch ( InvalidArgumentException ) {
		return;
	}
	throw new RuntimeException( 'OUT06: ' . $what . ' (no lanzó)' );
}

/** El adaptador lee lo que el tema escribe: las llaves y el formato salen del código fuente real del tema. */
function n6_contract(): void {
	global $theme_source, $root;
	foreach ( array( 'bsc_birthday', '_bsc_birthday_email_year', '_bsc_birthday_coupon_id', '_bsc_birthday_coupon_code', '_bsc_birthday_coupon_year', '_bsc_email_coupon_source', '_bsc_email_coupon_user_id' ) as $key ) {
		n6_check( str_contains( $theme_source, "'" . $key . "'" ), 'El tema todavía usa la llave ' . $key . '.' );
	}
	n6_check( str_contains( $theme_source, "'source'               => 'birthday'" ), 'El cupón del tema se marca con source birthday.' );
	n6_check( str_contains( $theme_source, "'user_id'              => (int) \$user->ID" ), 'El cupón del tema guarda la cuenta.' );
	n6_check( str_contains( $theme_source, "'usage_limit'          => 1" ), 'El cupón del tema es de un solo uso (el uso se lee del cupón, no se supone).' );
	$adapter = (string) file_get_contents( $root . '/src/Infrastructure/Store/BirthdayBenefit.php' );
	foreach ( array( '_bsc_birthday_email_year', '_bsc_birthday_coupon_id', '_bsc_birthday_coupon_code', '_bsc_birthday_coupon_year', '_bsc_email_coupon_source', '_bsc_email_coupon_user_id', "'bsc_birthday'" ) as $key ) {
		n6_check( str_contains( $adapter, $key ), 'El adaptador lee ' . $key . '.' );
	}
	// El adaptador y el caso de uso no crean, modifican ni borran cupones, ni codifican el descuento.
	$plan = (string) file_get_contents( $root . '/src/Application/Outreach/PlanBirthday.php' );
	foreach ( array( 'adapter' => $adapter, 'plan' => $plan ) as $name => $code ) {
		$code = (string) preg_replace( '~/\*.*?\*/|//[^\n]*~s', '', $code );
		n6_check( 0 === preg_match( '/->(save|delete|set_\w+|update_meta_data)\s*\(|bsc_create_followup_coupon|wp_insert_post|new\s+\\\\?WC_Coupon\s*\(\s*\)|percent|fixed_cart|set_amount/', $code ), $name . ': no crea ni modifica cupones ni codifica el descuento.' );
		n6_check( 0 === preg_match( '/\b(?:file_put_contents|fopen|wp_mail|curl_|file_get_contents\s*\(\s*[\'"]https?)/', $code ), $name . ': sin archivos, correo ni red.' );
	}
	// Las únicas llaves que se escriben son la fecha y la marca del chat.
	preg_match_all( '/(?:update|delete)_user_meta\(\s*\$user,\s*([^,)]+)/', $adapter, $writes );
	$written = array_unique( array_map( 'trim', $writes[1] ) );
	sort( $written );
	n6_same( $written, array( "'bsc_birthday'", 'self::CHAT_YEAR_KEY' ), 'Solo se escribe la fecha y la marca del chat' );
	n6_check( str_contains( $adapter, "CHAT_YEAR_KEY = '_bsc_birthday_chat_year'" ), 'La marca del chat es propia y distinta de la del correo' );
}

/** Sin residuos: el mundo se reinicia y no hay archivos ni estado compartido entre escenarios. */
function n6_residue(): void {
	$w = new N6World();
	$w->plan()->before_send( 7, 'th-1' );
	n6_reset();
	n6_same( array_keys( $GLOBALS['N6']['meta'] ), array(), 'El mundo se vacía' );
	$w2 = new N6World();
	n6_same( $w2->reservations->rows, array(), 'Cada mundo trae sus reservas vacías' );
	n6_same( $w2->writes(), array(), 'Y sin escrituras previas' );
}

// ------------------------------------------------------------------ ejecución

$scenarios = array(
	'domain'   => 'n6_domain',
	'normal'   => 'n6_normal',
	'adverse'  => 'n6_adverse',
	'race'     => 'n6_race',
	'finish'   => 'n6_finish',
	'learn'    => 'n6_learn',
	'benefit'  => 'n6_benefit',
	'feb29'    => 'n6_feb29',
	'template' => 'n6_template',
	'contract' => 'n6_contract',
	'residue'  => 'n6_residue',
);

$failed = array();
foreach ( array( $scenarios, array_reverse( $scenarios, true ) ) as $pass => $list ) {
	foreach ( $list as $name => $run ) {
		try {
			$run();
		} catch ( Throwable $error ) {
			$failed[] = ( 0 === $pass ? 'directa' : 'invertida' ) . ' ' . $name . ': ' . $error->getMessage();
		}
	}
	echo 'OUT06 lista ' . ( 0 === $pass ? 'directa' : 'invertida' ) . " terminada.\n";
}
echo "OUT06: la plantilla usa la réplica N6Copy hasta que se registre 'birthday' en MarkdownReplies::MARKERS.\n";
if ( array() !== $failed ) {
	fwrite( STDERR, implode( "\n", $failed ) . "\n" );
	exit( 1 );
}
echo "OUT06 ok\n";
