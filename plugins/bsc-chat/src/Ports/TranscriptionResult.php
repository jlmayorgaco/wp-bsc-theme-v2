<?php
/**
 * TranscriptionResult.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Resultado de una transcripción: texto o un fallo tipado. */
final readonly class TranscriptionResult {
	/**
	 * Uso interno: construir con ok() o fail().
	 *
	 * @param Transcription|null        $transcription Texto, si lo hubo.
	 * @param TranscriptionFailure|null $failure Motivo del fallo.
	 */
	private function __construct( public ?Transcription $transcription, public ?TranscriptionFailure $failure ) {}

	/**
	 * Resultado correcto.
	 *
	 * @param Transcription $transcription Texto y uso.
	 */
	public static function ok( Transcription $transcription ): self {
		return new self( $transcription, null );
	}

	/**
	 * Resultado fallido.
	 *
	 * @param TranscriptionFailure $failure Motivo cerrado.
	 */
	public static function fail( TranscriptionFailure $failure ): self {
		return new self( null, $failure );
	}
}
