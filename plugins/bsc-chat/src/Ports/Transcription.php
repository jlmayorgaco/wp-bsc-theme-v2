<?php
/**
 * Transcription.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use InvalidArgumentException;
use SensitiveParameter;

/** Texto reconocido más el uso medido en segundos de audio. */
final readonly class Transcription {
	/**
	 * Valida rangos para que el consumo y las señales sean comparables.
	 *
	 * @param string     $text Texto reconocido.
	 * @param string     $language Código de idioma que informa el proveedor (es, en); "und" si es ilegible.
	 * @param float|null $seconds Duración facturada; nula si el proveedor no la informa.
	 * @param float|null $confidence Confianza entre 0 y 1 si el proveedor la informa.
	 * @param float|null $no_speech Promedio de no_speech_prob de los segmentos, entre 0 y 1.
	 * @param float|null $no_speech_peak Máximo de no_speech_prob de un segmento, entre 0 y 1.
	 * @throws InvalidArgumentException Si algún valor sale de rango.
	 */
	public function __construct(
		#[SensitiveParameter] public string $text,
		public string $language,
		public ?float $seconds,
		public ?float $confidence = null,
		public ?float $no_speech = null,
		public ?float $no_speech_peak = null
	) {
		foreach ( array( $confidence, $no_speech, $no_speech_peak ) as $unit ) {
			if ( null !== $unit && ( ! is_finite( $unit ) || $unit < 0 || $unit > 1 ) ) {
				throw new InvalidArgumentException( 'invalid_transcription' );
			}
		}
		if ( null !== $seconds && ( ! is_finite( $seconds ) || $seconds < 0 || $seconds > 86400 ) ) {
			throw new InvalidArgumentException( 'invalid_transcription' );
		}
	}

	/** Evita que un volcado de depuración muestre lo dicho por la clienta. */
	public function __debugInfo(): array {
		return array(
			'language'   => $this->language,
			'seconds'    => $this->seconds,
			'confidence' => $this->confidence,
			'length'     => strlen( $this->text ),
		);
	}
}
