<?php
/**
 * Detiene la automatización cuando alguien responde desde la aplicación del canal.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\NativeEcho;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use Closure;

/**
 * Corre dentro de la transacción que reclama el eco: repetirlo no llega aquí. Nunca envía ni escribe mensajes. Cambiar la
 * generación del hilo anula el turno y las salidas automáticas que aún no salieron.
 */
final class HaltOnNativeReply {
	/**
	 * Bloqueo del hilo del destinatario.
	 *
	 * @var Closure(ChannelEvent):?Conversation
	 */
	private Closure $lock;

	/**
	 * Hechos de los envíos propios.
	 *
	 * @var Closure(ChannelEvent,Conversation):array{known:bool,open:list<array{author:string,kind:string,body:string,delivery:string}>,card:bool}
	 */
	private Closure $evidence;

	/**
	 * Efectos locales de la parada.
	 *
	 * @var Closure(Conversation,Conversation):void
	 */
	private Closure $halted;

	/**
	 * Recibe las dependencias.
	 *
	 * @param ConversationStore $store Historial.
	 * @param callable          $lock Bloquea y devuelve el hilo del destinatario del eco; null si nunca hubo conversación.
	 * @param callable          $evidence Dice si el ID del eco es conocido, qué envíos siguen sin ID y si una plantilla tiene explicación.
	 * @param Clock             $clock Reloj UTC.
	 * @param callable          $halted Recibe el hilo antes y después de detenerlo.
	 * @phpstan-param callable(ChannelEvent):?Conversation $lock
	 * @phpstan-param callable(ChannelEvent,Conversation):array{known:bool,open:list<array{author:string,kind:string,body:string,delivery:string}>,card:bool} $evidence
	 * @phpstan-param callable(Conversation,Conversation):void $halted
	 */
	public function __construct(
		private readonly ConversationStore $store,
		callable $lock,
		callable $evidence,
		private readonly Clock $clock,
		callable $halted
	) {
		$this->lock     = Closure::fromCallable( $lock );
		$this->evidence = Closure::fromCallable( $evidence );
		$this->halted   = Closure::fromCallable( $halted );
	}

	/**
	 * Concilia el hecho y, si es un eco ajeno, detiene el hilo.
	 *
	 * @param ChannelEvent    $item Acuse o eco ya reclamado.
	 * @param callable():void $reconcile Conciliación de acuses. Va después del bloqueo para no cruzarse con el envío en curso.
	 */
	public function handle( ChannelEvent $item, callable $reconcile ): void {
		if ( 'message.echo' !== $item->kind ) {
			$reconcile();
			return;
		}
		$locked = ( $this->lock )( $item );
		$reconcile();
		if ( null === $locked ) {
			return;
		}
		$facts  = ( $this->evidence )( $item, $locked );
		$reason = NativeEcho::reason( $facts['known'], $item->metadata['echo_text'] ?? null, $item->metadata['attachment_type'] ?? null, $facts['open'], $facts['card'] );
		if ( null === $reason ) {
			return;
		}
		$thread = $this->store->get( $locked->id, $locked->team_id );
		if ( null === $thread ) {
			return;
		}
		$next = $thread->halt( $reason, $item->event->occurred_at, $this->clock->now() );
		if ( $next === $thread ) {
			return;
		}
		$this->store->save( $next, $thread->version );
		( $this->halted )( $thread, $next );
	}
}
