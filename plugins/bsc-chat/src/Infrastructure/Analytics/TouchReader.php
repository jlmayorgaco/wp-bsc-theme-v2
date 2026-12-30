<?php
/**
 * Lector de toques de origen por episodio.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Analytics;

use BSC\Chat\Ports\AnalyticsStore;
use InvalidArgumentException;

/**
 * Lee toques y episodios del almacén analítico y los entrega sin claves binarias ni campos extra.
 *
 * Solo lee. El almacén omite las claves de huella, así que el vínculo con el pedido es siempre el episodio.
 */
final class TouchReader {
	private const FROM = '1000-01-01 00:00:00.000000';
	private const TO   = '9999-12-31 23:59:59.999999';

	/**
	 * Recibe el almacén.
	 *
	 * @param AnalyticsStore $store Almacén seudónimo de analítica.
	 */
	public function __construct( private readonly AnalyticsStore $store ) {}

	/**
	 * Toques de un episodio, ordenados por hora.
	 *
	 * @param string $episode_id UUID del episodio.
	 * @return array<int,array<string,mixed>>
	 * @throws InvalidArgumentException Si el episodio no es un UUID.
	 */
	public function for_episode( string $episode_id ): array {
		if ( 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $episode_id ) ) {
			throw new InvalidArgumentException( 'Invalid episode.' );
		}
		$rows = array();
		foreach ( $this->store->read( 'touches', self::FROM, self::TO, $episode_id ) as $row ) {
			if ( ( $row['episode_id'] ?? null ) === $episode_id ) {
				$rows[] = $this->clean( $row );
			}
		}
		return $rows;
	}

	/**
	 * Fila del episodio, o null si no existe o ya se purgó.
	 *
	 * @param string $episode_id UUID del episodio.
	 * @return array<string,mixed>|null
	 */
	public function episode( string $episode_id ): ?array {
		foreach ( $this->store->read( 'episodes', self::FROM, self::TO, $episode_id ) as $row ) {
			if ( ( $row['id'] ?? null ) === $episode_id ) {
				return array(
					'id'         => $row['id'],
					'purpose'    => $row['purpose'] ?? null,
					'channel'    => $row['channel'] ?? null,
					'started_at' => $row['started_at'] ?? null,
				);
			}
		}
		return null;
	}

	/**
	 * Toques de un período, sin importar episodio: sirve para contar clics y conversaciones.
	 *
	 * @param string $from Inicio UTC inclusivo.
	 * @param string $until Fin UTC exclusivo.
	 * @return array<int,array<string,mixed>>
	 */
	public function period( string $from, string $until ): array {
		return array_map( fn( array $row ): array => $this->clean( $row ), $this->store->read( 'touches', $from, $until ) );
	}

	/**
	 * Crédito existente de un pedido con el modelo dado, para no degradarlo.
	 *
	 * @param string $episode_id UUID del episodio.
	 * @param string $model Versión del modelo.
	 * @return array<int,array<string,mixed>>
	 */
	public function credits( string $episode_id, string $model ): array {
		return $this->store->read( 'order_credit', self::FROM, self::TO, $episode_id, null, $model );
	}

	/**
	 * Conserva solo los campos de la proyección de toque.
	 *
	 * @param array<string,mixed> $row Fila del almacén.
	 * @return array<string,mixed>
	 */
	private function clean( array $row ): array {
		$out = array();
		foreach ( array( 'id', 'episode_id', 'evidence', 'account_id', 'ad_id', 'campaign_code', 'occurred_at', 'expires_at' ) as $field ) {
			if ( array_key_exists( $field, $row ) ) {
				$out[ $field ] = $row[ $field ];
			}
		}
		return $out;
	}
}
