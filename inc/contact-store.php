<?php
/**
 * Storage helpers for Contact form messages.
 */
defined( 'ABSPATH' ) || exit;

function bsc_contact_status_options(): array {
	return array(
		'new'         => 'Nuevo',
		'in_progress' => 'En seguimiento',
		'answered'    => 'Respondido',
		'discarded'   => 'Descartado',
	);
}

function bsc_contact_normalize_status( string $status ): string {
	$aliases = array(
		'active'    => 'new',
		'reviewed'  => 'in_progress',
		'contacted' => 'answered',
		'resolved'  => 'answered',
		'rejected'  => 'discarded',
	);

	$status = sanitize_key( $status );
	$status = $aliases[ $status ] ?? $status;

	return array_key_exists( $status, bsc_contact_status_options() ) ? $status : 'new';
}

/** Tipos de solicitud del formulario. «general» cubre los mensajes anteriores sin tipo. */
function bsc_contact_request_types(): array {
	return array(
		'general'  => 'Consulta general',
		'peticion' => 'Petición',
		'reclamo'  => 'Queja o reclamo',
		'retracto' => 'Retracto',
		'garantia' => 'Garantía',
	);
}

function bsc_contact_normalize_type( string $type ): string {
	$type = sanitize_key( $type );
	return array_key_exists( $type, bsc_contact_request_types() ) ? $type : 'general';
}

/**
 * Plazo que la política publicada ya promete para el tipo. Solo se repite lo que dice
 * components/returns-policy.php; los demás tipos no muestran plazo hasta que el negocio lo defina.
 */
function bsc_contact_request_deadline( string $type ): string {
	$deadlines = array(
		'retracto' => 'Reintegro en máximo 15 días calendario una vez ejercido el retracto, devuelto el producto y entregados los datos para el reembolso.',
	);
	return (string) apply_filters( 'bsc_contact_request_deadline', $deadlines[ $type ] ?? '', $type );
}

/** Fecha y hora de registro en Bogotá, sin depender de la zona configurada en WordPress. */
function bsc_contact_now(): string {
	return ( new DateTimeImmutable( 'now', new DateTimeZone( 'America/Bogota' ) ) )->format( 'Y-m-d H:i:s' );
}

/** Constancia única que muestran la web, el aviso por correo y la consulta del estado. */
function bsc_contact_receipt( array $row ): string {
	$types   = bsc_contact_request_types();
	$type    = bsc_contact_normalize_type( (string) ( $row['type'] ?? '' ) );
	$receipt = 'Radicado ' . $row['id'] . '. Tipo: ' . $types[ $type ] . '. Registro del ' . $row['date'] . ' (hora de Colombia).';
	$plazo   = bsc_contact_request_deadline( $type );
	return '' === $plazo ? $receipt : $receipt . ' Plazo: ' . $plazo;
}

/**
 * Cambia el estado de una solicitud por su radicado y deja el cambio en el historial.
 * El radicado, el tipo y la fecha de registro no se modifican. Quien llama debe tener el
 * bloqueo de datos de formularios (bsc_form_data_lock o bsc_form_data_guard_admin).
 */
function bsc_contact_update_status( string $id, string $status, ?string $notes = null ): bool {
	$messages = bsc_contact_get_messages();
	foreach ( $messages as $index => $row ) {
		if ( '' === $id || ! hash_equals( $row['id'], $id ) ) {
			continue;
		}
		$status = bsc_contact_normalize_status( $status );
		$now    = bsc_contact_now();
		if ( $status !== $row['status'] ) {
			$messages[ $index ]['history'][] = array( 'from' => $row['status'], 'to' => $status, 'at' => $now );
		}
		$messages[ $index ]['status']     = $status;
		$messages[ $index ]['updated_at'] = $now;
		$messages[ $index ]['updated_by'] = get_current_user_id();
		if ( null !== $notes ) {
			$messages[ $index ]['notes'] = $notes;
		}
		bsc_contact_save_messages( $messages );
		return true;
	}
	return false;
}

function bsc_contact_normalize_message( $message ): array {
	if ( ! is_array( $message ) ) {
		$message = array();
	}

	$email   = sanitize_email( (string) ( $message['email'] ?? '' ) );
	$history = array();
	foreach ( is_array( $message['history'] ?? null ) ? $message['history'] : array() as $step ) {
		if ( is_array( $step ) ) {
			$history[] = array(
				'from' => bsc_contact_normalize_status( (string) ( $step['from'] ?? '' ) ),
				'to'   => bsc_contact_normalize_status( (string) ( $step['to'] ?? '' ) ),
				'at'   => sanitize_text_field( (string) ( $step['at'] ?? '' ) ),
			);
		}
	}

	return array(
		'id'                     => sanitize_text_field( (string) ( $message['id'] ?? '' ) ),
		'name'                   => sanitize_text_field( (string) ( $message['name'] ?? '' ) ),
		'email'                  => $email,
		'message'                => sanitize_textarea_field( (string) ( $message['message'] ?? '' ) ),
		'date'                   => sanitize_text_field( (string) ( $message['date'] ?? '' ) ),
		'status'                 => bsc_contact_normalize_status( (string) ( $message['status'] ?? 'new' ) ),
		'type'                   => bsc_contact_normalize_type( (string) ( $message['type'] ?? '' ) ),
		'history'                => array_slice( $history, -50 ),
		'source'                 => sanitize_text_field( (string) ( $message['source'] ?? 'contact-form' ) ),
		'notes'                  => sanitize_textarea_field( (string) ( $message['notes'] ?? '' ) ),
		'mail_sent'              => ! empty( $message['mail_sent'] ),
		'consent'                => ! empty( $message['consent'] ),
		'ip_hash'                => sanitize_text_field( (string) ( $message['ip_hash'] ?? '' ) ),
		'privacy_policy_version' => sanitize_text_field( (string) ( $message['privacy_policy_version'] ?? '' ) ),
		'retention_days'         => absint( $message['retention_days'] ?? 0 ),
		'updated_at'             => sanitize_text_field( (string) ( $message['updated_at'] ?? '' ) ),
		'updated_by'             => absint( $message['updated_by'] ?? 0 ),
	);
}

function bsc_contact_get_messages(): array {
	$messages = get_option( 'bsc_contact_messages', array() );

	if ( ! is_array( $messages ) ) {
		return array();
	}

	$normalized = array_map( 'bsc_contact_normalize_message', $messages );

	return array_values(
		array_filter(
			$normalized,
			static fn( array $message ): bool => $message['email'] !== '' && $message['message'] !== ''
		)
	);
}

function bsc_contact_save_messages( array $messages ): void {
	$normalized = array_values(
		array_filter(
			array_map( 'bsc_contact_normalize_message', $messages ),
			static fn( array $message ): bool => $message['email'] !== '' && $message['message'] !== ''
		)
	);

	$normalized = function_exists( 'bsc_privacy_prune_rows' )
		? bsc_privacy_prune_rows( $normalized, 1000 )
		: array_slice( $normalized, -1000 );

	update_option( 'bsc_contact_messages', array_values( $normalized ), false );
}
