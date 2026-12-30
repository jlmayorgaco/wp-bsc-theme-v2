<?php
/** Called by the in-memory Wompi suite only. */
if ( 'cli' !== PHP_SAPI || ! function_exists( 'reset_payment' ) ) { exit( 1 ); }
require dirname( __DIR__ ) . '/inc/payments/wompi-checks.php';
require dirname( __DIR__ ) . '/inc/payments/wompi-reminders.php';
require dirname( __DIR__ ) . '/admin/bsc-wompi-page.php';

function wp_safe_remote_get( $url, $args ) {
	if ( 'https://production.wompi.co/v1/transactions?reference=69087' !== $url || ! $args['sslverify'] || $args['redirection']
		|| 'Bearer prv_prod_fixture' !== $args['headers']['Authorization'] || $GLOBALS['api_throws'] ) {
		throw new RuntimeException( 'Unexpected lookup' );
	}
	return array( 'data' => $GLOBALS['api_transaction'], 'meta' => $GLOBALS['qa_meta'] ?? null );
}
function wp_remote_retrieve_response_code( $http ) { return $GLOBALS['qa_code'] ?? 200; }
function wp_remote_retrieve_body( $http ) { return json_encode( $http ); }

reset_payment();
$tx = $GLOBALS['api_transaction'];
$tx->payment_link_id = 'private-link-123';
$tx->customer_email = 'buyer@example.invalid';
$tx->payment_method_type = 'CARD';
$tx->payment_method = (object) array( 'extra' => (object) array( 'bank' => 'private bank data' ) );
expect_payment( 200 === process_event() && ! approval_seen() && ! $GLOBALS['payment_calls'], 'Payment link with a numeric Woo reference is isolated' );
expect_payment( ! bsc_wompi_transaction_matches_order( $tx, wc_get_order( 69087 ) ), 'Browser path cannot apply a linked payment' );
expect_payment( is_wp_error( bsc_wompi_reconcile_transaction( $tx ) ), 'Direct reconciliation also rejects a linked approval' );
for ( $i = 0; $i < 3; ++$i ) {
	expect_payment( 200 === process_event(), 'Acknowledged repeated external event' );
}
$inbox = bsc_wompi_inbox_rows();
expect_payment( 1 === count( bsc_wompi_attention( $inbox ) ) && ! str_contains( json_encode( $inbox ), 'private' ) && ! str_contains( json_encode( $inbox ), '@' ), 'Four deliveries, one exception, no private payloads' );
expect_payment( ! bsc_wompi_manage(), 'Management denied by default' );
$stamp = $inbox[ $tx->id ]['at'];
expect_payment( ! bsc_wompi_acknowledge( $tx->id, $stamp - 1 ) && bsc_wompi_acknowledge( $tx->id, $stamp ), 'Reject stale review stamp and archive current state' );
expect_payment( 200 === process_event() && ! bsc_wompi_attention( bsc_wompi_inbox_rows() ), 'Duplicate cannot reopen reviewed approval' );
$tx->status = 'VOIDED';
expect_payment( 200 === process_event() && 1 === count( bsc_wompi_attention( bsc_wompi_inbox_rows() ) ), 'Later void requires a new review' );
expect_payment( ! bsc_wompi_acknowledge( $tx->id, $stamp ), 'Even a same-second void invalidates a stale approval review form' );
reset_payment();
$tx = $GLOBALS['api_transaction'];
expect_payment( ! bsc_wompi_find_external( $tx->id ) && ! $GLOBALS['api_calls'], 'An unauthorized staff lookup cannot reach the provider' );
$GLOBALS['manager'] = true;
expect_payment( ! bsc_wompi_find_external( $tx->id ) && ! bsc_wompi_inbox_rows() && ! $GLOBALS['payment_calls'], 'A staff lookup cannot reconcile a web order' );
$tx->payment_link_id = 'qa-historical';
expect_payment( bsc_wompi_find_external( $tx->id ) && bsc_wompi_find_external( $tx->id ) && count( bsc_wompi_inbox_rows() ) === 1 && ! approval_seen(), 'Staff can verify a historical link twice without duplicating it' );
$GLOBALS['settings'][ bsc_wompi_inbox_key() ][ $tx->id ]['at'] = time() - 31 * DAY_IN_SECONDS;
expect_payment( ! bsc_wompi_inbox_rows(), 'The inbox does not display expired transactions' );
$GLOBALS['manager'] = false;
reset_payment();
$tx = $GLOBALS['api_transaction'];
$tx->reference = 'BSC_external_demo';
$GLOBALS['reject_store'] = true;
expect_payment( 503 === process_event() && ! bsc_wompi_inbox_rows(), 'Never acknowledge a failed external write' );
$GLOBALS['reject_store'] = false;
expect_payment( 200 === process_event() && 'external' === bsc_wompi_inbox_rows()[ $tx->id ]['channel'] && ! $GLOBALS['payment_calls'], 'No link marker means unassigned, never order payment' );
reset_payment();
$tx = $GLOBALS['api_transaction'];
$tx->payment_link_id = 'external';
bsc_wompi_retry_transaction( $tx->id );
expect_payment( 1 === count( bsc_wompi_inbox_rows() ) && ! approval_seen(), 'Recovery without a browser routes payment links to cash review' );
reset_payment();
$tx = $GLOBALS['api_transaction'];
$tx->amount_in_cents++;
expect_payment( 400 === process_event() && ! approval_seen() && ! empty( bsc_wompi_attention( bsc_wompi_inbox_rows() ) ), 'Amount mismatch remains blocked and visible' );

reset_payment();
$o = wc_get_order( 69087 );
expect_payment( 'ok' === bsc_wompi_issue_launch( $o ) && 'hold' === bsc_wompi_issue_launch( $o ), 'Stale simultaneous tab cannot open the same payment twice' );
expect_payment( 'busy' === bsc_wompi_issue_launch( wc_get_order( 69087 ) ), 'Fresh repeated request respects the hold' );
reset_payment( 'failed' );
$tx = $GLOBALS['api_transaction'];
$GLOBALS['api_transaction'] = array( $tx );
bsc_wompi_check_order( 69087, 'test', 600 );
expect_payment( ! bsc_wompi_inbox_rows(), 'Scheduled checks isolated by environment' );
expect_payment( 'hold' === bsc_wompi_issue_launch( wc_get_order( 69087 ) ) && bsc_wompi_attention( bsc_wompi_inbox_rows() ), 'Unrecorded approval prevents a new handoff and raises an alert' );
bsc_wompi_check_order( 69087, 'prod', 600 );
expect_payment( bsc_wompi_held( wc_get_order( 69087 ) ) && count( $GLOBALS['jobs'] ) === 1 && 1 === count( bsc_wompi_attention( bsc_wompi_inbox_rows() ) ), 'Missing payment is held, flagged and queued for private recheck' );
$GLOBALS['api_transaction'] = $tx;
bsc_wompi_retry_transaction( $tx->id, 69087 );
expect_payment( ! bsc_wompi_attention( bsc_wompi_inbox_rows() ) && 1 === $GLOBALS['payment_calls'], 'Recheck records approved payment once and clears the alert' );
reset_payment( 'failed' );
$tx = $GLOBALS['api_transaction'];
$tx->status = 'PENDING';
$GLOBALS['api_transaction'] = array( $tx );
expect_payment( 'hold' === bsc_wompi_issue_launch( wc_get_order( 69087 ) ), 'Pending attempt blocks reentry' );
expect_payment( bsc_wompi_waiting_for_bank( wc_get_order( 69087 ) ), 'A single verified pending lookup binds the status button immediately' );
$late_snapshot = bsc_wompi_snapshot( wc_get_order( 69087 ) );
$tx->status = 'DECLINED';
$GLOBALS['api_transaction'] = $tx;
expect_payment( 200 === process_event() && ! bsc_wompi_held( wc_get_order( 69087 ) ), 'The matching decline releases the hold even before the scheduled worker' );
bsc_wompi_apply_check( wc_get_order( 69087 ), $late_snapshot );
expect_payment( ! bsc_wompi_held( wc_get_order( 69087 ) ), 'A stale pending search cannot undo the final decline' );
reset_payment( 'failed' );
$GLOBALS['api_transaction'] = array();
$GLOBALS['qa_code'] = 503;
expect_payment( 'unknown' === bsc_wompi_snapshot( wc_get_order( 69087 ) )['state'], 'A non-200 empty list is unavailable' );
unset( $GLOBALS['qa_code'] );
$GLOBALS['qa_meta'] = array( 'total_results' => 12 );
expect_payment( 'unknown' === bsc_wompi_snapshot( wc_get_order( 69087 ) )['state'], 'Partial results cannot authorize another attempt' );
unset( $GLOBALS['qa_meta'] );
$GLOBALS['api_throws'] = true;
expect_payment( 'hold' === bsc_wompi_issue_launch( wc_get_order( 69087 ) ), 'Outage blocks duplicate payments' );
$GLOBALS['api_throws'] = false;
$GLOBALS['api_transaction'] = array();
expect_payment( 'hold' === bsc_wompi_issue_launch( wc_get_order( 69087 ) ), 'Missing attempt cannot certify a failed payment' );
$tx->status = 'DECLINED';
$tx->status_message = 'Tarjeta restringida';
$GLOBALS['api_transaction'] = array( $tx );
$f = wc_get_order( 69087 );
expect_payment( ! bsc_wompi_reminders_enabled() && ! bsc_wompi_reminder_candidate( $f, array( $tx ) ), 'No reminder by default or without explicit opt-in' );
$f->update_meta_data( '_bsc_wompi_reminder_optin', array( 'at' => time() - 15000, 'account' => 42, 'version' => 1 ) );
expect_payment( bsc_wompi_reminder_candidate( $f, array( $tx ) ), 'Recent permitted decline qualifies for further checks only' );
$tx->status_message = 'Rechazada por el usuario';
expect_payment( ! bsc_wompi_reminder_candidate( $f, array( $tx ) ), 'Respect a deliberate rejection' );
expect_payment( 'ok' === bsc_wompi_issue_launch( wc_get_order( 69087 ) ) && 0 === $GLOBALS['payment_calls'], 'Explicit retry reuses the failed order without capturing a payment' );
