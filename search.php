<?php
/**
 * Product-first search results.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

get_header();

if ( ! class_exists( 'BSC_Products_Card' ) && class_exists( 'WooCommerce' ) ) {
	require_once get_template_directory() . '/components/products/card.php';
}

$search_query = get_search_query( false );
// Core paginates the raw text match, which can have fewer pages than our category and synonym results.
$search_page  = isset( $_GET['bsc_search_page'] ) && is_string( $_GET['bsc_search_page'] ) ? absint( wp_unslash( $_GET['bsc_search_page'] ) ) : (int) get_query_var( 'paged' );
$paged        = max( 1, min( $search_page, 1000000 ) );
$per_page     = 24;
$results      = bsc_search_get_product_ids( $search_query, $per_page, $paged );
$lookup       = bsc_search_lookup( $search_query );

// An older link may point beyond the last page after stock changes.
if ( $paged > 1 && empty( $results['ids'] ) ) {
	$paged   = max( 1, (int) ceil( $results['total'] / $per_page ) );
	$results = bsc_search_get_product_ids( $search_query, $per_page, $paged );
}

if ( function_exists( 'bsc_metrics_record_search' ) ) {
	bsc_metrics_record_search( $search_query, (int) $results['total'] );
}
?>

<main id="primary" class="site-main bsc bsc__shop bsc__search-page"
	data-bsc-search-empty="<?php echo '' !== trim( $search_query ) && 0 === (int) $results['total'] ? '1' : '0'; ?>">
	<div class="bsc__container">
		<header class="shop__header bsc__search-header">
			<h1 class="bsc__title">
				<strong>Resultados</strong> para "<?php echo esc_html( $search_query ); ?>"
			</h1>

			<form role="search" method="get" class="bsc__search-results-form" action="<?php echo esc_url( home_url( '/' ) ); ?>">
				<label class="screen-reader-text" for="bsc-search-results-input">Buscar productos</label>
				<input id="bsc-search-results-input" type="search" name="s" value="<?php echo esc_attr( $search_query ); ?>" placeholder="Buscar producto, marca o SKU">
				<button type="submit" class="bsc__button">Buscar</button>
			</form>

			<?php if ( empty( $results['unavailable'] ) ) : ?>
				<p class="bsc__search-count">
					<?php echo esc_html( sprintf( 1 === (int) $results['total'] ? '%d producto encontrado' : '%d productos encontrados', (int) $results['total'] ) ); ?>
				</p>
			<?php endif; ?>
		</header>

		<section class="shop__content">
			<div class="shop__products">
				<?php
				if ( ! empty( $results['unavailable'] ) ) {
					get_template_part( 'components/products/search-unavailable', null, $results );
				}
				$display_ids = $results['ids'] ?: ( $results['alternatives'] ?? array() );
				?>
				<?php if ( $display_ids ) : ?>
					<?php foreach ( $display_ids as $product_id ) : ?>
						<?php
						$product = wc_get_product( $product_id );
						if ( ! $product instanceof WC_Product ) {
							continue;
						}

						$card = new BSC_Products_Card();
						$card->setProduct( $product );
						$card->render();
						?>
					<?php endforeach; ?>
				<?php elseif ( '' !== $lookup['constraint'] ) : ?>
					<p class="bsc__search-count">No encontramos productos disponibles con esa característica confirmada.
					<?php if ( '' !== $lookup['text'] ) : ?>
						<a data-bsc-reformulate href="<?php echo esc_url( add_query_arg( 's', rawurlencode( $lookup['text'] ), home_url( '/' ) ) ); ?>">Ver resultados de «<?php echo esc_html( $lookup['text'] ); ?>» sin ese filtro</a>
					<?php else : ?>
						Prueba a indicar primero el tipo de producto.
					<?php endif; ?>
					</p>
				<?php elseif ( empty( $results['unavailable'] ) ) : ?>
					<?php bsc_render_products_empty_state(); ?>
				<?php endif; ?>
			</div>

			<?php
			$total_pages = (int) ceil( (int) $results['total'] / $per_page );
			if ( $total_pages > 1 ) :
				echo '<div class="shop__pagination">';
				echo wp_kses_post(
					paginate_links(
						array(
							'base'      => add_query_arg(
								array(
									's'               => rawurlencode( $search_query ),
									'bsc_search_page' => '%#%',
								),
								home_url( '/' )
							),
							'format'    => '',
							'current'   => $paged,
							'total'     => $total_pages,
							'prev_text' => '&laquo; Anterior',
							'next_text' => 'Siguiente &raquo;',
						)
					)
				);
				echo '</div>';
			endif;
			?>
		</section>
	</div>
</main>

<?php
get_footer();
