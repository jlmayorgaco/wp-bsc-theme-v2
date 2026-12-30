<?php
/**
 * Transcripción de una nota de voz para tratarla como texto.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Ports\AudioClip;
use BSC\Chat\Ports\AudioSource;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\Transcriber;
use BSC\Chat\Ports\Transcription;
use BSC\Chat\Ports\TranscriptionFailure;
use BSC\Chat\Ports\UsageStore;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Comprueba límites, descarga, transcribe y decide. No guarda el audio y no escribe el texto: devuelve la
 * decisión al flujo, que decide cómo persistir el mensaje con VoiceOutcome::MARKER.
 */
final class TranscribeVoice {
	/** Promedio de no_speech_prob desde el que no se trata como habla. */
	private const NO_SPEECH_MEAN = 0.5;
	/** Un segmento con esta probabilidad de silencio descarta la nota. */
	private const NO_SPEECH_PEAK = 0.8;
	/** Longitud mínima (sin puntuación) cuando el proveedor no da ninguna señal. */
	private const MIN_UNSIGNALLED = 12;
	/** Frases que los modelos de voz inventan sobre silencio o ruido, ya sin tildes ni signos. */
	private const HALLUCINATION = '/(subtitulos realizados|subtitulos por|subtitulado por|amara org|gracias por ver|gracias por mirar|suscribete|thanks for watching|thank you for watching|dale like|^musica$|^gracias$|^you$)/u';

	/**
	 * Interruptor vigente por canal.
	 *
	 * @var Closure(string):bool
	 */
	private Closure $enabled;

	/**
	 * Recibe puertos y límites. Los números son configuración, no constantes de negocio.
	 *
	 * @param AudioSource           $source Descarga validada del audio.
	 * @param Transcriber           $transcriber Proveedor de voz a texto.
	 * @param UsageStore            $usage Reservas de IA05.
	 * @param Clock                 $clock Reloj de negocio.
	 * @param GuardBudget           $budget Topes diarios y por conversación de IA05.
	 * @param callable(string):bool $enabled Interruptor por canal, apagado por defecto.
	 * @param int                   $micro_per_second Tarifa en microdólares por segundo de audio.
	 * @param int                   $max_seconds Duración máxima aceptada.
	 * @param int                   $max_bytes Tamaño máximo aceptado.
	 * @param float                 $min_confidence Confianza mínima cuando el proveedor la informa.
	 * @param string                $model Modelo configurado, para el registro de uso.
	 * @param string                $version Versión del contrato, para el registro de uso.
	 * @param array                 $languages Idiomas aceptados (lista de códigos); otro idioma cae a IA16.
	 * @throws InvalidArgumentException Si algún límite es inválido.
	 */
	public function __construct(
		private readonly AudioSource $source,
		private readonly Transcriber $transcriber,
		private readonly UsageStore $usage,
		private readonly Clock $clock,
		private readonly GuardBudget $budget,
		callable $enabled,
		private readonly int $micro_per_second,
		private readonly int $max_seconds,
		private readonly int $max_bytes,
		private readonly float $min_confidence,
		private readonly string $model,
		private readonly string $version,
		private readonly array $languages = array( 'es' )
	) {
		if ( $micro_per_second < 1 || $max_seconds < 1 || $max_seconds > 3600 || $max_bytes < 1 || $min_confidence < 0 || $min_confidence > 1 || array() === $languages ) {
			throw new InvalidArgumentException( 'invalid_configuration' );
		}
		$this->enabled = Closure::fromCallable( $enabled );
	}

	/**
	 * Procesa una nota de voz. Nunca lanza: cualquier falla es una caída tipada a IA16.
	 *
	 * @param string     $thread Conversación interna.
	 * @param string     $request Identificador estable del intento (por ejemplo el evento entrante).
	 * @param string     $channel Canal de origen.
	 * @param string     $ref Referencia del medio del evento.
	 * @param float|null $duration_hint Duración declarada por el canal, si la hay.
	 */
	public function handle( string $thread, string $request, string $channel, #[\SensitiveParameter] string $ref, ?float $duration_hint = null ): VoiceOutcome {
		try {
			$on = ( $this->enabled )( $channel );
		} catch ( Throwable $error ) {
			// Un interruptor roto equivale a apagado.
			$on = false;
		}
		if ( ! $on ) {
			return VoiceOutcome::fallback( TranscriptionFailure::Disabled );
		}
		try {
			// La duración declarada solo cuenta si es finita y positiva; la reserva siempre es el máximo.
			if ( null !== $duration_hint && is_finite( $duration_hint ) && $duration_hint > $this->max_seconds ) {
				return VoiceOutcome::fallback( TranscriptionFailure::TooLong );
			}
			$id = 'voice:' . $request;
			if ( ! $this->budget->enabled() || ! $this->usage->reserve(
				$thread,
				$id,
				$this->budget->period( $this->clock->now() ),
				$this->max_seconds * $this->micro_per_second,
				$this->budget->daily,
				$this->budget->thread,
				$this->budget->failures
			) ) {
				return VoiceOutcome::fallback( TranscriptionFailure::NoBudget );
			}
		} catch ( Throwable $error ) {
			// Una reserva sin conciliar permanece consumida y no se reintenta.
			return VoiceOutcome::fallback( TranscriptionFailure::NoBudget );
		}

		$start = hrtime( true );
		try {
			$clip = $this->source->fetch( $channel, $ref );
			if ( $clip instanceof AudioClip ) {
				// IA31: el tipo real sale del contenido; un ejecutable, una página o un archivo comprimido con tipo de audio se rechaza.
				if ( ! AudioClip::is_allowed( $clip->mime ) || self::unsafe( $clip->bytes ) ) {
					$clip = TranscriptionFailure::BadFormat;
				} elseif ( $clip->size > $this->max_bytes ) {
					$clip = TranscriptionFailure::TooLarge;
				} elseif ( 0 === $clip->size ) {
					$clip = TranscriptionFailure::FetchFailed;
				}
			}
		} catch ( Throwable $error ) {
			$clip = TranscriptionFailure::FetchFailed;
		}
		if ( $clip instanceof TranscriptionFailure ) {
			// No hubo llamada al proveedor: el costo es cero.
			$this->settle( $thread, $id, 0, null, $start, false );
			return VoiceOutcome::fallback( $clip );
		}

		try {
			$result = $this->transcriber->transcribe( $clip );
		} catch ( Throwable $error ) {
			// No conservar la excepción: puede contener la clave, la URL o el audio.
			$result = null;
		}
		unset( $clip );
		$transcription = $result?->transcription;
		if ( null === $transcription ) {
			$failure = $result?->failure ?? TranscriptionFailure::ProviderError;
			if ( in_array( $failure, array( TranscriptionFailure::Unauthorized, TranscriptionFailure::TooLarge, TranscriptionFailure::RateLimited, TranscriptionFailure::BadFormat ), true ) ) {
				// Rechazo inequívoco sin facturación: se concilia en cero y no cuenta como incierto.
				$this->settle( $thread, $id, 0, null, $start, false );
			} else {
				// Demora, 5xx o respuesta inválida tras enviar el audio: costo incierto, reserva completa y pausa por fallos.
				$this->settle( $thread, $id, null, null, $start, true );
			}
			return VoiceOutcome::fallback( $failure );
		}

		if ( null === $transcription->seconds ) {
			// Modelos json sin duración ni usage: se concilia con la reserva completa, sin marcar fallo.
			$this->settle( $thread, $id, null, null, $start, false );
		} else {
			$this->settle( $thread, $id, (int) ceil( $transcription->seconds * $this->micro_per_second ), (int) ceil( $transcription->seconds ), $start, false );
			if ( $transcription->seconds > $this->max_seconds ) {
				return VoiceOutcome::fallback( TranscriptionFailure::TooLong );
			}
		}
		if ( '' === trim( $transcription->text ) ) {
			return VoiceOutcome::fallback( TranscriptionFailure::Empty );
		}
		if ( ! in_array( $transcription->language, $this->languages, true ) ) {
			return VoiceOutcome::fallback( TranscriptionFailure::LanguageMismatch );
		}
		return $this->is_reliable( $transcription ) ? VoiceOutcome::text( $transcription ) : VoiceOutcome::fallback( TranscriptionFailure::LowConfidence );
	}

	/**
	 * Indica si los bytes empiezan con la firma de algo que no es audio: ejecutable, script, página, PDF, comprimido, imagen.
	 *
	 * @param string $bytes Contenido descargado.
	 */
	private static function unsafe( #[\SensitiveParameter] string $bytes ): bool {
		foreach ( array( 'MZ', "\x7FELF", '#!/', "PK\x03\x04", '%PDF', '<?', '<!', '<h', '<H', '<s', '<S', 'GIF8', "\x89PNG", "\xFF\xD8\xFF", "\x1F\x8B", 'Rar!' ) as $signature ) {
			if ( str_starts_with( $bytes, $signature ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Decide si el texto es seguro de tratar como mensaje. Una señal ausente no es una señal buena.
	 * Con señales: confianza, promedio y pico de no_speech_prob. Sin ellas: longitud mínima.
	 * En ambos casos, una frase típica de alucinación sobre silencio se descarta.
	 *
	 * @param Transcription $transcription Texto recibido.
	 */
	private function is_reliable( Transcription $transcription ): bool {
		if ( null !== $transcription->confidence && $transcription->confidence < $this->min_confidence ) {
			return false;
		}
		if ( ( null !== $transcription->no_speech && $transcription->no_speech >= self::NO_SPEECH_MEAN ) || ( null !== $transcription->no_speech_peak && $transcription->no_speech_peak >= self::NO_SPEECH_PEAK ) ) {
			return false;
		}
		$plain = trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower( $transcription->text ) ) ) );
		$plain = strtr(
			$plain,
			array(
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
			)
		);
		if ( '' === $plain || ( mb_strlen( $plain ) <= 80 && 1 === preg_match( self::HALLUCINATION, $plain ) ) ) {
			return false;
		}
		// Sin ninguna señal de calidad se exige un mínimo de texto.
		return null !== $transcription->confidence || null !== $transcription->no_speech || mb_strlen( $plain ) >= self::MIN_UNSIGNALLED;
	}

	/**
	 * Concilia la reserva sin dejar que un fallo del almacén cambie el resultado.
	 *
	 * @param string   $thread Conversación.
	 * @param string   $id Intento reservado.
	 * @param int|null $cost Costo comprobado o nulo si es incierto.
	 * @param int|null $input Segundos de audio facturados.
	 * @param int      $start Instante de inicio en nanosegundos.
	 * @param bool     $failed Fallo del proveedor.
	 */
	private function settle( string $thread, string $id, ?int $cost, ?int $input, int $start, bool $failed ): void {
		try {
			$this->usage->settle( $thread, $id, $cost, $input, null, (int) ceil( ( hrtime( true ) - $start ) / 1000000 ), $this->model, $this->version, $failed );
		} catch ( Throwable $error ) {
			// La reserva permanece consumida.
			unset( $error );
		}
	}
}
