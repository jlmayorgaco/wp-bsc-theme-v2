<?php
declare(strict_types=1);
namespace BSC\Warehouse;

use BSC_Business_Ledger;
use PDO;

/** All costs are in cents. Charge a unit only on sale and recover it only with explicit evidence. */
final class Costs {
	public function __construct( private Database $db, private array $ledger ) {}

	/** Equal shares by stable line ID. The first lines receive the residual cents. */
	private static function share( int $total, int $index, int $count ): int {
		return intdiv( $total, $count ) + (int) ( $index < $total % $count );
	}

	public function enrich( array $events ): array {
		$cogs = 0;
		$known = true;
		$restored = 0;
		foreach ( $events as $key => $event ) {
			$row = $event['row'];
			if ( 'deposit' === $row['kind'] ) {
				continue;
			}
			$sale = 'sale' === $row['kind'];
			$date = $row['business_day'];
			$cost = $this->db->query( 'SELECT * FROM dw_adjustment WHERE event_key=?', [ $key ] )->fetch( PDO::FETCH_ASSOC );
			if ( !$cost && $sale && !$row['seats'] ) {
				$legacy = $this->ledger['order'][ $row['order_id'] ][ $date ] ?? [];
				if ( isset( $legacy['freight'], $legacy['packing'], $legacy['fee'], $legacy['other'] ) ) {
					$cost = [ 'freight' => $legacy['freight'], 'packing' => $legacy['packing'],
						'commission' => $legacy['fee'], 'service' => $legacy['other'], 'workshop_cost' => 0, 'recovered' => 0 ];
				}
			}
			$lines = $event['lines'];
			ksort( $lines, SORT_NUMERIC );
			$workshops = count( array_filter( array_column( $lines, 'workshop' ), static fn( $w ) => $w > 0 ) );
			$shared = $cost ? $cost['freight'] + $cost['packing'] + $cost['commission'] + $cost['service'] : null;
			$kit = $cost['workshop_cost'] ?? 0;
			$credit = $cost['recovered'] ?? 0;
			if ( ( !$workshops && $kit ) || ( $sale && $credit ) ) {
				throw new \RuntimeException( 'ajuste_incompatible' );
			}
			$restored += $credit;
			if ( $restored && ( !$known || $restored > $cogs ) ) {
				throw new \RuntimeException( 'retorno_excesivo' );
			}
			$i = $j = 0;
			foreach ( $lines as $id => $line ) {
				$unit = 0;
				$batch = null;
				if ( $sale && $line['workshop'] <= 0 ) {
					$sku = $line['sku'];
					$version = $this->db->query(
						'SELECT * FROM dw_cost WHERE sku=? AND valid_from<=? ORDER BY valid_from DESC LIMIT 1',
						[ $sku, $date ]
					)->fetch( PDO::FETCH_ASSOC );
					$previous = BSC_Business_Ledger::at( $this->ledger['cost'][ $sku ] ?? [], $date );
					$unit = $version['unit_cost'] ?? $previous['cost'] ?? null;
					$batch = $version['batch'] ?? null;
					$known = $known && null !== $unit;
					$cogs += $unit * $line['qty'];
				}
				$expense = null === $shared ? null : self::share( $shared, $i, count( $lines ) );
				if ( $line['workshop'] > 0 && null !== $expense ) {
					$expense += self::share( $kit, $j++, $workshops );
				}
				$events[ $key ]['lines'][ $id ] += [
					'unit_cost' => $unit, 'batch' => $batch, 'expense' => $expense,
					'recovered' => $cost ? self::share( $credit, $i, count( $lines ) ) : null,
				];
				++$i;
			}
		}
		return $events;
	}
}
