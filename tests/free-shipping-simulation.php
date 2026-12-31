<?php
/** Pruebas offline de la simulación de umbrales de envío gratis (#97). Datos sintéticos; no carga WordPress. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/inc/free-shipping-simulation.php';

/** Entrada mínima válida: una zona y un grupo de carritos, con reemplazos opcionales. */
function bsc_fss_input( array $overrides = array() ): array {
	return array_replace(
		array(
			'currency'                 => 'COP',
			'current_threshold_cop'    => 300000,
			'candidate_thresholds_cop' => array( 100000 ),
			'minimum_margin_rate'      => 0.3,
			'zones'                    => array( 'local' => array( 'charged_shipping_cop' => 10000, 'carrier_cost_cop' => 9000 ) ),
			'carts'                    => array( array( 'zone' => 'local', 'count' => 2, 'subtotal_cop' => 100000, 'discount_cop' => 0, 'cogs_cop' => 50000 ) ),
		),
		$overrides
	);
}

/** Escenario de un umbral concreto. */
function bsc_fss_at( array $report, int $threshold ): array {
	foreach ( $report['scenarios'] ?? array() as $scenario ) {
		if ( $scenario['threshold_cop'] === $threshold ) {
			return $scenario;
		}
	}
	return array();
}

function bsc_fss_fails_closed( array $overrides ): bool {
	$report = bsc_free_shipping_simulate( bsc_fss_input( $overrides ) );
	return false === $report['ok'] && ! isset( $report['scenarios'] ) && array() !== $report['errors'] && false === $report['rates_changed'];
}

$checks = array();

// Importes por pedido calculados a mano.
$basic = bsc_free_shipping_simulate( bsc_fss_input() );
$free  = bsc_fss_at( $basic, 100000 );
$paid  = bsc_fss_at( $basic, 300000 );
$checks['a valid input simulates without changing rates and requires approval'] = true === $basic['ok'] && false === $basic['rates_changed'] && true === $basic['approval_required'] && 'simulation' === $basic['mode'];
$checks['the current threshold is always included, sorted and flagged'] = array( 100000, 300000 ) === array_column( $basic['scenarios'], 'threshold_cop' ) && true === $paid['is_current'] && false === $free['is_current'];
$checks['a free order absorbs the carrier cost and forgoes the charged rate'] = 2 === $free['free_orders'] && 18000 === $free['absorbed_shipping_cop'] && 20000 === $free['foregone_shipping_revenue_cop'] && 200000 === $free['revenue_cop'] && 82000 === $free['contribution_cop'];
$checks['a paid order adds the charged rate and still pays the carrier'] = 0 === $paid['free_orders'] && 0 === $paid['absorbed_shipping_cop'] && 220000 === $paid['revenue_cop'] && 102000 === $paid['contribution_cop'] && 51000 === $paid['contribution_per_order_cop'];
$checks['margin rate is contribution over revenue'] = 0.41 === $free['margin_rate'] && 0.4636 === $paid['margin_rate'];
$checks['orders moving to free shipping are counted against the current threshold'] = 2 === $free['newly_free_orders'] && 0 === $paid['newly_free_orders'];

// Límites: el umbral es inclusivo y se compara después del descuento.
$edge = bsc_free_shipping_simulate(
	bsc_fss_input(
		array(
			'candidate_thresholds_cop' => array( 299999, 300001 ),
			'carts'                    => array(
				array( 'zone' => 'local', 'count' => 1, 'subtotal_cop' => 300000, 'discount_cop' => 0, 'cogs_cop' => 100000 ),
				array( 'zone' => 'local', 'count' => 3, 'subtotal_cop' => 300000, 'discount_cop' => 1, 'cogs_cop' => 100000 ),
				array( 'zone' => 'local', 'count' => 5, 'subtotal_cop' => 299999, 'discount_cop' => 0, 'cogs_cop' => 100000 ),
			),
		)
	)
);
$checks['the threshold is inclusive on the subtotal after discounts'] = 1 === bsc_fss_at( $edge, 300000 )['free_orders'] && 9 === bsc_fss_at( $edge, 299999 )['free_orders'] && 0 === bsc_fss_at( $edge, 300001 )['free_orders'];
$checks['raising the threshold counts orders that stop being free'] = 1 === bsc_fss_at( $edge, 300001 )['no_longer_free_orders'] && 8 === bsc_fss_at( $edge, 299999 )['newly_free_orders'];
$zero = bsc_free_shipping_simulate( bsc_fss_input( array( 'current_threshold_cop' => 0, 'candidate_thresholds_cop' => array( 0 ) ) ) );
$checks['a zero threshold makes every order free and is not duplicated'] = 1 === count( $zero['scenarios'] ) && 2 === $zero['scenarios'][0]['free_orders'];

// Piso de margen: exacto pasa; por zona puede romper aunque el agregado pase.
$exact = array( 'carts' => array( array( 'zone' => 'local', 'count' => 1, 'subtotal_cop' => 100000, 'discount_cop' => 0, 'cogs_cop' => 61000 ) ), 'candidate_thresholds_cop' => array( 100000 ) );
$checks['a margin exactly at the floor passes'] = false === bsc_fss_at( bsc_free_shipping_simulate( bsc_fss_input( $exact ) ), 100000 )['breaks_margin_floor'];
$checks['a margin just below the floor breaks it'] = true === bsc_fss_at( bsc_free_shipping_simulate( bsc_fss_input( $exact + array( 'minimum_margin_rate' => 0.3001 ) ) ), 100000 )['breaks_margin_floor'];
$zoned = bsc_free_shipping_simulate(
	bsc_fss_input(
		array(
			'candidate_thresholds_cop' => array( 200000 ),
			'zones'                    => array(
				'local'  => array( 'charged_shipping_cop' => 10000, 'carrier_cost_cop' => 9000 ),
				'island' => array( 'charged_shipping_cop' => 38000, 'carrier_cost_cop' => 60000 ),
			),
			'carts'                    => array(
				array( 'zone' => 'local', 'count' => 50, 'subtotal_cop' => 250000, 'discount_cop' => 0, 'cogs_cop' => 100000 ),
				array( 'zone' => 'island', 'count' => 1, 'subtotal_cop' => 250000, 'discount_cop' => 0, 'cogs_cop' => 130000 ),
			),
		)
	)
);
$low = bsc_fss_at( $zoned, 200000 );
$checks['a zone under the floor breaks the threshold even if the total passes'] = $low['margin_rate'] >= 0.3 && true === $low['breaks_margin_floor'] && array( 'island' ) === $low['failing_zones'] && false === $low['by_zone']['island']['passes_margin_floor'] && 1 === $low['orders_below_floor'];
$checks['the current threshold is reported within the floor'] = array( 300000 ) === $zoned['thresholds_within_floor'];
$checks['per-zone totals add up to the scenario totals'] = $low['absorbed_shipping_cop'] === $low['by_zone']['local']['absorbed_shipping_cop'] + $low['by_zone']['island']['absorbed_shipping_cop'] && 51 === $low['by_zone']['local']['orders'] + $low['by_zone']['island']['orders'];
$no_revenue = bsc_free_shipping_simulate( bsc_fss_input( array( 'current_threshold_cop' => 0, 'candidate_thresholds_cop' => array( 0 ), 'carts' => array( array( 'zone' => 'local', 'count' => 1, 'subtotal_cop' => 1000, 'discount_cop' => 1000, 'cogs_cop' => 0 ) ) ) ) );
$checks['an order without revenue cannot pass the floor'] = null === $no_revenue['scenarios'][0]['margin_rate'] && true === $no_revenue['scenarios'][0]['breaks_margin_floor'] && 1 === $no_revenue['scenarios'][0]['orders_below_floor'];
$empty_zone = bsc_fss_at( bsc_free_shipping_simulate( bsc_fss_input( array( 'zones' => $zoned['zones'] ) ) ), 300000 );
$checks['a declared zone without carts is reported without a verdict'] = 0 === $empty_zone['by_zone']['island']['orders'] && null === $empty_zone['by_zone']['island']['passes_margin_floor'] && array() === $empty_zone['failing_zones'];

// Determinismo: el orden de filas, zonas y candidatos no cambia el resultado.
$shuffled = bsc_free_shipping_simulate(
	bsc_fss_input(
		array(
			'candidate_thresholds_cop' => array( 200000, 200000 ),
			'zones'                    => array_reverse( $zoned['zones'], true ),
			'carts'                    => array(
				array( 'zone' => 'island', 'count' => 1, 'subtotal_cop' => 250000, 'discount_cop' => 0, 'cogs_cop' => 130000 ),
				array( 'zone' => 'local', 'count' => 50, 'subtotal_cop' => 250000, 'discount_cop' => 0, 'cogs_cop' => 100000 ),
			),
		)
	)
);
$checks['order of rows, zones and repeated candidates does not change the result'] = json_encode( $zoned ) === json_encode( $shuffled );

// Entradas mal formadas fallan cerradas, sin escenarios parciales.
$cart = array( 'zone' => 'local', 'count' => 1, 'subtotal_cop' => 100000, 'discount_cop' => 0, 'cogs_cop' => 50000 );
$checks['an unknown zone fails closed'] = bsc_fss_fails_closed( array( 'carts' => array( $cart, array( 'zone' => 'mars' ) + $cart ) ) );
$checks['non-integer amounts fail closed'] = bsc_fss_fails_closed( array( 'carts' => array( array( 'subtotal_cop' => 100000.5 ) + $cart ) ) ) && bsc_fss_fails_closed( array( 'carts' => array( array( 'cogs_cop' => '50000' ) + $cart ) ) ) && bsc_fss_fails_closed( array( 'carts' => array( array( 'count' => true ) + $cart ) ) );
$checks['negative amounts and empty groups fail closed'] = bsc_fss_fails_closed( array( 'carts' => array( array( 'cogs_cop' => -1 ) + $cart ) ) ) && bsc_fss_fails_closed( array( 'carts' => array( array( 'count' => 0 ) + $cart ) ) ) && bsc_fss_fails_closed( array( 'current_threshold_cop' => -1 ) );
$checks['a discount above the subtotal fails closed'] = bsc_fss_fails_closed( array( 'carts' => array( array( 'discount_cop' => 100001 ) + $cart ) ) );
$checks['unexpected keys such as personal data fail closed'] = bsc_fss_fails_closed( array( 'carts' => array( $cart + array( 'email' => 'x@example.test' ) ) ) ) && bsc_fss_fails_closed( array( 'order_id' => 1 ) ) && bsc_fss_fails_closed( array( 'zones' => array( 'local' => array( 'charged_shipping_cop' => 1, 'carrier_cost_cop' => 1, 'city' => 'x' ) ) ) );
$checks['a missing carrier cost fails closed'] = bsc_fss_fails_closed( array( 'zones' => array( 'local' => array( 'charged_shipping_cop' => 10000 ) ) ) );
$checks['an invalid margin floor fails closed'] = bsc_fss_fails_closed( array( 'minimum_margin_rate' => 1 ) ) && bsc_fss_fails_closed( array( 'minimum_margin_rate' => -0.1 ) ) && bsc_fss_fails_closed( array( 'minimum_margin_rate' => '0.3' ) ) && bsc_fss_fails_closed( array( 'minimum_margin_rate' => NAN ) );
$checks['malformed containers fail closed'] = bsc_fss_fails_closed( array( 'carts' => array() ) ) && bsc_fss_fails_closed( array( 'carts' => array( 'a' => $cart ) ) ) && bsc_fss_fails_closed( array( 'carts' => array( 'not-an-object' ) ) )
	&& bsc_fss_fails_closed( array( 'zones' => array() ) ) && bsc_fss_fails_closed( array( 'zones' => array( 'Local Zone' => array( 'charged_shipping_cop' => 1, 'carrier_cost_cop' => 1 ) ) ) )
	&& bsc_fss_fails_closed( array( 'candidate_thresholds_cop' => array() ) ) && bsc_fss_fails_closed( array( 'candidate_thresholds_cop' => array( 1.5 ) ) ) && bsc_fss_fails_closed( array( 'currency' => 'USD' ) );
$checks['non-object input fails closed'] = false === bsc_free_shipping_simulate( 'x' )['ok'] && false === bsc_free_shipping_simulate( null )['ok'];

// El módulo no toca WordPress ni tarifas.
$source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/free-shipping-simulation.php' );
$checks['the module never reads or writes store options'] = ! preg_match( '/\b(get_option|update_option|add_option|delete_option|wc_|WC\(|add_action|add_filter)\b/', $source );

// CLI: ejemplo con la línea base del código, archivo mal formado y argumentos inválidos.
$php  = escapeshellarg( PHP_BINARY );
$tool = escapeshellarg( dirname( __DIR__ ) . '/tools/free-shipping-simulate.php' );
exec( "$php $tool --example 2>&1", $lines, $code );
$example = json_decode( implode( "\n", $lines ), true );
$checks['the example uses the code baseline threshold and rates'] = 0 === $code && is_array( $example ) && 300000 === $example['current_threshold_cop']
	&& 10000 === $example['zones']['bogota_cundinamarca']['charged_shipping_cop'] && 18000 === $example['zones']['nacional']['charged_shipping_cop'] && 38000 === $example['zones']['san_andres']['charged_shipping_cop'];
$checks['the example flags a threshold that breaks the floor and keeps rates unchanged'] = is_array( $example ) && true === bsc_fss_at( $example, 200000 )['breaks_margin_floor'] && false === bsc_fss_at( $example, 300000 )['breaks_margin_floor'] && false === $example['rates_changed'] && true === $example['approval_required'];
$bad = tempnam( sys_get_temp_dir(), 'bsc-fss-' );
file_put_contents( $bad, json_encode( bsc_fss_input( array( 'carts' => array( array( 'zone' => 'mars' ) + $cart ) ) ) ) );
$lines = array();
exec( "$php $tool --input " . escapeshellarg( $bad ) . ' 2>&1', $lines, $code );
$rejected = json_decode( implode( "\n", $lines ), true );
file_put_contents( $bad, '{not json' );
$lines = array();
exec( "$php $tool --input " . escapeshellarg( $bad ) . ' 2>&1', $lines, $broken );
unlink( $bad );
$lines = array();
exec( "$php $tool --bogus 2>&1", $lines, $usage );
$checks['the CLI rejects invalid input files and arguments'] = 1 === $code && is_array( $rejected ) && false === $rejected['ok'] && ! isset( $rejected['scenarios'] ) && 2 === $broken && 2 === $usage;

$failed = 0;
foreach ( $checks as $label => $passed ) {
	echo ( $passed ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$failed += $passed ? 0 : 1;
}
echo ( count( $checks ) - $failed ) . '/' . count( $checks ) . " comprobaciones\n";
exit( $failed > 0 ? 1 : 0 );
