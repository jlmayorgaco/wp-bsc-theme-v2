<?php
/**
 * Contrato de recepción durable.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Registra hechos y su intención de procesamiento juntos. */
interface EventStore {
	/**
	 * Confirma un hecho o devuelve su referencia previamente confirmada.
	 *
	 * @param string $channel     Canal del proveedor.
	 * @param string $account     Cuenta del proveedor.
	 * @param string $provider_id Identificador del hecho en el proveedor.
	 * @param string $kind        Clase del hecho.
	 * @param string $payload     Cuerpo canónico del hecho.
	 * @param string $job_kind    Clase de trabajo solicitado.
	 * @return string Referencia del evento confirmado.
	 * @throws \InvalidArgumentException Si faltan datos o exceden los límites.
	 * @throws \RuntimeException Si hay conflicto o falla la persistencia.
	 */
	public function record( string $channel, string $account, string $provider_id, string $kind, string $payload, string $job_kind ): string;
}
