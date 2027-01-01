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

/**
 * What can be promised today, from the settings and seat counts of each workshop.
 *
 * 'open' is true only when some future date still has seats. 'expires' is the
 * earliest start among those dates: past that instant a stored answer is wrong.
 *
 * @param array<int,array{settings:array,counts:array}> $workshops Published workshops.
 * @return array{open:bool,next:int,expires:int,workshop:int,slot:string}
 */
function bsc_workshops_availability_from( array $workshops, int $now ): array {
	$result = array( 'open' => false, 'next' => 0, 'expires' => 0, 'workshop' => 0, 'slot' => '' );
	foreach ( $workshops as $id => $workshop ) {
		$state = bsc_workshops_agenda_state( $workshop['settings'], $workshop['counts'], $now );
		foreach ( $state['open'] as $key => $slot ) {
			$result['open'] = true;
			$start = (int) $slot['start'];
			// Manually managed sessions have no date: they only close by capacity.
			if ( $start && ( ! $result['next'] || $start < $result['next'] ) ) {
				$result['next']     = $start;
				$result['workshop'] = (int) $id;
				$result['slot']     = (string) $key;
			}
			if ( $start ) {
				$result['expires'] = $result['expires'] ? min( $result['expires'], $start ) : $start;
			}
		}
	}
	return $result;
}

/** Availability of every published workshop, memoized for one request. */
function bsc_workshops_public_availability( ?int $now = null ): array {
	static $memo = array();
	$cache = null === $now;
	$now   = $now ?? time();
	if ( $cache && isset( $memo['value'] ) && $memo['at'] === $now ) {
		return $memo['value'];
	}
	$workshops = array();
	foreach ( (array) apply_filters( 'bsc_workshops_availability_posts', bsc_workshops_posts( array( 'publish' ) ) ) as $post ) {
		$workshops[ $post->ID ] = array( 'settings' => bsc_workshops_settings( $post->ID ), 'counts' => bsc_workshops_counts( $post->ID ) );
	}
	$result = bsc_workshops_availability_from( $workshops, $now );
	if ( $cache ) {
		$memo = array( 'at' => $now, 'value' => $result );
	}
	return $result;
}

/** Does a piece of storefront copy invite someone to book a workshop seat? */
function bsc_workshops_is_booking_label( string $label ): bool {
	return (bool) preg_match( '/^\s*¡?\s*(?:quiero+\s+asistir|reserva\w*|inscr\w+|cupos?\b)/iu', $label );
}

/** Does this link lead to our workshop agenda (with or without campaign parameters)? */
function bsc_workshops_is_agenda_link( string $link ): bool {
	$agenda = bsc_workshops_public_url();
	$host   = strtolower( (string) wp_parse_url( $link, PHP_URL_HOST ) );
	$path   = (string) wp_parse_url( $link, PHP_URL_PATH );
	return ( '' === $host || $host === strtolower( (string) wp_parse_url( $agenda, PHP_URL_HOST ) ) )
		&& '' !== $path && rtrim( $path, '/' ) === rtrim( (string) wp_parse_url( $agenda, PHP_URL_PATH ), '/' );
}

/**
 * A home slide that promotes workshops must never offer a seat that does not exist.
 * The carousel can come from a cache, so the server decides on every render and
 * the page cache lifetime follows bsc_workshops_public_availability()['expires'].
 *
 * @return array{0:string,1:string} Label and link.
 */
function bsc_workshops_slide_cta( string $label, string $link, ?array $availability = null ): array {
	$agenda    = bsc_workshops_public_url();
	$by_label  = bsc_workshops_is_booking_label( $label );
	$host      = strtolower( (string) wp_parse_url( $link, PHP_URL_HOST ) );
	$to_chat   = '' === trim( $link ) || in_array( $host, array( 'wa.link', 'wa.me', 'api.whatsapp.com' ), true );
	$to_agenda = bsc_workshops_is_agenda_link( $link );

	if ( ! ( $to_agenda || ( $by_label && $to_chat ) ) ) {
		return array( $label, $link );
	}
	$availability = $availability ?? bsc_workshops_public_availability();
	$target       = ( $to_agenda ? explode( '#', $link, 2 )[0] : $agenda ) . '#talleres-agenda';
	if ( empty( $availability['open'] ) ) {
		return array( 'Avísame de nuevas fechas', $target );
	}
	// An open agenda keeps a neutral label such as "Conoce los talleres" untouched.
	return $by_label ? array( 'Ver fechas y cupos', $target ) : array( $label, $link );
}

/** Is this slide a workshop promotion? Used to retire its date-bearing copy when none is bookable. */
function bsc_workshops_slide_is_promo( string $label, string $link ): bool {
	$host = strtolower( (string) wp_parse_url( $link, PHP_URL_HOST ) );
	return bsc_workshops_is_agenda_link( $link )
		|| ( bsc_workshops_is_booking_label( $label ) && ( '' === trim( $link ) || in_array( $host, array( 'wa.link', 'wa.me', 'api.whatsapp.com' ), true ) ) );
}

/** Copy for a workshop promotion with no bookable date. Past dates must not linger in titles. */
function bsc_workshops_slide_closed_copy(): array {
	return array( 'title' => 'Talleres coreanos', 'subtitle' => 'Próximas fechas pronto.' );
}

/**
 * Seconds a public page may stay in a shared cache without showing a stale date.
 * The home and the agenda page change only when a date starts or a promotion ends.
 */
function bsc_workshops_cache_ttl( int $default, ?int $now = null, int $promotion_expires = 0 ): int {
	$now = $now ?? time();
	$ttl = $default;
	$availability = bsc_workshops_public_availability( $now );
	foreach ( array( (int) $availability['expires'], $promotion_expires ) as $until ) {
		if ( $until > $now ) {
			$ttl = min( $ttl, $until - $now );
		}
	}
	return max( 1, $ttl );
}

/** Tell cache layers that a public availability answer changed (capacity, date, status, order). */
function bsc_workshops_availability_changed( string $reason = '' ): void {
	update_option( 'bsc_workshops_availability_rev', (string) microtime( true ), false );
	if ( function_exists( 'rocket_clean_home' ) ) {
		rocket_clean_home();
	}
	do_action( 'bsc_workshops_availability_changed', $reason );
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
