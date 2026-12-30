<?php
/**
 * Envío de mensajes enriquecidos ya codificados.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Application\Data\DeliveryResult;

/** CAN06: un transporte que sabe enviar la carga que produce el codificador enriquecido (botones, tarjeta o texto numerado). */
interface RichChannelAdapter extends ChannelAdapter {
	/**
	 * Envía los fragmentos de un mensaje enriquecido a un destinatario. Si un fragmento posterior no sale tras salir el primero, el
	 * resultado es incierto y nunca se repite a ciegas: repetirlo duplicaría el primero.
	 *
	 * @param string              $account Cuenta empresarial.
	 * @param string              $sender Destinatario del canal.
	 * @param array<string,mixed> $encoded Resultado de `RichEncoder::encode` (`kind` y `messages`).
	 * @throws \InvalidArgumentException Si la carga no tiene la forma esperada.
	 */
	public function send_rich( string $account, string $sender, array $encoded ): DeliveryResult;
}
