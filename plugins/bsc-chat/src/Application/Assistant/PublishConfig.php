<?php
/**
 * Publica una versión mediante comparación de versión.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\ConfigStore;

/** Publica borradores mediante CAS. */
final readonly class PublishConfig {
	/**
	 * Recibe el almacén de versiones.
	 *
	 * @param ConfigStore $store Configuración por cuenta, equipo y canal.
	 */
	public function __construct( private ConfigStore $store ) {}

	/**
	 * Publica el borrador si la revisión activa sigue vigente.
	 *
	 * @param string $scope Ámbito de cuenta, equipo y canal.
	 * @param int    $actor Usuario con permiso de configuración.
	 * @param int    $draft Versión del borrador.
	 * @param int    $expected Versión publicada al abrir el borrador.
	 * @return array<string,mixed> Resultado público.
	 * @throws OperationRejected Si las entradas o la revisión solicitada no son válidas.
	 */
	public function handle( string $scope, int $actor, int $draft, int $expected ): array {
		if ( min( $actor, $draft, $expected ) < 1 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $this->store->publish( $scope, $actor, $draft, $expected );
	}
}
