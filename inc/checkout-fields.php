<?php
/**
 * Checkout contact phone and unambiguous city names.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/**
 * Return a Colombian phone as ten digits, or an empty string when it is not valid.
 *
 * Mobile numbers start with 3 and landlines with 60, both with ten digits after the
 * optional +57 prefix.
 */
function bsc_normalize_checkout_phone( string $phone ): string {
	$phone = trim( $phone );
	if ( ! preg_match( '/^(?:\+57[ \x{00a0}.-]*)?[0-9() \x{00a0}.-]+$/uD', $phone ) ) {
		return '';
	}
	$digits = preg_replace( '/\D+/', '', $phone ) ?? '';
	if ( 12 === strlen( $digits ) && 0 === strpos( $digits, '57' ) ) {
		$digits = substr( $digits, 2 );
	}

	return preg_match( '/^(?:3\d{9}|60\d{8})$/D', $digits ) ? $digits : '';
}

add_filter( 'woocommerce_checkout_fields', 'bsc_require_checkout_phone', 30 );
function bsc_require_checkout_phone( array $fields ): array {
	if ( ! isset( $fields['billing']['billing_phone'] ) ) {
		return $fields;
	}

	$phone                     = &$fields['billing']['billing_phone'];
	$phone['label']            = 'Celular';
	$phone['required']         = true;
	$phone['type']             = 'tel';
	$phone['validate']         = array( 'phone' );
	$phone['autocomplete']     = 'tel';
	$phone['description']      = 'Celular de 10 dígitos. Lo usamos para coordinar la entrega.';
	$phone['custom_attributes'] = array_merge(
		(array) ( $phone['custom_attributes'] ?? array() ),
		array(
			'inputmode' => 'tel',
			'maxlength' => '20',
		)
	);
	unset( $phone );

	return $fields;
}

// Store one format whatever the customer typed.
add_filter( 'woocommerce_process_checkout_field_billing_phone', 'bsc_process_checkout_phone' );
function bsc_process_checkout_phone( $value ) {
	$normalized = bsc_normalize_checkout_phone( (string) $value );
	return '' !== $normalized ? $normalized : $value;
}

// WooCommerce renders error data as notice attributes. Never copy address or message text.
add_action( 'woocommerce_after_checkout_validation', 'bsc_mark_shipping_error', 30, 2 );
function bsc_mark_shipping_error( array $posted, WP_Error $errors ): void {
	if ( ! $errors->get_error_messages( 'shipping' ) ) {
		return;
	}
	$data = $errors->get_error_data( 'shipping' ) ?? array();
	if ( is_array( $data ) ) {
		$data['bsc-checkout-stage'] = 'shipping';
		$errors->add_data( $data, 'shipping' );
	}
}

add_action( 'woocommerce_after_checkout_validation', 'bsc_validate_checkout_phone', 10, 2 );
function bsc_validate_checkout_phone( array $data, WP_Error $errors ): void {
	$phone = trim( (string) ( $data['billing_phone'] ?? '' ) );

	// WooCommerce already reports an empty required field.
	if ( '' === $phone ) {
		if ( ! $errors->get_error_message( 'billing_phone_required' ) ) {
			$errors->add( 'billing_phone_required', '<strong>Celular</strong> es obligatorio para coordinar la entrega.', array( 'id' => 'billing_phone' ) );
		}
		return;
	}

	if ( '' === bsc_normalize_checkout_phone( $phone ) ) {
		$errors->remove( 'billing_phone_validation' );
		$errors->add( 'billing_phone_validation', 'Escribe tu <strong>celular de 10 dígitos</strong>, por ejemplo 300 123 4567.', array( 'id' => 'billing_phone' ) );
	}
}

/**
 * Name shown for a city option.
 *
 * The city plugin lists DANE populated places beside municipalities. A code that does not
 * end in 000 belongs to the municipality with the same first five digits, so its name gains
 * that municipality: CARTAGENA (C/MARCA) becomes CARTAGENA, ZIPACON (C/MARCA). Stored values
 * keep the plugin label, because orders and shipping rates resolve cities by code.
 */
function bsc_checkout_city_display_label( string $code, string $label, array $state_cities ): string {
	if ( ! preg_match( '/^(\d{5})(\d{3})$/D', $code, $parts ) || '000' === $parts[2] ) {
		return $label;
	}

	$municipality = (string) ( $state_cities[ $parts[1] . '000' ] ?? '' );
	if ( '' === $municipality || $municipality === $label ) {
		return $label;
	}

	$name = trim( (string) preg_replace( '/\s*\([^()]+\)$/', '', $label ) );
	return '' !== $name ? $name . ', ' . $municipality : $label;
}

/** Apply display names to one department's cities. */
function bsc_checkout_city_display_labels( array $state_cities ): array {
	$labels = array();
	foreach ( $state_cities as $code => $label ) {
		$labels[ $code ] = bsc_checkout_city_display_label( (string) $code, (string) $label, $state_cities );
	}

	return $labels;
}

// The plugin script rebuilds the list in the browser with its own names and English text.
add_action( 'wp_enqueue_scripts', 'bsc_localize_checkout_city_script', 20 );
function bsc_localize_checkout_city_script(): void {
	if ( ! wp_script_is( 'wc-city-select', 'enqueued' ) || ! function_exists( 'bsc_get_colombia_shipping_places' ) ) {
		return;
	}

	$places = array( 'CO' => bsc_get_colombia_shipping_places() );
	if ( empty( $places['CO'] ) ) {
		return;
	}

	foreach ( $places['CO'] as $state => $cities ) {
		if ( is_array( $cities ) ) {
			$places['CO'][ $state ] = bsc_checkout_city_display_labels( $cities );
		}
	}

	// A second localization of the same object replaces the plugin's values.
	wp_localize_script(
		'wc-city-select',
		'wc_city_select_params',
		array(
			'cities'                => wp_json_encode( $places ),
			'i18n_select_city_text' => esc_attr( 'Selecciona una ciudad…' ),
		)
	);
}
