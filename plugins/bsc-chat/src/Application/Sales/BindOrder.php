<?php
/**
 * Vincula el checkout clásico con el carrito del chat que la clienta ya aplicó.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Los motivos son constantes internas fijas y nunca se imprimen en HTML.

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Sales\OrderLink;
use BSC\Chat\Ports\CheckoutData;
use BSC\Chat\Ports\OrderStore;
use BSC\Chat\Ports\StoreCart;
use Closure;
use Throwable;

/**
 * Una operación por hook de la secuencia del checkout clásico (ARQUITECTURA §5): validar, marcar, enlazar, suspender
 * y liberar. No toca inventario, precios, envío ni cobro: eso sigue siendo de WooCommerce y de `BSC_Order_Stock`.
 *
 * Reglas de seguridad:
 * - Sin enlace aplicado por esta sesión, o con el módulo apagado, o fuera del checkout clásico, no hace nada.
 * - Una lectura que falla deja pasar el checkout ordinario. Una decisión de negocio (versión, sesión, intento) lo bloquea.
 * - Cada intento tiene su propio identificador: solo el dueño confirma o libera.
 */
final readonly class BindOrder {
	public const NONE     = 'none';
	public const READY    = 'ready';
	public const CONFLICT = 'conflict';
	public const BUSY     = 'busy';
	public const FOREIGN  = 'foreign';
	public const BOUND    = 'bound';
	public const PAYING   = 'paying';
	public const CHANGED  = 'quote_changed';
	/** La tarifa de envío cambió desde la última vista: se muestra el total nuevo y se pide confirmar de nuevo. */
	public const REVIEW = 'shipping_review';
	/** La tarifa cambió con un pedido ya creado y pendiente de pago: no se reutiliza sin revisión de una persona. */
	public const HOLD = 'shipping_hold';

	/**
	 * Reúne los puertos y las dos barreras de configuración.
	 *
	 * @param OrderStore $orders Intentos, vínculos y marcas.
	 * @param StoreCart  $cart Carrito y sesión de la tienda.
	 * @param Closure    $enabled Interruptor del módulo. Apagado por defecto, se lee en cada llamada.
	 * @param Closure    $classic Verdadero solo en una petición del checkout clásico; falso en Blocks y Store API.
	 * @param Closure    $uuid Generador de identificadores.
	 * @param Closure|null $held Aviso al equipo cuando un pedido queda en revisión de envío: `fn(string $thread, int $order): void`. Sin direcciones ni montos.
	 */
	public function __construct(
		private OrderStore $orders,
		private StoreCart $cart,
		private Closure $enabled,
		private Closure $classic,
		private Closure $uuid,
		private ?Closure $held = null
	) {}

	/**
	 * Indica si el resultado de validate() debe detener el pago.
	 *
	 * @param string $outcome Resultado de validate().
	 */
	public static function blocked( string $outcome ): bool {
		return ! in_array( $outcome, array( self::NONE, self::READY ), true );
	}

	/**
	 * Después de la validación de WooCommerce y antes de crear el pedido. Solo lecturas.
	 *
	 * @param int $awaiting Pedido pendiente de pago que WooCommerce va a reutilizar, o cero.
	 * @return string NONE, READY o el motivo del bloqueo.
	 */
	public function validate( int $awaiting = 0 ): string {
		$me = $this->session();
		if ( '' === $me ) {
			return self::NONE;
		}
		try {
			$link = $this->resolve( $me, $awaiting );
			// Sin las líneas cotizadas en el carrito de la tienda la compra es ordinaria: nunca se bloquea.
			if ( null === $link || ! $link->is_covered_by( $this->cart->lines() ) ) {
				return self::NONE;
			}
			if ( ! hash_equals( $link->session, $me ) ) {
				return self::FOREIGN;
			}
			$status = $this->orders->status( $link );
			if ( OrderStore::STALE === $status ) {
				return self::CONFLICT;
			}
			$reuse = OrderStore::READY !== $status;
			if ( OrderStore::BOUND === $status ) {
				// Mismo criterio que stamp(): solo el pedido pendiente de la sesión puede reutilizarse o reemplazarse.
				// Solo el pedido pendiente de la sesión, y solo si aún admite pago, se reutiliza o se reemplaza.
				$bound = $this->orders->bound_order( $link );
				if ( null === $bound || $awaiting < 1 || $bound !== $awaiting || ! $this->orders->payable( $bound ) ) {
					return self::BOUND;
				}
			} elseif ( OrderStore::READY !== $status ) {
				// Intento en curso: solo se admite reanudar el mismo pedido pendiente que dejó marcas.
				$marked = $this->orders->marked_order( $link );
				if ( null === $marked || $awaiting < 1 || $marked !== $awaiting ) {
					return self::BUSY;
				}
			}
			$shipping = $this->shipping( $me, $reuse, $link, $awaiting );
			if ( self::NONE !== $shipping ) {
				return $shipping;
			}
		} catch ( Throwable $error ) {
			return self::NONE;
		}
		return self::READY;
	}

	/**
	 * Envío antes del pago: si la tarifa cambió desde la última vez, el total que la clienta aceptó ya no vale.
	 * Con pedido nuevo se avisa una vez y se recuerda la tarifa nueva (el reintento, ya con el total a la vista, pasa).
	 * Con un pedido pendiente de pago por reutilizar, el cambio exige revisión: no se recuerda, no se reutiliza solo.
	 * Cambiar de dirección sin cambiar la tarifa no altera nada. Solo se comparan centavos y una huella del destino.
	 *
	 * @param string $me Huella de la sesión.
	 * @param bool   $reuse Verdadero si ya existe un pedido o un intento vinculado.
	 * @param OrderLink $link Intención viva.
	 * @param int    $awaiting Pedido pendiente de pago por reutilizar, o cero.
	 * @return string NONE si no hay objeción, REVIEW o HOLD.
	 */
	private function shipping( string $me, bool $reuse, OrderLink $link, int $awaiting ): string {
		if ( ! $this->cart instanceof CheckoutData ) {
			return self::NONE;
		}
		$now = $this->cart->shipping();
		if ( null === $now ) {
			return self::NONE;
		}
		$seen = $this->cart->seen( $me );
		if ( null === $seen || $seen['cents'] === $now['cents'] ) {
			if ( null === $seen || $seen['place'] !== $now['place'] ) {
				$this->cart->remember( $me, $now['cents'], $now['place'] );
			}
			return self::NONE;
		}
		if ( $reuse ) {
			// Una persona autorizada puede liberar esta tarifa exacta; mientras tanto el pedido se marca y se avisa al equipo.
			if ( $awaiting > 0 && $this->cart->released( $awaiting, $now['cents'] ) ) {
				$this->cart->remember( $me, $now['cents'], $now['place'] );
				return self::NONE;
			}
			$this->raise( $link->thread_id, $awaiting, $now['cents'] );
			return self::HOLD;
		}
		$this->cart->remember( $me, $now['cents'], $now['place'] );
		return self::REVIEW;
	}

	/**
	 * Al crear el pedido, antes de guardarlo. Reserva el intento y graba las marcas privadas.
	 *
	 * @param object $order Pedido de WooCommerce sin guardar, o el pendiente de pago que se reutiliza.
	 * @param int    $order_id Identificador del pedido; cero si aún no se guarda.
	 * @param int    $awaiting Pedido pendiente de pago de la sesión, o cero.
	 * @throws OperationRejected Con el motivo si no se puede vincular.
	 * @throws Throwable Si falla la escritura del intento: el estado es desconocido y no se avanza.
	 */
	public function stamp( object $order, int $order_id, int $awaiting = 0 ): void {
		$me = $this->session();
		if ( '' === $me ) {
			return;
		}
		// Una lectura que falla deja la compra ordinaria: el chat nunca frena un checkout por no poder leer.
		try {
			$link = $this->resolve( $me, $awaiting );
			if ( null === $link || ! $link->is_covered_by( $this->cart->lines() ) ) {
				return;
			}
			if ( ! hash_equals( $link->session, $me ) ) {
				throw new OperationRejected( self::FOREIGN );
			}
			// El mismo pedido repetido reutiliza su intento: marcar dos veces es la misma acción.
			$prior   = $this->orders->marks( $order, $me );
			$attempt = null !== $prior && '' !== $prior->attempt && $prior->same_checkout( $link ) ? $prior->attempt : ( $this->uuid )();
			$link    = $link->attempt( $attempt );
			$bound   = $this->orders->bound_order( $link );
		} catch ( OperationRejected $rejected ) {
			throw $rejected;
		} catch ( Throwable $error ) {
			return;
		}
		if ( null !== $bound ) {
			if ( $bound === $order_id ) {
				$this->orders->stamp( $order, $link );
				return;
			}
			if ( $awaiting < 1 || $bound !== $awaiting || ! $this->safe_payable( $bound ) ) {
				throw new OperationRejected( self::BOUND );
			}
			// Un pedido pendiente de pago nunca se reemplaza ni se cancela: un PSE, un Nequi o el widget abierto no dejan
			// señal en el sitio y cancelarlo podría acabar en doble cobro. Se espera a que el pedido deje de admitir pago.
			throw new OperationRejected( self::PAYING );
		}
		$this->orders->stamp( $order, $link );
		try {
			$result = $this->orders->reserve( $link );
		} catch ( Throwable $error ) {
			$this->orders->unstamp( $order );
			throw $error;
		}
		if ( OrderStore::WON === $result || OrderStore::SAME === $result ) {
			return;
		}
		$this->orders->unstamp( $order );
		throw new OperationRejected( OrderStore::STALE === $result ? self::CONFLICT : self::BUSY );
	}

	/**
	 * Tras guardar el pedido y reservar el inventario (`BSC_Order_Stock`, prioridad 20). Confirma la relación.
	 *
	 * @param object $order Pedido guardado.
	 * @param int    $order_id Identificador del pedido.
	 * @return string `none` si no hay marcas, `bound` si se vinculó ahora, `same` si ya estaba vinculado.
	 * @throws OperationRejected Si el intento ya no es el vigente: el checkout falla y libera el inventario.
	 */
	public function link( object $order, int $order_id ): string {
		$me = $this->session();
		if ( '' === $me ) {
			return 'none';
		}
		$marks = $this->orders->marks( $order, $me );
		if ( null === $marks || '' === $marks->attempt ) {
			return 'none';
		}
		$result = $this->orders->bind( $marks, $order_id, ( $this->uuid )() );
		if ( OrderStore::BOUND === $result || OrderStore::SAME === $result ) {
			return $result;
		}
		throw new OperationRejected( self::CONFLICT );
	}

	/**
	 * Cuando el pedido está creado y el cobro sigue pendiente: suspende los recordatorios del carrito.
	 *
	 * @param object $order Pedido.
	 * @param int    $order_id Identificador del pedido.
	 * @return bool Verdadero si había vínculo y se suspendieron.
	 */
	public function pending( object $order, int $order_id ): bool {
		$me = $this->session();
		if ( '' === $me ) {
			return false;
		}
		$marks = $this->orders->marks( $order, $me );
		if ( null === $marks || '' === $marks->attempt || $order_id !== $this->orders->bound_order( $marks ) ) {
			return false;
		}
		$this->orders->pending( $marks );
		return true;
	}

	/**
	 * Cuando el checkout lanza una excepción: libera solo el intento de este pedido. No toca inventario ni nunca falla.
	 *
	 * @param object $order Pedido del intento fallido.
	 * @return bool Verdadero si se intentó liberar.
	 */
	public function release( object $order ): bool {
		try {
			$me = $this->session();
			if ( '' === $me ) {
				return false;
			}
			$marks = $this->orders->marks( $order, $me );
			if ( null === $marks || '' === $marks->attempt ) {
				return false;
			}
			$this->orders->release( $marks );
		} catch ( Throwable $error ) {
			// Sin liberar, el intento vence solo y el checkout no se complica con un segundo error.
			return false;
		}
		return true;
	}

	/**
	 * Cuando el pedido pasa a cancelado o fallido: deshace el vínculo para que la cotización vuelva a servir.
	 * No usa la sesión (lo dispara el sitio o un administrador), solo el interruptor del módulo.
	 *
	 * @param object $order Pedido.
	 * @param int    $order_id Identificador del pedido.
	 * @return bool Verdadero si se deshizo un vínculo.
	 */
	public function closed( object $order, int $order_id ): bool {
		try {
			if ( ! ( $this->enabled )() ) {
				return false;
			}
			$marks = $this->orders->marks( $order, str_repeat( '0', 64 ) );
			return null !== $marks && $this->orders->undo( $marks, $order_id );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Devuelve a cotizado los carritos con un intento vencido y sin pedido. `Module` lo cuelga de `periodic()`.
	 *
	 * @return int Carritos recuperados.
	 */
	public function recover_stale(): int {
		try {
			return ( $this->enabled )() ? $this->orders->recover_stale() : 0;
		} catch ( Throwable $error ) {
			return 0;
		}
	}

	/**
	 * Constancia y aviso de una revisión de envío. Nunca falla ni lleva direcciones ni montos al aviso.
	 *
	 * @param string $thread Hilo.
	 * @param int    $order_id Pedido pendiente de pago.
	 * @param int    $cents Tarifa en centavos, solo para el pedido.
	 */
	private function raise( string $thread, int $order_id, int $cents ): void {
		try {
			if ( $this->cart instanceof CheckoutData && $order_id > 0 ) {
				$this->cart->hold( $order_id, $cents );
			}
			if ( null !== $this->held ) {
				( $this->held )( $thread, $order_id );
			}
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * ¿Esta sesión de tienda viene de un enlace del chat y aún cubre lo cotizado? Decide si se ofrece el perfil opcional.
	 * Solo lecturas; cualquier fallo responde que no.
	 */
	public function linked_session(): bool {
		$me = $this->session();
		if ( '' === $me ) {
			return false;
		}
		try {
			$link = $this->resolve( $me, 0 );
			return null !== $link && $link->is_covered_by( $this->cart->lines() );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Un pedido pendiente que no se puede consultar no se reemplaza.
	 *
	 * @param int $order_id Pedido vinculado.
	 */
	private function safe_payable( int $order_id ): bool {
		try {
			return $this->orders->payable( $order_id );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Intención viva: el enlace aplicado por la sesión o, si ya se consumió, el pedido pendiente vinculado.
	 *
	 * @param string $me Huella de sesión.
	 * @param int    $awaiting Pedido pendiente de pago de la sesión.
	 */
	private function resolve( string $me, int $awaiting ): ?OrderLink {
		return $this->orders->intent( $me ) ?? ( $awaiting > 0 ? $this->orders->pending_intent( $awaiting, $me ) : null );
	}

	/**
	 * Huella de la sesión de tienda, como la de `RedeemCart`. Vacía si el módulo está apagado, no es el checkout
	 * clásico o no hay sesión: en esos casos nada de este caso de uso actúa.
	 */
	private function session(): string {
		try {
			if ( ! ( $this->enabled )() || ! ( $this->classic )() ) {
				return '';
			}
			$key = $this->cart->session_key();
		} catch ( Throwable $error ) {
			return '';
		}
		return '' === $key ? '' : hash( 'sha256', 'bsc-chat-session|' . $key );
	}
}
