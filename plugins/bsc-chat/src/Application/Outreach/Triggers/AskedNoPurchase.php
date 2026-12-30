<?php
/**
 * Disparador: preguntó o cotizó y no compró.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach\Triggers;

use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\Trigger;

/**
 * Sale entre 20 y 23 horas después del último mensaje de la clienta: dentro de la ventana de 24 horas de WhatsApp y dentro del
 * horario permitido. Si esa franja cae entera fuera de horario no sale (`hours_closed`); nunca se aplaza más allá de la ventana.
 * Solo si el hilo no está con una asesora, y una compra posterior a la consulta (`paid_at >= asked.at`) lo cancela.
 */
final class AskedNoPurchase implements Trigger {
	/** Inicio de la franja, en segundos tras el último mensaje. */
	public const FROM = 72000;
	/** Fin de la franja, en segundos tras el último mensaje. */
	public const TO = 82800;

	/** Identificador del disparador. */
	public function kind(): string {
		return 'asked_no_purchase';
	}

	/**
	 * Hechos de la persona.
	 *
	 * @param array<string,mixed> $person Persona normalizada.
	 * @param int                 $now Instante UTC.
	 * @return list<array{fact:string,live:bool,due_at:int,reason:string}>
	 */
	public function hits( array $person, int $now ): array {
		$asked   = $person['asked'];
		$inbound = $person['last_inbound_at'];
		if ( null === $asked ) {
			return array();
		}
		$fact   = 'asked:' . $asked['id'];
		$reason = '';
		$due    = 0;
		if ( null === $inbound || $inbound < $asked['at'] ) {
			$reason = 'bad_facts';
		} else {
			$due = Campaign::window_start( max( $inbound + self::FROM, $now ) );
			foreach ( $person['purchases'] as $purchase ) {
				if ( $purchase['paid_at'] >= $asked['at'] ) {
					$reason = 'purchased';
				}
			}
			if ( '' === $reason && true === $person['assigned'] ) {
				$reason = 'assigned';
			} elseif ( '' === $reason && $now > $inbound + self::TO ) {
				$reason = 'window_closed';
			} elseif ( '' === $reason && $due > $inbound + self::TO ) {
				$reason = 'hours_closed';
			}
		}
		return array(
			array(
				'fact'   => $fact,
				'live'   => '' === $reason,
				'due_at' => $due,
				'reason' => $reason,
			),
		);
	}
}
