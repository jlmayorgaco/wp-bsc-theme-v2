<?php
/**
 * Prueba aislada de importación de pauta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Analytics\ImportAdSpend;
use BSC\Chat\Infrastructure\Analytics\AdsCsv;
use BSC\Chat\Ports\AdSpendStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
require_once __DIR__ . '/../../src/Ports/AdSpendStore.php';
require_once __DIR__ . '/../../src/Ports/AdSpendReader.php';
require_once __DIR__ . '/../../src/Infrastructure/Analytics/AdsCsv.php';
require_once __DIR__ . '/../../src/Application/Analytics/ImportAdSpend.php';

/** Almacén sintético con transacción reversible. */
final class BI06Store implements AdSpendStore {
	/** @var array<string,array<string,int|string>> */
	public array $rows = array();
	public bool $fail = false;

	public function replace( array $rows, string $synced_at, callable $validate ): void {
		$validate( array_values( $this->rows ) );
		$next = $this->rows;
		foreach ( $rows as $fact ) {
			if ( $this->fail && 'ad2' === $fact['ad_id'] ) {
				throw new RuntimeException( 'Simulated failure.' );
			}
			$fact['synced_at'] = $synced_at;
			$next[ $fact['account_id'] . ':' . $fact['ad_id'] . ':' . $fact['local_day'] ] = $fact;
		}
		$this->rows = $next;
	}
}

/** @param bool $condition Condición esperada. @param string $message Descripción del fallo. */
function bi06_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$header = "account_id,ad_id,local_day,timezone_name,currency,adset_id,campaign_id,impressions,clicks,spend_minor\n";
$first  = 'acct,ad1,2026-11-01,America/Bogota,COP,set1,camp1,100,4,12345';
$second = 'acct,ad2,2026-11-01,America/Bogota,COP,set1,camp1,20,0,200';
$stamp  = '2026-11-02 00:00:00.000000';
$store  = new BI06Store();
$import = new ImportAdSpend( new AdsCsv(), $store );
bi06_check( 2 === $import->import( $header . $first . "\n" . $second, $stamp ), 'Initial import.' );
$import->import( $header . $first . "\n" . $second, $stamp );
$import->import( $header . str_replace( '12345', '12000', $first ), $stamp );
bi06_check( 2 === count( $store->rows ) && 12000 === $store->rows['acct:ad1:2026-11-01']['spend_minor'], 'Replacement and zero-sale ad.' );
$before = $store->rows;
foreach ( array(
	$first . "\n" . $first,
	str_replace( '12345', '-1', $first ),
	str_replace( '12345', '=1+2', $first ),
	str_replace( '2026-11-01', '2026-02-30', $first ),
	str_replace( 'COP', 'USD', $first ),
	str_replace( 'America/Bogota', 'UTC', $first ),
	$first . "\n" . str_replace( 'COP', 'USD', $second ),
	str_repeat( 'x', 1048577 ),
) as $invalid ) {
	try {
		$import->import( $header . $invalid, $stamp );
		throw new RuntimeException( 'Invalid input accepted.' );
	} catch ( InvalidArgumentException $expected ) {
		bi06_check( $before === $store->rows, 'Invalid input changed store.' );
	}
}
$store->fail = true;
try {
	$import->import( $header . $first . "\n" . $second, $stamp );
	throw new LogicException( 'Failure not propagated.' );
} catch ( RuntimeException $expected ) {
	bi06_check( $before === $store->rows, 'Failed batch changed store.' );
}
echo "BI06 OK\n";
