<?php
/**
 * Disparador: lleva N días sin comprar.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach\Triggers;

use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\Trigger;
use InvalidArgumentException;

/**
 * El hecho es «la última compra fue el pedido X»: se agenda al comprar, para N días después, y una compra nueva cambia el hecho
 * (el viejo se devuelve sin efecto para cancelar su trabajo). Quien nunca compró no entra: no está inactiva, es un contacto frío.
 */
final class Inactive implements Trigger {
	/**
	 * Configura los días.
	 *
	 * @param int $days Días sin comprar (1 a 730).
	 * @throws InvalidArgumentException Si están fuera de rango.
	 */
	public function __construct( private readonly int $days = 90 ) {
		if ( $days < 1 || $days > 730 ) {
			throw new InvalidArgumentException( 'invalid_days' );
		}
	}

	/** Identificador del disparador. */
	public function kind(): string {
		return 'inactive';
	}

	/**
	 * Hechos de la persona.
	 *
	 * @param array<string,mixed> $person Persona normalizada.
	 * @param int                 $now Instante UTC.
	 * @return list<array{fact:string,live:bool,due_at:int,reason:string}>
	 */
	public function hits( array $person, int $now ): array {
		$purchases = $person['purchases'];
		$count     = count( $purchases );
		if ( 0 === $count ) {
			return array();
		}
		$out  = array();
		$last = $purchases[ $count - 1 ];
		$ripe = $last['paid_at'] + $this->days * 86400;
		if ( $count > 1 ) {
			$previous = $purchases[ $count - 2 ];
			$out[]    = array(
				'fact'   => 'since:' . $previous['order_id'],
				'live'   => false,
				'due_at' => $previous['paid_at'] + $this->days * 86400,
				'reason' => 'purchased_again',
			);
		}
		$stale = $ripe + self::STALE < $now;
		$out[] = array(
			'fact'   => 'since:' . $last['order_id'],
			'live'   => ! $stale,
			'due_at' => $stale ? $ripe : Campaign::window_start( max( $ripe, $now ) ),
			'reason' => $stale ? 'expired' : '',
		);
		return $out;
	}
}
