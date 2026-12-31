<?php
/**
 * Persistencia de privacidad por finalidad (DAT01).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/**
 * Exporta y borra los datos del chat de una finalidad, solo sobre identidades vinculadas y verificadas de la cuenta.
 *
 * Finalidades: `venta`, `seguimiento` (seguimiento comercial) y `analitica`. La atención es el borrador completo de OPS02.
 */
interface PurposeStore {
	/**
	 * Exporta una página estable de la finalidad.
	 *
	 * @param string $email Correo confirmado.
	 * @param string $purpose Finalidad.
	 * @param int    $offset Desplazamiento.
	 * @param int    $limit Máximo de filas.
	 * @return list<array{id:string,label:string,value:string}>
	 */
	public function export( string $email, string $purpose, int $offset, int $limit ): array;

	/**
	 * Borra o anonimiza la finalidad en un lote de identidades. Repetirlo no cambia nada más.
	 *
	 * @param string $email Correo confirmado.
	 * @param string $purpose Finalidad.
	 * @param int    $offset Primera identidad del lote (las identidades conservan su cuenta).
	 * @param int    $limit Máximo de identidades.
	 * @return array{identities:int,changed:int,retained:int} Identidades del lote, filas cambiadas y filas conservadas por obligación legal.
	 */
	public function erase( string $email, string $purpose, int $offset, int $limit ): array;

	/**
	 * Retira el vínculo entre las identidades de canal y la cuenta, sin tocar pedidos.
	 *
	 * @param string $email Correo confirmado.
	 * @param int    $limit Máximo de identidades.
	 * @return int Identidades desvinculadas.
	 */
	public function unlink( string $email, int $limit ): int;
}
