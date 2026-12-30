<?php
/**
 * Revisión de fotos y notas de voz con permiso de la clienta y una alternativa siempre disponible (IA31).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Assistant\StoreReplies;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\MediaKind;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ImageClip;
use BSC\Chat\Ports\ImageSource;
use BSC\Chat\Ports\MediaAnalyzer;
use BSC\Chat\Ports\TranscriptionFailure;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Ports\UsageStore;
use Closure;
use Throwable;

/**
 * Decide qué pasa con una foto o una nota de voz que llega por un canal.
 *
 * Nada sale a un proveedor externo sin permiso. El permiso se pide con una plantilla aprobada; si la clienta dice que no, se
 * ofrece escribirlo o pasar con una asesora. Con permiso, la imagen se descarga a memoria, se valida (tamaño, tipo real,
 * origen), se reserva gasto una sola vez por adjunto, se analiza y lo leído pasa por la guardia de contenido antes de
 * mostrarse. Lo reconocido se propone para confirmar: nunca se agrega nada al pedido. Una foto con un signo de riesgo de
 * salud va a una persona, sin diagnóstico. La nota de voz sigue el camino de `HandleMedia` (IA23/IA25) una vez concedido el permiso.
 *
 * El medio no se guarda. En el hilo solo quedan marcas internas sin contenido ni enlaces: `[media:<tipo>:<estado>:<evento>]`.
 */
final class MediaReview {
	/** Campo del evento con el id de la imagen en Graph. */
	public const IMAGE_REF = 'image_ref';

	/** Campo del evento con el tipo declarado de la imagen. */
	public const IMAGE_MIME = 'image_mime';

	/** Campo del evento con el tamaño declarado de la imagen. */
	public const IMAGE_SIZE = 'image_size';

	/** Marca del permiso concedido en la conversación. */
	public const CONSENT = '[media_consent:granted]';

	/** Sí claro y nada más: el mismo criterio estricto de IA30 (RoutineAdvisor::AGREE). */
	private const AGREE = '/^\\W*(?:(?:si|claro|dale|ok|okay|vale|listo|de acuerdo|por supuesto|acepto|autorizo)(?:\\W+(?:si|que si|claro|por favor|gracias|por supuesto|de acuerdo|ok|dale|guardalo|guardala|puedes guardarlo|puedes guardarla))*|guardalo|guardala|puedes guardarlo|puedes guardarla)\\W*$/u';

	/** Segundos que una petición de permiso sigue vigente. */
	private const TTL = 86400;

	/** Mensajes recientes que se miran. */
	private const LOOKBACK = 40;

	/** Duración máxima declarada de una nota de voz, en segundos, antes de pedir permiso. */
	private const MAX_VOICE_SECONDS = 600;

	/** Lo que se muestra a la asesora en cada estado. */
	private const LABELS = array(
		'consent'  => 'esperando el permiso de la clienta',
		'granted'  => 'permiso concedido',
		'declined' => 'la clienta no dio permiso: no se envió a ningún proveedor',
		'expired'  => 'el permiso venció sin respuesta: no se envió a ningún proveedor',
		'invalid'  => 'archivo no válido: no se envió a ningún proveedor',
		'limit'    => 'límite de cuota o de gasto: no se envió a ningún proveedor',
		'reviewed' => 'revisado de forma segura, a la espera de que la clienta confirme',
		'unclear'  => 'no se pudo revisar con seguridad',
		'health'   => 'posible riesgo de salud: derivado a una persona, sin diagnóstico',
		'claim'    => 'en revisión',
	);

	/**
	 * Texto aprobado por clave, con variables.
	 *
	 * @var Closure(string,array<string,string>):string
	 */
	private Closure $reply;
	/**
	 * Comprueba la autorización del canal.
	 *
	 * @var Closure(Conversation):bool
	 */
	private Closure $enabled;
	/**
	 * Registra la salida del bot ya guardada en el hilo.
	 *
	 * @var Closure(Conversation):void
	 */
	private Closure $enqueue;
	/**
	 * Avisa al equipo de un traspaso.
	 *
	 * @var Closure(Conversation):void
	 */
	private Closure $notify;
	/**
	 * Cuota de admisión (IA32) para el hilo y el adjunto.
	 *
	 * @var Closure(string,string,string):bool
	 */
	private Closure $admit;
	/**
	 * Guardia de contenido sobre lo que se dirá a la clienta.
	 *
	 * @var Closure(string,list<string>):bool
	 */
	private Closure $guard;
	/**
	 * Oferta o nombre confirmado en el catálogo, o nulo si no existe.
	 *
	 * @var Closure(string):(\BSC\Chat\Domain\Sales\ProductOffer|string|null)
	 */
	private Closure $ground;
	/**
	 * Interruptor del análisis por tipo: `voice` o `image`.
	 *
	 * @var Closure(string):bool
	 */
	private Closure $available;
	/**
	 * Recupera la referencia del medio de un evento ya procesado.
	 *
	 * @var Closure(string):?array{ref:string,channel:string,seconds:?float}
	 */
	private Closure $source;

	/**
	 * Recibe puertos y escrituras locales compartidas.
	 *
	 * @param ConversationStore                     $store Historial condicional.
	 * @param UnitOfWork                            $work Transacción compartida.
	 * @param Clock                                 $clock Reloj.
	 * @param HandleMedia                           $plain Camino sin proveedor: plantilla aprobada y traspaso (IA16).
	 * @param HandleMedia|null                      $voice Camino con transcripción, solo tras el permiso. Nulo si no hay transcriptor.
	 * @param callable(string,array):string         $reply Texto aprobado por clave y variables.
	 * @param callable(Conversation):bool           $enabled Interruptor vigente del canal.
	 * @param callable(Conversation):void           $enqueue Persiste la salida del bot.
	 * @param callable(Conversation):void           $notify Persiste el aviso privado.
	 * @param callable(string):bool                 $available `voice` o `image`: hay proveedor y está encendido.
	 * @param callable(string,string,string):bool   $admit Cuota IA32: canal, hilo, operación.
	 * @param callable(string,list<string>):bool       $guard Guardia de contenido: texto y nombres leídos que puede mencionar.
	 * @param callable(string):(\BSC\Chat\Domain\Sales\ProductOffer|string|null) $ground Oferta verificada o nombre del catálogo.
	 * @param callable(string):?array               $source Referencia del medio por evento.
	 * @param bool                                  $automatic Habilita el envío automático autorizado: sin él no se pide permiso.
	 * @param ImageSource|null                      $images Descarga de imágenes.
	 * @param MediaAnalyzer|null                    $analyzer OCR y visión externos.
	 * @param UsageStore|null                       $usage Libro de gasto.
	 * @param GuardBudget|null                      $budget Topes de gasto.
	 * @param string                                $model Modelo, para el libro de uso.
	 * @param string                                $version Versión del contrato, para el libro de uso.
	 * @param int                                   $max_image_bytes Tamaño máximo de la imagen.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		private readonly Clock $clock,
		private readonly HandleMedia $plain,
		private readonly ?HandleMedia $voice,
		callable $reply,
		callable $enabled,
		callable $enqueue,
		callable $notify,
		callable $available,
		callable $admit,
		callable $guard,
		callable $ground,
		callable $source,
		private readonly bool $automatic = false,
		private readonly ?ImageSource $images = null,
		private readonly ?MediaAnalyzer $analyzer = null,
		private readonly ?UsageStore $usage = null,
		private readonly ?GuardBudget $budget = null,
		private readonly string $model = 'media-vision',
		private readonly string $version = 'media-1',
		private readonly int $max_image_bytes = 4194304
	) {
		$this->reply     = Closure::fromCallable( $reply );
		$this->enabled   = Closure::fromCallable( $enabled );
		$this->enqueue   = Closure::fromCallable( $enqueue );
		$this->notify    = Closure::fromCallable( $notify );
		$this->available = Closure::fromCallable( $available );
		$this->admit     = Closure::fromCallable( $admit );
		$this->guard     = Closure::fromCallable( $guard );
		$this->ground    = Closure::fromCallable( $ground );
		$this->source    = Closure::fromCallable( $source );
	}

	/**
	 * Atiende una foto o una nota de voz recién llegada.
	 *
	 * @param string      $id Hilo verificado.
	 * @param int         $team Equipo verificado.
	 * @param int         $generation Generación al encolar.
	 * @param int         $version Versión al encolar.
	 * @param MediaKind   $kind Clase del contenido.
	 * @param string      $event Evento entrante (id interno del evento).
	 * @param string      $channel Canal.
	 * @param string|null $ref Referencia del medio.
	 * @param float|null  $seconds Duración declarada del audio.
	 * @param int|null    $size Tamaño declarado.
	 * @param string|null $mime Tipo declarado.
	 * @return string `plain` (sin proveedor: camino de IA16), `consent`, `invalid`, `discarded`, o el resultado del análisis.
	 */
	public function receive( string $id, int $team, int $generation, int $version, MediaKind $kind, string $event, string $channel, #[\SensitiveParameter] ?string $ref = null, ?float $seconds = null, ?int $size = null, ?string $mime = null ): string {
		$name = $this->name( $kind );
		if ( null === $name || ! $this->automatic || ! $this->provider_on( $name ) ) {
			// Sin proveedor encendido, o sin envío automático para pedir el permiso, el adjunto sigue el camino de siempre.
			return $this->plain->handle( $id, $team, $generation, $version, $kind, $event, $channel, null, $seconds );
		}
		$thread = $this->store->get( $id, $team );
		if ( null === $thread ) {
			return 'discarded';
		}
		if ( $this->has_mark( $thread, $event ) ) {
			// Una segunda entrega del mismo evento no repite ni el permiso ni el gasto.
			return 'discarded';
		}
		if ( ! $thread->accepts_bot_reply( $generation, $thread->version ) || ! ( $this->enabled )( $thread ) ) {
			return 'discarded';
		}
		if ( ! $this->declared_ok( $name, $channel, $ref, $seconds, $size, $mime ) ) {
			// Archivo inválido: ni se pide permiso ni se contacta a nadie; se ofrece escribirlo o una asesora.
			return $this->alternative( $thread, $name, 'invalid', $event, 'media-unclear' );
		}
		return $this->ask( $thread, $name, $event, $generation );
	}

	/**
	 * Interpreta la respuesta de la clienta a una petición de permiso.
	 *
	 * Un solo sí claro concede todos los adjuntos del grupo que esa petición agrupó, y nada más. Repetir el mismo sí (un
	 * reintento del webhook) no vuelve a conceder ni a analizar: el grupo ya quedó cerrado.
	 *
	 * @param string $id Hilo verificado.
	 * @param int    $team Equipo verificado.
	 * @param int    $generation Generación vigente.
	 * @param string $text Texto de la clienta.
	 * @return string|null Resultado, o nulo si no hay petición pendiente o la respuesta no es un sí ni un no (el turno sigue normal).
	 */
	public function answer( string $id, int $team, int $generation, #[\SensitiveParameter] string $text ): ?string {
		$thread = $this->store->get( $id, $team );
		if ( null === $thread ) {
			return null;
		}
		$group = null;
		foreach ( $this->groups( $thread ) as $candidate ) {
			if ( $candidate['sealed'] ) {
				$group = $candidate;
				break;
			}
		}
		if ( null === $group ) {
			return null;
		}
		if ( $group['expires'] < $this->clock->now()->getTimestamp() ) {
			// Vencida: se cierra con la alternativa una sola vez y el turno sigue normal.
			$this->close_group( $thread, $group, 'expired', 'media-unclear', true );
			return null;
		}
		if ( $group['interrupted'] ) {
			// Otra pregunta del bot o otro mensaje de la clienta entre la petición y esta respuesta: el «sí» ya no es de estos adjuntos.
			return $this->close_group( $thread, $group, 'expired', 'media-unclear', true );
		}
		$decision = self::decision( $text );
		if ( null === $decision ) {
			// Su primera respuesta no es un sí ni un no claro: la petición se cierra y el turno de venta sigue sin perder el mensaje.
			$this->close_group( $thread, $group, 'expired', 'media-unclear', false );
			return null;
		}
		$fresh = $this->store->get( $id, $team );
		if ( null === $fresh || ! $fresh->accepts_bot_reply( $generation, $fresh->version ) || ! ( $this->enabled )( $fresh ) ) {
			return 'discarded';
		}
		if ( ! $decision ) {
			// Sin permiso: nada se descarga ni se envía; queda la alternativa de escribirlo o pedir una asesora.
			return $this->close_group( $fresh, $group, 'declined', 'media-declined', true );
		}
		$sources = array();
		foreach ( $group['events'] as $item ) {
			$source = ( $this->source )( $item['event'] );
			if ( null === $source ) {
				$this->close_group( $fresh, array( 'events' => array( $item ) ), 'invalid', 'media-unclear', false );
				continue;
			}
			$sources[] = array( 'item' => $item, 'source' => $source );
		}
		// Se concede una sola vez: si otra entrega del mismo sí ya cerró el grupo, no queda nada que conceder.
		$granted = $this->work->run(
			function () use ( $id, $team, $sources ): ?Conversation {
				$current = $this->store->get( $id, $team );
				if ( null === $current ) {
					return null;
				}
				$open = array();
				foreach ( $this->groups( $current ) as $candidate ) {
					foreach ( $candidate['events'] as $item ) {
						$open[ $item['event'] ] = true;
					}
				}
				$any = false;
				foreach ( $sources as $entry ) {
					if ( isset( $open[ $entry['item']['event'] ] ) ) {
						$any     = true;
						$current = $this->append_system( $current, 'Adjunto de ' . ( 'voice' === $entry['item']['kind'] ? 'nota de voz' : 'foto' ) . ': ' . self::LABELS['granted'] . ' ' . self::mark( $entry['item']['kind'], 'granted', $entry['item']['event'] ) );
					}
				}
				return $any ? $current : null;
			}
		);
		if ( null === $granted ) {
			return 'discarded';
		}
		$result = 'discarded';
		foreach ( $sources as $entry ) {
			$current = $this->store->get( $id, $team ) ?? $granted;
			$result  = $this->analyze( $current, 'voice' === $entry['item']['kind'] ? MediaKind::Voice : MediaKind::Image, $entry['item']['kind'], $entry['item']['event'], $entry['source']['channel'], $entry['source']['ref'], $entry['source']['seconds'], $generation );
		}
		return $result;
	}

	/**
	 * Interpreta un sí o un no. Cualquier otra cosa no es una respuesta al permiso.
	 *
	 * @param string $text Texto de la clienta.
	 */
	public static function decision( #[\SensitiveParameter] string $text ): ?bool {
		$plain = strtr(
			trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower( $text ) ) ) ),
			array(
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
			)
		);
		$words = count( preg_split( '/\s+/u', $plain ) ?: array() );
		if ( '' === $plain || mb_strlen( $plain ) > 80 || $words > 8 ) {
			return null;
		}
		if ( 1 === preg_match( '/^(?:no|nop|nel|mejor no|prefiero no|no gracias|no quiero|no deseo|no autorizo|no te doy|no doy)\b/u', $plain ) ) {
			return false;
		}
		// Un sí solo vale si es claro (mismo criterio estricto que IA30): «sí te lo cuento» o «si me dices el precio» siguen su turno normal.
		if ( 1 === preg_match( self::AGREE, $plain ) ) {
			return true;
		}
		return null;
	}

	/**
	 * Pide permiso con la plantilla aprobada y deja la marca que lo espera.
	 *
	 * Si ya hay una petición sin respuesta de la clienta, el adjunto nuevo se suma a ella y la pregunta lleva la cuenta;
	 * si la clienta ya contestó (el turno de su respuesta aún no corre), abre su propia petición.
	 *
	 * @param Conversation $thread Hilo leído.
	 * @param string       $name `voice` o `image`.
	 * @param string       $event Evento del adjunto.
	 * @param int          $generation Generación al encolar.
	 */
	private function ask( Conversation $thread, string $name, string $event, int $generation ): string {
		$expires = $this->clock->now()->getTimestamp() + self::TTL;
		$result  = $this->work->run(
			function () use ( $thread, $name, $event, $generation, $expires ): string {
				$current = $this->store->get( $thread->id, $thread->team_id );
				if ( null === $current || ! $current->accepts_bot_reply( $generation, $current->version ) || ! ( $this->enabled )( $current ) || $this->has_mark( $current, $event ) ) {
					return 'discarded';
				}
				$events = array();
				foreach ( $this->groups( $current ) as $group ) {
					if ( $group['sealed'] ) {
						continue;
					}
					if ( $group['expires'] < $this->clock->now()->getTimestamp() ) {
						// Vencida sin respuesta: se cierra con la alternativa una sola vez y este adjunto abre una petición nueva.
						$current = $this->close_in_transaction( $current, $group, 'expired', 'media-unclear', true );
						continue;
					}
					$events = $group['events'];
				}
				$events[] = array( 'kind' => $name, 'event' => $event );
				$text     = $this->compose( 'media-consent', array( 'what' => $this->describe( $events ) ) );
				if ( null === $text ) {
					return 'plain';
				}
				$current = $this->wake( $current );
				$current = $this->append_system( $current, 'Adjunto de ' . ( 'voice' === $name ? 'nota de voz' : 'foto' ) . ': ' . self::LABELS['consent'] . ' ' . self::mark( $name, 'consent', $event, $expires ) );
				$current = $this->store->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $current->version );
				( $this->enqueue )( $current );
				return count( $events ) > 1 ? 'consent_group' : 'consent';
			}
		);
		if ( 'plain' === $result ) {
			return $this->plain->handle( $thread->id, $thread->team_id, $generation, $thread->version, 'voice' === $name ? MediaKind::Voice : MediaKind::Image, $event );
		}
		return $result;
	}

	/**
	 * Analiza el adjunto con permiso: voz por `HandleMedia`, foto por el proveedor de visión.
	 *
	 * @param Conversation $thread Hilo con el permiso ya registrado.
	 * @param MediaKind    $kind Clase.
	 * @param string       $name `voice` o `image`.
	 * @param string       $event Evento.
	 * @param string       $channel Canal.
	 * @param string       $ref Referencia del medio.
	 * @param float|null   $seconds Duración declarada.
	 * @param int          $generation Generación al encolar.
	 */
	private function analyze( Conversation $thread, MediaKind $kind, string $name, string $event, string $channel, #[\SensitiveParameter] string $ref, ?float $seconds, int $generation ): string {
		if ( 'voice' === $name ) {
			if ( null === $this->voice ) {
				return $this->alternative( $thread, 'voice', 'unclear', $event, 'media-unclear' );
			}
			$current = $this->store->get( $thread->id, $thread->team_id ) ?? $thread;
			$this->mark_only( $current, 'voice', 'claim', $event );
			$current = $this->store->get( $thread->id, $thread->team_id ) ?? $current;
			return $this->voice->handle( $current->id, $current->team_id, $generation, $current->version, $kind, $event, $channel, $ref, $seconds );
		}
		return $this->review_image( $thread, $event, $channel, $ref, $generation );
	}

	/**
	 * Descarga, valida y analiza una imagen, y propone lo leído para que la clienta lo confirme.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $event Evento.
	 * @param string       $channel Canal.
	 * @param string       $ref Referencia del medio.
	 * @param int          $generation Generación al encolar.
	 */
	private function review_image( Conversation $thread, string $event, string $channel, #[\SensitiveParameter] string $ref, int $generation ): string {
		if ( null === $this->images || null === $this->analyzer || null === $this->usage || null === $this->budget || ! $this->budget->enabled() ) {
			return $this->alternative( $thread, 'image', 'unclear', $event, 'media-unclear' );
		}
		// Reclama el adjunto: una segunda entrega no vuelve a descargar ni a pagar.
		$claimed = $this->work->run(
			function () use ( $thread, $event, $generation ): ?Conversation {
				$current = $this->store->get( $thread->id, $thread->team_id );
				if ( null === $current || ! $current->accepts_bot_reply( $generation, $current->version ) || ! ( $this->enabled )( $current ) || $this->has_state( $current, $event, 'claim' ) ) {
					return null;
				}
				return $this->append_system( $this->wake( $current ), 'Adjunto de foto: ' . self::LABELS['claim'] . ' ' . self::mark( 'image', 'claim', $event ) );
			}
		);
		if ( null === $claimed ) {
			return 'discarded';
		}
		if ( ! ( $this->admit )( $channel, $claimed->id, 'media:' . $event ) ) {
			return $this->alternative( $claimed, 'image', 'limit', $event, 'media-unclear' );
		}
		$id = 'media:' . $event;
		try {
			$reserved = $this->usage->reserve( $claimed->id, $id, $this->budget->period( $this->clock->now() ), $this->budget->reservation, $this->budget->daily, $this->budget->thread, $this->budget->failures );
		} catch ( Throwable $error ) {
			$reserved = false;
		}
		if ( ! $reserved ) {
			return $this->alternative( $claimed, 'image', 'limit', $event, 'media-unclear' );
		}
		$start = hrtime( true );
		try {
			$clip = $this->images->fetch_image( $channel, $ref );
			if ( $clip instanceof ImageClip && ( ! ImageClip::is_allowed( $clip->mime ) || $clip->size < 1 || $clip->size > $this->max_image_bytes || ImageClip::sniff( $clip->bytes ) !== $clip->mime ) ) {
				$clip = TranscriptionFailure::BadFormat;
			}
		} catch ( Throwable $error ) {
			$clip = TranscriptionFailure::FetchFailed;
		}
		if ( $clip instanceof TranscriptionFailure ) {
			// No hubo llamada al proveedor: el costo es cero.
			$this->settle( $claimed->id, $id, 0, $start, false );
			return $this->alternative( $claimed, 'image', 'invalid', $event, 'media-unclear' );
		}
		try {
			$result = $this->analyzer?->analyze( $clip );
		} catch ( Throwable $error ) {
			// No conservar la excepción: puede contener la clave o la imagen.
			$result = null;
		}
		unset( $clip );
		if ( ! is_array( $result ) ) {
			$failure = $result instanceof TranscriptionFailure ? $result : TranscriptionFailure::ProviderError;
			// Un rechazo inequívoco no factura; una demora o un error tras enviar la imagen conserva la reserva completa.
			$clear = in_array( $failure, array( TranscriptionFailure::Unauthorized, TranscriptionFailure::TooLarge, TranscriptionFailure::RateLimited, TranscriptionFailure::BadFormat ), true );
			$this->settle( $claimed->id, $id, $clear ? 0 : null, $start, ! $clear );
			return $this->alternative( $claimed, 'image', 'unclear', $event, 'media-unclear' );
		}
		$cost = isset( $result['cost'] ) && is_int( $result['cost'] ) && $result['cost'] >= 0 ? min( $result['cost'], $this->budget->reservation ) : null;
		$this->settle( $claimed->id, $id, $cost, $start, false );
		if ( true === ( $result['health_risk'] ?? false ) ) {
			// Una foto de piel con un signo de riesgo va a una persona: nada de lo leído se repite ni se interpreta.
			return $this->handoff( $claimed, $event, 'media-health' );
		}
		return $this->propose( $claimed, $event, $result );
	}

	/**
	 * Convierte la lectura del proveedor en una pregunta de confirmación, o en la alternativa.
	 *
	 * @param Conversation       $thread Hilo con el adjunto reclamado.
	 * @param string             $event Evento.
	 * @param array<string,mixed> $result Lectura del proveedor.
	 */
	private function propose( Conversation $thread, string $event, array $result ): string {
		$unlisted = false;
		$links = array();
		$reading = ReviewScreenshot::interpret( $result, function ( string $candidate ) use ( &$unlisted, &$links ): ?string {
			$match = ( $this->ground )( $candidate );
			if ( $match instanceof \BSC\Chat\Domain\Sales\ProductOffer ) {
				$links[ $match->label ] = $match->url;
				return $match->label;
			}
			if ( null === $match ) {
				$unlisted = true;
			}
			return $match;
		} );
		if ( 'payment' === $reading['kind'] ) {
			return $this->handoff( $thread, $event, 'media-unclear', true );
		}
		$labels = $reading['alternatives'];
		$text = null;
		if ( 1 === count( $labels ) ) {
			$text = $this->compose( 'media-confirm', array( 'item' => $labels[0] ), $labels );
		} elseif ( 2 === count( $labels ) ) {
			$text = $this->compose( 'media-choose', array( 'first' => $labels[0], 'second' => $labels[1] ), $labels );
		}
		if ( null === $text ) {
			if ( ! $labels && $unlisted && empty( $result['text'] ) && ( $result['confidence'] ?? 0 ) >= 0.85 ) {
				return $this->alternative( $thread, 'image', 'unclear', $event, 'media-unclear', true );
			}
			return $this->alternative( $thread, 'image', 'unclear', $event, 'media-unclear' );
		}
		// Solo después de validar la plantilla y las etiquetas. Nunca se reenvían enlaces leídos de la foto.
		foreach ( $labels as $label ) {
			if ( isset( $links[ $label ] ) && mb_strlen( $text . "\n" . $links[ $label ] ) <= 1000 ) {
				$text .= "\n" . $links[ $label ];
			}
		}
		$shown = 1 === count( $labels ) ? 'confirm' : ( 2 === count( $labels ) ? 'choose' : 'confirm' );
		return $this->work->run(
			function () use ( $thread, $event, $text, $shown ): string {
				$current = $this->store->get( $thread->id, $thread->team_id );
				if ( null === $current || ! $current->accepts_bot_reply( $current->generation, $current->version ) || ! ( $this->enabled )( $current ) ) {
					return 'discarded';
				}
				$current = $this->append_system( $current, 'Adjunto de foto: ' . self::LABELS['reviewed'] . ' ' . self::mark( 'image', 'reviewed', $event ) );
				$current = $this->store->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $current->version );
				( $this->enqueue )( $current );
				return $shown;
			}
		);
	}

	/**
	 * Cierra el adjunto con la alternativa: escribirlo o pasar con una asesora. No contacta a ningún proveedor.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $name `voice` o `image`.
	 * @param string       $state Estado que se deja anotado.
	 * @param string       $event Evento.
	 * @param string       $template Plantilla de la alternativa.
	 */
	private function alternative( Conversation $thread, string $name, string $state, string $event, string $template, bool $unlisted = false ): string {
		$text = $this->compose( $template );
		if ( $unlisted && null !== $text ) {
			$text = StoreReplies::PHOTO_UNKNOWN;
		}
		return $this->work->run(
			function () use ( $thread, $name, $state, $event, $text, $template ): string {
				$current = $this->store->get( $thread->id, $thread->team_id );
				if ( null === $current || ! ( $this->enabled )( $current ) || ! $current->accepts_bot_reply( $current->generation, $current->version ) ) {
					return 'discarded';
				}
				$current = $this->append_system( $this->wake( $current ), 'Adjunto de ' . ( 'voice' === $name ? 'nota de voz' : 'foto' ) . ': ' . ( self::LABELS[ $state ] ?? '' ) . ' ' . self::mark( $name, $state, $event ) );
				if ( null === $text ) {
					// Sin texto aprobado el hilo igual pasa a una persona, sin inventar respuesta.
					$next = $current->request_human( 'media_' . ( 'voice' === $name ? 'voice' : 'image' ), $this->clock->now() );
					$this->store->save( $next, $current->version );
					( $this->notify )( $next );
					return 'handoff';
				}
				$current = $this->store->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $current->version );
				( $this->enqueue )( $current );
				return 'declined' === $state ? 'declined' : $state;
			}
		);
	}

	/**
	 * Pasa el hilo a una persona con un texto aprobado y sin interpretar lo recibido.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $event Evento.
	 * @param string       $template Plantilla.
	 */
	private function handoff( Conversation $thread, string $event, string $template, bool $payment = false ): string {
		$text = $this->compose( $template );
		if ( $payment && null !== $text ) {
			$text = StoreReplies::RECEIPT;
		}
		return $this->work->run(
			function () use ( $thread, $event, $text, $payment ): string {
				$current = $this->store->get( $thread->id, $thread->team_id );
				if ( null === $current || ! ( $this->enabled )( $current ) || ! $current->accepts_bot_reply( $current->generation, $current->version ) ) {
					return 'discarded';
				}
				$state = $payment ? 'unclear' : 'health';
				$label = $payment ? 'comprobante pendiente de revisión del pedido' : self::LABELS['health'];
				$current = $this->append_system( $current, 'Adjunto de foto: ' . $label . ' ' . self::mark( 'image', $state, $event ) );
				if ( null !== $text ) {
					$current = $this->store->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $current->version );
				}
				$next = $current->request_human( $payment ? 'media_payment' : 'media_health', $this->clock->now() );
				$this->store->save( $next, $current->version );
				if ( null !== $text ) {
					( $this->enqueue )( $next );
				}
				( $this->notify )( $next );
				return $state;
			}
		);
	}

	/**
	 * Anota un estado sin escribirle a la clienta.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $name `voice` o `image`.
	 * @param string       $state Estado.
	 * @param string       $event Evento.
	 */
	private function mark_only( Conversation $thread, string $name, string $state, string $event ): void {
		$this->save_marks( $thread, array( self::mark( $name, $state, $event ) ), array( 'Adjunto de ' . ( 'voice' === $name ? 'nota de voz' : 'foto' ) . ': ' . ( self::LABELS[ $state ] ?? '' ) ) );
	}

	/**
	 * Guarda marcas internas en el hilo.
	 *
	 * @param Conversation $thread Hilo.
	 * @param list<string> $marks Marcas.
	 * @param list<string> $labels Texto visible para la asesora.
	 */
	private function save_marks( Conversation $thread, array $marks, array $labels ): ?Conversation {
		return $this->work->run(
			function () use ( $thread, $marks, $labels ): ?Conversation {
				$current = $this->store->get( $thread->id, $thread->team_id );
				if ( null === $current ) {
					return null;
				}
				foreach ( $marks as $i => $mark ) {
					$current = $this->append_system( $current, ( $labels[ $i ] ?? 'Adjunto' ) . ' ' . $mark );
				}
				return $current;
			}
		);
	}

	/**
	 * Agrega un mensaje interno y devuelve el hilo con la revisión nueva.
	 *
	 * @param Conversation $current Hilo vigente dentro de una transacción.
	 * @param string       $body Texto interno.
	 */
	private function append_system( Conversation $current, string $body ): Conversation {
		return $this->store->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'system', 'event', $body, Delivery::Internal ), $current->version );
	}

	/**
	 * Registra la entrada legítima de un hilo devuelto al asistente, como hace el texto.
	 *
	 * @param Conversation $thread Hilo dentro de una transacción.
	 */
	private function wake( Conversation $thread ): Conversation {
		$next = $thread->receive_event();
		if ( $next !== $thread ) {
			$this->store->save( $next, $thread->version );
			return $this->store->get( $thread->id, $thread->team_id ) ?? $next;
		}
		return $thread;
	}

	/**
	 * Compone un texto aprobado y lo revisa. Un texto que no pasa la guardia no se envía.
	 *
	 * @param string               $key Plantilla.
	 * @param array<string,string> $variables Variables públicas.
	 * @param list<string>|null    $grounded Nombres del catálogo que el texto puede mencionar. Nulo si no hay texto del proveedor que revisar; vacío si lo hay y no es un nombre del catálogo.
	 */
	private function compose( string $key, array $variables = array(), ?array $grounded = null ): ?string {
		try {
			$text = ( $this->reply )( $key, $variables );
		} catch ( Throwable $error ) {
			return null;
		}
		if ( '' === trim( $text ) || strlen( $text ) > 7900 || 1 !== preg_match( '/^.{1,1988}$/usD', $text ) || 1 === preg_match( '/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $text ) ) {
			return null;
		}
		if ( null !== $grounded ) {
			// Lo que viene del proveedor pasa por la guardia de contenido antes de mostrarse.
			try {
				if ( ! ( $this->guard )( $text, $grounded ) ) {
					return null;
				}
			} catch ( Throwable $error ) {
				return null;
			}
		}
		return $text;
	}

	/**
	 * Marca visible del estado de un adjunto.
	 *
	 * @param string   $name `voice` o `image`.
	 * @param string   $state Estado.
	 * @param string   $event Evento.
	 * @param int|null $expires Vencimiento, en segundos Unix, de un permiso pendiente.
	 */
	public static function mark( string $name, string $state, string $event, ?int $expires = null ): string {
		return '[media:' . $name . ':' . $state . ':' . $event . ( null === $expires ? '' : ':' . $expires ) . ']';
	}

	/**
	 * Tipo de análisis que corresponde a la clase de contenido.
	 *
	 * @param MediaKind $kind Clase.
	 */
	private function name( MediaKind $kind ): ?string {
		return match ( $kind ) { // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Falso positivo en enums.
			MediaKind::Voice => 'voice',
			MediaKind::Image => 'image',
			default => null,
		};
	}

	/**
	 * Indica si el proveedor del tipo está encendido. Un interruptor roto equivale a apagado.
	 *
	 * @param string $name `voice` o `image`.
	 */
	private function provider_on( string $name ): bool {
		try {
			return (bool) ( $this->available )( $name );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Valida lo que declara el canal antes de pedir permiso o contactar a nadie: referencia, duración, tamaño y tipo.
	 *
	 * @param string      $name `voice` o `image`.
	 * @param string      $channel Canal.
	 * @param string|null $ref Referencia.
	 * @param float|null  $seconds Duración declarada.
	 * @param int|null    $size Tamaño declarado.
	 * @param string|null $mime Tipo declarado.
	 */
	private function declared_ok( string $name, string $channel, #[\SensitiveParameter] ?string $ref, ?float $seconds, ?int $size, ?string $mime ): bool {
		if ( null === $ref || '' === $ref || ( 'whatsapp' === $channel && 1 !== preg_match( '/^[0-9]{1,40}$/D', $ref ) ) ) {
			return false;
		}
		if ( 'image' === $name ) {
			return 'whatsapp' === $channel
				&& ( null === $size || ( $size > 0 && $size <= $this->max_image_bytes ) )
				&& ( null === $mime || ImageClip::is_allowed( $mime ) );
		}
		return null === $seconds || ( is_finite( $seconds ) && $seconds > 0 && $seconds <= self::MAX_VOICE_SECONDS );
	}

	/**
	 * Peticiones de permiso abiertas, en orden: cada una agrupa los adjuntos pedidos antes de que la clienta contestara.
	 *
	 * Un grupo queda sellado con la primera respuesta de la clienta; un adjunto posterior abre otro grupo. Está interrumpido
	 * si, antes de sellarse, el bot dijo algo que no era una petición de permiso, o si la clienta escribió más de una vez.
	 *
	 * @param Conversation $thread Hilo.
	 * @return list<array{events:list<array{kind:string,event:string}>,expires:int,sealed:bool,interrupted:bool}>
	 */
	private function groups( Conversation $thread ): array {
		$rows   = $this->recent( $thread );
		$closed = array();
		foreach ( $rows as $row ) {
			if ( 'system' === $row->author && 1 === preg_match( '/\[media:(?:voice|image):([a-z]+):([0-9a-f-]{36})(?::[0-9]{1,12})?\]/D', $row->body, $match ) && 'consent' !== $match[1] ) {
				$closed[ $match[2] ] = true;
			}
		}
		$groups = array();
		$index  = null;
		$owed   = 0;
		foreach ( $rows as $row ) {
			if ( 'system' === $row->author ) {
				if ( 1 !== preg_match( '/\[media:(voice|image):consent:([0-9a-f-]{36})(?::([0-9]{1,12}))?\]/D', $row->body, $match ) ) {
					continue;
				}
				if ( null === $index || $groups[ $index ]['sealed'] ) {
					$groups[]  = array(
						'events'      => array(),
						'expires'     => PHP_INT_MAX,
						'sealed'      => false,
						'interrupted' => false,
						'replies'     => 0,
					);
					$index     = count( $groups ) - 1;
					$owed      = 0;
				}
				++$owed;
				$groups[ $index ]['expires'] = min( $groups[ $index ]['expires'], (int) ( $match[3] ?? 0 ) );
				if ( ! isset( $closed[ $match[2] ] ) ) {
					$groups[ $index ]['events'][] = array( 'kind' => $match[1], 'event' => $match[2] );
				}
				continue;
			}
			if ( null === $index ) {
				continue;
			}
			if ( 'customer' === $row->author ) {
				$groups[ $index ]['sealed']  = true;
				$groups[ $index ]['replies'] = $groups[ $index ]['replies'] + 1;
			} elseif ( ! $groups[ $index ]['sealed'] ) {
				if ( $owed > 0 ) {
					--$owed;
				} else {
					$groups[ $index ]['interrupted'] = true;
				}
			}
		}
		$open = array();
		foreach ( $groups as $group ) {
			if ( array() === $group['events'] ) {
				continue;
			}
			$group['interrupted'] = $group['interrupted'] || $group['replies'] > 1;
			unset( $group['replies'] );
			$open[] = $group;
		}
		return $open;
	}

	/**
	 * Texto con la cuenta de lo que se pide revisar.
	 *
	 * @param list<array{kind:string,event:string}> $events Adjuntos del grupo.
	 */
	private function describe( array $events ): string {
		$count  = count( $events );
		$voices = count( array_filter( $events, static fn( array $item ): bool => 'voice' === $item['kind'] ) );
		if ( 1 === $count ) {
			return 1 === $voices ? 'tu nota de voz' : 'tu foto';
		}
		if ( 0 === $voices ) {
			return 'estas ' . $count . ' fotos';
		}
		return $voices === $count ? 'estas ' . $count . ' notas de voz' : 'estos ' . $count . ' adjuntos';
	}

	/**
	 * Cierra un grupo sin análisis y, si se pide, ofrece la alternativa una sola vez.
	 *
	 * @param Conversation                                                        $thread Hilo.
	 * @param array{events:list<array{kind:string,event:string}>}                 $group Grupo.
	 * @param string                                                              $state Estado de cierre.
	 * @param string                                                              $template Plantilla de la alternativa.
	 * @param bool                                                                $offer Si se envía la alternativa.
	 */
	private function close_group( Conversation $thread, array $group, string $state, string $template, bool $offer ): string {
		return $this->work->run(
			function () use ( $thread, $group, $state, $template, $offer ): string {
				$current = $this->store->get( $thread->id, $thread->team_id );
				if ( null === $current || ( $offer && ( ! ( $this->enabled )( $current ) || ! $current->accepts_bot_reply( $current->generation, $current->version ) ) ) ) {
					return 'discarded';
				}
				$this->close_in_transaction( $current, $group, $state, $template, $offer );
				return $state;
			}
		);
	}

	/**
	 * Cierra un grupo dentro de una transacción abierta.
	 *
	 * @param Conversation                                                        $current Hilo vigente.
	 * @param array{events:list<array{kind:string,event:string}>}                 $group Grupo.
	 * @param string                                                              $state Estado de cierre.
	 * @param string                                                              $template Plantilla de la alternativa.
	 * @param bool                                                                $offer Si se envía la alternativa.
	 */
	private function close_in_transaction( Conversation $current, array $group, string $state, string $template, bool $offer ): Conversation {
		foreach ( $group['events'] as $item ) {
			$current = $this->append_system( $current, 'Adjunto de ' . ( 'voice' === $item['kind'] ? 'nota de voz' : 'foto' ) . ': ' . ( self::LABELS[ $state ] ?? '' ) . ' ' . self::mark( $item['kind'], $state, $item['event'] ) );
		}
		if ( ! $offer ) {
			return $current;
		}
		$text = $this->compose( $template );
		if ( null === $text ) {
			// Sin texto aprobado el hilo igual pasa a una persona, sin inventar respuesta.
			$kind = array() !== $group['events'] && 'voice' === $group['events'][0]['kind'] ? 'voice' : 'image';
			$next = $current->request_human( 'media_' . $kind, $this->clock->now() );
			$this->store->save( $next, $current->version );
			( $this->notify )( $next );
			return $next;
		}
		$current = $this->store->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $current->version );
		( $this->enqueue )( $current );
		return $current;
	}

	/**
	 * Indica si el evento ya tiene alguna marca.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $event Evento.
	 */
	private function has_mark( Conversation $thread, string $event ): bool {
		foreach ( $this->recent( $thread ) as $row ) {
			if ( 'system' === $row->author && str_contains( $row->body, ':' . $event ) && str_contains( $row->body, '[media:' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Indica si el evento tiene una marca de un estado concreto.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $event Evento.
	 * @param string       $state Estado.
	 */
	private function has_state( Conversation $thread, string $event, string $state ): bool {
		foreach ( $this->recent( $thread ) as $row ) {
			if ( 'system' === $row->author && 1 === preg_match( '/\[media:(?:voice|image):' . preg_quote( $state, '/' ) . ':' . preg_quote( $event, '/' ) . '(?::[0-9]+)?\]/D', $row->body ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Mensajes recientes del hilo.
	 *
	 * @param Conversation $thread Hilo.
	 * @return list<Message>
	 */
	private function recent( Conversation $thread ): array {
		return array_values( $this->store->messages( $thread->id, $thread->team_id, max( 0, $thread->sequence_no - self::LOOKBACK ) ) );
	}

	/**
	 * Concilia el gasto sin dejar que un fallo del libro cambie el resultado.
	 *
	 * @param string   $thread Hilo.
	 * @param string   $id Intento reservado.
	 * @param int|null $cost Costo comprobado o nulo si es incierto.
	 * @param int      $start Inicio en nanosegundos.
	 * @param bool     $failed Fallo incierto.
	 */
	private function settle( string $thread, string $id, ?int $cost, int $start, bool $failed ): void {
		try {
			$this->usage?->settle( $thread, $id, $cost, null, null, (int) ceil( ( hrtime( true ) - $start ) / 1000000 ), $this->model, $this->version, $failed );
		} catch ( Throwable $error ) {
			// La reserva permanece consumida.
			unset( $error );
		}
	}
}
