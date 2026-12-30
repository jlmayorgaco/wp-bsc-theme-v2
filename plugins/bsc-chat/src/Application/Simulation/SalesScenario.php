<?php
/**
 * Eventos comerciales sintéticos de la historia local.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

namespace BSC\Chat\Application\Simulation;

use BSC\Chat\Application\Sales\QuoteCart;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\CartStore;

/** Sin puertos de pago ni enlaces externos. Cada historia conserva su propio libro. */
final class SalesScenario {
	/** Ejecuta la cotización real con catálogo y almacén efímeros. */
	public static function quote( array $items ): int {
		$catalog = new class( $items ) implements Catalog {
			public function __construct( private array $items ) {}
			public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
				if ( null !== $variation_id || null !== $variant_key || ! isset( $this->items[ $product_id - 1 ] ) ) {
					return null;
				}
				$item = $this->items[ $product_id - 1 ];
				return new ProductOffer( $product_id, null, null, 'demo', true, new Money( $item['price'] * 100, 'COP' ), $item['name'], 'https://example.invalid/producto' );
			}
		};
		$store = new class() implements CartStore {
			private ?Cart $cart = null;
			public function current( string $thread_id ): ?Cart { return $this->cart; }
			public function replace( Cart $cart, int $thread_version, int $cart_version ): void { $this->cart = $cart; }
			public function cancel( string $thread_id, int $thread_version, int $cart_version ): Cart { throw new \LogicException( 'Cancelación no disponible.' ); }
			public function order_ids( string $thread_id, int $offset, int $limit ): array { return array(); }
		};
		$lines = array();
		foreach ( $items as $index => $item ) {
			$lines[] = array( 'product_id' => $index + 1, 'quantity' => $item['quantity'] );
		}
		$quote = new QuoteCart( $catalog, $store, static fn(): bool => true, static fn(): string => 'demo-cart' );
		return intdiv( $quote->handle( 'demo-thread', 0, 0, $lines )->subtotal()->cents, 100 );
	}

	public static function financial( array $state, string $action ): array {
		switch ( $action ) {
			case 'payment_duplicate':
				$state['effects'][] = 'Acuse duplicado ignorado. Se conserva un asiento y una confirmación.';
				break;
			case 'payment_late':
				$state['effects'][] = 'Acuse pendiente tardío ignorado por estado terminal.';
				break;
			case 'refund':
				if ( 'approved' !== $state['payment'] || 1 !== $state['ledger'] ) {
					throw new \InvalidArgumentException( 'No hay cobro aprobado para devolver.' );
				}
				$state['payment'] = 'refunded';
				$state['refunds'] = 1;
				$state['stage'] = 'refunded';
				$state['effects'][] = 'Devolución ficticia registrada una vez. Se conserva el asiento del cobro.';
				break;
		}
		return $state;
	}
}
