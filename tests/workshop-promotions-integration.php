<?php
/**
 * CAP-12 / #170: promotions never offer a workshop date without seats or a promotion already ended.
 * Uses fixture workshops and slides, restricted by filter so real data does not interfere, and deletes them.
 * Run with BSC_LOCAL_INTEGRATION=1.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };

global $wpdb;
$table   = bsc_workshops_table();
$tag     = 'cap12-' . wp_generate_password( 6, false );
$posts   = array();
$rev     = get_option( 'bsc_workshops_availability_rev', null );
$now     = time();
$start   = $now + 3 * DAY_IN_SECONDS;
$guard   = static function ( array $all ) use ( &$posts ): array {
	return array_values( array_filter( $all, static fn( $p ) => in_array( $p->ID, $posts['workshops'] ?? array(), true ) ) );
};
$posts['workshops'] = array();
try {
	$workshop = wp_insert_post( array( 'post_type' => 'bsc_workshop', 'post_title' => 'Taller ' . $tag, 'post_status' => 'publish' ) );
	$posts['workshops'][] = $workshop;
	update_post_meta( $workshop, '_bsc_workshop_settings', array( 'price' => 50000, 'slots' => array(
		'aaaa' => array( 'label' => 'pasada', 'capacity' => 5, 'start' => $now - DAY_IN_SECONDS, 'open' => true ),
		'bbbb' => array( 'label' => 'proxima', 'capacity' => 1, 'start' => $start, 'open' => true ),
	) ) );
	add_filter( 'bsc_workshops_availability_posts', $guard );

	$a = bsc_workshops_public_availability( $now );
	$c( $a['open'] && $workshop === $a['workshop'] && 'bbbb' === $a['slot'] && $start === $a['expires'], 'fixture with a seat is bookable and points at its date' );
	$c( array( 'Ver fechas y cupos', bsc_workshops_public_url() . '#talleres-agenda' ) === bsc_workshops_slide_cta( 'Quiero asistir', '', $a ), 'open date keeps the agenda invitation' );
	$ttl = bsc_workshops_cache_ttl( 300, $now );
	$c( 300 === $ttl, 'far date keeps the regular cache window' );
	$c( 60 === bsc_workshops_cache_ttl( 300, $start - 60 ), 'cache window shrinks to the minute the date starts' );
	$c( 1 === bsc_workshops_cache_ttl( 300, $start - 1 ) && 120 === bsc_workshops_cache_ttl( 300, $now, $now + 120 ), 'cache never outlives a date or a promotion' );

	$inserted = $wpdb->insert( $table, array(
		'workshop_id' => $workshop, 'slot_key' => 'bbbb', 'order_id' => 0, 'email_hash' => hash( 'sha256', $tag ),
		'name' => 'Fixture', 'email' => '', 'seats' => 1, 'amount' => 0, 'status' => 'confirmed', 'created_at' => $now,
	) );
	$c( 1 === $inserted, 'fixture booking fills the last seat' );
	$a = bsc_workshops_public_availability( $now );
	$c( ! $a['open'] && 0 === $a['expires'], 'zero remaining capacity closes the offer' );
	$cta = bsc_workshops_slide_cta( 'Quiero asistir', 'https://wa.link/clase', $a );
	$c( 'Avísame de nuevas fechas' === $cta[0], 'closed offer asks for a notice instead of a booking' );
	$c( ! bsc_workshops_availability_from( array( $workshop => array( 'settings' => bsc_workshops_settings( $workshop ), 'counts' => bsc_workshops_counts( $workshop ) ) ), $start + 1 )['open'], 'after the date starts nothing is offered' );

	$fired = 0;
	add_action( 'bsc_workshops_availability_changed', static function () use ( &$fired ) { $fired++; } );
	bsc_workshops_availability_changed( 'test' );
	$c( 1 === $fired && get_option( 'bsc_workshops_availability_rev' ) !== $rev, 'a capacity change notifies cache layers' );

	// Home slides: a promotion past its end date (single end date of inc/offer-schedule.php) leaves the
	// query even with the scheduling switch off and even if the page was cached.
	$switch_filter = static fn() => 0;
	add_filter( 'pre_option_bsc_offer_schedule_enabled', $switch_filter );
	$c( ! bsc_offer_schedule_enabled(), 'scheduling switch is off for the expiry checks' );
	$fixture_slides = array();
	$make   = static function ( string $title, array $meta ) use ( &$fixture_slides, $tag ): int {
		$id = wp_insert_post( array( 'post_type' => 'home_slide', 'post_title' => $title . ' ' . $tag, 'post_status' => 'publish', 'menu_order' => -1000 ) );
		foreach ( $meta as $k => $v ) {
			update_post_meta( $id, $k, $v );
		}
		$fixture_slides[] = $id;
		return $id;
	};
	$promo   = $make( 'taller cerrado', array( '_slide_button_text' => 'Quiero asistir', '_slide_button_link' => 'https://wa.link/clase', '_slide_subtitle' => 'Sábado 10 de enero' ) );
	$ended   = $make( 'vencida', array( BSC_OFFER_ENDS_META => $now - 60 ) );
	$running = $make( 'vigente', array( BSC_OFFER_ENDS_META => $now + HOUR_IN_SECONDS ) );
	$forever = $make( 'sin fecha', array( BSC_OFFER_ENDS_META => '' ) );
	$ids     = wp_list_pluck( bsc_home_slides_query()->posts, 'ID' );
	$c( ! in_array( $ended, $ids, true ), 'an ended promotion is not queried' );
	$c( in_array( $running, $ids, true ) && in_array( $forever, $ids, true ) && in_array( $promo, $ids, true ), 'running and open-ended slides are kept' );
	$next = bsc_offer_next_boundary( $now );
	$c( $next > $now && $next <= $now + HOUR_IN_SECONDS && bsc_offer_cache_ttl( 2 * HOUR_IN_SECONDS, $now ) <= HOUR_IN_SECONDS, 'the home cache window follows the next ending promotion' );

	// Render the real carousel with no bookable date.
	ob_start();
	include get_template_directory() . '/components/swiper.php';
	$html = ob_get_clean();
	$c( false === strpos( $html, 'Sábado 10 de enero' ) && false !== strpos( $html, 'Próximas fechas pronto.' ), 'a workshop slide drops its date copy when nothing is bookable' );
	$c( false !== strpos( $html, 'Avísame de nuevas fechas' ) && false === stripos( $html, 'Quiero asistir' ), 'the slide button asks for a notice' );
	$c( false === strpos( $html, 'vencida ' . $tag ), 'the ended slide is not rendered' );
	$c( false !== strpos( $html, 'data-bsc-ends-at="' . ( $now + HOUR_IN_SECONDS ) . '"' ), 'a running promotion carries its end for the browser' );
	$c( 1 === preg_match( '/loading="eager"/', $html ) && substr_count( $html, 'loading="eager"' ) >= min( 2, substr_count( $html, 'swiper-slide bsc-swiper__slide' ) ), 'the first two slides load eagerly' );
} finally {
	remove_filter( 'bsc_workshops_availability_posts', $guard );
	remove_filter( 'pre_option_bsc_offer_schedule_enabled', $switch_filter ?? '__return_false' );
	foreach ( $fixture_slides ?? array() as $id ) {
		wp_delete_post( $id, true );
	}
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE email_hash = %s", hash( 'sha256', $tag ) ) );
	foreach ( $posts['workshops'] as $id ) {
		wp_delete_post( $id, true );
	}
	null === $rev ? delete_option( 'bsc_workshops_availability_rev' ) : update_option( 'bsc_workshops_availability_rev', $rev, false );
}
echo "$ok passed, $bad failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
