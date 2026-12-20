<?php
/**
 * Disparador: primera compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach\Triggers;

use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\Trigger;
use InvalidArgumentException;

/** Un solo hecho por persona: su primer pedido pagado. Si ya compró otra vez, el mensaje de bienvenida no tiene sentido. */
final class FirstPurchase implements Trigger {
	/**
	 * Configura la espera.
	 *
	 * @param int $delay_days Días tras el pago (1 a 60).
	 * @throws InvalidArgumentException Si están fuera de rango.
	 */
	public function __construct( private readonly int $delay_days = 2 ) {
		if ( $delay_days < 1 || $delay_days > 60 ) {
			throw new InvalidArgumentException( 'invalid_days' );
		}
	}

	/** Identificador del disparador. */
	public function kind(): string {
		return 'first_purchase';
	}

	/**
	 * Hechos de la persona.
	 *
	 * @param array<string,mixed> $person Persona normalizada.
	 * @param int                 $now Instante UTC.
	 * @return list<array{fact:string,live:bool,due_at:int,reason:string}>
	 */
	public function hits( array $person, int $now ): array {
		if ( array() === $person['purchases'] ) {
			return array();
		}
		$first = $person['purchases'][0];
		$ripe  = $first['paid_at'] + $this->delay_days * 86400;
		$fact  = 'first:' . $first['order_id'];
		if ( count( $person['purchases'] ) > 1 ) {
			return array(
				array(
					'fact'   => $fact,
					'live'   => false,
					'due_at' => $ripe,
					'reason' => 'purchased_again',
				),
			);
		}
		if ( $ripe + self::STALE < $now ) {
			return array(
				array(
					'fact'   => $fact,
					'live'   => false,
					'due_at' => $ripe,
					'reason' => 'expired',
				),
			);
		}
		return array(
			array(
				'fact'   => $fact,
				'live'   => true,
				'due_at' => Campaign::window_start( max( $ripe, $now ) ),
				'reason' => '',
			),
		);
	}
}
