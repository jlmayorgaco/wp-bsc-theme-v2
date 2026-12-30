<?php
/**
 * Next steps on a sold-out product page: ask on WhatsApp or browse what is available.
 * Nothing is reserved and no contact data is collected here.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

$product = $args['product'] ?? null;
if ( ! $product instanceof WC_Product ) {
	return;
}

$name  = html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
$phone = function_exists( 'bsc_get_whatsapp_number' ) ? (string) bsc_get_whatsapp_number() : '';

// The deepest category is the closest set of alternatives.
$category = null;
$terms = get_the_terms( $product->get_id(), 'product_cat' );
foreach ( is_array( $terms ) ? $terms : array() as $term ) {
	if ( 'uncategorized' === $term->slug || str_contains( $term->slug, '-marca' ) ) {
		continue;
	}
	if ( null === $category || count( get_ancestors( $term->term_id, 'product_cat' ) ) > count( get_ancestors( $category->term_id, 'product_cat' ) ) ) {
		$category = $term;
	}
}
$category_link = $category ? get_term_link( $category ) : '';
$browse_url    = is_string( $category_link ) && '' !== $category_link ? $category_link : wc_get_page_permalink( 'shop' );

$alternatives = bsc_product_alternatives( $product );
$message = sprintf( 'Hola, me interesa %s (ref. %d), que aparece agotado. ¿Me ayudan a consultar disponibilidad?', $name, $product->get_id() );
$link    = 'https://api.whatsapp.com/send?phone=' . rawurlencode( $phone ) . '&text=' . rawurlencode( $message );
?>
<section class="bsc-sold-out" aria-labelledby="bsc-sold-out-title">
	<h2 class="bsc-sold-out__title" id="bsc-sold-out-title">Agotado por ahora</h2>
	<?php if ( $alternatives ) : ?>
		<p class="bsc-sold-out__text">Otras opciones disponibles</p>
		<ul>
		<?php $items = array(); ?>
		<?php foreach ( $alternatives as $index => $alternative ) :
			$item = bsc_ga4_get_product_item( $alternative, 1, $index );
			$item['price'] = (float) bsc_storefront_price_amount( $alternative );
			$items[] = $item;
			?>
			<li><a data-bsc-alternative="<?php echo esc_attr( $item['item_id'] ); ?>" href="<?php echo esc_url( $alternative->get_permalink() ); ?>"><?php echo esc_html( $alternative->get_name() ); ?></a> · <?php echo wp_kses_post( bsc_get_product_available_price_html( $alternative ) ); ?></li>
		<?php endforeach; ?>
		</ul>
		<?php
		echo bsc_ga4_json_tag( 'bsc-ga4-alternatives', array(
			'item_list_id' => 'sold_out_alternatives',
			'item_list_name' => 'Alternativas disponibles',
			'currency' => get_woocommerce_currency(),
			'items' => $items,
		) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON escaped by bsc_ga4_json_tag.
		?>
	<?php endif; ?>
	<div class="bsc-sold-out__actions">
		<?php if ( '' !== $phone ) : ?>
			<a class="bsc-sold-out__whatsapp" href="<?php echo esc_url( $link ); ?>" target="_blank" rel="noopener noreferrer nofollow"
				aria-label="<?php echo esc_attr( 'Consultar disponibilidad de ' . $name . ' por WhatsApp (se abre en otra pestaña)' ); ?>">
				<i class="fab fa-whatsapp" aria-hidden="true"></i> Consultar por WhatsApp
			</a>
		<?php endif; ?>
		<a class="bsc-sold-out__browse" href="<?php echo esc_url( $browse_url ); ?>">
			<?php echo $category ? esc_html( 'Ver ' . $category->name . ' disponibles' ) : 'Ver productos disponibles'; ?>
		</a>
	</div>
</section>
