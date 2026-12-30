<?php
/**
 * Horario semanal de una persona del equipo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Tramos por día de la semana en la zona horaria de la persona, más su disponibilidad.
 *
 * Un tramo se escribe `D HH:MM-HH:MM` con el día ISO (1 lunes a 7 domingo). El inicio cuenta y el fin no:
 * a las 13:00 un tramo `09:00-13:00` ya terminó. Un tramo no cruza la medianoche; para un turno nocturno
 * se escriben dos (`1 22:00-24:00` y `2 00:00-06:00`). Sin disponibilidad nadie está en turno, aunque el
 * horario diga lo contrario: es el interruptor de quien supervisa.
 */
final class Shift {
	/** Máximo de tramos por persona. */
	public const MAX_WINDOWS = 28;

	/**
	 * Tramos ordenados por día e inicio.
	 *
	 * @var list<array{day:int,start:int,end:int}>
	 */
	public readonly array $windows;

	/**
	 * Valida y ordena los tramos.
	 *
	 * @param int                                           $user_id   Persona del equipo.
	 * @param string                                        $timezone  Zona horaria IANA.
	 * @param list<array{day:int,start:int,end:int}>        $windows   Tramos: día ISO, minuto de inicio y minuto de fin (1 a 1440).
	 * @param bool                                          $available Si la persona recibe chats.
	 * @throws InvalidArgumentException Si la persona, la zona o algún tramo no son válidos.
	 */
	public function __construct(
		public readonly int $user_id,
		public readonly string $timezone,
		array $windows,
		public readonly bool $available = true
	) {
		if ( $user_id < 1 || ! self::zone_valid( $timezone ) || count( $windows ) > self::MAX_WINDOWS ) {
			throw new InvalidArgumentException( 'invalid_shift' );
		}
		foreach ( $windows as $window ) {
			if ( $window['day'] < 1 || $window['day'] > 7 || $window['start'] < 0 || $window['end'] > 1440 || $window['start'] >= $window['end'] ) {
				throw new InvalidArgumentException( 'invalid_shift' );
			}
		}
		usort( $windows, static fn( array $a, array $b ): int => array( $a['day'], $a['start'] ) <=> array( $b['day'], $b['start'] ) );
		for ( $i = 1; $i < count( $windows ); $i++ ) {
			if ( $windows[ $i ]['day'] === $windows[ $i - 1 ]['day'] && $windows[ $i ]['start'] < $windows[ $i - 1 ]['end'] ) {
				throw new InvalidArgumentException( 'invalid_shift' );
			}
		}
		$this->windows = array_values( $windows );
	}

	/**
	 * Construye el horario desde los tramos en texto.
	 *
	 * @param int          $user_id   Persona del equipo.
	 * @param string       $timezone  Zona horaria IANA.
	 * @param list<string> $windows   Tramos `D HH:MM-HH:MM`.
	 * @param bool         $available Si la persona recibe chats.
	 * @throws InvalidArgumentException Si algún dato no es válido.
	 */
	public static function from_strings( int $user_id, string $timezone, array $windows, bool $available = true ): self {
		$parsed = array();
		foreach ( $windows as $text ) {
			if ( ! is_string( $text ) || 1 !== preg_match( '/^([1-7]) ([01][0-9]|2[0-3]):([0-5][0-9])-([01][0-9]|2[0-4]):([0-5][0-9])$/D', $text, $part ) ) {
				throw new InvalidArgumentException( 'invalid_shift' );
			}
			$parsed[] = array(
				'day'   => (int) $part[1],
				'start' => (int) $part[2] * 60 + (int) $part[3],
				'end'   => (int) $part[4] * 60 + (int) $part[5],
			);
		}
		return new self( $user_id, $timezone, $parsed, $available );
	}

	/**
	 * Indica si la persona atiende en el instante dado.
	 *
	 * @param DateTimeImmutable $at Instante, en cualquier zona.
	 */
	public function on_duty( DateTimeImmutable $at ): bool {
		if ( ! $this->available ) {
			return false;
		}
		$local  = $at->setTimezone( new DateTimeZone( $this->timezone ) );
		$day    = (int) $local->format( 'N' );
		$minute = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		foreach ( $this->windows as $window ) {
			if ( $window['day'] === $day && $minute >= $window['start'] && $minute < $window['end'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Tramos en su forma de texto, ordenados.
	 *
	 * @return list<string>
	 */
	public function window_strings(): array {
		return array_map(
			static fn( array $w ): string => sprintf( '%d %02d:%02d-%02d:%02d', $w['day'], intdiv( $w['start'], 60 ), $w['start'] % 60, intdiv( $w['end'], 60 ), $w['end'] % 60 ),
			$this->windows
		);
	}

	/**
	 * Comprueba que la zona sea un identificador IANA conocido o UTC.
	 *
	 * @param string $timezone Zona horaria.
	 */
	private static function zone_valid( string $timezone ): bool {
		// Solo identificadores IANA (`America/Bogota`) o `UTC`: una abreviatura como `EST` no sigue el horario de verano.
		return in_array( $timezone, DateTimeZone::listIdentifiers(), true );
	}
}
