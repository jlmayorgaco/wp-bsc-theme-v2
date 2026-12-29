<?php
/**
 * Canje seguro de un enlace de compra en la tienda.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\RedeemableLink;
use BSC\Chat\Domain\Sales\Redemption;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\RedeemLinks;
use BSC\Chat\Ports\StoreCart;
use SensitiveParameter;
use Throwable;

/** Separa la revisión sin efectos de la aplicación única al carrito. */
final readonly class RedeemCart {
	public const MODE_MERGE = 'merge';
	public const MODE_KEEP  = 'keep';

	/**
	 * Reúne los puertos del canje.
	 *
	 * @param RedeemLinks $links Registro atómico de canje.
	 * @param StoreCart   $store Carrito de la sesión de tienda.
	 * @param Catalog     $catalog Precio y disponibilidad vigentes de WooCommerce.
	 * @param Clock       $clock Reloj UTC.
	 */
	public function __construct( private RedeemLinks $links, private StoreCart $store, private Catalog $catalog, private Clock $clock ) {}

	/**
	 * Muestra la oferta vigente. Es una lectura: no reclama, no escribe y no toca el carrito.
	 *
	 * @param string $token Secreto recibido en el enlace.
	 */
	public function preview( #[SensitiveParameter] string $token ): Redemption {
		$link = $this->links->find( $token );
		if ( null === $link ) {
			return new Redemption( Redemption::UNAVAILABLE );
		}
		$me = $this->session();
		if ( '' === $me ) {
			return new Redemption( Redemption::UNAVAILABLE );
		}
		if ( $this->applied_here( $link, $me ) ) {
			return new Redemption( Redemption::APPLIED );
		}
		if ( ! $this->usable( $link, $me ) ) {
			return new Redemption( Redemption::UNAVAILABLE );
		}
		return $this->review( $link );
	}

	/**
	 * Aplica el enlace una sola vez si la persona aceptó exactamente lo que se mostró.
	 *
	 * @param string $token Secreto recibido en el formulario.
	 * @param string $seen Huella de la revisión que la persona vio.
	 * @param string $mode MODE_MERGE o MODE_KEEP cuando el carrito ya tiene productos.
	 */
	public function apply( #[SensitiveParameter] string $token, string $seen, string $mode ): Redemption {
		$link = $this->links->find( $token );
		if ( null === $link ) {
			return new Redemption( Redemption::UNAVAILABLE );
		}
		$me = $this->session();
		// Sin clave de sesión de tienda no hay identidad que ligar: falla en cerrado.
		if ( '' === $me ) {
			return new Redemption( Redemption::UNAVAILABLE );
		}
		// Doble clic o segunda pestaña de la misma sesión: se devuelve el resultado, no se repite.
		if ( $this->applied_here( $link, $me ) ) {
			// Caída entre marcar el carrito y cerrar el registro: se cierra ahora, sin tocar el carrito.
			if ( 'claimed' === $link->state ) {
				$this->settle( $link, $me );
			}
			return new Redemption( Redemption::APPLIED );
		}
		if ( ! $this->usable( $link, $me ) ) {
			return new Redemption( Redemption::UNAVAILABLE );
		}
		$review = $this->review( $link );
		if ( Redemption::BLOCKED === $review->status ) {
			return $review;
		}
		// Si precio, stock o carrito cambiaron desde lo que vio, se pide aceptación nueva.
		if ( ! hash_equals( $review->fingerprint, $seen ) ) {
			return $review;
		}
		if ( array() !== $review->existing ) {
			if ( self::MODE_KEEP === $mode ) {
				return new Redemption( Redemption::KEPT, $review->lines, $review->existing, $review->fingerprint );
			}
			if ( self::MODE_MERGE !== $mode ) {
				return new Redemption( Redemption::CHOOSE, $review->lines, $review->existing, $review->fingerprint );
			}
		}
		// Última lectura de WooCommerce justo antes de reclamar, con la misma huella (precio incluido).
		// Si algo cambió desde lo aceptado, se devuelve la revisión nueva y el enlace no se consume.
		$final = $this->review( $link );
		if ( Redemption::BLOCKED === $final->status || ! hash_equals( $final->fingerprint, $review->fingerprint ) ) {
			return $final;
		}
		$offers = array();
		foreach ( $link->cart->lines as $line ) {
			$current = $this->current( $line->offer );
			if ( null === $current ) {
				return new Redemption( Redemption::FAILED );
			}
			$offers[] = array( $current, $line->quantity );
		}
		// La copia y el marcador previo se leen antes de reclamar: si fallan, no queda nada reclamado.
		try {
			$snapshot = $this->store->snapshot();
			$pending  = $this->store->pending( $link->id );
		} catch ( Throwable $error ) {
			return new Redemption( Redemption::FAILED );
		}
		$now   = $this->clock->now();
		$claim = $this->links->claim( $link->id, $me, $now );
		if ( RedeemLinks::LOST === $claim ) {
			return new Redemption( Redemption::UNAVAILABLE );
		}
		if ( RedeemLinks::SAME === $claim ) {
			// Otra petición de esta sesión está aplicando. No se duplica; la persona reintenta.
			return new Redemption( Redemption::BUSY );
		}
		// Un reclamo huérfano con marcador «en curso» parte de la copia que dejó, no del carrito a medias.
		$baseline = $pending ?? $snapshot;
		try {
			if ( null !== $pending ) {
				$this->store->restore( $pending );
			}
			$this->store->begin( $link->id, $baseline );
			foreach ( $offers as list( $offer, $quantity ) ) {
				$this->store->add( $offer, $quantity );
			}
			$this->store->mark_applied( $link->id );
		} catch ( Throwable $error ) {
			return $this->roll_back( $link->id, $me, $baseline );
		}
		// El carrito ya quedó aplicado y marcado: si cerrar el registro falla, el resultado sigue siendo aplicado
		// y la siguiente petición de esta sesión lo cierra sin sumar de nuevo.
		$this->settle( $link, $me );
		return new Redemption( Redemption::APPLIED, newly_applied: true );
	}

	/**
	 * Cierra el registro del enlace sin propagar fallos: el marcador de la sesión impide repetir.
	 *
	 * @param RedeemableLink $link Enlace.
	 * @param string         $me Huella de sesión.
	 */
	private function settle( RedeemableLink $link, string $me ): void {
		try {
			$this->links->complete( $link->id, $me, $this->clock->now() );
		} catch ( Throwable $error ) {
			return;
		}
	}

	/**
	 * Devuelve el carrito a su copia previa y libera el reclamo. Si la restauración falla, el reclamo
	 * queda como «claimed» con el marcador en curso: la misma sesión lo recupera tras 60 s sin sumar encima.
	 *
	 * @param string $link_id Enlace.
	 * @param string $me Huella de sesión.
	 * @param mixed  $baseline Copia previa a este canje.
	 */
	private function roll_back( string $link_id, string $me, mixed $baseline ): Redemption {
		try {
			$this->store->restore( $baseline );
			$this->links->release( $link_id, $me );
		} catch ( Throwable $error ) {
			// Carrito o reclamo sin restaurar: se conserva el reclamo para la recuperación explícita.
			return new Redemption( Redemption::FAILED );
		}
		return new Redemption( Redemption::FAILED );
	}

	/**
	 * Huella opaca de la sesión; nunca se guarda el identificador crudo. Cadena vacía si no hay sesión.
	 */
	private function session(): string {
		$key = $this->store->session_key();
		return '' === $key ? '' : hash( 'sha256', 'bsc-chat-session|' . $key );
	}

	/**
	 * Indica si esta misma sesión ya aplicó el enlace.
	 *
	 * @param RedeemableLink $link Enlace.
	 * @param string         $me Huella de sesión.
	 */
	private function applied_here( RedeemableLink $link, string $me ): bool {
		return in_array( $link->state, array( 'claimed', 'applied' ), true ) && $link->claimed_by === $me && $this->store->applied( $link->id );
	}

	/**
	 * Un enlace sirve si no venció y está sin canjear o es una recuperación de esta sesión.
	 *
	 * @param RedeemableLink $link Enlace.
	 * @param string         $me Huella de sesión.
	 */
	private function usable( RedeemableLink $link, string $me ): bool {
		if ( $link->expires_at <= $this->clock->now() ) {
			return false;
		}
		return 'shared' === $link->state || ( 'claimed' === $link->state && $link->claimed_by === $me );
	}

	/**
	 * Relee la oferta en WooCommerce y exige igualdad exacta de producto y variante.
	 *
	 * @param ProductOffer $quoted Oferta de la cotización.
	 */
	private function current( ProductOffer $quoted ): ?ProductOffer {
		$now = $this->catalog->find( $quoted->product_id, $quoted->variation_id, $quoted->variant_key );
		if ( null === $now || ! $now->available || $now->product_id !== $quoted->product_id || $now->variation_id !== $quoted->variation_id
			|| $now->variant_key !== $quoted->variant_key || $now->price->currency !== $quoted->price->currency ) {
			return null;
		}
		return $now;
	}

	/**
	 * Construye la revisión con precios y stock actuales y la huella de lo mostrado.
	 *
	 * @param RedeemableLink $link Enlace vigente.
	 */
	private function review( RedeemableLink $link ): Redemption {
		$existing = array();
		$held     = array();
		foreach ( $this->store->lines() as $row ) {
			$existing[]   = array(
				'label'    => $row['label'],
				'quantity' => $row['quantity'],
			);
			$key          = $row['product_id'] . ':' . ( $row['variation_id'] ?? '' ) . ':' . ( $row['variant_key'] ?? '' );
			$held[ $key ] = ( $held[ $key ] ?? 0 ) + $row['quantity'];
		}
		$lines   = array();
		$blocked = false;
		$parts   = array( $link->id );
		foreach ( $link->cart->lines as $line ) {
			$quoted  = $line->offer;
			$current = $this->current( $quoted );
			$key     = $quoted->product_id . ':' . ( $quoted->variation_id ?? '' ) . ':' . ( $quoted->variant_key ?? '' );
			// El stock se evalúa sobre lo que quedaría junto al carrito existente.
			$available = null !== $current && $this->store->can_buy( $current, $line->quantity + ( $held[ $key ] ?? 0 ) );
			$price     = null !== $current ? $current->price->cents : 0;
			$blocked   = $blocked || ! $available;
			$lines[]   = array(
				'label'         => $quoted->label,
				'quantity'      => $line->quantity,
				'quoted_cents'  => $quoted->price->cents,
				'current_cents' => $price,
				'available'     => $available,
				'changed'       => ! $available || $price !== $quoted->price->cents,
			);
			$parts[]   = implode( ',', array( $key, $line->quantity, $price, $available ? 1 : 0 ) );
		}
		foreach ( $held as $key => $quantity ) {
			$parts[] = 'held:' . $key . ',' . $quantity;
		}
		$fingerprint = hash( 'sha256', implode( '|', $parts ) );
		return new Redemption( $blocked ? Redemption::BLOCKED : Redemption::REVIEW, $lines, $existing, $fingerprint );
	}
}
