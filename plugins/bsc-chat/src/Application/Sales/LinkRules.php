<?php
/**
 * Reglas de enlaces de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Sales\LinkContext;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use Closure;

/** Revalida permisos y ofertas sin reservar inventario. */
final readonly class LinkRules {
	/**
	 * Exige catálogo, disponibilidad y autorización vigentes.
	 *
	 * @param Catalog $catalog Catálogo actual.
	 * @param Clock   $clock Reloj UTC.
	 * @param Closure $stock Consulta de disponibilidad.
	 * @param Closure $allows Permiso y política de canal vigentes.
	 * @phpstan-param Closure(ProductOffer,int):bool $stock
	 * @phpstan-param Closure(int,LinkContext):bool $allows
	 */
	public function __construct( private Catalog $catalog, private Clock $clock, private Closure $stock, private Closure $allows, private ?Closure $automatic = null ) {}

	/**
	 * Revalida titular, precio, disponibilidad y versión.
	 *
	 * @param LinkContext $context Estado bloqueado.
	 * @param int         $actor Responsable autorizado.
	 * @param int         $version Versión del hilo.
	 * @param int         $cart_version Versión de cotización.
	 * @throws OperationRejected Si la oferta o el ámbito cambiaron.
	 */
	public function check( LinkContext $context, int $actor, int $version, int $cart_version ): void {
		$t = $context->thread;
		if ( $actor < 1 || ConversationState::Human !== $t->state || $t->owner_id !== $actor
			|| ! ( $this->allows )( $actor, $context ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		$this->validate_offer( $context, $version, $cart_version );
	}

	/** Revalidar el permiso automático bajo bloqueo al reservar la salida. */
	public function check_bot( LinkContext $context, int $version, int $cart_version ): void {
		$t = $context->thread;
		if ( ConversationState::Bot !== $t->state || null !== $t->owner_id || null !== $t->reason
			|| null === $this->automatic || true !== ( $this->automatic )( $context->identity->channel ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		$this->validate_offer( $context, $version, $cart_version );
	}

	private function validate_offer( LinkContext $context, int $version, int $cart_version ): void {
		$t = $context->thread;
		$c = $context->cart;
		if ( $t->version !== $version || $c->version !== $cart_version || $c->thread_id !== $t->id
			|| $context->identity->id !== $t->identity_id || $context->expires_at <= $this->clock->now() ) {
			throw new OperationRejected( 'conflict' );
		}
		foreach ( $c->lines as $line ) {
			$old = $line->offer;
			$new = $this->catalog->find( $old->product_id, $old->variation_id, $old->variant_key );
			if ( null === $new || ! $new->available || $new->product_id !== $old->product_id
				|| $new->variation_id !== $old->variation_id || $new->variant_key !== $old->variant_key
				|| $new->price->currency !== $old->price->currency || $new->price->cents !== $old->price->cents || ! ( $this->stock )( $new, $line->quantity ) ) {
				throw new OperationRejected( 'conflict' );
			}
		}
	}
}
