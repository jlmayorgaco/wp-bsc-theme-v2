<?php
/**
 * OPS-02. Offline cases for the replenishment suggestion with synthetic stock and sales series.
 * No WordPress, database or network: every helper the modules could call to write is absent.
 */
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
foreach ( array( 'ledger', 'purchasing', 'replenishment' ) as $module ) {
	require __DIR__ . '/../plugins/bsc-business/' . $module . '.php';
}
$passed = 0;
$failed = 0;
function ops_assert( bool $pass, string $name ): void {
	global $passed, $failed;
	$pass ? ++$passed : ++$failed;
	echo ( $pass ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
}
/** @return array{0:array<string,int>,1:array<string,int>} Observations and sales from per-day callbacks. */
function ops_series( int $n, callable $stock, callable $sold ): array {
	$obs   = array();
	$sales = array();
	for ( $i = 0; $i < $n; ++$i ) {
		$date           = ( new DateTimeImmutable( '2026-03-01' ) )->modify( '+' . $i . ' days' )->format( 'Y-m-d' );
		$obs[ $date ]   = $stock( $i );
		$sales[ $date ] = $sold( $i );
	}
	return array( $obs, $sales );
}
$today = new DateTimeImmutable( '2026-05-01', new DateTimeZone( 'America/Bogota' ) );
$quote = array(
	'supplier' => 'Proveedor sintético', 'cost' => 10, 'fx' => 4000, 'logistics' => 5000, 'price' => 90000, 'variable' => 5000,
	'monthly' => null, 'lead' => 7, 'review' => 14, 'safety' => 3, 'incoming' => 0, 'eta' => '', 'pack' => 1, 'minimum' => 2,
	'expires' => '2026-06-30',
);
$item = static fn( int $stock ): array => array( 'name' => 'Variante sintética', 'stock' => $stock, 'active' => true );

// 1. A 30-day stock-out at the end of the window: rate uses the 26 days with stock, not zero.
[ $obs, $sales ] = ops_series( 56, static fn( $i ) => $i < 26 ? 6 : 0, static fn( $i ) => $i < 26 ? 2 : 0 );
$demand = BSC_Business_Purchasing::demand( $obs, $sales );
ops_assert( 2.0 === $demand['rate'] && 26 === $demand['days'] && 56 === $demand['observed'], 'Agotado de 30 días: ritmo 2/día medido solo en los 26 días con stock' );
ops_assert( 'censored' === BSC_Business_Replenishment::status( $demand, 0 ), 'Agotado de 30 días queda marcado como demanda censurada' );
$row = BSC_Business_Replenishment::annotate( BSC_Business_Purchasing::evaluate( $item( 0 ), $quote, $demand, $today ), $demand, $obs, $sales, 3, $quote );
ops_assert( isset( $row['qty'] ) && $row['qty'] > 0 && 'Ambas piden' === $row['compare'], 'Agotado de 30 días no produce sugerido cero (sugerido ' . ( $row['qty'] ?? 0 ) . ')' );
ops_assert( BSC_Business_Replenishment::APPROVAL === $row['approval'], 'El sugerido queda pendiente de aprobación' );
$naive = array_sum( $sales ) / count( $obs );
ops_assert( $naive < $demand['rate'], 'El promedio sobre todos los días subestima la demanda (' . round( $naive, 2 ) . ' frente a 2)' );

// 2. Long stock-out with almost no days in stock: no figure, flagged, not zero demand.
[ $obs2, $sales2 ] = ops_series( 56, static fn( $i ) => $i < 5 ? 3 : 0, static fn( $i ) => $i < 5 ? 1 : 0 );
$gone = BSC_Business_Purchasing::demand( $obs2, $sales2 );
$row2 = BSC_Business_Replenishment::annotate( BSC_Business_Purchasing::evaluate( $item( 0 ), $quote, $gone, $today ), $gone, $obs2, $sales2, 3, $quote );
ops_assert( 'stockout' === $row2['status'] && null === $gone['rate'] && ! isset( $row2['qty'] ) && 'Sin demanda observada' !== $row2['reason'], 'Agotado casi total: demanda no medible, sin cifra y sin tratarla como cero' );
ops_assert( 'Regla pide; falta evidencia' === $row2['compare'] && null === $row2['approval'], 'Sin cifra no hay sugerencia que aprobar' );

// 3. New reference: 20 days with stock give a measurable rate, but it stays in review without a figure.
[ $obs3, $sales3 ] = ops_series( 20, static fn( $i ) => 5, static fn( $i ) => 1 );
$young = BSC_Business_Purchasing::demand( $obs3, $sales3 );
$raw   = BSC_Business_Purchasing::evaluate( $item( 1 ), $quote, $young, $today );
$row3  = BSC_Business_Replenishment::annotate( $raw, $young, $obs3, $sales3, 3, $quote );
ops_assert( isset( $raw['qty'] ) && ! isset( $row3['qty'], $row3['target'], $row3['gap'] ), 'Referencia nueva: se retira la cifra calculada con menos de 28 días' );
ops_assert( 'new' === $row3['status'] && BSC_Business_Replenishment::STATUS['new'] === $row3['reason'] && null === $row3['policy'] && null === $row3['backtest'], 'Referencia nueva queda en revisión, sin simulación inventada' );
$manual = BSC_Business_Purchasing::evaluate( $item( 1 ), array( 'monthly' => 30 ) + $quote, $young, $today );
$row3m  = BSC_Business_Replenishment::annotate( $manual, $young, $obs3, $sales3, 3, $quote );
ops_assert( isset( $row3m['qty'] ) && BSC_Business_Replenishment::APPROVAL === $row3m['approval'], 'Referencia nueva con demanda manual conserva la cifra de la persona, pendiente de aprobación' );

// 4. Backtest against the current rule: 2 units/day all along, stock 10 when the 4 weeks start.
[ $obs4, $sales4 ] = ops_series( 56, static fn( $i ) => $i < 28 ? 20 : max( 1, 10 - 2 * ( $i - 28 ) ), static fn( $i ) => 2 );
$p   = array( 'lead' => 7, 'review' => 14, 'safety' => 3, 'pack' => 1, 'minimum' => 2, 'cost' => 4500000 );
$sim = BSC_Business_Replenishment::policy_backtest( $obs4, $sales4, $p, 3 );
ops_assert( 28 === $sim['days'] && 0 === $sim['estimated_days'] && 2.0 === $sim['rate'], 'Simulación sobre 28 días con ritmo ajustado antes de la ventana' );
// Model: order 40 on day 0 (position 8 ≤ 20), arrives day 7. Days 5 and 6 short; later orders keep cover.
ops_assert( 2 === $sim['model']['stockout_days'] && 4.0 === $sim['model']['lost_units'], 'Sugerido: 2 días agotados y 4 unidades perdidas (cálculo a mano)' );
ops_assert( $sim['rule']['stockout_days'] > $sim['model']['stockout_days'] && $sim['avoided'] === $sim['rule']['stockout_days'] - $sim['model']['stockout_days'] && $sim['avoided'] > 0, 'La regla actual (compra el mínimo al umbral) sufre más agotados: evitados ' . $sim['avoided'] );
ops_assert( $sim['extra_capital'] > 0 && $sim['extra_capital'] === $sim['model']['capital'] - $sim['rule']['capital'] && abs( $sim['model']['capital'] - $sim['model']['avg_stock'] * $p['cost'] ) < $p['cost'], 'Se reporta el capital medio inmovilizado que cuesta evitar esos agotados' );
$bt = BSC_Business_Replenishment::backtest( $obs4, $sales4 );
ops_assert( 0.0 === $bt['error'] && 56 === $bt['actual'], 'Error de la demanda en las semanas posteriores: 0 con ventas constantes' );

// 5. Stock-out days inside the 4 weeks are estimated with the prior rate, never as zero demand.
[ $obs5, $sales5 ] = ops_series( 56, static fn( $i ) => $i < 28 || $i > 40 ? 8 : 0, static fn( $i ) => $i < 28 ? 1 : ( $i > 40 ? 1 : 0 ) );
$sim5 = BSC_Business_Replenishment::policy_backtest( $obs5, $sales5, $p, 3 );
ops_assert( 13 === $sim5['estimated_days'] && 1.0 === $sim5['rate'], 'Días agotados de la ventana se cuentan como demanda estimada (13)' );

// 6. Capital cap and purchase minimum in the simulation.
$capped = BSC_Business_Replenishment::policy_backtest( $obs4, $sales4, array( 'pack' => 5, 'minimum' => 12 ) + $p, 3, 20 * $p['cost'] );
$units  = intdiv( $capped['model']['spent'], $p['cost'] );
ops_assert( $capped['model']['spent'] <= 20 * $p['cost'] && $capped['rule']['spent'] <= 20 * $p['cost'] && $capped['model']['capped'] > 0, 'Tope de capital respetado en la simulación (' . $units . ' unidades)' );
ops_assert( 0 === $units % 5 && $units >= 15 * $capped['model']['simulated_orders'], 'Cada compra simulada respeta el mínimo redondeado al empaque (15) y el empaque (5)' );

// 7. Capital cap and minimum in the suggested plan.
$rows = array(
	'A' => array( 'cost' => 100, 'unit_margin' => 50, 'qty' => 30, 'minimum' => 10, 'pack' => 5, 'gap' => 3 ),
	'B' => array( 'cost' => 300, 'unit_margin' => 90, 'qty' => 12, 'minimum' => 12, 'pack' => 6, 'gap' => 0 ),
	'C' => array( 'cost' => 5000, 'unit_margin' => 9000, 'qty' => 2, 'minimum' => 2, 'pack' => 1, 'gap' => 1 ),
);
$ok = true;
foreach ( array( 0, 999, 1000, 2500, 4600, 9999 ) as $budget ) {
	$plan = BSC_Business_Purchasing::allocate( $rows, $budget );
	$ok   = $ok && $plan['spent'] <= $budget && ! isset( $plan['buy']['C'] );
	foreach ( $plan['buy'] as $ref => $n ) {
		$ok = $ok && $n >= $rows[ $ref ]['minimum'] && 0 === $n % $rows[ $ref ]['pack'] && $n <= $rows[ $ref ]['qty'];
	}
}
ops_assert( $ok, 'Plan sugerido: nunca supera el tope, cada lote cumple mínimo y empaque, y excluye mínimos que no caben' );

// 8. Aggregated summary, no customer data.
$sum = BSC_Business_Replenishment::summary( array( 'r1' => $row, 'r2' => $row2, 'r3' => $row3, 'r3m' => $row3m ) );
ops_assert( 1 === $sum['censored'] && 1 === $sum['stockout'] && 2 === $sum['new'] && 2 === $sum['pending'] && 1 === $sum['policy_refs'] && $sum['rule_stockout_days'] > $sum['model_stockout_days'], 'Resumen agregado de estados y pendientes de aprobación' );

// 9. Read-only: no order creation, stock or price writes in the replenishment modules.
$writes = '/\b(wc_update_product_stock|set_stock_quantity|wc_create_order|wp_insert_post|wp_update_post|update_post_meta|update_option|add_option|wp_schedule_event|\$wpdb|->save\s*\()/';
$clean  = true;
foreach ( array( 'purchasing', 'replenishment' ) as $module ) {
	$clean = $clean && ! preg_match( $writes, (string) file_get_contents( __DIR__ . '/../plugins/bsc-business/' . $module . '.php' ) );
}
ops_assert( $clean, 'Los módulos de reposición no crean órdenes ni cambian stock, precios u opciones' );

echo ( $failed ? 'FAIL' : 'OK' ) . " {$passed} pasaron, {$failed} fallaron" . PHP_EOL;
exit( $failed ? 1 : 0 );
