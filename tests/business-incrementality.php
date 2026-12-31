<?php
/** RET-03: deterministic tests of incremental margin per eligible person. Synthetic aggregates; no database or network. */
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../plugins/bsc-business/incrementality.php';

$GLOBALS['inc_pass'] = 0;
function inc_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		echo 'FAIL ' . $label . PHP_EOL;
		exit( 1 );
	}
	++$GLOBALS['inc_pass'];
	echo 'PASS ' . $label . PHP_EOL;
}

function inc_throws( callable $fn ): bool {
	try {
		$fn();
	} catch ( InvalidArgumentException $e ) {
		return true;
	}
	return false;
}

function inc_plan( array $over = array() ): array {
	return $over + array(
		'id'                   => 'synthetic-test',
		'registered_at'        => '2026-10-25',
		'start'                => '2026-11-01',
		'horizon_days'         => 28,
		'return_maturity_days' => 30,
		'unit'                 => 'eligible_person',
		'control_share_milli'  => 500,
		'min_eligible_per_arm' => 4000,
		'min_effect_cop'       => 500,
		'safety'               => array(
			'max_unsubscribe_milli' => 20,
			'max_complaint_milli'   => 5,
		),
	);
}

/** Arm where every buyer leaves the same net margin; the sum of squares follows from it. */
function inc_arm( int $eligible, int $buyers, int $margin_each, array $over = array() ): array {
	return $over + array(
		'eligible'           => $eligible,
		'buyers'             => $buyers,
		'margin_cop'         => $buyers * $margin_each,
		'returns_mature_cop' => 0,
		'value_sum_squares'  => $buyers * $margin_each ** 2,
		'channel_cost_cop'   => 0,
		'unsubscribes'       => 5,
		'complaints'         => 1,
	);
}

function inc_data( array $treatment, array $control, array $plan = array(), array $over = array() ): array {
	$p = inc_plan( $plan );
	return $over + array(
		'plan'             => $p,
		'plan_fingerprint' => BSC_Business_Incrementality::fingerprint( $p ),
		'observed_until'   => '2026-12-31',
		'arms'             => array(
			'treatment' => $treatment,
			'control'   => $control,
		),
	);
}

$attributed = array(
	'opens'                => 4200,
	'clicks'               => 1500,
	'impressions'          => 90000,
	'attributed_orders'    => 245,
	'attributed_sales_cop' => 42000000,
	'gross_sales_cop'      => 47000000,
);

// 1. Many attributed sales, no increment: inconclusive and the budget holds.
$flat = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 250, 60000, $attributed + array( 'channel_cost_cop' => 500000 ) ), inc_arm( 5000, 250, 60000 ) ) );
inc_check( 'inconclusive' === $flat['decision']['result'] && array( 'interval_crosses_zero' ) === $flat['decision']['reasons'], 'Attributed sales without increment are inconclusive' );
inc_check( 'hold' === $flat['decision']['budget'] && false === $flat['decision']['automatic'], 'Attributed sales without increment do not raise the budget' );
inc_check( -100.0 === $flat['effect']['per_eligible_cop'] && $flat['effect']['low_cop'] < 0 && $flat['effect']['high_cop'] > 0, 'Increment per eligible is net of channel cost and its interval crosses zero' );
inc_check( 42000000 === $flat['ignored']['treatment']['attributed_sales_cop'] && 4200 === $flat['ignored']['treatment']['opens'], 'Ignored engagement and attribution fields are reported apart' );

// 2. Same sales, an expensive channel: negative and stop.
$costly = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 250, 60000, $attributed + array( 'channel_cost_cop' => 10000000 ) ), inc_arm( 5000, 250, 60000 ) ) );
inc_check( 'negative' === $costly['decision']['result'] && array( 'increment_below_zero' ) === $costly['decision']['reasons'] && 'stop' === $costly['decision']['budget'], 'Attributed sales with a costly channel are negative and stop' );

// 3. Opens, clicks and attributed or gross sales never change the result.
$quiet = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 250, 60000, array( 'channel_cost_cop' => 500000 ) ), inc_arm( 5000, 250, 60000 ) ) );
$loud  = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 250, 60000, array( 'opens' => 5000, 'clicks' => 5000, 'attributed_orders' => 5000, 'attributed_sales_cop' => PHP_INT_MAX, 'gross_sales_cop' => PHP_INT_MAX, 'channel_cost_cop' => 500000 ) ), inc_arm( 5000, 250, 60000 ) ) );
inc_check( $quiet['decision'] === $loud['decision'] && $quiet['effect'] === $loud['effect'] && $quiet['arms'] === $loud['arms'], 'Engagement and attribution do not move effect or decision' );

// 4. A real increment with enough sample: positive; only then a person may raise the budget.
$lift = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 400, 60000, array( 'channel_cost_cop' => 2000000 ) ), inc_arm( 5000, 250, 60000 ) ) );
inc_check( 'positive' === $lift['decision']['result'] && 'increase_allowed' === $lift['decision']['budget'] && false === $lift['decision']['automatic'], 'Increment above the minimum is positive and allows, not makes, a budget increase' );
inc_check( 1400.0 === $lift['effect']['per_eligible_cop'] && $lift['effect']['low_cop'] > 500 && 7000000.0 === $lift['effect']['total_cop'], 'Positive increment per eligible and total' );

// 5. Increment above zero but under the planned minimum stays inconclusive.
$small = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 400, 60000, array( 'channel_cost_cop' => 2000000 ) ), inc_arm( 5000, 250, 60000 ), array( 'min_effect_cop' => 1200 ) ) );
inc_check( 'inconclusive' === $small['decision']['result'] && array( 'below_min_effect' ) === $small['decision']['reasons'] && 'hold' === $small['decision']['budget'], 'Increment below the planned minimum holds the budget' );

// 6. A large point increment on a sample smaller than planned is inconclusive, even with many attributed sales.
$thin = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 300, 60, 60000, $attributed ), inc_arm( 300, 15, 60000 ) ) );
inc_check( 'inconclusive' === $thin['decision']['result'] && in_array( 'sample_size', $thin['decision']['reasons'], true ) && $thin['effect']['provisional'] && 'hold' === $thin['decision']['budget'], 'Sample below the plan is inconclusive whatever the point effect' );

// 7. Horizon and return maturity: the window must close before any decision.
$open = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 400, 60000 ), inc_arm( 5000, 250, 60000 ), array(), array( 'observed_until' => '2026-12-10' ) ) );
inc_check( 'inconclusive' === $open['decision']['result'] && array( 'returns_mature' ) === $open['decision']['reasons'] && '2026-12-28' === $open['plan']['returns_mature'], 'Open return window blocks a positive result' );
$early = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 400, 60000 ), inc_arm( 5000, 250, 60000 ), array(), array( 'observed_until' => '2026-11-20' ) ) );
inc_check( array( 'horizon_complete', 'returns_mature' ) === $early['decision']['reasons'] && '2026-11-28' === $early['plan']['horizon_end'], 'Incomplete horizon is inconclusive' );

// 8. Mature returns reduce value; pending ones are excluded and reported.
$ret = BSC_Business_Incrementality::evaluate(
	inc_data(
		// Ten buyers returned everything (mature); another 150 have a return request still open.
		inc_arm( 5000, 250, 60000, array( 'returns_mature_cop' => 600000, 'returns_pending_cop' => 9000000, 'value_sum_squares' => 240 * 60000 ** 2 ) ),
		inc_arm( 5000, 250, 60000 )
	)
);
inc_check( 14400000 === $ret['arms']['treatment']['value_cop'] && 9000000 === $ret['arms']['treatment']['returns_pending_excluded'] && -120.0 === $ret['effect']['per_eligible_cop'], 'Mature returns count and pending returns are excluded' );

// 9. Only cash effectively avoided counts as a saving.
$sav = BSC_Business_Incrementality::evaluate(
	inc_data(
		inc_arm(
			5000,
			250,
			60000,
			array(
				'channel_cost_cop' => 500000,
				'cash_savings'     => array(
					array( 'kind' => 'courier_avoided', 'cop' => 500000, 'cash_avoided' => true ),
					array( 'kind' => 'staff_hours_estimated', 'cop' => 50000000, 'cash_avoided' => false ),
				),
			)
		),
		inc_arm( 5000, 250, 60000 )
	)
);
inc_check( 500000 === $sav['arms']['treatment']['cash_savings_counted'] && 50000000 === $sav['arms']['treatment']['savings_excluded'] && 0.0 === $sav['effect']['per_eligible_cop'] && 'hold' === $sav['decision']['budget'], 'Estimated savings are excluded; avoided cash offsets cost' );

// 10. Plan must be recorded before launch and stay unchanged.
$p        = inc_plan();
$tampered = inc_data( inc_arm( 5000, 400, 60000 ), inc_arm( 5000, 250, 60000 ), array( 'min_effect_cop' => 100 ) );
$tampered['plan_fingerprint'] = BSC_Business_Incrementality::fingerprint( $p );
$changed  = BSC_Business_Incrementality::evaluate( $tampered );
inc_check( 'inconclusive' === $changed['decision']['result'] && array( 'plan_recorded' ) === $changed['decision']['reasons'], 'Plan changed after recording is inconclusive' );
$unrec = inc_data( inc_arm( 5000, 400, 60000 ), inc_arm( 5000, 250, 60000 ) );
unset( $unrec['plan_fingerprint'] );
inc_check( array( 'plan_recorded' ) === BSC_Business_Incrementality::evaluate( $unrec )['decision']['reasons'], 'Plan without a recorded fingerprint is inconclusive' );
$late = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 400, 60000 ), inc_arm( 5000, 250, 60000 ), array( 'registered_at' => '2026-11-15' ) ) );
inc_check( array( 'plan_before_launch' ) === $late['decision']['reasons'], 'Plan written after launch is inconclusive' );
$unit = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 400, 60000 ), inc_arm( 5000, 250, 60000 ), array( 'unit' => 'message' ) ) );
inc_check( array( 'person_level_control' ) === $unit['decision']['reasons'], 'Control not assigned per eligible person is inconclusive' );
inc_check( BSC_Business_Incrementality::fingerprint( $p ) === BSC_Business_Incrementality::fingerprint( array_reverse( $p, true ) ), 'Fingerprint ignores key order' );

// 11. Sample ratio mismatch against the planned split.
$srm = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5600, 450, 60000 ), inc_arm( 4400, 220, 60000 ) ) );
inc_check( 'inconclusive' === $srm['decision']['result'] && array( 'sample_ratio' ) === $srm['decision']['reasons'], 'Split far from the plan is inconclusive' );
$split = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 8000, 640, 60000 ), inc_arm( 2000, 100, 60000 ), array( 'control_share_milli' => 200, 'min_eligible_per_arm' => 2000 ) ) );
inc_check( true === $split['checks'][3]['ok'] && 'positive' === $split['decision']['result'], 'Planned unequal split passes the ratio check' );

// 12. Safety limits stop a test even when margin looks positive.
$unsafe = BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 400, 60000, array( 'unsubscribes' => 150 ) ), inc_arm( 5000, 250, 60000 ) ) );
inc_check( 'negative' === $unsafe['decision']['result'] && 'safety_breach' === $unsafe['decision']['reasons'][0] && 'stop' === $unsafe['decision']['budget'] && $unsafe['safety']['unsubscribes']['breached'], 'Safety breach stops the test' );

// 13. Shift between channels is recorded; the decision uses total margin.
$shift = BSC_Business_Incrementality::evaluate(
	inc_data(
		inc_arm( 5000, 250, 60000, array( 'margin_by_channel' => array( 'whatsapp' => 12000000, 'web' => 3000000 ) ) ),
		inc_arm( 5000, 250, 60000, array( 'margin_by_channel' => array( 'web' => 12000000, 'whatsapp' => 3000000 ) ) )
	)
);
inc_check( 'web' === $shift['displacement'][0]['channel'] && -1800.0 === $shift['displacement'][0]['difference_per_eligible'] && 1800.0 === $shift['displacement'][1]['difference_per_eligible'] && 'inconclusive' === $shift['decision']['result'], 'Channel displacement is recorded and does not count as increment' );

// 14. Plan sizing.
$size = BSC_Business_Incrementality::required_sample( 13000, 1000, 500 );
inc_check( 5306 === $size['total'] && 2653 === $size['control'] && null === BSC_Business_Incrementality::required_sample( null, 1000, 500 ), 'Required sample for 95 % confidence and 80 % power' );
$weak = BSC_Business_Incrementality::check_plan( inc_plan( array( 'expected_sd_cop' => 13000, 'min_effect_cop' => 300 ) ) );
inc_check( false === $weak['powered'] && $weak['required_sample']['control'] > 4000, 'Underpowered plan is flagged before launch' );

// 15. Invalid inputs are rejected.
inc_check( inc_throws( static fn() => BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 250, 60000, array( 'value_sum_squares' => 1 ) ), inc_arm( 5000, 250, 60000 ) ) ) ), 'Inconsistent sum of squares is rejected' );
inc_check( inc_throws( static fn() => BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 100, 250, 60000 ), inc_arm( 5000, 250, 60000 ) ) ) ), 'More buyers than eligible is rejected' );
inc_check( inc_throws( static fn() => BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 250, 60000, array( 'email' => 'x' ) ), inc_arm( 5000, 250, 60000 ) ) ) ), 'Unknown arm field is rejected' );
inc_check( inc_throws( static fn() => BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 250, 60000 ), inc_arm( 5000, 250, 60000 ), array( 'start' => '2026-02-30' ) ) ) ), 'Impossible day is rejected' );
inc_check( inc_throws( static fn() => BSC_Business_Incrementality::evaluate( inc_data( inc_arm( 5000, 250, 60000, array( 'cash_savings' => array( array( 'cop' => 10 ) ) ) ), inc_arm( 5000, 250, 60000 ) ) ) ), 'Saving without cash flag is rejected' );
$three = inc_data( inc_arm( 5000, 250, 60000 ), inc_arm( 5000, 250, 60000 ) );
$three['arms']['other'] = inc_arm( 5000, 250, 60000 );
inc_check( inc_throws( static fn() => BSC_Business_Incrementality::evaluate( $three ) ), 'Arms other than treatment and control are rejected' );

// 16. Determinism.
$a = inc_data( inc_arm( 5000, 400, 60000 ), inc_arm( 5000, 250, 60000 ) );
$b = $a;
$b['arms'] = array_reverse( $b['arms'], true );
inc_check( json_encode( BSC_Business_Incrementality::evaluate( $a ) ) === json_encode( BSC_Business_Incrementality::evaluate( $b ) ), 'Same input gives the same output regardless of order' );

// 17. CLI: example is inconclusive and holds; invalid input exits 2; output carries no contact fields.
$php  = escapeshellarg( PHP_BINARY );
$tool = escapeshellarg( __DIR__ . '/../tools/bsc-incrementality.php' );
exec( $php . ' ' . $tool . ' --example', $lines, $code );
$out = json_decode( implode( "\n", $lines ), true );
inc_check( 0 === $code && 'inconclusive' === $out['decision']['result'] && 'hold' === $out['decision']['budget'] && ! preg_match( '/email|phone|billing|name"/i', implode( "\n", $lines ) ), 'CLI example holds the budget and prints aggregates only' );
$bad = tempnam( sys_get_temp_dir(), 'inc' );
file_put_contents( $bad, '{"plan":{}}' );
exec( $php . ' ' . $tool . ' --input ' . escapeshellarg( $bad ) . ' 2>&1', $ignored, $bad_code );
$good = tempnam( sys_get_temp_dir(), 'inc' );
file_put_contents( $good, json_encode( inc_plan() ) );
exec( $php . ' ' . $tool . ' --plan ' . escapeshellarg( $good ), $plan_lines, $plan_code );
unlink( $bad );
unlink( $good );
inc_check( 2 === $bad_code && 0 === $plan_code && BSC_Business_Incrementality::fingerprint( inc_plan() ) === json_decode( implode( "\n", $plan_lines ), true )['fingerprint'], 'CLI rejects invalid input and prints the plan fingerprint' );

echo 'OK ' . $GLOBALS['inc_pass'] . ' checks' . PHP_EOL;
