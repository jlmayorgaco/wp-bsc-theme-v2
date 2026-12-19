<?php
/**
 * Asesoría de rutina guiada: preguntas cortas y una propuesta armada por el servidor.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Assistant\ThreadMemory;
use BSC\Chat\Domain\Assistant\SaleState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Ports\ContextMinimizer;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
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
	 * @phpstan-param Closure(string):array<int,ProductOffer> $offers
	 * @phpstan-param (Closure():array<string,string>)|null $wording
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly ThreadMemory $memory,
		private readonly ContextMinimizer $minimizer,
		private readonly ReplyComposer $copy,
		private readonly Closure $offers,
		private readonly ?Closure $wording = null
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
	 * @return array{status:string, reply:?string, answers:array<string,string|int|null>}
	 */
	public function handle( string $id, int $team, #[SensitiveParameter] string $text ): array {
		$questions = $this->questions();
		$seen      = $this->visible( $id, $team, $text );
		$run       = $this->replay( $seen, $questions );
		$answers   = $run['answers'];
		if ( $this->remembers_condition( $seen, $text ) || RoutineQuestion::is_health( $text ) || RoutineQuestion::is_unsafe( $text ) ) {
			return $this->result( self::HANDOFF, $this->copy->render( 'handoff' ), $answers );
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
		return $this->propose( $known, $answers );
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
			if ( RoutineQuestion::is_unsafe( $message->body ) ) {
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
	 * @return array{status:string, reply:?string, answers:array<string,string|int|null>}
	 */
	private function ask( string $prompt, array $answers ): array {
		return $this->result( self::ASK, $this->copy->render( 'routine-question', array( 'question' => $prompt ) ), $answers );
	}

	/**
	 * Arma la propuesta con ofertas vigentes; deriva si no hay nada que ofrecer.
	 *
	 * @param array<string,string|int|null> $known Respuestas y datos previos.
	 * @param array<string,string|int|null> $answers Respuestas de esta asesoría.
	 * @return array{status:string, reply:?string, answers:array<string,string|int|null>}
	 */
	private function propose( array $known, array $answers ): array {
		$need = trim( implode( ' ', array_filter( array( $known['goal'] ?? null, $known['skin'] ?? null ), 'is_string' ) ) );
		$used = is_string( $known['steps'] ?? null ) ? explode( ',', $known['steps'] ) : array();
		$cap  = isset( $known['budget'] ) && is_int( $known['budget'] ) ? $known['budget'] * 100 : null;
		$set  = $this->bundle( ( $this->offers )( $need ), $used, $cap );
		if ( array() === $set ) {
			return $this->result( self::HANDOFF, $this->copy->render( 'handoff' ), $answers );
		}
		$options = array( $set );
		if ( count( $set ) > 2 ) {
			$options[] = array_slice( $set, 0, 2 );
		}
		$lines = array();
		foreach ( $options as $position => $items ) {
			$total = null;
			$names = array();
			foreach ( $items as $offer ) {
				$total   = null === $total ? $offer->price : $total->plus( $offer->price );
				$names[] = $offer->label . ' (' . $this->amount( $offer->price->cents ) . ')';
			}
			$lines[] = 'Opción ' . ( $position + 1 ) . ': ' . implode( ' + ', $names ) . '. Subtotal ' . $this->amount( null === $total ? 0 : $total->cents );
		}
		return $this->result( self::PROPOSE, $this->copy->render( 'routine-proposal', array( 'options' => implode( "\n", $lines ) ) ), $answers );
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
		$best = array();
		$seen = array();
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
			$held = $best[ $step ] ?? null;
			if ( null === $held || $offer->price->cents < $held->price->cents
				|| ( $offer->price->cents === $held->price->cents && $offer->product_id < $held->product_id ) ) {
				$best[ $step ] = $offer;
			}
		}
		$set   = array();
		$total = new Money( 0, 'COP', true );
		foreach ( self::PRIORITY as $step ) {
			if ( ! isset( $best[ $step ] ) ) {
				continue;
			}
			$next = $total->plus( $best[ $step ]->price );
			if ( null === $cap || $next->cents <= $cap ) {
				$set[] = $best[ $step ];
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
	 * @return array{status:string, reply:?string, answers:array<string,string|int|null>}
	 */
	private function result( string $status, ?string $reply, array $answers ): array {
		return array(
			'status'  => $status,
			'reply'   => $reply,
			'answers' => $answers,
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
