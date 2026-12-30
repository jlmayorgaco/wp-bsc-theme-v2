<?php
/**
 * Public sales queries.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\CartStore;
use BSC\Chat\Application\OperationRejected;
use Closure;

/** Project bounded, trusted catalog and authorized order reads. */
final readonly class SalesQueries {
	/**
	 * Initialize the service.
	 *
	 * @param CartStore $store Quote persistence.
	 * @param Closure   $search Catalog search returning public ProductOffer objects.
	 * @param Closure   $orders Order reader accepting only linked order IDs.
	 */
	public function __construct( private CartStore $store, private Closure $search, private Closure $orders ) {}

	/**
	 * Read a page of public offers.
	 *
	 * @param string  $query Search term.
	 * @param int     $offset Validated offset from a scoped cursor.
	 * @param int     $limit Maximum results.
	 * @param Closure $cursor Encode the next scoped offset.
	 * @return array<string,mixed>
	 * @throws OperationRejected When the operation cannot be completed.
	 */
	public function products( string $query, int $offset, int $limit, Closure $cursor ): array {
		if ( $offset < 0 || $offset > 1000 || $limit < 1 || $limit > 50 || strlen( $query ) > 512 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$offers = ( $this->search )( $query );
		$items  = array();
		foreach ( array_slice( $offers, $offset, $limit ) as $offer ) {
			if ( ! $offer instanceof ProductOffer ) {
				throw new OperationRejected( 'unavailable' );
			}
			$items[] = self::product_data( $offer );
		}
		$page = array( 'items' => $items );
		if ( $offset + $limit < count( $offers ) && $offset + $limit <= 1000 ) {
			$page['next_cursor'] = $cursor( $offset + $limit );
		}
		return $page;
	}

	/**
	 * Read the active quote.
	 *
	 * @param string $thread_id Authorized thread.
	 * @return array<string,mixed>
	 * @throws OperationRejected When the operation cannot be completed.
	 */
	public function cart( string $thread_id ): array {
		$cart = $this->store->current( $thread_id );
		if ( null === $cart ) {
			// SEC01: un hilo sin bolsa activa es una bolsa vacía (200), no un 404 que se confunda con falta de acceso.
			return self::empty_cart( $thread_id );
		}
		return self::cart_data( $cart );
	}

	/**
	 * Read a page of linked orders.
	 *
	 * @param string  $thread_id Authorized thread.
	 * @param int     $offset Validated page offset.
	 * @param int     $limit Maximum results.
	 * @param Closure $cursor Encode the next scoped offset.
	 * @return array<string,mixed>
	 * @throws OperationRejected When the operation cannot be completed.
	 */
	public function orders( string $thread_id, int $offset, int $limit, Closure $cursor ): array {
		if ( $limit < 1 || $limit > 50 || $offset < 0 || $offset > 1000 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$ids  = $this->store->order_ids( $thread_id, $offset, $limit + 1 );
		$page = array( 'items' => array() );
		foreach ( array_slice( $ids, 0, $limit ) as $id ) {
			$summary = ( $this->orders )( $id );
			if ( null === $summary ) {
				continue;
			}
			if ( ! is_array( $summary ) || ! self::valid_summary( $summary ) ) {
				throw new OperationRejected( 'unavailable' );
			}
			$page['items'][] = array_intersect_key(
				$summary,
				array_flip( array( 'number', 'state', 'payment', 'total_cents', 'shipping', 'verified_at' ) )
			);
		}
		if ( count( $ids ) > $limit && $offset + $limit <= 1000 ) {
			$page['next_cursor'] = $cursor( $offset + $limit );
		}
		return $page;
	}

	/**
	 * Reject nested private data and malformed payment or verification fields.
	 *
	 * @param array<array-key,mixed> $summary Projection supplied by the order reader.
	 */
	private static function valid_summary( array $summary ): bool {
		foreach ( array( 'number', 'state', 'shipping' ) as $field ) {
			if ( ! is_string( $summary[ $field ] ?? null ) || ! preg_match( '/^[^\x00-\x1f\x7f]{1,128}$/uD', $summary[ $field ] ) ) {
				return false;
			}
		}
		if ( ! in_array( $summary['payment'] ?? null, array( 'pending', 'paid', 'failed', 'review', 'refunded' ), true )
			|| ! is_int( $summary['total_cents'] ?? null ) || $summary['total_cents'] < 0 ) {
			return false;
		}
		if ( ! array_key_exists( 'verified_at', $summary ) ) {
			return true;
		}
		$verified = $summary['verified_at'];
		return is_string( $verified ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $verified );
	}

	/**
	 * Project a public offer.
	 *
	 * @param ProductOffer $offer Public offer.
	 * @return array<string,mixed>
	 */
	public static function product_data( ProductOffer $offer ): array {
		$data = array(
			'product_id' => $offer->product_id,
			'label'      => $offer->label,
			'unit_cents' => $offer->price->cents,
			'available'  => $offer->available,
			'url'        => $offer->url,
		);
		if ( null !== $offer->variation_id ) {
			$data['variation_id'] = $offer->variation_id;
		}
		if ( null !== $offer->variant_key ) {
			$data['variant_key'] = $offer->variant_key;
		}
		return $data;
	}

	/**
	 * Project the bag of a thread that has no active quote: version 0, no lines, no amount.
	 *
	 * @param string $thread_id Authorized thread.
	 * @return array<string,mixed>
	 */
	public static function empty_cart( string $thread_id ): array {
		return array(
			'id'             => '00000000-0000-0000-0000-000000000000',
			'thread_id'      => $thread_id,
			'version'        => 0,
			'status'         => 'draft',
			'lines'          => array(),
			'subtotal_cents' => 0,
			'currency'       => 'COP',
			'delivery_cost'  => 'checkout',
		);
	}

	/**
	 * Project a public quote.
	 *
	 * @param Cart   $cart Quote snapshot.
	 * @param string $status Public quote state.
	 * @return array<string,mixed>
	 */
	public static function cart_data( Cart $cart, string $status = 'quoted' ): array {
		$lines = array();
		foreach ( $cart->lines as $line ) {
			$lines[] = array(
				'product'     => self::product_data( $line->offer ),
				'quantity'    => $line->quantity,
				'total_cents' => $line->subtotal()->cents,
			);
		}
		return array(
			'id'             => $cart->id,
			'thread_id'      => $cart->thread_id,
			'version'        => $cart->version,
			'status'         => $status,
			'lines'          => $lines,
			'subtotal_cents' => $cart->subtotal()->cents,
			'currency'       => 'COP',
			'delivery_cost'  => 'checkout',
		);
	}
}
