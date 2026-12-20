<?php
/**
 * Objeciones más frecuentes por período (NEG09).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use Closure;
use InvalidArgumentException;

/**
 * Lee las objeciones que ya agrupa el informe de guiones de BI12 (`ExperimentReport`: tema de lista cerrada por versión, con
 * cuántos episodios terminaron en pedido) y las junta por tema, sin las versiones. Solo agregados: nunca hay texto de clientes,
 * hilos ni episodios.
 *
 * Una versión con pocos casos llega suprimida desde BI12: el total del tema deja de ser conocido (`null`) y se cuenta en
 * `hidden_versions`; no se suma lo visible como si fuera todo. Un período sin episodios no es cero (`no_data`); con episodios
 * pero sin etiquetas es `no_labels`. Una muestra pequeña se indica (`small`).
 */
final class ObjectionReport {
	/**
	 * Función de lectura.
	 *
	 * @var Closure
	 */
	private Closure $experiment;

	/**
	 * Recibe la lectura de BI12.
	 *
	 * @param callable $experiment `fn( string $from, string $until, string $now ): array` (`ExperimentReport::build`).
	 */
	public function __construct( callable $experiment ) {
		$this->experiment = Closure::fromCallable( $experiment );
	}

	/**
	 * Objeciones de un período.
	 *
	 * @param string $from_day Primer día de Bogotá.
	 * @param string $until_day Último día, exclusivo.
	 * @param string $now Instante actual, UTC.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si BI12 responde fuera de contrato.
	 */
	public function build( string $from_day, string $until_day, string $now ): array {
		$report = ( $this->experiment )( $from_day, $until_day, $now );
		if ( ! is_array( $report ) || ! is_array( $report['objections'] ?? null ) || ! is_int( $report['coverage']['episodes'] ?? null ) ) {
			throw new InvalidArgumentException( 'Report out of contract.' );
		}
		$topics = array();
		foreach ( $report['objections'] as $row ) {
			$episodes  = 0;
			$converted = 0;
			$sure      = true;
			$hidden    = 0;
			foreach ( $row['versions'] ?? array() as $version ) {
				if ( ! is_int( $version['episodes'] ?? null ) ) {
					++$hidden;
					continue;
				}
				$episodes += $version['episodes'];
				if ( is_int( $version['converted'] ?? null ) ) {
					$converted += $version['converted'];
				} else {
					$sure = false;
				}
			}
			$known    = 0 === $hidden;
			$topics[] = array(
				'topic'           => (string) $row['topic'],
				'episodes'        => $known ? $episodes : null,
				'converted'       => $known && $sure ? $converted : null,
				'converted_milli' => $known && $sure && $episodes > 0 ? intdiv( 2000 * $converted + $episodes, 2 * $episodes ) : null,
				'hidden_versions' => $hidden,
			);
		}
		usort( $topics, static fn( array $a, array $b ): int => array( null === $b['episodes'] ? -1 : $b['episodes'], $a['topic'] ) <=> array( null === $a['episodes'] ? -1 : $a['episodes'], $b['topic'] ) );
		$visible = array_filter( array_column( $topics, 'episodes' ), static fn( mixed $n ): bool => is_int( $n ) );
		$total   = array_sum( $visible );
		if ( 0 === $report['coverage']['episodes'] ) {
			$status = 'no_data';
		} elseif ( array() === $topics ) {
			$status = 'no_labels';
		} elseif ( array() === $visible ) {
			$status = 'suppressed';
		} else {
			$status = 'ok';
		}
		return array(
			'period'   => array(
				'from'     => $from_day,
				'until'    => $until_day,
				'timezone' => 'America/Bogota',
			),
			'status'   => $status,
			'episodes' => $report['coverage']['episodes'],
			'immature' => is_int( $report['coverage']['immature'] ?? null ) ? $report['coverage']['immature'] : null,
			'rejected' => is_int( $report['coverage']['rejected_labels'] ?? null ) ? $report['coverage']['rejected_labels'] : null,
			'small'    => 'ok' === $status && $total < LostDemand::SMALL_SAMPLE,
			'topics'   => $topics,
		);
	}

	/**
	 * Serie de períodos consecutivos, cada uno por separado.
	 *
	 * @param string $from_day Primer día.
	 * @param string $until_day Último día, exclusivo.
	 * @param int    $days Días de cada período.
	 * @param string $now Instante actual, UTC.
	 * @return list<array<string,mixed>>
	 * @throws InvalidArgumentException Si la serie no es válida.
	 */
	public function periods( string $from_day, string $until_day, int $days, string $now ): array {
		$out = array();
		foreach ( LostDemand::windows( $from_day, $until_day, $days ) as $window ) {
			$out[] = $this->build( $window[0], $window[1], $now );
		}
		return $out;
	}
}
