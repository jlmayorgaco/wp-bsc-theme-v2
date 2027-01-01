<?php
/**
 * Rutas públicas del chat web: abrir sesión, enviar y leer respuestas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Web\ProductCards;
use BSC\Chat\Infrastructure\Security\RequestOrigin;
use BSC\Chat\Infrastructure\Web\VisitorSession;
use BSC\Chat\Infrastructure\Web\WebChannel;
use BSC\Chat\Infrastructure\Web\WebEvidence;
use BSC\Chat\Ports\EventStore;
use BSC\Chat\Ports\ImageClip;
use Closure;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;
use WP_REST_Request;

/**
 * Guardia y manejador de las tres operaciones del descriptor `routes/web.php`.
 *
 * Es a la vez PublicGuard y manejador porque `Routes` ejecuta la guardia antes de leer cuerpo y consulta y
 * el manejador no recibe la petición: la sesión viaja en el cuerpo (nunca en la URL, que acaba en registros
 * de acceso) y cada paso la verifica por su cuenta. La guardia decide en este orden, y cualquier fallo
 * detiene la petición antes de escribir nada:
 *
 *  1. Módulo y canal encendidos (`$enabled`). Apagado, ninguna ruta responde y nada se escribe.
 *  2. Si hay cabecera `Origin`, debe ser uno de los permitidos (el sitio y sus variantes www y https). Sin la
 *     cabecera se acepta: algunos navegadores no la envían en peticiones del mismo sitio. No sustituye a la
 *     sesión firmada; solo evita que una página de otro dominio use la sesión de una visitante.
 *  3. IP presente (`$remote_ip`) y dentro del límite global. La IP solo se guarda como huella con clave.
 *  4. Al abrir, límite de aperturas por IP. Al enviar o leer: cuerpo acotado, sesión válida y límite por sesión.
 *
 * El rechazo de una sesión es siempre el mismo (`forbidden`) para que no se distinga un motivo de otro.
 * Superar un límite lanza `rate_limited` (Errors lo proyecta como 429 cuando lo conozca; hasta entonces cae en
 * `unavailable`). Si el contador no responde se niega: nunca se concede por omisión.
 *
 * Idempotencia: el mensaje entra por el mismo registro de eventos que Meta, con la clave `sid:key`. Repetir
 * el mismo texto con la misma clave devuelve el mismo evento y ningún trabajo nuevo. Cambiar el texto con la
 * misma clave es un conflicto. Una clave no cruza sesiones: está atada al `sid`.
 *
 * Nada de lo que escribe la visitante se registra: este archivo no emite salida ni mensajes de error con datos.
 */
final class WebChatController implements PublicGuard {
	/** Máximo de caracteres de un mensaje de la visitante. */
	public const MAX_CHARS = 1000;
	/** Máximo de bytes de un mensaje (mil caracteres multibyte caben). */
	public const MAX_BYTES = 4000;
	/** Cuerpo máximo que la guardia acepta interpretar. */
	public const MAX_BODY = 16384;
	/** Respuestas por lectura. */
	public const PAGE = 50;
	/** VT12: tamaño máximo de una foto subida. */
	public const MAX_PHOTO_BYTES = 4194304;

	/** Operación por ruta (la ruta REST completa, sin consulta). */
	private const ROUTES = array(
		'/bsc-chat/v1/web/sessions' => 'open',
		'/bsc-chat/v1/web/messages' => 'send',
		'/bsc-chat/v1/web/poll'     => 'poll',
		'/bsc-chat/v1/web/continue' => 'continue',
		'/bsc-chat/v1/web/contact'  => 'contact',
		'/bsc-chat/v1/web/photo'    => 'photo',
	);

	/**
	 * Límites por defecto: operaciones y segundos de ventana.
	 *
	 * `ip` cubre todas las rutas (una oficina entera comparte IP, de ahí lo holgado). `open` frena la creación de
	 * sesiones. `send` y `poll` son por sesión.
	 */
	private const LIMITS = array(
		'ip'   => array( 240, 60 ),
		'open' => array( 10, 600 ),
		'send' => array( 12, 60 ),
		'poll' => array( 60, 60 ),
		'continue' => array( 20, 60 ),
		'contact'  => array( 12, 60 ),
		'photo'    => array( 5, 600 ),
	);

	/** Ruta de entrada admitida: solo ruta, sin dominio ni consulta. */
	private const ENTRY = '#^/[A-Za-z0-9._~%/-]{0,198}$#D';

	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

	/**
	 * Límites por cubeta, ya combinados con los de fábrica.
	 *
	 * @var array<string,array{0:int,1:int}>
	 */
	private readonly array $limits;

	/**
	 * Lector de la IP del cliente.
	 *
	 * @var Closure():?string
	 */
	private readonly Closure $remote_ip;

	/**
	 * CAN03: devuelve el aviso (texto del catálogo) si a esta sesión nadie va a responderle enseguida (bot web pausado o hilo en manos de una asesora sin respuesta), o null.
	 *
	 * @var Closure(string):?string
	 */
	private readonly ?Closure $hold;

	/**
	 * CAN04: continuidad a WhatsApp. `fn(string $sid, bool $confirm, ?string $key): array` devuelve el estado (`available`, `none`, `go`, `rejected`).
	 *
	 * @var Closure(string,bool,?string):array<string,mixed>|null
	 */
	private readonly ?Closure $continue;

	/**
	 * Orígenes permitidos, en minúsculas y sin barra final.
	 *
	 * @var list<string>
	 */
	private readonly array $origins;

	/**
	 * CX09: tarjetas de producto de las respuestas. Sin ellas los marcadores de producto se quitan y la respuesta sigue como texto.
	 *
	 * @var ProductCards|null
	 */
	private readonly ?ProductCards $cards;

	/**
	 * Conecta los servicios del canal.
	 *
	 * @param VisitorSession                   $sessions Sesiones y contadores.
	 * @param WebChannel                       $channel Bandeja de respuestas.
	 * @param EventStore                       $events Registro idempotente de entrada, el mismo que usa Meta.
	 * @param Closure                          $enabled `fn(): bool`, verdadero solo con el módulo y el canal web encendidos.
	 * @param Closure|null                     $remote_ip `fn(): ?string` con la IP del cliente. Por defecto REMOTE_ADDR.
	 * @param string                           $account Cuenta del canal.
	 * @param array<string,array{0:int,1:int}> $limits Límites propios por cubeta, sobre los de fábrica.
	 * @param list<string>|null                $origins Orígenes permitidos (`https://tienda.test`). Null los deriva de home_url().
	 * @param callable|null                    $hold `fn(string $sid): ?string`: si devuelve el aviso, tras recibir el mensaje se deja en la bandeja (CAN03).
	 * @param callable|null                    $continue `fn(string $sid, bool $confirm, ?string $key): array`: continuidad a WhatsApp (CAN04). Sin él la ruta responde `unavailable`.
	 * @param ProductCards|null                $cards Tarjetas de producto de las respuestas (CX09).
	 * @param Closure|null                     $contact Contacto voluntario.
	 * @param WebEvidence|null                 $evidence Evidencia del canal.
	 * @param Closure|null                     $photo VT12: `fn(string $sid, string $key, ImageClip $clip): string`. Sin él no hay subida de fotos.
	 * @param Closure|null                     $is_upload `fn(string $path): bool`. Por defecto `is_uploaded_file`.
	 * @throws InvalidArgumentException Si un límite u origen es inválido.
	 */
	public function __construct(
		private readonly VisitorSession $sessions,
		private readonly WebChannel $channel,
		private readonly EventStore $events,
		private readonly Closure $enabled,
		?Closure $remote_ip = null,
		private readonly string $account = 'bsc-web',
		array $limits = array(),
		?array $origins = null,
		?callable $hold = null,
		?callable $continue = null,
		?ProductCards $cards = null,
		private readonly ?Closure $contact = null,
		private readonly ?WebEvidence $evidence = null,
		private readonly ?Closure $photo = null,
		private readonly ?Closure $is_upload = null
	) {
		$this->cards    = $cards;
		$this->hold     = null === $hold ? null : Closure::fromCallable( $hold );
		$this->continue = null === $continue ? null : Closure::fromCallable( $continue );
		$merged = array_replace( self::LIMITS, $limits );
		foreach ( $merged as $name => $pair ) {
			if ( ! isset( self::LIMITS[ $name ] ) || ! is_array( $pair ) || 2 !== count( $pair ) || ! is_int( $pair[0] ) || ! is_int( $pair[1] ) || $pair[0] < 1 || $pair[1] < 1 ) {
				throw new InvalidArgumentException( 'invalid_rate_configuration' );
			}
		}
		$this->origins   = self::origin_list( $origins ?? self::site_origins() );
		$this->limits    = $merged;
		$this->remote_ip = $remote_ip ?? static fn(): ?string => self::server_ip();
	}

	/**
	 * IP directa de la conexión. No se confía en cabeceras reenviadas: si hay un proxy, el módulo inyecta
	 * un lector propio que valide su cadena.
	 */
	public static function server_ip(): ?string {
		$ip = $_SERVER['REMOTE_ADDR'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Se valida con filter_var en normalize_ip().
		return is_string( $ip ) ? $ip : null;
	}

	/**
	 * Decide si la petición puede continuar. Ver la descripción de la clase.
	 *
	 * @param WP_REST_Request $request Petición REST.
	 * @throws Errors Con `forbidden`, `invalid_request`, `rate_limited` o `unavailable`.
	 */
	public function allow( WP_REST_Request $request ): bool {
		if ( true !== ( $this->enabled )() ) {
			throw new Errors( 'forbidden' );
		}
		$origin = (string) $request->get_header( 'Origin' );
		if ( '' !== $origin && ! in_array( strtolower( $origin ), $this->origins, true ) ) {
			throw new Errors( 'forbidden' );
		}
		$operation = 'POST' === $request->get_method() ? ( self::ROUTES[ $request->get_route() ] ?? null ) : null;
		$ip        = self::normalize_ip( ( $this->remote_ip )() );
		if ( null === $operation || null === $ip ) {
			throw new Errors( 'forbidden' );
		}
		// IA32: las cuotas usan la clave opaca de `RequestOrigin` (IPv6 por /64): ninguna IP queda en claro en el contador.
		$ip = ( new RequestOrigin() )->key( $ip );
		try {
			$this->consume( 'ip', $ip );
			if ( 'open' === $operation ) {
				$this->consume( 'open', $ip );
				return true;
			}
			if ( 'photo' === $operation ) {
				// La foto llega en multipart: los campos de texto vienen aparte del archivo.
				$data = null === $this->photo ? null : $request->get_body_params();
			} else {
				$body = $request->get_body();
				if ( strlen( $body ) > self::MAX_BODY ) {
					throw new Errors( 'invalid_request' );
				}
				try {
					$data = json_decode( $body, true, 8, JSON_THROW_ON_ERROR );
				} catch ( JsonException $error ) {
					throw new Errors( 'invalid_request' );
				}
			}
			if ( ! is_array( $data ) || array_is_list( $data ) ) {
				throw new Errors( 'invalid_request' );
			}
			$sid = is_string( $data['session'] ?? null ) ? $this->sessions->peek( $data['session'] ) : null;
			if ( null === $sid ) {
				throw new Errors( 'forbidden' );
			}
			$this->consume( $operation, $sid );
		} catch ( Errors $error ) {
			throw $error;
		} catch ( Throwable $error ) {
			// Un almacén caído niega la petición, sin exponer por qué.
			throw new Errors( 'unavailable' );
		}
		return true;
	}

	/**
	 * Crea una sesión anónima.
	 *
	 * @param int                 $actor Siempre 0: la ruta es pública.
	 * @param array<string,mixed> $params Marcadores de la ruta (ninguno).
	 * @param array<string,mixed> $body Cuerpo validado: `page` (se valida; no se guarda, nadie la lee todavía).
	 * @param array<string,mixed> $query Consulta (ninguna).
	 * @return array{session:string,expires_in:int}
	 * @throws Errors Si el canal está apagado o el almacén falla.
	 */
	public function open( int $actor, array $params, array $body, array $query ): array {
		$this->assert_enabled();
		$page = $body['page'] ?? null;
		if ( ! is_string( $page ) || 1 !== preg_match( self::ENTRY, $page ) ) {
			throw new Errors( 'invalid_request' );
		}
		try {
			$opened = $this->sessions->open();
		} catch ( Throwable $error ) {
			throw new Errors( 'unavailable' );
		}
		return array(
			'session'    => $opened['token'],
			'expires_in' => $opened['expires_in'],
		);
	}

	/**
	 * Registra un mensaje de la visitante de forma idempotente.
	 *
	 * @param int                 $actor Siempre 0.
	 * @param array<string,mixed> $params Marcadores de la ruta (ninguno).
	 * @param array<string,mixed> $body Cuerpo validado: `session`, `key`, `text`.
	 * @param array<string,mixed> $query Consulta (ninguna).
	 * @return array<string,mixed> `accepted` y, si hubo rotación, la `session` nueva.
	 * @throws Errors Con `forbidden`, `invalid_request`, `conflict` o `unavailable`.
	 */
	public function send( int $actor, array $params, array $body, array $query ): array {
		$this->assert_enabled();
		$touched = $this->touch( $body );
		$key     = $body['key'] ?? null;
		$raw     = $body['text'] ?? null;
		if ( ! is_string( $key ) || 1 !== preg_match( self::UUID, $key ) || ! is_string( $raw ) || strlen( $raw ) > self::MAX_BYTES ) {
			throw new Errors( 'invalid_request' );
		}
		$text = WebChannel::plain( $raw, self::MAX_CHARS );
		if ( null === $text ) {
			throw new Errors( 'invalid_request' );
		}
		$key     = strtolower( $key );
		$payload = wp_json_encode(
			array(
				'v'    => 1,
				'sid'  => $touched['sid'],
				'key'  => $key,
				'text' => $text,
			),
			JSON_UNESCAPED_UNICODE
		);
		if ( ! is_string( $payload ) ) {
			throw new Errors( 'unavailable' );
		}
		try {
			$this->events->record( 'web', $this->account, $touched['sid'] . ':' . $key, 'message.text', $payload, 'web_ingest' );
		} catch ( InvalidArgumentException $error ) {
			throw new Errors( 'invalid_request' );
		} catch ( RuntimeException $error ) {
			throw new Errors( 'event_content_conflict' === $error->getMessage() ? 'conflict' : 'unavailable' );
		}
		$this->evidence?->received();
		// CAN03: el mensaje ya está recibido; el aviso es un extra que nunca debe hacerlo fallar.
		if ( null !== $this->hold ) {
			try {
				$notice = ( $this->hold )( $touched['sid'] );
				if ( is_string( $notice ) && '' !== $notice ) {
					$this->channel->notice( $touched['sid'], $notice );
				}
			} catch ( Throwable $error ) {
				unset( $error );
			}
		}
		return array( 'accepted' => true ) + $this->rotation( $touched );
	}

	/**
	 * Devuelve las respuestas posteriores al cursor, solo de la sesión que pregunta.
	 *
	 * @param int                 $actor Siempre 0.
	 * @param array<string,mixed> $params Marcadores de la ruta (ninguno).
	 * @param array<string,mixed> $body Cuerpo validado: `session` y `after` opcional.
	 * @param array<string,mixed> $query Consulta (ninguna).
	 * @return array<string,mixed> `messages`, `next` y, si hubo rotación, la `session` nueva.
	 * @throws Errors Con `forbidden`, `invalid_request` o `unavailable`.
	 */
	public function poll( int $actor, array $params, array $body, array $query ): array {
		$this->assert_enabled();
		$touched = $this->touch( $body );
		$after   = $body['after'] ?? 0;
		if ( ! is_int( $after ) || $after < 0 ) {
			throw new Errors( 'invalid_request' );
		}
		try {
			$replies = $this->channel->replies( $touched['sid'], $after, self::PAGE );
		} catch ( Throwable $error ) {
			throw new Errors( 'unavailable' );
		}
		// CX09: la tarjeta la arma el servidor desde el catálogo; sin catálogo o con un identificador inválido solo queda el texto.
		$shown = array();
		foreach ( $replies as $reply ) {
			try {
				$shown[] = null === $this->cards ? array_replace( $reply, array( 'text' => ProductCards::strip( $reply['text'] ) ) ) : $this->cards->decorate( $reply );
			} catch ( Throwable $error ) {
				$shown[] = array_replace( $reply, array( 'text' => ProductCards::strip( $reply['text'] ) ) );
			}
		}
		return array(
			'messages' => $shown,
			'next'     => array() === $replies ? $after : $replies[ array_key_last( $replies ) ]['seq'],
		) + $this->rotation( $touched );
	}

	/**
	 * Ofrece y arma la continuidad a WhatsApp (CAN04).
	 *
	 * Sin `confirm` responde `available` o `none` sin emitir nada. Con `confirm` exige una clave UUID y devuelve `go` con el enlace y los
	 * segundos de vida del código, o `rejected` con el motivo. El servidor no envía nada a WhatsApp.
	 *
	 * @param int                 $actor Siempre 0.
	 * @param array<string,mixed> $params Marcadores de la ruta (ninguno).
	 * @param array<string,mixed> $body Cuerpo validado: `session`, `confirm` y `key` opcionales.
	 * @param array<string,mixed> $query Consulta (ninguna).
	 * @return array<string,mixed>
	 * @throws Errors Con `forbidden`, `invalid_request`, `rate_limited` o `unavailable`.
	 */
	public function continue( int $actor, array $params, array $body, array $query ): array {
		$this->assert_enabled();
		$touched = $this->touch( $body );
		$confirm = $body['confirm'] ?? false;
		$key     = $body['key'] ?? null;
		if ( ! is_bool( $confirm ) || ( null !== $key && ( ! is_string( $key ) || 1 !== preg_match( self::UUID, $key ) ) ) || ( $confirm && null === $key ) ) {
			throw new Errors( 'invalid_request' );
		}
		if ( null === $this->continue ) {
			throw new Errors( 'unavailable' );
		}
		try {
			$result = ( $this->continue )( $touched['sid'], $confirm, $key );
		} catch ( Errors $error ) {
			throw $error;
		} catch ( Throwable $error ) {
			throw new Errors( 'unavailable' );
		}
		return $result + $this->rotation( $touched );
	}

	/** La identidad procede siempre de la sesión rotatoria, nunca de un teléfono declarado. */
	public function contact( int $actor, array $params, #[\SensitiveParameter] array $body, array $query ): array {
		$this->assert_enabled();
		$action = $body['action'] ?? '';
		if ( ! in_array( $action, array( 'offer', 'save', 'withdraw' ), true ) || ( 'save' !== $action && count( $body ) !== 2 ) ) {
			throw new Errors( 'invalid_request' );
		}
		if ( null === $this->contact ) {
			throw new Errors( 'unavailable' );
		}
		$touched = $this->touch( $body );
		unset( $body['session'], $body['action'] );
		try {
			return ( $this->contact )( $touched['sid'], $action, $body ) + $this->rotation( $touched );
		} catch ( Throwable $error ) {
			throw new Errors( 'unavailable' );
		}
	}

	/**
	 * VT12: recibe una foto de la visitante. La propuesta sale por la bandeja de la sesión; aquí solo vuelve un estado.
	 *
	 * La identidad sale de la sesión firmada. Sin permiso expreso no se leen los bytes. El temporal de PHP se borra en todos los
	 * caminos y la imagen no se guarda.
	 *
	 * @param array<string,mixed> $fields Campos `session`, `key` y `consent` (`yes`).
	 * @param array<string,mixed> $files Archivos de la petición, con `photo`.
	 * @return array<string,mixed> `state` y, si hubo rotación, la `session` nueva.
	 * @throws Errors Con `forbidden`, `invalid_request` o `unavailable`.
	 */
	public function photo( #[\SensitiveParameter] array $fields, array $files ): array {
		$file     = is_array( $files['photo'] ?? null ) ? $files['photo'] : array();
		$path     = is_string( $file['tmp_name'] ?? null ) ? $file['tmp_name'] : '';
		$uploaded = '' !== $path && ( null === $this->is_upload ? is_uploaded_file( $path ) : true === ( $this->is_upload )( $path ) );
		try {
			$this->assert_enabled();
			if ( null === $this->photo ) {
				throw new Errors( 'unavailable' );
			}
			$key = $fields['key'] ?? null;
			if ( ! is_string( $key ) || 1 !== preg_match( self::UUID, $key ) ) {
				throw new Errors( 'invalid_request' );
			}
			$touched = $this->touch( $fields );
			if ( 'yes' !== ( $fields['consent'] ?? null ) ) {
				return array( 'state' => 'declined' ) + $this->rotation( $touched );
			}
			$bytes = $uploaded && UPLOAD_ERR_OK === ( $file['error'] ?? null ) ? file_get_contents( $path, false, null, 0, self::MAX_PHOTO_BYTES + 1 ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Temporal local de la subida.
			$mime  = is_string( $bytes ) && strlen( $bytes ) <= self::MAX_PHOTO_BYTES ? ImageClip::sniff( $bytes ) : null;
			if ( null === $mime ) {
				return array( 'state' => 'invalid' ) + $this->rotation( $touched );
			}
			try {
				$state = ( $this->photo )( $touched['sid'], strtolower( $key ), new ImageClip( $bytes, $mime ) );
			} catch ( Throwable $error ) {
				throw new Errors( 'unavailable' );
			}
			return array( 'state' => $state ) + $this->rotation( $touched );
		} finally {
			// Solo se borra un archivo que PHP reconoce como subido en esta petición.
			if ( $uploaded && is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Temporal propio de la subida.
			}
		}
	}

	/**
	 * Verifica de nuevo la sesión del cuerpo, rota si toca y devuelve su identificador.
	 *
	 * @param array<string,mixed> $body Cuerpo validado.
	 * @return array{sid:string,token:string|null}
	 * @throws Errors Con `forbidden` si no vale, o `unavailable` si el almacén falla.
	 */
	private function touch( array $body ): array {
		$token = $body['session'] ?? null;
		if ( ! is_string( $token ) ) {
			throw new Errors( 'forbidden' );
		}
		try {
			$touched = $this->sessions->touch( $token );
		} catch ( Throwable $error ) {
			throw new Errors( 'unavailable' );
		}
		if ( null === $touched ) {
			throw new Errors( 'forbidden' );
		}
		return $touched;
	}

	/**
	 * Parte de la respuesta con la sesión nueva, si la hay.
	 *
	 * @param array{sid:string,token:string|null} $touched Resultado de touch().
	 * @return array{}|array{session:string}
	 */
	private function rotation( array $touched ): array {
		return null === $touched['token'] ? array() : array( 'session' => $touched['token'] );
	}

	/**
	 * Consume una cubeta o lanza el error público de límite.
	 *
	 * @param string $bucket Cubeta de `$limits`.
	 * @param string $subject IP normalizada o `sid`.
	 * @throws Errors Con `rate_limited`.
	 */
	private function consume( string $bucket, string $subject ): void {
		if ( ! $this->sessions->hit( $bucket, $subject, $this->limits[ $bucket ][0], $this->limits[ $bucket ][1] ) ) {
			throw new Errors( 'rate_limited' );
		}
	}

	/**
	 * Vuelve a comprobar que el canal está encendido en el manejador, por si se invoca sin la guardia.
	 *
	 * @throws Errors Con `forbidden`.
	 */
	private function assert_enabled(): void {
		if ( true !== ( $this->enabled )() ) {
			throw new Errors( 'forbidden' );
		}
	}

	/**
	 * Orígenes del sitio: el de `home_url()`, su variante con y sin www y la misma con https.
	 *
	 * @return list<string>
	 */
	private static function site_origins(): array {
		$home   = function_exists( 'home_url' ) ? wp_parse_url( home_url( '/' ) ) : false;
		$scheme = is_array( $home ) ? strtolower( (string) ( $home['scheme'] ?? '' ) ) : '';
		$host   = is_array( $home ) ? strtolower( (string) ( $home['host'] ?? '' ) ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return array();
		}
		$base  = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		$port  = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
		$found = array();
		foreach ( array_unique( array( $scheme, 'https' ) ) as $kind ) {
			foreach ( array( $base, 'www.' . $base ) as $name ) {
				$found[] = $kind . '://' . $name . $port;
			}
		}
		return $found;
	}

	/**
	 * Valida y normaliza una lista de orígenes.
	 *
	 * @param array<int,string> $origins Orígenes con esquema y host, sin ruta.
	 * @return list<string>
	 * @throws InvalidArgumentException Si alguno no es un origen.
	 */
	private static function origin_list( array $origins ): array {
		$out = array();
		foreach ( $origins as $origin ) {
			if ( ! is_string( $origin ) || 1 !== preg_match( '#^https?://[A-Za-z0-9.-]{1,253}(?::[0-9]{1,5})?$#D', $origin ) ) {
				throw new InvalidArgumentException( 'invalid_origin' );
			}
			$out[] = strtolower( $origin );
		}
		return $out;
	}

	/**
	 * Normaliza una IP con `RequestOrigin`; nulo si no es válida.
	 *
	 * @param string|null $ip Dirección leída del servidor.
	 */
	private static function normalize_ip( ?string $ip ): ?string {
		return RequestOrigin::normalize( $ip );
	}
}
