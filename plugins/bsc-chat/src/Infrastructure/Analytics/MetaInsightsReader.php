<?php
/**
 * Lectura de estadísticas publicitarias de Meta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Analytics;

use BSC\Chat\Application\Analytics\EmptyAdPeriod;
use BSC\Chat\Ports\AdSpendReader;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/** Lee páginas de una cuenta fija mediante un transporte de solo lectura. */
final class MetaInsightsReader implements AdSpendReader {
	/**
	 * Transporte de lectura autenticada.
	 *
	 * @var Closure(string,array<string,string>,string):array{status:int,body:string}
	 */
	private readonly Closure $get;

	/**
	 * Fija la cuenta y el destino antes de leer estadísticas.
	 *
	 * @param string   $account Identificador numérico de cuenta.
	 * @param string   $version Versión permitida de Graph API.
	 * @param string   $token Token custodiado en el servidor.
	 * @param string   $timezone Zona de la cuenta.
	 * @param string   $currency Moneda de la cuenta.
	 * @param callable $get Transporte GET que devuelve status y body JSON.
	 * @phpstan-param callable(string,array<string,string>,string):array{status:int,body:string} $get
	 * @throws InvalidArgumentException Si se recibe una configuración no válida.
	 */
	public function __construct(
		private readonly string $account,
		private readonly string $version,
		#[\SensitiveParameter] private readonly string $token,
		private readonly string $timezone,
		private readonly string $currency,
		callable $get
	) {
		if ( ! preg_match( '/^[0-9]{1,24}$/D', $account ) || ! in_array( $version, array( 'v23.0' ), true )
			|| '' === $token || preg_match( '/[\r\n]/', $token )
			|| ! in_array( $timezone, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true )
			|| ! in_array( $currency, array( 'COP', 'USD', 'EUR' ), true ) ) {
			throw new InvalidArgumentException( 'Invalid insights configuration.' );
		}
		$this->get = Closure::fromCallable( $get );
	}

	/**
	 * Lee todas las páginas y valida el lote antes de entregarlo.
	 *
	 * @param string $source Período JSON con since y until inclusivos.
	 * @return array<int,array<string,int|string>> Filas diarias completas.
	 * @throws InvalidArgumentException Si el período es inválido.
	 * @throws RuntimeException Si la respuesta no permite completar el lote.
	 */
	public function read( string $source ): array {
		$period = json_decode( $source, true );
		if ( ! is_array( $period ) || 2 !== count( $period ) || ! isset( $period['since'], $period['until'] )
			|| ! is_string( $period['since'] ) || ! is_string( $period['until'] ) ) {
			throw new InvalidArgumentException( 'Invalid insights period.' );
		}
		foreach ( array( $period['since'], $period['until'] ) as $day ) {
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, new DateTimeZone( 'UTC' ) );
			if ( false === $date || $date->format( 'Y-m-d' ) !== $day || (int) $date->format( 'Y' ) < 1000 ) {
				throw new InvalidArgumentException( 'Invalid insights period.' );
			}
		}
		$start = new DateTimeImmutable( $period['since'] );
		$end   = new DateTimeImmutable( $period['until'] );
		if ( $end < $start || $start->diff( $end )->days > 89 ) {
			throw new InvalidArgumentException( 'Invalid insights period.' );
		}
		$url     = 'https://graph.facebook.com/' . $this->version . '/act_' . $this->account . '/insights';
		$params  = array(
			'level'          => 'ad',
			'time_increment' => '1',
			'fields'         => 'account_id,ad_id,adset_id,campaign_id,date_start,date_stop,impressions,clicks,spend',
			'time_range'     => sprintf( '{"since":"%s","until":"%s"}', $period['since'], $period['until'] ),
			'limit'          => '100',
		);
		$rows    = array();
		$cursors = array();
		for ( $page = 0; $page < 50; ++$page ) {
			try {
				$response = ( $this->get )( $url, $params, $this->token );
			} catch ( \Throwable $error ) {
				throw new RuntimeException( 'Insights transport failed.' );
			}
			if ( 200 !== $response['status'] || strlen( $response['body'] ) > 1048576 ) {
				throw new RuntimeException( 'Insights request failed.' );
			}
			$body = json_decode( $response['body'], true );
			if ( ! is_array( $body ) || isset( $body['error'] ) || ! isset( $body['data'] ) || ! is_array( $body['data'] ) || ! array_is_list( $body['data'] ) ) {
				throw new RuntimeException( 'Incomplete insights response.' );
			}
			if ( array_key_exists( 'paging', $body ) && ! is_array( $body['paging'] ) ) {
				throw new RuntimeException( 'Invalid insights paging.' );
			}
			foreach ( $body['data'] as $item ) {
				$rows[] = $this->row( $item, $period['since'], $period['until'] );
				if ( count( $rows ) > 5000 ) {
					throw new RuntimeException( 'Insights batch too large.' );
				}
			}
			if ( ! isset( $body['paging']['next'] ) ) {
				if ( array() === $rows ) {
					throw new EmptyAdPeriod( 'Empty insights batch.' );
				}
				// BI06 valida duplicados, identificadores y números antes de escribir.
				$csv = "account_id,ad_id,local_day,timezone_name,currency,adset_id,campaign_id,impressions,clicks,spend_minor\n";
				foreach ( $rows as $row ) {
					$csv .= implode( ',', $row ) . "\n";
				}
				return ( new AdsCsv() )->read( $csv );
			}
			$cursor = $body['paging']['cursors']['after'] ?? null;
			if ( ! is_string( $cursor ) || ! preg_match( '/^[a-zA-Z0-9_+=\/-]{1,512}$/D', $cursor ) || isset( $cursors[ $cursor ] ) ) {
				throw new RuntimeException( 'Invalid insights cursor.' );
			}
			$cursors[ $cursor ] = true;
			$params['after']    = $cursor;
		}
		throw new RuntimeException( 'Insights page limit exceeded.' );
	}

	/**
	 * Normaliza importes y comprueba el alcance de cada fila.
	 *
	 * @param mixed  $item Fila del proveedor.
	 * @param string $since Inicio del período.
	 * @param string $until Fin del período.
	 * @return array<int,string> Campos en orden CSV.
	 * @throws RuntimeException Si faltan campos o la cuenta no coincide.
	 */
	private function row( mixed $item, string $since, string $until ): array {
		if ( ! is_array( $item ) ) {
			throw new RuntimeException( 'Invalid insights row.' );
		}
		foreach ( array( 'account_id', 'ad_id', 'adset_id', 'campaign_id', 'date_start', 'date_stop', 'impressions', 'clicks', 'spend' ) as $field ) {
			if ( ! isset( $item[ $field ] ) || ! is_string( $item[ $field ] ) ) {
				throw new RuntimeException( 'Incomplete insights row.' );
			}
		}
		if ( $this->account !== $item['account_id'] || $item['date_start'] !== $item['date_stop']
			|| $item['date_start'] < $since || $item['date_start'] > $until
			|| ! preg_match( '/^[0-9]+(?:\.[0-9]{1,2})?$/D', $item['spend'] ) ) {
			throw new RuntimeException( 'Invalid insights row.' );
		}
		// Impide que datos del proveedor introduzcan columnas o filas CSV.
		foreach ( $item as $value ) {
			if ( ! is_string( $value ) || strpbrk( $value, ",\r\n\"" ) !== false ) {
				throw new RuntimeException( 'Invalid insights row.' );
			}
		}
		$parts = explode( '.', $item['spend'] );
		$minor = ltrim( $parts[0] . str_pad( $parts[1] ?? '', 2, '0' ), '0' );
		return array( $this->account, $item['ad_id'], $item['date_start'], $this->timezone, $this->currency, $item['adset_id'], $item['campaign_id'], $item['impressions'], $item['clicks'], '' === $minor ? '0' : $minor );
	}
}
