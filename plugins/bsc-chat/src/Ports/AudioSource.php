<?php
/**
 * AudioSource.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use SensitiveParameter;

/** Obtiene el audio de un mensaje entrante. Implementa la validación de host, tipo y tamaño. */
interface AudioSource {
	/**
	 * Descarga el audio o devuelve el motivo por el que no se pudo. Nunca lanza con datos sensibles.
	 *
	 * @param string $channel Canal (whatsapp o instagram).
	 * @param string $ref Referencia del medio: id de Graph en WhatsApp, URL directa del evento en Instagram.
	 */
	public function fetch( string $channel, #[SensitiveParameter] string $ref ): AudioClip|TranscriptionFailure;
}
