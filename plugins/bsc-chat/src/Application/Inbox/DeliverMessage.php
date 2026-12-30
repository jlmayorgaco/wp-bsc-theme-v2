<?php
/**
 * Entrega protegida de mensajes pendientes.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Ports\ChannelAdapter;
use BSC\Chat\Ports\ChannelPolicy;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\MessageDeliveryStore;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Ports\HumanAgentChannelAdapter;
use BSC\Chat\Ports\ReferencedChannelAdapter;
use BSC\Chat\Ports\RichChannelAdapter;
use BSC\Chat\Ports\TemplateChannelAdapter;
use Closure;
use Throwable;

/** Reserva una salida autorizada y registra el resultado del transporte. */
final readonly class DeliverMessage {
	/**
	 * Verifica la autorización antes de enviar.
	 *
	 * @var Closure(MessageDeliveryContext):bool
	 */
	private Closure $allows;

	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param MessageDeliveryStore                          $store Reserva duradera.
	 * @param ChannelPolicy                                 $policy Política vigente.
	 * @param Clock                                         $clock Reloj UTC.
	 * @param callable(MessageDeliveryContext):bool         $allows Autorización actual del autor y canal.
	 * @param callable(string,string):?ChannelAdapter       $adapter Resolución por canal y cuenta.
	 * @param null|callable(MessageDeliveryContext):?string $resolve_link Texto efímero para un enlace autorizado bajo la reserva.
	 * @param null|Closure(MessageDeliveryContext):?array $product_card Tarjeta de una ficha pública validada.
	 */
	public function __construct(
		private MessageDeliveryStore $store,
		private ChannelPolicy $policy,
		private Clock $clock,
		callable $allows,
		callable $adapter,
		?callable $resolve_link = null,
		private ?Closure $product_card = null
	) {
		$this->allows       = Closure::fromCallable( $allows );
		$this->adapter      = Closure::fromCallable( $adapter );
		$this->resolve_link = null === $resolve_link ? null : Closure::fromCallable( $resolve_link );
	}

	/**
	 * Resuelve el transporte del canal y la cuenta.
	 *
	 * @var Closure(string,string):?ChannelAdapter
	 */
	private Closure $adapter;

	/**
	 * Resuelve el enlace solo dentro de una reserva de envío autorizada.
	 *
	 * @var null|Closure(MessageDeliveryContext):?string
	 */
	private ?Closure $resolve_link;

	/**
	 * Ejecuta la operación dentro del ámbito autorizado.
	 *
	 * @param string          $job_id Referencia del trabajo.
	 * @param callable():void $begin Inicio de transporte del trabajador.
	 * @return string Resultado de la cola.
	 */
	public function handle( string $job_id, callable $begin ): string {
		$adapter = null;
		$body    = null;
		$route   = null;
		$comment = null;
		$context = $this->store->start(
			$job_id,
			function ( MessageDeliveryContext $c ) use ( $begin, &$adapter, &$body, &$route, &$comment ): bool {
				$m = $c->message;
				$t = $c->thread;
				$i = $c->identity;
				if ( $c->paused || $m->is_internal() || Delivery::Pending !== $m->delivery
					|| ! in_array( $m->kind, array( 'text', 'link', 'product', 'template' ), true )
					|| $c->generation !== $t->generation || $c->owner_id !== $t->owner_id ) {
					return false;
				}
				$human    = 'agent' === $m->author && ConversationState::Human === $t->state
					&& null !== $m->actor_id && $t->owned_by( $m->actor_id ) && null === $c->courtesy_event;
				$bot      = 'bot' === $m->author && ConversationState::Bot === $t->state && null === $t->reason && null === $c->courtesy_event && $m->sequence_no === $t->sequence_no;
				$courtesy = 'text' === $m->kind && 'bot' === $m->author && ConversationState::Waiting === $t->state && null !== $c->courtesy_event && '' !== $c->courtesy_event;
				// Solicitud de calificación: texto del bot tras resolver, con la generación y la secuencia del cierre.
				$rating = 'rating' === $c->purpose && 'text' === $m->kind && 'bot' === $m->author && ConversationState::Resolved === $t->state
					&& null === $t->reason && null === $c->courtesy_event && $m->sequence_no === $t->sequence_no;
				if ( ! ( $human || $bot || $courtesy || $rating ) || ! ( $this->allows )( $c ) ) {
					return false;
				}
				$decision = $this->policy->decide( $i->channel, $i->account, $i->subject, $rating ? 'service' : $c->purpose, $c->template, $c->grant, $c->events );
				if ( ! $decision['allowed'] || ( 'template' === $m->kind ) !== ( null !== $c->template ) || ( null !== $c->template && $c->template !== $m->body ) ) {
					return false;
				}
				$adapter = ( $this->adapter )( $i->channel, $i->account );
				if ( ! $adapter instanceof ChannelAdapter || ( null !== $c->template && ! $adapter instanceof TemplateChannelAdapter ) ) {
					return false;
				}
				// CAN02: fuera de las 24 h solo una persona, con la opción encendida, sale por la etiqueta o la respuesta privada.
				if ( in_array( $decision['reason'], array( 'human_agent', 'private_reply' ), true ) ) {
					if ( ! $human || 'text' !== $m->kind || null !== $c->template || ! $adapter instanceof HumanAgentChannelAdapter ) {
						return false;
					}
					$route = $decision['reason'];
					if ( 'private_reply' === $route ) {
						foreach ( $c->events as $entry ) {
							$event = $entry['event'] ?? null;
							if ( $event instanceof InboundEvent && 'comment' === ( $entry['kind'] ?? null ) && ( null === $comment || $event->occurred_at > $comment[1] ) ) {
								$comment = array( $event->message_id, $event->occurred_at );
							}
						}
						if ( null === $comment ) {
							return false;
						}
					}
				}
				$body = $m->body;
				if ( 'link' === $m->kind ) {
					if ( ! ( $human || $bot ) || null === $this->resolve_link ) {
						return false;
					}
					$body = ( $this->resolve_link )( $c );
					if ( null === $body || '' === trim( $body ) ) {
						return false;
					}
				}
				$begin();
				return true;
			}
		);
		if ( null === $context || null === $body || ! $adapter instanceof ChannelAdapter ) {
			return 'done';
		}
		// CAN01: el ID del trabajo viaja con el envío para conciliarlo con el acuse si el resultado queda incierto.
		if ( $adapter instanceof ReferencedChannelAdapter ) {
			$adapter = $adapter->with_reference( $job_id );
		}
		// La preparación puede degradar a texto. Después del primer intento de red no se repite el mensaje.
		$card = null;
		if ( null === $route && null === $context->template && 'service' === $context->purpose
			&& 'bot' === $context->message->author && 'text' === $context->message->kind
			&& null === $context->courtesy_event && str_contains( $body, 'https://' )
			&& $adapter instanceof RichChannelAdapter && null !== $this->product_card ) {
			try {
				$card = ( $this->product_card )( $context );
			} catch ( Throwable ) {
				$card = null;
			}
		}
		try {
			if ( null !== $card && $adapter instanceof RichChannelAdapter ) {
				$result = $adapter->send_rich( $context->identity->account, $context->identity->subject, $card );
			} elseif ( 'human_agent' === $route && $adapter instanceof HumanAgentChannelAdapter ) {
				$result = $adapter->send_as_human_agent( $context->identity->account, $context->identity->subject, $body );
			} elseif ( 'private_reply' === $route && $adapter instanceof HumanAgentChannelAdapter && null !== $comment ) {
				$result = $adapter->reply_privately( $context->identity->account, $comment[0], $body );
			} else {
				$result = null !== $context->template && $adapter instanceof TemplateChannelAdapter
					? $adapter->send_template( $context->identity->account, $context->identity->subject, $context->template )
					: $adapter->send( $context->identity->account, $context->identity->subject, $body );
			}
		} catch ( Throwable $error ) {
			$result = new DeliveryResult( Delivery::Uncertain );
		}
		$this->store->record( $job_id, $result, $this->clock->now() );
		return match ( $result->delivery ) {
			Delivery::Pending => 'retry',
			Delivery::Uncertain => 'uncertain',
			Delivery::Failed => 'failed',
			default => 'done',
		};
	}
}
