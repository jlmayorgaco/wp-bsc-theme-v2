<?php
/**
 * WEB-15: casos de ficha agotada con productos sintéticos y desechables.
 * 1) agotado con sustitutos disponibles, 2) opción disponible sin sustitutos forzados,
 * 3) sin sustituto. Nada se selecciona ni agrega solo; al tocar se revalida en el servidor.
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
$help = static function ( WC_Product $product ): string {
	ob_start();
	get_template_part( 'components/products/sold-out-help', null, array( 'product' => $product ) );
	return (string) ob_get_clean();
};
$card = static function ( WC_Product $product ): string {
	require_once get_template_directory() . '/components/products/card.php';
	$card = new BSC_Products_Card();
	$card->setProduct( $product );
	ob_start();
	$card->render_button();
	return (string) ob_get_clean();
};
$render_page = static function ( int $id ): string {
	$GLOBALS['wp_query'] = new WP_Query( array( 'post_type' => 'product', 'p' => $id ) );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	$GLOBALS['wp_query']->the_post();
	ob_start();
	( static function () {
		require get_template_directory() . '/woocommerce/single-product.php';
	} )();
	$html = (string) ob_get_clean();
	wp_reset_postdata();
	return $html;
};
$simple = static function ( string $name, string $status, string $price = '64000' ): WC_Product_Simple {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_status( 'publish' );
	$product->set_regular_price( $price );
	$product->set_short_description( 'Producto sintético de prueba.' );
	$product->set_stock_status( $status );
	$product->save();
	return $product;
};
// Only the hook's default matters here: the stored local setting is never read or written.
add_filter( 'option_bsc_stock_alerts_config', static fn() => array(), PHP_INT_MAX );
// Synthetic products have no taxonomy attributes: do not queue lookup refreshes that outlive them.
add_filter( 'pre_as_schedule_single_action', static function ( $pre, $timestamp, $hook ) {
	return 'woocommerce_run_product_attribute_lookup_update_callback' === $hook ? 0 : $pre;
}, PHP_INT_MAX, 3 );
$saved_get = $_GET;
$created = array();
try {
	wc_load_cart();
	$cart_before = WC()->cart->get_cart_contents_count();

	// Caso 1: agotado con dos sustitutos revisados disponibles.
	$source = $simple( 'QA-WEB15 agotado', 'outofstock' );
	$alt_a  = $simple( 'QA-WEB15 sustituto A', 'instock', '59000' );
	$alt_b  = $simple( 'QA-WEB15 sustituto B', 'instock', '71000' );
	$alt_a->set_manage_stock( true );
	$alt_a->set_stock_quantity( 1 );
	$alt_a->save();
	$gone   = $simple( 'QA-WEB15 sustituto ya agotado', 'outofstock' );
	array_push( $created, $source->get_id(), $alt_a->get_id(), $alt_b->get_id(), $gone->get_id() );
	$source->update_meta_data( '_bsc_alternatives', array( $alt_a->get_id(), $gone->get_id(), $alt_b->get_id() ) );
	$source->save();
	$alternatives = array_map( static fn( $p ) => $p->get_id(), bsc_product_alternatives( $source ) );
	$c( array( $alt_a->get_id(), $alt_b->get_id() ) === $alternatives, 'agotado: solo sustitutos disponibles, en el orden revisado' );
	$html = $help( $source );
	$link = esc_url( add_query_arg( 'bsc_alt', $source->get_id(), $alt_a->get_permalink() ) );
	$c( str_contains( $html, 'Otras opciones disponibles' ) && 2 === substr_count( $html, 'data-bsc-alternative=' ) && str_contains( $html, 'href="' . $link . '"' ), 'agotado: cada sustituto enlaza a su ficha con el origen' );
	$c( ! str_contains( $html, 'add-to-cart' ) && ! str_contains( $html, 'data-product_id' ) && ! str_contains( $html, '<form' )
		&& ! preg_match( '/\b(?:checked|selected|aria-pressed="true")/', $html ), 'agotado: nada se selecciona ni agrega solo' );
	$c( $cart_before === WC()->cart->get_cart_contents_count(), 'agotado: mostrar sustitutos no cambia el carrito' );
	$ga4 = array();
	if ( preg_match( '#<script[^>]+id="bsc-ga4-alternatives"[^>]*>(.*?)</script>#s', $html, $m ) ) {
		$ga4 = json_decode( $m[1], true );
	}
	$c( 'sold_out_alternatives' === ( $ga4['item_list_id'] ?? '' ) && 2 === count( $ga4['items'] ?? array() ), 'agotado: lista medible solo con los sustitutos mostrados' );
	$c( ! str_contains( $html, 'data-bsc-alternative-gone' ), 'agotado: sin aviso de sustituto agotado si no se llegó desde un sustituto' );
	$c( str_contains( $card( $source ), 'bsc__card-alternatives' ), 'agotado: la tarjeta ofrece ver opciones disponibles' );

	// A list selection is credited only to the chosen cart line in a consented episode.
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone)';
	$_GET = array( 'bsc_alt' => (string) $source->get_id() );
	$_COOKIE[ BSC_FUNNEL_COOKIE ] = bin2hex( random_bytes( 12 ) );
	$ep = bsc_funnel_current_episode( false );
	$key = 'fixture-alternative';
	$_COOKIE['bsc_analytics_consent'] = 'denied';
	bsc_product_list_visit( $alt_a );
	$c( false === get_transient( 'bsc_pick_' . $ep . '_' . $alt_a->get_id() ), 'sin permiso no queda rastro de la elección' );
	$_COOKIE['bsc_analytics_consent'] = 'granted';
	bsc_product_list_visit( $alt_a );
	$_GET = array();
	bsc_product_list_cart( $key, $alt_a->get_id() );
	$c( '' === bsc_product_list_for_line( $key, $alt_b->get_id() ) && '' === bsc_product_list_for_line( 'otra', $alt_a->get_id() ), 'la elección no se atribuye a otro producto o presentación' );
	$line = new WC_Order_Item_Product();
	$line->set_product( $alt_a );
	$line->set_quantity( 1 );
	$line->set_total( 59000 );
	$order = new WC_Order();
	do_action( 'woocommerce_checkout_create_order_line_item', $line, $key, array(), $order );
	$order->add_item( $line );
	$items = bsc_ga4_order_items( $order );
	$c( 'sold_out_alternatives' === ( $items[0]['item_list_id'] ?? '' ) && 59000.0 === $items[0]['price'], 'la línea de compra conserva la lista de sustitutos y el precio cobrado' );
	$_COOKIE['bsc_analytics_consent'] = 'denied';
	$c( '' === bsc_product_list_for_line( $key, $alt_a->get_id() ), 'retirar el permiso antes de pagar impide atribuir la línea' );
	delete_transient( 'bsc_pick_' . $ep . '_' . $alt_a->get_id() );
	do_action( 'woocommerce_cart_item_removed', $key, WC()->cart );
	$_COOKIE['bsc_analytics_consent'] = 'granted';
	$c( '' === bsc_product_list_for_line( $key, $alt_a->get_id() ), 'al quitar el producto se descarta la atribución de la línea' );
	unset( $_COOKIE[ BSC_FUNNEL_COOKIE ], $_COOKIE['bsc_analytics_consent'] );

	// Revalidar al tocar: otra compra se lleva la última unidad entre la vista y el toque.
	wc_update_product_stock( $alt_a, 0, 'set' );
	$alt_a = wc_get_product( $alt_a->get_id() );
	$_GET = array( 'bsc_alt' => (string) $source->get_id() );
	$c( bsc_should_bypass_page_cache(), 'toque: la ficha del sustituto se pide sin caché de página' );
	$tapped = wc_get_product( $alt_a->get_id() );
	$c( ! $tapped->is_in_stock() && $source->get_id() === bsc_product_alternative_origin( $tapped ), 'toque: el servidor lee el inventario actual del sustituto' );
	$c( '' === bsc_product_list_origin( $tapped ), 'un sustituto recién agotado no se atribuye a una venta' );
	$landing = $help( $tapped );
	$c( str_contains( $landing, 'data-bsc-alternative-gone' ) && str_contains( $landing, 'No agregamos nada a tu carrito' ), 'toque: se informa que el sustituto se agotó' );
	$c( false === WC()->cart->add_to_cart( $tapped->get_id(), 1 ) && $cart_before === WC()->cart->get_cart_contents_count(), 'toque: WooCommerce rechaza agregar el sustituto agotado' );
	$item = array( 'product_id' => $tapped->get_id(), 'variation_id' => 0, 'data' => $tapped );
	$c( ! bsc_cart_item_has_enough_stock( $item, 1 ), 'toque: el carrito AJAX del tema también lo rechaza' );
	wc_clear_notices();
	$c( array( $alt_b->get_id() ) === array_map( static fn( $p ) => $p->get_id(), bsc_product_alternatives( $source ) ), 'toque: la ficha de origen ya no lo ofrece' );
	$_GET = array( 'bsc_alt' => (string) $alt_b->get_id() );
	$c( 0 === bsc_product_alternative_origin( $tapped ), 'toque: un origen que no lo recomendó no muestra aviso' );
	foreach ( array( array( 'bsc_alt' => '0' ), array( 'bsc_alt' => '1e3' ), array( 'bsc_alt' => array( '1' ) ), array() ) as $query ) {
		$_GET = $query;
		$c( 0 === bsc_product_alternative_origin( $tapped ), 'toque: origen ignorado para ' . wp_json_encode( $query ) );
	}
	$_GET = array( 'bsc_alt' => (string) $source->get_id() );
	$alt_b_page = $render_page( $alt_b->get_id() );
	$c( ! str_contains( $alt_b_page, 'data-bsc-alternative-gone' ) && ! str_contains( $alt_b_page, 'bsc-sold-out' ), 'toque: un sustituto disponible abre su ficha normal' );
	$c( $cart_before === WC()->cart->get_cart_contents_count(), 'toque: abrir el sustituto no agrega nada' );
	$_GET = array();

	// Caso 2: al menos una opción disponible. Se ofrece elegirla; no se fuerzan sustitutos.
	$matrix = $simple( 'QA-WEB15 opciones', 'instock', '80000' );
	$created[] = $matrix->get_id();
	$matrix->update_meta_data( '_bsc_variant_matrix', array(
		array( 'size_name' => '10 ml', 'color_name' => 'Rosa', 'regular_price' => '80000', 'stock_bodega' => 1 ),
		array( 'size_name' => '30 ml', 'color_name' => 'Rosa', 'regular_price' => '99000' ),
	) );
	$matrix->update_meta_data( '_bsc_alternatives', array( $alt_b->get_id() ) );
	$matrix->save();
	$matrix = wc_get_product( $matrix->get_id() );
	$choices = bsc_shopping_choices( $matrix );
	$c( $matrix->is_in_stock() && 1 === count( $choices ) && '10 ml' === array_values( $choices )[0]['size'], 'opción disponible: solo la presentación con stock es elegible' );
	$c( ! bsc_product_alternatives( $matrix ), 'opción disponible: no se ofrecen sustitutos' );
	$matrix_page = $render_page( $matrix->get_id() );
	$c( str_contains( $matrix_page, 'data-name="10 ml"' ) && ! str_contains( $matrix_page, 'bsc-sold-out' ) && ! str_contains( $matrix_page, 'data-bsc-alternative' ), 'opción disponible: la ficha deja elegir la opción sin bloque de agotado' );
	$c( ! str_contains( $card( $matrix ), 'bsc__card-alternatives' ), 'opción disponible: la tarjeta no desvía a sustitutos' );
	$c( $cart_before === WC()->cart->get_cart_contents_count(), 'opción disponible: no se agrega nada al abrir la ficha' );

	$variable = new WC_Product_Variable();
	$variable->set_name( 'QA-WEB15 variaciones' );
	$variable->set_status( 'publish' );
	$variable->save();
	$created[] = $variable->get_id();
	foreach ( array( '50ml' => 'instock', '75ml' => 'outofstock' ) as $size => $status ) {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $variable->get_id() );
		$variation->set_attributes( array( 'size' => $size ) );
		$variation->set_regular_price( '80000' );
		$variation->set_stock_status( $status );
		$variation->save();
		$created[] = $variation->get_id();
	}
	WC_Product_Variable::sync( $variable->get_id() );
	$variable = wc_get_product( $variable->get_id() );
	$variable->update_meta_data( '_bsc_alternatives', array( $alt_b->get_id() ) );
	$variable->save();
	$c( $variable->is_in_stock() && ! bsc_product_alternatives( $variable ), 'variación disponible: se elige la variación, sin sustitutos' );

	// Caso 3: sin sustituto disponible. Mensaje honesto, sin enlaces vacíos.
	$alt_b->set_stock_status( 'outofstock' );
	$alt_b->save();
	$source = wc_get_product( $source->get_id() );
	$c( ! bsc_product_alternatives( $source ), 'sin sustituto: todos los revisados agotados' );
	$lonely = $simple( 'QA-WEB15 sin revisión', 'outofstock' );
	$created[] = $lonely->get_id();
	foreach ( array( 'revisados agotados' => $source, 'sin revisión' => $lonely ) as $label => $product ) {
		$html = $help( $product );
		preg_match_all( '/href="([^"]*)"/', $html, $hrefs );
		$c( str_contains( $html, 'Agotado por ahora' ) && ! str_contains( $html, 'Otras opciones disponibles' ) && ! str_contains( $html, 'bsc-ga4-alternatives' ), "sin sustituto ($label): no promete alternativas" );
		$c( $hrefs[1] && ! array_filter( $hrefs[1], static fn( $href ) => '' === $href || '#' === $href[0] ), "sin sustituto ($label): todos los enlaces llevan a un destino" );
		$c( ! str_contains( $card( $product ), 'bsc__card-alternatives' ), "sin sustituto ($label): la tarjeta no muestra el enlace" );
	}

	// El aviso de reposición sigue apagado: sin formulario ni datos de contacto en la ficha.
	$c( false === bsc_stock_alerts_config()['enabled'], 'aviso: alertas de stock apagadas por defecto' );
	$c( ! preg_match( '/<form|type="(?:email|tel)"|Avísame/i', $help( $lonely ) ), 'aviso: la ficha agotada no pide datos ni suscribe' );
} catch ( Throwable $error ) {
	$c( false, 'excepción: ' . get_class( $error ) . ' ' . $error->getMessage() );
} finally {
	$_GET = $saved_get;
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
}
echo "RESUMEN: $ok PASS, $bad FAIL\n";
exit( $bad ? 1 : 0 );
