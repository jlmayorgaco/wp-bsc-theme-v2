<?php
/**
 * Decisión sobre una nota de voz.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Ports\Transcription;
use BSC\Chat\Ports\TranscriptionFailure;

/** Decisión sobre una nota de voz: texto transcrito, o caída a IA16 con un motivo cerrado. */
final readonly class VoiceOutcome {
	/** Marca persistida junto al mensaje para que la asesora vea que el texto es automático. */
	public const MARKER = 'auto_transcript';

	/**
	 * Toda transcripción es automática.
	 *
	 * @var bool
	 */
	public bool $automatic;

	/**
	 * Uso interno: construir con text() o fallback().
	 *
	 * @param Transcription|null        $transcription Texto aceptado.
	 * @param TranscriptionFailure|null $failure Motivo de la caída a IA16.
	 */
	private function __construct( public ?Transcription $transcription, public ?TranscriptionFailure $failure ) {
		$this->automatic = true;
	}

	/**
	 * Hay texto utilizable.
	 *
	 * @param Transcription $transcription Texto aceptado.
	 */
	public static function text( Transcription $transcription ): self {
		return new self( $transcription, null );
	}

	/**
	 * No hay texto: se aplica la respuesta cortés y el traspaso de IA16.
	 *
	 * @param TranscriptionFailure $failure Motivo.
	 */
	public static function fallback( TranscriptionFailure $failure ): self {
		return new self( null, $failure );
	}

	/** El flujo puede tratar el resultado como un mensaje de texto. */
	public function is_text(): bool {
		return null !== $this->transcription;
	}

	/** Toda transcripción es automática y debe mostrarse como tal. */
	public function marker(): string {
		return self::MARKER;
	}

	/** Evita que un volcado de depuración muestre lo dicho por la clienta. */
	public function __debugInfo(): array {
		return array(
			'text'    => $this->is_text(),
			'failure' => $this->failure?->value,
		);
	}
}
