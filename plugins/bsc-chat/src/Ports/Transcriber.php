<?php
/**
 * Transcriber.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Convierte audio en texto con un proveedor configurable. */
interface Transcriber {
	/**
	 * Transcribe un clip. Nunca lanza con datos sensibles: todo fallo es un resultado tipado.
	 *
	 * @param AudioClip $clip Audio ya validado.
	 */
	public function transcribe( AudioClip $clip ): TranscriptionResult;
}
