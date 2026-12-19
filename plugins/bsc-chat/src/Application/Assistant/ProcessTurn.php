<?php
/**
 * Coordinación protegida del turno de atención.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContextBuilder;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use Throwable;

/** Clasifica fuera de la transacción y confirma bajo versión vigente. */
final class ProcessTurn {
	/**
	 * Prioriza las reglas locales.
	 *
	 * @var Closure(SafeContext):?Intent
	 */
	private Closure $local;
	/**
	 * Resuelve el clasificador de cada turno.
	 *
	 * @var Closure(string,string):?IntentClassifier
	 */
	private Closure $classifier;
	/**
	 * Comprueba la autorización del canal.
	 *
	 * @var Closure(Conversation):bool
	 */
	private Closure $enabled;
	/**
	 * Registra la salida pendiente.
	 *
	 * @var Closure(Conversation):void
	 */
	private Closure $enqueue;
	/**
	 * Avisa al equipo de una transferencia.
	 *
	 * @var Closure(Conversation):void
	 */
	private Closure $notify;
	/**
	 * Aplica la baja solicitada.
	 *
	 * @var Closure(Conversation,string):void
	 */
	private Closure $withdraw;
	/**
	 * Decide por intención y canal quién responde.
	 *
	 * @var AutonomyPolicy
	 */
	private AutonomyPolicy $autonomy;
	/**
	 * Resuelve el canal del hilo.
	 *
	 * @var Closure(Conversation):string
	 */
	private Closure $channel;

	/**
	 * Recibe políticas y escrituras locales compartidas.
	 *
	 * @param ConversationStore                         $store Historial condicional.
	 * @param UnitOfWork                                $work Transacción compartida.
	 * @param Clock                                     $clock Reloj.
	 * @param ContextBuilder                            $context Preparación autorizada.
	 * @param ActionRegistry                            $actions Acciones cerradas.
	 * @param callable(SafeContext):?Intent             $local Reglas locales.
	 * @param callable(string,string):?IntentClassifier $classifier Clasificador medido por hilo e intento.
	 * @param callable(Conversation):bool               $enabled Interruptor vigente.
	 * @param callable(Conversation):void               $enqueue Persiste intención de entrega.
	 * @param callable(Conversation):void               $notify Persiste aviso privado.
	 * @param callable(Conversation,string):void        $withdraw Retira consentimiento de forma idempotente.
	 * @param AutonomyPolicy|bool                       $autonomy Política por intención y canal. Un booleano equivale a la política fija anterior: true es automático redactado, false sugerencia.
	 * @param callable(Conversation):string|null        $channel Canal del hilo. Sin resolutor se usa `default`.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		private readonly Clock $clock,
		private readonly ContextBuilder $context,
		private readonly ActionRegistry $actions,
		callable $local,
		callable $classifier,
		callable $enabled,
		callable $enqueue,
		callable $notify,
		callable $withdraw,
		AutonomyPolicy|bool $autonomy = false,
		?callable $channel = null
	) {
		$this->autonomy   = $autonomy instanceof AutonomyPolicy ? $autonomy : AutonomyPolicy::fixed( $autonomy ? AutonomyLevel::Drafted : AutonomyLevel::Suggest );
		$this->channel    = null === $channel ? static fn(): string => 'default' : Closure::fromCallable( $channel );
		$this->local      = Closure::fromCallable( $local );
		$this->classifier = Closure::fromCallable( $classifier );
		$this->enabled    = Closure::fromCallable( $enabled );
		$this->enqueue    = Closure::fromCallable( $enqueue );
		$this->notify     = Closure::fromCallable( $notify );
		$this->withdraw   = Closure::fromCallable( $withdraw );
	}

	/**
	 * Procesa la última entrada agrupada usando la revisión capturada al encolar.
	 *
	 * @param string $id Hilo verificado.
	 * @param int    $team Equipo verificado.
	 * @param int    $generation Generación al encolar.
	 * @param int    $version Versión al encolar.
	 * @param string $text Entrada agrupada del evento verificado.
	 * @return string Resultado descartado, derivado, sugerido o pendiente.
	 */
	public function handle( string $id, int $team, int $generation, int $version, #[\SensitiveParameter] string $text ): string {
		$thread = $this->store->get( $id, $team );
		if ( null === $thread ) {
			return 'discarded';
		}
		// La baja se aplica aun cuando una persona controle el hilo.
		if ( ( new AssistantPolicy() )->is_opt_out( $text ) ) {
			$this->work->run(
				function () use ( $id, $team ): void {
					$current = $this->store->get( $id, $team );
					if ( null !== $current ) {
							( $this->withdraw )( $current, 'privacy_request' );
					}
				}
			);
			return 'withdrawn';
		}
		if ( ! $thread->accepts_bot_reply( $generation, $version ) || ! ( $this->enabled )( $thread ) ) {
			return 'discarded';
		}
		$reply  = null;
		$intent = null;
		try {
			$context = $this->context->build( $text );
			$intent  = ( $this->local )( $context );
			if ( null === $intent ) {
				$request    = hash( 'sha256', $id . ':' . $generation . ':' . $version );
				$classifier = ( $this->classifier )( $id, $request );
				$intent     = null === $classifier ? Intent::Human : $classifier->classify( $context );
			}
			if ( Intent::Human !== $intent ) {
				$reply = $this->actions->execute( $intent, $context, $thread );
			}
		} catch ( Throwable $error ) {
			// Una dependencia fallida exige revisión humana.
			$reply = null;
		}
		return $this->work->run(
			function () use ( $id, $team, $generation, $version, $reply, $intent ): string {
				$current = $this->store->get( $id, $team );
				if ( null === $current || ! $current->accepts_bot_reply( $generation, $version ) || ! ( $this->enabled )( $current ) ) {
						return 'discarded';
				}
				if ( null !== $reply && ( '' === trim( $reply ) || strlen( $reply ) > 7900 || 1 !== preg_match( '/^.{1,1988}$/usD', $reply ) || preg_match( '/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $reply ) ) ) {
					$reply = null;
				}
				$channel  = ( $this->channel )( $current );
				$level    = null === $intent ? AutonomyLevel::Suggest : $this->autonomy->level( $intent->value, $channel );
				$sequence = $current->sequence_no + 1;
				// En automático, un turno de cada N queda como sugerencia: así la asesora lo valora y la tasa y la racha se miden.
				$sampled = null !== $reply && null !== $intent && $level->is_automatic() && $this->autonomy->sampled( $id, $sequence );
				if ( null === $reply || ! $level->is_automatic() || $sampled ) {
					if ( null !== $reply ) {
						$current = $this->store->append( $id, $team, new Message( $sequence, 'system', 'event', 'Sugerencia: ' . $reply, Delivery::Internal ), $current->version );
						// El desenlace de la asesora se mide contra esta sugerencia.
						if ( null !== $intent ) {
							$this->autonomy->track( AutonomyPolicy::suggestion_id( $id, $sequence ), $intent->value, $channel );
						}
					}
					$next = $current->request_human( null === $reply ? 'action_or_classification_unavailable' : 'assistant_suggestion', $this->clock->now() );
					$this->store->save( $next, $current->version );
					( $this->notify )( $next );
					return null === $reply ? 'handoff' : 'suggested';
				}
				$next = $this->store->append( $id, $team, new Message( $current->sequence_no + 1, 'bot', 'text', $reply, Delivery::Pending ), $current->version );
				( $this->enqueue )( $next );
				return 'pending';
			}
		);
	}
}
