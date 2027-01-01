<?php
/** Manual orders only. No warehouse connection from an order save. */
defined( 'ABSPATH' ) || exit;

function bsc_dw_manual_fields(): array {
	return [
		'origin' => [ 'Origen declarado', [
			'whatsapp' => 'WhatsApp', 'instagram' => 'Instagram', 'talleres' => 'Talleres',
			'showroom' => 'Presencial', 'web' => 'Web', 'otro' => 'Otro',
		] ],
		'closure' => [ 'Canal de cierre', [ 'chat' => 'Conversación', 'showroom' => 'Presencial', 'web' => 'Web', 'manual' => 'Manual' ] ],
		'assisted' => [ 'Asistencia comercial', [ 'yes' => 'Sí', 'no' => 'No' ] ],
		// Projector reads it only when WooCommerce has no gateway (empty or "Other").
		'method' => [ 'Medio de pago sin pasarela', [ 'efectivo' => 'Efectivo', 'transferencia' => 'Transferencia', 'tarjeta' => 'Tarjeta' ] ],
	];
}

function bsc_dw_manual_allowed( WC_Order $order ): bool {
	return current_user_can( 'edit_shop_order', $order->get_id() )
		&& !$order->get_meta( '_bsc_is_showroom_sale' )
		&& in_array( $order->get_created_via(), [ 'admin', '' ], true );
}

add_action( 'woocommerce_admin_order_data_after_billing_address', static function ( WC_Order $order ) {
	if ( !bsc_dw_manual_allowed( $order ) ) {
		return;
	}
	wp_nonce_field( 'bsc_dw_' . $order->get_id(), 'bsc_dw_nonce' );
	foreach ( bsc_dw_manual_fields() as $key => [ $label, $options ] ) {
		woocommerce_wp_select( [
			'id' => '_bsc_sale_' . $key, 'label' => $label,
			'value' => $order->get_meta( '_bsc_sale_' . $key ),
			'options' => [ '' => 'Sin confirmar' ] + $options,
		] );
	}
} );

add_action( 'woocommerce_process_shop_order_meta', static function ( $id ) {
	if ( !isset( $_POST['bsc_dw_nonce'] ) || !wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bsc_dw_nonce'] ) ), 'bsc_dw_' . $id ) ) {
		return;
	}
	$order = wc_get_order( $id );
	if ( !$order instanceof WC_Order || !bsc_dw_manual_allowed( $order ) ) {
		return;
	}
	foreach ( bsc_dw_manual_fields() as $key => [ , $options ] ) {
		$name = '_bsc_sale_' . $key;
		if ( isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ) {
			$value = sanitize_key( wp_unslash( $_POST[ $name ] ) );
			if ( '' === $value || isset( $options[ $value ] ) ) {
				$order->update_meta_data( $name, $value );
			}
		}
	}
	$order->save();
}, 60 );
