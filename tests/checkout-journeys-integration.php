<?php
/**
 * BSC-16: new guest, returning customer, shipping recalculation and error recovery.
 *
 * Runs the WooCommerce checkout validation and the update_order_review AJAX handler
 * against the local store with synthetic data. No order is created and no payment
 * gateway is called. The returning customer is a temporary account on example.test
 * that is deleted in the finally block together with its session row.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
defined( 'DISABLE_WP_CRON' ) || define( 'DISABLE_WP_CRON', true );
define( 'WOOCOMMERCE_CHECKOUT', true );
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]  = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][ PHP_INT_MAX ][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

require_once get_template_directory() . '/components/checkout/class-bsc-checkout-form-view.php';

$ok  = 0;
$bad = 0;
function journey_check( bool $result, string $label ): void {
	global $ok, $bad;
	echo ( $result ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	$result ? $ok++ : $bad++;
}

final class BSC_Journey_Stop extends Exception {}

/** A clone of a published product with a fixed price, so totals do not depend on the catalog. */
function journey_cart_item( int $price ): array {
	$items = wc_get_products( array( 'status' => 'publish', 'type' => 'simple', 'stock_status' => 'instock', 'limit' => 1, 'orderby' => 'ID', 'order' => 'ASC' ) );
	if ( empty( $items ) ) {
		throw new RuntimeException( 'Create a published simple product in stock before running this test.' );
	}
	$product = clone $items[0];
	$product->set_price( $price );
	$product->set_regular_price( $price );
	$product->set_sale_price( '' );
	$product->set_virtual( false );
	$product->set_tax_status( 'none' );
	return array(
		'key'           => 'journey',
		'product_id'    => $product->get_id(),
		'variation_id'  => 0,
		'variation'     => array(),
		'quantity'      => 1,
		'line_total'    => $price,
		'line_subtotal' => $price,
		'data'          => $product,
		'data_hash'     => wc_get_cart_item_data_hash( $product ),
	);
}

function journey_form_html(): string {
	ob_start();
	( new BSC_Checkout_Form_View() )->render();
	return ob_get_clean();
}

/** Value printed for an input, or null when the input is missing. */
function journey_input_value( string $html, string $name ): ?string {
	if ( ! preg_match( '/<input[^>]*name="' . preg_quote( $name, '/' ) . '"[^>]*>/', $html, $tag ) ) {
		return null;
	}
	return preg_match( '/\svalue="([^"]*)"/', $tag[0], $value ) ? html_entity_decode( $value[1], ENT_QUOTES, 'UTF-8' ) : '';
}

/** Selected option of a select, or '' when only the placeholder is selected. */
function journey_selected( string $html, string $name ): ?string {
	if ( ! preg_match( '/<select[^>]*name="' . preg_quote( $name, '/' ) . '"[^>]*>(.*?)<\/select>/s', $html, $select ) ) {
		return null;
	}
	return preg_match( '/<option[^>]*value="([^"]*)"[^>]*selected/', $select[1], $option ) ? html_entity_decode( $option[1], ENT_QUOTES, 'UTF-8' ) : '';
}

function journey_text( string $html ): string {
	return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
}

/** What the browser posts on "Finalizar compra", minus nonce and payment. */
function journey_form( array $overrides = array() ): array {
	return array_merge(
		array(
			'billing_first_name' => 'Ana',
			'billing_last_name'  => 'Prueba',
			'billing_cedula'     => '1000000001',
			'billing_email'      => 'qa-invitado@example.test',
			'billing_phone'      => '300 123 4567',
			'billing_country'    => 'CO',
			'billing_state'      => 'Cundinamarca',
			'billing_city'       => '11001000',
			'billing_address_1'  => 'Calle 1 # 2-3',
			'order_comments'     => '',
			'shipping_method'    => array(),
			'payment_method'     => '',
		),
		$overrides
	);
}

/** Run WooCommerce's own posted-data, session and validation steps of process_checkout(). */
function journey_validate( array $form ): array {
	$_POST    = $form;
	$_REQUEST = $form;
	wc_clear_notices();
	$checkout = WC()->checkout();
	$data     = $checkout->get_posted_data();
	$errors   = new WP_Error();
	$update   = new ReflectionMethod( WC_Checkout::class, 'update_session' );
	$update->setAccessible( true );
	try {
		$update->invoke( $checkout, $data );
	} catch ( WC_Data_Exception $e ) {
		// process_checkout() leaves a malformed email to validate_posted_data().
		if ( 'customer_invalid_billing_email' !== $e->getErrorCode() ) {
			throw $e;
		}
	}
	$validate = new ReflectionMethod( WC_Checkout::class, 'validate_checkout' );
	$validate->setAccessible( true );
	$validate->invokeArgs( $checkout, array( &$data, &$errors ) );
	wc_clear_notices();
	return array( $data, $errors );
}

/** Call WC_AJAX::update_order_review as checkout.js does after a department or city change. */
function journey_update_review( array $form ): array {
	$different = ! empty( $form['ship_to_different_address'] );
	$prefix    = $different ? 'shipping_' : 'billing_';
	$_POST     = array(
		'security'         => wp_create_nonce( 'update-order-review' ),
		'payment_method'   => '',
		'country'          => 'CO',
		'state'            => $form['billing_state'],
		'postcode'         => '',
		'city'             => $form['billing_city'],
		'address'          => $form['billing_address_1'],
		's_country'        => 'CO',
		's_state'          => $form[ $prefix . 'state' ],
		's_postcode'       => '',
		's_city'           => $form[ $prefix . 'city' ],
		's_address'        => $form[ $prefix . 'address_1' ],
		'has_full_address' => 'true',
		'post_data'        => http_build_query( $form ),
	);
	$_REQUEST = $_POST;
	$ajax     = static fn() => true;
	$stop     = static fn() => static function () {
		throw new BSC_Journey_Stop();
	};
	add_filter( 'wp_doing_ajax', $ajax, PHP_INT_MAX );
	add_filter( 'wp_die_ajax_handler', $stop, PHP_INT_MAX );
	ob_start();
	try {
		WC_AJAX::update_order_review();
	} catch ( BSC_Journey_Stop $done ) {
		unset( $done );
	} finally {
		$json = ob_get_clean();
		remove_filter( 'wp_doing_ajax', $ajax, PHP_INT_MAX );
		remove_filter( 'wp_die_ajax_handler', $stop, PHP_INT_MAX );
		$_POST    = array();
		$_REQUEST = array();
	}
	$response = json_decode( (string) $json, true );
	return is_array( $response ) ? $response : array();
}

function journey_field_errors( WP_Error $errors ): array {
	$fields = array();
	foreach ( $errors->get_error_codes() as $code ) {
		$data = $errors->get_error_data( $code );
		if ( is_array( $data ) && ! empty( $data['id'] ) ) {
			$fields[ $data['id'] ] = journey_text( $errors->get_error_message( $code ) );
		}
	}
	return $fields;
}

// Totals stay below the free-shipping threshold so every destination shows its own rate.
add_filter( 'pre_option_bsc_free_shipping_threshold', static fn() => 300000 );
// Payment belongs to Wompi and is out of scope: validation stops before any gateway.
add_filter( 'woocommerce_cart_needs_payment', '__return_false', PHP_INT_MAX );
remove_action( 'user_register', 'bsc_handle_new_customer_welcome_email', 20 );

$user_id  = 0;
$sessions = array();
try {
	wp_set_current_user( 0 );
	wc_load_cart();
	WC()->session->set( 'customer', array() );
	WC()->customer = new WC_Customer( 0, true );
	WC()->cart->set_cart_contents( array( 'journey' => journey_cart_item( 100000 ) ) );
	WC()->cart->calculate_totals();
	$sessions[] = (string) WC()->session->get_customer_id();

	$bogota   = bsc_get_bogota_shipping_price();
	$national = bsc_get_other_shipping_price();
	$island   = bsc_get_san_andres_shipping_price();
	journey_check( $bogota > 0 && $national > 0 && $island > 0 && 3 === count( array_unique( array( $bogota, $national, $island ) ) ), 'Three distinct destination rates are configured' );

	// 1. New guest: an empty form asking only for the minimum required set.
	$html     = journey_form_html();
	$fields   = WC()->checkout()->get_checkout_fields( 'billing' );
	$required = array_keys( array_filter( $fields, static fn( $field ) => ! empty( $field['required'] ) ) );
	sort( $required );
	journey_check( array( 'billing_address_1', 'billing_cedula', 'billing_city', 'billing_country', 'billing_email', 'billing_first_name', 'billing_last_name', 'billing_phone', 'billing_state' ) === $required, 'Guest: nine required billing fields, country fixed to Colombia' );
	foreach ( array( 'billing_first_name', 'billing_last_name', 'billing_cedula', 'billing_email', 'billing_phone', 'billing_address_1' ) as $name ) {
		journey_check( '' === journey_input_value( $html, $name ), "Guest: $name starts empty" );
	}
	journey_check( 'CO' === journey_input_value( $html, 'billing_country' ), 'Guest: country is sent as CO without typing' );
	// WooCommerce's "Default customer location" decides the first department; the city is never guessed.
	$base_state = 'base' === get_option( 'woocommerce_default_customer_address' ) ? WC()->countries->get_base_state() : '';
	journey_check( $base_state === journey_selected( $html, 'billing_state' ), 'Guest: department follows the store default location (' . ( $base_state ?: 'none' ) . ')' );
	journey_check( '' === (string) journey_selected( $html, 'billing_city' ), 'Guest: no city preselected' );
	journey_check( null !== journey_input_value( $html, 'createaccount' ) && ! preg_match( '/name="createaccount"[^>]*checked/', $html ), 'Guest: account creation offered and unchecked' );
	journey_check( null === journey_input_value( $html, 'billing_postcode' ) && null === journey_input_value( $html, 'billing_company' ), 'Guest: no postcode or company inputs' );
	$summary = bsc_get_checkout_summary_payload();
	journey_check(
		'' === $base_state
			? 'Por calcular' === $summary['shipping_total_html'] && 'Por calcular' === $summary['cart_total_html']
			: str_contains( journey_text( $summary['shipping_total_html'] ), journey_text( wc_price( bsc_is_bogota_or_cundinamarca_destination( $base_state, '' ) ? $bogota : $national ) ) ),
		'Guest: first quote matches the preselected department, or waits for one'
	);

	// 2. Shipping recalculation through the AJAX handler used by checkout.js.
	$form  = journey_form();
	$route = array(
		array( 'Cundinamarca', '11001000', $bogota, 'Bogotá' ),
		array( 'Antioquia', '05001000', $national, 'Medellín (nacional)' ),
		array( 'San Andres y Providencia', '88001000', $island, 'San Andrés' ),
		array( 'Cundinamarca', '11001000', $bogota, 'back to Bogotá' ),
	);
	foreach ( $route as [ $state, $city, $rate, $label ] ) {
		$form['billing_state'] = $state;
		$form['billing_city']  = $city;
		$response = journey_update_review( $form );
		$summary  = journey_text( $response['fragments']['#bsc-review-summary'] ?? '' );
		$total    = 100000 + $rate;
		journey_check(
			'success' === ( $response['result'] ?? '' )
			&& $rate === (int) WC()->cart->get_shipping_total()
			&& $total === (int) WC()->cart->get_total( 'edit' )
			&& str_contains( $summary, journey_text( wc_price( $rate ) ) )
			&& str_contains( $summary, journey_text( wc_price( $total ) ) ),
			"Recalculation: $label charges $rate and total $total in the refreshed summary"
		);
	}
	$form['billing_city'] = '';
	$response = journey_update_review( array_merge( $form, array( 'billing_state' => 'Antioquia' ) ) );
	journey_check( $national === (int) WC()->cart->get_shipping_total() && '' === WC()->customer->get_billing_city(), 'Recalculation: department change without city quotes the department and keeps no stale city' );

	// 3. Error recovery: empty or invalid fields, clear Spanish messages, values kept.
	$broken = journey_form(
		array(
			'billing_cedula' => '',
			'billing_email'  => 'ana-sin-arroba',
			'billing_phone'  => '123',
			'billing_city'   => '',
		)
	);
	[ $data, $errors ] = journey_validate( $broken );
	$messages = journey_field_errors( $errors );
	journey_check( array( 'billing_cedula', 'billing_city', 'billing_email', 'billing_phone' ) === array_values( array_intersect( array( 'billing_cedula', 'billing_city', 'billing_email', 'billing_phone' ), array_keys( $messages ) ) ), 'Errors: each wrong field gets a message tied to its input id (' . implode( ',', array_keys( $messages ) ) . ')' );
	journey_check( ! array_intersect( array( 'billing_first_name', 'billing_last_name', 'billing_address_1', 'billing_state' ), array_keys( $messages ) ), 'Errors: correct fields are not flagged' );
	foreach ( $messages as $id => $message ) {
		journey_check( ! preg_match( '/\b(?:is a required field|is not a valid|Billing|Please)\b/i', $message ) && preg_match( '/[áéíóúñ]|obligatorio|Revisa|Escribe/u', $message ), "Errors: $id message is in Spanish: $message" );
	}
	journey_check( str_contains( $messages['billing_phone'] ?? '', '10 dígitos' ), 'Errors: phone message explains the expected format' );
	$html = journey_form_html();
	journey_check( 'Ana' === journey_input_value( $html, 'billing_first_name' ) && 'Prueba' === journey_input_value( $html, 'billing_last_name' ) && 'Calle 1 # 2-3' === journey_input_value( $html, 'billing_address_1' ), 'Errors: name and address stay filled after the failed attempt' );
	journey_check( 'ana-sin-arroba' === journey_input_value( $html, 'billing_email' ) && '123' === journey_input_value( $html, 'billing_phone' ), 'Errors: wrong values stay visible so they can be corrected' );
	journey_check( 'Cundinamarca' === journey_selected( $html, 'billing_state' ), 'Errors: department stays selected' );
	journey_check( 'Ana' === WC()->customer->get_billing_first_name() && 'Calle 1 # 2-3' === WC()->customer->get_billing_address_1(), 'Errors: session keeps the typed contact and address for a reload' );

	[ $data, $errors ] = journey_validate( journey_form() );
	journey_check( ! $errors->has_errors(), 'Errors: corrected form validates with no errors (' . implode( ' | ', array_map( 'journey_text', $errors->get_error_messages() ) ) . ')' );
	journey_check( '3001234567' === $data['billing_phone'] && $bogota === (int) WC()->cart->get_shipping_total(), 'Errors: corrected phone is normalized and the Bogotá rate stays' );
	[ , $errors ] = journey_validate( journey_form( array( 'billing_state' => '', 'billing_city' => '' ) ) );
	journey_check( isset( journey_field_errors( $errors )['billing_state'] ), 'Errors: missing department is reported instead of charging a default rate' );
	$summary = bsc_get_checkout_summary_payload();
	journey_check( 'Por calcular' === $summary['cart_total_html'], 'Errors: no total is shown without a department' );

	// 4. Returning customer: saved data is prefilled and survives recalculation.
	// A new page load carries no posted form; get_value() would otherwise echo the guest attempt.
	$_POST    = array();
	$_REQUEST = array();
	$email   = 'qa-recurrente-' . strtolower( wp_generate_password( 10, false ) ) . '@example.test';
	$user_id = wp_insert_user(
		array(
			'user_login' => 'qa_recurrente_' . strtolower( wp_generate_password( 8, false ) ),
			'user_email' => $email,
			'user_pass'  => wp_generate_password( 32 ),
			'role'       => 'customer',
		)
	);
	if ( is_wp_error( $user_id ) ) {
		throw new RuntimeException( $user_id->get_error_message() );
	}
	$saved = new WC_Customer( $user_id );
	$saved->set_props(
		array(
			'billing_first_name' => 'Rita',
			'billing_last_name'  => 'Recurrente',
			'billing_email'      => $email,
			'billing_phone'      => '3009876543',
			'billing_country'    => 'CO',
			'billing_state'      => 'Antioquia',
			'billing_city'       => '05001000',
			'billing_address_1'  => 'Carrera 10 # 20-30',
			'shipping_country'   => 'CO',
			'shipping_state'     => 'Antioquia',
			'shipping_city'      => '05001000',
		)
	);
	$saved->update_meta_data( 'billing_cedula', '1000000002' );
	$saved->save();

	wp_set_current_user( $user_id );
	WC()->session->set( 'customer', array() );
	WC()->customer = new WC_Customer( $user_id, true );
	WC()->cart->set_cart_contents( array( 'journey' => journey_cart_item( 100000 ) ) );
	$sessions[] = (string) $user_id;
	$html = journey_form_html();
	$expected = array(
		'billing_first_name' => 'Rita',
		'billing_last_name'  => 'Recurrente',
		'billing_cedula'     => '1000000002',
		'billing_email'      => $email,
		'billing_phone'      => '3009876543',
		'billing_address_1'  => 'Carrera 10 # 20-30',
	);
	foreach ( $expected as $name => $value ) {
		journey_check( $value === journey_input_value( $html, $name ), "Returning: $name prefilled from the account" );
	}
	journey_check( 'Antioquia' === journey_selected( $html, 'billing_state' ) && str_contains( (string) journey_selected( $html, 'billing_city' ), '05001000' ), 'Returning: department and city preselected' );
	journey_check( null === journey_input_value( $html, 'createaccount' ), 'Returning: no account checkbox for a signed-in customer' );

	$form = array_merge( journey_form(), $expected, array( 'billing_state' => 'Antioquia', 'billing_city' => '05001000' ) );
	$response = journey_update_review( $form );
	journey_check( 'success' === ( $response['result'] ?? '' ) && $national === (int) WC()->cart->get_shipping_total(), 'Returning: saved Medellín address quotes the national rate on load' );
	$response = journey_update_review( array_merge( $form, array( 'billing_state' => 'San Andres y Providencia', 'billing_city' => '88001000' ) ) );
	journey_check( $island === (int) WC()->cart->get_shipping_total() && 100000 + $island === (int) WC()->cart->get_total( 'edit' ), 'Returning: switching to San Andrés recalculates rate and total' );
	$response = journey_update_review(
		array_merge(
			$form,
			array(
				'ship_to_different_address' => 1,
				'shipping_first_name'       => 'Rita',
				'shipping_last_name'        => 'Recurrente',
				'shipping_state'            => 'Cundinamarca',
				'shipping_city'             => '11001000',
				'shipping_address_1'        => 'Avenida 5 # 6-7',
			)
		)
	);
	journey_check( $bogota === (int) WC()->cart->get_shipping_total() && 'Antioquia' === WC()->customer->get_billing_state(), 'Returning: alternative Bogotá destination is quoted, billing address kept' );
	$html = journey_form_html();
	$kept = true;
	foreach ( $expected as $name => $value ) {
		$kept = $kept && $value === journey_input_value( $html, $name );
	}
	journey_check( $kept, 'Returning: recalculation does not overwrite prefilled contact fields' );
	$stored = new WC_Customer( $user_id );
	journey_check( 'Antioquia' === $stored->get_billing_state() && '3009876543' === $stored->get_billing_phone() && '1000000002' === $stored->get_meta( 'billing_cedula' ), 'Returning: saved account is not changed by quoting another destination' );

	[ , $errors ] = journey_validate( array_merge( $form, array( 'billing_phone' => '30098' ) ) );
	$messages = journey_field_errors( $errors );
	journey_check( array( 'billing_phone' ) === array_keys( $messages ), 'Returning: an edited invalid phone is the only error' );
	$html = journey_form_html();
	journey_check( 'Rita' === journey_input_value( $html, 'billing_first_name' ) && '1000000002' === journey_input_value( $html, 'billing_cedula' ) && '30098' === journey_input_value( $html, 'billing_phone' ), 'Returning: prefilled values remain beside the wrong phone' );
	[ , $errors ] = journey_validate( $form );
	journey_check( ! $errors->has_errors(), 'Returning: restoring the phone validates' );
} catch ( Throwable $error ) {
	journey_check( false, 'Unexpected ' . get_class( $error ) . ': ' . $error->getMessage() );
} finally {
	$_POST    = array();
	$_REQUEST = array();
	if ( WC()->session ) {
		remove_action( 'shutdown', array( WC()->session, 'save_data' ), 20 );
		WC()->session->set( 'customer', array() );
	}
	if ( WC()->cart ) {
		WC()->cart->set_cart_contents( array() );
	}
	wp_set_current_user( 0 );
	global $wpdb;
	foreach ( array_filter( $sessions ) as $key ) {
		$wpdb->delete( $wpdb->prefix . 'woocommerce_sessions', array( 'session_key' => $key ) );
	}
	if ( $user_id ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user_id );
		journey_check( false === get_userdata( $user_id ), 'Cleanup: synthetic customer deleted' );
	}
}

echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
