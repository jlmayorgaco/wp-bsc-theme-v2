<?php
/**
 * Google Merchant Center product feed.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

function bsc_merchant_center_feed_url(): string {
	return add_query_arg( 'feed', 'bsc-google-merchant', home_url( '/' ) );
}

function bsc_merchant_center_is_enabled(): bool {
	return (bool) get_option( 'bsc_merchant_feed_enabled', 1 );
}

function bsc_merchant_center_xml( $value ): string {
	$plain = html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return htmlspecialchars( $plain, ENT_XML1 | ENT_COMPAT | ENT_DISALLOWED | ENT_SUBSTITUTE, 'UTF-8' );
}

function bsc_merchant_center_price( WC_Product $product, ?float $override_price = null ): string {
	$price = null === $override_price
		? (float) wc_get_price_to_display( $product )
		: (float) wc_get_price_to_display( $product, array( 'price' => $override_price ) );

	return bsc_merchant_display_price( $price );
}

function bsc_merchant_display_price( float $price ): string {
	return number_format( max( 0, $price ), 2, '.', '' ) . ' ' . get_woocommerce_currency();
}

function bsc_merchant_center_get_brand( WC_Product $product, ?WC_Product $parent = null ): string {
	if ( function_exists( 'bsc_seo_get_product_brand' ) ) {
		$brand_product = $parent instanceof WC_Product ? $parent : $product;
		$brand         = bsc_seo_get_product_brand( $brand_product );
		if ( '' !== $brand ) {
			return $brand;
		}
	}

	// The seller's name is not a fallback manufacturer for a multi-brand store.
	return '';
}

function bsc_merchant_center_get_identifier( WC_Product $product ): array {
	if ( function_exists( 'bsc_seo_get_product_identifier' ) ) {
		return bsc_seo_get_product_identifier( $product );
	}

	$gtin_meta_keys = array( '_global_unique_id', '_gtin', '_wc_gpf_gtin', '_bsc_gtin', 'gtin' );
	$mpn_meta_keys  = array( '_mpn', '_wc_gpf_mpn', '_bsc_mpn', 'mpn' );
	$gtin           = '';
	$mpn            = '';

	if ( method_exists( $product, 'get_global_unique_id' ) ) {
		$gtin = (string) $product->get_global_unique_id();
	}

	foreach ( $gtin_meta_keys as $meta_key ) {
		if ( '' !== $gtin ) {
			break;
		}
		$gtin = (string) get_post_meta( $product->get_id(), $meta_key, true );
	}

	foreach ( $mpn_meta_keys as $meta_key ) {
		if ( '' !== $mpn ) {
			break;
		}
		$mpn = (string) get_post_meta( $product->get_id(), $meta_key, true );
	}

	return array(
		'gtin' => function_exists( 'bsc_seo_valid_gtin' ) ? bsc_seo_valid_gtin( $gtin ) : '',
		'mpn'  => sanitize_text_field( $mpn ),
	);
}

/** A missing value in WooCommerce does not prove the manufacturer assigned none. */
function bsc_merchant_identifier_status( WC_Product $product, array $identifiers ): string {
	if ( function_exists( 'bsc_product_needs_option_identifiers' ) && bsc_product_needs_option_identifiers( $product ) ) {
		return 'pending';
	}
	if ( '' !== $identifiers['gtin'] || '' !== $identifiers['mpn'] ) {
		return 'supplied';
	}
	if ( 'not_assigned' !== $product->get_meta( '_bsc_identifier_review', true ) ) {
		return 'pending';
	}
	// A malformed GTIN needs review. Never translate failed validation into "no".
	foreach ( array( '_global_unique_id', '_gtin', '_wc_gpf_gtin', '_bsc_gtin', 'gtin' ) as $key ) {
		if ( '' !== trim( (string) get_post_meta( $product->get_id(), $key, true ) ) ) {
			return 'pending';
		}
	}
	return 'not_assigned';
}

add_action( 'woocommerce_product_options_inventory_product_data', static function (): void {
	woocommerce_wp_select( array(
		'id'          => '_bsc_identifier_review',
		'label'       => 'Identificadores de fabricante',
		'options'     => array(
			''             => 'Pendiente o con códigos informados',
			'not_assigned' => 'Confirmado sin GTIN ni MPN asignados',
		),
		'description' => 'Confirma la ausencia con el fabricante. Si hay varios tonos o tamaños, los códigos del producto principal no se aplican a cada opción.',
		'desc_tip'    => true,
	) );
} );

// Native WooCommerce variations already expose their own GTIN. Review the MPN and absence separately.
add_action( 'woocommerce_variation_options_pricing', static function ( $index, $data, $post ): void {
	woocommerce_wp_text_input( array(
		'id'            => 'bsc_variation_mpn_' . (int) $index,
		'name'          => 'bsc_variation_mpn[' . (int) $index . ']',
		'value'         => get_post_meta( $post->ID, '_bsc_mpn', true ),
		'label'         => 'MPN de la variante',
		'wrapper_class' => 'form-row form-row-first',
	) );
	woocommerce_wp_select( array(
		'id'            => 'bsc_variation_review_' . (int) $index,
		'name'          => 'bsc_variation_review[' . (int) $index . ']',
		'value'         => get_post_meta( $post->ID, '_bsc_identifier_review', true ),
		'label'         => 'Identificadores de la variante',
		'wrapper_class' => 'form-row form-row-last',
		'options'       => array(
			''             => 'Pendiente o con códigos informados',
			'not_assigned' => 'Confirmado sin GTIN ni MPN asignados',
		),
	) );
}, 10, 3 );

add_action( 'woocommerce_admin_process_variation_object', static function ( WC_Product_Variation $variation, $index ): void {
	if ( ! current_user_can( 'edit_post', $variation->get_parent_id() ) ) {
		return;
	}
	// WooCommerce verifies the variation form nonce before processing its objects.
	$mpn    = $_POST['bsc_variation_mpn'][ $index ] ?? null;
	$review = $_POST['bsc_variation_review'][ $index ] ?? null;
	if ( is_string( $mpn ) ) {
		$mpn = sanitize_text_field( wp_unslash( $mpn ) );
		if ( '' === $mpn ) {
			$variation->delete_meta_data( '_bsc_mpn' );
		} else {
			$variation->update_meta_data( '_bsc_mpn', $mpn );
		}
	}
	if ( 'not_assigned' === $review ) {
		$variation->update_meta_data( '_bsc_identifier_review', 'not_assigned' );
	} elseif ( '' === $review ) {
		$variation->delete_meta_data( '_bsc_identifier_review' );
	}
}, 10, 2 );

// WooCommerce checks the product editing nonce before invoking this hook.
add_action( 'woocommerce_admin_process_product_object', static function ( WC_Product $product ): void {
	if ( ! current_user_can( 'edit_post', $product->get_id() ) || ! isset( $_POST['_bsc_identifier_review'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return;
	}
	if ( 'not_assigned' === $_POST['_bsc_identifier_review'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Exact allowlist.
		$product->update_meta_data( '_bsc_identifier_review', 'not_assigned' );
	} else {
		$product->delete_meta_data( '_bsc_identifier_review' );
	}
} );

function bsc_merchant_center_get_item_id( WC_Product $product ): string {
	// In view context WooCommerce falls back to the parent SKU for every unnumbered variation.
	$item_id = trim( (string) $product->get_sku( $product instanceof WC_Product_Variation ? 'edit' : 'view' ) );
	if ( '' === $item_id ) {
		$item_id = 'BSC-' . $product->get_id();
	}
	$item_id = preg_replace( '/\s+/', '-', trim( (string) $item_id ) );

	return mb_substr( $item_id, 0, 50, 'UTF-8' );
}

function bsc_merchant_center_get_description( WC_Product $product, ?WC_Product $parent = null ): string {
	foreach ( array_filter( array( $product, $parent ) ) as $source ) {
		$fields = array( bsc_seo_get_post_meta_value( $source->get_id(), '_bsc_seo_description' ), $source->get_short_description(), $source->get_description() );
		foreach ( $fields as $field ) {
			$text = preg_replace( '~<(?:br\s*/?|/(?:li|p|div|h[1-6]))>~i', ' ', (string) $field );
			$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$text = trim( preg_replace( '/\s+/u', ' ', bsc_clean_product_description( $text ) ) ?? '' );
			if ( '' !== $text ) {
				return wp_trim_words( $text, 120, '' );
			}
		}
	}
	return '';
}

function bsc_merchant_center_get_title( WC_Product $product, ?WC_Product $parent = null, ?array $presentation = null ): string {
	$title = bsc_seo_get_post_meta_value( $product->get_id(), '_bsc_seo_title' );
	$title = '' !== $title ? $title : wp_strip_all_tags( $product->get_name() );

	if ( $product instanceof WC_Product_Variation && $parent instanceof WC_Product ) {
		$variation = wp_strip_all_tags( wc_get_formatted_variation( $product, true, false, true ) );
		$title     = bsc_seo_get_post_meta_value( $parent->get_id(), '_bsc_seo_title' );
		$title     = '' !== $title ? $title : wp_strip_all_tags( $parent->get_name() );

		if ( '' !== $variation ) {
			$title .= ' - ' . $variation;
		}
	}

	$title = wp_trim_words( preg_replace( '/\s+/', ' ', $title ), 22, '' );
	if ( $product->is_type( 'simple' ) && '' !== trim( $title ) ) {
		$choice = $presentation['label'] ?? bsc_get_product_lowest_available_price( $product )['option_name'] ?? '';
		if ( '' !== $choice && false === mb_stripos( $title, $choice ) ) {
			$suffix = ' - ' . mb_substr( $choice, 0, 75 );
			$title = rtrim( mb_substr( $title, 0, 150 - mb_strlen( $suffix ) ) ) . $suffix;
		}
	}
	return mb_substr( $title, 0, 150 );
}

function bsc_merchant_center_get_image_urls( WC_Product $product, ?WC_Product $parent = null ): array {
	$image_ids = array();

	if ( $product->get_image_id() ) {
		$image_ids[] = (int) $product->get_image_id();
	}

	if ( $parent instanceof WC_Product ) {
		if ( empty( $image_ids ) && $parent->get_image_id() ) {
			$image_ids[] = (int) $parent->get_image_id();
		}

		$image_ids = array_merge( $image_ids, array_map( 'absint', $parent->get_gallery_image_ids() ) );
	} else {
		$image_ids = array_merge( $image_ids, array_map( 'absint', $product->get_gallery_image_ids() ) );
	}

	$urls = array();
	foreach ( array_slice( array_unique( array_filter( $image_ids ) ), 0, 10 ) as $image_id ) {
		$url = wp_get_attachment_image_url( $image_id, 'full' );
		if ( $url ) {
			$urls[] = esc_url_raw( $url );
		}
	}

	return $urls;
}

function bsc_merchant_center_get_availability( WC_Product $product ): string {
	$stock_status = $product->get_stock_status();

	if ( 'onbackorder' === $stock_status ) {
		return 'backorder';
	}

	return $product->is_in_stock() ? 'in_stock' : 'out_of_stock';
}

function bsc_merchant_center_get_product_type( WC_Product $product, ?WC_Product $parent = null ): string {
	$product_id = $parent instanceof WC_Product ? $parent->get_id() : $product->get_id();
	$terms      = get_the_terms( $product_id, 'product_cat' );

	if ( ! $terms || is_wp_error( $terms ) ) {
		return '';
	}

	$names = array();
	foreach ( $terms as $term ) {
		if ( $term instanceof WP_Term && false === strpos( $term->slug, '-marca' ) ) {
			$names[] = $term->name;
		}
	}

	return implode( ' > ', array_slice( array_unique( $names ), 0, 3 ) );
}

function bsc_merchant_center_product_is_feedable( WC_Product $product, ?WC_Product $parent = null ): bool {
	return '' === bsc_merchant_center_exclusion_reason( $product, $parent );
}

/** A stable reason lets a catalog audit explain every omission without exporting private copy. */
function bsc_merchant_center_exclusion_reason( WC_Product $product, ?WC_Product $parent = null ): string {
	$catalog_product = $parent instanceof WC_Product ? $parent : $product;
	$id = $catalog_product->get_id();

	if ( 'publish' !== $product->get_status() || 'publish' !== $catalog_product->get_status()
		|| 'hidden' === $catalog_product->get_catalog_visibility() || '' !== (string) get_post_field( 'post_password', $id, 'raw' )
		|| '1' === (string) get_post_meta( $id, '_bsc_product_archived', true ) ) {
		return 'not_public';
	}
	if ( (int) get_post_meta( $id, '_bsc_workshop_id', true ) > 0 ) {
		return 'workshop';
	}

	if ( '' === (string) $product->get_price() || (float) $product->get_price() <= 0 ) {
		return 'missing_price';
	}

	if ( ! $product->is_purchasable() ) {
		return 'not_purchasable';
	}
	if ( ! $parent && $product->is_type( 'simple' ) && function_exists( 'bsc_get_product_variant_matrix' )
		&& bsc_get_product_variant_matrix( $id, true ) && ! bsc_shopping_choices( $product ) ) {
		return 'no_selectable_option';
	}
	// Preserve the specific matrix diagnosis. A purchasable backorder stays eligible.
	if ( ! $product->is_in_stock() || ( $parent && ! $parent->is_in_stock() )
		|| ( function_exists( 'bsc_catalog_product_is_sold_out' ) && bsc_catalog_hides_out_of_stock() && bsc_catalog_product_is_sold_out( $catalog_product ) ) ) {
		return 'out_of_stock';
	}

	if ( empty( bsc_merchant_center_get_image_urls( $product, $parent ) ) ) {
		return 'missing_image';
	}
	if ( '' === trim( bsc_merchant_center_get_title( $product, $parent ) ) ) {
		return 'missing_title';
	}
	return '' === bsc_merchant_center_get_description( $product, $parent ) ? 'missing_description' : '';
}

function bsc_merchant_center_write_tag( string $tag, $value ): void {
	$tag   = preg_replace( '/[^a-z0-9:_-]/i', '', $tag );
	$value = trim( (string) $value );
	if ( '' === $tag || '' === $value ) {
		return;
	}

	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Value is escaped for XML by bsc_merchant_center_xml(); tag name is allowlisted above.
	echo "\t\t\t<" . $tag . '>' . bsc_merchant_center_xml( $value ) . '</' . $tag . ">\n";
}

function bsc_merchant_center_write_url_tag( string $tag, string $url ): void {
	$tag = preg_replace( '/[^a-z0-9:_-]/i', '', $tag );
	$url = esc_url_raw( $url );
	if ( '' === $tag || '' === $url ) {
		return;
	}

	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL is escaped for XML by bsc_merchant_center_xml(); tag name is allowlisted above.
	echo "\t\t\t<" . $tag . '>' . bsc_merchant_center_xml( $url ) . '</' . $tag . ">\n";
}

/** Offers (product, parent, presentation) that one catalog item expands to. Shared by every feed. */
function bsc_merchant_center_item_offers( WC_Product $product, ?WC_Product $parent = null ): array {
	if ( ! bsc_merchant_center_product_is_feedable( $product, $parent ) ) {
		return array();
	}

	$choices = $parent ? array() : bsc_shopping_choices( $product );
	if ( $choices ) {
		$offers = array();
		foreach ( $choices as $choice ) {
			$offers[] = array( $product, null, $choice );
		}
		return $offers;
	}
	return array( array( $product, $parent, null ) );
}

function bsc_merchant_center_write_item( WC_Product $product, ?WC_Product $parent = null ): bool {
	$offers = bsc_merchant_center_item_offers( $product, $parent );
	foreach ( $offers as $offer ) {
		bsc_merchant_center_write_offer( $offer[0], $offer[1], $offer[2] );
	}
	return (bool) $offers;
}

/** Channel-neutral offer fields. Google and Meta feeds only differ in how they render them. */
function bsc_merchant_center_offer_data( WC_Product $product, ?WC_Product $parent, ?array $presentation = null ): array {
	$identifiers = $presentation ?? bsc_merchant_center_get_identifier( $product );
	$regular     = (float) $product->get_regular_price();
	$sale        = (float) $product->get_sale_price();
	$is_on_sale  = $product->is_on_sale() && $regular > 0 && $sale > 0 && $sale < $regular;
	$option      = $presentation;
	if ( $option ) {
		$is_on_sale = $option['price'] > 0 && $option['price'] < $option['regular_price'];
	}
	$price = $option
		? bsc_merchant_display_price( $is_on_sale ? $option['regular_price'] : $option['price'] )
		: bsc_merchant_center_price( $product, $is_on_sale ? $regular : null );

	$sale_price = '';
	if ( $is_on_sale ) {
		$sale_price = $option ? bsc_merchant_display_price( $option['price'] ) : bsc_merchant_center_price( $product, $sale );
	}

	$group_id = '';
	$attrs    = array();
	if ( $parent instanceof WC_Product ) {
		$group_id = bsc_merchant_center_get_item_id( $parent );
		foreach ( $product->get_attributes() as $attribute => $value ) {
			$field = array( 'color' => 'color', 'tono' => 'color', 'tamano' => 'size', 'size' => 'size', 'talla' => 'size' )[ preg_replace( '/^pa_/', '', $attribute ) ] ?? '';
			if ( $field && '' !== $value ) {
				$attrs[] = array( $field, $product->get_attribute( $attribute ) );
			}
		}
	} elseif ( $presentation ) {
		$group_id = bsc_merchant_center_get_item_id( $product );
		foreach ( array( 'color', 'size' ) as $field ) {
			if ( '' !== $presentation[ $field ] ) {
				$attrs[] = array( $field, $presentation[ $field ] );
			}
		}
	}

	return array(
		'id'                => $presentation['id'] ?? bsc_merchant_center_get_item_id( $product ),
		'title'             => bsc_merchant_center_get_title( $product, $parent, $presentation ),
		'description'       => mb_substr( bsc_merchant_center_get_description( $product, $parent ), 0, 5000 ),
		'link'              => $presentation['url'] ?? $product->get_permalink(),
		'images'            => bsc_merchant_center_get_image_urls( $product, $parent ),
		'availability'      => bsc_merchant_center_get_availability( $product ),
		'price'             => $price,
		'sale_price'        => $sale_price,
		'group_id'          => $group_id,
		'attrs'             => $attrs,
		'brand'             => bsc_merchant_center_get_brand( $product, $parent ),
		'product_type'      => bsc_merchant_center_get_product_type( $product, $parent ),
		'gtin'              => $identifiers['gtin'],
		'mpn'               => $identifiers['mpn'],
		'identifier_exists' => 'not_assigned' === bsc_merchant_identifier_status( $product, $identifiers ),
	);
}

function bsc_merchant_center_write_offer( WC_Product $product, ?WC_Product $parent, ?array $presentation = null ): void {
	$data = bsc_merchant_center_offer_data( $product, $parent, $presentation );

	echo "\t\t<item>\n";
	bsc_merchant_center_write_tag( 'title', $data['title'] );
	bsc_merchant_center_write_url_tag( 'link', $data['link'] );
	bsc_merchant_center_write_tag( 'description', $data['description'] );
	bsc_merchant_center_write_tag( 'g:id', $data['id'] );
	bsc_merchant_center_write_tag( 'g:title', $data['title'] );
	bsc_merchant_center_write_tag( 'g:description', $data['description'] );
	bsc_merchant_center_write_url_tag( 'g:link', $data['link'] );
	bsc_merchant_center_write_url_tag( 'g:image_link', $data['images'][0] ?? '' );

	foreach ( array_slice( $data['images'], 1, 9 ) as $image_url ) {
		bsc_merchant_center_write_url_tag( 'g:additional_image_link', $image_url );
	}

	bsc_merchant_center_write_tag( 'g:availability', $data['availability'] );
	bsc_merchant_center_write_tag( 'g:condition', 'new' );
	bsc_merchant_center_write_tag( 'g:price', $data['price'] );
	if ( '' !== $data['sale_price'] ) {
		bsc_merchant_center_write_tag( 'g:sale_price', $data['sale_price'] );
	}
	bsc_merchant_center_write_tag( 'g:item_group_id', $data['group_id'] );
	foreach ( $data['attrs'] as $attr ) {
		bsc_merchant_center_write_tag( 'g:' . $attr[0], $attr[1] );
	}

	bsc_merchant_center_write_tag( 'g:brand', $data['brand'] );
	bsc_merchant_center_write_tag( 'g:product_type', $data['product_type'] );
	bsc_merchant_center_write_tag( 'g:gtin', $data['gtin'] );
	bsc_merchant_center_write_tag( 'g:mpn', $data['mpn'] );
	if ( $data['identifier_exists'] ) {
		bsc_merchant_center_write_tag( 'g:identifier_exists', 'no' );
	}

	echo "\t\t</item>\n";
}

function bsc_merchant_center_feed_cache_key(): string {
	return 'bsc_merchant_feed_v5_' . md5(
		implode(
			'|',
			array(
				(string) get_option( 'bsc_merchant_feed_cache_version', '1' ),
				(string) get_option( 'blog_charset' ),
				get_woocommerce_currency(),
			)
		)
	);
}

function bsc_merchant_center_flush_feed_cache(): void {
	update_option( 'bsc_merchant_feed_cache_version', wp_generate_uuid4(), false );
}
foreach ( array( 'updated_post_meta', 'added_post_meta', 'deleted_post_meta' ) as $bsc_feed_hook ) {
	add_action( $bsc_feed_hook, static function ( $meta_id, $id, $key ): void {
		if ( in_array( $key, array( '_stock_status', '_bsc_variant_matrix', '_bsc_shopping_codes', '_bsc_product_archived', '_bsc_identifier_review', '_bsc_gtin', '_bsc_mpn', '_global_unique_id', '_thumbnail_id', '_price' ), true )
			&& in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ) {
			bsc_merchant_center_flush_feed_cache();
		}
	}, 10, 3 );
}
unset( $bsc_feed_hook );
add_action( 'save_post_product', 'bsc_merchant_center_flush_feed_cache' );
add_action( 'save_post_product_variation', 'bsc_merchant_center_flush_feed_cache' );
add_action( 'woocommerce_product_set_stock_status', 'bsc_merchant_center_flush_feed_cache' );
add_action( 'woocommerce_variation_set_stock_status', 'bsc_merchant_center_flush_feed_cache' );
add_action( 'deleted_post', 'bsc_merchant_center_flush_feed_cache' );
add_action( 'edited_product_cat', 'bsc_merchant_center_flush_feed_cache' );
add_action( 'created_product_cat', 'bsc_merchant_center_flush_feed_cache' );
add_action( 'delete_product_cat', 'bsc_merchant_center_flush_feed_cache' );

/** Walks every published product and calls $write( product, parent ) for each catalog item candidate. */
function bsc_merchant_center_walk_products( callable $write ): void {
	$page     = 1;
	$per_page = 100;
	$has_more = true;

	while ( $has_more ) {
		$result = wc_get_products(
			array(
				'status'   => 'publish',
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'limit'    => $per_page,
				'paged'    => $page,
				'paginate' => true,
			)
		);

		$products = is_object( $result ) && isset( $result->products ) ? $result->products : array();
		$max_page = is_object( $result ) && isset( $result->max_num_pages ) ? (int) $result->max_num_pages : 1;

		foreach ( $products as $product ) {
			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			if ( $product->is_type( 'variable' ) ) {
				foreach ( $product->get_children() as $child_id ) {
					$variation = wc_get_product( $child_id );
					if ( $variation instanceof WC_Product ) {
						$write( $variation, $product );
					}
				}
				continue;
			}

			$write( $product, null );
		}

		$has_more = $page < $max_page;
		++$page;
	}
}

function bsc_merchant_center_build_feed_xml(): string {
	ob_start();
	echo '<?xml version="1.0" encoding="' . esc_attr( get_option( 'blog_charset' ) ) . "\"?>\n";
	echo '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
	echo "\t<channel>\n";
	bsc_merchant_center_write_tag( 'title', get_bloginfo( 'name' ) . ' - Google Merchant Center' );
	bsc_merchant_center_write_url_tag( 'link', home_url( '/' ) );
	bsc_merchant_center_write_tag( 'description', 'Catalogo de productos BSC para Google Merchant Center.' );
	bsc_merchant_center_walk_products( 'bsc_merchant_center_write_item' );
	echo "\t</channel>\n";
	echo "</rss>\n";

	return (string) ob_get_clean();
}

function bsc_merchant_center_output_feed(): void {
	if ( ! bsc_merchant_center_is_enabled() || ! class_exists( 'WooCommerce' ) ) {
		status_header( 404 );
		exit;
	}

	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}

	$cache_key = bsc_merchant_center_feed_cache_key();
	$xml       = get_transient( $cache_key );
	$cache     = 'hit';

	if ( ! is_string( $xml ) || '' === $xml ) {
		$cache = 'miss';
		$xml   = bsc_merchant_center_build_feed_xml();
		set_transient( $cache_key, $xml, 30 * MINUTE_IN_SECONDS );
	}

	status_header( 200 );
	header( 'Content-Type: application/rss+xml; charset=' . get_option( 'blog_charset' ), true );
	header( 'Cache-Control: public, max-age=900, s-maxage=1800', true );
	header( 'X-BSC-Feed-Cache: ' . $cache, true );
	echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Feed XML is escaped by the writer helpers during generation.
	exit;
}

function bsc_merchant_center_register_feed(): void {
	add_feed( 'bsc-google-merchant', 'bsc_merchant_center_output_feed' );
}
add_action( 'init', 'bsc_merchant_center_register_feed' );
