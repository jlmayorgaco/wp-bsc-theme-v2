<?php
/**
 * Shared BSC order status presentation helpers.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/**
 * Return the customer and admin presentation for a WooCommerce order status.
 *
 * @param string $status      WooCommerce status slug, with or without wc-.
 * @param bool   $is_archived Whether the BSC order archive flag is set.
 * @return array{key:string,label:string,class:string}
 */
function bsc_get_order_status_display( string $status, bool $is_archived = false ): array {
	if ( $is_archived ) {
		return array(
			'key'   => 'bsc-archived',
			'label' => 'Archivado',
			'class' => 'bsc-archived',
		);
	}

	$status = preg_replace( '/^wc-/', '', $status );
	$map    = array(
		'pending'    => array( 'Pendiente de pago', 'pending' ),
		'on-hold'    => array( 'Pago por confirmar', 'on-hold' ),
		'abono-pendiente' => array( 'ABONADA PENDIENTE', 'abono-pendiente' ),
		'processing' => array( 'Recibido', 'processing' ),
		'preparing'  => array( 'Recibido', 'processing' ),
		'shipped'    => array( 'Enviado', 'shipped' ),
		'completed'  => array( 'Enviado', 'shipped' ),
		'cancelled'  => array( 'Cancelado', 'cancelled' ),
		'failed'     => array( 'Cancelado', 'cancelled' ),
		'refunded'   => array( 'Cancelado', 'cancelled' ),
	);
	$display = $map[ $status ] ?? array( 'Estado desconocido', 'unknown' );

	return array(
		'key'   => 'wc-' . $display[1],
		'label' => $display[0],
		'class' => $display[1],
	);
}

/**
 * Return accurate confirmation-page copy for the current payment state.
 *
 * @param string $status       WooCommerce status slug.
 * @param string $order_number Public order number.
 * @param bool   $void_review Whether Wompi reported a void after approval.
 * @return array{title:string,message:string}
 */
function bsc_get_order_confirmation_copy( string $status, string $order_number, bool $void_review = false ): array {
	$status       = preg_replace( '/^wc-/', '', $status );
	$order_number = esc_html( $order_number );

	if ( $void_review && ! in_array( $status, array( 'refunded', 'cancelled' ), true ) ) {
		return array(
			'title'   => 'Pago anulado por Wompi',
			'message' => 'Estamos revisando el pedido <strong>#' . $order_number . '</strong>. No repitas el pago mientras confirmamos su estado.',
		);
	}

	if ( 'abono-pendiente' === $status ) {
		return array(
			'title'   => 'Abono recibido',
			'message' => 'Tu pedido <strong>#' . $order_number . '</strong> tiene un saldo pendiente.',
		);
	}

	if ( 'pending' === $status ) {
		return array(
			'title'   => 'Pago pendiente',
			'message' => 'Tu pedido <strong>#' . $order_number . '</strong> fue creado, pero el pago aún no está confirmado.',
		);
	}

	if ( 'on-hold' === $status ) {
		return array(
			'title'   => 'Pago por confirmar',
			'message' => 'Estamos verificando el pago de tu pedido <strong>#' . $order_number . '</strong>. Te avisaremos cuando sea confirmado.',
		);
	}

	if ( 'failed' === $status ) {
		return array(
			'title'   => 'Pago no completado',
			'message' => 'El pago del pedido <strong>#' . $order_number . '</strong> no se completó. Puedes intentarlo nuevamente.',
		);
	}

	if ( 'cancelled' === $status || 'refunded' === $status ) {
		return array(
			'title'   => 'cancelled' === $status ? 'Pedido cancelado' : 'Pedido reembolsado',
			'message' => 'Tu pedido <strong>#' . $order_number . '</strong> está ' . ( 'cancelled' === $status ? 'cancelado.' : 'reembolsado.' ),
		);
	}

	if ( in_array( $status, array( 'processing', 'preparing', 'shipped', 'completed' ), true ) ) {
		return array(
			'title'   => html_entity_decode( '&#161;Gracias por tu compra! &#127881;', ENT_QUOTES, 'UTF-8' ),
			'message' => 'Tu orden <strong>#' . $order_number . '</strong> ha sido recibida correctamente.',
		);
	}

	return array(
		'title'   => 'Estado del pedido',
		'message' => 'Consulta el estado de tu pedido <strong>#' . $order_number . '</strong> en el detalle de abajo.',
	);
}

/** Order meta written by BSC Chat when the customer or an advisor confirms receipt. The only proof of delivery. */
const BSC_ORDER_DELIVERY_META = '_bsc_chat_delivery_confirmed_at';

/** Order meta set while an after-sales case is open (BSC Chat). */
const BSC_ORDER_CASE_META = '_bsc_chat_case_open';

/**
 * Whether the order travels by carrier (same rule BSC Chat uses to decide it must ask about delivery).
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function bsc_order_ships_by_carrier( WC_Order $order ): bool {
	if ( 'abono-pendiente' === $order->get_status() || '1' === (string) $order->get_meta( '_bsc_is_showroom_sale', true ) ) {
		return false;
	}
	$methods = array();
	foreach ( (array) $order->get_shipping_methods() as $line ) {
		$methods[] = strtolower( (string) $line->get_method_id() );
	}
	return array() !== array_filter( $methods, static fn( string $id ): bool => ! str_contains( $id, 'pickup' ) );
}

/**
 * Shape of the delivery state.
 *
 * @param string $state    delivered | review | in_transit | none.
 * @param bool   $delivered Whether delivery is proven.
 * @param string $evidence  confirmed | handover | legacy | empty.
 * @param bool   $review    Whether the order needs human review.
 * @return array{state:string,delivered:bool,evidence:string,review:bool}
 */
function bsc_delivery_state( string $state, bool $delivered, string $evidence, bool $review ): array {
	return array(
		'state'     => $state,
		'delivered' => $delivered,
		'evidence'  => $evidence,
		'review'    => $review,
	);
}

/**
 * Single source of truth for the delivery state a customer may be told about.
 *
 * Payment, preparation, dispatch and delivery are separate facts: a `completed` status is never proof of delivery by
 * itself once BSC Chat delivery confirmation is active (`bsc_chat_tracking_activated_at`). Orders completed before
 * that moment are historic and keep the previous wording, so nothing already sent or shown is contradicted.
 *
 * Reads through the WooCommerce order API only (HPOS safe).
 *
 * @param WC_Order $order Order.
 * @return array{state:string,delivered:bool,evidence:string,review:bool}
 *         state: delivered | review | in_transit | none. evidence: confirmed | handover | legacy | '' .
 */
function bsc_get_order_delivery_state( WC_Order $order ): array {
	$status    = $order->get_status();
	$confirmed = '' !== (string) $order->get_meta( BSC_ORDER_DELIVERY_META, true );
	$case_open = '' !== (string) $order->get_meta( BSC_ORDER_CASE_META, true );
	$fulfilled = in_array( $status, array( 'processing', 'preparing', 'shipped', 'completed' ), true );

	if ( ! $fulfilled ) {
		return bsc_delivery_state( 'none', false, '', 'cancelled' === $status || 'refunded' === $status );
	}

	if ( $case_open ) {
		return bsc_delivery_state( 'review', false, '', true );
	}

	if ( $confirmed ) {
		return bsc_delivery_state( 'delivered', true, 'confirmed', false );
	}

	if ( 'completed' === $status && ! bsc_order_ships_by_carrier( $order ) ) {
		// Pickup, showroom and workshop orders have no carrier and no delivery question: completing them is the hand-over.
		return bsc_delivery_state( 'delivered', true, 'handover', false );
	}

	if ( 'completed' === $status ) {
		$activated = function_exists( 'get_option' ) ? (int) get_option( 'bsc_chat_tracking_activated_at', 0 ) : 0;
		$date      = $order->get_date_completed();
		$completed = $date ? (int) $date->getTimestamp() : 0;
		if ( $activated <= 0 || ( $completed > 0 && $completed < $activated ) ) {
			return bsc_delivery_state( 'delivered', true, 'legacy', false );
		}
	}

	return bsc_delivery_state( 'in_transit', false, '', false );
}

/**
 * Whether the "delivered" email may be sent for this order.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function bsc_order_may_send_delivered_email( WC_Order $order ): bool {
	return bsc_get_order_delivery_state( $order )['delivered'];
}

/** Map WooCommerce status to the customer order progress bar. */
function bsc_map_order_status_to_bar( string $wc_status ): string {
	require_once get_template_directory() . '/components/orders/order-progress-bar.php';
	$map = array(
		'pending'      => BSC_Order_Progress_Bar::PENDING,
		'on-hold'      => BSC_Order_Progress_Bar::ON_HOLD,
		'abono-pendiente' => BSC_Order_Progress_Bar::ON_HOLD,
		'processing'   => BSC_Order_Progress_Bar::RECEIVED,
		'preparing'    => BSC_Order_Progress_Bar::RECEIVED,
		'shipped'      => BSC_Order_Progress_Bar::SHIPPED,
		'completed'    => BSC_Order_Progress_Bar::SHIPPED,
		'refunded'     => BSC_Order_Progress_Bar::CANCELLED,
		'cancelled'    => BSC_Order_Progress_Bar::CANCELLED,
		'failed'       => BSC_Order_Progress_Bar::CANCELLED,
		'bsc-archived' => BSC_Order_Progress_Bar::ARCHIVED,
	);
	return $map[ $wc_status ] ?? BSC_Order_Progress_Bar::CANCELLED;
}

function bsc_map_order_to_bar( WC_Order $order ): string {
	require_once get_template_directory() . '/components/orders/order-progress-bar.php';

	if ( $order->get_meta( '_bsc_archived_at', true ) ) {
		return BSC_Order_Progress_Bar::ARCHIVED;
	}

	if ( 'voided' === $order->get_meta( '_bsc_payment_review_required', true ) && $order->has_status( array( 'pending', 'processing', 'preparing' ) ) ) {
		return BSC_Order_Progress_Bar::ON_HOLD;
	}
	return bsc_map_order_status_to_bar( $order->get_status() );
}
