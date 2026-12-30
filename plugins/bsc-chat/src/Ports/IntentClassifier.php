<?php
/**
 * Puerto de clasificación de intención.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;

interface IntentClassifier {
	/**
	 * Clasifica exclusivamente el contexto autorizado.
	 *
	 * @param SafeContext $context Texto autorizado para clasificación.
	 * @throws \RuntimeException Si el proveedor no devuelve una clasificación válida.
	 */
	public function classify( SafeContext $context ): Intent;
}
