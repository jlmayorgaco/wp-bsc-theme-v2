<?php
/**
 * Retirada inmediata de autorización.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Domain\Outreach\Consent;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConsentStore;
use BSC\Chat\Application\OperationRejected;

/** La baja funciona sin clasificador y sin depender del estado del hilo. */
final class WithdrawConsent {
	/**
	 * Recibe el historial y el reloj.
	 *
	 * @param ConsentStore $store Historial.
	 * @param Clock        $clock Reloj.
	 */
	public function __construct( private readonly ConsentStore $store, private readonly Clock $clock ) {}

	/**
	 * Retira las finalidades que cubre el alcance de una baja.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito verificado.
	 * @param string                                                                            $retire `all` retira marketing y avisos del pedido; `marketing` conserva los avisos del pedido.
	 * @param int                                                                               $version Versión del hilo observada.
	 * @return list<Consent> Decisión vigente por finalidad.
	 * @throws OperationRejected Si la versión cambió.
	 */
	public function handle_scope( array $scope, string $retire, int $version ): array {
		$out = array();
		foreach ( 'marketing' === $retire ? array( 'marketing' ) : array( 'marketing', 'order_updates' ) as $purpose ) {
			$out[] = $this->handle( $scope, $purpose, $version );
		}
		return $out;
	}

	/**
	 * Retira la finalidad en el canal de la identidad.
	 *
	 * @param array{thread_id:string,identity_id:string,account:string,channel:string,team:int} $scope Ámbito verificado.
	 * @param string                                                                            $purpose Finalidad solicitada.
	 * @param int                                                                               $version Versión del hilo observada.
	 * @throws OperationRejected Si la versión cambió.
	 */
	public function handle( array $scope, string $purpose, int $version ): Consent {
		return $this->store->transaction(
			function () use ( $scope, $purpose, $version ): Consent {
				$this->store->assert_version( $scope, $version );
				$last = $this->store->latest( $scope, $purpose );
				if ( null !== $last && 'withdrawn' === $last->state ) {
					return $last;
				}
				$next = new Consent( $scope['identity_id'], $scope['channel'], $purpose, ( $last->version ?? 0 ) + 1, 'withdrawn', 'privacy_request', $last->policy_version ?? 'unrecorded', $this->clock->now() );
				$this->store->append( $scope, $next, null );
				return $next;
			}
		);
	}
}
