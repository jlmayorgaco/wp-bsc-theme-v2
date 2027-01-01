<?php
/**
 * Privacy helpers for public form data stored by the theme.
 */
defined( 'ABSPATH' ) || exit;

/** Hold through a read/modify/write sequence, including uncached legacy options. */
function bsc_form_data_lock(): bool {
	if ( ! BSC_DB_Lock::acquire( 'form-data' ) ) { return false; }
	wp_cache_delete( 'alloptions', 'options' );
	// Una opción creada por otro proceso puede seguir anotada aquí como inexistente.
	wp_cache_delete( 'notoptions', 'options' );
	foreach ( array( 'bsc_newsletter_subscribers', 'bsc_contact_messages', 'bsc_creator_applications', 'bsc_form_lead_backends' ) as $key ) {
		wp_cache_delete( $key, 'options' );
	}
	register_shutdown_function( static function () { BSC_DB_Lock::release( 'form-data' ); } );
	return true;
}

function bsc_form_data_revision( string $option ): string {
	return hash( 'sha256', wp_json_encode( bsc_leads_rows( $option ) ) );
}

function bsc_form_data_guard_admin( string $option ): void {
	if ( ! bsc_form_data_lock() ) { wp_die( 'Hay una actualización en curso. Intenta nuevamente.', '', array( 'response' => 409 ) ); }
	$revision = isset( $_POST['bsc_data_revision'] ) && is_string( $_POST['bsc_data_revision'] ) ? sanitize_text_field( wp_unslash( $_POST['bsc_data_revision'] ) ) : '';
	if ( ! hash_equals( bsc_form_data_revision( $option ), $revision ) ) {
		wp_die( 'La lista cambió. Recarga la página antes de modificar este registro.', '', array( 'response' => 409 ) );
	}
}

function bsc_privacy_get_form_retention_days(): int {
	$days = absint( get_option( 'bsc_form_data_retention_days', 730 ) );

	return max( 30, $days );
}

function bsc_privacy_hash_value( string $value ): string {
	$value = strtolower( trim( $value ) );

	return '' === $value ? '' : wp_hash( $value );
}

function bsc_privacy_current_ip_hash(): string {
	$remote_addr = isset( $_SERVER['REMOTE_ADDR'] )
		? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
		: '';

	return bsc_privacy_hash_value( $remote_addr );
}

function bsc_privacy_form_metadata(): array {
	return array(
		'consent'                => true,
		'ip_hash'                => bsc_privacy_current_ip_hash(),
		'privacy_policy_version' => '2026-05-23',
		'retention_days'         => bsc_privacy_get_form_retention_days(),
	);
}

function bsc_privacy_delete_indexed_row( array $rows, int $index ): array {
	if ( isset( $rows[ $index ] ) ) {
		unset( $rows[ $index ] );
	}

	return array_values( $rows );
}

function bsc_privacy_row_timestamp( array $row ): int {
	foreach ( array( 'date', 'created_at', 'updated_at' ) as $field ) {
		if ( empty( $row[ $field ] ) ) {
			continue;
		}

		$timestamp = strtotime( (string) $row[ $field ] );
		if ( false !== $timestamp ) {
			return $timestamp;
		}
	}

	return 0;
}

function bsc_privacy_prune_rows( array $rows, int $max_rows = 1000 ): array {
	$now  = current_time( 'timestamp' );
	$keep = array();

	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}

		$retention_days = absint( $row['retention_days'] ?? 0 );
		$retention_days = $retention_days > 0 ? $retention_days : bsc_privacy_get_form_retention_days();
		$timestamp      = bsc_privacy_row_timestamp( $row );

		if ( $timestamp > 0 && $timestamp < strtotime( '-' . $retention_days . ' days', $now ) ) {
			continue;
		}

		$keep[] = $row;
	}

	return array_values( array_slice( $keep, -absint( $max_rows ) ) );
}

function bsc_privacy_prune_form_data(): void {
	if ( ! bsc_form_data_lock() ) { return; }
	if ( function_exists( 'bsc_newsletter_get_subscribers' ) && function_exists( 'bsc_newsletter_save_subscribers' ) ) {
		bsc_newsletter_save_subscribers( bsc_newsletter_get_subscribers() );
	}

	if ( function_exists( 'bsc_contact_get_messages' ) && function_exists( 'bsc_contact_save_messages' ) ) {
		bsc_contact_save_messages( bsc_contact_get_messages() );
	}

	bsc_leads_save( 'bsc_creator_applications', bsc_privacy_prune_rows( bsc_leads_rows( 'bsc_creator_applications' ), bsc_leads_cap( 'bsc_creator_applications' ) ) );
	BSC_DB_Lock::release( 'form-data' );
}
add_action( 'bsc_privacy_prune_form_data', 'bsc_privacy_prune_form_data' );

function bsc_privacy_schedule_form_data_prune(): void {
	if ( ! wp_next_scheduled( 'bsc_privacy_prune_form_data' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'bsc_privacy_prune_form_data' );
	}
}
add_action( 'init', 'bsc_privacy_schedule_form_data_prune' );

/**
 * REV02: stores of the theme that keep a person's e-mail outside WooCommerce, for the WordPress privacy tools.
 *
 * Each row matches only by its own `email`, compared without case. Orders and the chat have their own tools.
 */
function bsc_privacy_form_stores(): array {
	return array(
		'bsc-theme-contact'        => array(
			'label'  => 'Mensajes de contacto BSC',
			'option' => 'bsc_contact_messages',
			'lock'   => 'form-data',
			'fields' => array( 'date' => 'Fecha', 'name' => 'Nombre', 'email' => 'Correo', 'message' => 'Mensaje', 'status' => 'Estado' ),
		),
		'bsc-theme-newsletter'     => array(
			'label'  => 'Suscripción al boletín BSC',
			'option' => 'bsc_newsletter_subscribers',
			'lock'   => 'form-data',
			'fields' => array( 'date' => 'Fecha', 'email' => 'Correo', 'status' => 'Estado' ),
		),
		'bsc-theme-creators'       => array(
			'label'  => 'Solicitudes Bubble Creators',
			'option' => 'bsc_creator_applications',
			'lock'   => 'form-data',
			'fields' => array( 'date' => 'Fecha', 'nombre' => 'Nombre', 'email' => 'Correo', 'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'mensaje' => 'Mensaje', 'status' => 'Estado' ),
		),
		'bsc-theme-abandoned-cart' => array(
			'label'  => 'Bolsas guardadas para recordatorio',
			'option' => 'bsc_abandoned_carts',
			'lock'   => 'abandoned-cart-rows',
			'fields' => array( 'created_at' => 'Creada', 'updated_at' => 'Actualizada', 'email' => 'Correo', 'total_html' => 'Total' ),
		),
	);
}

function bsc_privacy_form_row_matches( $row, string $email ): bool {
	$email = strtolower( trim( $email ) );
	return '' !== $email && is_array( $row ) && is_string( $row['email'] ?? null ) && strtolower( trim( $row['email'] ) ) === $email;
}

/** @return array|WP_Error Error si no se pudo leer: una exportación vacía parecería completa. */
function bsc_privacy_form_export( string $key, string $email ) {
	$store = bsc_privacy_form_stores()[ $key ];
	$rows  = bsc_leads_rows( $store['option'] );
	if ( bsc_leads_read_failed( $store['option'] ) ) {
		return new WP_Error( 'bsc_privacy_export', $store['label'] . ': no se pudo leer ahora. Repite la exportación en unos minutos.' );
	}
	$data = array();
	foreach ( $rows as $index => $row ) {
		if ( ! bsc_privacy_form_row_matches( $row, $email ) ) {
			continue;
		}
		$fields = array();
		foreach ( $store['fields'] as $field => $label ) {
			if ( isset( $row[ $field ] ) && is_scalar( $row[ $field ] ) && '' !== (string) $row[ $field ] ) {
				$fields[] = array( 'name' => $label, 'value' => (string) $row[ $field ] );
			}
		}
		$data[] = array( 'group_id' => $key, 'group_label' => $store['label'], 'item_id' => $key . '-' . $index, 'data' => $fields );
	}
	return array( 'data' => $data, 'done' => true );
}

function bsc_privacy_form_erase( string $key, string $email ): array {
	$store   = bsc_privacy_form_stores()[ $key ];
	$removed = 0;
	$result  = BSC_DB_Lock::run( $store['lock'], static function () use ( $store, $email, &$removed ): bool {
		// Another process may have written the option after this one cached it.
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( $store['option'], 'options' );
		wp_cache_delete( 'bsc_form_lead_backends', 'options' );
		$rows = bsc_leads_rows( $store['option'] );
		if ( bsc_leads_read_failed( $store['option'] ) ) {
			return false;
		}
		$keep    = array_values( array_filter( $rows, static fn( $row ): bool => ! bsc_privacy_form_row_matches( $row, $email ) ) );
		$removed = count( $rows ) - count( $keep );
		return 0 === $removed || bsc_leads_save( $store['option'], $keep );
	}, 5 );
	$retained = true !== $result;
	return array(
		'items_removed'  => ! $retained && $removed > 0,
		'items_retained' => $retained,
		'messages'       => $retained ? array( $store['label'] . ': no se pudo borrar ahora. Repite el borrado en unos minutos.' ) : array(),
		'done'           => true,
	);
}

/** CRM notes are keyed by account (`user-<id>`) or by the MD5 of the e-mail (`email-<md5>`), never by the plain address. */
function bsc_privacy_crm_note_keys( string $email ): array {
	$email = strtolower( trim( $email ) );
	if ( '' === $email ) {
		return array();
	}
	$user = get_user_by( 'email', $email );
	return array_values( array_filter( array( 'email-' . md5( $email ), $user ? 'user-' . (int) $user->ID : '' ) ) );
}

function bsc_privacy_crm_export( string $email ): array {
	$notes = get_option( 'bsc_growth_customer_notes', array() );
	$data  = array();
	foreach ( bsc_privacy_crm_note_keys( $email ) as $key ) {
		$note = is_array( $notes ) && is_array( $notes[ $key ] ?? null ) ? $notes[ $key ] : null;
		if ( null !== $note && '' !== (string) ( $note['note'] ?? '' ) ) {
			$data[] = array(
				'group_id'    => 'bsc-theme-crm-notes',
				'group_label' => 'Notas de atención BSC',
				'item_id'     => 'bsc-theme-crm-notes-' . $key,
				'data'        => array(
					array( 'name' => 'Nota', 'value' => (string) $note['note'] ),
					array( 'name' => 'Actualizada', 'value' => (string) ( $note['updated_at'] ?? '' ) ),
				),
			);
		}
	}
	return array( 'data' => $data, 'done' => true );
}

function bsc_privacy_crm_erase( string $email ): array {
	$keys    = bsc_privacy_crm_note_keys( $email );
	$removed = 0;
	$result  = BSC_DB_Lock::run( 'crm-notes', static function () use ( $keys, &$removed ): bool {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'bsc_growth_customer_notes', 'options' );
		$notes = get_option( 'bsc_growth_customer_notes', array() );
		if ( ! is_array( $notes ) ) {
			return true;
		}
		$keep    = array_diff_key( $notes, array_flip( $keys ) );
		$removed = count( $notes ) - count( $keep );
		return 0 === $removed || update_option( 'bsc_growth_customer_notes', $keep, false );
	}, 5 );
	$retained = true !== $result;
	return array(
		'items_removed'  => ! $retained && $removed > 0,
		'items_retained' => $retained,
		'messages'       => $retained ? array( 'Notas de atención BSC: no se pudo borrar ahora. Repite el borrado en unos minutos.' ) : array(),
		'done'           => true,
	);
}

add_filter( 'wp_privacy_personal_data_exporters', static function ( $exporters ) {
	foreach ( bsc_privacy_form_stores() as $key => $store ) {
		$exporters[ $key ] = array(
			'exporter_friendly_name' => $store['label'],
			'callback'               => static fn( string $email, int $page = 1 ) => bsc_privacy_form_export( $key, $email ),
		);
	}
	$exporters['bsc-theme-crm-notes'] = array( 'exporter_friendly_name' => 'Notas de atención BSC', 'callback' => static fn( string $email, int $page = 1 ): array => bsc_privacy_crm_export( $email ) );
	return $exporters;
} );

add_filter( 'wp_privacy_personal_data_erasers', static function ( $erasers ) {
	foreach ( bsc_privacy_form_stores() as $key => $store ) {
		$erasers[ $key ] = array(
			'eraser_friendly_name' => $store['label'],
			'callback'             => static fn( string $email, int $page = 1 ): array => bsc_privacy_form_erase( $key, $email ),
		);
	}
	$erasers['bsc-theme-crm-notes'] = array( 'eraser_friendly_name' => 'Notas de atención BSC', 'callback' => static fn( string $email, int $page = 1 ): array => bsc_privacy_crm_erase( $email ) );
	return $erasers;
} );

/*
 * REV02: the ID number asked at checkout (`billing_cedula`) is personal data that WooCommerce does not know.
 * Without these filters an erasure leaves it on the order and on the account, and an export leaves it out.
 */
add_filter( 'woocommerce_privacy_remove_order_personal_data_meta', static function ( $meta ) {
	return ( is_array( $meta ) ? $meta : array() ) + array( '_billing_cedula' => 'text' );
} );
add_filter( 'woocommerce_privacy_export_order_personal_data_meta', static function ( $meta ) {
	return ( is_array( $meta ) ? $meta : array() ) + array( '_billing_cedula' => 'Cédula' );
} );
add_filter( 'woocommerce_privacy_erase_customer_personal_data_props', static function ( $props ) {
	return ( is_array( $props ) ? $props : array() ) + array( 'billing_cedula' => 'Cédula' );
} );
add_filter( 'woocommerce_privacy_erase_customer_personal_data_prop', static function ( $erased, $prop, $customer ) {
	if ( 'billing_cedula' !== $prop || ! $customer instanceof WC_Customer || $customer->get_id() < 1 ) {
		return $erased;
	}
	foreach ( array( 'billing_cedula', '_billing_cedula' ) as $key ) {
		if ( '' !== (string) get_user_meta( $customer->get_id(), $key, true ) ) {
			delete_user_meta( $customer->get_id(), $key );
			$erased = true;
		}
		// WooCommerce saves the customer right after: the loaded copy must not write the value back.
		$customer->delete_meta_data( $key );
	}
	return $erased;
}, 10, 3 );
add_filter( 'woocommerce_privacy_export_customer_personal_data', static function ( $data, $customer ) {
	if ( ! is_array( $data ) || ! $customer instanceof WC_Customer || $customer->get_id() < 1 ) {
		return $data;
	}
	foreach ( array( 'billing_cedula', '_billing_cedula' ) as $key ) {
		$value = (string) get_user_meta( $customer->get_id(), $key, true );
		if ( '' !== $value ) {
			$data[] = array( 'name' => 'Cédula', 'value' => $value );
			break;
		}
	}
	return $data;
}, 10, 2 );
