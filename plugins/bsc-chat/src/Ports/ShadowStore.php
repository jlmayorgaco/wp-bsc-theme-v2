<?php
/**
 * Puerto del registro del modo sombra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Métricas de comparación entre la asesora y el asistente. Nunca guarda un texto. */
interface ShadowStore {
	/** Días que se conserva una fila. */
	public const RETENTION_DAYS = 30;

	/**
	 * Reclama la comparación de una respuesta de asesora. Una segunda llamada con la misma pareja devuelve falso.
	 *
	 * @param string $thread Hilo interno.
	 * @param string $ref Identificador estable de la respuesta de la asesora.
	 * @param string $period Fecha del negocio.
	 * @param int    $now Instante UNIX.
	 */
	public function claim( string $thread, string $ref, string $period, int $now ): bool;

	/**
	 * Cierra una comparación reclamada con sus métricas.
	 *
	 * @param string              $thread Hilo interno.
	 * @param string              $ref Respuesta de la asesora.
	 * @param array<string,mixed> $metrics Métricas con las claves de la tabla.
	 */
	public function finish( string $thread, string $ref, array $metrics ): void;

	/**
	 * Costo de sombra del día, en microdólares.
	 *
	 * @param string $period Fecha del negocio.
	 */
	public function spent( string $period ): int;

	/**
	 * Cuenta y suma por intención y estado en un intervalo [desde, hasta).
	 *
	 * @param int $from Instante UNIX inicial.
	 * @param int $to Instante UNIX final, excluido.
	 * @return list<array<string,mixed>> Filas agrupadas por `intent` y `state`.
	 */
	public function summary( int $from, int $to ): array;
}
