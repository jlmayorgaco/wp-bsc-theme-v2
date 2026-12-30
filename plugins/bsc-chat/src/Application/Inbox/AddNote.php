<?php
/**
 * Nota privada de una asesora.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;

/** Guarda una nota interna sin crear trabajos de transporte. */
final class AddNote {
	/**
	 * Verificación de acceso al hilo.
	 *
	 * @var Closure(int,string,int,int,string,?int):bool
	 */
	private Closure $allows;

	/**
	 * Recibe la transacción y las políticas de la bandeja.
	 *
	 * @param ConversationStore                             $store Historial condicional.
	 * @param UnitOfWork                                    $work Transacción compartida.
	 * @param callable(int,string,int,int,string,?int):bool $allows Política vigente.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		callable $allows
	) {
		$this->allows = Closure::fromCallable( $allows );
	}

	/**
	 * Registra texto visible exclusivamente para el equipo.
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param string $id Hilo.
	 * @param int    $version Versión esperada.
	 * @param int    $account Cuenta verificada por el servidor.
	 * @param string $channel Canal verificado por el servidor.
	 * @param string $text Texto de la nota.
	 */
	public function handle( Actor $actor, string $id, int $version, int $account, string $channel, #[\SensitiveParameter] string $text ): Message {
		return $this->work->run_or_join(
			function () use ( $actor, $id, $version, $account, $channel, $text ): Message {
				$thread = $this->store->get( $id, $actor->team_id );
				if ( null === $thread ) {
					throw new DomainException( 'thread_not_found' );
				}
				if ( ! ( $this->allows )( $actor->id, 'bsc_chat_notes', $account, $actor->team_id, $channel, $thread->owner_id )
					|| ConversationState::Human !== $thread->state || $actor->id !== $thread->owner_id ) {
					throw new DomainException( 'forbidden' );
				}
				$thread->assert_version( $version );
				SendReply::validate_text( $text );
				$message = new Message( $thread->sequence_no + 1, 'agent', 'note', $text, Delivery::Internal, $actor->id );
				$this->store->append( $id, $actor->team_id, $message, $version );
				return $message;
			}
		);
	}
}
