<?php
/** Live recommendations for an article. Only eligible offers reach this template. */
defined( 'ABSPATH' ) || exit;

$items  = $args['items'];
$budget = 'rutina-skincare-presupuesto' === $args['slug'] && 3 === count( $items );
?>
<aside class="bsc-guides__products" id="productos-guia" aria-labelledby="titulo-productos">
	<h2 id="titulo-productos"><?php echo $budget ? 'Tu rutina en 3 pasos' : 'Productos de la guía'; ?></h2>
	<?php foreach ( $items as $entry ) : ?>
		<?php $item = $entry['product']; ?>
		<div class="bsc-guides__item">
			<a class="bsc-guides__product" data-bsc-intent="guide_product" href="<?php echo esc_url( get_permalink( $item->get_id() ) ); ?>">
				<?php echo wp_kses_post( $item->get_image( 'woocommerce_thumbnail', array( 'alt' => '', 'loading' => 'lazy' ) ) ); ?>
				<span>
					<strong><?php echo esc_html( $item->get_name() ); ?></strong>
					<?php if ( ! $entry['options'] ) : ?>
						<?php echo wp_kses_post( bsc_get_product_available_price_html( $item ) ); ?>
					<?php endif; ?>
				</span>
				<span aria-hidden="true">↗</span>
			</a>
			<?php foreach ( $entry['options'] as $choice ) : ?>
				<a class="bsc-guides__option" data-bsc-intent="guide_product" href="<?php echo esc_url( $choice['url'] ); ?>"><?php echo esc_html( $choice['label'] ); ?> · <?php echo wp_kses_post( wc_price( $choice['price'] ) ); ?></a>
			<?php endforeach; ?>
		</div>
	<?php endforeach; ?>
	<?php if ( $budget ) : ?>
		<div class="bsc-guides__sum">
			<strong>Total desde <?php echo wp_kses_post( wc_price( array_sum( array_column( $items, 'price' ) ) ) ); ?> COP</strong>
			<p>Con la presentación más económica de cada producto, sin envío. <a href="<?php echo esc_url( home_url( '/shipping-returns/' ) ); ?>">Ver tarifas de envío</a></p>
		</div>
	<?php endif; ?>
</aside>
