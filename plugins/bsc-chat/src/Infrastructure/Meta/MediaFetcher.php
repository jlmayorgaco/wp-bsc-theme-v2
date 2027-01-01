<?php
/**
 * Descarga acotada de audio de WhatsApp e Instagram, e imágenes de WhatsApp (IA31).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Ports\AudioClip;
use BSC\Chat\Ports\AudioSource;
use BSC\Chat\Ports\ImageClip;
use BSC\Chat\Ports\ImageSource;
use BSC\Chat\Ports\TranscriptionFailure;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * WhatsApp: el evento trae solo el id del medio. Se consulta `GET /{version}/{media_id}` en la Graph API, que
 * devuelve `url`, `mime_type` y `file_size`, y se descarga esa URL firmada con el token.
 * Instagram: el evento de mensajería trae la URL del adjunto (`payload.url`) directamente, sin consulta de
 * metadatos; se valida igual y se descarga sin token.
 * En ambos casos solo se contacta una lista cerrada de hosts de Meta, siempre por https, sin seguir
 * redirecciones automáticamente: cada salto se revalida contra la lista.
 */
final class MediaFetcher implements AudioSource, ImageSource {
	private const GRAPH_HOST  = 'graph.facebook.com';
	private const EXACT_HOSTS = array( 'graph.facebook.com', 'lookaside.fbsbx.com' );
	private const SUFFIXES    = array( '.fbcdn.net', '.whatsapp.net', '.cdninstagram.com' );
	/** El token solo se envía a los hosts que lo exigen. */
	private const TOKEN_HOSTS = array( 'graph.facebook.com', 'lookaside.fbsbx.com' );
	private const MAX_HOPS    = 3;
	private const META_LIMIT  = 8192;
	/** Firmas de contenido que nunca son audio ni imagen aunque el canal declare otra cosa: ejecutables, páginas, scripts, comprimidos, PDF. */
	private const DANGEROUS = array( "MZ", "\x7FELF", "#!/", "PK\x03\x04", "%PDF", "<?", "<!", "<h", "<H", "<s", "<S", "GIF8", "\x1F\x8B", "Rar!", "7z\xBC\xAF" );

	/**
	 * Reloj monotónico en nanosegundos.
	 *
	 * @var Closure():int
	 */
	private Closure $clock;

	/**
	 * Recibe el token de Meta y un transporte compatible con wp_remote_get.
	 *
	 * @param string       $token Token del servidor (Secrets::get('meta_token')).
	 * @param string       $version Versión de Graph, por ejemplo v21.0.
	 * @param Closure      $get Transporte HTTP inyectado.
	 * @param int          $max_bytes Tamaño máximo del audio.
	 * @param int          $timeout Segundos máximos por solicitud.
	 * @param Closure|null $clock Reloj monotónico en nanosegundos, para pruebas.
	 * @param int          $max_image_bytes Tamaño máximo de una imagen.
	 * @param bool         $instagram_images Permiso propio de Instagram para descargar imágenes. Nunca usa el token.
	 * @throws InvalidArgumentException Si la configuración es inválida; el mensaje no repite ningún valor.
	 */
	public function __construct(
		#[SensitiveParameter] private readonly string $token,
		private readonly string $version,
		private readonly Closure $get,
		private readonly int $max_bytes = 1048576,
		private readonly int $timeout = 10,
		?Closure $clock = null,
		private readonly int $max_image_bytes = 4194304,
		private readonly bool $instagram_images = false
	) {
		if ( 1 !== preg_match( '/^v[0-9]{1,2}\.[0-9]{1,2}$/D', $version ) || $max_bytes < 1 || $timeout < 1 || $timeout > 60 || $max_image_bytes < 1 ) {
			throw new InvalidArgumentException( 'invalid_configuration' );
		}
		$this->clock = $clock ?? static fn(): int => hrtime( true );
	}

	/**
	 * Descarga el audio o devuelve el motivo del rechazo. No lanza.
	 *
	 * @param string $channel whatsapp o instagram.
	 * @param string $ref Id de medio de Graph (WhatsApp) o URL directa del evento (Instagram).
	 */
	public function fetch( string $channel, #[SensitiveParameter] string $ref ): AudioClip|TranscriptionFailure {
		$result = $this->get_media( $channel, $ref, false );
		return $result instanceof ImageClip ? TranscriptionFailure::BadFormat : $result;
	}

	/**
	 * Descarga la imagen o devuelve el motivo del rechazo. No lanza.
	 *
	 * El tipo se deduce de los bytes, no de lo que declare Meta: una imagen cuyo contenido no coincide con el tipo anunciado, o que
	 * sea SVG, GIF, HTML, un script o un ejecutable, se rechaza. Instagram solo entrega imágenes por aquí con su permiso propio.
	 *
	 * @param string $channel whatsapp, o instagram si está habilitado.
	 * @param string $ref Id de medio de Graph (WhatsApp) o URL firmada del evento (Instagram).
	 */
	public function fetch_image( string $channel, #[SensitiveParameter] string $ref ): ImageClip|TranscriptionFailure {
		if ( 'whatsapp' !== $channel && ! ( 'instagram' === $channel && $this->instagram_images ) ) {
			return TranscriptionFailure::FetchFailed;
		}
		$result = $this->get_media( $channel, $ref, true );
		return $result instanceof AudioClip ? TranscriptionFailure::BadFormat : $result;
	}

	/**
	 * Resuelve la descarga de un medio de audio o de imagen.
	 *
	 * @param string $channel whatsapp o instagram.
	 * @param string $ref Referencia del medio.
	 * @param bool   $image Si se pide una imagen.
	 */
	private function get_media( string $channel, #[SensitiveParameter] string $ref, bool $image ): AudioClip|ImageClip|TranscriptionFailure {
		try {
			if ( 'whatsapp' === $channel ) {
				if ( 1 !== preg_match( '/^[0-9]{1,40}$/D', $ref ) || '' === $this->token || preg_match( '/[\x00-\x20\x7f]/', $this->token ) ) {
					return TranscriptionFailure::FetchFailed;
				}
				$meta = $this->metadata( $ref, $image );
				if ( $meta instanceof TranscriptionFailure ) {
					return $meta;
				}
				return $this->download( $meta['url'], true, $image );
			}
			if ( 'instagram' === $channel ) {
				return $image && ! $this->instagram_images ? TranscriptionFailure::FetchFailed : $this->download( $ref, false, $image );
			}
			return TranscriptionFailure::FetchFailed;
		} catch ( Throwable $error ) {
			// No conservar excepciones del transporte: pueden contener el token o la URL firmada.
			return TranscriptionFailure::FetchFailed;
		}
	}

	/**
	 * Consulta la URL del medio en la Graph API y valida lo que declara.
	 *
	 * @param string $media_id Id numérico del medio.
	 * @param bool   $image Si el medio esperado es una imagen.
	 * @return array{url:string,mime:string}|TranscriptionFailure
	 */
	private function metadata( string $media_id, bool $image = false ): array|TranscriptionFailure {
		$response = $this->request( 'https://' . self::GRAPH_HOST . '/' . $this->version . '/' . $media_id, true, self::META_LIMIT );
		if ( $response instanceof TranscriptionFailure ) {
			return $response;
		}
		try {
			$data = json_decode( (string) $response['body'], true, 8, JSON_THROW_ON_ERROR );
		} catch ( Throwable $error ) {
			return TranscriptionFailure::FetchFailed;
		}
		$url  = is_array( $data ) ? ( $data['url'] ?? null ) : null;
		$mime = is_array( $data ) ? ( $data['mime_type'] ?? null ) : null;
		$size = is_array( $data ) ? ( $data['file_size'] ?? null ) : null;
		if ( ! is_string( $url ) || '' === $url ) {
			return TranscriptionFailure::FetchFailed;
		}
		if ( null === self::host( $url ) ) {
			return TranscriptionFailure::BadHost;
		}
		if ( ! is_string( $mime ) || ! ( $image ? ImageClip::is_allowed( $mime ) : AudioClip::is_allowed( $mime ) ) ) {
			return TranscriptionFailure::BadFormat;
		}
		$limit = $image ? $this->max_image_bytes : $this->max_bytes;
		// El tamaño declarado se comprueba antes de pedir el cuerpo; el real se comprueba al leerlo.
		// Solo un entero decimal (número o cadena de dígitos) es un tamaño declarado. Un float, hexadecimal,
		// negativo, con espacios o de otro tipo se ignora de forma explícita: manda el tamaño real al leer.
		$declared = is_int( $size ) ? $size : ( is_string( $size ) && 1 === preg_match( '/^[0-9]{1,12}$/D', $size ) ? (int) $size : null );
		if ( null !== $declared && $declared > $limit ) {
			return TranscriptionFailure::TooLarge;
		}
		return array(
			'url'  => $url,
			'mime' => $image ? ImageClip::base_type( $mime ) : AudioClip::base_type( $mime ),
		);
	}

	/**
	 * Descarga siguiendo a mano un número limitado de redirecciones hacia hosts permitidos.
	 *
	 * @param string $url URL inicial.
	 * @param bool   $with_token Si los hosts que lo exigen reciben el token (WhatsApp sí, Instagram no).
	 */
	private function download( #[SensitiveParameter] string $url, bool $with_token, bool $image = false ): AudioClip|ImageClip|TranscriptionFailure {
		$first = null;
		$max   = $image ? $this->max_image_bytes : $this->max_bytes;
		for ( $hop = 0; $hop <= self::MAX_HOPS; $hop++ ) {
			$host = self::host( $url );
			if ( null === $host ) {
				return 0 === $hop ? TranscriptionFailure::BadHost : TranscriptionFailure::Redirect;
			}
			// El token solo viaja al host del primer salto, nunca a otro host aunque esté en la lista.
			$first  ??= $host;
			$response = $this->request( $url, $with_token && $host === $first && in_array( $host, self::TOKEN_HOSTS, true ), $max + 1, true, $image );
			if ( $response instanceof TranscriptionFailure ) {
				return $response;
			}
			$code = $response['code'];
			if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				$location = self::header( $response['headers'], 'location' );
				if ( null === $location ) {
					return TranscriptionFailure::Redirect;
				}
				$url = $location;
				continue;
			}
			$type = self::header( $response['headers'], 'content-type' );
			if ( null === $type || ! ( $image ? ImageClip::is_allowed( $type ) : AudioClip::is_allowed( $type ) ) ) {
				return TranscriptionFailure::BadFormat;
			}
			$length = self::header( $response['headers'], 'content-length' );
			if ( null !== $length && is_numeric( $length ) && (int) $length > $max ) {
				return TranscriptionFailure::TooLarge;
			}
			$body = (string) $response['body'];
			if ( strlen( $body ) > $max ) {
				return TranscriptionFailure::TooLarge;
			}
			if ( '' === $body ) {
				return TranscriptionFailure::FetchFailed;
			}
			// El tipo real sale del contenido: una firma peligrosa o que no coincide con lo declarado se rechaza.
			foreach ( self::DANGEROUS as $signature ) {
				if ( str_starts_with( $body, $signature ) ) {
					return TranscriptionFailure::BadFormat;
				}
			}
			if ( $image ) {
				$real = ImageClip::sniff( $body );
				return null === $real || $real !== ImageClip::base_type( $type ) ? TranscriptionFailure::BadFormat : new ImageClip( $body, $real );
			}
			// Una imagen con tipo de audio tampoco es audio.
			if ( null !== ImageClip::sniff( $body ) ) {
				return TranscriptionFailure::BadFormat;
			}
			return new AudioClip( $body, AudioClip::base_type( $type ) );
		}
		return TranscriptionFailure::Redirect;
	}

	/**
	 * Hace una solicitud sin redirección automática y proyecta los errores a motivos cerrados.
	 *
	 * @param string $url URL ya validada.
	 * @param bool   $auth Si se envía el token.
	 * @param int    $limit Máximo de bytes de cuerpo que se lee.
	 * @param bool   $media Si la respuesta puede ser una redirección que el llamador resuelve.
	 * @param bool   $image Si el medio es una imagen (solo cambia la cabecera Accept).
	 * @return array{code:int,headers:mixed,body:string}|TranscriptionFailure
	 */
	private function request( #[SensitiveParameter] string $url, bool $auth, int $limit, bool $media = false, bool $image = false ): array|TranscriptionFailure {
		$headers = array( 'Accept' => $media ? ( $image ? 'image/*' : 'audio/*' ) : 'application/json' );
		if ( $auth ) {
			$headers['Authorization'] = 'Bearer ' . $this->token;
		}
		$options  = array(
			'timeout'             => $this->timeout,
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => $limit,
			'headers'             => $headers,
		);
		$started  = ( $this->clock )();
		$response = ( $this->get )( $url, $options );
		unset( $options, $headers );
		if ( ( $this->clock )() - $started > $this->timeout * 1000000000 ) {
			return TranscriptionFailure::Timeout;
		}
		if ( ! is_array( $response ) ) {
			return TranscriptionFailure::FetchFailed;
		}
		$code = $response['response']['code'] ?? null;
		if ( $media && in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
			return array(
				'code'    => $code,
				'headers' => $response['headers'] ?? array(),
				'body'    => '',
			);
		}
		if ( 200 !== $code ) {
			return match ( true ) {
				401 === $code || 403 === $code => TranscriptionFailure::Unauthorized,
				429 === $code => TranscriptionFailure::RateLimited,
				408 === $code || 504 === $code => TranscriptionFailure::Timeout,
				default => TranscriptionFailure::FetchFailed,
			};
		}
		return array(
			'code'    => 200,
			'headers' => $response['headers'] ?? array(),
			'body'    => is_string( $response['body'] ?? null ) ? $response['body'] : '',
		);
	}

	/**
	 * Devuelve el host si la URL cumple la lista permitida: https, sin credenciales, puerto 443 y host de Meta.
	 *
	 * @param string $url URL candidata.
	 */
	private static function host( #[SensitiveParameter] string $url ): ?string {
		if ( '' === $url || strlen( $url ) > 2048 || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return null;
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Capa sin WordPress cargado.
		if ( false === $parts || 'https' !== ( $parts['scheme'] ?? null ) || isset( $parts['user'] ) || isset( $parts['pass'] )
			|| ( isset( $parts['port'] ) && 443 !== $parts['port'] ) || ! isset( $parts['host'] ) ) {
			return null;
		}
		$host = strtolower( $parts['host'] );
		// Cada etiqueta debe ser un nombre DNS válido: sin vacías, sin guion al borde, hasta 63 caracteres.
		if ( strlen( $host ) > 253 ) {
			return null;
		}
		foreach ( explode( '.', $host ) as $label ) {
			if ( 1 !== preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label ) ) {
				return null;
			}
		}
		if ( in_array( $host, self::EXACT_HOSTS, true ) ) {
			return $host;
		}
		foreach ( self::SUFFIXES as $suffix ) {
			if ( strlen( $host ) > strlen( $suffix ) && str_ends_with( $host, $suffix ) ) {
				return $host;
			}
		}
		return null;
	}

	/**
	 * Lee una cabecera sin distinguir mayúsculas, sea un array o un diccionario de WordPress.
	 *
	 * @param mixed  $headers Cabeceras de la respuesta.
	 * @param string $name Nombre en minúsculas.
	 */
	private static function header( mixed $headers, string $name ): ?string {
		$items = is_array( $headers ) ? $headers : ( $headers instanceof \Traversable ? iterator_to_array( $headers ) : array() );
		foreach ( $items as $key => $value ) {
			if ( is_string( $key ) && strtolower( $key ) === $name ) {
				$value = is_array( $value ) ? ( $value[0] ?? null ) : $value;
				return is_string( $value ) && '' !== $value ? $value : null;
			}
		}
		return null;
	}
}
