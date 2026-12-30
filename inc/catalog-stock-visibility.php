<?php
/**
 * Keep sold-out products out of public listings, search and the sitemap.
 *
 * BSC writes `_stock_status` from its warehouse and store stock without updating the
 * `outofstock` term of `product_visibility`, so WooCommerce's own "hide out of stock"
 * setting cannot be trusted. These filters read the meta, which is the source of truth.
 * A sold-out product page stays reachable from old links, out of the index until restocked.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/** Whether sold-out products are left out of public lists. */
function bsc_catalog_hides_out_of_stock(): bool {
	return (bool) apply_filters( 'bsc_catalog_hide_out_of_stock', true );
}

/** Meta clause that keeps products which can still be bought or ordered. */
function bsc_catalog_sellable_meta_clause(): array {
	return array(
		'key'     => '_stock_status',
		'value'   => 'outofstock',
		'compare' => '!=',
	);
}

/** Add the sellable clause to a query's meta query, once. */
function bsc_catalog_add_sellable_clause( array $meta_query ): array {
	foreach ( $meta_query as $clause ) {
		if ( is_array( $clause ) && '_stock_status' === ( $clause['key'] ?? '' ) ) {
			return $meta_query;
		}
	}
	$meta_query[] = bsc_catalog_sellable_meta_clause();

	return $meta_query;
}

/** Whether a main query lists products. */
function bsc_catalog_query_lists_products( WP_Query $query ): bool {
	$post_type = $query->get( 'post_type' );
	if ( 'product' === $post_type || ( is_array( $post_type ) && array( 'product' ) === array_values( $post_type ) ) ) {
		return true;
	}

	return $query->is_post_type_archive( 'product' ) || $query->is_tax( get_object_taxonomies( 'product' ) );
}

// Shop, categories, tags and product search. Internal queries such as feeds and reports keep their own rules.
add_action( 'pre_get_posts', 'bsc_catalog_hide_out_of_stock_from_query', 20 );
function bsc_catalog_hide_out_of_stock_from_query( WP_Query $query ): void {
	if ( ( is_admin() && ! wp_doing_ajax() ) || ! bsc_catalog_hides_out_of_stock() || ! $query->is_main_query() || $query->is_singular() ) {
		return;
	}
	if ( ! bsc_catalog_query_lists_products( $query ) ) {
		return;
	}

	$meta_query = $query->get( 'meta_query' );
	$query->set( 'meta_query', bsc_catalog_add_sellable_clause( is_array( $meta_query ) ? $meta_query : array() ) );
}

// WooCommerce product shortcodes and blocks.
add_filter( 'woocommerce_shortcode_products_query', 'bsc_catalog_hide_out_of_stock_from_args' );
function bsc_catalog_hide_out_of_stock_from_args( array $args ): array {
	if ( ( is_admin() && ! wp_doing_ajax() ) || ! bsc_catalog_hides_out_of_stock() ) {
		return $args;
	}
	$args['meta_query'] = bsc_catalog_add_sellable_clause( (array) ( $args['meta_query'] ?? array() ) );

	return $args;
}

/** Remove sold-out products from a list of IDs. */
function bsc_catalog_filter_sellable_ids( $ids ) {
	if ( ! is_array( $ids ) || ! bsc_catalog_hides_out_of_stock() ) {
		return $ids;
	}

	return array_values(
		array_filter(
			$ids,
			static function ( $id ): bool {
				$product = wc_get_product( (int) $id );
				return $product instanceof WC_Product && 'outofstock' !== $product->get_stock_status();
			}
		)
	);
}
add_filter( 'woocommerce_related_products', 'bsc_catalog_filter_sellable_ids', 20 );
add_filter( 'woocommerce_product_get_upsell_ids', 'bsc_catalog_filter_sellable_ids', 20 );
add_filter( 'woocommerce_product_get_cross_sell_ids', 'bsc_catalog_filter_sellable_ids', 20 );

// The sitemap lists only products a visitor can buy; restocking adds them back.
add_filter( 'wp_sitemaps_posts_query_args', 'bsc_catalog_hide_out_of_stock_from_sitemap', 20, 2 );
function bsc_catalog_hide_out_of_stock_from_sitemap( array $args, string $post_type ): array {
	if ( 'product' !== $post_type || ! bsc_catalog_hides_out_of_stock() ) {
		return $args;
	}
	$args['meta_query'] = bsc_catalog_add_sellable_clause( (array) ( $args['meta_query'] ?? array() ) );

	return $args;
}

/** Whether the current request is a sold-out product page. */
function bsc_catalog_is_sold_out_product_page(): bool {
	if ( ! function_exists( 'is_product' ) || ! is_product() || ! bsc_catalog_hides_out_of_stock() ) {
		return false;
	}
	$product = wc_get_product( get_queried_object_id() );

	return $product instanceof WC_Product && 'outofstock' === $product->get_stock_status();
}

// Keep links followed so alternatives on the page are still discovered.
add_filter( 'wp_robots', 'bsc_catalog_noindex_sold_out_product', 1000 );
function bsc_catalog_noindex_sold_out_product( array $robots ): array {
	if ( ! bsc_catalog_is_sold_out_product_page() ) {
		return $robots;
	}
	$robots['noindex'] = true;
	$robots['follow']  = true;
	unset( $robots['index'], $robots['nofollow'] );

	return $robots;
}
