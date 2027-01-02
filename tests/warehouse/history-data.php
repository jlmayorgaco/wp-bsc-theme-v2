<?php
/** 24 synthetic months for DW-08. Deterministic, so the parent and the killed worker read the same source. */
declare(strict_types=1);

const DW_HISTORY_FROM = '2024-01-01 05:00:00';
const DW_HISTORY_UNTIL = '2026-01-01 05:00:00';
const DW_HISTORY_PAGE = 10;
/** Months inside the coverage without any sale. */
const DW_HISTORY_EMPTY = [ '2024-07', '2025-03' ];

final class HistoryOrder extends WC_Order {
	public string $currency = 'COP';
	public function get_currency() { return $this->currency; }
}

/**
 * @return array{orders:array,bank:array,cash:array,pending:array} Orders by ID, bank rows for the transfer
 *         orders, and the independent control per month and tender in cents.
 */
function dw_history(): array {
	$orders = $bank = $cash = $pending = [];
	for ( $i = 0; $i < 24; ++$i ) {
		$month = ( new DateTimeImmutable( '2024-01-01' ) )->modify( "+$i months" )->format( 'Y-m' );
		if ( in_array( $month, DW_HISTORY_EMPTY, true ) ) {
			continue;
		}
		$base = 1000 + $i * 20;
		$make = static function ( int $n, string $method, string $day ) use ( &$orders, $base, $month ): HistoryOrder {
			$order = new HistoryOrder( $base + $n );
			$order->method = $method;
			$order->date = "$month-{$day}T15:00:00Z";
			return $orders[ $order->id ] = $order;
		};
		$add = static function ( string $method, int $cents ) use ( &$cash, $month ): void {
			$cash[ $month ][ $method ] = ( $cash[ $month ][ $method ] ?? 0 ) + $cents;
		};

		$web = $make( 1, 'wompi', '03' );
		$add( 'wompi', 21000000 );
		if ( 0 === $i % 3 ) {
			$refund = refund_fixture( $base + 9 );
			$refund->date = "$month-20T15:00:00Z";
			$web->refunds = [ $refund ];
			$add( 'wompi', -2000000 );
		}
		$make( 2, 'efectivo', '05' );
		$add( 'efectivo', 21000000 );
		$make( 3, 'tarjeta', '07' );
		$add( 'tarjeta', 21000000 );
		$transfer = $make( 4, 'transferencia', '11' );
		if ( 5 === $i % 8 ) {
			// No bank credit: the sale must stay excluded and labelled, never counted as zero or paid.
			$pending[ $month ] = $transfer->id;
		} else {
			$bank[] = sprintf( 'HIST%d,%d,sale,210000,%s-11 16:00:00', $transfer->id, $transfer->id, $month );
			$add( 'transferencia', 21000000 );
		}
		if ( 0 === $i % 6 ) {
			$make( 5, 'wompi', '13' )->currency = 'USD';
		}
		foreach ( [ 6 => '17', 7 => '23', 8 => '27' ] as $n => $day ) {
			$make( $n, 'wompi', $day );
			$add( 'wompi', 21000000 );
		}
	}
	foreach ( $cash as &$methods ) {
		ksort( $methods );
	}
	return compact( 'orders', 'bank', 'cash', 'pending' );
}

/** @return array{0:callable,1:callable} page and order readers; optionally pauses before the second page. */
function dw_history_source( bool $pause = false ): array {
	$orders = dw_history()['orders'];
	$rows = [];
	foreach ( $orders as $id => $order ) {
		$rows[] = [ 'stamp' => str_replace( [ 'T', 'Z' ], [ ' ', '' ], $order->date ), 'source_id' => $id, 'order_id' => $id ];
	}
	usort( $rows, static fn( $a, $b ) => [ $a['stamp'], $a['source_id'] ] <=> [ $b['stamp'], $b['source_id'] ] );
	$calls = 0;
	$page = static function ( $stamp, $id, $until, $limit ) use ( $rows, $pause, &$calls ): array {
		if ( 2 === ++$calls && $pause ) {
			dw_lab_pause();
		}
		return array_slice( array_values( array_filter( $rows, static fn( $r ) => $r['stamp'] < $until
			&& ( $r['stamp'] > $stamp || ( $r['stamp'] === $stamp && $r['source_id'] > $id ) ) ) ), 0, $limit );
	};
	return [ $page, static fn( $id ) => $orders[ $id ] ?? null ];
}
