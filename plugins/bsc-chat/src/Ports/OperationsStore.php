<?php
/**
 * Estado operativo persistente por ámbito.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Lee métricas y modifica la pausa mediante comparación de versión. */
interface OperationsStore {
	/**
	 * Consulta el interruptor vigente para el canal.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @return array{version:int,paused:bool,checked_at:string}
	 */
	public function state( int $account, int $team, string $channel ): array;

	/**
	 * Calcula la demora y los casos que requieren revisión.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @return array{queue_lag_seconds:int,failed_jobs:int,review:bool,connected:bool,inbound:bool,checked_at:string}
	 */
	public function metrics( int $account, int $team, string $channel ): array;

	/**
	 * Guarda el cambio y su auditoría bajo la versión esperada.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @param int    $version Versión esperada.
	 * @param bool   $paused Pausa solicitada.
	 * @param int    $actor Usuario autenticado.
	 */
	public function pause( int $account, int $team, string $channel, int $version, bool $paused, int $actor ): int;
}
