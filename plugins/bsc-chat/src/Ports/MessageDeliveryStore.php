<?php
/**
 * Reserva y registro de una entrega.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Application\Data\DeliveryResult;

/** Almacén que arbitra entre trabajadores y recibos. */
interface MessageDeliveryStore {
	/**
	 * Reserva el mensaje para una sola entrega.
	 *
	 * @param string                                $job_id Trabajo reservado por el trabajador.
	 * @param callable(MessageDeliveryContext):bool $authorize Autorización vigente.
	 * @return MessageDeliveryContext|null Contexto confirmado para transporte.
	 */
	public function start( string $job_id, callable $authorize ): ?MessageDeliveryContext;

	/**
	 * Registra el resultado sin reenviar el mensaje.
	 *
	 * @param string             $job_id Trabajo.
	 * @param DeliveryResult     $result Resultado sin cuerpo.
	 * @param \DateTimeImmutable $at Fecha UTC.
	 */
	public function record( string $job_id, DeliveryResult $result, \DateTimeImmutable $at ): void;
}
