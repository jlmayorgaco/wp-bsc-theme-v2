<?php
/**
 * Puerto de preparación de contexto.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Assistant\SafeContext;

interface ContextBuilder {
	/**
	 * Depura la entrada y entrega únicamente texto autorizado.
	 *
	 * @param string $text Texto entrante.
	 * @throws \InvalidArgumentException Si no se puede producir contexto seguro.
	 */
	public function build( string $text ): SafeContext;
}
