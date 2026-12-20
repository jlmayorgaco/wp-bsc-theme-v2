<?php
/**
 * Prepara los datos de atención, horas, productos y comentarios para el panel de reportes (BI11). No es una vista.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin\Reports;

use Closure;
use InvalidArgumentException;

/**
 * Envuelve los reportes de BI10 (`BuildReport::build` y `export`, que entran por función) y añade un bloque `panel` con lo
 * que la pantalla necesita para no inventar nada: la vista pedida (WhatsApp, Instagram o total), la unidad que se cuenta, las
 * aclaraciones (por ejemplo, que un comentario no es un chat) y los vacíos (`gaps`). Un vacío es una razón por la que una cifra
 * no debe leerse como cero: sin hechos, sincronización atrasada, universo suprimido, pocas muestras para un percentil.
 *
 * No consulta permisos ni escribe: el controlador decide quién puede pedirlo (consulta: `bsc_chat_monitor`, exportación:
 * `bsc_chat_configure`) y audita la exportación. Sin datos personales: solo reenvía lo que ya trae el reporte.
 */
final class ConversationReport {
	public const KINDS    = array( 'service', 'hours', 'products', 'comments' );
	public const CHANNELS = array( 'whatsapp', 'instagram' );

	/** Ruta del recuento principal de cada reporte, para saber si hay datos. */
	private const COUNT = array(
		'service'  => array( 'metrics', 'first_useful', 'total', 'n' ),
		'hours'    => array( 'starts', 'total', 'n' ),
		'products' => array( 'totals', 'events' ),
		'comments' => array( 'created', 'total', 'n' ),
	);

	/** Qué cuenta cada reporte. */
	private const UNITS = array(
		'service'  => 'chats',
		'hours'    => 'chats',
		'products' => 'lines',
		'comments' => 'comments',
	);

	/** Aclaraciones por reporte. */
	private const NOTES = array(
		'service'  => array( 'chats_only', 'percentiles' ),
		'hours'    => array( 'chats_only', 'partial_weeks' ),
		'products' => array( 'lines_not_chats', 'currencies_apart' ),
		'comments' => array( 'comments_are_not_chats' ),
	);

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
	 * @param string      $kind `service`, `hours`, `products` o `comments`.
	 * @param string      $from_day Primer día de Bogotá.
	 * @param string      $until_day Último día, exclusivo.
	 * @param string|null $channel Un canal o null para el total de WhatsApp e Instagram.
	 * @param string      $now Instante actual, UTC.
	 * @return array<string,mixed> El reporte y su bloque `panel`.
	 * @throws InvalidArgumentException Si el tipo o el canal no son válidos, o el reporte llega fuera de contrato.
	 */
	public function prepare( string $kind, string $from_day, string $until_day, ?string $channel, string $now ): array {
		$channels = $this->channels( $kind, $channel );
		$report   = ( $this->build )( $kind, $from_day, $until_day, $channels, $now );
		if ( ! is_array( $report ) || ( $report['kind'] ?? null ) !== $kind || ! is_array( $report['data'] ?? null ) || ! is_array( $report['freshness'] ?? null ) ) {
			throw new InvalidArgumentException( 'Report out of contract.' );
		}
		return $report + array(
			'panel' => array(
				'view'  => null === $channel ? 'total' : $channel,
				'unit'  => self::UNITS[ $kind ],
				'notes' => self::NOTES[ $kind ],
				'gaps'  => $this->gaps( $kind, $report ),
			),
		);
	}

	/**
	 * Exportación agregada: la misma que el panel, en CSV plano.
	 *
	 * @param string      $kind Tipo.
	 * @param string      $from_day Primer día.
	 * @param string      $until_day Último día, exclusivo.
	 * @param string|null $channel Un canal o el total.
	 * @param string      $now Instante actual, UTC.
	 * @return array{filename:string,rows:int,csv:string}
	 * @throws InvalidArgumentException Si el tipo o el canal no son válidos, o la respuesta llega fuera de contrato.
	 */
	public function export( string $kind, string $from_day, string $until_day, ?string $channel, string $now ): array {
		$file = ( $this->export )( $kind, $from_day, $until_day, $this->channels( $kind, $channel ), $now );
		if ( ! is_array( $file ) || ! is_string( $file['csv'] ?? null ) || ! is_int( $file['rows'] ?? null ) || ! is_string( $file['filename'] ?? null ) ) {
			throw new InvalidArgumentException( 'Export out of contract.' );
		}
		return array_intersect_key( $file, array_flip( array( 'filename', 'rows', 'csv' ) ) );
	}

	/**
	 * Canales de la vista pedida.
	 *
	 * @param string      $kind Tipo.
	 * @param string|null $channel Canal pedido.
	 * @return list<string>
	 * @throws InvalidArgumentException Si el tipo o el canal no son válidos.
	 */
	private function channels( string $kind, ?string $channel ): array {
		if ( ! in_array( $kind, self::KINDS, true ) || ( null !== $channel && ! in_array( $channel, self::CHANNELS, true ) ) ) {
			throw new InvalidArgumentException( 'Invalid report request.' );
		}
		return null === $channel ? self::CHANNELS : array( $channel );
	}

	/**
	 * Razones por las que una cifra no debe leerse como cero.
	 *
	 * @param string              $kind Tipo.
	 * @param array<string,mixed> $report Reporte.
	 * @return list<string> `no_facts`, `stale`, `suppressed`, `no_data`, `few_samples`, `partial_period`.
	 */
	private function gaps( string $kind, array $report ): array {
		$gaps      = array();
		$freshness = $report['freshness'];
		if ( null === ( $freshness['newest_fact_at'] ?? null ) ) {
			$gaps[] = 'no_facts';
		} elseif ( true === ( $freshness['stale'] ?? null ) ) {
			$gaps[] = 'stale';
		}
		$count = $report['data'];
		foreach ( self::COUNT[ $kind ] as $step ) {
			$count = is_array( $count ) && array_key_exists( $step, $count ) ? $count[ $step ] : null;
		}
		if ( null === $count ) {
			$gaps[] = 'suppressed';
		} elseif ( 0 === $count && ! in_array( 'no_facts', $gaps, true ) ) {
			$gaps[] = 'no_data';
		}
		if ( 'service' === $kind ) {
			foreach ( $report['data']['metrics'] ?? array() as $metric ) {
				if ( 'few_samples' === ( $metric['total']['percentile_reason'] ?? null ) ) {
					$gaps[] = 'few_samples';
					break;
				}
			}
		}
		if ( true === ( $report['period']['partial'] ?? null ) ) {
			$gaps[] = 'partial_period';
		}
		return $gaps;
	}
}
