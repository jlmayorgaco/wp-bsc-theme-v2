<?php
/**
 * BSC-18. «Complétalo con» contra la bolsa real de WooCommerce: adición explícita, variante exacta,
 * «Quitar», recálculo de totales y ningún recurso extra con el bloque apagado o vacío.
 * Productos sintéticos creados y borrados aquí; opciones solo por filtro; sin correo ni red.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]      = array( 'function' => static fn() => true, 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'local_only' ), 'accepted_args' => 0 );
define( 'DISABLE_WP_CRON', true );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || 'local' !== wp_get_environment_type()
	|| ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

final class BSC_Comp_Cart_Reply extends RuntimeException {}

function cc_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

/** Llama un manejador AJAX y devuelve su JSON (en CLI las cabeceras ya salieron: no hay estado HTTP). */
function cc_ajax( callable $handler, array $post ): array {
	$_POST    = $post + array( 'nonce' => wp_create_nonce( 'bsc_ajax_action' ) );
	$_REQUEST = $_POST;
	ob_start();
	try {
		$handler();
	} catch ( BSC_Comp_Cart_Reply $reply ) {
		unset( $reply );
	} finally {
		$body = (string) ob_get_clean();
		$_POST = $_REQUEST = array();
	}

	return array( 'body' => json_decode( $body, true ) );
}

function cc_simple( string $name, string $price, string $stock = 'instock', string $sku = '' ): WC_Product_Simple {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_regular_price( $price );
	$product->set_stock_status( $stock );
	$product->set_status( 'publish' );
	if ( '' !== $sku ) {
		$product->set_sku( $sku );
	}
	$product->save();

	return $product;
}

function cc_variation( WC_Product_Variable $parent, string $tone, string $price, string $stock, string $sku ): WC_Product_Variation {
	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $parent->get_id() );
	$variation->set_attributes( array( 'tono' => $tone ) );
	$variation->set_regular_price( $price );
	$variation->set_stock_status( $stock );
	$variation->set_status( 'publish' );
	if ( '' !== $sku ) {
		$variation->set_sku( $sku );
	}
	$variation->save();

	return $variation;
}

function cc_ids( array $result ): array {
	return array_map( static fn( array $entry ): int => $entry['product']->get_id(), $result['items'] );
}

function cc_lines(): array {
	$lines = array();
	foreach ( WC()->cart->get_cart() as $key => $line ) {
		$lines[ $key ] = array( (int) $line['product_id'], (int) $line['variation_id'], (int) $line['quantity'] );
	}

	return $lines;
}

function cc_totals(): array {
	WC()->cart->calculate_totals();

	return array( 'subtotal' => (float) WC()->cart->get_subtotal(), 'total' => (float) WC()->cart->get_total( 'edit' ) );
}

function cc_script_enqueued(): bool {
	return wp_script_is( 'bsc-2-0-complementary', 'enqueued' );
}

// Nada de esta prueba debe escribir métricas, bolsas abandonadas ni contadores de límite reales.
foreach ( array( 'woocommerce_add_to_cart', 'woocommerce_ajax_added_to_cart', 'woocommerce_cart_item_removed', 'woocommerce_remove_cart_item', 'woocommerce_cart_emptied', 'bsc_cart_rate_decision', 'bsc_rate_limit_blocked' ) as $hook ) {
	remove_all_actions( $hook );
}
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', static fn() => static function () { throw new BSC_Comp_Cart_Reply(); } );
$_SERVER['REMOTE_ADDR'] = '192.0.2.118';
wp_set_current_user( 0 );

$settings = array( 'bsc_complementary_enabled' => 0, 'bsc_free_shipping_threshold' => 300000 );
foreach ( $settings as $key => $value ) {
	add_filter( 'pre_option_' . $key, static function () use ( &$settings, $key ) { return $settings[ $key ]; } );
}
$rate_scopes = array( 'cart_add', 'cart_remove', 'complementary_bag' );
$created     = array();
$old_cart    = WC()->cart;
$old_scripts = $GLOBALS['wp_scripts'] ?? null;
try {
	WC()->cart = new WC_Cart();
	$GLOBALS['wp_scripts'] = new WP_Scripts();

	$source   = cc_simple( 'BSC18C base', '50000', 'instock', 'BSC18C-BASE' );
	$serum    = cc_simple( 'BSC18C serum', '20000' );
	$tonic    = cc_simple( 'BSC18C tonico', '15000' );
	$variable = new WC_Product_Variable();
	$variable->set_name( 'BSC18C labial' );
	$variable->set_status( 'publish' );
	$attribute = new WC_Product_Attribute();
	$attribute->set_name( 'Tono' );
	$attribute->set_options( array( 'Rosa', 'Azul' ) );
	$attribute->set_visible( true );
	$attribute->set_variation( true );
	$variable->set_attributes( array( $attribute ) );
	$variable->save();
	$created = array( $source, $serum, $tonic, $variable );
	$azul    = cc_variation( $variable, 'Azul', '30000', 'outofstock', 'BSC18C-AZUL' );
	$any     = cc_variation( $variable, '', '30000', 'instock', '' );
	$rosa    = cc_variation( $variable, 'Rosa', '30000', 'instock', 'BSC18C-ROSA' );
	array_unshift( $created, $azul, $any, $rosa );
	WC_Product_Variable::sync( $variable->get_id() );

	$config = array(
		'minimo' => 2,
		'maximo' => 4,
		'reglas' => array(
			array( 'producto' => 'BSC18C-BASE', 'complemento' => 'BSC18C-AZUL', 'motivo' => 'Tono agotado' ),
			array( 'producto' => 'BSC18C-BASE', 'complemento' => $any->get_id(), 'motivo' => 'Tono sin elegir' ),
			array( 'producto' => 'BSC18C-BASE', 'complemento' => $variable->get_id(), 'motivo' => 'Producto variable sin tono' ),
			array( 'producto' => 'BSC18C-BASE', 'complemento' => 'BSC18C-ROSA', 'motivo' => 'Tono rosa' ),
			array( 'producto' => 'BSC18C-BASE', 'complemento' => $serum->get_id(), 'motivo' => 'Serum' ),
			array( 'producto' => 'BSC18C-BASE', 'complemento' => $tonic->get_id(), 'motivo' => 'Tonico' ),
		),
	);
	add_filter( 'bsc_complementary_config', static function () use ( &$config ) { return $config; } );

	// 1. Apagado: ni HTML, ni script, ni respuesta del endpoint.
	do_action( 'wp_enqueue_scripts' );
	ob_start();
	bsc_render_complementary( 'product', array( $source->get_id() ) );
	bsc_render_complementary( 'bag' );
	cc_check( '' === ob_get_clean(), 'Apagado: ni la ficha ni la bolsa pintan el bloque' );
	cc_check( ! cc_script_enqueued(), 'Apagado: complementary.js no se encola' );
	$reply = cc_ajax( 'bsc_ajax_complementary_bag', array() );
	cc_check( false === $reply['body']['success'] && array() === $reply['body']['data'], 'Apagado: el endpoint de la bolsa responde error vacío' );

	// 2. Encendido pero sin sugerencias suficientes: tampoco hay script.
	$settings['bsc_complementary_enabled'] = 1;
	$full_rules       = $config['reglas'];
	$config['reglas'] = array_slice( $full_rules, 0, 4 ); // Solo agotado, «cualquiera», padre y rosa: una sugerencia.
	ob_start();
	bsc_render_complementary( 'product', array( $source->get_id() ) );
	cc_check( '' === ob_get_clean() && ! cc_script_enqueued(), 'Encendido con menos del mínimo: sin bloque y sin script' );
	$config['reglas'] = $full_rules;

	// 3. Variante exacta: solo la variación rosa en stock; nunca la agotada, la «cualquiera» ni el padre.
	$result = bsc_complementary_suggestions( array( $source->get_id() ) );
	$ids    = cc_ids( $result );
	cc_check( array( $rosa->get_id(), $serum->get_id(), $tonic->get_id() ) === $ids, 'Ofrece la variación rosa, el serum y el tónico, en el orden de las reglas' );
	cc_check( ! in_array( $azul->get_id(), $ids, true ), 'La variación agotada no se ofrece' );
	cc_check( ! in_array( $any->get_id(), $ids, true ) && ! in_array( $variable->get_id(), $ids, true ), 'Ni la variación sin tono ni el producto variable se ofrecen' );
	cc_check( 2 === count( bsc_complementary_suggestions( array( $source->get_id() ), 'bag' )['items'] ), 'En la bolsa caben como mucho 2 sugerencias' );

	// 4. Pintar el bloque no toca la bolsa y sí encola el script.
	WC()->cart->add_to_cart( $source->get_id(), 1 );
	$before       = cc_totals();
	$before_lines = cc_lines();
	ob_start();
	bsc_render_complementary( 'product', array( $source->get_id() ) );
	$html = (string) ob_get_clean();
	cc_check( $before_lines === cc_lines(), 'Mostrar sugerencias no añade nada a la bolsa' );
	cc_check( cc_script_enqueued(), 'Con sugerencias, complementary.js se encola' );
	cc_check( str_contains( $html, 'data-product_id="' . $rosa->get_id() . '"' ) && ! str_contains( $html, 'data-product_id="' . $variable->get_id() . '"' ), 'El botón apunta al ID de la variación rosa, no al padre' );
	cc_check( 3 === substr_count( $html, 'data-bsc-complement-undo hidden' ), 'Cada sugerencia trae «Quitar», oculto hasta añadir' );
	cc_check( 50000.0 === $before['subtotal'], 'Subtotal inicial: solo el producto base' );

	// 5. Adición explícita por el mismo endpoint de la tienda: variación exacta y totales recalculados.
	$reply = cc_ajax( 'bsc_ajax_add_to_cart_handler', array( 'product_id' => (string) $rosa->get_id(), 'quantity' => '1' ) );
	$rosa_key = (string) ( $reply['body']['bsc_cart_item']['key'] ?? '' );
	$line     = WC()->cart->get_cart_item( $rosa_key );
	cc_check( '' !== $rosa_key && $variable->get_id() === (int) $line['product_id'] && $rosa->get_id() === (int) $line['variation_id'], 'La bolsa recibe la variación rosa exacta' );
	cc_check( 'Rosa' === ( $line['variation']['attribute_tono'] ?? '' ), 'La línea guarda el tono elegido' );
	$after_rosa = cc_totals();
	cc_check( 80000.0 === $after_rosa['subtotal'] && $after_rosa['total'] > $before['total'], 'Subtotal recalculado tras añadir el tono: 80.000' );

	$reply     = cc_ajax( 'bsc_ajax_add_to_cart_handler', array( 'product_id' => (string) $serum->get_id(), 'quantity' => '1' ) );
	$serum_key = (string) ( $reply['body']['bsc_cart_item']['key'] ?? '' );
	cc_check( '' !== $serum_key && 3 === count( cc_lines() ), 'El serum se añade como línea propia' );
	cc_check( 100000.0 === cc_totals()['subtotal'], 'Subtotal recalculado tras añadir el serum: 100.000' );
	cc_check( str_contains( (string) ( $reply['body']['bsc_confirmation']['subtotal'] ?? '' ), '100.000' ), 'La confirmación de la tienda ya trae el subtotal nuevo' );

	// Lo que ya está en la bolsa deja de sugerirse.
	$ids = cc_ids( bsc_complementary_suggestions( array( $source->get_id() ) ) );
	cc_check( ! in_array( $serum->get_id(), $ids, true ) && ! in_array( $rosa->get_id(), $ids, true ), 'Lo añadido deja de sugerirse' );

	// 6. La variación agotada no entra ni forzando la petición.
	$lines = cc_lines();
	$reply = cc_ajax( 'bsc_ajax_add_to_cart_handler', array( 'product_id' => (string) $azul->get_id(), 'quantity' => '1' ) );
	cc_check( false === ( $reply['body']['success'] ?? null ) && $lines === cc_lines(), 'La variación agotada se rechaza y la bolsa no cambia' );
	wc_clear_notices();

	// 7. «Quitar»: retira la línea entera aunque se hubiera subido la cantidad, y los totales vuelven.
	WC()->cart->set_quantity( $serum_key, 3 );
	cc_check( 140000.0 === cc_totals()['subtotal'], 'Con 3 serums el subtotal es 140.000' );
	$reply = cc_ajax( 'bsc_remove_cart_item', array( 'cart_item_key' => $serum_key ) );
	cc_check( true === ( $reply['body']['success'] ?? true ) && ! WC()->cart->get_cart_item( $serum_key ), 'Quitar retira la línea del serum' );
	cc_check( 2 === (int) ( $reply['body']['cart_count'] ?? -1 ), 'La respuesta trae el nuevo contador de la bolsa' );
	cc_check( 80000.0 === cc_totals()['subtotal'], 'Subtotal recalculado tras quitar: 80.000' );
	$reply = cc_ajax( 'bsc_remove_cart_item', array( 'cart_item_key' => $rosa_key ) );
	$back  = cc_totals();
	cc_check( $before_lines === cc_lines() && $before === $back, 'Tras quitar ambos, la bolsa y los totales son los de antes' );
	cc_check( in_array( $serum->get_id(), cc_ids( bsc_complementary_suggestions( array( $source->get_id() ) ) ), true ), 'Lo retirado vuelve a sugerirse' );

	// 8. El endpoint de la bolsa encendido responde el aviso de envío.
	$reply = cc_ajax( 'bsc_ajax_complementary_bag', array() );
	cc_check( true === $reply['body']['success'] && str_contains( (string) $reply['body']['data']['shipping'], 'Te faltan' ), 'Encendido: la bolsa recibe el aviso de envío gratis actualizado' );
} finally {
	WC()->cart = $old_cart;
	$GLOBALS['wp_scripts'] = $old_scripts;
	foreach ( $rate_scopes as $scope ) {
		delete_transient( bsc_rate_limit_key( $scope ) );
	}
	foreach ( $created as $product ) {
		if ( $product->get_id() ) {
			$product->delete( true );
		}
	}
	wc_clear_notices();
}
echo "OK\n";
