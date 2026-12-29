<?php
/**
 * Tratamiento de mensajes que no son texto.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\MediaKind;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Ports\UsageStore;
use Closure;
use Throwable;

/**
 * Responde con texto aprobado y pasa el hilo a una persona; nunca lee el contenido multimedia.
 *
 * Con un transcriptor conectado (IA23) y la referencia del audio, una nota de voz se transcribe una sola vez, entra al hilo
 * como texto de la clienta marcado con su origen y sigue el turno normal con las mismas guardias que el texto escrito.
 * Si no hay transcriptor, la referencia falta o la transcripción falla, se cumple lo de siempre: plantilla de voz y asesora.
 */
final class HandleMedia {
	/** Origen que `ProcessTurn` recibe con el texto de una nota de voz transcrita. */
	public const ORIGIN = 'voice';

	/** Cuántos mensajes recientes se miran para saber si una nota ya se atendió. */
	private const LOOKBACK = 40;

	/** Cuántas veces se reintenta una nota que otra entrega está transcribiendo antes de darla por perdida. */
	private const MAX_WAITS = 3;

	/**
	 * Obtiene el texto aprobado por clave.
	 *
	 * @var Closure(string):string
	 */
	private Closure $reply;
	/**
	 * Comprueba la autorización del canal.
	 *
	 * @var Closure(Conversation):bool
	 */
	private Closure $enabled;
	/**
	 * Registra la salida de cortesía ligada al evento entrante.
	 *
	 * @var Closure(Conversation,string):void
	 */
	private Closure $enqueue;
	/**
	 * Avisa al equipo del traspaso.
	 *
	 * @var Closure(Conversation):void
	 */
	private Closure $notify;
	/**
	 * Turno del asistente para el texto transcrito: es `ProcessTurn::handle`.
	 *
	 * @var (Closure(string,int,int,int,string,string):string)|null
	 */
	private ?Closure $turn;
	/**
	 * Interruptor de la transcripción de voz. Apagado, ni se descarga ni se transcribe ni se guarda nada.
	 *
	 * @var (Closure():bool)|null
	 */
	private ?Closure $voice_on;
	/**
	 * CAN06: capacidades del canal para este hilo. Devuelve si la salida está permitida y, si no, el motivo en código y en español.
	 *
	 * @var (Closure(Conversation,MediaKind,string):array{outbound:bool,reason:?string,text:?string})|null
	 */
	private ?Closure $capability;
	/** Motivo cerrado por el que la última nota de voz no llegó a texto; nulo si se transcribió o no se intentó. */
	private ?string $voice_failure = null;

	/**
	 * Recibe puertos y escrituras locales compartidas.
	 *
	 * @param ConversationStore                  $store Historial condicional.
	 * @param UnitOfWork                         $work Transacción compartida.
	 * @param Clock                              $clock Reloj.
	 * @param callable(string):string            $reply Texto aprobado por clave.
	 * @param callable(Conversation):bool        $enabled Interruptor vigente.
	 * @param callable(Conversation,string):void $enqueue Persiste la cortesía tras el traspaso, con el evento entrante.
	 * @param callable(Conversation):void        $notify Persiste aviso privado.
	 * @param bool                               $automatic Habilita envío automático autorizado.
	 * @param TranscribeVoice|null               $voice Transcriptor de notas de voz. Sin él, o apagado, la nota recibe la plantilla de voz.
	 * @param callable|null                      $turn Turno del asistente: `ProcessTurn::handle( id, team, generation, version, text, origin )`.
	 * @param callable():bool|null               $voice_on Interruptor de la transcripción. Sin él, solo cuenta el del transcriptor.
	 * @param callable|null                      $capability CAN06: `( Conversation, MediaKind, canal ) => {outbound, reason, text}`. Sin él, el tratamiento no cambia.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		private readonly Clock $clock,
		callable $reply,
		callable $enabled,
		callable $enqueue,
		callable $notify,
		private readonly bool $automatic = false,
		private readonly ?TranscribeVoice $voice = null,
		?callable $turn = null,
		?callable $voice_on = null,
		?callable $capability = null
	) {
		$this->capability = null === $capability ? null : Closure::fromCallable( $capability );
		$this->turn     = null === $turn ? null : Closure::fromCallable( $turn );
		$this->voice_on = null === $voice_on ? null : Closure::fromCallable( $voice_on );
		$this->reply    = Closure::fromCallable( $reply );
		$this->enabled  = Closure::fromCallable( $enabled );
		$this->enqueue  = Closure::fromCallable( $enqueue );
		$this->notify   = Closure::fromCallable( $notify );
	}

	/**
	 * Procesa un mensaje no textual con la revisión capturada al encolar.
	 *
	 * @param string      $id Hilo verificado.
	 * @param int         $team Equipo verificado.
	 * @param int         $generation Generación al encolar.
	 * @param int         $version Versión al encolar.
	 * @param MediaKind   $kind Clase del contenido recibido.
	 * @param string      $event Evento entrante de multimedia ya procesado, al que se liga la cortesía.
	 * @param string      $channel Canal del evento, para elegir el transporte del audio.
	 * @param string|null $ref Referencia del audio que conserva `EventCodec`. Sin ella no hay transcripción.
	 * @param float|null  $seconds Duración declarada del audio, solo orientativa.
	 * @return string Resultado ignorado, descartado, derivado, sugerido o pendiente; con voz, el del turno.
	 */
	public function handle( string $id, int $team, int $generation, int $version, MediaKind $kind, string $event, string $channel = 'whatsapp', #[\SensitiveParameter] ?string $ref = null, ?float $seconds = null ): string {
		// Un sticker o una reacción no piden nada: ni respuesta ni traspaso ni escritura.
		if ( ! $kind->needs_human() ) {
			return 'ignored';
		}
		$this->voice_failure = null;
		$thread = $this->store->get( $id, $team );
		if ( null === $thread ) {
			return 'discarded';
		}
		if ( MediaKind::Voice === $kind && null !== $ref && '' !== $ref && null !== $this->voice && null !== $this->turn && $this->voice_enabled() ) {
			$done = $this->transcribe( $thread, $generation, $event, $channel, $ref, $seconds );
			if ( null !== $done ) {
				return $done;
			}
			// La transcripción no se pudo: la nota sigue el camino de siempre. Notas seguidas no comparten versión: se toma la vigente.
			$thread = $this->wake( $id, $team );
			if ( null === $thread ) {
				return 'discarded';
			}
			$version = $thread->version;
		}
		if ( ! $thread->accepts_bot_reply( $generation, $version ) || ! ( $this->enabled )( $thread ) ) {
			return 'discarded';
		}
		$key = $kind->reply_key();
		try {
			$text = null === $key ? null : ( $this->reply )( $key );
		} catch ( \Throwable $error ) {
			// Sin texto aprobado el hilo igual pasa a una persona, sin inventar respuesta.
			$text = null;
		}
		if ( null !== $text && ( '' === trim( $text ) || strlen( $text ) > 7900 || 1 !== preg_match( '/^.{1,1988}$/usD', $text ) || preg_match( '/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $text ) ) ) {
			$text = null;
		}
		// CAN06: sin permiso de salida no sale ni el acuse; la persona lo ve en el hilo con el motivo.
		$notice = null;
		if ( null !== $this->capability ) {
			$cap = $this->capability_of( $thread, $kind, $channel );
			if ( true !== $cap['outbound'] ) {
				$text   = null;
				$notice = 'Sin acuse automático: ' . $cap['text'] . ' [capability:blocked:' . $cap['reason'] . ']';
			} elseif ( MediaKind::Voice === $kind ) {
				$what   = null === $text ? 'no se envió acuse' : ( $this->automatic ? 'se envió un único acuse' : 'queda un acuse sugerido' );
				$notice = 'Nota de voz sin transcribir: ' . $what . ' y queda para una asesora [capability:voice_untranscribed:' . ( $this->voice_failure ?? 'none' ) . ']';
			}
		}
		return $this->work->run(
			function () use ( $id, $team, $generation, $version, $kind, $text, $event, $notice ): string {
				$current = $this->store->get( $id, $team );
				// Una segunda entrega o una toma humana en curso no repiten la respuesta.
				if ( null === $current || ! $current->accepts_bot_reply( $generation, $version ) || ! ( $this->enabled )( $current ) ) {
					return 'discarded';
				}
				$send = null !== $text && $this->automatic;
				// ReplyQueue liga la última secuencia de la revisión al acuse pendiente.
				// Un aviso interno posterior impediría encolarlo y revertiría también la derivación.
				if ( null !== $notice ) {
					$current = $this->store->append( $id, $team, new Message( $current->sequence_no + 1, 'system', 'event', $notice, Delivery::Internal ), $current->version );
				}
				if ( $send ) {
					$current = $this->store->append( $id, $team, new Message( $current->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $current->version );
				} elseif ( null !== $text ) {
					$current = $this->store->append( $id, $team, new Message( $current->sequence_no + 1, 'system', 'event', 'Sugerencia: ' . $text, Delivery::Internal ), $current->version );
				}
				$next = $current->request_human( $kind->reason(), $this->clock->now() );
				$this->store->save( $next, $current->version );
				if ( $send ) {
					// La generación nueva ya está guardada: la cortesía se liga a ella y al evento entrante.
					( $this->enqueue )( $next, $event );
				}
				( $this->notify )( $next );
				return $send ? 'pending' : ( null !== $text ? 'suggested' : 'handoff' );
			}
		);
	}

	/**
	 * Transcribe una nota de voz y la entrega al turno como texto de la clienta.
	 *
	 * La versión del hilo al encolar no se exige: varias notas seguidas comparten la misma y se atienden una tras otra. Sí se
	 * exige el estado (con el asistente), la generación (nadie tomó el hilo) y que la nota no se haya atendido ya.
	 * Cada nota gasta una sola reserva de presupuesto, ligada a su evento: repetirla no vuelve a transcribirla.
	 *
	 * @param Conversation $thread Hilo leído.
	 * @param int          $generation Generación al encolar.
	 * @param string       $event Evento entrante de la nota: identifica el medio.
	 * @param string       $channel Canal.
	 * @param string       $ref Referencia del audio.
	 * @param float|null   $seconds Duración declarada.
	 * @return string|null Resultado del turno, `discarded` si no procede, o nulo si hay que usar la plantilla de voz.
	 */
	private function transcribe( Conversation $thread, int $generation, string $event, string $channel, #[\SensitiveParameter] string $ref, ?float $seconds ): ?string {
		// Con el asistente apagado para el hilo no se descarga ni se transcribe nada.
		if ( ! ( $this->enabled )( $thread ) ) {
			return 'discarded';
		}
		$tag  = self::tag( $event );
		$seen = $this->recorded( $thread, $tag );
		if ( null !== $seen ) {
			// Ya se transcribió. Si nada respondió después, un reintento retoma el turno con el texto guardado.
			return $seen['answered'] || ! $this->open( $thread, $generation ) ? 'discarded' : $this->run( $thread, $generation, $seen['text'] );
		}
		if ( ! $this->open( $thread, $generation ) ) {
			return 'discarded';
		}
		// Quien llega primero reclama la nota. Una segunda entrega en carrera la encuentra reclamada y se reintenta: la
		// reserva ocupada de la primera no es falta de presupuesto, así que no recibe la plantilla de «no puedo escucharla».
		$claim = $this->claim( $thread, $generation, $tag );
		if ( 'ok' !== $claim ) {
			return 'lost' === $claim ? null : $claim;
		}
		$outcome = $this->voice?->handle( $thread->id, hash( 'sha256', $thread->id . ':' . $event ), $channel, $ref, $seconds );
		$text    = $outcome?->transcription?->text;
		$this->voice_failure = $outcome?->failure?->value;
		if ( null === $outcome || null === $text || '' === trim( $text ) || strlen( $text ) > 7900 || 1 !== preg_match( '/^.{1,1988}$/usD', $text ) || 1 === preg_match( '/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $text ) ) {
			return null;
		}
		// El texto y su marca se guardan juntos antes de responder: si algo cae después, el reintento los encuentra.
		$saved = $this->work->run(
			function () use ( $thread, $generation, $text, $tag, $outcome ): ?Conversation {
				$current = $this->store->get( $thread->id, $thread->team_id );
				if ( null === $current || ! $this->open( $current, $generation ) || ! ( $this->enabled )( $current ) ) {
					return null;
				}
				$current = $this->wake_in_place( $current );
				$current = $this->store->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'customer', 'text', $text, Delivery::Received ), $current->version );
				return $this->store->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'system', 'event', 'Nota de voz transcrita automáticamente [' . $outcome->marker() . ':' . $tag . ']', Delivery::Internal ), $current->version );
			}
		);
		return null === $saved ? 'discarded' : $this->run( $saved, $generation, $text );
	}

	/**
	 * CAN06: consulta las capacidades del canal. Una consulta que falla equivale a salida bloqueada, nunca a permitida.
	 *
	 * @param Conversation $thread Hilo.
	 * @param MediaKind    $kind Clase del contenido.
	 * @param string       $channel Canal.
	 * @return array{outbound:bool,reason:string,text:string}
	 */
	private function capability_of( Conversation $thread, MediaKind $kind, string $channel ): array {
		try {
			$cap = ( $this->capability )( $thread, $kind, $channel );
			if ( true === ( $cap['outbound'] ?? false ) ) {
				return array(
					'outbound' => true,
					'reason'   => '',
					'text'     => '',
				);
			}
			return array(
				'outbound' => false,
				'reason'   => is_string( $cap['reason'] ?? null ) && 1 === preg_match( '/^[a-z_]{1,40}$/D', $cap['reason'] ) ? $cap['reason'] : 'unknown_policy',
				'text'     => is_string( $cap['text'] ?? null ) && '' !== $cap['text'] ? mb_substr( $cap['text'], 0, 200 ) : 'No se pudo verificar lo que admite el canal.',
			);
		} catch ( Throwable $error ) {
			unset( $error );
			return array(
				'outbound' => false,
				'reason'   => 'unknown_policy',
				'text'     => 'No se pudo verificar lo que admite el canal.',
			);
		}
	}

	/** Indica si el interruptor de voz está encendido. Un interruptor roto equivale a apagado. */
	private function voice_enabled(): bool {
		if ( null === $this->voice_on ) {
			return true;
		}
		try {
			return (bool) ( $this->voice_on )();
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Reclama una nota para esta entrega con un mensaje interno, en la misma revisión del hilo.
	 *
	 * @param Conversation $thread Hilo leído.
	 * @param int          $generation Generación al encolar.
	 * @param string       $tag Huella corta del evento.
	 * @return string `ok` si la nota es de esta entrega, `retry` si otra la está transcribiendo, `lost` si ya esperó
	 *                demasiado (la otra entrega no terminó), `discarded` si el hilo ya no la admite.
	 */
	private function claim( Conversation $thread, int $generation, string $tag ): string {
		try {
			return $this->work->run(
				function () use ( $thread, $generation, $tag ): string {
					$current = $this->store->get( $thread->id, $thread->team_id );
					if ( null === $current || ! $this->open( $current, $generation ) || ! ( $this->enabled )( $current ) ) {
						return 'discarded';
					}
					$rows   = $this->store->messages( $current->id, $current->team_id, max( 0, $current->sequence_no - self::LOOKBACK ) );
					$mine   = array_filter( $rows, static fn( Message $row ): bool => 'system' === $row->author && str_ends_with( $row->body, ':' . $tag . ']' ) );
					$waited = count( array_filter( $mine, static fn( Message $row ): bool => str_contains( $row->body, 'voice_wait' ) ) );
					$have   = array() !== array_filter( $mine, static fn( Message $row ): bool => str_contains( $row->body, 'voice_claim' ) );
					if ( array() !== array_filter( $mine, static fn( Message $row ): bool => str_contains( $row->body, VoiceOutcome::MARKER ) ) ) {
						return 'discarded';
					}
					$current = $this->wake_in_place( $current );
					if ( $have ) {
						if ( $waited >= self::MAX_WAITS ) {
							return 'lost';
						}
						$this->store->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'system', 'event', 'Nota de voz en espera [voice_wait:' . $tag . ']', Delivery::Internal ), $current->version );
						return 'retry';
					}
					$this->store->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'system', 'event', 'Nota de voz recibida [voice_claim:' . $tag . ']', Delivery::Internal ), $current->version );
					return 'ok';
				}
			);
		} catch ( Throwable $error ) {
			// Otra entrega cambió el hilo a la vez (revisión vencida): ella tiene la nota.
			unset( $error );
			return 'retry';
		}
	}

	/**
	 * Registro de uso para la transcripción: las demoras de voz no cuentan como fallo incierto del día.
	 *
	 * `UsageStore` pausa la atención por texto cuando los fallos inciertos del día llegan al umbral, y ese contador es uno
	 * solo. Una demora de voz conserva su reserva completa (el gasto sigue acotado por los topes diario y de conversación)
	 * pero se concilia sin marcarla incierta, y la reserva de voz no depende del contador de fallos del texto.
	 *
	 * @param UsageStore $usage Registro de uso compartido.
	 */
	public static function voice_usage( UsageStore $usage ): UsageStore {
		return new class( $usage ) implements UsageStore {
			/**
			 * Envuelve el registro de uso.
			 *
			 * @param UsageStore $inner Registro compartido.
			 */
			public function __construct( private readonly UsageStore $inner ) {}

			/**
			 * Reserva sin mirar el contador de fallos del texto.
			 *
			 * @param string $thread Conversación.
			 * @param string $request Intento.
			 * @param string $period Fecha de negocio.
			 * @param int    $amount Reserva máxima.
			 * @param int    $daily Tope diario.
			 * @param int    $limit Tope por conversación.
			 * @param int    $failures Umbral del texto: no se usa aquí.
			 */
			public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Contrato del puerto.
				return $this->inner->reserve( $thread, $request, $period, $amount, $daily, $limit, PHP_INT_MAX );
			}

			/**
			 * Concilia una demora como reserva completa, sin marcarla incierta.
			 *
			 * @param string   $thread Conversación.
			 * @param string   $request Intento.
			 * @param int|null $cost Costo comprobado.
			 * @param int|null $input Tokens de entrada.
			 * @param int|null $output Tokens de salida.
			 * @param int      $latency Duración en milisegundos.
			 * @param string   $model Modelo.
			 * @param string   $version Versión del contrato.
			 * @param bool     $failed Fallo incierto.
			 */
			public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {
				$this->inner->settle( $thread, $request, $failed ? null : $cost, $input, $output, $latency, $model, $version, false );
			}
		};
	}

	/**
	 * Entrega el texto transcrito al turno del asistente, con su origen.
	 *
	 * @param Conversation $thread Hilo con la transcripción ya guardada.
	 * @param int          $generation Generación al encolar.
	 * @param string       $text Texto transcrito.
	 */
	private function run( Conversation $thread, int $generation, #[\SensitiveParameter] string $text ): string {
		return null === $this->turn ? 'discarded' : (string) ( $this->turn )( $thread->id, $thread->team_id, $generation, $thread->version, $text, self::ORIGIN );
	}

	/**
	 * Registra la entrada legítima de un hilo devuelto al asistente (`awaiting_event`), como hace el texto, y lo vuelve a leer.
	 *
	 * @param string $id Hilo.
	 * @param int    $team Equipo.
	 */
	private function wake( string $id, int $team ): ?Conversation {
		return $this->work->run(
			function () use ( $id, $team ): ?Conversation {
				$current = $this->store->get( $id, $team );
				return null === $current ? null : $this->wake_in_place( $current );
			}
		);
	}

	/**
	 * Guarda el despertar del hilo si hacía falta. Debe correr dentro de una transacción.
	 *
	 * @param Conversation $thread Hilo leído.
	 */
	private function wake_in_place( Conversation $thread ): Conversation {
		$next = $thread->receive_event();
		if ( $next !== $thread ) {
			$this->store->save( $next, $thread->version );
		}
		return $next;
	}

	/**
	 * Indica si el asistente puede atender la nota: hilo con el asistente, misma generación y sin otro motivo de espera.
	 *
	 * @param Conversation $thread Hilo.
	 * @param int          $generation Generación al encolar.
	 */
	private function open( Conversation $thread, int $generation ): bool {
		$thread = $thread->receive_event();
		return $thread->accepts_bot_reply( $generation, $thread->version );
	}

	/**
	 * Busca la marca de una nota ya transcrita entre los mensajes recientes.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $tag Huella corta del evento.
	 * @return array{text:string,answered:bool}|null
	 */
	private function recorded( Conversation $thread, string $tag ): ?array {
		$rows = $this->store->messages( $thread->id, $thread->team_id, max( 0, $thread->sequence_no - self::LOOKBACK ) );
		foreach ( $rows as $i => $row ) {
			if ( 'system' === $row->author && str_ends_with( $row->body, ':' . $tag . ']' ) && str_contains( $row->body, VoiceOutcome::MARKER ) ) {
				$before = $rows[ $i - 1 ] ?? null;
				return array(
					'text'     => null !== $before && 'customer' === $before->author ? $before->body : '',
					'answered' => array() !== array_filter( array_slice( $rows, $i + 1 ), static fn( Message $later ): bool => 'customer' !== $later->author ) || '' === ( $before->body ?? '' ),
				);
			}
		}
		return null;
	}

	/**
	 * Huella corta del evento de una nota: identifica el medio sin guardar su identificador.
	 *
	 * @param string $event Evento entrante.
	 */
	private static function tag( string $event ): string {
		return substr( hash( 'sha256', 'voice:' . $event ), 0, 12 );
	}
}
