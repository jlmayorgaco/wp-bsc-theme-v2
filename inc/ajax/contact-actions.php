<?php
/**
 * BSC-008: Contact form AJAX handler.
 * Stores messages in BSC Admin and sends a notification email.
 */
defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/form-mail-queue.php';
require_once dirname( __DIR__ ) . '/forms-a11y.php';

add_action( 'wp_ajax_bsc_contact_form_submit', 'bsc_contact_form_submit' );
add_action( 'wp_ajax_nopriv_bsc_contact_form_submit', 'bsc_contact_form_submit' );
add_action( 'wp_ajax_bsc_contact_status', 'bsc_contact_status' );
add_action( 'wp_ajax_nopriv_bsc_contact_status', 'bsc_contact_status' );

/** Only disclose the stage and filing time to someone holding both credentials. */
function bsc_contact_status(): void {
	check_ajax_referer( 'bsc_ajax_action', 'nonce' );
	nocache_headers();
	bsc_rate_limit( 'contact_status', 8, MINUTE_IN_SECONDS );
	$id = is_string( $_POST['ref'] ?? null ) ? strtolower( trim( wp_unslash( $_POST['ref'] ) ) ) : '';
	$email = is_string( $_POST['email'] ?? null ) ? strtolower( trim( wp_unslash( $_POST['email'] ) ) ) : '';
	$labels = array(
		'new'         => 'Recibido',
		'in_progress' => 'En seguimiento',
		'answered'    => 'Respondido',
		'discarded'   => 'Cerrado. Si necesitas una aclaración, escríbenos con tu radicado',
	);
	if ( wp_is_uuid( $id, 4 ) && is_email( $email ) ) {
		foreach ( bsc_contact_get_messages() as $row ) {
			if ( hash_equals( $row['id'], $id ) && hash_equals( strtolower( $row['email'] ), $email ) ) {
				$last = end( $row['history'] );
				wp_send_json_success( array(
					'message' => $labels[ $row['status'] ] . '. ' . bsc_contact_receipt( $row )
						. ( $last ? ' Último cambio de estado: ' . $last['at'] . ' (hora de Colombia).' : '' ),
				) );
			}
		}
	}
	wp_send_json_error( array( 'message' => 'No encontramos esa combinación. Revisa el radicado y el correo o contáctanos.' ) );
}

function bsc_get_contact_email_recipient(): string {
	$option_email = sanitize_email( (string) get_option( 'bsc_contact_email', '' ) );
	if ( $option_email && is_email( $option_email ) ) {
		return $option_email;
	}

	if ( defined( 'BSC_CONTACT_EMAIL' ) && is_email( BSC_CONTACT_EMAIL ) ) {
		return BSC_CONTACT_EMAIL;
	}

	return (string) get_option( 'admin_email' );
}

/** Aviso interno de una solicitud guardada; lo usan el envío inicial y los reintentos. */
function bsc_contact_notification( array $row ): array {
	$type_label = bsc_contact_request_types()[ bsc_contact_normalize_type( (string) $row['type'] ) ];
	return array(
		'to'      => bsc_get_contact_email_recipient(),
		'subject' => "Nueva solicitud ({$type_label}) - Radicado {$row['id']}",
		'body'    => bsc_contact_receipt( $row ) . "\n\nNombre: {$row['name']}\nCorreo: {$row['email']}\nTipo: {$type_label}\n\nMensaje:\n{$row['message']}",
		'headers' => array(
			'Content-Type: text/plain; charset=UTF-8',
			'Reply-To: ' . $row['name'] . ' <' . $row['email'] . '>',
		),
	);
}

/** Solicitud idéntica, aún sin atender y de las últimas 24 horas: es un reenvío, no una nueva. */
function bsc_contact_find_duplicate( array $messages, string $email, string $type, string $message ): ?array {
	$since = ( new DateTimeImmutable( '-1 day', new DateTimeZone( 'America/Bogota' ) ) )->format( 'Y-m-d H:i:s' );
	foreach ( $messages as $row ) {
		if ( 'new' === $row['status'] && $type === $row['type'] && $row['date'] >= $since
			&& 0 === strcasecmp( $row['email'], $email ) && $row['message'] === $message ) {
			return $row;
		}
	}
	return null;
}

function bsc_contact_saved_response( array $row ): void {
	wp_send_json_success( array(
		'message' => 'Tu mensaje ha quedado guardado. ' . bsc_contact_receipt( $row ) . ' Conserva este número para consultar el estado aquí con tu correo.',
		'ref'     => $row['id'],
	) );
}

function bsc_contact_form_submit() {
	check_ajax_referer( 'bsc_ajax_action', 'nonce' );

	$name    = isset( $_POST['bsc_name'] ) ? sanitize_text_field( wp_unslash( $_POST['bsc_name'] ) ) : '';
	$email   = isset( $_POST['bsc_email'] ) ? sanitize_email( wp_unslash( $_POST['bsc_email'] ) ) : '';
	$message = isset( $_POST['bsc_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['bsc_message'] ) ) : '';
	$type    = bsc_contact_normalize_type( is_string( $_POST['bsc_type'] ?? null ) ? wp_unslash( $_POST['bsc_type'] ) : '' );

	if (empty( $name ) || strlen( $name ) < 2) {
		wp_send_json_error( array( 'message' => 'Por favor ingresa tu nombre.', 'field' => 'name' ) );
	}

	if (empty( $email ) || ! is_email( $email )) {
		wp_send_json_error( array( 'message' => 'Por favor ingresa un correo electrónico válido.', 'field' => 'email' ) );
	}

	if (empty( $message ) || strlen( $message ) < 10) {
		wp_send_json_error( array( 'message' => 'El mensaje debe tener al menos 10 caracteres.', 'field' => 'message' ) );
	}

	if (function_exists( 'bsc_rate_limit' )) {
		bsc_rate_limit( 'contact', 1, MINUTE_IN_SECONDS );
	} elseif (function_exists( 'bsc_rate_limit_passed' ) && ! bsc_rate_limit_passed( 'contact', 1, MINUTE_IN_SECONDS )) {
		wp_send_json_error( array( 'message' => 'Por favor espera un momento antes de enviar otro mensaje.' ) );
	}

	$message_id = wp_generate_uuid4();
	$row        = array_merge(
		array(
			'id'        => $message_id,
			'name'      => $name,
			'email'     => $email,
			'message'   => $message,
			'status'    => 'new',
			'type'      => $type,
			'source'    => 'contact-form',
			'date'      => bsc_contact_now(),
			'mail_sent' => false,
		),
		function_exists( 'bsc_privacy_form_metadata' ) ? bsc_privacy_form_metadata() : array()
	);

	if ( ! bsc_form_data_lock() ) { wp_send_json_error( array( 'message' => 'Intenta nuevamente en unos segundos.' ), 503 ); }
	$messages  = bsc_contact_get_messages();
	$duplicate = bsc_contact_find_duplicate( $messages, $email, $type, $message );
	if ( $duplicate ) {
		BSC_DB_Lock::release( 'form-data' );
		bsc_contact_saved_response( $duplicate );
		return;
	}
	$messages[] = $row;
	try {
		bsc_contact_save_messages( $messages );
		$stored = in_array( $message_id, array_column( bsc_contact_get_messages(), 'id' ), true );
	} finally {
		BSC_DB_Lock::release( 'form-data' );
	}

	if ( ! $stored ) {
		wp_send_json_error( array( 'message' => 'No pudimos registrar la solicitud. Intenta nuevamente en unos minutos o escríbenos por WhatsApp.' ), 503 );
	}

	$mail = bsc_contact_notification( $row );
	if ( wp_mail( $mail['to'], $mail['subject'], $mail['body'], $mail['headers'] ) ) {
		bsc_form_mail_mark_sent( 'contact', $message_id );
	} else {
		bsc_form_mail_schedule( 'contact', $message_id );
		error_log( 'BSC contacto: el aviso por correo fallo; el mensaje quedo guardado en BSC Admin.' );
	}

	bsc_contact_saved_response( $row );
}
