<?php
defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/form-mail-queue.php';

add_action( 'wp_ajax_bsc_creator_apply', 'bsc_creator_apply' );
add_action( 'wp_ajax_nopriv_bsc_creator_apply', 'bsc_creator_apply' );

function bsc_creator_is_platform_url( string $url, string $expected_host ): bool {
	if ($url === '' || !wp_http_validate_url( $url )) {
		return false;
	}

	$host = wp_parse_url( $url, PHP_URL_HOST );
	if (!$host) {
		return false;
	}

	$host          = strtolower( $host );
	$expected_host = strtolower( $expected_host );
	$suffix        = '.' . $expected_host;

	return $host === $expected_host || substr( $host, -strlen( $suffix ) ) === $suffix;
}

function bsc_get_creator_email_recipient(): string {
	$option_email = sanitize_email( (string) get_option( 'bsc_creator_email', '' ) );
	if ($option_email && is_email( $option_email )) {
		return $option_email;
	}

	if (defined( 'BSC_CREATOR_EMAIL' ) && is_email( BSC_CREATOR_EMAIL )) {
		return BSC_CREATOR_EMAIL;
	}

	return (string) get_option( 'admin_email' );
}

/** Aviso interno de una solicitud guardada; lo usan el envío inicial y los reintentos. */
function bsc_creator_notification( array $row ): array {
	return array(
		'to'      => bsc_get_creator_email_recipient(),
		'subject' => '[Bubble Creators] Nueva solicitud - ' . $row['nombre'],
		'body'    => "Nueva solicitud Bubble Creator\n\nNombre: {$row['nombre']}\nEmail: {$row['email']}\nInstagram: {$row['instagram']}\nTikTok: {$row['tiktok']}\nMensaje:\n{$row['mensaje']}\n\nFecha: {$row['date']}",
		'headers' => array(
			'Content-Type: text/plain; charset=UTF-8',
			'Reply-To: ' . $row['nombre'] . ' <' . $row['email'] . '>',
		),
	);
}

function bsc_creator_apply() {
	check_ajax_referer( 'bsc_ajax_action', 'nonce' );

	$nombre    = isset( $_POST['nombre'] ) ? sanitize_text_field( wp_unslash( $_POST['nombre'] ) ) : '';
	$email     = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
	$instagram = isset( $_POST['instagram'] ) ? esc_url_raw( wp_unslash( $_POST['instagram'] ) ) : '';
	$tiktok    = isset( $_POST['tiktok'] ) ? esc_url_raw( wp_unslash( $_POST['tiktok'] ) ) : '';
	$mensaje   = isset( $_POST['mensaje'] ) ? sanitize_textarea_field( wp_unslash( $_POST['mensaje'] ) ) : '';

	if (empty( $nombre ) || empty( $email ) || empty( $instagram ) || empty( $tiktok ) || empty( $mensaje )) {
		wp_send_json_error( array( 'message' => 'Por favor completa todos los campos requeridos.' ) );
	}

	if (!is_email( $email )) {
		wp_send_json_error( array( 'message' => 'Por favor ingresa un correo electrónico válido.', 'field' => 'email' ) );
	}

	if (!bsc_creator_is_platform_url( $instagram, 'instagram.com' )) {
		wp_send_json_error( array( 'message' => 'Por favor ingresa un link válido de Instagram.', 'field' => 'instagram' ) );
	}

	if (!bsc_creator_is_platform_url( $tiktok, 'tiktok.com' )) {
		wp_send_json_error( array( 'message' => 'Por favor ingresa un link válido de TikTok.', 'field' => 'tiktok' ) );
	}

	if ( function_exists( 'bsc_rate_limit' ) ) {
		bsc_rate_limit( 'creator', 1, 5 * MINUTE_IN_SECONDS );
	}

	if ( ! bsc_form_data_lock() ) { wp_send_json_error( array( 'message' => 'Intenta nuevamente en unos segundos.' ), 503 ); }
	$applications   = bsc_leads_rows( 'bsc_creator_applications' );
	foreach ( $applications as $previous ) {
		if ( is_array( $previous ) && 'new' === ( $previous['status'] ?? 'new' ) && strtolower( (string) ( $previous['email'] ?? '' ) ) === strtolower( $email ) ) {
			BSC_DB_Lock::release( 'form-data' );
			wp_send_json_success( array( 'message' => 'Ya recibimos tu solicitud. El equipo de BSC revisará tu perfil y te contactará pronto.' ) );
		}
	}
	$application_id = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'creator_', true );
	$row = array_merge(
		array(
			'id'        => $application_id,
			'nombre'    => $nombre,
			'email'     => $email,
			'instagram' => $instagram,
			'tiktok'    => $tiktok,
			'mensaje'   => $mensaje,
			'status'    => 'new',
			'source'    => 'bubble-creators-form',
			'date'      => current_time( 'mysql' ),
			'mail_sent' => false,
		),
		function_exists( 'bsc_privacy_form_metadata' ) ? bsc_privacy_form_metadata() : array()
	);
	$applications[] = $row;
	$cap            = bsc_leads_cap( 'bsc_creator_applications' );
	$applications   = function_exists( 'bsc_privacy_prune_rows' )
		? bsc_privacy_prune_rows( $applications, $cap )
		: array_slice( array_values( $applications ), -$cap );

	$stored = bsc_leads_save( 'bsc_creator_applications', $applications );
	BSC_DB_Lock::release( 'form-data' );
	if ( ! $stored ) {
		wp_send_json_error( array( 'message' => 'No pudimos registrar tu solicitud. Intenta nuevamente en unos minutos.' ), 503 );
	}

	$mail = bsc_creator_notification( $row );
	if ( wp_mail( $mail['to'], $mail['subject'], $mail['body'], $mail['headers'] ) ) {
		bsc_form_mail_mark_sent( 'creators', $application_id );
	} else {
		bsc_form_mail_schedule( 'creators', $application_id );
		error_log( 'BSC creators: el aviso por correo fallo; la solicitud quedo guardada.' );
	}

	wp_send_json_success( array( 'message' => 'Gracias por tu solicitud. El equipo de BSC revisará tu perfil y se pondrá en contacto contigo pronto.' ) );
}
