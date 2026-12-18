<?php
/**
 * Preparación de un combo sin reservar inventario.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Actions;

use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\ProductOffer;
use Closure;

/** Revalida cada oferta antes de preparar el carrito aceptado. */
final readonly class BuildBundle {
	/**
	 * Recibe el lector de ofertas vigentes del servidor.
	 *
	 * @param Closure $candidates Fuente de ofertas autorizadas.
	 * @param Closure $can_fulfill Verifica unidades disponibles sin reservarlas.
	 * @param Closure $new_id Genera el UUID del carrito en el servidor.
	 * @phpstan-param Closure(ProductOffer,int):bool $can_fulfill
	 * @phpstan-param Closure():string $new_id
	 */
	public function __construct( private Closure $candidates, private Closure $can_fulfill, private Closure $new_id ) {}

	/**
	 * Calcula una propuesta o prepara un carrito tras aceptación explícita.
	 *
	 * @param string         $need Necesidad comercial.
	 * @param array<int,int> $quantities IDs autorizados y cantidades.
	 * @param int[]          $owned Productos ya adquiridos.
	 * @param int            $budget Tope en unidades menores COP.
	 * @param string         $thread Conversación verificada.
	 * @param string|null    $accepted_key Huella de la propuesta aceptada, o null.
	 * @return array{lines:list<CartLine>, subtotal:int, key:string, cart:?Cart}|null
	 */
	public function handle( string $need, array $quantities, array $owned, int $budget, string $thread, ?string $accepted_key ): ?array {
		if ( '' === trim( $need ) || '' === trim( $thread ) || $budget < 1 || ! $quantities || count( $quantities ) > Cart::MAX_LINES
			|| preg_match( '/diagn[oó]st|tratam|cura|embaraz|alerg|dermatit|garantiz|promesa/iu', $need ) ) {
			return null;
		}
		$allowed = ( $this->candidates )( $need );
		$lines   = array();
		$total   = 0;
		foreach ( $quantities as $id => $quantity ) {
			if ( ! is_int( $id ) || ! isset( $allowed[ $id ] ) || in_array( $id, $owned, true )
				|| ! is_int( $quantity ) || $quantity < 1 || $quantity > CartLine::MAX_QUANTITY ) {
				return null;
			}
			$offer = $allowed[ $id ];
			if ( ! $offer->available || $offer->product_id !== $id || null !== $offer->variation_id || null !== $offer->variant_key
				|| $offer->price->cents > intdiv( $budget - $total, $quantity ) || ! ( $this->can_fulfill )( $offer, $quantity ) ) {
				return null;
			}
			$line    = new CartLine( $offer, $quantity );
			$total  += $line->subtotal()->cents;
			$lines[] = $line;
		}
		$parts = array( hash( 'sha256', $thread ), (string) $budget );
		foreach ( $lines as $line ) {
			$parts[] = implode( ':', array( $line->offer->product_id, $line->quantity, $line->offer->price->cents, $line->offer->price->currency ) );
		}
		$key = hash( 'sha256', implode( '|', $parts ) );
		return array(
			'lines'    => $lines,
			'subtotal' => $total,
			'key'      => $key,
			'cart'     => null !== $accepted_key && hash_equals( $key, $accepted_key ) ? new Cart( ( $this->new_id )(), $thread, 1, $lines ) : null,
		);
	}
}
