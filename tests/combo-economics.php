<?php
/**
 * BSC-17: margen de un combo en el pedido, con cantidades, IVA, incentivos, envío y devoluciones.
 * Sin WordPress: php tests/combo-economics.php. Importes sintéticos, no son costos de BSC.
 */
define( 'ABSPATH', __DIR__ );
function absint( $value ): int { return abs( (int) $value ); }
require dirname( __DIR__ ) . '/inc/product/complement-preview.php';

$checks   = 0;
$failures = array();
function ce_check( bool $ok, string $label ): void {
	global $checks, $failures;
	++$checks;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) {
		$failures[] = $label;
	}
}

// Combo ficticio: limpiador 40.000 y sérum 60.000 antes de IVA (19 %), 10 % de descuento por combo.
$line = static function ( int $qty, int $unit, int $cogs, int $per_combo = 1 ): array {
	$subtotal = $qty * $unit;
	$total    = $subtotal * 0.9;
	return array( 'quantity' => $qty, 'per_combo' => $per_combo, 'subtotal_ex_tax_cop' => $subtotal, 'total_ex_tax_cop' => $total, 'tax_cop' => $total * 0.19, 'unit_cogs_cop' => $cogs );
};
$costs = array( 'incentive_cost_cop' => 3000, 'shipping_charged_ex_tax_cop' => 0, 'shipping_cost_cop' => 12000, 'return_shipping_cost_cop' => 0, 'minimum_contribution_rate' => 0.25 );
$refund = static fn( array $l, int $qty, bool $restock ): array => array_merge( $l, array(
	'refunded_qty'        => $qty,
	'refunded_ex_tax_cop' => $l['total_ex_tax_cop'] / $l['quantity'] * $qty,
	'refunded_tax_cop'    => $l['tax_cop'] / $l['quantity'] * $qty,
	'restocked_qty'       => $restock ? $qty : 0,
) );

// Dos combos.
$two = bsc_calculate_combo_order_economics( array( $line( 2, 40000, 18000 ), $line( 2, 60000, 25000 ) ), $costs );
ce_check( 200000.0 === $two['gross_item_revenue_cop'] && 20000.0 === $two['discount_cop'] && 180000.0 === $two['net_item_revenue_ex_tax_cop'], 'Dos combos: ingreso bruto, descuento y venta neta sin IVA' );
ce_check( 34200.0 === $two['tax_collected_cop'], 'El IVA se informa aparte (34.200) y no suma al ingreso' );
ce_check( 86000.0 === $two['cogs_cop'] && 79000.0 === $two['contribution_cop'], 'Contribución resta costo, incentivo y envío asumido (79.000)' );
ce_check( 0.4389 === $two['contribution_rate'] && true === $two['passes_floor'] && 39500.0 === $two['contribution_per_kept_set_cop'], 'Tasa 43,89 % y 39.500 por combo' );
ce_check( 'intact' === $two['combo_status'] && 2 === $two['sets_ordered'] && 2 === $two['sets_kept'], 'Sin devoluciones el combo queda intacto' );
ce_check( false === $two['activation_allowed'], 'El cálculo nunca habilita el combo' );

// Cambio de cantidad a un combo: el envío fijo pesa más por combo.
$one = bsc_calculate_combo_order_economics( array( $line( 1, 40000, 18000 ), $line( 1, 60000, 25000 ) ), $costs );
ce_check( 90000.0 === $one['net_item_revenue_ex_tax_cop'] && 17100.0 === $one['tax_collected_cop'] && 43000.0 === $one['cogs_cop'], 'Un combo: venta, IVA y costo se recalculan' );
ce_check( 32000.0 === $one['contribution_cop'] && 0.3556 === $one['contribution_rate'] && 1 === $one['sets_ordered'], 'Un combo: contribución 32.000 y tasa 35,56 %' );
$three = bsc_calculate_combo_order_economics( array( $line( 3, 40000, 18000 ), $line( 3, 60000, 25000 ) ), $costs );
ce_check( 126000.0 === $three['contribution_cop'] && 42000.0 === $three['contribution_per_kept_set_cop'], 'Tres combos: contribución 126.000, 42.000 por combo' );
$uneven = bsc_calculate_combo_order_economics( array( $line( 3, 40000, 18000 ), $line( 2, 60000, 25000 ) ), $costs );
ce_check( 2 === $uneven['sets_ordered'], 'Una unidad suelta de más no cuenta como combo adicional' );

// Envío cobrado al cliente compensa el costo; un incentivo mayor baja la tasa.
$paid_shipping = bsc_calculate_combo_order_economics( array( $line( 1, 40000, 18000 ), $line( 1, 60000, 25000 ) ), array_merge( $costs, array( 'shipping_charged_ex_tax_cop' => 10000 ) ) );
ce_check( 42000.0 === $paid_shipping['contribution_cop'], 'Envío cobrado de 10.000 suma a la contribución' );
$big_incentive = bsc_calculate_combo_order_economics( array( $line( 1, 40000, 18000 ), $line( 1, 60000, 25000 ) ), array_merge( $costs, array( 'incentive_cost_cop' => 15000 ) ) );
ce_check( 20000.0 === $big_incentive['contribution_cop'] && false === $big_incentive['passes_floor'], 'Incentivo de 15.000 deja el combo bajo el piso' );

// Devolución parcial de un componente con reposición.
$restocked = bsc_calculate_combo_order_economics( array( $line( 2, 40000, 18000 ), $refund( $line( 2, 60000, 25000 ), 1, true ) ), $costs );
ce_check( 'partially_returned' === $restocked['combo_status'] && 1 === $restocked['sets_kept'] && 1 === $restocked['refunded_units'], 'Devolver un sérum deja un combo completo y el estado parcial' );
ce_check( 126000.0 === $restocked['net_item_revenue_ex_tax_cop'] && 23940.0 === $restocked['tax_collected_cop'] && 61000.0 === $restocked['cogs_cop'], 'La devolución resta venta, IVA y el costo repuesto' );
ce_check( 50000.0 === $restocked['contribution_cop'] && 0.3968 === $restocked['contribution_rate'] && true === $restocked['passes_floor'], 'Con reposición la contribución queda en 50.000' );
ce_check( 1 === $restocked['lines'][1]['kept_quantity'], 'La línea informa las unidades conservadas' );

// La misma devolución de un artículo dañado conserva el costo.
$damaged = bsc_calculate_combo_order_economics( array( $line( 2, 40000, 18000 ), $refund( $line( 2, 60000, 25000 ), 1, false ) ), array_merge( $costs, array( 'return_shipping_cost_cop' => 8000 ) ) );
ce_check( 86000.0 === $damaged['cogs_cop'] && 17000.0 === $damaged['contribution_cop'] && false === $damaged['passes_floor'], 'Artículo dañado y guía de vuelta: contribución 17.000 bajo el piso' );
ce_check( 20000.0 === $damaged['shipping_cost_cop'], 'El costo de envío incluye la guía de devolución' );

// Devolver todo un componente disuelve el combo.
$dissolved = bsc_calculate_combo_order_economics( array( $line( 1, 40000, 18000 ), $refund( $line( 1, 60000, 25000 ), 1, true ) ), $costs );
ce_check( 'dissolved' === $dissolved['combo_status'] && 0 === $dissolved['sets_kept'] && null === $dissolved['contribution_per_kept_set_cop'] && false === $dissolved['passes_floor'], 'Sin un componente el combo se disuelve y no pasa el piso' );
$all = bsc_calculate_combo_order_economics( array( $refund( $line( 1, 40000, 18000 ), 1, true ), $refund( $line( 1, 60000, 25000 ), 1, true ) ), $costs );
ce_check( false === $all['available'] && 0.0 === $all['net_item_revenue_ex_tax_cop'] && -15000.0 === $all['contribution_cop'], 'Reembolso total: sin tasa y solo quedan envío e incentivo como pérdida' );

// Varias unidades por combo.
$per_two = bsc_calculate_combo_order_economics( array( $refund( $line( 4, 20000, 9000, 2 ), 1, true ), $line( 2, 60000, 25000 ) ), $costs );
ce_check( 2 === $per_two['sets_ordered'] && 1 === $per_two['sets_kept'] && 'partially_returned' === $per_two['combo_status'], 'Con 2 unidades por combo, devolver una rompe un combo' );

// Entradas incompletas o incoherentes.
$base = array( $line( 1, 40000, 18000 ), $line( 1, 60000, 25000 ) );
$bad  = array(
	'un solo componente'       => array( array( $base[0] ), $costs ),
	'sin costo de envío'       => array( $base, array_diff_key( $costs, array( 'shipping_cost_cop' => 1 ) ) ),
	'costo negativo'           => array( $base, array_merge( $costs, array( 'incentive_cost_cop' => -1 ) ) ),
	'piso mayor que 1'         => array( $base, array_merge( $costs, array( 'minimum_contribution_rate' => 1.5 ) ) ),
	'sin COGS'                 => array( array( array_diff_key( $base[0], array( 'unit_cogs_cop' => 1 ) ), $base[1] ), $costs ),
	'cantidad en texto'        => array( array( array_merge( $base[0], array( 'quantity' => '1' ) ), $base[1] ), $costs ),
	'devuelve más que compró'  => array( array( array_merge( $base[0], array( 'refunded_qty' => 2 ) ), $base[1] ), $costs ),
	'repone más que devolvió'  => array( array( array_merge( $base[0], array( 'restocked_qty' => 1 ) ), $base[1] ), $costs ),
	'total mayor que subtotal' => array( array( array_merge( $base[0], array( 'total_ex_tax_cop' => 50000 ) ), $base[1] ), $costs ),
	'reembolso mayor que venta' => array( array( array_merge( $base[0], array( 'refunded_qty' => 1, 'refunded_ex_tax_cop' => 99999 ) ), $base[1] ), $costs ),
	'menos unidades que por combo' => array( array( array_merge( $base[0], array( 'per_combo' => 2 ) ), $base[1] ), $costs ),
);
foreach ( $bad as $label => $args ) {
	$result = bsc_calculate_combo_order_economics( ...$args );
	ce_check( false === $result['available'] && false === $result['passes_floor'] && ! isset( $result['contribution_cop'] ), 'Rechaza ' . $label );
}

echo PHP_EOL . ( $checks - count( $failures ) ) . '/' . $checks . ' comprobaciones' . PHP_EOL;
exit( $failures ? 1 : 0 );
