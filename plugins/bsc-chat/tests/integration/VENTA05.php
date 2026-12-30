<?php
/**
 * VENTA05: validar y canjear la bolsa contra WooCommerce (dobles, sin base real ni pedidos).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Sales\RedeemCart;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\RedeemableLink;
use BSC\Chat\Domain\Sales\Redemption;
use BSC\Chat\Infrastructure\Store\WooCheckout;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\RedeemLinks;

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
spl_autoload_register(
	static function ( string $class ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) ) {
			require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
		}
	}
);

/** Falla sin imprimir valores. */
function venta05_check( bool $ok, string $reason ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $reason );
	}
}

/** Producto de WooCommerce de doble. */
final class Venta05Product {
	public function __construct( public int $id, public string $price, public int $stock, public int $bodega = -1 ) {}
	public function is_purchasable(): bool {
		return true;
	}
	public function is_in_stock(): bool {
		return $this->stock > 0;
	}
	public function has_enough_stock( int $q ): bool {
		return $q <= $this->stock;
	}
	public function get_price(): string {
		return $this->price;
	}
	public function get_name(): string {
		return 'Producto ' . $this->id;
	}
}

/** Estado global de la tienda doble. */
final class Venta05World {
	/** @var array<int,Venta05Product> */
	public static array $products = array();
	/** @var array<int,array<string,mixed>> */
	public static array $meta = array();
	public static ?object $wc = null;
	/** Precio que WooCommerce pondrá al agregar, si difiere del catálogo. */
	public static array $cart_price = array();
}

final class BSC_Stock {
	public static function has_dual_stock( int $id ): bool {
		return ( Venta05World::$products[ $id ]->bodega ?? -1 ) >= 0;
	}
}

function wc_get_product( int $id ): ?Venta05Product {
	return Venta05World::$products[ $id ] ?? null;
}

function get_post_meta( int $id, string $key, bool $single = false ): mixed {
	return '_stock_bodega' === $key ? (string) ( Venta05World::$products[ $id ]->bodega ?? '' ) : '';
}

function WC(): object {
	return Venta05World::$wc;
}

final class WC_Cart {
	/** @var array<string,array<string,mixed>> */
	public array $items = array();
	public int $fail_add_at = 0;
	private int $adds       = 0;
	/** Hace fallar la N-ésima llamada a add_to_cart a partir de ahora. */
	public function arm( int $n ): void {
		$this->fail_add_at = $this->adds + $n;
	}
	public function get_cart(): array {
		return $this->items;
	}
	public function get_cart_contents(): array {
		return $this->items;
	}
	public function set_cart_contents( array $c ): void {
		$this->items = $c;
	}
	public function calculate_totals(): void {}
	public function set_session(): void {}
	public function add_to_cart( int $product, int $q, int $variation, array $v, array $data ): string|false {
		++$this->adds;
		if ( $this->adds === $this->fail_add_at ) {
			return false;
		}
		$key = (string) $product;
		$old = $this->items[ $key ]['quantity'] ?? 0;
		$p   = clone Venta05World::$products[ $product ];
		if ( isset( Venta05World::$cart_price[ $product ] ) ) {
			$p->price = Venta05World::$cart_price[ $product ];
		}
		$this->items[ $key ] = array( 'product_id' => $product, 'variation_id' => 0, 'quantity' => $old + $q, 'data' => $p );
		return $key;
	}
}

final class Venta05Session {
	/** @var array<string,mixed> */
	public array $data = array();
	public function __construct( public string $id ) {}
	public function has_session(): bool {
		return true;
	}
	public function set_customer_session_cookie( bool $b ): void {}
	public function get_customer_id(): string {
		return $this->id;
	}
	public function get( string $k, mixed $d = null ): mixed {
		return $this->data[ $k ] ?? $d;
	}
	public function set( string $k, mixed $v ): void {
		$this->data[ $k ] = $v;
	}
}

/** Cambia de dispositivo: otra sesión y otro carrito de WooCommerce. */
function venta05_device( string $id ): void {
	Venta05World::$wc = (object) array( 'cart' => new WC_Cart(), 'session' => new Venta05Session( $id ) );
}

final class Venta05Clock implements Clock {
	public DateTimeImmutable $time;
	public function __construct() {
		$this->time = new DateTimeImmutable( '2026-12-20T12:00:00Z' );
	}
	public function now(): DateTimeImmutable {
		return $this->time;
	}
}

/** Catálogo que lee el mismo mundo que WooCommerce. */
final class Venta05Catalog implements Catalog {
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		$p = Venta05World::$products[ $product_id ] ?? null;
		return null === $p ? null : new ProductOffer( $product_id, null, null, 'bodega', $p->stock > 0, new Money( (int) round( (float) $p->price * 100 ), 'COP' ), 'Producto ' . $product_id, 'https://example.test/p/' . $product_id );
	}
}

final class Venta05Ledger implements RedeemLinks {
	public string $state = 'shared';
	public ?string $by   = null;
	public int $complete_throws = 0;
	public function __construct( private string $token, private Cart $cart, private DateTimeImmutable $expires ) {}
	public function find( string $token ): ?RedeemableLink {
		return hash_equals( $this->token, $token ) ? new RedeemableLink( 'link-1', $this->cart, $this->expires, $this->state, $this->by ) : null;
	}
	public function claim( string $id, string $session, DateTimeImmutable $now ): string {
		if ( 'shared' === $this->state ) {
			$this->state = 'claimed';
			$this->by    = $session;
			return self::WON;
		}
		return $this->by === $session ? self::SAME : self::LOST;
	}
	public function complete( string $id, string $session, DateTimeImmutable $now ): void {
		if ( $this->complete_throws > 0 ) {
			--$this->complete_throws;
			throw new RuntimeException( 'db_down' );
		}
		if ( 'claimed' === $this->state && $this->by === $session ) {
			$this->state = 'applied';
		}
	}
	public function release( string $id, string $session ): void {
		if ( 'claimed' === $this->state && $this->by === $session ) {
			$this->state = 'shared';
			$this->by    = null;
		}
	}
}

/** Entorno limpio: dos productos, bolsa de 2 + 1 unidades, dispositivo A. */
function venta05_env(): array {
	Venta05World::$products   = array( 1 => new Venta05Product( 1, '100.00', 5 ), 2 => new Venta05Product( 2, '250.00', 5 ) );
	Venta05World::$cart_price = array();
	venta05_device( 'A' );
	$catalog = new Venta05Catalog();
	$clock   = new Venta05Clock();
	$cart    = new Cart( 'cart', 'thread', 1, array( new CartLine( $catalog->find( 1 ), 2 ), new CartLine( $catalog->find( 2 ), 1 ) ) );
	$token   = bin2hex( random_bytes( 32 ) );
	$ledger  = new Venta05Ledger( $token, $cart, $clock->now()->modify( '+15 minutes' ) );
	return array( new RedeemCart( $ledger, new WooCheckout(), $catalog, $clock ), $ledger, $clock, $token );
}

function venta05_qty( int $product ): int {
	return (int) ( Venta05World::$wc->cart->items[ (string) $product ]['quantity'] ?? 0 );
}

// 1. Línea feliz con el adaptador real: aplica una vez; doble clic y recarga no suman.
list( $redeem, $ledger, $clock, $token ) = venta05_env();
$seen = $redeem->preview( $token );
venta05_check( Redemption::REVIEW === $seen->status && ! $seen->changed(), 'review_clean' );
venta05_check( Redemption::APPLIED === $redeem->apply( $token, $seen->fingerprint, '' )->status && 2 === venta05_qty( 1 ) && 1 === venta05_qty( 2 ), 'applied_once' );
venta05_check( Redemption::APPLIED === $redeem->apply( $token, $seen->fingerprint, '' )->status && 2 === venta05_qty( 1 ), 'double_click_no_sum' );
venta05_check( 'applied' === $ledger->state, 'ledger_closed' );

// 2. Segundo dispositivo y otra clienta: respuesta genérica, sin contenido ni carrito nuevo.
venta05_device( 'B' );
$other   = $redeem->apply( $token, $seen->fingerprint, '' );
$unknown = $redeem->apply( bin2hex( random_bytes( 32 ) ), 'x', '' );
venta05_check( $other == $unknown && Redemption::UNAVAILABLE === $other->status && array() === $other->lines && 0 === venta05_qty( 1 ), 'second_device_generic' );
venta05_check( $redeem->preview( $token ) == $unknown, 'second_device_preview_generic' );

// 3. Caduca: enlace viejo no revela ni aplica.
list( $redeem, $ledger, $clock, $token ) = venta05_env();
$seen        = $redeem->preview( $token );
$clock->time = $clock->time->modify( '+16 minutes' );
venta05_check( $redeem->apply( $token, $seen->fingerprint, '' ) == $unknown && $redeem->preview( $token ) == $unknown && 0 === venta05_qty( 1 ), 'expired_generic' );

// 4. Precio distinto: nueva revisión visible, nada aplicado; solo la huella nueva aplica.
list( $redeem, $ledger, $clock, $token ) = venta05_env();
$seen = $redeem->preview( $token );
Venta05World::$products[1]->price = '120.00';
$changed = $redeem->apply( $token, $seen->fingerprint, '' );
venta05_check( Redemption::REVIEW === $changed->status && $changed->changed() && 10000 === $changed->lines[0]['quoted_cents'] && 12000 === $changed->lines[0]['current_cents'] && 0 === venta05_qty( 1 ) && 'shared' === $ledger->state, 'price_change_visible' );
venta05_check( Redemption::APPLIED === $redeem->apply( $token, $changed->fingerprint, '' )->status && 2 === venta05_qty( 1 ), 'price_change_accepted' );

// 5. Última unidad vendida entre la vista y el canje: bloquea sin reclamar.
list( $redeem, $ledger, $clock, $token ) = venta05_env();
$seen = $redeem->preview( $token );
Venta05World::$products[2]->stock = 0;
$blocked = $redeem->apply( $token, $seen->fingerprint, '' );
venta05_check( Redemption::BLOCKED === $blocked->status && ! $blocked->lines[1]['available'] && 'shared' === $ledger->state && 0 === venta05_qty( 1 ), 'last_unit_blocks' );
// Quedan menos unidades de las cotizadas: también bloquea.
list( $redeem, $ledger, $clock, $token ) = venta05_env();
Venta05World::$products[1]->stock = 1;
venta05_check( Redemption::BLOCKED === $redeem->preview( $token )->status, 'short_stock_blocks' );

// 6. Reserva dual: lo que hay en la tienda física no cuenta; solo la bodega.
list( $redeem, $ledger, $clock, $token ) = venta05_env();
Venta05World::$products[1]->bodega = 1;
venta05_check( Redemption::BLOCKED === $redeem->preview( $token )->status, 'dual_stock_bodega_short_blocks' );
Venta05World::$products[1]->bodega = 2;
$seen = $redeem->preview( $token );
venta05_check( Redemption::REVIEW === $seen->status && Redemption::APPLIED === $redeem->apply( $token, $seen->fingerprint, '' )->status, 'dual_stock_bodega_enough' );

// 7. Carrito previo: se pregunta, se conserva o se suma validando el total conjunto.
list( $redeem, $ledger, $clock, $token ) = venta05_env();
( new WooCheckout() )->add( ( new Venta05Catalog() )->find( 1 ), 2 );
$seen = $redeem->preview( $token );
venta05_check( Redemption::CHOOSE === $redeem->apply( $token, $seen->fingerprint, '' )->status && 2 === venta05_qty( 1 ), 'existing_asks' );
venta05_check( Redemption::KEPT === $redeem->apply( $token, $seen->fingerprint, 'keep' )->status && 2 === venta05_qty( 1 ) && 0 === venta05_qty( 2 ) && 'shared' === $ledger->state, 'existing_kept' );
venta05_check( Redemption::APPLIED === $redeem->apply( $token, $seen->fingerprint, 'merge' )->status && 4 === venta05_qty( 1 ), 'existing_merged' );
list( $redeem, $ledger, $clock, $token ) = venta05_env();
( new WooCheckout() )->add( ( new Venta05Catalog() )->find( 1 ), 4 );
venta05_check( Redemption::BLOCKED === $redeem->preview( $token )->status, 'combined_stock_blocks' );

// 8. WooCommerce cobraría otro precio que el aceptado: se deshace todo, sin cambio silencioso.
list( $redeem, $ledger, $clock, $token ) = venta05_env();
( new WooCheckout() )->add( ( new Venta05Catalog() )->find( 2 ), 1 );
$seen = $redeem->preview( $token );
Venta05World::$cart_price[1] = '150.00';
$bad = $redeem->apply( $token, $seen->fingerprint, 'merge' );
venta05_check( Redemption::FAILED === $bad->status && 0 === venta05_qty( 1 ) && 1 === venta05_qty( 2 ) && 'shared' === $ledger->state && array() === ( WC()->session->get( 'bsc_chat_applied_links', array() ) ), 'store_price_mismatch_rolls_back' );
unset( Venta05World::$cart_price[1] );
venta05_check( Redemption::APPLIED === $redeem->apply( $token, $seen->fingerprint, 'merge' )->status && 2 === venta05_qty( 1 ) && 2 === venta05_qty( 2 ), 'retry_after_mismatch_once' );

// 9. Interrupción tras marcar el carrito y antes de cerrar el registro: sin duplicar y se cierra después.
list( $redeem, $ledger, $clock, $token ) = venta05_env();
$seen                   = $redeem->preview( $token );
$ledger->complete_throws = 1;
venta05_check( Redemption::APPLIED === $redeem->apply( $token, $seen->fingerprint, '' )->status && 'claimed' === $ledger->state && 2 === venta05_qty( 1 ), 'complete_failure_still_applied' );
venta05_check( Redemption::APPLIED === $redeem->apply( $token, $seen->fingerprint, '' )->status && 'applied' === $ledger->state && 2 === venta05_qty( 1 ) && 1 === venta05_qty( 2 ), 'next_request_settles_without_sum' );
venta05_device( 'B' );
venta05_check( Redemption::UNAVAILABLE === $redeem->apply( $token, $seen->fingerprint, '' )->status && 0 === venta05_qty( 1 ), 'other_device_after_interrupt' );

// 9b. Bolsa de 5 líneas con el adaptador real: falla en la línea 3 y todo vuelve al estado previo.
function venta05_env5(): array {
	list( $redeem, $ledger, $clock, $token ) = venta05_env();
	foreach ( array( 3, 4, 5 ) as $id ) {
		Venta05World::$products[ $id ] = new Venta05Product( $id, '50.00', 9 );
	}
	$catalog = new Venta05Catalog();
	$lines   = array();
	foreach ( array( 1, 2, 3, 4, 5 ) as $id ) {
		$lines[] = new CartLine( $catalog->find( $id ), 1 );
	}
	$ledger = new Venta05Ledger( $token, new Cart( 'cart5', 'thread', 1, $lines ), $clock->now()->modify( '+15 minutes' ) );
	return array( new RedeemCart( $ledger, new WooCheckout(), $catalog, $clock ), $ledger, $clock, $token );
}
foreach ( array( 'price_changed', 'add_rejected' ) as $cause ) {
	foreach ( array( false, true ) as $with_previous ) {
		list( $redeem, $ledger, $clock, $token ) = venta05_env5();
		if ( $with_previous ) {
			// Carrito previo con una línea del mismo producto que la línea 3 (fusión) y otra ajena.
			( new WooCheckout() )->add( ( new Venta05Catalog() )->find( 3 ), 1 );
			( new WooCheckout() )->add( ( new Venta05Catalog() )->find( 4 ), 2 );
		}
		$cart    = Venta05World::$wc->cart;
		$before  = $cart->items;
		$marks   = Venta05World::$wc->session->get( 'bsc_chat_applied_links', array() );
		$pending = Venta05World::$wc->session->get( 'bsc_chat_pending_links', array() );
		$seen    = $redeem->preview( $token );
		venta05_check( Redemption::REVIEW === $seen->status, 'five_lines_review' );
		if ( 'price_changed' === $cause ) {
			Venta05World::$cart_price[3] = '75.00';
		} else {
			$cart->arm( 3 );
		}
		$failed = $redeem->apply( $token, $seen->fingerprint, $with_previous ? 'merge' : '' );
		venta05_check( Redemption::FAILED === $failed->status, 'five_lines_failed' );
		venta05_check( $cart->items == $before, 'five_lines_cart_identical' );
		venta05_check( Venta05World::$wc->session->get( 'bsc_chat_applied_links', array() ) === $marks && Venta05World::$wc->session->get( 'bsc_chat_pending_links', array() ) === $pending, 'five_lines_session_restored' );
		venta05_check( 'shared' === $ledger->state && null === $ledger->by, 'five_lines_link_shared' );
		// Quitada la causa, el mismo enlace se aplica una sola vez, sumando sobre lo previo.
		$cart->fail_add_at = 0;
		unset( Venta05World::$cart_price[3] );
		$retry = $redeem->apply( $token, $seen->fingerprint, $with_previous ? 'merge' : '' );
		venta05_check( Redemption::APPLIED === $retry->status && 'applied' === $ledger->state, 'five_lines_retry_applies' );
		venta05_check( ( $with_previous ? 2 : 1 ) === venta05_qty( 3 ) && ( $with_previous ? 3 : 1 ) === venta05_qty( 4 ) && 1 === venta05_qty( 5 ), 'five_lines_retry_no_duplicates' );
	}
}

// 9c. Fusión con precio de carrito distinto: la línea se suma a una existente y WooCommerce cobraría otro precio.
list( $redeem, $ledger, $clock, $token ) = venta05_env();
( new WooCheckout() )->add( ( new Venta05Catalog() )->find( 1 ), 1 );
$before = Venta05World::$wc->cart->items;
$seen   = $redeem->preview( $token );
Venta05World::$cart_price[1] = '130.00';
venta05_check( Redemption::FAILED === $redeem->apply( $token, $seen->fingerprint, 'merge' )->status && Venta05World::$wc->cart->items == $before && 'shared' === $ledger->state, 'merge_price_mismatch_rolls_back' );
unset( Venta05World::$cart_price[1] );
venta05_check( Redemption::APPLIED === $redeem->apply( $token, $seen->fingerprint, 'merge' )->status && 3 === venta05_qty( 1 ), 'merge_price_retry_sums_once' );

// 10. Sin secretos en el resultado.
venta05_check( ! str_contains( serialize( $seen ), $token ), 'result_has_no_token' );

echo "VENTA05 OK\n";
