<?php
/**
 * «Complétalo con»: 2 a 4 complementos disponibles (2 en la bolsa), con adición explícita de un toque.
 * El botón y la cantidad los maneja js/cart.js; nada se agrega sin que la clienta lo pida.
 * «Quitar» (js/complementary.js) retira la línea entera que añadió ese botón.
 * Una variación se ofrece por su ID exacto, así que el botón añade esa variante y no otra.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

$context  = 'bag' === ( $args['context'] ?? '' ) ? 'bag' : 'product';
$entries  = is_array( $args['items'] ?? null ) ? $args['items'] : array();
$shipping = is_array( $args['shipping'] ?? null ) ? $args['shipping'] : array();
if ( ! $entries ) {
	return;
}
$ga_items = array();
?>
<section class="bsc-complements" data-bsc-complements="<?php echo esc_attr( $context ); ?>" aria-labelledby="bsc-complements-title-<?php echo esc_attr( $context ); ?>">
	<h2 class="bsc-complements__title" id="bsc-complements-title-<?php echo esc_attr( $context ); ?>">Complétalo con</h2>
	<p class="bsc-complements__shipping" data-bsc-complements-shipping role="status"><?php echo ! empty( $shipping['message'] ) ? esc_html( $shipping['message'] ) : ''; ?></p>
	<ul class="bsc-complements__list">
		<?php foreach ( $entries as $index => $entry ) :
			$product = $entry['product'];
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$item          = bsc_ga4_get_product_item( $product, 1, $index );
			$item['price'] = (float) bsc_storefront_price_amount( $product );
			$ga_items[]    = $item + array( 'item_list_id' => 'complementarios', 'item_list_name' => 'complementarios' );
			$name          = wp_strip_all_tags( $product->get_name() );
			?>
			<li class="bsc-complements__item">
				<a class="bsc-complements__media" href="<?php echo esc_url( $product->get_permalink() ); ?>" data-bsc-complement="<?php echo esc_attr( $item['item_id'] ); ?>" tabindex="-1" aria-hidden="true">
					<?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail', array( 'loading' => 'lazy', 'decoding' => 'async', 'alt' => '' ) ) ); ?>
				</a>
				<div class="bsc-complements__body">
					<a class="bsc-complements__name" href="<?php echo esc_url( $product->get_permalink() ); ?>" data-bsc-complement="<?php echo esc_attr( $item['item_id'] ); ?>"><?php echo esc_html( $name ); ?></a>
					<span class="bsc-complements__reason"><?php echo esc_html( $entry['reason'] ); ?></span>
					<span class="bsc-complements__price"><?php echo wp_kses_post( bsc_get_product_available_price_html( $product ) ); ?></span>
				</div>
				<div class="bsc__product-cart bsc-complements__action">
					<button type="button" class="bsc__button bsc__button--product-card bsc__button-add-to-cart"
						data-quantity="1"
						data-product_id="<?php echo esc_attr( $product->get_id() ); ?>"
						data-product_sku="<?php echo esc_attr( $item['item_id'] ); ?>"
						data-product_name="<?php echo esc_attr( $name ); ?>"
						data-product_price="<?php echo esc_attr( wc_format_decimal( $item['price'], wc_get_price_decimals() ) ); ?>"
						data-product_brand="<?php echo esc_attr( $item['item_brand'] ?? '' ); ?>"
						aria-label="<?php echo esc_attr( 'Añadir a tu bolsa · ' . $name ); ?>"><span>Añadir</span></button>
					<button type="button" class="bsc-complements__undo" data-bsc-complement-undo hidden
						aria-label="<?php echo esc_attr( 'Quitar de tu bolsa · ' . $name ); ?>">Quitar</button>
				</div>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php
	echo bsc_ga4_json_tag( 'bsc-ga4-complements-' . $context, array( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON escaped by bsc_ga4_json_tag.
		'item_list_id'   => 'complementarios',
		'item_list_name' => 'complementarios',
		'currency'       => get_woocommerce_currency(),
		'items'          => $ga_items,
	) );
	?>
</section>
