<?php
/**
 * #174: reintentos acotados del aviso interno de contacto y Bubble Creators.
 *
 * Apagados por defecto (opción `bsc_form_mail_retry_enabled`). La tarea solo lleva el tipo,
 * el identificador y el número de intento; los datos personales se leen al ejecutarla.
 */
defined( 'ABSPATH' ) || exit;

/** Esperas antes de cada reintento. Su cantidad es el máximo de reintentos. */
function bsc_form_mail_delays(): array {
	return array( 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, 2 * HOUR_IN_SECONDS );
}

function bsc_form_mail_retry_enabled(): bool {
	return (bool) apply_filters( 'bsc_form_mail_retry_enabled', (bool) get_option( 'bsc_form_mail_retry_enabled', false ) );
}

/** @param string $form `contact` o `creators`. */
function bsc_form_mail_schedule( string $form, string $id, int $attempt = 1 ): bool {
	$delay = bsc_form_mail_delays()[ $attempt - 1 ] ?? null;
	if ( null === $delay || '' === $id || ! bsc_form_mail_retry_enabled() ) {
		return false;
	}
	$hook = 'bsc_form_mail_retry';
	$args = array( $form, $id, $attempt );
	try {
		if ( wp_next_scheduled( $hook, $args ) || ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( $hook, $args, 'bsc-email' ) ) ) {
			return true;
		}
		if ( function_exists( 'as_schedule_single_action' ) && as_schedule_single_action( time() + $delay, $hook, $args, 'bsc-email' ) ) {
			return true;
		}
	} catch ( Throwable $error ) {
		// La cola puede fallar por separado: queda WP-Cron.
	}
	return true === wp_schedule_single_event( time() + $delay, $hook, $args );
}

function bsc_form_mail_rows( string $form ): array {
	if ( 'contact' === $form ) {
		return bsc_contact_get_messages();
	}
	return 'creators' === $form ? bsc_leads_rows( 'bsc_creator_applications' ) : array();
}

function bsc_form_mail_mark_sent( string $form, string $id ): bool {
	if ( ! bsc_form_data_lock() ) {
		return false;
	}
	$rows  = bsc_form_mail_rows( $form );
	$saved = false;
	foreach ( $rows as $index => $row ) {
		if ( is_array( $row ) && $id === ( $row['id'] ?? '' ) ) {
			$rows[ $index ]['mail_sent'] = true;
			if ( 'contact' === $form ) {
				bsc_contact_save_messages( $rows );
				$saved = true;
			} else {
				$saved = bsc_leads_save( 'bsc_creator_applications', $rows );
			}
			break;
		}
	}
	BSC_DB_Lock::release( 'form-data' );
	return $saved;
}

/** Reenvía solo si el registro sigue nuevo y sin aviso; al agotar los intentos la tarea queda fallida. */
function bsc_form_mail_retry_job( string $form, string $id, int $attempt ): void {
	if ( ! bsc_form_mail_retry_enabled() ) {
		return;
	}
	$result = BSC_DB_Lock::run( "form-mail:{$form}:{$id}", static function () use ( $form, $id ): string {
		if ( ! bsc_form_data_lock() ) {
			return 'failed';
		}
		$match = null;
		foreach ( bsc_form_mail_rows( $form ) as $row ) {
			if ( is_array( $row ) && $id === ( $row['id'] ?? '' ) ) {
				$match = $row;
				break;
			}
		}
		BSC_DB_Lock::release( 'form-data' );
		if ( bsc_leads_read_failed( 'bsc_creator_applications' ) ) {
			return 'failed';
		}
		if ( ! $match || ! empty( $match['mail_sent'] ) || 'new' !== ( $match['status'] ?? 'new' ) ) {
			return 'skip';
		}
		$mail = 'contact' === $form ? bsc_contact_notification( $match ) : bsc_creator_notification( $match );
		if ( ! wp_mail( $mail['to'], $mail['subject'], $mail['body'], $mail['headers'] ) ) {
			return 'failed';
		}
		bsc_form_mail_mark_sent( $form, $id );
		return 'sent';
	} );

	if ( 'sent' === $result || 'skip' === $result || bsc_form_mail_schedule( $form, $id, $attempt + 1 ) ) {
		return;
	}
	$detail = sprintf( 'BSC formularios: aviso %s %s sin enviar tras %d reintentos. Revisar en BSC Admin.', sanitize_key( $form ), sanitize_text_field( $id ), $attempt );
	error_log( $detail );
	throw new RuntimeException( $detail );
}
add_action( 'bsc_form_mail_retry', 'bsc_form_mail_retry_job', 10, 3 );
