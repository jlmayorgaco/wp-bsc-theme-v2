<?php
/**
 * Cierre conversacional: aplica la decisión de `ConfirmSelection` respetando la autonomía.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use SensitiveParameter;
use Throwable;

/**
 * Convierte una selección entendida en una cotización por confirmar, una aprobación o una aclaración, en una sola transacción.
 *
 * - **Propuesta.** Con líneas nuevas llama a `QuoteCart` (la acción de cotizar, con sus versiones) y deja un evento interno de
 *   propuesta. Si las líneas ya son las cotizadas y ya se propusieron, es una repetición (`duplicate`): no cotiza, no escribe eventos ni mensajes.
 * - **Aprobación.** Un «sí» de la misma cotización y versión deja un evento interno de aprobación y pasa el hilo a una asesora
 *   (`checkout_ready`). Este caso de uso nunca prepara ni comparte enlaces: eso lo hace la asesora con `PrepareLink` y
 *   `ShareLink`, que ya validan titular, versión, precio e inventario y no repiten un envío. Repetir el «sí» devuelve
 *   `duplicate` sin escribir nada.
 * - **Petición humana.** Detiene la venta: deja el evento de venta detenida y pasa el hilo a una asesora (`customer_request`).
 * - **Autonomía.** Con nivel de sugerencia no sale nada a la clienta: el borrador y, al aprobar, la selección quedan como
 *   evento interno `Sugerencia:` y el hilo pasa a una asesora, que decide y envía. Solo con un nivel automático el texto
 *   sale al canal como mensaje del asistente. Nunca se firma como asesora.
 * - **Textos.** Salen de `confirm-selection.md` y citan nombre y precio con `[[name:REF]]` y `[[price:REF]]`; el guardia
 *   inyectado revisa el borrador antes de sustituirlos. Un texto rechazado, una plantilla ausente o cualquier fallo deshace
 *   el turno completo y devuelve `failed`: el llamador pasa a una asesora.
 *
 * Resultado de `handle`: `status` (`not_applicable`, `handoff`, `clarify`, `proposed`, `approved`, `duplicate`, `discarded`,
 * `conflict`, `failed`), `reason`, `delivery` (`none`, `sent`, `suggested`) y `text`.
 */
final class AssistCheckout {
	/** Cómo se lista cada línea según la sección. */
	private const FORMAT = array(
		'confirm'     => 'detail',
		'repriced'    => 'detail',
		'outdated'    => 'detail',
		'ask_options' => 'detail',
		'selection'   => 'detail',
		'ambiguous'   => 'price',
		'stock'       => 'name',
		'approved'    => 'none',
		'duplicate'   => 'none',
		'ask'         => 'none',
		'expired'     => 'none',
	);

	/** Secciones que cierran la lista con el total calculado por el servidor (`[[total:cart]]`). */
	private const TOTALED = array( 'confirm', 'repriced', 'outdated' );

	/** Secciones internas: no salen a la clienta y no pasan por el guardia. */
	private const INTERNAL = array( 'suggestion', 'selection' );

	/**
	 * Recibe las acciones y los puertos.
	 *
	 * @param ConfirmSelection  $selection Decisión de la selección.
	 * @param QuoteCart         $quote Acción de cotizar.
	 * @param ConversationStore $threads Historial condicional por versión.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param ReplyComposer     $copy Textos aprobados.
	 * @param Clock             $clock Reloj UTC.
	 * @param Closure           $level Nivel de autonomía del hilo para la intención de compra.
	 * @param Closure           $grounded Guardia: verdadero si el borrador y sus resultados son válidos (`GroundingGuard`).
	 * @param Closure           $notify Persiste el aviso al equipo.
	 * @param Closure           $enqueue Persiste la intención de envío del mensaje del asistente.
	 * @phpstan-param Closure(Conversation):AutonomyLevel $level
	 * @phpstan-param Closure(string,list<array<string,mixed>>):bool $grounded
	 * @phpstan-param Closure(Conversation):void $notify
	 * @phpstan-param Closure(Conversation):void $enqueue
	 */
	public function __construct(
		private ConfirmSelection $selection,
		private QuoteCart $quote,
		private ConversationStore $threads,
		private UnitOfWork $work,
		private ReplyComposer $copy,
		private Clock $clock,
		private Closure $level,
		private Closure $grounded,
		private Closure $notify,
		private Closure $enqueue,
		private ?ApprovedCheckout $approved_checkout = null,
		private ?Closure $whatsapp_buyer = null
	) {}

	/**
	 * Atiende un turno de cierre.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $team_id Equipo.
	 * @param int    $generation Generación del hilo al empezar el turno.
	 * @param int    $version Versión del hilo al empezar el turno.
	 * @param string $text Mensaje de la clienta.
	 * @param mixed  $proposal `array{lines?:list<array{ref:string,quantity?:int}>,remove?:list<string>}` del modelo o de la clienta, o nulo.
	 * @return array{status:string,reason:string,delivery:string,text:?string}
	 */
	public function handle( string $thread_id, int $team_id, int $generation, int $version, #[SensitiveParameter] string $text, #[SensitiveParameter] mixed $proposal = null ): array {
		try {
			return $this->work->run(
				fn(): array => $this->turn( $thread_id, $team_id, $generation, $version, $text, $proposal )
			);
		} catch ( OperationRejected $error ) {
			return self::result( 'conflict', $error->reason );
		} catch ( Throwable $error ) {
			unset( $error );
			return self::result( 'failed', 'unavailable' );
		}
	}

	/**
	 * Un turno dentro de la transacción.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $team_id Equipo.
	 * @param int    $generation Generación.
	 * @param int    $version Versión.
	 * @param string $text Mensaje.
	 * @param mixed  $proposal Propuesta.
	 * @return array{status:string,reason:string,delivery:string,text:?string}
	 * @throws DomainException Si el estado de la decisión no existe.
	 */
	private function turn( string $thread_id, int $team_id, int $generation, int $version, #[SensitiveParameter] string $text, #[SensitiveParameter] mixed $proposal ): array {
		$thread = $this->threads->get( $thread_id, $team_id );
		if ( null === $thread || ! $thread->accepts_bot_reply( $generation, $version ) ) {
			return self::result( 'discarded', 'stale_turn' );
		}
		$out = $this->selection->evaluate( $thread, $text, $proposal );
		return match ( $out['status'] ) {
			'not_applicable' => self::result( 'not_applicable', 'not_selection' ),
			'duplicate' => $this->duplicate( $thread, $out ),
			'handoff'   => $this->stop( $thread, $out ),
			'clarify'   => $this->clarify( $thread, $out ),
			'propose'   => $this->propose( $thread, $out ),
			'approved'  => $this->approve( $thread, $out ),
			default     => throw new DomainException( 'unknown_status' ),
		};
	}

	/**
	 * Repetición de una aprobación: responde una sola vez que la selección ya quedó aprobada.
	 *
	 * Una propuesta repetida no se contesta (la clienta ya la tiene). Si la plantilla aún no tiene la sección o una asesora
	 * ya habló tras la aprobación, la repetición no escribe nada, como antes.
	 *
	 * @param Conversation        $thread Hilo.
	 * @param array<string,mixed> $out Decisión.
	 * @return array{status:string,reason:string,delivery:string,text:?string}
	 */
	private function duplicate( Conversation $thread, array $out ): array {
		$quiet = self::result( 'duplicate', (string) $out['reason'] );
		if ( 'already_approved' !== $out['reason'] || true === ( $out['settled'] ?? true ) ) {
			return $quiet;
		}
		try {
			$draft = $this->text( 'duplicate', null, array() );
		} catch ( DomainException $error ) {
			unset( $error );
			return $quiet;
		}
		return $this->deliver( $thread, $draft['text'], 'assistant_suggestion', false, 'duplicate', 'already_approved' );
	}

	/**
	 * Detiene la venta y pasa el hilo a una asesora.
	 *
	 * @param Conversation        $thread Hilo.
	 * @param array<string,mixed> $out Decisión.
	 * @return array{status:string,reason:string,delivery:string,text:?string}
	 */
	private function stop( Conversation $thread, array $out ): array {
		$current = $thread;
		if ( true === $out['open'] ) {
			$current = $this->event( $current, ConfirmSelection::marker( 'stopped', '', 0 ) );
		}
		$reply = trim( $this->copy->render( 'handoff' ) );
		return $this->deliver( $current, $reply, (string) $out['reason'], true, 'handoff', (string) $out['reason'] );
	}

	/**
	 * Pide aclarar sin tocar la cotización.
	 *
	 * @param Conversation        $thread Hilo.
	 * @param array<string,mixed> $out Decisión.
	 * @return array{status:string,reason:string,delivery:string,text:?string}
	 */
	private function clarify( Conversation $thread, array $out ): array {
		$cart  = $out['cart'] instanceof Cart ? $out['cart'] : null;
		$draft = $this->text( (string) $out['section'], $cart, $out['indices'] );
		// Sin existencias el texto promete una asesora: el hilo pasa a una asesora con aviso.
		$stock = 'stock' === $out['section'];
		return $this->deliver( $thread, $draft['text'], $stock ? 'stock_changed' : 'assistant_suggestion', $stock, 'clarify', (string) $out['reason'] );
	}

	/**
	 * Cotiza si hay cambios y pide la aprobación de la clienta.
	 *
	 * @param Conversation        $thread Hilo.
	 * @param array<string,mixed> $out Decisión.
	 * @return array{status:string,reason:string,delivery:string,text:?string}
	 * @throws DomainException Si falta la cotización o el texto no pasa la revisión.
	 */
	private function propose( Conversation $thread, array $out ): array {
		$cart = $out['cart'];
		if ( null === $cart && true === ( $out['seed'] ?? false ) ) {
			// Compra nueva: la primera cotización se escribe aquí, dentro de la transacción y tras comprobar que el bot responde.
			$cart = $this->quote->handle( $thread->id, $thread->version, 0, $out['lines'] );
		} elseif ( ! $cart instanceof Cart ) {
			throw new DomainException( 'missing_cart' );
		} elseif ( true === $out['changed'] ) {
			// La misma acción de cotizar: versiones del hilo y de la cotización, existencias y precios de este momento.
			$cart = $this->quote->handle( $thread->id, $thread->version, $cart->version, $out['lines'] );
		}
		$current = $thread;
		// Solo una propuesta que sale al canal queda pendiente: con autonomía de sugerencia no se escribe el evento.
		if ( ( $this->level )( $thread )->is_automatic() ) {
			$current = $this->event( $current, ConfirmSelection::marker( 'proposed', $cart->id, $cart->version, $thread->generation, $this->clock->now()->getTimestamp() ) );
		}
		$draft = $this->text( (string) $out['section'], $cart, array_keys( $cart->lines ) );
		return $this->deliver( $current, $draft['text'], 'assistant_suggestion', false, 'proposed', (string) $out['reason'] );
	}

	/**
	 * Registra la aprobación y pasa el hilo a una asesora para el enlace.
	 *
	 * @param Conversation        $thread Hilo.
	 * @param array<string,mixed> $out Decisión.
	 * @return array{status:string,reason:string,delivery:string,text:?string}
	 * @throws DomainException Si falta la cotización o el texto no pasa la revisión.
	 */
	private function approve( Conversation $thread, array $out ): array {
		$cart = $out['cart'];
		if ( ! $cart instanceof Cart ) {
			throw new DomainException( 'missing_cart' );
		}
		$current = $this->event( $thread, ConfirmSelection::marker( 'approved', $cart->id, $cart->version ) );
		$level   = ( $this->level )( $current );
		if ( $level->is_automatic() && null !== $this->whatsapp_buyer ) {
			$binding = ( $this->whatsapp_buyer )( $current );
			if ( null !== $binding ) {
				if ( '' === $binding ) {
					return $this->deliver( $current, WhatsAppCheckout::REVIEW, 'order_review', true, 'handoff', 'order_review' );
				}
				if ( is_array( $binding ) && ! empty( $binding['verify'] ) ) {
					$current = $this->event( $current, WhatsAppLink::marker( $current, $this->clock->now()->getTimestamp(), $cart ) );
					return $this->deliver( $current, WhatsAppLink::ASK, 'checkout_ready', false, 'approved', 'verify_customer' );
				}
				$consumer = is_array( $binding ) && $binding['consumer'];
				$key = is_array( $binding ) ? $binding['binding'] : $binding;
				$current = $this->event( $current, WhatsAppCheckout::start( $current, $cart, $this->clock->now()->getTimestamp(), $key, $consumer ) );
				return $this->deliver( $current, WhatsAppCheckout::START, 'checkout_ready', false, 'approved', 'delivery_details' );
			}
		}
		if ( $level->is_automatic() && null !== $this->approved_checkout ) {
			$this->approved_checkout->enqueue( $current, $cart );
			return array( 'status' => 'approved', 'reason' => 'approved', 'delivery' => 'sent', 'text' => null );
		}
		$draft   = $this->text( 'approved', null, array() );
		$reply   = $draft['text'];
		if ( ! $level->is_automatic() ) {
			// La asesora ve el borrador y la selección completa: ella confirma el envío.
			$selection = $this->text( 'selection', $cart, array_keys( $cart->lines ) );
			$reply    .= "\n\n" . $selection['text'];
		}
		return $this->deliver( $current, $reply, 'checkout_ready', true, 'approved', 'approved' );
	}

	/**
	 * Entrega el texto según la autonomía y, si corresponde, pasa el hilo a una asesora.
	 *
	 * @param Conversation $current Hilo con los eventos ya escritos.
	 * @param string       $reply Texto final.
	 * @param string       $reason Motivo de la espera.
	 * @param bool         $handover Si el hilo debe pasar a una asesora aunque la autonomía sea automática.
	 * @param string       $status Resultado.
	 * @param string       $why Motivo del resultado.
	 * @return array{status:string,reason:string,delivery:string,text:?string}
	 */
	private function deliver( Conversation $current, string $reply, string $reason, bool $handover, string $status, string $why ): array {
		$automatic = ( $this->level )( $current )->is_automatic();
		if ( $automatic ) {
			$next = $this->threads->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'bot', 'text', $reply, Delivery::Pending ), $current->version );
		} else {
			$label = $this->section( 'suggestion', '' );
			$next  = $this->threads->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'system', 'event', $label . ' ' . $reply, Delivery::Internal ), $current->version );
		}
		if ( $handover || ! $automatic ) {
			$waiting = $next->request_human( $reason, $this->clock->now() );
			$this->threads->save( $waiting, $next->version );
			( $this->notify )( $waiting );
			$next = $waiting;
		}
		if ( $automatic ) {
			( $this->enqueue )( $next );
		}
		return array(
			'status'   => $status,
			'reason'   => $why,
			'delivery' => $automatic ? 'sent' : 'suggested',
			'text'     => $reply,
		);
	}

	/**
	 * Escribe un evento interno y devuelve el hilo con su nueva versión.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $body Texto del evento.
	 */
	private function event( Conversation $thread, string $body ): Conversation {
		return $this->threads->append( $thread->id, $thread->team_id, new Message( $thread->sequence_no + 1, 'system', 'event', $body, Delivery::Internal ), $thread->version );
	}

	/**
	 * Texto de una sección con sus líneas, ya revisado y con los marcadores sustituidos.
	 *
	 * @param string    $section Sección de la plantilla.
	 * @param Cart|null $cart Cotización de la que salen las líneas.
	 * @param mixed     $indices Posiciones que se listan.
	 * @return array{text:string}
	 * @throws DomainException Si el guardia rechaza el borrador, la etiqueta no es segura o la plantilla no responde.
	 */
	private function text( string $section, ?Cart $cart, mixed $indices ): array {
		$format = self::FORMAT[ $section ] ?? null;
		if ( null === $format || ! is_array( $indices ) ) {
			throw new DomainException( 'unknown_section' );
		}
		$items = array();
		$lines = array();
		$total = new Money( 0, 'COP', true );
		if ( 'none' !== $format ) {
			if ( null === $cart || array() === $indices ) {
				throw new DomainException( 'missing_lines' );
			}
			foreach ( $indices as $index ) {
				$line = $cart->lines[ $index ] ?? null;
				if ( null === $line || ! self::safe_label( $line->offer->label ) ) {
					throw new DomainException( 'unsafe_label' );
				}
				$ref     = 'l' . ( $index + 1 );
				$total   = $total->plus( $line->subtotal() );
				$items[] = ConfirmSelection::item( $ref, $line->offer );
				$lines[] = match ( $format ) {
					'detail' => '- ' . $line->quantity . ( 1 === $line->quantity ? ' unidad' : ' unidades' ) . ' de [[name:' . $ref . ']] a [[price:' . $ref . ']] cada una',
					'price'  => '- [[name:' . $ref . ']]: [[price:' . $ref . ']]',
					default  => '- [[name:' . $ref . ']]',
				};
			}
		}
		if ( in_array( $section, self::TOTALED, true ) ) {
			// El total sale de las líneas de la cotización, nunca del texto: es un marcador del servidor y el guardia lo comprueba como tal.
			$items[] = array(
				'ref'         => 'cart',
				'kind'        => 'total',
				'label'       => 'Total',
				'price_cents' => $total->cents,
				'available'   => null,
				'text'        => null,
				'source'      => null,
				'url'         => null,
				'entry_id'    => null,
			);
			$lines[] = 'El total es [[total:cart]].';
		}
		$draft = $this->section( $section, implode( "\n", $lines ) );
		if ( ! in_array( $section, self::INTERNAL, true ) && true !== ( $this->grounded )( $draft, array( array( 'items' => $items ) ) ) ) {
			throw new DomainException( 'ungrounded' );
		}
		return array( 'text' => $this->expand( $draft, $items ) );
	}

	/**
	 * Sección de la plantilla con las líneas puestas.
	 *
	 * @param string $name Sección.
	 * @param string $options Líneas con marcadores de producto.
	 * @throws DomainException Si la sección falta o está vacía.
	 */
	private function section( string $name, string $options ): string {
		$text = $this->copy->render( 'confirm-selection', array( 'options' => $options ) );
		if ( 1 !== preg_match( '/^@@ ' . preg_quote( $name, '/' ) . '\R(.*?)(?=^@@ |\z)/ms', $text, $match ) || '' === trim( $match[1] ) ) {
			throw new DomainException( 'section_missing' );
		}
		return trim( $match[1] );
	}

	/**
	 * Sustituye los marcadores por el nombre y el precio de los resultados. Una referencia inexistente invalida el turno.
	 *
	 * @param string                    $draft Texto con marcadores.
	 * @param list<array<string,mixed>> $items Resultados del turno.
	 * @throws DomainException Si queda un marcador sin resolver.
	 */
	private function expand( string $draft, array $items ): string {
		$by_ref = array();
		foreach ( $items as $item ) {
			$by_ref[ $item['ref'] ] = $item;
		}
		$text = (string) preg_replace_callback(
			'/\[\[(price|name|total):([a-z0-9]{2,12})\]\]/',
			static function ( array $marker ) use ( $by_ref ): string {
				$item = $by_ref[ $marker[2] ] ?? null;
				if ( null === $item ) {
					throw new DomainException( 'unknown_ref' );
				}
				if ( 'name' === $marker[1] ) {
					return (string) $item['label'];
				}
				$cents    = (int) $item['price_cents'];
				$price    = '$' . number_format( intdiv( $cents, 100 ), 0, ',', '.' );
				$fraction = $cents % 100;
				return 0 === $fraction ? $price : $price . ',' . str_pad( (string) $fraction, 2, '0', STR_PAD_LEFT );
			},
			$draft
		);
		if ( str_contains( $text, '[[' ) || str_contains( $text, ']]' ) || str_contains( $text, '{{' ) || 1 !== preg_match( '/^.{1,1988}$/usD', $text ) ) {
			throw new DomainException( 'invalid_text' );
		}
		return $text;
	}

	/**
	 * Evita reproducir nombres con instrucciones, marcado o marcadores.
	 *
	 * @param string $label Nombre público del producto.
	 */
	private static function safe_label( string $label ): bool {
		return mb_strlen( $label, 'UTF-8' ) <= 80
			&& 1 === preg_match( '/^[\p{L}\p{N} .,+()\/%-]+$/uD', $label )
			&& ! ToolRegistry::is_injected( $label );
	}

	/**
	 * Resultado sin entrega.
	 *
	 * @param string $status Estado.
	 * @param string $reason Motivo.
	 * @return array{status:string,reason:string,delivery:string,text:?string}
	 */
	private static function result( string $status, string $reason ): array {
		return array(
			'status'   => $status,
			'reason'   => $reason,
			'delivery' => 'none',
			'text'     => null,
		);
	}
}
