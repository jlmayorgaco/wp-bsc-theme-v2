<?php
/**
 * Capacidad opcional de plantillas aprobadas.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Application\Data\DeliveryResult;

/** Solo admite plantillas estáticas previamente autorizadas. */
interface TemplateChannelAdapter extends ChannelAdapter {
	/**
	 * Solicita una plantilla aprobada del canal.
	 *
	 * @param string $account Cuenta empresarial.
	 * @param string $sender Destinatario.
	 * @param string $template Nombre aprobado.
	 */
	public function send_template( string $account, string $sender, string $template ): DeliveryResult;
}
