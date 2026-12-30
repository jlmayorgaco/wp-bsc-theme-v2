<?php
/**
 * Contrato de reservas de trabajos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Las transiciones requieren una reserva vigente. */
interface JobQueue {
	/**
	 * Reserva un trabajo pendiente.
	 *
	 * @param string $job_id Identificador del trabajo.
	 * @return string|null Token de reserva o null si no está disponible.
	 * @throws \RuntimeException Si falla la escritura.
	 */
	public function claim( string $job_id ): ?string;

	/**
	 * Registra la intención de transporte antes de contactar al proveedor.
	 *
	 * @param string $job_id Identificador del trabajo.
	 * @param string $token Token de reserva.
	 * @return bool Si se confirmó la transición.
	 * @throws \RuntimeException Si falla la escritura.
	 */
	public function begin_transport( string $job_id, string $token ): bool;

	/**
	 * Finaliza o reprograma una reserva vigente.
	 *
	 * @param string $job_id Identificador del trabajo.
	 * @param string $token Token de reserva.
	 * @param string $outcome Resultado done, failed, retry o uncertain.
	 * @return bool Si se confirmó la transición.
	 * @throws \RuntimeException Si falla la escritura o el resultado es inválido.
	 */
	public function finish( string $job_id, string $token, string $outcome ): bool;

	/**
	 * Recupera reservas vencidas y aparta transportes ambiguos.
	 *
	 * @return int Cantidad de reservas recuperadas.
	 * @throws \RuntimeException Si falla la escritura.
	 */
	public function recover(): int;
}
