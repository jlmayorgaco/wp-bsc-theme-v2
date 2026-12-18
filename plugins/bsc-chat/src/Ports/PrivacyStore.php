<?php
/**
 * Persistencia de privacidad.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Solo opera sobre identidades vinculadas y verificadas. */
interface PrivacyStore {
	/**
	 * Exporta una página estable de información del titular.
	 *
	 * @param string $email Correo solicitado.
	 * @param int    $offset Desplazamiento.
	 * @param int    $limit Máximo de filas.
	 * @return list<array{id:string,label:string,value:string}>
	 */
	public function export( string $email, int $offset, int $limit ): array;

	/**
	 * Compacta hasta el límite de identidades verificadas.
	 *
	 * @param string $email Correo solicitado.
	 * @param int    $limit Máximo de identidades.
	 * @return int Identidades compactadas.
	 */
	public function erase( string $email, int $limit ): int;

	/**
	 * Elimina mensajes operativos antiguos de hilos resueltos.
	 *
	 * @param string $before Fecha UTC límite.
	 * @param int    $limit Máximo de mensajes.
	 * @return int Mensajes eliminados.
	 */
	public function prune( string $before, int $limit ): int;
}
