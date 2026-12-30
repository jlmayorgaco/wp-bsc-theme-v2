<?php
defined( 'ABSPATH' ) || exit;

require_once get_template_directory() . '/components/orders/class-bsc-order-view.php';

$order_id = apply_filters( 'woocommerce_thankyou_order_id', absint( get_query_var( 'order-received' ) ) );
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce thank-you page validates the order key from the URL.
$order_key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';

if ( ! $order_id ) {
	echo '<p class="bsc__message-error">No se encontr&oacute; la orden. Por favor contacta soporte.</p>';
	return;
}

$order = wc_get_order( $order_id );

if ( ! $order || $order->get_order_key() !== $order_key ) {
	echo '<p class="bsc__message-error">Orden inv&aacute;lida o no encontrada.</p>';
	return;
}

$order_view = new BSC_Order_View( $order );
$order_view->set_variant( 'thankyou' );
$order_view->set_page_classes( array( 'bsc__page--thankyou' ) );
$order_view->set_logo(
	get_template_directory_uri() . '/images/bsc_rainbow.png',
	'Bubble Skin Care'
);
$void_review       = 'voided' === $order->get_meta( '_bsc_payment_review_required', true );
$confirmation_copy = bsc_get_order_confirmation_copy( $order->get_status(), (string) $order->get_order_number(), $void_review );
$waiting_for_bank  = bsc_wompi_waiting_for_bank( $order ) || ( 'wompi' === $order->get_payment_method() && $order->needs_payment() && function_exists( 'bsc_wompi_held' ) && bsc_wompi_held( $order ) );
if ( $waiting_for_bank && function_exists( 'bsc_nequi_waiting' ) && bsc_nequi_waiting( $order ) ) {
	$confirmation_copy = bsc_nequi_pending_copy( $order );
} elseif ( $waiting_for_bank ) {
	$confirmation_copy['title']   = 'Pago en verificación';
	$confirmation_copy['message'] = 'Estamos verificando tu pago. No pagues de nuevo. Si ya ves un débito, contáctanos con el número del pedido.';
} elseif ( ! $void_review && 'wompi' === $order->get_payment_method() && $order->has_status( 'failed' ) && $order->needs_payment() ) {
	$confirmation_copy['message'] = esc_html( bsc_wompi_failure_guidance( $order ) ) . ' Revisa los movimientos de tu banco. Si no hubo cobro, puedes reintentar con este pedido o elegir otro medio de pago. Si ves un cargo, contáctanos antes de volver a pagar.';
}
$order_view->set_heading(
	$confirmation_copy['title'],
	$confirmation_copy['message']
);
$order_actions = array(
	array(
		'label' => 'Volver al inicio',
		'url'   => home_url( '/' ),
	),
	array(
		'label'     => 'Ver mis pedidos',
		'url'       => function_exists( 'wc_get_endpoint_url' )
			? wc_get_endpoint_url( 'orders', '', wc_get_page_permalink( 'myaccount' ) )
			: home_url( '/mi-cuenta/orders/' ),
		'secondary' => true,
	),
);

if ( ! $void_review && $order->needs_payment() ) {
	array_unshift(
		$order_actions,
		array(
			'payment' => true,
			'label'   => $waiting_for_bank ? 'Consultar estado del pago' : ( 'wompi' === $order->get_payment_method() && $order->has_status( 'failed' ) ? 'Reintentar con este pedido' : 'Completar pago' ),
			'url'     => $waiting_for_bank ? bsc_wompi_order_status_url( $order ) : $order->get_checkout_payment_url(),
		)
	);
}

$order_view->set_actions( $order_actions );
$order_view->render();

do_action( 'woocommerce_thankyou', $order->get_id() );
