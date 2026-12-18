<?php
/**
 * Contrato para lotes de canal verificados.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\DeliveryResult;

/** Entrada por lote y salida de texto previamente autorizada. */
interface BatchAdapter {
	/**
	 * Normaliza los eventos de las cuentas configuradas tras comprobar la firma.
	 *
	 * @param array<string,mixed> $batch Lote verificado.
	 * @return list<ChannelEvent>
	 * @throws \InvalidArgumentException Ante un lote inválido.
	 */
	public function parse( array $batch ): array;

	/**
	 * Solicita el envío de un mensaje autorizado por la política del canal.
	 *
	 * @param string $account Cuenta configurada.
	 * @param string $sender  Identificador del destinatario.
	 * @param string $body    Texto aprobado.
	 */
	public function send( string $account, string $sender, string $body ): DeliveryResult;
}
