<?php
/**
 * Respuesta de una asesora al cliente.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use InvalidArgumentException;

/** Guarda una respuesta y su intención de envío en la misma transacción. */
final class SendReply {
	/**
	 * Verificación de acceso al hilo.
	 *
	 * @var Closure(int,string,int,int,string,?int):bool
	 */
	private Closure $allows;

	/**
	 * Registro de la salida autorizada.
	 *
	 * @var Closure(Conversation):void
	 */
	private Closure $enqueue;

	/**
	 * Recibe la transacción y las políticas de la bandeja.
	 *
	 * @param ConversationStore                             $store Historial condicional.
	 * @param UnitOfWork                                    $work Transacción compartida.
	 * @param callable(int,string,int,int,string,?int):bool $allows Política vigente.
	 * @param callable(Conversation):void                   $enqueue Persiste el trabajo sin transporte.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		callable $allows,
		callable $enqueue,
		private readonly ?Closure $validate_private = null
	) {
		$this->allows  = Closure::fromCallable( $allows );
		$this->enqueue = Closure::fromCallable( $enqueue );
	}

	/**
	 * Registra texto pendiente de entrega.
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param string $id Hilo.
	 * @param int    $version Versión esperada.
	 * @param int    $account Cuenta verificada por el servidor.
	 * @param string $channel Canal verificado por el servidor.
	 * @param string $text Texto de la respuesta.
	 */
	public function handle( Actor $actor, string $id, int $version, int $account, string $channel, #[\SensitiveParameter] string $text ): Message {
		return $this->work->run_or_join(
			function () use ( $actor, $id, $version, $account, $channel, $text ): Message {
				$thread = $this->store->get( $id, $actor->team_id );
				if ( null === $thread ) {
					throw new DomainException( 'thread_not_found' );
				}
				if ( ! ( $this->allows )( $actor->id, 'bsc_chat_reply', $account, $actor->team_id, $channel, $thread->owner_id )
					|| ConversationState::Human !== $thread->state || $actor->id !== $thread->owner_id ) {
					throw new DomainException( 'forbidden' );
				}
				$thread->assert_version( $version );
				self::validate_text( $text );
				if ( null !== $this->validate_private && ! ( $this->validate_private )( $text, $thread->id, $channel, $thread->service_reason() ) ) {
					throw new InvalidArgumentException( 'invalid_text' );
				}
				$message = new Message( $thread->sequence_no + 1, 'agent', 'text', $text, Delivery::Pending, $actor->id );
				$next    = $this->store->append( $id, $actor->team_id, $message, $version );
				( $this->enqueue )( $next );
				return $message;
			}
		);
	}

	/**
	 * Acepta texto UTF-8 de hasta 2000 caracteres sin etiquetas ni controles.
	 *
	 * @param string $text Texto recibido.
	 * @throws InvalidArgumentException Si el texto es inválido.
	 */
	public static function validate_text( #[\SensitiveParameter] string $text ): void {
		if ( '' === trim( $text ) || strlen( $text ) > 8000 || 1 !== preg_match( '/^.{1,2000}$/usD', $text )
			|| preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|<\/?[a-zA-Z][^>]*>/u', $text ) ) {
			throw new InvalidArgumentException( 'invalid_text' );
		}
	}
}
