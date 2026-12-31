<?php
defined( 'ABSPATH' ) || exit;

/**
 * BSC-038: Custom Product Search — optimized with transient cache.
 * Searches by: title/description, SKU, brand (product category taxonomy).
 * Cache matching IDs for 15 minutes. Rebuild prices and stock for each preview.
 */

add_action( 'wp_ajax_bsc_search_products', 'bsc_search_products' );
add_action( 'wp_ajax_nopriv_bsc_search_products', 'bsc_search_products' );
// Woo counts raw matches before our stock, category and exclusion filters run.
add_filter( 'woocommerce_redirect_single_search_result', '__return_false' );
add_action( 'save_post_product', 'bsc_bump_search_cache_version' );
add_action( 'save_post_product_variation', 'bsc_bump_search_cache_version' );
add_action( 'woocommerce_product_set_stock', 'bsc_bump_search_cache_version' );
add_action( 'woocommerce_variation_set_stock', 'bsc_bump_search_cache_version' );
add_action( 'woocommerce_product_set_stock_status', 'bsc_bump_search_cache_version' );
add_action( 'woocommerce_variation_set_stock_status', 'bsc_bump_search_cache_version' );
add_action( 'trashed_post', 'bsc_maybe_bump_search_cache_version_for_post' );
add_action( 'untrashed_post', 'bsc_maybe_bump_search_cache_version_for_post' );
add_action( 'deleted_post', 'bsc_maybe_bump_search_cache_version_for_post' );
add_action( 'set_object_terms', static function ( $object_id, $terms, $term_ids, $taxonomy ) {
	if ( in_array( $taxonomy, array( 'product_cat', 'product_tag', 'product_visibility' ), true ) && 'product' === get_post_type( $object_id ) ) {
		bsc_bump_search_cache_version();
	}
}, 10, 4 );
add_action( 'edited_product_cat', 'bsc_bump_search_cache_version' );
add_action( 'edited_product_tag', 'bsc_bump_search_cache_version' );
add_action( 'delete_product_tag', 'bsc_bump_search_cache_version' );
add_action( 'created_product_cat', 'bsc_bump_search_cache_version' );
add_action( 'delete_product_cat', 'bsc_bump_search_cache_version' );
add_action( 'added_post_meta', 'bsc_maybe_bump_search_cache_version_for_product_meta', 10, 4 );
add_action( 'updated_post_meta', 'bsc_maybe_bump_search_cache_version_for_product_meta', 10, 4 );
add_action( 'deleted_post_meta', 'bsc_maybe_bump_search_cache_version_for_product_meta', 10, 4 );

function bsc_search_product_has_available_stock( WC_Product $product ): bool {
	$product_id = function_exists( 'bsc_dual_stock_product_id' )
		? bsc_dual_stock_product_id( $product )
		: (int) $product->get_id();

	if ( class_exists( 'BSC_Stock' ) && $product_id > 0 && BSC_Stock::has_dual_stock( $product_id ) ) {
		return BSC_Stock::get_total_stock( $product_id ) > 0;
	}

	$stock_quantity = $product->get_stock_quantity();
	if ( null !== $stock_quantity ) {
		return (int) $stock_quantity > 0;
	}

	return $product->is_in_stock();
}

function bsc_search_product_is_eligible( $product ): bool {
	if ( ! $product instanceof WC_Product ) {
		return false;
	}

	$is_publicly_listable = function_exists( 'bsc_product_is_publicly_listable' )
		? bsc_product_is_publicly_listable( $product, 'search' )
		: 'publish' === $product->get_status();

	if ( ! $is_publicly_listable || ! $product->is_purchasable() || ! bsc_search_product_has_available_stock( $product )
		|| ( function_exists( 'bsc_catalog_product_is_sold_out' ) && bsc_catalog_product_is_sold_out( $product ) ) ) {
		return false;
	}

	$needs_choice = $product instanceof WC_Product_Variable
		|| ( function_exists( 'bsc_product_has_public_variant_options' ) && bsc_product_has_public_variant_options( $product->get_id() ) );
	return ! $needs_choice || ! function_exists( 'bsc_get_product_lowest_available_price' ) || null !== bsc_get_product_lowest_available_price( $product );
}

function bsc_search_filter_eligible_product_ids( array $product_ids, int $limit = 8, int $offset = 0 ): array {
	$product_ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );
	if ( empty( $product_ids ) ) {
		return array();
	}

	$eligible_ids = array();
	foreach ( array_chunk( $product_ids, 64 ) as $batch ) {
		// Do not preload hundreds of products for an eight-item suggestion list.
		_prime_post_caches( $batch, true, true );
		foreach ( $batch as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( bsc_search_product_is_eligible( $product ) ) {
				$eligible_ids[] = $product_id;
				if ( $limit > 0 && count( $eligible_ids ) >= max( 0, $offset ) + $limit ) {
					break 2;
				}
			}
		}
	}

	if ( $limit <= 0 ) {
		return array_slice( $eligible_ids, max( 0, $offset ) );
	}

	return array_slice( $eligible_ids, max( 0, $offset ), $limit );
}

function bsc_search_is_excluded_category_term( WP_Term $term ): bool {
	$excluded_slugs = array( 'uncategorized', 'sin-categorizar' );
	$excluded_names = array( 'uncategorized', 'sin categorizar', 'sin categoria' );

	return in_array( strtolower( $term->slug ), $excluded_slugs, true )
		|| in_array( strtolower( $term->name ), $excluded_names, true );
}

function bsc_search_get_excluded_category_term_ids(): array {
	$excluded_terms = get_terms(
		array(
			'taxonomy'   => 'product_cat',
			'slug'       => array( 'uncategorized', 'sin-categorizar' ),
			'fields'     => 'ids',
			'hide_empty' => false,
		)
	);

	if ( empty( $excluded_terms ) || is_wp_error( $excluded_terms ) ) {
		return array();
	}

	return array_values( array_map( 'absint', $excluded_terms ) );
}

function bsc_search_filter_suggestions( array $suggestions ): array {
	return array_values(
		array_filter(
			$suggestions,
			static function ( $suggestion ): bool {
				if ( ! is_array( $suggestion ) ) {
					return false;
				}

				$type = (string) ( $suggestion['type'] ?? '' );
				if ( ! in_array( $type, array( 'brand', 'category' ), true ) ) {
					return true;
				}

				$label = sanitize_key( remove_accents( strtolower( wp_strip_all_tags( (string) ( $suggestion['label'] ?? '' ) ) ) ) );
				$url   = sanitize_title( wp_parse_url( (string) ( $suggestion['url'] ?? '' ), PHP_URL_PATH ) ?: '' );

				return ! in_array( $label, array( 'uncategorized', 'sin-categorizar' ), true )
					&& ! str_contains( $url, 'uncategorized' )
					&& ! str_contains( $url, 'sin-categorizar' );
			}
		)
	);
}

function bsc_search_apply_public_query_constraints( array $args ): array {
	if ( function_exists( 'bsc_apply_public_product_query_constraints' ) ) {
		return bsc_apply_public_product_query_constraints( $args, 'search' );
	}

	return $args;
}

/** Keep the original wording for the heading. Only normalise the lookup. */
function bsc_search_lookup( string $input ): array {
	$text = strtolower( remove_accents( sanitize_text_field( $input ) ) );
	$text = preg_replace( '/\s+/u', ' ', trim( $text ) );
	$text = preg_replace( '/\bboster\b/', 'booster', $text );
	$text = preg_replace( '/\bdr\.?\s*melaxin\b/', 'melaxin', $text );
	$solar = '/\b(?:bloqueador(?:es)?(?: solar(?:es)?)?|protector(?:es)? solar(?:es)?|sunscreens?)\b/';
	if ( preg_match( '/^spf(?:\s*\d+\+?)?$/', $text ) ) {
		$text = 'protector solar';
	}
	if ( 'skincare' === $text ) {
		$text = 'skin care';
	}
	// Never turn "sin perfume" into a positive search for perfume.
	$constraint = '';
	if ( preg_match( '/\s+(sin\s+.+|libre de\s+.+|con color)$/uD', $text, $match ) ) {
		$constraint = $match[1];
		$text       = trim( substr( $text, 0, -strlen( $match[0] ) ) );
	} elseif ( preg_match( '/^(?:sin |libre de )/', $text ) ) {
		$constraint = $text;
		$text       = '';
	}
	return array(
		'text'     => $text,
		'constraint' => $constraint,
		'solar'    => (bool) preg_match( $solar, $text ),
		'modifier' => trim( preg_replace( $solar, '', $text ) ),
	);
}

/** Only explicit product labels count. Missing ingredient information proves nothing. */
function bsc_search_matches_constraint( int $id, string $constraint ): bool {
	$patterns = array(
		'sin perfume'    => '/\b(?:sin (?:perfume|fragancia)|libre de (?:perfume|fragancia)|fragrance[ -]free|perfume[ -]free)\b/',
		'sin alcohol'    => '/\b(?:sin alcohol|libre de alcohol|alcohol[ -]free)\b/',
		'sin aceite'     => '/\b(?:sin aceites?|libre de aceites?|oil[ -]free)\b/',
		'sin color'      => '/\b(?:sin color|untinted|non[ -]tinted)\b/',
		'con color'      => '/\b(?:con color|tinted|skin tint)\b/',
	);
	$key = preg_replace( '/^libre de /', 'sin ', $constraint );
	$key = strtr( $key, array( 'sin fragancia' => 'sin perfume', 'sin aceites' => 'sin aceite' ) );
	$labels = array( get_the_title( $id ) );
	$tags = get_the_terms( $id, 'product_tag' );
	foreach ( is_array( $tags ) ? $tags : array() as $tag ) {
		$labels[] = $tag->name;
	}
	foreach ( $labels as $label ) {
		$label = strtolower( remove_accents( $label ) );
		if ( 'con color' === $key && preg_match( $patterns['sin color'], $label ) ) {
			return false;
		}
	}
	foreach ( $labels as $label ) {
		$label = strtolower( remove_accents( $label ) );
		if ( isset( $patterns[ $key ] ) ? preg_match( $patterns[ $key ], $label ) : $label === $constraint ) {
			return true;
		}
	}
	return false;
}

/** Exact SKU (any case) or exact product name after the same normalisation as the query. */
function bsc_search_is_exact_match( int $id, string $term ): bool {
	$sku   = strtolower( remove_accents( trim( (string) get_post_meta( $id, '_sku', true ) ) ) );
	$title = strtolower( remove_accents( html_entity_decode( (string) get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	return ( '' !== $sku && $sku === $term ) || preg_replace( '/\s+/u', ' ', trim( $title ) ) === $term;
}

/** Shared ranking for the suggestions menu and the full, paginated search. */
function bsc_search_get_product_ids( string $query, int $limit, int $paged, bool $preview = false ): array {
	$lookup = bsc_search_lookup( $query );
	$term   = $lookup['text'];
	if ( '' === $term || ! class_exists( 'WooCommerce' ) ) {
		return array( 'ids' => array(), 'total' => 0 );
	}

	$fetch = static function ( array $filters ): array {
		$args = $filters + array(
			'post_type'              => 'product',
			'post_status'            => 'publish',
			'fields'                 => 'ids',
			// Limit the final, in-stock matches. A cap here hid older products.
			'posts_per_page'         => -1,
			'has_password'           => false,
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);
		return ( new WP_Query( bsc_search_apply_public_query_constraints( $args ) ) )->posts;
	};
	$terms = get_terms(
		array(
			'taxonomy'   => 'product_cat',
			'name__like' => $lookup['solar'] ? 'protectores solares' : $term,
			'fields'     => 'ids',
			'hide_empty' => true,
			'exclude'    => bsc_search_get_excluded_category_term_ids(),
		)
	);
	$by_category = array();
	if ( ! is_wp_error( $terms ) && $terms ) {
		$by_category = $fetch( array(
			'tax_query' => array( array(
				'taxonomy' => 'product_cat',
				'field'    => 'term_id',
				'terms'    => $terms,
			) ),
		) );
	}

	// The intent matched a category even when all of it is sold out; do not fall back to a text guess.
	$solar_category = ! is_wp_error( $terms ) && ! empty( $terms );
	$in_title = $by_sku = $translated = $exact = array();
	if ( $lookup['solar'] && $solar_category ) {
		// A skin type narrows the first choices but never outranks the product type.
		$preferred = '' !== $lookup['modifier']
			? $fetch( array( 'post__in' => $by_category, 's' => $lookup['modifier'] ) )
			: array();
		$candidates = array_merge( $preferred, $by_category );
	} else {
		$by_text = $fetch( array( 's' => $term ) );
		// A short numeric model name (345, 147) must not match a random part of a barcode.
		$numeric = (bool) preg_match( '/^[0-9]{2,5}$/D', $term );
		$by_sku  = $fetch( array(
			'meta_query' => array( array(
				'key'     => '_sku',
				'value'   => $term,
				'compare' => $numeric ? '=' : 'LIKE',
			) ),
		) );
		_prime_post_caches( $by_text, false, false );
		$in_title = array_filter( $by_text, static function ( int $id ) use ( $term ): bool {
			return str_contains( strtolower( remove_accents( get_the_title( $id ) ) ), $term );
		} );
		$aliases = array(
			'crema' => 'cream', 'cremas' => 'cream', 'tonico' => 'toner', 'tonicos' => 'toner',
			'limpiador' => 'cleanser', 'limpiadores' => 'cleanser', 'ampolla' => 'ampoule', 'ampollas' => 'ampoule',
			'suero' => 'serum', 'sueros' => 'serum', 'esencia' => 'essence', 'esencias' => 'essence',
			'hidratante' => 'moisturizer', 'hidratantes' => 'moisturizer',
			'mascarilla' => 'mask', 'mascarillas' => 'mask', 'limpiador en aceite' => 'cleansing oil',
			'aceite limpiador' => 'cleansing oil', 'balsamo limpiador' => 'cleansing balm',
			'contorno de ojos' => 'eye cream', 'crema de ojos' => 'eye cream', 'agua micelar' => 'micellar',
			'acido hialuronico' => 'hyaluronic acid', 'acido kojico' => 'kojic acid', 'niacinamida' => 'niacinamide',
			'celimacs' => 'celimax', 'sungbon editor' => 'sungboon editor', 'niacimida' => 'niacinamide',
			'serun' => 'serum', 'ampoulle' => 'ampoule', 'tonner' => 'toner',
		);
		$translated = isset( $aliases[ $term ] )
			? $fetch( array( 's' => $aliases[ $term ], 'search_columns' => array( 'post_title' ) ) )
			: array();
		// A whole SKU or product name outranks names and codes that only contain it.
		$exact = array_values( array_filter( array_unique( array_merge( $by_sku, $in_title ) ), static function ( int $id ) use ( $term ): bool {
			return bsc_search_is_exact_match( $id, $term );
		} ) );
		$candidates = array_merge( $exact, $in_title, $by_sku, $by_category, $translated, $by_text );
	}

	if ( '' !== $lookup['constraint'] ) {
		$candidates = array_unique( $candidates );
		_prime_post_caches( $candidates, true, false );
		$candidates = array_filter( $candidates, static fn( $id ) => bsc_search_matches_constraint( (int) $id, $lookup['constraint'] ) );
	}
	$limit  = max( 1, $limit );
	$ids    = bsc_search_filter_eligible_product_ids( $candidates, $preview ? $limit : 0 );
	$offset = max( 0, $paged - 1 ) * $limit;
	$result = array( 'ids' => array_slice( $ids, $offset, $limit ), 'total' => count( $ids ) );
	// A sold-out product is not named in public results; the shopper sees only what is available.
	$offer_unavailable = ! ( function_exists( 'bsc_catalog_hides_out_of_stock' ) && bsc_catalog_hides_out_of_stock() );
	if ( '' === $lookup['constraint'] && $offer_unavailable && ! $preview && ! $ids && ! $offset && $candidates && function_exists( 'bsc_product_is_publicly_listable' ) ) {
		// Only offer a request for a known public item, never for text in a description.
		$matches = $lookup['solar'] && $solar_category ? $by_category : array_merge( $in_title, $by_sku, $by_category, $translated );
		$result += bsc_search_unavailable_options( array_unique( $matches ), $fetch );
	} elseif ( '' === $lookup['constraint'] && $offer_unavailable && ! $preview && ! $offset && $exact && function_exists( 'bsc_product_is_publicly_listable' ) ) {
		// The exact item is sold out but others match part of the text: say so before listing them.
		$sold_out = bsc_search_unavailable_options( $exact, $fetch );
		if ( $sold_out['unavailable'] ) {
			$result += array( 'unavailable' => $sold_out['unavailable'], 'alternatives' => array() );
		}
	}
	return $result;
}

/** Separate a shopper-requested WhatsApp draft from independently available alternatives. */
function bsc_search_unavailable_options( array $matches, callable $fetch ): array {
	$unavailable = array();
	$categories  = array();
	foreach ( $matches as $id ) {
		$product = wc_get_product( $id );
		if ( ! $product instanceof WC_Product || ! bsc_product_is_publicly_listable( $product, 'search' )
			|| '' !== (string) get_post_field( 'post_password', $id ) || ! $product->is_purchasable()
			|| bsc_search_product_has_available_stock( $product ) ) {
			continue;
		}
		$unavailable[] = $id;
		$terms = get_the_terms( $id, 'product_cat' );
		foreach ( is_array( $terms ) ? $terms : array() as $category ) {
			if ( preg_match( '/-rutina-s[0-9]+-/', $category->slug ) ) {
				$categories[] = $category->term_id;
			}
		}
		if ( count( $unavailable ) >= 3 ) {
			break;
		}
	}

	$others = $categories ? $fetch(
		array(
			'tax_query' => array( array(
				'taxonomy' => 'product_cat',
				'field'    => 'term_id',
				'terms'    => array_unique( $categories ),
			) ),
		)
	) : array();
	return array(
		'unavailable'  => $unavailable,
		'alternatives' => bsc_search_filter_eligible_product_ids( array_diff( $others, $matches ), 4 ),
	);
}

function bsc_search_products() {
	check_ajax_referer( 'bsc_ajax_action', 'nonce' );

	if ( function_exists( 'bsc_rate_limit_passed' ) && ! bsc_rate_limit_passed( 'search', 60, MINUTE_IN_SECONDS, $wait ) ) {
		$busy = 0 === $wait;
		if ( ! headers_sent() ) {
			header( 'Retry-After: ' . ( $busy ? 2 : $wait ) );
		}
		wp_send_json_error( array( 'message' => 'Intenta buscar de nuevo en un momento.' ), $busy ? 503 : 429 );
	}

	$query = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';

	if ( strlen( $query ) < 2 ) {
		wp_send_json_success( array( 'products' => array() ) );
	}

	$cache_key   = 'bsc_search_schema7_v' . bsc_get_search_cache_version() . '_' . md5( $query );
	$cached_ids  = get_transient( $cache_key );
	$product_ids = is_array( $cached_ids ) ? bsc_search_filter_eligible_product_ids( $cached_ids ) : array();
	if ( $product_ids !== $cached_ids ) {
		$product_ids = bsc_search_get_product_ids( $query, 8, 1, true )['ids'];
		set_transient( $cache_key, $product_ids, $product_ids ? 15 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS );
	}

	// ── Build response ─────────────────────────────────────────────────────
	$results = array();

	foreach ( $product_ids as $pid ) {
		$product = wc_get_product( $pid );
		if ( ! bsc_search_product_is_eligible( $product ) ) {
			continue;
		}

		// Brand: first category with -marca in slug
		$brand = '';
		$terms = get_the_terms( $pid, 'product_cat' );
		if ( $terms && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( bsc_search_is_excluded_category_term( $term ) ) {
					continue;
				}

				if ( strpos( $term->slug, '-marca' ) !== false ) {
					$brand = $term->name;
					break;
				}
			}
		}

		// Image
		$img_url = '';
		$img_id  = $product->get_image_id();
		if ( $img_id ) {
			$img_src = wp_get_attachment_image_src( $img_id, 'woocommerce_thumbnail' );
			$img_url = $img_src ? $img_src[0] : '';
		}

		$price_html = function_exists( 'bsc_get_product_available_price_html' )
			? bsc_get_product_available_price_html( $product )
			: $product->get_price_html();

		$results[] = array(
			'id'           => $pid,
			'name'         => wp_strip_all_tags( $product->get_name() ),
			'permalink'    => esc_url_raw( get_permalink( $pid ) ),
			'image'        => esc_url_raw( $img_url ),
			'brand'        => wp_strip_all_tags( $brand ),
			'price'        => wp_strip_all_tags( $price_html ),
			'price_html'   => wp_kses_post( $price_html ),
			'sku'          => sanitize_text_field( $product->get_sku() ),
			'availability' => 'instock',
		);
	}

	$suggestions = function_exists( 'bsc_growth_search_suggestions' ) ? bsc_growth_search_suggestions( $query, $product_ids ) : array();
	$suggestions = bsc_search_filter_suggestions( $suggestions );
	if ( function_exists( 'bsc_metrics_record_search' ) ) {
		bsc_metrics_record_search( $query, count( $results ) );
	}
	wp_send_json_success(
		array(
			'products'    => $results,
			'suggestions' => $suggestions,
		)
	);
}

function bsc_get_search_cache_version(): int {
	return max( 1, (int) get_option( 'bsc_search_cache_version', 1 ) );
}

function bsc_bump_search_cache_version(): void {
	update_option( 'bsc_search_cache_version', bsc_get_search_cache_version() + 1, false );
}

function bsc_maybe_bump_search_cache_version_for_post( $post_id ): void {
	if ( in_array( get_post_type( (int) $post_id ), array( 'product', 'product_variation' ), true ) ) {
		bsc_bump_search_cache_version();
	}
}

function bsc_maybe_bump_search_cache_version_for_product_meta( $meta_id, $object_id, $meta_key, $_meta_value ): void {
	unset( $meta_id, $_meta_value );

	if ( ! in_array( get_post_type( (int) $object_id ), array( 'product', 'product_variation' ), true ) ) {
		return;
	}

	$cache_sensitive_meta_keys = array(
		'_sku',
		'_price',
		'_stock',
		'_stock_bodega',
		'_stock_tienda',
		'_stock_status',
		'_bsc_product_archived',
		'_bsc_variant_matrix',
		'_bsc_color_variants',
		'_bsc_color_variants_enabled',
		'_bsc_size_variants',
		'_bsc_size_variants_enabled',
	);

	if ( in_array( (string) $meta_key, $cache_sensitive_meta_keys, true ) ) {
		bsc_bump_search_cache_version();
	}
}
