<?php
/**
 * Consulta el historial de configuración.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\ConfigStore;

/** Consulta versiones de configuración. */
final readonly class ConfigQueries {
	/**
	 * Recibe el almacén de versiones.
	 *
	 * @param ConfigStore $store Configuración por cuenta, equipo y canal.
	 */
	public function __construct( private ConfigStore $store ) {}

	/**
	 * Lista versiones del ámbito.
	 *
	 * @param string $scope Ámbito de cuenta, equipo y canal.
	 * @param ?int   $before Límite exclusivo de la página.
	 * @param int    $limit Número máximo de versiones.
	 * @return array<string,mixed> Resultado público.
	 * @throws OperationRejected Si las entradas o la revisión solicitada no son válidas.
	 */
	public function versions( string $scope, ?int $before = null, int $limit = 25 ): array {
		if ( $limit < 1 || $limit > 50 || ( null !== $before && $before < 1 ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $this->store->versions( $scope, $before, $limit );
	}
}
