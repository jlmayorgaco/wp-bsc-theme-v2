<?php
/**
 * Puerto de las salidas de una persona que un canal solo admite fuera de la ventana ordinaria.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Application\Data\DeliveryResult;

/**
 * Instagram: respuesta humana tras las 24 h (etiqueta `HUMAN_AGENT`) y respuesta privada a un comentario.
 *
 * La política del canal decide antes si procede (autor humano, opción encendida, plazo). El adaptador solo da forma a la petición
 * y vuelve a negarse si su propia configuración no lo permite.
 */
interface HumanAgentChannelAdapter extends ChannelAdapter {
	/**
	 * Envía el texto de una persona con la etiqueta de agente humano.
	 *
	 * @param string $account Cuenta profesional.
	 * @param string $sender Destinatario del canal.
	 * @param string $body Texto escrito por la persona.
	 */
	public function send_as_human_agent( string $account, string $sender, string $body ): DeliveryResult;

	/**
	 * Envía la respuesta privada a un comentario.
	 *
	 * @param string $account Cuenta profesional.
	 * @param string $comment_id Comentario que se contesta.
	 * @param string $body Texto escrito por la persona.
	 */
	public function reply_privately( string $account, string $comment_id, string $body ): DeliveryResult;
}
