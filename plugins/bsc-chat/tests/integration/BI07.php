<?php
/**
 * Prueba sintética de sincronización de anuncios.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Analytics\ImportAdSpend;
use BSC\Chat\Application\Analytics\SyncCampaigns;
use BSC\Chat\Infrastructure\Analytics\AdsCsv;
use BSC\Chat\Infrastructure\Analytics\MetaInsightsReader;
use BSC\Chat\Ports\AdSpendStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
require_once __DIR__ . '/../../src/Ports/AdSpendStore.php';
require_once __DIR__ . '/../../src/Ports/AdSpendReader.php';
require_once __DIR__ . '/../../src/Infrastructure/Analytics/AdsCsv.php';
require_once __DIR__ . '/../../src/Infrastructure/Analytics/MetaInsightsReader.php';
require_once __DIR__ . '/../../src/Application/Analytics/ImportAdSpend.php';
require_once __DIR__ . '/../../src/Application/Analytics/SyncCampaigns.php';

/** Almacén transaccional en memoria. */
final class BI07Store implements AdSpendStore {
	/** @var array<string,array<string,int|string>> */
	public array $rows = array();
	public int $writes = 0;

	public function replace( array $rows, string $synced_at, callable $validate ): void {
		$validate( array_values( $this->rows ) );
		$next = $this->rows;
		foreach ( $rows as $row ) {
			$next[ $row['account_id'] . ':' . $row['ad_id'] . ':' . $row['local_day'] ] = $row;
		}
		$this->rows = $next;
		++$this->writes;
	}
}

/** Comprueba una condición de prueba. */
function bi07_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new LogicException( $message );
	}
}

$first = array(
	'account_id' => '123', 'ad_id' => 'ad1', 'adset_id' => 'set1', 'campaign_id' => 'camp1',
	'date_start' => '2026-11-01', 'date_stop' => '2026-11-01', 'impressions' => '100', 'clicks' => '4', 'spend' => '123.45',
);
$second = array_merge( $first, array( 'ad_id' => 'ad2', 'spend' => '2.00' ) );
$mode   = 'normal';
$calls  = array();
$get    = static function ( string $url, array $params, string $token ) use ( &$mode, &$calls, &$first, $second ): array {
	bi07_check( 'https://graph.facebook.com/v23.0/act_123/insights' === $url && 'synthetic' === $token, 'Unsafe destination.' );
	$calls[] = $params;
	if ( 'expired' === $mode ) {
		return array( 'status' => 401, 'body' => '{}' );
	}
	if ( isset( $params['after'] ) ) {
		bi07_check( 'cursor1' === $params['after'], 'Unexpected cursor.' );
		if ( 'rate' === $mode ) {
			return array( 'status' => 429, 'body' => '{}' );
		}
		$row = $second;
		if ( 'foreign' === $mode ) {
			$row['account_id'] = '456';
		}
		if ( 'incomplete' === $mode ) {
			unset( $row['spend'] );
		}
		$body = array( 'data' => array( $row ) );
		if ( 'cycle' === $mode ) {
			$body['paging'] = array( 'next' => 'https://evil.invalid/', 'cursors' => array( 'after' => 'cursor1' ) );
		}
	} else {
		$body = array( 'data' => array( $first ), 'paging' => array( 'next' => 'https://evil.invalid/', 'cursors' => array( 'after' => 'cursor1' ) ) );
	}
	return array( 'status' => 200, 'body' => json_encode( $body, JSON_THROW_ON_ERROR ) );
};
$store  = new BI07Store();
$reader = new MetaInsightsReader( '123', 'v23.0', 'synthetic', 'America/Bogota', 'COP', $get );
$import = new ImportAdSpend( $reader, $store );
$last   = null;
$sync   = new SyncCampaigns(
	$import,
	static function () use ( &$last ): ?string { return $last; },
	static function ( string $day ) use ( &$last ): void { $last = $day; },
	'America/Bogota'
);
$now = new DateTimeImmutable( '2026-11-02T12:00:00Z' );
bi07_check( 2 === $sync->sync( '2026-11-01', $now ) && '2026-11-01' === $last && 2 === count( $calls ), 'Initial sync.' );
$first['spend'] = '120.00';
bi07_check( 2 === $sync->sync( '2026-11-01', $now ) && 2 === count( $store->rows ), 'Restart.' );
$csv = "account_id,ad_id,local_day,timezone_name,currency,adset_id,campaign_id,impressions,clicks,spend_minor\n"
	. "123,ad1,2026-11-01,America/Bogota,COP,set1,camp1,100,4,12000\n"
	. '123,ad2,2026-11-01,America/Bogota,COP,set1,camp1,100,4,200';
bi07_check( ( new AdsCsv() )->read( $csv ) === array_values( $store->rows ), 'CSV reconciliation.' );
$before = $store->rows;
$writes = $store->writes;
foreach ( array( 'rate', 'expired', 'foreign', 'incomplete', 'cycle' ) as $mode ) {
	try {
		$sync->sync( '2026-11-01', $now );
		throw new LogicException( 'Invalid response accepted.' );
	} catch ( RuntimeException $expected ) {
		bi07_check( $before === $store->rows && $writes === $store->writes && '2026-11-01' === $last, 'Partial publication.' );
	}
}
echo "BI07 OK\n";
