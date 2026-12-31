<?php
/**
 * RET-03: offline evaluation of incremental net margin per eligible person.
 *
 * Pure and deterministic. It reads aggregates of a treatment arm and a holdout control assigned per eligible
 * person, under a plan fixed before launch, and never touches WordPress, the database or the network.
 * Amounts are whole COP. Opens, clicks, attributed sales and gross sales are reported but never enter the decision.
 * Pending returns are excluded and only cash savings that were effectively avoided count.
 * The result never raises a budget by itself: at most it allows a human to do so within the plan limit.
 */
defined( 'ABSPATH' ) || exit;

final class BSC_Business_Incrementality {
	/** Two-sided 95 % normal quantile. */
	public const Z = 1.959963984540054;
	/** Quantile for 80 % power, used only to size a plan. */
	public const Z_POWER = 0.8416212335729143;
	/** Chi-square with one degree of freedom at p = 0.001: sample ratio mismatch. */
	public const SRM_CHI2 = 10.827566170662733;
	public const MIN_ARM = 30;
	/** Engagement and attribution fields accepted only to show that they are ignored. */
	public const IGNORED = array( 'opens', 'clicks', 'impressions', 'attributed_orders', 'attributed_sales_cop', 'gross_sales_cop' );

	private const DAY       = '/^\d{4}-\d{2}-\d{2}$/D';
	private const ID        = '/^[a-z0-9][a-z0-9-]{0,63}$/D';
	private const CHANNEL   = '/^[a-z][a-z0-9_]{0,31}$/D';
	private const ARM_KEYS  = array( 'eligible', 'buyers', 'margin_cop', 'returns_mature_cop', 'returns_pending_cop', 'value_sum_squares', 'channel_cost_cop', 'cash_savings', 'unsubscribes', 'complaints', 'margin_by_channel' );
	private const PLAN_KEYS = array( 'id', 'registered_at', 'start', 'horizon_days', 'return_maturity_days', 'unit', 'control_share_milli', 'min_eligible_per_arm', 'min_effect_cop', 'expected_sd_cop', 'safety' );

	/**
	 * Fingerprint of a plan: SHA-256 of its canonical JSON. Record it before launch; any later change shows.
	 *
	 * @param array<string,mixed> $plan Plan.
	 */
	public static function fingerprint( array $plan ): string {
		return hash( 'sha256', (string) json_encode( self::canonical( self::plan( $plan ) ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Eligible people needed for a plan to detect its minimum effect with 95 % confidence and 80 % power.
	 *
	 * @return array{total:int,control:int,treatment:int}|null Null without an expected deviation or a positive effect.
	 */
	public static function required_sample( ?int $sd_cop, int $min_effect_cop, int $control_share_milli ): ?array {
		if ( null === $sd_cop || $sd_cop <= 0 || $min_effect_cop <= 0 ) {
			return null;
		}
		$s     = $control_share_milli / 1000;
		$total = (int) ceil( ( self::Z + self::Z_POWER ) ** 2 * $sd_cop ** 2 * ( 1 / $s + 1 / ( 1 - $s ) ) / $min_effect_cop ** 2 );
		$ctrl  = (int) ceil( $s * $total );
		return array(
			'total'     => $total,
			'control'   => $ctrl,
			'treatment' => (int) ceil( ( 1 - $s ) * $total ),
		);
	}

	/**
	 * Checks a plan before launch. Returns the normalized plan, its fingerprint and the sizing check.
	 *
	 * @param array<string,mixed> $plan Plan.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException If the plan is not valid.
	 */
	public static function check_plan( array $plan ): array {
		$p        = self::plan( $plan );
		$required = self::required_sample( $p['expected_sd_cop'], $p['min_effect_cop'], $p['control_share_milli'] );
		$arm      = $required ? max( $required['control'], $required['treatment'] ) : null;
		return array(
			'plan'            => $p,
			'fingerprint'     => self::fingerprint( $p ),
			'horizon_end'     => self::shift( $p['start'], $p['horizon_days'] - 1 ),
			'returns_mature'  => self::shift( $p['start'], $p['horizon_days'] - 1 + $p['return_maturity_days'] ),
			'required_sample' => $required,
			'powered'         => null === $arm ? null : $p['min_eligible_per_arm'] >= $arm,
		);
	}

	/**
	 * Evaluates a finished test.
	 *
	 * @param array<string,mixed> $data Plan, recorded fingerprint, last observed day and the two arms.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException If the data is not valid.
	 */
	public static function evaluate( array $data ): array {
		foreach ( array_keys( $data ) as $key ) {
			if ( ! in_array( $key, array( 'plan', 'plan_fingerprint', 'observed_until', 'arms' ), true ) ) {
				throw new InvalidArgumentException( 'Unknown field.' );
			}
		}
		if ( ! isset( $data['plan'], $data['arms'] ) || ! is_array( $data['plan'] ) || ! is_array( $data['arms'] ) ) {
			throw new InvalidArgumentException( 'Plan and arms are required.' );
		}
		$planned  = self::check_plan( $data['plan'] );
		$p        = $planned['plan'];
		$recorded = $data['plan_fingerprint'] ?? null;
		$observed = self::day( $data['observed_until'] ?? null );
		if ( null !== $recorded && ( ! is_string( $recorded ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $recorded ) ) ) {
			throw new InvalidArgumentException( 'Invalid fingerprint.' );
		}
		if ( array( 'control', 'treatment' ) !== self::sorted_keys( $data['arms'] ) ) {
			throw new InvalidArgumentException( 'Arms must be treatment and control.' );
		}
		$arms = array(
			'treatment' => self::arm( $data['arms']['treatment'] ),
			'control'   => self::arm( $data['arms']['control'] ),
		);
		$t    = $arms['treatment'];
		$c    = $arms['control'];

		$checks = array();
		$add    = static function ( string $name, bool $ok, bool $blocking, array $detail = array() ) use ( &$checks ): void {
			$checks[] = array(
				'check'    => $name,
				'ok'       => $ok,
				'blocking' => $blocking,
			) + $detail;
		};
		$add( 'plan_recorded', null !== $recorded && hash_equals( $planned['fingerprint'], (string) $recorded ), true );
		$add( 'plan_before_launch', $p['registered_at'] <= $p['start'], true );
		$add( 'person_level_control', 'eligible_person' === $p['unit'], true );
		$n_total  = $t['eligible'] + $c['eligible'];
		$share    = $p['control_share_milli'] / 1000;
		$chi2     = $n_total > 0 ? ( $c['eligible'] - $share * $n_total ) ** 2 / ( $share * $n_total ) + ( $t['eligible'] - ( 1 - $share ) * $n_total ) ** 2 / ( ( 1 - $share ) * $n_total ) : 0.0;
		$add( 'sample_ratio', $chi2 <= self::SRM_CHI2, true, array( 'chi2_milli' => (int) round( $chi2 * 1000 ) ) );
		$add( 'sample_size', min( $t['eligible'], $c['eligible'] ) >= $p['min_eligible_per_arm'], true, array( 'required_per_arm' => $p['min_eligible_per_arm'] ) );
		$add( 'horizon_complete', $observed >= $planned['horizon_end'], true, array( 'horizon_end' => $planned['horizon_end'] ) );
		$add( 'returns_mature', $observed >= $planned['returns_mature'], true, array( 'returns_mature' => $planned['returns_mature'] ) );
		$add( 'plan_powered', false !== $planned['powered'], false, array( 'required_sample' => $planned['required_sample'] ) );

		$safety = array();
		foreach ( array( 'unsubscribes' => 'max_unsubscribe_milli', 'complaints' => 'max_complaint_milli' ) as $field => $limit ) {
			$rate             = self::milli( $t[ $field ], $t['eligible'] );
			$safety[ $field ] = array(
				'treatment_milli' => $rate,
				'control_milli'   => self::milli( $c[ $field ], $c['eligible'] ),
				'limit_milli'     => $p['safety'][ $limit ],
				'breached'        => null !== $rate && $rate > $p['safety'][ $limit ],
			);
		}
		$breach = array() !== array_filter( $safety, static fn( array $s ): bool => $s['breached'] );

		$vt     = $t['value'] / $t['eligible'];
		$vc     = $c['value'] / $c['eligible'];
		$diff   = $vt - $vc;
		$se     = sqrt( $t['variance'] / $t['eligible'] + $c['variance'] / $c['eligible'] );
		$low    = $diff - self::Z * $se;
		$high   = $diff + self::Z * $se;
		$effect = array(
			'per_eligible_cop' => self::cop( $diff ),
			'low_cop'          => self::cop( $low ),
			'high_cop'         => self::cop( $high ),
			'se_cop'           => self::cop( $se ),
			'confidence'       => 0.95,
			'min_effect_cop'   => $p['min_effect_cop'],
			'total_cop'        => self::cop( $diff * $t['eligible'] ),
		);

		$blocked = array_values( array_map( static fn( array $x ): string => $x['check'], array_filter( $checks, static fn( array $x ): bool => $x['blocking'] && ! $x['ok'] ) ) );
		if ( $breach ) {
			$result  = 'negative';
			$reasons = array_merge( array( 'safety_breach' ), $blocked );
		} elseif ( $blocked ) {
			$result  = 'inconclusive';
			$reasons = $blocked;
		} elseif ( $high < 0 ) {
			$result  = 'negative';
			$reasons = array( 'increment_below_zero' );
		} elseif ( $low > 0 && $low >= $p['min_effect_cop'] ) {
			$result  = 'positive';
			$reasons = array( 'increment_above_minimum' );
		} elseif ( $low > 0 ) {
			$result  = 'inconclusive';
			$reasons = array( 'below_min_effect' );
		} else {
			$result  = 'inconclusive';
			$reasons = array( 'interval_crosses_zero' );
		}
		$effect['provisional'] = array() !== $blocked;

		return array(
			'plan'         => array(
				'id'             => $p['id'],
				'fingerprint'    => $planned['fingerprint'],
				'start'          => $p['start'],
				'horizon_end'    => $planned['horizon_end'],
				'returns_mature' => $planned['returns_mature'],
				'observed_until' => $observed,
			),
			'checks'       => $checks,
			'arms'         => array(
				'treatment' => self::card( $t ),
				'control'   => self::card( $c ),
			),
			'effect'       => $effect,
			'safety'       => $safety,
			'displacement' => self::displacement( $t, $c ),
			'ignored'      => array(
				'treatment' => $t['ignored'],
				'control'   => $c['ignored'],
				'note'      => 'Opens, clicks, attributed sales and gross sales are not evidence of additional margin.',
			),
			'decision'     => array(
				'result'    => $result,
				'reasons'   => $reasons,
				'budget'    => 'positive' === $result ? 'increase_allowed' : ( 'negative' === $result ? 'stop' : 'hold' ),
				'automatic' => false,
				'note'      => 'Only a positive result allows a person to raise the budget, within the plan limit.',
			),
		);
	}

	/**
	 * Normalizes and validates a plan.
	 *
	 * @param array<string,mixed> $plan Plan.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException If the plan is not valid.
	 */
	private static function plan( array $plan ): array {
		foreach ( array_keys( $plan ) as $key ) {
			if ( ! in_array( $key, self::PLAN_KEYS, true ) ) {
				throw new InvalidArgumentException( 'Unknown plan field.' );
			}
		}
		if ( ! is_string( $plan['id'] ?? null ) || 1 !== preg_match( self::ID, $plan['id'] ) ) {
			throw new InvalidArgumentException( 'Invalid plan id.' );
		}
		if ( ! is_string( $plan['unit'] ?? null ) || '' === $plan['unit'] ) {
			throw new InvalidArgumentException( 'Invalid unit.' );
		}
		$safety = $plan['safety'] ?? null;
		if ( ! is_array( $safety ) || array( 'max_complaint_milli', 'max_unsubscribe_milli' ) !== self::sorted_keys( $safety ) ) {
			throw new InvalidArgumentException( 'Safety limits are required.' );
		}
		$sd = $plan['expected_sd_cop'] ?? null;
		return array(
			'id'                   => $plan['id'],
			'registered_at'        => self::day( $plan['registered_at'] ?? null ),
			'start'                => self::day( $plan['start'] ?? null ),
			'horizon_days'         => self::int( $plan['horizon_days'] ?? null, 7, 365 ),
			'return_maturity_days' => self::int( $plan['return_maturity_days'] ?? null, 0, 120 ),
			'unit'                 => $plan['unit'],
			'control_share_milli'  => self::int( $plan['control_share_milli'] ?? null, 50, 500 ),
			'min_eligible_per_arm' => self::int( $plan['min_eligible_per_arm'] ?? null, self::MIN_ARM, 10000000 ),
			'min_effect_cop'       => self::int( $plan['min_effect_cop'] ?? null, 0, 10000000 ),
			'expected_sd_cop'      => null === $sd ? null : self::int( $sd, 1, 100000000 ),
			'safety'               => array(
				'max_unsubscribe_milli' => self::int( $safety['max_unsubscribe_milli'], 0, 1000 ),
				'max_complaint_milli'   => self::int( $safety['max_complaint_milli'], 0, 1000 ),
			),
		);
	}

	/**
	 * Validates one arm and derives its counted value and per-eligible variance.
	 *
	 * @param mixed $arm Arm aggregates.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException If the arm is not valid.
	 */
	private static function arm( $arm ): array {
		if ( ! is_array( $arm ) ) {
			throw new InvalidArgumentException( 'Invalid arm.' );
		}
		$ignored = array();
		foreach ( $arm as $key => $value ) {
			if ( in_array( $key, self::IGNORED, true ) ) {
				$ignored[ $key ] = self::int( $value, 0, PHP_INT_MAX );
			} elseif ( ! in_array( $key, self::ARM_KEYS, true ) ) {
				throw new InvalidArgumentException( 'Unknown arm field.' );
			}
		}
		ksort( $ignored );
		$n       = self::int( $arm['eligible'] ?? null, 2, 100000000 );
		$buyers  = self::int( $arm['buyers'] ?? null, 0, $n );
		$margin  = self::int( $arm['margin_cop'] ?? null, PHP_INT_MIN, PHP_INT_MAX );
		$mature  = self::int( $arm['returns_mature_cop'] ?? 0, 0, PHP_INT_MAX );
		$pending = self::int( $arm['returns_pending_cop'] ?? 0, 0, PHP_INT_MAX );
		$cost    = self::int( $arm['channel_cost_cop'] ?? 0, 0, PHP_INT_MAX );
		$ss      = $arm['value_sum_squares'] ?? null;
		if ( ( ! is_int( $ss ) && ! is_float( $ss ) ) || ! is_finite( (float) $ss ) || $ss < 0 ) {
			throw new InvalidArgumentException( 'Invalid sum of squares.' );
		}
		$net  = $margin - $mature;
		$mean = $net / $n;
		$dev  = (float) $ss - $n * $mean ** 2;
		if ( $dev < -( 1e-9 * (float) $ss + 1 ) ) {
			throw new InvalidArgumentException( 'Sum of squares is smaller than the mean allows.' );
		}
		$counted  = 0;
		$excluded = 0;
		$savings  = $arm['cash_savings'] ?? array();
		if ( ! is_array( $savings ) || ! array_is_list( $savings ) ) {
			throw new InvalidArgumentException( 'Invalid savings.' );
		}
		foreach ( $savings as $item ) {
			if ( ! is_array( $item ) || ! is_bool( $item['cash_avoided'] ?? null ) || array() !== array_diff( array_keys( $item ), array( 'cop', 'cash_avoided', 'kind' ) ) ) {
				throw new InvalidArgumentException( 'Invalid saving.' );
			}
			$cop = self::int( $item['cop'] ?? null, 0, PHP_INT_MAX );
			if ( $item['cash_avoided'] ) {
				$counted += $cop;
			} else {
				$excluded += $cop;
			}
		}
		$channels = $arm['margin_by_channel'] ?? array();
		if ( ! is_array( $channels ) ) {
			throw new InvalidArgumentException( 'Invalid channels.' );
		}
		foreach ( $channels as $channel => $value ) {
			if ( ! is_string( $channel ) || 1 !== preg_match( self::CHANNEL, $channel ) ) {
				throw new InvalidArgumentException( 'Invalid channel.' );
			}
			$channels[ $channel ] = self::int( $value, PHP_INT_MIN, PHP_INT_MAX );
		}
		ksort( $channels );
		return array(
			'eligible'         => $n,
			'buyers'           => $buyers,
			'margin'           => $margin,
			'returns_mature'   => $mature,
			'returns_pending'  => $pending,
			'channel_cost'     => $cost,
			'savings_counted'  => $counted,
			'savings_excluded' => $excluded,
			'value'            => $net - $cost + $counted,
			'variance'         => max( 0.0, $dev ) / ( $n - 1 ),
			'unsubscribes'     => self::int( $arm['unsubscribes'] ?? 0, 0, $n ),
			'complaints'       => self::int( $arm['complaints'] ?? 0, 0, $n ),
			'channels'         => $channels,
			'ignored'          => $ignored,
		);
	}

	/**
	 * Public card of an arm.
	 *
	 * @param array<string,mixed> $a Arm.
	 * @return array<string,mixed>
	 */
	private static function card( array $a ): array {
		$n = $a['eligible'];
		return array(
			'eligible'                 => $n,
			'buyers'                   => $a['buyers'],
			'buyer_milli'              => self::milli( $a['buyers'], $n ),
			'margin_cop'               => $a['margin'],
			'returns_mature_cop'       => $a['returns_mature'],
			'returns_pending_excluded' => $a['returns_pending'],
			'channel_cost_cop'         => $a['channel_cost'],
			'cash_savings_counted'     => $a['savings_counted'],
			'savings_excluded'         => $a['savings_excluded'],
			'value_cop'                => $a['value'],
			'value_per_eligible_cop'   => self::cop( $a['value'] / $n ),
		);
	}

	/**
	 * Margin per eligible by channel. Shows shifts between channels; the decision uses the total only.
	 *
	 * @param array<string,mixed> $t Treatment.
	 * @param array<string,mixed> $c Control.
	 * @return list<array<string,mixed>>
	 */
	private static function displacement( array $t, array $c ): array {
		$names = array_unique( array_merge( array_keys( $t['channels'] ), array_keys( $c['channels'] ) ) );
		sort( $names, SORT_STRING );
		$out = array();
		foreach ( $names as $name ) {
			$a     = ( $t['channels'][ $name ] ?? 0 ) / $t['eligible'];
			$b     = ( $c['channels'][ $name ] ?? 0 ) / $c['eligible'];
			$out[] = array(
				'channel'                  => $name,
				'treatment_per_eligible'   => self::cop( $a ),
				'control_per_eligible'     => self::cop( $b ),
				'difference_per_eligible'  => self::cop( $a - $b ),
			);
		}
		return $out;
	}

	/**
	 * Recursively sorts keys of associative arrays.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function canonical( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		return array_map( array( self::class, 'canonical' ), $value );
	}

	/**
	 * Sorted keys of an array.
	 *
	 * @param array<mixed> $a Array.
	 * @return list<int|string>
	 */
	private static function sorted_keys( array $a ): array {
		$keys = array_keys( $a );
		sort( $keys, SORT_STRING );
		return $keys;
	}

	/**
	 * Valid calendar day.
	 *
	 * @param mixed $value Value.
	 * @throws InvalidArgumentException If it is not a day.
	 */
	private static function day( $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( self::DAY, $value ) ) {
			throw new InvalidArgumentException( 'Invalid day.' );
		}
		$d = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) );
		if ( false === $d || $d->format( 'Y-m-d' ) !== $value ) {
			throw new InvalidArgumentException( 'Invalid day.' );
		}
		return $value;
	}

	/** Day plus whole days. */
	private static function shift( string $day, int $days ): string {
		return ( new DateTimeImmutable( $day, new DateTimeZone( 'UTC' ) ) )->modify( '+' . $days . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * Integer within bounds.
	 *
	 * @param mixed $value Value.
	 * @throws InvalidArgumentException If it is not an integer within bounds.
	 */
	private static function int( $value, int $min, int $max ): int {
		if ( ! is_int( $value ) || $value < $min || $value > $max ) {
			throw new InvalidArgumentException( 'Invalid integer.' );
		}
		return $value;
	}

	/** Rate in thousandths, null without a denominator. */
	private static function milli( int $part, int $whole ): ?int {
		return $whole > 0 ? (int) round( 1000 * $part / $whole ) : null;
	}

	/** COP rounded to cents. */
	private static function cop( float $value ): float {
		return round( $value, 2 ) + 0.0;
	}
}
