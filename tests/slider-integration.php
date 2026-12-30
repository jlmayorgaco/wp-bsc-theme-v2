<?php
/** VEN-08. A saved list may contain an ID, its SKU or the same token repeated. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || 'local' !== wp_get_environment_type() ) {
	exit( 2 );
}
require_once dirname( __DIR__ ) . '/components/products/card.php';
require_once dirname( __DIR__ ) . '/components/products/slider.php';
$ids = get_posts( array(
	'post_type' => 'product', 'post_status' => 'publish', 'fields' => 'ids',
	'posts_per_page' => 10, 'meta_key' => '_stock_status', 'meta_value' => 'instock',
) );
$ids = array_values( array_filter( $ids, static function ( $id ) {
	$product = wc_get_product( $id );
	return $product && ( function_exists( 'bsc_recommendation_product_is_eligible' )
		? bsc_recommendation_product_is_eligible( $product )
		: $product->is_purchasable() && $product->is_in_stock() );
} ) );
if ( count( $ids ) < 3 ) {
	throw new RuntimeException( 'Requires three eligible local products.' );
}
$slider = new BSC_Products_Sliders();
$slider->setSlug( 'ultimos_lanzamientos' );
$slider->setMax( 3 );
$slider->setSkus( array( (string) $ids[0], (string) $ids[0], (string) $ids[0] ) );
ob_start();
$slider->render();
$html = ob_get_clean();
preg_match_all( '/class="card__images" href="([^"]+)"/', $html, $links );
if ( count( $links[1] ) !== 3 || count( array_unique( $links[1] ) ) !== 3 || $links[1][0] !== esc_url( get_permalink( $ids[0] ) ) ) {
	throw new RuntimeException( 'Expected the first selected item followed by two distinct available products.' );
}
echo "PASS Slider preserves the first choice and fills duplicate slots only once.\n";
