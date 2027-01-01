<?php
/**
 * Edición del contenido de una campaña.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Outreach\Campaign;

/**
 * Aparte de {@see CampaignStore::update()}, que solo mueve el estado: editar y reprogramar cambian nombre, segmento, texto o
 * salida. Es un puerto distinto para no obligar a quien solo programa a implementar la edición.
 */
interface CampaignEditor {
	/**
	 * Guarda contenido, salida y estado, solo si la versión guardada es la esperada.
	 *
	 * @param Campaign $next Campaña nueva (con la versión ya incrementada).
	 * @param int      $expected_version Versión leída.
	 * @throws \BSC\Chat\Application\OperationRejected Con `conflict` si otro proceso la cambió, o `not_found` si no existe.
	 */
	public function revise( Campaign $next, int $expected_version ): void;
}
