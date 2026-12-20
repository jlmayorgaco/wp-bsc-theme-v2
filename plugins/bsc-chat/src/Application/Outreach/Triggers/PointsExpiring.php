<?php
/**
 * Disparador: puntos por vencer.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach\Triggers;

use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\Trigger;
use InvalidArgumentException;

/**
 * El hecho es la fecha de vencimiento (`points:<expires_at>`). Avisa N días antes; sin saldo, o ya vencidos, no vale. El lector de
 * hechos debe devolver `points` también con saldo cero para que un canje cancele el aviso ya agendado.
 */
final class PointsExpiring implements Trigger {
	/**
	 * Configura la antelación.
	 *
	 * @param int $days Días de antelación (1 a 90).
	 * @throws InvalidArgumentException Si están fuera de rango.
	 */
	public function __construct( private readonly int $days = 14 ) {
		if ( $days < 1 || $days > 90 ) {
			throw new InvalidArgumentException( 'invalid_days' );
		}
	}

	/** Identificador del disparador. */
	public function kind(): string {
		return 'points_expiring';
	}

	/**
	 * Hechos de la persona.
	 *
	 * @param array<string,mixed> $person Persona normalizada.
	 * @param int                 $now Instante UTC.
	 * @return list<array{fact:string,live:bool,due_at:int,reason:string}>
	 */
	public function hits( array $person, int $now ): array {
		if ( null === $person['points'] ) {
			return array();
		}
		$expires = $person['points']['expires_at'];
		$fact    = 'points:' . $expires;
		$notify  = $expires - $this->days * 86400;
		$reason  = '';
		$due     = Campaign::window_start( max( $notify, $now ) );
		if ( $person['points']['balance'] < 1 ) {
			$reason = 'no_points';
		} elseif ( $expires <= $now ) {
			$reason = 'expired';
		} elseif ( $due >= $expires ) {
			$reason = 'hours_closed';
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
