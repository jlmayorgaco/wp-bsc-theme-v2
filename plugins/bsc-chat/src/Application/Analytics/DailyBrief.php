<?php
/**
 * Resumen operativo diario: faltantes, chats sin dueño, productos agotados y anomalías.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Analytics\EpisodePolicy;
use BSC\Chat\Domain\Analytics\MetricDefinitions;
use BSC\Chat\Ports\AnalyticsStore;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * PHP calcula cada cifra y cada aviso con reglas fijas; ningún modelo escribe nada. El día resumido es el de ayer en
 * Bogotá, comparado con los siete días anteriores. Cobros y devoluciones se leen de `movements` y no se mezclan con líneas,
 * episodios ni gasto; cada moneda va aparte. Los avisos señalan qué revisar y nunca afirman una causa.
 *
 * Los chats sin dueño y los productos agotados vienen de lectores inyectados que devuelven solo conteos y códigos: aquí se
 * descarta todo lo demás, de modo que un identificador de hilo o un nombre nunca llegan al resumen.
 */
final class DailyBrief {
	/** Días anteriores que sirven de referencia. */
	public const REFERENCE_DAYS = 7;
	/** Cobros mínimos en la referencia para avisar de una caída o un salto. */
	public const MIN_REFERENCE_PAYMENTS = 5;
	/** Espera, en segundos, a partir de la cual un chat sin dueño se señala. */
	public const UNOWNED_WAIT_SECONDS = 7200;
	/** Códigos de producto listados como máximo. */
	public const MAX_SKUS = 10;

	private const ZONE = 'America/Bogota';
	private const SKU  = '/^[vp][0-9]{1,10}$/D';

	/** Texto de cada aviso: lo observado, nunca la causa. */
	private const LABELS = array(
		'sales_drop'              => 'cobros de ayer por debajo de la mitad del promedio diario previo',
		'sales_spike'             => 'cobros de ayer por encima del doble del promedio diario previo',
		'refunds_exceed_payments' => 'devoluciones iguales o mayores que los cobros del día',
		'unowned_waiting'         => 'chat sin dueño con la espera más larga, en segundos',
		'stale_data'              => 'sin hechos nuevos desde hace, en segundos',
	);

	/**
	 * Recibe las dependencias.
	 *
	 * @param BuildReport    $report Informes agregados de BI10.
	 * @param AnalyticsStore $store Almacén analítico (solo lectura).
	 * @param Closure|null   $unowned `fn( array $channels ): array{count:int,oldest_wait_seconds:?int,by_channel:array<string,int>}`.
	 * @param Closure|null   $sold_out `fn(): array{count:int,skus:list<string>}`.
	 */
	public function __construct(
		private readonly BuildReport $report,
		private readonly AnalyticsStore $store,
		private readonly ?Closure $unowned = null,
		private readonly ?Closure $sold_out = null
	) {}

	/**
	 * Arma el resumen del día anterior.
	 *
	 * @param string            $now Instante actual, UTC (`Y-m-d H:i:s.u`).
	 * @param array<int,string> $channels Canales a los que tiene acceso quien lo pide.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si no hay canales válidos o la hora no es válida.
	 */
	public function build( string $now, array $channels ): array {
		$channels = array_values( array_intersect( BuildReport::CHANNELS, $channels ) );
		if ( ! $channels ) {
			throw new InvalidArgumentException( 'Invalid channels.' );
		}
		$today  = ( new DateTimeImmutable( '@' . intdiv( EpisodePolicy::micros( $now ), 1000000 ) ) )->setTimezone( new DateTimeZone( self::ZONE ) )->setTime( 0, 0 );
		$day    = $today->modify( '-1 day' )->format( 'Y-m-d' );
		$until  = $today->format( 'Y-m-d' );
		$before = $today->modify( '-' . ( 1 + self::REFERENCE_DAYS ) . ' days' )->format( 'Y-m-d' );
		$last   = MetricDefinitions::bounds( $day, $until );
		$prior  = MetricDefinitions::bounds( $before, $day );

		$sales    = $this->sales( $last, $prior );
		$missing  = $this->missing( $day, $until, $channels, $now );
		$unowned  = $this->unowned( $channels );
		$sold_out = $this->sold_out();
		$fresh    = AskReport::updated( $this->store, $now, null );

		$anomalies = array();
		foreach ( $sales['currencies'] as $row ) {
			$reference_average = $row['reference_payments_minor'] / self::REFERENCE_DAYS;
			if ( $row['reference_payments_count'] >= self::MIN_REFERENCE_PAYMENTS ) {
				if ( $row['payments_minor'] * 2 < $reference_average ) {
					$anomalies[] = $this->anomaly( 'sales_drop', $row['currency'], $row['payments_minor'], (int) round( $reference_average ) );
				} elseif ( $row['payments_minor'] > $reference_average * 2 ) {
					$anomalies[] = $this->anomaly( 'sales_spike', $row['currency'], $row['payments_minor'], (int) round( $reference_average ) );
				}
			}
			if ( $row['refunds_minor'] > 0 && $row['refunds_minor'] >= $row['payments_minor'] ) {
				$anomalies[] = $this->anomaly( 'refunds_exceed_payments', $row['currency'], $row['refunds_minor'], $row['payments_minor'] );
			}
		}
		if ( $unowned['available'] && null !== $unowned['oldest_wait_seconds'] && $unowned['oldest_wait_seconds'] > self::UNOWNED_WAIT_SECONDS ) {
			$anomalies[] = $this->anomaly( 'unowned_waiting', null, $unowned['oldest_wait_seconds'], self::UNOWNED_WAIT_SECONDS );
		}
		if ( $fresh['stale'] ) {
			$anomalies[] = $this->anomaly( 'stale_data', null, (int) ( $fresh['lag_seconds'] ?? 0 ), BuildReport::STALE_SECONDS );
		}

		return array(
			'day'       => $day,
			'timezone'  => self::ZONE,
			'period'    => array(
				'from'     => $day,
				'until'    => $until,
				'days'     => 1,
				'timezone' => self::ZONE,
			),
			'reference' => array(
				'from'  => $before,
				'until' => $day,
				'days'  => self::REFERENCE_DAYS,
			),
			'channels'  => $channels,
			'sales'     => $sales,
			'missing'   => $missing,
			'unowned'   => $unowned,
			'sold_out'  => $sold_out,
			'anomalies' => $anomalies,
			'freshness' => $fresh,
			'lines'     => $this->lines( $day, $sales, $missing, $unowned, $sold_out, $anomalies, $fresh ),
		);
	}

	/**
	 * Cobros de ayer y de la referencia, por moneda.
	 *
	 * @param array{from:string,until:string} $last Límites UTC de ayer.
	 * @param array{from:string,until:string} $prior Límites UTC de la referencia.
	 * @return array{currencies:list<array<string,mixed>>}
	 */
	private function sales( array $last, array $prior ): array {
		$yesterday = AskReport::daily_sales( $this->store->read( 'movements', $last['from'], $last['until'] ) );
		$reference = AskReport::daily_sales( $this->store->read( 'movements', $prior['from'], $prior['until'] ) );
		$codes     = array_unique( array_merge( array_keys( $yesterday ), array_keys( $reference ) ) );
		sort( $codes, SORT_STRING );
		$out = array();
		foreach ( $codes as $currency ) {
			$out[] = array(
				'currency'                 => $currency,
				'payments_minor'           => $yesterday[ $currency ]['payments_minor'] ?? 0,
				'refunds_minor'            => $yesterday[ $currency ]['refunds_minor'] ?? 0,
				'net_minor'                => $yesterday[ $currency ]['net_minor'] ?? 0,
				'payments_count'           => $yesterday[ $currency ]['payments_count'] ?? 0,
				'reference_payments_minor' => $reference[ $currency ]['payments_minor'] ?? 0,
				'reference_payments_count' => $reference[ $currency ]['payments_count'] ?? 0,
			);
		}
		return array( 'currencies' => $out );
	}

	/**
	 * Productos que pidieron sin stock ayer, con la supresión de BI10.
	 *
	 * @param string            $day Primer día.
	 * @param string            $until Último día, exclusivo.
	 * @param array<int,string> $channels Canales.
	 * @param string            $now Instante actual.
	 * @return array<string,mixed>
	 */
	private function missing( string $day, string $until, array $channels, string $now ): array {
		$built  = $this->report->build( 'products', $day, $until, $channels, $now );
		$items  = array();
		$hidden = 0;
		foreach ( $built['data']['skus'] as $row ) {
			if ( $row['suppressed'] ) {
				++$hidden;
			} elseif ( (int) $row['missed'] > 0 ) {
				$items[] = array(
					'sku'    => $row['sku'],
					'missed' => (int) $row['missed'],
				);
			}
		}
		usort( $items, static fn( array $a, array $b ): int => array( $b['missed'], $a['sku'] ) <=> array( $a['missed'], $b['sku'] ) );
		return array(
			'items'  => array_slice( $items, 0, self::MAX_SKUS ),
			'more'   => max( 0, count( $items ) - self::MAX_SKUS ),
			'hidden' => $hidden,
			'events' => $built['data']['totals']['events'],
		);
	}

	/**
	 * Chats sin dueño: solo conteos.
	 *
	 * @param array<int,string> $channels Canales.
	 * @return array{available:bool,count:?int,oldest_wait_seconds:?int,by_channel:array<string,int>}
	 */
	private function unowned( array $channels ): array {
		$none = array(
			'available'           => false,
			'count'               => null,
			'oldest_wait_seconds' => null,
			'by_channel'          => array(),
		);
		if ( null === $this->unowned ) {
			return $none;
		}
		$raw = ( $this->unowned )( $channels );
		if ( ! is_array( $raw ) || ! is_int( $raw['count'] ?? null ) || $raw['count'] < 0 ) {
			return $none;
		}
		$by = array();
		foreach ( $channels as $channel ) {
			$n = $raw['by_channel'][ $channel ] ?? 0;
			if ( is_int( $n ) && $n > 0 ) {
				$by[ $channel ] = $n;
			}
		}
		$wait = $raw['oldest_wait_seconds'] ?? null;
		return array(
			'available'           => true,
			'count'               => $raw['count'],
			'oldest_wait_seconds' => $raw['count'] > 0 && is_int( $wait ) && $wait >= 0 ? $wait : null,
			'by_channel'          => $by,
		);
	}

	/**
	 * Productos agotados: conteo y códigos válidos.
	 *
	 * @return array{available:bool,count:?int,skus:list<string>,dropped:int}
	 */
	private function sold_out(): array {
		$none = array(
			'available' => false,
			'count'     => null,
			'skus'      => array(),
			'dropped'   => 0,
		);
		if ( null === $this->sold_out ) {
			return $none;
		}
		$raw = ( $this->sold_out )();
		if ( ! is_array( $raw ) || ! is_int( $raw['count'] ?? null ) || $raw['count'] < 0 || ! is_array( $raw['skus'] ?? null ) ) {
			return $none;
		}
		$skus    = array();
		$dropped = 0;
		foreach ( $raw['skus'] as $sku ) {
			if ( is_string( $sku ) && 1 === preg_match( self::SKU, $sku ) ) {
				$skus[ $sku ] = true;
			} else {
				++$dropped;
			}
		}
		$skus = array_keys( $skus );
		sort( $skus, SORT_STRING );
		return array(
			'available' => true,
			'count'     => $raw['count'],
			'skus'      => array_slice( $skus, 0, self::MAX_SKUS ),
			'dropped'   => $dropped,
		);
	}

	/**
	 * Un aviso: qué se observó y con qué cifra se comparó. Sin causa.
	 *
	 * @param string      $code Código del aviso.
	 * @param string|null $currency Moneda, si aplica.
	 * @param int         $observed Cifra observada.
	 * @param int         $reference Cifra de comparación.
	 * @return array{code:string,currency:?string,observed:int,reference:int}
	 */
	private function anomaly( string $code, ?string $currency, int $observed, int $reference ): array {
		return array(
			'code'      => $code,
			'currency'  => $currency,
			'observed'  => $observed,
			'reference' => $reference,
		);
	}

	/**
	 * Texto del resumen con plantillas fijas.
	 *
	 * @param string                    $day Día resumido.
	 * @param array<string,mixed>       $sales Cobros.
	 * @param array<string,mixed>       $missing Faltantes.
	 * @param array<string,mixed>       $unowned Chats sin dueño.
	 * @param array<string,mixed>       $sold_out Agotados.
	 * @param list<array<string,mixed>> $anomalies Avisos.
	 * @param array<string,mixed>       $fresh Frescura.
	 * @return list<string>
	 */
	private function lines( string $day, array $sales, array $missing, array $unowned, array $sold_out, array $anomalies, array $fresh ): array {
		$lines = array( 'Resumen operativo de ' . $day . ' (hora de Bogotá).' );
		if ( ! $sales['currencies'] ) {
			$lines[] = 'Cobros: sin cobros ni devoluciones ese día.';
		}
		foreach ( $sales['currencies'] as $row ) {
			$lines[] = 'Cobros ' . $row['currency'] . ': ' . AskReport::money( $row['payments_minor'], $row['currency'] ) . ' en ' . $row['payments_count'] . ' cobros; devoluciones ' . AskReport::money( $row['refunds_minor'], $row['currency'] ) . '.';
		}
		if ( $missing['items'] ) {
			$parts = array();
			foreach ( $missing['items'] as $item ) {
				$parts[] = $item['sku'] . ' (' . $item['missed'] . ')';
			}
			$lines[] = 'Pidieron y no había stock: ' . implode( ', ', $parts ) . '.' . ( $missing['hidden'] > 0 ? ' Hay ' . $missing['hidden'] . ' producto(s) con pocos casos ocultos por privacidad.' : '' );
		} else {
			$lines[] = 'Pidieron y no había stock: sin cifras visibles' . ( $missing['hidden'] > 0 ? ' (' . $missing['hidden'] . ' ocultas por privacidad)' : '' ) . '.';
		}
		$lines[] = $unowned['available'] ? 'Chats sin dueño: ' . $unowned['count'] . ( null !== $unowned['oldest_wait_seconds'] ? '; el más antiguo espera ' . intdiv( $unowned['oldest_wait_seconds'], 60 ) . ' min' : '' ) . '.' : 'Chats sin dueño: sin dato.';
		$lines[] = $sold_out['available'] ? 'Productos agotados: ' . $sold_out['count'] . ( $sold_out['skus'] ? ' (' . implode( ', ', $sold_out['skus'] ) . ')' : '' ) . '.' : 'Productos agotados: sin dato.';
		if ( $anomalies ) {
			foreach ( $anomalies as $anomaly ) {
				$lines[] = 'Revisar: ' . self::LABELS[ $anomaly['code'] ] . ( null !== $anomaly['currency'] ? ' (' . $anomaly['currency'] . ', importes en unidad menor)' : '' ) . '. Observado ' . $anomaly['observed'] . ' frente a ' . $anomaly['reference'] . '.';
			}
		} else {
			$lines[] = 'Sin avisos con las reglas fijas.';
		}
		$lines[] = 'Actualizado: ' . ( null === $fresh['last_fact_at'] ? 'sin datos recibidos en las últimas horas' : AskReport::local( $fresh['last_fact_at'] ) . ' (Bogotá)' ) . '.';
		return $lines;
	}
}
