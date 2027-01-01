<?php
/**
 * Campañas detenidas con envíos por conciliar.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/**
 * Aparte de {@see CampaignStore::list()}, que devuelve las más recientes de un estado: lo incierto de una campaña pausada o
 * cancelada se concilia aunque sea antigua, así que aquí se filtra por lo que queda pendiente y no se recorta.
 */
interface CampaignBacklog {
	/**
	 * Campañas en pausa o canceladas que aún tienen personas en `scheduled`.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @return list<string> Identificadores de campaña.
	 */
	public function unsettled( array $scope ): array;
}
