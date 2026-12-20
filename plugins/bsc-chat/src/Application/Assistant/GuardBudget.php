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
