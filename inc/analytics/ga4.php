<?php
/**
 * GA4 ecommerce data layer integration.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

function bsc_ga4_get_measurement_id(): string {
	$from_constant  = defined( 'BSC_GA4_MEASUREMENT_ID' ) ? (string) BSC_GA4_MEASUREMENT_ID : '';
	$measurement_id = $from_constant !== ''
		? $from_constant
		: (string) get_option( 'bsc_ga4_measurement_id', '' );

	return preg_match( '/^G-[A-Z0-9]+$/', $measurement_id ) ? $measurement_id : '';
}

function bsc_ga4_consent_required(): bool {
	return defined( 'BSC_GA4_REQUIRE_CONSENT' ) ? (bool) BSC_GA4_REQUIRE_CONSENT : true;
}

function bsc_ga4_consent_state(): string {
	$value = $_COOKIE['bsc_analytics_consent'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Accept only literal preference values.
	if ( in_array( $value, array( 'granted', 'denied' ), true ) ) {
		return $value;
	}
	return bsc_ga4_consent_required() ? 'unknown' : 'granted';
}

function bsc_ga4_has_consent(): bool {
	return 'granted' === bsc_ga4_consent_state();
}

function bsc_ga4_get_product_item( WC_Product $product, int $quantity = 1, int $index = 0 ): array {
	$terms      = get_the_terms( $product->get_id(), 'product_cat' );
	$categories = array();
	$brand      = '';

	if ( $terms && ! is_wp_error( $terms ) ) {
		foreach ( $terms as $term ) {
			if ( ! $term instanceof WP_Term || ( function_exists( 'bsc_search_is_excluded_category_term' ) && bsc_search_is_excluded_category_term( $term ) ) ) {
				continue;
			}

			if ( false !== strpos( $term->slug, '-marca' ) && '' === $brand ) {
				$brand = $term->name;
			} elseif ( count( $categories ) < 5 ) {
				$categories[] = $term->name;
			}
		}
	}

	$item = array(
		'item_id'   => $product->get_sku() ?: (string) $product->get_id(),
		'item_name' => wp_strip_all_tags( $product->get_name() ),
		'price'     => (float) wc_get_price_to_display( $product ),
		'quantity'  => max( 1, $quantity ),
		'index'     => max( 0, $index ),
	);

	if ( $product->get_meta( '_bsc_workshop_id' ) ) {
		$categories = array( 'Talleres' );
	}
	if ( $brand !== '' ) {
		$item['item_brand'] = $brand;
	}

	foreach ( $categories as $category_index => $category_name ) {
		$key          = 0 === $category_index ? 'item_category' : 'item_category' . ( $category_index + 1 );
		$item[ $key ] = $category_name;
	}

	return $item;
}

function bsc_ga4_get_cart_items(): array {
	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		return array();
	}

	$items = array();
	$index = 0;

	foreach ( WC()->cart->get_cart() as $cart_key => $cart_item ) {
		$product = $cart_item['data'] ?? null;
		if ( $product instanceof WC_Product ) {
			$item = bsc_ga4_get_product_item( $product, (int) ( $cart_item['quantity'] ?? 1 ), $index++ );
			$list = function_exists( 'bsc_product_list_for_line' ) ? bsc_product_list_for_line( (string) $cart_key, (int) ( $cart_item['product_id'] ?? 0 ) ) : '';
			if ( $list ) {
				$item['item_list_id'] = $list;
			}
			if ( ! empty( $cart_item['bsc_workshop_slot'] ) ) {
				$item['item_variant'] = (string) $cart_item['bsc_workshop_slot'];
			} elseif ( ! empty( $cart_item['bsc_product_variant_key'] ) ) {
				$item['item_variant'] = sanitize_key( (string) $cart_item['bsc_product_variant_key'] );
			}
			if ( isset( $cart_item['line_total'] ) ) {
				$item['price'] = (float) $cart_item['line_total'] / $item['quantity'];
			}
			$items[] = $item;
		}
	}

	return $items;
}

function bsc_ga4_items_value( array $items ): float {
	return round( array_sum( array_map( static fn( array $item ): float => $item['price'] * $item['quantity'], $items ) ), wc_get_price_decimals() );
}

function bsc_ga4_order_items( WC_Abstract_Order $order, ?WC_Order $parent = null ): array {
	$items = array();
	$originals = $order instanceof WC_Order_Refund && $parent && $parent->get_id() === $order->get_parent_id()
		? $parent->get_items() : array();
	foreach ( $order->get_items() as $item ) {
		$quantity = abs( (int) $item->get_quantity() );
		if ( 0 === $quantity ) {
			continue;
		}
		$product = $item->get_product();
		$params = $product instanceof WC_Product ? bsc_ga4_get_product_item( $product, $quantity, count( $items ) ) : array(
			'item_id'   => (string) ( $item->get_variation_id() ?: $item->get_product_id() ),
			'quantity'  => $quantity,
		);
		// WooCommerce may keep only the original line reference on the refund. Never infer the
		// option from a matching SKU, since that same SKU may occur on several lines.
		$source = $originals ? ( $originals[ absint( $item->get_meta( '_refunded_item_id' ) ) ] ?? null ) : null;
		if ( ! $source || $source->get_product_id() !== $item->get_product_id() || $source->get_variation_id() !== $item->get_variation_id() ) {
			$source = $item;
		}
		$slot    = $source->get_meta( '_bsc_workshop_slot' );
		$variant = $source->get_meta( '_bsc_product_variant_key' );
		$list    = $source->get_meta( '_bsc_item_list_id' );
		if ( in_array( $list, array( 'catalog', 'skin_guide', 'sold_out_alternatives' ), true ) ) {
			$params['item_list_id'] = $list;
		}
		if ( $slot ) {
			$params['item_variant'] = (string) $slot;
			$params['item_category'] = 'Talleres';
		} elseif ( $variant ) {
			$params['item_variant'] = sanitize_key( (string) $variant );
		}
		// Use only the catalog name. An edited order line may include customer notes.
		$params['price']     = abs( (float) $item->get_total() ) / $quantity;
		$items[] = $params;
	}
	return $items;
}

function bsc_ga4_get_order_payload( WC_Order $order ): array {
	$items = bsc_ga4_order_items( $order );
	return array(
		'transaction_id' => (string) $order->get_order_number(),
		'value'          => bsc_ga4_items_value( $items ),
		'tax'            => (float) $order->get_total_tax(),
		'shipping'       => (float) $order->get_shipping_total(),
		'currency'       => $order->get_currency(),
		'items'          => $items,
	);
}

function bsc_ga4_refund_payload( WC_Order $order, WC_Order_Refund $refund ): array {
	$tax      = abs( (float) $refund->get_total_tax() );
	$shipping = abs( (float) $refund->get_shipping_total() );
	$params   = array(
		'transaction_id' => (string) $order->get_order_number(),
		'value'          => round( max( 0, (float) $refund->get_amount() - $tax - $shipping ), wc_get_price_decimals() ),
		'tax'            => $tax,
		'shipping'       => $shipping,
		'currency'       => $order->get_currency(),
	);
	$items = bsc_ga4_order_items( $refund, $order );
	if ( $items ) {
		$params['items'] = $items;
	}
	return $params;
}

function bsc_ga4_order_from_confirmation(): ?WC_Order {
	$id  = apply_filters( 'woocommerce_thankyou_order_id', absint( get_query_var( 'order-received' ) ) );
	$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The order key authorizes the confirmation.
	if ( ! $id || '' === $key ) {
		return null;
	}
	$order = wc_get_order( $id );
	return $order instanceof WC_Order && hash_equals( $order->get_order_key(), $key ) ? $order : null;
}

function bsc_ga4_checkout_data(): array {
	$items = bsc_ga4_get_cart_items();
	$tiers = array();
	$physical = $items && WC()->cart->needs_shipping();
	// A Colombian quote is ready with department, city and a selected rate. WooCommerce's
	// full-address flag can still be false while optional address fields are empty.
	if ( $physical && bsc_checkout_destination_is_complete( bsc_get_checkout_shipping_destination() ) ) {
		$chosen = (array) WC()->session?->get( 'chosen_shipping_methods', array() );
		foreach ( WC()->shipping()->get_packages() as $index => $package ) {
			$rate = $package['rates'][ $chosen[ $index ] ?? '' ] ?? null;
			if ( ! $rate instanceof WC_Shipping_Rate ) {
				$tiers = array();
				break;
			}
			$tiers[] = wp_strip_all_tags( $rate->get_label() );
		}
	}
	return array(
		'ecommerce'     => array(
			'currency' => get_woocommerce_currency(),
			'value'    => bsc_ga4_items_value( $items ),
			'items'    => $items,
		),
		'cart'          => md5( wp_json_encode( array_map( static fn( array $item ): array => array( $item['item_id'], $item['quantity'], $item['item_variant'] ?? '', $item['price'] ), $items ) ) ),
		'shipping_tier' => implode( ' / ', array_unique( $tiers ) ),
		'shipping_state' => $tiers ? ( (float) WC()->cart->get_shipping_total() > 0 ? 'charged' : 'free' ) : ( $physical ? 'pending' : '' ),
	);
}

function bsc_ga4_json_tag( string $id, array $data ): string {
	return wp_get_inline_script_tag(
		wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ),
		array( 'type' => 'application/json', 'id' => $id )
	);
}

function bsc_ga4_checkout_fragment( array $fragments ): array {
	$fragments['#bsc-ga4-checkout'] = bsc_ga4_json_tag( 'bsc-ga4-checkout', bsc_ga4_checkout_data() );
	return $fragments;
}
add_filter( 'woocommerce_update_order_review_fragments', 'bsc_ga4_checkout_fragment' );

/** Match the cards just rendered, including price and rank after a filter change. */
function bsc_ga4_catalog_list( bool $search = false ): array {
	$items = array();
	foreach ( bsc_catalog_visible_items() as $index => $card ) {
		if ( ! empty( $card['product_id'] ) ) {
			$item = array(
				'item_id'   => $card['sku'] ?: (string) $card['product_id'],
				'item_name' => $card['name'],
				'price'     => $card['price'],
				'quantity'  => 1,
				'index'     => $index,
			);
			if ( $card['brand'] ) {
				$item['item_brand'] = $card['brand'];
			}
			foreach ( $card['categories'] as $i => $category ) {
				$item[ 0 === $i ? 'item_category' : 'item_category' . ( $i + 1 ) ] = $category;
			}
			$items[] = $item;
		}
	}

	return $items ? array(
		'currency'       => get_woocommerce_currency(),
		'item_list_id'   => $search ? 'search_results' : 'catalog',
		'item_list_name' => $search ? 'Search results' : 'Catalog',
		'items'          => $items,
	) : array();
}

function bsc_ga4_output_page_events(): void {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	$event_name = '';
	$params     = array();
	$dedupe_key = '';

	if ( is_product() ) {
		$product = wc_get_product( get_the_ID() );
		if ( $product instanceof WC_Product ) {
			$event_name = 'view_item';
			$item = bsc_ga4_get_product_item( $product );
			$choice = bsc_shopping_selected( $product );
			$item['price'] = $choice ? $choice['price'] : (float) bsc_storefront_price_amount( $product );
			if ( $choice ) {
				$item['item_variant'] = $choice['key'];
			}
			$params     = array(
				'currency' => get_woocommerce_currency(),
				'value'    => $item['price'],
				'items'    => array( $item ),
			);
		}
	} elseif ( is_cart() ) {
		$items = bsc_ga4_get_cart_items();
		if ( ! empty( $items ) ) {
			$event_name = 'view_cart';
			$params     = array(
				'currency' => get_woocommerce_currency(),
				'value'    => bsc_ga4_items_value( $items ),
				'items'    => $items,
			);
		}
	} elseif ( is_wc_endpoint_url( 'order-received' ) ) {
		$order = bsc_ga4_has_consent() ? bsc_ga4_order_from_confirmation() : null;
		if ( $order && bsc_ga4_purchase_trackable( $order ) && ! $order->get_meta( BSC_GA4_DELIVERED, true ) ) {
			if ( $order->get_meta( BSC_GA4_PENDING, true ) ) {
				bsc_ga4_complete_wompi_context( $order );
			}
			if ( bsc_ga4_server_context( $order ) && bsc_ga4_queue_event( 'purchase', $order->get_id() ) ) {
				return;
			}
			if ( ! bsc_ga4_allow_browser_purchase( $order ) ) {
				return;
			}
			$event_name = 'purchase';
			$params     = bsc_ga4_get_order_payload( $order );
			$dedupe_key = 'bsc_ga4_paid_purchase_' . $order->get_id();
		}
	} elseif ( is_checkout() && ! is_wc_endpoint_url( 'order-pay' ) && ! is_wc_endpoint_url( 'cancelled' ) ) {
		echo bsc_ga4_json_tag( 'bsc-ga4-checkout', bsc_ga4_checkout_data() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encoded JSON from WordPress's inline script helper.
		return;
	} elseif ( is_shop() || is_product_category() || is_search() ) {
		$event_name = 'view_item_list';
		$params     = bsc_ga4_catalog_list( is_search() );
	}

	if ( '' === $event_name || empty( $params ) ) {
		return;
	}

	echo bsc_ga4_json_tag(
		'bsc-ga4-page',
		array( 'event' => $event_name, 'ecommerce' => $params, 'key' => $dedupe_key )
	); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encoded JSON from WordPress's inline script helper.
}
add_action( 'wp_footer', 'bsc_ga4_output_page_events', 15 );

function bsc_ga4_localize_cart_data( array $data = array() ): array {
	$data['currency'] = get_woocommerce_currency();
	return $data;
}
