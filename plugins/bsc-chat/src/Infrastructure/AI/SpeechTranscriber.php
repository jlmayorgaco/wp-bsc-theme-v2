<?php
/**
 * Adaptador de transcripción compatible con POST /v1/audio/transcriptions.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Infrastructure\Security\Secrets;
use BSC\Chat\Ports\AudioClip;
use BSC\Chat\Ports\Transcriber;
use BSC\Chat\Ports\Transcription;
use BSC\Chat\Ports\TranscriptionFailure;
use BSC\Chat\Ports\TranscriptionResult;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * Envía el audio por multipart a una API al estilo OpenAI. DeepSeek y la API de Claude no aceptan audio, por lo
 * que el proveedor es configurable: URL base, modelo, tope y credencial. Todo error se proyecta a un código
 * cerrado; nunca se conserva una excepción ni el cuerpo de una respuesta.
 */
final class SpeechTranscriber implements Transcriber {
	private const PATH       = '/v1/audio/transcriptions';
	private const BODY_LIMIT = 65536;
	private const TEXT_LIMIT = 8000;
	private const LANGUAGES  = array(
		'spanish'    => 'es',
		'english'    => 'en',
		'portuguese' => 'pt',
		'russian'    => 'ru',
		'french'     => 'fr',
		'german'     => 'de',
		'italian'    => 'it',
	);
	private const EXTENSIONS = array(
		'audio/ogg'  => 'ogg',
		'audio/opus' => 'ogg',
		'audio/mpeg' => 'mp3',
		'audio/mp4'  => 'm4a',
		'audio/aac'  => 'aac',
		'audio/amr'  => 'amr',
	);

	/**
	 * Reloj monotónico en nanosegundos.
	 *
	 * @var Closure():int
	 */
	private Closure $clock;

	/**
	 * URL completa del endpoint, validada al construir.
	 *
	 * @var string
	 */
	private string $endpoint;

	/**
	 * Recibe configuración y un transporte compatible con wp_remote_post.
	 *
	 * @param string       $key Credencial del servidor (ver key_from_secrets()).
	 * @param string       $base_url URL base https del proveedor, sin credenciales ni consulta.
	 * @param string       $model Modelo configurado.
	 * @param Closure      $post Transporte HTTP inyectado.
	 * @param int          $max_bytes Tamaño máximo del audio enviado.
	 * @param int          $timeout Segundos máximos de la solicitud.
	 * @param string       $language Idioma esperado.
	 * @param Closure|null $clock Reloj monotónico en nanosegundos, para pruebas.
	 * @throws InvalidArgumentException Si la configuración es inválida; el mensaje no repite ningún valor.
	 */
	public function __construct(
		#[SensitiveParameter] private readonly string $key,
		string $base_url,
		private readonly string $model,
		private readonly Closure $post,
		private readonly int $max_bytes = 1048576,
		private readonly int $timeout = 20,
		private readonly string $language = 'es',
		?Closure $clock = null
	) {
		$parts = parse_url( $base_url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Capa sin WordPress cargado.
		if ( false === $parts || 'https' !== ( $parts['scheme'] ?? null ) || '' === ( $parts['host'] ?? '' )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] )
			|| strlen( $base_url ) > 200 || preg_match( '/[\x00-\x20\x7f]/', $base_url )
			|| 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,64}$/D', $model )
			|| 1 !== preg_match( '/^[a-z]{2,3}$/D', $language )
			|| $max_bytes < 1 || $timeout < 1 || $timeout > 120 ) {
			throw new InvalidArgumentException( 'invalid_configuration' );
		}
		$this->endpoint = rtrim( $base_url, '/' ) . self::PATH;
		$this->clock    = $clock ?? static fn(): int => hrtime( true );
	}

	/** Lee la credencial del transcriptor desde el servidor, sin aceptar un nombre de variable del llamador. */
	public static function key_from_secrets(): ?string {
		return Secrets::get( 'transcriber' );
	}

	/**
	 * Transcribe un clip. No lanza.
	 *
	 * @param AudioClip $clip Audio ya validado.
	 */
	public function transcribe( #[SensitiveParameter] AudioClip $clip ): TranscriptionResult {
		try {
			if ( '' === $this->key || preg_match( '/[\x00-\x20\x7f]/', $this->key ) ) {
				return TranscriptionResult::fail( TranscriptionFailure::Unauthorized );
			}
			if ( ! AudioClip::is_allowed( $clip->mime ) ) {
				return TranscriptionResult::fail( TranscriptionFailure::BadFormat );
			}
			if ( $clip->size < 1 || $clip->size > $this->max_bytes ) {
				return TranscriptionResult::fail( TranscriptionFailure::TooLarge );
			}
			$mime     = AudioClip::base_type( $clip->mime );
			$boundary = 'bsc' . bin2hex( random_bytes( 12 ) );
			$fields   = array(
				'model'           => $this->model,
				'language'        => $this->language,
				'response_format' => $this->is_whisper() ? 'verbose_json' : 'json',
				'temperature'     => '0',
			);
			$body     = '';
			foreach ( $fields as $name => $value ) {
				$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
			}
			$body    .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"audio." . self::EXTENSIONS[ $mime ] . "\"\r\nContent-Type: {$mime}\r\n\r\n" . $clip->bytes . "\r\n--{$boundary}--\r\n";
			$options  = array(
				'timeout'             => $this->timeout,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => self::BODY_LIMIT,
				'headers'             => array(
					'Authorization' => 'Bearer ' . $this->key,
					'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
				),
				'body'                => $body,
			);
			$started  = ( $this->clock )();
			$response = ( $this->post )( $this->endpoint, $options );
			unset( $body, $options );
			if ( ( $this->clock )() - $started > $this->timeout * 1000000000 ) {
				return TranscriptionResult::fail( TranscriptionFailure::Timeout );
			}
			return $this->parse( $response, $this->is_whisper() );
		} catch ( Throwable $failure ) {
			// No conservar excepciones del transporte: pueden contener la clave, la URL o el audio.
			return TranscriptionResult::fail( TranscriptionFailure::ProviderError );
		}
	}

	/**
	 * Proyecta la respuesta a un resultado.
	 *
	 * @param mixed $response Respuesta del transporte (array de WordPress u objeto de error).
	 * @param bool  $whisper Si el modelo es whisper: exige duración y señales de calidad (verbose_json).
	 */
	private function parse( mixed $response, bool $whisper ): TranscriptionResult {
		if ( is_object( $response ) && method_exists( $response, 'get_error_message' ) ) {
			$message = strtolower( (string) $response->get_error_message() );
			return TranscriptionResult::fail( str_contains( $message, 'timed out' ) || str_contains( $message, 'error 28' ) ? TranscriptionFailure::Timeout : TranscriptionFailure::ProviderError );
		}
		if ( ! is_array( $response ) ) {
			return TranscriptionResult::fail( TranscriptionFailure::ProviderError );
		}
		$code = $response['response']['code'] ?? null;
		if ( 200 !== $code ) {
			return TranscriptionResult::fail(
				match ( $code ) {
					401, 403 => TranscriptionFailure::Unauthorized,
					413 => TranscriptionFailure::TooLarge,
					429 => TranscriptionFailure::RateLimited,
					408, 504 => TranscriptionFailure::Timeout,
					default => TranscriptionFailure::ProviderError,
				}
			);
		}
		$raw = $response['body'] ?? null;
		if ( ! is_string( $raw ) || '' === trim( $raw ) || strlen( $raw ) >= self::BODY_LIMIT ) {
			return TranscriptionResult::fail( TranscriptionFailure::BadResponse );
		}
		try {
			$data = json_decode( $raw, true, 16, JSON_THROW_ON_ERROR );
		} catch ( Throwable $error ) {
			return TranscriptionResult::fail( TranscriptionFailure::BadResponse );
		}
		$text = is_array( $data ) ? ( $data['text'] ?? null ) : null;
		if ( ! is_string( $text ) || strlen( $text ) > self::TEXT_LIMIT || 1 !== preg_match( '//u', $text ) ) {
			return TranscriptionResult::fail( TranscriptionFailure::BadResponse );
		}
		$seconds = $this->seconds( $data );
		$signals = $this->signals( $data );
		// whisper-1 con verbose_json: sin duración no se puede contabilizar ni hacer cumplir el límite, y sin
		// señales de calidad no se puede distinguir voz de silencio. Se falla cerrado. Los modelos que solo
		// admiten json (gpt-4o-transcribe, gpt-4o-mini-transcribe) no las devuelven: el caso de uso aplica
		// entonces sus reglas de longitud y frases típicas, y concilia con la reserva si falta la duración.
		if ( $whisper && ( null === $seconds || null === $signals['confidence'] || null === $signals['no_speech'] ) ) {
			return TranscriptionResult::fail( TranscriptionFailure::BadResponse );
		}
		$text     = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text ) );
		$language = $this->language;
		if ( isset( $data['language'] ) ) {
			$name     = is_string( $data['language'] ) ? strtolower( trim( $data['language'] ) ) : '';
			$language = self::LANGUAGES[ $name ] ?? ( 1 === preg_match( '/^[a-z]{2,3}$/D', $name ) ? $name : 'und' );
		}
		return TranscriptionResult::ok( new Transcription( $text, $language, $seconds, $signals['confidence'], $signals['no_speech'], $signals['no_speech_peak'] ) );
	}

	/** El modelo configurado es whisper. */
	private function is_whisper(): bool {
		return str_starts_with( strtolower( $this->model ), 'whisper' );
	}

	/**
	 * Duración facturada: `duration` o `usage.seconds` de tipo duration. Nula si no hay un valor utilizable.
	 *
	 * @param array<mixed> $data Respuesta decodificada.
	 */
	private function seconds( array $data ): ?float {
		$usage = is_array( $data['usage'] ?? null ) && 'duration' === ( $data['usage']['type'] ?? null ) ? ( $data['usage']['seconds'] ?? null ) : null;
		foreach ( array( $data['duration'] ?? null, $usage ) as $candidate ) {
			if ( ( is_int( $candidate ) || is_float( $candidate ) ) && is_finite( (float) $candidate ) && $candidate >= 0 && $candidate <= 86400 ) {
				return (float) $candidate;
			}
		}
		return null;
	}

	/**
	 * Señales de calidad: confianza (explícita o media de exp(avg_logprob)), y promedio y máximo de no_speech_prob.
	 * Un valor fuera de rango o no numérico se descarta; nunca se interpreta como seguro.
	 *
	 * @param array<mixed> $data Respuesta decodificada.
	 * @return array{confidence:?float,no_speech:?float,no_speech_peak:?float}
	 */
	private function signals( array $data ): array {
		$explicit = $data['confidence'] ?? null;
		$scores   = array();
		$silence  = array();
		foreach ( is_array( $data['segments'] ?? null ) ? $data['segments'] : array() as $segment ) {
			if ( ! is_array( $segment ) ) {
				continue;
			}
			$logprob = $segment['avg_logprob'] ?? null;
			if ( ( is_int( $logprob ) || is_float( $logprob ) ) && is_finite( (float) $logprob ) ) {
				$scores[] = min( 1.0, exp( min( 0.0, (float) $logprob ) ) );
			}
			$quiet = $segment['no_speech_prob'] ?? null;
			if ( ( is_int( $quiet ) || is_float( $quiet ) ) && $quiet >= 0 && $quiet <= 1 ) {
				$silence[] = (float) $quiet;
			}
		}
		$confidence = ( is_int( $explicit ) || is_float( $explicit ) ) && $explicit >= 0 && $explicit <= 1 ? (float) $explicit : ( array() === $scores ? null : array_sum( $scores ) / count( $scores ) );
		return array(
			'confidence'     => $confidence,
			'no_speech'      => array() === $silence ? null : array_sum( $silence ) / count( $silence ),
			'no_speech_peak' => array() === $silence ? null : max( $silence ),
		);
	}
}
