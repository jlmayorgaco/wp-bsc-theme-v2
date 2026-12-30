<?php
/**
 * Festivos de Colombia.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use DateTimeImmutable;
use DateTimeZone;

/** Calendario de festivos, determinista y sin red. Lo comparten el traspaso a asesora y el chat web fuera de horario. */
final class ColombianHolidays {
	/**
	 * Indica si el día local es festivo en Colombia.
	 *
	 * @param DateTimeImmutable $local Instante en cualquier zona; se mide el día de Bogotá.
	 */
	public static function is_holiday( DateTimeImmutable $local ): bool {
		$day = $local->setTimezone( new DateTimeZone( BusinessHours::ZONE ) );
		return isset( self::holidays( (int) $day->format( 'Y' ) )[ $day->format( 'Y-m-d' ) ] );
	}

	/**
	 * Festivos de Colombia de un año: fijos, trasladados al lunes siguiente (Ley Emiliani) y los de Semana Santa.
	 *
	 * @param int $year Año.
	 * @return array<string,true> Fechas `Y-m-d`.
	 */
	public static function holidays( int $year ): array {
		$day    = static fn( int $month, int $date ): DateTimeImmutable => new DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, $date ), new DateTimeZone( BusinessHours::ZONE ) );
		$moved  = static fn( DateTimeImmutable $d ): DateTimeImmutable => 1 === (int) $d->format( 'N' ) ? $d : $d->modify( 'next monday' );
		$easter = self::easter( $year );
		$dates  = array(
			// Fijos.
			$day( 1, 1 ),
			$day( 5, 1 ),
			$day( 7, 20 ),
			$day( 8, 7 ),
			$day( 12, 8 ),
			$day( 12, 25 ),
			// Se trasladan al lunes siguiente.
			$moved( $day( 1, 6 ) ),
			$moved( $day( 3, 19 ) ),
			$moved( $day( 6, 29 ) ),
			$moved( $day( 8, 15 ) ),
			$moved( $day( 10, 12 ) ),
			$moved( $day( 11, 1 ) ),
			$moved( $day( 11, 11 ) ),
			// Jueves y Viernes Santo fijos; Ascensión, Corpus Christi y Sagrado Corazón se trasladan.
			$easter->modify( '-3 days' ),
			$easter->modify( '-2 days' ),
			$moved( $easter->modify( '+39 days' ) ),
			$moved( $easter->modify( '+60 days' ) ),
			$moved( $easter->modify( '+68 days' ) ),
		);
		$out    = array();
		foreach ( $dates as $date ) {
			$out[ $date->format( 'Y-m-d' ) ] = true;
		}
		return $out;
	}

	/**
	 * Domingo de Pascua (algoritmo de Butcher, calendario gregoriano).
	 *
	 * @param int $year Año.
	 */
	public static function easter( int $year ): DateTimeImmutable {
		$a     = $year % 19;
		$b     = intdiv( $year, 100 );
		$c     = $year % 100;
		$d     = intdiv( $b, 4 );
		$e     = $b % 4;
		$f     = intdiv( $b + 8, 25 );
		$g     = intdiv( $b - $f + 1, 3 );
		$h     = ( 19 * $a + $b - $d - $g + 15 ) % 30;
		$i     = intdiv( $c, 4 );
		$k     = $c % 4;
		$l     = ( 32 + 2 * $e + 2 * $i - $h - $k ) % 7;
		$m     = intdiv( $a + 11 * $h + 22 * $l, 451 );
		$month = intdiv( $h + $l - 7 * $m + 114, 31 );
		$date  = ( ( $h + $l - 7 * $m + 114 ) % 31 ) + 1;
		return new DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, $date ), new DateTimeZone( BusinessHours::ZONE ) );
	}
}
