<?php
/**
 * Estado del hilo y reglas de propiedad.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;

/** Hilo de atención con propietario exclusivo y control de concurrencia. */
final readonly class Conversation {
	/**
	 * Reconstruye un hilo validando propiedad y relojes.
	 *
	 * @param string                 $id              ID del hilo.
	 * @param string                 $identity_id     Identidad del canal.
	 * @param int                    $team_id         Equipo propietario.
	 * @param ConversationState      $state           Estado actual.
	 * @param int|null               $owner_id        Agente asignado.
	 * @param int                    $version         Versión de escritura.
	 * @param int                    $generation      Generación del bot.
	 * @param int                    $sequence_no     Última posición.
	 * @param string|null            $reason          Motivo de espera.
	 * @param DateTimeImmutable|null $waiting_since   Inicio de espera.
	 * @param DateTimeImmutable|null $resolved_at     Resolución.
	 * @throws InvalidArgumentException Si el estado almacenado es incoherente.
	 */
	public function __construct(
		public string $id,
		public string $identity_id,
		public int $team_id,
		public ConversationState $state = ConversationState::Bot,
		public ?int $owner_id = null,
		public int $version = 1,
		public int $generation = 1,
		public int $sequence_no = 0,
		public ?string $reason = null,
		public ?DateTimeImmutable $waiting_since = null,
		public ?DateTimeImmutable $resolved_at = null
	) {
		if ( '' === trim( $id ) || '' === trim( $identity_id ) || $team_id < 1 || $version < 1 || $generation < 1 || $sequence_no < 0 ) {
			throw new InvalidArgumentException( 'invalid_thread' );
		}
		if ( ( ConversationState::Human === $state ) !== ( null !== $owner_id ) || ( null !== $owner_id && $owner_id < 1 ) ) {
			throw new InvalidArgumentException( 'invalid_owner' );
		}
		if ( ( ConversationState::Waiting === $state ) !== ( null !== $waiting_since ) || ( ConversationState::Resolved === $state ) !== ( null !== $resolved_at ) ) {
			throw new InvalidArgumentException( 'invalid_thread_clock' );
		}
		if ( ConversationState::Waiting === $state && ( null === $reason || '' === trim( $reason ) || strlen( $reason ) > 64 ) ) {
			throw new InvalidArgumentException( 'invalid_reason' );
		}
	}

	/**
	 * Inicia una sola espera por traspaso.
	 *
	 * @param string            $reason Motivo de derivación.
	 * @param DateTimeImmutable $now    Inicio de espera.
	 * @return self Hilo en espera.
	 * @throws DomainException Si el estado no permite derivar.
	 * @throws InvalidArgumentException Si el motivo es inválido.
	 */
	public function request_human( string $reason, DateTimeImmutable $now ): self {
		if ( ConversationState::Waiting === $this->state ) {
			return $this;
		}
		if ( ConversationState::Bot !== $this->state ) {
			throw new DomainException( 'invalid_transition' );
		}
		if ( '' === trim( $reason ) || strlen( $reason ) > 64 ) {
			throw new InvalidArgumentException( 'invalid_reason' );
		}
		return $this->transition( ConversationState::Waiting, null, $reason, $now );
	}

	/**
	 * Asigna un hilo disponible a una persona.
	 *
	 * @param int $agent_id Agente autorizado por el adaptador.
	 * @return self Hilo asignado.
	 * @throws DomainException Si ya existe propietario o el estado no permite tomarlo.
	 * @throws InvalidArgumentException Si falta un agente válido.
	 */
	public function take( int $agent_id ): self {
		if ( $agent_id < 1 ) {
			throw new InvalidArgumentException( 'invalid_owner' );
		}
		if ( ! in_array( $this->state, array( ConversationState::Bot, ConversationState::Waiting ), true ) ) {
			throw new DomainException( 'thread_already_owned' );
		}
		return $this->transition( ConversationState::Human, $agent_id, $this->service_reason() );
	}

	/**
	 * Cambia la persona responsable e invalida las respuestas en vuelo.
	 *
	 * @param int $agent_id Nuevo propietario autorizado.
	 * @return self Hilo reasignado.
	 * @throws DomainException Si el hilo no tiene propietario.
	 * @throws InvalidArgumentException Si falta un agente válido.
	 */
	public function assign( int $agent_id ): self {
		if ( $agent_id < 1 ) {
			throw new InvalidArgumentException( 'invalid_owner' );
		}
		if ( ConversationState::Human !== $this->state ) {
			throw new DomainException( 'invalid_transition' );
		}
		return $agent_id === $this->owner_id ? $this : $this->transition( ConversationState::Human, $agent_id, $this->service_reason() );
	}

	/** La solicitud sigue pendiente hasta que se resuelve o se devuelve al bot. */
	public function service_reason(): ?string {
		return in_array( $this->reason, array( 'bsc_consult', 'bsc_special', 'bsc_invima', 'bsc_pickup', 'bsc_transfer' ), true ) ? $this->reason : null;
	}

	/**
	 * Devuelve el hilo al bot a partir de la siguiente entrada.
	 *
	 * @return self Hilo disponible para el próximo evento.
	 * @throws DomainException Si el hilo no está atendido.
	 */
	public function resume(): self {
		if ( ConversationState::Human !== $this->state ) {
			throw new DomainException( 'invalid_transition' );
		}
		return $this->transition( ConversationState::Bot, null, 'awaiting_event' );
	}

	/**
	 * Finaliza la atención y libera al propietario.
	 *
	 * @param DateTimeImmutable $now Instante de resolución.
	 * @return self Hilo resuelto.
	 * @throws DomainException Si el hilo no está atendido.
	 */
	public function resolve( DateTimeImmutable $now ): self {
		if ( ConversationState::Human !== $this->state ) {
			throw new DomainException( 'invalid_transition' );
		}
		return $this->transition( ConversationState::Resolved, null, null, null, $now );
	}

	/**
	 * Conserva el historial y exige una entrada válida para responder.
	 *
	 * @param DateTimeImmutable|null $now Instante de la entrada. Con él, un hilo respondido desde la app del canal tras resolverse
	 *                                    vuelve a una persona y no al bot.
	 * @return self Hilo reabierto para una entrada legítima.
	 * @throws DomainException Si el hilo no está resuelto.
	 */
	public function reopen( ?DateTimeImmutable $now = null ): self {
		if ( ConversationState::Resolved !== $this->state ) {
			throw new DomainException( 'invalid_transition' );
		}
		if ( null !== $now && NativeEcho::is_reason( $this->reason ) ) {
			return $this->transition( ConversationState::Waiting, null, $this->reason, $now );
		}
		return $this->transition( ConversationState::Bot, null, 'awaiting_event' );
	}

	/**
	 * Detiene la automatización porque alguien respondió desde la aplicación del canal.
	 *
	 * Con bot pasa a espera. En espera conserva motivo y reloj y solo anula las salidas pendientes. Con propietaria no cambia.
	 * Resuelto sigue resuelto y queda marcado, salvo que la respuesta sea anterior a la resolución.
	 *
	 * @param string            $reason     Motivo de `NativeEcho`.
	 * @param DateTimeImmutable $replied_at Hora de la respuesta según el canal.
	 * @param DateTimeImmutable $now        Instante local.
	 * @return self El mismo hilo si no hay nada que detener.
	 * @throws InvalidArgumentException Si el motivo no es de un eco.
	 */
	public function halt( string $reason, DateTimeImmutable $replied_at, DateTimeImmutable $now ): self {
		if ( ! NativeEcho::is_reason( $reason ) ) {
			throw new InvalidArgumentException( 'invalid_reason' );
		}
		if ( ConversationState::Bot === $this->state ) {
			return $this->transition( ConversationState::Waiting, null, $reason, $now );
		}
		if ( ConversationState::Human === $this->state || NativeEcho::is_reason( $this->reason ) ) {
			return $this;
		}
		if ( ConversationState::Waiting === $this->state ) {
			return $this->transition( ConversationState::Waiting, null, $this->reason, $this->waiting_since );
		}
		return $replied_at <= $this->resolved_at ? $this : $this->transition( ConversationState::Resolved, null, $reason, null, $this->resolved_at );
	}

	/**
	 * Descarta turnos calculados con un estado anterior.
	 *
	 * @param int $generation Generación capturada al iniciar el trabajo.
	 * @param int $version Versión del hilo que se usó para calcular la respuesta.
	 * @return bool Si el trabajo sigue autorizado por estado, versión y generación.
	 */
	public function accepts_bot_reply( int $generation, int $version ): bool {
		return ConversationState::Bot === $this->state && null === $this->reason &&
			$generation === $this->generation && $version === $this->version;
	}

	/**
	 * Registra una entrada legítima después de devolver o reabrir el hilo.
	 *
	 * @return self Hilo habilitado para el evento entrante.
	 */
	public function receive_event(): self {
		if ( ConversationState::Bot !== $this->state || 'awaiting_event' !== $this->reason ) {
			return $this;
		}
		return new self( $this->id, $this->identity_id, $this->team_id, $this->state, null, $this->version + 1, $this->generation, $this->sequence_no );
	}

	/**
	 * Comprueba quién puede responder desde el equipo.
	 *
	 * @param int $agent_id Agente interno.
	 * @return bool Si el agente es propietario del hilo.
	 */
	public function owned_by( int $agent_id ): bool {
		return ConversationState::Human === $this->state && $agent_id > 0 && $agent_id === $this->owner_id;
	}

	/**
	 * Impide sobrescribir una edición concurrente.
	 *
	 * @param int $expected Versión esperada por quien escribe.
	 * @return void
	 * @throws DomainException Si la escritura quedó obsoleta.
	 */
	public function assert_version( int $expected ): void {
		if ( $expected !== $this->version ) {
			throw new DomainException( 'stale_thread' );
		}
	}

	/**
	 * Reserva la siguiente posición para un mensaje.
	 *
	 * @return self Hilo con nueva versión y secuencia.
	 */
	public function next_message(): self {
		return new self( $this->id, $this->identity_id, $this->team_id, $this->state, $this->owner_id, $this->version + 1, $this->generation, $this->sequence_no + 1, $this->reason, $this->waiting_since, $this->resolved_at );
	}

	/**
	 * Cambia el estado e invalida los trabajos de la generación anterior.
	 *
	 * @param ConversationState      $state         Nuevo estado.
	 * @param int|null               $owner_id      Nuevo agente.
	 * @param string|null            $reason        Motivo de espera.
	 * @param DateTimeImmutable|null $waiting_since Inicio de espera.
	 * @param DateTimeImmutable|null $resolved_at   Resolución.
	 * @return self Nueva revisión del hilo.
	 */
	private function transition( ConversationState $state, ?int $owner_id = null, ?string $reason = null, ?DateTimeImmutable $waiting_since = null, ?DateTimeImmutable $resolved_at = null ): self {
		return new self( $this->id, $this->identity_id, $this->team_id, $state, $owner_id, $this->version + 1, $this->generation + 1, $this->sequence_no, $reason, $waiting_since, $resolved_at );
	}
}
