<?php
/**
 * Escritura atómica de inversión publicitaria.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Compara las unidades de las cuentas y escribe en una única conexión. */
interface AdSpendStore {
	/**
	 * Proporciona unidades vigentes bajo bloqueo y aplica el lote si se aprueba.
	 *
	 * @param list<array<string,int|string>> $rows Filas ya normalizadas.
	 * @param string                         $synced_at Fecha UTC de importación.
	 * @param callable                       $validate Validador de cuentas del caso de uso.
	 * @phpstan-param callable(array<int,array<string,mixed>>):void $validate
	 */
	public function replace( array $rows, string $synced_at, callable $validate ): void;
}
