<?php
/**
 * Retiro de los vínculos personales de la analítica (OPS05).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

interface AnalyticsErasure {
	/**
	 * Corta el vínculo entre unos hilos y sus hechos analíticos, sin borrar cobros ni créditos de venta.
	 *
	 * Idempotente: repetir con los mismos hilos no cambia nada. Los hechos conservan su fecha, canal, propósito, producto y
	 * orden; pierden la clave de persona, la sesión, el comprobante y las claves de objeto que permitían volver a la persona.
	 *
	 * @param array $thread_ids UUID de hilos.
	 * @phpstan-param list<string> $thread_ids
	 * @return array{episodes:int,signals:int,touches:int} Filas cambiadas por tabla.
	 * @throws \InvalidArgumentException Si algún identificador no es un UUID.
	 * @throws \RuntimeException Si la escritura falla (el llamador revierte su transacción).
	 */
	public function unlink_threads( array $thread_ids ): array;
}
