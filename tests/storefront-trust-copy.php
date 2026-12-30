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
function wp_kses( $text, $tags ) { return strip_tags( $text, '<strong>' ); }
function get_option( $name, $default ) { return $default; }
function bsc_get_bogota_shipping_price() { return 10000; }
function bsc_get_other_shipping_price() { return 15000; }
function bsc_get_san_andres_shipping_price() { return 30000; }
function bsc_format_cop_shipping_price( $amount ) { return (string) $amount; }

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
	if ( 1 !== preg_match_all( '/más de 8 años/iu', $text ) || preg_match( '/\b(?:5|15) años\b|[a-z](?:aacute|ntilde);/iu', $text ) ) {
		throw new RuntimeException( $label . ' has conflicting or malformed experience copy.' );
	}
	echo "PASS $label shows a single eight-year experience statement\n";
}
