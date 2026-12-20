<?php
/**
 * Prepara los datos del informe de recompra y guion. No es una vista: la interfaz vive en la app (BI11).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin\Reports;

use BSC\Chat\Application\Analytics\CohortReport;
use BSC\Chat\Application\Analytics\ExperimentReport;
use InvalidArgumentException;

/**
 * Une la cohorte de recompra y la comparación de versiones en una sola respuesta y exporta un CSV agregado.
 *
 * No consulta permisos ni escribe: el controlador de BI11 decide quién puede pedirlo (consulta: `bsc_chat_monitor`,
 * exportación: `bsc_chat_configure`) y deja constancia de la exportación antes de entregar el archivo.
 */
final class RetentionReport {
	public const KINDS = array( 'cohort', 'experiment' );

	private const TIME = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D';
	private const SAFE = '/^[A-Za-z0-9_.:\/-]{0,80}$/D';
	/** Claves con texto explicativo: van en la respuesta, no en el CSV. */
	private const PROSE = array( 'definitions', 'note' );
	private const NAMES = array( 'version', 'topic', 'key', 'currency' );

	/**
	 * Recibe los dos informes.
	 *
	 * @param CohortReport     $cohort Recompra de compradores nuevos.
	 * @param ExperimentReport $experiment Versiones de la guía.
	 */
	public function __construct( private readonly CohortReport $cohort, private readonly ExperimentReport $experiment ) {}

	/**
	 * Datos del informe.
	 *
	 * @param string $kind `cohort` o `experiment`.
	 * @param string $from_day Primer día de Bogotá.
	 * @param string $until_day Último día, exclusivo.
	 * @param string $now Instante actual, UTC.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el tipo o el período no son válidos.
	 */
	public function prepare( string $kind, string $from_day, string $until_day, string $now ): array {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			throw new InvalidArgumentException( 'Unknown report.' );
		}
		$data = 'cohort' === $kind ? $this->cohort->build( $from_day, $until_day, $now ) : $this->experiment->build( $from_day, $until_day, $now );
		return array(
			'kind'   => $kind,
			'period' => array(
				'from'     => $from_day,
				'until'    => $until_day,
				'timezone' => 'America/Bogota',
			),
			'data'   => $data,
			'policy' => array(
				'identity'    => 'Sin identidad no se fusionan compradores.',
				'causal'      => 'Sin tamaños comparables no hay ganador; el informe nunca declara efecto causal.',
				'contact'     => 'Informe de solo lectura. No genera listas de contacto ni reactiva a nadie.',
				'suppression' => 'Un grupo con entre 1 y min_group - 1 casos se oculta; si queda uno solo se oculta también el menor de sus hermanos.',
			),
		);
	}

	/**
	 * Exportación agregada plana: una fila por cifra, con lista cerrada de caracteres.
	 *
	 * @param string $kind `cohort` o `experiment`.
	 * @param string $from_day Primer día.
	 * @param string $until_day Último día, exclusivo.
	 * @param string $now Instante actual, UTC.
	 * @return array{filename:string,rows:int,csv:string}
	 * @throws InvalidArgumentException Si algún valor podría identificar a una persona.
	 */
	public function export( string $kind, string $from_day, string $until_day, string $now ): array {
		$report = $this->prepare( $kind, $from_day, $until_day, $now );
		$lines  = array( 'kind,from,until,path,value' );
		$rows   = 0;
		foreach ( self::flatten( 'data', $report['data'] ) as $path => $value ) {
			$lines[] = implode( ',', array( self::cell( $kind ), self::cell( $from_day ), self::cell( $until_day ), self::cell( $path ), self::cell( $value ) ) );
			++$rows;
		}
		return array(
			'filename' => 'bsc-retention-' . $kind . '-' . $from_day . '-' . $until_day . '.csv',
			'rows'     => $rows,
			'csv'      => implode( "\r\n", $lines ) . "\r\n",
		);
	}

	/**
	 * Aplana un árbol a pares ruta y valor. Las filas de una lista se nombran por su clave, no por su posición.
	 *
	 * @param string $path Ruta actual.
	 * @param mixed  $value Valor.
	 * @return array<string,mixed>
	 */
	private static function flatten( string $path, mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array( $path => $value );
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			$name = (string) $key;
			if ( in_array( $name, self::PROSE, true ) ) {
				continue;
			}
			if ( is_array( $item ) && array_is_list( $value ) ) {
				if ( isset( $item['dimension'], $item['value'] ) && is_string( $item['dimension'] ) && is_string( $item['value'] ) ) {
					$name = $item['dimension'] . '.' . $item['value'];
				} else {
					foreach ( self::NAMES as $field ) {
						if ( isset( $item[ $field ] ) && is_string( $item[ $field ] ) ) {
							$name = $item[ $field ];
							break;
						}
					}
				}
			}
			$out += self::flatten( $path . '.' . $name, $item );
		}
		return $out;
	}

	/**
	 * Escribe una celda del CSV. Solo pasan números, booleanos, vacíos y textos de lista cerrada.
	 *
	 * @param mixed $value Valor.
	 * @throws InvalidArgumentException Si el texto podría contener datos personales.
	 */
	private static function cell( mixed $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( 'Sensitive value.' );
		}
		if ( 1 === preg_match( self::TIME, $value ) ) {
			$value = substr( $value, 0, 10 ) . 'T' . substr( $value, 11, 8 ) . 'Z';
		}
		if ( 1 !== preg_match( self::SAFE, $value ) || str_contains( $value, '//' ) ) {
			throw new InvalidArgumentException( 'Sensitive value.' );
		}
		return 1 === preg_match( '/^[=+\-@]/', $value ) ? "'" . $value : $value;
	}
}
