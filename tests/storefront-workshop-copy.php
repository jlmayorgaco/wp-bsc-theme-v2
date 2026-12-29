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
foreach ( array( '', 'https://wa.link/clase', 'https://wa.me/123', 'https://api.whatsapp.com/send', $agenda_link ) as $destination ) {
	verify( array( 'Ver fechas y cupos', $agenda_link ) === bsc_workshops_slide_cta( '¡ Quierooo asistir !', $destination ), 'cached slide directs to the agenda without promising a seat' );
}
verify( array( 'Ver fechas y cupos', '/talleres/?utm_source=ig#talleres-agenda' ) === bsc_workshops_slide_cta( 'Quiero asistir', '/talleres/?utm_source=ig' ), 'workshop campaign source preserved' );
foreach ( array( array( 'Escríbenos', 'https://wa.me/123' ), array( 'Quiero asistir', 'https://example.net/talleres/' ) ) as $other ) {
	verify( $other === bsc_workshops_slide_cta( ...$other ), 'unrelated slide unchanged' );
}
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
