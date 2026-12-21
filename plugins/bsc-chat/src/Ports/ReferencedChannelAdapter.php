<?php
/**
 * Adaptador que puede llevar una referencia de conciliación en cada envío.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Permite correlacionar un acuse con un envío cuyo resultado quedó incierto. */
interface ReferencedChannelAdapter extends TemplateChannelAdapter {
	/**
	 * Devuelve una copia que adjunta la referencia (el ID del trabajo de envío) a cada petición.
	 *
	 * @param string $reference Identificador opaco, sin datos personales.
	 */
	public function with_reference( string $reference ): static;
}
