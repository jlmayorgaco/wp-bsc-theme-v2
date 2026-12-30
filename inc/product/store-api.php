<?php
/** Public product data and WooCommerce entry points for BSC tone and size choices. */
defined( 'ABSPATH' ) || exit;

/**
 * The Store API models BSC options as simple products. Mirror the purchasable starting price
 * without changing the saved parent price, native variations, order totals or tax calculations.
 */
function bsc_store_api_product_card( array $item ): array {
	if ( empty( $item['id'] ) || 'simple' !== ( $item['type'] ?? '' ) ) {
		return $item;
	}
	$cover = $item['images'][0] ?? null;
	if ( is_object( $cover ) && '' === trim( (string) ( $cover->alt ?? '' ) ) && ! empty( $item['name'] ) ) {
		$cover->alt = html_entity_decode( wp_strip_all_tags( $item['name'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
	$id = (int) $item['id'];
	if ( ! bsc_get_product_variant_matrix( $id, true ) ) {
		return $item;
	}
	$product = wc_get_product( $id );
	if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() || post_password_required( $id ) ) {
		return $item;
	}
	$item['has_options'] = true;
	if ( isset( $item['add_to_cart'] ) && is_object( $item['add_to_cart'] ) ) {
		$item['add_to_cart']->url         = $product->get_permalink();
		$item['add_to_cart']->text        = 'Ver opciones';
		$item['add_to_cart']->single_text = 'Elegir opción';
		$item['add_to_cart']->description = 'Elige una opción de ' . wp_strip_all_tags( $product->get_name() );
	}
	$option = bsc_get_product_lowest_available_price( $product );
	if ( ! $option ) {
		$item['is_in_stock'] = false;
		return $item;
	}
	$prices = $item['prices'] ?? null;
	if ( ! is_object( $prices ) || ! isset( $prices->currency_minor_unit ) || get_woocommerce_currency() !== ( $prices->currency_code ?? '' ) ) {
		return $item;
	}
	$precision = (int) $prices->currency_minor_unit;
	$price     = (float) $option['price'];
	$regular   = max( $price, (float) $option['regular_price'] );
	$prices->price         = str_replace( '.', '', number_format( $price, $precision, '.', '' ) );
	$prices->regular_price = str_replace( '.', '', number_format( $regular, $precision, '.', '' ) );
	$prices->sale_price    = $prices->price;
	$item['on_sale']       = $regular > $price;
	$item['price_html']    = bsc_format_product_available_price_html( $option );
	return $item;
}

function bsc_store_api_product_response( $response, $handler, WP_REST_Request $request ) {
	$path = $request->get_route();
	if ( 'GET' !== $request->get_method() || ! preg_match( '~^/wc/store(?:/v1)?/products(?:/[^/]+)?/?$~D', $path )
		|| ! $response instanceof WP_REST_Response || 200 !== $response->get_status() ) {
		return $response;
	}
	$data = $response->get_data();
	if ( is_array( $data ) && isset( $data['id'], $data['prices'] ) ) {
		$response->set_data( bsc_store_api_product_card( $data ) );
	} elseif ( is_array( $data ) && str_ends_with( rtrim( $path, '/' ), '/products' ) && isset( $data[0] ) ) {
		$response->set_data( array_map( 'bsc_store_api_product_card', $data ) );
	}
	return $response;
}
add_filter( 'rest_request_after_callbacks', 'bsc_store_api_product_response', 20, 3 );

/** A cart saved before a price or stock change must be checked against the current choice. */
function bsc_cart_option_error( int $product_id, array $line, int $quantity ): string {
	$key = (string) ( $line['bsc_product_variant_key'] ?? '' );
	if ( '' === $key ) {
		return bsc_get_product_variant_matrix( $product_id, true ) ? 'Elige una opción en la ficha del producto.' : '';
	}
	$row = bsc_find_product_variant_matrix_row( $product_id, $key );
	if ( ! $row || $key !== $row['key'] || ! bsc_product_variant_is_publicly_available( $row ) ) {
		return 'La opción elegida ya no está disponible.';
	}
	if ( $quantity > bsc_product_variant_stock_total( $row ) ) {
		return 'Quedan menos unidades de la opción elegida. Reduce la cantidad en la bolsa.';
	}
	$price = bsc_product_variant_effective_price( $row );
	$saved = (string) ( $line['bsc_product_variant_price'] ?? ( $line['bsc_product_options']['price'] ?? '' ) );
	if ( ( '' === $price ) !== ( '' === $saved ) || (float) $price !== (float) $saved ) {
		return 'El precio de esta opción cambió. Retírala de la bolsa y vuelve a elegirla para ver el precio actual.';
	}
	return '';
}

// Native form links and Store API requests can lack the choice already required by BSC's AJAX flow.
function bsc_validate_native_cart_option( $valid, $product_id, $quantity, $variation_id = 0, $attributes = array(), $data = array() ): bool {
	if ( ! $valid || $variation_id ) {
		return (bool) $valid;
	}
	$error = bsc_cart_option_error( (int) $product_id, (array) $data, (int) $quantity );
	if ( '' !== $error ) {
		wc_add_notice( $error, 'error' );
		return false;
	}
	return true;
}
add_filter( 'woocommerce_add_to_cart_validation', 'bsc_validate_native_cart_option', 15, 6 );

function bsc_check_current_cart_options(): void {
	if ( ! WC()->cart ) {
		return;
	}
	foreach ( WC()->cart->get_cart() as $line ) {
		if ( ! empty( $line['variation_id'] ) || ! empty( $line['bsc_workshop_slot'] ) || empty( $line['product_id'] ) ) {
			continue;
		}
		$id    = (int) $line['product_id'];
		$error = bsc_cart_option_error( $id, $line, (int) $line['quantity'] );
		if ( '' !== $error ) {
			$notice = sprintf( '<a href="%s">%s</a>. %s', esc_url( get_permalink( $id ) ), esc_html( get_the_title( $id ) ), esc_html( $error ) );
			if ( ! wc_has_notice( $notice, 'error' ) ) {
				wc_add_notice( $notice, 'error' );
			}
		}
	}
}
add_action( 'woocommerce_check_cart_items', 'bsc_check_current_cart_options' );
