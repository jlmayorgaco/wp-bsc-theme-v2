<?php
/**
 * VEN-13: sold-out products are invisible to shoppers, Google and Meta until restocked.
 * Creates temporary products and categories on the disposable local site, then deletes them.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST )
	|| ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'disabled' ), PHP_INT_MAX );

function so_check( $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

foreach ( array( 'sk-rutina-s10-protectores-solares', 'sk-rutina-s7-serums' ) as $slug ) {
	so_check( bsc_catalog_landing_priority( $slug ) < bsc_catalog_landing_priority( 'sk-ingredient-acido-hialuronico' ), "Prioritize $slug over ingredient" );
}

/** Create a published, priced product in a category. */
function so_product( string $name, string $status, array $term_ids ): WC_Product_Simple {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_status( 'publish' );
	$product->set_regular_price( '45000' );
	$product->set_stock_status( $status );
	$product->set_catalog_visibility( 'visible' );
	$product->set_category_ids( $term_ids );
	$product->save();

	return $product;
}

function so_set_stock( WC_Product $product, string $status ): void {
	$product->set_stock_status( $status );
	$product->save();
	clean_post_cache( $product->get_id() );
}

/** Run a main-style taxonomy/search query through pre_get_posts. */
function so_main_query( array $vars ): array {
	$query                   = new WP_Query();
	$GLOBALS['wp_the_query'] = $query;
	$GLOBALS['wp_query']     = $query;
	$query->query( $vars + array( 'fields' => 'ids', 'posts_per_page' => -1 ) );

	return array_map( 'intval', $query->posts );
}

/** Capture the JSON of an AJAX handler. */
function so_ajax( callable $handler, array $get ): array {
	$_GET = $_REQUEST = $get + array( 'nonce' => wp_create_nonce( 'bsc_ajax_action' ) );
	$_SERVER['REMOTE_ADDR'] = '127.0.0.' . wp_rand( 20, 250 );
	add_filter( 'wp_doing_ajax', '__return_true' );
	$die = static function (): callable {
		return static function (): void {
			throw new RuntimeException( 'wp_die' );
		};
	};
	add_filter( 'wp_die_ajax_handler', $die );
	ob_start();
	try {
		$handler();
	} catch ( RuntimeException $e ) {
		unset( $e );
	}
	$json = ob_get_clean();
	// A handler that catches Throwable swallows the stub and prints an error after the real answer.
	$cut = strpos( $json, '}{' );
	$json = false === $cut ? $json : substr( $json, 0, $cut + 1 );
	remove_filter( 'wp_die_ajax_handler', $die );
	remove_filter( 'wp_doing_ajax', '__return_true' );

	return (array) json_decode( $json, true );
}

$created   = array();
$term_ids  = array();
$other_ids = array();
try {
	$stamp = 'qaven13' . wp_generate_password( 6, false, false );
	$group = get_term_by( 'slug', 'group-skin-care', 'product_cat' );
	so_check( $group instanceof WP_Term, 'Existing skin-care group is available for the filter request' );

	foreach ( array( 'live' => 'Con stock', 'empty' => 'Sin stock' ) as $key => $label ) {
		$term = wp_insert_term( "$stamp $label", 'product_cat', array( 'slug' => "$stamp-$key", 'parent' => $group->term_id ) );
		so_check( ! is_wp_error( $term ), "Temporary category $key created" );
		$term_ids[ $key ] = (int) $term['term_id'];
	}
	$live  = so_product( "$stamp vigente", 'instock', array( $term_ids['live'] ) );
	$gone  = so_product( "$stamp agotado", 'outofstock', array( $term_ids['live'] ) );
	$alone = so_product( "$stamp solitario", 'outofstock', array( $term_ids['empty'] ) );
	$back  = so_product( "$stamp preventa", 'onbackorder', array( $term_ids['live'] ) );
	$live->set_upsell_ids( array( $gone->get_id(), $back->get_id() ) );
	$live->save();
	foreach ( array( $live, $gone, $alone, $back ) as $item ) {
		$created[] = $item->get_id();
	}
	$gone_id = $gone->get_id();
	$live_id = $live->get_id();
	$gone_url = get_permalink( $gone_id );
	$live_url = get_permalink( $live_id );
	$live_term = get_term( $term_ids['live'], 'product_cat' );
	$empty_term = get_term( $term_ids['empty'], 'product_cat' );

	// Rule: only truly unavailable products are sold out.
	so_check( bsc_catalog_product_is_sold_out( $gone ) && ! bsc_catalog_product_is_sold_out( $live ) && ! bsc_catalog_product_is_sold_out( $back ), 'Back-orderable products are not sold out' );

	// 1. Shop, category and tag main queries.
	foreach ( array( 'category' => array( 'product_cat' => $live_term->slug, 'post_type' => 'product' ), 'shop' => array( 'post_type' => 'product' ), 'search' => array( 's' => $stamp, 'post_type' => 'product' ) ) as $label => $vars ) {
		$ids = so_main_query( $vars );
		so_check( in_array( $live_id, $ids, true ) && in_array( $back->get_id(), $ids, true ) && ! in_array( $gone_id, $ids, true ) && ! in_array( $alone->get_id(), $ids, true ), "Main $label query hides sold-out and keeps sellable" );
	}

	// 2. Search page ranking and the AJAX search handler.
	$found = bsc_search_get_product_ids( $stamp, 24, 1 );
	so_check( in_array( $live_id, $found['ids'], true ) && ! in_array( $gone_id, $found['ids'], true ) && empty( $found['unavailable'] ), 'Search page lists only available products and no "agotado" offer' );
	$found_gone = bsc_search_get_product_ids( "$stamp agotado", 24, 1 );
	so_check( ! in_array( $gone_id, $found_gone['ids'], true ) && empty( $found_gone['unavailable'] ), 'Searching a sold-out name does not reveal it' );
	$ajax = so_ajax( 'bsc_search_products', array( 'q' => $stamp ) );
	$names = wp_list_pluck( (array) ( $ajax['data']['products'] ?? array() ), 'permalink' );
	so_check( ! empty( $ajax['success'] ) && in_array( $live_url, $names, true ) && ! in_array( $gone_url, $names, true ), 'AJAX search returns the sellable product only' );
	$ajax_gone = so_ajax( 'bsc_search_products', array( 'q' => "$stamp agotado" ) );
	so_check( ! in_array( $gone_url, wp_list_pluck( (array) ( $ajax_gone['data']['products'] ?? array() ), 'permalink' ), true ), 'AJAX search by sold-out name returns nothing public' );

	// 3. Filters: the catalog query used by category pages, and the filter AJAX endpoint.
	$context = BSC_Catalog_Request_Context::from_request( array( 'group' => 'group-skin-care', 'category' => $live_term->slug ) );
	$cat_ids = ( new BSC_Catalog_Product_Query() )->get_query( $context, array( 'fields' => 'ids', 'posts_per_page' => -1 ) )->posts;
	so_check( in_array( $live_id, $cat_ids, true ) && ! in_array( $gone_id, $cat_ids, true ), 'Filter query excludes sold-out' );
	$filter = so_ajax( array( 'BSC_Catalog_Ajax_Controller', 'handle_request' ), array( 'group' => 'group-skin-care', 'category' => $live_term->slug ) );
	$html   = (string) ( $filter['data']['#bscProductsContainer'] ?? '' );
	so_check( ! empty( $filter['success'] ) && str_contains( $html, $live_url ) && ! str_contains( $html, $gone_url ), 'Filters AJAX response omits the sold-out product' );

	// 4. Home sliders and tabs.
	require_once get_template_directory() . '/components/products/slider.php';
	foreach ( array( 'ultimos_lanzamientos', 'productos_destacados' ) as $slug ) {
		$slider = new BSC_Products_Sliders();
		$slider->setSlug( $slug );
		$slider->setSkus( array( (string) $gone_id, (string) $live_id, (string) $alone->get_id() ) );
		ob_start();
		$slider->render();
		$out = ob_get_clean();
		so_check( ! str_contains( $out, $gone_url ) && ! str_contains( $out, get_permalink( $alone->get_id() ) ) && str_contains( $out, $live_url ), "Home slider $slug skips sold-out picks" );
	}
	require_once get_template_directory() . '/helpers/recommended_products.php';
	$recommended = bsc_recommendation_query_ids( array( 'limit' => 200 ) );
	so_check( ! in_array( $gone_id, $recommended, true ), 'Recommendations exclude sold-out' );

	// 5. Related, upsell, cross-sell.
	so_check( ! in_array( $gone_id, $live->get_upsell_ids(), true ) && in_array( $back->get_id(), $live->get_upsell_ids(), true ), 'Upsells drop sold-out and keep back-orderable' );
	so_check( ! in_array( $gone_id, apply_filters( 'woocommerce_related_products', array( $gone_id, $live_id ), $live_id, array() ), true ), 'Related products drop sold-out' );

	// 6. Cards: last line of defence and structured data.
	$query_obj            = new WP_Query();
	$query_obj->is_search = true;
	$GLOBALS['wp_query']  = $GLOBALS['wp_the_query'] = $query_obj;
	$cards = array();
	foreach ( array( $gone, $live ) as $item ) {
		$card = new BSC_Products_Card();
		$card->setProduct( $item );
		ob_start();
		$card->render();
		$cards[ $item->get_id() ] = ob_get_clean();
	}
	so_check( '' === trim( $cards[ $gone_id ] ) && str_contains( $cards[ $live_id ], 'bsc__product-card' ), 'Card renders nothing for a sold-out product' );
	$schema_urls = array_column( bsc_seo_get_item_list_schema()['itemListElement'] ?? array(), 'url' );
	so_check( in_array( $live_url, $schema_urls, true ) && ! in_array( $gone_url, $schema_urls, true ), 'ItemList structured data excludes sold-out' );

	// 7. Sitemaps: products and categories.
	$sitemap = apply_filters( 'wp_sitemaps_posts_query_args', array( 'post_type' => 'product', 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => -1, 'post__in' => array( $gone_id, $live_id, $alone->get_id() ) ), 'product' );
	$listed  = get_posts( $sitemap );
	so_check( array( $live_id ) === array_map( 'intval', $listed ), 'Product sitemap lists only sellable products' );
	$term_args = apply_filters( 'wp_sitemaps_taxonomies_query_args', array( 'hide_empty' => true ), 'product_cat' );
	$term_list = get_terms( $term_args + array( 'taxonomy' => 'product_cat', 'fields' => 'ids' ) );
	so_check( in_array( $term_ids['live'], array_map( 'intval', $term_list ), true ) && ! in_array( $term_ids['empty'], array_map( 'intval', $term_list ), true ), 'Taxonomy sitemap omits the category with nothing available' );

	// 8. Google Merchant Center feed.
	$items = array();
	foreach ( array( 'gone' => $gone, 'live' => $live, 'back' => $back ) as $key => $item ) {
		ob_start();
		$items[ $key ] = bsc_merchant_center_write_item( $item );
		ob_end_clean();
	}
	so_check( ! $items['gone'] && 'out_of_stock' === bsc_merchant_center_exclusion_reason( $gone ), 'Google feed excludes the sold-out product' );
	$xml = bsc_merchant_center_build_feed_xml();
	so_check( ! str_contains( $xml, $gone_url ), 'Full Google feed does not contain the sold-out product' );

	// 9. Categories and brands without anything to buy.
	so_check( bsc_catalog_term_has_sellable_products( $term_ids['live'] ) && ! bsc_catalog_term_has_sellable_products( $term_ids['empty'] ), 'Category map: sellable vs empty' );
	so_check( array( $term_ids['live'] ) === array_map( static fn( $t ) => $t->term_id, bsc_catalog_filter_sellable_terms( array( $live_term, $empty_term ) ) ), 'Term lists drop the empty category' );
	$widget = apply_filters( 'woocommerce_product_categories_widget_args', array( 'hide_empty' => 1 ) );
	so_check( in_array( $term_ids['live'], $widget['include'], true ) && ! in_array( $term_ids['empty'], $widget['include'], true ), 'Category widget hides the empty category' );
	$term_url = get_term_link( $empty_term );
	so_check( is_string( $term_url ) && '' !== $term_url, 'The empty category keeps a valid URL' );
	$empty_page = so_main_query( array( 'product_cat' => $empty_term->slug, 'post_type' => 'product' ) );
	so_check( array() === $empty_page, 'The empty category query returns no products (empty state, not an error)' );
	so_check( null !== bsc_catalog_sold_out_redirect_target( $alone->get_id(), false ), 'Sold-out product alone in its category still redirects somewhere' );

	// 10. Direct visit to a sold-out product.
	$redirect_for = static function ( int $product_id, int $user_id ): ?array {
		wp_set_current_user( $user_id );
		$query = new WP_Query();
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = $query;
		$query->query( array( 'p' => $product_id, 'post_type' => 'product' ) );
		$hit    = null;
		$filter = static function ( $location, $status ) use ( &$hit ) {
			$hit = array( $location, $status );
			throw new RuntimeException( 'redirect' );
		};
		add_filter( 'wp_redirect', $filter, 10, 2 );
		try {
			bsc_catalog_redirect_sold_out_product();
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
		remove_filter( 'wp_redirect', $filter, 10 );

		return $hit;
	};
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	so_check( ! empty( $admins ), 'An administrator exists for the admin check' );
	$hit = $redirect_for( $gone_id, 0 );
	so_check( $hit && 302 === $hit[1] && trailingslashit( (string) get_term_link( $live_term ) ) === trailingslashit( $hit[0] ), 'Visitor on a sold-out product gets 302 to its category' );
	so_check( null === $redirect_for( $gone_id, (int) $admins[0] ), 'Administrator sees the sold-out product page (no redirect)' );
	so_check( null === $redirect_for( $live_id, 0 ) && null === $redirect_for( $back->get_id(), 0 ), 'Sellable and back-orderable pages are not redirected' );
	wp_set_current_user( 0 );
	add_filter( 'wp_doing_ajax', '__return_true' );
	so_check( null === $redirect_for( $gone_id, 0 ), 'AJAX requests are never redirected' );
	remove_filter( 'wp_doing_ajax', '__return_true' );
	so_check( str_starts_with( (string) bsc_catalog_sold_out_redirect_target( $alone->get_id(), false ), home_url() ), 'A category with nothing available is skipped for the landing page' );
	$no_cat = so_product( "$stamp sin categoria", 'outofstock', array() );
	$created[] = $no_cat->get_id();
	so_check( wc_get_page_permalink( 'shop' ) === bsc_catalog_sold_out_redirect_target( $no_cat->get_id(), false ), 'Product without a category falls back to the shop' );
	wp_set_current_user( 0 );

	// Variable products: sold out only when no option can be bought.
	$matrix = so_product( "$stamp matriz", 'instock', array( $term_ids['live'] ) );
	$created[] = $matrix->get_id();
	$matrix->update_meta_data( '_bsc_variant_matrix', array( array( 'size_name' => '30 ml', 'color_name' => 'Rosa', 'regular_price' => '45000', 'stock_bodega' => 0, 'stock_tienda' => 0 ) ) );
	$matrix->save();
	bsc_sync_product_variant_parent_stock( $matrix->get_id() );
	clean_post_cache( $matrix->get_id() );
	so_check( bsc_catalog_product_is_sold_out( $matrix->get_id() ), 'Option matrix with no stock is sold out' );
	$matrix->update_meta_data( '_bsc_variant_matrix', array( array( 'size_name' => '30 ml', 'color_name' => 'Rosa', 'regular_price' => '45000', 'stock_bodega' => 2 ) ) );
	$matrix->save();
	bsc_sync_product_variant_parent_stock( $matrix->get_id() );
	clean_post_cache( $matrix->get_id() );
	so_check( ! bsc_catalog_product_is_sold_out( $matrix->get_id() ), 'Option matrix with stock is sellable' );
	$native = new WC_Product_Variable();
	$native->set_name( "$stamp variable" );
	$native->set_status( 'publish' );
	$native->save();
	$created[] = $native->get_id();
	$children = array();
	foreach ( array( 'outofstock', 'outofstock' ) as $i => $status ) {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $native->get_id() );
		$variation->set_attributes( array( 'size' => 'v' . $i ) );
		$variation->set_regular_price( '1000' );
		$variation->set_stock_status( $status );
		$variation->set_status( 'publish' );
		$children[] = $variation;
		$variation->save();
	}
	$native = wc_get_product( $native->get_id() );
	so_check( bsc_catalog_product_is_sold_out( $native ), 'Native variable product with every option sold out is sold out' );
	so_set_stock( $children[1], 'instock' );
	WC_Product_Variable::sync( $native->get_id() );
	wc_delete_product_transients( $native->get_id() );
	$native = wc_get_product( $native->get_id() );
	so_check( ! bsc_catalog_product_is_sold_out( $native ), 'Native variable product with one purchasable option is sellable' );

	// 11. Restock: everything returns without any manual flush.
	so_set_stock( $gone, 'instock' );
	so_set_stock( $alone, 'instock' );
	$ids = so_main_query( array( 'product_cat' => $live_term->slug, 'post_type' => 'product' ) );
	so_check( in_array( $gone_id, $ids, true ), 'Restocked product is listed again' );
	so_check( null === $redirect_for( $gone_id, 0 ), 'Restocked product page answers 200 again (no redirect)' );
	so_check( bsc_catalog_term_has_sellable_products( $term_ids['empty'] ), 'Restocking brings the category back without a manual flush' );
	$term_list = get_terms( apply_filters( 'wp_sitemaps_taxonomies_query_args', array( 'hide_empty' => true ), 'product_cat' ) + array( 'taxonomy' => 'product_cat', 'fields' => 'ids' ) );
	so_check( in_array( $term_ids['empty'], array_map( 'intval', $term_list ), true ), 'Restocked category returns to the sitemap' );

	// 11b. A restock that lands while another request builds the map never leaves a stale map cached.
	so_set_stock( $alone, 'outofstock' );
	so_check( ! bsc_catalog_term_has_sellable_products( $term_ids['empty'] ), 'Selling out the only product empties the category again' );
	bsc_catalog_flush_sellable_terms();
	$restocked_mid_build = false;
	$mid_build          = static function ( $ancestors ) use ( &$restocked_mid_build, $alone ) {
		if ( ! $restocked_mid_build ) {
			$restocked_mid_build = true;
			so_set_stock( $alone, 'instock' ); // Concurrent restock between the SELECT and the cache write.
		}
		return $ancestors;
	};
	add_filter( 'get_ancestors', $mid_build );
	bsc_catalog_sellable_term_ids( 'product_cat' );
	remove_filter( 'get_ancestors', $mid_build );
	so_check( $restocked_mid_build, 'The restock landed while the map was being built' );
	so_check( bsc_catalog_term_has_sellable_products( $term_ids['empty'] ), 'A restock during a map build is not hidden by a stale cached map' );
	$stored = get_transient( 'bsc_sellable_terms_product_cat' );
	so_check( is_array( $stored ) && bsc_catalog_sellable_terms_generation() === ( $stored['generation'] ?? null ) && ! empty( $stored['terms'][ $term_ids['empty'] ] ), 'The cached map belongs to the current stock generation' );

	// 12. Selling out again hides it at once.
	so_set_stock( $gone, 'outofstock' );
	so_check( ! in_array( $gone_id, so_main_query( array( 'product_cat' => $live_term->slug, 'post_type' => 'product' ) ), true ), 'Selling out hides the product again' );
	echo "ALL PASS\n";
} catch ( Throwable $error ) {
	echo 'FAIL ' . $error->getMessage() . ' @' . $error->getLine() . "\n";
	$exit = 1;
} finally {
	wp_set_current_user( 0 );
	foreach ( $created as $id ) {
		foreach ( (array) get_children( array( 'post_parent' => $id, 'post_type' => 'product_variation', 'fields' => 'ids' ) ) as $child ) {
			wp_delete_post( (int) $child, true );
		}
		wp_delete_post( (int) $id, true );
	}
	foreach ( $term_ids as $term_id ) {
		wp_delete_term( (int) $term_id, 'product_cat' );
	}
	bsc_catalog_flush_sellable_terms();
}
exit( $exit ?? 0 );
