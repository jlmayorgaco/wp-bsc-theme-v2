<?php
/** Enlace privado de una oferta recién aceptada por la clienta. */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\SecureLink;
use BSC\Chat\Ports\Checkout;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use Closure;

/** Dentro de la misma transacción que el evento de aprobación de AssistCheckout. */
final readonly class ApprovedCheckout {
	public function __construct(
		private Checkout $checkout,
		private ConversationStore $threads,
		private LinkRules $rules,
		private Clock $clock,
		private Closure $uuid
	) {}

	public function enqueue( Conversation $thread, Cart $cart ): void {
		$context = $this->checkout->context( $thread->id );
		if ( null === $context || $context->thread->team_id !== $thread->team_id || $context->thread->generation !== $thread->generation
			|| $context->thread->sequence_no !== $thread->sequence_no || $context->cart->id !== $cart->id ) {
			throw new OperationRejected( 'conflict' );
		}
		$this->rules->check_bot( $context, $thread->version, $cart->version );
		$events = $this->threads->messages( $thread->id, $thread->team_id, $thread->sequence_no - 1 );
		$last = end( $events );
		if ( ! $last instanceof Message || 'system' !== $last->author || 'event' !== $last->kind || $last->sequence_no !== $thread->sequence_no
			|| ConfirmSelection::marker( 'approved', $cart->id, $cart->version ) !== $last->body ) {
			throw new OperationRejected( 'conflict' );
		}
		$expires = min( $context->expires_at, $this->clock->now()->modify( '+15 minutes' ) );
		$link = new SecureLink( ( $this->uuid )(), $expires, bin2hex( random_bytes( 32 ) ) );
		$this->checkout->prepare( $context, $link );
		$prepared = $this->checkout->link( $link->id );
		if ( null === $prepared || 'active' !== $prepared->state || ! hash_equals( $context->binding(), $prepared->binding ) ) {
			throw new OperationRejected( 'conflict' );
		}
		$message = new Message( $thread->sequence_no + 1, 'bot', 'link', $link->id, Delivery::Pending );
		$next = $this->threads->append( $thread->id, $thread->team_id, $message, $thread->version );
		$this->checkout->enqueue( $context, $prepared, $next );
	}
}
