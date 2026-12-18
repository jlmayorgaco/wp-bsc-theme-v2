<?php
/**
 * Puerto de composición de respuestas autorizadas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

interface ReplyComposer {
	/**
	 * Compone una respuesta desde una plantilla aprobada.
	 *
	 * @param string                $template Referencia de plantilla del servidor.
	 * @param array<string, string> $variables Valores públicos autorizados.
	 * @throws \InvalidArgumentException Si la plantilla o las variables no están autorizadas.
	 */
	public function render( string $template, array $variables = array() ): string;
}
