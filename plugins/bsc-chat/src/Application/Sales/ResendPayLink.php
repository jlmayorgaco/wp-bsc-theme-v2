<?php
/**
 * Reenvío del enlace de cobro de un pedido pendiente.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\PaidLedger;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\TrackingLedger;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * Entrega de nuevo el enlace de cobro de un pedido pendiente de la clienta verificada. No escribe nada.
 *
 * **Por qué el enlace del pedido y no `PrepareLink`/`ShareLink`.** Esas dos piezas sirven antes de que exista el pedido: preparan
 * un enlace de la cotización del hilo, exigen una asesora dueña del hilo y `LinkRules` revalida catálogo y existencias, y cada
 * preparación crea un enlace nuevo con su secreto (dos peticiones serían dos enlaces vivos). Un pedido pendiente ya tiene su
 * enlace de cobro de WooCommerce (`get_checkout_payment_url`): lo determina la llave del propio pedido, no se crea nada al
 * pedirlo y por eso repetir la petición devuelve siempre el mismo. No hay una segunda ruta de cobro (ARQUITECTURA §7).
 *
 * Reglas:
 *
 * - **Identidad y titularidad.** Solo una cuenta verificada y solo un pedido cuyo cliente sea esa cuenta. Uno ajeno, de invitada
 *   o inexistente da la misma respuesta. Sin verificar, no se lee el pedido y se ofrece el acceso de verificación de SALE06.
 * - **Pedido cobrable.** Solo `pending` o `failed`, sin fecha de pago, sin transacción aprobada, sin revisión de cobro y con
 *   `needs_payment()` verdadero (`$payable`, el `OrderStore::payable` de SALE03). Un pedido pagado, en verificación, en
 *   proceso, en espera, completado, cancelado, reembolsado o en un estado desconocido no recibe enlace y el enlace ni se lee.
 * - **Idempotente.** No escribe filas, notas, estados ni mensajes: el resultado es función del pedido. Se revalida en cada
 *   petición, así que un pedido pagado entre dos peticiones deja de recibir el enlace.
 * - **Entrega.** La respuesta trae el texto aprobado con el enlace; lo envía quien llama como respuesta del turno (el enlace es un
 *   dato del sistema, nunca del modelo). El enlace solo se acepta si es HTTPS, corto y sin controles ni marcado.
 * - **Apagado por defecto.** Sin la bandera del módulo no lee ni escribe nada.
 */
final class ResendPayLink {
	/** Estados en los que el cobro ya entró o está en verificación. */
	private const PAID = array( 'processing', 'completed', 'on-hold', 'preparing', 'shipped' );

	/** Estados que cierran el pedido. */
	private const CLOSED = array( 'cancelled', 'refunded', 'trash', 'draft', 'auto-draft', 'checkout-draft' );

	/** Estados que admiten un cobro. */
	private const PAYABLE = array( 'pending', 'failed' );

	/** Motivo de espera cuando el cobro lleva demasiado en curso. */
	public const REASON = 'payment_pending';

	/** Segundos que un cobro asíncrono puede seguir en curso antes de que lo vea una asesora. */
	public const STALE_SECONDS = 86400;

	/** Largo máximo de un enlace. */
	private const MAX_URL = 500;

	/** Secciones que el catálogo debe traer completas. */
	private const SECTIONS = array( 'login', 'not_found', 'unavailable', 'link_ready', 'link_paid', 'link_closed', 'link_paying', 'link_paying_stale', 'team_note_paying' );

	/** Todos los marcadores de `order-status.md`. */
	private const MARKERS = array( 'order', 'tracking', 'url' );

	/**
	 * Interruptor del módulo.
	 *
	 * @var Closure():mixed
	 */
	private Closure $enabled;

	/**
	 * Identidad verificada de la clienta del hilo.
	 *
	 * @var Closure(string):mixed
	 */
	private Closure $customer;

	/**
	 * Si WooCommerce admite todavía un cobro del pedido.
	 *
	 * @var Closure(int):mixed
	 */
	private Closure $payable;

	/**
	 * Enlace de cobro del pedido.
	 *
	 * @var Closure(int):mixed
	 */
	private Closure $pay_url;

	/**
	 * Enlace de verificación.
	 *
	 * @var Closure():mixed
	 */
	private Closure $access;

	/**
	 * Recibe los puertos y los resolutores.
	 *
	 * @param ConversationStore $store Historial: comprueba que el hilo es del equipo y, con un cobro atascado, lo pasa a una asesora.
	 * @param UnitOfWork        $work Transacción de esa derivación.
	 * @param Clock             $clock Reloj.
	 * @param ReplyComposer     $copy Plantillas aprobadas (`order-status.md`).
	 * @param TrackingLedger    $tracking Lectura del pedido por el CRUD de WooCommerce (cliente y estado).
	 * @param PaidLedger        $paid Lectura del cobro del pedido (transacción aprobada y revisión de cobro).
	 * @param callable          $enabled `fn(): bool` interruptor del módulo, se lee en cada llamada. Apagado por defecto.
	 * @param callable          $customer `fn( string $thread ): ?int` con la clienta verificada del hilo (`LinkThreads::recognise`).
	 * @param callable          $payable `fn( int $order ): bool` (`OrderStore::payable`): pendiente o fallido y con `needs_payment()`.
	 * @param callable          $pay_url `fn( int $order ): ?string` con `$order->get_checkout_payment_url()`.
	 * @param callable          $access `fn(): ?string` con el enlace HTTPS de verificación de SALE06.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		private readonly Clock $clock,
		private readonly ReplyComposer $copy,
		private readonly TrackingLedger $tracking,
		private readonly PaidLedger $paid,
		callable $enabled,
		callable $customer,
		callable $payable,
		callable $pay_url,
		callable $access
	) {
		$this->enabled  = Closure::fromCallable( $enabled );
		$this->customer = Closure::fromCallable( $customer );
		$this->payable  = Closure::fromCallable( $payable );
		$this->pay_url  = Closure::fromCallable( $pay_url );
		$this->access   = Closure::fromCallable( $access );
	}

	/**
	 * Devuelve el enlace de cobro de un pedido pendiente de la clienta verificada del hilo.
	 *
	 * Resultado: `status` `sent` (el mensaje trae el enlace), `refused` u `off`; `reason` vacío o `unverified`, `not_found`, `paid`,
	 * `closed`, `no_thread`, `unavailable`; `message` siempre un texto aprobado (vacío si está apagado o falta el catálogo);
	 * `access` el enlace de verificación solo cuando la clienta no está verificada.
	 *
	 * @param string $thread_id Conversación.
	 * @param int    $team Equipo autorizado.
	 * @param mixed  $order_id Pedido de WooCommerce (entero mayor que cero).
	 * @return array{status:string,reason:string,message:string,access:?string}
	 */
	public function handle( string $thread_id, int $team, mixed $order_id, bool $allow_handoff = true ): array {
		if ( ! $this->on() ) {
			return self::result( 'off', '', '' );
		}
		try {
			$this->texts( '#0', '' );
		} catch ( Throwable ) {
			return self::result( 'refused', 'unavailable', '' );
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread_id ) || $team < 1 || ! $this->exists( $thread_id, $team ) ) {
			return $this->refuse( 'no_thread', 'unavailable', '#0' );
		}
		$customer = $this->verified( $thread_id );
		if ( null === $customer ) {
			return self::result( 'refused', 'unverified', $this->say( 'login', '#0' ), $this->safe_access() );
		}
		if ( ! is_int( $order_id ) || $order_id < 1 ) {
			return $this->refuse( 'not_found', 'not_found', '#0' );
		}
		try {
			$order = $this->tracking->order( $order_id );
			$pay   = null === $order || $order['customer_id'] !== $customer ? null : $this->paid->order( $order_id );
		} catch ( Throwable ) {
			return $this->refuse( 'unavailable', 'unavailable', '#0' );
		}
		// Ajeno, de invitada o inexistente: la misma respuesta, sin leer el enlace.
		if ( null === $order || $order['customer_id'] !== $customer ) {
			return $this->refuse( 'not_found', 'not_found', '#0' );
		}
		if ( null === $pay ) {
			return $this->refuse( 'unavailable', 'unavailable', '#0' );
		}
		$number = '#' . ( 1 === preg_match( '/^[A-Za-z0-9-]{1,20}$/D', (string) $order['number'] ) ? (string) $order['number'] : (string) $order_id );
		$reason = $this->why_not( $order_id, $order, $pay );
		if ( null !== $reason ) {
			return $this->refuse( $reason, 'paid' === $reason ? 'link_paid' : 'link_closed', $number );
		}
		try {
			$since = $this->paid->payment_in_progress( $order_id );
		} catch ( Throwable ) {
			return $this->refuse( 'unavailable', 'unavailable', $number );
		}
		if ( $since > 0 ) {
			// Un cobro asíncrono en curso (PSE, Nequi, transferencia) no se reemplaza con otro enlace: podría acabar en doble cobro.
			if ( $this->clock->now()->getTimestamp() - $since <= self::STALE_SECONDS ) {
				return $this->refuse( 'paying', 'link_paying', $number );
			}
			return $allow_handoff ? $this->hand_off( $thread_id, $team, $number ) : $this->refuse( 'review', 'link_paying_stale', $number );
		}
		try {
			$url = self::safe_url( ( $this->pay_url )( $order_id ) );
			if ( null === $url ) {
				return $this->refuse( 'unavailable', 'unavailable', $number );
			}
			return self::result( 'sent', '', $this->say( 'link_ready', $number, $url ) );
		} catch ( Throwable ) {
			return $this->refuse( 'unavailable', 'unavailable', $number );
		}
	}

	/**
	 * Pasa el hilo a una asesora cuando el cobro lleva más de un día en curso, con un aviso interno una sola vez. Nunca reenvía el enlace.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $team Equipo.
	 * @param string $number Número visible.
	 * @return array{status:string,reason:string,message:string,access:?string}
	 */
	private function hand_off( string $thread_id, int $team, string $number ): array {
		for ( $attempt = 1; $attempt <= 2; ++$attempt ) {
			try {
				$this->work->run( fn() => $this->escalate( $thread_id, $team, $number ) );
				return $this->refuse( 'review', 'link_paying_stale', $number );
			} catch ( DomainException ) {
				continue;
			} catch ( Throwable ) {
				break;
			}
		}
		return $this->refuse( 'unavailable', 'unavailable', $number );
	}

	/**
	 * Dentro de la transacción: bot o resuelto pasan a espera con el motivo y el equipo recibe el aviso; en espera o atendido no cambia nada.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $team Equipo.
	 * @param string $number Número visible.
	 * @throws RuntimeException Si el hilo ya no existe. Un `DomainException` del almacén de hilos (otra ruta lo cambió) sube sin captura.
	 */
	private function escalate( string $thread_id, int $team, string $number ): void {
		$thread = $this->store->get( $thread_id, $team );
		if ( null === $thread ) {
			throw new RuntimeException( 'thread_gone' );
		}
		$current = $thread;
		if ( ConversationState::Resolved === $current->state ) {
			$next = $current->reopen();
			$this->store->save( $next, $current->version );
			$current = $next;
		}
		if ( ConversationState::Bot !== $current->state ) {
			return;
		}
		$next = $current->request_human( self::REASON, $this->clock->now() );
		$this->store->save( $next, $current->version );
		$this->store->append( $thread_id, $team, new Message( $next->sequence_no + 1, 'system', 'event', $this->say( 'team_note_paying', $number ), Delivery::Internal ), $next->version );
	}

	/**
	 * Por qué el pedido no admite un enlace de cobro, o nulo si sí.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido (`TrackingLedger::order`).
	 * @param array<string,mixed> $pay Lectura del cobro (`PaidLedger::order`).
	 * @return string|null `paid` (el cobro ya entró o se verifica) o `closed`.
	 */
	private function why_not( int $order_id, array $order, array $pay ): ?string {
		$status = (string) $order['status'];
		if ( in_array( $status, self::CLOSED, true ) ) {
			return 'closed';
		}
		if ( true === $order['paid'] || true === $pay['paid'] || '' !== (string) $pay['approved_id'] || true === $pay['payment_review'] || in_array( $status, self::PAID, true ) ) {
			return 'paid';
		}
		if ( ! in_array( $status, self::PAYABLE, true ) ) {
			return 'closed';
		}
		try {
			return true === ( $this->payable )( $order_id ) ? null : 'closed';
		} catch ( Throwable ) {
			return 'closed';
		}
	}

	/**
	 * Rechazo con texto aprobado.
	 *
	 * @param string $reason Motivo.
	 * @param string $section Sección que lo explica.
	 * @param string $number Número visible del pedido.
	 * @return array{status:string,reason:string,message:string,access:?string}
	 */
	private function refuse( string $reason, string $section, string $number ): array {
		try {
			return self::result( 'refused', $reason, $this->say( $section, $number ) );
		} catch ( Throwable ) {
			return self::result( 'refused', 'unavailable', '' );
		}
	}

	/**
	 * Texto aprobado de una sección.
	 *
	 * @param string $name Sección.
	 * @param string $number Número visible, con almohadilla.
	 * @param string $url Enlace de cobro, solo para `link_ready`.
	 * @throws RuntimeException Si la sección no existe o está vacía.
	 */
	private function say( string $name, string $number, string $url = '' ): string {
		return $this->texts( $number, $url )[ $name ];
	}

	/**
	 * Todas las secciones requeridas, ya con los marcadores puestos por la plantilla.
	 *
	 * @param string $number Número visible, con almohadilla.
	 * @param string $url Enlace de cobro.
	 * @return array<string,string>
	 * @throws RuntimeException Si falta o está vacía alguna.
	 */
	private function texts( string $number, string $url ): array {
		$text  = $this->copy->render(
			'order-status',
			array_merge(
				array_fill_keys( self::MARKERS, '' ),
				array(
					'order' => $number,
					'url'   => $url,
				)
			)
		);
		$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		foreach ( self::SECTIONS as $name ) {
			if ( ! isset( $out[ $name ] ) || '' === $out[ $name ] ) {
				throw new RuntimeException( 'section_missing' );
			}
		}
		return $out;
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
	 * Comprueba que el hilo existe y es del equipo.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $team Equipo.
	 */
	private function exists( string $thread_id, int $team ): bool {
		try {
			return null !== $this->store->get( $thread_id, $team );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Clienta verificada del hilo. Cualquier valor que no sea un entero mayor que cero (o un error) es «no verificada».
	 *
	 * @param string $thread_id Hilo.
	 */
	private function verified( string $thread_id ): ?int {
		try {
			$customer = ( $this->customer )( $thread_id );
		} catch ( Throwable ) {
			return null;
		}
		return is_int( $customer ) && $customer >= 1 ? $customer : null;
	}

	/** Enlace de verificación, solo si es HTTPS, corto y sin caracteres de control ni marcado. */
	private function safe_access(): ?string {
		try {
			$url = ( $this->access )();
		} catch ( Throwable ) {
			return null;
		}
		return is_string( $url ) && strlen( $url ) <= 300 ? self::safe_url( $url ) : null;
	}

	/**
	 * Enlace HTTPS corto y sin caracteres de control, espacios ni marcado.
	 *
	 * @param mixed $url Enlace leído.
	 */
	private static function safe_url( mixed $url ): ?string {
		return is_string( $url ) && strlen( $url ) <= self::MAX_URL && 1 === preg_match( '#^https://[^\s<>"\'`{}\\\\\x00-\x1F\x7F]+$#D', $url ) ? $url : null;
	}

	/**
	 * Resultado.
	 *
	 * @param string      $status Estado.
	 * @param string      $reason Motivo.
	 * @param string      $message Texto aprobado.
	 * @param string|null $access Enlace de verificación, solo si no está verificada.
	 * @return array{status:string,reason:string,message:string,access:?string}
	 */
	private static function result( string $status, string $reason, string $message, ?string $access = null ): array {
		return array(
			'status'  => $status,
			'reason'  => $reason,
			'message' => $message,
			'access'  => $access,
		);
	}
}
