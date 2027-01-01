<?php
/**
 * BSC-15: jerarquía de la ficha de producto con productos sintéticos y desechables.
 * Simple, con opciones y agotado: precio, opciones, acción principal, entrega y disponibilidad
 * antes de la descripción; resumen de opiniones solo con el interruptor y opiniones aprobadas;
 * datos estructurados coherentes con lo que se muestra. Nada se agrega al carrito.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 1 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
$ok = 0;
$bad = 0;
$c = static function ( $result, string $label ) use ( &$ok, &$bad ): void {
	echo ( $result ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	$result ? $ok++ : $bad++;
};
$render_page = static function ( int $id ): string {
	$GLOBALS['wp_query'] = new WP_Query( array( 'post_type' => 'product', 'p' => $id ) );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	$GLOBALS['wp_query']->the_post();
	$GLOBALS['product'] = wc_get_product( $id );
	ob_start();
	( static function () {
		require get_template_directory() . '/woocommerce/single-product.php';
	} )();
	$html = (string) ob_get_clean();
	wp_reset_postdata();
	return $html;
};
// Only the product column: header, footer and recommendations are not under test.
$info = static function ( string $html ): string {
	$start = strpos( $html, '<div class="bsc__product-info">' );
	$end   = false === $start ? false : strpos( $html, '<div class="bsc__product-meta">', $start );
	return false === $start || false === $end ? '' : substr( $html, $start, $end - $start );
};
// Positions of each marker; false when one is missing.
$order = static function ( string $html, array $markers ): bool {
	$last = -1;
	foreach ( $markers as $marker ) {
		$at = strpos( $html, $marker );
		if ( false === $at || $at <= $last ) {
			return false;
		}
		$last = $at;
	}
	return true;
};
$long_excerpt = '<p>' . trim( str_repeat( 'Texto sintético de prueba para una descripción larga de la ficha. ', 22 ) ) . '</p>';
$simple = static function ( string $name, string $status, string $price = '64000' ) use ( $long_excerpt ): WC_Product_Simple {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_status( 'publish' );
	$product->set_regular_price( $price );
	$product->set_short_description( $long_excerpt );
	$product->set_stock_status( $status );
	$product->save();
	return $product;
};
add_filter( 'option_bsc_stock_alerts_config', static fn() => array(), PHP_INT_MAX );
add_filter( 'pre_as_schedule_single_action', static function ( $pre, $timestamp, $hook ) {
	return 'woocommerce_run_product_attribute_lookup_update_callback' === $hook ? 0 : $pre;
}, PHP_INT_MAX, 3 );
$reviews_on = false;
add_filter( 'pre_option_bsc_reviews_enabled', static function () use ( &$reviews_on ) {
	return $reviews_on ? 1 : 0;
}, PHP_INT_MAX );
$saved_get = $_GET;
$_GET = array();
$created = array();
$comments = array();
try {
	wc_load_cart();
	$cart_before = WC()->cart->get_cart_contents_count();
	$action = array( '<h1 class="bsc__title bsc__title--product"', 'class="bsc__product-price', 'class="bsc__product-cart ', 'class="bsc-shipping-estimate"', 'class="bsc-trust-strip', 'class="bsc__product-shortdesc"' );

	// Caso 1: simple disponible con descripción larga (más que el p90 local de ~880 caracteres).
	$plain = $simple( 'QA-BSC15 simple', 'instock' );
	$created[] = $plain->get_id();
	$c( strlen( wp_strip_all_tags( $long_excerpt ) ) > 1400, 'simple: la descripción sintética supera la más larga del catálogo local' );
	$page = $info( $render_page( $plain->get_id() ) );
	$c( '' !== $page, 'simple: la columna de la ficha se renderiza' );
	$c( $order( $page, $action ), 'simple: título, precio, botón, entrega y confianza antes de la descripción' );
	$c( $order( $page, array( 'class="bsc__product-cart ', 'class="bsc-availability', 'class="bsc__product-shortdesc"' ) ), 'simple: la disponibilidad va antes de la descripción' );
	$c( (bool) preg_match( '/<button[^>]*bsc__button-add-to-cart[^>]*data-product_id="' . $plain->get_id() . '"/s', $page ) && ! preg_match( '/<button[^>]*bsc__button-add-to-cart[^>]*\sdisabled/s', $page ), 'simple: botón de compra directo y habilitado' );
	$c( ! str_contains( $page, 'data-bsc-product-options' ), 'simple: sin bloque de opciones' );
	$schema = bsc_seo_get_product_schema( wc_get_product( $plain->get_id() ) );
	$c( 'Offer' === ( $schema['offers']['@type'] ?? '' ) && 64000.0 === (float) ( $schema['offers']['price'] ?? 0 ) && 'https://schema.org/InStock' === ( $schema['offers']['availability'] ?? '' ), 'simple: datos estructurados con el precio y la disponibilidad mostrados' );
	$c( ! isset( $schema['aggregateRating'] ), 'simple: sin valoración publicada si no hay opiniones' );

	// Caso 2: opciones de tamaño con precios distintos; una agotada.
	$matrix = $simple( 'QA-BSC15 opciones', 'instock', '80000' );
	$created[] = $matrix->get_id();
	$matrix->update_meta_data( '_bsc_variant_matrix', array(
		array( 'size_name' => '10 ml', 'regular_price' => '80000', 'stock_bodega' => 2 ),
		array( 'size_name' => '30 ml', 'regular_price' => '99000', 'stock_bodega' => 1 ),
		array( 'size_name' => '50 ml', 'regular_price' => '60000', 'stock_bodega' => 0 ),
	) );
	$matrix->save();
	$matrix = wc_get_product( $matrix->get_id() );
	$page = $info( $render_page( $matrix->get_id() ) );
	$c( $order( $page, array( 'class="bsc__product-price', 'data-bsc-product-options', 'class="bsc__product-cart ', 'class="bsc__product-shortdesc"' ) ), 'opciones: precio, opciones y botón antes de la descripción' );
	$c( ! preg_match( '/data-bsc-size-option[^>]*aria-pressed="true"/s', $page ), 'opciones: ninguna presentación queda elegida sin el cliente' );
	$c( (bool) preg_match( '/data-bsc-variant-stock-status[^>]*aria-live="polite"/s', $page ), 'opciones: el estado de la presentación se anuncia' );
	$c( (bool) preg_match( '/<button[^>]*bsc__button-add-to-cart[^>]*data-product_id="' . $matrix->get_id() . '"/s', $page ), 'opciones: el botón queda en la ficha para pedir la presentación' );
	$schema = bsc_seo_get_product_schema( $matrix );
	$c( 80000.0 === (float) ( $schema['offers']['price'] ?? 0 ) && str_ends_with( (string) ( $schema['offers']['name'] ?? '' ), '10 ml' ), 'opciones: los datos estructurados usan la presentación disponible más barata, no la agotada' );
	$c( 'https://schema.org/InStock' === ( $schema['offers']['availability'] ?? '' ), 'opciones: disponible mientras quede una presentación' );

	// Caso 3: agotado.
	$gone = $simple( 'QA-BSC15 agotado', 'outofstock' );
	$created[] = $gone->get_id();
	$page = $info( $render_page( $gone->get_id() ) );
	$c( (bool) preg_match( '/<button[^>]*bsc__button-add-to-cart[^>]*\sdisabled[^>]*>\s*<span>Agotado<\/span>/s', $page ), 'agotado: el botón dice Agotado y no se puede usar' );
	$c( $order( $page, array( 'class="bsc__product-price', 'class="bsc__product-cart ', 'bsc-sold-out', 'class="bsc__product-shortdesc"' ) ), 'agotado: la ayuda de agotado va antes de la descripción' );
	$c( ! str_contains( $page, 'class="bsc-availability' ), 'agotado: sin aviso de disponibilidad contradictorio' );
	$schema = bsc_seo_get_product_schema( wc_get_product( $gone->get_id() ) );
	$c( 'https://schema.org/OutOfStock' === ( $schema['offers']['availability'] ?? '' ), 'agotado: datos estructurados OutOfStock' );

	// Opiniones: el resumen junto al precio exige el interruptor y opiniones aprobadas.
	$c( ! str_contains( $info( $render_page( $plain->get_id() ) ), 'bsc-product-rating' ), 'opiniones: apagadas, sin resumen' );
	$reviews_on = true;
	$c( ! str_contains( $info( $render_page( $plain->get_id() ) ), 'bsc-product-rating' ), 'opiniones: encendidas sin opiniones, sin resumen' );
	$pending = wp_insert_comment( array( 'comment_post_ID' => $plain->get_id(), 'comment_type' => 'review', 'comment_approved' => 0, 'comment_content' => 'Opinión sintética pendiente.', 'comment_author' => 'QA', 'comment_author_email' => 'qa@bsc.invalid' ) );
	$comments[] = $pending;
	update_comment_meta( $pending, 'rating', 1 );
	WC_Comments::clear_transients( $plain->get_id() );
	$c( ! str_contains( $info( $render_page( $plain->get_id() ) ), 'bsc-product-rating' ), 'opiniones: una pendiente no se resume' );
	foreach ( array( 5, 4 ) as $rating ) {
		$id = wp_insert_comment( array( 'comment_post_ID' => $plain->get_id(), 'comment_type' => 'review', 'comment_approved' => 1, 'comment_content' => 'Opinión sintética.', 'comment_author' => 'QA', 'comment_author_email' => 'qa@bsc.invalid' ) );
		$comments[] = $id;
		update_comment_meta( $id, 'rating', $rating );
	}
	WC_Comments::clear_transients( $plain->get_id() );
	$full = $render_page( $plain->get_id() );
	$page = $info( $full );
	$c( (bool) preg_match( '#<a class="bsc-product-rating" href="\#bsc-reviews">.*4\.5 de 5 · 2 opiniones</span>\s*</a>#su', $page ), 'opiniones: resumen 4.5 de 5 con las dos aprobadas' );
	$c( $order( $page, array( 'class="bsc__product-price', 'bsc-product-rating', 'class="bsc__product-cart ' ) ), 'opiniones: el resumen va junto al precio, antes del botón' );
	$c( str_contains( $full, 'id="bsc-reviews"' ), 'opiniones: el enlace tiene destino en la página' );
	$c( (bool) preg_match( '#bsc-product-rating.*?<span class="bsc-reviews__hearts" aria-hidden="true">#s', $page ), 'opiniones: los corazones son decorativos; el texto da la valoración' );
	$schema = bsc_seo_get_product_schema( wc_get_product( $plain->get_id() ) );
	$c( 2 === ( $schema['aggregateRating']['ratingCount'] ?? 0 ), 'opiniones: datos estructurados con el mismo conteo' );
	$reviews_on = false;

	$c( $cart_before === WC()->cart->get_cart_contents_count(), 'carrito: ver las fichas no agrega nada' );
} catch ( Throwable $error ) {
	$c( false, 'excepción: ' . get_class( $error ) . ' ' . $error->getMessage() );
} finally {
	$_GET = $saved_get;
	foreach ( $comments as $id ) {
		wp_delete_comment( $id, true );
	}
	if ( function_exists( 'WC' ) && WC()->cart ) {
		WC()->cart->empty_cart( false );
		wc_clear_notices();
	}
	foreach ( array_reverse( $created ) as $id ) {
		$product = wc_get_product( $id );
		if ( $product ) {
			$product->delete( true );
		}
	}
	wc_delete_product_transients();
	$left = get_posts( array( 'post_type' => array( 'product', 'product_variation' ), 'post_status' => 'any', 'post__in' => $created ?: array( 0 ), 'fields' => 'ids' ) );
	$c( ! $left, 'limpieza: productos sintéticos eliminados' );
	$c( ! get_comments( array( 'comment__in' => $comments ?: array( 0 ), 'status' => 'all', 'count' => true ) ), 'limpieza: opiniones sintéticas eliminadas' );
}
echo "RESUMEN: $ok PASS, $bad FAIL\n";
exit( $bad ? 1 : 0 );
