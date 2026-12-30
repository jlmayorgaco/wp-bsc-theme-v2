<?php
/**
 * Transferencias y propiedad de conversaciones.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use InvalidArgumentException;

/** Coordina cambios de propiedad dentro de una transacción. */
final class Transfer {
	/**
	 * Aviso privado de espera.
	 *
	 * @var Closure(Conversation):void
	 */
	private Closure $notify;

	/**
	 * Permiso sobre el canal y el equipo.
	 *
	 * @var Closure(int,string,int,int,string,?int):bool
	 */
	private Closure $allows;

	/**
	 * Permiso para tomar el hilo.
	 *
	 * @var Closure(int,int,int,string,string,?int):bool
	 */
	private Closure $can_take;

	/**
	 * Permiso para reasignar el hilo.
	 *
	 * @var Closure(int,int,int,int,string):bool
	 */
	private Closure $can_assign;

	/**
	 * Recibe las políticas de acceso y la unidad de trabajo del equipo.
	 *
	 * @param ConversationStore                             $store Historial con escritura condicional.
	 * @param UnitOfWork                                    $work Transacción compartida.
	 * @param callable(int,string,int,int,string,?int):bool $allows Autorización vigente.
	 * @param callable(int,int,int,string,string,?int):bool $can_take Autorización de toma.
	 * @param callable(int,int,int,int,string):bool         $can_assign Autorización de asignación.
	 * @param Clock                                         $clock Reloj UTC.
	 * @param callable(Conversation):void                   $notify Aviso privado persistido en la transacción, sin envío externo.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		callable $allows,
		callable $can_take,
		callable $can_assign,
		private readonly Clock $clock,
		callable $notify
	) {
		$this->allows     = Closure::fromCallable( $allows );
		$this->can_take   = Closure::fromCallable( $can_take );
		$this->can_assign = Closure::fromCallable( $can_assign );
		$this->notify     = Closure::fromCallable( $notify );
	}

	/**
	 * Toma un hilo disponible.
	 *
	 * @param Actor  $actor Actor autenticado.
	 * @param string $id Hilo.
	 * @param int    $version Versión esperada.
	 * @param int    $account Cuenta obtenida del hilo por el servidor.
	 * @param string $channel Canal obtenido del hilo por el servidor.
	 */
	public function take( Actor $actor, string $id, int $version, int $account, string $channel ): Conversation {
		return $this->change( $actor, $id, $version, $account, $channel, 'take' );
	}

	/**
	 * Solicita ayuda privada para la generación de espera.
	 *
	 * @param Actor  $actor Actor autenticado.
	 * @param string $id Hilo.
	 * @param int    $version Versión esperada.
	 * @param int    $account Cuenta verificada por el servidor.
	 * @param string $channel Canal verificado por el servidor.
	 * @param string $reason Código interno de motivo.
	 */
	public function request( Actor $actor, string $id, int $version, int $account, string $channel, string $reason ): Conversation {
		return $this->change( $actor, $id, $version, $account, $channel, 'request', $reason );
	}

	/**
	 * Reasigna dentro del equipo mediante permiso de supervisor.
	 *
	 * @param Actor  $actor Supervisor autenticado.
	 * @param string $id Hilo.
	 * @param int    $version Versión esperada.
	 * @param int    $account Cuenta verificada por el servidor.
	 * @param string $channel Canal verificado por el servidor.
	 * @param int    $target Nuevo agente.
	 */
	public function assign( Actor $actor, string $id, int $version, int $account, string $channel, int $target ): Conversation {
		return $this->change( $actor, $id, $version, $account, $channel, 'assign', null, $target );
	}

	/**
	 * Devuelve el hilo al bot tras una entrada legítima.
	 *
	 * @param Actor  $actor Actor autenticado.
	 * @param string $id Hilo.
	 * @param int    $version Versión esperada.
	 * @param int    $account Cuenta verificada por el servidor.
	 * @param string $channel Canal verificado por el servidor.
	 */
	public function resume( Actor $actor, string $id, int $version, int $account, string $channel ): Conversation {
		return $this->change( $actor, $id, $version, $account, $channel, 'resume' );
	}

	/**
	 * Resuelve un hilo atendido.
	 *
	 * @param Actor  $actor Actor autenticado.
	 * @param string $id Hilo.
	 * @param int    $version Versión esperada.
	 * @param int    $account Cuenta verificada por el servidor.
	 * @param string $channel Canal verificado por el servidor.
	 */
	public function resolve( Actor $actor, string $id, int $version, int $account, string $channel ): Conversation {
		return $this->change( $actor, $id, $version, $account, $channel, 'resolve' );
	}

	/**
	 * Atiende una petición del cliente o una derivación del bot ya autenticada por el receptor.
	 * La identidad, equipo y versión se toman del turno recibido.
	 *
	 * @param Conversation $turn Hilo del turno.
	 * @param string       $reason Motivo de derivación validado por la aplicación.
	 * @throws InvalidArgumentException Si el motivo no es un código interno.
	 */
	public function request_from_turn( Conversation $turn, string $reason ): Conversation {
		if ( ! preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $reason ) ) {
			throw new InvalidArgumentException( 'invalid_reason' );
		}
		return $this->work->run_or_join(
			function () use ( $turn, $reason ): Conversation {
				$current = $this->store->get( $turn->id, $turn->team_id );
				if ( null === $current || $current->identity_id !== $turn->identity_id ) {
					throw new DomainException( 'thread_not_found' );
				}
				if ( ConversationState::Bot !== $current->state ) {
					return $current;
				}
				$current->assert_version( $turn->version );
				$waiting = $current->request_human( $reason, $this->clock->now() );
				$this->store->save( $waiting, $current->version );
				( $this->notify )( $waiting );
				return $waiting;
			}
		);
	}

	/**
	 * Aplica autorización, versión y transición dentro del límite transaccional.
	 *
	 * @param Actor       $actor Actor autenticado.
	 * @param string      $id Hilo.
	 * @param int         $version Versión esperada.
	 * @param int         $account Cuenta verificada.
	 * @param string      $channel Canal verificado.
	 * @param string      $action Operación interna.
	 * @param string|null $reason Motivo interno.
	 * @param int|null    $target Nuevo responsable.
	 */
	private function change( Actor $actor, string $id, int $version, int $account, string $channel, string $action, ?string $reason = null, ?int $target = null ): Conversation {
		return $this->work->run_or_join(
			function () use ( $actor, $id, $version, $account, $channel, $action, $reason, $target ): Conversation {
				$thread = $this->store->get( $id, $actor->team_id );
				if ( null === $thread ) {
					throw new DomainException( 'thread_not_found' );
				}
				if ( 'assign' === $action ) {
					$allowed = null !== $target && ( $this->can_assign )( $actor->id, $target, $account, $actor->team_id, $channel );
				} elseif ( 'take' === $action || ( 'request' === $action && null === $thread->owner_id ) ) {
					// En una espera repetida puede consultar quien tenga permiso para tomar.
					$stale_take = 'take' === $action && $thread->version !== $version;
					$allowed    = ( $this->can_take )( $actor->id, $account, $actor->team_id, $channel, $stale_take ? 'waiting' : $thread->state->value, $stale_take ? null : $thread->owner_id );
				} else {
					$allowed = ( $this->allows )( $actor->id, 'bsc_chat_reply', $account, $actor->team_id, $channel, $thread->owner_id );
				}
				if ( ! $allowed ) {
					throw new DomainException( 'forbidden' );
				}
				$thread->assert_version( $version );
				if ( 'request' === $action ) {
					if ( null === $reason || ! preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $reason ) ) {
						throw new InvalidArgumentException( 'invalid_reason' );
					}
					if ( ConversationState::Waiting === $thread->state ) {
						return $thread;
					}
					if ( ConversationState::Human === $thread->state ) {
						$next = new Conversation( $thread->id, $thread->identity_id, $thread->team_id, ConversationState::Waiting, null, $version + 1, $thread->generation + 1, $thread->sequence_no, $reason, $this->clock->now() );
					} else {
						$next = $thread->request_human( $reason, $this->clock->now() );
					}
				} elseif ( 'take' === $action ) {
					$next = $thread->take( $actor->id );
				} elseif ( 'assign' === $action && null !== $target ) {
					$next = $thread->assign( $target );
				} elseif ( 'resume' === $action ) {
					$next = $thread->resume();
				} else {
					$next = $thread->resolve( $this->clock->now() );
				}
				if ( $next === $thread ) {
					return $thread;
				}
				$this->store->save( $next, $version, $actor->id );
				if ( ConversationState::Waiting === $next->state ) {
					( $this->notify )( $next );
				}
				return $next;
			}
		);
	}
}
