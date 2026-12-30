<?php
/**
 * Lectura de cortes publicitarios.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

interface AdSpendReader {
	/**
	 * Lee y valida un lote completo antes de persistirlo.
	 *
	 * @param string $source Contenido del archivo.
	 * @return array<int,array<string,int|string>> Filas normalizadas sin fecha de sincronización.
	 * @throws \InvalidArgumentException Si el lote es inválido.
	 */
	public function read( string $source ): array;
}
