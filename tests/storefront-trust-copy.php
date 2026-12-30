<?php
/** Render the FAQ fallback and checkout guarantees without a live store. Run with php -n. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
function bsc_render_static_page_template( array $args ): void {
	$args['fallback_callback']();
}
function esc_html( $text ) { return htmlspecialchars( (string) $text ); }
function esc_attr( $text ) { return esc_html( $text ); }
function esc_url( $url ) { return esc_html( $url ); }
function get_template_directory_uri() { return 'https://example.invalid'; }
function home_url( $path = '' ) { return 'https://example.invalid' . $path; }
// The FAQ shares its returns section with the shipping policy (#366).
function get_template_part( $slug ) { require dirname( __DIR__ ) . '/' . $slug . '.php'; }
function bsc_get_whatsapp_display() { return 'WhatsApp'; }
function wp_kses( $text, $tags ) { return strip_tags( $text, '<strong>' ); }
function get_option( $name, $default ) { return $default; }
function bsc_get_bogota_shipping_price() { return 10000; }
function bsc_get_other_shipping_price() { return 15000; }
function bsc_get_san_andres_shipping_price() { return 30000; }
function bsc_format_cop_shipping_price( $amount ) { return (string) $amount; }
function add_filter( $hook, $callback ) { $GLOBALS['bsc_test_filters'][ $hook ] = $callback; }
function is_admin() { return ! empty( $GLOBALS['bsc_test_admin'] ); }
function wp_doing_cron() { return false; }

require dirname( __DIR__ ) . '/inc/seo/trust-copy.php';
require dirname( __DIR__ ) . '/components/checkout/class-bsc-checkout-main-view.php';
class BSC_Trust_Test_View extends BSC_Checkout_Main_View {
	// No checkout session or payment fields are needed to render the guarantees.
	public function __construct() {}
	public function guarantees(): void {
		$this->render_trust_signals();
	}
}

ob_start();
require dirname( __DIR__ ) . '/page-faq.php';
$faq = ob_get_clean();
ob_start();
( new BSC_Trust_Test_View() )->guarantees();
$checkout = ob_get_clean();
foreach ( array( 'FAQ' => $faq, 'Checkout' => $checkout ) as $label => $html ) {
	$text = html_entity_decode( strip_tags( $html ), ENT_QUOTES, 'UTF-8' );
	if ( 1 !== substr_count( $text, '+8 años de experiencia' ) || preg_match( '/\b(?:5|15) años\b|[a-z](?:aacute|ntilde);/iu', $text ) ) {
		throw new RuntimeException( $label . ' has conflicting or malformed experience copy.' );
	}
	echo "PASS $label shows a single eight-year experience statement\n";
}
if ( ! str_contains( $faq, '300000' ) ) {
	throw new RuntimeException( 'FAQ must display the free shipping threshold' );
}
$old = 'Skincare coreano 100% original en Colombia. +15 años de experiencia, asesoría personalizada.';
$expected = 'Skincare coreano 100% original en Colombia. +8 años de experiencia, asesoría personalizada.';
$personal = 'Hace más de 15 años probé mi primer producto coreano';
if ( ! str_contains( file_get_contents( dirname( __DIR__ ) . '/components/product-category.php' ), $personal ) ) {
	throw new RuntimeException( 'The first-person account must be kept separate from commercial claims' );
}
foreach ( array( 'option_blogdescription', 'option_bsc_seo_default_description' ) as $hook ) {
	$filter = $GLOBALS['bsc_test_filters'][ $hook ];
	$GLOBALS['bsc_test_admin'] = false;
	if ( $expected !== $filter( $old ) || $expected !== $filter( $expected ) || $personal !== $filter( $personal ) || false !== $filter( false ) ) {
		throw new RuntimeException( 'Unexpected change to public description' );
	}
	$GLOBALS['bsc_test_admin'] = true;
	if ( $old !== $filter( $old ) ) {
		throw new RuntimeException( 'Administration must still show the actual stored value' );
	}
	echo "PASS $hook separates store experience from the founder's story and preserves the stored setting\n";
}

// One source of truth: the four claims render identically wherever they appear.
$claims = array(
	'experience' => '+8 años de experiencia',
	'shipping'   => 'Envío gratis desde 300000',
	'payment'    => 'Pago seguro con Wompi',
	'originals'  => '100 % originales',
);
if ( $claims !== bsc_trust_items() ) {
	throw new RuntimeException( 'Trust claims drifted from the agreed copy: ' . json_encode( bsc_trust_items(), JSON_UNESCAPED_UNICODE ) );
}
echo "PASS Shared trust claims match the agreed copy\n";
$faq_text   = html_entity_decode( strip_tags( $faq ), ENT_QUOTES, 'UTF-8' );
$checkout_t = html_entity_decode( strip_tags( $checkout ), ENT_QUOTES, 'UTF-8' );
foreach ( array( 'payment', 'originals' ) as $key ) {
	foreach ( array( 'FAQ' => $faq_text, 'Checkout' => $checkout_t ) as $label => $text ) {
		if ( 1 !== substr_count( $text, $claims[ $key ] ) ) {
			throw new RuntimeException( "$label must show '{$claims[$key]}' exactly once" );
		}
	}
}
if ( str_contains( $faq_text, 'efectivo' ) || str_contains( $checkout_t, 'efectivo' ) ) {
	throw new RuntimeException( 'Cash is not an online payment method; Wompi is the only gateway' );
}
echo "PASS FAQ and checkout repeat the payment and authenticity claims without cash\n";
