<?php
/**
 * CSV de inversión diaria.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Analytics;

use BSC\Chat\Ports\AdSpendReader;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Formato UTF-8 sin BOM, separador coma, encabezado fijo y gasto en unidades menores enteras.
 * Los identificadores son códigos ASCII en minúsculas de hasta 24 caracteres. No se admiten fórmulas.
 * Ejemplo de encabezado
 * account_id,ad_id,local_day,timezone_name,currency,adset_id,campaign_id,impressions,clicks,spend_minor
 * acct,ad1,2026-11-01,America/Bogota,COP,set1,camp1,100,4,12345
 *
 * La fecha corresponde a la zona de la cuenta. COP, USD y EUR usan dos decimales.
 * El lote contiene solo filas por anuncio y día, sin totales de campaña.
 * Se admiten hasta 5000 filas y 1048576 bytes. Las filas ausentes se conservan.
 */
final class AdsCsv implements AdSpendReader {
	private const HEADER    = array( 'account_id', 'ad_id', 'local_day', 'timezone_name', 'currency', 'adset_id', 'campaign_id', 'impressions', 'clicks', 'spend_minor' );
	private const MAX_BYTES = 1048576;
	private const MAX_ROWS  = 5000;

	/**
	 * Valida todas las filas, incluidas las claves repetidas.
	 *
	 * @param string $source Contenido CSV.
	 * @return array<int,array<string,int|string>>
	 * @throws InvalidArgumentException Si el formato o los valores son inválidos.
	 */
	public function read( string $source ): array {
		if ( '' === $source || strlen( $source ) > self::MAX_BYTES || str_contains( $source, "\0" ) ) {
			throw new InvalidArgumentException( 'Invalid ads CSV size.' );
		}
		$lines = preg_split( '/\r\n|\n|\r/', rtrim( $source, "\r\n" ) );
		if ( false === $lines || count( $lines ) < 2 || count( $lines ) > self::MAX_ROWS + 1 || self::HEADER !== str_getcsv( $lines[0], ',', '"', '' ) ) {
			throw new InvalidArgumentException( 'Invalid ads CSV header or row count.' );
		}
		$rows     = array();
		$keys     = array();
		$accounts = array();
		foreach ( array_slice( $lines, 1 ) as $line ) {
			$values = str_getcsv( $line, ',', '"', '' );
			if ( count( $values ) !== count( self::HEADER ) ) {
				throw new InvalidArgumentException( 'Invalid ads CSV row.' );
			}
			$row = array_combine( self::HEADER, $values );
			foreach ( array( 'account_id', 'ad_id', 'adset_id', 'campaign_id' ) as $field ) {
				if ( ! is_string( $row[ $field ] ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,23}$/D', $row[ $field ] ) ) {
					throw new InvalidArgumentException( 'Invalid ads CSV identifier.' );
				}
			}
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $row['local_day'], new DateTimeZone( 'UTC' ) );
			if ( false === $date || $date->format( 'Y-m-d' ) !== $row['local_day'] || (int) $date->format( 'Y' ) < 1000
				|| ! in_array( $row['timezone_name'], DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true )
				|| ! in_array( $row['currency'], array( 'COP', 'USD', 'EUR' ), true ) ) {
				throw new InvalidArgumentException( 'Invalid ads CSV date, zone or currency.' );
			}
			foreach ( array( 'impressions', 'clicks', 'spend_minor' ) as $field ) {
				$value = $row[ $field ];
				if ( ! is_string( $value ) || ! preg_match( '/^(0|[1-9][0-9]*)$/D', $value ) || (string) (int) $value !== $value ) {
					throw new InvalidArgumentException( 'Invalid ads CSV number.' );
				}
				$row[ $field ] = (int) $value;
			}
			$key      = $row['account_id'] . ':' . $row['ad_id'] . ':' . $row['local_day'];
			$metadata = $row['timezone_name'] . ':' . $row['currency'];
			if ( isset( $keys[ $key ] ) || ( isset( $accounts[ $row['account_id'] ] ) && $accounts[ $row['account_id'] ] !== $metadata ) ) {
				throw new InvalidArgumentException( 'Duplicate or inconsistent ads CSV row.' );
			}
			$keys[ $key ]                   = true;
			$accounts[ $row['account_id'] ] = $metadata;
			$rows[]                         = $row;
		}
		return $rows;
	}
}
