<?php
/**
 * DEM-09: one review-request email per delivered order, behind a switch (off by default).
 *
 * On: when an order is delivered (proof from bsc_get_order_delivery_state(), never the bare `completed` status of a
 * carrier order) a single event is scheduled N days later. At send time everything is checked again: switches, status,
 * consent, recipient and products. The email links to the review form of each product; it never carries a buy button, so a
 * product that sold out since can still be reviewed. Reviews stay in moderation (inc/product/product-reviews.php).
 *
 * AUT-01 checks email follow-up permission when planning and reserves the shared contact allowance
 * immediately before sending. Neither a billing address nor a cart recovery opt-in is proof.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

const BSC_REVIEW_REQUEST_HOOK      = 'bsc_review_request_send';
const BSC_REVIEW_REQUEST_SCHEDULED = '_bsc_review_request_scheduled_at';
const BSC_REVIEW_REQUEST_SENT      = '_bsc_review_request_sent_at';

/** Whether review requests are active. Off by default; pending the owner's approval. */
function bsc_review_request_enabled(): bool {
	return (bool) get_option( 'bsc_review_request_enabled', 0 );
}

/** Days between delivery and the request (1 to 60, default 7). */
function bsc_review_request_days(): int {
	return max( 1, min( 60, (int) get_option( 'bsc_review_request_days', 7 ) ) );
}

/** Both switches: the link is useless when the store does not accept reviews. */
function bsc_review_request_active(): bool {
	return bsc_review_request_enabled() && function_exists( 'bsc_product_reviews_enabled' ) && bsc_product_reviews_enabled();
}

/**
 * Email address the customer authorised, or '' when there is no valid permission.
 *
 * @param WC_Order $order Order.
 */
function bsc_review_request_consented_email( WC_Order $order, bool $confirm = false ): string {
	$user_id = (int) $order->get_user_id();
	$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
	$email   = $user ? strtolower( sanitize_email( $user->user_email ) ) : '';
	if ( ! is_email( $email ) || 'followup' !== ( bsc_contact_gate_automations()['review']['purpose'] ?? '' ) ) {
		return '';
	}
	$identity = compact( 'user_id', 'email' );
	$origin   = $order->get_date_completed()?->getTimestamp() ?? 0;
	$decision = $confirm
		? bsc_contact_gate_confirm( $identity, 'email', 'review', $origin )
		: bsc_contact_gate_plan( $identity, 'email', 'review', $origin );
	return $decision['allowed'] && 'followup' === $decision['purpose'] ? $email : '';
}

/**
 * Review links of the order's published products, sold out or not.
 *
 * @param WC_Order $order Order.
 * @return array<int,array{id:int,name:string,url:string}>
 */
function bsc_review_request_products( WC_Order $order ): array {
	$rows = array();
	foreach ( $order->get_items( 'line_item' ) as $item ) {
		$product_id = (int) $item->get_product_id();
		if ( $product_id < 1 || isset( $rows[ $product_id ] ) || 'publish' !== get_post_status( $product_id ) ) {
			continue;
		}
		$rows[ $product_id ] = array(
			'id'   => $product_id,
			'name' => wp_strip_all_tags( get_the_title( $product_id ) ),
			'url'  => get_permalink( $product_id ) . '#bsc-reviews',
		);
	}
	return array_values( $rows );
}

/** Whether the order is delivered and still counts (never cancelled, refunded or failed). */
function bsc_review_request_order_applies( WC_Order $order ): bool {
	return $order->has_status( 'completed' )
		&& (float) $order->get_total_refunded() <= 0
		&& function_exists( 'bsc_get_order_delivery_state' )
		&& true === bsc_get_order_delivery_state( $order )['delivered'];
}

/**
 * Schedule the single request for a delivered order.
 *
 * @param int $order_id Order id.
 * @return bool Whether an event was scheduled now.
 */
function bsc_review_request_maybe_schedule( int $order_id ): bool {
	static $busy = false;
	if ( $busy || ! bsc_review_request_active() ) {
		return false;
	}
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order || ! bsc_review_request_order_applies( $order )
		|| '' !== (string) $order->get_meta( BSC_REVIEW_REQUEST_SCHEDULED, true )
		|| '' === bsc_review_request_consented_email( $order ) ) {
		return false;
	}
	$busy = true;
	try {
		$when = time() + bsc_review_request_days() * DAY_IN_SECONDS;
		if ( ! wp_schedule_single_event( $when, BSC_REVIEW_REQUEST_HOOK, array( $order_id ) ) ) {
			return false;
		}
		$order->update_meta_data( BSC_REVIEW_REQUEST_SCHEDULED, (string) $when );
		$order->save_meta_data();
	} finally {
		$busy = false;
	}
	return true;
}
add_action( 'woocommerce_order_status_completed', 'bsc_review_request_maybe_schedule', 30 );
// Delivery proof can arrive after the status change (BSC Chat confirmation), on a plain save.
add_action( 'woocommerce_update_order', 'bsc_review_request_maybe_schedule', 30 );

/**
 * Send the request, if everything still holds. At most once per order: the flag is written before sending.
 *
 * @param int $order_id Order id.
 * @return string sent | off | skipped | consent | sent_before | failed
 */
function bsc_review_request_send( int $order_id ): string {
	if ( ! bsc_review_request_active() ) {
		return 'off';
	}
	$lock = 'review-request:' . $order_id;
	if ( ! BSC_DB_Lock::acquire( $lock ) ) {
		return 'failed';
	}
	try {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! bsc_review_request_order_applies( $order ) ) {
			return 'skipped';
		}
		if ( '' !== (string) $order->get_meta( BSC_REVIEW_REQUEST_SENT, true ) ) {
			return 'sent_before';
		}
		$products = bsc_review_request_products( $order );
		if ( ! $products ) {
			return 'skipped';
		}
		$email = bsc_review_request_consented_email( $order, true );
		if ( '' === $email ) {
			return 'consent';
		}
		$order->update_meta_data( BSC_REVIEW_REQUEST_SENT, (string) time() );
		$order->save_meta_data();
	} finally {
		BSC_DB_Lock::release( $lock );
	}

	$sent = bsc_send_email_from_template(
		$email,
		sprintf( '¿Cómo te fue con tu pedido #%s? Cuéntanos', $order->get_order_number() ),
		'bsc-review-request.php',
		array(
			'order'         => $order,
			'customer_name' => bsc_email_name_from_order( $order, 'Bubble Lover' ),
			'products'      => $products,
		)
	);
	return $sent ? 'sent' : 'failed';
}
add_action( BSC_REVIEW_REQUEST_HOOK, 'bsc_review_request_send' );
