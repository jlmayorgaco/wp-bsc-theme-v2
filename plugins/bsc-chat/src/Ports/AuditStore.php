<?php
/**
 * Persistencia de referencias de cambio.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Application\Data\Change;

interface AuditStore {
	/**
	 * Añade la referencia dentro de la transacción de escritura.
	 *
	 * @param Change $change Cambio previamente validado.
	 */
	public function append( Change $change ): void;
}
