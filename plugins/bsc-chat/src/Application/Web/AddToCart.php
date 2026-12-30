<?php
/**
 * Agregar un producto al carrito de la visitante del chat web, con su confirmación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Web;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\StoreCart;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Dos pasos: `offer()` muestra lo que se vendería y `add()` lo agrega solo si la visitante lo confirma.
 *
 * La oferta lleva una firma (`ticket`) que cubre la sesión de chat, el producto, la variante, la cantidad y el
 * precio mostrado. Así el servidor sabe que esa línea y ese precio se le enseñaron a esa sesión y que el
 * navegador no inventó la confirmación ni pudo moverla a otra sesión. La firma no es una autorización de
 * compra: solo evita que `add()` actúe sobre algo que nadie ofreció.
 *
 * Nada de lo que llega del navegador es de fiar. El producto, la variante, el precio y las existencias se leen
 * de WooCommerce en cada paso (`Catalog`); el carrito es siempre el de la sesión de tienda que el adaptador
 * `StoreCart` resuelve desde la petición, nunca uno elegido por un identificador del cuerpo. No hay pago,
 * checkout ni pedido aquí.
 *
 * Repetición. Cada oferta se agrega como mucho una vez: la marca en el propio carrito de la tienda sale de la
 * firma de la oferta, no de la clave del cliente, con el protocolo del canje de enlaces (copia previa, marcador
 * «en curso», agregado y marca). La misma oferta con cualquier clave devuelve `repeated` sin sumar. La clave
 * (UUID del cliente) también se marca: reutilizarla con otra oferta es un conflicto. Antes de tocar el carrito
 * se reclama la oferta de forma atómica (`$claim`): si otra petición ya la tiene, esta espera sin sumar. La
 * oferta se verifica antes de pedir nada a la tienda.
 *
 * Los rechazos son `OperationRejected` con un código público (`invalid_request`, `forbidden`, `offer_unavailable`,
 * `conflict`, `unavailable`). Un producto que no existe, está oculto, despublicado o agotado produce el mismo
 * `offer_unavailable`: no se revela cuál.
 */
final class AddToCart {
	/** Segundos que vale una oferta. */
	public const TICKET_TTL = 600;
	/** Unidades máximas por aceptación. */
	public const MAX_QUANTITY = 5;

	private const KEY = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';
	/** Sin controles ni marcado: la clave de variante solo viaja de vuelta al catálogo. */
	private const VARIANT   = '/^[^\p{C}<>]{1,128}$/uD';
	private const TICKET    = '/^([1-9][0-9]{0,11})\.([0-9a-f]{16})\.([0-9a-f]{64})$/D';
	private const SID       = '/^[0-9a-f]{32}$/D';
	private const MAX_ID    = 2147483647;
	private const MAX_PRICE = 100000000000;

	/**
	 * Reúne los puertos.
	 *
	 * @param StoreCart $cart Carrito de la sesión de tienda de la petición.
	 * @param Catalog   $catalog Oferta vigente (existencia, publicación, precio y stock).
	 * @param Clock     $clock Reloj UTC.
	 * @param Closure   $sign `fn(string $data): string` con la firma hexadecimal de 64 caracteres de un texto (HMAC con clave del módulo).
	 * @param Closure   $claim `fn(string $subject): bool`: reclama de forma atómica una oferta. Falso si otra petición ya la tiene.
	 * @phpstan-param Closure(string):string $sign
	 * @phpstan-param Closure(string):bool $claim
	 */
	public function __construct(
		private readonly StoreCart $cart,
		private readonly Catalog $catalog,
		private readonly Clock $clock,
		private readonly Closure $sign,
		private readonly Closure $claim
	) {}

	/**
	 * Lee la oferta vigente de una línea y la firma. No escribe nada.
	 *
	 * @param string $sid Sesión de chat, ya verificada por quien llama.
	 * @param mixed  $product_id Producto, del navegador.
	 * @param mixed  $variation_id Variación de WooCommerce o null.
	 * @param mixed  $variant_key Clave de variante de BSC o null.
	 * @param mixed  $quantity Cantidad o null para una unidad.
	 * @return array{product_id:int,variation_id:?int,variant_key:?string,quantity:int,label:string,price_cents:int,currency:string,ticket:string,expires_in:int}
	 * @throws OperationRejected Con `invalid_request` u `offer_unavailable`.
	 */
	public function offer( string $sid, mixed $product_id, mixed $variation_id, mixed $variant_key, mixed $quantity ): array {
		$line = $this->line( $sid, $product_id, $variation_id, $variant_key, $quantity ?? 1 );
		return $this->quote( $sid, $line );
	}

	/**
	 * Agrega una línea confirmada.
	 *
	 * @param string $sid Sesión de chat, ya verificada por quien llama.
	 * @param mixed  $key Clave de idempotencia (UUID) del clic.
	 * @param mixed  $confirmed Debe ser exactamente `true`.
	 * @param mixed  $ticket Oferta firmada que se mostró.
	 * @param mixed  $product_id Producto.
	 * @param mixed  $variation_id Variación o null.
	 * @param mixed  $variant_key Variante de BSC o null.
	 * @param mixed  $quantity Cantidad o null para una unidad.
	 * @param mixed  $seen_cents Precio unitario que la visitante vio, en unidades menores.
	 * @return array{status:string,units:int,lines:int,offer?:array<string,mixed>} `added`, `repeated` o `price_changed` (con la oferta nueva).
	 * @throws OperationRejected Con `invalid_request`, `forbidden`, `offer_unavailable`, `conflict` o `unavailable`.
	 */
	public function add( string $sid, mixed $key, mixed $confirmed, mixed $ticket, mixed $product_id, mixed $variation_id, mixed $variant_key, mixed $quantity, mixed $seen_cents ): array {
		if ( true !== $confirmed || ! is_string( $key ) || 1 !== preg_match( self::KEY, $key ) || ! is_string( $ticket )
			|| ! is_int( $seen_cents ) || $seen_cents < 1 || $seen_cents > self::MAX_PRICE ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$line = $this->line( $sid, $product_id, $variation_id, $variant_key, $quantity ?? 1 );
		$key  = strtolower( $key );
		// Primero se prueba que la oferta es auténtica; hasta entonces no se toca la tienda.
		list( $expires, $mac ) = $this->verify( $sid, $ticket, $line, $seen_cents );
		// La marca es de la oferta, no de la clave del cliente: una oferta agrega como mucho una vez.
		$mark = 'web:' . substr( hash( 'sha256', $sid . '|' . $mac ), 0, 40 );
		$used = 'webk:' . substr( hash( 'sha256', $sid . '|' . $key ), 0, 40 );
		try {
			// Repetir la misma oferta (con cualquier clave) devuelve lo ya aplicado, aunque haya vencido.
			if ( $this->cart->applied( $mark ) ) {
				return array( 'status' => 'repeated' ) + $this->summary();
			}
			// La clave es de una sola oferta: reutilizarla con otra línea es un conflicto.
			if ( $this->cart->applied( $used ) ) {
				throw new OperationRejected( 'conflict' );
			}
		} catch ( OperationRejected $error ) {
			throw $error;
		} catch ( Throwable $error ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( $expires <= (int) $this->clock->now()->format( 'U' ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		try {
			// Sin sesión de tienda no hay carrito de nadie: falla cerrado. Pedirla también fija su cookie para una invitada.
			if ( '' === $this->cart->session_key() ) {
				throw new OperationRejected( 'unavailable' );
			}
		} catch ( OperationRejected $error ) {
			throw $error;
		} catch ( Throwable $error ) {
			throw new OperationRejected( 'unavailable' );
		}
		$offer = $this->current( $line );
		if ( $offer->price->cents !== $seen_cents ) {
			return array( 'status' => 'price_changed' ) + $this->summary() + array( 'offer' => $this->quote( $sid, $line ) );
		}
		try {
			$held = $this->held( $offer );
			if ( ! $this->cart->can_buy( $offer, $held + $line['quantity'] ) ) {
				throw new OperationRejected( 'offer_unavailable' );
			}
			if ( true !== ( $this->claim )( $sid . '|' . $mac ) ) {
				// Otra petición con esta clave está agregando: quien reintenta verá `repeated`.
				throw new OperationRejected( 'conflict' );
			}
			$snapshot = $this->cart->snapshot();
			$pending  = $this->cart->pending( $mark );
			$baseline = $pending ?? $snapshot;
		} catch ( OperationRejected $error ) {
			throw $error;
		} catch ( Throwable $error ) {
			throw new OperationRejected( 'unavailable' );
		}
		try {
			if ( null !== $pending ) {
				// Un intento anterior cayó a medias: se parte de su copia, no del carrito a medias.
				$this->cart->restore( $pending );
			}
			$this->cart->begin( $mark, $baseline );
			$this->cart->add( $offer, $line['quantity'] );
			$this->cart->mark_applied( $used );
			$this->cart->mark_applied( $mark );
		} catch ( Throwable $error ) {
			try {
				$this->cart->restore( $baseline );
			} catch ( Throwable $inner ) {
				// Si no se puede restaurar, el marcador «en curso» deja la copia para la recuperación.
				throw new OperationRejected( 'unavailable' );
			}
			throw new OperationRejected( 'unavailable' );
		}
		return array( 'status' => 'added' ) + $this->summary();
	}

	/**
	 * Valida la forma de una línea del navegador.
	 *
	 * @param string $sid Sesión.
	 * @param mixed  $product_id Producto.
	 * @param mixed  $variation_id Variación.
	 * @param mixed  $variant_key Variante.
	 * @param mixed  $quantity Cantidad.
	 * @return array{product_id:int,variation_id:?int,variant_key:?string,quantity:int}
	 * @throws OperationRejected Con `invalid_request`.
	 */
	private function line( string $sid, mixed $product_id, mixed $variation_id, mixed $variant_key, mixed $quantity ): array {
		if ( 1 !== preg_match( self::SID, $sid ) || ! $this->id( $product_id ) || ( null !== $variation_id && ! $this->id( $variation_id ) )
			|| ( null !== $variant_key && ( ! is_string( $variant_key ) || 1 !== preg_match( self::VARIANT, $variant_key ) ) )
			|| ! is_int( $quantity ) || $quantity < 1 || $quantity > self::MAX_QUANTITY ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return array(
			'product_id'   => $product_id,
			'variation_id' => $variation_id,
			'variant_key'  => $variant_key,
			'quantity'     => $quantity,
		);
	}

	/**
	 * Un identificador entero positivo de verdad, no un texto ni un decimal.
	 *
	 * @param mixed $value Valor del navegador.
	 * @phpstan-assert-if-true int $value
	 */
	private function id( mixed $value ): bool {
		return is_int( $value ) && $value >= 1 && $value <= self::MAX_ID;
	}

	/**
	 * Lee la oferta vigente de WooCommerce y exige que sea exactamente la pedida.
	 *
	 * @param array{product_id:int,variation_id:?int,variant_key:?string,quantity:int} $line Línea validada.
	 * @throws OperationRejected Con `offer_unavailable`.
	 */
	private function current( array $line ): ProductOffer {
		try {
			$offer = $this->catalog->find( $line['product_id'], $line['variation_id'], $line['variant_key'] );
		} catch ( InvalidArgumentException $error ) {
			throw new OperationRejected( 'invalid_request' );
		} catch ( Throwable $error ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( null === $offer || ! $offer->available || $offer->product_id !== $line['product_id'] || $offer->variation_id !== $line['variation_id']
			|| $offer->variant_key !== $line['variant_key'] || ( $offer->requires_variation && null === $offer->variation_id ) ) {
			throw new OperationRejected( 'offer_unavailable' );
		}
		return $offer;
	}

	/**
	 * Oferta firmada de una línea, con las existencias que quedarían junto al carrito actual.
	 *
	 * @param string                                                                   $sid Sesión.
	 * @param array{product_id:int,variation_id:?int,variant_key:?string,quantity:int} $line Línea validada.
	 * @return array{product_id:int,variation_id:?int,variant_key:?string,quantity:int,label:string,price_cents:int,currency:string,ticket:string,expires_in:int}
	 * @throws OperationRejected Con `offer_unavailable` o `unavailable`.
	 */
	private function quote( string $sid, array $line ): array {
		$offer = $this->current( $line );
		try {
			$fits = $this->cart->can_buy( $offer, $this->held( $offer ) + $line['quantity'] );
		} catch ( Throwable $error ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( ! $fits ) {
			throw new OperationRejected( 'offer_unavailable' );
		}
		$expires = (int) $this->clock->now()->format( 'U' ) + self::TICKET_TTL;
		// El azar hace única cada oferta: dos ofertas de la misma línea en el mismo segundo no comparten marca.
		$nonce = bin2hex( random_bytes( 8 ) );
		return array(
			'product_id'   => $offer->product_id,
			'variation_id' => $offer->variation_id,
			'variant_key'  => $offer->variant_key,
			'quantity'     => $line['quantity'],
			'label'        => $offer->label,
			'price_cents'  => $offer->price->cents,
			'currency'     => $offer->price->currency,
			'ticket'       => $expires . '.' . $nonce . '.' . $this->mac( $sid, $expires . '.' . $nonce, $line, $offer->price->cents ),
			'expires_in'   => self::TICKET_TTL,
		);
	}

	/**
	 * Comprueba que la oferta firmada es de esta sesión, de esta línea y del precio visto. No mira el vencimiento:
	 * lo hace quien llama, porque repetir una oferta ya aplicada es válido aunque haya vencido.
	 *
	 * @param string                                                                   $sid Sesión.
	 * @param string                                                                   $ticket Oferta presentada.
	 * @param array{product_id:int,variation_id:?int,variant_key:?string,quantity:int} $line Línea.
	 * @param int                                                                      $seen_cents Precio visto.
	 * @return array{0:int,1:string} Caducidad y firma.
	 * @throws OperationRejected Con `forbidden`.
	 */
	private function verify( string $sid, string $ticket, array $line, int $seen_cents ): array {
		if ( strlen( $ticket ) > 100 || 1 !== preg_match( self::TICKET, $ticket, $part ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		$expires = (int) $part[1];
		if ( ! hash_equals( $this->mac( $sid, $part[1] . '.' . $part[2], $line, $seen_cents ), $part[3] ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		return array( $expires, $part[3] );
	}

	/**
	 * Firma de una oferta.
	 *
	 * @param string                                                                   $sid Sesión.
	 * @param string                                                                   $expires Caducidad y azar de la oferta (`exp.azar`).
	 * @param array{product_id:int,variation_id:?int,variant_key:?string,quantity:int} $line Línea.
	 * @param int                                                                      $cents Precio unitario.
	 */
	private function mac( string $sid, string $expires, array $line, int $cents ): string {
		return ( $this->sign )( 'web_cart_offer|' . $sid . '|' . $expires . '|' . $this->canonical( $line, $cents ) );
	}

	/**
	 * Forma canónica de una línea y su precio.
	 *
	 * @param array{product_id:int,variation_id:?int,variant_key:?string,quantity:int} $line Línea.
	 * @param int                                                                      $cents Precio unitario.
	 */
	private function canonical( array $line, int $cents ): string {
		// La clave de variante va al final: puede contener cualquier carácter y así la unión no es ambigua.
		return implode( '|', array( $line['product_id'], $line['variation_id'] ?? 0, $line['quantity'], $cents, $line['variant_key'] ?? '' ) );
	}

	/**
	 * Unidades de esa misma línea que ya hay en el carrito.
	 *
	 * @param ProductOffer $offer Oferta vigente.
	 */
	private function held( ProductOffer $offer ): int {
		$held = 0;
		foreach ( $this->cart->lines() as $row ) {
			if ( $row['product_id'] === $offer->product_id && $row['variation_id'] === $offer->variation_id && $row['variant_key'] === $offer->variant_key ) {
				$held += $row['quantity'];
			}
		}
		return $held;
	}

	/**
	 * Resumen del carrito para la respuesta: unidades y líneas, sin precios ni nombres.
	 *
	 * @return array{units:int,lines:int}
	 * @throws OperationRejected Con `unavailable`.
	 */
	private function summary(): array {
		try {
			$rows = $this->cart->lines();
		} catch ( Throwable $error ) {
			throw new OperationRejected( 'unavailable' );
		}
		return array(
			'units' => array_sum( array_column( $rows, 'quantity' ) ),
			'lines' => count( $rows ),
		);
	}
}
