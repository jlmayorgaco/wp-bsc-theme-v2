<?php
/**
 * Persistencia de campañas y de su audiencia.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Outreach\Campaign;

/**
 * Todas las operaciones están acotadas por el ámbito (`account`, `team`, `channel`): una campaña, una persona o un hilo de otro
 * equipo o cuenta no existen para quien llama. Un miembro es `array{identity_id:string,thread_id:string,customer_id:int}` y,
 * guardado, añade `id`, `campaign_id`, `state` (`pending`, `scheduled`, `skipped`, `sent`, `blocked`, `cancelled`), `reason` y
 * `job_id`. Nunca hay teléfono, correo ni nombre.
 */
interface CampaignStore {
	/**
	 * Ejecuta o se une a la transacción actual, con la campaña serializada frente a otros procesos.
	 *
	 * @param callable $run Operación local breve.
	 */
	public function transaction( callable $run ): mixed;

	/**
	 * Inserta una campaña nueva.
	 *
	 * @param Campaign $campaign Campaña en borrador.
	 * @throws \BSC\Chat\Application\OperationRejected Con `conflict` si el identificador ya existe.
	 */
	public function insert( Campaign $campaign ): void;

	/**
	 * Guarda la campaña con su estado nuevo, solo si la versión guardada es la esperada (control de concurrencia).
	 *
	 * @param Campaign $next Estado nuevo (con la versión ya incrementada).
	 * @param int      $expected_version Versión que se leyó.
	 * @throws \BSC\Chat\Application\OperationRejected Con `conflict` si otro proceso la cambió, o `not_found` si no existe.
	 */
	public function update( Campaign $next, int $expected_version ): void;

	/**
	 * Busca una campaña del ámbito.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Campaña.
	 * @param bool                                       $lock Bloquea la fila para escribir.
	 */
	public function find( array $scope, string $id, bool $lock = false ): ?Campaign;

	/**
	 * Lista las campañas del ámbito, las más recientes primero.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string|null                                $state Filtro por estado.
	 * @param int                                        $limit Máximo (1 a 100).
	 * @return list<Campaign>
	 */
	public function list( array $scope, ?string $state, int $limit ): array;

	/**
	 * Personas a las que HOY se les puede escribir comercialmente por el canal: identidad verificada con cuenta de tienda, hilo
	 * del equipo y última decisión de la finalidad `marketing` en «concedido» con su evidencia. Una baja posterior la excluye.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $limit Máximo de personas.
	 * @param int|null                                   $asked_since Si se da, solo quien escribió desde ese instante UTC.
	 * @param list<string>|null                          $only Si se da, solo estas identidades.
	 * @return list<array{identity_id:string,thread_id:string,customer_id:int}>
	 */
	public function people( array $scope, int $limit, ?int $asked_since = null, ?array $only = null ): array;

	/**
	 * Sustituye la audiencia guardada por la dada. Solo vale mientras la campaña no esté programada.
	 *
	 * @param array{account:int,team:int,channel:string}                       $scope Ámbito.
	 * @param string                                                           $campaign_id Campaña.
	 * @param list<array{identity_id:string,thread_id:string,customer_id:int}> $people Audiencia.
	 * @param int                                                              $now Instante UTC.
	 * @return int Personas guardadas.
	 */
	public function replace_members( array $scope, string $campaign_id, array $people, int $now ): int;

	/**
	 * Personas de la audiencia.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $campaign_id Campaña.
	 * @param string|null                                $state Filtro por estado.
	 * @return list<array<string,mixed>>
	 */
	public function members( array $scope, string $campaign_id, ?string $state = null ): array;

	/**
	 * Cambia el estado de una persona de la audiencia.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $campaign_id Campaña.
	 * @param string                                     $identity_id Identidad.
	 * @param string                                     $state Estado nuevo.
	 * @param string|null                                $reason Motivo (por qué se la dejó fuera, o el resultado de la agenda).
	 * @param string|null                                $job_id Trabajo de la agenda que la contactará.
	 * @param int                                        $now Instante UTC.
	 */
	public function mark_member( array $scope, string $campaign_id, string $identity_id, string $state, ?string $reason, ?string $job_id, int $now ): void;
}
