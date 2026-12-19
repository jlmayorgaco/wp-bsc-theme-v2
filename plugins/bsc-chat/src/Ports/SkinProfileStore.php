<?php
/**
 * Contrato del perfil de piel persistente.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Loyalty\SkinProfile;

/** Perfil cifrado por clienta verificada, con control de versión. */
interface SkinProfileStore {
	/**
	 * Lee el estado de la autorización y el perfil de la clienta verificada del ámbito.
	 *
	 * @param array<string,mixed> $scope Ámbito resuelto por el servidor: hilo, equipo, canal, cuenta y clienta.
	 * @return array{revision:int,authorized:bool,policy:string,profile:?SkinProfile}|null Null si el ámbito no es de una clienta verificada.
	 * @throws \RuntimeException Si el contenido no se puede leer o descifrar.
	 */
	public function read( array $scope ): ?array;

	/**
	 * Guarda el perfil y registra la autorización, comprobando la versión.
	 *
	 * @param array<string,mixed> $scope Ámbito resuelto por el servidor.
	 * @param int                 $revision Versión que se quiere modificar, cero para crear.
	 * @param SkinProfile         $profile Perfil validado.
	 * @param string              $policy Versión de la política que aceptó.
	 * @return int|null Nueva versión, o null si el ámbito no es de una clienta verificada.
	 * @throws \BSC\Chat\Application\OperationRejected Con `conflict` si la versión ya cambió.
	 */
	public function save( array $scope, int $revision, SkinProfile $profile, string $policy ): ?int;

	/**
	 * Retira la autorización y vacía el contenido. Repetirlo no cambia nada.
	 *
	 * @param array<string,mixed> $scope Ámbito resuelto por el servidor.
	 * @return int|null Versión vigente, o null si el ámbito no es de una clienta verificada.
	 */
	public function withdraw( array $scope ): ?int;

	/**
	 * Perfil de una titular para la exportación de privacidad. No descifra nada si no hay autorización vigente.
	 *
	 * @param int $customer Cuenta resuelta por OPS02 a partir del correo confirmado.
	 * @return array{revision:int,profile:array{skin:?string,concerns:list<string>,avoid:list<string>,budget:?int}}|null
	 * @throws \RuntimeException Si hay un perfil que no se puede descifrar: la exportación falla en vez de omitirlo.
	 */
	public function export_customer( int $customer ): ?array;

	/**
	 * Borra la fila de una titular dentro de la transacción de privacidad.
	 *
	 * @param int $customer Cuenta resuelta por OPS02.
	 * @return int Filas borradas.
	 */
	public function erase_customer( int $customer ): int;
}
