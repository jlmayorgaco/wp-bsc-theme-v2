<?php
/**
 * Escribir a la clienta desde su pedido (ADM10).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DateTimeImmutable;
use DomainException;

/**
 * Decide si una asesora puede escribir desde un pedido y, si puede, reutiliza `SendReply`.
 *
 * No envía nada por su cuenta: el mensaje nace con la misma transacción, las mismas políticas y la misma cola que una
 * respuesta de la bandeja. Esta clase solo añade la forma de llegar al hilo (por el vínculo de SALE04) y el
 * diagnóstico de por qué no se puede escribir. Toda decisión se toma con lo que el servidor lee en ese momento; el
 * navegador nunca aporta el hilo, el canal ni el responsable.
 *
 * Motivos (`reason`): `ok`; `no_link` (el pedido no nació en el chat); `hidden` (la persona no puede ni ver el hilo:
 * sin pertenencia al canal, sin lectura, o hilo de otra persona sin permiso de reparto); `no_permission` (falta
 * `bsc_chat_reply`); `resolved`; `not_human` (con el asistente o en espera); `other_owner`; `opted_out`
 * (baja vigente de avisos de pedido), `web_closed` (sesión web caducada), `paused` (pausa del Centro de control),
 * `check_failed` (no se pudo comprobar el canal) y `window_closed` (ventana de Meta cerrada y sin plantilla aprobada).
 */
final class StartFromOrder {
	/** Equipo del módulo. Coincide con `Module::TEAM`. */
	public const TEAM = 1;

	/** Cuenta interna del módulo. Coincide con `Module::ACCOUNT`. */
	public const ACCOUNT = 1;

	/**
	 * Política de pertenencia, permiso y responsable.
	 *
	 * @var Closure(int,string,int,int,string,?int):bool
	 */
	private Closure $allows;

	/**
	 * Hechos del hilo de un pedido, leídos del servidor.
	 *
	 * @var Closure(int):?array{thread_id:string,channel:string,last_inbound:?DateTimeImmutable,opted_out:bool}
	 */
	private Closure $locate;

	/**
	 * Estado del canal que no depende del hilo: sesión web viva y pausa del Centro de control.
	 *
	 * @var Closure(string,string):string
	 */
	private Closure $gate;

	/**
	 * Recibe los puertos y las lecturas del servidor.
	 *
	 * @param ConversationStore $store Hilos del equipo.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param SendReply         $reply Caso de uso de respuesta de la bandeja (IN04).
	 * @param WindowStatus      $window Ventana del canal, calculada con la política de salida.
	 * @param callable          $locate `fn( int $order ): ?array{thread_id:string,channel:string,last_inbound:?DateTimeImmutable,opted_out:bool}`; null si el pedido no nació en el chat.
	 * @param callable          $allows Política de equipo, igual que la de la bandeja: `fn( int,string,int,int,string,?int ): bool`.
	 * @param callable          $gate `fn( string $thread_id, string $channel ): string`: cadena vacía si el canal admite envío, `web_closed` o `paused`. Si lanza, no se escribe (`check_failed`).
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		private readonly SendReply $reply,
		private readonly WindowStatus $window,
		callable $locate,
		callable $allows,
		callable $gate
	) {
		$this->locate = Closure::fromCallable( $locate );
		$this->allows = Closure::fromCallable( $allows );
		$this->gate   = Closure::fromCallable( $gate );
	}

	/**
	 * La persona puede ver un hilo de este canal y responsable.
	 *
	 * @param Actor    $actor Persona autenticada.
	 * @param string   $channel Canal del hilo.
	 * @param int|null $owner Responsable del hilo.
	 */
	public function can_read( Actor $actor, string $channel, ?int $owner ): bool {
		return ( $this->allows )( $actor->id, 'bsc_chat_read', self::ACCOUNT, $actor->team_id, $channel, $owner );
	}

	/**
	 * Diagnóstico de un pedido para esta persona.
	 *
	 * @param Actor $actor Persona autenticada.
	 * @param int   $order Pedido de WooCommerce.
	 * @return array{ok:bool,reason:string,thread_id:?string,channel:?string,version:?int,state:?string}
	 */
	public function check( Actor $actor, int $order ): array {
		$none  = static fn( string $reason ): array => array(
			'ok'        => false,
			'reason'    => $reason,
			'thread_id' => null,
			'channel'   => null,
			'version'   => null,
			'state'     => null,
		);
		$facts = $order > 0 ? ( $this->locate )( $order ) : null;
		if ( null === $facts ) {
			return $none( 'no_link' );
		}
		$thread = $this->store->get( $facts['thread_id'], $actor->team_id );
		if ( null === $thread ) {
			return $none( 'no_link' );
		}
		// Sin lectura del hilo no se revela ni que existe: mismo resultado que un pedido sin chat.
		if ( ! $this->can_read( $actor, $facts['channel'], $thread->owner_id ) ) {
			return $none( 'hidden' );
		}
		$seen   = array(
			'thread_id' => $facts['thread_id'],
			'channel'   => $facts['channel'],
			'version'   => $thread->version,
			'state'     => $thread->state->value,
		);
		$reason = $this->reason( $actor, $facts, $thread->state, $thread->owner_id );
		return array(
			'ok'     => 'ok' === $reason,
			'reason' => $reason,
		) + $seen;
	}

	/**
	 * Escribe a la clienta en el hilo de su pedido.
	 *
	 * Se vuelve a evaluar todo dentro de la transacción y se delega en `SendReply`, que comprueba otra vez permiso,
	 * estado, responsable, versión y texto. Una condición que cambió entre pintar el botón y pulsarlo lo rechaza.
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param int    $order Pedido.
	 * @param int    $version Versión del hilo con la que se pintó el formulario.
	 * @param string $text Texto de la respuesta.
	 * @return array{status:int,data:array{thread_id:string,sequence_no:int}}
	 * @throws DomainException Con el motivo (`order_<motivo>`), `stale_thread` o `forbidden`.
	 * @throws \InvalidArgumentException Si el texto no es válido.
	 */
	public function handle( Actor $actor, int $order, int $version, #[\SensitiveParameter] string $text ): array {
		return $this->work->run_or_join(
			function () use ( $actor, $order, $version, $text ): array {
				$state = $this->check( $actor, $order );
				if ( ! $state['ok'] || null === $state['thread_id'] || null === $state['channel'] ) {
					throw new DomainException( 'order_' . $state['reason'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Código interno de una lista cerrada.
				}
				$message = $this->reply->handle( $actor, $state['thread_id'], $version, self::ACCOUNT, $state['channel'], $text );
				return array(
					'status' => 200,
					'data'   => array(
						'thread_id'   => $state['thread_id'],
						'sequence_no' => $message->sequence_no,
					),
				);
			}
		);
	}

	/**
	 * Motivo por el que no se puede escribir, o `ok`.
	 *
	 * @param Actor             $actor Persona.
	 * @param array             $facts Hechos del servidor: hilo, canal, última entrada y baja.
	 * @param ConversationState $state Estado del hilo.
	 * @param int|null          $owner Responsable.
	 */
	private function reason( Actor $actor, array $facts, ConversationState $state, ?int $owner ): string {
		// Permiso y pertenencia se miden como si la persona fuera la responsable: así se separa «no puede» de «no es suyo».
		if ( ! ( $this->allows )( $actor->id, 'bsc_chat_reply', self::ACCOUNT, $actor->team_id, $facts['channel'], $actor->id ) ) {
			return 'no_permission';
		}
		if ( ConversationState::Resolved === $state ) {
			return 'resolved';
		}
		if ( ConversationState::Human !== $state ) {
			return 'not_human';
		}
		if ( $owner !== $actor->id ) {
			return 'other_owner';
		}
		if ( $facts['opted_out'] ) {
			return 'opted_out';
		}
		// Misma regla que `Module::deliver()`: la web exige sesión viva y WhatsApp e Instagram respetan la pausa.
		try {
			$closed = ( $this->gate )( $facts['thread_id'], $facts['channel'] );
		} catch ( \Throwable ) {
			return 'check_failed';
		}
		if ( in_array( $closed, array( 'web_closed', 'paused' ), true ) ) {
			return $closed;
		}
		if ( '' !== $closed ) {
			return 'check_failed';
		}
		$window = $this->window->for_thread( $facts['channel'], 'window', 'window', $facts['last_inbound'] );
		return 'text' === $window['can_send'] ? 'ok' : 'window_closed';
	}
}
