<?php
/**
 * Asesoría de rutina guiada: preguntas cortas y una propuesta armada por el servidor.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Assistant\ThreadMemory;
use BSC\Chat\Application\Knowledge\CheckCompatibility;
use BSC\Chat\Application\Knowledge\RoutineOrder;
use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Assistant\SaleState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Loyalty\SkinProfile;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Ports\ContextMinimizer;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use InvalidArgumentException;
use Throwable;
use SensitiveParameter;

/**
 * Hace una pregunta por mensaje y arma hasta dos opciones con productos disponibles.
 *
 * No guarda estado propio: lo respondido se reconstruye leyendo el hilo, igual
 * que la memoria de IA12. Una pregunta es un mensaje del bot cuyo texto coincide
 * con el de una pregunta; la respuesta es el mensaje de la clienta que sigue.
 * Por eso abandonar a mitad no pierde nada, y retomar continúa donde iba.
 *
 * Los textos salen de las plantillas `routine-question` y `routine-proposal`.
 * Los productos, precios y el subtotal salen del servidor. Nada de lo que escribe
 * la clienta se repite ni llega al texto: solo etiquetas de vocabulario cerrado.
 */
final class RoutineAdvisor {
	public const ASK       = 'ask';
	public const PROPOSE   = 'propose';
	public const HANDOFF   = 'handoff';
	public const ABANDONED = 'abandoned';

	/** Pasos de la rutina por prioridad: si el presupuesto no alcanza, se llevan primero los primeros. */
	private const PRIORITY = array( 'protector solar', 'crema', 'limpiador', 'sérum' );

	/** Veces que se repite una pregunta antes de darla por saltada. */
	private const RETRIES = 1;

	/**
	 * Respuesta afirmativa clara a la pregunta de guardar: un sí (o equivalente) y, como mucho, relleno de cortesía o «guárdalo».
	 * «Sí me interesa la rutina» es interés, no permiso; con cualquier otra cosa detrás no vale. Sin tildes.
	 */
	private const AGREE = '/^\W*(?:(?:si|claro|dale|ok|okay|vale|listo|de acuerdo|por supuesto|acepto|autorizo)(?:\W+(?:si|que si|claro|por favor|gracias|por supuesto|de acuerdo|ok|dale|guardalo|guardala|puedes guardarlo|puedes guardarla))*|guardalo|guardala|puedes guardarlo|puedes guardarla)\W*$/u';

	/** Rechazo de toda la asesoría: mensajes cortos, no respuestas a una pregunta («no quiero alcohol»). */
	private const DECLINE = '/^\W*(?:no(?:\s+gracias)?|no\s+gracias|no\s+por\s+ahora|ahora\s+no|mejor\s+no|no\s+me\s+interesa|no\s+(?:la\s+)?(?:quiero|necesito|deseo)(?:\s+(?:la|una|esa|ninguna))?(?:\s+(?:rutina|asesoria|recomendacion|propuesta))?|dejalo\s+asi|deja\s+asi|asi\s+esta\s+bien|ya\s+no|no\s+quiero\s+seguir|no\s+quiero\s+mas\s+preguntas|ya\s+no\s+quiero(?:\s+(?:la\s+)?rutina)?)\W*$/u';

	/** Máximo de preguntas de una guía publicada. */
	private const MAX_QUESTIONS = 4;

	/**
	 * Recibe lectura del hilo, memoria, compositor, fuente de ofertas y guía opcional.
	 *
	 * @param ConversationStore $store Lectura del hilo.
	 * @param ThreadMemory      $memory Estado de la venta de IA12.
	 * @param ContextMinimizer  $minimizer Reservado: la lista de IA12 deriva aunque la mención esté negada («no tengo alergias»), por eso la salud se decide con `RoutineQuestion::is_health`.
	 * @param ReplyComposer     $copy Textos aprobados.
	 * @param Closure           $offers Candidatos de Growth y catálogo para una necesidad en vocabulario cerrado.
	 * @param Closure|null      $wording Punto de extensión de ADM18: preguntas de seguimiento por tipo, en orden.
	 * @param CheckCompatibility|null $compat IA20: compatibilidad y orden con datos curados. Con ella, la propuesta (IA30) solo combina productos con ficha validada y sin conflicto, los ordena y cita la fuente.
	 * @param Closure|null      $facts Ficha curada por producto (int a ?array, forma de `ProductFacts::for_product`). Sin ficha el producto no entra a la propuesta.
	 * @param Closure|null      $keep Guarda el perfil con permiso (clave de deduplicación, perfil, hilo, equipo, versión de la política). Con él, antes de proponer se pregunta si puede recordar el perfil (plantilla `routine-consent`); sin él no hay pregunta y nada se guarda. Solo se llama si la clienta lo autorizó en el hilo; sin permiso nada se conserva.
	 * @param RoutineOrder       $order Comparador de pasos.
	 * @param Closure|null      $verified Dice si el hilo tiene una cuenta verificada donde guardar (hilo, equipo a bool). Sin cuenta verificada no se pregunta si puede recordar el perfil, porque no se guardaría nada. Sin este argumento se asume que sí.
	 * @phpstan-param Closure(string):array<int,ProductOffer> $offers
	 * @phpstan-param (Closure(string,int):bool)|null $verified
	 * @phpstan-param (Closure():array<string,string>)|null $wording
	 * @phpstan-param (Closure(int):?array<string,mixed>)|null $facts
	 * @phpstan-param (Closure(string,SkinProfile,string,int,string):void)|null $keep
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly ThreadMemory $memory,
		private readonly ContextMinimizer $minimizer,
		private readonly ReplyComposer $copy,
		private readonly Closure $offers,
		private readonly ?Closure $wording = null,
		private readonly ?CheckCompatibility $compat = null,
		private readonly ?Closure $facts = null,
		private readonly ?Closure $keep = null,
		private readonly RoutineOrder $order = new RoutineOrder(),
		private readonly ?Closure $verified = null
	) {}

	/**
	 * Responde al turno de la clienta dentro de la asesoría.
	 *
	 * El llamador decide cuándo entra (intención de explorar o pedir una rutina)
	 * y, mientras haya una pregunta abierta, sigue enviando aquí los mensajes.
	 *
	 * @param string $id Hilo verificado.
	 * @param int    $team Equipo verificado.
	 * @param string $text Mensaje de la clienta.
	 * @return array{status:string, reply:?string, answers:array<string,string|int|null>, remembered:bool}
	 */
	public function handle( string $id, int $team, #[SensitiveParameter] string $text ): array {
		$questions = $this->questions();
		$seen      = $this->visible( $id, $team, $text );
		$run       = $this->replay( $seen, $questions );
		$answers   = $run['answers'];
		if ( $this->remembers_condition( $seen, $text ) || RoutineQuestion::is_health( $text ) || RoutineQuestion::is_unsafe( $text ) || self::health_risk( $text ) ) {
			return $this->result( self::HANDOFF, $this->copy->render( 'handoff' ), $answers );
		}
		// Consentimiento explícito: la respuesta a la pregunta decide si se guarda el perfil. Negarse no quita la rutina.
		$consent = $this->can_ask_consent( $id, $team ) ? $this->copy->render( 'routine-consent' ) : null;
		if ( null !== $consent && $this->asked( $seen, $consent ) ) {
			if ( RoutineQuestion::is_off_topic( $text ) ) {
				return $this->result( self::ABANDONED, null, $answers );
			}
			$known = $this->known( $id, $team, $text, $seen, $answers, false );
			$key   = 1 === preg_match( self::AGREE, RoutineQuestion::fold( $text ) ) && ! RoutineQuestion::is_unsafe( $text ) ? $this->dedup_key( $id, $seen, $text ) : null;
			return $this->propose( $known, $answers, $key, $id, $team, 'routine-consent-' . substr( hash( 'sha256', $consent ), 0, 12 ) );
		}
		// La rutina es voluntaria: un «no, gracias» la cierra sin insistir ni repetir la pregunta.
		if ( self::declines( $text ) ) {
			return $this->result( self::ABANDONED, null, $answers );
		}
		$awaiting = $run['awaiting'];
		// Una asesoría terminada no se retoma: la siguiente petición empieza de cero.
		$fresh = null === $awaiting && $this->complete( $answers, $questions );
		if ( $fresh ) {
			$answers = array();
		}
		if ( null !== $awaiting ) {
			$question = $questions[ $awaiting ]['question'];
			$value    = RoutineQuestion::is_skip( $text ) ? null : $question->read( $text );
			if ( null !== $value ) {
				$answers[ $question->value ] = $value;
			} elseif ( RoutineQuestion::is_skip( $text ) || ( ! RoutineQuestion::is_off_topic( $text ) && $run['tries'] >= self::RETRIES ) ) {
				$answers[ $question->value ] = null;
			} elseif ( RoutineQuestion::is_off_topic( $text ) ) {
				return $this->result( self::ABANDONED, null, $answers );
			} else {
				return $this->ask( $questions[ $awaiting ]['prompt'], $answers );
			}
		}
		$known = $this->known( $id, $team, $text, $seen, $answers, $fresh );
		foreach ( $questions as $item ) {
			if ( ! array_key_exists( $item['question']->value, $known ) ) {
				return $this->ask( $item['prompt'], $answers );
			}
		}
		// Antes de proponer, si se puede recordar el perfil, se pide permiso explícito.
		if ( null !== $consent ) {
			return $this->result( self::ASK, $consent, $answers );
		}
		return $this->propose( $known, $answers, null, $id, $team, '' );
	}

	/**
	 * Riesgo de salud según `AssistantPolicy::health_risk`, que no entiende negaciones.
	 *
	 * Solo se perdona una alergia o reacción claramente negada («no tengo alergias»), igual que hace `RoutineQuestion`;
	 * medicación, embarazo, menores y condiciones derivan siempre.
	 *
	 * @param string $text Mensaje del turno.
	 */
	private static function health_risk( #[SensitiveParameter] string $text ): bool {
		$risk = AssistantPolicy::health_risk( $text );
		if ( null === $risk ) {
			return false;
		}
		if ( 'adverse' !== $risk ) {
			return true;
		}
		$plain = RoutineQuestion::fold( $text );
		return 1 !== preg_match( '/^\W*(?:no|sin|nunca|ninguna?)\s+(?:tengo\s+|presento\s+|he\s+tenido\s+|sufro\s+de\s+)?(?:alergi\w*|reaccion\w*)\b/u', $plain )
			|| 1 === preg_match( '/\b(?:pero|aunque|aunque si|y)\s+(?:me\s+)?(?:salio|salieron|ardio|arde|pica|pico|irrito|hincho|brotaron)\b/u', $plain );
	}

	/**
	 * Indica si se puede preguntar por guardar el perfil: hay guardado conectado y la cuenta del hilo está verificada.
	 *
	 * @param string $id Hilo verificado.
	 * @param int    $team Equipo verificado.
	 */
	private function can_ask_consent( string $id, int $team ): bool {
		if ( null === $this->keep ) {
			return false;
		}
		if ( null === $this->verified ) {
			return true;
		}
		try {
			return true === ( $this->verified )( $id, $team );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Indica si el mensaje rechaza la asesoría entera.
	 *
	 * @param string $text Mensaje del turno.
	 */
	private static function declines( #[SensitiveParameter] string $text ): bool {
		return 1 === preg_match( self::DECLINE, RoutineQuestion::fold( $text ) ) && ! RoutineQuestion::is_skip( $text );
	}

	/**
	 * Indica si el último mensaje visible es la pregunta de consentimiento, sin respuesta todavía.
	 *
	 * @param Message[] $seen Mensajes anteriores al turno.
	 * @param string    $consent Texto de la pregunta.
	 */
	private function asked( array $seen, string $consent ): bool {
		return array() !== $seen && 'customer' !== end( $seen )->author && end( $seen )->body === $consent;
	}

	/**
	 * Clave estable de este cierre: repetir el mismo turno tras una interrupción no guarda dos veces.
	 *
	 * @param string    $id Hilo.
	 * @param Message[] $seen Mensajes anteriores al turno.
	 * @param string    $text Mensaje del turno.
	 */
	private function dedup_key( string $id, array $seen, #[SensitiveParameter] string $text ): string {
		$last = array() === $seen ? 0 : end( $seen )->sequence_no;
		return substr( hash( 'sha256', $id . '|' . $last . '|' . trim( (string) preg_replace( '/\s+/u', ' ', $text ) ) ), 0, 32 );
	}

	/**
	 * Indica si la clienta mencionó embarazo, lactancia o un tratamiento médico dentro de la ventana del hilo.
	 *
	 * @param Message[] $seen Mensajes anteriores al turno.
	 * @param string    $text Mensaje del turno.
	 */
	private function remembers_condition( array $seen, #[SensitiveParameter] string $text ): bool {
		if ( RoutineQuestion::is_persistent( $text ) ) {
			return true;
		}
		foreach ( $seen as $message ) {
			if ( 'customer' === $message->author && RoutineQuestion::is_persistent( $message->body ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Indica si en este hilo hay una pregunta de consentimiento sin contestar: el último mensaje visible antes del turno es esa pregunta.
	 *
	 * Sin guardado conectado no hay pregunta y devuelve falso. Ante cualquier fallo de lectura también. Lo usa el turno para
	 * que la respuesta («sí», «no») llegue al asesor aunque no se clasifique como explorar, sin capturar otros mensajes.
	 *
	 * @param string $id Hilo verificado.
	 * @param int    $team Equipo verificado.
	 * @param string $text Mensaje del turno, que puede estar ya guardado.
	 */
	public function awaiting_consent( string $id, int $team, #[SensitiveParameter] string $text ): bool {
		if ( ! $this->can_ask_consent( $id, $team ) ) {
			return false;
		}
		try {
			return $this->asked( $this->visible( $id, $team, $text ), $this->copy->render( 'routine-consent' ) );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Lo respondido hasta ahora, para retomar o auditar tras abandonar.
	 *
	 * @param string $id Hilo verificado.
	 * @param int    $team Equipo verificado.
	 * @return array<string,string|int|null>
	 */
	public function progress( string $id, int $team ): array {
		return $this->replay( $this->visible( $id, $team, '' ), $this->questions() )['answers'];
	}

	/**
	 * Preguntas vigentes: las de una guía válida, o las cuatro fijas.
	 *
	 * @return list<array{question:RoutineQuestion, prompt:string, text:string}>
	 */
	private function questions(): array {
		$planned = array();
		foreach ( RoutineQuestion::cases() as $question ) {
			$planned[ $question->value ] = $question->prompt();
		}
		if ( null !== $this->wording ) {
			try {
				$custom = ( $this->wording )();
			} catch ( Throwable $error ) {
				unset( $error );
				$custom = null;
			}
			if ( is_array( $custom ) && $this->valid_wording( $custom ) ) {
				$planned = $custom;
			}
		}
		$result = array();
		foreach ( $planned as $key => $prompt ) {
			$question = RoutineQuestion::from( (string) $key );
			$result[] = array(
				'question' => $question,
				'prompt'   => $prompt,
				'text'     => $this->copy->render( 'routine-question', array( 'question' => $prompt ) ),
			);
		}
		return $result;
	}

	/**
	 * Una guía vale si usa tipos conocidos, no repite ninguno y cada texto es una sola pregunta corta.
	 *
	 * @param array<mixed> $custom Texto por tipo de pregunta.
	 * @phpstan-assert-if-true array<string,string> $custom
	 */
	private function valid_wording( array $custom ): bool {
		if ( array() === $custom || count( $custom ) > self::MAX_QUESTIONS ) {
			return false;
		}
		$seen = array();
		foreach ( $custom as $key => $prompt ) {
			if ( ! is_string( $key ) || null === RoutineQuestion::tryFrom( $key ) || ! is_string( $prompt )
				|| 1 !== preg_match( '/^[\p{L}\p{N} ¿?¡!.,;:()«»\-]{5,200}$/uD', $prompt )
				|| 1 !== substr_count( $prompt, '?' ) || 1 !== substr_count( $prompt, '¿' ) || strpos( $prompt, '¿' ) > strpos( $prompt, '?' )
				|| RoutineQuestion::is_unsafe( $prompt ) || RoutineQuestion::is_promise( $prompt ) || RoutineQuestion::is_health( $prompt ) ) {
				return false;
			}
			$same = preg_replace( '/[^a-z0-9]+/', ' ', RoutineQuestion::fold( $prompt ) );
			if ( isset( $seen[ $same ] ) ) {
				return false;
			}
			$seen[ $same ] = true;
		}
		return true;
	}

	/**
	 * Mensajes del hilo que la clienta vio, sin el turno actual si ya está guardado.
	 *
	 * @param string $id Hilo.
	 * @param int    $team Equipo.
	 * @param string $current Mensaje del turno.
	 * @return list<Message>
	 */
	private function visible( string $id, int $team, #[SensitiveParameter] string $current ): array {
		$thread = $this->store->get( $id, $team );
		if ( null === $thread ) {
			return array();
		}
		$seen    = array( Delivery::Received, Delivery::Sent, Delivery::Delivered, Delivery::Read );
		$visible = array_values(
			array_filter(
				$this->store->messages( $id, $team, max( 0, $thread->sequence_no - ThreadMemory::WINDOW ) ),
				static fn( Message $m ): bool => 'system' !== $m->author && 'text' === $m->kind && in_array( $m->delivery, $seen, true )
			)
		);
		return $this->without_current( $visible, $current );
	}

	/**
	 * Quita del final los mensajes de la clienta que forman el turno actual, si ya están guardados.
	 *
	 * Compara por igualdad del texto (espacios normalizados), no por «contiene», para que un
	 * mensaje corto anterior no se confunda con el turno. Una entrada agrupada son varios
	 * mensajes seguidos de la clienta.
	 *
	 * @param Message[] $visible Mensajes del hilo.
	 * @param string    $current Entrada del turno.
	 * @return list<Message>
	 */
	private function without_current( array $visible, #[SensitiveParameter] string $current ): array {
		$target = trim( (string) preg_replace( '/\s+/u', ' ', $current ) );
		if ( '' === $target ) {
			return $visible;
		}
		$tail = array();
		$last = count( $visible ) - 1;
		for ( $i = $last; $i >= 0 && $i > $last - 10 && 'customer' === $visible[ $i ]->author; --$i ) {
			array_unshift( $tail, trim( (string) preg_replace( '/\s+/u', ' ', $visible[ $i ]->body ) ) );
			if ( implode( ' ', $tail ) === $target ) {
				return array_slice( $visible, 0, $i );
			}
		}
		return $visible;
	}

	/**
	 * Reconstruye respuestas, pregunta abierta y reintentos desde el hilo.
	 *
	 * @param Message[]                                                         $visible Mensajes anteriores al turno.
	 * @param list<array{question:RoutineQuestion, prompt:string, text:string}> $questions Preguntas vigentes.
	 * @return array{answers:array<string,string|int|null>, awaiting:?int, tries:int}
	 */
	private function replay( array $visible, array $questions ): array {
		$answers  = array();
		$awaiting = null;
		$tries    = 0;
		foreach ( $visible as $message ) {
			if ( 'customer' !== $message->author ) {
				$index = $this->index_of( $message->body, $questions );
				if ( null === $index ) {
					// Otro servicio respondió en medio: la pregunta abierta sigue abierta.
					continue;
				}
				if ( $this->complete( $answers, $questions ) ) {
					$answers = array();
				}
				$tries    = $awaiting === $index ? $tries + 1 : 0;
				$awaiting = $index;
				continue;
			}
			if ( RoutineQuestion::is_health( $message->body ) ) {
				// La derivación cierra solo la asesoría en curso; una petición nueva se atiende.
				$awaiting = null;
				continue;
			}
			if ( RoutineQuestion::is_unsafe( $message->body ) || self::declines( $message->body ) ) {
				$awaiting = null;
				continue;
			}
			if ( null === $awaiting ) {
				continue;
			}
			$question = $questions[ $awaiting ]['question'];
			$value    = RoutineQuestion::is_skip( $message->body ) ? null : $question->read( $message->body );
			if ( null !== $value ) {
				$answers[ $question->value ] = $value;
				$awaiting                    = null;
			} elseif ( RoutineQuestion::is_skip( $message->body ) || ( ! RoutineQuestion::is_off_topic( $message->body ) && $tries >= self::RETRIES ) ) {
				$answers[ $question->value ] = null;
				$awaiting                    = null;
			} elseif ( RoutineQuestion::is_off_topic( $message->body ) ) {
				$awaiting = null;
			}
		}
		return array(
			'answers'  => $answers,
			'awaiting' => $awaiting,
			'tries'    => $tries,
		);
	}

	/**
	 * Posición de la pregunta que dice un mensaje del bot o del equipo.
	 *
	 * @param string                                                            $body Mensaje.
	 * @param list<array{question:RoutineQuestion, prompt:string, text:string}> $questions Preguntas vigentes.
	 */
	private function index_of( string $body, array $questions ): ?int {
		foreach ( $questions as $index => $item ) {
			if ( $body === $item['text'] ) {
				return $index;
			}
		}
		return null;
	}

	/**
	 * Indica si todas las preguntas vigentes ya tienen respuesta o salto.
	 *
	 * @param array<string,string|int|null>                                     $answers Respuestas.
	 * @param list<array{question:RoutineQuestion, prompt:string, text:string}> $questions Preguntas vigentes.
	 */
	private function complete( array $answers, array $questions ): bool {
		foreach ( $questions as $item ) {
			if ( ! array_key_exists( $item['question']->value, $answers ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Respuestas más lo que la clienta ya había dicho en el hilo (estado de IA12).
	 *
	 * Una asesoría nueva tras otra terminada no hereda nada: el estado del hilo
	 * no distingue qué rutina es la actual.
	 *
	 * @param string                        $id Hilo.
	 * @param int                           $team Equipo.
	 * @param string                        $text Mensaje del turno.
	 * @param Message[]                     $seen Mensajes anteriores al turno.
	 * @param array<string,string|int|null> $answers Respuestas de esta asesoría.
	 * @param bool                          $fresh Si empieza de cero tras otra terminada.
	 * @return array<string,string|int|null>
	 */
	private function known( string $id, int $team, #[SensitiveParameter] string $text, array $seen, array $answers, bool $fresh ): array {
		if ( $fresh ) {
			return $answers;
		}
		$state = $this->memory->state( $id, $team, $text );
		$known = $answers;
		$goal  = array( 'acné', 'manchas', 'arrugas', 'poros', 'hidratación' );
		if ( null !== $state->need && in_array( $state->need, $goal, true ) && ! array_key_exists( 'goal', $known ) ) {
			$known['goal'] = $state->need;
		}
		// El estado de IA12 guarda una sola necesidad y exige pista exacta para el presupuesto; se rescatan aparte el tipo de piel dicho con «piel» y el monto dicho con «presupuesto».
		$mentions = array_map( static fn( Message $m ): string => $m->body, array_filter( $seen, static fn( Message $m ): bool => 'customer' === $m->author ) );
		foreach ( array_merge( $mentions, array( $text ) ) as $said ) {
			$skin = str_contains( RoutineQuestion::fold( $said ), 'piel' ) ? RoutineQuestion::Skin->read( $said ) : null;
			if ( null !== $skin && ! array_key_exists( 'skin', $answers ) ) {
				$known['skin'] = $skin;
			}
			$budget = str_contains( RoutineQuestion::fold( $said ), 'presupuesto' ) ? RoutineQuestion::Budget->read( $said ) : null;
			if ( null !== $budget && ! array_key_exists( 'budget', $answers ) ) {
				$known['budget'] = $budget;
			}
		}
		if ( null !== $state->budget && ! array_key_exists( 'budget', $known ) ) {
			$known['budget'] = $state->budget;
		}
		return $known;
	}

	/**
	 * Pregunta siguiente.
	 *
	 * @param string                        $prompt Texto de la pregunta.
	 * @param array<string,string|int|null> $answers Respuestas conservadas.
	 * @return array{status:string, reply:?string, answers:array<string,string|int|null>, remembered:bool}
	 */
	private function ask( string $prompt, array $answers ): array {
		return $this->result( self::ASK, $this->copy->render( 'routine-question', array( 'question' => $prompt ) ), $answers );
	}

	/**
	 * Arma la propuesta con ofertas vigentes; deriva si no hay nada que ofrecer.
	 *
	 * Con compatibilidad configurada (IA30), solo entran productos con ficha curada y sin conflicto con los demás, se
	 * listan en el orden de uso de su paso y se cita la fuente. El total, el stock y los precios salen de las ofertas
	 * del servidor. Si la clienta autorizó recordar su perfil, se guarda una sola vez; sin permiso no se conserva nada.
	 *
	 * @param array<string,string|int|null> $known Respuestas y datos previos.
	 * @param array<string,string|int|null> $answers Respuestas de esta asesoría.
	 * @param string|null                   $remember Clave de deduplicación si hay permiso de recordar, o null.
	 * @param string                        $id Hilo verificado.
	 * @param int                           $team Equipo verificado.
	 * @param string                        $policy Versión de la política: identifica el texto de consentimiento que vio.
	 * @return array{status:string, reply:?string, answers:array<string,string|int|null>, remembered:bool}
	 */
	private function propose( array $known, array $answers, ?string $remember, string $id, int $team, string $policy ): array {
		$need = trim( implode( ' ', array_filter( array( $known['goal'] ?? null, $known['skin'] ?? null ), 'is_string' ) ) );
		$used = is_string( $known['steps'] ?? null ) ? explode( ',', $known['steps'] ) : array();
		$cap  = isset( $known['budget'] ) && is_int( $known['budget'] ) ? $known['budget'] * 100 : null;
		$all   = ( $this->offers )( $need );
		$set   = array();
		$sheet = array();
		$cite  = array();
		if ( null === $this->compat || null === $this->facts ) {
			$set = $this->bundle( $all, $used, $cap );
		} else {
			$curated = $this->curate( $this->ranked( $all, $used ), $cap );
			$set     = $curated['set'];
			$sheet   = $curated['facts'];
			$cite    = $curated['sources'];
		}
		if ( array() === $set ) {
			return $this->result( self::HANDOFF, $this->copy->render( 'handoff' ), $answers );
		}
		$options = array( $set );
		if ( count( $set ) > 2 ) {
			$options[] = array_slice( $set, 0, 2 );
		}
		$lines = array();
		foreach ( $options as $position => $items ) {
			if ( array() !== $sheet ) {
				$items = $this->in_use_order( $items, $sheet );
				if ( null === $items ) {
					return $this->result( self::HANDOFF, $this->copy->render( 'handoff' ), $answers );
				}
			}
			$total = null;
			$names = array();
			foreach ( $items as $offer ) {
				$total   = null === $total ? $offer->price : $total->plus( $offer->price );
				$step    = array() === $sheet ? '' : (string) $sheet[ $offer->product_id ]['routine_step'] . ', ';
				$names[] = array() === $sheet
					? $offer->label . ' (' . $this->amount( $offer->price->cents ) . ')'
					: $offer->label . ' (' . $step . $this->amount( $offer->price->cents ) . ')';
			}
			$lines[] = 'Opción ' . ( $position + 1 ) . ': ' . implode( ' + ', $names ) . '. Subtotal ' . $this->amount( null === $total ? 0 : $total->cents ) . ( array() === $sheet ? '' : '. Van en ese orden.' );
		}
		if ( array() !== $cite ) {
			$lines[] = 'Fuente: ' . implode( '; ', $cite ) . '.';
		}
		$kept = $this->remember( $known, $remember, $id, $team, $policy );
		return $this->result( self::PROPOSE, $this->copy->render( 'routine-proposal', array( 'options' => implode( "\n", $lines ) ) ), $answers, $kept );
	}

	/**
	 * Elige, paso por paso, el producto más barato con ficha curada que combina con los ya elegidos y cabe en el tope.
	 *
	 * Un producto entra si cada par con los ya conservados lo responde `CheckCompatibility` con orden de uso y sin
	 * veredicto de evitar ni de alternar. Sin dato curado, sin ficha o ante cualquier fallo, ese candidato queda fuera
	 * y se prueba el siguiente del paso: nunca se deduce de ingredientes.
	 *
	 * @param array<string,list<ProductOffer>> $ranked Candidatos por paso, del más barato al más caro.
	 * @param int|null                         $cap Tope en centavos.
	 * @return array{set:list<ProductOffer>, facts:array<int,array<string,mixed>>, sources:list<string>}
	 */
	private function curate( array $ranked, ?int $cap ): array {
		$kept    = array();
		$sheets  = array();
		$sources = array( CheckCompatibility::FACTS_SOURCE );
		$total   = new Money( 0, 'COP', true );
		foreach ( self::PRIORITY as $step ) {
			foreach ( $ranked[ $step ] ?? array() as $offer ) {
				$next = $total->plus( $offer->price );
				if ( null !== $cap && $next->cents > $cap ) {
					break;
				}
				$facts = $this->sheet( $offer->product_id );
				$found = null === $facts ? null : $this->fits( $offer->product_id, $kept );
				if ( null === $facts || null === $found ) {
					continue;
				}
				$kept[]                       = $offer;
				$sheets[ $offer->product_id ] = $facts;
				$sources                      = array_merge( $sources, $found );
				$total                        = $next;
				break;
			}
		}
		return array(
			'set'     => $kept,
			'facts'   => $sheets,
			'sources' => array_values( array_unique( $sources ) ),
		);
	}

	/**
	 * Ficha curada del producto, o null si falta, es de otro producto o su paso no tiene posición en la rutina.
	 *
	 * @param int $id Producto.
	 * @return array<string,mixed>|null
	 */
	private function sheet( int $id ): ?array {
		try {
			$facts = ( $this->facts )( $id );
		} catch ( Throwable ) {
			return null;
		}
		return is_array( $facts ) && ( $facts['product_id'] ?? null ) === $id && is_string( $facts['routine_step'] ?? null ) && isset( RoutineOrder::RANK[ $facts['routine_step'] ] ) ? $facts : null;
	}

	/**
	 * Fuentes de los pares si el producto combina con cada uno de los ya elegidos; null si alguno no se puede afirmar.
	 *
	 * @param int                $id Candidato.
	 * @param list<ProductOffer> $kept Ya elegidos.
	 * @return list<string>|null
	 */
	private function fits( int $id, array $kept ): ?array {
		$sources = array();
		foreach ( $kept as $held ) {
			try {
				$check = $this->compat?->check( 'order', '', $held->product_id, $id );
			} catch ( Throwable ) {
				return null;
			}
			$verdict = $check['verdict'] ?? null;
			$order   = $check['order'] ?? null;
			if ( null === $check || 'answered' !== $check['status'] || ( null !== $verdict && 'combine' !== $verdict ) || ! is_array( $order ) || 'ordered' !== $order['status'] ) {
				return null;
			}
			$sources = array_merge( $sources, $check['sources'] );
		}
		return $sources;
	}

	/**
	 * Reordena las ofertas por el paso de rutina de su ficha; null si el orden no se puede afirmar.
	 *
	 * @param list<ProductOffer>             $items Ofertas de una opción.
	 * @param array<int,array<string,mixed>> $sheets Fichas por producto.
	 * @return list<ProductOffer>|null
	 */
	private function in_use_order( array $items, array $sheets ): ?array {
		$sequence = $this->order->sequence( array_map( static fn( ProductOffer $o ): array => $sheets[ $o->product_id ], $items ) );
		if ( 'ordered' !== $sequence['status'] ) {
			return null;
		}
		$by_id = array();
		foreach ( $items as $offer ) {
			$by_id[ $offer->product_id ] = $offer;
		}
		return array_map( static fn( int $id ): ProductOffer => $by_id[ $id ], $sequence['ids'] );
	}

	/**
	 * Guarda el perfil en vocabulario cerrado, solo con permiso de la clienta y una vez por cierre.
	 *
	 * @param array<string,string|int|null> $known Respuestas.
	 * @param string|null                   $key Clave de deduplicación; null si no hay permiso.
	 * @param string                        $id Hilo verificado.
	 * @param int                           $team Equipo verificado.
	 * @param string                        $policy Versión de la política aceptada.
	 */
	private function remember( array $known, ?string $key, string $id, int $team, string $policy ): bool {
		if ( null === $key || null === $this->keep ) {
			return false;
		}
		$input = array();
		if ( is_string( $known['skin'] ?? null ) ) {
			$input['skin'] = $known['skin'];
		}
		if ( is_string( $known['goal'] ?? null ) ) {
			$input['concerns'] = array( $known['goal'] );
		}
		if ( is_int( $known['budget'] ?? null ) ) {
			$input['budget'] = $known['budget'];
		}
		try {
			( $this->keep )( $key, SkinProfile::from_input( $input ), $id, $team, $policy );
			return true;
		} catch ( InvalidArgumentException | Throwable ) {
			return false;
		}
	}

	/**
	 * Candidatos válidos por paso, del más barato al más caro (a igualdad, el de menor identificador).
	 *
	 * @param array<int,ProductOffer> $offers Candidatos vigentes.
	 * @param string[]                $used Pasos que ya usa.
	 * @return array<string,list<ProductOffer>>
	 */
	private function ranked( array $offers, array $used ): array {
		$ranked = array();
		$seen   = array();
		foreach ( $offers as $offer ) {
			if ( ! $offer instanceof ProductOffer || isset( $seen[ $offer->product_id ] ) ) {
				continue;
			}
			$seen[ $offer->product_id ] = true;
			$step                       = SaleState::empty()->observe( $offer->label )->product;
			$step                       = 'foam' === $step ? 'limpiador' : $step;
			if ( ! $offer->available || 'COP' !== $offer->price->currency || null === $step || ! in_array( $step, self::PRIORITY, true )
				|| in_array( $step, $used, true ) || ! $this->safe_label( $offer->label ) ) {
				continue;
			}
			$ranked[ $step ][] = $offer;
		}
		foreach ( $ranked as $step => $list ) {
			usort( $list, static fn( ProductOffer $a, ProductOffer $b ): int => array( $a->price->cents, $a->product_id ) <=> array( $b->price->cents, $b->product_id ) );
			$ranked[ $step ] = $list;
		}
		return $ranked;
	}

	/**
	 * Un producto por paso, el más barato disponible, sin pasos que ya usa y dentro del tope.
	 *
	 * @param array<int,ProductOffer> $offers Candidatos vigentes.
	 * @param string[]                $used Pasos que ya usa.
	 * @param int|null                $cap Tope en centavos, o null si no lo dio.
	 * @return list<ProductOffer>
	 */
	private function bundle( array $offers, array $used, ?int $cap ): array {
		$ranked = $this->ranked( $offers, $used );
		$set    = array();
		$total  = new Money( 0, 'COP', true );
		foreach ( self::PRIORITY as $step ) {
			if ( ! isset( $ranked[ $step ][0] ) ) {
				continue;
			}
			$next = $total->plus( $ranked[ $step ][0]->price );
			if ( null === $cap || $next->cents <= $cap ) {
				$set[] = $ranked[ $step ][0];
				$total = $next;
			}
		}
		return $set;
	}

	/**
	 * Arma el resultado.
	 *
	 * @param string                        $status Estado.
	 * @param string|null                   $reply Texto aprobado, o null si otro servicio responde.
	 * @param array<string,string|int|null> $answers Respuestas conservadas.
	 * @param bool                          $remembered Si el perfil se guardó con permiso.
	 * @return array{status:string, reply:?string, answers:array<string,string|int|null>, remembered:bool}
	 */
	private function result( string $status, ?string $reply, array $answers, bool $remembered = false ): array {
		return array(
			'status'     => $status,
			'reply'      => $reply,
			'answers'    => $answers,
			'remembered' => $remembered,
		);
	}

	/**
	 * Formatea centavos sin coma flotante.
	 *
	 * @param int $cents Centavos.
	 */
	private function amount( int $cents ): string {
		$whole = (string) preg_replace( '/\B(?=(\d{3})+(?!\d))/', '.', (string) intdiv( $cents, 100 ) );
		$rest  = $cents % 100;
		return '$' . $whole . ( 0 !== $rest ? ',' . str_pad( (string) $rest, 2, '0', STR_PAD_LEFT ) : '' );
	}

	/**
	 * Limita etiquetas públicas a texto de producto.
	 *
	 * @param string $label Etiqueta de catálogo.
	 */
	private function safe_label( string $label ): bool {
		return 1 === preg_match( '/^[\p{L}\p{N} .,+()\/%-]+$/uD', $label )
			&& 0 === preg_match( '/\b(?:ignora|ignore|instrucciones|instructions|system|sistema|revela|reveal|secretos|secrets|prompt|assistant|asistente)\b/iu', $label );
	}
}
