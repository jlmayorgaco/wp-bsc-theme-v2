<?php
defined( 'ABSPATH' ) || exit;

class BSC_Checkout_Cart {

	protected $cart_items;

	public function __construct() {
		$this->cart_items = WC()->cart->get_cart();
	}

	public function render(): void {
		echo '<section class="bsc bsc__checkout-cart">';
		echo '  <div class="checkout-cart__container">';
		echo '    <ul class="checkout-cart__items">';
		foreach ($this->cart_items as $key => $item) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_cart_item() returns escaped checkout item markup.
			echo $this->render_cart_item( $key, $item );
		}
		echo '    </ul>';
		echo '  </div>';
		echo '</section>';
	}

	protected function render_cart_item( string $key, array $item ): string {
		$_product = isset( $item['data'] ) && $item['data'] instanceof WC_Product
			? $item['data']
			: wc_get_product( $item['product_id'] );
		if (!$_product) {
			return '';
		}

		$name     = $_product->get_name();
		$quantity = $item['quantity'];
		// I-7: use wc_get_price_to_display() to respect sale prices and tax settings
		$variant_price  = $item['bsc_product_variant_price'] ?? ( $item['bsc_product_options']['price'] ?? '' );
		$unit_price     = '' !== $variant_price ? (float) $variant_price : (float) wc_get_price_to_display( $_product );
		$price          = wc_price( $unit_price );
		$price_total    = wc_price( $quantity * $unit_price );
		$image          = $_product->get_image( 'woocommerce_thumbnail' );
		$item_data      = function_exists( 'wc_get_formatted_cart_item_data' ) ? wc_get_formatted_cart_item_data( $item ) : '';
		$stock_total    = function_exists( 'bsc_cart_item_stock_total' ) ? bsc_cart_item_stock_total( $item ) : null;
		$variant_key    = sanitize_key( (string) ( $item['bsc_product_variant_key'] ?? '' ) );
		$at_stock_limit = null !== $stock_total && (int) $quantity >= $stock_total;
		$plus_label     = $at_stock_limit ? 'Stock máximo alcanzado' : 'Aumentar cantidad';

		$is_workshop = ! empty( $item['bsc_workshop_slot'] );
		$link = $is_workshop ? bsc_workshops_public_url() . '#talleres-agenda' : get_permalink( $_product->get_id() );

		[$brand_name, $brand_link] = $this->get_brand_data( $_product );

		ob_start();
		?>
		<li class="checkout-cart__item" data-product_id="<?php echo esc_attr( $_product->get_id() ); ?>" data-item-key="<?php echo esc_attr( $key ); ?>">
			<div class="item__col col1">
				<div class="item__picture">
					<?php echo wp_kses_post( $image ); ?>
					<label><span><?php echo esc_html( $quantity ); ?></span></label>
				</div>
			</div>
			<div class="item__col col2">
				<div class="row">
					<div class="col_name_brand">
						<h2 class="item__name">
							<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $name ); ?></a>
						</h2>
						<?php if ( ! $is_workshop ) : ?>
						<p class="item__brand">
							<a href="<?php echo esc_url( $brand_link ); ?>"><?php echo esc_html( $brand_name ); ?></a>
						</p>
						<?php endif; ?>
						<?php if ( $item_data !== '' ) : ?>
						<div class="item__variants">
							<?php echo wp_kses_post( $item_data ); ?>
						</div>
						<?php endif; ?>
					</div>
					<div class="col_total">
						<p class="item__total"><?php echo wp_kses_post( $price_total ); ?></p>
					</div>
				</div>
				<div
					class="row row_action_buttons bsc-checkout-cart--controls"
					data-product_id="<?php echo esc_attr( $_product->get_id() ); ?>"
					data-item-key="<?php echo esc_attr( $key ); ?>"
					data-variant-key="<?php echo esc_attr( $variant_key ); ?>"
					data-stock-total="<?php echo esc_attr( null === $stock_total ? '' : (string) $stock_total ); ?>"
				>
					<button type="button" class="bsc__qty-minus quantity-btn decrease" aria-label="Disminuir cantidad"><span>-</span></button>
					<button type="button" class="bsc__qty-plus quantity-btn increase" aria-label="<?php echo esc_attr( $plus_label ); ?>" title="<?php echo esc_attr( $at_stock_limit ? $plus_label : '' ); ?>" <?php disabled( $at_stock_limit ); ?>><span>+</span></button>
					<button type="button" class="delete-btn" aria-label="Eliminar producto"><span>x</span></button>
					<span class="bsc__qty-value bsc__qty-value--hidden"><?php echo esc_html( $quantity ); ?></span>
				</div>
			</div>
		</li>
		<?php
		return ob_get_clean();
	}

	protected function get_brand_data( $product ): array {
		$brand      = $product->get_attribute( 'brand' ) ?: 'Sin marca';
		$categories = get_the_terms( $product->get_id(), 'product_cat' );

		if (!is_wp_error( $categories ) && !empty( $categories )) {
			foreach ($categories as $cat) {
				if (strpos( $cat->slug, '-marca' ) !== false) {
					return array( $cat->name, get_term_link( $cat ) );
				}
			}
		}

		return array( $brand, '#' );
	}
}
