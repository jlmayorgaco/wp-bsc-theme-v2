<?php
/**
 * Pruebas locales del canje seguro del enlace de compra.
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
use BSC\Chat\Http\CartPage;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\RedeemLinks;
use BSC\Chat\Ports\StoreCart;

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( string $v ): string {
		return htmlspecialchars( $v, ENT_QUOTES );
	}
	function esc_attr( string $v ): string {
		return htmlspecialchars( $v, ENT_QUOTES );
	}
	function esc_url( string $v ): string {
		return htmlspecialchars( $v, ENT_QUOTES );
	}
	function esc_html__( string $v, string $d = '' ): string {
		return htmlspecialchars( $v, ENT_QUOTES );
	}
	function __( string $v, string $d = '' ): string {
		return $v;
	}
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);

/** Falla si la condición no se cumple, sin imprimir valores privados. */
function sale03_check( bool $ok, string $reason ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $reason );
	}
}

/** Reloj mutable. */
final class Sale03Clock implements Clock {
	public DateTimeImmutable $time;

	public function __construct() {
		$this->time = new DateTimeImmutable( '2026-12-18T12:00:00Z' );
	}

	public function now(): DateTimeImmutable {
		return $this->time;
	}
}

/** Catálogo con precios y disponibilidad editables. */
final class Sale03Catalog implements Catalog {
	/** @var array<int,int> */
	public array $price = array( 1 => 10000, 2 => 25000 );
	/** @var array<int,bool> */
	public array $available = array( 1 => true, 2 => true );
	public int $calls       = 0;
	/** Se ejecuta tras la llamada número N a find(), para simular un cambio entre lecturas. */
	public ?int $hook_at        = null;
	public ?Closure $hook       = null;

	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		++$this->calls;
		if ( null !== $this->hook && $this->calls === $this->hook_at ) {
			( $this->hook )();
		}
		if ( ! isset( $this->price[ $product_id ] ) ) {
			return null;
		}
		return new ProductOffer( $product_id, null, null, 'web', $this->available[ $product_id ], new Money( $this->price[ $product_id ], 'COP' ), 'Producto ' . $product_id, 'https://example.test/p/' . $product_id );
	}
}

/** Registro de canje en memoria con transición atómica y reclamo con vigencia de 60 s. */
final class Sale03Ledger implements RedeemLinks {
	public string $state = 'shared';
	public ?string $by = null;
	public ?DateTimeImmutable $at = null;
	public int $writes = 0;
	/** Simula otra conexión que gana entre la lectura y el reclamo. */
	public ?Closure $race = null;
	public DateTimeImmutable $expires;
	public function __construct( private string $token, private Cart $cart, private string $id ) {
		$this->expires = new DateTimeImmutable( '2026-12-18T12:15:00Z' );
	}

	public function find( string $token ): ?RedeemableLink {
		return hash_equals( $this->token, $token ) ? new RedeemableLink( $this->id, $this->cart, $this->expires, $this->state, $this->by ) : null;
	}

	public function claim( string $id, string $session, DateTimeImmutable $now ): string {
		if ( null !== $this->race ) {
			$race       = $this->race;
			$this->race = null;
			$race();
		}
		++$this->writes;
		if ( 'shared' === $this->state ) {
			$this->state = 'claimed';
			$this->by    = $session;
			$this->at    = $now;
			return self::WON;
		}
		if ( $this->by !== $session ) {
			return self::LOST;
		}
		if ( 'claimed' === $this->state && $now->getTimestamp() - $this->at->getTimestamp() >= 60 ) {
			$this->at = $now;
			return self::WON;
		}
		return self::SAME;
	}

	public function complete( string $id, string $session, DateTimeImmutable $now ): void {
		++$this->writes;
		if ( 'claimed' === $this->state && $this->by === $session ) {
			$this->state = 'applied';
		}
	}

	public function release( string $id, string $session ): void {
		++$this->writes;
		if ( 'claimed' === $this->state && $this->by === $session ) {
			$this->state = 'shared';
			$this->by    = null;
		}
	}
}

/** Carritos de tienda por sesión. */
final class Sale03Store implements StoreCart {
	public string $session = 'A';
	/** @var array<string,array<string,int>> */
	public array $carts = array();
	/** @var array<string,array<string,bool>> */
	public array $marks = array();
	/** @var array<int,int> */
	public array $stock = array( 1 => 5, 2 => 5 );
	public int $adds = 0;
	public int $fail_at = 0;
	public bool $snapshot_throws = false;
	public bool $restore_throws  = false;
	/** @var array<string,array<string,mixed>> */
	public array $pending = array();

	public function session_key(): string {
		return $this->session;
	}

	public function lines(): array {
		$out = array();
		foreach ( $this->carts[ $this->session ] ?? array() as $product => $quantity ) {
			$out[] = array( 'product_id' => (int) $product, 'variation_id' => null, 'variant_key' => null, 'quantity' => $quantity, 'label' => 'Producto ' . $product );
		}
		return $out;
	}

	public function can_buy( ProductOffer $offer, int $quantity ): bool {
		return $quantity <= $this->stock[ $offer->product_id ];
	}

	public function snapshot(): mixed {
		if ( $this->snapshot_throws ) {
			throw new RuntimeException( 'snapshot_failed' );
		}
		return array( $this->carts, $this->marks, $this->pending );
	}

	public function restore( mixed $snapshot ): void {
		if ( $this->restore_throws ) {
			throw new RuntimeException( 'restore_failed' );
		}
		list( $this->carts, $this->marks, $this->pending ) = $snapshot;
	}

	public function begin( string $link_id, mixed $baseline ): void {
		$this->pending[ $this->session ][ $link_id ] = $baseline;
	}

	public function pending( string $link_id ): mixed {
		return $this->pending[ $this->session ][ $link_id ] ?? null;
	}

	public function add( ProductOffer $offer, int $quantity ): void {
		++$this->adds;
		if ( $this->fail_at === $this->adds ) {
			throw new RuntimeException( 'add_rejected' );
		}
		$this->carts[ $this->session ][ $offer->product_id ] = ( $this->carts[ $this->session ][ $offer->product_id ] ?? 0 ) + $quantity;
	}

	public function mark_applied( string $link_id ): void {
		$this->marks[ $this->session ][ $link_id ] = true;
		unset( $this->pending[ $this->session ][ $link_id ] );
	}

	public function applied( string $link_id ): bool {
		return ! empty( $this->marks[ $this->session ][ $link_id ] );
	}
}

/** Entorno nuevo para cada escenario: sin dependencia del orden. */
function sale03_env(): array {
	$catalog = new Sale03Catalog();
	$clock   = new Sale03Clock();
	$store   = new Sale03Store();
	$cart    = new Cart( 'cart', 'thread', 2, array( new CartLine( $catalog->find( 1 ), 2 ), new CartLine( $catalog->find( 2 ), 1 ) ) );
	$token   = bin2hex( random_bytes( 32 ) );
	$ledger  = new Sale03Ledger( $token, $cart, '00000000-0000-4000-8000-000000000003' );
	return array( new RedeemCart( $ledger, $store, $catalog, $clock ), $ledger, $store, $catalog, $clock, $token );
}

// 1. Normal: la vista previa y las recargas no consumen ni escriben nada, ni siquiera desde otro agente.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$first = $redeem->preview( $token );
$store->session = 'previewer';
$redeem->preview( $token );
$redeem->preview( $token );
$store->session = 'A';
sale03_check( Redemption::REVIEW === $first->status && 'shared' === $ledger->state && 0 === $ledger->writes && 0 === $store->adds && array() === $store->carts, 'preview_has_no_effects' );
sale03_check( ! $first->changed() && 2 === count( $first->lines ), 'preview_lists_lines' );

// 2. Normal: aplicar una vez y el doble clic recupera el resultado sin duplicar.
$one = $redeem->apply( $token, $first->fingerprint, '' );
sale03_check( Redemption::APPLIED === $one->status && 2 === $store->adds && 2 === $store->carts['A'][1], 'applied_once' );
$writes = $ledger->writes;
$two    = $redeem->apply( $token, $first->fingerprint, '' );
sale03_check( Redemption::APPLIED === $two->status && 2 === $store->adds && 2 === $store->carts['A'][1] && $writes === $ledger->writes, 'double_click_idempotent' );
sale03_check( Redemption::APPLIED === $redeem->preview( $token )->status, 'reload_shows_result' );

// 3. Adverso: otra sesión tras el canje, o un token desconocido, reciben el mismo resultado genérico.
$store->session = 'B';
$other   = $redeem->apply( $token, $first->fingerprint, '' );
$unknown = $redeem->apply( bin2hex( random_bytes( 32 ) ), 'x', '' );
sale03_check( $other == $unknown && Redemption::UNAVAILABLE === $other->status && 2 === $store->adds && ! isset( $store->carts['B'] ), 'other_session_cannot_reapply' );
sale03_check( Redemption::UNAVAILABLE === $redeem->preview( $token )->status, 'other_session_preview_hidden' );

// 4. Adverso: vencido, y misma respuesta que usado.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$seen = $redeem->preview( $token )->fingerprint;
$clock->time = $clock->time->modify( '+16 minutes' );
$expired = $redeem->apply( $token, $seen, '' );
sale03_check( $expired == $unknown && 0 === $store->adds && 0 === $ledger->writes, 'expired_generic' );

// 5. Precio cambiado: se muestra la diferencia y se exige aceptación nueva.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$seen = $redeem->preview( $token )->fingerprint;
$catalog->price[1] = 12000;
$changed = $redeem->apply( $token, $seen, '' );
sale03_check( Redemption::REVIEW === $changed->status && $changed->changed() && 10000 === $changed->lines[0]['quoted_cents'] && 12000 === $changed->lines[0]['current_cents'], 'price_change_shown' );
sale03_check( 0 === $store->adds && 'shared' === $ledger->state, 'price_change_not_applied' );
$accepted = $redeem->apply( $token, $changed->fingerprint, '' );
sale03_check( Redemption::APPLIED === $accepted->status && 2 === $store->adds, 'price_change_accepted' );
// Un precio que vuelve a cambiar después de aceptar vuelve a pedir aceptación.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$catalog->price[1] = 12000;
$seen = $redeem->preview( $token )->fingerprint;
$catalog->price[1] = 13000;
sale03_check( Redemption::REVIEW === $redeem->apply( $token, $seen, '' )->status && 0 === $store->adds, 'second_change_requires_new_acceptance' );

// 6. Sin stock o producto retirado: bloquea sin reclamar el enlace.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$seen = $redeem->preview( $token )->fingerprint;
$store->stock[2] = 0;
$blocked = $redeem->apply( $token, $seen, '' );
sale03_check( Redemption::BLOCKED === $blocked->status && 0 === $ledger->writes && 0 === $store->adds && ! $blocked->lines[1]['available'], 'stock_blocks' );
$store->stock[2] = 5;
$catalog->available[1] = false;
sale03_check( Redemption::BLOCKED === $redeem->apply( $token, $seen, '' )->status, 'unavailable_blocks' );

// 7. Carrito existente: pregunta, conserva, o combina validando el total conjunto.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$store->carts['A'] = array( 1 => 2 );
$review = $redeem->preview( $token );
sale03_check( array( array( 'label' => 'Producto 1', 'quantity' => 2 ) ) === $review->existing, 'existing_shown_apart' );
$ask = $redeem->apply( $token, $review->fingerprint, '' );
sale03_check( Redemption::CHOOSE === $ask->status && 0 === $store->adds && 'shared' === $ledger->state, 'existing_cart_not_overwritten' );
$kept = $redeem->apply( $token, $review->fingerprint, 'keep' );
sale03_check( Redemption::KEPT === $kept->status && array( 1 => 2 ) === $store->carts['A'] && 'shared' === $ledger->state, 'keep_leaves_cart_and_link' );
$merged = $redeem->apply( $token, $review->fingerprint, 'merge' );
sale03_check( Redemption::APPLIED === $merged->status && 4 === $store->carts['A'][1] && 1 === $store->carts['A'][2], 'merge_sums_lines' );
// Combinado supera el stock: se bloquea aunque el enlace solo no lo supere.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$store->carts['A'] = array( 1 => 4 );
sale03_check( Redemption::BLOCKED === $redeem->preview( $token )->status, 'combined_stock_checked' );
// El carrito cambió entre la vista y el envío: nueva revisión.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$seen = $redeem->preview( $token )->fingerprint;
$store->carts['A'] = array( 2 => 1 );
sale03_check( Redemption::REVIEW === $redeem->apply( $token, $seen, 'merge' )->status && 0 === $store->adds, 'cart_change_requires_review' );

// 8. Fallo parcial: el carrito previo queda íntegro y el enlace se puede reintentar.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$store->carts['A'] = array( 2 => 1 );
$seen = $redeem->preview( $token )->fingerprint;
$store->fail_at = 2;
$failed = $redeem->apply( $token, $seen, 'merge' );
sale03_check( Redemption::FAILED === $failed->status && array( 2 => 1 ) === $store->carts['A'] && array() === ( $store->marks['A'] ?? array() ) && 'shared' === $ledger->state, 'partial_failure_rolls_back' );
$store->fail_at = 0;
sale03_check( Redemption::APPLIED === $redeem->apply( $token, $seen, 'merge' )->status && 2 === $store->carts['A'][2], 'retry_after_failure' );

// 9. Carrera: dos sesiones intentan reclamar, gana una; la misma sesión en dos pestañas no duplica.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$now    = $clock->now();
$hash_a = hash( 'sha256', 'bsc-chat-session|A' );
sale03_check( RedeemLinks::WON === $ledger->claim( 'id', $hash_a, $now ) && RedeemLinks::LOST === $ledger->claim( 'id', 'B', $now ) && RedeemLinks::SAME === $ledger->claim( 'id', $hash_a, $now ), 'single_winner' );
$store->session = 'A';
$tab = $redeem->apply( $token, $redeem->preview( $token )->fingerprint, '' );
sale03_check( Redemption::BUSY === $tab->status, 'claimed_not_reapplied_in_flight' );
sale03_check( 0 === $store->adds, 'in_flight_adds_nothing' );
// Reclamo huérfano (caída antes de agregar): la misma sesión lo recupera tras la vigencia, sin marcador previo.
$clock->time = $clock->time->modify( '+61 seconds' );
sale03_check( Redemption::APPLIED === $redeem->apply( $token, $redeem->preview( $token )->fingerprint, '' )->status && 2 === $store->adds, 'orphan_claim_recovered_once' );
sale03_check( Redemption::APPLIED === $redeem->apply( $token, 'x', '' )->status && 2 === $store->adds, 'recovered_then_idempotent' );
// Sesión distinta no recupera el reclamo ajeno.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$ledger->claim( 'id', hash( 'sha256', 'bsc-chat-session|A' ), $clock->now() );
$store->session = 'B';
sale03_check( Redemption::UNAVAILABLE === $redeem->apply( $token, 'x', '' )->status, 'foreign_claim_blocked' );

// Carrera real entre lectura y reclamo: la otra sesión gana y esta no agrega nada.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$seen         = $redeem->preview( $token )->fingerprint;
$ledger->race = static function () use ( $ledger, $clock ): void {
	$ledger->claim( 'id', 'B', $clock->now() );
};
$lost = $redeem->apply( $token, $seen, '' );
sale03_check( Redemption::UNAVAILABLE === $lost->status && 0 === $store->adds && array() === $store->carts, 'race_loser_adds_nothing' );

// 10. Página: GET sin efectos, cabeceras, desafío, origen, módulo apagado, redirección limpia.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$enabled = true;
$limit   = true;
$page    = new CartPage( $redeem, static function () use ( &$enabled ): bool {
	return $enabled;
}, $store, static function () use ( &$limit ): bool {
	return $limit;
}, 'server-salt-0123456789', 'https://example.test/checkout-link/', 'https://example.test/checkout/', __DIR__ . '/../../views/cart-review.php' );
$get = $page->handle( 'GET', $token, array(), array() );
sale03_check( 200 === $get['status'] && 'no-store, max-age=0' === $get['headers']['Cache-Control'] && 'no-referrer' === $get['headers']['Referrer-Policy'], 'get_headers' );
sale03_check( 0 === $ledger->writes && 0 === $store->adds && 'shared' === $ledger->state, 'get_no_effects' );
sale03_check( ! str_contains( $get['body'], 'action="https://example.test/checkout-link/' . $token ) && str_contains( $get['body'], 'action="https://example.test/checkout-link/"' ), 'form_posts_to_clean_url' );
preg_match( '/name="csrf" value="([a-f0-9]+)"/', $get['body'], $csrf );
preg_match( '/name="seen" value="([a-f0-9]+)"/', $get['body'], $seen );
$post = array( 'token' => $token, 'csrf' => $csrf[1], 'seen' => $seen[1] );
sale03_check( 403 === $page->handle( 'POST', $token, array_merge( $post, array( 'csrf' => 'bad' ) ), array() )['status'], 'csrf_required' );
sale03_check( 403 === $page->handle( 'POST', $token, array( 'seen' => $seen[1] ), array() )['status'], 'csrf_missing' );
sale03_check( 403 === $page->handle( 'POST', $token, $post, array( 'origin' => 'https://evil.test' ) )['status'], 'origin_checked' );
sale03_check( 403 === $page->handle( 'POST', $token, $post, array( 'sec-fetch-site' => 'cross-site' ) )['status'], 'cross_site_blocked' );
$store->session = 'B';
sale03_check( 403 === $page->handle( 'POST', $token, $post, array() )['status'], 'csrf_bound_to_session' );
$store->session = 'A';
sale03_check( 0 === $store->adds, 'rejected_posts_add_nothing' );
$ok = $page->handle( 'POST', $token, $post, array( 'origin' => 'https://example.test' ) );
sale03_check( 303 === $ok['status'] && 'https://example.test/checkout/' === $ok['headers']['Location'] && ! str_contains( implode( '', $ok['headers'] ), $token ), 'redirect_clean' );
$again = $page->handle( 'POST', $token, $post, array() );
sale03_check( 303 === $again['status'] && 2 === $store->adds, 'page_double_post_once' );
// H2: el GET del mismo token desde la sesión ganadora muestra el resultado con enlace limpio al pago.
$won = $page->handle( 'GET', $token, array(), array() );
sale03_check( 200 === $won['status'] && str_contains( $won['body'], 'href="https://example.test/checkout/"' ) && ! str_contains( $won['body'], $token ) && ! str_contains( $won['body'], '<form' ), 'page_get_applied_shows_checkout' );
// H6: origen exacto (esquema, host y puerto); same-site sin Origin no se acepta.
foreach ( array( 'https://example.test:8443', 'http://example.test', 'https://example.test.evil.test', 'null' ) as $bad_origin ) {
	sale03_check( 403 === $page->handle( 'POST', $token, $post, array( 'origin' => $bad_origin ) )['status'], 'origin_exact_required' );
}
sale03_check( 403 === $page->handle( 'POST', $token, $post, array( 'sec-fetch-site' => 'same-site' ) )['status'], 'same_site_without_origin_blocked' );
sale03_check( 303 === $page->handle( 'POST', $token, $post, array( 'origin' => 'https://example.test', 'sec-fetch-site' => 'same-origin' ) )['status'], 'exact_origin_accepted' );
// H1: sin clave de sesión de tienda todo falla en cerrado con la respuesta genérica.
$store->session = '';
$no_key         = $page->handle( 'GET', $token, array(), array() );
$forged         = hash_hmac( 'sha256', 'bsc-chat-cart|', 'server-salt-0123456789' );
$no_key_post    = $page->handle( 'POST', $token, array( 'token' => $token, 'csrf' => $forged, 'seen' => 'x' ), array() );
$generic        = $page->handle( 'GET', 'not-a-token', array(), array() );
sale03_check( 404 === $no_key['status'] && $no_key['body'] === $generic['body'] && 404 === $no_key_post['status'] && $no_key_post['body'] === $generic['body'] && 2 === $store->adds && ! str_contains( $no_key['body'], 'name="csrf"' ), 'page_empty_session_key_fails_closed' );
$store->session = 'A';
$store->session = 'B';
$denied = $page->handle( 'GET', $token, array(), array() );
$bad    = $page->handle( 'GET', 'not-a-token', array(), array() );
sale03_check( 404 === $denied['status'] && $denied['body'] === $bad['body'] && ! str_contains( $denied['body'], $token ), 'generic_error_page' );
$limit = false;
sale03_check( 429 === $page->handle( 'GET', $token, array(), array() )['status'], 'rate_limited' );
$limit   = true;
$enabled = false;
$off     = $page->handle( 'GET', $token, array(), array() );
sale03_check( 404 === $off['status'] && '' === $off['body'], 'module_off_inert' );


// H1: el caso de uso tampoco acepta una clave de sesión vacía.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$store->session = '';
sale03_check( Redemption::UNAVAILABLE === $redeem->preview( $token )->status && Redemption::UNAVAILABLE === $redeem->apply( $token, 'x', '' )->status && 0 === $ledger->writes && 0 === $store->adds, 'usecase_empty_session_key' );

// H3: la copia se toma antes de reclamar; si falla, no se reclama nada.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$seen                   = $redeem->preview( $token )->fingerprint;
$store->snapshot_throws = true;
sale03_check( Redemption::FAILED === $redeem->apply( $token, $seen, '' )->status && 'shared' === $ledger->state && 0 === $ledger->writes && 0 === $store->adds, 'snapshot_throws_nothing_claimed' );

// H3 + H5: si restore() también lanza, el reclamo queda explícito (claimed) y la recuperación no duplica.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$seen                  = $redeem->preview( $token )->fingerprint;
$store->fail_at        = 2;
$store->restore_throws = true;
$failed                = $redeem->apply( $token, $seen, '' );
sale03_check( Redemption::FAILED === $failed->status && 'claimed' === $ledger->state && 2 === $store->carts['A'][1], 'restore_throws_stays_claimed' );
$store->restore_throws = false;
$store->fail_at        = 0;
$clock->time           = $clock->time->modify( '+61 seconds' );
$retry                 = $redeem->preview( $token );
sale03_check( Redemption::APPLIED === $redeem->apply( $token, $retry->fingerprint, 'merge' )->status && 2 === $store->carts['A'][1] && 1 === $store->carts['A'][2] && 'applied' === $ledger->state, 'restore_throws_then_recovered_no_duplicates' );

// H5: reclamo huérfano con la primera línea ya agregada y 61 s después: no duplica.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$ledger->claim( 'id', hash( 'sha256', 'bsc-chat-session|A' ), $clock->now() );
$store->begin( '00000000-0000-4000-8000-000000000003', array( array(), array(), array() ) );
$store->carts['A'] = array( 1 => 2 );
$clock->time       = $clock->time->modify( '+61 seconds' );
$view              = $redeem->preview( $token );
sale03_check( Redemption::APPLIED === $redeem->apply( $token, $view->fingerprint, 'merge' )->status && 2 === $store->carts['A'][1] && 1 === $store->carts['A'][2], 'orphan_with_partial_lines_not_duplicated' );
// Sin recuperación a tiempo (menos de 60 s) no se toca nada.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$ledger->claim( 'id', hash( 'sha256', 'bsc-chat-session|A' ), $clock->now() );
$store->begin( '00000000-0000-4000-8000-000000000003', array( array(), array(), array() ) );
$store->carts['A'] = array( 1 => 2 );
sale03_check( Redemption::BUSY === $redeem->apply( $token, $redeem->preview( $token )->fingerprint, 'merge' )->status && 0 === $store->adds, 'orphan_within_window_busy' );

// H4: un precio que cambia entre la revisión aceptada y la última lectura no consume el enlace.
list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
$seen              = $redeem->preview( $token )->fingerprint;
$catalog->calls    = 0;
$catalog->hook_at  = 3;
$catalog->hook     = static function () use ( $catalog ): void {
	$catalog->price[1] = 15000;
};
$late = $redeem->apply( $token, $seen, '' );
sale03_check( Redemption::REVIEW === $late->status && $late->changed() && 15000 === $late->lines[0]['current_cents'] && 0 === $ledger->writes && 'shared' === $ledger->state && 0 === $store->adds, 'last_read_price_change_returns_review' );

// 11. El secreto no se filtra en un valor de plantilla ni en el estado de la clase de dominio.
sale03_check( ! str_contains( serialize( $first ), $token ), 'result_has_no_token' );

foreach ( array( 'DEMO10', 'VENCIDO' ) as $coupon ) {
	list( $redeem, $ledger, $store, $catalog, $clock, $token ) = sale03_env();
	$calls = 0;
	$page = new CartPage( $redeem, static fn(): bool => true, $store, static fn(): bool => true, 'server-salt-0123456789', 'https://example.test/checkout-link/', 'https://example.test/checkout/', __DIR__ . '/../../views/cart-review.php',
		static function ( string $code ) use ( &$calls ): bool {
			++$calls;
			return 'DEMO10' === $code;
		}
	);
	$get = $page->handle( 'GET', $token, array(), array() );
	preg_match( '/name="csrf" value="([a-f0-9]+)"/', $get['body'], $csrf );
	preg_match( '/name="seen" value="([a-f0-9]+)"/', $get['body'], $seen );
	$post = array( 'csrf' => $csrf[1], 'seen' => $seen[1], 'coupon' => $coupon );
	sale03_check( str_contains( $get['body'], 'name="coupon"' ) && 0 === $calls, 'private_review' );
	$page->handle( 'POST', $token, $post, array( 'origin' => 'https://else.test' ) );
	sale03_check( 0 === $calls, 'no_cross_site_coupon' );
	$result = $page->handle( 'POST', $token, $post, array() );
	sale03_check( 'DEMO10' === $coupon ? 303 === $result['status'] : str_contains( $result['body'], 'No pudimos aplicar' ), 'coupon_feedback' );
	$post['coupon'] = 'OTHER';
	$page->handle( 'POST', $token, $post, array() );
	sale03_check( 1 === $calls && 2 === $store->adds, 'no_repeated_coupon' );
}
// Dobles de la sesión de WooCommerce. La capa del chat jamás calcula un descuento de producción.
final class WC_Coupon {
	public function __construct( private string $code ) {}
	public function get_id(): int { return 'unknown' === $this->code ? 0 : 12; }
	public function get_code(): string { return $this->code; }
	public function get_individual_use(): bool { return 'exclusive' === $this->code; }
}
final class WC_Cart {
	public array $codes = array();
	public int $totals = 0;
	public function has_discount( string $code ): bool { return in_array( $code, $this->codes, true ); }
	public function get_applied_coupons(): array { return $this->codes; }
	public function apply_coupon( string $code ): bool {
		if ( 'demo10' !== $code ) {
			return false;
		}
		$this->codes[] = $code;
		return true;
	}
	public function calculate_totals(): void { ++$this->totals; }
}
function WC(): object {
	static $store;
	return $store ??= (object) array( 'cart' => new WC_Cart(), 'session' => new stdClass() );
}
function wc_coupons_enabled(): bool { return true; }
function wc_format_coupon_code( string $code ): string { return strtolower( $code ); }
function wc_is_same_coupon( string $one, string $two ): bool { return $one === $two; }
$woo = new \BSC\Chat\Infrastructure\Store\WooCheckout();
sale03_check( $woo->apply_coupon( 'DEMO10' ) && $woo->apply_coupon( 'demo10' ), 'valid_or_already_applied' );
foreach ( array( 'unknown', 'expired', 'exclusive', '10%', '<script>', str_repeat( 'x', 97 ) ) as $invalid ) {
	sale03_check( ! $woo->apply_coupon( $invalid ), 'reject_invalid_or_conflicting_discount' );
}
sale03_check( array( 'demo10' ) === WC()->cart->codes && 1 === WC()->cart->totals, 'one_discount_one_calculation' );
echo "SALE03 OK\n";
