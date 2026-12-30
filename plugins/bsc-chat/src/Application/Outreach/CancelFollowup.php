<?php
/**
 * Cancelación de trabajos pendientes.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\FollowupStore;

/** Cancela antes de que el transporte reclame el trabajo. */
final readonly class CancelFollowup {
	/**
	 * Recibe el almacén de la agenda.
	 *
	 * @param FollowupStore $store Agenda.
	 */
	public function __construct( private FollowupStore $store ) {}

	/**
	 * Cancela un trabajo autorizado sin repetir efectos.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado.
	 * @param string                                     $id Trabajo.
	 * @param int                                        $version Versión observada.
	 * @return array<string,mixed> Trabajo cancelado.
	 * @throws OperationRejected Si no existe o ya salió.
	 */
	public function handle( array $scope, string $id, int $version ): array {
		return $this->store->transaction(
			function () use ( $scope, $id, $version ): array {
				$job = $this->store->find( $scope, $id );
				if ( null === $job ) {
					throw new OperationRejected( 'not_found' );
				}
				if ( 'cancelled' === ( $job['status'] ?? null ) ) {
					return $job;
				}
				if ( ( $job['version'] ?? null ) !== $version ) {
					throw new OperationRejected( 'conflict' );
				}
				if ( ! in_array( $job['status'] ?? null, array( 'scheduled', 'held', 'blocked' ), true ) ) {
					throw new OperationRejected( 'conflict' );
				}
				$job['status']  = 'cancelled';
				$job['reason']  = 'cancelled_by_operator';
				$job['version'] = (int) $job['version'] + 1;
				$this->store->save_job( $scope, $job );
				return $job;
			}
		);
	}
}
