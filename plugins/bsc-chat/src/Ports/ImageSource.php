<?php
/**
 * Origen de imágenes entrantes.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use SensitiveParameter;

/** Obtiene la imagen de un mensaje entrante con validación de host, tipo real y tamaño. */
interface ImageSource {
	/**
	 * Descarga la imagen o devuelve el motivo por el que no se pudo. Nunca lanza con datos sensibles.
	 *
	 * @param string $channel Canal (whatsapp).
	 * @param string $ref Referencia del medio: id de Graph.
	 */
	public function fetch_image( string $channel, #[SensitiveParameter] string $ref ): ImageClip|TranscriptionFailure;
}
