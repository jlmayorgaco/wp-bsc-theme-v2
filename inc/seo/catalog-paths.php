<?php
/** Crawlable catalog paths, independent of the AJAX controls. */
defined( 'ABSPATH' ) || exit;

function bsc_catalog_link_list( array $terms ): void {
	echo '<ul class="bsc-catalog-paths__links">';
	foreach ( $terms as $term ) {
		$url = get_term_link( $term );
		if ( is_string( $url ) && $url ) {
			printf( '<li><a href="%s">%s</a></li>', esc_url( $url ), esc_html( bsc_get_product_category_display_name( $term ) ) );
		}
	}
	echo '</ul>';
}

/** Each level links its immediate children. Include parent groups with no direct assignments. */
function bsc_catalog_render_paths(): void {
	if ( is_paged() || bsc_seo_has_filter_query() || ( ! is_shop() && ! is_product_category() ) ) {
		return;
	}
	$parent = is_product_category() ? (int) get_queried_object_id() : 0;
	$valid  = bsc_catalog_sellable_term_ids( 'product_cat' );
	if ( ! $valid ) {
		return;
	}
	$terms = get_terms( array(
		'taxonomy' => 'product_cat', 'hide_empty' => false, 'hierarchical' => false,
		'include' => array_keys( $valid ), 'orderby' => 'name',
	) );
	if ( ! is_array( $terms ) ) {
		return;
	}

	$children = array();
	foreach ( $terms as $term ) {
		if ( ! in_array( $term->slug, array( 'uncategorized', 'sin-categorizar' ), true ) ) {
			$children[ $term->parent ][] = $term;
		}
	}
	if ( empty( $children[ $parent ] ) ) {
		return;
	}
	?>
	<nav class="bsc-catalog-paths" aria-labelledby="bsc-catalog-paths-title" id="explorar-catalogo">
		<h2 id="bsc-catalog-paths-title"><?php echo $parent ? esc_html( 'Explora ' . bsc_get_product_category_display_name( get_queried_object() ) ) : 'Marcas y categorías'; ?></h2>
		<?php if ( $parent ) : ?>
			<?php bsc_catalog_link_list( $children[ $parent ] ); ?>
		<?php else : ?>
			<?php foreach ( $children[0] as $family ) : ?>
				<?php $url = get_term_link( $family ); ?>
				<?php if ( is_string( $url ) ) : ?>
					<h3><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( bsc_get_product_category_display_name( $family ) ); ?></a></h3>
					<?php bsc_catalog_link_list( $children[ $family->term_id ] ?? array() ); ?>
				<?php endif; ?>
			<?php endforeach; ?>
		<?php endif; ?>
	</nav>
	<?php
}

/** The filter labels and the brand on a card are not anchors. Offer paths from the detail page. */
function bsc_catalog_product_paths( WC_Product $product ): void {
	$terms = get_the_terms( $product->get_id(), 'product_cat' );
	$paths = array();
	foreach ( is_array( $terms ) ? $terms : array() as $term ) {
		if ( ! bsc_catalog_term_has_sellable_products( $term->term_id ) ) {
			continue;
		}
		if ( str_contains( $term->slug, '-marca-' ) ) {
			$paths[0] = $term;
		} elseif ( str_contains( $term->slug, '-rutina-' ) ) {
			$paths[1] ??= $term;
		} elseif ( str_contains( $term->slug, '-necesidad-' ) ) {
			$paths[2] ??= $term;
		}
	}
	if ( $paths ) {
		ksort( $paths );
		echo '<nav class="bsc-product-paths" aria-label="Más productos por marca y categoría">';
		bsc_catalog_link_list( $paths );
		echo '</nav>';
	}
}
