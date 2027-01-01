<?php
/** Check literal WooCommerce strings and HTML in the purchase templates without a language pack. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
function add_filter() {}
function is_admin() { return ! empty( $GLOBALS['admin'] ); }
function wp_doing_ajax() { return false; }
function get_locale() { return $GLOBALS['locale'] ?? 'en_US'; }
require dirname( __DIR__ ) . '/inc/checkout-translations.php';

function bsc_assert_copy( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

$count = 0;
$files = 0;
$untranslated = array();
foreach ( array( 'cart', 'checkout', 'myaccount', 'emails' ) as $dir ) {
	$templates = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/woocommerce/' . $dir ) );
	foreach ( $templates as $file ) {
		if ( 'php' !== $file->getExtension() ) {
			continue;
		}
		++$files;
		$source = file_get_contents( $file->getPathname() );
		// A literal must be translated, language-neutral, or already Spanish.
		preg_match_all( "/\b(?:esc_html__|esc_attr__|esc_html_e|esc_attr_e|__|_e)\(\s*'([^']+)'\s*,\s*'woocommerce'\s*\)/u", $source, $calls );
		foreach ( $calls[1] as $text ) {
			++$count;
			$result = bsc_checkout_spanish_fallback( $text, $text );
			if ( $result === $text && ! preg_match( '/^(?:Total:?|Subtotal|Pagar|Mi cuenta|Fecha:?|Actualizar totales|Datos de |Resumen de tu pedido|Hola |No pudimos |Desde tu cuenta |Como tu navegador |Volver a consultar )|[¿¡áéíóúñ]/u', $text ) ) {
				$untranslated[] = $file->getFilename() . ' ' . $text;
			}
			preg_match_all( '/%(?:[0-9]+\$)?[ds]/', $text, $original );
			preg_match_all( '/%(?:[0-9]+\$)?[ds]/', $result, $translated );
			bsc_assert_copy( $original[0] === $translated[0], "Check format parameters in $text" );
		}
		$html = '';
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && T_INLINE_HTML === $token[0] ) {
				$html .= $token[1];
			}
		}
		$visible = html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( preg_match( '/\b(?:please|select an option|thank you|your|shipping|billing|password|log in|forgot|checkout|order details|add to cart|email address|click here|reset password|payment method)\b/i', $visible, $hit ) ) {
			$untranslated[] = $file->getFilename() . ' ' . $hit[0];
		}
	}
}
bsc_assert_copy( $files > 30 && $count > 80, "Incomplete scan of $files templates and $count messages" );
bsc_assert_copy( ! $untranslated, implode( PHP_EOL, $untranslated ) );
echo "PASS $files templates and $count messages with their substitution parameters\n";
foreach ( array( 'en_US', 'es_ES', 'es_CO' ) as $locale ) {
	foreach ( array( 'Select an option&hellip;', 'Select an option…', 'Select an option...' ) as $text ) {
		bsc_assert_copy( 'Selecciona una opción…' === bsc_checkout_spanish_fallback( $text, $text ), $locale );
	}
	bsc_assert_copy( 'Elegir' === bsc_checkout_spanish_fallback( 'Elegir', 'Select an option…' ), 'Respect installed translations' );
	bsc_assert_copy( 'Código' === bsc_checkout_spanish_fallback( 'Código', 'Código' ), 'Unrelated message' );
	bsc_assert_copy( 'El campo Ciudad es obligatorio.' === sprintf( bsc_checkout_spanish_fallback( '%s is a required field.', '%s is a required field.' ), 'Ciudad' ), 'Validation' );
	bsc_assert_copy( 'El campo Cédula es obligatorio.' === sprintf( bsc_checkout_spanish_fallback( '%s is a required field.', '%s is a required field.' ), sprintf( bsc_checkout_validation_prefix( 'Billing %s', 'Billing %s', 'checkout-validation' ), 'Cédula' ) ), 'Billing prefix in validation' );
	bsc_assert_copy( 'Ciudad de envío' === sprintf( bsc_checkout_validation_prefix( 'Shipping %s', 'Shipping %s', 'checkout-validation' ), 'Ciudad' ), 'Shipping prefix in validation' );
	bsc_assert_copy( 'Facturación %s' === bsc_checkout_validation_prefix( 'Facturación %s', 'Billing %s', 'checkout-validation' ) && 'Billing %s' === bsc_checkout_validation_prefix( 'Billing %s', 'Billing %s', 'other' ), 'Prefix respects installed translations and other contexts' );
	bsc_assert_copy( '%s descarga disponible' === bsc_checkout_spanish_plural( '%s download remaining', '%s download remaining', '%s downloads remaining', 1 ), 'Singular' );
	bsc_assert_copy( '%1$s por %2$s productos' === bsc_checkout_spanish_plural( '%1$s for %2$s items', '%1$s for %2$s item', '%1$s for %2$s items', 2 ), 'Plural' );
	echo "PASS $locale preserves existing translations, validation and plurals\n";
}
$locale = 'fr_FR';
bsc_assert_copy( 'Cart' === bsc_checkout_spanish_fallback( 'Cart', 'Cart' ), 'Respect other locales' );
$locale = 'es_CO';
$admin = true;
bsc_assert_copy( 'Cart' === bsc_checkout_spanish_fallback( 'Cart', 'Cart' ), 'Leave administration alone' );
echo "PASS other locales and administration\n";
