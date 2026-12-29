<?php
/** Local catalog, price and archive checks. Run with BSC_LOCAL_INTEGRATION=1. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

/** Exercise real catalog filters without saving products, terms or orders. */
function bsc_filter_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	echo 'PASS ' . $message . PHP_EOL;
}
function bsc_filtered_ids( array $params, int $page = 0 ): array {
	$query = ( new BSC_Catalog_Product_Query() )->get_query(
		BSC_Catalog_Request_Context::from_request( $params ),
		array( 'fields' => 'ids', 'posts_per_page' => $page ? 24 : -1, 'paged' => max( 1, $page ) )
	);
	return array_map( 'intval', $query->posts );
}

$config    = new BSC_Catalog_Filter_Config();
$parent    = '/product-category/group-skin-care/sk-rutina/';
$leaf      = $parent . 'sk-rutina-s7-serums/';
$selection = array( 'piel' => 'sk-tipo-piel-grasa' );
foreach ( array( $parent => 'sk-rutina', $leaf => 'sk-rutina-s7-serums' ) as $path => $slug ) {
	$ctx = BSC_Catalog_Request_Context::from_request_uri( $path . 'page/2/', $selection );
	bsc_filter_check( 'group-skin-care' === $ctx->get_group() && 'sk-rutina' === $ctx->get_subgroup() && $slug === $ctx->get_category(), 'Page two keeps the taxonomy for ' . $slug );
	bsc_filter_check( $selection === $ctx->get_public_query_args( $config ), 'Public link keeps only the selected facet for ' . $slug );
	bsc_filter_check( home_url( $path ) === $ctx->get_reset_url(), 'Filter reset uses page one of ' . $slug );
}
$group = array( 'group' => 'group-skin-care', 'category' => 'sk-rutina' );
bsc_filter_check( '' === BSC_Catalog_Request_Context::from_request( $group )->get_reset_url(), 'Unfiltered archive has no reset loop' );
bsc_filter_check( home_url( '/product-category/group-skin-care/' ) === BSC_Catalog_Request_Context::from_request( $group + $selection )->get_reset_url(), 'A group chip resets to the group' );
$ids = bsc_filtered_ids( $group );
bsc_filter_check( count( $ids ) > 24, 'Local skin care archive has more than one page' );
$subset = bsc_filtered_ids( $group + $selection );
bsc_filter_check( $subset && count( $subset ) < count( $ids ) && ! array_diff( $subset, $ids ), 'Skin filter reduces results without leaking other groups' );
bsc_filter_check( $subset === bsc_filtered_ids( array( 'group' => 'group-skin-care', 'subgroup' => 'sk-rutina' ) + $selection ), 'Older sidebar without a leaf also scopes the AJAX filter' );
$needs   = array( 'necesidad' => 'sk-necesidad-acne' );
$both    = bsc_filtered_ids( $group + $selection + $needs );
$matches = array_values( array_intersect( $subset, bsc_filtered_ids( $group + $needs ) ) );
bsc_filter_check( $matches && $matches === $both, 'Different filter groups intersect' );
$hair = array( 'group' => 'group-hair-care', 'category' => 'hc-rutina', 'rutina' => array( 'shampoo', 'acondicionador' ) );
$args = ( new BSC_Catalog_Product_Query() )->get_query_args( BSC_Catalog_Request_Context::from_request( $hair ) );
bsc_filter_check( 'IN' === $args['tax_query'][1]['operator'] && $hair['rutina'] === $args['tax_query'][1]['terms'], 'Two checkboxes within the same group accept either option' );

$prices = array();
foreach ( bsc_filtered_ids( array() ) as $id ) {
	$prices[ $id ] = (float) bsc_storefront_price_amount( wc_get_product( $id ) );
}
bsc_filter_check( count( $prices ) > 24, 'Catalog has available prices' );
foreach ( array( 'price', 'price-desc' ) as $direction ) {
	$sorted = $prices;
	if ( 'price' === $direction ) {
		asort( $sorted, SORT_NUMERIC );
	} else {
		arsort( $sorted, SORT_NUMERIC );
	}
	$params = array( 'orderby' => $direction );
	bsc_filter_check( array_keys( $sorted ) === bsc_filtered_ids( $params ), 'Order by visible option price ' . $direction );
	bsc_filter_check( array_slice( array_keys( $sorted ), 24, 24 ) === bsc_filtered_ids( $params, 2 ), 'Price sort occurs before pagination ' . $direction );
}

foreach ( array( array( 0, 0 ), array( 0, 25000 ), array( 26000, 30000 ), array( 60000, 60000 ), array( 60000, 90000 ), array( 200001, 1000000 ) ) as list( $min, $max ) ) {
	$expected = array_keys( array_filter( $prices, static fn( $amount ) => $amount >= $min && $amount <= $max ) );
	$actual   = bsc_filtered_ids( array( 'min_price' => $min, 'max_price' => $max ) );
	bsc_filter_check( $expected === $actual, 'Price range matches cards at ' . $min . ' to ' . $max );
}
bsc_filter_check( ! bsc_filtered_ids( $group + array( 'max_price' => 1 ) ), 'An empty price range cannot return the whole category' );
$ctx   = BSC_Catalog_Request_Context::from_request( $group + $selection );
$empty = bsc_get_products_empty_state_html( false, $ctx->get_reset_url() );
bsc_filter_check( str_contains( $empty, 'Quitar filtros' ) && ! str_contains( $empty, 'bsc__button-add-to-cart' ), 'Zero matches offer a real category link' );

$catalog = new BSC_Catalog_Product_Query();
$marked = bsc_seo_catalog_sitemap_ids();
bsc_filter_check( ! empty( $marked ), 'Active categories can be mapped' );
$active = $catalog->get_available_ids();
bsc_filter_check( $active && $active === array_keys( $prices ), 'Navigation and default card prices share the same inventory' );
$terms = wp_get_object_terms( $active, 'product_cat', array( 'fields' => 'ids' ) );
bsc_filter_check( ! array_diff( $terms, $marked ), 'Every category with available stock is eligible' );
$ancestors = array();
foreach ( $terms as $id ) {
	$ancestors = array_merge( $ancestors, get_ancestors( $id, 'product_cat', 'taxonomy' ) );
}
bsc_filter_check( $ancestors && ! array_diff( $ancestors, $marked ), 'Ancestors are included even without direct product assignments' );
$included = bsc_seo_hide_uncategorized_product_cat( array(), 'product_cat' );
$generic  = get_term_by( 'slug', 'uncategorized', 'product_cat' );
bsc_filter_check( ! $generic || ! in_array( $generic->term_id, $included['include'], true ), 'The generic category is excluded from the list' );
$protected = array_slice( $included['include'], 0, 2 );
$limited = bsc_seo_hide_uncategorized_product_cat( array( 'include' => $protected, 'exclude' => array( $protected[0] ) ), 'product_cat' );
bsc_filter_check( array( $protected[1] ) === $limited['include'], 'Other sitemap restrictions remain effective' );
$other = array( 'exclude' => array( 9 ) );
bsc_filter_check( $other === bsc_seo_hide_uncategorized_product_cat( $other, 'product_tag' ), 'Other taxonomies are unchanged' );
foreach ( array( 'product', 'page' ) as $type ) {
	$args = bsc_seo_filter_sitemap_pages( array(), $type );
	bsc_filter_check( false === $args['has_password'], 'Password protected content stays out of sitemap for ' . $type );
}
$missing = array();
foreach ( $active as $id ) {
	$product = wc_get_product( $id );
	if ( ! $product || ! $product->is_in_stock() || ! bsc_product_is_publicly_listable( $product ) ) {
		$missing[] = $id;
	}
}
bsc_filter_check( ! $missing, 'Catalog does not rely solely on a stale parent stock flag' );
$original = $_GET;
foreach ( array( 'piel', 'necesidad', 'marca', 'ingredientes', 'rutina', 'producto', 'subcat', 'min_price', 'max_price' ) as $key ) {
	$_GET = array( $key => 'synthetic' );
	bsc_filter_check( bsc_seo_has_filter_query(), 'Catalog filter should not be indexed for ' . $key );
}
$_GET = array( 'utm_source' => 'instagram' );
bsc_filter_check( ! bsc_seo_has_filter_query(), 'A campaign does not suppress the canonical URL' );
$_GET = $original;
