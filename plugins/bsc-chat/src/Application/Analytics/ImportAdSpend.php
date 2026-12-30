<?php
/**
 * Importación de inversión publicitaria.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Ports\AdSpendReader;
use BSC\Chat\Ports\AdSpendStore;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Reemplaza las filas diarias incluidas en el lote por su valor absoluto. */
final class ImportAdSpend {
	/**
	 * Recibe la fuente y el almacén transaccional.
	 *
	 * @param AdSpendReader $reader Lector del lote.
	 * @param AdSpendStore  $store Almacén analítico.
	 */
	public function __construct(
		private readonly AdSpendReader $reader,
		private readonly AdSpendStore $store
	) {}

	/**
	 * Valida el lote y reemplaza sus filas en una sola transacción.
	 *
	 * @param string $source Contenido del archivo.
	 * @param string $synced_at Fecha UTC con microsegundos.
	 * @return int Número de filas procesadas.
	 * @throws InvalidArgumentException Si hay datos inválidos o incompatibles.
	 */
	public function import( string $source, string $synced_at ): int {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s.u', $synced_at, new DateTimeZone( 'UTC' ) );
		if ( false === $date || $date->format( 'Y-m-d H:i:s.u' ) !== $synced_at || (int) $date->format( 'Y' ) < 1000 ) {
			throw new InvalidArgumentException( 'Invalid synchronization date.' );
		}
		$rows = $this->reader->read( $source );
		$this->store->replace(
			$rows,
			$synced_at,
			static function ( array $units ) use ( $rows ): void {
				$accounts = array();
				foreach ( $rows as $row ) {
					$accounts[ $row['account_id'] ] = array( $row['timezone_name'], $row['currency'] );
				}
				foreach ( $units as $existing ) {
					$account = strtolower( (string) $existing['account_id'] );
					if ( isset( $accounts[ $account ] ) && array( $existing['timezone_name'], $existing['currency'] ) !== $accounts[ $account ] ) {
						throw new InvalidArgumentException( 'Advertising account metadata changed.' );
					}
				}
			}
		);
		return count( $rows );
	}
}
