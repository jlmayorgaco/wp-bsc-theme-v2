<?php
/**
 * Cancel a quote.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Ports\CartStore;
use Closure;
use Throwable;

/** Cancel a quote and its associated work. */
final readonly class CancelCart {
	/**
	 * Initialize the cancellation service.
	 *
	 * @param CartStore    $store Quote persistence.
	 * @param Closure|null $release Libera lo que el presupuesto tuviera apartado (por ejemplo existencias del showroom). Recibe el id
	 *                              del presupuesto y devuelve true solo la primera vez que repone: la clave es el presupuesto, así que
	 *                              repetirla no repone otra vez. Opcional: sin ella la cancelación no toca existencias.
	 * @phpstan-param (Closure(string):bool)|null $release
	 */
	public function __construct( private CartStore $store, private ?Closure $release = null ) {}

	/**
	 * Execute the requested operation.
	 *
	 * @param string $thread_id Conversation.
	 * @param int    $version Expected thread revision.
	 * @param int    $cart_version Expected quote revision.
	 */
	public function handle( string $thread_id, int $version, int $cart_version ): Cart {
		// Cancelar dos veces no llega a la reposición: la segunda llamada falla por versión (`conflict`) antes de liberar nada.
		$cart = $this->store->cancel( $thread_id, $version, $cart_version );
		$this->release( $cart->id );
		return $cart;
	}

	/**
	 * Repone lo apartado por un presupuesto ya cancelado. Se puede repetir sin efecto: sirve para reintentar si el proceso se cortó
	 * entre la cancelación y la reposición, y para el barrido de vencimientos. Una falla no deshace la cancelación: la reserva
	 * también vence sola con su plazo.
	 *
	 * @param string $cart_id Presupuesto cancelado.
	 * @return bool True si esta llamada repuso; false si ya estaba repuesto, no hay reposición configurada o falló.
	 */
	public function release( string $cart_id ): bool {
		if ( null === $this->release ) {
			return false;
		}
		try {
			return true === ( $this->release )( $cart_id );
		} catch ( Throwable $error ) {
			return false;
		}
	}
}
