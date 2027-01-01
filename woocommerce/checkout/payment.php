<?php
/**
 * Checkout Payment Section
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/checkout/payment.php.
 *
 * @see     https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates
 * @version 10.9.0
 */

defined( 'ABSPATH' ) || exit;

$bsc_needs_payment = WC()->cart && WC()->cart->needs_payment();
if ( ! wp_doing_ajax() ) {
	do_action( 'woocommerce_review_order_before_payment' );
}
?>
<div id="payment" class="woocommerce-checkout-payment">
	<?php if ( $bsc_needs_payment ) : ?>
		<h2 class="bsc-checkout-step">Pago</h2>
		<ul class="wc_payment_methods payment_methods methods" aria-label="<?php esc_attr_e( 'Payment methods', 'woocommerce' ); ?>">
			<?php
			if ( ! empty( $available_gateways ) ) {
				foreach ( $available_gateways as $gateway ) {
					wc_get_template( 'checkout/payment-method.php', array( 'gateway' => $gateway ) );
				}
			} else {
				echo '<li>';
				wc_print_notice( apply_filters( 'woocommerce_no_available_payment_methods_message', WC()->customer->get_billing_country() ? 'Lo sentimos, no hay métodos de pago disponibles en este momento. Contáctanos si necesitas ayuda o una alternativa de pago.' : 'Completa tus datos para ver los métodos de pago disponibles.' ), 'notice' );
				echo '</li>';
			}
			?>
		</ul>
	<?php endif; ?>
	<div class="form-row place-order">
		<?php if ( WC()->cart ) : ?>
			<p class="bsc-checkout-total">Total a pagar <strong><?php echo bsc_checkout_shipping_pending() ? 'Por calcular' : wp_kses_post( WC()->cart->get_total() ); ?></strong></p>
		<?php endif; ?>
		<noscript>
			<?php
			printf( esc_html__( 'Como tu navegador no soporta JavaScript o lo tiene desactivado, asegúrate de hacer clic en el botón %1$sActualizar totales%2$s antes de finalizar tu pedido. Si no lo haces, el valor cobrado podría ser diferente al mostrado arriba.', 'bsc-2-0' ), '<em>', '</em>' );
			?>
			<br/><button type="submit" class="button alt<?php echo esc_attr( wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '' ); ?>" name="woocommerce_checkout_update_totals" value="<?php esc_attr_e( 'Actualizar totales', 'bsc-2-0' ); ?>"><?php esc_html_e( 'Actualizar totales', 'bsc-2-0' ); ?></button>
		</noscript>

		<?php wc_get_template( 'checkout/terms.php' ); ?>

		<?php do_action( 'woocommerce_review_order_before_submit' ); ?>

		<?php if ( $bsc_needs_payment && empty( $available_gateways ) ) : ?>
			<button type="button" class="bsc__button bsc-review-retry" data-bsc-retry-payment><?php esc_html_e( 'Volver a consultar medios de pago', 'bsc-2-0' ); ?></button>
		<?php else : ?>
			<?php echo wp_kses_post( apply_filters( 'woocommerce_order_button_html', '<button type="submit" class="button alt' . esc_attr( wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '' ) . '" name="woocommerce_checkout_place_order" id="place_order" value="' . esc_attr( $order_button_text ) . '" data-value="' . esc_attr( $order_button_text ) . '">' . esc_html( $order_button_text ) . '</button>' ) ); ?>
		<?php endif; ?>

		<?php if ( $bsc_needs_payment && isset( $available_gateways['wompi'] ) && function_exists( 'bsc_nequi_button' ) ) : ?>
			<?php bsc_nequi_button(); ?>
		<?php endif; ?>
		<?php do_action( 'woocommerce_review_order_after_submit' ); ?>

		<?php wp_nonce_field( 'woocommerce-process_checkout', 'woocommerce-process-checkout-nonce' ); ?>
	</div>
</div>
<?php
if ( ! wp_doing_ajax() ) {
	do_action( 'woocommerce_review_order_after_payment' );
}
