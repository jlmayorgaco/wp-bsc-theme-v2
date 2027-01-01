<?php
/**
 * BSC-18, sin WordPress. «Complétalo con» no aleja ni tapa el botón de compra y no carga nada extra:
 * se revisa el orden de las plantillas, el CSS compilado y cómo se encola el script.
 */
$root   = dirname( __DIR__ );
$read   = static fn( string $path ): string => (string) file_get_contents( $root . '/' . $path );
$failed = 0;
$passed = 0;
$check  = static function ( bool $ok, string $label ) use ( &$failed, &$passed ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$passed : ++$failed;
};

/** Cuerpo de la primera regla con exactamente ese selector dentro del texto dado. */
$rule = static function ( string $css, string $selector ): string {
	return preg_match( '/(?:^|\})\s*' . preg_quote( $selector, '/' ) . '\s*\{([^}]*)\}/', $css, $m ) ? $m[1] : '';
};

$single = $read( 'woocommerce/single-product.php' );
$buy    = strpos( $single, 'bsc__product-cart--add-to-cart-button' );
$block  = strpos( $single, "bsc_render_complementary( 'product'" );
$check( false !== $buy && false !== $block && $buy < $block, 'Ficha: el bloque va después del botón de compra en el HTML' );

$css    = $read( 'style.css' );
$mobile = '';
if ( preg_match_all( '/@media \(max-width: 768px\) \{(.*?)\n\}/s', $css, $medias ) ) {
	$mobile = implode( "\n", $medias[1] );
}
$bar = $rule( $mobile, '.bsc__product--page .bsc__product-cart--add-to-cart-button' );
$check( str_contains( $bar, 'position: fixed' ) && str_contains( $bar, 'bottom: 0' ), 'Móvil: el botón de compra es una barra fija abajo, así que el bloque no puede empujarlo' );
$order = $rule( $mobile, '.bsc__product--page .bsc__product-info > .bsc-complements' );
$check( (bool) preg_match( '/order:\s*3/', $order ), 'Móvil: el bloque va después de la descripción (order 3)' );
$check( ! preg_match( '/\.bsc-complements[^{]*\{[^}]*(position:\s*(fixed|sticky)|z-index)/', $css ), 'El bloque nunca se fija ni se superpone' );
$check( str_contains( $rule( $css, '.bsc-complements__media' ), 'height: 64px' ), 'La foto tiene caja fija: no mueve la página al cargar' );
$check( str_contains( $rule( $css, '.bsc__product--page .bsc-complements__action' ), 'margin-bottom: 0' ), 'El botón «Añadir» no hereda el margen del botón principal' );

$view = $read( 'components/checkout/class-bsc-checkout-main-view.php' );
$bag  = strpos( $view, "bsc_render_complementary( 'bag' )" );
$pay  = strpos( $view, 'woocommerce_checkout_order_review' );
$check( false !== $bag && false !== $pay && $bag < $pay && ! str_contains( substr( $view, $pay ), 'bsc_render_complementary' ), 'Bolsa: el bloque queda junto a los productos, nunca dentro del pago' );

$logic = $read( 'inc/product/complementary.php' );
$check( (bool) preg_match( "/'bag' === \\\$context \? min\( 2,/", $logic ), 'Bolsa: como mucho 2 sugerencias, para no alejar el botón de pago' );
$register = preg_match( '/function bsc_complementary_register_script\(\): void \{(.*?)\n\}/s', $logic, $m ) ? $m[1] : '';
$check( '' !== $register && ! str_contains( $register, 'wp_enqueue_script' ), 'En wp_enqueue_scripts el script solo se registra' );
$render = preg_match( '/function bsc_render_complementary\(.*?\n\}/s', $logic, $m ) ? $m[0] : '';
$check( (bool) preg_match( "/if \( ! \\\$result\['items'\] \) \{\s*return;\s*\}.*wp_enqueue_script\( 'bsc-2-0-complementary' \)/s", $render ), 'El script se encola solo después de comprobar que hay sugerencias' );
$check( ! preg_match( '/wp_(enqueue|register)_style/', $logic . $read( 'components/products/complementary.php' ) ), 'Sin hoja de estilos propia: el CSS va en el general' );

$template = $read( 'components/products/complementary.php' );
$check( str_contains( $template, "'loading' => 'lazy'" ) && str_contains( $template, "'decoding' => 'async'" ), 'Fotos diferidas' );
$check( str_contains( $template, 'data-bsc-complement-undo hidden' ), '«Quitar» empieza oculto' );

$js = $read( 'js/complementary.js' );
$check( str_contains( $js, "action: 'bsc_remove_cart_item'" ) && str_contains( $js, 'cart.refreshTotals()' ), '«Quitar» usa el retiro de la tienda y recalcula totales' );
$check( ! preg_match( '/add_to_cart|bsc_add_to_cart/', preg_replace( '/added_to_cart/', '', $js ) ), 'complementary.js nunca añade por su cuenta' );
$check( str_contains( $read( 'js/cart.js' ), 'window.bscCart = { post: postCartAction' ), 'cart.js expone su petición con renovación de nonce' );

echo "\n$passed pasaron, $failed fallaron\n";
exit( $failed ? 1 : 0 );
