<?php
/**
 * Importación transaccional de gasto por anuncio.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Analytics;

use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Ports\AdSpendStore;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Escribe por lotes y conserva los días ajenos al archivo. */
final class MySqlAdSpendStore implements AdSpendStore {
	/**
	 * Tabla de inversión diaria del sitio.
	 *
	 * @var string
	 */
	private readonly string $table;

	/**
	 * Evita confirmar escrituras de una conexión ajena al límite transaccional.
	 *
	 * @param wpdb       $db Conexión del sitio.
	 * @param UnitOfWork $work Transacción de la misma conexión.
	 * @throws InvalidArgumentException Si la base o su prefijo no son válidos.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[a-zA-Z0-9_]{1,51}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->table = $db->prefix . 'bsc_bi_ad_day';
	}

	/**
	 * Comprueba las unidades sin cargar las métricas históricas.
	 *
	 * @param list<array<string,int|string>> $rows Filas validadas.
	 * @param string                         $synced_at Instante UTC de importación.
	 * @param callable                       $validate Control de moneda y zona de cada cuenta.
	 * @phpstan-param callable(array<int,array<string,mixed>>):void $validate
	 */
	public function replace( array $rows, string $synced_at, callable $validate ): void {
		$this->work->run(
			function () use ( $rows, $synced_at, $validate ): void {
				// Un solo importador por sitio evita carreras incluso con cuentas nuevas.
				$this->work->lock( 'ad_spend' );
				$units = $this->db->get_results( 'SELECT DISTINCT account_id, timezone_name, currency FROM ' . $this->table, ARRAY_A );
				if ( '' !== $this->db->last_error ) {
					throw new RuntimeException( 'ad_accounts_unavailable' );
				}
				$validate( $units );
				foreach ( array_chunk( $rows, 100 ) as $group ) {
					$this->write( $group, $synced_at );
				}
			}
		);
	}

	/**
	 * Vincula cada escritura al ID de conexión para impedir un reintento en autocommit.
	 *
	 * @param list<array<string,int|string>> $rows Hasta cien filas.
	 * @param string                         $synced_at Sello del lote.
	 * @throws RuntimeException Si falla la escritura.
	 */
	private function write( array $rows, string $synced_at ): void {
		$connection = $this->work->connection_id();
		$values     = array();
		foreach ( $rows as $row ) {
			$values[] = $this->db->prepare(
				'SELECT %s AS account_id, %s AS ad_id, %s AS local_day, %s AS timezone_name, %s AS currency, %s AS adset_id, %s AS campaign_id, %d AS impressions, %d AS clicks, %d AS spend_minor, %s AS synced_at',
				$row['account_id'],
				$row['ad_id'],
				$row['local_day'],
				$row['timezone_name'],
				$row['currency'],
				$row['adset_id'],
				$row['campaign_id'],
				$row['impressions'],
				$row['clicks'],
				$row['spend_minor'],
				$synced_at
			);
		}
		$sql = 'INSERT INTO ' . $this->table . ' (account_id,ad_id,local_day,timezone_name,currency,adset_id,campaign_id,impressions,clicks,spend_minor,synced_at)
			SELECT * FROM (' . implode( ' UNION ALL ', $values ) . ") AS incoming WHERE CONNECTION_ID() = {$connection}
			ON DUPLICATE KEY UPDATE adset_id=incoming.adset_id,campaign_id=incoming.campaign_id,impressions=incoming.impressions,
			clicks=incoming.clicks,spend_minor=incoming.spend_minor,synced_at=incoming.synced_at";
		if ( false === $this->db->query( $sql ) ) {
			throw new RuntimeException( 'ad_write_failed' );
		}
	}
}
