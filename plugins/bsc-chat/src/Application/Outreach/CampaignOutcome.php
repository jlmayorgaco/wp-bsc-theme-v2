<?php
/**
 * Resultados de una campaña programada, sin inventar datos (OPS05).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\ControlGroup;
use BSC\Chat\Ports\CampaignStore;
use BSC\Chat\Ports\Clock;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Reúne la audiencia armada, los envíos asentados y las compras pagadas de esas personas, y se lo da a `CampaignResults`.
 *
 * Solo cuenta lo que existe:
 * - La audiencia es la de la campaña menos quien quedó fuera al programar (`skipped`). Sin audiencia armada no hay cifras:
 *   `reason = no_audience` y los grupos van en null, nunca en cero.
 * - Hoy ninguna campaña reserva grupo de control al programar (MKT10 no está enlazado al envío), así que se usa un reparto con
 *   cero puntos base: todos quedan en «tratados» y el control sale vacío. Ninguna cifra de «aumento» se calcula sin control.
 * - La ventana de atribución es de `$days` días desde la hora de salida. Una campaña que aún no salió no tiene compras posibles.
 * - Los importes son enteros en unidad menor, tal como los entrega la fuente. No hay reembolsos descontados.
 */
final class CampaignOutcome {
	/** Días de la ventana de atribución. */
	public const WINDOW_DAYS = 30;

	/**
	 * Compras de unas cuentas en una ventana.
	 *
	 * @var Closure
	 */
	private Closure $purchases;

	/**
	 * Recibe los puertos y la fuente de compras.
	 *
	 * @param CampaignStore   $store Campañas.
	 * @param CampaignResults $results Cálculo.
	 * @param ControlGroup    $control Reparto aplicado al enviar (hoy sin control).
	 * @param Clock           $clock Reloj UTC.
	 * @param callable        $purchases `fn( list<int> $customers, int $start, int $end ): list<array{customer:int,order:string,amount:int,at:int}>`.
	 */
	public function __construct(
		private readonly CampaignStore $store,
		private readonly CampaignResults $results,
		private readonly ControlGroup $control,
		private readonly Clock $clock,
		callable $purchases
	) {
		$this->purchases = Closure::fromCallable( $purchases );
	}

	/**
	 * Resultados de una campaña.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $campaign_id Campaña.
	 * @return array<string,mixed>
	 * @throws OperationRejected `not_found` o `unavailable` (la fuente de compras falló).
	 */
	public function handle( array $scope, string $campaign_id ): array {
		$campaign = $this->store->find( $scope, $campaign_id );
		if ( null === $campaign ) {
			throw new OperationRejected( 'not_found' );
		}
		$people = array();
		$sent   = array();
		$owner  = array();
		foreach ( $this->store->members( $scope, $campaign->id ) as $member ) {
			if ( 'skipped' === $member['state'] ) {
				continue;
			}
			$people[]                        = $member['identity_id'];
			$owner[ $member['customer_id'] ] = $owner[ $member['customer_id'] ] ?? $member['identity_id'];
			if ( 'sent' === $member['state'] ) {
				$sent[] = $member['identity_id'];
			}
		}
		if ( array() === $people ) {
			return $this->empty( $campaign, 'no_audience' );
		}
		$now   = $this->clock->now()->getTimestamp();
		$start = $campaign->send_at;
		if ( $now < $start || ! in_array( $campaign->state, array( Campaign::SCHEDULED, Campaign::COMPLETED ), true ) ) {
			return $this->empty( $campaign, 'not_started' );
		}
		try {
			$bought = ( $this->purchases )( array_keys( $owner ), $start, $start + self::WINDOW_DAYS * 86400 );
		} catch ( Throwable ) {
			throw new OperationRejected( 'unavailable' );
		}
		$purchases = array();
		foreach ( is_array( $bought ) ? $bought : array() as $row ) {
			$person = is_array( $row ) && is_int( $row['customer'] ?? null ) ? ( $owner[ $row['customer'] ] ?? null ) : null;
			if ( null !== $person ) {
				$purchases[] = array(
					'person' => $person,
					'order'  => $row['order'] ?? null,
					'amount' => $row['amount'] ?? null,
					'at'     => $row['at'] ?? null,
				);
			}
		}
		try {
			$data = $this->results->compute( $campaign->id, $people, $purchases, $sent, $start, self::WINDOW_DAYS, $this->control );
		} catch ( InvalidArgumentException ) {
			throw new OperationRejected( 'unavailable' );
		}
		$data['window']       = array(
			'from' => gmdate( 'Y-m-d\TH:i:s\Z', $start ),
			'days' => self::WINDOW_DAYS,
		);
		$data['control_held'] = false;
		return $data;
	}

	/**
	 * Respuesta sin cifras: los grupos y el aumento van en null para que nadie los lea como cero.
	 *
	 * @param Campaign $campaign Campaña.
	 * @param string   $reason Motivo.
	 * @return array<string,mixed>
	 */
	private function empty( Campaign $campaign, string $reason ): array {
		return array(
			'campaign'     => $campaign->id,
			'groups'       => null,
			'lift'         => null,
			'z'            => null,
			'significant'  => null,
			'reason'       => $reason,
			'contaminated' => false,
			'ignored'      => null,
			'control_held' => false,
		);
	}
}
