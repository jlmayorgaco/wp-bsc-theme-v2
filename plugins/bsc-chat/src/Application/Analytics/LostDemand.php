<?php
/**
 * Demanda perdida: lo que se pide y no hay, agrupado por producto (NEG09).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use Closure;
use InvalidArgumentException;

/**
 * Lee el reporte `products` de BI10 (que ya cuenta chats distintos por producto: varias preguntas del mismo chat por un
 * producto agotado son una sola) y lo ordena por lo más buscado sin existencias. No guarda nada ni lee textos de clientes.
 *
 * Un período sin hechos no es cero: devuelve `no_data` y un total nulo. Un período con hechos y ningún faltante sí es un cero
 * real (`none_missed`). Los productos con pocos casos llegan suprimidos desde BI10 y aquí solo se cuentan (`hidden`); si hay
 * alguno oculto, el total visible es un mínimo (`lower_bound`). Una muestra pequeña se indica (`small`).
 */
final class LostDemand {
	/** Casos por debajo de los cuales la lectura es orientativa. */
	public const SMALL_SAMPLE = 30;
	/** Máximo de períodos de una serie. */
	public const MAX_WINDOWS = 13;

	/**
	 * Función de lectura.
	 *
	 * @var Closure
	 */
	private Closure $products;

	/**
	 * Recibe la lectura de BI10.
	 *
	 * @param callable $products `fn( string $from, string $until, array $channels, string $now ): array` (reporte `products`).
	 */
	public function __construct( callable $products ) {
		$this->products = Closure::fromCallable( $products );
	}

	/**
	 * Demanda perdida de un período.
	 *
	 * @param string      $from_day Primer día de Bogotá.
	 * @param string      $until_day Último día, exclusivo.
	 * @param string|null $channel `whatsapp`, `instagram` o null para ambos.
	 * @param string      $now Instante actual, UTC.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el canal es inválido o BI10 responde fuera de contrato.
	 */
	public function build( string $from_day, string $until_day, ?string $channel, string $now ): array {
		if ( null !== $channel && ! in_array( $channel, BuildReport::CHANNELS, true ) ) {
			throw new InvalidArgumentException( 'Invalid channel.' );
		}
		$channels = null === $channel ? BuildReport::CHANNELS : array( $channel );
		$report   = ( $this->products )( $from_day, $until_day, $channels, $now );
		if ( ! is_array( $report ) || 'products' !== ( $report['kind'] ?? null ) || ! is_array( $report['data']['skus'] ?? null ) || ! is_array( $report['freshness'] ?? null ) || ! is_array( $report['period'] ?? null ) ) {
			throw new InvalidArgumentException( 'Report out of contract.' );
		}
		$items  = array();
		$hidden = 0;
		$asked  = 0;
		foreach ( $report['data']['skus'] as $row ) {
			if ( true === ( $row['suppressed'] ?? null ) ) {
				++$hidden;
				continue;
			}
			$missed = $row['missed'] ?? null;
			$asks   = $row['asked'] ?? null;
			if ( ! is_int( $missed ) || ! is_int( $asks ) ) {
				continue;
			}
			$asked += $asks;
			if ( $missed > 0 ) {
				$items[] = array(
					'sku'    => (string) $row['sku'],
					'missed' => $missed,
					'asked'  => $asks,
				);
			}
		}
		usort( $items, static fn( array $a, array $b ): int => array( $b['missed'], $b['asked'], $a['sku'] ) <=> array( $a['missed'], $a['asked'], $b['sku'] ) );
		$total = array_sum( array_column( $items, 'missed' ) );
		if ( null === ( $report['freshness']['newest_fact_at'] ?? null ) ) {
			$status = 'no_data';
		} elseif ( array() === $items && $hidden > 0 ) {
			$status = 'suppressed';
		} elseif ( array() === $items ) {
			$status = 'none_missed';
		} else {
			$status = 'ok';
		}
		$known = in_array( $status, array( 'ok', 'none_missed' ), true );
		foreach ( $items as $index => $item ) {
			$items[ $index ]['share_milli'] = intdiv( 2000 * $item['missed'] + $total, 2 * $total );
		}
		return array(
			'period'      => $report['period'],
			'channels'    => $channels,
			'freshness'   => $report['freshness'],
			'status'      => $status,
			'total'       => $known ? $total : null,
			'lower_bound' => $known && $hidden > 0,
			'hidden'      => $hidden,
			'small'       => $known && $total + $asked < self::SMALL_SAMPLE,
			'items'       => $known ? $items : array(),
		);
	}

	/**
	 * Serie de períodos consecutivos: cada uno por separado, sin mezclar los que no tienen datos.
	 *
	 * @param string      $from_day Primer día.
	 * @param string      $until_day Último día, exclusivo.
	 * @param int         $days Días de cada período.
	 * @param string|null $channel Canal o null.
	 * @param string      $now Instante actual, UTC.
	 * @return list<array<string,mixed>>
	 * @throws InvalidArgumentException Si la serie no es válida.
	 */
	public function periods( string $from_day, string $until_day, int $days, ?string $channel, string $now ): array {
		$out = array();
		foreach ( self::windows( $from_day, $until_day, $days ) as $window ) {
			$out[] = $this->build( $window[0], $window[1], $channel, $now );
		}
		return $out;
	}

	/**
	 * Parte un rango en períodos de `$days` días (el último puede ser más corto).
	 *
	 * @param string $from_day Primer día.
	 * @param string $until_day Último día, exclusivo.
	 * @param int    $days Días por período (1 a 92).
	 * @return list<array{0:string,1:string}>
	 * @throws InvalidArgumentException Si el rango o el tamaño no son válidos, o salen más de trece períodos.
	 */
	public static function windows( string $from_day, string $until_day, int $days ): array {
		$from  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $from_day, new \DateTimeZone( 'UTC' ) );
		$until = \DateTimeImmutable::createFromFormat( '!Y-m-d', $until_day, new \DateTimeZone( 'UTC' ) );
		if ( false === $from || false === $until || $from->format( 'Y-m-d' ) !== $from_day || $until->format( 'Y-m-d' ) !== $until_day || $until <= $from || $days < 1 || $days > 92 ) {
			throw new InvalidArgumentException( 'Invalid range.' );
		}
		$out = array();
		for ( $start = $from; $start < $until; $start = $start->modify( '+' . $days . ' days' ) ) {
			$end   = min( $start->modify( '+' . $days . ' days' ), $until );
			$out[] = array( $start->format( 'Y-m-d' ), $end->format( 'Y-m-d' ) );
			if ( count( $out ) > self::MAX_WINDOWS ) {
				throw new InvalidArgumentException( 'Too many periods.' );
			}
		}
		return $out;
	}
}
