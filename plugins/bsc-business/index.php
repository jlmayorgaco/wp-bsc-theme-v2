<?php
/** BSC business reports. The storefront never runs the analytical queries. */
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WooCommerce' ) ) {
	return;
}

const BSC_BUSINESS_CACHE = 'bsc_business_snapshot_v1';
const BSC_BUSINESS_PRIVATE = 'bsc_business_restricted_v2';
const BSC_BUSINESS_HOOK  = 'bsc_business_daily_v1';

function bsc_business_load(): void {
	require_once __DIR__ . '/analysis.php';
	require_once __DIR__ . '/retention.php';
	require_once __DIR__ . '/insights.php';
	require_once __DIR__ . '/store.php';
	require_once __DIR__ . '/ledger.php';
	require_once __DIR__ . '/purchasing.php';
	require_once __DIR__ . '/replenishment.php';
	require_once __DIR__ . '/economics.php';
	require_once __DIR__ . '/goal.php';
	require_once __DIR__ . '/inputs.php';
}

function bsc_business_schedule(): void {
	if ( ! wp_next_scheduled( BSC_BUSINESS_HOOK ) ) {
		$start = current_datetime()->setTime( 3, 15 );
		wp_schedule_event( $start->getTimestamp(), 'daily', BSC_BUSINESS_HOOK );
	}
}
add_action( 'init', 'bsc_business_schedule' );
add_action( 'switch_theme', static function (): void {
	wp_clear_scheduled_hook( BSC_BUSINESS_HOOK );
} );

function bsc_business_build( DateTimeImmutable $now, array &$private = array() ): array {
	bsc_business_load();
	$until = $now->setTime( 0, 0 );
	$start = $until->modify( '-' . BSC_Business_Analysis::DAYS . ' days' );
	if ( 'COP' === get_woocommerce_currency() ) {
		BSC_Business_Ledger::install();
	}
	$data = BSC_Business_Store::collect( $start, $until, true, $private );
	BSC_Business_Analysis::reconcile( $data );
	$token = wp_generate_uuid4();
	$private['snapshot'] = $token;
	$weeks = array();
	foreach ( array_chunk( $data['days'], 7, true ) as $week ) {
		$weeks[] = array( 'from' => array_key_first( $week ), 'to' => array_key_last( $week ) ) + BSC_Business_Analysis::total( $week );
	}
	$current = BSC_Business_Analysis::period( array_slice( $data['days'], -28, 28, true ) );
	$previous = BSC_Business_Analysis::period( array_slice( $data['days'], -56, 28, true ) );
	// BI-05: the buyer split (accounts, guests, refunded) must add up to the sales bridge of the same window.
	$check = array();
	foreach ( array( 'current' => $current, 'prior' => $previous ) as $side => $period ) {
		$check[ $side ] = BSC_Business_Retention::bridge_check( $data['insights']['customers']['windows'][ $side ], $period['channels'] );
		if ( ! $check[ $side ]['matches'] ) {
			throw new RuntimeException( 'business_repurchase_bridge' );
		}
	}
	$data['insights']['customers']['bridge_check'] = $check;
	return array(
		'version'       => 3,
		'snapshot'      => $token,
		'generated'     => $now->format( DATE_ATOM ),
		'timezone'      => $now->getTimezone()->getName(),
		'current'       => $current,
		'previous'      => $previous,
		'drivers'       => BSC_Business_Analysis::drivers( $current['total'], $previous['total'] ),
		'weeks'         => $weeks,
		'forecast'      => BSC_Business_Analysis::forecast( $weeks ),
		'opportunities' => BSC_Business_Analysis::opportunities( $data['products'] ),
	) + $data;
}

function bsc_business_refresh(): void {
	if ( ! BSC_DB_Lock::acquire( BSC_BUSINESS_HOOK, 0 ) ) {
		return;
	}
	try {
		$private = array();
		$report = bsc_business_build( current_datetime(), $private );
		if ( ! update_option( BSC_BUSINESS_PRIVATE, $private, false ) ) {
			throw new RuntimeException( 'restricted_write_failed' );
		}
		if ( ! update_option( BSC_BUSINESS_CACHE, $report, false ) && get_option( BSC_BUSINESS_CACHE ) !== $report ) {
			throw new RuntimeException( 'snapshot_write_failed' );
		}
		delete_option( 'bsc_business_failed_at' );
	} catch ( Throwable $error ) {
		// Keep the last successful snapshot. Exceptions may contain customer data.
		update_option( 'bsc_business_failed_at', time(), false );
	} finally {
		BSC_DB_Lock::release( BSC_BUSINESS_HOOK );
	}
}
add_action( BSC_BUSINESS_HOOK, 'bsc_business_refresh' );

if ( is_admin() ) {
	require_once __DIR__ . '/assistance.php';
	add_action( 'woocommerce_admin_order_data_after_order_details', array( BSC_Business_Assistance::class, 'render' ) );
	add_action( 'woocommerce_process_shop_order_meta', array( BSC_Business_Assistance::class, 'save' ), 55 );
	require_once __DIR__ . '/admin.php';
	require_once __DIR__ . '/finance-admin.php';
	require_once __DIR__ . '/goal-admin.php';
	if ( '1' === getenv( 'BSC_DW_ENABLED' ) ) {
		require_once __DIR__ . '/warehouse/manual.php';
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/cli.php';
	if ( '1' === getenv( 'BSC_DW_ENABLED' ) ) {
		require_once __DIR__ . '/warehouse/bootstrap.php';
		WP_CLI::add_command( 'bsc-dw', static function ( $args, $flags ) {
			\BSC\Warehouse\Command::run( $args, $flags );
		} );
	}
}
