<?php
/**
 * Lector de capturas para pruebas y adaptadores autorizados.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

namespace BSC\Chat\Ports;

interface ScreenshotReader {
	/**
	 * Lee una captura en memoria.
	 *
	 * @return array<string,mixed>|TranscriptionFailure
	 */
	public function read( ImageClip $clip ): array|TranscriptionFailure;
}
