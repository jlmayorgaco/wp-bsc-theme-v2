<?php
/**
 * Límites y tarifas de clasificación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Importes en microdólares y tarifas por millón de tokens. */
final readonly class GuardBudget {
	/** Reserva máxima por solicitud, en microdólares, cuando el presupuesto es explícito. */
	public const RESERVATION = 10000;

	/** Máximo Flash sin caché. Tarifa de entrada por millón de tokens (microdólares) que se usa mientras no haya otra aprobada. */
	public const INPUT_RATE = 300000;

	/** Tarifa de salida por millón de tokens (microdólares) que se usa mientras no haya otra aprobada. */
	public const OUTPUT_RATE = 1200000;

	/** Un proveedor de pago necesita dos topes explícitos que admitan la reserva mínima. */
	public static function for_provider( ?string $daily, ?string $monthly, DateTimeZone $zone ): ?self {
		if ( null === $monthly || 1 !== preg_match( '/^[1-9][0-9]{0,11}$/D', $monthly ) || (int) $monthly < self::RESERVATION ) {
			return null;
		}
		return self::explicit( $daily, $zone );
	}

	/**
	 * Presupuesto del modelo solo si el tope diario viene configurado de forma explícita.
	 *
	 * Sin un tope diario entero y positivo no hay presupuesto y el módulo no llama al modelo. El tope por conversación
	 * nunca supera al diario.
	 *
	 * @param string|null  $daily_cap Tope diario global en microdólares, tal como lo entrega la configuración.
	 * @param DateTimeZone $zone Zona del reloj de negocio.
	 */
	public static function explicit( ?string $daily_cap, DateTimeZone $zone ): ?self {
		if ( null === $daily_cap || 1 !== preg_match( '/^[1-9][0-9]{0,11}$/D', $daily_cap ) ) {
			return null;
		}
		$daily  = (int) $daily_cap;
		$budget = new self( $daily, min( $daily, 1000000 ), self::RESERVATION, self::INPUT_RATE, self::OUTPUT_RATE, 3, $zone );
		return $budget->enabled() && $budget->reservation <= $daily ? $budget : null;
	}

	/**
	 * Configura los topes y las tarifas en millonésimas de dólar.
	 *
	 * @param int          $daily Tope diario global.
	 * @param int          $thread Tope diario por conversación.
	 * @param int          $reservation Máximo conservador por solicitud.
	 * @param int          $input_rate Tarifa de entrada por millón.
	 * @param int          $output_rate Tarifa de salida por millón.
	 * @param int          $failures Fallos inciertos que suspenden el día.
	 * @param DateTimeZone $zone Zona del reloj de negocio.
	 */
	public function __construct(
		public int $daily,
		public int $thread,
		public int $reservation,
		public int $input_rate,
		public int $output_rate,
		public int $failures,
		private DateTimeZone $zone
	) {}

	/** Comprueba que los límites y tarifas estén configurados. */
	public function enabled(): bool {
		return $this->daily > 0 && $this->thread > 0 && $this->reservation > 0
			&& $this->daily <= 1000000000000 && $this->thread <= 1000000000000
			&& $this->reservation <= 1000000000000 && $this->input_rate > 0
			&& $this->output_rate > 0 && $this->input_rate <= 1000000000
			&& $this->output_rate <= 1000000000 && $this->failures > 0;
	}

	/**
	 * Obtiene la fecha del negocio.
	 *
	 * @param DateTimeImmutable $now Instante del reloj.
	 */
	public function period( DateTimeImmutable $now ): string {
		return $now->setTimezone( $this->zone )->format( 'Y-m-d' );
	}

	/**
	 * Obtiene el mes del negocio (`Y-m`), con la misma zona que el día.
	 *
	 * @param DateTimeImmutable $now Instante del reloj.
	 */
	public function month( DateTimeImmutable $now ): string {
		return $now->setTimezone( $this->zone )->format( 'Y-m' );
	}

	/**
	 * Calcula el costo redondeado hacia arriba.
	 *
	 * @param int $input Tokens de entrada.
	 * @param int $output Tokens de salida.
	 * @throws InvalidArgumentException Si los valores exceden el rango seguro.
	 */
	public function cost( int $input, int $output ): int {
		if ( ! $this->enabled() || $input < 0 || $output < 0 || $input > 1000000 || $output > 1000000 ) {
			throw new InvalidArgumentException( 'invalid_usage' );
		}
		return intdiv( $input * $this->input_rate + $output * $this->output_rate + 999999, 1000000 );
	}
}
