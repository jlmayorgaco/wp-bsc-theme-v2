<?php
/**
 * Shipping quote by department before checkout (WEB-11).
 *
 * The quote runs the same WooCommerce calculation as checkout (zones, methods,
 * the free-shipping threshold after coupons and the BSC tariff filters) on a
 * throwaway copy of the bag. It needs only a department, optionally a city,
 * and never stores the destination or changes the shopper's cart or session.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/shipping-delivery-window.php';

/** Moment used for delivery dates. Tests fix it through the filter. */
function bsc_shipping_quote_now(): DateTimeImmutable {
	$now = apply_filters( 'bsc_shipping_quote_now', current_datetime() );

	return $now instanceof DateTimeImmutable ? $now : current_datetime();
}

/** Dates without dispatch, as configured in BSC → Configuración. Empty by default. */
function bsc_dispatch_holidays(): array {
	return bsc_dispatch_holidays_from_text( (string) get_option( 'bsc_dispatch_holidays', '' ) );
}

/** Zone key, label and the option holding its configured range. */
function bsc_shipping_quote_zone( string $state, string $city ): array {
	if ( bsc_is_san_andres_destination( $state, $city ) ) {
		return array( 'san_andres', 'San Andrés y Providencia', 'bsc_delivery_days_san_andres' );
	}
	if ( bsc_is_bogota_or_cundinamarca_destination( $state, $city ) ) {
		return array( 'bogota', 'Bogotá y Cundinamarca', 'bsc_delivery_days_bogota' );
	}

	return array( 'national', 'Resto del país', 'bsc_delivery_days_national' );
}

/** Department from the store's list, matched by key or name. Empty when unknown. */
function bsc_shipping_quote_state( string $state ): string {
	$state  = trim( $state );
	$states = function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_states( 'CO' ) : array();
	foreach ( $states as $key => $name ) {
		if ( 0 === strcasecmp( (string) $key, $state ) || 0 === strcasecmp( (string) $name, $state ) ) {
			return (string) $key;
		}
	}

	return '';
}

/** Only an in-stock simple product or a variation can be added to a quote. */
function bsc_shipping_quote_line( int $product_id, int $quantity ): ?array {
	$product = $product_id > 0 ? wc_get_product( $product_id ) : null;
	if ( ! $product instanceof WC_Product || $product->is_type( array( 'variable', 'grouped', 'external' ) ) || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
		return null;
	}
	$parent = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
	$vid    = $product->is_type( 'variation' ) ? $product->get_id() : 0;
	$attrs  = $vid ? (array) $product->get_variation_attributes() : array();

	return array(
		'key'          => WC()->cart->generate_cart_id( $parent, $vid, $attrs ),
		'product_id'   => $parent,
		'variation_id' => $vid,
		'variation'    => $attrs,
		'quantity'     => max( 1, min( 99, $quantity ) ),
		'data'         => $product,
		'data_hash'    => wc_get_cart_item_data_hash( $product ),
	);
}

/**
 * Quote the current bag, optionally with one more product, for a department.
 *
 * @param string $state      Department key or name.
 * @param string $city       Optional city name or DANE code.
 * @param int    $product_id Optional product or variation to add.
 * @param int    $quantity   Units of that product.
 * @return array|WP_Error
 */
function bsc_shipping_quote( string $state, string $city = '', int $product_id = 0, int $quantity = 1 ) {
	if ( ! function_exists( 'WC' ) || ! WC()->cart instanceof WC_Cart || ! WC()->session ) {
		return new WP_Error( 'bsc_quote_unavailable', 'No pudimos calcular el envío. Intenta de nuevo.' );
	}
	$state = bsc_shipping_quote_state( $state );
	if ( '' === $state ) {
		return new WP_Error( 'bsc_quote_destination', 'Elige tu departamento para calcular el envío.' );
	}
	$city  = sanitize_text_field( $city );
	$real  = WC()->cart;
	$lines = $real->get_cart();
	if ( $product_id ) {
		$line = bsc_shipping_quote_line( $product_id, $quantity );
		if ( ! $line ) {
			return new WP_Error( 'bsc_quote_product', 'Este producto no se puede cotizar ahora.' );
		}
		if ( isset( $lines[ $line['key'] ] ) ) {
			$lines[ $line['key'] ]['quantity'] += $line['quantity'];
		} else {
			$lines[ $line['key'] ] = $line;
		}
	}
	if ( empty( $lines ) ) {
		return new WP_Error( 'bsc_quote_empty', 'Agrega un producto para calcular el envío.' );
	}

	$session  = WC()->session;
	$shipping = WC()->shipping();
	$packages = $shipping->packages;
	// In-memory copy of the session: never initialised, so nothing is saved or sent as a cookie.
	$scratch = new class() extends WC_Session_Handler {
		public function bsc_load( WC_Session $from ): void {
			$data = method_exists( $from, 'get_session_data' ) ? (array) $from->get_session_data() : array();
			// Previous rates must not answer for this destination.
			foreach ( array_keys( $data ) as $key ) {
				if ( 0 === strpos( (string) $key, 'shipping_for_package_' ) ) {
					unset( $data[ $key ] );
				}
			}
			$this->_data        = $data;
			$this->_customer_id = $from->get_customer_id();
		}
		public function save_data( $old_session_key = '' ) {}
		public function set_customer_session_cookie( $set ) {}
	};
	$scratch->bsc_load( $session );
	$destination = static function ( array $items ) use ( $state, $city ): array {
		foreach ( $items as $index => $package ) {
			$items[ $index ]['destination'] = array_merge(
				(array) ( $package['destination'] ?? array() ),
				array( 'country' => 'CO', 'state' => $state, 'city' => $city, 'postcode' => '', 'address' => '', 'address_1' => '', 'address_2' => '' )
			);
		}
		return $items;
	};

	add_filter( 'woocommerce_cart_session_initialize', '__return_false' );
	$quote = new WC_Cart();
	remove_filter( 'woocommerce_cart_session_initialize', '__return_false' );
	add_filter( 'woocommerce_cart_shipping_packages', $destination, PHP_INT_MAX );
	add_filter( 'woocommerce_persistent_cart_enabled', '__return_false', PHP_INT_MAX );
	WC()->session = $scratch;
	WC()->cart    = $quote;
	try {
		$quote->set_cart_contents( $lines );
		$quote->set_applied_coupons( $real->get_applied_coupons() );
		$quote->calculate_totals();
		$needs_shipping = $quote->needs_shipping();
		$rated          = ! $needs_shipping;
		foreach ( $needs_shipping ? $shipping->get_packages() : array() as $package ) {
			$rated = ! empty( $package['rates'] );
			if ( ! $rated ) {
				break;
			}
		}
		$cost      = (int) round( (float) $quote->get_shipping_total() + (float) $quote->get_shipping_tax() );
		$subtotal  = bsc_cart_free_shipping_subtotal();
		$coupon    = bsc_cart_has_free_shipping_coupon();
		$total     = (int) round( (float) $quote->get_total( 'edit' ) );
		$backorder = false;
		foreach ( $quote->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof WC_Product || ! $product->is_in_stock() || $product->is_on_backorder( (int) $item['quantity'] ) ) {
				$backorder = true;
			}
		}
	} finally {
		WC()->cart          = $real;
		WC()->session       = $session;
		$shipping->packages = $packages;
		remove_filter( 'woocommerce_cart_shipping_packages', $destination, PHP_INT_MAX );
		remove_filter( 'woocommerce_persistent_cart_enabled', '__return_false', PHP_INT_MAX );
		foreach ( array( 'woocommerce_add_to_cart', 'woocommerce_applied_coupon', 'woocommerce_removed_coupon', 'woocommerce_cart_item_removed', 'woocommerce_cart_item_restored' ) as $hook ) {
			remove_action( $hook, array( $quote, 'calculate_totals' ), 20 );
		}
		remove_action( 'woocommerce_check_cart_items', array( $quote, 'check_cart_items' ), 1 );
		remove_action( 'woocommerce_check_cart_items', array( $quote, 'check_cart_coupons' ), 1 );
		remove_action( 'woocommerce_after_checkout_validation', array( $quote, 'check_customer_coupons' ), 1 );
	}

	if ( ! $rated ) {
		return new WP_Error( 'bsc_quote_no_rate', 'No pudimos calcular el envío a este destino. Intenta de nuevo o escríbenos.' );
	}
	[ $zone, $zone_label, $days_option ] = bsc_shipping_quote_zone( $state, $city );
	$threshold = max( 0, (int) get_option( 'bsc_free_shipping_threshold', 300000 ) );
	$window    = $needs_shipping && ! $backorder
		? bsc_delivery_window( (string) get_option( $days_option, '' ), bsc_shipping_quote_now(), bsc_product_dispatch_cutoff(), bsc_dispatch_holidays() )
		: null;

	return array(
		'state'          => $state,
		'zone'           => $zone,
		'zone_label'     => $zone_label,
		'needs_shipping' => $needs_shipping,
		'cost'           => $cost,
		'free'           => $needs_shipping && 0 === $cost,
		'free_coupon'    => $coupon,
		'subtotal'       => (int) round( $subtotal ),
		'missing'        => $needs_shipping && $cost > 0 && $threshold > 0 && ! $coupon ? max( 0, $threshold - (int) floor( $subtotal ) ) : 0,
		'total'          => $total,
		'backorder'      => $backorder,
		'delivery'       => $window,
	);
}

/** Public answer for the browser: plain text, no address echoed back. */
function bsc_shipping_quote_payload( array $request ): array {
	$quote = bsc_shipping_quote(
		(string) ( $request['bsc_quote_state'] ?? '' ),
		(string) ( $request['bsc_quote_city'] ?? '' ),
		absint( $request['product_id'] ?? 0 ),
		absint( $request['quantity'] ?? 1 ) ?: 1
	);
	if ( is_wp_error( $quote ) ) {
		return array(
			'ok'      => false,
			'code'    => $quote->get_error_code(),
			'message' => $quote->get_error_message(),
		);
	}
	$cost  = $quote['free'] ? 'Envío gratis' : 'Envío ' . bsc_format_cop_shipping_price( $quote['cost'] );
	$lines = array( $quote['zone_label'] . ': ' . $cost );
	if ( $quote['missing'] > 0 ) {
		$lines[] = 'Te faltan ' . bsc_format_cop_shipping_price( $quote['missing'] ) . ' para el envío gratis.';
	}
	$lines[] = 'Total estimado ' . bsc_format_cop_shipping_price( $quote['total'] ) . ', con tu bolsa y cupones aplicados.';
	if ( $quote['delivery'] ) {
		$lines[] = bsc_delivery_window_label( $quote['delivery'] ) . ' (' . ( $quote['delivery']['min_days'] === $quote['delivery']['max_days'] ? $quote['delivery']['min_days'] : $quote['delivery']['min_days'] . '–' . $quote['delivery']['max_days'] ) . ' días hábiles después del despacho).';
	} elseif ( $quote['backorder'] ) {
		$lines[] = 'Tu bolsa incluye productos por encargo: confirmamos la fecha antes de despachar.';
	}

	return array(
		'ok'       => true,
		'zone'     => $quote['zone'],
		'cost'     => $quote['cost'],
		'free'     => $quote['free'],
		'total'    => $quote['total'],
		'delivery' => $quote['delivery'] ? array( 'from' => $quote['delivery']['from'], 'to' => $quote['delivery']['to'] ) : null,
		'lines'    => $lines,
	);
}

add_action( 'wp_ajax_bsc_shipping_quote', 'bsc_shipping_quote_ajax' );
add_action( 'wp_ajax_nopriv_bsc_shipping_quote', 'bsc_shipping_quote_ajax' );
function bsc_shipping_quote_ajax(): void {
	check_ajax_referer( 'bsc_ajax_action', 'nonce' );
	if ( function_exists( 'bsc_rate_limit' ) ) {
		bsc_rate_limit( 'shipping_quote', 30, MINUTE_IN_SECONDS );
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
	$payload = bsc_shipping_quote_payload( wp_unslash( $_POST ) );
	if ( $payload['ok'] ) {
		wp_send_json_success( $payload );
	}
	wp_send_json_error( $payload, 'bsc_quote_destination' === $payload['code'] ? 400 : 503 );
}
