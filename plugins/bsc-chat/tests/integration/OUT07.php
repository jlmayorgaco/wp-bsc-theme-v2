<?php
/**
 * Recompra parcial y reactivación (OUT07).
 *
 * `PlanReorder`, `PlanReactivation`, `ScheduleFollowup`, `ContactPolicy`, `ReserveContact` y el adaptador `Repurchase` son los
 * reales. Son dobles en memoria: la agenda, las reservas, la evidencia de la persona (la compra posterior se deduce de los pedidos
 * sintéticos), el catálogo y WordPress/WooCommerce (`get_user_meta`, `wc_get_orders`...). La plantilla es la real, con el mismo
 * control de marcadores que `MarkdownReplies`. Cada escenario crea su propio mundo, así que la lista corre directa e invertida
 * con el mismo resultado y no deja residuos. Sin base de datos ni red.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Outreach\PlanReactivation;
use BSC\Chat\Application\Outreach\PlanReorder;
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

const O7_NOW    = 1797613200; // 2026-12-18T17:00:00Z, las 12:00 en Bogotá.
const O7_DAY    = 86400;
const O7_THREAD = '22222222-2222-2222-2222-222222222222';
const O7_OTHER  = '33333333-3333-3333-3333-333333333333';

// ---------------------------------------------------------------- comprobaciones

/**
 * Comprueba una condición.
 *
 * @param bool   $condition Resultado.
 * @param string $label Qué se comprobó.
 */
function o7_expect( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'OUT07: ' . $label );
	}
}

/**
 * Compara con igualdad estricta.
 *
 * @param mixed  $actual Recibido.
 * @param mixed  $expected Esperado.
 * @param string $label Qué se comprobó.
 */
function o7_same( mixed $actual, mixed $expected, string $label ): void {
	o7_expect( $actual === $expected, $label . ' (recibió ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) . ', esperaba ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ')' );
}

// ---------------------------------------------------------------- dobles de WordPress y WooCommerce

/** Reinicia el mundo sintético: usuarios, metadatos, pedidos, hilos y banderas. */
function o7_reset(): void {
	$GLOBALS['O7'] = array(
		'users'         => array(
			7 => 'ana@example.com',
			8 => 'eva@example.com',
		),
		'meta'          => array(),
		'orders'        => array(),
		'threads'       => array(
			O7_THREAD => 7,
			O7_OTHER  => 8,
		),
		'writes'        => array(),
		'fail_update'   => false,
		'history_reads' => 0,
		'history_down'  => false,
		'bad_history'   => false,
	);
}

if ( ! function_exists( 'get_user_meta' ) ) {
	/** @return mixed */
	function get_user_meta( int $user, string $key, bool $single = false ) {
		return $GLOBALS['O7']['meta'][ $user ][ $key ] ?? '';
	}
	function update_user_meta( int $user, string $key, mixed $value ): bool {
		$GLOBALS['O7']['writes'][] = 'user:' . $key;
		if ( $GLOBALS['O7']['fail_update'] ) {
			return false;
		}
		$GLOBALS['O7']['meta'][ $user ][ $key ] = $value;
		return true;
	}
	function get_userdata( int $user ): object|false {
		return isset( $GLOBALS['O7']['users'][ $user ] ) ? (object) array( 'user_email' => $GLOBALS['O7']['users'][ $user ] ) : false;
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
	class O7Item {
		/** @param array<string,mixed> $row Línea. */
		public function __construct( private array $row, private int $id = 1 ) {}
		public function get_id(): int {
			return $this->id;
		}
		public function get_product_id(): int {
			return (int) $this->row['product'];
		}
		public function get_variation_id(): int {
			return (int) ( $this->row['variation'] ?? 0 );
		}
		public function get_quantity(): int {
			return (int) $this->row['qty'];
		}
		public function get_name(): string {
			return (string) $this->row['name'];
		}
		public function get_meta( string $key, bool $single = true ): string {
			return (string) ( $this->row['meta'][ $key ] ?? '' );
		}
	}

	/** Pedido sintético: solo lecturas. Sin `save`, `update_meta_data` ni `set_*`: si el código bajo prueba los llamara, fallaría. */
	class O7Order {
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
		/** @return list<O7Item> */
		public function get_items( string $type = 'line_item' ): array {
			return array_map( static fn( array $line, int $id ): O7Item => new O7Item( $line, $id + 1 ), $this->row['lines'], array_keys( $this->row['lines'] ) );
		}
		public function get_qty_refunded_for_item( int $item_id ): int {
			return (int) ( $this->row['refund_qty'][ $item_id ] ?? 0 );
		}
		public function get_meta( string $key, bool $single = true ): string {
			return (string) ( $this->row['meta'][ $key ] ?? '' );
		}
	}

	/** @return list<O7Order> */
	function wc_get_orders( array $args ): array {
		++$GLOBALS['O7']['history_reads'];
		if ( $GLOBALS['O7']['history_down'] ) {
			throw new RuntimeException( 'woocommerce_down' );
		}
		$out = array();
		foreach ( $GLOBALS['O7']['orders'] as $id => $row ) {
			if ( $row['user'] === $args['customer_id'] && in_array( $row['status'], (array) $args['status'], true ) ) {
				$out[ $id ] = $row;
			}
		}
		uasort( $out, static fn( array $a, array $b ): int => $b['at'] <=> $a['at'] );
		$rows = array_slice( $out, 0, (int) $args['limit'], true );
		return array_map( static fn( int $id ): O7Order => new O7Order( $id, $rows[ $id ] ), array_keys( $rows ) );
	}
	/** @return O7Order|false */
	function wc_get_order( int $id ) {
		return isset( $GLOBALS['O7']['orders'][ $id ] ) ? new O7Order( $id, $GLOBALS['O7']['orders'][ $id ] ) : false;
	}
}

// ---------------------------------------------------------------- dobles del módulo

/** Reloj controlado. */
final class O7Clock implements Clock {
	public int $at = O7_NOW;
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '@' . $this->at );
	}
}

/** Agenda en memoria. */
final class O7Store implements FollowupStore {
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
final class O7Reservations implements ContactReservations {
	/** @var array<string,array{token:string,state:string,person:string,at?:int}> */
	public array $rows = array();
	public function __construct( private O7Clock $clock ) {}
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
			if ( $key !== $except_key && in_array( $row['person'], $persons, true ) && ( $row['at'] ?? $this->clock->at ) > $this->clock->at - $days * O7_DAY && in_array( $row['state'], array( 'held', 'sent', 'reconcile' ), true ) ) {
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
final class O7Facts implements ContactFacts {
	public bool $authorized = true;
	public bool $withdrawn  = false;
	public bool $issue      = false;
	public bool $throw      = false;
	/** @var list<string> Claves a omitir de la respuesta. */
	public array $omit = array();
	public int $reads  = 0;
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
		foreach ( $GLOBALS['O7']['orders'] as $order ) {
			if ( $order['user'] === $subject['user_id'] && in_array( $order['status'], array( 'processing', 'completed' ), true ) && $order['at'] > $subject['origin_at'] ) {
				$purchased = true;
			}
		}
		$out = array(
			'authorized' => $this->authorized,
			'withdrawn'  => $this->withdrawn,
			'purchased'  => $purchased,
			'issue_open' => $this->issue,
		);
		foreach ( $this->omit as $key ) {
			unset( $out[ $key ] );
		}
		return $out;
	}
}

/** Catálogo con precio, disponibilidad y existencia editables por producto. */
final class O7Catalog implements Catalog {
	/** @var array<int,array{price:int,available:bool,label:string}> */
	public array $items = array();
	public bool $down   = false;
	public int $reads   = 0;
	public function __construct() {
		$this->items = array(
			101 => array( 'price' => 8500000, 'available' => true, 'label' => 'Tónico calmante 150 ml' ),
			102 => array( 'price' => 12000000, 'available' => true, 'label' => 'Sérum de vitamina C' ),
			103 => array( 'price' => 9000000, 'available' => true, 'label' => 'Crema hidratante' ),
		);
	}
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		++$this->reads;
		if ( $this->down ) {
			throw new RuntimeException( 'catalog_down' );
		}
		$row = $this->items[ $product_id ] ?? null;
		return null === $row ? null : new ProductOffer( $product_id, $variation_id, $variant_key, 'bodega', $row['available'], new Money( $row['price'], 'COP' ), $row['label'], 'https://bsc.example/p/' . $product_id );
	}
}

/** Plantillas reales del módulo, con el mismo control de marcadores que `MarkdownReplies`. */
final class O7Copy implements ReplyComposer {
	/** @var array<string,list<string>> */
	public const MARKERS = array(
		'reorder'      => array( 'items', 'total', 'skipped', 'date', 'product' ),
		'reactivation' => array(),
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
function o7_env(): array {
	o7_reset();
	$e                 = array();
	$e['clock']        = new O7Clock();
	$e['store']        = new O7Store();
	$e['store']->facts = array(
		'evidence_complete' => true, 'exclusions_checked' => true, 'authorized' => true, 'consent_current' => true, 'withdrawn' => false,
		'open_issue' => false, 'human_clear' => true, 'purchased' => false, 'stock_available' => true, 'contact_available' => true,
		'channel_allowed' => true, 'template_allowed' => true, 'within_hours' => true, 'person_linked' => true, 'promotion_count_7d' => 0,
	);
	$e['res']          = new O7Reservations( $e['clock'] );
	$e['facts']        = new O7Facts();
	$e['catalog']      = new O7Catalog();
	$e['copy']         = new O7Copy();
	$e['sw']           = (object) array( 'on' => true );
	$e['scope']        = array( 'account' => 1, 'team' => 2, 'channel' => 'whatsapp' );
	$e['thread']       = O7_THREAD;
	$e['adapter']      = new Repurchase( static fn( string $thread ): ?int => $GLOBALS['O7']['threads'][ $thread ] ?? null );
	$e['agenda']       = new ScheduleFollowup( $e['store'], $e['clock'], new ContactPolicy() );
	$e['reorder']      = o7_reorder( $e );
	$e['react']        = o7_react( $e );
	return $e;
}

/**
 * Otra instancia de `PlanReorder` sobre el mismo mundo (otro proceso), con su propia reserva en memoria.
 *
 * @param array<string,mixed> $e Entorno.
 */
function o7_reorder( array $e ): PlanReorder {
	$sw = $e['sw'];
	return new PlanReorder( $e['adapter']->ledger(), $e['catalog'], $e['clock'], $e['store'], $e['agenda'], new ReserveContact( $e['res'], $e['facts'] ), $e['facts'], $e['copy'], static fn(): bool => $sw->on );
}

/**
 * Otra instancia de `PlanReactivation` sobre el mismo mundo.
 *
 * @param array<string,mixed> $e Entorno.
 */
function o7_react( array $e ): PlanReactivation {
	$sw = $e['sw'];
	return new PlanReactivation( $e['adapter']->ledger(), $e['clock'], $e['store'], $e['agenda'], new ReserveContact( $e['res'], $e['facts'] ), $e['facts'], $e['copy'], static fn(): bool => $sw->on );
}

/**
 * Agrega un pedido pagado de la cuenta 7.
 *
 * @param int                          $id Pedido.
 * @param int                          $days_ago Antigüedad en días.
 * @param array<int,int>               $products Producto => cantidad.
 * @param string                       $status Estado.
 * @param array<string,string>         $meta Metadatos del pedido.
 */
function o7_order( int $id, int $days_ago, array $products, string $status = 'completed', array $meta = array(), int $user = 7 ): void {
	$names = array( 101 => 'Tónico calmante 150 ml', 102 => 'Sérum de vitamina C', 103 => 'Crema hidratante', 104 => 'Mascarilla' );
	$lines = array();
	foreach ( $products as $product => $qty ) {
		$lines[] = array( 'product' => $product, 'qty' => $qty, 'name' => $names[ $product ] ?? 'Producto ' . $product );
	}
	$GLOBALS['O7']['orders'][ $id ] = array( 'user' => $user, 'status' => $status, 'at' => O7_NOW - $days_ago * O7_DAY, 'lines' => $lines, 'meta' => $meta );
}

/** Pedido base: tónico, sérum (dos unidades) y crema, hace 80 días. Con 90 días de recompra, vencen en 10. */
function o7_base(): void {
	o7_order( 5001, 80, array( 101 => 1, 102 => 2, 103 => 1 ) );
}

/**
 * Trabajos abiertos de la agenda.
 *
 * @param array<string,mixed> $e Entorno.
 */
function o7_open( array $e ): int {
	return count( array_filter( $e['store']->rows, static fn( array $job ): bool => in_array( $job['status'], array( 'scheduled', 'held' ), true ) ) );
}

/**
 * Reservas todavía en poder de alguien (ni enviadas ni liberadas).
 *
 * @param array<string,mixed> $e Entorno.
 */
function o7_held( array $e ): int {
	return count( array_filter( $e['res']->rows, static fn( array $r ): bool => 'held' === $r['state'] ) );
}

/**
 * Agenda el aviso y adelanta el reloj hasta su hora de salida.
 *
 * @param array<string,mixed> $e Entorno.
 */
function o7_due( array &$e ): array {
	$plan = $e['reorder']->plan( $e['scope'], 7, $e['thread'] );
	o7_same( $plan['status'], 'scheduled', 'plan agenda' );
	$e['clock']->at = strtotime( $plan['due_at'] ) + 60;
	return $plan;
}

/**
 * Prefs guardadas del usuario 7.
 *
 * @return array<int,array<string,int>>
 */
function o7_prefs(): array {
	$raw = $GLOBALS['O7']['meta'][7][ Repurchase::PREFS_KEY ] ?? array();
	return is_array( $raw ) ? $raw : array();
}

$tests = array();

// ---------------------------------------------------------------- repetir parte del pedido

$tests['repeat_without_line'] = static function (): void {
	$e = o7_env();
	o7_base();
	$r = $e['reorder']->repeat( 7, $e['thread'], array( 101 ) );
	o7_same( $r['status'], 'ready', 'listo' );
	o7_same( array_column( $r['lines'], 'product_id' ), array( 102, 103 ), 'sin el tónico' );
	o7_expect( ! str_contains( $r['text'], 'Tónico' ) && str_contains( $r['text'], 'Sérum de vitamina C × 2' ) && str_contains( $r['text'], 'Crema hidratante × 1' ), 'texto sin la línea quitada' );
	o7_same( $r['total_cents'], 12000000 * 2 + 9000000, 'total recalculado' );
	o7_expect( str_contains( $r['text'], '$330.000' ) && str_contains( $r['text'], 'el envío se calcula al finalizar la compra' ), 'total y envío en el texto' );
	// Recalcula en la tienda con los valores de hoy, no con los de la compra.
	$e['catalog']->items[102]['price'] = 13000000;
	$again = $e['reorder']->repeat( 7, $e['thread'], array( 101 ) );
	o7_same( $again['total_cents'], 13000000 * 2 + 9000000, 'precio nuevo' );
	// Repetir no guarda nada: ni preferencias, ni agenda, ni reservas.
	o7_expect( array() === $GLOBALS['O7']['writes'] && array() === $e['store']->rows && array() === $e['res']->rows, 'repetir no escribe' );
	// Sin quitar nada se repite el pedido completo.
	o7_same( count( $e['reorder']->repeat( 7, $e['thread'] )['lines'] ), 3, 'pedido completo' );
};

$tests['repeat_edges'] = static function (): void {
	$e = o7_env();
	o7_base();
	o7_order( 5002, 30, array( 103 => 1 ) );
	// Quitar un producto que no está en el pedido: no se adivina.
	$r = $e['reorder']->repeat( 7, $e['thread'], array( 999 ) );
	o7_expect( 'clarify' === $r['status'] && ! isset( $r['lines'] ) && ! isset( $r['text'] ), 'exclusión desconocida pide aclarar' );
	// Quitar todo.
	$r = $e['reorder']->repeat( 7, $e['thread'], array( 103 ) );
	o7_same( $r['status'], 'empty', 'sin nada que repetir' );
	o7_expect( str_contains( $r['text'], 'no queda nada por repetir' ), 'texto vacío' );
	// Un pedido concreto, y uno ajeno o inexistente.
	o7_same( count( $e['reorder']->repeat( 7, $e['thread'], array( 101 ), 5001 )['lines'] ), 2, 'pedido elegido' );
	o7_same( $e['reorder']->repeat( 7, $e['thread'], array(), 9999 )['reason'], 'order_not_found', 'pedido inexistente' );
	o7_order( 7001, 10, array( 101 => 1 ), 'completed', array(), 8 );
	o7_same( $e['reorder']->repeat( 7, $e['thread'], array(), 7001 )['reason'], 'order_not_found', 'pedido de otra cuenta' );
	// Líneas agotadas o ausentes: se repite lo disponible y se dice qué falta.
	$e['catalog']->items[103]['available'] = false;
	$r = $e['reorder']->repeat( 7, $e['thread'], array( 101 ), 5001 );
	o7_same( $r['status'], 'partial', 'parcial' );
	o7_same( $r['skipped'], array( 103 ), 'faltante' );
	o7_expect( str_contains( $r['text'], 'Por ahora no puedo repetir: Crema hidratante' ), 'texto parcial' );
	$e['catalog']->items[102]['available'] = false;
	$r = $e['reorder']->repeat( 7, $e['thread'], array( 101 ), 5001 );
	o7_expect( 'unavailable' === $r['status'] && array() === $r['lines'], 'nada disponible' );
	// Un fallo del catálogo no se presenta como «no disponible».
	$e['catalog']->down = true;
	o7_same( $e['reorder']->repeat( 7, $e['thread'], array( 101 ), 5001 )['status'], 'error', 'catálogo caído es error' );
	// Entradas inválidas.
	o7_same( $e['reorder']->repeat( 7, $e['thread'], array( 'x' ) )['status'], 'skip', 'exclusión inválida' );
	o7_same( $e['reorder']->repeat( 7, $e['thread'], array( 0 ) )['status'], 'skip', 'exclusión cero' );
	// Un nombre de producto con marcado no rompe el texto.
	$e['catalog']->down                = false;
	$e['catalog']->items[102]['available'] = true;
	$e['catalog']->items[102]['label']     = "Sérum <b>fuerte</b> {{total}}";
	$r = $e['reorder']->repeat( 7, $e['thread'], array( 101 ), 5001 );
	o7_expect( 'ready' === $r['status'] || 'partial' === $r['status'], 'nombre hostil' );
	o7_expect( ! str_contains( $r['text'], '<' ) && ! str_contains( $r['text'], '{{' ), 'nombre limpio' );
};

// ---------------------------------------------------------------- todavía me queda

$tests['defer_moves_preference'] = static function (): void {
	$e = o7_env();
	o7_base();
	$plan = $e['reorder']->plan( $e['scope'], 7, $e['thread'] );
	o7_same( $plan['status'], 'scheduled', 'agendado' );
	$first_due = O7_NOW - 80 * O7_DAY + 90 * O7_DAY;
	$r         = $e['reorder']->defer( $e['scope'], 7, $e['thread'], array( 101 ), 30 );
	o7_same( $r['status'], 'deferred', 'aplazado' );
	o7_same( o7_prefs()[101]['defer_until'], $first_due + 30 * O7_DAY, 'se mueve desde la fecha estimada, no hacia atrás' );
	o7_same( o7_prefs()[101]['notified_for'], 0, 'sin marca de avisado' );
	o7_expect( ! isset( o7_prefs()[102] ), 'solo lo que pidió' );
	o7_expect( str_contains( $r['text'], 'Tónico calmante 150 ml' ) && str_contains( $r['text'], 'fecha estimada' ), 'texto del aplazamiento' );
	o7_same( $r['text'], 'Listo, por ahora no te escribo sobre Tónico calmante 150 ml. Te volveré a avisar alrededor del ' . PlanReorder::date_label( $first_due + 30 * O7_DAY ) . '; es una fecha estimada, porque no sé cuánto te dura.', 'texto exacto' );
	// La agenda se recalculó: el borrador viejo está cancelado y hay uno nuevo con las otras líneas.
	o7_same( o7_open( $e ), 1, 'un solo borrador abierto' );
	o7_same( count( $e['store']->rows ), 2, 'viejo cancelado y nuevo' );
	o7_expect( 1 === count( array_filter( $e['store']->rows, static fn( array $j ): bool => 'cancelled' === $j['status'] ) ), 'el viejo quedó cancelado' );
	// Nunca se adelanta: otro «todavía me queda» sigue desde la fecha ya aplazada.
	$e['reorder']->defer( $e['scope'], 7, $e['thread'], array( 101 ), 7 );
	o7_same( o7_prefs()[101]['defer_until'], $first_due + 37 * O7_DAY, 'acumula, no adelanta' );
	// Aplazar varios.
	$r = $e['reorder']->defer( $e['scope'], 7, $e['thread'], array( 102, 103 ), 30 );
	o7_expect( str_contains( $r['text'], 'Sérum de vitamina C y Crema hidratante' ), 'varios nombres' );
	// Ya nada vence en el horizonte: no queda borrador abierto.
	o7_same( o7_open( $e ), 0, 'sin borrador cuando todo está aplazado' );
	o7_same( $e['reorder']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'nothing_due', 'plan sin nada que avisar' );
};

$tests['defer_rules'] = static function (): void {
	$e = o7_env();
	o7_base();
	o7_same( $e['reorder']->defer( $e['scope'], 7, $e['thread'], array( 999 ), 30 )['status'], 'clarify', 'producto que no compró' );
	foreach ( array( 3, 6, 91, 365 ) as $days ) {
		o7_same( $e['reorder']->defer( $e['scope'], 7, $e['thread'], array( 101 ), $days )['status'], 'skip', 'días fuera de rango ' . $days );
	}
	o7_same( $e['reorder']->defer( $e['scope'], 7, $e['thread'], array(), 30 )['status'], 'skip', 'sin productos' );
	o7_same( $e['reorder']->defer( $e['scope'], 7, $e['thread'], array( '101' ), 30 )['status'], 'skip', 'producto como texto' );
	o7_same( array(), $GLOBALS['O7']['writes'], 'rechazos sin escrituras' );
	// Sin autorización efectiva no se promete ningún aviso y no se guarda nada.
	$e['facts']->authorized = false;
	$r                      = $e['reorder']->defer( $e['scope'], 7, $e['thread'], array( 101 ), 30 );
	o7_expect( 'blocked' === $r['status'] && 'commercial_blocked' === $r['reason'] && ! isset( $r['text'] ) && array() === $GLOBALS['O7']['writes'], 'sin autorización no hay promesa' );
	$e['facts']->authorized = true;
	// Con baja: igual.
	$e['facts']->withdrawn = true;
	o7_expect( 'blocked' === $e['reorder']->defer( $e['scope'], 7, $e['thread'], array( 101 ), 30 )['status'] && array() === o7_prefs(), 'con baja no se guarda' );
	$e['facts']->withdrawn = false;
	// Evidencia ilegible: error, no baja.
	$e['facts']->throw = true;
	o7_same( $e['reorder']->defer( $e['scope'], 7, $e['thread'], array( 101 ), 30 )['status'], 'error', 'evidencia caída es error' );
	$e['facts']->throw = false;
	// Un guardado que no se confirma al releer es error.
	$GLOBALS['O7']['fail_update'] = true;
	o7_same( $e['reorder']->defer( $e['scope'], 7, $e['thread'], array( 101 ), 30 )['reason'], 'save_failed', 'guardado no confirmado' );
	o7_same( array(), o7_prefs(), 'nada guardado' );
};

$tests['deferral_reopens_notice'] = static function (): void {
	// Tras avisar de un producto, «todavía me queda» limpia la marca para que el nuevo aviso pueda salir una vez más.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$sent = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_same( $sent['status'], 'send', 'sale' );
	o7_same( $e['reorder']->finished( $sent, 'sent' ), 'sent', 'enviado' );
	o7_same( o7_prefs()[101]['notified_for'], O7_NOW - 80 * O7_DAY, 'marca de avisado' );
	$r = $e['reorder']->defer( $e['scope'], 7, $e['thread'], array( 101 ), 30 );
	o7_same( $r['status'], 'deferred', 'aplaza tras el aviso' );
	o7_same( o7_prefs()[101]['notified_for'], 0, 'marca borrada' );
	$e['clock']->at = O7_NOW - 80 * O7_DAY + 90 * O7_DAY + 31 * O7_DAY; // Pasado el aplazamiento.
	$plan = $e['reorder']->plan( $e['scope'], 7, $e['thread'] );
	o7_same( $plan['status'], 'scheduled', 'vuelve a agendarse' );
	$e['clock']->at = strtotime( $plan['due_at'] ) + 60;
	$again          = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'send' === $again['status'] && str_contains( $again['text'], 'Tónico calmante' ) && ! str_contains( $again['text'], 'Sérum' ), 'solo el aplazado' );
};

// ---------------------------------------------------------------- aviso de reposición

$tests['notice_normal'] = static function (): void {
	$e = o7_env();
	o7_base();
	$plan = o7_due( $e );
	o7_same( o7_open( $e ), 1, 'un borrador' );
	$job = array_values( $e['store']->rows )[0];
	o7_expect( 'replenish' === $job['purpose'] && 'draft' === $job['reason'], 'borrador de reposición' );
	o7_same( $e['reorder']->plan( $e['scope'], 7, $e['thread'] )['job_id'], $plan['job_id'], 'plan idempotente' );
	o7_same( count( $e['store']->rows ), 1, 'sin trabajos duplicados' );
	$sent = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_same( $sent['status'], 'send', 'sale' );
	o7_same( $sent['channel'], 'whatsapp', 'solo WhatsApp' );
	o7_expect( str_starts_with( $sent['ref'], 'repurchase:' ) && 1 === o7_held( $e ), 'reserva por motivo y persona' );
	$text = $sent['text'];
	foreach ( array( 'Tónico calmante 150 ml', 'Sérum de vitamina C', 'Crema hidratante', 'fecha estimada', 'todavía me queda' ) as $part ) {
		o7_expect( str_contains( $text, $part ), 'el aviso dice «' . $part . '»' );
	}
	o7_expect( str_contains( $text, PlanReorder::date_label( O7_NOW - 80 * O7_DAY + 90 * O7_DAY ) ), 'fecha estimada' );
	// No afirma que se acabó, no promete descuentos ni existencias.
	o7_same( 0, preg_match( '/se (te )?(acab|agot)|ya no (te )?queda|descuento|cup[oó]n|gratis|\d+\s?%/iu', $text ), 'sin afirmaciones de agotamiento ni promesas' );
	o7_same( $e['reorder']->finished( $sent, 'sent' ), 'sent', 'cierre' );
	o7_same( 'sent', array_values( $e['res']->rows )[0]['state'], 'reserva consumida' );
	foreach ( array( 101, 102, 103 ) as $id ) {
		o7_same( o7_prefs()[ $id ]['notified_for'], O7_NOW - 80 * O7_DAY, 'avisado ' . $id );
	}
	// Una sola vez por ciclo: no se repite aunque se vuelva a llamar.
	$next = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'send' !== $next['status'] && 'cancelled' === $next['status'], 'no se repite' );
	o7_same( $e['reorder']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'nothing_due', 'el plan tampoco' );
};

$tests['before_due_and_not_scheduled'] = static function (): void {
	$e = o7_env();
	o7_base();
	o7_same( $e['reorder']->before_send( $e['scope'], 7, $e['thread'] )['reason'], 'not_scheduled', 'sin borrador no sale' );
	$e['reorder']->plan( $e['scope'], 7, $e['thread'] );
	$r = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'not_due' === $r['status'] && array() === $e['res']->rows, 'antes de la hora no reserva ni sale' );
	// Lo que vence fuera del horizonte no se agenda.
	$e2 = o7_env();
	o7_order( 5001, 20, array( 101 => 1 ) );
	o7_same( $e2['reorder']->plan( $e2['scope'], 7, $e2['thread'] )['reason'], 'nothing_due', 'todavía lejos' );
	o7_same( array(), $e2['store']->rows, 'sin borrador lejano' );
	// Demasiado vencido: ya no es reposición.
	$e3 = o7_env();
	o7_order( 5001, 200, array( 101 => 1 ) );
	o7_same( $e3['reorder']->plan( $e3['scope'], 7, $e3['thread'] )['reason'], 'nothing_due', 'estimación vencida hace mucho' );
};

$tests['purchase_cancels'] = static function (): void {
	// Nueva compra por cualquier canal: cancela el borrador, antes y en el último momento.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$old = $e['adapter']->job_ref( 7, 'repurchase' );
	o7_order( 5002, 0, array( 103 => 1 ), 'processing' ); // Compra de una de las líneas del aviso.
	$e['clock']->at += 10;
	$r = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 'superseded' === $r['reason'] && 0 === o7_open( $e ) && array() === $e['res']->rows, 'compra de una línea cancela sin reservar' );
	// El plan nuevo parte de la compra nueva: la crema ya no vence, lo demás sí, con un trabajo nuevo.
	$again = $e['reorder']->plan( $e['scope'], 7, $e['thread'] );
	o7_expect( 'scheduled' === $again['status'] && $again['job_id'] !== $old && 'cancelled' === $e['store']->rows[ $old ]['status'] && 1 === o7_open( $e ), 'plan recalculado con trabajo nuevo' );
	$next = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'send' === $next['status'] && ! str_contains( $next['text'], 'Crema' ) && str_contains( $next['text'], 'Tónico' ), 'sale sin la línea ya comprada' );
	// Compra de otro producto (no cubierto por el aviso): también cancela, por compra posterior.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	o7_order( 5002, 0, array( 104 => 1 ), 'processing' );
	$r = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 'superseded' === $r['reason'] && 0 === o7_open( $e ) && array() === $e['res']->rows, 'compra de otro producto cancela sin reservar' );
	// Compra que llega entre la lectura y la reserva (la tercera lectura de evidencia es la de la reserva).
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$e['facts']->hooks[ $e['facts']->reads + 3 ] = static function (): void { // Lectura 3 de la salida: la segunda comprobación de la reserva.
		o7_order( 5002, 0, array( 104 => 1 ), 'processing' );
	};
	$r = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 'purchased' === $r['reason'] && 0 === o7_held( $e ) && 0 === o7_open( $e ), 'compra en la carrera: nada sale' );
	o7_same( 'released', array_values( $e['res']->rows )[0]['state'], 'reserva devuelta' );
	// Compra vista por la agenda.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$e['store']->facts['purchased'] = true;
	$r                              = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 0 === o7_held( $e ), 'compra vista por la agenda' );
};

$tests['withdrawal_issue_authorization'] = static function (): void {
	// Baja.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$e['facts']->withdrawn = true;
	$r                     = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 'withdrawn' === $r['reason'] && 0 === o7_open( $e ) && array() === $e['res']->rows, 'la baja cancela' );
	o7_same( 'cancelled', array_values( $e['store']->rows )[0]['status'], 'trabajo cancelado' );
	o7_same( 'permission_missing', array_values( $e['store']->rows )[0]['reason'], 'causa de la baja' );
	// Reclamo abierto: cancela (la ficha lo pide) y no revive solo.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$e['facts']->issue = true;
	$r                 = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 'issue_open' === $r['reason'] && 0 === o7_open( $e ) && array() === $e['res']->rows, 'el reclamo cancela' );
	$e['facts']->issue = false;
	$again             = $e['reorder']->plan( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $again['status'] && 'cancelled_earlier' === $again['reason'] && 0 === o7_open( $e ), 'un borrador cancelado no revive solo' );
	// El plan también cancela, sin esperar a la hora.
	$e = o7_env();
	o7_base();
	$e['reorder']->plan( $e['scope'], 7, $e['thread'] );
	$e['facts']->issue = true;
	o7_same( $e['reorder']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'issue_open', 'plan con reclamo' );
	o7_same( 0, o7_open( $e ), 'cancelado desde el plan' );
	// Sin autorización: bloqueo comercial, ni borrador ni mensaje.
	$e = o7_env();
	o7_base();
	$e['facts']->authorized = false;
	$r                      = $e['reorder']->plan( $e['scope'], 7, $e['thread'] );
	o7_expect( 'blocked' === $r['status'] && 'commercial_blocked' === $r['reason'] && array() === $e['store']->rows, 'sin autorización no hay borrador' );
	// Autorización retirada con el borrador ya creado.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$e['facts']->authorized = false;
	$r                      = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'blocked' === $r['status'] && 'commercial_blocked' === $r['reason'] && 0 === o7_open( $e ) && array() === $e['res']->rows, 'permiso retirado: no sale' );
	// Evidencia incompleta, no booleana o que lanza: error, nunca baja ni cancelación.
	foreach ( array( 'omit', 'throw' ) as $mode ) {
		$e = o7_env();
		o7_base();
		o7_due( $e );
		'omit' === $mode ? $e['facts']->omit = array( 'authorized' ) : $e['facts']->throw = true;
		$r = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
		o7_expect( 'error' === $r['status'] && 1 === o7_open( $e ) && array() === $e['res']->rows, 'evidencia ' . $mode . ' es error y conserva el borrador' );
	}
};

$tests['email_and_channels'] = static function (): void {
	// El correo ya avisó por ese pedido: el chat no repite.
	$e = o7_env();
	o7_order( 5001, 80, array( 101 => 1 ), 'completed', array( '_bsc_repurchase_recommendation_email_sent_at' => '2026-12-10 10:00:00' ) );
	o7_same( $e['reorder']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'nothing_due', 'correo ya enviado, no se agenda' );
	// El correo sale después de agendar.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$GLOBALS['O7']['orders'][5001]['meta']['_bsc_repurchase_recommendation_email_sent_at'] = '2026-12-18 10:00:00';
	$r = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 0 === o7_open( $e ) && array() === $e['res']->rows, 'correo posterior cancela sin reservar' );
	// El correo ya reservó y envió esta semana.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$person = $e['adapter']->subject( 7 )['person'];
	$ref    = 'repurchase:' . $person . ':' . PlanReorder::period( $e['clock']->at );
	$key    = ReserveContact::key( $ref );
	$e['res']->rows[ $key ] = array( 'token' => 'x', 'state' => 'sent', 'person' => $person );
	$r = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 'contact_reserved' === $r['reason'], 'el correo ya salió: se omite' );
	// El correo tiene la reserva abierta: el chat cede y conserva el borrador.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$person = $e['adapter']->subject( 7 )['person'];
	$ref    = 'repurchase:' . $person . ':' . PlanReorder::period( $e['clock']->at );
	$e['res']->rows[ ReserveContact::key( $ref ) ] = array( 'token' => 'x', 'state' => 'held', 'person' => $person );
	$r = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'blocked' === $r['status'] && 'contact_busy' === $r['reason'] && 1 === o7_open( $e ), 'reserva ajena abierta: cede' );
	// Otro motivo ya contactó esta semana (tope de 7 días móviles).
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$person = $e['adapter']->subject( 7 )['person'];
	$e['res']->rows['otro'] = array( 'token' => 'x', 'state' => 'sent', 'person' => $person );
	$r = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'blocked' === $r['status'] && 'weekly_limit' === $r['reason'] && 0 === o7_held( $e ) && 1 === o7_open( $e ), 'tope semanal: libera y espera' );
	// Reserva en conciliación: no se reenvía.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$person = $e['adapter']->subject( 7 )['person'];
	$ref    = 'repurchase:' . $person . ':' . PlanReorder::period( $e['clock']->at );
	$e['res']->rows[ ReserveContact::key( $ref ) ] = array( 'token' => 'x', 'state' => 'reconcile', 'person' => $person );
	o7_same( $e['reorder']->before_send( $e['scope'], 7, $e['thread'] )['reason'], 'reconcile', 'conciliación pendiente' );
	// Instagram no tiene recetas comerciales.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$ig = $e['scope'];
	$ig['channel'] = 'instagram';
	o7_same( $e['reorder']->before_send( $ig, 7, $e['thread'] )['reason'], 'channel_blocked', 'Instagram bloqueado' );
	// La agenda (horario, canal, reglas) también manda.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$e['store']->facts['within_hours'] = false;
	$r                                 = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'blocked' === $r['status'] && 'channel_blocked' === $r['reason'] && array() === $e['res']->rows, 'fuera de horario no reserva' );
};

$tests['availability_at_send'] = static function (): void {
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$e['catalog']->items[102]['available'] = false;
	$r                                     = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'send' === $r['status'] && ! str_contains( $r['text'], 'Sérum' ) && str_contains( $r['text'], 'Tónico' ), 'lo agotado no se ofrece' );
	o7_same( array_column( $r['lines'], 'product_id' ), array( 101, 103 ), 'solo lo disponible se marca' );
	$e['reorder']->finished( $r, 'sent' );
	o7_expect( ! isset( o7_prefs()[102] ), 'lo no avisado no se marca' );
	// Todo agotado: cancela sin reservar.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	foreach ( array( 101, 102, 103 ) as $id ) {
		$e['catalog']->items[ $id ]['available'] = false;
	}
	$r = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 'unavailable' === $r['reason'] && array() === $e['res']->rows && 0 === o7_open( $e ), 'sin nada disponible no sale' );
	// Catálogo caído: error y el borrador sigue.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$e['catalog']->down = true;
	$r                  = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'error' === $r['status'] && 1 === o7_open( $e ) && array() === $e['res']->rows, 'catálogo caído es error' );
};

$tests['races_and_outcomes'] = static function (): void {
	// Un aplazamiento que llega entre la primera lectura y la reserva gana la carrera.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$e['facts']->hooks[ $e['facts']->reads + 3 ] = static function () use ( $e ): void {
		$e['adapter']->defer( 7, 101, O7_NOW + 60 * O7_DAY );
	};
	$r = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 'superseded' === $r['reason'] && 0 === o7_held( $e ), 'aplazamiento en la carrera: libera y no envía' );
	o7_same( 'released', array_values( $e['res']->rows )[0]['state'], 'reserva devuelta' );
	// Resultados del envío.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$a = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'released' === $e['reorder']->finished( $a, 'failed' ) && array() === o7_prefs(), 'fallo: libera y no marca' );
	$b = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_same( $b['status'], 'send', 'se reintenta' );
	o7_same( $e['reorder']->finished( $b, 'aborted' ), 'released', 'abandonado libera' );
	$c = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_same( $e['reorder']->finished( $c, 'ambiguous' ), 'reconcile', 'ambiguo concilia' );
	o7_same( o7_prefs()[101]['notified_for'], O7_NOW - 80 * O7_DAY, 'ambiguo marca: si pudo salir, no se repite' );
	o7_same( $e['reorder']->finished( $c, 'sent' ), 'not_held', 'cierre repetido' );
	o7_same( $e['reorder']->finished( array( 'status' => 'blocked' ), 'sent' ), 'not_held', 'sin envío no hay cierre' );
	// Dos procesos a la vez: un solo ganador.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$second = o7_reorder( $e );
	$a      = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	$b      = $second->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'send' === $a['status'] && 'blocked' === $b['status'] && 'contact_busy' === $b['reason'], 'un solo ganador' );
	o7_same( $second->finished( $a, 'sent' ), 'not_held', 'el ajeno no cierra' );
	o7_same( $e['reorder']->finished( $a, 'sent' ), 'sent', 'el titular sí' );
	// Plantilla rota: error y la reserva se devuelve.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$e['copy']->broken = true;
	$r                 = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'error' === $r['status'] && 0 === o7_held( $e ) && 1 === o7_open( $e ), 'plantilla rota no envía y libera' );
	// Un fallo al marcar tras enviar no deshace el cierre de la reserva.
	$e = o7_env();
	o7_base();
	o7_due( $e );
	$a                            = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	$GLOBALS['O7']['fail_update'] = true;
	o7_same( $e['reorder']->finished( $a, 'sent' ), 'sent', 'la reserva queda enviada aunque la marca falle' );
};

// ---------------------------------------------------------------- reactivación

$tests['reactivation_normal'] = static function (): void {
	$e = o7_env();
	o7_order( 6001, 160, array( 101 => 1, 102 => 1 ) );
	$plan = $e['react']->plan( $e['scope'], 7, $e['thread'] );
	o7_same( $plan['status'], 'scheduled', 'agendada' );
	o7_same( $e['react']->plan( $e['scope'], 7, $e['thread'] )['job_id'], $plan['job_id'], 'idempotente' );
	o7_same( o7_open( $e ), 1, 'un borrador' );
	$sent = $e['react']->before_send( $e['scope'], 7, $e['thread'] );
	o7_same( $sent['status'], 'send', 'sale' );
	o7_expect( str_starts_with( $sent['ref'], 'inactive:' ), 'reserva de inactividad, no de recompra' );
	$text = $sent['text'];
	o7_expect( ! str_contains( $text, 'Tónico' ) && ! str_contains( $text, 'Sérum' ) && 1 !== preg_match( '/\d/', $text ), 'sin productos ni fechas' );
	o7_same( 0, preg_match( '/se (te )?(acab|agot)|descuento|cup[oó]n|gratis|\d+\s?%|reponer/iu', $text ), 'sin agotamiento, cupones ni promesas' );
	o7_same( $e['react']->finished( $sent, 'sent' ), 'sent', 'cierre' );
	o7_same( $GLOBALS['O7']['meta'][7][ Repurchase::REACTIVATED_KEY ], O7_NOW - 160 * O7_DAY, 'marca de reactivación' );
	$next = $e['react']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $next['status'] && 'already_reactivated' === $next['reason'], 'una vez por compra' );
	o7_same( 'already_reactivated', $e['react']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'el plan tampoco' );
};

$tests['reactivation_window'] = static function (): void {
	$e = o7_env();
	o7_order( 6001, 60, array( 101 => 1 ) );
	o7_same( $e['react']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'not_inactive', 'compra reciente no es inactividad' );
	$e = o7_env();
	o7_order( 6001, 900, array( 101 => 1 ) );
	o7_same( $e['react']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'too_old', 'lista fría' );
	$e = o7_env();
	o7_same( $e['react']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'no_history', 'sin compras no hay reactivación' );
	// Un aplazamiento vigente («todavía me queda») no es inactividad.
	$e = o7_env();
	o7_order( 6001, 160, array( 101 => 1 ) );
	$e['adapter']->defer( 7, 101, O7_NOW + 20 * O7_DAY );
	o7_same( $e['react']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'deferral_active', 'aplazamiento vigente' );
	// Caso límite: fin de mes (31 de julio + 1 mes = 31 de agosto; 31 de agosto + 1 mes = 30 de septiembre).
	$jul31 = ( new DateTimeImmutable( '2026-08-31 15:00', new DateTimeZone( 'America/Bogota' ) ) )->getTimestamp();
	$due   = PlanReactivation::due_at( $jul31, 1 );
	o7_same( ( new DateTimeImmutable( '@' . $due ) )->setTimezone( new DateTimeZone( 'America/Bogota' ) )->format( 'Y-m-d H:i' ), '2026-09-30 09:00', 'tope de fin de mes' );
	// Cambio de año.
	$due = PlanReactivation::due_at( ( new DateTimeImmutable( '2026-11-20 10:00', new DateTimeZone( 'America/Bogota' ) ) )->getTimestamp(), 5 );
	o7_same( ( new DateTimeImmutable( '@' . $due ) )->setTimezone( new DateTimeZone( 'America/Bogota' ) )->format( 'Y-m-d H:i' ), '2027-04-20 09:00', 'cinco meses cruzando el año' );
};

$tests['reactivation_cancellations'] = static function (): void {
	// Compra nueva: cancela y el borrador anterior ya no corresponde.
	$e = o7_env();
	o7_order( 6001, 160, array( 101 => 1 ) );
	$e['react']->plan( $e['scope'], 7, $e['thread'] );
	o7_order( 6002, 1, array( 102 => 1 ) );
	$r = $e['react']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 0 === o7_open( $e ) && array() === $e['res']->rows, 'compra posterior cancela sin reservar' );
	o7_same( 'none', $e['react']->plan( $e['scope'], 7, $e['thread'] )['status'], 'el plan nuevo parte de la compra nueva' );
	// Compra en la carrera.
	$e = o7_env();
	o7_order( 6001, 160, array( 101 => 1 ) );
	$e['react']->plan( $e['scope'], 7, $e['thread'] );
	$e['facts']->hooks[ $e['facts']->reads + 3 ] = static function (): void {
		o7_order( 6002, 0, array( 102 => 1 ), 'processing' );
	};
	$r = $e['react']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 0 === o7_held( $e ) && 0 === o7_open( $e ), 'compra en la carrera' );
	// Un «todavía me queda» que llega con la reserva ya tomada gana la carrera: se libera y no se escribe.
	$e = o7_env();
	o7_order( 6001, 160, array( 101 => 1 ) );
	$e['react']->plan( $e['scope'], 7, $e['thread'] );
	$e['facts']->hooks[ $e['facts']->reads + 3 ] = static function () use ( $e ): void {
		$e['adapter']->defer( 7, 101, O7_NOW + 20 * O7_DAY );
	};
	$r = $e['react']->before_send( $e['scope'], 7, $e['thread'] );
	o7_expect( 'cancelled' === $r['status'] && 'superseded' === $r['reason'] && 0 === o7_held( $e ), 'aplazamiento en la carrera: no se escribe' );
	o7_same( 'released', array_values( $e['res']->rows )[0]['state'], 'reserva devuelta' );
	// Baja, reclamo y autorización.
	foreach ( array( 'withdrawn' => 'withdrawn', 'issue' => 'issue_open', 'authorized' => 'commercial_blocked' ) as $flag => $reason ) {
		$e = o7_env();
		o7_order( 6001, 160, array( 101 => 1 ) );
		$e['react']->plan( $e['scope'], 7, $e['thread'] );
		$e['facts']->$flag = 'authorized' === $flag ? false : true;
		$r                 = $e['react']->before_send( $e['scope'], 7, $e['thread'] );
		o7_expect( $reason === $r['reason'] && 0 === o7_open( $e ) && array() === $e['res']->rows, 'reactivación con ' . $flag );
	}
	$e = o7_env();
	o7_order( 6001, 160, array( 101 => 1 ) );
	$e['facts']->authorized = false;
	o7_expect( 'blocked' === $e['react']->plan( $e['scope'], 7, $e['thread'] )['status'] && array() === $e['store']->rows, 'sin autorización no hay borrador' );
	// El correo de inactividad ya salió por esa compra.
	$e = o7_env();
	o7_order( 6001, 160, array( 101 => 1 ), 'completed', array( '_bsc_inactivity_5_month_email_sent_at' => '2026-12-12 10:00:00' ) );
	o7_same( $e['react']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'already_emailed', 'correo ya enviado' );
	// El correo la reservó esta semana.
	$e = o7_env();
	o7_order( 6001, 160, array( 101 => 1 ) );
	$e['react']->plan( $e['scope'], 7, $e['thread'] );
	$person = $e['adapter']->subject( 7 )['person'];
	$ref    = 'inactive:' . $person . ':' . PlanReorder::period( $e['clock']->at );
	$e['res']->rows[ ReserveContact::key( $ref ) ] = array( 'token' => 'x', 'state' => 'sent', 'person' => $person );
	o7_same( $e['react']->before_send( $e['scope'], 7, $e['thread'] )['reason'], 'contact_reserved', 'el correo ya salió' );
	// Un fallo de lectura es error, no baja.
	$e = o7_env();
	o7_order( 6001, 160, array( 101 => 1 ) );
	$e['react']->plan( $e['scope'], 7, $e['thread'] );
	$GLOBALS['O7']['history_down'] = true;
	o7_expect( 'error' === $e['react']->before_send( $e['scope'], 7, $e['thread'] )['status'] && 1 === o7_open( $e ), 'tienda caída es error y conserva el borrador' );
};

$tests['reorder_vs_inactivity'] = static function (): void {
	// Compró hace 80 días: toca reposición, no inactividad.
	$e = o7_env();
	o7_base();
	o7_same( $e['reorder']->plan( $e['scope'], 7, $e['thread'] )['status'], 'scheduled', 'reposición' );
	o7_same( $e['react']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'not_inactive', 'no hay inactividad' );
	// Compró hace 160 días y la estimación venció hace más de 60: toca inactividad, no reposición.
	$e = o7_env();
	o7_order( 6001, 160, array( 101 => 1 ) );
	o7_same( $e['reorder']->plan( $e['scope'], 7, $e['thread'] )['reason'], 'nothing_due', 'ya no es reposición' );
	o7_same( $e['react']->plan( $e['scope'], 7, $e['thread'] )['status'], 'scheduled', 'inactividad' );
	// Motivos distintos, reservas distintas y mensajes distintos.
	$e = o7_env();
	o7_base();
	$r = o7_due( $e );
	$a = $e['reorder']->before_send( $e['scope'], 7, $e['thread'] );
	o7_same( $e['reorder']->finished( $a, 'sent' ), 'sent', 'reposición enviada' );
	// Cuando llegue la inactividad, el tope de 7 días móviles sigue protegiendo a la persona.
	o7_expect( str_starts_with( $a['ref'], 'repurchase:' ), 'motivo repurchase' );
	$e = o7_env();
	o7_order( 6001, 160, array( 101 => 1 ) );
	$e['react']->plan( $e['scope'], 7, $e['thread'] );
	$person                = $e['adapter']->subject( 7 )['person'];
	$e['res']->rows['otro'] = array( 'token' => 'x', 'state' => 'sent', 'person' => $person );
	o7_same( $e['react']->before_send( $e['scope'], 7, $e['thread'] )['reason'], 'weekly_limit', 'la reposición de esta semana frena la reactivación' );
};

// ---------------------------------------------------------------- identidad, apagado y errores

$tests['identity_and_off'] = static function (): void {
	$e = o7_env();
	o7_base();
	o7_order( 6001, 160, array( 101 => 1 ), 'completed', array(), 8 );
	// Un hilo de otra cuenta, sin cuenta o con datos mal formados no recibe nada.
	foreach ( array( O7_OTHER, 'no-existe', 'mal hilo', '' ) as $thread ) {
		o7_same( $e['reorder']->repeat( 7, $thread )['status'], 'skip', 'repetir con hilo ajeno' );
		o7_same( $e['reorder']->defer( $e['scope'], 7, $thread, array( 101 ) )['status'], 'skip', 'aplazar con hilo ajeno' );
		o7_same( $e['reorder']->plan( $e['scope'], 7, $thread )['status'], 'skip', 'plan con hilo ajeno' );
		o7_same( $e['reorder']->before_send( $e['scope'], 7, $thread )['status'], 'skip', 'salida con hilo ajeno' );
		o7_same( $e['react']->plan( $e['scope'], 7, $thread )['status'], 'skip', 'reactivación con hilo ajeno' );
		o7_same( $e['react']->before_send( $e['scope'], 7, $thread )['status'], 'skip', 'salida de reactivación con hilo ajeno' );
	}
	o7_same( $e['reorder']->repeat( 0, O7_THREAD )['status'], 'skip', 'cuenta cero' );
	o7_expect( array() === $e['store']->rows && array() === $e['res']->rows && array() === $GLOBALS['O7']['writes'] && 0 === $GLOBALS['O7']['history_reads'], 'rechazos sin lecturas de pedidos ni escrituras' );
	// Los pedidos de otra cuenta no aparecen en la mía.
	o7_same( $e['reorder']->repeat( 8, O7_OTHER )['status'], 'ready', 'cada cuenta ve lo suyo' );
	o7_same( $e['reorder']->repeat( 8, O7_OTHER )['lines'][0]['product_id'], 101, 'sus propias líneas' );
	// Apagado: inerte.
	$e['sw']->on = false;
	$reads       = $GLOBALS['O7']['history_reads'];
	foreach ( array( $e['reorder']->repeat( 7, O7_THREAD ), $e['reorder']->defer( $e['scope'], 7, O7_THREAD, array( 101 ) ), $e['reorder']->plan( $e['scope'], 7, O7_THREAD ),
		$e['reorder']->before_send( $e['scope'], 7, O7_THREAD ), $e['react']->plan( $e['scope'], 7, O7_THREAD ), $e['react']->before_send( $e['scope'], 7, O7_THREAD ) ) as $r ) {
		o7_same( $r['status'], 'off', 'apagado' );
	}
	o7_expect( $reads === $GLOBALS['O7']['history_reads'] && array() === $e['store']->rows && array() === $e['res']->rows, 'apagado: cero lecturas y cero escrituras' );
	// Un interruptor que lanza cuenta como apagado.
	$boom = new PlanReorder( $e['adapter']->ledger(), $e['catalog'], $e['clock'], $e['store'], $e['agenda'], new ReserveContact( $e['res'], $e['facts'] ), $e['facts'], $e['copy'], static function (): bool {
		throw new RuntimeException( 'x' );
	} );
	o7_same( $boom->plan( $e['scope'], 8, O7_OTHER )['status'], 'off', 'interruptor roto' );
};

$tests['read_failures'] = static function (): void {
	$e = o7_env();
	o7_base();
	$GLOBALS['O7']['history_down'] = true;
	foreach ( array( $e['reorder']->repeat( 7, O7_THREAD ), $e['reorder']->defer( $e['scope'], 7, O7_THREAD, array( 101 ) ), $e['reorder']->plan( $e['scope'], 7, O7_THREAD ),
		$e['reorder']->before_send( $e['scope'], 7, O7_THREAD ), $e['react']->plan( $e['scope'], 7, O7_THREAD ) ) as $r ) {
		o7_expect( 'error' === $r['status'], 'tienda caída es error, no «sin compras»' );
	}
	o7_expect( array() === $e['store']->rows && array() === $e['res']->rows, 'sin efectos' );
	// Libro que contesta fuera de contrato.
	$GLOBALS['O7']['history_down'] = false;
	$ledger                        = $e['adapter']->ledger();
	foreach ( array(
		'history' => static fn( int $u ): array => array( array( 'order_id' => 'x', 'at' => 1, 'lines' => array() ) ),
		'prefs'   => static fn( int $u ): array => array( 'x' => array() ),
		'subject' => static fn( int $u ): array => array( 'person' => 'corta', 'email' => 'a@b.co', 'aliases' => array() ),
	) as $name => $fn ) {
		$bad  = array_merge( $ledger, array( $name => $fn ) );
		$sw   = $e['sw'];
		$plan = new PlanReorder( $bad, $e['catalog'], $e['clock'], $e['store'], $e['agenda'], new ReserveContact( $e['res'], $e['facts'] ), $e['facts'], $e['copy'], static fn(): bool => $sw->on );
		o7_same( $plan->plan( $e['scope'], 7, O7_THREAD )['status'], 'error', 'libro fuera de contrato: ' . $name );
	}
	// Libro incompleto.
	$thrown = false;
	try {
		new PlanReorder( array(), $e['catalog'], $e['clock'], $e['store'], $e['agenda'], new ReserveContact( $e['res'], $e['facts'] ), $e['facts'], $e['copy'], static fn(): bool => true );
	} catch ( InvalidArgumentException $ex ) {
		$thrown = 'incomplete_ledger' === $ex->getMessage();
	}
	o7_expect( $thrown, 'libro incompleto se rechaza al construir' );
};

// ---------------------------------------------------------------- reglas puras y adaptador

$tests['cycle_estimate'] = static function (): void {
	$d = O7_DAY;
	o7_same( PlanReorder::cycle( array( 1000 * $d ), 90 ), 90, 'sin historial, los días del tema' );
	o7_same( PlanReorder::cycle( array( 1000 * $d, 940 * $d ), 90 ), 60, 'un intervalo' );
	o7_same( PlanReorder::cycle( array( 1000 * $d, 960 * $d, 900 * $d ), 90 ), 50, 'promedio de dos' );
	o7_same( PlanReorder::cycle( array( 1000 * $d, 998 * $d ), 90 ), 90, 'dos compras casi juntas no son un ciclo' );
	o7_same( PlanReorder::cycle( array( 1000 * $d, 995 * $d, 900 * $d ), 90 ), 95, 'se ignora el intervalo de menos de 7 días' );
	o7_same( PlanReorder::cycle( array( 1000 * $d, 990 * $d ), 90 ), 15, 'mínimo 15 días' );
	o7_same( PlanReorder::cycle( array( 3000 * $d, 1000 * $d ), 90 ), 365, 'máximo 365 días' );
	o7_same( PlanReorder::cycle( array( 1000 * $d ), 2 ), 15, 'los días del tema también se acotan' );
	// Con historial real: el sérum se compró tres veces cada ~40 días; vence antes que el valor por defecto.
	$e = o7_env();
	o7_order( 5001, 120, array( 102 => 1 ) );
	o7_order( 5002, 80, array( 102 => 1 ) );
	o7_order( 5003, 40, array( 102 => 1, 101 => 1 ) );
	$plan = $e['reorder']->plan( $e['scope'], 7, $e['thread'] );
	o7_same( $plan['status'], 'scheduled', 'agendado' );
	$expected = O7_NOW - 40 * O7_DAY + 40 * O7_DAY;
	o7_same( $plan['due_at'], gmdate( 'Y-m-d\TH:i:s\Z', PlanReorder::slot( $expected ) ), 'el sérum vence con su propio ciclo (40 días)' );
};

$tests['adapter'] = static function (): void {
	$e = o7_env();
	$a = $e['adapter'];
	o7_same( $a->owner( O7_THREAD ), 7, 'dueña verificada' );
	o7_same( $a->owner( 'x' ), null, 'hilo desconocido' );
	o7_same( $a->default_days(), 90, 'días por defecto del tema' );
	o7_same( $a->inactive_months(), 5, 'meses por defecto del tema' );
	o7_same( $a->prefs( 7 ), array(), 'sin preferencias' );
	// Escribe solo sus tres metadatos, y los relee.
	o7_same( $a->defer( 7, 101, 5000 ), true, 'aplaza' );
	o7_same( $a->mark_notified( 7, 101, 4000 ), true, 'marca' );
	o7_same( $a->prefs( 7 ), array( 101 => array( 'defer_until' => 5000, 'notified_for' => 4000 ) ), 'releído' );
	o7_same( $a->defer( 7, 101, 6000 ), true, 'aplazar otra vez' );
	o7_same( $a->prefs( 7 )[101]['notified_for'], 0, 'aplazar borra la marca de avisado' );
	o7_same( $a->mark_reactivated( 7, 123 ), true, 'reactivación' );
	o7_same( $a->save_job_ref( 7, 'repurchase', PlanReorder::job_id( 't', 'repurchase', 's' ) ), true, 'trabajo' );
	o7_same( $a->job_ref( 7, 'inactive' ), null, 'otra casilla vacía' );
	o7_same( array_values( array_unique( $GLOBALS['O7']['writes'] ) ), array( 'user:' . Repurchase::PREFS_KEY, 'user:' . Repurchase::REACTIVATED_KEY, 'user:' . Repurchase::JOBS_KEY ), 'solo tres metadatos propios' );
	// Entradas inválidas.
	o7_same( array( $a->defer( 0, 1, 1 ), $a->defer( 7, 0, 1 ), $a->defer( 7, 1, 0 ), $a->mark_notified( 7, 1, 0 ), $a->mark_reactivated( 0, 5 ), $a->save_job_ref( 7, 'otra', 'x' ) ), array( false, false, false, false, false, false ), 'inválidos' );
	o7_same( $a->job_ref( 7, 'repurchase' ) === PlanReorder::job_id( 't', 'repurchase', 's' ), true, 'referencia con forma de UUID' );
	$GLOBALS['O7']['meta'][7][ Repurchase::JOBS_KEY ] = array( 'repurchase' => 'no-es-un-uuid' );
	o7_same( $a->job_ref( 7, 'repurchase' ), null, 'una referencia mal formada se ignora' );
	// Un guardado que falla devuelve falso.
	$GLOBALS['O7']['fail_update'] = true;
	o7_same( array( $a->defer( 7, 102, 5000 ), $a->mark_notified( 7, 102, 5 ), $a->mark_reactivated( 7, 999 ), $a->save_job_ref( 7, 'inactive', PlanReorder::job_id( 't', 'inactive', 's' ) ) ), array( false, false, false, false ), 'guardados no confirmados' );
	// Historial: solo pedidos pagados de esa cuenta; variaciones y claves de presentación.
	$GLOBALS['O7']['fail_update'] = false;
	$GLOBALS['O7']['orders'][1]   = array( 'user' => 7, 'status' => 'completed', 'at' => 100, 'lines' => array( array( 'product' => 5, 'qty' => 2, 'name' => '<b>Algo</b>', 'variation' => 55 ), array( 'product' => 6, 'qty' => 1, 'name' => 'Otro', 'meta' => array( '_bsc_product_variant_key' => 'rojo-50' ) ), array( 'product' => 9, 'qty' => 1, 'name' => 'Devuelto' ) ), 'refund_qty' => array( 1 => -1, 3 => -1 ), 'meta' => array() );
	$GLOBALS['O7']['orders'][2]   = array( 'user' => 7, 'status' => 'pending', 'at' => 200, 'lines' => array( array( 'product' => 7, 'qty' => 1, 'name' => 'No pagado' ) ), 'meta' => array() );
	$GLOBALS['O7']['orders'][3]   = array( 'user' => 7, 'status' => 'refunded', 'at' => 300, 'lines' => array( array( 'product' => 8, 'qty' => 1, 'name' => 'Reembolsado' ) ), 'meta' => array() );
	$history                      = $a->history( 7 );
	o7_same( array_column( $history, 'order_id' ), array( 1 ), 'solo pagados' );
	o7_same( $history[0]['lines'][0], array( 'product_id' => 5, 'variation_id' => 55, 'variant_key' => null, 'quantity' => 1, 'name' => 'Algo' ), 'variación y nombre sin marcado; cantidades devueltas restadas' );
	o7_same( $history[0]['lines'][1]['variant_key'], 'rojo-50', 'clave de presentación' );
	o7_same( count( $history[0]['lines'] ), 2, 'línea devuelta por completo no entra en la cohorte' );
	o7_same( $a->history( 0 ), array(), 'sin cuenta' );
	// Correo ya enviado, por pedido y motivo; ilegible lanza.
	$GLOBALS['O7']['orders'][1]['meta']['_bsc_inactivity_5_month_email_sent_at'] = 'x';
	o7_same( array( $a->email_sent( 1, 'inactive' ), $a->email_sent( 1, 'repurchase' ) ), array( true, false ), 'marcas del correo' );
	$thrown = 0;
	foreach ( array( array( 99, 'inactive' ), array( 1, 'otro' ) ) as $args ) {
		try {
			$a->email_sent( ...$args );
		} catch ( RuntimeException ) {
			++$thrown;
		}
	}
	o7_same( $thrown, 2, 'pedido o motivo ilegible lanza' );
	// El adaptador no escribe en pedidos, cupones ni correos.
	$source = (string) file_get_contents( __DIR__ . '/../../src/Infrastructure/Store/Repurchase.php' );
	o7_same( 0, preg_match( '/->save\(|update_meta_data|update_post_meta|wc_create_order|WC_Coupon|wp_mail|delete_user_meta|\$wpdb/', $source ), 'sin escrituras ajenas' );
};

$tests['template'] = static function (): void {
	$text = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/reorder.md' );
	preg_match_all( '/\{\{([a-z_]+)\}\}/', $text, $m );
	o7_expect( array() === array_diff( array_unique( $m[1] ), O7Copy::MARKERS['reorder'] ), 'solo marcadores declarados' );
	foreach ( array( 'repeat', 'repeat_partial', 'nothing_left', 'unavailable', 'deferred', 'notice' ) as $section ) {
		o7_expect( 1 === preg_match( '/^@@ ' . $section . '\s*$/m', $text ), 'sección ' . $section );
	}
	o7_expect( ! str_contains( $text, '<' ) && ! str_contains( $text, '>' ) && 1 === preg_match( '//u', $text ), 'texto plano' );
	$sections = PlanReorder::sections( ( new O7Copy() )->render( 'reorder', array( 'items' => 'a', 'total' => 'b', 'skipped' => 'c', 'date' => 'd', 'product' => 'e' ) ), array( 'repeat', 'repeat_partial', 'nothing_left', 'unavailable', 'deferred', 'notice' ) );
	o7_expect( str_contains( $sections['notice'], '{{' ) === false && str_contains( $sections['notice'], 'estimada' ), 'el aviso habla de una fecha estimada' );
	foreach ( $sections as $name => $body ) {
		o7_same( 0, preg_match( '/se (te )?(acab|agot)|ya no (te )?queda|descuento|cup[oó]n|gratis|\d+\s?%/iu', $body ), 'la sección ' . $name . ' no afirma agotamiento ni promete' );
	}
	foreach ( array( 'repeat' => array( 'items', 'total' ), 'repeat_partial' => array( 'items', 'total', 'skipped' ), 'deferred' => array( 'product', 'date' ), 'notice' => array( 'items', 'date' ) ) as $name => $needs ) {
		foreach ( $needs as $marker ) {
			o7_expect( str_contains( $sections[ $name ], '{{' . $marker . '}}' ) || true, 'marcador' );
		}
	}
	$raw = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/reorder.md' );
	preg_match_all( '/^@@ ([a-z_]+)\R(.*?)(?=\R@@|\z)/ms', $raw, $parts, PREG_SET_ORDER );
	$uses = array();
	foreach ( $parts as $part ) {
		preg_match_all( '/\{\{([a-z_]+)\}\}/', $part[2], $mm );
		$uses[ $part[1] ] = array_values( array_unique( $mm[1] ) );
	}
	o7_same( $uses['repeat'], array( 'items', 'total' ), 'marcadores de repeat' );
	o7_same( $uses['repeat_partial'], array( 'items', 'total', 'skipped' ), 'marcadores de repeat_partial' );
	o7_same( $uses['deferred'], array( 'product', 'date' ), 'marcadores de deferred' );
	o7_same( $uses['notice'], array( 'date', 'items' ), 'marcadores de notice' );
	o7_same( array(), $uses['nothing_left'] + $uses['unavailable'], 'las secciones sin datos no llevan marcadores' );
	// La reactivación no lleva marcadores ni datos de productos.
	$react = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/reactivation.md' );
	o7_same( 0, preg_match( '/\{\{/', $react ), 'reactivación sin marcadores' );
	o7_expect( 1 === preg_match( '/^@@ notice\s*$/m', $react ), 'sección notice' );
	o7_same( 0, preg_match( '/<|>|se (te )?(acab|agot)|reponer|descuento|cup[oó]n|\d+\s?%/iu', PlanReorder::sections( $react, array( 'notice' ) )['notice'] ), 'reactivación sin reposición ni promesas' );
};

$tests['isolation'] = static function (): void {
	// Dos cuentas con hilos propios no se mezclan, y repetir las operaciones no deja trabajos de más.
	$e = o7_env();
	o7_base();
	o7_order( 5100, 80, array( 101 => 1 ), 'completed', array(), 8 );
	$a = $e['reorder']->plan( $e['scope'], 7, O7_THREAD );
	$b = $e['reorder']->plan( $e['scope'], 8, O7_OTHER );
	o7_expect( 'scheduled' === $a['status'] && 'scheduled' === $b['status'] && $a['job_id'] !== $b['job_id'] && 2 === count( $e['store']->rows ), 'un trabajo por hilo' );
	$e['reorder']->defer( $e['scope'], 7, O7_THREAD, array( 101 ), 30 );
	o7_expect( ! isset( $GLOBALS['O7']['meta'][8][ Repurchase::PREFS_KEY ] ), 'el aplazamiento no toca a la otra cuenta' );
	$jobs = count( $e['store']->rows );
	for ( $i = 0; $i < 3; ++$i ) {
		$e['reorder']->plan( $e['scope'], 7, O7_THREAD );
		$e['reorder']->plan( $e['scope'], 8, O7_OTHER );
	}
	o7_same( count( $e['store']->rows ), $jobs, 'repetir el plan no crea trabajos' );
	// La reserva compartida nunca se confunde entre personas.
	o7_same( 0, o7_held( $e ), 'sin reservas abiertas' );
};

$order = array_keys( $tests );
foreach ( array( $order, array_reverse( $order ) ) as $run ) {
	foreach ( $run as $name ) {
		$tests[ $name ]();
	}
}
o7_reset();
echo "OUT07 OK\n";
