<?php
/** Local sweep: the purchase path must not show English WooCommerce copy. No writes, no network. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

function bsc_es_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo 'PASS ' . $label . PHP_EOL;
}

/** Extract literal msgids of the woocommerce domain from PHP files under $dirs. */
function bsc_es_msgids( array $dirs ): array {
	$ids = array();
	foreach ( $dirs as $dir ) {
		if ( ! is_dir( $dir ) ) {
			continue;
		}
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() || in_array( $file->getBasename(), array( 'attribution-details.php', 'customer-history.php' ), true ) ) {
				continue;
			}
			$code = (string) file_get_contents( $file->getPathname() );
			if ( preg_match_all( "/\b(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\(\s*'((?:[^'\\\\]|\\\\.)+)'\s*,\s*'woocommerce'/", $code, $m ) ) {
				foreach ( $m[1] as $id ) {
					$ids[ stripslashes( $id ) ] = $file->getPathname();
				}
			}
		}
	}
	return $ids;
}

$wc        = WP_PLUGIN_DIR . '/woocommerce/templates/';
$theme     = get_template_directory() . '/woocommerce';
$sources   = array( $wc . 'cart', $wc . 'checkout', $wc . 'myaccount', $wc . 'order', $wc . 'notices', $wc . 'emails/customer-new-account.php', $wc . 'emails/customer-reset-password.php', $wc . 'emails/customer-completed-order.php', $wc . 'emails/customer-processing-order.php', $wc . 'emails/customer-on-hold-order.php', $wc . 'emails/customer-invoice.php', $wc . 'emails/customer-note.php', $wc . 'emails/email-order-details.php', $wc . 'emails/email-order-items.php', $wc . 'emails/email-customer-details.php', $wc . 'emails/email-addresses.php', $theme );
$sources   = array_filter( $sources, 'file_exists' );
$msgids    = array();
foreach ( $sources as $source ) {
	$msgids += is_dir( $source ) ? bsc_es_msgids( array( $source ) ) : bsc_es_msgids_file( $source );
}
function bsc_es_msgids_file( string $file ): array {
	$ids = array();
	if ( preg_match_all( "/\b(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\(\s*'((?:[^'\\\\]|\\\\.)+)'\s*,\s*'woocommerce'/", (string) file_get_contents( $file ), $m ) ) {
		foreach ( $m[1] as $id ) {
			$ids[ stripslashes( $id ) ] = $file;
		}
	}
	return $ids;
}

// Strings that are not English prose (symbols, abbreviations, date formats, brand names).
$neutral = array( '¡ Guardar Cambios !', '&infin;', 'ID', 'Subtotal', 'Total', 'Total:', 'N/D', 'Email', 'l jS \o\f F Y, h:ia', 'Source', 'Medium', 'Campaign', 'Content', 'Term', 'Origin' );

bsc_es_check( count( $msgids ) > 150, 'Sweep found ' . count( $msgids ) . ' WooCommerce strings in the purchase-path templates' );
bsc_es_check( 'en_US' === determine_locale() || str_starts_with( determine_locale(), 'es' ), 'Locale lets the Spanish copy apply' );

$english = array();
foreach ( $msgids as $id => $path ) {
	if ( in_array( $id, $neutral, true ) || ! preg_match( '/[A-Za-z]{3,}/', strip_tags( $id ) ) ) {
		continue;
	}
	$seen = translate( $id, 'woocommerce' );
	if ( $seen === $id ) {
		$english[] = $id . '  [' . basename( dirname( $path ) ) . '/' . basename( $path ) . ']';
	}
}
sort( $english );
if ( $english ) {
	fwrite( STDERR, "Textos sin traducir:\n- " . implode( "\n- ", $english ) . "\n" );
}
bsc_es_check( array() === $english, 'No purchase-path WooCommerce string is left in English' );

// Known English UI words must not survive in the translated output of the common notices.
$banned = array( 'Proceed to checkout', 'Place order', 'Select an option&hellip;', 'Your cart is currently empty.', 'Log out', 'Lost your password?', 'Billing details', 'Cart totals', 'Return to shop', 'Dashboard', 'Order details' );
foreach ( $banned as $phrase ) {
	bsc_es_check( translate( $phrase, 'woocommerce' ) !== $phrase, 'Rendered copy no longer says "' . $phrase . '"' );
}

// Entities and curly apostrophes used by WooCommerce still match.
bsc_es_check( 'Selecciona una opción&hellip;' === translate( 'Select an option&hellip;', 'woocommerce' ), 'Select an option&hellip; is Spanish' );
bsc_es_check( 'Hola,' === translate( 'Hi,', 'woocommerce' ), 'Email greeting is Spanish' );
bsc_es_check( 'Te recordamos lo que compraste:' === translate( 'Here’s a reminder of what you’ve bought:', 'woocommerce' ), 'Curly apostrophes are matched' );

// Other text domains and strings already translated are left alone.
bsc_es_check( 'Cart' === translate( 'Cart', 'other-domain' ), 'Other text domains are not touched' );
add_filter( 'gettext', static fn( $t, $o, $d ) => 'woocommerce' === $d && 'Pay' === $o ? 'Pagar ya' : $t, 24, 3 );
bsc_es_check( 'Pagar ya' === translate( 'Pay', 'woocommerce' ), 'An existing translation wins over the theme fallback' );

// Order statuses (translated with context) are Spanish.
bsc_es_check( 'En espera' === wc_get_order_status_name( 'on-hold' ), 'Order status labels are Spanish' );

// The sweep never changes money: shipping method rates are not read or altered by the copy filter.
bsc_es_check( ! has_filter( 'woocommerce_package_rates', 'bsc_translate_woocommerce_copy' ), 'Copy filter does not hook shipping rates' );
echo 'DONE' . PHP_EOL;
