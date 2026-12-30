<?php
/**
 * Prepara los datos de campañas (gasto, neto, ROAS y cobertura) para el panel de reportes (BI11). No es una vista.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin\Reports;

use Closure;
use InvalidArgumentException;

/**
 * Envuelve el reporte `campaigns` de BI10 (retorno vinculado de BI08) y añade un bloque `panel`: un resumen por moneda con el
 * gasto, el neto, el ROAS y la cobertura, y los vacíos (`gaps`). Las monedas nunca se suman entre sí. Cobros (neto vinculado),
 * gasto de los anuncios y episodios se informan por separado, como en el reporte. Un gasto que falta es `null`, no 0: el ROAS
 * de esa moneda solo usa los anuncios con base de cálculo y la pantalla debe decirlo.
 *
 * No consulta permisos ni escribe. Sin datos personales: solo reenvía lo que ya trae el reporte.
 */
final class CampaignReport {
	/**
	 * Función de lectura.
	 *
	 * @var Closure
	 */
	private Closure $build;

	/**
	 * Función de exportación.
	 *
	 * @var Closure
	 */
	private Closure $export;

	/**
	 * Recibe las dos funciones de BI10.
	 *
	 * @param callable $build `fn( string $kind, string $from, string $until, array $channels, string $now ): array`.
	 * @param callable $export Igual, devuelve `array{filename:string,rows:int,csv:string}`.
	 */
	public function __construct( callable $build, callable $export ) {
		$this->build  = Closure::fromCallable( $build );
		$this->export = Closure::fromCallable( $export );
	}

	/**
	 * Datos del panel.
	 *
	 * @param string $from_day Primer día de Bogotá.
	 * @param string $until_day Último día, exclusivo.
	 * @param string $now Instante actual, UTC.
	 * @return array<string,mixed> El reporte y su bloque `panel`.
	 * @throws InvalidArgumentException Si el reporte llega fuera de contrato.
	 */
	public function prepare( string $from_day, string $until_day, string $now ): array {
		$report = ( $this->build )( 'campaigns', $from_day, $until_day, array( 'whatsapp', 'instagram' ), $now );
		if ( ! is_array( $report ) || 'campaigns' !== ( $report['kind'] ?? null ) || ! is_array( $report['data']['totals'] ?? null ) || ! is_array( $report['data']['ads'] ?? null ) || ! is_array( $report['freshness'] ?? null ) ) {
			throw new InvalidArgumentException( 'Report out of contract.' );
		}
		$data    = $report['data'];
		$summary = array();
		foreach ( $data['totals'] as $row ) {
			$summary[] = array(
				'currency'   => $row['currency'] ?? null,
				'spend'      => $row['spend_minor'] ?? null,
				'net'        => $row['linked_net_minor'] ?? null,
				'orders'     => $row['linked_orders'] ?? null,
				'roas_milli' => $row['roas_milli'] ?? null,
				'no_spend'   => $row['ads_without_spend'] ?? null,
				'suppressed' => true === ( $row['suppressed'] ?? null ),
			);
		}
		return $report + array(
			'panel' => array(
				'view'     => 'total',
				'coverage' => $data['method']['coverage_pct'] ?? null,
				'summary'  => $summary,
				'notes'    => array( 'roas_basis', 'currencies_apart', 'spend_apart' ),
				'gaps'     => $this->gaps( $report ),
			),
		);
	}

	/**
	 * Exportación agregada: la misma que el panel, en CSV plano.
	 *
	 * @param string $from_day Primer día.
	 * @param string $until_day Último día, exclusivo.
	 * @param string $now Instante actual, UTC.
	 * @return array{filename:string,rows:int,csv:string}
	 * @throws InvalidArgumentException Si la respuesta llega fuera de contrato.
	 */
	public function export( string $from_day, string $until_day, string $now ): array {
		$file = ( $this->export )( 'campaigns', $from_day, $until_day, array( 'whatsapp', 'instagram' ), $now );
		if ( ! is_array( $file ) || ! is_string( $file['csv'] ?? null ) || ! is_int( $file['rows'] ?? null ) || ! is_string( $file['filename'] ?? null ) ) {
			throw new InvalidArgumentException( 'Export out of contract.' );
		}
		return array_intersect_key( $file, array_flip( array( 'filename', 'rows', 'csv' ) ) );
	}

	/**
	 * Razones por las que una cifra no debe leerse como cero.
	 *
	 * @param array<string,mixed> $report Reporte.
	 * @return list<string> `no_facts`, `stale`, `no_ads`, `spend_missing`, `suppressed`, `no_coverage`, `provisional`, `partial_period`.
	 */
	private function gaps( array $report ): array {
		$gaps      = array();
		$data      = $report['data'];
		$freshness = $report['freshness'];
		if ( null === ( $freshness['newest_fact_at'] ?? null ) ) {
			$gaps[] = 'no_facts';
		} elseif ( true === ( $freshness['stale'] ?? null ) ) {
			$gaps[] = 'stale';
		}
		if ( array() === $data['ads'] ) {
			$gaps[] = 'no_ads';
		}
		$missing = false;
		foreach ( $data['ads'] as $ad ) {
			$missing = $missing || ( null === ( $ad['spend_minor'] ?? null ) && true !== ( $ad['suppressed'] ?? null ) );
		}
		foreach ( $data['totals'] as $row ) {
			$missing = $missing || ( $row['ads_without_spend'] ?? 0 ) > 0;
		}
		if ( $missing ) {
			$gaps[] = 'spend_missing';
		}
		$hidden = false;
		foreach ( array_merge( $data['totals'], $data['ads'] ) as $row ) {
			$hidden = $hidden || true === ( $row['suppressed'] ?? null );
		}
		if ( $hidden ) {
			$gaps[] = 'suppressed';
		}
		if ( null === ( $data['method']['coverage_pct'] ?? null ) ) {
			$gaps[] = 'no_coverage';
		}
		if ( true === ( $data['provisional'] ?? null ) ) {
			$gaps[] = 'provisional';
		}
		if ( true === ( $report['period']['partial'] ?? null ) ) {
			$gaps[] = 'partial_period';
		}
		return $gaps;
	}
}
