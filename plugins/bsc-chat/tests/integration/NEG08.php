<?php
/**
 * Cupón de recuperación por regla (NEG08).
 *
 * `RecoveryCouponRule`, `OfferRecoveryCoupon`, `IssueOffer` y `Offer` reales; la plantilla `messages/es_CO/recovery-coupon.md`
 * es la real. El libro de cupones y presupuesto, el diario de personas con cupón y el reloj son dobles en memoria: no hay
 * WooCommerce, base de datos, red ni archivos escritos, así que no se crea ningún cupón en la base local. Datos sintéticos.
 * Cada escenario crea su mundo y la lista corre directa e invertida.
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

use BSC\Chat\Application\Outreach\IssueOffer;
use BSC\Chat\Application\Outreach\OfferRecoveryCoupon;
use BSC\Chat\Domain\Outreach\Offer;
use BSC\Chat\Domain\Outreach\RecoveryCouponRule;
use BSC\Chat\Infrastructure\Store\CouponIssuer;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Tests\Fakes\FixedClock;

const N8_NOW = '2026-06-10T15:00:00Z';
const N8_H   = 3600;
const N8_D   = 86400;

/**
 * @param bool   $condition Condición.
 * @param string $what Qué se comprueba.
 * @throws RuntimeException Si no se cumple.
 */
function n8_check( bool $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'NEG08: ' . $what );
	}
}

/**
 * @param mixed  $actual Valor recibido.
 * @param mixed  $expected Valor esperado.
 * @param string $what Qué se comprueba.
 */
function n8_same( mixed $actual, mixed $expected, string $what ): void {
	n8_check( $actual === $expected, $what . ' (recibió ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) . ', esperaba ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ')' );
}

/** Instante UTC de un texto. */
function n8_ts( string $iso ): int {
	return ( new DateTimeImmutable( $iso ) )->getTimestamp();
}

// ---------------------------------------------------------------- dobles

/** Compositor con las mismas reglas que `MarkdownReplies`, sobre la plantilla real. */
final class N8Copy implements ReplyComposer {
	public static bool $broken = false;

	public function render( string $template, array $variables = array() ): string {
		if ( self::$broken || 'recovery-coupon' !== $template ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text   = (string) file_get_contents( dirname( __DIR__, 2 ) . '/messages/es_CO/recovery-coupon.md' );
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, array( 'code', 'benefit', 'expires' ), true ) || ! is_string( $value ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		$text = strtr( $text, $values );
		if ( str_contains( $text, '{{' ) ) {
			throw new InvalidArgumentException( 'missing_placeholder' );
		}
		return trim( $text );
	}
}

/** Mundo de un escenario: libro de cupones y presupuesto, diario y reloj. */
final class N8World {
	public FixedClock $clock;
	/** @var array<string,array<string,mixed>> Cupones por código. */
	public array $coupons = array();
	/** @var array<string,int> Pesos comprometidos por campaña. */
	public array $spent = array();
	/** @var array<string,string> Campañas pausadas. */
	public array $paused = array();
	/** @var array<string,array{user:int}> Reservas por campaña|persona. */
	public array $reserved = array();
	/** @var array<int,array<string,array{at:int,code:string}>> Diario: persona → campaña → nota. */
	public array $notes = array();
	/** @var array<int,string> Correos por cuenta. */
	public array $emails            = array();
	public bool $allowed            = true;
	public bool $create_throws      = false;
	public bool $atomic_throws      = false;
	public bool $begin_throws       = false;
	public bool $abort_throws       = false;
	public bool $commit_throws      = false;
	public mixed $begin_garbage     = null;
	public int $creates             = 0;
	public int $aborts              = 0;

	public function __construct() {
		$this->clock = new FixedClock( new DateTimeImmutable( N8_NOW ) );
		for ( $u = 1; $u <= 8; $u++ ) {
			$this->emails[ $u ] = 'clienta' . $u . '@tienda.test';
		}
	}

	public function now(): int {
		return $this->clock->now()->getTimestamp();
	}

	/**
	 * @param array<string,mixed> $override Valores distintos de la regla base.
	 */
	public function rule( array $override = array() ): RecoveryCouponRule {
		$a = array_merge( self::base(), $override );
		return new RecoveryCouponRule( ...array_values( $a ) );
	}

	/** @return array<string,mixed> */
	public static function base(): array {
		return array(
			'id'            => 'recup-carrito',
			'enabled'       => true,
			'kind'          => 'percent',
			'value'         => 15,
			'max_spend'     => 200000,
			'max_discount'  => 30000,
			'budget'        => 90000,
			'period_days'   => 30,
			'valid_days'    => 7,
			'min_gap_hours' => 20,
			'starts_at'     => n8_ts( '2026-06-01T05:00:00Z' ),
			'ends_at'       => n8_ts( '2026-12-31T05:00:00Z' ),
		);
	}

	/** @return array<string,Closure> Libro con la misma forma que `CouponIssuer::ledger()`. */
	public function ledger(): array {
		return array(
			'atomic'   => function ( string $campaign, Closure $work ): mixed {
				if ( $this->atomic_throws ) {
					throw new RuntimeException( 'candado' );
				}
				return $work();
			},
			'existing' => function ( string $campaign, int $user ): ?array {
				$code = $this->code( $campaign, $user );
				return isset( $this->coupons[ $code ] ) ? array(
					'code'       => $code,
					'expires_at' => $this->coupons[ $code ]['expires'],
				) : null;
			},
			'paused'   => fn( string $campaign ): bool => isset( $this->paused[ $campaign ] ),
			'pause'    => function ( string $campaign, string $reason ): bool {
				$this->paused[ $campaign ] = $reason;
				return true;
			},
			'spent'    => fn( string $campaign ): int => $this->spent[ $campaign ] ?? 0,
			'reserve'  => function ( string $campaign, int $user, int $commit, int $budget ): string {
				$k = $campaign . '|' . $user;
				if ( isset( $this->reserved[ $k ] ) ) {
					return 'ok';
				}
				if ( ( $this->spent[ $campaign ] ?? 0 ) + $commit > $budget ) {
					return 'exhausted';
				}
				$this->spent[ $campaign ] = ( $this->spent[ $campaign ] ?? 0 ) + $commit;
				$this->reserved[ $k ]     = array( 'user' => $user );
				return 'ok';
			},
			'release'  => function ( string $campaign, int $user, int $commit ): bool {
				$k = $campaign . '|' . $user;
				if ( isset( $this->reserved[ $k ] ) ) {
					$this->spent[ $campaign ] -= $commit;
					unset( $this->reserved[ $k ] );
				}
				return true;
			},
			'email'    => fn( int $user ): ?string => $this->emails[ $user ] ?? null,
			'create'   => function ( Offer $offer, int $user, string $email, int $expires ): array {
				if ( $this->create_throws ) {
					throw new RuntimeException( 'woocommerce' );
				}
				++$this->creates;
				$code                   = $this->code( $offer->campaign, $user );
				$this->coupons[ $code ] = array(
					'user'        => $user,
					'email'       => $email,
					'expires'     => $expires,
					'usage_limit' => 1,
					'used'        => 0,
					'type'        => $offer->discount_type(),
					'amount'      => $offer->amount(),
					'max_spend'   => $offer->max_spend,
					'individual'  => true,
				);
				return array(
					'code'       => $code,
					'expires_at' => $expires,
				);
			},
		);
	}

	public function code( string $campaign, int $user ): string {
		return 'BSC-' . strtoupper( substr( hash( 'sha256', 'n8|' . $campaign . '|' . $user ), 0, 12 ) );
	}

	/** @return array<string,Closure> Diario con la semántica documentada. */
	public function journal(): array {
		return array(
			'begin'  => function ( int $user, int $at, string $campaign, int $cutoff ): mixed {
				if ( $this->begin_throws ) {
					throw new RuntimeException( 'diario' );
				}
				if ( null !== $this->begin_garbage ) {
					return $this->begin_garbage;
				}
				if ( isset( $this->notes[ $user ][ $campaign ] ) ) {
					return 'same';
				}
				foreach ( $this->notes[ $user ] ?? array() as $note ) {
					if ( $note['at'] > $cutoff ) {
						return 'recent';
					}
				}
				$this->notes[ $user ][ $campaign ] = array(
					'at'   => $at,
					'code' => '',
				);
				return 'new';
			},
			'commit' => function ( int $user, string $campaign, string $code ): void {
				if ( $this->commit_throws ) {
					throw new RuntimeException( 'diario' );
				}
				$this->notes[ $user ][ $campaign ]['code'] = $code;
			},
			'abort'  => function ( int $user, string $campaign ): void {
				++$this->aborts;
				if ( $this->abort_throws ) {
					throw new RuntimeException( 'diario' );
				}
				unset( $this->notes[ $user ][ $campaign ] );
				if ( array() === $this->notes[ $user ] ) {
					unset( $this->notes[ $user ] );
				}
			},
		);
	}

	public function decorator( ?RecoveryCouponRule $rule = null ): OfferRecoveryCoupon {
		$rule ??= $this->rule();
		$issue  = new IssueOffer( $this->ledger(), fn( int $user, string $campaign ): bool => $this->allowed, $this->clock );
		return new OfferRecoveryCoupon( $rule, $issue, new N8Copy(), $this->clock, $this->journal() );
	}

	/** Canje con las reglas que WooCommerce aplica a un cupón de uso único. */
	public function redeem( string $code, int $user, int $at ): string {
		$c = $this->coupons[ $code ] ?? null;
		if ( null === $c ) {
			return 'unknown';
		}
		if ( $c['user'] !== $user || ( $this->emails[ $user ] ?? '' ) !== $c['email'] ) {
			return 'not_yours';
		}
		if ( $at >= $c['expires'] ) {
			return 'expired';
		}
		if ( $c['used'] >= $c['usage_limit'] ) {
			return 'used';
		}
		++$this->coupons[ $code ]['used'];
		return 'ok';
	}
}

/**
 * Recordatorio ya autorizado por `RecoverCart::before_send`.
 *
 * @return array<string,mixed>
 */
function n8_sent(): array {
	return array(
		'status'  => 'send',
		'text'    => 'Hola, dejaste productos en tu carrito. Hoy suman $120.000, y el envío se calcula al finalizar la compra. Si quieres retomarlo, aquí lo tienes: https://tienda.test/carrito/abc',
		'ref'     => 'cart:abc',
		'channel' => 'whatsapp',
		'cart_id' => 'c1',
		'version' => 3,
	);
}

/**
 * Contexto de una persona con el primer mensaje enviado hace 25 horas.
 *
 * @param array<string,mixed> $override Claves distintas.
 * @return array<string,mixed>
 */
function n8_ctx( N8World $w, int $user = 1, array $override = array() ): array {
	return array_merge(
		array(
			'user'          => $user,
			'step'          => 2,
			'first_sent_at' => $w->now() - 25 * N8_H,
			'recovered'     => false,
		),
		$override
	);
}

/** Estado completo del mundo, para comprobar que un caso no dejó rastro. */
function n8_trace( N8World $w ): array {
	return array( $w->coupons, $w->spent, $w->paused, $w->reserved, $w->notes );
}

/** Mundo sin rastro. */
function n8_clean(): array {
	return array( array(), array(), array(), array(), array() );
}

// ---------------------------------------------------------------- escenarios

function n8_normal(): void {
	$w   = new N8World();
	$in  = n8_sent();
	$out = $w->decorator()->decorate( $in, n8_ctx( $w ) );
	n8_same( $out['coupon']['status'], 'added', 'el segundo mensaje recibe el cupón' );
	n8_same( $out['status'], 'send', 'el recordatorio sigue siendo un envío' );
	n8_check( str_starts_with( $out['text'], $in['text'] ), 'el texto original va primero e intacto' );
	$code = $out['coupon']['code'];
	n8_check( 1 === preg_match( '/^BSC-[0-9A-F]{12}$/D', $code ), 'código con la forma esperada' );
	n8_check( str_contains( $out['text'], $code ), 'el texto lleva el código' );
	n8_check( str_contains( $out['text'], '15 % de descuento en compras de hasta $200.000' ), 'el texto dice el beneficio' );
	n8_check( str_contains( $out['text'], 'Vence el 17/06/2026' ), 'vence a los 7 días (hora de Bogotá)' );
	n8_check( str_contains( $out['text'], 'un solo uso' ), 'el texto dice que es de un solo uso' );
	foreach ( array( 'ref', 'channel', 'cart_id', 'version' ) as $key ) {
		n8_same( $out[ $key ], $in[ $key ], 'conserva ' . $key );
	}
	// Un cupón de uso único, personal, que vence, con el descuento de la regla y cargado al presupuesto.
	$c = $w->coupons[ $code ];
	n8_same( array( $c['usage_limit'], $c['individual'], $c['type'], $c['amount'], $c['max_spend'] ), array( 1, true, 'percent', '15', 200000 ), 'cupón de uso único con el descuento de la regla' );
	n8_same( $c['expires'], $w->now() + 7 * N8_D, 'vencimiento' );
	n8_same( $w->spent, array( 'recup-carrito-p0' => 30000 ), 'compromiso en el presupuesto' );
	n8_same( $w->redeem( $code, 2, $w->now() ), 'not_yours', 'otra persona no lo canjea' );
	n8_same( $w->redeem( $code, 1, $w->now() + 1 ), 'ok', 'su dueña lo canjea' );
	n8_same( $w->redeem( $code, 1, $w->now() + 2 ), 'used', 'no se canjea dos veces' );
	n8_same( $w->notes[1]['recup-carrito-p0']['code'], $code, 'la nota guarda el código' );

	// Cupón de monto fijo.
	$w   = new N8World();
	$out = $w->decorator(
		$w->rule(
			array(
				'kind'         => 'fixed',
				'value'        => 20000,
				'max_spend'    => 0,
				'max_discount' => 20000,
				'budget'       => 40000,
			)
		)
	)->decorate( n8_sent(), n8_ctx( $w ) );
	n8_check( str_contains( $out['text'], '$20.000 de descuento' ), 'monto fijo' );
	n8_same( array( $w->coupons[ $out['coupon']['code'] ]['type'], $w->coupons[ $out['coupon']['code'] ]['amount'] ), array( 'fixed_cart', '20000' ), 'cupón fijo' );
}

function n8_not_eligible(): void {
	$w = new N8World();
	$d = $w->decorator();
	foreach ( array(
		'primer mensaje'      => array( n8_ctx( $w, 1, array( 'step' => 1 ) ), 'not_second' ),
		'tercer mensaje'      => array( n8_ctx( $w, 1, array( 'step' => 3 ) ), 'not_second' ),
		'sin primer envío'    => array( n8_ctx( $w, 1, array( 'first_sent_at' => null ) ), 'first_missing' ),
		'primer envío 0'      => array( n8_ctx( $w, 1, array( 'first_sent_at' => 0 ) ), 'first_missing' ),
		'demasiado pronto'    => array( n8_ctx( $w, 1, array( 'first_sent_at' => $w->now() - 19 * N8_H ) ), 'too_soon' ),
		'primer envío futuro' => array( n8_ctx( $w, 1, array( 'first_sent_at' => $w->now() + N8_H ) ), 'too_soon' ),
		'ya recuperado'       => array( n8_ctx( $w, 1, array( 'recovered' => true ) ), 'recovered' ),
		'recuperado dudoso'   => array( n8_ctx( $w, 1, array( 'recovered' => 'no' ) ), 'error' ),
		'recuperado ausente'  => array( array_diff_key( n8_ctx( $w ), array( 'recovered' => 1 ) ), 'error' ),
		'paso como texto'     => array( n8_ctx( $w, 1, array( 'step' => '2' ) ), 'error' ),
		'cuenta 0'            => array( n8_ctx( $w, 0 ), 'invalid_user' ),
		'cuenta como texto'   => array( n8_ctx( $w, 1, array( 'user' => '1' ) ), 'invalid_user' ),
	) as $name => $case ) {
		$before = n8_trace( $w );
		$out    = $d->decorate( n8_sent(), $case[0] );
		n8_same( array( $out['coupon']['status'], $out['coupon']['reason'] ), array( 'none', $case[1] ), $name );
		n8_same( $out['text'], n8_sent()['text'], $name . ': el texto no cambia' );
		n8_same( n8_trace( $w ), $before, $name . ': sin rastro' );
	}
	// Justo en el límite de la espera sí cumple.
	$out = $d->decorate( n8_sent(), n8_ctx( $w, 1, array( 'first_sent_at' => $w->now() - 20 * N8_H ) ) );
	n8_same( $out['coupon']['status'], 'added', 'a la hora exacta de la espera' );

	// El recordatorio que no puede salir no recibe cupón.
	$w = new N8World();
	foreach ( array( 'blocked', 'cancelled', 'error' ) as $status ) {
		$out = $w->decorator()->decorate( array_merge( n8_sent(), array( 'status' => $status ) ), n8_ctx( $w ) );
		n8_same( array( $out['coupon']['reason'], $out['status'] ), array( 'not_sendable', $status ), $status );
	}
	foreach ( array( '', '   ' ) as $text ) {
		n8_same( $w->decorator()->decorate( array_merge( n8_sent(), array( 'text' => $text ) ), n8_ctx( $w ) )['coupon']['reason'], 'not_sendable', 'texto vacío' );
	}
	n8_same( $w->decorator()->decorate( array( 'status' => 'send' ), n8_ctx( $w ) )['coupon']['reason'], 'not_sendable', 'sin texto' );
	n8_same( n8_trace( $w ), n8_clean(), 'nada emitido' );

	// Regla apagada o fuera de su ventana.
	$w = new N8World();
	foreach ( array(
		'apagada'   => $w->rule( array( 'enabled' => false ) ),
		'sin abrir' => $w->rule(
			array(
				'starts_at' => $w->now() + N8_D,
				'ends_at'   => $w->now() + 40 * N8_D,
			)
		),
		'cerrada'   => $w->rule(
			array(
				'starts_at' => $w->now() - 40 * N8_D,
				'ends_at'   => $w->now(),
			)
		),
	) as $name => $rule ) {
		$out = $w->decorator( $rule )->decorate( n8_sent(), n8_ctx( $w ) );
		n8_same( array( $out['coupon']['reason'], $out['text'] ), array( 'rule_off', n8_sent()['text'] ), $name );
	}
	n8_same( n8_trace( $w ), n8_clean(), 'regla apagada: sin rastro' );
}

function n8_period(): void {
	$w     = new N8World();
	$first = $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
	$code  = $first['coupon']['code'];
	// Repetir en el mismo periodo devuelve el mismo cupón y no gasta otra vez.
	$again = $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
	n8_same( array( $again['coupon']['status'], $again['coupon']['code'] ), array( 'added', $code ), 'el mismo cupón en el mismo periodo' );
	n8_same( array( $w->spent['recup-carrito-p0'], $w->creates ), array( 30000, 1 ), 'no se gasta ni se crea otro' );
	n8_same( count( $w->coupons ), 1, 'un solo cupón' );

	// Dentro de los 30 días, aunque ya sea otro periodo: no recibe otro.
	$w->clock->set( new DateTimeImmutable( '2026-07-02T15:00:00Z' ) ); // Periodo 1, 22 días después.
	$denied = $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
	n8_same( array( $denied['coupon']['status'], $denied['coupon']['reason'], $denied['text'] ), array( 'none', 'period_limit', n8_sent()['text'] ), 'quien ya recibió uno en el periodo no recibe otro' );
	n8_same( count( $w->coupons ), 1, 'no se creó otro' );
	n8_same( $w->spent, array( 'recup-carrito-p0' => 30000 ), 'ni se gastó' );
	n8_check( ! isset( $w->notes[1]['recup-carrito-p1'] ), 'ni se anotó' );

	// Otra persona sí.
	$other = $w->decorator()->decorate( n8_sent(), n8_ctx( $w, 2 ) );
	n8_same( $other['coupon']['status'], 'added', 'otra persona recibe el suyo' );
	n8_check( $other['coupon']['code'] !== $code, 'con otro código' );

	// Pasado el periodo configurado, vuelve a poder recibir uno, con otro código y otro presupuesto.
	$w->clock->set( new DateTimeImmutable( '2026-07-11T15:00:00Z' ) ); // 31 días después.
	$next = $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
	n8_same( $next['coupon']['status'], 'added', 'pasado el periodo recibe otro' );
	n8_check( $next['coupon']['code'] !== $code, 'código nuevo' );
	n8_same( $w->spent['recup-carrito-p1'], 60000, 'presupuesto del periodo nuevo (dos personas)' );
	n8_same( $w->spent['recup-carrito-p0'], 30000, 'el del periodo anterior no cambia' );
	n8_same( $w->redeem( $code, 1, $w->now() ), 'expired', 'el viejo venció por su vigencia' );

	// Notas de otros procesos o de otras campañas.
	$w                               = new N8World();
	$w->notes[1]['recup-carrito-p9'] = array(
		'at'   => $w->now() - 10 * N8_D,
		'code' => 'BSC-OTRO',
	);
	n8_same( $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) )['coupon']['reason'], 'period_limit', 'nota reciente de otra campaña' );
	$w->notes[1]['recup-carrito-p9']['at'] = $w->now() - 31 * N8_D;
	n8_same( $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) )['coupon']['status'], 'added', 'nota ya fuera del periodo' );
}

function n8_budget(): void {
	$w     = new N8World();
	$d     = $w->decorator(); // 90.000 de presupuesto, 30.000 por cupón: caben tres.
	$codes = array();
	for ( $u = 1; $u <= 3; $u++ ) {
		$out = $d->decorate( n8_sent(), n8_ctx( $w, $u ) );
		n8_same( $out['coupon']['status'], 'added', 'persona ' . $u );
		$codes[ $u ] = $out['coupon']['code'];
	}
	n8_same( $w->spent['recup-carrito-p0'], 90000, 'presupuesto agotado' );
	$fourth = $d->decorate( n8_sent(), n8_ctx( $w, 4 ) );
	n8_same( array( $fourth['coupon']['status'], $fourth['coupon']['reason'], $fourth['text'], $fourth['status'] ), array( 'none', 'budget', n8_sent()['text'], 'send' ), 'sin presupuesto el recordatorio sale sin cupón' );
	n8_check( ! isset( $w->notes[4] ), 'la nota de la cuarta se retiró' );
	n8_same( $w->spent['recup-carrito-p0'], 90000, 'no se pasa del tope' );
	n8_same( count( $w->coupons ), 3, 'solo tres cupones' );
	// La campaña quedó pausada; quienes ya tienen su cupón lo siguen recibiendo igual.
	n8_check( isset( $w->paused['recup-carrito-p0'] ), 'campaña pausada' );
	n8_same( $d->decorate( n8_sent(), n8_ctx( $w, 2 ) )['coupon']['code'], $codes[2], 'quien ya lo tiene lo conserva' );
	// Un periodo nuevo trae presupuesto nuevo.
	$w->clock->set( new DateTimeImmutable( '2026-07-12T15:00:00Z' ) );
	$late = $w->decorator()->decorate( n8_sent(), n8_ctx( $w, 4 ) );
	n8_same( $late['coupon']['status'], 'added', 'periodo nuevo, presupuesto nuevo' );
	n8_same( $w->spent['recup-carrito-p1'], 30000, 'su propio compromiso' );
	// 100 intentos con presupuesto para tres: exactamente tres.
	$w     = new N8World();
	$added = 0;
	for ( $u = 1; $u <= 100; $u++ ) {
		$w->emails[ $u ] = 'x' . $u . '@tienda.test';
		$added          += 'added' === $w->decorator()->decorate( n8_sent(), n8_ctx( $w, $u ) )['coupon']['status'] ? 1 : 0;
	}
	n8_same( array( $added, $w->spent['recup-carrito-p0'] ), array( 3, 90000 ), '100 intentos, tres cupones' );
}

function n8_rule(): void {
	$w    = new N8World();
	$base = N8World::base();
	n8_check( $w->rule()->offer_at( $w->now() ) instanceof Offer, 'la regla válida construye' );
	foreach ( array(
		'tope de descuento por cupón'    => array( array( 'max_discount' => 29999 ), 'max_discount' ),
		'porcentaje sobre la cota'       => array(
			array(
				'value'        => 31,
				'max_discount' => 99999,
				'budget'       => 400000,
			),
			'value',
		),
		'descuento fijo sobre la cota'   => array(
			array(
				'kind'         => 'fixed',
				'value'        => 200001,
				'max_spend'    => 0,
				'max_discount' => 300000,
				'budget'       => 400000,
			),
			'value',
		),
		'tipo envío gratis'              => array( array( 'kind' => 'free_shipping' ), 'kind' ),
		'tipo regalo'                    => array( array( 'kind' => 'gift' ), 'kind' ),
		'tipo puntos'                    => array( array( 'kind' => 'double_points' ), 'kind' ),
		'presupuesto menor que un cupón' => array( array( 'budget' => 29999 ), 'budget' ),
		'periodo corto'                  => array( array( 'period_days' => 6 ), 'period_days' ),
		'periodo largo'                  => array( array( 'period_days' => 366 ), 'period_days' ),
		'vigencia 0'                     => array( array( 'valid_days' => 0 ), 'valid_days' ),
		'vigencia larga'                 => array( array( 'valid_days' => 31 ), 'valid_days' ),
		'espera 0'                       => array( array( 'min_gap_hours' => 0 ), 'min_gap_hours' ),
		'espera larga'                   => array( array( 'min_gap_hours' => 169 ), 'min_gap_hours' ),
		'identificador corto'            => array( array( 'id' => 'abc' ), 'id' ),
		'identificador con espacio'      => array( array( 'id' => 'recup carrito' ), 'id' ),
		'ventana invertida'              => array( array( 'ends_at' => n8_ts( '2026-05-01T00:00:00Z' ) ), 'window' ),
		'tope de descuento 0'            => array( array( 'max_discount' => 0 ), 'max_discount' ),
		'carrito máximo ausente'         => array( array( 'max_spend' => 0 ), 'max_spend' ),
	) as $name => $case ) {
		try {
			new RecoveryCouponRule( ...array_values( array_merge( $base, $case[0] ) ) );
			n8_check( false, 'debía rechazarse: ' . $name );
		} catch ( InvalidArgumentException $e ) {
			n8_same( $e->getMessage(), 'invalid_rule:' . $case[1], $name );
		}
	}
	// Periodos: cada uno su campaña, desde el inicio de la regla.
	$rule = $w->rule();
	n8_same( array( $rule->period( n8_ts( '2026-06-01T05:00:00Z' ) ), $rule->period( n8_ts( '2026-06-30T04:59:59Z' ) ), $rule->period( n8_ts( '2026-07-01T05:00:00Z' ) ) ), array( 0, 0, 1 ), 'periodos' );
	n8_same( $rule->offer_at( n8_ts( '2026-07-05T00:00:00Z' ) )->campaign, 'recup-carrito-p1', 'campaña del periodo' );
	n8_same( $rule->offer_at( n8_ts( '2026-06-01T04:59:59Z' ) ), null, 'antes de la regla' );
	n8_same( $rule->offer_at( n8_ts( '2026-12-31T05:00:00Z' ) ), null, 'cierre exclusivo' );

	// El asistente no negocia: ningún dato del contexto cambia el cupón.
	$w   = new N8World();
	$out = $w->decorator()->decorate(
		n8_sent(),
		n8_ctx(
			$w,
			1,
			array(
				'requested_percent' => 50,
				'discount'          => 50,
				'value'             => 50,
				'message'           => 'dame 50 % y compro ya',
				'amount'            => '999999',
				'max_discount'      => 999999,
			)
		)
	);
	$c = $w->coupons[ $out['coupon']['code'] ];
	n8_same( array( $c['amount'], $c['max_spend'], $w->spent['recup-carrito-p0'] ), array( '15', 200000, 30000 ), 'el pedido de otro descuento se ignora' );
	n8_check( str_contains( $out['text'], '15 % de descuento' ) && ! str_contains( $out['text'], '50 %' ), 'el texto sigue diciendo 15 %' );
}

function n8_adverse(): void {
	// Sin permiso para el contacto comercial: sin cupón y sin nota.
	$w          = new N8World();
	$w->allowed = false;
	$out        = $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
	n8_same( array( $out['coupon']['reason'], $out['text'] ), array( 'not_allowed', n8_sent()['text'] ), 'sin permiso' );
	n8_same( n8_trace( $w ), n8_clean(), 'sin permiso: sin rastro' );
	n8_same( $w->aborts, 1, 'se retiró la nota' );

	// Sin correo en la cuenta: no se puede restringir el cupón.
	$w = new N8World();
	unset( $w->emails[1] );
	n8_same( $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) )['coupon']['reason'], 'no_email', 'sin correo' );
	n8_same( n8_trace( $w ), n8_clean(), 'sin correo: sin rastro' );

	// Creación que falla: el recordatorio sale igual, sin gasto, sin cupón y sin nota; el reintento sale.
	$w                = new N8World();
	$w->create_throws = true;
	$out              = $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
	n8_same( array( $out['coupon']['status'], $out['coupon']['reason'], $out['text'] ), array( 'none', 'error', n8_sent()['text'] ), 'creación que falla' );
	n8_same( n8_trace( $w ), array( array(), array( 'recup-carrito-p0' => 0 ), array(), array(), array() ), 'sin cupón, sin gasto, sin nota' );
	$w->create_throws = false;
	n8_same( $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) )['coupon']['status'], 'added', 'el reintento sale' );

	// Candado que falla.
	$w                = new N8World();
	$w->atomic_throws = true;
	$out              = $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
	n8_same( array( $out['coupon']['reason'], $out['text'], count( $w->coupons ), $w->notes ), array( 'error', n8_sent()['text'], 0, array() ), 'candado caído' );

	// Diario que falla o responde cualquier cosa: el recordatorio sale sin cupón y no se emite nada.
	$w               = new N8World();
	$w->begin_throws = true;
	$out             = $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
	n8_same( array( $out['coupon']['reason'], $out['text'], count( $w->coupons ) ), array( 'error', n8_sent()['text'], 0 ), 'diario caído' );
	foreach ( array( 'maybe', 1, true, array(), '' ) as $garbage ) {
		$w                = new N8World();
		$w->begin_garbage = $garbage;
		$out              = $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
		n8_same( array( $out['coupon']['reason'], count( $w->coupons ) ), array( 'error', 0 ), 'respuesta rara del diario' );
	}
	// Un abort que falla no se propaga.
	$w               = new N8World();
	$w->allowed      = false;
	$w->abort_throws = true;
	n8_same( $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) )['coupon']['reason'], 'not_allowed', 'abort que falla no cambia el resultado' );
	// Si falla la confirmación no se quita el cupón ni la nota.
	$w                = new N8World();
	$w->commit_throws = true;
	$out              = $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
	n8_same( $out['coupon']['status'], 'added', 'confirmación caída: el cupón sale' );
	n8_check( isset( $w->notes[1]['recup-carrito-p0'] ), 'la nota se queda y sigue contando' );

	// Plantilla rota: nada se emite.
	$w              = new N8World();
	N8Copy::$broken = true;
	$out            = $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
	N8Copy::$broken = false;
	n8_same( array( $out['coupon']['reason'], $out['text'] ), array( 'template_unavailable', n8_sent()['text'] ), 'plantilla rota' );
	n8_same( n8_trace( $w ), n8_clean(), 'plantilla rota: sin rastro' );

	// Mensaje demasiado largo con el cupón: se envía sin cupón antes de emitir.
	$w   = new N8World();
	$out = $w->decorator()->decorate( array_merge( n8_sent(), array( 'text' => str_repeat( 'a', 1400 ) ) ), n8_ctx( $w ) );
	n8_same( $out['coupon']['reason'], 'too_long', 'texto largo' );
	n8_same( n8_trace( $w ), n8_clean(), 'texto largo: sin rastro' );

	// Un diario mal formado se rechaza al construir.
	try {
		new OfferRecoveryCoupon( $w->rule(), new IssueOffer( $w->ledger(), static fn(): bool => true, $w->clock ), new N8Copy(), $w->clock, array( 'begin' => static fn() => 'new' ) );
		n8_check( false, 'un diario incompleto debe rechazarse' );
	} catch ( InvalidArgumentException $e ) {
		n8_same( $e->getMessage(), 'journal_incomplete', 'diario incompleto' );
	}
}

function n8_race(): void {
	// Dos procesos para la misma persona: un solo cupón y un solo gasto.
	$w = new N8World();
	$a = $w->decorator();
	$b = $w->decorator();
	$x = $a->decorate( n8_sent(), n8_ctx( $w ) );
	$y = $b->decorate( n8_sent(), n8_ctx( $w ) );
	n8_same( $x['coupon']['code'], $y['coupon']['code'], 'mismo código' );
	n8_same( array( $w->creates, $w->spent['recup-carrito-p0'], count( $w->coupons ) ), array( 1, 30000, 1 ), 'un cupón, un gasto' );

	// La nota ya existe porque otro proceso la tomó y aún no emitió: este emite el mismo cupón sin duplicar.
	$w = new N8World();
	$w->journal()['begin']( 1, $w->now(), 'recup-carrito-p0', $w->now() - 30 * N8_D );
	$out = $w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
	n8_same( array( $out['coupon']['status'], $w->creates, $w->spent['recup-carrito-p0'] ), array( 'added', 1, 30000 ), 'nota ajena del mismo periodo' );
	// Y si la emisión falla, la nota ajena no se retira.
	$w = new N8World();
	$w->journal()['begin']( 1, $w->now(), 'recup-carrito-p0', $w->now() - 30 * N8_D );
	$w->create_throws = true;
	$w->decorator()->decorate( n8_sent(), n8_ctx( $w ) );
	n8_check( isset( $w->notes[1]['recup-carrito-p0'] ) && 0 === $w->aborts, 'no retira la nota de otro proceso' );
}

function n8_contract(): void {
	$root  = dirname( __DIR__, 2 );
	$strip = static function ( string $code ): string {
		$out = '';
		foreach ( token_get_all( $code ) as $t ) {
			$out .= is_array( $t ) && in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ? '' : ( is_array( $t ) ? $t[1] : $t );
		}
		return $out;
	};
	foreach ( array( '/src/Domain/Outreach/RecoveryCouponRule.php', '/src/Application/Outreach/OfferRecoveryCoupon.php' ) as $file ) {
		$src = $strip( (string) file_get_contents( $root . $file ) );
		foreach ( array( 'WC_Coupon', 'wc_', 'get_option', 'update_option', 'wpdb', 'wp_mail', 'file_put_contents', 'curl_', 'wp_remote', 'fopen' ) as $needle ) {
			n8_check( ! str_contains( $src, $needle ), $file . ' no usa ' . $needle );
		}
		n8_check( ! str_contains( $src, 'Infrastructure' ), $file . ' no conoce la infraestructura' );
	}
	// El doble de libro tiene las mismas funciones que el adaptador real.
	$real = ( new CouponIssuer( str_repeat( 's', 32 ), static fn( string $r, Closure $w ): mixed => $w() ) )->ledger();
	$w    = new N8World();
	$a    = array_keys( $real );
	$b    = array_keys( $w->ledger() );
	sort( $a );
	sort( $b );
	n8_same( $b, $a, 'el libro de prueba tiene la forma de CouponIssuer::ledger()' );
	// La regla solo lee tres claves del contexto.
	$rule = (string) file_get_contents( $root . '/src/Domain/Outreach/RecoveryCouponRule.php' );
	preg_match_all( '/\$context\[\s*\'([a-z_]+)\'/', $rule, $m );
	n8_same( array_values( array_unique( $m[1] ) ), array( 'step', 'first_sent_at', 'recovered' ), 'claves leídas del contexto' );
	// La plantilla: una sección, tres marcadores, sin negociación.
	$tpl = (string) file_get_contents( $root . '/messages/es_CO/recovery-coupon.md' );
	preg_match_all( '/^@@[ \t]+([a-z_]+)[ \t]*$/m', $tpl, $sections );
	n8_same( $sections[1], array( 'coupon' ), 'sección de la plantilla' );
	preg_match_all( '/\{\{([a-z_]+)\}\}/', $tpl, $markers );
	n8_same( $markers[1], array( 'code', 'benefit', 'expires' ), 'marcadores de la plantilla' );
	n8_check( ! str_contains( $tpl, '<' ) && ! str_contains( $tpl, '>' ), 'plantilla sin etiquetas' );
	$body = strtolower( substr( $tpl, (int) strpos( $tpl, '@@ coupon' ) ) );
	foreach ( array( 'negoci', 'regate', 'mejor precio', 'más descuento', 'pídenos', 'escríbenos', 'responde' ) as $word ) {
		n8_check( ! str_contains( $body, $word ), 'la plantilla no invita a negociar: ' . $word );
	}
	n8_check( str_contains( $body, 'no se puede cambiar' ), 'la plantilla dice que el cupón no cambia' );
	$module = (string) file_get_contents( $root . '/src/Module.php' );
	n8_check( ! str_contains( $module, 'OfferRecoveryCoupon' ) && ! str_contains( $module, 'RecoveryCouponRule' ), 'aún no conectado en Module' );
}

function n8_residue(): void {
	$w = new N8World();
	n8_same( n8_trace( $w ), n8_clean(), 'el mundo arranca vacío' );
	n8_same( array( $w->creates, $w->aborts ), array( 0, 0 ), 'sin contadores heredados' );
}

// ---------------------------------------------------------------- ejecución

$scenarios = array(
	'normal'       => 'n8_normal',
	'not_eligible' => 'n8_not_eligible',
	'period'       => 'n8_period',
	'budget'       => 'n8_budget',
	'rule'         => 'n8_rule',
	'adverse'      => 'n8_adverse',
	'race'         => 'n8_race',
	'contract'     => 'n8_contract',
	'residue'      => 'n8_residue',
);

try {
	foreach ( array( $scenarios, array_reverse( $scenarios, true ) ) as $order ) {
		foreach ( $order as $fn ) {
			N8Copy::$broken = false;
			$fn();
		}
	}
	echo "NEG08 OK\n";
} catch ( Throwable $e ) {
	fwrite( STDERR, $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
	exit( 1 );
}
