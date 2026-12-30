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

/**
 * Whether a product (object or ID) cannot be bought or ordered right now.
 *
 * Backorder-able products are sellable. A variable product is sold out only when none of
 * its options can be purchased: the BSC variant matrix keeps the parent `_stock_status`
 * in step, and WooCommerce does the same for native variations.
 *
 * @param WC_Product|int|null $product Product or ID.
 */
function bsc_catalog_product_is_sold_out( $product ): bool {
	if ( is_numeric( $product ) ) {
		$product = wc_get_product( (int) $product );
	}
	if ( ! $product instanceof WC_Product ) {
		return false;
	}
	if ( 'outofstock' === $product->get_stock_status() ) {
		return true;
	}
	if ( $product->is_type( 'variable' ) && ! ( function_exists( 'bsc_product_has_saved_variant_matrix' ) && bsc_product_has_saved_variant_matrix( $product->get_id() ) ) ) {
		$children = $product->get_children();
		if ( $children ) {
			foreach ( $children as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child instanceof WC_Product && 'private' !== $child->get_status() && 'outofstock' !== $child->get_stock_status() ) {
					return false;
				}
			}
			return true;
		}
	}

	return false;
}

/** Same rule as above from post meta, cheap enough for large ID lists. */
function bsc_catalog_id_is_sellable( int $product_id ): bool {
	if ( $product_id <= 0 ) {
		return false;
	}
	if ( class_exists( 'BSC_Stock' ) && BSC_Stock::has_dual_stock( $product_id ) ) {
		return BSC_Stock::get_total_stock( $product_id ) > 0;
	}

	return 'outofstock' !== (string) get_post_meta( $product_id, '_stock_status', true );
}

/** Keep the shopping task ahead of ingredient, concern and brand facets. */
function bsc_catalog_landing_priority( string $slug ): int {
	if ( preg_match( '/-(?:marca|ingredient|ingrediente|necesidad|tipo-de-piel)/', $slug ) ) {
		return 3;
	}
	if ( preg_match( '/-(?:rutina|productos)-.+/', $slug ) ) {
		return 0;
	}
	return str_starts_with( $slug, 'group-' ) ? 2 : 1;
}

/**
 * Where a visitor lands from a sold-out product link: the most relevant category that still has
 * sellable products, otherwise the shop. Null when the page should load normally.
 */
function bsc_catalog_sold_out_redirect_target( int $product_id, bool $can_manage ): ?string {
	if ( $can_manage || ! bsc_catalog_hides_out_of_stock() || ! bsc_catalog_product_is_sold_out( $product_id ) ) {
		return null;
	}

	$sellable   = bsc_catalog_sellable_term_ids( 'product_cat' );
	$terms      = get_the_terms( $product_id, 'product_cat' );
	$candidates = array();
	foreach ( is_array( $terms ) ? $terms : array() as $term ) {
		if ( ! $term instanceof WP_Term || in_array( $term->slug, array( 'uncategorized', 'sin-categorizar' ), true ) ) {
			continue;
		}
		$chain = array_merge( array( $term->term_id ), get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) );
		foreach ( $chain as $term_id ) {
			$slug = get_term_field( 'slug', $term_id, 'product_cat' );
			if ( ! is_string( $slug ) || '' === $slug ) {
				continue;
			}
			$depth    = count( get_ancestors( $term_id, 'product_cat', 'taxonomy' ) );
			$candidates[ $term_id ] = array( bsc_catalog_landing_priority( $slug ), -$depth, (int) $term_id );
		}
	}
	uasort(
		$candidates,
		static fn( array $a, array $b ): int => $a <=> $b
	);
	foreach ( $candidates as $term_id => $unused ) {
		if ( empty( $sellable[ $term_id ] ) ) {
			continue;
		}
		$link = get_term_link( (int) $term_id, 'product_cat' );
		if ( is_string( $link ) && '' !== $link ) {
			return $link;
		}
	}

	return function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : home_url( '/' );
}

// Old Instagram or Google links keep working: a temporary redirect, undone when stock returns.
add_action( 'template_redirect', 'bsc_catalog_redirect_sold_out_product', 5 );
function bsc_catalog_redirect_sold_out_product(): void {
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		|| ( defined( 'WP_CLI' ) && WP_CLI ) || ! function_exists( 'is_product' ) || ! is_product() ) {
		return;
	}
	$target = bsc_catalog_sold_out_redirect_target( (int) get_queried_object_id(), current_user_can( 'edit_products' ) );
	if ( null === $target || '' === $target ) {
		return;
	}
	wp_safe_redirect( $target, 302 );
	exit;
}

/**
 * Product terms that have at least one sellable product (own or in a descendant).
 * One query, cached until stock, category or publication changes.
 *
 * @return array<int,true> Term IDs.
 */
function bsc_catalog_sellable_term_ids( string $taxonomy = 'product_cat' ): array {
	// Every cached map carries the generation it was built from: a restock that lands while another
	// request is still building the map bumps the generation, so that stale map is never served.
	$generation = bsc_catalog_sellable_terms_generation();
	$memo_key   = $taxonomy . ':' . $generation;
	// Runtime cache: one lookup per request, dropped as soon as stock or categories change.
	$memo = wp_cache_get( $memo_key, 'bsc_sellable_terms' );
	if ( is_array( $memo ) ) {
		return $memo;
	}
	$key    = 'bsc_sellable_terms_' . $taxonomy;
	$cached = get_transient( $key );
	if ( is_array( $cached ) && isset( $cached['generation'], $cached['terms'] ) && $generation === $cached['generation'] && is_array( $cached['terms'] ) ) {
		wp_cache_set( $memo_key, $cached['terms'], 'bsc_sellable_terms' );
		return $cached['terms'];
	}

	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One aggregate read, cached below.
	$rows = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT tt.term_id
			FROM {$wpdb->term_relationships} tr
			INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
			INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'product' AND p.post_status = 'publish'
			LEFT JOIN {$wpdb->postmeta} ss ON ss.post_id = p.ID AND ss.meta_key = '_stock_status'
			LEFT JOIN {$wpdb->postmeta} ar ON ar.post_id = p.ID AND ar.meta_key = '_bsc_product_archived'
			WHERE ( ss.meta_value IS NULL OR ss.meta_value <> 'outofstock' )
				AND ( ar.meta_value IS NULL OR ar.meta_value <> '1' )",
			$taxonomy
		)
	);
	// phpcs:enable
	$set = array();
	foreach ( (array) $rows as $term_id ) {
		$set[ (int) $term_id ] = true;
		foreach ( get_ancestors( (int) $term_id, $taxonomy, 'taxonomy' ) as $ancestor ) {
			$set[ (int) $ancestor ] = true;
		}
	}
	// Stock changed in this request while the map was being built: answer with it, but cache nothing.
	if ( bsc_catalog_sellable_terms_generation() !== $generation ) {
		return $set;
	}
	set_transient( $key, array( 'generation' => $generation, 'terms' => $set ), DAY_IN_SECONDS );
	wp_cache_set( $memo_key, $set, 'bsc_sellable_terms' );

	return $set;
}

/** Current generation of the sellable-term map; changes on every flush. */
function bsc_catalog_sellable_terms_generation(): string {
	return (string) get_option( 'bsc_sellable_terms_generation', '' );
}

/** Whether a category, brand or tag still has something to buy. */
function bsc_catalog_term_has_sellable_products( int $term_id, string $taxonomy = 'product_cat' ): bool {
	if ( ! bsc_catalog_hides_out_of_stock() ) {
		return true;
	}

	return ! empty( bsc_catalog_sellable_term_ids( $taxonomy )[ $term_id ] );
}

/** Keep only terms with sellable products. Non-term entries pass through. */
function bsc_catalog_filter_sellable_terms( $terms, string $taxonomy = 'product_cat' ) {
	if ( ! is_array( $terms ) || ! bsc_catalog_hides_out_of_stock() ) {
		return $terms;
	}

	return array_values(
		array_filter(
			$terms,
			static fn( $term ): bool => ! $term instanceof WP_Term || bsc_catalog_term_has_sellable_products( (int) $term->term_id, $term->taxonomy )
		)
	);
}

/** Forget the cached term map. Memoised copies in this request are rebuilt on next use. */
function bsc_catalog_flush_sellable_terms(): void {
	// A new generation invalidates maps that other requests are still building from the old stock.
	update_option( 'bsc_sellable_terms_generation', uniqid( '', true ), false );
	foreach ( array( 'product_cat', 'product_tag', 'product_brand' ) as $taxonomy ) {
		delete_transient( 'bsc_sellable_terms_' . $taxonomy );
	}
}

foreach ( array( 'updated_post_meta', 'added_post_meta', 'deleted_post_meta' ) as $bsc_sellable_hook ) {
	add_action(
		$bsc_sellable_hook,
		static function ( $meta_id, $object_id, $meta_key ): void {
			if ( in_array( $meta_key, array( '_stock_status', '_bsc_product_archived', '_bsc_variant_matrix' ), true )
				&& in_array( get_post_type( $object_id ), array( 'product', 'product_variation' ), true ) ) {
				bsc_catalog_flush_sellable_terms();
			}
		},
		10,
		3
	);
}
unset( $bsc_sellable_hook );
add_action( 'woocommerce_product_set_stock_status', 'bsc_catalog_flush_sellable_terms' );
add_action( 'woocommerce_variation_set_stock_status', 'bsc_catalog_flush_sellable_terms' );
add_action( 'save_post_product', 'bsc_catalog_flush_sellable_terms' );
add_action( 'deleted_post', 'bsc_catalog_flush_sellable_terms' );
add_action( 'trashed_post', 'bsc_catalog_flush_sellable_terms' );
add_action( 'transition_post_status', static function ( $new, $old, $post ): void {
	if ( $post instanceof WP_Post && 'product' === $post->post_type && $new !== $old ) {
		bsc_catalog_flush_sellable_terms();
	}
}, 10, 3 );
add_action( 'set_object_terms', static function ( $object_id, $terms, $tt_ids, $taxonomy ): void {
	if ( in_array( $taxonomy, array( 'product_cat', 'product_tag', 'product_brand' ), true ) ) {
		bsc_catalog_flush_sellable_terms();
	}
}, 10, 4 );
foreach ( array( 'created_product_cat', 'edited_product_cat', 'delete_product_cat' ) as $bsc_sellable_hook ) {
	add_action( $bsc_sellable_hook, 'bsc_catalog_flush_sellable_terms' );
}
unset( $bsc_sellable_hook );

// Category widgets and WooCommerce subcategory lists do not announce empty categories.
add_filter(
	'woocommerce_product_categories_widget_args',
	static function ( array $args ): array {
		if ( bsc_catalog_hides_out_of_stock() ) {
			$args['hide_empty'] = false;
			$sellable           = array_keys( bsc_catalog_sellable_term_ids( 'product_cat' ) );
			$args['include']    = $sellable ?: array( 0 );
		}

		return $args;
	}
);
add_filter(
	'woocommerce_product_subcategories_args',
	static function ( array $args ): array {
		if ( bsc_catalog_hides_out_of_stock() ) {
			$args['hide_empty'] = false;
			$sellable           = array_keys( bsc_catalog_sellable_term_ids( 'product_cat' ) );
			$args['include']    = $sellable ?: array( 0 );
		}

		return $args;
	}
);

// Taxonomy sitemaps (tags, brands) list only terms with something to buy.
add_filter(
	'wp_sitemaps_taxonomies_query_args',
	static function ( array $args, string $taxonomy ): array {
		if ( 'product_cat' === $taxonomy || ! in_array( $taxonomy, array( 'product_tag', 'product_brand' ), true ) || ! bsc_catalog_hides_out_of_stock() ) {
			return $args;
		}
		$args['hide_empty'] = false;
		$args['include']    = array_keys( bsc_catalog_sellable_term_ids( $taxonomy ) ) ?: array( 0 );

		return $args;
	},
	20,
	2
);
