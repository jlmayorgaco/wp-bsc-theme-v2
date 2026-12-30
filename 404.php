<?php
/**
 * Product search and navigation for a missing storefront page.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;
get_header();
$bsc_shop_url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' );
$bsc_category_url = isset( $bsc_category_url ) && is_string( $bsc_category_url ) ? $bsc_category_url : '';
?>
<main id="primary" class="site-main bsc bsc__shop bsc__search-page">
	<div class="bsc__container">
		<section class="bsc__search-header bsc__missing-page" aria-labelledby="bsc-missing-title">
			<img src="<?php echo esc_url( get_template_directory_uri() . '/images/bsc_rainbow.png' ); ?>" width="800" height="475" alt="">
			<h1 class="bsc__title" id="bsc-missing-title">No encontramos <strong>esta página</strong></h1>
			<p>Busca el producto por nombre o marca.</p>
			<form role="search" method="get" class="bsc__search-results-form" action="<?php echo esc_url( home_url( '/' ) ); ?>">
				<label for="bsc-search-results-input" class="screen-reader-text">Buscar productos</label>
				<input type="search" id="bsc-search-results-input" name="s" placeholder="Producto, marca o SKU" required>
				<button type="submit" class="bsc__button">Buscar</button>
			</form>
			<nav aria-label="Seguir comprando">
				<?php if ( '' !== $bsc_category_url ) : ?>
					<a href="<?php echo esc_url( $bsc_category_url ); ?>">Volver a la categoría</a>
				<?php endif; ?>
				<a href="<?php echo esc_url( $bsc_shop_url ); ?>">Explorar la tienda</a>
				<?php if ( taxonomy_exists( 'product_cat' ) ) : ?>
					<?php foreach ( array( 'group-skin-care' => 'Cuidado de la piel', 'group-hair-care' => 'Cuidado del cabello', 'group-make-up' => 'Maquillaje' ) as $slug => $label ) : ?>
						<?php
						$category = get_term_by( 'slug', $slug, 'product_cat' );
						$url = $category instanceof WP_Term ? get_term_link( $category ) : null;
						if ( ! is_string( $url ) || $bsc_category_url === $url ) {
							continue;
						}
						?>
						<a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a>
					<?php endforeach; ?>
				<?php endif; ?>
			</nav>
		</section>
	</div>
</main>
<?php
get_footer();
