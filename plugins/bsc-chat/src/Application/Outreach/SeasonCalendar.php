<?php
/**
 * Calendario comercial y de festivos de Colombia.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\SeasonalDate;
use DateTimeImmutable;
use InvalidArgumentException;
use TypeError;

/**
 * Calcula, por año, las fechas de `config/calendario-co.php`. Nada está escrito por año: el segundo domingo de mayo, el tercer
 * sábado de septiembre, Black Friday, la Pascua y los festivos trasladados al lunes (Ley Emiliani) salen de reglas. Sin red,
 * sin base de datos y sin la extensión `calendar`. Una fecha de regla `pending` no se calcula: se informa en
 * {@see self::pending()} hasta que el negocio la resuelva.
 */
final class SeasonCalendar {
	/** Años calculables (el algoritmo de Pascua y `DateTimeImmutable` son exactos en este rango). */
	public const MIN_YEAR = 1900;
	public const MAX_YEAR = 2199;
	/** Primer año con festivos trasladados al lunes (Ley 51 de 1983, vigente desde 1984). */
	public const HOLIDAYS_FROM = 1984;

	/**
	 * Datos validados.
	 *
	 * @var array{defaults:array<string,mixed>,dates:array<string,array<string,mixed>>,holidays:array<string,array<string,mixed>>}
	 */
	private array $config;

	/**
	 * Valida la configuración.
	 *
	 * @param array<string,mixed> $config Contenido de `calendario-co.php`.
	 * @throws InvalidArgumentException `invalid_calendar` si falta algo, sobra algo o una regla no se puede calcular.
	 */
	public function __construct( array $config ) {
		$defaults = $config['defaults'] ?? null;
		$dates    = $config['dates'] ?? null;
		$holidays = $config['holidays'] ?? null;
		if ( Campaign::ZONE !== ( $config['zone'] ?? null ) || ! is_array( $defaults ) || ! is_array( $dates ) || ! is_array( $holidays )
			|| ! is_int( $defaults['lead_days'] ?? null ) || ! is_int( $defaults['send_before'] ?? null )
			|| ! is_array( $defaults['segment'] ?? null ) || ! is_string( $defaults['body'] ?? null ) ) {
			throw new InvalidArgumentException( 'invalid_calendar' );
		}
		$this->config = array(
			'defaults' => $defaults,
			'dates'    => $dates,
			'holidays' => $holidays,
		);
		// Prueba de humo: cada regla se calcula en un año bisiesto y en uno común, y cada fecha se construye entera.
		foreach ( array( 2024, 2025 ) as $year ) {
			$this->occurrences( $year );
			$this->holidays( $year );
		}
	}

	/**
	 * Lee el calendario de un archivo local.
	 *
	 * @param string $path Ruta de `calendario-co.php`.
	 * @throws InvalidArgumentException Si no existe o no devuelve un arreglo válido.
	 */
	public static function from_file( string $path ): self {
		if ( ! is_file( $path ) || is_link( $path ) ) {
			throw new InvalidArgumentException( 'invalid_calendar' );
		}
		$config = require $path;
		if ( ! is_array( $config ) ) {
			throw new InvalidArgumentException( 'invalid_calendar' );
		}
		return new self( $config );
	}

	/**
	 * Fechas comerciales del año con regla calculable, ordenadas por día y clave.
	 *
	 * @param int $year Año local.
	 * @return list<SeasonalDate>
	 * @throws InvalidArgumentException Si el año está fuera de rango o la configuración es inválida.
	 */
	public function occurrences( int $year ): array {
		$this->check_year( $year );
		$out = array();
		foreach ( $this->config['dates'] as $key => $entry ) {
			if ( ! is_string( $key ) || ! is_array( $entry ) || ! is_array( $entry['rule'] ?? null ) || ! is_string( $entry['name'] ?? null ) || ! is_string( $entry['kind'] ?? null ) ) {
				throw new InvalidArgumentException( 'invalid_calendar' );
			}
			if ( 'pending' === ( $entry['rule']['type'] ?? null ) ) {
				$this->check_pending( $entry['rule'] );
				continue;
			}
			$defaults = $this->config['defaults'];
			$rule     = $this->resolve( $entry['rule'], $year );
			try {
				$out[] = new SeasonalDate(
					$key,
					$entry['name'],
					$entry['kind'],
					$rule,
					$entry['lead_days'] ?? $defaults['lead_days'],
					$entry['send_before'] ?? $defaults['send_before'],
					$entry['segment'] ?? $defaults['segment'],
					str_replace( '{name}', $entry['name'], $entry['body'] ?? $defaults['body'] )
				);
			} catch ( InvalidArgumentException | TypeError ) {
				throw new InvalidArgumentException( 'invalid_calendar' );
			}
		}
		usort(
			$out,
			static fn ( SeasonalDate $a, SeasonalDate $b ): int => array( $a->ymd(), $a->key ) <=> array( $b->ymd(), $b->key )
		);
		return $out;
	}

	/**
	 * Una fecha comercial del año.
	 *
	 * @param string $key Clave.
	 * @param int    $year Año local.
	 * @return SeasonalDate|null Nulo si no existe o está pendiente.
	 */
	public function find( string $key, int $year ): ?SeasonalDate {
		foreach ( $this->occurrences( $year ) as $date ) {
			if ( $key === $date->key ) {
				return $date;
			}
		}
		return null;
	}

	/**
	 * Festivos del año, de enero a diciembre.
	 *
	 * @param int $year Año local.
	 * @return array<string,string> Día `Y-m-d` → nombre (si dos festivos coinciden, se unen con « / »).
	 * @throws InvalidArgumentException Si el año está fuera de rango o la configuración es inválida.
	 */
	public function holidays( int $year ): array {
		$this->check_year( $year, self::HOLIDAYS_FROM );
		$out = array();
		foreach ( $this->config['holidays'] as $key => $entry ) {
			if ( ! is_string( $key ) || ! is_array( $entry ) || ! is_array( $entry['rule'] ?? null ) || ! is_string( $entry['name'] ?? null ) || '' === $entry['name']
				|| 'pending' === ( $entry['rule']['type'] ?? null ) ) {
				throw new InvalidArgumentException( 'invalid_calendar' );
			}
			$day         = $this->resolve( $entry['rule'], $year )->format( 'Y-m-d' );
			$out[ $day ] = isset( $out[ $day ] ) ? $out[ $day ] . ' / ' . $entry['name'] : $entry['name'];
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Indica si un día es festivo en Colombia.
	 *
	 * @param DateTimeImmutable $day Día (se toma su fecha en America/Bogota).
	 */
	public function is_holiday( DateTimeImmutable $day ): bool {
		$local = $day->setTimezone( SeasonalDate::zone() );
		return isset( $this->holidays( (int) $local->format( 'Y' ) )[ $local->format( 'Y-m-d' ) ] );
	}

	/**
	 * Día en que se propone enviar: el de {@see SeasonalDate::send_day()} o el anterior más cercano que no sea festivo.
	 *
	 * @param SeasonalDate $date Fecha comercial.
	 */
	public function send_day( SeasonalDate $date ): DateTimeImmutable {
		$day   = $date->send_day();
		$steps = 0;
		while ( $steps < 7 && $this->is_holiday( $day ) ) {
			$day = $day->modify( '-1 day' );
			++$steps;
		}
		return $day;
	}

	/**
	 * Fechas a las que ahora les toca preparar borrador (dentro de su anticipación y antes de que lleguen).
	 *
	 * @param int $now Instante UTC.
	 * @return list<SeasonalDate>
	 */
	public function due( int $now ): array {
		$year = (int) ( new DateTimeImmutable( '@' . $now ) )->setTimezone( SeasonalDate::zone() )->format( 'Y' );
		$out  = array();
		// La anticipación máxima (60 días) no cruza más de un año.
		foreach ( array( $year, $year + 1 ) as $candidate ) {
			if ( $candidate > self::MAX_YEAR ) {
				continue;
			}
			foreach ( $this->occurrences( $candidate ) as $date ) {
				if ( $date->is_preparing( $now ) ) {
					$out[] = $date;
				}
			}
		}
		return $out;
	}

	/**
	 * Fechas sin regla: esperan una decisión del negocio.
	 *
	 * @return list<array{key:string,name:string,reason:string}>
	 */
	public function pending(): array {
		$out = array();
		foreach ( $this->config['dates'] as $key => $entry ) {
			if ( is_string( $key ) && is_array( $entry ) && is_array( $entry['rule'] ?? null ) && 'pending' === ( $entry['rule']['type'] ?? null ) && is_string( $entry['name'] ?? null ) ) {
				$out[] = array(
					'key'    => $key,
					'name'   => $entry['name'],
					'reason' => $this->check_pending( $entry['rule'] ),
				);
			}
		}
		return $out;
	}

	/**
	 * Pascua (domingo) del año, calendario gregoriano (Meeus/Jones/Butcher).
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
		$day   = ( ( $h + $l - 7 * $m + 114 ) % 31 ) + 1;
		return self::midnight( $year, $month, $day );
	}

	/**
	 * Calcula una regla para un año.
	 *
	 * @param array<string,mixed> $rule Regla de la configuración.
	 * @param int                 $year Año.
	 * @throws InvalidArgumentException Si la regla es desconocida o tiene valores fuera de rango.
	 */
	private function resolve( array $rule, int $year ): DateTimeImmutable {
		$type = $rule['type'] ?? null;
		if ( 'easter' === $type ) {
			$offset = $this->int_in( $rule, 'offset', -60, 120 );
			return self::easter( $year )->modify( sprintf( '%+d days', $offset ) );
		}
		if ( 'nth_weekday' === $type ) {
			$month   = $this->int_in( $rule, 'month', 1, 12 );
			$weekday = $this->int_in( $rule, 'weekday', 1, 7 );
			$nth     = $this->int_in( $rule, 'nth', 1, 4 );
			$offset  = isset( $rule['offset'] ) ? $this->int_in( $rule, 'offset', -7, 7 ) : 0;
			$first   = self::midnight( $year, $month, 1 );
			$shift   = ( $weekday - (int) $first->format( 'N' ) + 7 ) % 7 + 7 * ( $nth - 1 );
			return $first->modify( sprintf( '%+d days', $shift + $offset ) );
		}
		if ( 'fixed' === $type || 'emiliani' === $type ) {
			$month = $this->int_in( $rule, 'month', 1, 12 );
			$day   = $this->int_in( $rule, 'day', 1, 31 );
			// 2023 no es bisiesto: una regla fija el 29 de febrero no existiría todos los años.
			if ( ! checkdate( $month, $day, 2023 ) ) {
				throw new InvalidArgumentException( 'invalid_calendar' );
			}
			$date = self::midnight( $year, $month, $day );
			if ( 'emiliani' === $type ) {
				$weekday = (int) $date->format( 'N' );
				$date    = 1 === $weekday ? $date : $date->modify( '+' . ( 8 - $weekday ) . ' days' );
			}
			return $date;
		}
		throw new InvalidArgumentException( 'invalid_calendar' );
	}

	/**
	 * Valida una regla pendiente y devuelve su motivo.
	 *
	 * @param array<string,mixed> $rule Regla.
	 * @throws InvalidArgumentException Si no trae un motivo legible.
	 */
	private function check_pending( array $rule ): string {
		$reason = $rule['reason'] ?? null;
		if ( ! is_string( $reason ) || '' === trim( $reason ) ) {
			throw new InvalidArgumentException( 'invalid_calendar' );
		}
		return $reason;
	}

	/**
	 * Lee un entero acotado de una regla.
	 *
	 * @param array<string,mixed> $rule Regla.
	 * @param string              $key Clave.
	 * @param int                 $min Mínimo.
	 * @param int                 $max Máximo.
	 * @throws InvalidArgumentException Si no es entero o está fuera del rango.
	 */
	private function int_in( array $rule, string $key, int $min, int $max ): int {
		$value = $rule[ $key ] ?? null;
		if ( ! is_int( $value ) || $value < $min || $value > $max ) {
			throw new InvalidArgumentException( 'invalid_calendar' );
		}
		return $value;
	}

	/**
	 * Valida el año pedido.
	 *
	 * @param int $year Año.
	 * @param int $min Primer año válido.
	 * @throws InvalidArgumentException Si está fuera de rango.
	 */
	private function check_year( int $year, int $min = self::MIN_YEAR ): void {
		if ( $year < $min || $year > self::MAX_YEAR ) {
			throw new InvalidArgumentException( 'invalid_year' );
		}
	}

	/**
	 * Medianoche local de un día.
	 *
	 * @param int $year Año.
	 * @param int $month Mes.
	 * @param int $day Día.
	 */
	private static function midnight( int $year, int $month, int $day ): DateTimeImmutable {
		return ( new DateTimeImmutable( 'now', SeasonalDate::zone() ) )->setDate( $year, $month, $day )->setTime( 0, 0 );
	}
}
