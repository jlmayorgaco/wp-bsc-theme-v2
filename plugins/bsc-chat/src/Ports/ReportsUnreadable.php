<?php
/**
 * Aviso de contenido que la privacidad no pudo revisar.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** La implementan los almacenes que pueden omitir contenido ilegible sin detener el borrado. */
interface ReportsUnreadable {
	/**
	 * Eventos que la última operación de borrado no pudo descifrar o interpretar. Quedan sin cambios.
	 *
	 * @return int Cantidad, sin identificar a nadie.
	 */
	public function unreadable(): int;
}
