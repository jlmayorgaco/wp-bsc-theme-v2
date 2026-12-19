<?php
/**
 * Confirmación de enlace de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Checkout;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;

/** Confirma una única intención de entrega. */
final readonly class ShareLink {
	/**
	 * Coordina el mensaje y la salida en una misma transacción.
	 *
	 * @param Checkout          $checkout Persistencia.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param ConversationStore $threads Historial.
	 * @param LinkRules         $rules Reglas vigentes.
	 * @param Clock             $clock Reloj UTC.
	 */
	public function __construct( private Checkout $checkout, private UnitOfWork $work, private ConversationStore $threads, private LinkRules $rules, private Clock $clock ) {}

	/**
	 * Valida el comando antes de ejecutarlo.
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param string $thread_id Hilo autorizado.
	 * @param int    $version Versión del hilo.
	 * @param int    $cart_version Versión del carrito.
	 * @param string $link_id Enlace confirmado.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si el enlace o el contexto cambiaron.
	 */
	public function handle( Actor $actor, string $thread_id, int $version, int $cart_version, string $link_id ): array {
		return $this->work->run_or_join(
			function () use ( $actor, $thread_id, $version, $cart_version, $link_id ): array {
				$context = $this->checkout->context( $thread_id );
				if ( null === $context || $context->thread->team_id !== $actor->team_id ) {
					throw new OperationRejected( 'not_found' );
				}
				$this->rules->check( $context, $actor->id, $version, $cart_version );
				$link = $this->checkout->link( $link_id );
				if ( null === $link || 'active' !== $link->state || $link->expires_at <= $this->clock->now()
					|| ! hash_equals( $link->binding, $context->binding() ) ) {
					throw new OperationRejected( 'conflict' );
				}
				// El historial conserva solo la referencia pública.
				$message = new Message( $context->thread->sequence_no + 1, 'agent', 'link', $link->id, Delivery::Pending, $actor->id );
				$next    = $this->threads->append( $thread_id, $actor->team_id, $message, $version );
				$this->checkout->enqueue( $context, $link, $next );
				return $this->checkout->receipt( $next );
			}
		);
	}
}
