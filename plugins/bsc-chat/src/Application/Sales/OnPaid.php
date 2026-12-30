<?php
/**
 * Confirmación única del pago Wompi.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\OrderLink;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\OrderStore;
use BSC\Chat\Ports\PaidLedger;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Consume `bsc_wompi_payment_verified` (el tema lo emite tras guardar la transacción aprobada) y confirma el pago al chat.
 *
 * Reglas:
 * - Apagado por defecto: sin la bandera no hace ninguna lectura ni escritura.
 * - Un pedido sin marcas del chat se ignora sin tocar las tablas del chat.
 * - Solo acredita un pago de Wompi con transacción aprobada guardada, estado de pago, moneda y monto coherentes. Cualquier
 *   otra cosa no escribe nada.
 * - Una sola confirmación por pedido: la clave se escribe con una actualización condicional y el aviso a la clienta sale en la
 *   misma transacción. Un aviso repetido, un retorno más un webhook o dos procesos producen un solo efecto.
 * - Otra cotización o versión, otro pedido sobre la misma cotización o dos aprobaciones distintas van a revisión sin efectos.
 * - No toca inventario, estados, pasarela ni la notificación de compra del tema: la revisión de stock solo se lee.
 */
final class OnPaid {
	public const OFF       = 'off';
	public const IGNORED   = 'ignored';
	public const UNPAID    = 'unpaid';
	public const REVIEW    = 'review';
	public const SENT      = 'sent';
	public const SUGGESTED = 'suggested';
	public const VERIFIED  = 'verified';
	public const DUPLICATE = 'duplicate';

	/** Resultado interno: otra aprobación distinta ya estaba verificada. */
	private const OTHER_APPROVAL = 'other_approval';

	/** Estados de pedido en que un pago de Wompi puede estar acreditado. */
	private const PAID_STATUSES = array( 'processing', 'on-hold', 'preparing', 'shipped', 'completed' );
	/** Pasarelas de Wompi del tema (`bsc_is_wompi_gateway_id`). */
	private const GATEWAYS = array( 'wompi', 'wompi_wwp' );
	/** Veces que se relee el hilo si otra persona lo cambia entre la lectura y el mensaje. */
	private const ATTEMPTS = 3;
	/** Antigüedad máxima de una fila que el barrido reintenta. */
	private const SWEEP_DAYS = 14;

	/**
	 * Reúne los puertos y las dos barreras de configuración.
	 *
	 * @param PaidLedger        $ledger Pedido, fila y verificación.
	 * @param OrderStore        $orders Vínculo del carrito con el pedido (SALE04).
	 * @param ConversationStore $threads Historial.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param ReplyComposer     $copy Textos aprobados (`paid.md`).
	 * @param Closure           $enqueue Entrega duradera del mensaje del bot: recibe el hilo ya actualizado.
	 * @param Closure           $enabled Interruptor del módulo. Apagado por defecto, se lee en cada llamada.
	 * @param Closure           $uuid Generador de identificadores.
	 * @param string            $currency Moneda de la tienda.
	 */
	public function __construct(
		private readonly PaidLedger $ledger,
		private readonly OrderStore $orders,
		private readonly ConversationStore $threads,
		private readonly UnitOfWork $work,
		private readonly ReplyComposer $copy,
		private readonly Closure $enqueue,
		private readonly Closure $enabled,
		private readonly Closure $uuid,
		private readonly string $currency = 'COP',
		private readonly ?Closure $automatic = null,
		private readonly ?Closure $offer_profile = null
	) {}

	/** Revalidar el cobro conciliado antes de conceder acceso posterior a un pedido. */
	public function confirmed_for( string $thread, int $team, int $order_id ): bool {
		if ( ! ( $this->enabled )() || $order_id < 1 || $team < 1 || '' === $thread ) {
			return false;
		}
		$row = $this->ledger->row( $order_id );
		if ( ! $row || $row['review'] || $team !== $row['team_id'] || $thread !== $row['thread_id'] || '' === $row['verified'] ) {
			return false;
		}
		$order = $this->ledger->order( $order_id );
		return $order && $this->accredited( $order ) && ! $order['payment_review'] && ! $order['stock_review']
			&& $order['thread_id'] === $thread && $order['cart_id'] === $row['cart_id'] && $order['cart_version'] === $row['cart_version']
			&& hash_equals( $row['verified'], self::approval( $order ) );
	}

	private static function approval( array $order ): string {
		return hash( 'sha256', 'bsc-chat-paid|' . $order['approved_id'] );
	}

	/**
	 * Reintenta los avisos que `handle()` no pudo completar. El tema no vuelve a emitir `bsc_wompi_payment_verified` si el
	 * primer intento falla, así que este barrido es la única red: lo cuelga `Module::periodic()`. Cada pedido se aísla: la falla
	 * de uno no detiene a los demás y se cuenta como `failed`.
	 *
	 * @param int $limit Máximo de pedidos por barrido (1 a 200).
	 * @return array<string,int> Cantidad por resultado de `handle()`, más `failed`.
	 * @throws InvalidArgumentException Si el límite no es válido.
	 */
	public function sweep( int $limit = 50 ): array {
		if ( $limit < 1 || $limit > 200 ) {
			throw new InvalidArgumentException( 'invalid_sweep_limit' );
		}
		if ( ! ( $this->enabled )() ) {
			return array();
		}
		$counts = array();
		foreach ( $this->ledger->pending( $limit, self::SWEEP_DAYS ) as $order_id ) {
			try {
				$result = $this->handle( $order_id );
			} catch ( Throwable $error ) {
				$result = 'failed';
			}
			$counts[ $result ] = ( $counts[ $result ] ?? 0 ) + 1;
		}
		return $counts;
	}

	/**
	 * Confirma el pago de un pedido. Se puede repetir sin efecto.
	 *
	 * @param int $order_id Pedido que Wompi acaba de verificar.
	 * @return string OFF, IGNORED, UNPAID, REVIEW, SENT, SUGGESTED, VERIFIED o DUPLICATE.
	 * @throws RuntimeException Si el pedido pagado no llega a tener fila. Una falla de lectura o escritura también sale: nada queda a medias y el siguiente aviso lo reintenta.
	 */
	public function handle( int $order_id ): string {
		if ( ! ( $this->enabled )() || $order_id < 1 ) {
			return self::OFF;
		}
		$order = $this->ledger->order( $order_id );
		if ( null === $order || '' === $order['cart_id'] || '' === $order['thread_id'] || $order['cart_version'] < 1 ) {
			return self::IGNORED;
		}
		if ( ! $this->accredited( $order ) ) {
			return self::UNPAID;
		}
		try {
			$marks = new OrderLink( $order['cart_id'], $order['cart_version'], $order['thread_id'], '', self::session( $order_id ) );
		} catch ( InvalidArgumentException $error ) {
			return self::IGNORED;
		}
		if ( $order['payment_review'] ) {
			return $this->review( $order_id, 'payment_review' );
		}
		$row = $this->ledger->row( $order_id );
		if ( null === $row ) {
			$why = $this->rebuild( $order_id, $marks );
			if ( null !== $why ) {
				return $this->review( $order_id, $why );
			}
			$row = $this->ledger->row( $order_id );
			if ( null === $row ) {
				throw new RuntimeException( 'paid_row_missing' );
			}
		}
		if ( $row['cart_id'] !== $marks->cart_id || $row['cart_version'] !== $marks->cart_version || $row['thread_id'] !== $marks->thread_id ) {
			return $this->review( $order_id, 'quote_mismatch' );
		}
		if ( $row['review'] ) {
			return self::REVIEW;
		}
		$outcome = $this->confirm( $order_id, $order, $row );
		return self::OTHER_APPROVAL === $outcome ? $this->review( $order_id, 'two_approvals' ) : $outcome;
	}

	/**
	 * Verifica la transacción aprobada guardada en el pedido contra el propio pedido. Sin lecturas de red.
	 *
	 * @param array<string,mixed> $order Lectura del pedido.
	 */
	private function accredited( array $order ): bool {
		return in_array( $order['gateway'], self::GATEWAYS, true )
			&& in_array( $order['status'], self::PAID_STATUSES, true )
			&& true === $order['paid']
			&& '' !== $order['approved_id'] && $order['approved_id'] === $order['transaction_id']
			&& $order['currency'] === $this->currency
			&& $order['total_cents'] > 0
			&& $order['paid_cents'] === $order['total_cents'];
	}

	/**
	 * Marca el pedido para revisión y devuelve REVIEW. No envía nada ni toca el carrito.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo interno.
	 */
	private function review( int $order_id, string $reason ): string {
		$this->ledger->review( $order_id, $reason );
		return self::REVIEW;
	}

	/**
	 * Un pago sin fila (el pedido se canceló y luego Wompi lo aprobó) reconstruye el vínculo desde las marcas con las mismas
	 * operaciones atómicas que el checkout: intento, vínculo y recordatorios. Idempotente y seguro entre procesos: el intento
	 * es una función del pedido, así que dos procesos comparten dueño y el segundo encuentra el vínculo hecho.
	 *
	 * @param int       $order_id Pedido pagado.
	 * @param OrderLink $marks Carrito, versión e hilo de las marcas.
	 * @return string|null Motivo de revisión, o null si el vínculo existe.
	 * @throws Throwable Si falla una escritura: se libera el intento propio y se relanza.
	 */
	private function rebuild( int $order_id, OrderLink $marks ): ?string {
		$link   = $marks->attempt( 'paid-' . $order_id );
		$status = $this->orders->status( $link );
		if ( OrderStore::BOUND === $status ) {
			return $this->orders->bound_order( $link ) === $order_id ? null : 'quote_taken';
		}
		if ( OrderStore::STALE === $status ) {
			return 'quote_changed';
		}
		if ( OrderStore::BUSY === $status ) {
			return 'quote_busy';
		}
		$claim = $this->orders->reserve( $link );
		if ( ! in_array( $claim, array( OrderStore::WON, OrderStore::SAME ), true ) ) {
			return $this->settled( $link, $order_id, OrderStore::STALE === $claim ? 'quote_changed' : 'quote_busy' );
		}
		try {
			$bound = $this->orders->bind( $link, $order_id, ( $this->uuid )() );
		} catch ( Throwable $error ) {
			$this->orders->release( $link );
			throw $error;
		}
		if ( ! in_array( $bound, array( OrderStore::BOUND, OrderStore::SAME ), true ) ) {
			$this->orders->release( $link );
			return $this->settled( $link, $order_id, 'quote_taken' );
		}
		try {
			$this->orders->pending( $link );
		} catch ( Throwable $error ) {
			// Falla a propósito silenciada: cancelar recordatorios es secundario. El vínculo ya está hecho y un recordatorio
			// pendiente no confirma ni niega el pago. Lo peor que puede pasar es un recordatorio de más.
			unset( $error );
		}
		return null;
	}

	/**
	 * Tras perder una reserva o un vínculo, otro proceso del mismo pedido pudo haberlo completado entre la lectura y la
	 * escritura. Solo si el vínculo sigue sin ser de este pedido se pide revisión.
	 *
	 * @param OrderLink $link Carrito y versión.
	 * @param int       $order_id Pedido pagado.
	 * @param string    $reason Motivo si el vínculo no es de este pedido.
	 */
	private function settled( OrderLink $link, int $order_id, string $reason ): ?string {
		return $this->orders->bound_order( $link ) === $order_id ? null : $reason;
	}

	/**
	 * Escribe la verificación y el aviso en una sola transacción. Si el hilo cambió entre la lectura y el mensaje, se relee.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $row Fila del pedido.
	 * @throws DomainException Si el hilo no cede tras los intentos.
	 * @throws Throwable Si falla la persistencia.
	 */
	private function confirm( int $order_id, array $order, array $row ): string {
		$key     = self::approval( $order );
		$texts   = $this->texts( $order_id, $order );
		$thread  = (string) $row['thread_id'];
		$team    = (int) $row['team_id'];
		$failure = null;
		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			$read = $team > 0 ? $this->threads->get( $thread, $team ) : null;
			try {
				return $this->work->run(
					function () use ( $order_id, $key, $read, $texts, $thread, $team ): string {
						$won = $this->ledger->verify( $order_id, $key );
						if ( PaidLedger::MISSING === $won ) {
							throw new RuntimeException( 'paid_row_missing' );
						}
						if ( PaidLedger::WON !== $won ) {
							return PaidLedger::SAME === $won ? self::DUPLICATE : self::OTHER_APPROVAL;
						}
						if ( null === $read ) {
							return self::VERIFIED;
						}
						if ( ConversationState::Bot !== $read->state || ( null !== $this->automatic && ! ( $this->automatic )( $read ) ) ) {
							// Con una asesora activa el aviso es una sugerencia interna: ella decide qué decirle a la clienta.
							$this->threads->append( $thread, $team, new Message( $read->sequence_no + 1, 'system', 'event', $texts['label'] . ' ' . $texts['text'], Delivery::Internal ), $read->version );
							return self::SUGGESTED;
						}
						$next = $this->threads->append( $thread, $team, new Message( $read->sequence_no + 1, 'bot', 'text', $texts['text'], Delivery::Pending ), $read->version );
						( $this->enqueue )( $next );
						return self::SENT;
					}
				);
			} catch ( DomainException $error ) {
				// Otra persona cambió el hilo: la transacción se revirtió completa, también la clave. Se relee y se repite.
				$failure = $error;
			}
		}
		throw $failure instanceof DomainException ? $failure : new RuntimeException( 'paid_confirm_failed' );
	}

	/**
	 * Texto para la clienta. Se compone antes de la transacción: una plantilla ausente no deja nada a medias.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @return array{text:string,label:string} Texto para la clienta y rótulo de la sugerencia interna.
	 * @throws DomainException Si falta la sección de la plantilla.
	 */
	private function texts( int $order_id, array $order ): array {
		$text  = $this->copy->render( 'paid', array( 'order' => '#' . ( '' !== $order['number'] ? $order['number'] : (string) $order_id ) ) );
		$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		$name = $order['stock_review'] ? 'review' : 'confirmed';
		if ( ! isset( $out[ $name ], $out['suggestion'] ) || '' === $out[ $name ] || '' === $out['suggestion'] ) {
			throw new DomainException( 'missing_section' );
		}
		$message = $out[ $name ];
		if ( 'confirmed' === $name && null !== $this->offer_profile ) {
			try {
				if ( true === ( $this->offer_profile )( $order['thread_id'], $order_id ) ) {
					$message .= "\n\nSi quieres guardar esta compra en una cuenta BSC, escribe «crear mi perfil para el pedido $order_id». Te pediremos confirmación por correo. Es opcional.";
				}
			} catch ( Throwable ) {
				// Una incidencia de perfiles no debe bloquear el acuse del pago.
			}
		}
		return array(
			'text'  => $message,
			'label' => $out['suggestion'],
		);
	}

	/**
	 * Huella de sesión propia de la reconstrucción: es función del pedido, no de una persona, así que dos procesos del mismo
	 * pedido comparten dueño del intento y ningún otro pedido puede confundirse con él.
	 *
	 * @param int $order_id Pedido.
	 */
	private static function session( int $order_id ): string {
		return hash( 'sha256', 'bsc-chat-paid|session|' . $order_id );
	}
}
