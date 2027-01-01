<?php
/** Private reference checks and a single, server-authorized payment handoff per attempt. */
defined( 'ABSPATH' ) || exit;

/** An empty list is different from an unavailable, incomplete or ambiguous result. */
function bsc_wompi_snapshot( WC_Order $order ): array {
	$unknown = array( 'state' => 'unknown', 'attempts' => array() );
	try {
		if ( $order->get_id() < 1 || ! class_exists( 'Wompi_Portal_Pagos_Main' ) || 'COP' !== $order->get_currency() || (float) $order->get_total() <= 0 ) {
			return $unknown;
		}
		// Inspect HTTP status before trusting an empty list. Avoid logging the response body.
		$test = 'test' === bsc_wompi_environment();
		$secret = Wompi_Portal_Pagos_Main::get_setting( $test ? 'test_private_key' : 'private_key' );
		if ( ! is_string( $secret ) || ! str_starts_with( $secret, $test ? 'prv_test_' : 'prv_prod_' ) ) {
			return $unknown;
		}
		$base = $test ? 'https://sandbox.wompi.co/v1' : 'https://production.wompi.co/v1';
		$http = wp_safe_remote_get( $base . '/transactions?reference=' . (int) $order->get_id(), array(
			'headers' => array( 'Authorization' => 'Bearer ' . $secret ), 'timeout' => 7,
			'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 512 * 1024,
		) );
		if ( is_wp_error( $http ) || 200 !== wp_remote_retrieve_response_code( $http ) ) {
			return $unknown;
		}
		$response = json_decode( wp_remote_retrieve_body( $http ) );
		$rows = $response->data ?? null;
		if ( ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) >= 20 || isset( $response->error )
			|| ! empty( $response->meta->next_page ) || ! empty( $response->next_page )
			|| ! empty( $response->links->next ) || ! empty( $response->meta->has_more )
			|| (int) ( $response->meta->page ?? 1 ) !== 1
			|| (int) ( $response->meta->total_pages ?? 1 ) > 1
			|| (int) ( $response->meta->total_results ?? $response->meta->total ?? count( $rows ) ) !== count( $rows ) ) {
			return $unknown;
		}
		$attempts = array();
		$approved = $waiting = 0;
		foreach ( $rows as $tx ) {
			if ( ! is_object( $tx ) || ! bsc_wompi_valid_transaction_id( $tx->id ?? null )
				|| ! bsc_wompi_transaction_matches_order( $tx, $order, false )
				|| ! in_array( $tx->status ?? '', array( 'DECLINED', 'ERROR', 'VOIDED', 'APPROVED', 'PENDING' ), true )
				|| isset( $attempts[ $tx->id ] ) ) {
				return $unknown;
			}
			$attempts[ $tx->id ] = $tx;
			$approved += (int) ( 'APPROVED' === $tx->status );
			$waiting += (int) ( 'PENDING' === $tx->status );
		}
		$state = match ( true ) {
			$approved > 1 => 'multiple',
			$approved > 0 => 'approved',
			$waiting > 0 => 'pending',
			! $attempts => 'empty',
			default => 'failed',
		};
		return compact( 'state', 'attempts' );
	} catch ( Throwable ) {
		return $unknown;
	}
}

function bsc_wompi_held( WC_Order $order ): bool {
	if ( function_exists( 'bsc_nequi_waiting' ) && bsc_nequi_waiting( $order ) ) {
		return true;
	}
	foreach ( array( '_bsc_payment_review_required', '_bsc_wompi_approved_id', '_bsc_wompi_pending_id', '_bsc_wompi_observed_hold' ) as $field ) {
		if ( $order->get_meta( $field, true ) ) {
			return true;
		}
	}
	return ! $order->needs_payment() || $order->get_date_paid() || $order->get_transaction_id();
}

function bsc_wompi_launch_nonce( WC_Order $order ): string {
	return 'bsc_wompi_' . implode( '_', array( $order->get_id(), $order->get_order_key(), $order->get_total(), $order->get_currency(), bsc_wompi_environment() ) );
}

function bsc_wompi_issue_launch( WC_Order $order ): string {
	$id = $order->get_id();
	if ( bsc_wompi_held( $order ) ) {
		return 'hold';
	}
	$last = (int) $order->get_meta( '_bsc_wompi_launch_at', true );
	$retry = $last || $order->get_meta( '_bsc_wompi_last_check', true ) || 'failed' === $order->get_status() || ! $order->get_date_created()
		|| $order->get_date_created()->getTimestamp() < time() - 900;
	if ( $last && time() - $last < 90 ) {
		return 'busy';
	}
	if ( $retry ) {
		$snapshot = bsc_wompi_snapshot( $order );
		$state = $snapshot['state'];
		if ( ! in_array( $state, array( 'failed', 'empty' ), true ) || ( 'failed' === $order->get_status() && 'empty' === $state ) ) {
			bsc_wompi_apply_check( $order, $snapshot );
			return 'hold';
		}
	}
	// Lock only the final compare-and-write. Never hold the order lock across a provider call.
	$result = BSC_DB_Lock::run( 'payment-order:' . $id, static function () use ( $id, $last, $order ) {
		$fresh = wc_get_order( $id );
		if ( ! $fresh instanceof WC_Order || 'wompi' !== $fresh->get_payment_method() ) {
			return 'hold';
		}
		$fresh->read_meta_data( true );
		if ( bsc_wompi_held( $fresh ) || $fresh->get_status() !== $order->get_status()
			|| bsc_wompi_launch_nonce( $order ) !== bsc_wompi_launch_nonce( $fresh )
			|| $last !== (int) $fresh->get_meta( '_bsc_wompi_launch_at', true ) ) {
			return 'hold';
		}
		$now = time();
		$fresh->update_meta_data( '_bsc_wompi_launch_at', $now );
		$fresh->save_meta_data();
		$fresh->read_meta_data( true );
		return $now === (int) $fresh->get_meta( '_bsc_wompi_launch_at', true ) ? 'ok' : 'hold';
	} );
	return is_string( $result ) ? $result : 'hold';
}

/** Browser states that mean the customer could not reach Wompi. A plain close is not a failure. */
const BSC_WOMPI_OPEN_FAILURES = array( 'timeout', 'load_error', 'unavailable', 'open_error', 'check_status' );

function bsc_wompi_counts_open_failures(): bool {
	return function_exists( 'bsc_store_health_record_wompi_open' ) && bsc_store_health_component_enabled( 'master' ) && bsc_store_health_component_enabled( 'wompi_open' );
}

const BSC_WOMPI_STEPS = array( 'loading', 'timeout', 'load_error', 'unavailable', 'opening', 'open_error', 'waiting', 'closed', 'return', 'web_checkout', 'check_status' );

function bsc_wompi_control(): void {
	nocache_headers();
	$id = is_string( $_POST['order'] ?? null ) ? absint( $_POST['order'] ) : 0;
	$step = is_string( $_POST['step'] ?? null ) ? $_POST['step'] : '';
	$order = $id ? wc_get_order( $id ) : null;
	if ( ! $order instanceof WC_Order || 'wompi' !== $order->get_payment_method()
		|| ! is_string( $_POST['nonce'] ?? null ) || ! wp_verify_nonce( $_POST['nonce'], bsc_wompi_launch_nonce( $order ) )
		|| ( $order->get_customer_id() && (int) $order->get_customer_id() !== get_current_user_id() ) ) {
		wp_send_json_error( null, 403 );
	}
	if ( 'launch' === $step ) {
		bsc_rate_limit( 'wompi_launch', 12, MINUTE_IN_SECONDS );
		$result = bsc_wompi_issue_launch( $order );
		wp_send_json_success( array( 'state' => $result ) );
	}
	// Optional device signals cannot approve, decline, release a hold or create a retry.
	$consent = 'granted' === ( $_COOKIE['bsc_analytics_consent'] ?? '' );
	// WEB-04: a failure to open is also counted in aggregate, without consent, only when the owner enables it.
	$count = bsc_wompi_counts_open_failures() && in_array( $step, BSC_WOMPI_OPEN_FAILURES, true );
	if ( ! in_array( $step, BSC_WOMPI_STEPS, true ) || ( ! $consent && ! $count ) ) {
		wp_send_json_error( null, 403 );
	}
	bsc_rate_limit( 'wompi_signal', 90, MINUTE_IN_SECONDS );
	$device = wp_is_mobile() ? 'mobile' : 'desktop';
	$seq = is_string( $_POST['seq'] ?? null ) ? absint( $_POST['seq'] ) : 0;
	$page = is_string( $_POST['page'] ?? null ) ? absint( $_POST['page'] ) : 0;
	$valid = $seq > 0 && $seq <= 99 && abs( $page - time() ) <= HOUR_IN_SECONDS;
	if ( $valid && $count ) {
		bsc_store_health_record_wompi_open( $step, $device );
	}
	if ( $valid && $consent ) {
		BSC_DB_Lock::run( 'wompi-stage:' . $id, static function () use ( $order, $page, $seq, $step, $device ) {
			$order->read_meta_data( true );
			$old = $order->get_meta( '_bsc_wompi_browser_stage', true );
			if ( array( $page, $seq ) > array( $old['page'] ?? 0, $old['seq'] ?? 0 ) ) {
				$order->update_meta_data( '_bsc_wompi_browser_stage', compact( 'page', 'seq', 'step', 'device' ) );
				$order->save_meta_data();
			}
		}, 1 );
	}
	wp_send_json_success();
}
add_action( 'wp_ajax_bsc_wompi_control', 'bsc_wompi_control' );
add_action( 'wp_ajax_nopriv_bsc_wompi_control', 'bsc_wompi_control' );

/** Independent of a browser return. Audit only new web orders in the original environment. */
function bsc_wompi_plan_checks( int $id ): void {
	try {
		$order = wc_get_order( $id );
		if ( ! $order instanceof WC_Order || 'wompi' !== $order->get_payment_method() || ! bsc_analytics_is_checkout_order( $order ) ) {
			return;
		}
		$env = bsc_wompi_environment();
		foreach ( array( 600, 4 * HOUR_IN_SECONDS, DAY_IN_SECONDS ) as $delay ) {
			$args = array( $id, $env, $delay );
			if ( ! wp_next_scheduled( 'bsc_wompi_check_order', $args ) && ! wp_schedule_single_event( time() + $delay, 'bsc_wompi_check_order', $args ) ) {
				bsc_wompi_log( 'error', 'audit_schedule_failed', array( 'order_id' => $id ) );
			}
		}
	} catch ( Throwable ) {
		bsc_wompi_log( 'error', 'audit_schedule_failed', array( 'order_id' => $id ) );
	}
}
add_action( 'woocommerce_checkout_order_processed', 'bsc_wompi_plan_checks', 30 );
add_action( 'woocommerce_store_api_checkout_order_processed', static function ( $order ) {
	bsc_wompi_plan_checks( $order->get_id() );
}, 30 );

function bsc_wompi_check_order( int $id, string $env, int $delay ): void {
	if ( $env !== bsc_wompi_environment() ) {
		return;
	}
	$order = wc_get_order( $id );
	if ( ! $order instanceof WC_Order || 'wompi' !== $order->get_payment_method() || ! bsc_analytics_is_checkout_order( $order )
		|| $order->get_meta( '_bsc_is_showroom_sale', true ) || $order->get_date_paid() ) {
		return;
	}
	$snapshot = bsc_wompi_snapshot( $order );
	bsc_wompi_apply_check( $order, $snapshot, $delay );
}
add_action( 'bsc_wompi_check_order', 'bsc_wompi_check_order', 10, 3 );

/** A blocked retry should surface an approval immediately, even before the first scheduled check. */
function bsc_wompi_apply_check( WC_Order $order, array $snapshot, int $delay = 0 ): void {
	$id = $order->get_id();
	$state = $snapshot['state'];
	$hold = in_array( $state, array( 'approved', 'multiple', 'pending' ), true );
	$waiting = array_filter( $snapshot['attempts'], static fn( $tx ) => 'PENDING' === $tx->status );
	$pending = 'pending' === $state && 1 === count( $waiting ) ? reset( $waiting )->id : '';
	// A missing approval is a cash exception, never a reason to create a charge.
	$stored = BSC_DB_Lock::run( 'payment-order:' . $id, static function () use ( $id, $state, $hold, $order, $pending ) {
		$fresh = wc_get_order( $id );
		if ( ! $fresh instanceof WC_Order || $fresh->get_date_paid() || 'wompi' !== $fresh->get_payment_method()
			|| bsc_wompi_launch_nonce( $order ) !== bsc_wompi_launch_nonce( $fresh ) ) {
			return false;
		}
		$fresh->read_meta_data( true );
		// A final webhook can win the race with a reference search. Never reopen its hold.
		if ( $pending && ! bsc_wompi_held( $fresh ) ) {
			$events = (array) $fresh->get_meta( '_bsc_wompi_events', true );
			foreach ( array( 'APPROVED', 'DECLINED', 'ERROR', 'VOIDED' ) as $final ) {
				if ( in_array( hash( 'sha256', $pending . ':' . $final ), $events, true ) ) {
					return false;
				}
			}
			// Bind the status button now so a decline before the worker can release this exact attempt.
			$fresh->update_meta_data( '_bsc_wompi_pending_id', $pending );
			$fresh->update_meta_data( '_bsc_wompi_pending_at', time() );
		}
		$fresh->update_meta_data( '_bsc_wompi_last_check', $state );
		if ( $hold && ( 'pending' !== $state || ! $fresh->get_meta( '_bsc_wompi_observed_hold', true ) ) ) {
			$fresh->update_meta_data( '_bsc_wompi_observed_hold', $state );
		} elseif ( 'failed' === $state && 'pending' === $fresh->get_meta( '_bsc_wompi_observed_hold', true ) ) {
			$fresh->delete_meta_data( '_bsc_wompi_observed_hold' );
		}
		$fresh->save_meta_data();
		return true;
	} );
	if ( true !== $stored ) {
		return;
	}
	foreach ( $snapshot['attempts'] as $tx ) {
		if ( 'APPROVED' === $tx->status ) {
			bsc_wompi_observe_order( $tx, new WP_Error( 'unrecorded' ) );
			bsc_wompi_log( 'error', 'approved_not_recorded', array( 'order_id' => $id, 'transaction_id' => $tx->id ) );
		} else {
			bsc_wompi_observe_order( $tx, true );
		}
		$active = in_array( $tx->status, array( 'APPROVED', 'PENDING' ), true ) && $state === strtolower( $tx->status );
		$resolved = 'failed' === $state && $tx->id === $order->get_meta( '_bsc_wompi_pending_id', true );
		if ( ( $active || $resolved )
			&& $order->needs_payment() && ! $order->get_meta( '_bsc_payment_review_required', true ) ) {
			bsc_wompi_schedule_reconciliation( $tx->id, $id );
		}
	}
	if ( 4 * HOUR_IN_SECONDS === $delay && 'failed' === $state ) {
		bsc_wompi_remind( $order, $snapshot['attempts'] );
	}
}
