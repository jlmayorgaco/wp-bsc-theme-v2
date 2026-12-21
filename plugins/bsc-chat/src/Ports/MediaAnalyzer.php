<?php
/**
 * Lectura de una imagen por un proveedor externo (OCR y visión).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Proveedor de OCR y visión. Siempre externo: solo se invoca con permiso de la clienta. */
interface MediaAnalyzer {
	/**
	 * Analiza la imagen. No lanza: un fallo es un motivo cerrado.
	 *
	 * @param ImageClip $clip Imagen ya validada.
	 * @return array{text:string,candidates:list<string>,confidence:?float,health_risk:bool,cost:?int}|TranscriptionFailure
	 *         `text`: texto leído (OCR) o descripción corta; `candidates`: nombres de producto que cree reconocer;
	 *         `health_risk`: signo de riesgo de salud visible en la piel; `cost`: microdólares reales si el proveedor los informa.
	 */
	public function analyze( ImageClip $clip ): array|TranscriptionFailure;
}
