<?php
/**
 * RET-03: offline incrementality check over aggregated, anonymized JSON. No WordPress, database or network.
 *
 *   php tools/bsc-incrementality.php --example
 *   php tools/bsc-incrementality.php --plan PLAN.json      Validate a plan and print its fingerprint before launch.
 *   php tools/bsc-incrementality.php --input RESULT.json   Evaluate a finished test.
 *
 * Exit code 0 on a valid evaluation, 2 on invalid input.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/plugins/bsc-business/incrementality.php';

/** Synthetic example: many attributed sales and opens, the same margin per eligible as the holdout. */
function bsc_incrementality_example(): array {
	$plan = array(
		'id'                   => 'synthetic-reactivation',
		'registered_at'        => '2026-10-25',
		'start'                => '2026-11-01',
		'horizon_days'         => 28,
		'return_maturity_days' => 30,
		'unit'                 => 'eligible_person',
		'control_share_milli'  => 500,
		'min_eligible_per_arm' => 4000,
		'min_effect_cop'       => 1000,
		'expected_sd_cop'      => 13000,
		'safety'               => array(
			'max_unsubscribe_milli' => 20,
			'max_complaint_milli'   => 5,
		),
	);
	$arm  = static fn( int $cost, array $extra ): array => $extra + array(
		'eligible'            => 5000,
		'buyers'              => 250,
		'margin_cop'          => 250 * 60000,
		'returns_mature_cop'  => 0,
		'returns_pending_cop' => 0,
		'value_sum_squares'   => 250 * 60000 ** 2,
		'channel_cost_cop'    => $cost,
		'cash_savings'        => array(),
		'unsubscribes'        => 10,
		'complaints'          => 1,
	);
	return array(
		'plan'             => $plan,
		'plan_fingerprint' => BSC_Business_Incrementality::fingerprint( $plan ),
		'observed_until'   => '2026-12-31',
		'arms'             => array(
			'treatment' => $arm( 500000, array( 'opens' => 3900, 'clicks' => 1200, 'attributed_orders' => 240, 'attributed_sales_cop' => 36000000 ) ),
			'control'   => $arm( 0, array() ),
		),
	);
}

$args = array_slice( $argv, 1 );
$mode = $args[0] ?? '';
try {
	if ( '--example' === $mode && 1 === count( $args ) ) {
		$out = BSC_Business_Incrementality::evaluate( bsc_incrementality_example() );
	} elseif ( in_array( $mode, array( '--plan', '--input' ), true ) && 2 === count( $args ) ) {
		$raw  = is_file( $args[1] ) && is_readable( $args[1] ) ? file_get_contents( $args[1] ) : false;
		$data = is_string( $raw ) ? json_decode( $raw, true, 32 ) : null;
		if ( ! is_array( $data ) ) {
			fwrite( STDERR, "Input must be a readable JSON object.\n" );
			exit( 2 );
		}
		$out = '--plan' === $mode ? BSC_Business_Incrementality::check_plan( $data ) : BSC_Business_Incrementality::evaluate( $data );
	} else {
		fwrite( STDERR, "Usage:\n  php tools/bsc-incrementality.php --example\n  php tools/bsc-incrementality.php --plan FILE\n  php tools/bsc-incrementality.php --input FILE\n" );
		exit( 2 );
	}
} catch ( InvalidArgumentException $e ) {
	fwrite( STDERR, 'Invalid input: ' . $e->getMessage() . "\n" );
	exit( 2 );
}
echo json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION ) . PHP_EOL;
