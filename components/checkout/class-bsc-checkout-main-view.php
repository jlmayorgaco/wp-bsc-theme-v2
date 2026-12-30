<?php

defined( 'ABSPATH' ) || exit;

class BSC_Checkout_Main_View {

	protected $checkout;
	protected $trust_items = array(
		array(
			'icon' => '1ICONOS_CHECKOUT.png',
			'key'  => 'payment',
			'copy' => '',
		),
		array(
			'icon' => '2ICONOS_CHECKOUT.png',
			'copy' => 'Importados directamente de <strong>Corea del Sur</strong>',
		),
		array(
			'icon' => '3ICONOS_CHECKOUT.png',
			'key'  => 'originals',
			'copy' => '',
		),
		array(
			'icon' => '4ICONOS_CHECKOUT.png',
			'copy' => '<strong>Muestras coreanas gratis</strong> en cada pedido',
		),
		'shipping' => array(
			'icon' => '5ICONOS_CHECKOUT.png',
			'key'  => 'shipping',
			'copy' => '',
		),
		array(
			'icon' => '6ICONOS_CHECKOUT.png',
			'key'  => 'experience',
			'copy' => '',
		),
		array(
			'icon' => '7ICONOS_CHECKOUT.png',
			'copy' => '<strong>Soporte</strong> especializado en <strong>Whatsapp</strong>',
		),
	);

	public function __construct() {
		$this->checkout = WC()->checkout();

		require_once get_template_directory() . '/components/checkout/checkout-cart.php';
		require_once get_template_directory() . '/components/checkout/checkout-coupons.php';
		require_once get_template_directory() . '/components/checkout/checkout-summary.php';
	}

	public function render(): void {
		$is_visible = WC()->cart && ! WC()->cart->is_empty();
		?>
		<form id="checkout" class="checkout woocommerce-checkout" name="checkout" method="post" action="<?php echo esc_url( wc_get_checkout_url() ); ?>" enctype="multipart/form-data">
			<main class="bsc bsc__page bsc__page--dual bsc__page--checkout <?php echo esc_attr( $is_visible ? 'is-visible' : '' ); ?>">
				<h1 class="screen-reader-text">Finalizar compra</h1>
				<div class="bsc__page-1 bg-white">
					<div class="bsc__container bsc__container--to-right">
						<img class="bsc__checkout-logo"
							src="<?php echo esc_url( get_template_directory_uri() ); ?>/images/bsc_checkout_logo.svg"
							alt="Bubble Skin Care Checkout"
							width="300"  loading="eager">
						<h2 class="bsc-checkout-step">Tus datos</h2>
						<?php require get_template_directory() . '/components/checkout/checkout-form.php'; ?>
						<?php if ( WC()->cart->needs_shipping() ) : ?>
							<?php
							$this->render_trust_signals();
							if ( function_exists( 'bsc_render_cart_delivery_information' ) ) {
								bsc_render_cart_delivery_information();
							}
							?>
						<?php endif; ?>
					</div>
				</div>

				<div class="bsc__page-2 bg-accent">
					<div class="bsc__container bsc__container--to-left bsc-checkout-bag">
						<h2 class="bsc-checkout-step">Tu bolsa</h2>
						<?php
							$cart_renderer = new BSC_Checkout_Cart();
							$cart_renderer->render();

							if ( function_exists( 'bsc_render_complementary' ) ) {
								bsc_render_complementary( 'bag' );
							}

							$coupons_renderer = new BSC_Checkout_Coupon();
							$coupons_renderer->render();

							$review_summary_renderer = new BSC_Checkout_Review_Summary();
							$review_summary_renderer->render();
						?>
					</div>
					<div class="bsc__container bsc__container--to-left bsc-checkout-final">
						<div class="bsc bsc__review-order">
							<div class="review-order__container">
								<div id="order_review" class="woocommerce-checkout-review-order">
									<?php do_action( 'woocommerce_checkout_order_review' ); ?>
								</div>
							</div>
						</div>

						<?php do_action( 'woocommerce_checkout_after_customer_details' ); ?>
						<?php do_action( 'woocommerce_after_checkout_form', $this->checkout ); ?>
					</div>
				</div>
			</main>
		</form>
		<?php
	}

	/** Shared claims come from bsc_trust_copy() so they match home, product, FAQ and cart. */
	protected function get_trust_items(): array {
		$items = $this->trust_items;
		foreach ( $items as &$item ) {
			if ( ! empty( $item['key'] ) ) {
				$item['copy'] = '<strong>' . esc_html( bsc_trust_copy( $item['key'] ) ) . '</strong>';
			}
		}
		unset( $item );

		return $items;
	}

	protected function render_trust_signals(): void {
		?>
		<div class="bsc__trust-signals" role="list" aria-label="<?php echo esc_attr( html_entity_decode( 'Garant&iacute;as de compra', ENT_QUOTES, 'UTF-8' ) ); ?>">
			<?php foreach ( $this->get_trust_items() as $trust_item ) : ?>
				<div class="bsc__trust-item" role="listitem">
					<div class="trust-item__img" aria-hidden="true">
						<img
							src="<?php echo esc_url( get_template_directory_uri() . '/images/checkout/' . $trust_item['icon'] ); ?>"
							alt=""
							width="200"
							height="200"
							loading="lazy"
							decoding="async">
					</div>
					<span class="trust-item__copy"><?php echo wp_kses( html_entity_decode( $trust_item['copy'], ENT_QUOTES, 'UTF-8' ), array( 'strong' => array() ) ); ?></span>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}
}
