<?php
/** Offline storefront regression checks. Run with php -n tests/storefront-workshop-copy.php. */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
define( 'ABSPATH', __DIR__ );
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function wp_parse_url( $url, $component ) {
	return parse_url( $url, $component );
}
function bsc_workshops_public_url() {
	return 'https://example.org/talleres/';
}
function get_option( $name, $default ) {
	return 'bsc_free_shipping_threshold' === $name ? $GLOBALS['threshold'] : $default;
}
require dirname( __DIR__ ) . '/plugins/talleres/store.php';
require dirname( __DIR__ ) . '/inc/shipping-rates.php';
require dirname( __DIR__ ) . '/inc/product/description.php';

function verify( $condition, $label ) {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
	echo "OK $label\n";
}

$now = time();
$future = array( 'start' => $now + 86400, 'open' => true, 'capacity' => 2 );
$past = array( 'start' => $now - 86400 ) + $future;
$closed = array( 'open' => false ) + $future;
$later = array( 'start' => $now + 172800 ) + $future;
$cases = array(
	'no dates' => array( array(), array(), 'upcoming' ),
	'ended' => array( array( $past ), array( 2 ), 'ended' ),
	'closed early' => array( array( $closed ), array( 1 ), 'upcoming' ),
	'zero capacity' => array( array( array( 'capacity' => 0 ) + $future ), array(), 'upcoming' ),
	'full' => array( array( $past, $future ), array( 0, 2 ), 'full' ),
	'open' => array( array( $future ), array( 1 ), 'open' ),
	'manual label' => array( array( array( 'start' => 0 ) + $future ), array(), 'open' ),
);
foreach ( $cases as $label => list( $slots, $counts, $expected ) ) {
	$result = bsc_workshops_agenda_state( array( 'slots' => $slots, 'price' => 100 ), $counts, $now );
	verify( $expected === $result['status'], $label );
}
$slots = array( 'past' => $past, 'full' => $future, 'available' => $later );
$state = bsc_workshops_agenda_state( array( 'slots' => $slots, 'price' => 100 ), array( 'full' => 2 ), $now );
verify( $state['next'] === $later['start'] && ! isset( $state['slots']['past'] ), 'only bookable dates drive countdown' );
verify( array_keys( $state['open'] ) === array( 'available' ), 'booking key preserved' );
$agenda_link = bsc_workshops_public_url() . '#talleres-agenda';
$open_now   = array( 'open' => true );
$closed_now = array( 'open' => false );
foreach ( array( '', 'https://wa.link/clase', 'https://wa.me/123', 'https://api.whatsapp.com/send', $agenda_link ) as $destination ) {
	verify( array( 'Ver fechas y cupos', $agenda_link ) === bsc_workshops_slide_cta( '¡ Quierooo asistir !', $destination, $open_now ), 'cached slide directs to the agenda without promising a seat' );
}
verify( array( 'Ver fechas y cupos', '/talleres/?utm_source=ig#talleres-agenda' ) === bsc_workshops_slide_cta( 'Quiero asistir', '/talleres/?utm_source=ig', $open_now ), 'workshop campaign source preserved' );
foreach ( array( array( 'Escríbenos', 'https://wa.me/123' ), array( 'Quiero asistir', 'https://example.net/talleres/' ) ) as $other ) {
	verify( $other === bsc_workshops_slide_cta( ...$other, ...array( $open_now ) ), 'unrelated slide unchanged' );
}
// CAP-12: nothing offers a seat when no date can be booked.
foreach ( array( '', 'https://wa.link/clase', $agenda_link, 'https://example.org/talleres/?utm_source=ig' ) as $destination ) {
	$cta = bsc_workshops_slide_cta( 'Quiero asistir', $destination, $closed_now );
	verify( 'Avísame de nuevas fechas' === $cta[0] && str_ends_with( $cta[1], '#talleres-agenda' ), 'closed agenda swaps the booking invitation for a notice request' );
	verify( ! preg_match( '/agotad|finaliz|asistir|reserv/iu', $cta[0] ), 'closed agenda uses no sold-out or booking language' );
}
verify( 'https://example.org/talleres/?utm_source=ig#talleres-agenda' === bsc_workshops_slide_cta( 'Reserva tu cupo', 'https://example.org/talleres/?utm_source=ig', $closed_now )[1], 'closed agenda keeps the campaign source' );
verify( array( 'Conoce los talleres', 'https://example.org/talleres/' ) === bsc_workshops_slide_cta( 'Conoce los talleres', 'https://example.org/talleres/', $open_now ), 'neutral label to an open agenda is untouched' );
verify( 'Avísame de nuevas fechas' === bsc_workshops_slide_cta( 'Conoce los talleres', 'https://example.org/talleres/', $closed_now )[0], 'any agenda link is neutral when closed' );
verify( array( 'Escríbenos', 'https://wa.me/123' ) === bsc_workshops_slide_cta( 'Escríbenos', 'https://wa.me/123', $closed_now ), 'unrelated slide unchanged when closed' );
verify( bsc_workshops_slide_is_promo( 'Quiero asistir', '' ) && bsc_workshops_slide_is_promo( 'Hola', 'https://example.org/talleres/' ) && ! bsc_workshops_slide_is_promo( 'Compra', 'https://example.org/shop/' ), 'workshop promotion detection' );
$booking_labels = array( '¡ Quierooo asistir !' => true, 'Reserva ya' => true, 'Cupos limitados' => true, 'Inscríbete' => true, 'Ver tienda' => false );
foreach ( $booking_labels as $label => $expected ) {
	verify( $expected === bsc_workshops_is_booking_label( $label ), "booking label: $label" );
}
$a = array( 'settings' => array( 'slots' => array( 'full' => $future, 'past' => $past, 'later' => $later ), 'price' => 100 ), 'counts' => array( 'full' => 2 ) );
$avail = bsc_workshops_availability_from( array( 7 => $a ), $now );
verify( $avail['open'] && 'later' === $avail['slot'] && 7 === $avail['workshop'] && $later['start'] === $avail['expires'], 'availability skips full and past dates and points at the next real one' );
$none = bsc_workshops_availability_from( array( 7 => array( 'settings' => array( 'slots' => array( 'p' => $past, 'z' => array( 'capacity' => 0 ) + $future, 'c' => $closed ), 'price' => 100 ), 'counts' => array() ) ), $now );
verify( ! $none['open'] && 0 === $none['expires'] && 0 === $none['workshop'], 'past, zero-capacity and closed dates leave nothing to offer' );
verify( ! bsc_workshops_availability_from( array(), $now )['open'], 'no workshops, no offer' );
$expired_between = bsc_workshops_availability_from( array( 7 => $a ), $later['start'] + 1 );
verify( ! $expired_between['open'], 'the answer turns closed once the last open date has started' );
verify( 90 === bsc_workshops_unit_price( 100, 2 ), 'two seats keep existing discount' );
foreach ( array( 300000 => 'En compras desde $300.000 COP', 0 => 'En todas las compras', 125000 => 'En compras desde $125.000 COP' ) as $threshold => $message ) {
	verify( $message === bsc_free_shipping_copy(), "shipping $threshold" );
}
$copy = '<b>¡Hidratación!</b> :contentReference[oaicite:10]{index=10}50 ml';
verify( '<b>¡Hidratación!</b> 50 ml' === bsc_clean_product_description( $copy ), 'remove only leaked token' );
verify( 'referencia [A] {index=2}' === bsc_clean_product_description( 'referencia [A] {index=2}' ), 'ordinary text preserved' );
verify( '<em>Suave</em>, sin perfume.' === bsc_clean_product_description( '<em>Suave</em> :contentReference[oaicite:1]{index=1}, sin perfume contentReference[oaicite:2]{index=2}.' ), 'preserve markup and punctuation around repeated tokens' );
verify( '<p><span>Sin perfume.</span></p>' === bsc_clean_product_description( '<p><span>Sin perfume.</span> :contentReference[oaicite:0]{index=0}</p>' ), 'preserve formatted paragraph endings' );
verify( "Texto.\nNuevo párrafo." === bsc_clean_product_description( "Texto. :ContentReference[oaicite:1]{index=1}\nNuevo párrafo." ), 'preserve explicit line breaks' );
