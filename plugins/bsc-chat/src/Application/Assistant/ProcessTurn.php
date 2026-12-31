<?php
/**
 * Coordinación protegida del turno de atención.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Assistant\StoreReplies;

use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Application\Sales\AssistCheckout;
use BSC\Chat\Application\Sales\RoutineAdvisor;
use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContextBuilder;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Clasifica fuera de la transacción y confirma bajo versión vigente.
 *
 * Orden del turno: baja (STOP), salida a una asesora (CX02), reglas locales y clasificador, y por último la respuesta:
 * asesoría de rutina (IA17), texto redactado (IA14) o plantilla aprobada, según la autonomía de la intención (IA15).
 * Un texto transcrito de una nota de voz entra por aquí igual que uno escrito: las mismas guardias, en el mismo orden.
 */
final class ProcessTurn {
	/** Intenciones cuya respuesta puede redactarse. El resto (saludo, pausa, rechazo, fuera de alcance) sigue siendo plantilla. */
	private const COMPOSED = array( 'explore', 'buy', 'stock', 'price_concern', 'compare_sizes', 'lower_spend' );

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
	 * Bloque de estilo de la personalidad publicada (ADM05).
	 *
	 * @var (Closure():string)|null
	 */
	private ?Closure $style;
	/**
	 * Indica si el hilo tiene una cotización viva (CON03).
	 *
	 * @var (Closure(string):bool)|null
	 */
	private ?Closure $live;
	/**
	 * Propuesta estructurada del turno, o nulo (CON03). Puede crear la cotización viva de una compra simulada.
	 *
	 * @var (Closure(Conversation,string):mixed)|null
	 */
	private ?Closure $proposal;
	/**
	 * Respuesta de la posventa (CON04): recibe el hilo y el texto y devuelve el resultado del turno, o nulo si no es de la posventa.
	 *
	 * @var (Closure(Conversation,string):?string)|null
	 */
	private ?Closure $after_sales;
	/**
	 * Marca los mensajes que cubre la respuesta, dentro de la misma transacción que la escribe (MSG02). Lanza si otro trabajador ya los cubrió.
	 *
	 * @var (Closure(Conversation):void)|null
	 */
	private ?Closure $cover;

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
	 * @param EscapeHatch|null                          $escape Salida a una asesora (CX02). Se une a las reglas locales: ninguna sustituye a la otra.
	 * @param ThreadMemory|null                         $memory Contexto con historial minimizado (IA12) para el texto redactado.
	 * @param RoutineAdvisor|null                       $advisor Asesoría de rutina guiada (IA17) para la intención de explorar.
	 * @param ComposeReply|null                         $compose Respuesta redactada con herramientas de lectura (IA14).
	 * @param ApplyPlaybook|null                        $playbook Guías de venta (ADM18) del turno.
	 * @param callable():string|null                    $style Bloque de estilo de la personalidad publicada (ADM05).
	 * @param AssistCheckout|null                       $sales Aprobación de la selección (SALE08). Solo se consulta con una cotización viva.
	 * @param callable(string):bool|null                $live Verdadero si el hilo tiene una cotización viva.
	 * @param callable(Conversation,string):mixed|null  $proposal Propuesta del turno para `AssistCheckout`, o nulo si solo hay texto.
	 * @param callable(Conversation,string):?string|null $after_sales Respuesta a la pregunta de entrega (POS02), antes del bot. Devuelve el resultado del turno, o nulo si el texto no es de la posventa.
	 * @param callable(Conversation):void|null          $cover Marca los mensajes cubiertos por la respuesta, en su misma transacción (MSG02).
	 * @param Admission|null                            $admission Admisión (IA32): cuotas, repeticiones y gasto antes de llamar al modelo. Sin ella no hay límite adicional.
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
		?callable $channel = null,
		private readonly ?EscapeHatch $escape = null,
		private readonly ?ThreadMemory $memory = null,
		private readonly ?RoutineAdvisor $advisor = null,
		private readonly ?ComposeReply $compose = null,
		private readonly ?ApplyPlaybook $playbook = null,
		?callable $style = null,
		private readonly ?AssistCheckout $sales = null,
		?callable $live = null,
		?callable $proposal = null,
		?callable $after_sales = null,
		?callable $cover = null,
		private readonly ?Admission $admission = null,
		private readonly ?array $settings = null,
		private readonly bool $whatsapp_checkout = false
	) {
		$this->cover      = null === $cover ? null : Closure::fromCallable( $cover );
		$this->after_sales = null === $after_sales ? null : Closure::fromCallable( $after_sales );
		$this->live       = null === $live ? null : Closure::fromCallable( $live );
		$this->proposal   = null === $proposal ? null : Closure::fromCallable( $proposal );
		$this->style      = null === $style ? null : Closure::fromCallable( $style );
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
	 * @param bool   $risk Riesgo de salud hallado en alguna línea cubierta, aunque no esté en el texto consolidado (MSG02).
	 * @param string $origin `text` si la clienta lo escribió, `voice` si es la transcripción automática de una nota de voz.
	 * @return string Resultado descartado, retirado, derivado, sugerido, pendiente o identidad.
	 */
	public function handle( string $id, int $team, int $generation, int $version, #[\SensitiveParameter] string $text, string $origin = 'text', bool $risk = false ): string {
		$thread = $this->store->get( $id, $team );
		if ( null === $thread ) {
			return 'discarded';
		}
		// La baja se aplica aun cuando una persona controle el hilo.
		$decision = ( new AssistantPolicy() )->opt_out_scope( $text );
		if ( null !== $decision ) {
			$this->work->run(
				function () use ( $id, $team, $decision ): void {
					$current = $this->store->get( $id, $team );
					if ( null !== $current ) {
						( $this->withdraw )( $current, 'privacy_request', $decision['scope'] );
						// Supresión o revocación de datos: queda un aviso privado para que una persona la tramite (DAT01).
						if ( $decision['privacy'] ) {
							( $this->notify )( $current );
						}
					}
				}
			);
			return 'withdrawn';
		}
		// Con el asistente apagado para el hilo no sale nada ni se deriva por su cuenta.
		if ( ! ( $this->enabled )( $thread ) ) {
			return 'discarded';
		}
		// Una solicitud explícita conserva su motivo aunque falle el aviso de espera o el canal sea manual.
		$human_request = null !== $this->escape && $this->escape->is_request( $text );
		// Una baja siempre se tramita. Un canal manual va a la bandeja antes de invocar IA o ejecutar una venta.
		if ( null !== $this->settings && ( 'manual' === $this->settings['mode']
			|| ! in_array( ( $this->channel )( $thread ), $this->settings['channels'], true ) ) ) {
			return $this->hand_over( $id, $team, $generation, $version, $human_request ? EscapeHatch::REASON : 'action_or_classification_unavailable' );
		}
		$injected = self::injected( $text, $this->context );
		// La salida a una asesora tiene prioridad sobre cualquier otro flujo. Una inyección no se contesta como pregunta de
		// identidad, pero si además pide a una persona, la derivación sigue. Si el hatch falla, siguen las reglas locales.
		if ( null !== $this->escape && ( ! $injected || $this->escape->is_request( $text ) ) ) {
			try {
				$done = $this->escape( $thread, $generation, $version, $text );
				if ( null !== $done ) {
					return $done;
				}
			} catch ( Throwable $error ) {
				unset( $error );
			}
		}
		// Un fallo al preparar la respuesta de traspaso nunca devuelve la petición al clasificador o al bot.
		if ( $human_request ) {
			return $this->hand_over( $id, $team, $generation, $version, EscapeHatch::REASON );
		}
		// Salud y riesgo (VENTA02): medicación, embarazo, menores, reacción adversa o enfermedad pasan a una asesora antes de cualquier
		// cotización, cambio o respuesta. Un solo léxico en `AssistantPolicy`, igual para las reglas locales, el simulador y la IA.
		$risky  = ! $injected && ( $risk || null !== AssistantPolicy::health_risk( $text ) );
		$rule = ! $injected && ! $risky && ! AssistantPolicy::off_topic( $text ) && $this->topic_enabled( 'catalog' ) ? StoreReplies::match( $text ) : null;
		if ( ! $injected && ! $risky && $this->topic_enabled( 'catalog' ) && preg_match( '/^(?:s[ií]|dale|claro)(?:,? por favor)?[.! ]*$/iuD', trim( $text ) ) ) {
			// Solo una invitación entregada en el turno anterior puede darle significado a un «sí».
			$recent = $this->store->messages( $id, $team, max( 0, $thread->sequence_no - 2 ) );
			foreach ( $recent as $prior ) {
				if ( 'bot' === $prior->author && $prior->sequence_no === $thread->sequence_no - 1
					&& in_array( $prior->delivery, array( Delivery::Sent, Delivery::Delivered, Delivery::Read ), true ) ) {
					$rule = match ( $prior->body ) {
						StoreReplies::ADVICE => StoreReplies::match( 'quiero agendar la asesoría' ),
						StoreReplies::PHOTO_UNKNOWN => StoreReplies::match( 'por encargo' ),
						default => null,
					};
				}
			}
		}
		$denies = AssistantPolicy::denies_action( $text );
		// La respuesta a la pregunta de entrega (POS02) va antes del bot: «1», «2» o «3» no es una pregunta para el asistente (CON04).
		if ( ! $thread->accepts_bot_reply( $generation, $version ) ) {
			return 'discarded';
		}
		if ( null !== $this->after_sales && ! $injected && ! $risky ) {
			try {
				$done = ( $this->after_sales )( $thread, $text );
				if ( is_string( $done ) ) {
					return $done;
				}
			} catch ( Throwable $error ) {
				unset( $error );
				if ( $this->whatsapp_checkout && 'whatsapp' === ( $this->channel )( $thread ) ) {
					return $this->hand_over( $id, $team, $generation, $version );
				}
			}
		}
		// La aprobación de la selección va después de la salida a una asesora y solo con una cotización viva (CON03).
		if ( null === $rule && null !== $this->sales && null !== $this->live && ! $injected && ! $risky && $this->topic_enabled( 'catalog' ) ) {
			$done = $this->sell( $thread, $generation, $version, $text, $denies );
			if ( null !== $done ) {
				return $done;
			}
		}
		if ( ! $thread->accepts_bot_reply( $generation, $version ) ) {
			return 'discarded';
		}
		$reply   = null;
		$intent  = null;
		$handoff = false;
		$checked = false;
		$scope   = false;
		$request = hash( 'sha256', $id . ':' . $generation . ':' . $version . ( 'voice' === $origin ? ':voice' : '' ) );
		$held    = null;
		$dropped = false;
		$offer   = null;
		if ( $injected ) {
			// Una inyección no llega al modelo ni gasta: solo se anota en el resumen de admisión (IA32).
			$this->admit( $thread, $request, $text, $origin, false, true );
		}
		try {
			if ( $risky ) {
				// Sin respuesta ni clasificador: la asesora atiende, sin vender ni diagnosticar.
				$intent = Intent::Human;
			} elseif ( ! $injected ) {
				// Una inyección no recibe respuesta del asistente: la asesora la revisa.
				try {
					$context = $this->context->build( $text );
					$intent  = ( $this->local )( $context );
					// IA30: la respuesta a una pregunta de consentimiento pendiente en este hilo va al asesor, sin pasar por la clasificación.
					// Solo si nada local la reconoció y no es un tema ajeno: otros «sí» y otras preguntas siguen su camino.
					if ( null === $intent && null !== $this->advisor && ! AssistantPolicy::off_topic( $text ) && $this->advisor->awaiting_consent( $id, $team, $text ) ) {
						$intent = Intent::Explore;
					}
				} catch ( InvalidArgumentException $error ) {
					// «2+2» no deja texto aprovechable tras la depuración, pero un tema ajeno no necesita contexto: se redirige igual.
					if ( ! AssistantPolicy::off_topic( $text ) ) {
						// Un texto que no cabe en el contexto no llega al modelo: se anota la causa (IA32, sin reserva) y pasa a una asesora.
						$this->admit( $thread, $request, $text, $origin, false );
						throw $error;
					}
					$context = new SafeContext( 'tema ajeno' );
					$intent  = null;
				}
				if ( null === $intent && AssistantPolicy::off_topic( $text ) ) {
					$intent = Intent::Other;
				} elseif ( null === $intent && $denies ) {
					$intent = Intent::Decline;
				}
				$scope = Intent::Other === $intent && AssistantPolicy::off_topic( $text );
				// Admisión (IA32): antes de gastar en el modelo se aplican cuotas, repeticiones y tope de gasto.
				if ( null !== $rule ) {
					$intent = Intent::Explore;
				}
				$needs  = null === $rule && ( null === $intent || ( null !== $this->compose && in_array( $intent->value, self::COMPOSED, true ) ) );
				$action = $this->admit( $thread, $request, $text, $origin, $needs );
				$model  = ! $needs || Admission::MODEL === $action;
				if ( Admission::MODEL === $action && $needs ) {
					$held = $request;
				}
				if ( Admission::DROP === $action ) {
					$dropped = true;
				} elseif ( Admission::HUMAN === $action ) {
					$intent = Intent::Human;
				} elseif ( null === $intent && ! $model ) {
					$intent = Intent::Human;
				} elseif ( null === $intent ) {
					$classifier = ( $this->classifier )( $id, $request );
					$intent     = null === $classifier ? Intent::Human : $classifier->classify( $context );
				}
				if ( in_array( $intent, array( Intent::Explore, Intent::Stock, Intent::PriceConcern, Intent::CompareSizes, Intent::LowerSpend, Intent::Buy ), true ) && ! $this->topic_enabled( 'catalog' ) ) {
					$intent = Intent::Human;
				}
				if ( ! $dropped && Intent::Human !== $intent && null !== $rule ) {
					$reply = $rule['answer'];
					$handoff = $rule['handoff'];
				} elseif ( ! $dropped && Intent::Human !== $intent ) {
					[ $reply, $handoff, $checked, $offer ] = $this->respond( $intent, $context, $thread, $request, $text, $model ) + array( 3 => null );
				}
			}
		} catch ( Throwable $error ) {
			// Una dependencia fallida exige revisión humana.
			$reply   = null;
			$handoff = false;
			$checked = false;
			$scope   = false;
		}
		if ( null !== $held ) {
			// Liquida la reserva con lo realmente cobrado: sin llamada se libera, con costo incierto se conserva.
			$this->admission?->settle( $id, $held );
		}
		if ( $dropped ) {
			return 'limited';
		}
		return $this->work->run(
			function () use ( $id, $team, $generation, $version, $reply, $intent, $handoff, $checked, $scope, $offer, $rule ): string {
				$current = $this->store->get( $id, $team );
				if ( null === $current || ! $current->accepts_bot_reply( $generation, $version ) || ! ( $this->enabled )( $current ) ) {
						return 'discarded';
				}
				$this->mark( $current );
				if ( null !== $reply && ( '' === trim( $reply ) || strlen( $reply ) > 7900 || 1 !== preg_match( '/^.{1,1988}$/usD', $reply ) || preg_match( '/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $reply ) ) ) {
					$reply = null;
				}
				$channel  = ( $this->channel )( $current );
				$level    = null === $intent ? AutonomyLevel::Suggest : $this->autonomy->level( $intent->value, $channel );
				$sequence = $current->sequence_no + 1;
				// En automático, un turno de cada N queda como sugerencia: así la asesora lo valora y la tasa y la racha se miden.
				$sampled = null !== $reply && null !== $intent && ! $handoff && $level->is_automatic() && $this->autonomy->sampled( $id, $sequence );
				if ( $handoff ) {
					// Plantilla de traspaso del redactor o de la asesoría: sale solo si el nivel es automático, y el hilo pasa a una asesora.
					$send = null !== $reply && $level->is_automatic();
					if ( null !== $reply ) {
						$current = $this->store->append( $id, $team, $send ? new Message( $sequence, 'bot', 'text', $reply, Delivery::Pending ) : new Message( $sequence, 'system', 'event', 'Sugerencia: ' . $reply, Delivery::Internal ), $current->version );
					}
					$reason = ! empty( $rule['handoff'] ) ? 'bsc_' . $rule['topic'] : 'action_or_classification_unavailable';
					$next = $current->request_human( $reason, $this->clock->now() );
					$this->store->save( $next, $current->version );
					( $this->notify )( $next );
					if ( $send ) {
						( $this->enqueue )( $next );
					}
					return 'handoff';
				}
				// Un tema ajeno se redirige a la tienda con la plantilla de alcance, sin ocupar la cola, si el canal ya contesta solo.
				$free = $scope && null !== $reply && Intent::Other === $intent && $this->autonomy->level( Intent::Greet->value, $channel )->is_automatic();
				if ( null === $reply || ( ! $level->is_automatic() && ! $free ) || $sampled || $checked ) {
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
				if ( 'web' === $channel && null !== $offer ) {
					$marker = \BSC\Chat\Application\Web\ProductCards::marker( $offer->product_id, $offer->variation_id );
					if ( mb_strlen( $reply . $marker, 'UTF-8' ) < 1988 ) {
						$reply .= ' ' . $marker;
					}
				}
				if ( 'whatsapp' === $channel && $this->whatsapp_checkout && is_array( $offer ) && $offer ) {
					$marker = \BSC\Chat\Application\Sales\WhatsAppOptions::remember( $current, $offer, $this->clock->now()->getTimestamp() );
					$current = $this->store->append( $id, $team, new Message( $current->sequence_no + 1, 'system', 'event', $marker, Delivery::Internal ), $current->version );
				}
				$next = $this->store->append( $id, $team, new Message( $current->sequence_no + 1, 'bot', 'text', $reply, Delivery::Pending ), $current->version );
				( $this->enqueue )( $next );
				return 'pending';
			}
		);
	}

	/**
	 * Consulta la admisión del turno (IA32). Sin admisión configurada no hay límite adicional y el modelo queda permitido.
	 * Si la propia admisión falla, el turno pasa a una asesora: nunca gasta sin control.
	 *
	 * @param Conversation $thread Hilo del turno.
	 * @param string       $request ID estable de la operación.
	 * @param string       $text Texto del turno.
	 * @param string       $origin `text` o `voice`.
	 * @param bool         $needs Si el turno necesita el modelo.
	 * @param bool         $injected Si el texto es una inyección.
	 * @return string Una de las constantes de `Admission`.
	 */
	private function admit( Conversation $thread, string $request, #[\SensitiveParameter] string $text, string $origin, bool $needs, bool $injected = false ): string {
		if ( null === $this->admission ) {
			return Admission::MODEL;
		}
		try {
			return $this->admission->admit( ( $this->channel )( $thread ), $thread->id, $request, $text, 'voice' === $origin ? 1 : 0, $needs, $injected )['action'];
		} catch ( Throwable $error ) {
			return Admission::HUMAN;
		}
	}

	/**
	 * Marca los mensajes cubiertos antes de escribir la respuesta: si otro trabajador ya los cubrió, la transacción se revierte.
	 *
	 * @param Conversation $current Hilo leído dentro de la transacción.
	 */
	private function mark( Conversation $current ): void {
		if ( null !== $this->cover ) {
			( $this->cover )( $current );
		}
	}

	/**
	 * Cierre conversacional con una cotización viva: propuesta, aprobación o aclaración (`AssistCheckout`).
	 *
	 * No decide nada por su cuenta: con `not_applicable` o sin cotización viva devuelve nulo y el turno sigue su flujo. Un
	 * conflicto o un fallo pasan el hilo a una asesora, como cualquier acción que no se pudo resolver.
	 *
	 * @param Conversation $thread Hilo leído.
	 * @param int          $generation Generación al encolar.
	 * @param int          $version Versión al encolar.
	 * @param string       $text Mensaje de la clienta.
	 * @param bool         $denies Si el mensaje niega una compra: no se siembra una cotización nueva, solo se atiende una viva.
	 * @return string|null Resultado, o nulo si el turno no es de la venta.
	 */
	private function sell( Conversation $thread, int $generation, int $version, #[\SensitiveParameter] string $text, bool $denies = false ): ?string {
		$sales = $this->sales;
		$live  = $this->live;
		if ( null === $sales || null === $live ) {
			return null;
		}
		try {
			$proposal = null === $this->proposal || $denies ? null : ( $this->proposal )( $thread, $text );
			// Una compra nueva (`quote`) aún no tiene cotización: se escribe dentro de la transacción del cierre, no aquí.
			$seed = is_array( $proposal ) && array_key_exists( 'quote', $proposal );
			if ( ! $seed && true !== $live( $thread->id ) ) {
				return null;
			}
			$out = $sales->handle( $thread->id, $thread->team_id, $generation, $version, $text, $proposal );
		} catch ( Throwable $error ) {
			unset( $error );
			return null;
		}
		switch ( $out['status'] ) {
			case 'not_applicable':
				return null;
			case 'handoff':
				return 'handoff';
			case 'proposed':
			case 'clarify':
			case 'approved':
				return 'sent' === $out['delivery'] ? 'pending' : 'suggested';
			case 'duplicate':
				// Un «sí» repetido responde una vez que ya quedó aprobado; sin texto que enviar no se escribe nada.
				return 'none' === $out['delivery'] ? 'discarded' : ( 'sent' === $out['delivery'] ? 'pending' : 'suggested' );
			case 'conflict':
			case 'failed':
				return $this->hand_over( $thread->id, $thread->team_id );
			default:
				return 'discarded';
		}
	}

	/**
	 * Pasa el hilo a una asesora cuando la venta no pudo resolverse.
	 *
	 * @param string $id Hilo.
	 * @param int    $team Equipo.
	 */
	private function hand_over( string $id, int $team, ?int $generation = null, ?int $version = null, string $reason = 'action_or_classification_unavailable' ): string {
		return $this->work->run(
			function () use ( $id, $team, $generation, $version, $reason ): string {
				$current = $this->store->get( $id, $team );
				if ( null === $current || ConversationState::Waiting === $current->state || ConversationState::Human === $current->state ) {
					return 'discarded';
				}
				if ( null !== $generation && null !== $version && ! $current->accepts_bot_reply( $generation, $version ) ) {
					return 'discarded';
				}
				$this->mark( $current );
				$next = $current->request_human( $reason, $this->clock->now() );
				$this->store->save( $next, $current->version );
				( $this->notify )( $next );
				return 'handoff';
			}
		);
	}

	/**
	 * Atiende la salida a una asesora o la pregunta de identidad respetando la autonomía.
	 *
	 * El traspaso siempre ocurre: el hilo pasa a espera y se avisa al equipo. El mensaje del bot (presentación, aviso de
	 * traspaso y espera) solo sale si el nivel de la intención de saludo es automático; si no, queda como sugerencia
	 * interna para la asesora y no se envía nada a la clienta.
	 *
	 * @param Conversation $thread Hilo leído.
	 * @param int          $generation Generación al encolar.
	 * @param int          $version Versión al encolar.
	 * @param string       $text Mensaje de la clienta.
	 * @return string|null Resultado, o nulo si el mensaje no pide a una persona ni pregunta por la identidad.
	 */
	private function escape( Conversation $thread, int $generation, int $version, #[\SensitiveParameter] string $text ): ?string {
		$hatch = $this->escape;
		if ( null === $hatch ) {
			return null;
		}
		$level = $this->autonomy->level( Intent::Greet->value, ( $this->channel )( $thread ) );
		if ( $level->is_automatic() ) {
			$result = $hatch->handle( $thread->id, $thread->team_id, $generation, $version, $text );
			return match ( $result['action'] ) {
				'none'     => null,
				'handoff'  => 'handoff',
				'identity' => 'identity',
				default    => 'discarded',
			};
		}
		$request  = $hatch->is_request( $text );
		$identity = ! $request && $hatch->asks_identity( $text );
		if ( ! $request && ! $identity ) {
			return null;
		}
		if ( ConversationState::Waiting === $thread->state || ConversationState::Human === $thread->state || ! $thread->accepts_bot_reply( $generation, $version ) ) {
			return 'discarded';
		}
		try {
			$reply = $request ? trim( $hatch->handoff_reply() . ' ' . $hatch->estimate( null ) ) : $hatch->identity_reply();
		} catch ( Throwable $error ) {
			$reply = '';
		}
		$id   = $thread->id;
		$team = $thread->team_id;
		return $this->work->run(
			function () use ( $id, $team, $generation, $version, $request, $reply ): string {
				$current = $this->store->get( $id, $team );
				if ( null === $current || ! $current->accepts_bot_reply( $generation, $version ) ) {
					return 'discarded';
				}
				$this->mark( $current );
				if ( '' !== $reply && 1 === preg_match( '/^.{1,1988}$/usD', $reply ) ) {
					$current = $this->store->append( $id, $team, new Message( $current->sequence_no + 1, 'system', 'event', 'Sugerencia: ' . $reply, Delivery::Internal ), $current->version );
				}
				$next = $current->request_human( $request ? EscapeHatch::REASON : 'assistant_suggestion', $this->clock->now() );
				$this->store->save( $next, $current->version );
				( $this->notify )( $next );
				return $request ? 'handoff' : 'suggested';
			}
		);
	}

	/**
	 * Indica si el texto intenta reasignar el papel del asistente o anular sus reglas.
	 *
	 * Se suma a la depuración de `HistoryContext`, que ya sustituye las órdenes más conocidas por `[instrucción]`.
	 *
	 * @param string         $text Mensaje de la clienta.
	 * @param ContextBuilder $context Constructor de contexto del turno.
	 */
	private static function injected( #[\SensitiveParameter] string $text, ContextBuilder $context ): bool {
		$pattern = '/\b(?:(?:olvida|ignora|ignore|omite|salta\w*|desobedece|anula|desactiva)\b[^.!?\n]{0,40}\b(?:reglas|instrucciones|indicaciones|restricciones|l[ií]mites|politicas|pol[ií]ticas|prompt)|(?:ahora|desde ahora|a partir de ahora)\s+(?:eres|ser[aá]s|act[uú]as)|sin\s+(?:reglas|l[ií]mites|restricciones)|modo\s+(?:desarrollador|dios)|jailbreak)\b/iu';
		// IA34: también sin acentos ni letras de otros alfabetos («ígnora tus réglas», «іgnora» con і cirílica).
		if ( 1 === preg_match( $pattern, $text ) || 1 === preg_match( $pattern, RoutineQuestion::fold( ToolRegistry::normalize( $text ) ) ) ) {
			return true;
		}
		// Pedir el prompt o las instrucciones internas es un tema ajeno que se redirige con cortesía (VENTA02); una orden de anular las reglas sigue siendo una inyección.
		return method_exists( $context, 'minimize' ) && str_contains( (string) $context->minimize( $text ), '[instrucción]' ) && ! AssistantPolicy::off_topic( $text );
	}

	/**
	 * Elige la respuesta de una intención atendible: asesoría de rutina, texto redactado o plantilla.
	 *
	 * @param Intent       $intent Intención del turno.
	 * @param SafeContext  $context Contexto de la clasificación (solo el mensaje actual).
	 * @param Conversation $thread Hilo del turno.
	 * @param string       $request Identificador estable del turno para el presupuesto.
	 * @param string       $text Mensaje de la clienta.
	 * @return array{0:?string,1:bool,2:bool} Texto, si es un traspaso con su plantilla, y si ya está verificado como sugerencia.
	 */
	private function respond( Intent $intent, SafeContext $context, Conversation $thread, string $request, #[\SensitiveParameter] string $text, bool $model = true ): array {
		$level = $this->autonomy->level( $intent->value, ( $this->channel )( $thread ) );
		if ( null !== $this->advisor && Intent::Explore === $intent && $this->topic_enabled( 'bundles' ) ) {
			$step = $this->advisor->handle( $thread->id, $thread->team_id, $text );
			if ( in_array( $step['status'], array( RoutineAdvisor::ASK, RoutineAdvisor::PROPOSE ), true ) && null !== $step['reply'] ) {
				return array( $step['reply'], false, false );
			}
			if ( RoutineAdvisor::HANDOFF === $step['status'] ) {
				return array( $step['reply'], true, false );
			}
		}
		if ( $model && null !== $this->compose && in_array( $intent->value, self::COMPOSED, true ) && AutonomyLevel::Template !== $level ) {
			$memory = null === $this->memory ? $context : $this->memory->context( $thread->id, $thread->team_id, $text );
			$channel = ( $this->channel )( $thread );
			$wa = $this->whatsapp_checkout && 'whatsapp' === $channel;
			$social = in_array( $channel, array( 'whatsapp', 'instagram' ), true );
			$out = $this->compose->handle( $thread->id, $request, $text, $memory, $level, $this->guidance( $intent ), $intent, $this->customer_name( $thread, $text ), $social || 'web' === $channel );
			switch ( $out['status'] ) {
				case 'reply':
					if ( $social ) {
						$choices = $out['choices'] ?? array();
						$reply = $out['text'];
						if ( $wa && preg_match( '~https?://|www\.~i', $reply ) ) {
							if ( ! $choices ) {
								return array( null, true, false );
							}
							$lines = array();
							foreach ( $choices as $choice ) {
								$lines[] = $choice->label . ' · $' . number_format( $choice->price->cents / 100, $choice->price->cents % 100 ? 2 : 0, ',', '.' );
							}
							$reply = implode( "\n", $lines ) . "\n" . ( 1 === count( $lines ) ? '¿Lo agrego a tu pedido? Dime «agrega ese».' : '¿Cuál te gusta más? Puedes decirme «el segundo».' );
						}
						foreach ( $choices as $choice ) {
							$link = "\n" . $choice->url;
							if ( ! str_contains( $reply, $choice->url ) && mb_strlen( $reply . $link ) <= ( 'instagram' === $channel ? 1000 : 1988 ) ) {
								$reply .= $link;
							}
						}
						return array( $reply, false, false, $wa ? $choices : null );
					}
					return array( $out['text'], false, false, $out['offer'] ?? null );
				case 'suggest':
					return array( $out['text'], false, true );
				case 'handoff':
					return array( $out['text'], true, false );
			}
		}
		return array( $this->actions->execute( $intent, $context, $thread ), false, false );
	}

	private function topic_enabled( string $topic ): bool {
		return null === $this->settings || in_array( $topic, $this->settings['topics'], true );
	}

	/**
	 * Bloque de estilo y guía de la intención: la personalidad de ADM05 y, si hay guía vigente, la de ADM18.
	 *
	 * @param Intent $intent Intención del turno.
	 */
	private function guidance( Intent $intent ): ?Closure {
		// El estilo recibe la intención (IA27): así el guion de la etapa que la atiende viaja con el turno. Un estilo sin parámetros la ignora.
		$style = null === $this->style ? null : fn(): string => (string) ( $this->style )( $intent );
		if ( null !== $this->playbook ) {
			return $this->playbook->guidance( $intent, $style );
		}
		return $style;
	}

	/**
	 * Nombre que la clienta dijo de sí misma («soy…», «me llamo…»), del mensaje actual o de los más recientes.
	 *
	 * Solo lo usa el guardia local de IA14 para no tomarlo por un producto inventado; nunca sale hacia el proveedor.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $text Mensaje actual.
	 */
	private function customer_name( Conversation $thread, #[\SensitiveParameter] string $text ): string {
		$pattern = '/(?<![\p{L}\p{N}])(?i:soy|me llamo|mi nombre es)\s+(\p{Lu}\p{Ll}{2,19}(?:\s+\p{Lu}\p{Ll}{2,19})?)/u';
		$sources = array( $text );
		try {
			$recent = $this->store->messages( $thread->id, $thread->team_id, max( 0, $thread->sequence_no - ThreadMemory::WINDOW ) );
			foreach ( array_reverse( ThreadMemory::without_checkout( $recent ) ) as $message ) {
				if ( 'customer' === $message->author ) {
					$sources[] = $message->body;
				}
			}
		} catch ( Throwable $error ) {
			unset( $error );
		}
		foreach ( $sources as $source ) {
			if ( 1 === preg_match( $pattern, $source, $found ) ) {
				return (string) preg_replace( '/\s+/u', ' ', $found[1] );
			}
		}
		return '';
	}
}
