<?php
/**
 * Entrega del aviso de cupo de la lista de espera.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Workshops;

use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use Throwable;

/**
 * Lleva un aviso ya agendado hasta el hilo: pide a `NotifySeats` la última comprobación (permiso, baja, ventana, cupo y un solo
 * aviso por persona y taller), escribe el texto aprobado como mensaje pendiente del bot y lo encola. La entrega real (ventana,
 * pausa del canal, política de contacto) la vuelve a decidir `DeliverMessage` justo antes de enviar.
 *
 * Reglas:
 * - Lo que `before_send` no autoriza no sale y deja su motivo en el libro (`window_closed`, `template_not_approved`, `withdrawn`...).
 * - Escribir el mensaje y encolarlo van en una sola transacción; después se cierra la reserva (`sent`). Si no se pudo escribir, la
 *   reserva se devuelve y el aviso sigue agendado. Un envío incierto queda reservado: nadie lo repite hasta que alguien concilie.
 * - Nunca reserva ni cobra: el texto es el aprobado y dice que no se aparta cupo.
 */
final class DeliverSeatNotice {
	public const SENT      = 'sent';
	public const NOT_SENT  = 'not_sent';
	public const FAILED    = 'failed';
	private const ATTEMPTS = 3;

	/**
	 * Reúne la lista de espera y la entrega.
	 *
	 * @param NotifySeats       $seats Lista de espera.
	 * @param ConversationStore $threads Historial.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param Clock             $clock Reloj UTC.
	 * @param Closure           $enqueue Entrega duradera del mensaje del bot: recibe el hilo ya actualizado.
	 * @param Closure           $note Deja el último intento en el libro: `fn(array $scope, string $id, string $status, string $reason, int $at)`.
	 * @param Closure|null      $template Envío por plantilla aprobada, solo fuera de la ventana de WhatsApp: `fn(array $scope, string $thread, string $name, array $variables): string`
	 *                          que devuelve `sent`, `failed` o `uncertain`. Sin él, un aviso que exige plantilla no sale.
	 */
	public function __construct(
		private readonly NotifySeats $seats,
		private readonly ConversationStore $threads,
		private readonly UnitOfWork $work,
		private readonly Clock $clock,
		private readonly Closure $enqueue,
		private readonly Closure $note,
		private readonly ?Closure $template = null
	) {}

	/**
	 * Intenta entregar el aviso de una espera. Se puede repetir sin duplicar.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $id Espera.
	 * @return array{status:string,reason:string}
	 */
	public function handle( array $scope, string $id ): array {
		$result = $this->seats->before_send( $scope, $id );
		if ( 'send' !== $result['status'] ) {
			return $this->noted( $scope, $id, self::NOT_SENT, (string) $result['reason'] );
		}
		$thread = (string) $result['thread_id'];
		$text   = (string) $result['text'];
		if ( 'template' === ( $result['via'] ?? 'text' ) ) {
			return $this->by_template( $scope, $id, $result, $thread, $text );
		}
		try {
			for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
				$read = $this->threads->get( $thread, $scope['team'] );
				if ( null === $read ) {
					break;
				}
				try {
					$this->work->run(
						function () use ( $read, $thread, $scope, $text ): void {
							$next = $this->threads->append( $thread, $scope['team'], new Message( $read->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $read->version );
							( $this->enqueue )( $next );
						}
					);
					$this->seats->finished( $result, 'sent' );
					return $this->noted( $scope, $id, self::SENT, 'queued' );
				} catch ( DomainException ) {
					continue;
				}
			}
		} catch ( Throwable ) {
			// Cae a la devolución de la reserva.
			unset( $try );
		}
		$this->seats->finished( $result, 'failed' );
		return $this->noted( $scope, $id, self::FAILED, 'not_queued' );
	}

	/**
	 * Sale por la plantilla aprobada: la clienta escribió hace más de 24 h, así que un texto libre no puede salir.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Espera.
	 * @param array<string,mixed>                        $result Resultado de `before_send`.
	 * @param string                                     $thread Hilo.
	 * @param string                                     $text Texto aprobado, para el historial.
	 * @return array{status:string,reason:string}
	 */
	private function by_template( array $scope, string $id, array $result, string $thread, string $text ): array {
		if ( null === $this->template ) {
			$this->seats->finished( $result, 'aborted' );
			return $this->noted( $scope, $id, self::NOT_SENT, 'template_not_approved' );
		}
		try {
			$outcome = ( $this->template )( $scope, $thread, SeatTemplate::NAME, is_array( $result['variables'] ?? null ) ? $result['variables'] : array() );
		} catch ( Throwable ) {
			$outcome = 'uncertain';
		}
		if ( 'sent' !== $outcome ) {
			$this->seats->finished( $result, 'uncertain' === $outcome ? 'ambiguous' : 'failed' );
			return $this->noted( $scope, $id, self::FAILED, 'uncertain' === $outcome ? 'template_uncertain' : 'template_failed' );
		}
		$this->seats->finished( $result, 'sent' );
		try {
			// El mensaje ya salió: queda en el historial como aceptado por el proveedor. Si no se puede escribir, el envío no se deshace.
			$read = $this->threads->get( $thread, $scope['team'] );
			if ( null !== $read ) {
				$this->work->run( fn() => $this->threads->append( $thread, $scope['team'], new Message( $read->sequence_no + 1, 'bot', 'text', $text, Delivery::Sent ), $read->version ) );
			}
		} catch ( Throwable ) {
			unset( $read );
		}
		return $this->noted( $scope, $id, self::SENT, 'template' );
	}

	/**
	 * Anota el intento sin que un fallo del libro estorbe.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Espera.
	 * @param string                                     $status Estado.
	 * @param string                                     $reason Motivo.
	 * @return array{status:string,reason:string}
	 */
	private function noted( array $scope, string $id, string $status, string $reason ): array {
		try {
			( $this->note )( $scope, $id, $status, $reason, $this->clock->now()->getTimestamp() );
		} catch ( Throwable ) {
			unset( $scope );
		}
		return array(
			'status' => $status,
			'reason' => $reason,
		);
	}
}
