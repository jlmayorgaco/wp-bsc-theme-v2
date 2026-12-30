<?php
/**
 * Shared empty state for product grids.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

$show_button = ! isset( $args['show_button'] ) || (bool) $args['show_button'];
$reset_url   = (string) ( $args['reset_url'] ?? '' );
$shop_url    = function_exists( 'wc_get_page_permalink' )
	? wc_get_page_permalink( 'shop' )
	: home_url( '/shop/' );
?>

<div class="container__empty bsc__products-empty">
	<img
		class="bsc__empty-logo"
		src="<?php echo esc_url( get_template_directory_uri() ); ?>/images/bsc_image_empty_cart.png"
		alt=""
		width="260"
		height="166"
	>
	<h2 class="bsc__title bsc__title--cart-empty bsc__products-empty-title" role="status">
		<?php if ( $reset_url ) : ?>
			No hay productos con <strong>estos filtros</strong>.
		<?php else : ?>
			No encontramos <strong>productos</strong> disponibles.
		<?php endif; ?>
	</h2>
	<?php if ( $reset_url ) : ?>
		<a class="bsc__button bsc__button--product-card" href="<?php echo esc_url( $reset_url ); ?>">
			<span>Quitar filtros</span>
		</a>
	<?php elseif ( $show_button ) : ?>
		<p>Prueba con el nombre de la marca o con una palabra más corta.</p>
		<a class="bsc__button bsc__button--product-card" href="<?php echo esc_url( $shop_url ); ?>">
			<span>Volver a la tienda</span>
		</a>
	<?php else : ?>
		<a href="<?php echo esc_url( $shop_url ); ?>">Explorar otras categorías</a>
	<?php endif; ?>
	<?php $category_links = function_exists( 'bsc_available_category_links' ) ? bsc_available_category_links() : array(); ?>
	<?php if ( $category_links ) : ?>
		<nav class="bsc-products-empty-links" aria-label="Categorías con productos disponibles">
			<h3 class="bsc-products-empty-links__title">Mira lo que sí tenemos disponible</h3>
			<ul class="bsc-products-empty-links__list">
				<?php foreach ( $category_links as $category_link ) : ?>
					<li><a class="bsc-products-empty-links__link" href="<?php echo esc_url( $category_link['url'] ); ?>"><?php echo esc_html( $category_link['name'] ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		</nav>
	<?php endif; ?>
</div>
