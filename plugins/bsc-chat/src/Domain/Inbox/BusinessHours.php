<?php
/**
 * Horario hábil del equipo y tiempo hábil transcurrido (OPS10).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Une los tramos de las personas disponibles y descuenta los festivos de la zona de la tienda.
 *
 * Cada tramo se interpreta en la zona de su persona; el festivo se decide por la fecha en la zona de la tienda. Dos tramos
 * que se solapan cuentan una sola vez. Es cálculo puro: no lee reloj, base de datos ni red.
 */
final class BusinessHours {
	/** Zona donde opera la tienda: define qué día es festivo. */
	public const ZONE = 'America/Bogota';

	/** Días que se recorren como máximo; una espera mayor queda sin cifra hábil. */
	private const MAX_DAYS = 93;

	/**
	 * Fija los horarios y el calendario.
	 *
	 * @param list<Shift>  $shifts Horarios del equipo.
	 * @param Closure|null $holiday Si una fecha es festiva: (DateTimeImmutable en la zona de la tienda) => bool.
	 */
	public function __construct( private readonly array $shifts, private readonly ?Closure $holiday = null ) {}

	/**
	 * Segundos hábiles entre dos instantes.
	 *
	 * @param int $from Inicio, segundos Unix.
	 * @param int $to Fin, segundos Unix.
	 * @return int|null Nulo si no hay ningún horario disponible con que medir o el intervalo es demasiado largo.
	 */
	public function seconds( int $from, int $to ): ?int {
		$shifts = array_filter( $this->shifts, static fn( Shift $shift ): bool => $shift->available && array() !== $shift->windows );
		if ( array() === $shifts || $to - $from > self::MAX_DAYS * 86400 ) {
			return null;
		}
		if ( $to <= $from ) {
			return 0;
		}
		$spans = array();
		foreach ( $shifts as $shift ) {
			$zone = new DateTimeZone( $shift->timezone );
			$day  = ( new DateTimeImmutable( '@' . $from ) )->setTimezone( $zone )->setTime( 0, 0 );
			$last = ( new DateTimeImmutable( '@' . $to ) )->setTimezone( $zone );
			for ( ; $day <= $last; $day = $day->modify( '+1 day' )->setTime( 0, 0 ) ) {
				foreach ( $shift->windows as $window ) {
					if ( (int) $day->format( 'N' ) !== $window['day'] ) {
						continue;
					}
					$start = max( $from, $day->setTime( intdiv( $window['start'], 60 ), $window['start'] % 60 )->getTimestamp() );
					$end   = min( $to, $day->setTime( intdiv( $window['end'], 60 ), $window['end'] % 60 )->getTimestamp() );
					if ( $end > $start ) {
						$spans[] = array( $start, $end );
					}
				}
			}
		}
		sort( $spans );
		$total = 0;
		$open  = null;
		foreach ( $spans as $span ) {
			if ( null !== $open && $span[0] <= $open[1] ) {
				$open[1] = max( $open[1], $span[1] );
				continue;
			}
			if ( null !== $open ) {
				$total += $this->working( $open[0], $open[1] );
			}
			$open = $span;
		}
		return null === $open ? $total : $total + $this->working( $open[0], $open[1] );
	}

	/**
	 * Descuenta de un tramo las horas que caen en festivo.
	 *
	 * @param int $from Inicio.
	 * @param int $to Fin.
	 */
	private function working( int $from, int $to ): int {
		if ( null === $this->holiday ) {
			return $to - $from;
		}
		$zone  = new DateTimeZone( self::ZONE );
		$total = 0;
		while ( $from < $to ) {
			$local = ( new DateTimeImmutable( '@' . $from ) )->setTimezone( $zone );
			$next  = min( $to, $local->setTime( 0, 0 )->modify( '+1 day' )->getTimestamp() );
			if ( true !== ( $this->holiday )( $local ) ) {
				$total += $next - $from;
			}
			$from = $next;
		}
		return $total;
	}
}
