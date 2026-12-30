<?php
/**
 * Exercise sales use cases with isolated local doubles.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Sales\CancelCart;
use BSC\Chat\Application\Sales\QuoteCart;
use BSC\Chat\Application\Sales\SalesQueries;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\CartStore;
use BSC\Chat\Ports\Catalog;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);

/** Assert a test condition. */
function sale01_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** Generate a local test identifier. */
function sale01_uuid(): string {
	static $counter = 0;
	++$counter;
	return sprintf( '00000000-0000-4000-8000-%012d', $counter );
}

/** Synthetic public offers with a mutable price and stock. */
final class Sale01Catalog implements Catalog {
	public int $price = 10000;
	public bool $available = true;

	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		if ( 1 === $product_id && 11 === $variation_id && null === $variant_key ) {
			return new ProductOffer( 1, 11, null, 'warehouse', $this->available, new Money( $this->price, 'COP' ), 'Uno', 'https://example.test/uno', true );
		}
		if ( 2 === $product_id && null === $variation_id && 'blue' === $variant_key ) {
			return new ProductOffer( 2, null, 'blue', 'warehouse', true, new Money( 20000, 'COP' ), 'Dos', 'https://example.test/dos' );
		}
		return null;
	}
}

/** In-memory versioned store; SQL and authorization are tested separately. */
final class Sale01Store implements CartStore {
	/** @var array<string,Cart> */
	private array $carts = array();
	public int $invalidations = 0;

	public function current( string $thread_id ): ?Cart {
		return $this->carts[ $thread_id ] ?? null;
	}

	public function replace( Cart $cart, int $thread_version, int $cart_version ): void {
		$old = $this->current( $cart->thread_id );
		if ( 8 !== $thread_version || ( $old?->version ?? 0 ) !== $cart_version || $cart->version !== $cart_version + 1 ) {
			throw new OperationRejected( 'conflict' );
		}
		if ( null !== $old ) {
			++$this->invalidations;
		}
		$this->carts[ $cart->thread_id ] = $cart;
	}

	public function cancel( string $thread_id, int $thread_version, int $cart_version ): Cart {
		$old = $this->current( $thread_id );
		if ( 8 !== $thread_version || null === $old || $old->version !== $cart_version ) {
			throw new OperationRejected( 'conflict' );
		}
		unset( $this->carts[ $thread_id ] );
		++$this->invalidations;
		return new Cart( $old->id, $thread_id, $cart_version + 1, $old->lines );
	}

	/** @return int[] */
	public function order_ids( string $thread_id, int $offset, int $limit ): array {
		return 'thread' === $thread_id && 0 === $offset ? array( 12 ) : array();
	}
}

/** Check a specific business failure. */
function sale01_error( callable $operation, string $expected ): void {
	try {
		$operation();
	} catch ( OperationRejected $error ) {

		sale01_check( $expected === $error->reason, 'Unexpected error' );
		return;
	}
	throw new RuntimeException( 'Expected failure' );
}

for ( $round = 0; $round < 2; ++$round ) {
	$catalog = new Sale01Catalog();
	$store   = new Sale01Store();
	$quote   = new QuoteCart( $catalog, $store, static fn ( ProductOffer $offer, int $quantity ): bool => $quantity <= 4, sale01_uuid(...) );
	$cancel  = new CancelCart( $store );
	$lines   = array(
		array( 'product_id' => 1, 'variation_id' => 11, 'quantity' => 2 ),
		array( 'product_id' => 2, 'variant_key' => 'blue', 'quantity' => 3 ),
	);
	$cart = $quote->handle( 'thread', 8, 0, $lines );
	$data = SalesQueries::cart_data( $cart );
	sale01_check( 80000 === $data['subtotal_cents'] && 'checkout' === $data['delivery_cost'] && 2 === count( $data['lines'] ), 'Quote totals' );
	sale01_error( static fn () => $quote->handle( 'thread', 8, 0, $lines ), 'conflict' );
	sale01_check( 2 === count( $store->current( 'thread' )->lines ), 'Retry must not append lines' );
	$catalog->price = 12000;
	$edited = $quote->handle( 'thread', 8, 1, $lines );
	sale01_check( 84000 === $edited->subtotal()->cents && 2 === $edited->version && 1 === $store->invalidations, 'Requote' );
	sale01_error( static fn () => $cancel->handle( 'thread', 8, 1 ), 'conflict' );
	$catalog->available = false;
	sale01_error( static fn () => $quote->handle( 'thread', 8, 2, $lines ), 'offer_unavailable' );
	$catalog->available = true;
	sale01_error( static fn () => $quote->handle( 'thread', 8, 2, array( array( 'product_id' => 1, 'variation_id' => 99, 'quantity' => 1 ) ) ), 'offer_unavailable' );
	sale01_error( static fn () => $quote->handle( 'thread', 8, 2, array( array( 'product_id' => 1, 'variation_id' => 11, 'quantity' => 5 ) ) ), 'offer_unavailable' );
	$cancelled = $cancel->handle( 'thread', 8, 2 );
	sale01_check( 3 === $cancelled->version && null === $store->current( 'thread' ) && 2 === $store->invalidations, 'Cancellation' );
	sale01_error( static fn () => $cancel->handle( 'thread', 8, 2 ), 'conflict' );
	$queries = new SalesQueries( $store, static fn ( string $term ): array => array(), static fn ( int $id ): array => array(
		'number' => (string) $id, 'state' => 'processing', 'payment' => 'paid', 'total_cents' => 100, 'shipping' => 'pending', 'private' => 'hidden',
	) );
	$page = $queries->orders( 'thread', 0, 20, static fn ( int $offset ): string => (string) $offset );
	sale01_check( 1 === count( $page['items'] ) && ! isset( $page['items'][0]['private'] ), 'Order projection' );
	$unsafe = new SalesQueries( $store, static fn () => array(), static fn () => array(
		'number' => '123', 'state' => 'processing', 'payment' => 'paid', 'total_cents' => 100, 'shipping' => array( 'address' => 'private' ),
	) );
	sale01_error( static fn () => $unsafe->orders( 'thread', 0, 20, static fn () => 'next' ), 'unavailable' );
	sale01_check( array() === $queries->orders( 'other', 0, 20, static fn ( int $offset ): string => (string) $offset )['items'], 'Order scope' );
}
echo "SALE01 OK local normal and adverse paths passed.\n";
