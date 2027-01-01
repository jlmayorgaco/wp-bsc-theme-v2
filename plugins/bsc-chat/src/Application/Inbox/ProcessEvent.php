<?php
/**
 * Procesamiento transaccional de entradas de un hilo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use InvalidArgumentException;

/** Coordina historial y efectos locales. El trabajo remoto se agenda después. */
final class ProcessEvent {
	/**
	 * Equipo de la cuenta.
	 *
	 * @var Closure(string,string):int
	 */
	private Closure $team;
	/**
	 * Reserva de eventos nuevos.
	 *
	 * @var Closure(list<ChannelEvent>):list<ChannelEvent>
	 */
	private Closure $claim;
	/**
	 * Marca temporal del hilo.
	 *
	 * @var Closure(Conversation,ChannelEvent):bool
	 */
	private Closure $fresh;
	/**
	 * Retiro de consentimiento.
	 *
	 * @var Closure(Conversation,Identity):void
	 */
	private Closure $withdraw;
	/**
	 * Actualización de entrega.
	 *
	 * @var Closure(ChannelEvent):void
	 */
	private Closure $delivery;
	/**
	 * Aviso privado.
	 *
	 * @var Closure(Conversation,ChannelEvent):void
	 */
	private Closure $review;
	/**
	 * Turno aún vigente.
	 *
	 * @var Closure(Conversation,list<ChannelEvent>):void
	 */
	private Closure $turn;
	/**
	 * Disponibilidad del asistente.
	 *
	 * @var Closure(string,string):bool
	 */
	private Closure $enabled;
	/**
	 * Retirada del permiso sobre adjuntos.
	 *
	 * @var (Closure(Conversation,string,bool):void)|null
	 */
	private ?Closure $media;

	/**
	 * Los callbacks escriben en la misma transacción. La reserva serializa el
	 * remitente y marca solo hechos nuevos. La frescura compara con el límite
	 * durable de actividad y de la última transición de propiedad.
	 *
	 * @param ConversationStore $store Historial.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param callable          $team Equipo configurado para canal y cuenta.
	 * @param callable          $claim Reserva idempotente de hechos nuevos.
	 * @param callable          $fresh Comprueba si una entrada puede activar el hilo.
	 * @param callable          $withdraw Retira autorización comercial.
	 * @param callable          $delivery Aplica o retiene el recibo para conciliación.
	 * @param callable          $review Registra revisión y detiene automatización si procede.
	 * @param callable          $turn Persiste una intención de turno agrupado.
	 * @param callable          $enabled Interruptor vigente del bot.
	 * @param callable|null     $media Retira adjuntos según el texto ya guardado y la marca de privacidad.
	 * @phpstan-param callable(string,string):int $team
	 * @phpstan-param callable(list<ChannelEvent>):list<ChannelEvent> $claim
	 * @phpstan-param callable(Conversation,ChannelEvent):bool $fresh
	 * @phpstan-param callable(Conversation,Identity):void $withdraw
	 * @phpstan-param callable(ChannelEvent):void $delivery
	 * @phpstan-param callable(Conversation,ChannelEvent):void $review
	 * @phpstan-param callable(Conversation,list<ChannelEvent>):void $turn
	 * @phpstan-param callable(string,string):bool $enabled
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		callable $team,
		callable $claim,
		callable $fresh,
		callable $withdraw,
		callable $delivery,
		callable $review,
		callable $turn,
		callable $enabled,
		?callable $media = null
	) {
		$this->media    = null === $media ? null : Closure::fromCallable( $media );
		$this->team     = Closure::fromCallable( $team );
		$this->claim    = Closure::fromCallable( $claim );
		$this->fresh    = Closure::fromCallable( $fresh );
		$this->withdraw = Closure::fromCallable( $withdraw );
		$this->delivery = Closure::fromCallable( $delivery );
		$this->review   = Closure::fromCallable( $review );
		$this->turn     = Closure::fromCallable( $turn );
		$this->enabled  = Closure::fromCallable( $enabled );
	}

	/**
	 * CAN02: entrada visible de un hecho de Instagram que pide revisión, o null si no corresponde (otros canales no cambian).
	 *
	 * @param ChannelEvent $item Hecho que pide revisión.
	 * @return array{kind:string,body:string}|null
	 */
	private static function review_entry( ChannelEvent $item ): ?array {
		if ( 'instagram' !== $item->event->channel ) {
			return null;
		}
		$types = array(
			'image'         => 'Imagen',
			'video'         => 'Video',
			'audio'         => 'Audio',
			'file'          => 'Archivo',
			'share'         => 'Publicación compartida',
			'story_mention' => 'Mención en historia',
			'ig_reel'       => 'Reel',
			'reel'          => 'Reel',
			'like_heart'    => 'Corazón',
			'location'      => 'Ubicación',
			'template'      => 'Plantilla',
		);
		$text  = null === $item->text ? '' : trim( preg_replace( '/\s+/u', ' ', $item->text ) ?? '' );
		$text  = '' === $text ? '' : ' «' . mb_substr( $text, 0, 1200 ) . '»';
		$note  = ' Ábrelo en Instagram: el medio no se descarga aquí.';
		return match ( $item->kind ) {
			'story.reply' => array(
				'kind' => 'text',
				'body' => 'Respuesta a una historia.' . $text,
			),
			'comment' => array(
				'kind' => 'text',
				'body' => 'Comentario público.' . $text . ' Se puede contestar en privado una sola vez, durante siete días.',
			),
			'story.mention' => array(
				'kind' => 'unsupported',
				'body' => 'Mención en historia.' . $note,
			),
			'message.attachment', 'message.image' => array(
				'kind' => 'unsupported',
				'body' => ( $types[ $item->metadata['attachment_type'] ?? ( 'message.image' === $item->kind ? 'image' : '' ) ] ?? 'Adjunto' ) . '.' . $note,
			),
			'message.unsupported', 'unsupported' => array(
				'kind' => 'unsupported',
				'body' => 'Mensaje de un tipo que Instagram no entrega.' . $note,
			),
			default => null,
		};
	}

	/**
	 * Guarda la entrada visible de un hecho que pide revisión.
	 *
	 * @param Conversation                   $thread Hilo dentro de la transacción.
	 * @param array{kind:string,body:string} $entry Entrada de `review_entry`.
	 */
	private function annotate( Conversation $thread, array $entry ): Conversation {
		return $this->store->append( $thread->id, $thread->team_id, new Message( $thread->sequence_no + 1, 'customer', $entry['kind'], $entry['body'], Delivery::Received ), $thread->version );
	}

	/**
	 * Atiende la retirada sobre adjuntos y relee el hilo, porque las marcas cambian su versión.
	 *
	 * @param Conversation $thread Hilo dentro de la transacción.
	 * @param string       $text Texto de la clienta.
	 * @param bool         $privacy Solicitud de privacidad según la política.
	 */
	private function retract( Conversation $thread, #[\SensitiveParameter] string $text, bool $privacy ): Conversation {
		if ( null === $this->media ) {
			return $thread;
		}
		( $this->media )( $thread, $text, $privacy );
		return $this->store->get( $thread->id, $thread->team_id ) ?? throw new \RuntimeException( 'thread_not_found' );
	}

	/**
	 * Procesa una ráfaga en orden local de recepción. Una baja o derivación
	 * impide generar respuestas para toda la ráfaga.
	 *
	 * @param ChannelEvent[] $batch Hechos de un único remitente en orden local.
	 * @throws InvalidArgumentException Si se mezclan identidades.
	 */
	public function handle( array $batch ): void {
		if ( array() === $batch ) {
			return;
		}
		if ( ! array_is_list( $batch ) ) {
			throw new InvalidArgumentException( 'invalid_batch' );
		}
		$first = $batch[0]->event;
		foreach ( $batch as $item ) {
			if ( $first->channel !== $item->event->channel || $first->account !== $item->event->account || $first->sender !== $item->event->sender ) {
				throw new InvalidArgumentException( 'mixed_event_scope' );
			}
		}
		$this->work->run(
			function () use ( $batch, $first ): void {
				$items = ( $this->claim )( $batch );
				if ( array() === $items ) {
					return;
				}
				foreach ( $items as $item ) {
					// CAN02: el eco de Instagram también concilia (por mid) un envío cuyo resultado quedó incierto.
					if ( str_starts_with( $item->kind, 'status.' ) || ( 'message.echo' === $item->kind && 'instagram' === $item->event->channel ) ) {
						( $this->delivery )( $item );
					}
				}
				$items = array_values( array_filter( $items, static fn( ChannelEvent $item ): bool => ! str_starts_with( $item->kind, 'status.' ) && ! in_array( $item->kind, array( 'message.echo', 'comment.echo' ), true ) ) );
				if ( array() === $items ) {
					return;
				}
				$team     = ( $this->team )( $first->channel, $first->account );
				$identity = $this->store->identity( new Identity( $first->channel, $first->account, $first->sender ) );
				if ( null === $identity->id ) {
					throw new \RuntimeException( 'identity_not_persisted' );
				}
				$thread = $this->store->thread( $identity->id, $team );
				$turn   = array();
				$stop   = false;
				foreach ( $items as $item ) {
					if ( ! $item->opens_turn ) {
						if ( ( $item->needs_review || in_array( $item->kind, array( 'comment', 'unsupported' ), true ) ) && ( $this->fresh )( $thread, $item ) ) {
							// CAN02: la asesora ve por qué la llamaron: el tipo, el texto si lo hay y una nota, nunca la URL del medio.
							$entry = self::review_entry( $item );
							// VT12: una foto con permiso de lectura va primero a la revisión. Anotarla siempre como de la clienta
							// sellaría la petición de permiso que agrupa varias.
							$photo = 'message.image' === $item->kind;
							if ( null !== $entry && ! $photo ) {
								$thread = $this->annotate( $thread, $entry );
							}
							( $this->review )( $thread, $item );
							$thread = $this->store->get( $thread->id, $team ) ?? throw new \RuntimeException( 'thread_not_found' );
							// Si el asistente no la va a atender (asesora, espera o sin trabajo), la asesora tiene que verla.
							if ( null !== $entry && $photo && ConversationState::Bot !== $thread->state ) {
								$thread = $this->annotate( $thread, $entry );
							}
							$stop = true;
						}
						continue;
					}
					$text    = $item->text ?? '';
					$decision = ( new AssistantPolicy() )->opt_out_scope( $text );
					$opt_out  = null !== $decision;
					if ( $opt_out ) {
						// El tercer argumento acota la baja: `marketing` conserva los avisos del pedido.
						( $this->withdraw )( $thread, $identity, $decision['scope'] );
						$stop = true;
					}
					// Una supresión de datos o revocación (Ley 1581) retira el permiso y además la revisa una persona (DAT01 cierra el trámite).
					$privacy = $opt_out && $decision['privacy'];
					if ( strlen( $text ) > 8000 || 1 !== preg_match( '/^.{1,2000}$/usD', $text ) ) {
						// Un texto demasiado largo no se guarda, pero su retirada vale igual.
						$thread = $this->retract( $thread, $text, $privacy );
						if ( ( $this->fresh )( $thread, $item ) ) {
							( $this->review )( $thread, $item );
						}
						$stop = true;
						continue;
					}
					$fresh = ( $this->fresh )( $thread, $item );
					if ( $fresh && ConversationState::Resolved === $thread->state ) {
						$next = $thread->reopen();
						$this->store->save( $next, $thread->version );
						$thread = $next;
					}
					if ( $fresh ) {
						$next = $thread->receive_event();
						if ( $next !== $thread ) {
							$this->store->save( $next, $thread->version );
							$thread = $next;
						}
					}
					$thread = $this->store->append( $thread->id, $team, new Message( $thread->sequence_no + 1, 'customer', 'text', $text, Delivery::Received ), $thread->version );
					// Aquí y no en el turno: una solicitud de privacidad o un hilo con asesora no programan ninguno.
					$thread = $this->retract( $thread, $text, $privacy );
					try {
						$urgent = null !== ( new AssistantPolicy() )->local( new SafeContext( $text ) );
					} catch ( InvalidArgumentException $error ) {
						$urgent = true;
					}
					if ( ( $privacy || ( $urgent && ! $opt_out ) ) && $fresh && ConversationState::Bot === $thread->state ) {
						( $this->review )( $thread, $item );
						$thread = $this->store->get( $thread->id, $team ) ?? throw new \RuntimeException( 'thread_not_found' );
						$stop   = true;
					}
					if ( $fresh ) {
						$turn[] = $item;
					}
				}
				if ( ! $stop && array() !== $turn && ConversationState::Bot === $thread->state
					&& ( $this->enabled )( $first->channel, $first->account ) && $thread->accepts_bot_reply( $thread->generation, $thread->version ) ) {
					( $this->turn )( $thread, $turn );
				}
			}
		);
	}
}
