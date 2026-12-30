<?php
/** Provider-confirmed attempts, separate from the WooCommerce sales ledger. */
defined( 'ABSPATH' ) || exit;

function bsc_wompi_linked( object $tx ): bool {
	// A malformed non-null link field must not fall through to an order.
	return isset( $tx->payment_link_id ) && '' !== $tx->payment_link_id;
}

function bsc_wompi_inbox_key(): string {
	return 'bsc_wompi_inbox_v1_' . bsc_wompi_environment();
}

function bsc_wompi_inbox_rows(): array {
	$rows = get_option( bsc_wompi_inbox_key(), array() );
	$cutoff = time() - 30 * DAY_IN_SECONDS;
	return is_array( $rows ) ? array_filter( $rows, static fn( $r ) => ( $r['at'] ?? 0 ) >= $cutoff ) : array();
}

add_action( 'wp_scheduled_delete', static function () {
	foreach ( array( 'prod', 'test' ) as $env ) {
		$key = 'bsc_wompi_inbox_v1_' . $env;
		BSC_DB_Lock::run( $key, static function () use ( $key ) {
			wp_cache_delete( $key, 'options' );
			$rows = get_option( $key, array() );
			if ( is_array( $rows ) && $rows ) {
				$cutoff = time() - 30 * DAY_IN_SECONDS;
				update_option( $key, array_filter( $rows, static fn( $r ) => ( $r['at'] ?? 0 ) >= $cutoff ), false );
			}
		} );
	}
} );

/** Serialize writes against retries. Never store raw provider messages, card data or customer references. */
function bsc_wompi_inbox_write( string $id, array $row ): bool {
	$key = bsc_wompi_inbox_key();
	$ok = BSC_DB_Lock::run( $key, static function () use ( $key, $id, $row ) {
		wp_cache_delete( $key, 'options' );
		$rows = bsc_wompi_inbox_rows();
		$old = $rows[ $id ] ?? null;
		if ( $old ) {
			if ( $old['channel'] !== $row['channel'] || $old['order'] !== $row['order'] || $old['cents'] !== $row['cents'] ) {
				return false;
			}
			if ( ( 'PENDING' === $row['status'] && 'PENDING' !== $old['status'] )
				|| ( 'APPROVED' === $old['status'] && ! in_array( $row['status'], array( 'APPROVED', 'VOIDED' ), true ) )
				|| ( 'VOIDED' === $old['status'] && 'VOIDED' !== $row['status'] ) ) {
				return true;
			}
			if ( $old['status'] === $row['status'] && $old['review'] === $row['review'] ) {
				return true;
			}
		}
		// A void and an approval in the same second still need distinct review tokens.
		$row['at'] = max( time(), (int) ( $old['at'] ?? 0 ) + 1 );
		$row['checked'] = 0;
		unset( $rows[ $id ] );
		$rows[ $id ] = $row;
		// Never displace an unresolved cash exception because a new payment arrived.
		if ( count( $rows ) > 1500 ) {
			foreach ( $rows as $ref => $r ) {
				if ( $ref !== $id && ( ! $r['review'] || $r['checked'] ) ) {
					unset( $rows[ $ref ] );
					break;
				}
			}
			if ( count( $rows ) > 1500 ) {
				return false;
			}
		}
		return update_option( $key, $rows, false );
	} );
	return true === $ok;
}

function bsc_wompi_attempt_row( object $tx, string $channel, int $order, string $review ): array {
	$method = is_string( $tx->payment_method_type ?? null ) ? $tx->payment_method_type : '';
	$bank = is_string( $tx->payment_method->extra->bank ?? null ) ? $tx->payment_method->extra->bank : '';
	$banks = array( 'BANCOLOMBIA', 'DAVIVIENDA', 'BANCO DE BOGOTA', 'BBVA', 'BANCO DE OCCIDENTE', 'BANCO POPULAR', 'BANCO CAJA SOCIAL', 'BANCO AV VILLAS' );
	$bank = strtoupper( trim( remove_accents( $bank ) ) );
	$method = in_array( $method, array( 'CARD', 'PSE', 'NEQUI', 'BANCOLOMBIA_TRANSFER', 'BANCOLOMBIA_QR', 'DAVIPLATA', 'PCOL' ), true ) ? $method : 'Otros';
	$bank = in_array( $bank, $banks, true ) ? $bank : 'Sin dato';
	$status = $tx->status;
	$cents = (int) $tx->amount_in_cents;
	$reason = bsc_wompi_failure_category( $tx );
	return compact( 'channel', 'order', 'status', 'cents', 'method', 'bank', 'reason', 'review' );
}

/**
 * Only called with a private GET by exact ID after a signed notification, retry or staff lookup.
 * A non-order reference is never evidence that a particular Woo order has been paid.
 */
function bsc_wompi_route_external( object $tx ): ?bool {
	$link = bsc_wompi_linked( $tx );
	$ref = $tx->reference ?? null;
	if ( ! $link && ( ! is_string( $ref ) || is_numeric( $ref ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,200}$/D', $ref ) ) ) {
		return null;
	}
	if ( ( $link && ( ! is_string( $tx->payment_link_id ) || '' === trim( $tx->payment_link_id ) ) )
		|| ! bsc_wompi_valid_transaction_id( $tx->id ?? null )
		|| ! in_array( $tx->status ?? '', array( 'PENDING', 'APPROVED', 'DECLINED', 'VOIDED', 'ERROR' ), true )
		|| 'COP' !== ( $tx->currency ?? '' ) || ! is_int( $tx->amount_in_cents ?? null ) || $tx->amount_in_cents <= 0 ) {
		return false;
	}
	$channel = $link ? 'link' : 'external';
	$review = in_array( $tx->status, array( 'APPROVED', 'VOIDED' ), true ) ? $channel : '';
	return bsc_wompi_inbox_write( $tx->id, bsc_wompi_attempt_row( $tx, $channel, 0, $review ) );
}

/** Diagnostics are best-effort for Woo payments. A logging outage must not replay a completed sale. */
function bsc_wompi_observe_order( object $tx, $result ): void {
	if ( ! function_exists( 'get_option' ) || ! is_string( $tx->status ?? null ) || ! is_numeric( $tx->amount_in_cents ?? null )
		|| 'COP' !== ( $tx->currency ?? '' ) || $tx->amount_in_cents <= 0 ) {
		return;
	}
	try {
		$id = (int) $tx->reference;
		$review = '';
		if ( is_wp_error( $result ) ) {
			if ( 'APPROVED' !== $tx->status ) {
				return;
			}
			$review = 'unrecorded';
		} else {
			$order = wc_get_order( $id );
			if ( $order instanceof WC_Order && $order->get_meta( '_bsc_payment_review_required', true ) ) {
				$review = 'review';
			}
		}
		if ( ! bsc_wompi_inbox_write( $tx->id, bsc_wompi_attempt_row( $tx, 'web', $id, $review ) ) ) {
			bsc_wompi_log( 'error', 'inbox_failed', array( 'order_id' => $id ) );
		}
	} catch ( Throwable ) {
		bsc_wompi_log( 'error', 'inbox_failed' );
	}
}
