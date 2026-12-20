<?php
/**
 * Recompra por duración del producto (MKT02).
 *
 * `ReplenishmentClock`, `PlanReorder`, `ScheduleFollowup`, `ContactPolicy`, `ReserveContact` y el adaptador `Repurchase` son los
 * reales. Son dobles en memoria: la agenda, las reservas, la evidencia de la persona (la compra posterior se deduce de los pedidos
 * sintéticos), el catálogo, la duración de la ficha (ADM04) y WordPress/WooCommerce. La plantilla es la real, con el mismo control
 * de marcadores que `MarkdownReplies`. Cada escenario crea su propio mundo, así que la lista corre directa e invertida con el
 * mismo resultado y no deja residuos. Sin base de datos ni red.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Outreach\PlanReorder;
use BSC\Chat\Application\Outreach\ReplenishmentClock;
use BSC\Chat\Application\Outreach\ReserveContact;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Store\Repurchase;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\ContactReservations;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Ports\ReplyComposer;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

const M2_NOW    = 1797613200; // 2026-12-18T17:00:00Z, las 12:00 en Bogotá.
const M2_DAY    = 86400;
const M2_THREAD = '22222222-2222-2222-2222-222222222222';
const M2_OTHER  = '33333333-3333-3333-3333-333333333333';

// ---------------------------------------------------------------- comprobaciones

/**
 * Comprueba una condición.
 *
 * @param bool   $condition Resultado.
 * @param string $label Qué se comprobó.
 */
function m2_expect( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'MKT02: ' . $label );
	}
}

/**
 * Compara con igualdad estricta.
 *
 * @param mixed  $actual Recibido.
 * @param mixed  $expected Esperado.
 * @param string $label Qué se comprobó.
 */
function m2_same( mixed $actual, mixed $expected, string $label ): void {
	m2_expect( $actual === $expected, $label . ' (recibió ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) . ', esperaba ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ')' );
}

// ---------------------------------------------------------------- dobles de WordPress y WooCommerce

/** Reinicia el mundo sintético: usuarios, metadatos, pedidos, hilos, duraciones y banderas. */
function m2_reset(): void {
	$GLOBALS['M2'] = array(
		'users'         => array(
			7 => 'ana@example.com',
			8 => 'eva@example.com',
		),
		'meta'          => array(),
		'orders'        => array(),
		'threads'       => array(
			M2_THREAD => 7,
			M2_OTHER  => 8,
		),
		// Duración por unidad, como la ficha de ADM04. 103 no tiene.
		'durations'     => array(
			101 => 60,
			102 => 30,
			104 => 33,
		),
		'duration_down' => false,
		'writes'        => array(),
		'history_reads' => 0,
		'history_down'  => false,
		'bad_history'   => false,
	);
}

if ( ! function_exists( 'get_user_meta' ) ) {
	/** @return mixed */
	function get_user_meta( int $user, string $key, bool $single = false ) {
		return $GLOBALS['M2']['meta'][ $user ][ $key ] ?? '';
	}
	function update_user_meta( int $user, string $key, mixed $value ): bool {
		$GLOBALS['M2']['writes'][]                = 'user:' . $key;
		$GLOBALS['M2']['meta'][ $user ][ $key ] = $value;
		return true;
	}
	function get_userdata( int $user ): object|false {
		return isset( $GLOBALS['M2']['users'][ $user ] ) ? (object) array( 'user_email' => $GLOBALS['M2']['users'][ $user ] ) : false;
	}
	function is_email( string $email ): bool {
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
	}
	function wp_salt( string $scheme = 'auth' ): string {
		return 'sal-de-prueba-' . $scheme;
	}
	function wp_strip_all_tags( string $text ): string {
		return trim( strip_tags( $text ) );
	}

	/** Línea de pedido sintética: solo lecturas. */
	class M2Item {
		/** @param array<string,mixed> $row Línea. */
		public function __construct( private array $row ) {}
		public function get_product_id(): int {
			return (int) $this->row['product'];
		}
		public function get_variation_id(): int {
			return 0;
		}
		public function get_quantity(): int {
			return (int) $this->row['qty'];
		}
		public function get_name(): string {
			return (string) $this->row['name'];
		}
		public function get_meta( string $key, bool $single = true ): string {
			return '';
		}
	}

	/** Pedido sintético: solo lecturas. Sin `save` ni `update_meta_data`: si el código bajo prueba los llamara, fallaría. */
	class M2Order {
		/** @param array<string,mixed> $row Pedido. */
		public function __construct( private int $id, private array $row ) {}
		public function get_id(): int {
			return $this->id;
		}
		public function get_date_created(): object {
			$at = (int) $this->row['at'];
			return new class( $at ) {
				public function __construct( private int $at ) {}
				public function getTimestamp(): int {
					return $this->at;
				}
			};
		}
		/** @return list<M2Item> */
		public function get_items( string $type = 'line_item' ): array {
			return array_map( static fn( array $line ): M2Item => new M2Item( $line ), $this->row['lines'] );
		}
		public function get_meta( string $key, bool $single = true ): string {
			return (string) ( $this->row['meta'][ $key ] ?? '' );
		}
	}

	/** @return list<M2Order> */
	function wc_get_orders( array $args ): array {
		++$GLOBALS['M2']['history_reads'];
		if ( $GLOBALS['M2']['history_down'] ) {
			throw new RuntimeException( 'woocommerce_down' );
		}
		$out = array();
		foreach ( $GLOBALS['M2']['orders'] as $id => $row ) {
			if ( $row['user'] === $args['customer_id'] && in_array( $row['status'], (array) $args['status'], true ) ) {
				$out[ $id ] = $row;
			}
		}
		uasort( $out, static fn( array $a, array $b ): int => $b['at'] <=> $a['at'] );
		$rows = array_slice( $out, 0, (int) $args['limit'], true );
		return array_map( static fn( int $id ): M2Order => new M2Order( $id, $rows[ $id ] ), array_keys( $rows ) );
	}
	/** @return M2Order|false */
	function wc_get_order( int $id ) {
		return isset( $GLOBALS['M2']['orders'][ $id ] ) ? new M2Order( $id, $GLOBALS['M2']['orders'][ $id ] ) : false;
	}
}

// ---------------------------------------------------------------- dobles del módulo

/** Reloj controlado. */
final class M2Clock implements Clock {
	public int $at = M2_NOW;
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '@' . $this->at );
	}
}

/** Agenda en memoria. */
final class M2Store implements FollowupStore {
	/** @var array<string,array<string,mixed>> */
	public array $rows = array();
	/** @var array<string,mixed> */
	public array $facts = array();
	public function transaction( callable $run ): mixed {
		return $run();
	}
	public function find( array $scope, string $id ): ?array {
		return $this->rows[ $id ] ?? null;
	}
	public function jobs( array $scope, array $query ): array {
		return array( 'items' => array_values( $this->rows ) );
	}
	public function rules( array $scope ): array {
		return array( 'version' => 1, 'cart_enabled' => true );
	}
	public function save_rules( array $scope, array $rules ): void {}
	public function save_job( array $scope, array $job ): void {
		$this->rows[ $job['id'] ] = $job;
	}
	public function by_key( array $scope, string $key ): ?array {
		foreach ( $this->rows as $job ) {
			if ( $key === $job['command_key'] ) {
				return $job;
			}
		}
		return null;
	}
	public function evidence( array $scope, array $job ): array {
		return $this->facts;
	}
}

/** Reservas en memoria con la semántica del almacén real, incluido el tope de 7 días por persona. */
final class M2Reservations implements ContactReservations {
	/** @var array<string,array{token:string,state:string,person:string,at?:int}> */
	public array $rows = array();
	public function __construct( private M2Clock $clock ) {}
	public function claim( string $key, string $channel, string $token, string $person ): string {
		$row = $this->rows[ $key ] ?? null;
		if ( null !== $row && 'released' !== $row['state'] ) {
			return match ( $row['state'] ) {
				'sent'      => self::SENT,
				'reconcile' => self::RECONCILE,
				default     => self::HELD,
			};
		}
		$this->rows[ $key ] = array( 'token' => $token, 'state' => 'held', 'person' => $person, 'at' => $this->clock->at );
		return self::WON;
	}
	public function recent( array $persons, string $except_key, int $days ): bool {
		foreach ( $this->rows as $key => $row ) {
			if ( $key !== $except_key && in_array( $row['person'], $persons, true ) && ( $row['at'] ?? $this->clock->at ) > $this->clock->at - $days * M2_DAY && in_array( $row['state'], array( 'held', 'sent', 'reconcile' ), true ) ) {
				return true;
			}
		}
		return false;
	}
	public function settle( string $key, string $token, string $state ): bool {
		if ( ! isset( $this->rows[ $key ] ) || $this->rows[ $key ]['token'] !== $token || 'held' !== $this->rows[ $key ]['state'] ) {
			return false;
		}
		$this->rows[ $key ]['state'] = $state;
		$this->rows[ $key ]['at']    = $this->clock->at;
		return true;
	}
	public function expire_stale( int $seconds ): int {
		return 0;
	}
}

/** Evidencia de la persona. La compra posterior se deduce de los pedidos pagados del mundo sintético. */
final class M2Facts implements ContactFacts {
	public bool $authorized = true;
	public bool $withdrawn  = false;
	public bool $issue      = false;
	public bool $throw      = false;
	public int $reads       = 0;
	/** @var array<int,callable> Acciones a ejecutar justo antes de contestar la lectura número N. */
	public array $hooks = array();
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		++$this->reads;
		if ( isset( $this->hooks[ $this->reads ] ) ) {
			( $this->hooks[ $this->reads ] )();
		}
		if ( $this->throw ) {
			throw new RuntimeException( 'down' );
		}
		$purchased = false;
		foreach ( $GLOBALS['M2']['orders'] as $order ) {
			if ( $order['user'] === $subject['user_id'] && in_array( $order['status'], array( 'processing', 'completed' ), true ) && $order['at'] > $subject['origin_at'] ) {
				$purchased = true;
			}
		}
		return array(
			'authorized' => $this->authorized,
			'withdrawn'  => $this->withdrawn,
			'purchased'  => $purchased,
			'issue_open' => $this->issue,
		);
	}
}

/** Catálogo con precio y disponibilidad editables por producto. */
final class M2Catalog implements Catalog {
	/** @var array<int,array{price:int,available:bool,label:string}> */
	public array $items = array();
	public bool $down   = false;
	public function __construct() {
		$this->items = array(
			101 => array( 'price' => 8500000, 'available' => true, 'label' => 'Tónico calmante 150 ml' ),
			102 => array( 'price' => 12000000, 'available' => true, 'label' => 'Sérum de vitamina C' ),
			103 => array( 'price' => 9000000, 'available' => true, 'label' => 'Crema hidratante' ),
			104 => array( 'price' => 5000000, 'available' => true, 'label' => 'Mascarilla' ),
		);
	}
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		if ( $this->down ) {
			throw new RuntimeException( 'catalog_down' );
		}
		$row = $this->items[ $product_id ] ?? null;
		return null === $row ? null : new ProductOffer( $product_id, $variation_id, $variant_key, 'bodega', $row['available'], new Money( $row['price'], 'COP' ), $row['label'], 'https://bsc.example/p/' . $product_id );
	}
}

/** Plantillas reales del módulo, con el mismo control de marcadores que `MarkdownReplies`. */
final class M2Copy implements ReplyComposer {
	/** @var array<string,list<string>> */
	public const MARKERS = array(
		'reorder'   => array( 'items', 'total', 'skipped', 'date', 'product' ),
		'replenish' => array( 'items', 'total', 'date' ),
	);
	public bool $broken = false;
	public function render( string $template, array $variables = array() ): string {
		if ( ! isset( self::MARKERS[ $template ] ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/' . $template . '.md' );
		if ( $this->broken ) {
			$text = (string) preg_replace( '/^@@ notice\R.*?(?=\R@@|\z)/ms', '', $text );
		}
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::MARKERS[ $template ], true ) || ! is_string( $value ) || str_contains( $value, '<' ) || str_contains( $value, '>' )
				|| 1 !== preg_match( '//u', $value ) || 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		$rest = preg_replace_callback(
			'/\{\{([a-z][a-z0-9_]*)\}\}/',
			static function ( array $m ) use ( $values ): string {
				if ( ! array_key_exists( $m[0], $values ) ) {
					throw new InvalidArgumentException( 'missing_placeholder' );
				}
				return '';
			},
			$text
		);
		if ( null === $rest || str_contains( $rest, '{{' ) ) {
			throw new InvalidArgumentException( 'invalid_placeholder' );
		}
		return trim( strtr( $text, $values ) );
	}
}

// ---------------------------------------------------------------- entorno

/**
 * Entorno nuevo: mundo sintético, módulos y dobles.
 *
 * @return array<string,mixed>
 */
function m2_env(): array {
	m2_reset();
	$e                 = array();
	$e['clock']        = new M2Clock();
	$e['store']        = new M2Store();
	$e['store']->facts = array(
		'evidence_complete' => true, 'exclusions_checked' => true, 'authorized' => true, 'consent_current' => true, 'withdrawn' => false,
		'open_issue' => false, 'human_clear' => true, 'purchased' => false, 'stock_available' => true, 'contact_available' => true,
		'channel_allowed' => true, 'template_allowed' => true, 'within_hours' => true, 'person_linked' => true, 'promotion_count_7d' => 0,
	);
	$e['res']          = new M2Reservations( $e['clock'] );
	$e['facts']        = new M2Facts();
	$e['catalog']      = new M2Catalog();
	$e['copy']         = new M2Copy();
	$e['sw']           = (object) array( 'on' => true );
	$e['scope']        = array( 'account' => 1, 'team' => 2, 'channel' => 'whatsapp' );
	$e['thread']       = M2_THREAD;
	$e['adapter']      = new Repurchase( static fn( string $thread ): ?int => $GLOBALS['M2']['threads'][ $thread ] ?? null );
	$e['agenda']       = new ScheduleFollowup( $e['store'], $e['clock'], new ContactPolicy() );
	$e['clockwork']    = m2_clockwork( $e );
	$e['reorder']      = m2_reorder( $e );
	return $e;
}

/**
 * Una instancia de `ReplenishmentClock` sobre el mundo, con la duración como la ficha de ADM04.
 *
 * @param array<string,mixed> $e Entorno.
 */
function m2_clockwork( array $e ): ReplenishmentClock {
	$sw = $e['sw'];
	return new ReplenishmentClock(
		$e['adapter']->ledger(),
		static function ( int $product ): mixed {
			if ( $GLOBALS['M2']['duration_down'] ) {
				throw new RuntimeException( 'product_facts_down' );
			}
			return $GLOBALS['M2']['durations'][ $product ] ?? null;
		},
		$e['catalog'],
		$e['clock'],
		$e['store'],
		$e['agenda'],
		new ReserveContact( $e['res'], $e['facts'] ),
		$e['facts'],
		$e['copy'],
		static fn(): bool => $sw->on
	);
}

/**
 * `PlanReorder` de OUT07 sobre el mismo mundo, para comprobar la convivencia en la casilla compartida.
 *
 * @param array<string,mixed> $e Entorno.
 */
function m2_reorder( array $e ): PlanReorder {
	$sw = $e['sw'];
	return new PlanReorder( $e['adapter']->ledger(), $e['catalog'], $e['clock'], $e['store'], $e['agenda'], new ReserveContact( $e['res'], $e['facts'] ), $e['facts'], $e['copy'], static fn(): bool => $sw->on );
}

/**
 * Agrega un pedido pagado.
 *
 * @param int                  $id Pedido.
 * @param int                  $days_ago Antigüedad en días.
 * @param array<int,int>       $products Producto => cantidad.
 * @param string               $status Estado.
 * @param array<string,string> $meta Metadatos del pedido.
 * @param int                  $user Cuenta.
 */
function m2_order( int $id, int $days_ago, array $products, string $status = 'completed', array $meta = array(), int $user = 7 ): void {
	$names = array( 101 => 'Tónico calmante 150 ml', 102 => 'Sérum de vitamina C', 103 => 'Crema hidratante', 104 => 'Mascarilla' );
	$lines = array();
	foreach ( $products as $product => $qty ) {
		$lines[] = array( 'product' => $product, 'qty' => $qty, 'name' => $names[ $product ] ?? 'Producto ' . $product );
	}
	$GLOBALS['M2']['orders'][ $id ] = array( 'user' => $user, 'status' => $status, 'at' => M2_NOW - $days_ago * M2_DAY, 'lines' => $lines, 'meta' => $meta );
}

/**
 * Trabajos abiertos de la agenda.
 *
 * @param array<string,mixed> $e Entorno.
 */
function m2_open( array $e ): int {
	return count( array_filter( $e['store']->rows, static fn( array $job ): bool => in_array( $job['status'], array( 'scheduled', 'held' ), true ) ) );
}

/**
 * Reservas todavía en poder de alguien (ni enviadas ni liberadas).
 *
 * @param array<string,mixed> $e Entorno.
 */
function m2_held( array $e ): int {
	return count( array_filter( $e['res']->rows, static fn( array $r ): bool => 'held' === $r['state'] ) );
}

/**
 * Agenda el aviso y adelanta el reloj hasta su hora de salida.
 *
 * @param array<string,mixed> $e Entorno.
 * @return array<string,mixed>
 */
function m2_due( array &$e ): array {
	$plan = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_same( $plan['status'], 'scheduled', 'plan agenda' );
	$e['clock']->at = strtotime( $plan['due_at'] ) + 60;
	return $plan;
}

/**
 * Prefs guardadas del usuario 7.
 *
 * @return array<int,array<string,int>>
 */
function m2_prefs(): array {
	$raw = $GLOBALS['M2']['meta'][7][ Repurchase::PREFS_KEY ] ?? array();
	return is_array( $raw ) ? $raw : array();
}

/**
 * Hora de salida (9:00 de Bogotá) del día en que cae un instante.
 *
 * @param int $at Instante UTC.
 */
function m2_slot( int $at ): string {
	return gmdate( 'Y-m-d\TH:i:s\Z', PlanReorder::slot( $at ) );
}

$tests = array();

// ---------------------------------------------------------------- reloj puro

$tests['clock_math'] = static function (): void {
	// Una unidad, dos unidades y una recompra que se suma a lo que quedaba.
	m2_same( ReplenishmentClock::runout( array( array( 'at' => 0, 'quantity' => 1 ) ), 60 ), 60 * M2_DAY, 'una unidad de 60 días' );
	m2_same( ReplenishmentClock::runout( array( array( 'at' => 0, 'quantity' => 2 ) ), 60 ), 120 * M2_DAY, 'dos unidades duplican el plazo' );
	m2_same( ReplenishmentClock::runout( array( array( 'at' => 0, 'quantity' => 1 ), array( 'at' => 30 * M2_DAY, 'quantity' => 1 ) ), 60 ), 120 * M2_DAY, 'recompra anticipada suma a lo que quedaba' );
	m2_same( ReplenishmentClock::runout( array( array( 'at' => 30 * M2_DAY, 'quantity' => 1 ), array( 'at' => 0, 'quantity' => 1 ) ), 60 ), 120 * M2_DAY, 'el orden de entrada no importa' );
	m2_same( ReplenishmentClock::runout( array( array( 'at' => 0, 'quantity' => 1 ), array( 'at' => 100 * M2_DAY, 'quantity' => 1 ) ), 60 ), 160 * M2_DAY, 'si ya se había terminado, cuenta desde la nueva compra' );
	// Antelación: unos días antes; menos si el plazo es corto; nunca cero ni más de siete.
	m2_same( ReplenishmentClock::lead_days( 60 ), 7, 'antelación de 60 días' );
	m2_same( ReplenishmentClock::lead_days( 20 ), 5, 'antelación de 20 días' );
	m2_same( ReplenishmentClock::lead_days( 4 ), 1, 'antelación mínima' );
	m2_same( ReplenishmentClock::lead_days( 700 ), 7, 'antelación máxima' );
};

// ---------------------------------------------------------------- camino normal

$tests['sixty_days_today'] = static function (): void {
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 1 ) );
	$plan = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_same( $plan['status'], 'scheduled', 'agenda al comprar' );
	m2_same( $plan['due_at'], m2_slot( M2_NOW + 53 * M2_DAY ), 'siete días antes de terminar (día 53 de 60)' );
	$gap = ( M2_NOW + 60 * M2_DAY - strtotime( $plan['due_at'] ) ) / M2_DAY;
	m2_expect( $gap >= 5 && $gap <= 8, 'unos días antes de terminar' );
	m2_same( $e['clockwork']->plan( $e['scope'], 7, $e['thread'] )['job_id'], $plan['job_id'], 'el plan es idempotente' );
	m2_same( m2_open( $e ), 1, 'un solo trabajo' );
	// Antes de la hora no sale ni reserva.
	m2_same( $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] )['status'], 'not_due', 'antes de la hora' );
	m2_same( 0, count( $e['res']->rows ), 'antes de la hora no reserva' );
	$e['clock']->at = strtotime( $plan['due_at'] ) + 60;
	$sent           = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_same( $sent['status'], 'send', 'sale el día del aviso' );
	m2_expect( str_contains( $sent['text'], 'Tónico calmante 150 ml × 1 — $85.000' ) && str_contains( $sent['text'], '$85.000 en productos' ), 'productos, cantidad y precio de hoy' );
	m2_expect( str_contains( $sent['text'], PlanReorder::date_label( M2_NOW + 60 * M2_DAY ) ), 'fecha estimada de término' );
	m2_expect( str_contains( $sent['text'], 'carrito' ) && str_contains( $sent['text'], 'todavía me queda' ), 'carrito y salida «todavía me queda»' );
	m2_same( 0, preg_match( '/se (te )?(acab|agot)|descuento|cup[oó]n|gratis|\d+\s?%|oferta/iu', $sent['text'] ), 'sin afirmar agotamiento ni prometer' );
	m2_same( $sent['cart'], array( array( 'product_id' => 101, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'unit_cents' => 8500000, 'line_cents' => 8500000, 'label' => 'Tónico calmante 150 ml' ) ), 'carrito armado' );
	m2_same( $sent['total_cents'], 8500000, 'total del carrito' );
	m2_same( $sent['ref'], 'repurchase:' . $e['adapter']->subject( 7 )['person'] . ':' . PlanReorder::period( $e['clock']->at ), 'reserva por persona y semana, la misma del aviso de OUT07' );
	m2_same( m2_held( $e ), 1, 'reserva tomada' );
	m2_same( $e['clockwork']->finished( $sent, 'sent' ), 'sent', 'enviado' );
	m2_same( m2_prefs()[101]['notified_for'], M2_NOW, 'marca de avisado' );
	// No se repite: ni al salir ni al planear.
	m2_same( $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] )['status'], 'cancelled', 'no sale otra vez' );
	m2_same( $e['clockwork']->plan( $e['scope'], 7, $e['thread'] )['status'], 'none', 'no se vuelve a agendar' );
};

$tests['quantity_doubles'] = static function (): void {
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 2 ) );
	$plan = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_same( $plan['due_at'], m2_slot( M2_NOW + 113 * M2_DAY ), 'dos unidades: 120 días, aviso el día 113' );
	$e['clock']->at = strtotime( $plan['due_at'] ) + 60;
	$sent           = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_expect( 'send' === $sent['status'] && str_contains( $sent['text'], '× 2 — $170.000' ) && 2 === $sent['cart'][0]['quantity'] && 17000000 === $sent['cart'][0]['line_cents'], 'el carrito lleva las dos unidades' );
	m2_expect( str_contains( $sent['text'], PlanReorder::date_label( M2_NOW + 120 * M2_DAY ) ), 'la fecha estimada es la de los 120 días' );
	// Plazo corto: menos antelación (33 días: ocho días de cuarto, tope siete).
	$e2 = m2_env();
	$GLOBALS['M2']['durations'][104] = 12;
	m2_order( 6002, 0, array( 104 => 1 ) );
	m2_same( $e2['clockwork']->plan( $e2['scope'], 7, $e2['thread'] )['due_at'], m2_slot( M2_NOW + 9 * M2_DAY ), 'plazo de 12 días: aviso 3 días antes' );
};

$tests['grouping'] = static function (): void {
	// Producto de 30 días (aviso el día 23) y de 33 (día 26): caen a menos de 7 días y salen en un solo aviso. El de 60 (día 53) no.
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 1, 102 => 1, 104 => 1 ) );
	$plan = m2_due( $e );
	m2_same( $plan['due_at'], m2_slot( M2_NOW + 23 * M2_DAY ), 'primero el de 30 días' );
	$sent = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_same( array_column( $sent['cart'], 'product_id' ), array( 102, 104 ), 'dos productos en el carrito' );
	m2_expect( str_contains( $sent['text'], 'Sérum' ) && str_contains( $sent['text'], 'Mascarilla' ) && ! str_contains( $sent['text'], 'Tónico' ), 'el de 60 días espera' );
	m2_same( $sent['total_cents'], 12000000 + 5000000, 'total de los dos' );
	m2_same( $e['clockwork']->finished( $sent, 'sent' ), 'sent', 'enviado' );
	// Pasada la semana (tope de contacto), el siguiente aviso es el del tónico.
	$e['clock']->at += 8 * M2_DAY;
	$next = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_same( $next['status'], 'scheduled', 'queda agendado el del tónico' );
	m2_same( $next['due_at'], m2_slot( M2_NOW + 53 * M2_DAY ), 'día 53' );
	m2_same( m2_open( $e ), 1, 'solo el nuevo trabajo está abierto' );
};

// ---------------------------------------------------------------- sin duración

$tests['no_duration'] = static function (): void {
	$e = m2_env();
	m2_order( 6001, 0, array( 103 => 1 ) );
	$r = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_expect( 'none' === $r['status'] && 'no_duration' === $r['reason'], 'sin duración no hay aviso' );
	m2_same( array(), $e['store']->rows, 'ni borrador' );
	m2_same( array(), $GLOBALS['M2']['writes'], 'ni escrituras' );
	// Con uno que sí tiene, el aviso solo nombra ese.
	m2_order( 6002, 0, array( 101 => 1, 103 => 1 ) );
	$e['clock']->at = strtotime( m2_due( $e )['due_at'] ) + 60;
	$sent           = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_expect( 'send' === $sent['status'] && array( 101 ) === array_column( $sent['cart'], 'product_id' ) && ! str_contains( $sent['text'], 'Crema' ), 'solo el que tiene duración' );
	// Duraciones fuera del rango de la ficha equivalen a no tenerla.
	foreach ( array( 0, 6, 731, 9999, -60 ) as $days ) {
		$x                               = m2_env();
		$GLOBALS['M2']['durations'][101] = $days;
		m2_order( 6001, 0, array( 101 => 1 ) );
		m2_same( $x['clockwork']->plan( $x['scope'], 7, $x['thread'] )['reason'], 'no_duration', 'duración fuera de rango ' . $days );
	}
	// Un tipo ajeno o una lectura caída es error, nunca «sin duración».
	foreach ( array( '60', 60.0, true, array( 60 ) ) as $odd ) {
		$x                               = m2_env();
		$GLOBALS['M2']['durations'][101] = $odd;
		m2_order( 6001, 0, array( 101 => 1 ) );
		m2_same( $x['clockwork']->plan( $x['scope'], 7, $x['thread'] )['status'], 'error', 'duración de tipo ajeno' );
	}
	$x                                 = m2_env();
	$GLOBALS['M2']['duration_down']    = true;
	m2_order( 6001, 0, array( 101 => 1 ) );
	m2_same( $x['clockwork']->plan( $x['scope'], 7, $x['thread'] )['status'], 'error', 'ficha caída es error' );
	m2_same( array(), $x['store']->rows, 'sin borrador si falla la lectura' );
};

$tests['duration_removed_after_scheduling'] = static function (): void {
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 1 ) );
	$plan = m2_due( $e );
	unset( $GLOBALS['M2']['durations'][101] );
	$r = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_expect( 'cancelled' === $r['status'] && 'nothing_due' === $r['reason'], 'sin duración al salir no sale' );
	m2_same( m2_held( $e ), 0, 'sin reserva' );
	m2_same( 'cancelled', $e['store']->rows[ $plan['job_id'] ]['status'], 'el borrador se cancela' );
};

// ---------------------------------------------------------------- recompra

$tests['early_repurchase_cancels'] = static function (): void {
	$e = m2_env();
	m2_order( 6001, 55, array( 101 => 1 ) ); // Termina en 5 días; el aviso ya debió salir.
	$plan = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_same( $plan['status'], 'scheduled', 'agendado' );
	// Recompra anticipada.
	m2_order( 6002, 1, array( 101 => 1 ) );
	$r = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_expect( 'cancelled' === $r['status'] && 'superseded' === $r['reason'], 'la recompra cancela el aviso' );
	m2_same( 'cancelled', $e['store']->rows[ $plan['job_id'] ]['status'], 'borrador cancelado' );
	m2_same( 0, count( $e['res']->rows ), 'sin reserva' );
	// El plan recalculado suma el plazo a lo que quedaba: termina a los 65 días y el aviso va al día 58.
	$next = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_same( $next['status'], 'scheduled', 'nuevo borrador' );
	m2_same( $next['due_at'], m2_slot( M2_NOW + 58 * M2_DAY ), 'el nuevo aviso cuenta lo que quedaba' );
	m2_expect( $next['job_id'] !== $plan['job_id'] && 1 === m2_open( $e ), 'un trabajo abierto, distinto' );
};

$tests['repurchase_in_the_race'] = static function (): void {
	// Una compra que llega entre la lectura y la reserva, o durante la evidencia, no deja salir nada.
	foreach ( array( 1, 2 ) as $offset ) {
		$e = m2_env();
		m2_order( 6001, 0, array( 101 => 1 ) );
		m2_due( $e );
		$e['facts']->hooks[ $e['facts']->reads + $offset ] = static function (): void {
			m2_order( 6002, 0, array( 101 => 1 ) );
			$GLOBALS['M2']['orders'][6002]['at'] = $GLOBALS['M2']['orders'][6001]['at'] + 10;
		};
		$r = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
		m2_expect( 'send' !== $r['status'] && 'cancelled' === $r['status'], 'compra en la carrera, lectura ' . $offset );
		m2_same( m2_held( $e ), 0, 'sin reservas abiertas, lectura ' . $offset );
	}
	// Un aplazamiento que llega con la reserva ya tomada gana la carrera: se libera y no sale.
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 1 ) );
	m2_due( $e );
	$e['facts']->hooks[ $e['facts']->reads + 2 ] = static function () use ( $e ): void {
		$e['adapter']->defer( 7, 101, M2_NOW + 200 * M2_DAY );
	};
	$r = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_expect( 'send' !== $r['status'] && 'superseded' === $r['reason'], 'aplazamiento con la reserva tomada' );
	m2_same( m2_held( $e ), 0, 'la reserva se libera' );
};

$tests['defer_moves_notice'] = static function (): void {
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 1 ) );
	$first = m2_due( $e );
	// «Todavía me queda»: el aviso nunca se adelanta y se mueve a la fecha pedida.
	m2_same( true, $e['adapter']->defer( 7, 101, M2_NOW + 80 * M2_DAY ), 'aplazamiento guardado' );
	$r = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_same( $r['reason'], 'superseded', 'el borrador viejo ya no corresponde' );
	$next = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_same( $next['due_at'], m2_slot( M2_NOW + 80 * M2_DAY ), 'nuevo aviso en la fecha aplazada' );
	m2_same( 'cancelled', $e['store']->rows[ $first['job_id'] ]['status'], 'el anterior queda cancelado' );
	// Un aplazamiento anterior al aviso no lo adelanta.
	$x = m2_env();
	m2_order( 6001, 0, array( 101 => 1 ) );
	$x['adapter']->defer( 7, 101, M2_NOW + 10 * M2_DAY );
	m2_same( $x['clockwork']->plan( $x['scope'], 7, $x['thread'] )['due_at'], m2_slot( M2_NOW + 53 * M2_DAY ), 'nunca se adelanta' );
};

// ---------------------------------------------------------------- cancelaciones y bloqueos

$tests['cancellations_and_blocks'] = static function (): void {
	// Baja, incidencia y falta de autorización cancelan; ningún caso reserva ni envía.
	foreach ( array( 'withdrawn' => 'withdrawn', 'issue' => 'issue_open', 'authorized' => 'commercial_blocked' ) as $flag => $reason ) {
		$e = m2_env();
		m2_order( 6001, 0, array( 101 => 1 ) );
		$plan = m2_due( $e );
		if ( 'authorized' === $flag ) {
			$e['facts']->authorized = false;
		} else {
			$e['facts']->$flag = true;
		}
		$r = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
		m2_expect( 'send' !== $r['status'] && $reason === $r['reason'], 'causa ' . $flag . ': ' . json_encode( $r ) );
		m2_same( 'cancelled', $e['store']->rows[ $plan['job_id'] ]['status'], 'borrador cancelado: ' . $flag );
		m2_same( 0, count( $e['res']->rows ), 'sin reserva: ' . $flag );
		// El plan cancelado no revive solo.
		m2_expect( 'scheduled' !== $e['clockwork']->plan( $e['scope'], 7, $e['thread'] )['status'], 'no revive: ' . $flag );
	}
	// Sin autorización desde el principio, no se crea borrador.
	$e                      = m2_env();
	$e['facts']->authorized = false;
	m2_order( 6001, 0, array( 101 => 1 ) );
	m2_expect( 'scheduled' !== $e['clockwork']->plan( $e['scope'], 7, $e['thread'] )['status'] && array() === $e['store']->rows, 'sin autorización no hay borrador' );
	// Evidencia ilegible: error y el borrador se conserva (no se confunde con una baja).
	$e    = m2_env();
	m2_order( 6001, 0, array( 101 => 1 ) );
	$plan = m2_due( $e );
	$e['facts']->throw = true;
	m2_same( $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] )['status'], 'error', 'evidencia caída' );
	m2_same( 'scheduled', $e['store']->rows[ $plan['job_id'] ]['status'], 'el borrador se conserva' );
	$e['facts']->throw = false;
	// Instagram no recibe recetas comerciales.
	$ig = $e['scope'];
	$ig['channel'] = 'instagram';
	m2_same( $e['clockwork']->before_send( $ig, 7, $e['thread'] )['reason'], 'channel_blocked', 'solo WhatsApp' );
};

$tests['email_and_weekly_cap'] = static function (): void {
	// El correo de recompra ya salió por ese pedido: el chat no repite.
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 1 ), 'completed', array( '_bsc_repurchase_recommendation_email_sent_at' => '2026-12-18' ) );
	m2_same( $e['clockwork']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'nothing_due', 'correo ya enviado' );
	// El correo sale entre el plan y el envío.
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 1 ) );
	$plan = m2_due( $e );
	$GLOBALS['M2']['orders'][6001]['meta']['_bsc_repurchase_recommendation_email_sent_at'] = '2026-12-18';
	m2_same( $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] )['reason'], 'nothing_due', 'correo posterior' );
	m2_same( 'cancelled', $e['store']->rows[ $plan['job_id'] ]['status'], 'cancelado' );
	// Otro contacto comercial esta semana: cede sin cancelar.
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 1 ) );
	m2_due( $e );
	$person                   = $e['adapter']->subject( 7 )['person'];
	$e['res']->rows['otro:1'] = array( 'token' => 'x', 'state' => 'sent', 'person' => $person, 'at' => $e['clock']->at - 2 * M2_DAY );
	$r                        = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_expect( 'blocked' === $r['status'] && 'weekly_limit' === $r['reason'], 'tope semanal' );
	m2_same( 1, m2_open( $e ), 'el borrador se conserva' );
	m2_same( 0, m2_held( $e ), 'sin reservas abiertas' );
};

$tests['availability_at_send'] = static function (): void {
	// Lo agotado no se ofrece; si nada queda, se cancela sin reservar.
	$e = m2_env();
	m2_order( 6001, 0, array( 102 => 1, 104 => 1 ) );
	m2_due( $e );
	$e['catalog']->items[102]['available'] = false;
	$sent                                  = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_expect( 'send' === $sent['status'] && array( 104 ) === array_column( $sent['cart'], 'product_id' ) && ! str_contains( $sent['text'], 'Sérum' ), 'solo lo disponible' );
	m2_same( $e['clockwork']->finished( $sent, 'failed' ), 'released', 'un envío fallido libera' );
	m2_same( array(), m2_prefs(), 'sin marcar si falló' );
	$e['catalog']->items[104]['available'] = false;
	$r                                     = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_expect( 'cancelled' === $r['status'] && 'unavailable' === $r['reason'] && 0 === m2_held( $e ), 'nada disponible cancela' );
	// Catálogo caído: error y el borrador se conserva.
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 1 ) );
	$plan                = m2_due( $e );
	$e['catalog']->down  = true;
	m2_same( $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] )['status'], 'error', 'catálogo caído' );
	m2_same( 'scheduled', $e['store']->rows[ $plan['job_id'] ]['status'], 'borrador conservado' );
	// Precio de hoy, no el de la compra.
	$e['catalog']->down                = false;
	$e['catalog']->items[101]['price'] = 9100000;
	m2_same( $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] )['total_cents'], 9100000, 'precio de hoy' );
};

$tests['stale'] = static function (): void {
	// Si ya pasó un mes desde que debió terminar, el aviso no tiene sentido.
	$e = m2_env();
	m2_order( 6001, 91, array( 101 => 1 ) );
	$r = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_expect( 'none' === $r['status'] && 'nothing_due' === $r['reason'] && array() === $e['store']->rows, 'terminó hace más de un mes: no se agenda' );
	// Terminó hace 25 días: todavía sirve, y el aviso queda con fecha pasada para salir ya.
	$x = m2_env();
	m2_order( 6001, 85, array( 101 => 1 ) );
	m2_same( $x['clockwork']->plan( $x['scope'], 7, $x['thread'] )['status'], 'scheduled', 'dentro del mes' );
	// Un producto de 730 días, 99 unidades: más allá del límite, no se agenda.
	$y = m2_env();
	$GLOBALS['M2']['durations'][101] = 730;
	m2_order( 6001, 0, array( 101 => 99 ) );
	m2_same( $y['clockwork']->plan( $y['scope'], 7, $y['thread'] )['reason'], 'nothing_due', 'fecha absurda' );
};

// ---------------------------------------------------------------- convivencia con OUT07

$tests['shared_slot_with_reorder'] = static function (): void {
	$e = m2_env();
	// Solo un producto sin duración, de hace 80 días: lo agenda `PlanReorder` por su ciclo estimado.
	m2_order( 6001, 80, array( 103 => 1 ) );
	$old = $e['reorder']->plan( $e['scope'], 7, $e['thread'] );
	m2_same( $old['status'], 'scheduled', 'PlanReorder agenda' );
	$r = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_expect( 'none' === $r['status'] && 'no_duration' === $r['reason'], 'el reloj no interviene sin duración' );
	m2_same( 'scheduled', $e['store']->rows[ $old['job_id'] ]['status'], 'el trabajo de OUT07 sigue abierto' );
	// Su trabajo no es del reloj: no sale por aquí.
	m2_same( $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] )['reason'], 'not_scheduled', 'no envía trabajos ajenos' );
	// Llega una compra de un producto con duración: manda el reloj y el trabajo anterior cede.
	m2_order( 6002, 0, array( 101 => 1 ) );
	$mine = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_same( $mine['status'], 'scheduled', 'el reloj agenda' );
	m2_same( 'cancelled', $e['store']->rows[ $old['job_id'] ]['status'], 'el de OUT07 cede' );
	m2_same( 1, m2_open( $e ), 'un solo trabajo abierto' );
	// Nada de lo del reloj se cancela al planear sin duraciones que cancelar: otro hilo, otra cuenta.
	$before = $e['store']->rows[ $mine['job_id'] ]['status'];
	m2_same( $before, 'scheduled', 'sigue abierto' );
	// La reserva semanal es la misma: tras avisar por el reloj, OUT07 no puede avisar esa semana.
	$e['clock']->at = strtotime( $mine['due_at'] ) + 60;
	$sent           = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_same( $sent['status'], 'send', 'sale' );
	m2_same( $e['clockwork']->finished( $sent, 'sent' ), 'sent', 'enviado' );
	m2_same( 1, count( array_filter( $e['res']->rows, static fn( array $r ): bool => 'sent' === $r['state'] ) ), 'la reserva queda enviada' );
	// La regla de conexión (reloj primero, OUT07 solo si no hay duración) deja a OUT07 sin tocar el trabajo del reloj.
	$wired = static function ( array $e ): string {
		$r = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
		return 'no_duration' === $r['reason'] ? (string) $e['reorder']->plan( $e['scope'], 7, $e['thread'] )['status'] : (string) $r['status'];
	};
	m2_expect( in_array( $wired( $e ), array( 'scheduled', 'none', 'cancelled' ), true ), 'conexión por reglas' );
};

$tests['foreign_job_untouched'] = static function (): void {
	// Con una duración vencida (nada que avisar) el reloj no cancela el trabajo de OUT07 que ocupa la casilla.
	$e = m2_env();
	m2_order( 6001, 80, array( 103 => 1 ) );
	m2_order( 6002, 91, array( 101 => 1 ) );
	$old = $e['reorder']->plan( $e['scope'], 7, $e['thread'] );
	m2_same( $old['status'], 'scheduled', 'OUT07 agenda por su ciclo' );
	$r = $e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_same( $r['reason'], 'nothing_due', 'el reloj no tiene nada vigente' );
	m2_same( 'scheduled', $e['store']->rows[ $old['job_id'] ]['status'], 'el trabajo ajeno sigue abierto' );
	// Y una baja tampoco lo cancela desde aquí: su dueño lo evaluará.
	$e['facts']->withdrawn = true;
	$e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
	m2_same( 'scheduled', $e['store']->rows[ $old['job_id'] ]['status'], 'ni con baja' );
};

// ---------------------------------------------------------------- identidad, apagado y lecturas

$tests['identity_and_off'] = static function (): void {
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 1 ) );
	foreach ( array( array( 8, M2_THREAD ), array( 7, M2_OTHER ), array( 7, 'no-existe' ), array( 7, "x\n" ), array( 0, M2_THREAD ) ) as [ $user, $thread ] ) {
		$r = $e['clockwork']->plan( $e['scope'], $user, $thread );
		m2_expect( in_array( $r['status'], array( 'skip' ), true ), 'plan rechaza hilo ajeno ' . $thread );
		m2_same( 'skip', $e['clockwork']->before_send( $e['scope'], $user, $thread )['status'], 'before_send rechaza hilo ajeno' );
	}
	m2_same( 0, $GLOBALS['M2']['history_reads'], 'un hilo ajeno no lee pedidos' );
	m2_same( array(), $e['store']->rows, 'ni agenda' );
	$e['sw']->on = false;
	m2_same( 'off', $e['clockwork']->plan( $e['scope'], 7, $e['thread'] )['status'], 'apagado: plan' );
	m2_same( 'off', $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] )['status'], 'apagado: before_send' );
	m2_same( 0, $GLOBALS['M2']['history_reads'], 'apagado no lee pedidos' );
	m2_same( array(), $GLOBALS['M2']['writes'], 'apagado no escribe' );
	// Cada cuenta ve solo lo suyo.
	$e['sw']->on = true;
	m2_order( 6100, 0, array( 102 => 1 ), 'completed', array(), 8 );
	$a = $e['clockwork']->plan( $e['scope'], 7, M2_THREAD );
	$b = $e['clockwork']->plan( $e['scope'], 8, M2_OTHER );
	m2_expect( 'scheduled' === $a['status'] && 'scheduled' === $b['status'] && $a['job_id'] !== $b['job_id'] && 2 === count( $e['store']->rows ), 'un trabajo por hilo' );
};

$tests['read_failures'] = static function (): void {
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 1 ) );
	$GLOBALS['M2']['history_down'] = true;
	m2_same( $e['clockwork']->plan( $e['scope'], 7, $e['thread'] )['status'], 'error', 'tienda caída: plan' );
	m2_same( $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] )['status'], 'error', 'tienda caída: before_send' );
	m2_same( array(), $e['store']->rows, 'sin efectos' );
	$GLOBALS['M2']['history_down'] = false;
	// Libro incompleto: se rechaza al construir.
	$ledger = $e['adapter']->ledger();
	unset( $ledger['prefs'] );
	$threw = false;
	try {
		new ReplenishmentClock( $ledger, static fn(): ?int => 60, $e['catalog'], $e['clock'], $e['store'], $e['agenda'], new ReserveContact( $e['res'], $e['facts'] ), $e['facts'], $e['copy'], static fn(): bool => true );
	} catch ( InvalidArgumentException ) {
		$threw = true;
	}
	m2_expect( $threw, 'libro incompleto' );
	// Libro fuera de contrato: error.
	$bad            = $e['adapter']->ledger();
	$bad['history'] = static fn( int $user ): array => array( array( 'order_id' => 1, 'at' => M2_NOW, 'lines' => array( array( 'product_id' => 101, 'quantity' => 0, 'name' => 'x' ) ) ) );
	$clock          = new ReplenishmentClock( $bad, static fn(): ?int => 60, $e['catalog'], $e['clock'], $e['store'], $e['agenda'], new ReserveContact( $e['res'], $e['facts'] ), $e['facts'], $e['copy'], static fn(): bool => true );
	m2_same( $clock->plan( $e['scope'], 7, $e['thread'] )['status'], 'error', 'historial fuera de contrato' );
};

$tests['template'] = static function (): void {
	$text = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/replenish.md' );
	m2_same( 0, preg_match( "/\r/", $text ), 'LF' );
	$sections = PlanReorder::sections( $text, array( 'notice' ) );
	m2_expect( array( 'notice' ) === array_keys( $sections ), 'una sola sección' );
	preg_match_all( '/\{\{([a-z_]+)\}\}/', $sections['notice'], $found );
	$markers = array_unique( $found[1] );
	sort( $markers );
	m2_same( $markers, array( 'date', 'items', 'total' ), 'marcadores exactos' );
	m2_same( 0, preg_match( '/<|>|se (te )?(acab|agot)|descuento|cup[oó]n|gratis|\d+\s?%|oferta|promoci/iu', $sections['notice'] ), 'sin afirmar agotamiento ni prometer' );
	// Un nombre hostil sale limpio.
	$e                                = m2_env();
	$e['catalog']->items[101]['label'] = '<b>Tónico</b> {{total}} ' . "\x07";
	m2_order( 6001, 0, array( 101 => 1 ) );
	m2_due( $e );
	$sent = $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] );
	m2_expect( 'send' === $sent['status'] && ! str_contains( $sent['text'], '<' ) && ! str_contains( $sent['text'], '{{' ) && ! str_contains( $sent['text'], "\x07" ), 'nombre hostil limpio' );
	// Plantilla rota: error y la reserva se libera.
	$e                  = m2_env();
	$e['copy']->broken  = true;
	m2_order( 6001, 0, array( 101 => 1 ) );
	m2_due( $e );
	m2_same( $e['clockwork']->before_send( $e['scope'], 7, $e['thread'] )['status'], 'error', 'plantilla rota' );
	m2_same( 0, m2_held( $e ), 'sin reserva abierta' );
};

$tests['isolation'] = static function (): void {
	// Repetir las operaciones no deja trabajos de más y solo se escriben los metadatos propios del chat.
	$e = m2_env();
	m2_order( 6001, 0, array( 101 => 1, 102 => 1 ) );
	$jobs = 0;
	for ( $i = 0; $i < 3; ++$i ) {
		$e['clockwork']->plan( $e['scope'], 7, $e['thread'] );
		$jobs = max( $jobs, count( $e['store']->rows ) );
	}
	m2_same( $jobs, 1, 'repetir el plan no crea trabajos' );
	m2_same( array_values( array_unique( $GLOBALS['M2']['writes'] ) ), array( 'user:' . Repurchase::JOBS_KEY ), 'solo la referencia del trabajo' );
	m2_same( 0, m2_held( $e ), 'sin reservas abiertas' );
	$source = (string) file_get_contents( __DIR__ . '/../../src/Application/Outreach/ReplenishmentClock.php' );
	m2_same( 0, preg_match( '/update_meta_data|update_post_meta|add_meta_data|->save\(|wp_insert_|\$wpdb/', $source ), 'sin escrituras ajenas en el código' );
};

$order = array_keys( $tests );
foreach ( array( $order, array_reverse( $order ) ) as $run ) {
	foreach ( $run as $name ) {
		$tests[ $name ]();
	}
}
m2_reset();
echo "MKT02 OK\n";
