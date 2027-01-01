<?php
defined( 'ABSPATH' ) || exit;

add_action( 'wp_ajax_bsc_newsletter_subscribe', 'bsc_newsletter_subscribe' );
add_action( 'wp_ajax_nopriv_bsc_newsletter_subscribe', 'bsc_newsletter_subscribe' );

function bsc_newsletter_subscribe() {
	check_ajax_referer( 'bsc_ajax_action', 'nonce' );

	$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';

	if (empty( $email ) || !is_email( $email )) {
		wp_send_json_error( array( 'message' => 'Por favor ingresa un correo electrónico válido.' ) );
	}

	// DEM-05: solo con el interruptor encendido y desde el formulario de la oferta.
	$wants_offer = function_exists( 'bsc_fpo_request_wants_offer' ) && bsc_fpo_request_wants_offer();
	if ( $wants_offer && ! bsc_fpo_request_has_consent() ) {
		wp_send_json_error( array( 'message' => 'Marca la casilla de autorización para recibir tu cupón.' ) );
	}

	if ( function_exists( 'bsc_rate_limit' ) ) {
		bsc_rate_limit( 'newsletter', 1, MINUTE_IN_SECONDS );
	}

	if ( ! bsc_form_data_lock() ) { wp_send_json_error( array( 'message' => 'Intenta nuevamente en unos segundos.' ), 503 ); }
	$subscribers = bsc_newsletter_get_subscribers();
	$existing    = array_map( 'strtolower', array_column( $subscribers, 'email' ) );

	if (in_array( strtolower( $email ), $existing, true )) {
		$offer = $wants_offer ? bsc_fpo_offer_response( $email ) : array();
		BSC_DB_Lock::release( 'form-data' );
		wp_send_json_success( $offer ? $offer : array( 'message' => 'Ya eres parte de la comunidad BSC. Pronto tendrás novedades.' ) );
	}

	$subscribers[] = array_merge(
		array(
			'email'  => $email,
			'date'   => current_time( 'mysql' ),
			'status' => 'new',
			'source' => $wants_offer ? 'first-purchase-offer' : 'newsletter-form',
			'notes'  => '',
		),
		function_exists( 'bsc_privacy_form_metadata' ) ? bsc_privacy_form_metadata() : array()
	);
	if ( ! bsc_newsletter_save_subscribers( $subscribers ) ) {
		BSC_DB_Lock::release( 'form-data' );
		wp_send_json_error( array( 'message' => 'No pudimos registrar tu correo. Intenta nuevamente en unos minutos.' ), 503 );
	}
	$offer = $wants_offer ?bsc_fpo_offer_response( $email ) : array();
	BSC_DB_Lock::release( 'form-data' );

	$admin_email = get_option( 'admin_email' );
	$sent = wp_mail(
		$admin_email,
		'Nueva suscripcion BSC Newsletter',
		"Nueva suscripcion recibida desde el sitio web.\n\nCorreo: {$email}\nFecha: " . current_time( 'mysql' ),
		array( 'Content-Type: text/plain; charset=UTF-8' )
	);

	if ( ! $sent ) {
		error_log( 'BSC newsletter: el aviso interno no se pudo enviar; la suscripcion quedo guardada.' );
	}

	wp_send_json_success( $offer ? $offer : array( 'message' => 'Bienvenido a la comunidad BSC. Pronto tendrás novedades exclusivas.' ) );
}
