<?php
/**
 * Products available to buy, without promising a dispatch or delivery date.
 */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/card.php';

$groups = array(
	'todos'           => 'Todos',
	'group-skin-care' => 'Skin Care',
	'group-hair-care' => 'Hair Care',
	'group-make-up'   => 'Make Up',
);
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only catalog filters.
$group = isset( $_GET['filter_disponibles'] ) && is_string( $_GET['filter_disponibles'] ) ? sanitize_key( wp_unslash( $_GET['filter_disponibles'] ) ) : '';
$page  = isset( $_GET['pagina_stock'] ) && is_string( $_GET['pagina_stock'] ) ? max( 1, absint( $_GET['pagina_stock'] ) ) : 1;
// phpcs:enable WordPress.Security.NonceVerification.Recommended
$group      = isset( $groups[ $group ] ) ? $group : 'todos';
$shop_url   = wc_get_page_permalink( 'shop' );
$group_url  = add_query_arg( 'filter_disponibles', $group, $shop_url );
$view       = BSC_Catalog_Request_Context::from_request( array( 'category' => 'todos' === $group ? '' : $group ) );
$catalog    = new BSC_Catalog_Product_Query();
$per_page   = 24;
$query_args = $catalog->get_query_args(
	$view,
	array(
		'posts_per_page' => $per_page,
		'no_found_rows'  => false,
		'paged'          => min( $page, 10000 ),
	)
);
// Exclude backorders and virtual offers before counting pages, including variants.
$eligible = array();
$family_ids = array();
if ( 'todos' === $group ) {
	// "Todos" is the union of the three product families, not standalone workshop tickets.
	$families = get_terms(
		array(
			'taxonomy'   => 'product_cat',
			'slug'       => array_diff( array_keys( $groups ), array( 'todos' ) ),
			'hide_empty' => false,
			'fields'     => 'ids',
		)
	);
	if ( ! is_wp_error( $families ) ) {
		foreach ( $families as $family ) {
			$children = get_term_children( $family, 'product_cat' );
			$family_ids[] = (int) $family;
			if ( ! is_wp_error( $children ) ) {
				$family_ids = array_merge( $family_ids, $children );
			}
		}
	}
}
foreach ( array_chunk( array_filter( $query_args['post__in'] ), 100 ) as $batch ) {
	_prime_post_caches( $batch, true, true );
	foreach ( $batch as $product_id ) {
		$item = wc_get_product( $product_id );
		if ( ! $item || ( 'todos' === $group && ! array_intersect( $family_ids, $item->get_category_ids() ) )
			|| ! $item->is_purchasable() || ! $item->is_in_stock() || $item->is_virtual() || $item->is_on_backorder( 1 ) ) {
			continue;
		}
		if ( $item->is_type( 'variable' ) ) {
			foreach ( $item->get_visible_children() as $child_id ) {
				$variation = wc_get_product( $child_id );
				if ( $variation && $variation->is_purchasable() && $variation->is_in_stock() && ! $variation->is_on_backorder( 1 ) && ! $variation->is_virtual() ) {
					$eligible[] = $product_id;
					break;
				}
			}
		} else {
			$eligible[] = $product_id;
		}
	}
}
$query_args['post__in'] = $eligible ?: array( 0 );
$products               = new WP_Query( $query_args );
?>
<div class="bsc__container shop__available">
<h1 class="bsc__title"><?php esc_html_e( 'Productos disponibles', 'bsc-2-0' ); ?></h1>
<nav class="bsc__subsubcategory-links" aria-label="Filtrar por categoría">
	<?php foreach ( $groups as $slug => $label ) : ?>
		<a class="bsc__subsubcategory-link<?php echo $slug === $group ? ' bsc__subsubcategory-link--active' : ''; ?>"
			href="<?php echo esc_url( add_query_arg( 'filter_disponibles', $slug, $shop_url ) ); ?>"
			<?php if ( $slug === $group ) : ?>aria-current="page"<?php endif; ?>><?php echo esc_html( $label ); ?></a>
	<?php endforeach; ?>
</nav>
<div class="shop__catalog-layout shop__catalog-layout--full">
	<div class="shop__products-region">
		<div id="bscProductsContainer" class="shop__products">
			<?php
			if ( $products->have_posts() ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The shared renderer escapes individual fields.
				echo ( new BSC_Catalog_Product_Renderer() )->render_query_results( $products, true );
			} else {
				bsc_render_products_empty_state( false, 1 < $page ? $group_url : ( 'todos' === $group ? $shop_url : add_query_arg( 'filter_disponibles', 'todos', $shop_url ) ) );
			}
			?>
		</div>
		<?php if ( $products->max_num_pages > 1 ) : ?>
			<nav class="shop__pagination" aria-label="Paginación de productos">
				<?php
				echo wp_kses_post(
					paginate_links(
						array(
							'base'      => add_query_arg( 'pagina_stock', '%#%', $group_url ),
							'current'   => $page,
							'total'     => (int) $products->max_num_pages,
							'prev_text' => 'Anterior',
							'next_text' => 'Siguiente',
						)
					)
				);
				?>
			</nav>
		<?php endif; ?>
	</div>
</div>
</div>
