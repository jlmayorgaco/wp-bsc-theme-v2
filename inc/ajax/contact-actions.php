<?php
/**
 * BSC-008: Contact form AJAX handler.
 * Stores messages in BSC Admin and sends a notification email.
 */
defined( 'ABSPATH' ) || exit;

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

function bsc_contact_form_submit() {
	check_ajax_referer( 'bsc_ajax_action', 'nonce' );

	$name    = isset( $_POST['bsc_name'] ) ? sanitize_text_field( wp_unslash( $_POST['bsc_name'] ) ) : '';
	$email   = isset( $_POST['bsc_email'] ) ? sanitize_email( wp_unslash( $_POST['bsc_email'] ) ) : '';
	$message = isset( $_POST['bsc_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['bsc_message'] ) ) : '';
	$type    = bsc_contact_normalize_type( is_string( $_POST['bsc_type'] ?? null ) ? wp_unslash( $_POST['bsc_type'] ) : '' );

	if (empty( $name ) || strlen( $name ) < 2) {
		wp_send_json_error( array( 'message' => 'Por favor ingresa tu nombre.' ) );
	}

	if (empty( $email ) || ! is_email( $email )) {
		wp_send_json_error( array( 'message' => 'Por favor ingresa un correo electronico valido.' ) );
	}

	if (empty( $message ) || strlen( $message ) < 10) {
		wp_send_json_error( array( 'message' => 'El mensaje debe tener al menos 10 caracteres.' ) );
	}

	if (function_exists( 'bsc_rate_limit' )) {
		bsc_rate_limit( 'contact', 1, MINUTE_IN_SECONDS );
	} elseif (function_exists( 'bsc_rate_limit_passed' ) && ! bsc_rate_limit_passed( 'contact', 1, MINUTE_IN_SECONDS )) {
		wp_send_json_error( array( 'message' => 'Por favor espera un momento antes de enviar otro mensaje.' ) );
	}

	$to         = bsc_get_contact_email_recipient();
	$type_label = bsc_contact_request_types()[ $type ];
	$body       = "Nombre: {$name}\nCorreo: {$email}\nTipo: {$type_label}\n\nMensaje:\n{$message}";
	$headers    = array(
		'Content-Type: text/plain; charset=UTF-8',
		'Reply-To: ' . $name . ' <' . $email . '>',
	);

	$stored     = false;
	$message_id = wp_generate_uuid4();
	$filed_at   = bsc_contact_now();
	$subject    = "Nueva solicitud ({$type_label}) - Radicado {$message_id}";

	if ( function_exists( 'bsc_contact_get_messages' ) && function_exists( 'bsc_contact_save_messages' ) ) {
		if ( ! bsc_form_data_lock() ) { wp_send_json_error( array( 'message' => 'Intenta nuevamente en unos segundos.' ), 503 ); }
		$messages   = bsc_contact_get_messages();
		$messages[] = array_merge(
			array(
				'id'        => $message_id,
				'name'      => $name,
				'email'     => $email,
				'message'   => $message,
				'status'    => 'new',
				'type'      => $type,
				'source'    => 'contact-form',
				'date'      => $filed_at,
				'mail_sent' => false,
			),
			function_exists( 'bsc_privacy_form_metadata' ) ? bsc_privacy_form_metadata() : array()
		);
		try {
			bsc_contact_save_messages( $messages );
			$stored = in_array( $message_id, array_column( bsc_contact_get_messages(), 'id' ), true );
		} finally {
			BSC_DB_Lock::release( 'form-data' );
		}
	}

	if ( ! $stored ) {
		wp_send_json_error( array( 'message' => 'No pudimos registrar la solicitud. Intenta nuevamente en unos minutos o escríbenos por WhatsApp.' ), 503 );
	}
	$receipt = bsc_contact_receipt( array( 'id' => $message_id, 'type' => $type, 'date' => $filed_at ) );
	$body = $receipt . "\n\n" . $body;
	$sent = wp_mail( $to, $subject, $body, $headers );

	if ( $sent && function_exists( 'bsc_contact_get_messages' ) && function_exists( 'bsc_contact_save_messages' ) && bsc_form_data_lock() ) {
		$messages = bsc_contact_get_messages();

		foreach ( $messages as $index => $stored_message ) {
			if ( $message_id !== (string) ( $stored_message['id'] ?? '' ) ) {
				continue;
			}

			$messages[ $index ]['mail_sent'] = true;
			bsc_contact_save_messages( $messages );
			break;
		}
		BSC_DB_Lock::release( 'form-data' );
	}

	if ( ! $sent ) {
		error_log( 'BSC contacto: el aviso por correo fallo; el mensaje quedo guardado en BSC Admin.' );
	}

	wp_send_json_success( array(
		'message' => 'Tu mensaje ha quedado guardado. ' . $receipt . ' Conserva este número para consultar el estado aquí con tu correo.',
		'ref'     => $message_id,
	) );
}
