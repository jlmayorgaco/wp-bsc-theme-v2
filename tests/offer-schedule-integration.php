<?php
/** Local only. Fixture slides and coupons are created and deleted; no HTTP traffic. */
if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
defined( 'DISABLE_WP_CRON' ) || define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'local_only' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
ob_start();
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) || wp_using_ext_object_cache() ) {
	exit( 2 );
}

function offer_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL ' . $label );
	}
	echo "PASS $label\n";
}

$slides = array();
$switch_before = get_option( 'bsc_offer_schedule_enabled', null );
$version_before = get_option( 'bsc_offer_schedule_version', null );
update_option( 'bsc_offer_schedule_enabled', 1 );
$coupon_ids = array();
try {
	$now = time();
	$make = static function ( string $title, int $starts, int $ends ) use ( &$slides ): int {
		$id = wp_insert_post( array( 'post_type' => 'home_slide', 'post_status' => 'publish', 'post_title' => $title ) );
		if ( $starts ) { update_post_meta( $id, BSC_OFFER_STARTS_META, $starts ); }
		if ( $ends ) { update_post_meta( $id, BSC_OFFER_ENDS_META, $ends ); }
		$slides[] = $id;
		return $id;
	};
	$always  = $make( 'ZZ always', 0, 0 );
	$running = $make( 'ZZ running', $now - 600, $now + 600 );
	$future  = $make( 'ZZ future', $now + 600, $now + 1200 );
	$expired = $make( 'ZZ expired', $now - 1200, $now - 60 );
	$open    = $make( 'ZZ open end', $now - 60, 0 );
	$zero    = $make( 'ZZ zeros', 0, 0 );
	update_post_meta( $zero, BSC_OFFER_ENDS_META, '' );

	$ids = wp_list_pluck( bsc_home_slides_query()->posts, 'ID' );
	offer_check( in_array( $always, $ids, true ) && in_array( $running, $ids, true ) && in_array( $open, $ids, true ) && in_array( $zero, $ids, true ), 'visible slides render' );
	offer_check( ! in_array( $future, $ids, true ), 'future slide hidden' );
	offer_check( ! in_array( $expired, $ids, true ), 'expired slide hidden' );

	offer_check( bsc_offer_is_active( 10, 20, 10 ) && ! bsc_offer_is_active( 10, 20, 20 ) && ! bsc_offer_is_active( 10, 20, 9 ), 'window is start-inclusive, end-exclusive' );

	// Timezone: 2027-02-14 00:00 Bogotá = 05:00 UTC.
	offer_check( bsc_offer_parse_local( '2027-02-14T00:00' ) === gmmktime( 5, 0, 0, 2, 14, 2027 ), 'Bogotá local parses to UTC' );
	offer_check( 0 === bsc_offer_parse_local( 'basura' ) && 0 === bsc_offer_parse_local( '' ), 'invalid dates parse to 0' );
	offer_check( '2027-02-14T00:00' === bsc_offer_format_local( bsc_offer_parse_local( '2027-02-14T00:00' ) ), 'format round trip' );

	// Next boundary and scheduled events.
	offer_check( bsc_offer_next_boundary( $now ) > $now, 'next boundary exists' );
	bsc_offer_schedule_events( $future );
	offer_check( false !== wp_next_scheduled( BSC_OFFER_BOUNDARY_EVENT, array( $future ) ), 'boundary event scheduled' );
	bsc_offer_schedule_events( $expired );
	offer_check( false === wp_next_scheduled( BSC_OFFER_BOUNDARY_EVENT, array( $expired ) ), 'no event for past boundaries' );
	$purged = 0;
	add_action( 'bsc_purge_page_cache', static function () use ( &$purged ) { ++$purged; } );
	bsc_offer_run_boundary( $future );
	offer_check( 1 === $purged, 'boundary purges page cache' );
	wp_clear_scheduled_hook( BSC_OFFER_BOUNDARY_EVENT, array( $future ) );

	// Calendar.
	$calendar = bsc_offer_calendar();
	$mother   = bsc_offer_event_date( $calendar['dia_de_la_madre'], 2027 );
	offer_check( '2027-05-09' === $mother->format( 'Y-m-d' ), 'Día de la Madre 2027 = 9 mayo' );
	offer_check( '2026-09-19' === bsc_offer_event_date( $calendar['amor_y_amistad'], 2026 )->format( 'Y-m-d' ), 'Amor y Amistad 2026 = 19 sep' );
	offer_check( '2026-11-27' === bsc_offer_event_date( $calendar['black_friday'], 2026 )->format( 'Y-m-d' ), 'Black Friday 2026 = 27 nov' );
	offer_check( '2027-02-14' === bsc_offer_event_date( $calendar['san_valentin'], 2027 )->format( 'Y-m-d' ), 'San Valentín fixed' );
	$suggestions = bsc_offer_suggestions( gmmktime( 12, 0, 0, 12, 30, 2026 ) );
	offer_check( 6 === count( $suggestions ) && 'San Valentín' === $suggestions[0]['label'] && '2027-02-07T00:00' === $suggestions[0]['starts'], 'suggestions are the next occurrences, sorted' );
	offer_check( '2027-12-25' === ( array_values( array_filter( $suggestions, static fn( $s ) => 0 === strpos( $s['key'], 'navidad' ) ) )[0]['date'] ), 'Navidad rolls to next year after Dec 25' );

	// Admin save: end before start is dropped.
	wp_set_current_user( 1 );
	$campaign = bsc_campaign_make_link( array( 'channel' => 'instagram', 'campaign' => 'oferta-dem06', 'destination' => 'home' ) );
	add_filter( 'pre_option_bsc_campaign_links', static fn() => array( $campaign ) );
	ob_start();
	bsc_offer_render_slide_box( get_post( $always ) );
	$box = ob_get_clean();
	offer_check( str_contains( $box, 'name="bsc_offer_campaign"' ) && str_contains( $box, 'utm_campaign=oferta-dem06' ), 'editor offers a measured link from DEM-03' );
	$_POST = array(
		'bsc_offer_nonce'     => wp_create_nonce( 'bsc_offer_schedule_save' ),
		'bsc_offer_campaign'  => $campaign['url'],
		'bsc_offer_starts_at' => '2030-05-02T08:00',
		'bsc_offer_ends_at'   => '2030-05-01T08:00',
	);
	bsc_offer_save_slide( $always );
	offer_check( $campaign['url'] === get_post_meta( $always, BSC_OFFER_LINK_META, true ), 'slide keeps the chosen campaign URL' );
	$_POST['bsc_offer_campaign'] = 'https://example.invalid/unknown';
	bsc_offer_save_slide( $always );
	offer_check( $campaign['url'] === get_post_meta( $always, BSC_OFFER_LINK_META, true ), 'an unknown destination cannot replace the registered link' );
	offer_check( (int) get_post_meta( $always, BSC_OFFER_STARTS_META, true ) === bsc_offer_parse_local( '2030-05-02T08:00' ) && '' === (string) get_post_meta( $always, BSC_OFFER_ENDS_META, true ), 'save keeps start and drops invalid end' );
	$_POST['bsc_offer_nonce'] = 'bad';
	$_POST['bsc_offer_starts_at'] = '';
	bsc_offer_save_slide( $always );
	offer_check( (int) get_post_meta( $always, BSC_OFFER_STARTS_META, true ) > 0, 'bad nonce changes nothing' );
	$_POST = array();
	wp_clear_scheduled_hook( BSC_OFFER_BOUNDARY_EVENT, array( $always ) );

	// Cache headers: the single page-cache implementation clamps the front page TTL to the next boundary.
	$GLOBALS['wp_query'] = new WP_Query();
	$GLOBALS['wp_query']->is_home = true;
	$GLOBALS['wp_query']->is_front_page = true;
	update_post_meta( $running, BSC_OFFER_ENDS_META, time() + 40 );
	wp_set_current_user( 0 );
	$ttl     = bsc_offer_cache_ttl( 300 );
	offer_check( $ttl >= 1 && $ttl <= 40 && 7 === bsc_offer_cache_ttl( 7, time() ), 'offer cache TTL never outlives the next boundary nor the default' );
	$headers = bsc_frontend_page_cache_headers( array() );
	offer_check( preg_match( '/s-maxage=(\d+)/', $headers['Cache-Control'], $m ) && (int) $m[1] <= 40 && (int) $m[1] >= 1 && $headers['X-Accel-Expires'] === $m[1], 'front page s-maxage clamped to next boundary' );
	offer_check( 1 === count( array_filter( (array) ( $GLOBALS['wp_filter']['wp_headers']->callbacks[ PHP_INT_MAX ] ?? array() ), static fn( $cb ) => is_string( $cb['function'] ) && str_contains( $cb['function'], 'cache' ) ) ), 'a single wp_headers filter sets the page cache window' );

	// Coupons.
	if ( class_exists( 'WC_Coupon' ) ) {
		$coupon = new WC_Coupon();
		$coupon->set_code( 'zzoffer' . wp_generate_password( 6, false ) );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->update_meta_data( BSC_OFFER_STARTS_META, time() + 3600 );
		$coupon_ids[] = $coupon->save();
		wp_set_current_user( 1 );
		$_POST = array( 'bsc_offer_nonce' => wp_create_nonce( 'bsc_offer_schedule_save' ), 'bsc_offer_campaign' => $campaign['url'], 'bsc_offer_starts_at' => bsc_offer_format_local( time() + 3600 ) );
		bsc_offer_save_coupon( $coupon->get_id(), $coupon );
		offer_check( $campaign['url'] === ( new WC_Coupon( $coupon->get_id() ) )->get_meta( BSC_OFFER_LINK_META ), 'coupon can share the same measured campaign' );
		$_POST = array();
		wp_set_current_user( 0 );
		$thrown = null;
		try {
			bsc_offer_validate_coupon( true, $coupon );
		} catch ( Exception $e ) {
			$thrown = $e;
		}
		offer_check( $thrown && BSC_OFFER_COUPON_NOT_YET === $thrown->getCode() && str_contains( $thrown->getMessage(), 'aún no está disponible' ), 'future coupon rejected with Spanish message' );
		offer_check( str_contains( bsc_coupon_error_in_spanish( BSC_OFFER_COUPON_NOT_YET, $coupon ), 'Empieza el' ), 'AJAX translator keeps start message' );
		$coupon->update_meta_data( BSC_OFFER_STARTS_META, time() - 5 );
		offer_check( true === bsc_offer_validate_coupon( true, $coupon ), 'started coupon passes' );
		$coupon->delete_meta_data( BSC_OFFER_STARTS_META );
		offer_check( true === bsc_offer_validate_coupon( true, $coupon ), 'coupon without start passes' );
		$coupon->update_meta_data( BSC_OFFER_STARTS_META, time() + 3600 );
		$coupon->save();
		WC()->cart ?: wc_load_cart();
		$verdict = ( new WC_Discounts( WC()->cart ) )->is_coupon_valid( $coupon );
		offer_check( is_wp_error( $verdict ) && str_contains( $verdict->get_error_message(), 'aún no está disponible' ), 'WooCommerce validation rejects the future coupon' );
	}
	// OFF state: behaves like MVP2.
	update_option( 'bsc_offer_schedule_enabled', 0 );
	offer_check( ! bsc_offer_schedule_enabled(), 'switch reads as off' );
	$off_args = bsc_offer_filter_slides_args( array( 'post_type' => 'home_slide' ) );
	offer_check( isset( $off_args['meta_query']['bsc_offer_end'] ) && ! isset( $off_args['meta_query']['bsc_offer_start'] ), 'off: slide query keeps only the end date' );
	$off_ids = get_posts( bsc_offer_filter_slides_args( array( 'post_type' => 'home_slide', 'post_status' => 'publish', 'post__in' => $slides, 'posts_per_page' => -1, 'fields' => 'ids' ) ) );
	offer_check( ! in_array( $expired, $off_ids, true ), 'off: an expired promotion is still hidden (safety rule)' );
	offer_check( in_array( $future, $off_ids, true ) && in_array( $running, $off_ids, true ) && in_array( $zero, $off_ids, true ), 'off: start dates are ignored, slides without an end stay' );
	$future_start = time() + 31;
	update_post_meta( $future, BSC_OFFER_STARTS_META, $future_start );
	offer_check( $future_start !== bsc_offer_next_boundary() && bsc_offer_next_boundary() > time(), 'off: cache boundary follows end dates only' );
	bsc_offer_schedule_events( $future );
	offer_check( false === wp_next_scheduled( BSC_OFFER_BOUNDARY_EVENT, array( $future ) ), 'off: no events scheduled' );
	$purged = 0;
	bsc_offer_run_boundary( $future );
	offer_check( 0 === $purged, 'off: boundary does not purge' );
	require_once ABSPATH . 'wp-admin/includes/template.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';
	global $wp_meta_boxes;
	unset( $wp_meta_boxes['home_slide'] );
	bsc_offer_add_slide_box();
	offer_check( ! empty( $wp_meta_boxes['home_slide']['side']['default']['bsc_offer_schedule'] ), 'off: the end date box stays available' );
	ob_start();
	bsc_offer_render_slide_box( get_post( $running ) );
	$box = ob_get_clean();
	offer_check( str_contains( $box, 'name="bsc_offer_ends_at"' ) && ! str_contains( $box, 'bsc_offer_starts_at' ) && ! str_contains( $box, 'data-bsc-offer-suggestion' ), 'off: box shows only the end date, no start nor calendar' );
	ob_start();
	bsc_offer_render_coupon_field();
	offer_check( '' === ob_get_clean(), 'off: coupon field hidden' );
	if ( class_exists( 'WC_Coupon' ) ) {
		$off_coupon = new WC_Coupon();
		$off_coupon->update_meta_data( BSC_OFFER_STARTS_META, time() + 3600 );
		offer_check( true === bsc_offer_validate_coupon( true, $off_coupon ), 'off: future coupon is not blocked' );
	}
	wp_set_current_user( 1 );
	ob_start();
	bsc_offer_render_slide_box( get_post( $running ) );
	offer_check( ! str_contains( ob_get_clean(), 'bsc_offer_campaign' ), 'off: no campaign selector even for a manager' );
	$_POST = array( 'bsc_offer_nonce' => wp_create_nonce( 'bsc_offer_schedule_save' ), 'bsc_offer_starts_at' => '2031-01-01T00:00', 'bsc_offer_ends_at' => '2031-02-01T00:00' );
	bsc_offer_save_slide( $zero );
	offer_check( '' === (string) get_post_meta( $zero, BSC_OFFER_STARTS_META, true ) && bsc_offer_parse_local( '2031-02-01T00:00' ) === (int) get_post_meta( $zero, BSC_OFFER_ENDS_META, true ), 'off: save ignores the start and keeps the end date' );
	$_POST['bsc_offer_ends_at'] = '';
	$kept_start = (int) get_post_meta( $running, BSC_OFFER_STARTS_META, true );
	bsc_offer_save_slide( $running );
	offer_check( $kept_start === (int) get_post_meta( $running, BSC_OFFER_STARTS_META, true ) && '' === (string) get_post_meta( $running, BSC_OFFER_ENDS_META, true ), 'off: clearing the end keeps the stored start' );
	offer_check( false === wp_next_scheduled( BSC_OFFER_BOUNDARY_EVENT, array( $zero ) ), 'off: saving an end date schedules no event' );
	$_POST = array();
	echo "OK\n";
} finally {
	if ( null === $switch_before ) { delete_option( 'bsc_offer_schedule_enabled' ); } else { update_option( 'bsc_offer_schedule_enabled', $switch_before ); }
	if ( null === $version_before ) { delete_option( 'bsc_offer_schedule_version' ); } else { update_option( 'bsc_offer_schedule_version', $version_before, false ); }
	foreach ( $slides as $id ) {
		wp_clear_scheduled_hook( BSC_OFFER_BOUNDARY_EVENT, array( $id ) );
		wp_delete_post( $id, true );
	}
	foreach ( $coupon_ids as $id ) {
		wp_delete_post( $id, true );
	}
}
