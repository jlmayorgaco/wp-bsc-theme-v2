<?php
/** Extends the local WooCommerce suite. No outbound requests or real customer data. */
if ( 'cli' !== PHP_SAPI || ! function_exists( 'bsc_qa_order' ) || ! has_filter( 'pre_http_request', 'bsc_qa_fake_api' ) ) {
	exit( 1 );
}

$qa_posts = array();
$qa_timeout = false;
$qa_nequi_api = static function ( $pre, $args, $url ) use ( &$qa_posts, &$qa_timeout ) {
	if ( 'https://sandbox.wompi.co/v1/transactions' !== $url || 'POST' !== $args['method'] ) {
		return $pre;
	}
	$body = json_decode( $args['body'], true );
	$qa_posts[] = array(
		'method'   => $body['payment_method'] ?? null,
		'tokens'   => 'terms' === ( $body['acceptance_token'] ?? null ) && 'privacy' === ( $body['accept_personal_auth'] ?? null ),
		'amount'   => $body['amount_in_cents'] ?? null,
		'secure'   => ! empty( $args['sslverify'] ) && 0 === $args['redirection'] && str_starts_with( $args['headers']['Authorization'], 'Bearer prv_test_' ),
	);
	$tx = bsc_qa_transaction( wc_get_order( $body['reference'] ), 'PENDING', '-push' );
	return $qa_timeout ? new WP_Error( 'test_lost_response' ) : array(
		'body' => wp_json_encode( array( 'data' => $tx ) ), 'response' => array( 'code' => 201 ),
	);
};
add_filter( 'pre_http_request', $qa_nequi_api, PHP_INT_MAX, 3 );
try {
	bsc_qa_check( bsc_nequi_enabled(), 'The intercepted gateway fixture is configured for sandbox Nequi' );
	$intent = array( 'tokens' => array( 'acceptance_token' => 'terms', 'accept_personal_auth' => 'privacy' ), 'cents' => 1000000 );
	$phone = '3991111111';
	$demo = bsc_qa_order();
	$demo->set_billing_phone( '3001234821' );
	$demo->save();
	$id = $demo->get_id();
	bsc_nequi_send( $demo, array( 'cents' => 1 ) + $intent, $phone );
	bsc_qa_check( ! $qa_posts, 'A changed total cannot initiate Nequi' );
	bsc_nequi_send( $demo, $intent, $phone );
	$pending = wc_get_order( $id );
	bsc_qa_check( 'pending' === bsc_nequi_status_result( $pending )['state'], 'The checkout waits for confirmation in Nequi' );
	bsc_qa_check( 1 === count( $qa_posts ) && bsc_nequi_waiting( $pending ) && bsc_wompi_waiting_for_bank( $pending ), 'One push and a verified pending order' );
	bsc_qa_check( 1 === count( $pending->get_meta( '_bsc_nequi_push', false ) ) && $pending->get_meta( '_bsc_wompi_pending_id' ) === $pending->get_meta( '_bsc_nequi_push' )['id'], 'One HPOS marker contains the precise transaction ID for polling' );
	bsc_qa_check( $qa_posts[0]['tokens'] && $qa_posts[0]['secure'] && 1000000 === $qa_posts[0]['amount'] && array( 'type' => 'NEQUI', 'phone_number' => $phone ) === $qa_posts[0]['method'], 'Secure POST uses confirmed phone, amount and both contracts' );
	bsc_qa_check( '3001234821' === $pending->get_billing_phone() && ! str_contains( wp_json_encode( $pending->get_meta_data() ), $phone ), 'Nequi phone never replaces the shipping contact or persists in metadata' );
	bsc_nequi_send( $demo, $intent, $phone );
	bsc_qa_check( 1 === count( $qa_posts ) && 'hold' === bsc_wompi_issue_launch( $pending ), 'A stale double submission cannot open Wompi or send another push' );
	$transaction = $qa_transactions[ $pending->get_meta( '_bsc_wompi_pending_id' ) ];
	$transaction->status = 'APPROVED';
	$stock = bsc_qa_stock();
	bsc_nequi_recheck( $id, 'test' );
	bsc_nequi_recheck( $id, 'test' );
	bsc_qa_check( wc_get_order( $id )->is_paid() && $stock === bsc_qa_stock() && 1 === bsc_qa_verify_note_count( $id ), 'Private status approval is applied once' );
	$paid = wc_get_order( $id );
	bsc_qa_check( 'approved' === bsc_nequi_status_result( $paid )['state'], 'The verified transaction unlocks the receipt' );
	$paid->update_meta_data( '_bsc_nequi_push', array( 'id' => 'different-attempt' ) );
	bsc_qa_check( 'review' === bsc_nequi_status_result( $paid )['state'], 'A different transaction cannot advance this checkout' );

	$qa_timeout = true;
	$lost = bsc_qa_order();
	$id = $lost->get_id();
	bsc_nequi_send( $lost, $intent, $phone );
	bsc_qa_check( 'checking' === bsc_nequi_status_result( wc_get_order( $id ) )['state'], 'A lost response cannot claim that a push was delivered' );
	bsc_qa_check( bsc_wompi_held( wc_get_order( $id ) ) && ! bsc_wompi_waiting_for_bank( wc_get_order( $id ) ), 'Lost response blocks a second payment even before a known ID' );
	$tx = $qa_transactions[ 'local-qa-' . $id . '-push' ];
	$tx->status = 'DECLINED';
	bsc_nequi_recheck( $id, 'prod' );
	bsc_qa_check( bsc_nequi_waiting( wc_get_order( $id ) ), 'Cross-environment checks do nothing' );
	bsc_nequi_recheck( $id, 'test' );
	bsc_qa_check( 2 === count( $qa_posts ) && wc_get_order( $id )->has_status( 'failed' ) && ! bsc_nequi_waiting( wc_get_order( $id ) ), 'Private reference search resolves a lost response without repeating the POST' );
	$failed = bsc_nequi_status_result( wc_get_order( $id ) );
	bsc_qa_check( 'failed' === $failed['state'] && wc_get_order( $id )->get_checkout_payment_url() === $failed['retry'], 'Decline offers a retry on the same order only' );
} finally {
	remove_filter( 'pre_http_request', $qa_nequi_api, PHP_INT_MAX );
}
