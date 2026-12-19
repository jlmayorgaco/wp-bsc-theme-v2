<?php
/**
 * Salida a una asesora, disponible en cualquier punto de cualquier flujo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use SensitiveParameter;
use Throwable;

/**
 * Reconoce cuándo la clienta pide una persona y la deriva sin insistir, sin modelo y sin importar el flujo.
 *
 * La detección es local y determinista: normaliza el texto, tolera errores de escritura (distancia de edición
 * acotada por palabra) y exige una frase de petición o un mensaje que sea solo la petición, de modo que «mi asesora
 * de belleza me recomendó…» o «quiero una asesoría» no derivan. Una negación («no quiero hablar con una persona»)
 * cancela la petición. Quien pregunta si habla con una persona o un bot recibe la presentación del asistente, no
 * una derivación.
 *
 * El texto sale de los `.md` `bot-disclosure` y `wait-estimate`. La espera se calcula con datos reales de la cola
 * y el horario que entregan los resolutores inyectados: si faltan, el mensaje lo dice y no promete un tiempo.
 * Pedirlo dos veces no duplica el traspaso: el hilo ya en espera, o con una persona, no recibe otro mensaje ni otro
 * aviso.
 */
final class EscapeHatch {
	/** Motivo guardado en el hilo cuando la clienta pide una persona. */
	public const REASON = 'customer_request';

	/** Ritmo máximo creíble de una asesora, en segundos. Un valor mayor se trata como dato ausente. */
	private const MAX_PACE = 21600;

	/** Paso de la búsqueda de la próxima apertura, en minutos, y días que se recorren. */
	private const STEP  = 5;
	private const SCAN  = 8;
	private const ROUND = 5;

	/** Por encima de estos minutos no se da cifra. */
	private const MAX_MINUTES = 120;

	/** Palabras que se leen completas: nunca se corrigen hacia otra. */
	private const STOP = array(
		'asesoria',
		'asesorias',
		'asesorar',
		'asesorarme',
		'asesoramiento',
		'asesoran',
		'asesore',
		'asesoren',
		'personal',
		'personales',
		'personalizado',
		'personalizada',
		'personalizar',
		'personaje',
		'agenda',
		'agendar',
		'agencia',
		'gente',
		'humanidad',
		'humanitario',
		'humectante',
		'humedad',
		'quiere',
		'quieres',
		'necesita',
		'necesitas',
		'necesitan',
		'necesitamos',
		'habla',
		'hablas',
		'hablan',
		'mejora',
		'mejoras',
		'mejores',
	);

	/**
	 * Clase de cada palabra.
	 *
	 * Quién: T (asesora, agente, operadora, jefe, dueña…), L (alguien, nadie), K (llamada), U (persona), Y (humano).
	 * Cue: S (verbo de contacto o atención), W (querer, necesitar, poder, «hay»), H (ayuda, atención).
	 * Rechazo del bot: B (bot, robot, máquina) y N (negación). Contexto: P (posesivo), D (determinante), c («con», «de»),
	 * r («real», «verdad»), f (relleno de cortesía), E («eres», «esto»), V («hablo», «hablando»), q («para»),
	 * e («es», «muy»), p (pasado: «hablé», «recomendó», «fue»).
	 *
	 * @var array<string,list<string>>
	 */
	private const WORDS = array(
		'T' => array( 'asesora', 'asesor', 'asesoras', 'asesores', 'agente', 'agentes', 'vendedora', 'vendedor', 'encargada', 'encargado', 'operadora', 'operador', 'representante', 'ejecutiva', 'ejecutivo', 'jefe', 'jefa', 'duena', 'dueno', 'supervisora', 'supervisor', 'gerente' ),
		'L' => array( 'alguien', 'nadie' ),
		'K' => array( 'llamen', 'llamame', 'llamarme', 'llamada' ),
		'U' => array( 'persona', 'personas' ),
		'Y' => array( 'humano', 'humana', 'humanos', 'humanas' ),
		'S' => array( 'hablar', 'hablarle', 'hablarles', 'comunicar', 'comunicarme', 'comunicame', 'comunicas', 'comunican', 'comunique', 'contactar', 'contactarme', 'contacte', 'pasame', 'pasarme', 'pasas', 'pases', 'pasan', 'pasen', 'paseme', 'conectame', 'conectar', 'conectas', 'transferir', 'transferirme', 'transfiere', 'atienda', 'atiende', 'atiendan', 'atender', 'atenderme', 'atendida', 'atendido', 'atendiera', 'chatear', 'llame', 'llamen', 'llamar', 'llamame', 'llama', 'escriba', 'escribe', 'escribir', 'responda', 'responde', 'contesta', 'ayudame', 'ayudarme' ),
		'W' => array( 'quiero', 'kiero', 'kero', 'necesito', 'nesecito', 'quisiera', 'puedo', 'puede', 'pueda', 'podria', 'podrian', 'pueden', 'puedes', 'prefiero', 'dame', 'deme', 'ponme', 'requiero', 'mejor', 'hay', 'gustaria', 'pido', 'necesitaria' ),
		'H' => array( 'ayuda', 'ayudar', 'ayude', 'apoyo', 'soporte', 'atencion' ),
		'B' => array( 'bot', 'bots', 'robot', 'robots', 'maquina', 'maquinas', 'automatico', 'automatica', 'ia' ),
		'N' => array( 'no', 'nunca', 'tampoco', 'sin', 'ni', 'nada' ),
		'P' => array( 'mi', 'mis', 'tu', 'tus', 'su', 'sus' ),
		'D' => array( 'un', 'una', 'unos', 'unas', 'el', 'la', 'algun', 'alguna', 'otro', 'otra' ),
		'c' => array( 'con', 'a', 'de', 'del', 'al' ),
		'r' => array( 'real', 'reales', 'verdad', 'ser' ),
		'f' => array( 'por', 'favor', 'porfa', 'porfavor', 'porfis', 'pls', 'plis', 'gracias', 'hola', 'buenas', 'buenos', 'dias', 'tardes', 'noches', 'ya', 'ahora', 'urgente', 'oiga', 'oye', 'hey', 'ahi', 'aqui', 'alla' ),
		'E' => array( 'eres', 'sos', 'esto', 'eso' ),
		'V' => array( 'hablo', 'hablando', 'chateando', 'conversando', 'escribiendo' ),
		'q' => array( 'para', 'regalar', 'regalarle', 'regalo', 'comprar', 'comprarle' ),
		'e' => array( 'es', 'son', 'muy', 'mas', 'tan', 'soy' ),
		'p' => array( 'hable', 'hablamos', 'hablaron', 'hablado', 'atendio', 'atendieron', 'recomendo', 'recomendaron', 'dijo', 'dijeron', 'respondio', 'ayudo', 'ayudaron', 'fue', 'era', 'estuvo', 'explico', 'vendio' ),
	);

	/** Palabras que solo valen si coinciden exactamente. */
	private const EXACT = array( 'alguien', 'nadie', 'no', 'ni', 'sin', 'mi', 'mis', 'tu', 'tus', 'su', 'sus', 'un', 'una', 'el', 'la', 'con', 'a', 'de', 'del', 'al', 'por', 'ya', 'ser', 'sos', 'hay', 'nada', 'es', 'son', 'fue', 'era' );

	/** Palabras que, tras «de», dicen que la asesora es la de la clienta o de otro lugar y no la del equipo. */
	private const OTHER = array( 'belleza', 'ventas', 'transito', 'viajes', 'seguros', 'otra', 'otro', 'tienda' );

	/** Palabras que describen a una «persona» de la que habla la clienta (no a quien pide). */
	private const DESCRIBES = array( 'mayor', 'sensible', 'sensibles', 'joven', 'adulta', 'adulto', 'grande', 'con' );

	/** Máximo de palabras que se analizan por mensaje. */
	private const MAX_TOKENS = 60;

	/**
	 * Cola de atención del chat.
	 *
	 * @var Closure(Conversation):?array
	 */
	private Closure $queue;
	/**
	 * Horario de atención vigente.
	 *
	 * @var Closure():?BusinessHours
	 */
	private Closure $hours;
	/**
	 * Registra el envío del mensaje pendiente.
	 *
	 * @var Closure(Conversation):void
	 */
	private Closure $enqueue;
	/**
	 * Avisa al equipo de la derivación.
	 *
	 * @var Closure(Conversation):void
	 */
	private Closure $notify;

	/**
	 * Recibe los puertos y los resolutores. `Application` no conoce la base: cola y horario llegan como funciones.
	 *
	 * La cola devuelve `array{ahead:int,on_duty:int,pace_seconds:?int}` o nulo si no hay datos. `ahead` son las
	 * conversaciones en espera antes que la de la clienta, `on_duty` las personas en turno y `pace_seconds` el tiempo
	 * típico que una persona tarda en tomar la siguiente, medido; nulo si no se mide.
	 *
	 * @param ConversationStore                   $store Historial condicional por versión.
	 * @param UnitOfWork                          $work Transacción compartida.
	 * @param Clock                               $clock Reloj.
	 * @param ReplyComposer                       $replies Catálogo de textos aprobados.
	 * @param callable(Conversation):(array|null) $queue Datos de cola del hilo.
	 * @param callable():?BusinessHours           $hours Horario vigente, o nulo si no está configurado.
	 * @param callable(Conversation):void         $enqueue Persiste la intención de envío del mensaje del bot.
	 * @param callable(Conversation):void         $notify Persiste el aviso al equipo.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		private readonly Clock $clock,
		private readonly ReplyComposer $replies,
		callable $queue,
		callable $hours,
		callable $enqueue,
		callable $notify
	) {
		$this->queue   = Closure::fromCallable( $queue );
		$this->hours   = Closure::fromCallable( $hours );
		$this->enqueue = Closure::fromCallable( $enqueue );
		$this->notify  = Closure::fromCallable( $notify );
	}

	/**
	 * Indica si el texto pide hablar con una persona del equipo. Ante la duda, deriva.
	 *
	 * Basta que mencione a alguien del equipo (asesora, humano, agente, jefe, «servicio al cliente», «gente real») o que
	 * rechace al bot. Solo lo descartan listas explícitas: negación («no quiero una persona»), la asesora de la propia
	 * clienta o de otro lugar sin pedir hablar con ella, hechos en pasado («una persona me atendió»), descripciones
	 * («para una persona mayor») y las palabras que no son lo que parecen («asesoría», «humectante»).
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public function is_request( #[SensitiveParameter] string $text ): bool {
		$parsed = self::parse( $text );
		$cls    = $parsed['cls'];
		if ( array() === $cls ) {
			return false;
		}
		$joined = implode( ' ', $parsed['tok'] );
		if ( 1 === preg_match( '/\b(?:servicio|atencion|soporte) (?:al|a la|del) cliente\b|\bgente real\b|\batencion humana\b/', $joined ) ) {
			return true;
		}
		$letters = implode( '', $cls );
		// Rechazar al bot es pedir una persona: «no me sirve el bot», «nada de bots», «no hablo con robots».
		if ( 1 === preg_match( '/N[WSVx]{0,3}[cD]{0,2}B/', $letters ) ) {
			return true;
		}
		$core = str_replace( array( 'f', '|' ), '', $letters );
		if ( '' !== $core && strlen( $core ) <= 4 && 1 === preg_match( '/^[DcB]*B[DcB]*$/', $core ) ) {
			return true;
		}
		// «Quiero que me llamen».
		if ( 1 === preg_match( '/W[^|]{0,3}K/', $letters ) ) {
			return true;
		}
		foreach ( $cls as $i => $class ) {
			if ( false !== strpos( 'TLUY', $class ) && self::mentions( $parsed, $i ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Indica si la clienta pregunta si habla con una persona o con un bot.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public function asks_identity( #[SensitiveParameter] string $text ): bool {
		$parsed = self::parse( $text );
		if ( array() === $parsed['cls'] ) {
			return false;
		}
		if ( 1 === preg_match( '/\bcon quien (?:hablo|estoy hablando|estoy chateando|chateo|me comunico|converso)\b/', implode( ' ', $parsed['tok'] ) ) ) {
			return true;
		}
		$letters = implode( '', $parsed['cls'] );
		if ( 1 === preg_match( '/E[DfrxPce]{0,2}(?:[BUYT]|r)/', $letters ) ) {
			return true;
		}
		$words = strlen( str_replace( '|', '', $letters ) );
		return 1 === preg_match( '/V[cDfrx]{0,2}[BUYT]/', $letters ) && ( str_contains( $text, '?' ) || $words <= 10 );
	}

	/** Presentación para el primer contacto. */
	public function intro(): string {
		return $this->disclosure( 'intro' );
	}

	/** Respuesta a «¿eres una persona?». */
	public function identity_reply(): string {
		return $this->disclosure( 'identity' );
	}

	/** Texto de derivación sin la estimación de espera. */
	public function handoff_reply(): string {
		return $this->disclosure( 'handoff' );
	}

	/**
	 * Calcula el mensaje de espera con horario y cola reales.
	 *
	 * Fuera de horario dice cuándo se retoma la atención. Sin datos o sin nadie en turno no promete un tiempo.
	 * Con cola, el tiempo es lo que tardan en quedar libres los puestos de delante según el ritmo medido, redondeado
	 * hacia arriba de a cinco minutos.
	 *
	 * @param array<string,mixed>|null $queue Cola: `ahead`, `on_duty` y `pace_seconds`, o nulo si no hay datos.
	 */
	public function estimate( ?array $queue ): string {
		$now    = $this->clock->now();
		$values = array(
			'ahead'   => '',
			'minutes' => '',
			'day'     => '',
			'time'    => '',
		);
		$hours  = $this->read_hours();
		$queue  = self::valid_queue( $queue );
		$parts  = array();
		$when   = null;
		$local  = $now->setTimezone( new DateTimeZone( BusinessHours::ZONE ) );
		if ( null !== $hours && ( ! $hours->is_open( $now ) || self::is_holiday( $local ) ) ) {
			$when    = self::next_opening( $hours, $now );
			$parts[] = null === $when ? 'closed_unknown' : 'closed';
		} elseif ( null === $queue ) {
			$parts[] = 'no_time';
		} elseif ( $queue['on_duty'] < 1 ) {
			$parts[] = 'nobody';
		} elseif ( $queue['ahead'] < $queue['on_duty'] ) {
			$parts[] = 'free';
		} else {
			$values['ahead'] = (string) $queue['ahead'];
			$pace            = $queue['pace_seconds'];
			$minutes         = null === $pace ? null : (int) ceil( intdiv( $queue['ahead'], $queue['on_duty'] ) * $pace / 60 / self::ROUND ) * self::ROUND;
			if ( null !== $minutes && $minutes > self::MAX_MINUTES ) {
				// Una cifra tan alta no se sostiene: se dice que hay varias y que responderán en cuanto puedan.
				$parts[] = 'long';
			} else {
				$parts[] = 1 === $queue['ahead'] ? 'queue_one' : 'queue_many';
				if ( null === $minutes ) {
					$parts[] = 'no_time';
				} else {
					$values['minutes'] = (string) $minutes;
					$parts[]           = 'estimate';
				}
			}
		}
		$words = $this->sections( 'wait-estimate', $values );
		if ( null !== $when ) {
			$values['day']  = self::day_label( $words, $local, $when );
			$values['time'] = self::time_label( $when );
			$words          = $this->sections( 'wait-estimate', $values );
		}
		return trim( implode( ' ', array_map( static fn( string $part ): string => $words[ $part ] ?? '', $parts ) ) );
	}

	/**
	 * Atiende el mensaje de un turno: deriva si pidió una persona, o se presenta si preguntó qué es.
	 *
	 * Debe correr antes de cualquier flujo guiado, con la misma revisión y generación que el turno normal. Un mensaje
	 * sin relación devuelve `none` y no toca nada.
	 *
	 * Acciones: `none` (no es una petición), `handoff` (derivó), `identity` (se presentó), `duplicate` (el hilo ya está
	 * en espera, o lo ganó otra ruta en una carrera), `human` (una persona ya lo lleva) y `discarded` (el hilo no existe
	 * o el turno es viejo). `reply` es el mensaje que quedó pendiente de envío, si hubo.
	 *
	 * @param string $id Hilo verificado.
	 * @param int    $team Equipo verificado.
	 * @param int    $generation Generación al encolar.
	 * @param int    $version Versión al encolar.
	 * @param string $text Mensaje de la clienta.
	 * @return array{action:string,reply:?string}
	 * @throws DomainException Si el hilo cambia por una causa distinta de otra derivación.
	 */
	public function handle( string $id, int $team, int $generation, int $version, #[SensitiveParameter] string $text ): array {
		$request  = $this->is_request( $text );
		$identity = ! $request && $this->asks_identity( $text );
		if ( ! $request && ! $identity ) {
			return array(
				'action' => 'none',
				'reply'  => null,
			);
		}
		$thread = $this->store->get( $id, $team );
		$gate   = null === $thread ? 'discarded' : self::gate( $thread, $generation, $version );
		if ( null !== $gate ) {
			return array(
				'action' => $gate,
				'reply'  => null,
			);
		}
		// El texto se compone fuera de la transacción. Si el catálogo o la cola fallan, la derivación sigue sin texto.
		$reply = null;
		try {
			$reply = $request ? trim( $this->handoff_reply() . ' ' . $this->estimate( $this->read_queue( $thread ) ) ) : $this->identity_reply();
			if ( '' === $reply || 1 !== preg_match( '/^.{1,1988}$/usD', $reply ) ) {
				$reply = null;
			}
		} catch ( Throwable $error ) {
			$reply = null;
		}
		try {
			return $this->work->run(
				function () use ( $id, $team, $generation, $version, $request, $reply ): array {
					$current = $this->store->get( $id, $team );
					$gate    = null === $current ? 'discarded' : self::gate( $current, $generation, $version );
					if ( null !== $gate || null === $current ) {
						return array(
							'action' => $gate ?? 'discarded',
							'reply'  => null,
						);
					}
					if ( null !== $reply ) {
						$current = $this->store->append( $id, $team, new Message( $current->sequence_no + 1, 'bot', 'text', $reply, Delivery::Pending ), $current->version );
					}
					if ( ! $request ) {
						if ( null !== $reply ) {
							( $this->enqueue )( $current );
						}
						return array(
							'action' => 'identity',
							'reply'  => $reply,
						);
					}
					$next = $current->request_human( self::REASON, $this->clock->now() );
					$this->store->save( $next, $current->version );
					( $this->notify )( $next );
					if ( null !== $reply ) {
						( $this->enqueue )( $next );
					}
					return array(
						'action' => 'handoff',
						'reply'  => $reply,
					);
				}
			);
		} catch ( DomainException $error ) {
			// Otra ruta cambió el hilo entre la lectura y la escritura. Si ya está derivado, no se repite.
			$again = $this->store->get( $id, $team );
			$gate  = null === $again ? 'discarded' : self::gate( $again, $generation, $version );
			if ( null === $gate ) {
				throw $error;
			}
			return array(
				'action' => $gate,
				'reply'  => null,
			);
		}
	}

	/**
	 * Decide si el hilo admite otra derivación.
	 *
	 * @param Conversation $thread Hilo leído.
	 * @param int          $generation Generación del turno.
	 * @param int          $version Versión del turno.
	 * @return string|null Acción que impide seguir, o nulo si puede derivar.
	 */
	private static function gate( Conversation $thread, int $generation, int $version ): ?string {
		return match ( true ) {
			ConversationState::Waiting === $thread->state => 'duplicate',
			ConversationState::Human === $thread->state   => 'human',
			! $thread->accepts_bot_reply( $generation, $version ) => 'discarded',
			default => null,
		};
	}

	/**
	 * Lee la cola sin dejar que un error rompa la derivación.
	 *
	 * @param Conversation $thread Hilo.
	 * @return array<string,mixed>|null
	 */
	private function read_queue( Conversation $thread ): ?array {
		try {
			return ( $this->queue )( $thread );
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/** Lee el horario sin dejar que un error rompa la derivación. */
	private function read_hours(): ?BusinessHours {
		try {
			return ( $this->hours )();
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Valida la forma de la cola. Cualquier valor raro equivale a no tener datos.
	 *
	 * @param array<string,mixed>|null $queue Cola recibida.
	 * @return array{ahead:int,on_duty:int,pace_seconds:?int}|null
	 */
	private static function valid_queue( ?array $queue ): ?array {
		if ( null === $queue || ! isset( $queue['ahead'], $queue['on_duty'] ) || ! is_int( $queue['ahead'] ) || ! is_int( $queue['on_duty'] ) || $queue['ahead'] < 0 || $queue['on_duty'] < 0 ) {
			return null;
		}
		$pace = $queue['pace_seconds'] ?? null;
		return array(
			'ahead'        => $queue['ahead'],
			'on_duty'      => $queue['on_duty'],
			'pace_seconds' => is_int( $pace ) && $pace > 0 && $pace <= self::MAX_PACE ? $pace : null,
		);
	}

	/**
	 * Presentación del asistente.
	 *
	 * @param string $section Sección de `bot-disclosure`.
	 */
	private function disclosure( string $section ): string {
		$words = $this->sections( 'bot-disclosure', array() );
		return $words[ $section ] ?? '';
	}

	/**
	 * Compone un catálogo y lo separa en sus secciones `## nombre`.
	 *
	 * @param string                $template Clave del catálogo.
	 * @param array<string, string> $values Valores de los marcadores.
	 * @return array<string,string>
	 */
	private function sections( string $template, array $values ): array {
		$text  = $this->replies->render( $template, $values );
		$parts = preg_split( '/^##[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		return $out;
	}

	/**
	 * Próximo instante en que el horario abre, a minuto exacto, o nulo si no abre en ocho días. Un festivo no abre.
	 *
	 * @param BusinessHours     $hours Horario.
	 * @param DateTimeImmutable $now Ahora.
	 */
	private static function next_opening( BusinessHours $hours, DateTimeImmutable $now ): ?DateTimeImmutable {
		$start = $now->setTimezone( new DateTimeZone( BusinessHours::ZONE ) );
		$start = $start->setTime( (int) $start->format( 'G' ), (int) $start->format( 'i' ) );
		$open  = static fn( DateTimeImmutable $at ): bool => $hours->is_open( $at ) && ! self::is_holiday( $at );
		for ( $i = 1, $max = self::SCAN * 24 * 60 / self::STEP; $i <= $max; ++$i ) {
			$at = $start->modify( '+' . ( $i * self::STEP ) . ' minutes' );
			if ( $open( $at ) ) {
				// El paso anterior estaba cerrado: la apertura exacta está en los minutos intermedios.
				for ( $back = self::STEP - 1; $back >= 1; --$back ) {
					$earlier = $at->modify( '-' . $back . ' minutes' );
					if ( $open( $earlier ) ) {
						return $earlier;
					}
				}
				return $at;
			}
		}
		return null;
	}

	/**
	 * Indica si el día local es festivo en Colombia.
	 *
	 * @param DateTimeImmutable $local Instante en la zona de Bogotá.
	 */
	private static function is_holiday( DateTimeImmutable $local ): bool {
		return isset( self::holidays( (int) $local->format( 'Y' ) )[ $local->format( 'Y-m-d' ) ] );
	}

	/**
	 * Festivos de Colombia de un año: fijos, trasladados al lunes siguiente (Ley Emiliani) y los de Semana Santa.
	 *
	 * @param int $year Año.
	 * @return array<string,true> Fechas `Y-m-d`.
	 */
	private static function holidays( int $year ): array {
		$day    = static fn( int $month, int $date ): DateTimeImmutable => new DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, $date ), new DateTimeZone( BusinessHours::ZONE ) );
		$moved  = static fn( DateTimeImmutable $d ): DateTimeImmutable => 1 === (int) $d->format( 'N' ) ? $d : $d->modify( 'next monday' );
		$easter = self::easter( $year );
		$dates  = array(
			// Fijos.
			$day( 1, 1 ),
			$day( 5, 1 ),
			$day( 7, 20 ),
			$day( 8, 7 ),
			$day( 12, 8 ),
			$day( 12, 25 ),
			// Se trasladan al lunes siguiente.
			$moved( $day( 1, 6 ) ),
			$moved( $day( 3, 19 ) ),
			$moved( $day( 6, 29 ) ),
			$moved( $day( 8, 15 ) ),
			$moved( $day( 10, 12 ) ),
			$moved( $day( 11, 1 ) ),
			$moved( $day( 11, 11 ) ),
			// Jueves y Viernes Santo fijos; Ascensión, Corpus Christi y Sagrado Corazón se trasladan.
			$easter->modify( '-3 days' ),
			$easter->modify( '-2 days' ),
			$moved( $easter->modify( '+39 days' ) ),
			$moved( $easter->modify( '+60 days' ) ),
			$moved( $easter->modify( '+68 days' ) ),
		);
		$out    = array();
		foreach ( $dates as $date ) {
			$out[ $date->format( 'Y-m-d' ) ] = true;
		}
		return $out;
	}

	/**
	 * Domingo de Pascua (algoritmo de Butcher, calendario gregoriano).
	 *
	 * @param int $year Año.
	 */
	private static function easter( int $year ): DateTimeImmutable {
		$a     = $year % 19;
		$b     = intdiv( $year, 100 );
		$c     = $year % 100;
		$d     = intdiv( $b, 4 );
		$e     = $b % 4;
		$f     = intdiv( $b + 8, 25 );
		$g     = intdiv( $b - $f + 1, 3 );
		$h     = ( 19 * $a + $b - $d - $g + 15 ) % 30;
		$i     = intdiv( $c, 4 );
		$k     = $c % 4;
		$l     = ( 32 + 2 * $e + 2 * $i - $h - $k ) % 7;
		$m     = intdiv( $a + 11 * $h + 22 * $l, 451 );
		$month = intdiv( $h + $l - 7 * $m + 114, 31 );
		$date  = ( ( $h + $l - 7 * $m + 114 ) % 31 ) + 1;
		return new DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, $date ), new DateTimeZone( BusinessHours::ZONE ) );
	}

	/**
	 * Nombre del día de la apertura: hoy, mañana o el día de la semana.
	 *
	 * @param array<string,string> $words Secciones de `wait-estimate`.
	 * @param DateTimeImmutable    $local Ahora, en la zona del horario.
	 * @param DateTimeImmutable    $when Apertura, en la misma zona.
	 */
	private static function day_label( array $words, DateTimeImmutable $local, DateTimeImmutable $when ): string {
		if ( $when->format( 'Y-m-d' ) === $local->format( 'Y-m-d' ) ) {
			return $words['today'] ?? '';
		}
		if ( $when->format( 'Y-m-d' ) === $local->modify( '+1 day' )->format( 'Y-m-d' ) ) {
			return $words['tomorrow'] ?? '';
		}
		$names = array_map( 'trim', explode( ',', $words['weekdays'] ?? '' ) );
		return $names[ (int) $when->format( 'N' ) - 1 ] ?? '';
	}

	/**
	 * Hora de apertura en formato de 12 horas.
	 *
	 * @param DateTimeImmutable $when Apertura.
	 */
	private static function time_label( DateTimeImmutable $when ): string {
		$hour = (int) $when->format( 'G' );
		return sprintf( '%d:%s %s', 0 === $hour % 12 ? 12 : $hour % 12, $when->format( 'i' ), $hour >= 12 ? 'p. m.' : 'a. m.' );
	}

	/**
	 * Decide si la mención de una persona del equipo es una petición.
	 *
	 * @param array{tok:list<string>,cls:list<string>,question:bool} $parsed Palabras y clases del mensaje.
	 * @param int                                                    $i Posición de la mención.
	 */
	private static function mentions( array $parsed, int $i ): bool {
		$cls   = $parsed['cls'];
		$tok   = $parsed['tok'];
		$class = $cls[ $i ];
		$n     = count( $cls );
		// Límites de la frase: una coma o un signo corta el contexto.
		$from = $i;
		while ( $from > 0 && '|' !== $cls[ $from - 1 ] ) {
			--$from;
		}
		$to = $i;
		while ( $to < $n - 1 && '|' !== $cls[ $to + 1 ] ) {
			++$to;
		}
		$before = substr( implode( '', $cls ), $from, $i - $from );
		$after  = substr( implode( '', $cls ), $i + 1, $to - $i );
		// Hechos de la propia clienta o preguntas sobre el asistente: no piden nada.
		if ( 1 === preg_match( '/[eE]D?$/', $before ) || 1 === preg_match( '/q[^SW]{0,3}$/', $before ) || ( $parsed['question'] && 1 === preg_match( '/V[cD]{0,2}$/', $before ) ) ) {
			return false;
		}
		// Negación: «no quiero hablar con una persona», «sin asesora». Un segundo «quiero» la deshace.
		$negated = 1 === preg_match( '/N[Dc]?$/', $before );
		if ( ! $negated && 1 === preg_match( '/N(?:[WS]|xW|xS)[WS]*([^N]*)$/', $before, $m ) ) {
			$negated = ! str_contains( $m[1], 'W' ) && strlen( $m[1] ) <= 8;
		}
		if ( $negated ) {
			return false;
		}
		$asked = 1 === preg_match( '/S[^S]{0,5}$/', $before );
		if ( ! $asked ) {
			// La asesora de la clienta o de otro lugar, o algo que ya pasó, sin pedir hablar con ella.
			if ( $i > $from && 'P' === $cls[ $i - 1 ] ) {
				return false;
			}
			if ( str_contains( substr( $before, -3 ), 'p' ) || 1 === preg_match( '/^.{0,3}p/', $after ) ) {
				return false;
			}
			if ( $i + 2 <= $to && 'c' === $cls[ $i + 1 ] && in_array( $tok[ $i + 2 ], self::OTHER, true ) ) {
				return false;
			}
			if ( $i + 1 <= $to && 'U' === $class && in_array( $tok[ $i + 1 ], self::DESCRIBES, true ) ) {
				return false;
			}
			if ( $i + 2 <= $to && 'U' === $class && 'c' === $cls[ $i + 1 ] && ! in_array( $cls[ $i + 2 ], array( 'r', 'D' ), true ) ) {
				return false;
			}
		}
		if ( 'T' === $class || 'Y' === $class ) {
			return true;
		}
		// «persona» y «alguien» solos no piden nada: hace falta un verbo de petición cerca, «real» o «con una persona».
		if ( 1 === preg_match( '/[SWH][^SWHN]{0,5}$/', $before ) || 1 === preg_match( '/^.{0,3}[SW]/', $after ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^.{0,2}r/', $after ) ) {
			return true;
		}
		return 'U' === $class && 1 === preg_match( '/^c?D?$/', $before ) && 'c' === ( $before[0] ?? '' ) && '' !== $before;
	}

	/**
	 * Normaliza el mensaje y lo parte en palabras con su clase. Un signo de puntuación es `|`.
	 *
	 * @param string $text Mensaje.
	 * @return array{tok:list<string>,cls:list<string>,question:bool}
	 */
	private static function parse( #[SensitiveParameter] string $text ): array {
		$question = str_contains( $text, '?' );
		$text     = mb_strtolower( mb_substr( $text, 0, 600, 'UTF-8' ), 'UTF-8' );
		$text     = strtr(
			$text,
			array(
				'á' => 'a',
				'à' => 'a',
				'ä' => 'a',
				'é' => 'e',
				'è' => 'e',
				'ë' => 'e',
				'í' => 'i',
				'ï' => 'i',
				'ó' => 'o',
				'ö' => 'o',
				'ú' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
			)
		);
		$text     = (string) preg_replace( '/(\p{L})\1{2,}/u', '$1', $text );
		$text     = (string) preg_replace( '/[,.;:!?¡¿\n\r()"«»…]+/u', ' | ', $text );
		$text     = (string) preg_replace( '/[^a-z0-9|]+/', ' ', $text );
		$raw      = array_slice( array_values( array_filter( explode( ' ', trim( $text ) ), 'strlen' ) ), 0, self::MAX_TOKENS );
		// «a s e s o r a»: letras sueltas seguidas se leen como una palabra.
		$words = array();
		for ( $i = 0, $n = count( $raw ); $i < $n; ++$i ) {
			$run = $i;
			while ( $run < $n && 1 === preg_match( '/^[a-z0-9]$/', $raw[ $run ] ) ) {
				++$run;
			}
			if ( $run - $i >= 4 ) {
				$words[] = implode( '', array_slice( $raw, $i, $run - $i ) );
				$i       = $run - 1;
			} else {
				$words[] = $raw[ $i ];
			}
		}
		$tok = array();
		$cls = array();
		foreach ( $words as $word ) {
			$class = '|' === $word ? '|' : self::classify( $word );
			if ( '|' === $class && ( array() === $cls || '|' === end( $cls ) ) ) {
				continue;
			}
			$tok[] = $word;
			$cls[] = $class;
		}
		while ( array() !== $cls && '|' === end( $cls ) ) {
			array_pop( $cls );
			array_pop( $tok );
		}
		return array(
			'tok'      => $tok,
			'cls'      => $cls,
			'question' => $question,
		);
	}

	/**
	 * Clase de una palabra, corrigiendo errores de escritura hacia la palabra conocida más cercana.
	 *
	 * @param string $token Palabra normalizada.
	 */
	private static function classify( string $token ): string {
		if ( in_array( $token, self::STOP, true ) ) {
			return 'x';
		}
		$length = strlen( $token );
		$best   = null;
		$score  = PHP_INT_MAX;
		foreach ( self::WORDS as $class => $words ) {
			foreach ( $words as $word ) {
				if ( $word === $token ) {
					return $class;
				}
				$allowed = strlen( $word ) <= 4 || in_array( $word, self::EXACT, true ) ? 0 : ( strlen( $word ) <= 9 ? 1 : 2 );
				if ( $length < 4 || $allowed < 1 || abs( strlen( $word ) - $length ) > $allowed ) {
					continue;
				}
				$distance = self::distance( $token, $word, $allowed );
				if ( $distance <= $allowed && $distance < $score ) {
					$best  = $class;
					$score = $distance;
				}
			}
		}
		return $best ?? 'x';
	}

	/**
	 * Distancia de edición con transposiciones adyacentes (alineación óptima de cadenas).
	 *
	 * @param string $a Primera palabra.
	 * @param string $b Segunda palabra.
	 * @param int    $limit Distancia a partir de la cual deja de importar el valor exacto.
	 */
	private static function distance( string $a, string $b, int $limit ): int {
		$n = strlen( $a );
		$m = strlen( $b );
		$d = array();
		for ( $i = 0; $i <= $n; ++$i ) {
			$d[ $i ][0] = $i;
		}
		for ( $j = 0; $j <= $m; ++$j ) {
			$d[0][ $j ] = $j;
		}
		for ( $i = 1; $i <= $n; ++$i ) {
			for ( $j = 1; $j <= $m; ++$j ) {
				$cost          = $a[ $i - 1 ] === $b[ $j - 1 ] ? 0 : 1;
				$d[ $i ][ $j ] = min( $d[ $i - 1 ][ $j ] + 1, $d[ $i ][ $j - 1 ] + 1, $d[ $i - 1 ][ $j - 1 ] + $cost );
				if ( $i > 1 && $j > 1 && $a[ $i - 1 ] === $b[ $j - 2 ] && $a[ $i - 2 ] === $b[ $j - 1 ] ) {
					$d[ $i ][ $j ] = min( $d[ $i ][ $j ], $d[ $i - 2 ][ $j - 2 ] + 1 );
				}
			}
		}
		return min( $d[ $n ][ $m ], $limit + 1 );
	}
}
