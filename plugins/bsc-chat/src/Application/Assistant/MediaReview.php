<?php
/**
 * Revisión de fotos y notas de voz con permiso de la clienta y una alternativa siempre disponible (IA31).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Assistant\StoreReplies;

use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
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

	/** Segundos tras el permiso durante los que una asesora puede ver la imagen. */
	public const VIEW_TTL = 86400;

	/** Retirada expresa del permiso, sobre el texto normalizado. Ante la duda gana la privacidad. */
	private const REVOKE = '/\\b(?:retiro|revoco|quito|cancelo) (?:el |mi |la )?(?:permiso|autorizacion|consentimiento)\\b|\\b(?:borra|borren|borrar|elimina|eliminen|eliminar) (?:mi |la |las |mis |el |los )?(?:foto|fotos|imagen|imagenes|captura|capturas|audio|audios|nota de voz|notas de voz)\\b|\\bya no (?:te |los |las )?(?:autorizo|doy permiso)\\b/u';

	/** Retirada cuyo objeto es un adjunto concreto («borra mi foto», «retiro el permiso de la nota de voz»). */
	private const NARROW = '/\\b(?:(?:retiro|revoco|revoca|retira|retirar|quito|cancelo|anulo) (?:el |mi |la )?(?:permiso|autorizacion|consentimiento) (?:de |para |sobre )(?:usar |ver |revisar )?(?:el |la |las |los |mi |mis |esa |esta )?|(?:borra|borren|borrar|elimina|eliminen|eliminar) (?:mi |la |las |mis |el |los )?)(?:foto|fotos|imagen|imagenes|captura|capturas|audio|audios|nota de voz|notas de voz)\\b/u';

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
		'revoked'  => 'la clienta retiró el permiso: ya no se puede ver ni volver a leer',
		'purged'   => 'la vista venció: se borró la referencia del archivo',
		'noticed'  => 'llegó por Instagram y no se lee aquí. Ábrela en Instagram',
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
	 * Borra la referencia y los metadatos guardados de un adjunto. Nulo si el almacén no lo permite.
	 *
	 * @var (Closure(string):void)|null
	 */
	private ?Closure $purge;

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
	 * @param list<string>                          $image_channels Canales cuyas imágenes se pueden leer.
	 * @param callable(string):void|null            $purge Borra la referencia guardada de un adjunto.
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
		private readonly int $max_image_bytes = 4194304,
		private readonly array $image_channels = array( 'whatsapp' ),
		?callable $purge = null
	) {
		$this->purge     = null === $purge ? null : Closure::fromCallable( $purge );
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
			if ( 'image' === $name ) {
				$version = $this->announce( $id, $team, $event, $channel, $version );
			}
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
		if ( ! $this->open( $thread, $generation ) || ! ( $this->enabled )( $thread ) ) {
			// Alguien tomó el hilo entre el ingreso y este trabajo: la foto no se lee, pero queda a la vista.
			if ( 'image' === $name ) {
				$this->announce( $id, $team, $event, $channel, $thread->version );
			}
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
		$kinds    = self::withdrawn_kinds( $text );
		$revoking = array() !== $kinds;
		// El ingreso suele retirar antes que este turno: la confirmación queda debida hasta que alguien le escriba.
		if ( $revoking && ( $this->revoke( $id, $team, $kinds ) > 0 || $this->unconfirmed( $id, $team ) ) ) {
			return $this->acknowledge_revocation( $id, $team );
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
		$decision = $revoking ? false : self::decision( $text );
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
						$current = $this->append_system( $current, 'Adjunto de ' . ( 'voice' === $entry['item']['kind'] ? 'nota de voz' : 'foto' ) . ': ' . self::LABELS['granted'] . ' ' . self::mark( $entry['item']['kind'], 'granted', $entry['item']['event'], $this->clock->now()->getTimestamp() + self::VIEW_TTL ) );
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
	 * Recibe una foto subida desde un canal sin referencia remota (chat web) y la lleva a la misma revisión.
	 *
	 * La imagen solo vive en memoria: no se guarda, así que no hay vista posterior para la asesora. El permiso se marca en la
	 * subida; sin él no se escribe nada ni se llama al proveedor. Repetir el mismo evento no repite la lectura ni el gasto.
	 * Un reintento que solo alcanzó a anotar el permiso continúa la revisión.
	 *
	 * @param string    $id Hilo verificado de la sesión que sube.
	 * @param int       $team Equipo verificado.
	 * @param string    $event UUID derivado por el servidor (nunca el que elige el cliente).
	 * @param ImageClip $clip Bytes en memoria.
	 * @param bool      $consent Permiso expreso de esta subida.
	 * @param string    $channel Canal.
	 * @return string `declined`, `duplicate` (ya recibida), `discarded` (el bot no puede atender), `revoked` (retiró el permiso),
	 *                `invalid`, `limit`, `unclear`, `health`, `confirm` o `choose`.
	 */
	public function review_upload( string $id, int $team, string $event, ImageClip $clip, bool $consent, string $channel = 'web' ): string {
		if ( ! $consent ) {
			return 'declined';
		}
		$thread = $this->store->get( $id, $team );
		if ( null === $thread || ! in_array( $channel, $this->image_channels, true ) ) {
			return 'discarded';
		}
		// Solo el permiso anotado no cuenta como recibida: el proceso se cortó antes de reclamarla.
		$granted = $this->has_state( $thread, $event, 'granted' );
		if ( $this->has_state( $thread, $event, 'revoked' ) ) {
			return 'revoked';
		}
		foreach ( array( 'claim', 'invalid', 'limit', 'unclear', 'health', 'reviewed' ) as $state ) {
			if ( $this->has_state( $thread, $event, $state ) ) {
				return 'duplicate';
			}
		}
		if ( ! $this->open( $thread, $thread->generation ) || ! ( $this->enabled )( $thread ) ) {
			return 'discarded';
		}
		if ( $clip->size < 1 || $clip->size > $this->max_image_bytes || ! ImageClip::is_allowed( $clip->mime ) || ImageClip::sniff( $clip->bytes ) !== $clip->mime ) {
			return $this->alternative( $thread, 'image', 'invalid', $event, 'media-unclear' );
		}
		if ( ! $granted ) {
			$this->save_marks( $thread, array( self::mark( 'image', 'granted', $event ) ), array( 'Adjunto de foto: ' . self::LABELS['granted'] ) );
			$thread = $this->store->get( $id, $team );
		}
		if ( null === $thread ) {
			return 'discarded';
		}
		$result  = $this->review_image( $thread, $event, $channel, $thread->generation, static fn(): ImageClip => $clip );
		$current = 'discarded' === $result ? $this->store->get( $id, $team ) : null;
		// Dos envíos a la vez: el que no logra reclamar la foto sabe que ya la tiene el otro.
		return null !== $current && $this->open( $current, $current->generation ) && $this->has_state( $current, $event, 'claim' ) ? 'duplicate' : $result;
	}

	/**
	 * Entrega la imagen a una asesora ya autorizada sobre el hilo. Se vuelve a pedir al canal: BSC no la guarda.
	 *
	 * Requiere un permiso vigente anotado en este hilo. Una retirada o el vencimiento bloquean la vista y borran la referencia.
	 * No llama al modelo, no escribe al canal y no toca pedidos.
	 *
	 * @param string $id Hilo cuya lectura ya autorizó la ruta.
	 * @param int    $team Equipo.
	 * @param string $event Evento del adjunto.
	 * @return array{state:string,mime?:string,data?:string,expires_at?:int} `state`: `ready`, `revoked`, `expired` o `unavailable`.
	 */
	public function view( string $id, int $team, string $event ): array {
		$thread = $this->store->get( $id, $team );
		if ( null === $thread ) {
			return array( 'state' => 'unavailable' );
		}
		$expires  = null;
		$closed   = null;
		$withdrew = array();
		$pattern  = '/\[media:image:(granted|revoked|purged):' . preg_quote( $event, '/' ) . '(?::([0-9]{1,12}))?\]/D';
		foreach ( $this->recent( $thread ) as $row ) {
			if ( 'system' === $row->author && 1 === preg_match( $pattern, $row->body, $match ) ) {
				if ( 'granted' === $match[1] ) {
					$expires = (int) ( $match[2] ?? 0 );
				} else {
					$closed = 'revoked' === $match[1] ? 'revoked' : 'expired';
				}
			} elseif ( null !== $expires && 'customer' === $row->author ) {
				// Segunda barrera: si el ingreso no alcanzó a retirar, la vista aplica el mismo criterio.
				$kinds    = self::withdrawn_kinds( $row->body );
				$withdrew = in_array( 'image', $kinds, true ) ? $kinds : $withdrew;
			}
		}
		if ( null !== $closed ) {
			$this->forget( $event );
			return array( 'state' => $closed );
		}
		if ( null === $expires ) {
			return array( 'state' => 'unavailable' );
		}
		if ( array() !== $withdrew ) {
			$this->revoke( $id, $team, $withdrew );
			return array( 'state' => 'revoked' );
		}
		if ( 0 === $expires ) {
			// Subida sin archivo guardado (chat web) o permiso anterior a la vista: no hay nada que mostrar.
			return array( 'state' => 'unavailable' );
		}
		if ( $expires <= $this->clock->now()->getTimestamp() ) {
			$this->save_marks( $thread, array( self::mark( 'image', 'purged', $event ) ), array( 'Adjunto de foto: ' . self::LABELS['purged'] ) );
			$this->forget( $event );
			return array( 'state' => 'expired' );
		}
		$source = ( $this->source )( $event );
		if ( null === $source || null === $this->images || ! in_array( $source['channel'], $this->image_channels, true ) ) {
			return array( 'state' => 'unavailable' );
		}
		try {
			$clip = $this->images->fetch_image( $source['channel'], $source['ref'] );
		} catch ( Throwable $error ) {
			return array( 'state' => 'unavailable' );
		}
		if ( ! $clip instanceof ImageClip || $clip->size < 1 || $clip->size > $this->max_image_bytes || ! ImageClip::is_allowed( $clip->mime ) || ImageClip::sniff( $clip->bytes ) !== $clip->mime ) {
			return array( 'state' => 'unavailable' );
		}
		return array(
			'state'      => 'ready',
			'mime'       => $clip->mime,
			'data'       => base64_encode( $clip->bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Transporte de la imagen.
			'expires_at' => $expires,
		);
	}

	/**
	 * Retira los permisos del hilo: anota cada adjunto, pedido o concedido, y borra su referencia guardada.
	 *
	 * Mira los últimos mensajes (`LOOKBACK`). Puede unirse a la transacción del ingreso; cambia la versión del hilo.
	 *
	 * @param string       $id Hilo.
	 * @param int          $team Equipo.
	 * @param list<string> $kinds Clases que se retiran: `image`, `voice` o ambas.
	 * @return int Adjuntos retirados ahora.
	 */
	public function revoke( string $id, int $team, array $kinds = array( 'voice', 'image' ) ): int {
		$events = $this->work->run_or_join(
			function () use ( $id, $team, $kinds ): array {
				$current = $this->store->get( $id, $team );
				if ( null === $current ) {
					return array();
				}
				$open = array();
				foreach ( $this->recent( $current ) as $row ) {
					if ( 'system' !== $row->author || 1 !== preg_match( '/\[media:(voice|image):(consent|granted|revoked|purged):([0-9a-f-]{36})(?::[0-9]{1,12})?\]/D', $row->body, $match ) || ! in_array( $match[1], $kinds, true ) ) {
						continue;
					}
					if ( 'consent' === $match[2] || 'granted' === $match[2] ) {
						$open[ $match[3] ] = $match[1];
					} else {
						unset( $open[ $match[3] ] );
					}
				}
				foreach ( $open as $event => $name ) {
					$current = $this->append_system( $current, 'Adjunto de ' . ( 'voice' === $name ? 'nota de voz' : 'foto' ) . ': ' . self::LABELS['revoked'] . ' ' . self::mark( $name, 'revoked', (string) $event ) );
				}
				return array_map( 'strval', array_keys( $open ) );
			}
		);
		foreach ( $events as $event ) {
			$this->forget( $event );
		}
		return count( $events );
	}

	/**
	 * Indica si el texto retira el permiso sobre un adjunto.
	 *
	 * @param string $text Texto de la clienta.
	 */
	public static function revokes( #[\SensitiveParameter] string $text ): bool {
		return mb_strlen( $text ) <= 300 && 1 === preg_match( self::REVOKE, self::plain_text( $text ) );
	}

	/**
	 * Qué adjuntos retira el texto. Cuenta la lista de esta revisión y también la solicitud de privacidad de la política.
	 *
	 * Solo se acota a foto o voz cuando la retirada nombra ese adjunto y no queda otra sobre datos o permisos en general.
	 *
	 * @param string    $text Texto de la clienta.
	 * @param bool|null $privacy Lo que ya decidió la política. Nulo para decidirlo aquí.
	 * @return list<string> Vacío si no retira nada.
	 */
	public static function withdrawn_kinds( #[\SensitiveParameter] string $text, ?bool $privacy = null ): array {
		$privacy ??= true === ( ( new AssistantPolicy() )->opt_out_scope( $text )['privacy'] ?? false );
		if ( ! $privacy && ! self::revokes( $text ) ) {
			return array();
		}
		$plain = self::plain_text( $text );
		$rest  = (string) preg_replace( self::NARROW, ' ', $plain, -1, $narrowed );
		if ( $narrowed < 1 || 1 === preg_match( '/\b(?:datos|informacion|permisos?|autorizacion|autorizaciones|consentimiento|autorizo)\b/u', $rest ) ) {
			return array( 'voice', 'image' );
		}
		$kinds = array();
		if ( 1 === preg_match( '/\b(?:audio|audios|nota de voz|notas de voz)\b/u', $plain ) ) {
			$kinds[] = 'voice';
		}
		if ( 1 === preg_match( '/\b(?:foto|fotos|imagen|imagenes|captura|capturas)\b/u', $plain ) ) {
			$kinds[] = 'image';
		}
		return $kinds;
	}

	/**
	 * VT12: indica si un adjunto se encola para revisión. Una foto de Instagram con asesora, en espera o resuelto no pide
	 * permiso: no se encola y el ingreso la anota en el hilo.
	 *
	 * @param string       $channel Canal del adjunto.
	 * @param Conversation $thread Hilo al recibirlo.
	 */
	public static function queues( string $channel, Conversation $thread ): bool {
		return 'instagram' !== $channel || ConversationState::Bot === $thread->state;
	}

	/**
	 * Gancho del ingreso (`ProcessEvent`): retira en cuanto el mensaje queda guardado, en cualquier estado del hilo.
	 *
	 * La revisión solo se construye si el texto retira algo. Un fallo no se traga: el ingreso entero se reintenta.
	 *
	 * @param Closure $review `fn(): MediaReview`.
	 * @return Closure `fn(Conversation $thread, string $text, bool $privacy): void`.
	 */
	public static function intake( Closure $review ): Closure {
		return static function ( Conversation $thread, #[\SensitiveParameter] string $text, bool $privacy ) use ( $review ): void {
			$kinds = self::withdrawn_kinds( $text, $privacy );
			if ( array() !== $kinds ) {
				$review()->revoke( $thread->id, $thread->team_id, $kinds );
			}
		};
	}

	/**
	 * Indica si hay una retirada anotada a la que todavía nadie le ha contestado.
	 *
	 * @param string $id Hilo.
	 * @param int    $team Equipo.
	 */
	private function unconfirmed( string $id, int $team ): bool {
		$thread  = $this->store->get( $id, $team );
		$pending = false;
		foreach ( null === $thread ? array() : $this->recent( $thread ) as $row ) {
			if ( 'system' === $row->author && 1 === preg_match( '/\[media:(?:voice|image):revoked:/', $row->body ) ) {
				$pending = true;
			} elseif ( 'system' !== $row->author && 'customer' !== $row->author ) {
				$pending = false;
			}
		}
		return $pending;
	}

	/**
	 * Confirma a la clienta la retirada, solo si el bot todavía puede escribir. Si no, el turno sigue normal.
	 *
	 * @param string $id Hilo.
	 * @param int    $team Equipo.
	 */
	private function acknowledge_revocation( string $id, int $team ): ?string {
		if ( null === $this->compose( 'media-declined' ) ) {
			return null;
		}
		// La foto pudo haberse analizado ya: no se dice «no la reviso» ni se promete borrado en el proveedor.
		$text = StoreReplies::MEDIA_WITHDRAWN;
		return $this->work->run(
			function () use ( $id, $team, $text ): ?string {
				$current = $this->store->get( $id, $team );
				if ( null === $current || ! ( $this->enabled )( $current ) || ! $current->accepts_bot_reply( $current->generation, $current->version ) ) {
					return null;
				}
				$current = $this->store->append( $current->id, $current->team_id, new Message( $current->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $current->version );
				( $this->enqueue )( $current );
				return 'revoked';
			}
		);
	}

	/**
	 * Borra la referencia guardada. Un fallo no reabre nada: la marca del hilo ya bloquea la vista y la relectura.
	 *
	 * @param string $event Evento.
	 */
	private function forget( string $event ): void {
		if ( null === $this->purge ) {
			return;
		}
		try {
			( $this->purge )( $event );
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Minúsculas, sin signos ni tildes.
	 *
	 * @param string $text Texto de la clienta.
	 */
	private static function plain_text( #[\SensitiveParameter] string $text ): string {
		return strtr(
			trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower( $text ) ) ) ),
			array(
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
			)
		);
	}

	/**
	 * Interpreta un sí o un no. Cualquier otra cosa no es una respuesta al permiso.
	 *
	 * @param string $text Texto de la clienta.
	 */
	public static function decision( #[\SensitiveParameter] string $text ): ?bool {
		$plain = self::plain_text( $text );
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
				if ( null === $current || ! $this->open( $current, $generation ) || ! ( $this->enabled )( $current ) || $this->has_mark( $current, $event ) ) {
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
			if ( $this->withdrawn( $thread, $event ) ) {
				return 'revoked';
			}
			if ( null === $this->voice ) {
				return $this->alternative( $thread, 'voice', 'unclear', $event, 'media-unclear' );
			}
			$current = $this->store->get( $thread->id, $thread->team_id ) ?? $thread;
			$this->mark_only( $current, 'voice', 'claim', $event );
			$current = $this->store->get( $thread->id, $thread->team_id ) ?? $current;
			return $this->voice->handle( $current->id, $current->team_id, $generation, $current->version, $kind, $event, $channel, $ref, $seconds );
		}
		$images = $this->images;
		if ( null === $images || ! in_array( $channel, $this->image_channels, true ) ) {
			return $this->alternative( $thread, 'image', 'unclear', $event, 'media-unclear' );
		}
		return $this->review_image( $thread, $event, $channel, $generation, static fn(): ImageClip|TranscriptionFailure => $images->fetch_image( $channel, $ref ) );
	}

	/**
	 * Obtiene, valida y analiza una imagen, y propone lo leído para que la clienta lo confirme.
	 *
	 * @param Conversation                                $thread Hilo.
	 * @param string                                      $event Evento.
	 * @param string                                      $channel Canal.
	 * @param int                                         $generation Generación al encolar.
	 * @param Closure():(ImageClip|TranscriptionFailure) $fetch Descarga del canal o bytes ya subidos.
	 */
	private function review_image( Conversation $thread, string $event, string $channel, int $generation, Closure $fetch ): string {
		if ( null === $this->analyzer || null === $this->usage || null === $this->budget || ! $this->budget->enabled() ) {
			return $this->alternative( $thread, 'image', 'unclear', $event, 'media-unclear' );
		}
		// Reclama el adjunto: una segunda entrega no vuelve a descargar ni a pagar.
		$claimed = $this->work->run(
			function () use ( $thread, $event, $generation ): ?Conversation {
				$current = $this->store->get( $thread->id, $thread->team_id );
				if ( null === $current || ! $this->open( $current, $generation ) || ! ( $this->enabled )( $current ) || $this->has_state( $current, $event, 'claim' ) || $this->has_state( $current, $event, 'revoked' ) ) {
					return null;
				}
				return $this->append_system( $this->wake( $current ), 'Adjunto de foto: ' . self::LABELS['claim'] . ' ' . self::mark( 'image', 'claim', $event ) );
			}
		);
		if ( null === $claimed ) {
			return $this->withdrawn( $thread, $event ) ? 'revoked' : 'discarded';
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
		// «Borra mi foto» puede entrar por otro proceso mientras tanto: se relee antes de descargar y antes de enviar.
		if ( $this->withdrawn( $claimed, $event ) ) {
			$this->settle( $claimed->id, $id, 0, $start, false );
			return 'revoked';
		}
		try {
			$clip = $fetch();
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
		if ( $this->withdrawn( $claimed, $event ) ) {
			unset( $clip );
			$this->settle( $claimed->id, $id, 0, $start, false );
			return 'revoked';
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
				if ( null !== $current && $this->has_state( $current, $event, 'revoked' ) ) {
					return 'revoked';
				}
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
				if ( null !== $current && $this->has_state( $current, $event, 'revoked' ) ) {
					return 'revoked';
				}
				if ( null === $current || ! ( $this->enabled )( $current ) || ! $this->open( $current, $current->generation ) ) {
					return 'discarded';
				}
				$current = $this->append_system( $this->wake( $current ),'Adjunto de ' . ( 'voice' === $name ? 'nota de voz' : 'foto' ) . ': ' . ( self::LABELS[ $state ] ?? '' ) . ' ' . self::mark( $name, $state, $event ) );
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
				if ( null !== $current && $this->has_state( $current, $event, 'revoked' ) ) {
					return 'revoked';
				}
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
	 * VT12: deja a la vista una foto de Instagram que no va a pasar por la revisión.
	 *
	 * Es un aviso interno: una fila de la clienta sellaría la petición de permiso abierta.
	 *
	 * @param string $id Hilo.
	 * @param int    $team Equipo.
	 * @param string $event Evento del adjunto.
	 * @param string $channel Canal: los demás no cambian.
	 * @param int    $version Versión capturada al encolar.
	 * @return int La versión nueva si nadie más había cambiado el hilo; si no, la recibida, para que un trabajo atrasado se descarte.
	 */
	private function announce( string $id, int $team, string $event, string $channel, int $version ): int {
		if ( 'instagram' !== $channel ) {
			return $version;
		}
		return $this->work->run(
			function () use ( $id, $team, $event, $version ): int {
				$current = $this->store->get( $id, $team );
				if ( null === $current || $this->has_mark( $current, $event ) ) {
					return $version;
				}
				$unchanged = $current->version === $version;
				$next      = $this->append_system( $this->wake( $current ), 'Adjunto de foto: ' . self::LABELS['noticed'] . ' ' . self::mark( 'image', 'noticed', $event ) );
				return $unchanged ? $next->version : $version;
			}
		);
	}

	/**
	 * Indica si el asistente puede atender el adjunto, contando como entrada legítima la de un hilo que le fue devuelto.
	 *
	 * @param Conversation $thread Hilo.
	 * @param int          $generation Generación capturada.
	 */
	private function open( Conversation $thread, int $generation ): bool {
		$next = $thread->receive_event();
		return $next->accepts_bot_reply( $generation, $next->version );
	}

	/**
	 * Relee el hilo para saber si el permiso de este adjunto se retiró. Un hilo que ya no se puede leer cuenta como retirado.
	 *
	 * @param Conversation $thread Hilo.
	 * @param string       $event Evento del adjunto.
	 */
	private function withdrawn( Conversation $thread, string $event ): bool {
		$current = $this->store->get( $thread->id, $thread->team_id );
		return null === $current || $this->has_state( $current, $event, 'revoked' );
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
			return in_array( $channel, $this->image_channels, true )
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
