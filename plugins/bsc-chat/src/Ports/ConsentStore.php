<?php
/**
 * Contrato de historial de permisos.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Outreach\Consent;
use SensitiveParameter;

/** Historial restringido al ámbito de una conversación. */
interface ConsentStore {
	/**
	 * Comprueba la versión del hilo bajo bloqueo.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito verificado.
	 * @param int                                                                               $version Versión del hilo.
	 */
	public function assert_version( array $scope, int $version ): void;

	/**
	 * Ejecuta una operación local en la misma transacción.
	 *
	 * @template T
	 * @param callable(): T $operation Operación.
	 * @return T
	 */
	public function transaction( callable $operation ): mixed;

	/**
	 * Lee la última decisión de cada finalidad.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito verificado.
	 * @return list<Consent>
	 */
	public function list( array $scope ): array;

	/**
	 * Bloquea la identidad y lee su última decisión.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito verificado.
	 * @param string                                                                            $purpose Finalidad.
	 */
	public function latest( array $scope, string $purpose ): ?Consent;

	/**
	 * Añade una decisión bajo bloqueo y cancela los trabajos afectados en caso de baja.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito verificado.
	 * @param Consent                                                                           $consent Decisión.
	 * @param string|null                                                                       $evidence Evidencia privada.
	 */
	public function append( array $scope, Consent $consent, #[SensitiveParameter] ?string $evidence ): void;
}
