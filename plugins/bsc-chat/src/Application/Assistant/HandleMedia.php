<?php
/**
 * Tratamiento de mensajes que no son texto.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\MediaKind;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;
use Closure;

/** Responde con texto aprobado y pasa el hilo a una persona; nunca lee el contenido multimedia. */
final class HandleMedia {
	/**
	 * Obtiene el texto aprobado por clave.
	 *
	 * @var Closure(string):string
	 */
	private Closure $reply;
	/**
	 * Comprueba la autorización del canal.
	 *
	 * @var Closure(Conversation):bool
	 */
	private Closure $enabled;
	/**
	 * Registra la salida de cortesía ligada al evento entrante.
	 *
	 * @var Closure(Conversation,string):void
	 */
	private Closure $enqueue;
	/**
	 * Avisa al equipo del traspaso.
	 *
	 * @var Closure(Conversation):void
	 */
	private Closure $notify;

	/**
	 * Recibe puertos y escrituras locales compartidas.
	 *
	 * @param ConversationStore                  $store Historial condicional.
	 * @param UnitOfWork                         $work Transacción compartida.
	 * @param Clock                              $clock Reloj.
	 * @param callable(string):string            $reply Texto aprobado por clave.
	 * @param callable(Conversation):bool        $enabled Interruptor vigente.
	 * @param callable(Conversation,string):void $enqueue Persiste la cortesía tras el traspaso, con el evento entrante.
	 * @param callable(Conversation):void        $notify Persiste aviso privado.
	 * @param bool                               $automatic Habilita envío automático autorizado.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		private readonly Clock $clock,
		callable $reply,
		callable $enabled,
		callable $enqueue,
		callable $notify,
		private readonly bool $automatic = false
	) {
		$this->reply   = Closure::fromCallable( $reply );
		$this->enabled = Closure::fromCallable( $enabled );
		$this->enqueue = Closure::fromCallable( $enqueue );
		$this->notify  = Closure::fromCallable( $notify );
	}

	/**
	 * Procesa un mensaje no textual con la revisión capturada al encolar.
	 *
	 * @param string    $id Hilo verificado.
	 * @param int       $team Equipo verificado.
	 * @param int       $generation Generación al encolar.
	 * @param int       $version Versión al encolar.
	 * @param MediaKind $kind Clase del contenido recibido.
	 * @param string    $event Evento entrante de multimedia ya procesado, al que se liga la cortesía.
	 * @return string Resultado ignorado, descartado, derivado, sugerido o pendiente.
	 */
	public function handle( string $id, int $team, int $generation, int $version, MediaKind $kind, string $event ): string {
		// Un sticker o una reacción no piden nada: ni respuesta ni traspaso ni escritura.
		if ( ! $kind->needs_human() ) {
			return 'ignored';
		}
		$thread = $this->store->get( $id, $team );
		if ( null === $thread || ! $thread->accepts_bot_reply( $generation, $version ) || ! ( $this->enabled )( $thread ) ) {
			return 'discarded';
		}
		$key = $kind->reply_key();
		try {
			$text = null === $key ? null : ( $this->reply )( $key );
		} catch ( \Throwable $error ) {
			// Sin texto aprobado el hilo igual pasa a una persona, sin inventar respuesta.
			$text = null;
		}
		if ( null !== $text && ( '' === trim( $text ) || strlen( $text ) > 7900 || 1 !== preg_match( '/^.{1,1988}$/usD', $text ) || preg_match( '/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $text ) ) ) {
			$text = null;
		}
		return $this->work->run(
			function () use ( $id, $team, $generation, $version, $kind, $text, $event ): string {
				$current = $this->store->get( $id, $team );
				// Una segunda entrega o una toma humana en curso no repiten la respuesta.
				if ( null === $current || ! $current->accepts_bot_reply( $generation, $version ) || ! ( $this->enabled )( $current ) ) {
					return 'discarded';
				}
				$send = null !== $text && $this->automatic;
				if ( $send ) {
					$current = $this->store->append( $id, $team, new Message( $current->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $current->version );
				} elseif ( null !== $text ) {
					$current = $this->store->append( $id, $team, new Message( $current->sequence_no + 1, 'system', 'event', 'Sugerencia: ' . $text, Delivery::Internal ), $current->version );
				}
				$next = $current->request_human( $kind->reason(), $this->clock->now() );
				$this->store->save( $next, $current->version );
				if ( $send ) {
					// La generación nueva ya está guardada: la cortesía se liga a ella y al evento entrante.
					( $this->enqueue )( $next, $event );
				}
				( $this->notify )( $next );
				return $send ? 'pending' : ( null !== $text ? 'suggested' : 'handoff' );
			}
		);
	}
}
