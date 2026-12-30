<?php
defined( 'ABSPATH' ) || exit;


add_action( 'wp_ajax_bsc_reload_city_fields', 'bsc_reload_city_fields' );
add_action( 'wp_ajax_nopriv_bsc_reload_city_fields', 'bsc_reload_city_fields' );

function bsc_reload_city_fields() {
	check_ajax_referer( 'bsc_ajax_action', 'nonce' );
	if ( function_exists( 'bsc_rate_limit' ) ) {
		bsc_rate_limit( 'checkout_city_reload', 45, MINUTE_IN_SECONDS );
	}

	$checkout = WC()->checkout();
	$fields   = $checkout->get_checkout_fields();
	$state    = isset( $_POST['billing_state'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_state'] ) ) : '';
	$country  = isset( $_POST['billing_country'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_country'] ) ) : 'CO';
	$country  = $country ?: 'CO';

	// The Colombia city plugin reads these through WC_Checkout::get_value().
	$_POST['billing_country'] = sanitize_text_field( $country );
	$_POST['billing_state']   = sanitize_text_field( $state );

	$html = bsc_render_checkout_city_field(
		'billing_city',
		$fields['billing']['billing_city'],
		$country,
		$state
	);

	wp_send_json_success( array( 'html' => $html ) );
}

function bsc_render_checkout_city_field( string $key, array $field, string $country, string $state, string $value = '' ): string {
	$field['label'] = 'Selecciona una ciudad';
	$field['custom_attributes']['aria-label'] = $field['label'];
	$cities = bsc_get_checkout_cities_for_state( $country, $state );

	if ( empty( $cities ) ) {
		ob_start();
		woocommerce_form_field( $key, $field, $value );
		return ob_get_clean();
	}

	$field_id      = $field['id'] ?? $key;
	$classes       = array_filter(
		array_merge(
			array( 'form-row', 'bsc__field' ),
			(array) ( $field['class'] ?? array() )
		)
	);
	$classes       = array_values( array_unique( $classes ) );
	$input_classes = array_filter(
		array_merge(
			array( 'city_select' ),
			(array) ( $field['input_class'] ?? array() )
		)
	);
	$label_classes = array_filter( (array) ( $field['label_class'] ?? array() ) );
	$placeholder   = $field['placeholder'] ?? 'Selecciona una ciudad';
	$label         = $field['label'] ?? '';
	$required      = ! empty( $field['required'] );
	if ( $required && ! in_array( 'validate-required', $classes, true ) ) {
		$classes[] = 'validate-required';
	}

	// Restore only a city that belongs to the current department. Older addresses can lack the suffix.
	$selected_code = '';
	$saved = bsc_normalize_shipping_text( $value );
	// A value written by the browser list carries its code after the display name.
	if ( '' !== $value && preg_match( '/\((\d{8})\)\s*$/', $value, $code_match ) && isset( $cities[ $code_match[1] ] ) ) {
		$selected_code = $code_match[1];
		$saved         = '';
	}
	$matches = array();
	foreach ( $cities as $code => $city_label ) {
		if ( '' === $saved ) {
			break;
		}
		if ( $value === (string) $code || $value === bsc_format_checkout_city_option_value( (string) $code, $city_label )
			|| $saved === bsc_normalize_shipping_text( $city_label ) ) {
			$selected_code = (string) $code;
			break;
		}
		if ( $saved === bsc_normalize_shipping_text( preg_replace( '/\s*\([^()]+\)$/', '', $city_label ) ) ) {
			$matches[] = (string) $code;
		}
	}
	if ( '' === $selected_code && 1 === count( $matches ) ) {
		$selected_code = $matches[0];
	}

	$city_labels = function_exists( 'bsc_checkout_city_display_labels' ) ? bsc_checkout_city_display_labels( $cities ) : $cities;

	ob_start();
	?>
	<p class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>" id="<?php echo esc_attr( $field_id ); ?>_field" data-priority="<?php echo esc_attr( $field['priority'] ?? '' ); ?>">
	<?php if ( $label ) : ?>
		<label for="<?php echo esc_attr( $field_id ); ?>" class="<?php echo esc_attr( implode( ' ', $label_classes ) ); ?>">
		<?php echo esc_html( $label ); ?>
		<?php if ( $required ) : ?>
			<abbr class="required" title="<?php esc_attr_e( 'required', 'woocommerce' ); ?>">*</abbr>
		<?php endif; ?>
		</label>
	<?php endif; ?>
	<select aria-label="<?php echo esc_attr( $label ); ?>" name="<?php echo esc_attr( $key ); ?>" id="<?php echo esc_attr( $field_id ); ?>" class="<?php echo esc_attr( implode( ' ', $input_classes ) ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" data-placeholder="<?php echo esc_attr( $placeholder ); ?>" <?php if ( $required ) : ?>required aria-required="true"<?php endif; ?>>
		<option value=""><?php echo esc_html( $placeholder ); ?></option>
		<?php foreach ( $cities as $city_code => $city_name ) : ?>
		<option value="<?php echo esc_attr( bsc_format_checkout_city_option_value( (string) $city_code, (string) $city_name ) ); ?>"<?php selected( $selected_code, (string) $city_code ); ?>><?php echo esc_html( $city_labels[ $city_code ] ?? $city_name ); ?></option>
		<?php endforeach; ?>
	</select>
	</p>
	<?php

	return ob_get_clean();
}

function bsc_format_checkout_city_option_value( string $city_code, string $city_name ): string {
	return sprintf( '%s (%s)', $city_name, $city_code );
}

function bsc_get_checkout_cities_for_state( string $country, string $state ): array {
	if ( $country !== 'CO' || $state === '' || ! function_exists( 'bsc_get_colombia_shipping_places' ) ) {
		return array();
	}

	$places = bsc_get_colombia_shipping_places();
	if ( isset( $places[ $state ] ) && is_array( $places[ $state ] ) ) {
		return $places[ $state ];
	}

	$normalized_state = function_exists( 'bsc_normalize_shipping_text' )
	? bsc_normalize_shipping_text( $state )
	: strtolower( trim( $state ) );

	foreach ( $places as $place_state => $cities ) {
		$normalized_place_state = function_exists( 'bsc_normalize_shipping_text' )
		? bsc_normalize_shipping_text( (string) $place_state )
		: strtolower( trim( (string) $place_state ) );

		if ( $normalized_state === $normalized_place_state && is_array( $cities ) ) {
			return $cities;
		}
	}

	return array();
}





?>
