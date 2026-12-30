<?php
/**
 * Synthetic reconciliation contract. No WordPress or provider calls.
 */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

/** @return array<string,mixed> */
function bi01_reconcile( array $orders, array $events ): array {
	$zone = new DateTimeZone( 'America/Bogota' );
	$day = static fn( string $at ): string => ( new DateTimeImmutable( $at ) )->setTimezone( $zone )->format( 'Y-m-d' );
	$created = $payments = $refunds = $index = $seen = $balances = array();
	$net = $deposit = $paidOrders = $remaining = 0;
	foreach ( $orders as $order ) {
		if ( isset( $index[ $order['id'] ] ) || ! is_int( $order['total'] ) || $order['total'] <= 0 ) {
			throw new InvalidArgumentException( 'Pedido inválido.' );
		}
		$index[ $order['id'] ] = $order;
		$d = $day( $order['created'] );
		$created[ $d ] = ( $created[ $d ] ?? 0 ) + $order['total'];
	}
	// Reconstruct cash in event time. For identical timestamps apply payments before refunds.
	usort( $events, static fn( array $a, array $b ): int => array( $a['at'], 'refund' === $a['kind'] ) <=> array( $b['at'], 'refund' === $b['kind'] ) );
	foreach ( $events as $event ) {
		$id = $event['id'];
		$order = $event['order'];
		$amount = $event['amount'];
		$kind = $event['kind'];
		if ( isset( $seen[ $id ] ) ) {
			if ( $seen[ $id ] !== $event ) {
				throw new InvalidArgumentException( 'Identificador en conflicto.' );
			}
			continue;
		}
		if ( 'thank_you' === $kind && 0 === $amount && isset( $index[ $order ] ) ) {
			$seen[ $id ] = $event;
			continue;
		}
		if ( ! isset( $index[ $order ] ) || ! is_int( $amount ) || $amount <= 0
			|| ! in_array( $kind, array( 'payment', 'deposit', 'refund' ), true ) ) {
			throw new InvalidArgumentException( 'Movimiento inválido.' );
		}
		$seen[ $id ] = $event;
		$d = $day( $event['at'] );
		$balances[ $order ] ??= array( 'received' => 0, 'refunded' => 0, 'full' => false );
		if ( $kind === 'refund' ) {
			$balances[ $order ]['refunded'] += $amount;
			if ( $balances[ $order ]['refunded'] > $balances[ $order ]['received'] ) {
				throw new InvalidArgumentException( 'Reembolso superior al cobro.' );
			}
			$refunds[ $d ] = ( $refunds[ $d ] ?? 0 ) + $amount;
			$net -= $amount;
		} else {
			$balances[ $order ]['received'] += $amount;
			if ( $balances[ $order ]['received'] > $index[ $order ]['total'] ) {
				throw new InvalidArgumentException( 'Cobro superior al pedido.' );
			}
			if ( $kind === 'payment' ) {
				if ( $amount !== $index[ $order ]['total'] || $balances[ $order ]['full'] ) {
					throw new InvalidArgumentException( 'Pago completo inválido.' );
				}
				$balances[ $order ]['full'] = true;
				++$paidOrders;
			} else {
				$deposit += $amount;
			}
			$payments[ $d ] = ( $payments[ $d ] ?? 0 ) + $amount;
			$net += $amount;
		}
	}
	foreach ( $balances as $order => $balance ) {
		$remaining += $index[ $order ]['total'] - $balance['received'];
	}
	ksort( $created );
	ksort( $payments );
	ksort( $refunds );
	$netByDay = array();
	foreach ( array_keys( $payments + $refunds ) as $date ) {
		$netByDay[ $date ] = ( $payments[ $date ] ?? 0 ) - ( $refunds[ $date ] ?? 0 );
	}
	ksort( $netByDay );
	return compact( 'created', 'payments', 'refunds', 'net', 'paidOrders', 'deposit', 'remaining', 'netByDay' );
}

function bi01_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

try {
	$data = json_decode( file_get_contents( __DIR__ . '/../fixtures/analytics/ledger.json' ), true, 512, JSON_THROW_ON_ERROR );
	bi01_check( 'COP' === $data['currency'], 'Moneda inesperada.' );
	$result = bi01_reconcile( $data['orders'], $data['events'] );
	bi01_check( $result === $data['expected'], 'Totales diferentes del contrato.' );
	bi01_check( bi01_reconcile( array_reverse( $data['orders'] ), array_reverse( $data['events'] ) ) === $result, 'Dependencia del orden.' );
	$no_visit = array_filter( $data['events'], static fn( $event ) => 'thank_you' !== $event['kind'] );
	bi01_check( bi01_reconcile( $data['orders'], $no_visit ) === $result, 'Una visita no es un cobro.' );
	$bad = $data['events'];
	$bad[1]['amount']++;
	try {
		bi01_reconcile( $data['orders'], $bad );
		throw new RuntimeException( 'Se aceptó un ID en conflicto.' );
	} catch ( InvalidArgumentException $e ) {
		bi01_check( $e->getMessage() === 'Identificador en conflicto.', 'Rechazo inesperado.' );
	}
	$bad = $data['events'];
	$bad[] = array( 'id' => 'R3', 'order' => 'O3', 'kind' => 'refund', 'method' => 'cod', 'at' => '2026-12-20T12:00:00Z', 'amount' => 1 );
	try {
		bi01_reconcile( $data['orders'], $bad );
		throw new RuntimeException( 'Se aceptó un reembolso excesivo.' );
	} catch ( InvalidArgumentException $e ) {
		bi01_check( $e->getMessage() === 'Reembolso superior al cobro.', 'Rechazo inesperado.' );
	}
	echo "BI01 OK: conciliación, repetición y casos adversos.\n";
} catch ( Throwable $e ) {
	fwrite( STDERR, $e->getMessage() . "\n" );
	exit( 1 );
}
