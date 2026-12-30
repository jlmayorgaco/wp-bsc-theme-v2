<?php
/** One source for the selectable BSC presentations, their landing links and Google offers. */
defined( 'ABSPATH' ) || exit;

/** Only public, stocked combinations. Never use the price or label from the request. */
function bsc_shopping_choices( WC_Product $product ): array {
	if ( ! $product->is_type( 'simple' ) || ! function_exists( 'bsc_get_product_variant_matrix_public_data' )
		|| ! $product->is_in_stock() || ! $product->is_purchasable() ) {
		return array();
	}
	$rows = bsc_get_product_variant_matrix_public_data( $product->get_id() );
	if ( ! $rows ) {
		return array();
	}

	$codes   = (array) $product->get_meta( '_bsc_shopping_codes', true );
	$choices = array();
	$multi   = bsc_product_needs_option_identifiers( $product );
	$colors  = (bool) array_filter( array_column( $rows, 'color_name' ), 'strlen' );
	$sizes   = (bool) array_filter( array_column( $rows, 'size_name' ), 'strlen' );
	foreach ( $rows as $row ) {
		$key = $row['key'];
		if ( ! preg_match( '/^[a-f0-9]{16}$/D', $key ) || ( $colors && '' === $row['color_name'] )
			|| ( $sizes && '' === $row['size_name'] ) || ( ! $sizes && ! $colors ) ) {
			continue;
		}
		$raw = '' === $row['price'] ? $product->get_price() : $row['price'];
		if ( ! is_numeric( $raw ) || (float) $raw <= 0 ) {
			continue;
		}
		$price   = (float) wc_get_price_to_display( $product, array( 'price' => (float) $raw ) );
		$regular = '' !== $row['regular_price']
			? (float) wc_get_price_to_display( $product, array( 'price' => (float) $row['regular_price'] ) )
			: $price;
		$label = implode( ' · ', array_filter( array( $row['color_name'], $row['size_name'] ), 'strlen' ) );
		$id    = 'BSC-' . $product->get_id() . '-' . $key;
		$gtin  = bsc_seo_valid_gtin( (string) ( $codes[ $key ]['gtin'] ?? '' ) );
		$mpn   = sanitize_text_field( (string) ( $codes[ $key ]['mpn'] ?? '' ) );
		if ( ! $multi && ! $gtin && ! $mpn ) {
			$parent = bsc_seo_get_product_identifier( $product );
			$gtin   = $parent['gtin'];
			$mpn    = $parent['mpn'];
		}
		$choices[ $key ] = array(
			'id'            => $id,
			'key'           => $key,
			'url'           => add_query_arg( 'bsc_option', $key, $product->get_permalink() ),
			'label'         => $label,
			'color'         => $row['color_name'],
			'hex'           => $row['color_hex'],
			'size'          => $row['size_name'],
			'price'         => $price,
			'regular_price' => $regular,
			'sale_price'    => $regular > $price ? $price : 0,
			'gtin'          => $gtin,
			'mpn'           => $mpn,
		);
	}
	return $choices;
}

function bsc_shopping_selected( WC_Product $product ): ?array {
	$key = $_GET['bsc_option'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only exact lookup.
	if ( ! is_string( $key ) || ! preg_match( '/^[a-f0-9]{16}$/D', $key ) ) {
		return null;
	}
	return bsc_shopping_choices( $product )[ $key ] ?? null;
}

/** Each Product has its own purchasable URL, SKU, attributes, and Offer. */
function bsc_shopping_schema( WC_Product $product, array $base ): array {
	$choices = bsc_shopping_choices( $product );
	if ( ! $choices && isset( $base['offers'] ) && $product->is_type( 'simple' ) && function_exists( 'bsc_get_product_variant_matrix' )
		&& bsc_get_product_variant_matrix( $product->get_id(), true ) ) {
		$base['offers']['availability'] = 'https://schema.org/OutOfStock';
	}
	if ( ! $choices || empty( $base['offers'] ) ) {
		return $base;
	}
	$variants = array();
	foreach ( $choices as $choice ) {
		$child = $base;
		unset( $child['@context'], $child['aggregateRating'], $child['gtin'], $child['mpn'], $child['offers']['priceValidUntil'] );
		$child['@id']            = $choice['url'] . '#product';
		$child['url']            = $choice['url'];
		$child['sku']            = $choice['id'];
		$child['name']           = $base['name'] . ' - ' . $choice['label'];
		$child['offers']['name'] = $child['name'];
		$child['offers']['@id']  = $choice['url'] . '#offer';
		$child['offers']['url']  = $choice['url'];
		$child['offers']['price'] = wc_format_decimal( $choice['price'], wc_get_price_decimals() );
		$child['offers'] = bsc_seo_add_offer_policies( $child['offers'] );
		foreach ( array( 'color', 'size', 'gtin', 'mpn' ) as $attr ) {
			if ( '' !== $choice[ $attr ] ) {
				$child[ $attr ] = $choice[ $attr ];
			}
		}
		$variants[] = $child;
	}
	if ( 1 === count( $variants ) ) {
		return array( '@context' => $base['@context'] ) + $variants[0] + array_intersect_key( $base, array( 'aggregateRating' => true ) );
	}
	unset( $base['offers'], $base['sku'], $base['gtin'], $base['mpn'] );
	$base['@type']          = 'ProductGroup';
	$base['productGroupID'] = bsc_merchant_center_get_item_id( $product );
	$base['variesBy']       = array();
	foreach ( array( 'color', 'size' ) as $field ) {
		if ( count( array_unique( array_column( $choices, $field ) ) ) > 1 ) {
			$base['variesBy'][] = 'https://schema.org/' . $field;
		}
	}
	$base['hasVariant'] = $variants;
	return $base;
}

/** Keep manufacturer identifiers outside the stock matrix, keyed by the stable combination. */
add_action( 'woocommerce_product_options_inventory_product_data', static function (): void {
	global $product_object;
	if ( ! $product_object instanceof WC_Product || ! $product_object->is_type( 'simple' )
		|| ! current_user_can( 'edit_post', $product_object->get_id() ) || ! bsc_product_needs_option_identifiers( $product_object ) ) {
		return;
	}
	$saved = (array) $product_object->get_meta( '_bsc_shopping_codes', true );
	echo '<div class="options_group"><p><strong>Google Shopping · Presentaciones</strong><br>Usa únicamente los códigos del fabricante. Deja en blanco los pendientes. Guarda primero los cambios de tonos y tamaños.</p>';
	foreach ( bsc_get_product_variant_matrix( $product_object->get_id(), true ) as $row ) {
		$key   = $row['key'];
		$label = implode( ' · ', array_filter( array( $row['color_name'], $row['size_name'] ), 'strlen' ) );
		foreach ( array( 'gtin', 'mpn' ) as $type ) {
			woocommerce_wp_text_input( array(
				'id'    => 'bsc_code_' . $type . '_' . $key,
				'name'  => 'bsc_shopping_codes[' . $key . '][' . $type . ']',
				'value' => $saved[ $key ][ $type ] ?? '',
				'label' => strtoupper( $type ) . ' · ' . $label,
			) );
		}
	}
	echo '</div>';
} );

// WooCommerce verifies its edit-product nonce before this action. An incomplete form must never clear unseen rows.
add_action( 'woocommerce_admin_process_product_object', static function ( WC_Product $product ): void {
	if ( ! $product->is_type( 'simple' ) || ! current_user_can( 'edit_post', $product->get_id() )
		|| ! isset( $_POST['bsc_shopping_codes'] ) || ! is_array( $_POST['bsc_shopping_codes'] ) ) {
		return;
	}
	$input = wp_unslash( $_POST['bsc_shopping_codes'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- See above.
	$codes = (array) $product->get_meta( '_bsc_shopping_codes', true );
	foreach ( bsc_get_product_variant_matrix( $product->get_id(), true ) as $row ) {
		$key = $row['key'];
		$new = $input[ $key ] ?? null;
		if ( ! is_string( $new['gtin'] ?? null ) || ! is_string( $new['mpn'] ?? null ) ) {
			continue;
		}
		$gtin = bsc_seo_valid_gtin( $new['gtin'] );
		$mpn  = sanitize_text_field( $new['mpn'] );
		if ( ( '' !== trim( $new['gtin'] ) && '' === $gtin ) || mb_strlen( $mpn ) > 70 ) {
			WC_Admin_Meta_Boxes::add_error( 'Revisa el GTIN o MPN de ' . esc_html( trim( $row['color_name'] . ' ' . $row['size_name'] ) ) . '. Se conservaron los códigos anteriores.' );
			continue;
		}
		if ( '' === $gtin && '' === $mpn ) {
			unset( $codes[ $key ] );
		} else {
			$codes[ $key ] = array( 'gtin' => $gtin, 'mpn' => $mpn );
		}
	}
	$identifiers = array_filter( array_column( $codes, 'gtin' ), 'strlen' );
	if ( count( array_unique( $identifiers ) ) !== count( $identifiers ) ) {
		WC_Admin_Meta_Boxes::add_error( 'Hay un GTIN repetido entre presentaciones. Revisa los códigos. Se conservan los anteriores.' );
		return;
	}
	$product->update_meta_data( '_bsc_shopping_codes', $codes );
} );
