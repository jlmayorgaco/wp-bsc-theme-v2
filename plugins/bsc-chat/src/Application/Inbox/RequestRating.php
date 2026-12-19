<?php
/**
 * Solicitud de calificación al resolver un hilo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Rating;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DateTimeImmutable;
use DomainException;
use UnexpectedValueException;

/** Decide, sin modelo, si se pide una calificación y registra la respuesta. */
final class RequestRating {
	public const REQUESTED = 'requested';

	/**
	 * Hechos del hilo que solo el adaptador conoce.
	 *
	 * @var Closure(\BSC\Chat\Domain\Inbox\Conversation):array{channel:string,account:string,sender:string,last_inbound:?DateTimeImmutable,opted_out:bool,open_complaint:bool}
	 */
	private Closure $facts;

	/**
	 * Reserva atómica de la única solicitud del hilo.
	 *
	 * @var Closure(\BSC\Chat\Domain\Inbox\Conversation,DateTimeImmutable):bool
	 */
	private Closure $reserve;

	/**
	 * Persiste el mensaje y su trabajo de envío.
	 *
	 * @var Closure(\BSC\Chat\Domain\Inbox\Conversation):void
	 */
	private Closure $enqueue;

	/**
	 * Guarda la primera respuesta del hilo.
	 *
	 * @var Closure(\BSC\Chat\Domain\Inbox\Conversation,Rating,DateTimeImmutable):string
	 */
	private Closure $record;

	/**
	 * Recibe los puertos y los adaptadores de persistencia.
	 *
	 * @param ConversationStore $store Historial del hilo.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param WindowStatus      $window Ventana de 24 horas calculada con el puerto ChannelPolicy.
	 * @param Clock             $clock Reloj UTC.
	 * @param callable          $facts Canal, ventana, contacto y reclamo del hilo.
	 * @param callable          $reserve Devuelve false si el hilo ya tiene una solicitud.
	 * @param callable          $enqueue Registra el mensaje de calificación en la misma transacción.
	 * @param callable          $record Devuelve recorded, duplicate o not_requested.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		private readonly WindowStatus $window,
		private readonly Clock $clock,
		callable $facts,
		callable $reserve,
		callable $enqueue,
		callable $record
	) {
		$this->facts   = Closure::fromCallable( $facts );
		$this->reserve = Closure::fromCallable( $reserve );
		$this->enqueue = Closure::fromCallable( $enqueue );
		$this->record  = Closure::fromCallable( $record );
	}

	/**
	 * Pide la calificación de un hilo ya resuelto. Repetirla no duplica la solicitud.
	 *
	 * @param string $id Hilo.
	 * @param int    $team Equipo verificado por el servidor.
	 * @return string requested o el motivo por el que no se pide.
	 * @throws DomainException Si el hilo no existe.
	 */
	public function request( string $id, int $team ): string {
		return $this->work->run_or_join(
			function () use ( $id, $team ): string {
				$thread = $this->store->get( $id, $team );
				if ( null === $thread ) {
					throw new DomainException( 'thread_not_found' );
				}
				if ( ConversationState::Resolved !== $thread->state ) {
					return 'not_resolved';
				}
				$facts = ( $this->facts )( $thread );
				if ( $facts['open_complaint'] ) {
					return 'open_complaint';
				}
				if ( $facts['opted_out'] ) {
					return 'opted_out';
				}
				$status = $this->window->for_thread( $facts['channel'], $facts['account'], $facts['sender'], $facts['last_inbound'] );
				if ( 'text' !== $status['can_send'] ) {
					return 'outside_window';
				}
				if ( ! ( $this->reserve )( $thread, $this->clock->now() ) ) {
					return 'already_requested';
				}
				// Si el envío no queda registrado se revierte también la reserva.
				( $this->enqueue )( $thread );
				return self::REQUESTED;
			}
		);
	}

	/**
	 * Registra la respuesta de un toque. Solo cuenta la primera.
	 *
	 * @param string $id Hilo.
	 * @param int    $team Equipo verificado por el servidor.
	 * @param string $payload Carga del botón.
	 * @return string recorded, duplicate o not_requested.
	 * @throws DomainException Si el hilo no existe.
	 * @throws \InvalidArgumentException Si la carga no es una de las cinco cerradas.
	 * @throws UnexpectedValueException Si el adaptador devuelve un resultado fuera de la lista.
	 */
	public function answer( string $id, int $team, string $payload ): string {
		$rating = Rating::from_payload( $payload );
		return $this->work->run_or_join(
			function () use ( $id, $team, $rating ): string {
				$thread = $this->store->get( $id, $team );
				if ( null === $thread ) {
					throw new DomainException( 'thread_not_found' );
				}
				$result = ( $this->record )( $thread, $rating, $this->clock->now() );
				if ( ! in_array( $result, array( 'recorded', 'duplicate', 'not_requested' ), true ) ) {
					throw new UnexpectedValueException( 'invalid_rating_result' );
				}
				return $result;
			}
		);
	}
}
