<?php
defined( 'ABSPATH' ) || exit;

function bsc_workshops_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'bsc_workshop_bookings';
}

add_action( 'init', 'bsc_workshops_install', 11 );
function bsc_workshops_install(): void {
	if ( '2' === get_option( 'bsc_workshops_db_version' ) ) {
		return;
	}
	BSC_DB_Lock::run( 'workshops-schema', static function () {
		global $wpdb;
		$table   = bsc_workshops_table();
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$table} (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			workshop_id bigint unsigned NOT NULL,
			order_id bigint unsigned NOT NULL DEFAULT 0,
			hold_until bigint unsigned NOT NULL DEFAULT 0,
			slot_key varchar(36) NOT NULL DEFAULT '',
			email_hash char(64) NOT NULL,
			name varchar(120) NOT NULL,
			email varchar(254) NOT NULL,
			seats smallint unsigned NOT NULL DEFAULT 0,
			amount int unsigned NOT NULL DEFAULT 0,
			status varchar(12) NOT NULL,
			created_at bigint unsigned NOT NULL,
			receipt_sent bigint unsigned NOT NULL DEFAULT 0,
			confirmation_sent bigint unsigned NOT NULL DEFAULT 0,
			reminder_for bigint unsigned NOT NULL DEFAULT 0,
			reminder_sent bigint unsigned NOT NULL DEFAULT 0,
			notice_sent bigint unsigned NOT NULL DEFAULT 0,
			mail_due bigint unsigned NOT NULL DEFAULT 0,
			force_reminder tinyint unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY workshop_guest (workshop_id,slot_key,email_hash),
			KEY workshop_slots (workshop_id,slot_key,status),
			KEY order_id (order_id),
			KEY email_hash (email_hash),
			KEY mail_due (mail_due)
		) {$charset};" );
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
		if ( in_array( 'order_id', $columns, true ) && in_array( 'hold_until', $columns, true ) ) {
			update_option( 'bsc_workshops_db_version', '2', false );
		}
	} );
}

function bsc_workshops_get( int $id ): ?WP_Post {
	$post = $id > 0 ? get_post( $id ) : null;
	if ( ! $post instanceof WP_Post || 'bsc_workshop' !== $post->post_type ) {
		return null;
	}
	return 'local' === wp_get_environment_type() || ! bsc_workshops_is_demo( $id ) ? $post : null;
}

function bsc_workshops_is_demo( int $id ): bool {
	return (bool) get_post_meta( $id, '_bsc_workshop_demo', true );
}

function bsc_workshops_posts( array $statuses ): array {
	$args = array( 'post_type' => 'bsc_workshop', 'post_status' => $statuses, 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC' );
	if ( 'local' !== wp_get_environment_type() ) {
		$args['meta_query'] = array( array( 'key' => '_bsc_workshop_demo', 'compare' => 'NOT EXISTS' ) );
	}
	return get_posts( $args );
}

function bsc_workshops_video_ids( array $ids ): array {
	$ids = array_unique( array_map( 'absint', $ids ) );
	return array_values( array_filter( $ids, static function ( int $id ): bool {
		return $id > 0 && 'attachment' === get_post_type( $id ) && wp_attachment_is( 'video', $id ) && wp_get_attachment_url( $id );
	} ) );
}

function bsc_workshops_gallery_ids(): array {
	return bsc_workshops_video_ids( (array) get_option( 'bsc_workshops_gallery', array() ) );
}

function bsc_workshops_hero_id(): int {
	$id = absint( get_option( 'bsc_workshops_hero', 0 ) );
	return $id && wp_attachment_is_image( $id ) ? $id : 0;
}

function bsc_workshops_settings( int $id ): array {
	$data = $id > 0 ? get_post_meta( $id, '_bsc_workshop_settings', true ) : null;
	$defaults = array( 'price' => 0, 'venue' => '', 'image' => 0, 'slots' => array() );
	return is_array( $data ) ? $data + $defaults : $defaults;
}

function bsc_workshops_counts( int $id ): array {
	global $wpdb;
	$table = bsc_workshops_table();
	$rows  = $wpdb->get_results( $wpdb->prepare(
		"SELECT slot_key, SUM(seats) AS used FROM {$table} WHERE workshop_id = %d AND (status = 'confirmed' OR (status = 'pending' AND (hold_until = 0 OR hold_until > %d))) GROUP BY slot_key",
		$id,
		time()
	) );
	$counts = array();
	foreach ( (array) $rows as $row ) {
		$counts[ $row->slot_key ] = (int) $row->used;
	}
	return $counts;
}

function bsc_workshops_available( array $slot, int $used ): int {
	if ( empty( $slot['open'] ) || ( $slot['start'] && $slot['start'] <= time() ) ) {
		return 0;
	}
	return max( 0, $slot['capacity'] - $used );
}

function bsc_workshops_open_slots( array $settings, array $counts ): array {
	if ( $settings['price'] <= 0 ) {
		return array();
	}
	return array_filter( $settings['slots'], static function ( $slot, $key ) use ( $counts ) {
		return bsc_workshops_available( $slot, $counts[ $key ] ?? 0 ) > 0;
	}, ARRAY_FILTER_USE_BOTH );
}

/** Only genuinely filled sessions count as sold out. A closed date can reopen. */
function bsc_workshops_agenda_state( array $settings, array $counts, int $now ): array {
	$slots = array_filter( $settings['slots'], static function ( $slot ) use ( $now ) {
		// Legacy manually managed sessions can have a label without a timestamp.
		return ! $slot['start'] || $slot['start'] > $now;
	} );
	$open = bsc_workshops_open_slots( array( 'slots' => $slots, 'price' => $settings['price'] ), $counts );
	$dates = array_filter( array_column( $open, 'start' ) );
	$next = $dates ? min( $dates ) : 0;

	if ( $open ) {
		$status = 'open';
	} elseif ( ! $slots ) {
		$status = $settings['slots'] ? 'ended' : 'upcoming';
	} else {
		$status = 'full';
		foreach ( $slots as $key => $slot ) {
			if ( ! $slot['capacity'] || ( $counts[ $key ] ?? 0 ) < $slot['capacity'] ) {
				$status = 'upcoming';
				break;
			}
		}
	}
	return compact( 'open', 'slots', 'next', 'status' );
}

/** The home carousel can remain cached after the last seat is sold. */
function bsc_workshops_slide_cta( string $label, string $link ): array {
	if ( ! preg_match( '/^\s*¡?\s*quiero+\s+asistir\s*!?\s*$/iu', $label ) ) {
		return array( $label, $link );
	}

	$agenda = bsc_workshops_public_url();
	$host   = strtolower( (string) wp_parse_url( $link, PHP_URL_HOST ) );
	if ( '' === trim( $link ) || in_array( $host, array( 'wa.link', 'wa.me', 'api.whatsapp.com' ), true ) ) {
		return array( 'Ver fechas y cupos', $agenda . '#talleres-agenda' );
	}

	// Preserve campaign parameters on links that already go to our workshops.
	$path = (string) wp_parse_url( $link, PHP_URL_PATH );
	if ( ( '' === $host || $host === strtolower( (string) wp_parse_url( $agenda, PHP_URL_HOST ) ) )
		&& '' !== $path && rtrim( $path, '/' ) === rtrim( (string) wp_parse_url( $agenda, PHP_URL_PATH ), '/' ) ) {
		return array( 'Ver fechas y cupos', explode( '#', $link, 2 )[0] . '#talleres-agenda' );
	}

	return array( $label, $link );
}

function bsc_workshops_price( int $price ): string {
	return bsc_workshops_price_label( $price ) . ' COP';
}

function bsc_workshops_price_label( int $price ): string {
	return '$' . number_format( $price, 0, ',', '.' );
}

function bsc_workshops_unit_price( int $price, int $seats ): int {
	return $seats >= 2 ? (int) round( $price * 0.9 ) : $price;
}

function bsc_workshops_seat_label( int $seats ): string {
	if ( 1 === $seats ) {
		return '¡Queda el último cupo!';
	}
	return sprintf( $seats <= 3 ? '¡Quedan los últimos %d cupos!' : 'Quedan %d cupos', $seats );
}

function bsc_workshops_waitlist_guest( int $id, string $name, string $email ): string {
	$result = BSC_DB_Lock::run( 'workshop:' . $id, static function () use ( $id, $name, $email ) {
		global $wpdb;
		wp_cache_delete( $id, 'posts' );
		wp_cache_delete( $id, 'post_meta' );
		$post = bsc_workshops_get( $id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return 'closed';
		}
		$table = bsc_workshops_table();
		$hash  = hash( 'sha256', $email );
		$prior = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE workshop_id = %d AND slot_key = '' AND email_hash = %s", $id, $hash ) );
		if ( $prior && 'cancelled' !== $prior->status ) {
			return 'existing';
		}

		if ( bsc_workshops_open_slots( bsc_workshops_settings( $id ), bsc_workshops_counts( $id ) ) ) {
			return 'available';
		}
		$data = array(
			'workshop_id'       => $id,
			'slot_key'          => '',
			'email_hash'        => $hash,
			'name'              => $name,
			'email'             => $email,
			'seats'             => 0,
			'amount'            => 0,
			'status'            => 'waiting',
			'created_at'        => time(),
			'receipt_sent'      => 0,
			'confirmation_sent' => 0,
			'reminder_for'      => 0,
			'reminder_sent'     => 0,
			'notice_sent'       => 0,
			'mail_due'          => 0,
			'force_reminder'    => 0,
		);
		$saved = $prior ? $wpdb->update( $table, $data, array( 'id' => $prior->id ) ) : $wpdb->insert( $table, $data );
		return false === $saved ? 'failed' : 'waiting';
	} );
	return is_wp_error( $result ) ? 'failed' : $result;
}
