<?php
/**
 * Deterministic, no-contact evaluation of synthetic recovery candidates.
 *
 * This module deliberately accepts fixtures instead of querying WooCommerce,
 * scheduling jobs, or sending messages. It can be used to validate policy
 * before any recovery campaign is enabled.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/**
 * Evaluate candidate carts and unpaid orders without side effects.
 *
 * Each fixture must contain a synthetic `id`, customer identity (`customer_id`
 * or `email`), age in hours and the relevant state flags. Orders additionally
 * need a `status`. Results include aggregate counts and per-fixture decisions;
 * callers must pass synthetic or already anonymized fixtures.
 *
 * @param array<int,array<string,mixed>> $carts Synthetic cart fixtures.
 * @param array<int,array<string,mixed>> $orders Synthetic order fixtures.
 * @param int                            $now Unix timestamp for deterministic expiry/freshness checks.
 * @return array{mode:string,contacts_sent:int,eligible_carts:int,eligible_orders:int,excluded:array<string,int>,decisions:array<int,array<string,string>>}
 */
function bsc_recovery_simulate( array $carts, array $orders, int $now ): array {
	$excluded = array();
	$decisions = array();
	$eligible_orders = array();
	$seen_orders = array();
	$suppressed = array();
	// Check the whole batch first. A paid order or opt-out can appear after a pending order.
	foreach ( array_merge( $orders, $carts ) as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$identity = bsc_recovery_simulation_identity( $row );
		$status = is_string( $row['status'] ?? null ) ? strtolower( $row['status'] ) : '';
		if ( ! empty( $row['unsubscribed'] ) || ! empty( $row['reminded'] ) || ! empty( $row['recent_purchase'] ) || ! empty( $row['converted'] )
			|| ! empty( $row['payment_approved'] ) || ! empty( $row['uncertain'] ) || ! empty( $row['payment_review'] )
			|| ! empty( $row['transaction_id'] ) || in_array( $status, array( 'on-hold', 'completed', 'processing' ), true ) ) {
			$suppressed[ $identity ] = true;
		}
	}

	foreach ( $orders as $order ) {
		$order = is_array( $order ) ? $order : array();
		$id = bsc_recovery_simulation_id( $order );
		$reason = bsc_recovery_simulation_valid_fixture( $order, 'order' ) ? bsc_recovery_simulation_order_exclusion( $order, $now ) : 'invalid_order';
		if ( '' === $reason ) {
			$identity = bsc_recovery_simulation_identity( $order );
			if ( isset( $suppressed[ $identity ] ) ) {
				$reason = 'suppressed_identity';
			} elseif ( isset( $seen_orders[ $identity ] ) ) {
				$reason = 'duplicate_order';
			} else {
				$seen_orders[ $identity ] = true;
				$eligible_orders[] = $order;
			}
		}
		if ( '' !== $reason ) {
			$excluded[ $reason ] = ( $excluded[ $reason ] ?? 0 ) + 1;
		}
		$decisions[] = array( 'type' => 'order', 'id' => $id, 'decision' => '' === $reason ? 'eligible' : $reason );
	}

	$seen_carts = array();
	$eligible_carts = 0;
	foreach ( $carts as $cart ) {
		$cart = is_array( $cart ) ? $cart : array();
		$id = bsc_recovery_simulation_id( $cart );
		$reason = bsc_recovery_simulation_valid_fixture( $cart, 'cart' ) ? bsc_recovery_simulation_cart_exclusion( $cart, $now ) : 'invalid_candidate';
		$identity = bsc_recovery_simulation_identity( $cart );
		if ( '' === $reason && isset( $suppressed[ $identity ] ) ) {
			$reason = 'suppressed_identity';
		} elseif ( '' === $reason && isset( $seen_orders[ $identity ] ) ) {
			$reason = 'pending_order_exists';
		}
		$dedupe_key = '' !== $identity ? $identity : 'cart:' . $id;
		if ( '' === $reason && isset( $seen_carts[ $dedupe_key ] ) ) {
			$reason = 'duplicate_cart';
		}
		if ( '' === $reason ) {
			$seen_carts[ $dedupe_key ] = true;
			++$eligible_carts;
		} else {
			$excluded[ $reason ] = ( $excluded[ $reason ] ?? 0 ) + 1;
		}
		$decisions[] = array( 'type' => 'cart', 'id' => $id, 'decision' => '' === $reason ? 'eligible' : $reason );
	}

	return array(
		'mode'             => 'simulation',
		'contacts_sent'    => 0,
		'eligible_carts'   => $eligible_carts,
		'eligible_orders'  => count( $eligible_orders ),
		'excluded'         => $excluded,
		'decisions'        => $decisions,
	);
}

/** Reject incomplete or incorrectly typed fixture data before applying policy. */
function bsc_recovery_simulation_valid_fixture( $candidate, string $type ): bool {
	if ( ! is_array( $candidate ) || ! isset( $candidate['id'] ) || ! is_string( $candidate['id'] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,100}$/D', $candidate['id'] ) ) {
		return false;
	}
	$has_customer = isset( $candidate['customer_id'] ) && is_int( $candidate['customer_id'] ) && $candidate['customer_id'] > 0;
	$has_email = isset( $candidate['email'] ) && is_string( $candidate['email'] ) && false !== filter_var( $candidate['email'], FILTER_VALIDATE_EMAIL );
	if ( ! $has_customer && ! $has_email ) {
		return false;
	}
	$required = 'cart' === $type
		? array( 'consent', 'email_valid', 'valid', 'idle_hours' )
		: array( 'consent', 'email_valid', 'valid', 'needs_payment', 'status' );
	foreach ( $required as $key ) {
		if ( ! array_key_exists( $key, $candidate ) ) {
			return false;
		}
	}
	foreach ( array( 'consent', 'email_valid', 'valid', 'needs_payment', 'converted', 'recent_purchase', 'unsubscribed', 'reminded', 'payment_approved', 'uncertain', 'payment_review' ) as $key ) {
		if ( array_key_exists( $key, $candidate ) && ! is_bool( $candidate[ $key ] ) ) {
			return false;
		}
	}
	foreach ( array( 'idle_hours', 'minimum_idle_hours', 'expires_at' ) as $key ) {
		if ( array_key_exists( $key, $candidate ) && ! is_int( $candidate[ $key ] ) ) {
			return false;
		}
	}
	foreach ( array( 'status', 'fingerprint', 'transaction_id' ) as $key ) {
		if ( array_key_exists( $key, $candidate ) && ! is_string( $candidate[ $key ] ) ) {
			return false;
		}
	}
	return 'cart' === $type || in_array( strtolower( $candidate['status'] ), array( 'pending', 'processing', 'completed', 'on-hold', 'failed', 'cancelled', 'refunded' ), true );
}

/** @param array<string,mixed> $candidate */
function bsc_recovery_simulation_cart_exclusion( array $candidate, int $now ): string {
	if ( empty( $candidate['consent'] ) ) {
		return 'no_consent';
	}
	if ( ! empty( $candidate['unsubscribed'] ) ) {
		return 'unsubscribed';
	}
	if ( ! empty( $candidate['reminded'] ) ) {
		return 'frequency_limit';
	}
	if ( empty( $candidate['email_valid'] ) ) {
		return 'invalid_contact';
	}
	if ( ! empty( $candidate['converted'] ) || ! empty( $candidate['recent_purchase'] ) ) {
		return 'recent_purchase_or_converted';
	}
	if ( empty( $candidate['valid'] ) ) {
		return 'invalid_candidate';
	}
	if ( '' === bsc_recovery_simulation_identity( $candidate ) ) {
		return 'invalid_contact';
	}
	if ( (int) ( $candidate['idle_hours'] ?? 0 ) < max( 1, (int) ( $candidate['minimum_idle_hours'] ?? 4 ) ) ) {
		return 'not_inactive';
	}
	if ( isset( $candidate['expires_at'] ) && (int) $candidate['expires_at'] <= $now ) {
		return 'expired';
	}
	return '';
}

/** @param array<string,mixed> $candidate */
function bsc_recovery_simulation_order_exclusion( array $candidate, int $now ): string {
	$status = strtolower( (string) ( $candidate['status'] ?? '' ) );
	if ( 'processing' === $status || 'completed' === $status || ! empty( $candidate['payment_approved'] ) ) {
		return 'payment_approved';
	}
	if ( 'on-hold' === $status || ! empty( $candidate['uncertain'] ) || ! empty( $candidate['payment_review'] ) || ! empty( $candidate['transaction_id'] ) ) {
		return 'payment_uncertain';
	}
	if ( 'pending' !== $status || empty( $candidate['needs_payment'] ) ) {
		return 'invalid_order';
	}
	if ( empty( $candidate['consent'] ) ) {
		return 'no_consent';
	}
	if ( ! empty( $candidate['unsubscribed'] ) ) {
		return 'unsubscribed';
	}
	if ( ! empty( $candidate['reminded'] ) ) {
		return 'frequency_limit';
	}
	if ( empty( $candidate['email_valid'] ) ) {
		return 'invalid_contact';
	}
	if ( empty( $candidate['valid'] ) ) {
		return 'invalid_order';
	}
	if ( '' === bsc_recovery_simulation_identity( $candidate ) ) {
		return 'invalid_contact';
	}
	if ( isset( $candidate['expires_at'] ) && (int) $candidate['expires_at'] <= $now ) {
		return 'expired';
	}
	return '';
}

/** @param array<string,mixed> $candidate */
function bsc_recovery_simulation_identity( array $candidate ): string {
	$customer_id = is_int( $candidate['customer_id'] ?? null ) ? $candidate['customer_id'] : 0;
	if ( $customer_id > 0 ) {
		return 'customer:' . $customer_id;
	}
	$email = is_string( $candidate['email'] ?? null ) ? strtolower( trim( $candidate['email'] ) ) : '';
	return '' !== $email ? 'email:' . $email : '';
}

/** @param array<string,mixed> $candidate */
function bsc_recovery_simulation_id( array $candidate ): string {
	return is_string( $candidate['id'] ?? null ) && preg_match( '/^[A-Za-z0-9_-]{1,100}$/D', $candidate['id'] ) ? $candidate['id'] : 'synthetic';
}
