<?php
/**
 * Contrato de configuración versionada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

interface ConfigStore {
	/**
	 * Lista versiones del ámbito.
	 *
	 * @param string $scope Datos de scope.
	 * @param ?int   $before Datos de before.
	 * @param int    $limit Datos de limit.
	 * @return array<string,mixed> Resultado público.
	 */
	public function versions( string $scope, ?int $before, int $limit ): array;

	/**
	 * Lee una versión del ámbito.
	 *
	 * @param string $scope Datos de scope.
	 * @param int    $version Datos de version.
	 * @return array<string,mixed> Resultado público.
	 */
	public function get( string $scope, int $version ): array;

	/**
	 * Guarda un borrador basado en la versión activa.
	 *
	 * @param string              $scope Datos de scope.
	 * @param int                 $actor Datos de actor.
	 * @param array<string,mixed> $config Datos de config.
	 * @return array<string,mixed> Resultado público.
	 */
	public function draft( string $scope, int $actor, array $config ): array;

	/**
	 * Publica el borrador si su base sigue vigente.
	 *
	 * @param string $scope Datos de scope.
	 * @param int    $actor Datos de actor.
	 * @param int    $draft Datos de draft.
	 * @param int    $expected Datos de expected.
	 * @return array<string,mixed> Resultado público.
	 */
	public function publish( string $scope, int $actor, int $draft, int $expected ): array;
}
