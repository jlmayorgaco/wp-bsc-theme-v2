<?php
/**
 * Persistencia de solicitudes de reposición.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);
namespace BSC\Chat\Ports;

/** Comparte transacción y bloqueo con la agenda. */
interface RestockStore {
	/**
	 * Serializa la operación con la agenda de contactos.
	 *
	 * @param callable $run Operación atómica.
	 */
	public function transaction( callable $run ): mixed;
	/**
	 * Obtiene la suscripción en su ámbito original.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Identificador de la solicitud.
	 * @return array<string,mixed>|null
	 */
	public function find( array $scope, string $id ): ?array;
	/**
	 * Guarda la solicitud cifrada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param array<string,mixed>                        $watch Suscripción de la variante.
	 */
	public function save( array $scope, array $watch ): void;
}
