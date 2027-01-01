<?php
/**
 * Storage helpers for Newsletter leads.
 */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/form-lead-store.php';

function bsc_newsletter_status_options(): array {
	return array(
		'new'       => 'Nuevo',
		'contacted' => 'Contactado',
		'approved'  => 'Aprobado',
		'discarded' => 'Descartado',
	);
}

function bsc_newsletter_normalize_status( string $status ): string {
	$aliases = array(
		'active'       => 'new',
		'subscribed'   => 'new',
		'reviewed'     => 'contacted',
		'rejected'     => 'discarded',
		'unsubscribed' => 'discarded',
	);

	$status = sanitize_key( $status );
	$status = $aliases[ $status ] ?? $status;

	return array_key_exists( $status, bsc_newsletter_status_options() ) ? $status : 'new';
}

function bsc_newsletter_normalize_subscriber( $subscriber ): array {
	if ( is_string( $subscriber ) ) {
		$subscriber = array( 'email' => $subscriber );
	}

	if ( ! is_array( $subscriber ) ) {
		$subscriber = array();
	}

	$email = sanitize_email( (string) ( $subscriber['email'] ?? '' ) );

	return array(
		'email'                  => $email,
		'date'                   => sanitize_text_field( (string) ( $subscriber['date'] ?? '' ) ),
		'status'                 => bsc_newsletter_normalize_status( (string) ( $subscriber['status'] ?? 'new' ) ),
		'source'                 => sanitize_text_field( (string) ( $subscriber['source'] ?? 'newsletter-form' ) ),
		'notes'                  => sanitize_textarea_field( (string) ( $subscriber['notes'] ?? '' ) ),
		'consent'                => ! empty( $subscriber['consent'] ),
		'ip_hash'                => sanitize_text_field( (string) ( $subscriber['ip_hash'] ?? '' ) ),
		'privacy_policy_version' => sanitize_text_field( (string) ( $subscriber['privacy_policy_version'] ?? '' ) ),
		'retention_days'         => absint( $subscriber['retention_days'] ?? 0 ),
		'updated_at'             => sanitize_text_field( (string) ( $subscriber['updated_at'] ?? '' ) ),
		'updated_by'             => absint( $subscriber['updated_by'] ?? 0 ),
	);
}

function bsc_newsletter_get_subscribers(): array {
	$subscribers = bsc_leads_rows( 'bsc_newsletter_subscribers' );

	$normalized = array_map( 'bsc_newsletter_normalize_subscriber', $subscribers );

	return array_values(
		array_filter(
			$normalized,
			static fn( array $subscriber ): bool => $subscriber['email'] !== ''
		)
	);
}

function bsc_newsletter_save_subscribers( array $subscribers ): bool {
	$cap         = bsc_leads_cap( 'bsc_newsletter_subscribers' );
	$subscribers = function_exists( 'bsc_privacy_prune_rows' )
		? bsc_privacy_prune_rows( $subscribers, $cap )
		: array_slice( array_values( $subscribers ), -$cap );

	return bsc_leads_save( 'bsc_newsletter_subscribers', $subscribers );
}
