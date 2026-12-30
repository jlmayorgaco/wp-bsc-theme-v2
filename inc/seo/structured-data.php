<?php
/**
 * Ecommerce SEO helpers and structured data.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/**
 * Return the most useful product brand value.
 *
 * @param WC_Product $product Product instance.
 */
function bsc_seo_get_product_brand( WC_Product $product ): string {
	$terms = get_the_terms( $product->get_id(), 'product_cat' );

	if ( $terms && ! is_wp_error( $terms ) ) {
		foreach ( $terms as $term ) {
			if ( $term instanceof WP_Term && false !== strpos( $term->slug, '-marca' ) ) {
				return html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
	}

	if ( taxonomy_exists( 'product_brand' ) ) {
		$brands = get_the_terms( $product->get_id(), 'product_brand' );
		if ( is_array( $brands ) && 1 === count( $brands ) ) {
			return html_entity_decode( reset( $brands )->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
	}

	return html_entity_decode( $product->get_attribute( 'brand' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

/**
 * Return product image URLs for schema.
 *
 * @param WC_Product $product Product instance.
 */
function bsc_seo_get_product_image_urls( WC_Product $product ): array {
	static $cache = array();
	$id = $product->get_id();
	if ( isset( $cache[ $id ] ) ) {
		return $cache[ $id ];
	}
	$image_ids = array_filter(
		array_merge(
			array( (int) $product->get_image_id() ),
			array_map( 'absint', $product->get_gallery_image_ids() )
		)
	);
	$urls      = array();
	_prime_post_caches( array_slice( $image_ids, 0, 6 ), false, true );

	foreach ( array_slice( $image_ids, 0, 6 ) as $image_id ) {
		$url = wp_get_attachment_image_url( $image_id, 'full' );
		if ( $url ) {
			$urls[] = esc_url_raw( $url );
		}
	}

	$cache[ $id ] = array_values( array_unique( $urls ) );
	return $cache[ $id ];
}

/**
 * Return Schema.org availability URL.
 *
 * @param WC_Product $product Product instance.
 */
function bsc_seo_get_availability_url( WC_Product $product ): string {
	if ( 'onbackorder' === $product->get_stock_status() ) {
		return 'https://schema.org/BackOrder';
	}
	return $product->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock';
}

/**
 * Build Product schema for a WooCommerce product.
 *
 * @param WC_Product $product Product instance.
 */
function bsc_seo_get_product_schema( WC_Product $product ): array {
	$current_product = function_exists( 'bsc_seo_get_current_product' ) ? bsc_seo_get_current_product() : null;
	if ( $current_product instanceof WC_Product && $product->get_id() === $current_product->get_id() ) {
		$description = bsc_seo_get_current_description();
	} else {
		$description_source = bsc_seo_get_post_meta_value( $product->get_id(), '_bsc_seo_description' );
		if ( '' === $description_source ) {
			$description_source = $product->get_short_description();
		}
		if ( '' === $description_source ) {
			$description_source = $product->get_description();
		}
		$description = bsc_seo_trim_text( $description_source );
	}

	$identifiers = array(
		'gtin' => '',
		'mpn'  => '',
	);
	if ( function_exists( 'bsc_seo_get_product_identifier' ) ) {
		$identifiers = bsc_seo_get_product_identifier( $product );
	}

	$sku = $product->get_sku();
	if ( '' === $sku ) {
		$sku = (string) $product->get_id();
	}

	$schema = array(
		'@context'    => 'https://schema.org',
		'@type'       => 'Product',
		'@id'         => get_permalink( $product->get_id() ) . '#product',
		'name'        => wp_strip_all_tags( $product->get_name() ),
		'description' => $description,
		'url'         => get_permalink( $product->get_id() ),
		'sku'         => $sku,
		'image'       => bsc_seo_get_product_image_urls( $product ),
		'brand'       => array(
			'@type' => 'Brand',
			'name'  => bsc_seo_get_product_brand( $product ),
		),
		'offers'      => array(
			'@type'           => 'Offer',
			'url'             => get_permalink( $product->get_id() ),
			'priceCurrency'   => get_woocommerce_currency(),
			'price'           => bsc_storefront_price_amount( $product ),
			'availability'    => bsc_seo_get_availability_url( $product ),
			'itemCondition'   => 'https://schema.org/NewCondition',
			'@id'             => get_permalink( $product->get_id() ) . '#offer',
			'seller'          => array(
				'@type' => 'Organization',
				'name'  => get_bloginfo( 'name' ),
			),
		),
	);

	if ( '' === $schema['brand']['name'] ) {
		unset( $schema['brand'] );
	}
	$option_name = bsc_get_product_lowest_available_price( $product )['option_name'] ?? '';
	if ( '' !== $option_name ) {
		$schema['offers']['name'] = $product->get_name() . ' - ' . $option_name;
	}
	$end = $product->get_date_on_sale_to();
	if ( '' === $product->get_price() ) {
		unset( $schema['offers'] );
	} elseif ( $end && $end->getTimestamp() > time() && $product->is_on_sale() && null === bsc_get_product_lowest_available_price( $product ) ) {
		$schema['offers']['priceValidUntil'] = $end->date( 'Y-m-d' );
	}
	if ( isset( $schema['offers'] ) ) {
		$schema['offers'] = bsc_seo_add_offer_policies( $schema['offers'] );
	}

	if ( ! empty( $identifiers['gtin'] ) ) {
		$schema['gtin'] = $identifiers['gtin'];
	}

	if ( ! empty( $identifiers['mpn'] ) ) {
		$schema['mpn'] = $identifiers['mpn'];
	}

	// WooCommerce sums get_rating_counts() internally. Hiding the numeric average alone
	// would publish a zero-valued aggregate for products with previously approved reviews.
	$rating_count = function_exists( 'bsc_product_reviews_enabled' ) && ! bsc_product_reviews_enabled()
		? 0 : (int) $product->get_rating_count();
	if ( $rating_count > 0 ) {
		$schema['aggregateRating'] = array(
			'@type'       => 'AggregateRating',
			'ratingValue' => (string) $product->get_average_rating(),
			'ratingCount' => $rating_count,
		);
	}

	return $schema;
}

/**
 * Build breadcrumb schema for products and categories.
 */
function bsc_seo_get_breadcrumb_schema(): array {
	$items = array(
		array(
			'@type'    => 'ListItem',
			'position' => 1,
			'name'     => 'Inicio',
			'item'     => home_url( '/' ),
		),
	);

	if ( function_exists( 'is_product' ) && is_product() ) {
		$product_id = (int) get_queried_object_id();
		$terms = get_the_terms( $product_id, 'product_cat' );
		// A product may be filed under a brand, routine and format. Use the same public group as the page.
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$ancestors = array_merge( array( $term->term_id ), get_ancestors( $term->term_id, 'product_cat' ) );
			foreach ( $ancestors as $term_id ) {
				$group = get_term( $term_id, 'product_cat' );
				if ( ! $group instanceof WP_Term || ! in_array( $group->slug, array( 'group-skin-care', 'group-hair-care', 'group-make-up' ), true ) ) {
					continue;
				}
				$link = get_term_link( $group );
				if ( ! is_wp_error( $link ) ) {
					$items[] = array(
						'@type'    => 'ListItem',
						'position' => 2,
						'name'     => bsc_get_product_category_display_name( $group ),
						'item'     => $link,
					);
					break 2;
				}
			}
		}
		$items[] = array(
			'@type'    => 'ListItem',
			'position' => count( $items ) + 1,
			'name'     => get_the_title( $product_id ),
			'item'     => get_permalink( $product_id ),
		);
	} elseif ( function_exists( 'is_product_category' ) && is_product_category() ) {
		$term     = get_queried_object();
		$position = 2;

		if ( $term instanceof WP_Term ) {
			$ancestors = array_reverse( get_ancestors( $term->term_id, 'product_cat' ) );
			foreach ( $ancestors as $ancestor_id ) {
				$ancestor = get_term( $ancestor_id, 'product_cat' );
				if ( $ancestor instanceof WP_Term ) {
					$items[] = array(
						'@type'    => 'ListItem',
						'position' => $position++,
						'name'     => bsc_get_product_category_display_name( $ancestor ),
						'item'     => get_term_link( $ancestor ),
					);
				}
			}

			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $position,
				'name'     => bsc_get_product_category_display_name( $term ),
				'item'     => get_term_link( $term ),
			);
		}
	}

	return array(
		'@context'        => 'https://schema.org',
		'@type'           => 'BreadcrumbList',
		'itemListElement' => $items,
	);
}

/** Use only cards actually rendered, in display order, without repeating the catalog query. */
function bsc_catalog_visible_items( array $card = array() ): array {
	static $cards = array();
	if ( $card && count( $cards ) < 200 ) {
		$cards[ $card['url'] ] = $card;
	}
	return array_values( $cards );
}

function bsc_seo_get_item_list_schema(): array {
	$items = array();
	foreach ( bsc_catalog_visible_items() as $index => $card ) {
		$items[] = array(
			'@type'    => 'ListItem',
			'position' => $index + 1,
			'url'      => $card['url'],
			'name'     => $card['name'],
		);
	}
	return $items ? array(
		'@context'        => 'https://schema.org',
		'@type'           => 'ItemList',
		'itemListElement' => $items,
	) : array();
}

/**
 * Build Organization schema for the storefront.
 */
function bsc_seo_get_organization_schema(): array {
	$logo_id = (int) get_theme_mod( 'custom_logo' );
	$logo    = $logo_id ? wp_get_attachment_image_url( $logo_id, 'full' ) : '';
	$same_as = array_filter(
		array(
			esc_url_raw( (string) get_option( 'bsc_seo_instagram_url', '' ) ?: 'https://www.instagram.com/bubbles.skincare/' ),
			esc_url_raw( (string) get_option( 'bsc_seo_tiktok_url', '' ) ?: 'https://www.tiktok.com/@bubblesskincare' ),
		)
	);

	$schema = array(
		'@context' => 'https://schema.org',
		'@type'    => 'Organization',
		'@id'      => home_url( '/#organization' ),
		'name'     => (string) get_option( 'bsc_seo_organization_name', get_bloginfo( 'name' ) ),
		'url'      => home_url( '/' ),
	);
	$schema['hasMerchantReturnPolicy'] = bsc_seo_merchant_return_policy();

	if ( $logo ) {
		$schema['logo'] = esc_url_raw( $logo );
	}

	if ( ! empty( $same_as ) ) {
		$schema['sameAs'] = array_values( $same_as );
	}

	return $schema;
}

/**
 * Build WebSite schema with SearchAction.
 */
function bsc_seo_get_website_schema(): array {
	return array(
		'@context'        => 'https://schema.org',
		'@type'           => 'WebSite',
		'@id'             => home_url( '/#website' ),
		'name'            => get_bloginfo( 'name' ),
		'url'             => home_url( '/' ),
		'publisher'       => array(
			'@id' => home_url( '/#organization' ),
		),
		'potentialAction' => array(
			'@type'       => 'SearchAction',
			'target'      => add_query_arg( 's', '{search_term_string}', home_url( '/' ) ),
			'query-input' => 'required name=search_term_string',
		),
	);
}

/**
 * Build FAQ schema for configured product categories.
 */
function bsc_seo_get_faq_schema(): array {
	if ( ! function_exists( 'is_product_category' ) || ! is_product_category() || ! function_exists( 'bsc_seo_get_term_faqs' )
		|| is_paged() || bsc_seo_has_filter_query() ) {
		return array();
	}

	$term = get_queried_object();
	if ( ! $term instanceof WP_Term ) {
		return array();
	}

	$faqs = bsc_seo_get_term_faqs( $term->term_id );
	if ( empty( $faqs ) ) {
		return array();
	}

	$entities = array();
	foreach ( $faqs as $faq ) {
		$entities[] = array(
			'@type'          => 'Question',
			'name'           => wp_strip_all_tags( (string) $faq['question'] ),
			'acceptedAnswer' => array(
				'@type' => 'Answer',
				'text'  => wp_strip_all_tags( (string) $faq['answer'] ),
			),
		);
	}

	return array(
		'@context'   => 'https://schema.org',
		'@type'      => 'FAQPage',
		'mainEntity' => $entities,
	);
}

/**
 * Output a JSON-LD script tag.
 *
 * @param array $schema Schema payload.
 */
function bsc_seo_print_json_ld( array $schema ): void {
	if ( empty( $schema ) ) {
		return;
	}

	echo '<script type="application/ld+json">' . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . '</script>' . "\n";
}

/**
 * Output structured data for public storefront pages.
 */
function bsc_seo_output_structured_data(): void {
	if ( bsc_seo_should_noindex() ) {
		return;
	}

	if ( function_exists( 'bsc_workshops_is_page' ) && bsc_workshops_is_page() ) {
		// This URL lists multiple workshops. A single Event requires its own public page.
		bsc_seo_print_json_ld( array(
			'@context'    => 'https://schema.org',
			'@type'       => 'CollectionPage',
			'url'         => bsc_workshops_public_url(),
			'name'        => bsc_seo_get_current_title(),
			'description' => bsc_seo_get_current_description(),
			'image'       => bsc_seo_get_primary_image_url(),
			'inLanguage'  => 'es-CO',
		) );
		return;
	}
	if ( is_front_page() || is_home() ) {
		bsc_seo_print_json_ld( bsc_seo_get_organization_schema() );
		bsc_seo_print_json_ld( bsc_seo_get_website_schema() );
	}

	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	if ( function_exists( 'is_product' ) && is_product() ) {
		$product = bsc_seo_get_current_product();
		if ( $product instanceof WC_Product ) {
			bsc_seo_print_json_ld( bsc_shopping_schema( $product, bsc_seo_get_product_schema( $product ) ) );
			bsc_seo_print_json_ld( bsc_seo_get_breadcrumb_schema() );
		}
		return;
	}

	$is_product_category = function_exists( 'is_product_category' ) && is_product_category();

	if ( ( function_exists( 'is_shop' ) && is_shop() ) || $is_product_category || is_search() ) {
		if ( $is_product_category ) {
			bsc_seo_print_json_ld( bsc_seo_get_breadcrumb_schema() );
			bsc_seo_print_json_ld( bsc_seo_get_faq_schema() );
		}
		add_action( 'wp_footer', static function () {
			bsc_seo_print_json_ld( bsc_seo_get_item_list_schema() );
		}, 12 );
	}
}
add_action( 'wp_head', 'bsc_seo_output_structured_data', 30 );
