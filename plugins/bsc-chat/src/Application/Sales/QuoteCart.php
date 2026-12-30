<?php
/**
 * Create a current commercial quote.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\CartStore;
use Closure;

/** Replace all lines using current store offers. */
final readonly class QuoteCart {
	/**
	 * Initialize the service.
	 *
	 * @param Catalog   $catalog Current offers.
	 * @param CartStore $store Quote persistence.
	 * @param Closure   $can_fulfill Read-only stock check for an offer and quantity.
	 * @param Closure   $new_id Generates a server-side cart UUID.
	 * @phpstan-param Closure(ProductOffer,int):bool $can_fulfill
	 * @phpstan-param Closure():string $new_id
	 */
	public function __construct( private Catalog $catalog, private CartStore $store, private Closure $can_fulfill, private Closure $new_id ) {}

	/**
	 * Execute the requested operation.
	 *
	 * @param string                         $thread_id Conversation.
	 * @param int                            $version Thread revision.
	 * @param int                            $cart_version Previous quote revision or zero.
	 * @param list<array<string,int|string>> $lines Validated line input.
	 * @return Cart
	 * @throws OperationRejected For invalid, unavailable or conflicting offers.
	 */
	public function handle( string $thread_id, int $version, int $cart_version, array $lines ): Cart {
		if ( $cart_version < 0 || count( $lines ) < 1 || count( $lines ) > Cart::MAX_LINES ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$quoted = array();
		$seen   = array();
		foreach ( $lines as $line ) {
			$product   = $line['product_id'] ?? null;
			$variation = $line['variation_id'] ?? null;
			$key       = $line['variant_key'] ?? null;
			$quantity  = $line['quantity'] ?? null;
			if ( ! is_int( $product ) || $product < 1 || ( null !== $variation && ( ! is_int( $variation ) || $variation < 1 || null !== $key ) )
				|| ( null !== $key && ( ! is_string( $key ) || '' === trim( $key ) ) ) || ! is_int( $quantity ) || $quantity < 1 || $quantity > CartLine::MAX_QUANTITY ) {
				throw new OperationRejected( 'invalid_request' );
			}
			$identity = $product . ':' . ( $variation ?? 0 ) . ':' . ( $key ?? '' );
			if ( isset( $seen[ $identity ] ) ) {
				throw new OperationRejected( 'invalid_request' );
			}
			$seen[ $identity ] = true;
			$offer             = $this->catalog->find( $product, $variation, $key );
			if ( null === $offer || ! $offer->available || $offer->product_id !== $product || $offer->variation_id !== $variation || $offer->variant_key !== $key
				|| true !== ( $this->can_fulfill )( $offer, $quantity ) ) {
				throw new OperationRejected( 'offer_unavailable' );
			}
			$quoted[] = new CartLine( $offer, $quantity );
		}
		$previous = $this->store->current( $thread_id );
		$id       = null === $previous ? ( $this->new_id )() : $previous->id;
		$cart     = new Cart( $id, $thread_id, $cart_version + 1, $quoted );
		$this->store->replace( $cart, $version, $cart_version );
		return $cart;
	}
}
