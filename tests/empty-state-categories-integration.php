<?php
/** CAP-10. Empty states suggest only categories with a product that can be bought. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST )
	|| ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
function empty_check( bool $ok, string $msg ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $msg );
	}
	echo "PASS $msg\n";
}
$terms    = array();
$products = array();
try {
	foreach ( array( 'available' => 'instock', 'soldout' => 'outofstock' ) as $slug => $status ) {
		$term = wp_insert_term( 'QA CAP10 ' . $slug . ' ' . wp_rand(), 'product_cat' );
		empty_check( ! is_wp_error( $term ), "Fixture category $slug" );
		$terms[ $slug ] = (int) $term['term_id'];
		$product        = new WC_Product_Simple();
		$product->set_name( 'QA CAP10 ' . $slug );
		$product->set_regular_price( '10000' );
		$product->set_status( 'publish' );
		$product->set_manage_stock( false );
		$product->set_stock_status( $status );
		$product->set_category_ids( array( $terms[ $slug ] ) );
		$products[ $slug ] = $product->save();
	}
	bsc_catalog_flush_sellable_terms();
	$links = bsc_available_category_links( 200 );
	$urls  = wp_list_pluck( $links, 'url' );
	empty_check( in_array( get_term_link( $terms['available'], 'product_cat' ), $urls, true ), 'Category with a buyable product is suggested' );
	empty_check( ! in_array( get_term_link( $terms['soldout'], 'product_cat' ), $urls, true ), 'Category with only sold-out products is never suggested' );
	empty_check( count( bsc_available_category_links( 2 ) ) <= 2, 'The list respects its limit' );

	$html = bsc_get_products_empty_state_html( false );
	empty_check( str_contains( $html, 'bsc__products-empty' ) && ( ! $links || str_contains( $html, 'bsc-products-empty-links' ) ), 'Empty state renders friendly message and links' );
	empty_check( ! str_contains( $html, 'QA CAP10 soldout' ), 'Sold-out category name is not in the empty state' );
	empty_check( 1 === preg_match( '/Mira lo que sí tenemos disponible/u', $html ) || ! $links, 'Spanish copy with accents' );
} finally {
	foreach ( $products as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $terms as $id ) {
		wp_delete_term( $id, 'product_cat' );
	}
	bsc_catalog_flush_sellable_terms();
}
$menu = file_get_contents( dirname( __DIR__ ) . '/components/header/header-menu-config.php' );
empty_check( ! str_contains( $menu, '/uploads/2023/' ), 'Menu covers do not point at missing uploads' );
