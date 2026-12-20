<?php
/**
 * Disparador: compró hace N días.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach\Triggers;

use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\Trigger;
use InvalidArgumentException;

/** Un hecho por pedido pagado; una compra posterior lo deja sin efecto (la clienta ya volvió). */
final class BoughtDaysAgo implements Trigger {
	/**
	 * Configura los días.
	 *
	 * @param int $days Días desde el pago (1 a 730).
	 * @throws InvalidArgumentException Si están fuera de rango.
	 */
	public function __construct( private readonly int $days = 30 ) {
		if ( $days < 1 || $days > 730 ) {
			throw new InvalidArgumentException( 'invalid_days' );
		}
	}

	/** Identificador del disparador. */
	public function kind(): string {
		return 'bought_days_ago';
	}

	/**
	 * Hechos de la persona.
	 *
	 * @param array<string,mixed> $person Persona normalizada.
	 * @param int                 $now Instante UTC.
	 * @return list<array{fact:string,live:bool,due_at:int,reason:string}>
	 */
	public function hits( array $person, int $now ): array {
		$out       = array();
		$purchases = $person['purchases'];
		$last      = count( $purchases ) > 0 ? $purchases[ count( $purchases ) - 1 ]['paid_at'] : 0;
		foreach ( $purchases as $purchase ) {
			$ripe = $purchase['paid_at'] + $this->days * 86400;
			if ( $ripe + self::STALE + 30 * 86400 < $now ) {
				continue; // Nada pendiente puede quedar de un hecho tan viejo.
			}
			$fact = 'order:' . $purchase['order_id'];
			if ( $purchase['paid_at'] < $last ) {
				$out[] = array(
					'fact'   => $fact,
					'live'   => false,
					'due_at' => $ripe,
					'reason' => 'purchased_again',
				);
			} elseif ( $ripe + self::STALE < $now ) {
				$out[] = array(
					'fact'   => $fact,
					'live'   => false,
					'due_at' => $ripe,
					'reason' => 'expired',
				);
			} else {
				$out[] = array(
					'fact'   => $fact,
					'live'   => true,
					'due_at' => Campaign::window_start( max( $ripe, $now ) ),
					'reason' => '',
				);
			}
		}
		return $out;
	}
}
