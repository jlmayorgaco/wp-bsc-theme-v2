<?php
/**
 * Horario de atención del asistente.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Horario semanal en America/Bogota. Un tramo cuyo cierre es igual o menor que la apertura termina
 * al día siguiente (22:00–02:00). La semana da la vuelta: el domingo enlaza con el lunes.
 */
final class BusinessHours {
	public const ZONE = 'America/Bogota';

	public const DAYS = array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' );

	private const MAX_PER_DAY = 4;

	private const WEEK       = 10080;
	private const DAY_LENGTH = 1440;

	/**
	 * Tramos en minutos desde el lunes 00:00, ordenados y ya partidos en la vuelta de la semana.
	 *
	 * @var list<array{0:int,1:int}>
	 */
	private array $segments;

	/**
	 * Recibe el horario ya validado.
	 *
	 * @param array<string,list<array{0:string,1:string}>> $weekly Tramos por día.
	 */
	private function __construct( private readonly array $weekly ) {
		$this->segments = self::segments( $weekly );
	}

	/**
	 * Construye el horario o rechaza con un código estable.
	 *
	 * Códigos: shape_invalid, timezone_invalid, day_invalid, time_invalid, same_time, too_many, overlap.
	 *
	 * @param array<string,mixed> $data Campos `timezone` (opcional) y `weekly`.
	 * @return self
	 * @throws InvalidArgumentException Con el código del primer problema.
	 */
	public static function from_array( array $data ): self {
		if ( isset( $data['timezone'] ) && self::ZONE !== $data['timezone'] ) {
			throw new InvalidArgumentException( 'timezone_invalid' );
		}
		$weekly = $data['weekly'] ?? array();
		if ( ! is_array( $weekly ) ) {
			throw new InvalidArgumentException( 'shape_invalid' );
		}
		$clean = array_fill_keys( self::DAYS, array() );
		foreach ( $weekly as $day => $ranges ) {
			if ( ! is_string( $day ) || ! in_array( $day, self::DAYS, true ) ) {
				throw new InvalidArgumentException( 'day_invalid' );
			}
			if ( ! is_array( $ranges ) || ! array_is_list( $ranges ) ) {
				throw new InvalidArgumentException( 'shape_invalid' );
			}
			if ( count( $ranges ) > self::MAX_PER_DAY ) {
				throw new InvalidArgumentException( 'too_many' );
			}
			foreach ( $ranges as $range ) {
				if ( ! is_array( $range ) || 2 !== count( $range ) || ! array_is_list( $range ) ) {
					throw new InvalidArgumentException( 'shape_invalid' );
				}
				$from = self::minutes( $range[0], false );
				$to   = self::minutes( $range[1], true );
				if ( $from === $to ) {
					throw new InvalidArgumentException( 'same_time' );
				}
				$clean[ $day ][] = array( $range[0], $range[1] );
			}
		}
		$segments = self::segments( $clean );
		for ( $i = 1, $n = count( $segments ); $i < $n; ++$i ) {
			if ( $segments[ $i ][0] < $segments[ $i - 1 ][1] ) {
				throw new InvalidArgumentException( 'overlap' );
			}
		}
		return new self( $clean );
	}

	/**
	 * Indica si la atención está abierta en un instante, medido en hora de Bogotá.
	 *
	 * @param DateTimeInterface $at Instante en cualquier zona.
	 * @return bool
	 */
	public function is_open( DateTimeInterface $at ): bool {
		$local = DateTimeImmutable::createFromInterface( $at )->setTimezone( new DateTimeZone( self::ZONE ) );
		$t     = ( (int) $local->format( 'N' ) - 1 ) * self::DAY_LENGTH + (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		foreach ( $this->segments as $segment ) {
			if ( $t >= $segment[0] && $t < $segment[1] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Forma pública y serializable del horario.
	 *
	 * @return array{timezone:string,weekly:array<string,list<array{0:string,1:string}>>}
	 */
	public function to_array(): array {
		return array(
			'timezone' => self::ZONE,
			'weekly'   => $this->weekly,
		);
	}

	/**
	 * Convierte `HH:MM` a minutos. `24:00` solo vale como cierre.
	 *
	 * @param mixed $value Texto de hora.
	 * @param bool  $end   Si es la hora de cierre.
	 * @return int
	 * @throws InvalidArgumentException Si no es una hora válida.
	 */
	private static function minutes( mixed $value, bool $end ): int {
		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( 'time_invalid' );
		}
		if ( $end && '24:00' === $value ) {
			return self::DAY_LENGTH;
		}
		if ( 1 !== preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/D', $value, $m ) ) {
			throw new InvalidArgumentException( 'time_invalid' );
		}
		return (int) $m[1] * 60 + (int) $m[2];
	}

	/**
	 * Pasa los tramos a minutos de la semana, ordenados y partidos en la vuelta.
	 *
	 * @param array<string,list<array{0:string,1:string}>> $weekly Tramos por día.
	 * @return list<array{0:int,1:int}>
	 */
	private static function segments( array $weekly ): array {
		$out = array();
		foreach ( self::DAYS as $index => $day ) {
			foreach ( $weekly[ $day ] ?? array() as $range ) {
				$from  = self::minutes( $range[0], false );
				$to    = self::minutes( $range[1], true );
				$start = $index * self::DAY_LENGTH + $from;
				$end   = $start + ( $to > $from ? $to - $from : $to + self::DAY_LENGTH - $from );
				if ( $end > self::WEEK ) {
					$out[] = array( $start, self::WEEK );
					$out[] = array( 0, $end - self::WEEK );
				} else {
					$out[] = array( $start, $end );
				}
			}
		}
		usort( $out, static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );
		return $out;
	}
}
