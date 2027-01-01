<?php
/**
 * Sincronización de inversión diaria.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Coordina la importación y el punto de control de una cuenta. */
final class SyncCampaigns {
	/**
	 * Lectura del último día confirmado.
	 *
	 * @var Closure():?string
	 */
	private readonly Closure $load;

	/**
	 * Actualización tras confirmar el lote.
	 *
	 * @var Closure(string):void
	 */
	private readonly Closure $save;

	/**
	 * Configura el importador de una cuenta y su zona horaria.
	 *
	 * @param ImportAdSpend $import Importador transaccional.
	 * @param callable      $load Lee el último día completo de esta cuenta, o null.
	 * @param callable      $save Guarda el último día completo de esta cuenta.
	 * @param string        $timezone Zona de la cuenta.
	 * @phpstan-param callable():?string $load
	 * @phpstan-param callable(string):void $save
	 * @throws InvalidArgumentException Si la zona no existe.
	 */
	public function __construct(
		private readonly ImportAdSpend $import,
		callable $load,
		callable $save,
		private readonly string $timezone
	) {
		if ( ! in_array( $timezone, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true ) ) {
			throw new InvalidArgumentException( 'Invalid synchronization configuration.' );
		}
		$this->load = Closure::fromCallable( $load );
		$this->save = Closure::fromCallable( $save );
	}

	/**
	 * Importa un tramo hasta ayer y vuelve a leer siete días para recoger correcciones.
	 * El punto de control se avanza después de confirmar la importación. Si falla
	 * su guardado, repetir el lote conserva los importes absolutos de BI06.
	 *
	 * @param string            $first_day Primer día solicitado al iniciar.
	 * @param DateTimeImmutable $now Reloj del proceso.
	 * @return int Filas importadas.
	 * @throws InvalidArgumentException Si las fechas no son válidas.
	 */
	public function sync( string $first_day, DateTimeImmutable $now ): int {
		$zone  = new DateTimeZone( $this->timezone );
		$today = $now->setTimezone( $zone )->setTime( 0, 0 );
		$until = $today->modify( '-1 day' );
		$first = $this->day( $first_day, $zone );
		$last  = ( $this->load )();
		$start = $first;
		if ( null !== $last ) {
			$checkpoint = $this->day( $last, $zone );
			if ( $checkpoint > $until || $checkpoint < $first ) {
				throw new InvalidArgumentException( 'Invalid synchronization checkpoint.' );
			}
			$overlap = $checkpoint->modify( '-6 days' );
			$start   = $overlap > $first ? $overlap : $first;
		}
		if ( $start > $until ) {
			throw new InvalidArgumentException( 'Invalid synchronization period.' );
		}
		// Cada ejecución publica un solo lote. Las siguientes recuperan el atraso.
		$end    = $start->modify( '+89 days' );
		$end    = $end > $until ? $until : $end;
		$source = sprintf( '{"since":"%s","until":"%s"}', $start->format( 'Y-m-d' ), $end->format( 'Y-m-d' ) );
		try {
			$count = $this->import->import( $source, $now->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' ) );
		} catch ( EmptyAdPeriod $empty ) {
			// Un tramo reciente vacío sigue siendo un error visible y se repite. Un tramo completo de 90 días que ya quedó
			// atrás debe avanzar: si no, una pausa larga de anuncios atascaba la cuenta para siempre.
			if ( $end >= $until ) {
				throw $empty;
			}
			$count = 0;
		}
		( $this->save )( $end->format( 'Y-m-d' ) );
		return $count;
	}

	/**
	 * Interpreta una fecha exacta en la zona de la cuenta.
	 *
	 * @param string       $value Fecha local.
	 * @param DateTimeZone $zone Zona de la cuenta.
	 * @return DateTimeImmutable Inicio del día.
	 * @throws InvalidArgumentException Si la fecha es inválida.
	 */
	private function day( string $value, DateTimeZone $zone ): DateTimeImmutable {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $zone );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $value || (int) $date->format( 'Y' ) < 1000 ) {
			throw new InvalidArgumentException( 'Invalid synchronization date.' );
		}
		return $date;
	}
}
