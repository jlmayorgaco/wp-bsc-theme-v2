<?php
/**
 * Puerto de reservas de clasificación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Registro durable de reservas y conciliaciones sin mensajes. */
interface UsageStore {
	/**
	 * Reserva una sola vez bajo límites diarios y por conversación.
	 *
	 * @param string $thread Identificador interno de conversación.
	 * @param string $request Identificador estable del intento.
	 * @param string $period Fecha del negocio.
	 * @param int    $amount Reserva en microdólares.
	 * @param int    $daily Límite diario.
	 * @param int    $limit Límite por conversación.
	 * @param int    $failures Umbral de fallos inciertos.
	 */
	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool;

	/**
	 * Concilia una reserva. Un costo nulo conserva la reserva completa.
	 *
	 * @param string   $thread Conversación.
	 * @param string   $request Intento reservado.
	 * @param int|null $cost Costo conocido o nulo si es incierto.
	 * @param int|null $input Tokens de entrada comprobados.
	 * @param int|null $output Tokens de salida comprobados.
	 * @param int      $latency Duración en milisegundos.
	 * @param string   $model Identificador del modelo.
	 * @param string   $version Versión del contrato.
	 * @param bool     $failed Fallo del proveedor o respuesta inválida.
	 */
	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void;
}
