<?php
/**
 * Oferta de campaña (MKT12).
 *
 * `Offer`, `IssueOffer` y `CouponIssuer` reales. WordPress y WooCommerce son dobles en memoria: opciones, usuarios y un
 * `WC_Coupon` con `set_*`, `save`, `delete` y lectura, más una función `m12_redeem()` que imita las reglas de canje de
 * WooCommerce (existe, vence, uso agotado, correo, carrito máximo, producto). Datos sintéticos, sin red, sin base de datos y
 * sin archivos escritos: no crea ningún cupón en la base local. Cada escenario crea su mundo y la lista corre directa e
 * invertida.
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
use BSC\Chat\Domain\Outreach\Offer;
use BSC\Chat\Infrastructure\Store\CouponIssuer;
use BSC\Chat\Tests\Fakes\FixedClock;

const M12_NOW    = '2026-06-10T15:00:00Z';
const M12_SECRET = 'secreto-de-prueba-0123456789-abcdefghij';
const M12_DAY    = 86400;

/**
 * @param bool   $condition Condición.
 * @param string $what Qué se comprueba.
 * @throws RuntimeException Si no se cumple.
 */
function m12_check( bool $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'MKT12: ' . $what );
	}
}

/**
 * @param mixed  $actual Valor recibido.
 * @param mixed  $expected Valor esperado.
 * @param string $what Qué se comprueba.
 */
function m12_same( mixed $actual, mixed $expected, string $what ): void {
	m12_check( $actual === $expected, $what . ' (recibió ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) . ', esperaba ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ')' );
}

// ---------------------------------------------------------------- dobles de WordPress y WooCommerce

/** Mundo global de los dobles: cada escenario lo reinicia. */
function m12_reset(): void {
	$GLOBALS['M12'] = array(
		'options'      => array(),
		'users'        => array(),
		'coupons'      => array(),
		'next_id'      => 1,
		'lock_depth'   => 0,
		'spent_writes' => array(),
		'fault'        => array(),
		'saves'        => 0,
		'deletes'      => 0,
	);
}

/**
 * @param string $name Falla.
 */
function m12_fault( string $name ): bool {
	return isset( $GLOBALS['M12']['fault'][ $name ] ) && false !== $GLOBALS['M12']['fault'][ $name ];
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $key, mixed $default = false ): mixed {
		return array_key_exists( $key, $GLOBALS['M12']['options'] ) ? $GLOBALS['M12']['options'][ $key ] : $default;
	}
	function update_option( string $key, mixed $value, mixed $autoload = null ): bool {
		if ( m12_fault( 'options_frozen' ) ) {
			return false;
		}
		if ( str_contains( $key, 'spent_' ) ) {
			$GLOBALS['M12']['spent_writes'][] = $GLOBALS['M12']['lock_depth'];
		}
		$GLOBALS['M12']['options'][ $key ] = $value;
		return true;
	}
	function add_option( string $key, mixed $value = '', string $deprecated = '', mixed $autoload = null ): bool {
		if ( m12_fault( 'add_fails' ) || array_key_exists( $key, $GLOBALS['M12']['options'] ) ) {
			return false;
		}
		$GLOBALS['M12']['options'][ $key ] = $value;
		return true;
	}
	function delete_option( string $key ): bool {
		unset( $GLOBALS['M12']['options'][ $key ] );
		return true;
	}
	function get_userdata( int $user ): object|false {
		return isset( $GLOBALS['M12']['users'][ $user ] ) ? (object) array( 'user_email' => $GLOBALS['M12']['users'][ $user ] ) : false;
	}
	function is_email( string $email ): bool {
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
	}
	function wc_format_coupon_code( string $code ): string {
		return strtolower( trim( $code ) ); // WooCommerce guarda los códigos en minúsculas.
	}
	function wc_get_coupon_id_by_code( string $code ): int {
		foreach ( $GLOBALS['M12']['coupons'] as $id => $row ) {
			if ( $row['code'] === wc_format_coupon_code( $code ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/** Doble de `WC_Coupon` con la parte de la API que usa el adaptador. */
	class WC_Coupon {
		/** @var array<string,mixed> */
		private array $row = array(
			'id'       => 0,
			'code'     => '',
			'type'     => 'fixed_cart',
			'amount'   => '0',
			'indiv'    => false,
			'free'     => false,
			'limit'    => 0,
			'per_user' => 0,
			'emails'   => array(),
			'expires'  => null,
			'max'      => '',
			'products' => array(),
			'x_items'  => 0,
			'meta'     => array(),
			'used'     => 0,
		);
		public function __construct( int $id = 0 ) {
			if ( m12_fault( 'wc_down' ) ) {
				throw new RuntimeException( 'woocommerce_down' );
			}
			if ( $id > 0 ) {
				$this->row = $GLOBALS['M12']['coupons'][ $id ] ?? $this->row;
			}
		}
		public function set_code( string $v ): void {
			$this->row['code'] = wc_format_coupon_code( $v );
		}
		public function set_description( string $v ): void {}
		public function set_discount_type( string $v ): void {
			$this->row['type'] = $v;
		}
		public function set_amount( string $v ): void {
			$this->row['amount'] = $v;
		}
		public function set_individual_use( bool $v ): void {
			$this->row['indiv'] = $v;
		}
		public function set_free_shipping( bool $v ): void {
			$this->row['free'] = $v;
		}
		public function set_usage_limit( int $v ): void {
			$this->row['limit'] = $v;
		}
		public function set_usage_limit_per_user( int $v ): void {
			$this->row['per_user'] = $v;
		}
		/** @param list<string> $v */
		public function set_email_restrictions( array $v ): void {
			$this->row['emails'] = $v;
		}
		public function set_date_expires( int $v ): void {
			$this->row['expires'] = $v;
		}
		public function set_maximum_amount( string $v ): void {
			$this->row['max'] = $v;
		}
		/** @param list<int> $v */
		public function set_product_ids( array $v ): void {
			$this->row['products'] = $v;
		}
		public function set_limit_usage_to_x_items( int $v ): void {
			$this->row['x_items'] = $v;
		}
		public function update_meta_data( string $k, mixed $v ): void {
			$this->row['meta'][ $k ] = $v;
		}
		public function save(): int {
			if ( m12_fault( 'save_throws' ) ) {
				throw new RuntimeException( 'save_failed' );
			}
			if ( 0 === $this->row['id'] ) {
				$this->row['id'] = $GLOBALS['M12']['next_id']++;
			}
			$stored = $this->row;
			if ( m12_fault( 'corrupt_limit' ) ) {
				$stored['limit'] = 0; // WooCommerce guardó «sin límite»: el adaptador debe notarlo.
			}
			if ( m12_fault( 'corrupt_email' ) ) {
				$stored['emails'] = array();
			}
			if ( m12_fault( 'corrupt_expiry' ) ) {
				$stored['expires'] = null;
			}
			$GLOBALS['M12']['coupons'][ $this->row['id'] ] = $stored;
			++$GLOBALS['M12']['saves'];
			if ( m12_fault( 'save_then_throw' ) ) {
				throw new RuntimeException( 'late_failure' );
			}
			return (int) $this->row['id'];
		}
		public function delete( bool $force = false ): bool {
			if ( m12_fault( 'delete_throws' ) ) {
				throw new RuntimeException( 'delete_failed' );
			}
			unset( $GLOBALS['M12']['coupons'][ $this->row['id'] ] );
			++$GLOBALS['M12']['deletes'];
			return true;
		}
		public function get_id(): int {
			return (int) $this->row['id'];
		}
		public function get_code(): string {
			return (string) $this->row['code'];
		}
		public function get_discount_type(): string {
			return (string) $this->row['type'];
		}
		public function get_amount(): string {
			return (string) $this->row['amount'];
		}
		public function get_individual_use(): bool {
			return (bool) $this->row['indiv'];
		}
		public function get_free_shipping(): bool {
			return (bool) $this->row['free'];
		}
		public function get_usage_limit(): int {
			return (int) $this->row['limit'];
		}
		public function get_usage_limit_per_user(): int {
			return (int) $this->row['per_user'];
		}
		/** @return list<string> */
		public function get_email_restrictions(): array {
			return (array) $this->row['emails'];
		}
		public function get_date_expires(): ?object {
			$at = $this->row['expires'];
			return null === $at ? null : new class( (int) $at ) {
				public function __construct( private int $at ) {}
				public function getTimestamp(): int {
					return $this->at;
				}
			};
		}
		public function get_meta( string $k ): mixed {
			return $this->row['meta'][ $k ] ?? '';
		}
	}
}

/**
 * Canje en el checkout, con las reglas de WooCommerce (el doble no es WooCommerce: ver la evidencia).
 *
 * @param string $code Código escrito.
 * @param string $email Correo del comprador.
 * @param int    $now Segundos UTC.
 * @param int    $subtotal Subtotal del carrito en pesos.
 * @param int[]  $products Productos del carrito.
 * @return array{ok:bool,why:string}
 */
function m12_redeem( string $code, string $email, int $now, int $subtotal = 50000, array $products = array() ): array {
	$id = wc_get_coupon_id_by_code( $code );
	if ( $id < 1 ) {
		return array(
			'ok'  => false,
			'why' => 'unknown',
		);
	}
	$row = &$GLOBALS['M12']['coupons'][ $id ];
	$why = '';
	if ( null !== $row['expires'] && $now > $row['expires'] ) {
		$why = 'expired';
	} elseif ( $row['limit'] > 0 && $row['used'] >= $row['limit'] ) {
		$why = 'used';
	} elseif ( array() !== $row['emails'] && ! in_array( strtolower( $email ), array_map( 'strtolower', $row['emails'] ), true ) ) {
		$why = 'email';
	} elseif ( '' !== $row['max'] && $subtotal > (int) $row['max'] ) {
		$why = 'max_spend';
	} elseif ( array() !== $row['products'] && array() === array_intersect( $row['products'], $products ) ) {
		$why = 'product';
	}
	if ( '' === $why ) {
		++$row['used'];
	}
	return array(
		'ok'  => '' === $why,
		'why' => $why,
	);
}

// ---------------------------------------------------------------- ayudas

/**
 * Pila real sobre los dobles.
 *
 * @param bool $allowed_all Si el permiso comercial se concede a todos.
 * @return array{clock:FixedClock,issuer:CouponIssuer,use:IssueOffer,denied:array<int,bool>}
 */
function m12_stack( bool $allowed_all = true ): array {
	$clock  = new FixedClock( new DateTimeImmutable( M12_NOW ) );
	$denied = array();
	$lock   = static function ( string $resource, Closure $work ) {
		++$GLOBALS['M12']['lock_depth'];
		try {
			return $work();
		} finally {
			--$GLOBALS['M12']['lock_depth'];
		}
	};
	$issuer = new CouponIssuer( M12_SECRET, $lock );
	$use    = new IssueOffer( $issuer->ledger(), static fn( int $user, string $campaign ): bool => $allowed_all && empty( $GLOBALS['M12_DENIED'][ $user ] ), $clock );
	return array(
		'clock'  => $clock,
		'issuer' => $issuer,
		'use'    => $use,
		'denied' => $denied,
	);
}

/**
 * @param int $count Cuántas cuentas.
 * @param int $from Primera cuenta.
 */
function m12_users( int $count, int $from = 100 ): void {
	for ( $i = 0; $i < $count; $i++ ) {
		$GLOBALS['M12']['users'][ $from + $i ] = 'persona' . ( $from + $i ) . '@example.test';
	}
}

/**
 * @param array<string,mixed> $over Cambios sobre una oferta de $20.000 con presupuesto holgado.
 */
function m12_offer( array $over = array() ): Offer {
	$now  = ( new DateTimeImmutable( M12_NOW ) )->getTimestamp();
	$args = array_merge(
		array(
			'campaign'   => 'camp-0001-aaaa',
			'kind'       => Offer::FIXED,
			'value'      => 20000,
			'budget'     => 1000000,
			'starts_at'  => $now - M12_DAY,
			'ends_at'    => $now + 30 * M12_DAY,
			'valid_days' => 7,
			'max_spend'  => 0,
			'product_id' => 0,
		),
		$over
	);
	return new Offer( $args['campaign'], $args['kind'], $args['value'], $args['budget'], $args['starts_at'], $args['ends_at'], $args['valid_days'], $args['max_spend'], $args['product_id'] );
}

/** Invariantes que valen en cualquier momento de cualquier escenario. */
function m12_invariants( string $where ): void {
	foreach ( $GLOBALS['M12']['coupons'] as $row ) {
		m12_same( $row['limit'], 1, $where . ': todo cupón es de un solo uso' );
		m12_same( $row['per_user'], 1, $where . ': uso único por persona' );
		m12_same( count( $row['emails'] ), 1, $where . ': restringido a un correo' );
		m12_check( null !== $row['expires'], $where . ': todo cupón vence' );
		m12_check( 'percent' !== $row['type'] || (int) $row['amount'] <= 100, $where . ': porcentaje acotado' );
		m12_check( 'percent' !== $row['type'] || '100' === $row['amount'] || (int) $row['amount'] <= Offer::MAX_PERCENT, $where . ': descuento porcentual bajo el tope duro' );
		m12_check( true === $row['indiv'], $where . ': no se combina con otros cupones' );
	}
	foreach ( $GLOBALS['M12']['options'] as $key => $value ) {
		m12_check( ! str_contains( (string) $key, 'spent_' ) || (int) $value >= 0, $where . ': el contador nunca es negativo' );
	}
	m12_same( $GLOBALS['M12']['lock_depth'], 0, $where . ': ninguna sección crítica quedó abierta' );
}

/**
 * @param string $campaign Campaña.
 */
function m12_spent( string $campaign = 'camp-0001-aaaa' ): int {
	return (int) get_option( 'bsc_chat_offer_spent_' . $campaign, 0 );
}

/** @return list<string> */
function m12_codes(): array {
	return array_values( array_map( static fn( array $r ): string => $r['code'], $GLOBALS['M12']['coupons'] ) );
}

// ---------------------------------------------------------------- escenarios

function m12_domain(): void {
	$now = ( new DateTimeImmutable( M12_NOW ) )->getTimestamp();
	m12_same( m12_offer()->commitment(), 20000, 'fijo compromete su valor' );
	m12_same( m12_offer( array( 'kind' => Offer::PERCENT, 'value' => 10, 'max_spend' => 100000 ) )->commitment(), 10000, 'porcentual compromete el peor caso' );
	m12_same( m12_offer( array( 'kind' => Offer::PERCENT, 'value' => 15, 'max_spend' => 99999 ) )->commitment(), 15000, 'porcentual redondea hacia arriba' );
	m12_same( m12_offer( array( 'kind' => Offer::GIFT, 'value' => 35000, 'product_id' => 9 ) )->amount(), '100', 'regalo es 100 % de un producto' );
	m12_same( m12_offer( array( 'kind' => Offer::FREE_SHIPPING, 'value' => 12000 ) )->amount(), '0', 'envío gratis no descuenta' );
	m12_same( m12_offer( array( 'kind' => Offer::DOUBLE_POINTS, 'value' => 2 ) )->is_coupon(), false, 'puntos dobles no es un cupón' );
	m12_same( m12_offer()->expires_at( $now ), $now + 7 * M12_DAY, 'vence a los días de vigencia' );
	m12_same( m12_offer( array( 'ends_at' => $now + 3 * M12_DAY ) )->expires_at( $now ), $now + 3 * M12_DAY, 'nunca vence después del cierre de la campaña' );
	m12_check( m12_offer()->open_at( $now ) && ! m12_offer()->open_at( $now + 31 * M12_DAY ) && ! m12_offer()->open_at( $now - 2 * M12_DAY ), 'ventana de emisión' );
	m12_check( ! m12_offer( array( 'ends_at' => $now ) )->open_at( $now ), 'el cierre es exclusivo' );

	$bad = array(
		'campaña corta'          => array( 'campaign' => 'abc' ),
		'campaña con espacios'   => array( 'campaign' => 'camp 0001 aaaa' ),
		'tipo desconocido'       => array( 'kind' => 'bitcoin' ),
		'ventana invertida'      => array( 'starts_at' => 2000, 'ends_at' => 1000 ),
		'ventana vacía'          => array( 'starts_at' => 1000, 'ends_at' => 1000 ),
		'vigencia 0'             => array( 'valid_days' => 0 ),
		'vigencia sobre el tope' => array( 'valid_days' => Offer::MAX_VALID_DAYS + 1 ),
		'valor 0'                => array( 'value' => 0 ),
		'valor negativo'         => array( 'value' => -5 ),
		'presupuesto 0'          => array( 'budget' => 0 ),
		'presupuesto menor'      => array( 'budget' => 19999 ),
		'presupuesto enorme'     => array( 'budget' => Offer::MAX_BUDGET + 1 ),
		'fijo sobre el tope'     => array( 'value' => Offer::MAX_COMMITMENT + 1 ),
		'fijo con carrito'       => array( 'max_spend' => 1000 ),
		'fijo con producto'      => array( 'product_id' => 4 ),
		'porcentual sin carrito' => array( 'kind' => Offer::PERCENT, 'value' => 10 ),
		'porcentual 31 %'        => array( 'kind' => Offer::PERCENT, 'value' => 31, 'max_spend' => 10000 ),
		'porcentual 100 %'       => array( 'kind' => Offer::PERCENT, 'value' => 100, 'max_spend' => 10000 ),
		'porcentual compromiso'  => array( 'kind' => Offer::PERCENT, 'value' => 30, 'max_spend' => Offer::MAX_SPEND ),
		'regalo sin producto'    => array( 'kind' => Offer::GIFT, 'value' => 30000 ),
		'puntos que no son 2'    => array( 'kind' => Offer::DOUBLE_POINTS, 'value' => 3 ),
	);
	foreach ( $bad as $name => $over ) {
		$threw = false;
		try {
			m12_offer( $over );
		} catch ( InvalidArgumentException $e ) {
			$threw = str_starts_with( $e->getMessage(), 'invalid_offer:' );
		}
		m12_check( $threw, 'oferta inválida rechazada: ' . $name );
	}
	$threw = false;
	try {
		new CouponIssuer( 'corto', static fn( string $r, Closure $w ) => $w() );
	} catch ( InvalidArgumentException ) {
		$threw = true;
	}
	m12_check( $threw, 'secreto corto rechazado' );
	$threw = false;
	try {
		new IssueOffer( array(), static fn(): bool => true, new FixedClock( new DateTimeImmutable( M12_NOW ) ) );
	} catch ( InvalidArgumentException $e ) {
		$threw = str_starts_with( $e->getMessage(), 'ledger_incomplete' );
	}
	m12_check( $threw, 'libro incompleto rechazado' );
}

function m12_normal(): void {
	m12_reset();
	m12_users( 20 );
	$s     = m12_stack();
	$offer = m12_offer();
	$now   = $s['clock']->now()->getTimestamp();
	$codes = array();
	for ( $u = 100; $u < 120; $u++ ) {
		$r = $s['use']->issue( $offer, $u );
		m12_same( $r['status'], 'issued', "persona $u recibe su cupón" );
		m12_same( $r['expires_at'], $now + 7 * M12_DAY, 'vencimiento a 7 días' );
		m12_check( 1 === preg_match( '/^bsc-[0-9a-f]{12}$/D', $r['code'] ), 'formato del código' );
		$codes[ $u ] = $r['code'];
	}
	m12_same( count( array_unique( $codes ) ), 20, 'cada persona recibe un código distinto' );
	m12_same( count( $GLOBALS['M12']['coupons'] ), 20, 'veinte cupones, ni uno más' );
	m12_same( m12_spent(), 400000, 'compromiso contado' );
	foreach ( $codes as $u => $code ) {
		$mine  = 'persona' . $u . '@example.test';
		$other = 'persona' . ( 100 + ( $u - 99 ) % 20 ) . '@example.test';
		m12_same( m12_redeem( $code, $other, $now )['why'], 'email', "el código de $u no sirve a otra persona" );
		m12_same( m12_redeem( $code, $mine, $now )['ok'], true, "$u canjea una vez" );
		m12_same( m12_redeem( $code, $mine, $now )['why'], 'used', "$u no canjea dos veces" );
		m12_same( m12_redeem( strtoupper( $code ), $mine, $now )['why'], 'used', 'en mayúsculas tampoco' );
	}
	m12_invariants( 'normal' );

	// Repetir no duplica, ni con otra instancia (otro proceso).
	$again = m12_stack();
	foreach ( array( $s['use'], $again['use'] ) as $use ) {
		$r = $use->issue( $offer, 105 );
		m12_same( array( $r['status'], $r['code'] ), array( 'exists', $codes[105] ), 'repetir devuelve el mismo cupón' );
	}
	m12_same( count( $GLOBALS['M12']['coupons'] ), 20, 'repetir no crea cupones' );
	m12_same( m12_spent(), 400000, 'repetir no gasta presupuesto' );
	m12_same( $GLOBALS['M12']['saves'], 20, 'veinte guardados' );

	// Vigencia: justo antes sirve, después no.
	$GLOBALS['M12']['users'][300] = 'vigencia@example.test';
	$GLOBALS['M12']['users'][301] = 'vigencia2@example.test';
	$a = $s['use']->issue( $offer, 300 );
	$b = $s['use']->issue( $offer, 301 );
	m12_same( m12_redeem( $a['code'], 'vigencia@example.test', $now + 7 * M12_DAY )['ok'], true, 'sirve hasta el último segundo' );
	m12_same( m12_redeem( $b['code'], 'vigencia2@example.test', $now + 7 * M12_DAY + 1 )['why'], 'expired', 'vencido se rechaza' );
	$r = $s['use']->issue( $offer, 301 );
	m12_same( array( $r['status'], $r['code'] ), array( 'exists', $b['code'] ), 'vencido no se vuelve a emitir' );

	// El cierre de la campaña recorta la vigencia.
	$GLOBALS['M12']['users'][302] = 'cierre@example.test';
	$short = m12_offer( array( 'ends_at' => $now + 2 * M12_DAY ) );
	$c     = $s['use']->issue( $short, 302 );
	m12_same( $c['expires_at'], $now + 2 * M12_DAY, 'vence al cerrar la campaña' );
	m12_same( m12_redeem( $c['code'], 'cierre@example.test', $now + 2 * M12_DAY + 1 )['why'], 'expired', 'tras el cierre no sirve' );
	m12_invariants( 'normal' );
}

function m12_kinds(): void {
	m12_reset();
	m12_users( 6 );
	$s   = m12_stack();
	$now = $s['clock']->now()->getTimestamp();

	$pct = m12_offer( array( 'campaign' => 'camp-pct-0001', 'kind' => Offer::PERCENT, 'value' => 10, 'max_spend' => 100000 ) );
	$r   = $s['use']->issue( $pct, 100 );
	m12_same( $r['status'], 'issued', 'porcentual emitido' );
	m12_same( m12_redeem( $r['code'], 'persona100@example.test', $now, 100001 )['why'], 'max_spend', 'carrito sobre el máximo se rechaza' );
	m12_same( m12_redeem( $r['code'], 'persona100@example.test', $now, 100000 )['ok'], true, 'carrito en el máximo sirve' );
	m12_same( m12_spent( 'camp-pct-0001' ), 10000, 'compromete el peor caso' );

	$gift = m12_offer( array( 'campaign' => 'camp-gift-001', 'kind' => Offer::GIFT, 'value' => 35000, 'product_id' => 77 ) );
	$r    = $s['use']->issue( $gift, 101 );
	m12_same( m12_redeem( $r['code'], 'persona101@example.test', $now, 40000, array( 5 ) )['why'], 'product', 'regalo exige el producto' );
	m12_same( m12_redeem( $r['code'], 'persona101@example.test', $now, 40000, array( 5, 77 ) )['ok'], true, 'regalo con el producto sirve' );

	$ship = m12_offer( array( 'campaign' => 'camp-ship-001', 'kind' => Offer::FREE_SHIPPING, 'value' => 12000 ) );
	$r    = $s['use']->issue( $ship, 102 );
	$row  = $GLOBALS['M12']['coupons'][ wc_get_coupon_id_by_code( $r['code'] ) ];
	m12_same( array( $row['free'], $row['amount'], $row['type'] ), array( true, '0', 'fixed_cart' ), 'envío gratis sin descuento' );

	$pts = m12_offer( array( 'campaign' => 'camp-pts-0001', 'kind' => Offer::DOUBLE_POINTS, 'value' => 2 ) );
	$r   = $s['use']->issue( $pts, 103 );
	m12_same( $r['status'], 'unsupported', 'puntos dobles no se emiten por este camino' );
	m12_same( array( count( $GLOBALS['M12']['coupons'] ), m12_spent( 'camp-pts-0001' ) ), array( 3, 0 ), 'puntos dobles sin efectos' );
	m12_invariants( 'kinds' );
}

function m12_budget(): void {
	m12_reset();
	m12_users( 12 );
	$s     = m12_stack();
	$offer = m12_offer( array( 'budget' => 50000 ) ); // Cabe 2 de $20.000.
	$a     = $s['use']->issue( $offer, 100 );
	m12_same( array( $a['status'], $a['exhausted'], $a['remaining'] ), array( 'issued', false, 30000 ), 'primero cabe' );
	$b = $s['use']->issue( $offer, 101 );
	m12_same( array( $b['status'], $b['exhausted'], $b['remaining'] ), array( 'issued', true, 10000 ), 'el último que cabe avisa que se agotó' );
	m12_same( $s['use']->state( $offer ), array( 'paused' => true, 'spent' => 40000, 'remaining' => 10000 ), 'campaña pausada' );
	$c = $s['use']->issue( $offer, 102 );
	m12_same( array( $c['status'], $c['reason'], $c['code'] ), array( 'paused', 'campaign_paused', '' ), 'agotado: no se emite' );
	m12_same( count( $GLOBALS['M12']['coupons'] ), 2, 'solo dos cupones' );
	$fresh = m12_stack(); // Otro proceso.
	$d     = $fresh['use']->issue( $offer, 103 );
	m12_same( $d['status'], 'paused', 'la pausa persiste entre procesos' );
	$e = $fresh['use']->issue( $offer, 100 );
	m12_same( array( $e['status'], $e['code'] ), array( 'exists', $a['code'] ), 'quien ya tiene el cupón lo sigue viendo' );
	m12_same( m12_redeem( $a['code'], 'persona100@example.test', $s['clock']->now()->getTimestamp() )['ok'], true, 'los cupones emitidos siguen valiendo' );
	m12_same( m12_spent(), 40000, 'el contador no sube al pausar' );

	// Otra campaña no se afecta.
	$other = m12_offer( array( 'campaign' => 'camp-0002-bbbb' ) );
	m12_same( $s['use']->issue( $other, 104 )['status'], 'issued', 'otra campaña sigue' );

	// Presupuesto que no cabe ni el primero: se pausa sin emitir.
	$tiny = m12_offer( array( 'campaign' => 'camp-tiny-0001', 'budget' => 20000, 'value' => 20000 ) );
	$one  = $s['use']->issue( $tiny, 105 );
	m12_same( array( $one['status'], $one['exhausted'] ), array( 'issued', true ), 'cabe exactamente uno' );

	// La reserva por sí sola también protege el tope (sin depender de la pausa de IssueOffer).
	m12_reset();
	$issuer = m12_stack()['issuer'];
	m12_same( $issuer->reserve( 'camp-0001-aaaa', 100, 20000, 50000 ), 'ok', 'reserva 1' );
	m12_same( $issuer->reserve( 'camp-0001-aaaa', 101, 20000, 50000 ), 'ok', 'reserva 2' );
	m12_same( $issuer->reserve( 'camp-0001-aaaa', 102, 20000, 50000 ), 'exhausted', 'la tercera no cabe' );
	m12_same( $issuer->reserve( 'camp-0001-aaaa', 102, 10000, 50000 ), 'ok', 'una menor sí cabe' );
	m12_same( $issuer->reserve( 'camp-0001-aaaa', 103, 1, 50000 ), 'exhausted', 'lleno es lleno' );
	m12_same( $issuer->reserve( 'camp-0001-aaaa', 100, 20000, 50000 ), 'ok', 'repetir la misma persona no cuenta otra vez' );
	m12_same( m12_spent(), 50000, 'contador exacto' );
	m12_same( array( $issuer->reserve( 'camp-0001-aaaa', 0, 1, 50000 ), $issuer->reserve( 'camp-0001-aaaa', 104, 0, 50000 ) ), array( 'failed', 'failed' ), 'datos inválidos' );

	// Cien intentos: nunca se pasa del presupuesto.
	m12_reset();
	m12_users( 100 );
	$s     = m12_stack();
	$offer = m12_offer( array( 'budget' => 310000 ) );
	$issued = 0;
	for ( $u = 100; $u < 200; $u++ ) {
		$issued += 'issued' === $s['use']->issue( $offer, $u )['status'] ? 1 : 0;
		m12_check( m12_spent() <= 310000, 'el contador nunca pasa del presupuesto' );
	}
	m12_same( $issued, 15, 'caben exactamente 15 de $20.000 en $310.000' );
	m12_same( count( $GLOBALS['M12']['coupons'] ), 15, 'cupones = emitidos' );
	m12_invariants( 'budget' );
}

function m12_adverse(): void {
	$base = static function ( ?Closure $setup = null ): array {
		m12_reset();
		m12_users( 4 );
		$GLOBALS['M12_DENIED'] = array();
		if ( null !== $setup ) {
			$setup();
		}
		return m12_stack();
	};
	/** Nada creado, nada contado, nada pausado. */
	$untouched = static function ( string $what ): void {
		m12_same( array( count( $GLOBALS['M12']['coupons'] ), m12_spent() ), array( 0, 0 ), $what . ': sin cupón ni gasto' );
		m12_check( false === get_option( 'bsc_chat_offer_pause_camp-0001-aaaa', false ), $what . ': no se pausa por un fallo ajeno al presupuesto' );
		m12_same( array_filter( array_keys( $GLOBALS['M12']['options'] ), static fn( $k ) => str_contains( (string) $k, '_p_' ) ), array(), $what . ': sin reserva huérfana' );
	};
	$offer = m12_offer();

	$s = $base();
	m12_same( $s['use']->issue( $offer, 0 )['status'], 'invalid', 'cuenta 0' );
	m12_same( $s['use']->issue( $offer, -4 )['status'], 'invalid', 'cuenta negativa' );
	$untouched( 'cuenta inválida' );

	$s = $base( static fn() => $GLOBALS['M12_DENIED'] = array( 100 => true ) );
	$r = $s['use']->issue( $offer, 100 );
	m12_same( array( $r['status'], $r['reason'], $r['code'] ), array( 'skip', 'not_allowed', '' ), 'sin permiso comercial' );
	$untouched( 'sin permiso' );
	m12_same( $s['use']->issue( $offer, 101 )['status'], 'issued', 'otra persona sí' );

	$s = $base( static fn() => $GLOBALS['M12']['users'][200] = 'esto-no-es-un-correo' );
	m12_same( $s['use']->issue( $offer, 200 )['reason'], 'no_email', 'correo roto' );
	m12_same( $s['use']->issue( $offer, 999 )['reason'], 'no_email', 'cuenta inexistente' );
	$untouched( 'sin correo' );

	$s   = $base();
	$now = $s['clock']->now()->getTimestamp();
	$r   = $s['use']->issue( m12_offer( array( 'starts_at' => $now + 60 ) ), 100 );
	m12_same( array( $r['status'], $r['reason'] ), array( 'closed', 'window' ), 'antes de empezar' );
	$r = $s['use']->issue( m12_offer( array( 'starts_at' => $now - 10 * M12_DAY, 'ends_at' => $now ) ), 100 );
	m12_same( $r['status'], 'closed', 'en el instante del cierre ya no' );
	$untouched( 'fuera de ventana' );

	// Fallas de WooCommerce: nada queda.
	foreach ( array( 'save_throws', 'save_then_throw', 'corrupt_limit', 'corrupt_email', 'corrupt_expiry' ) as $fault ) {
		$s                                  = $base();
		$GLOBALS['M12']['fault'][ $fault ] = true;
		$r                                  = $s['use']->issue( $offer, 100 );
		m12_same( array( $r['status'], $r['reason'] ), array( 'error', 'create_failed' ), "falla $fault: error" );
		m12_same( count( $GLOBALS['M12']['coupons'] ), 0, "falla $fault: no queda un cupón a medias" );
		$untouched( "falla $fault" );
		$GLOBALS['M12']['fault'] = array();
		m12_same( $s['use']->issue( $offer, 100 )['status'], 'issued', "falla $fault: se puede reintentar" );
		m12_same( m12_spent(), 20000, "falla $fault: el reintento cuenta una sola vez" );
	}
	$s                                  = $base();
	$GLOBALS['M12']['fault']['wc_down'] = true;
	m12_same( $s['use']->issue( $offer, 100 )['status'], 'error', 'WooCommerce caído al consultar' );
	$GLOBALS['M12']['fault'] = array();
	$untouched( 'woocommerce caído' );

	// Falla de WooCommerce y además no se puede borrar: se informa error y no se oculta (queda un cupón que revisar).
	$s                                           = $base();
	$GLOBALS['M12']['fault']['corrupt_limit']    = true;
	$GLOBALS['M12']['fault']['delete_throws']    = true;
	$r                                           = $s['use']->issue( $offer, 100 );
	m12_same( $r['status'], 'error', 'no se pudo ni borrar' );
	m12_check( 1 === count( $GLOBALS['M12']['coupons'] ), 'el cupón dudoso sigue a la vista para revisarlo' );
	$GLOBALS['M12']['fault'] = array();
	m12_reset();

	// Contador y registro que no se pueden escribir.
	$s                                          = $base();
	$GLOBALS['M12']['fault']['options_frozen']  = true;
	$r                                          = $s['use']->issue( $offer, 100 );
	m12_same( array( $r['status'], count( $GLOBALS['M12']['coupons'] ) ), array( 'error', 0 ), 'sin poder contar no se emite' );
	$GLOBALS['M12']['fault'] = array();
	$s                                          = $base();
	$GLOBALS['M12']['fault']['add_fails']       = true;
	$r                                          = $s['use']->issue( $offer, 100 );
	m12_same( array( $r['status'], count( $GLOBALS['M12']['coupons'] ), m12_spent() ), array( 'error', 0, 0 ), 'sin registro de la persona se deshace el contador' );
	$GLOBALS['M12']['fault'] = array();

	// Código ajeno en la tienda: no se pisa ni se entrega.
	$s    = $base();
	$code = $s['issuer']->code_for( 'camp-0001-aaaa', 100 );
	$c    = new WC_Coupon();
	$c->set_code( $code );
	$c->update_meta_data( '_bsc_offer_campaign', 'otra-campana-1' );
	$c->update_meta_data( '_bsc_offer_user_id', '5' );
	$c->set_usage_limit( 1 );
	$c->save();
	$r = $s['use']->issue( $offer, 100 );
	m12_same( array( $r['status'], $r['code'] ), array( 'error', '' ), 'código en uso por otro cupón: error, no se entrega' );
	m12_same( count( $GLOBALS['M12']['coupons'] ), 1, 'no se tocó el cupón ajeno' );
	m12_same( m12_spent(), 0, 'sin gasto' );

	// Sección crítica que falla.
	m12_reset();
	m12_users( 2 );
	$clock  = new FixedClock( new DateTimeImmutable( M12_NOW ) );
	$broken = new CouponIssuer( M12_SECRET, static function (): mixed {
		throw new RuntimeException( 'sin_bloqueo' );
	} );
	$use    = new IssueOffer( $broken->ledger(), static fn(): bool => true, $clock );
	m12_same( $use->issue( $offer, 100 )['status'], 'error', 'sin poder bloquear no se emite' );
	m12_same( count( $GLOBALS['M12']['coupons'] ), 0, 'sin bloqueo no hay cupón' );

	// El permiso que falla (excepción) no emite.
	m12_reset();
	m12_users( 2 );
	$ok  = new CouponIssuer( M12_SECRET, static fn( string $r, Closure $w ) => $w() );
	$use = new IssueOffer( $ok->ledger(), static function (): bool {
		throw new RuntimeException( 'permiso_caido' );
	}, $clock );
	m12_same( $use->issue( $offer, 100 )['status'], 'error', 'permiso caído no emite' );
	m12_same( count( $GLOBALS['M12']['coupons'] ), 0, 'permiso caído sin cupón' );
	// Un permiso que devuelve algo que no es verdadero estricto tampoco emite.
	$use = new IssueOffer( $ok->ledger(), static fn() => 1, $clock );
	m12_same( $use->issue( $offer, 100 )['status'], 'skip', 'solo el verdadero estricto concede' );

	// WooCommerce no instalado: proceso aparte sin los dobles.
	$php  = PHP_BINARY;
	$code = '$r=' . var_export( dirname( __DIR__, 2 ), true ) . ';spl_autoload_register(function($n)use($r){$p="BSC\\\\Chat\\\\";if(str_starts_with($n,$p)){require_once $r."/src/".str_replace("\\\\","/",substr($n,strlen($p))).".php";}});'
		. '$i=new BSC\\Chat\\Infrastructure\\Store\\CouponIssuer(' . var_export( M12_SECRET, true ) . ',fn($k,$w)=>$w());'
		. 'try{$i->existing("camp-0001-aaaa",5);echo "NO";}catch(RuntimeException $e){echo $e->getMessage();}';
	$proc = proc_open( array( $php, '-d', 'auto_prepend_file=', '-r', $code ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	m12_check( is_resource( $proc ), 'proceso hijo' );
	$out = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	proc_close( $proc );
	m12_same( trim( (string) $out ), 'woocommerce_unavailable', 'sin WooCommerce el adaptador no emite ni consulta' );
	m12_reset();
}

function m12_race(): void {
	// Dos procesos que alternan sobre el mismo mundo con presupuesto para uno: gana exactamente uno.
	m12_reset();
	m12_users( 4 );
	$a     = m12_stack();
	$b     = m12_stack();
	$offer = m12_offer( array( 'budget' => 20000 ) );
	$ra    = $a['use']->issue( $offer, 100 );
	$rb    = $b['use']->issue( $offer, 101 );
	m12_same( array( $ra['status'], $rb['status'] ), array( 'issued', 'paused' ), 'con presupuesto para uno, gana uno' );
	m12_same( count( $GLOBALS['M12']['coupons'] ), 1, 'un solo cupón' );
	// Toda escritura del contador ocurrió dentro de la sección crítica.
	m12_check( array() !== $GLOBALS['M12']['spent_writes'] && min( $GLOBALS['M12']['spent_writes'] ) >= 1, 'el contador solo se escribe con el bloqueo tomado' );
	m12_invariants( 'race' );

	// La misma persona pedida por dos procesos: un cupón.
	m12_reset();
	m12_users( 2 );
	$a = m12_stack();
	$b = m12_stack();
	$one = $a['use']->issue( m12_offer(), 100 );
	$two = $b['use']->issue( m12_offer(), 100 );
	m12_same( array( $one['status'], $two['status'], $one['code'] === $two['code'] ), array( 'issued', 'exists', true ), 'misma persona, mismo cupón' );
	m12_same( array( count( $GLOBALS['M12']['coupons'] ), m12_spent() ), array( 1, 20000 ), 'un cupón, un gasto' );

	// Una reserva que quedó de un corte previo (contó, pero no hubo cupón): el reintento no cuenta dos veces.
	m12_reset();
	m12_users( 2 );
	$s = m12_stack();
	$s['issuer']->reserve( 'camp-0001-aaaa', 100, 20000, 1000000 );
	m12_same( m12_spent(), 20000, 'reserva previa contada' );
	$r = $s['use']->issue( m12_offer(), 100 );
	m12_same( array( $r['status'], m12_spent() ), array( 'issued', 20000 ), 'el reintento tras un corte no cuenta doble' );
	m12_invariants( 'race' );
}

function m12_contract(): void {
	$root   = dirname( __DIR__, 2 );
	$issuer = (string) file_get_contents( $root . '/src/Infrastructure/Store/CouponIssuer.php' );
	$strip  = static fn( string $s ): string => (string) preg_replace( '~/\*.*?\*/|//[^\n]*~s', '', $s );
	$code   = $strip( $issuer );
	foreach ( array( 'wpdb', 'wp_insert_post', 'update_post_meta', 'add_post_meta', 'wp_update_post', 'file_put_contents', 'fopen', 'curl_', 'wp_remote', 'wp_mail', 'fsockopen', 'shell_exec' ) as $needle ) {
		m12_check( ! str_contains( $code, $needle ), 'el adaptador no usa ' . $needle );
	}
	m12_check( str_contains( $code, 'new \WC_Coupon()' ) && str_contains( $code, '->save()' ), 'crea el cupón con la API de WooCommerce' );

	// Los setters usados existen en la API real; los del tema sirven de referencia.
	$theme  = (string) file_get_contents( dirname( __DIR__, 4 ) . '/emails/bsc-followup-emails.php' );
	m12_check( 1 === preg_match( '/function bsc_create_followup_coupon\(.*?\n}\n/s', $theme, $m ), 'el tema conserva su creador de cupones' );
	preg_match_all( '/->(set_\w+)\(/', $m[0], $theme_setters );
	preg_match_all( '/->(set_\w+)\(/', $code, $mine );
	$core = array( 'set_maximum_amount', 'set_product_ids', 'set_limit_usage_to_x_items' ); // Siguen en WooCommerce; el tema no las usa.
	foreach ( array_unique( $mine[1] ) as $setter ) {
		m12_check( in_array( $setter, $theme_setters[1], true ) || in_array( $setter, $core, true ), 'setter conocido: ' . $setter );
	}
	foreach ( array( 'set_usage_limit', 'set_usage_limit_per_user', 'set_email_restrictions', 'set_date_expires', 'set_discount_type', 'set_amount' ) as $must ) {
		m12_check( in_array( $must, $mine[1], true ), 'el adaptador fija ' . $must );
	}
	// El doble implementa todo lo que el adaptador llama (si no, la prueba no probaría nada).
	foreach ( array_unique( $mine[1] ) as $setter ) {
		m12_check( method_exists( 'WC_Coupon', $setter ), 'el doble implementa ' . $setter );
	}
	// Dominio y aplicación no conocen WooCommerce ni escriben fuera.
	foreach ( array( '/src/Domain/Outreach/Offer.php', '/src/Application/Outreach/IssueOffer.php' ) as $file ) {
		$src = $strip( (string) file_get_contents( $root . $file ) );
		foreach ( array( 'WC_Coupon', 'wc_', 'get_option', 'update_option', 'wpdb', 'file_put_contents', 'curl_', 'wp_remote' ) as $needle ) {
			m12_check( ! str_contains( $src, $needle ), $file . ' no usa ' . $needle );
		}
	}
	m12_check( ! file_exists( $root . '/src/Module.php' ) || ! str_contains( (string) file_get_contents( $root . '/src/Module.php' ), 'IssueOffer' ), 'IssueOffer aún no está conectado en Module' );
}

function m12_residue(): void {
	m12_reset();
	m12_same( array( $GLOBALS['M12']['coupons'], $GLOBALS['M12']['options'], $GLOBALS['M12']['saves'] ), array( array(), array(), 0 ), 'el mundo arranca vacío' );
	m12_same( get_option( 'bsc_chat_offer_spent_camp-0001-aaaa', 'vacío' ), 'vacío', 'sin contador heredado' );
}

// ---------------------------------------------------------------- ejecución

$scenarios = array(
	'domain'   => 'm12_domain',
	'normal'   => 'm12_normal',
	'kinds'    => 'm12_kinds',
	'budget'   => 'm12_budget',
	'adverse'  => 'm12_adverse',
	'race'     => 'm12_race',
	'contract' => 'm12_contract',
	'residue'  => 'm12_residue',
);

try {
	m12_reset();
	foreach ( array( $scenarios, array_reverse( $scenarios, true ) ) as $order ) {
		foreach ( $order as $name => $fn ) {
			m12_reset();
			$GLOBALS['M12_DENIED'] = array();
			$fn();
		}
	}
	echo "MKT12 OK\n";
} catch ( Throwable $e ) {
	fwrite( STDERR, $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
	exit( 1 );
}
