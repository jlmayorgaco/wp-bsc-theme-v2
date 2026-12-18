<?php
/**
 * Contrato de canal.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Data\DeliveryResult;
use InvalidArgumentException;

/** Normaliza eventos y solicita entregas para una cuenta. */
interface ChannelAdapter {
	/**
	 * Normaliza un evento de esquema conocido.
	 *
	 * @param array<string,mixed> $data Datos del evento.
	 * @throws InvalidArgumentException Si el esquema es inválido.
	 */
	public function normalize( array $data ): InboundEvent;

	/**
	 * Solicita la entrega de texto al remitente de una cuenta.
	 *
	 * @param string $account Cuenta empresarial.
	 * @param string $sender Destinatario del canal.
	 * @param string $body Texto de salida.
	 * @throws InvalidArgumentException Si la entrada es inválida.
	 */
	public function send( string $account, string $sender, string $body ): DeliveryResult;
}
