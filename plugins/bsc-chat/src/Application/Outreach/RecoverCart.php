<?php
/**
 * Recuperación de una cotización, un carrito o un intento fallido.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Ports\PaidLedger;
use BSC\Chat\Ports\RecoverySource;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Distingue tres orígenes y los trata distinto:
 *
 * - **Cotización guardada** (`quote`): la clienta pidió una fecha para que se le recuerde. Se agenda para esa fecha, que no puede
 *   estar más allá de {@see self::MAX_WAIT_DAYS} días ni de la vigencia de la cotización.
 * - **Carrito abandonado** o intento fallido sin cobro en curso (`cart`): se agenda tras {@see self::$delay_minutes} minutos.
 * - **Pago incierto** (cobro asíncrono en curso o en revisión): no se recuerda ni se ofrece otro enlace. Pasa a verificación del
 *   equipo (`PaidLedger::review`) y cancela el recordatorio pendiente, para que nunca haya un segundo cobro.
 *
 * Un pago ya confirmado, una compra posterior por cualquier canal vinculado, una baja o un pedido cerrado cancelan el trabajo.
 * Sin autorización efectiva el contacto comercial se bloquea. Antes de salir, `before_send` vuelve a leer el carrito y la
 * disponibilidad, reevalúa la agenda y reserva el contacto entre canales (`ReserveContact`, que repite compra, baja, incidencia
 * y límite de 7 días): solo entonces compone el texto con el importe **vigente**. Si el total cambió respecto de lo guardado, el
 * texto lo dice con los dos importes. Un motivo se recuerda una sola vez por versión de la cotización.
 *
 * El módulo no decide nada con IA: la salida es una plantilla aprobada con datos del servidor. Cualquier fallo de lectura es
 * `error` (temporal): nunca se confunde con una baja ni con una compra.
 */
final class RecoverCart {
	/** Días máximos entre hoy y la fecha pedida para recordar una cotización. */
	public const MAX_WAIT_DAYS = 7;

	/** Secciones que la plantilla debe traer completas. */
	private const SECTIONS = array( 'quote', 'quote_changed', 'cart', 'cart_changed' );

	/** Marcadores de `reminder.md`. */
	private const MARKERS = array( 'total', 'previous', 'url' );

	/** Estados de pedido que equivalen a cobro ya aceptado. */
	private const PAID = array( 'processing', 'completed', 'preparing', 'shipped' );

	/** Estados de pedido que cierran el intento. */
	private const CLOSED = array( 'cancelled', 'refunded', 'trash', 'draft', 'auto-draft', 'checkout-draft' );

	/** Estados de pedido que admiten todavía un cobro. */
	private const PAYABLE = array( 'pending', 'failed' );

	/**
	 * Interruptor del módulo.
	 *
	 * @var Closure():mixed
	 */
	private Closure $enabled;

	/**
	 * Recibe los puertos.
	 *
	 * @param RecoverySource   $source Lectura del origen y marca de recordado.
	 * @param Catalog          $catalog Catálogo público (precio y disponibilidad vigentes).
	 * @param Clock            $clock Reloj UTC.
	 * @param FollowupStore    $store Agenda (para cancelar un trabajo propio).
	 * @param ScheduleFollowup $agenda Agenda de seguimientos.
	 * @param ReserveContact   $reserve Reserva de contacto entre canales.
	 * @param ContactFacts     $facts Evidencia de permiso, baja, compra e incidencia.
	 * @param PaidLedger       $paid Pedido y cobro.
	 * @param ReplyComposer    $copy Plantilla aprobada `reminder`.
	 * @param callable         $enabled `fn(): bool` interruptor del módulo, apagado por defecto.
	 * @param int              $delay_minutes Espera del carrito abandonado, de 15 a 1440.
	 */
	public function __construct(
		private readonly RecoverySource $source,
		private readonly Catalog $catalog,
		private readonly Clock $clock,
		private readonly FollowupStore $store,
		private readonly ScheduleFollowup $agenda,
		private readonly ReserveContact $reserve,
		private readonly ContactFacts $facts,
		private readonly PaidLedger $paid,
		private readonly ReplyComposer $copy,
		callable $enabled,
		private readonly int $delay_minutes = 60
	) {
		$this->enabled = Closure::fromCallable( $enabled );
	}

	/**
	 * Agenda el borrador que corresponda, o cancela, o pasa a verificación.
	 *
	 * Resultado: `status` `scheduled`, `exists`, `cancelled`, `blocked`, `verify`, `none`, `off` o `error`; `reason` el motivo;
	 * `kind` `quote`, `cart` o `payment`; `job_id` y `due_at` si hay trabajo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $thread_id Hilo.
	 * @return array{status:string,reason:string,kind:string,job_id:string,due_at:string}
	 */
	public function schedule( array $scope, string $thread_id ): array {
		if ( ! $this->on() ) {
			return self::result( 'off', 'off' );
		}
		try {
			$state = $this->state( $scope, $thread_id );
			if ( isset( $state['stop'] ) ) {
				return $state['stop'];
			}
			$kind = $state['kind'];
			$now  = $this->clock->now()->getTimestamp();
			$due  = $this->due_at( $state['candidate'], $kind, $now );
			if ( null === $due ) {
				$this->cancel( $scope, $state['job_id'], 'commerce_changed' );
				return self::result( 'cancelled', 'date_invalid', $kind, $state['job_id'] );
			}
			$stop = $this->read_facts( $scope, $state );
			if ( null !== $stop ) {
				return $stop;
			}
			$job = array(
				'id'        => $state['job_id'],
				'thread_id' => $thread_id,
				'purpose'   => 'cart',
				'due_at'    => gmdate( 'Y-m-d\TH:i:s\Z', $due ),
			);
			try {
				$saved = $this->agenda->handle( $scope, $job, $state['key'] );
			} catch ( OperationRejected $rejected ) {
				if ( 'conflict' === $rejected->reason ) {
					return self::result( 'exists', 'date_unchanged', $kind, $state['job_id'], $job['due_at'] );
				}
				return self::result( 'error', 'invalid_request', $kind );
			}
			if ( 'cancelled' === ( $saved['status'] ?? null ) ) {
				return self::result( 'cancelled', is_string( $saved['reason'] ?? null ) ? $saved['reason'] : 'cancelled', $kind, $state['job_id'] );
			}
			return self::result( 'scheduled', 'draft', $kind, $state['job_id'], $job['due_at'] );
		} catch ( Throwable ) {
			return self::result( 'error', 'unavailable' );
		}
	}

	/**
	 * Última comprobación antes de salir. Relee todo y, si procede, reserva el contacto y compone el texto.
	 *
	 * Con `status` `send` quien llama debe enviar `text` y después informar con {@see self::finished()} pasando este mismo
	 * resultado. Cualquier otro estado no reservó nada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $thread_id Hilo.
	 * @return array<string,mixed>
	 */
	public function before_send( array $scope, string $thread_id ): array {
		if ( ! $this->on() ) {
			return self::result( 'off', 'off' );
		}
		$ref = '';
		try {
			$state = $this->state( $scope, $thread_id );
			if ( isset( $state['stop'] ) ) {
				return $state['stop'];
			}
			$kind      = $state['kind'];
			$candidate = $state['candidate'];
			$cart      = $candidate['cart'];
			$job_id    = $state['job_id'];
			$now       = $this->clock->now()->getTimestamp();
			if ( $this->source->reminded( $cart->id, $cart->version, $kind ) ) {
				return self::result( 'cancelled', 'already_reminded', $kind, $job_id );
			}
			$totals = $this->totals( $cart );
			if ( null === $totals ) {
				$this->cancel( $scope, $job_id, 'commerce_changed' );
				return self::result( 'cancelled', 'unavailable', $kind, $job_id );
			}
			$job = $this->agenda->due( $scope, $job_id );
			if ( 'held' !== $job['status'] || 'allowed' !== $job['reason'] ) {
				return $this->from_agenda( $job, $kind, $job_id );
			}
			$ref     = 'cart:' . $candidate['person'] . ':' . self::period( $now );
			$channel = $scope['channel'];
			$outcome = $this->reserve->reserve( $ref, $channel, self::subject( $candidate ) );
			if ( ReserveContact::RESERVED !== $outcome ) {
				return $this->from_reserve( $scope, $outcome, $kind, $job_id );
			}
			try {
				$url = $this->source->link( $scope, $thread_id, $cart->id, $cart->version );
				if ( ! is_string( $url ) || ! self::safe_url( $url ) ) {
					$this->reserve->finish( $ref, $channel, 'failed' );
					return self::result( 'blocked', 'link_unavailable', $kind, $job_id );
				}
				$changed = $totals['current']->cents !== $totals['saved']->cents;
				$text    = $this->compose( $kind, $changed, $totals['current'], $totals['saved'], $url );
				// Componer y crear el enlace tarda: se relee justo antes de entregar al transporte.
				$late = $this->last_check( $scope, $thread_id, $state );
				if ( null !== $late ) {
					$this->reserve->finish( $ref, $channel, 'aborted' );
					return $late;
				}
			} catch ( Throwable ) {
				$this->reserve->finish( $ref, $channel, 'aborted' );
				return self::result( 'error', 'unavailable', $kind, $job_id );
			}
			return array(
				'status'         => 'send',
				'reason'         => $changed ? 'total_changed' : 'allowed',
				'kind'           => $kind,
				'job_id'         => $job_id,
				'due_at'         => '',
				'text'           => $text,
				'changed'        => $changed,
				'total_cents'    => $totals['current']->cents,
				'previous_cents' => $totals['saved']->cents,
				'cart_id'        => $cart->id,
				'version'        => $cart->version,
				'ref'            => $ref,
				'channel'        => $channel,
				'scope'          => $scope,
			);
		} catch ( OperationRejected $rejected ) {
			return 'not_due' === $rejected->reason
				? self::result( 'not_due', 'not_due' )
				: self::result( 'none', 'not_scheduled' );
		} catch ( Throwable ) {
			return self::result( 'error', 'unavailable' );
		}
	}

	/**
	 * Cierra la reserva con el resultado del envío.
	 *
	 * `sent` y `ambiguous` dejan constancia de que ese motivo ya se recordó (si pudo salir, no se repite); `failed` y `aborted`
	 * devuelven la reserva y no marcan nada.
	 *
	 * @param array<string,mixed> $sent Resultado de `before_send` con `status` `send`.
	 * @param string              $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `released`, `reconcile` o `not_held`.
	 */
	public function finished( array $sent, string $outcome ): string {
		if ( 'send' !== ( $sent['status'] ?? null ) || ! is_string( $sent['ref'] ?? null ) || ! is_string( $sent['channel'] ?? null ) ) {
			return 'not_held';
		}
		$result = $this->reserve->finish( $sent['ref'], $sent['channel'], $outcome );
		if ( 'not_held' !== $result && is_array( $sent['scope'] ?? null ) && is_string( $sent['job_id'] ?? null ) ) {
			try {
				$this->agenda->settle( $sent['scope'], $sent['job_id'], $outcome );
			} catch ( Throwable ) {
				unset( $sent['scope'] ); // El trabajo queda retenido: ocupa el cupo y no se reenvía.
			}
		}
		if ( in_array( $outcome, array( 'sent', 'ambiguous' ), true ) && is_string( $sent['cart_id'] ?? null )
			&& is_int( $sent['version'] ?? null ) && in_array( $sent['kind'] ?? null, array( 'quote', 'cart' ), true ) ) {
			try {
				$this->source->mark_reminded( $sent['cart_id'], $sent['version'], $sent['kind'] );
			} catch ( Throwable ) {
				unset( $outcome ); // La reserva ya quedó cerrada o en conciliación: no se repite el envío por este motivo.
			}
		}
		return $result;
	}

	/**
	 * Última lectura antes del transporte: interruptor, origen, pedido y cobro, permiso, baja, compra, incidencia y agenda.
	 * Nulo si nada cambió.
	 *
	 * El pedido ligado se relee aquí porque la evidencia de compra lo excluye y no informa de cobros en curso.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $thread_id Hilo.
	 * @param array<string,mixed>                        $state Estado leído por `state()` antes de componer.
	 * @return array<string,mixed>|null
	 */
	private function last_check( array $scope, string $thread_id, array $state ): ?array {
		if ( ! $this->on() ) {
			return self::result( 'off', 'off' );
		}
		$fresh = $this->state( $scope, $thread_id );
		if ( isset( $fresh['stop'] ) ) {
			// El origen desapareció o cambió de versión: `state()` no conoce el trabajo retenido, así que se cierra aquí.
			$this->cancel( $scope, $state['job_id'], 'commerce_changed' );
			return $fresh['stop'];
		}
		if ( $fresh['job_id'] !== $state['job_id'] ) {
			// Otro carrito, versión o motivo: el trabajo anterior ya no corresponde.
			$this->cancel( $scope, $state['job_id'], 'commerce_changed' );
			return self::result( 'cancelled', 'commerce_changed', $state['kind'], $state['job_id'] );
		}
		if ( $fresh['candidate']['order_id'] !== $state['candidate']['order_id'] ) {
			// Apareció otro intento de compra mientras se componía: no se envía ahora y el trabajo se reevalúa después.
			return self::result( 'blocked', 'order_changed', $state['kind'], $state['job_id'] );
		}
		$stop = $this->read_facts( $scope, $fresh );
		if ( null !== $stop ) {
			return $stop;
		}
		$job = $this->agenda->due( $scope, $state['job_id'] );
		return 'held' === $job['status'] && 'allowed' === $job['reason'] ? null : $this->from_agenda( $job, $state['kind'], $state['job_id'] );
	}

	/**
	 * Relee el origen y lo clasifica. Devuelve `stop` cuando ya hay una respuesta final (cancelar, verificar, nada).
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $thread_id Hilo.
	 * @return array<string,mixed>
	 */
	private function state( array $scope, string $thread_id ): array {
		$candidate = $this->source->candidate( $scope, $thread_id );
		if ( null === $candidate ) {
			return array( 'stop' => self::result( 'none', 'nothing_to_recover' ) );
		}
		$cart = $candidate['cart'] ?? null;
		if ( ! $cart instanceof Cart || ! is_string( $candidate['person'] ?? null ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $candidate['person'] )
			|| ! is_int( $candidate['order_id'] ?? null ) || ! is_int( $candidate['wanted_at'] ?? null ) || ! is_int( $candidate['abandoned_at'] ?? null )
			|| ! is_int( $candidate['expires_at'] ?? null ) || ! is_int( $candidate['origin_at'] ?? null ) ) {
			return array( 'stop' => self::result( 'none', 'nothing_to_recover' ) );
		}
		$order = $candidate['order_id'];
		if ( $order > 0 ) {
			$payment = $this->payment( $order );
			if ( 'cart' !== $payment ) {
				if ( 'verify' === $payment ) {
					$this->cancel( $scope, self::job_id( $thread_id, $cart->id, $cart->version, 'cart' ), 'commerce_changed' );
					$this->cancel( $scope, self::job_id( $thread_id, $cart->id, $cart->version, 'quote' ), 'commerce_changed' );
					$this->paid->review( $order, 'payment_uncertain' );
					return array( 'stop' => self::result( 'verify', 'payment_uncertain', 'payment' ) );
				}
				$this->cancel( $scope, self::job_id( $thread_id, $cart->id, $cart->version, 'cart' ), 'commerce_changed' );
				$this->cancel( $scope, self::job_id( $thread_id, $cart->id, $cart->version, 'quote' ), 'commerce_changed' );
				return array( 'stop' => self::result( 'cancelled', $payment, 'payment' ) );
			}
		}
		$kind = $candidate['wanted_at'] > 0 ? 'quote' : 'cart';
		if ( 'cart' === $kind && $candidate['abandoned_at'] < 1 ) {
			return array( 'stop' => self::result( 'none', 'nothing_to_recover' ) );
		}
		$job_id = self::job_id( $thread_id, $cart->id, $cart->version, $kind );
		if ( $candidate['expires_at'] <= $this->clock->now()->getTimestamp() ) {
			$this->cancel( $scope, $job_id, 'commerce_changed' );
			return array( 'stop' => self::result( 'cancelled', 'expired', $kind, $job_id ) );
		}
		return array(
			'candidate' => $candidate,
			'kind'      => $kind,
			'job_id'    => $job_id,
			'key'       => 'recover:' . substr( hash( 'sha256', $thread_id . '|' . $cart->id . '|' . $cart->version . '|' . $kind ), 0, 48 ),
		);
	}

	/**
	 * Estado del cobro del pedido ligado: `cart` (se puede recordar el carrito), `verify` (incierto) o un motivo de cancelación.
	 *
	 * @param int $order_id Pedido.
	 */
	private function payment( int $order_id ): string {
		$order = $this->paid->order( $order_id );
		if ( null === $order ) {
			return 'verify'; // El pedido existe en el libro pero no se lee: no se ofrece otro cobro.
		}
		if ( true === $order['paid'] || in_array( $order['status'], self::PAID, true ) ) {
			return 'paid';
		}
		if ( in_array( $order['status'], self::CLOSED, true ) ) {
			return 'closed';
		}
		if ( ! in_array( $order['status'], self::PAYABLE, true ) || $this->paid->payment_in_progress( $order_id ) > 0 || true === $order['payment_review'] ) {
			return 'verify'; // Cobro en curso, en revisión, en espera o de estado desconocido.
		}
		return 'cart';
	}

	/**
	 * Instante de salida: la fecha pedida (cotización) o el abandono más la espera (carrito). Nulo si no es válida.
	 *
	 * @param array<string,mixed> $candidate Origen.
	 * @param string              $kind `quote` o `cart`.
	 * @param int                 $now Instante actual.
	 */
	private function due_at( array $candidate, string $kind, int $now ): ?int {
		if ( 'cart' === $kind ) {
			return max( $now, $candidate['abandoned_at'] + max( 15, min( 1440, $this->delay_minutes ) ) * 60 );
		}
		$wanted = $candidate['wanted_at'];
		if ( $wanted <= $now - 60 || $wanted > $now + self::MAX_WAIT_DAYS * 86400 || $wanted >= $candidate['expires_at'] ) {
			return null;
		}
		return $wanted;
	}

	/**
	 * Lee permiso, baja, compra e incidencia sin reservar. Nulo si el contacto puede seguir.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $state Estado.
	 * @return array{status:string,reason:string,kind:string,job_id:string,due_at:string}|null
	 */
	private function read_facts( array $scope, array $state ): ?array {
		$facts = $this->facts->facts( 'cart', $state['candidate']['person'], $scope['channel'], self::subject( $state['candidate'] ) );
		foreach ( array( 'authorized', 'withdrawn', 'purchased', 'issue_open' ) as $name ) {
			if ( ! isset( $facts[ $name ] ) || ! is_bool( $facts[ $name ] ) ) {
				return self::result( 'error', 'evidence_incomplete', $state['kind'] );
			}
		}
		if ( $facts['withdrawn'] ) {
			$this->cancel( $scope, $state['job_id'], 'permission_missing' );
			return self::result( 'cancelled', 'withdrawn', $state['kind'], $state['job_id'] );
		}
		if ( $facts['purchased'] ) {
			$this->cancel( $scope, $state['job_id'], 'commerce_changed' );
			return self::result( 'cancelled', 'purchased', $state['kind'], $state['job_id'] );
		}
		if ( $facts['issue_open'] ) {
			return self::result( 'blocked', 'attention_pending', $state['kind'], $state['job_id'] );
		}
		if ( true !== $facts['authorized'] ) {
			return self::result( 'blocked', 'commercial_blocked', $state['kind'], $state['job_id'] );
		}
		return null;
	}

	/**
	 * Traduce el resultado de la agenda cuando no dejó pasar el envío.
	 *
	 * @param array<string,mixed> $job Trabajo reevaluado.
	 * @param string              $kind Motivo.
	 * @param string              $job_id Trabajo.
	 * @return array<string,mixed>
	 */
	private function from_agenda( array $job, string $kind, string $job_id ): array {
		$reason = is_string( $job['reason'] ?? null ) ? $job['reason'] : 'unavailable';
		if ( 'cancelled' === ( $job['status'] ?? null ) ) {
			return self::result( 'cancelled', $reason, $kind, $job_id );
		}
		if ( 'commerce_changed' === $reason ) {
			return self::result( 'cancelled', $reason, $kind, $job_id );
		}
		return self::result( 'blocked', 'permission_missing' === $reason ? 'commercial_blocked' : $reason, $kind, $job_id );
	}

	/**
	 * Traduce el resultado de la reserva. Baja y compra cancelan; lo demás espera o se omite.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $outcome Resultado de `ReserveContact::reserve`.
	 * @param string                                     $kind Motivo.
	 * @param string                                     $job_id Trabajo.
	 * @return array<string,mixed>
	 */
	private function from_reserve( array $scope, string $outcome, string $kind, string $job_id ): array {
		switch ( $outcome ) {
			case ReserveContact::WITHDRAWN:
				$this->cancel( $scope, $job_id, 'permission_missing' );
				return self::result( 'cancelled', 'withdrawn', $kind, $job_id );
			case ReserveContact::PURCHASED:
				$this->cancel( $scope, $job_id, 'commerce_changed' );
				return self::result( 'cancelled', 'purchased', $kind, $job_id );
			case ReserveContact::ALREADY_SENT:
				$this->cancel( $scope, $job_id, 'commerce_changed' );
				return self::result( 'cancelled', 'contact_reserved', $kind, $job_id );
			case ReserveContact::NO_AUTHORIZATION:
				return self::result( 'blocked', 'commercial_blocked', $kind, $job_id );
			case ReserveContact::ISSUE_OPEN:
				return self::result( 'blocked', 'attention_pending', $kind, $job_id );
			case ReserveContact::WEEKLY_LIMIT:
				return self::result( 'blocked', 'weekly_limit', $kind, $job_id );
			case ReserveContact::TAKEN:
				return self::result( 'blocked', 'contact_busy', $kind, $job_id );
			case ReserveContact::RECONCILE:
				return self::result( 'blocked', 'reconcile', $kind, $job_id );
			case ReserveContact::RECOVERY_OPEN:
				return self::result( 'blocked', 'recovery_open', $kind, $job_id );
			default:
				return self::result( 'error', 'unavailable', $kind, $job_id );
		}
	}

	/**
	 * Importe vigente de la cotización según el catálogo, junto con el guardado. Nulo si algo ya no se puede comprar.
	 *
	 * @param Cart $cart Cotización guardada.
	 * @return array{current:Money,saved:Money}|null
	 */
	private function totals( Cart $cart ): ?array {
		$current = new Money( 0, 'COP', true );
		foreach ( $cart->lines as $line ) {
			$saved = $line->offer;
			try {
				$fresh = $this->catalog->find( $saved->product_id, $saved->variation_id, $saved->variant_key );
			} catch ( Throwable ) {
				return null;
			}
			if ( null === $fresh || ! $fresh->available || $fresh->product_id !== $saved->product_id
				|| $fresh->variation_id !== $saved->variation_id || $fresh->variant_key !== $saved->variant_key ) {
				return null;
			}
			$current = $current->plus( $fresh->price->times( $line->quantity ) );
		}
		return array(
			'current' => $current,
			'saved'   => $cart->subtotal(),
		);
	}

	/**
	 * Compone el texto aprobado con el importe vigente.
	 *
	 * @param string $kind `quote` o `cart`.
	 * @param bool   $changed Si el total cambió.
	 * @param Money  $current Importe vigente.
	 * @param Money  $saved Importe guardado.
	 * @param string $url Enlace.
	 * @throws \RuntimeException Si falta una sección de la plantilla.
	 */
	private function compose( string $kind, bool $changed, Money $current, Money $saved, string $url ): string {
		$text  = $this->copy->render(
			'reminder',
			array(
				'total'    => self::money( $current ),
				'previous' => self::money( $saved ),
				'url'      => $url,
			)
		);
		$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		foreach ( self::SECTIONS as $name ) {
			if ( ! isset( $out[ $name ] ) || '' === $out[ $name ] ) {
				throw new \RuntimeException( 'section_missing' );
			}
		}
		return $out[ $kind . ( $changed ? '_changed' : '' ) ];
	}

	/**
	 * Cancela el trabajo propio si sigue abierto. Un fallo no se propaga: `before_send` vuelve a evaluar.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $job_id Trabajo.
	 * @param string                                     $reason Causa registrada.
	 */
	private function cancel( array $scope, string $job_id, string $reason ): void {
		try {
			$this->store->transaction(
				function () use ( $scope, $job_id, $reason ): void {
					$job = $this->store->find( $scope, $job_id );
					if ( null === $job || ! in_array( $job['status'] ?? null, array( 'scheduled', 'held', 'blocked' ), true ) ) {
						return;
					}
					$job['status']  = 'cancelled';
					$job['reason']  = $reason;
					$job['version'] = (int) $job['version'] + 1;
					$this->store->save_job( $scope, $job );
				}
			);
		} catch ( Throwable ) {
			unset( $reason );
		}
	}

	/**
	 * Sujeto para la evidencia y la reserva.
	 *
	 * @param array<string,mixed> $candidate Origen.
	 * @return array<string,mixed>
	 */
	private static function subject( array $candidate ): array {
		return array(
			'email'           => $candidate['email'] ?? '',
			'user_id'         => $candidate['user_id'] ?? 0,
			'origin_at'       => $candidate['origin_at'],
			'origin_order_id' => $candidate['origin_order_id'] ?? 0,
			'aliases'         => $candidate['aliases'] ?? array( $candidate['person'] ),
		);
	}

	/** La tarea solo sirve para el hilo, carrito y versión que la originaron. */
	public static function matches_cart( Cart $cart, string $job_id ): bool {
		foreach ( array( 'cart', 'quote' ) as $kind ) {
			if ( hash_equals( self::job_id( $cart->thread_id, $cart->id, $cart->version, $kind ), $job_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Identificador estable del trabajo: el mismo origen produce siempre el mismo trabajo.
	 *
	 * @param string $thread_id Hilo.
	 * @param string $cart_id Cotización.
	 * @param int    $version Versión.
	 * @param string $kind Motivo.
	 */
	private static function job_id( string $thread_id, string $cart_id, int $version, string $kind ): string {
		$h = hash( 'sha256', 'recover|' . $thread_id . '|' . $cart_id . '|' . $version . '|' . $kind );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}

	/**
	 * Semana ISO en Bogotá, igual que la reserva del tema.
	 *
	 * @param int $now Instante UTC.
	 */
	private static function period( int $now ): string {
		return ( new DateTimeImmutable( '@' . $now ) )->setTimezone( new DateTimeZone( 'America/Bogota' ) )->format( 'o-\WW' );
	}

	/**
	 * Importe con el formato de la tienda.
	 *
	 * @param Money $money Importe en unidades menores.
	 */
	private static function money( Money $money ): string {
		return '$' . number_format( intdiv( $money->cents, 100 ), 0, ',', '.' );
	}

	/**
	 * Enlace HTTPS, corto y sin controles, comillas ni marcado.
	 *
	 * @param string $url Enlace.
	 */
	private static function safe_url( string $url ): bool {
		return strlen( $url ) <= 500 && str_starts_with( $url, 'https://' ) && false !== filter_var( $url, FILTER_VALIDATE_URL )
			&& 1 !== preg_match( '/[\x00-\x20\x7F"\'<>\\\\]/', $url );
	}

	/** Si el módulo está encendido. Ante un error de lectura se asume apagado. */
	private function on(): bool {
		try {
			return true === ( $this->enabled )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Resultado uniforme sin texto.
	 *
	 * @param string $status Estado.
	 * @param string $reason Motivo.
	 * @param string $kind Origen.
	 * @param string $job_id Trabajo.
	 * @param string $due_at Fecha de salida.
	 * @return array{status:string,reason:string,kind:string,job_id:string,due_at:string}
	 */
	private static function result( string $status, string $reason, string $kind = '', string $job_id = '', string $due_at = '' ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
			'kind'   => $kind,
			'job_id' => $job_id,
			'due_at' => $due_at,
		);
	}
}
