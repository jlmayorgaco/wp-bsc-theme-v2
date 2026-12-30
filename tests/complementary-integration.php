<?php
/** BSC-18. Productos sintéticos creados y borrados en este proceso; opciones solo por filtro. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || 'local' !== wp_get_environment_type() ) {
	exit( 2 );
}
function comp_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}
function comp_product( string $name, string $price, string $stock = 'instock', string $sku = '' ): WC_Product_Simple {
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
function comp_names( array $result ): array {
	return array_map( static fn( array $entry ): string => $entry['product']->get_name(), $result['items'] );
}

$created  = array();
$settings = array( 'bsc_complementary_enabled' => 0, 'bsc_free_shipping_threshold' => 300000 );
foreach ( $settings as $key => $value ) {
	add_filter( 'pre_option_' . $key, static function () use ( &$settings, $key ) { return $settings[ $key ]; } );
}
$old_cart = WC()->cart;
try {
	$source = comp_product( 'BSC18 base', '50000', 'instock', 'BSC18-BASE' );
	$a      = comp_product( 'BSC18 A barato', '20000' );
	$b      = comp_product( 'BSC18 B grande', '260000' );
	$c      = comp_product( 'BSC18 C medio', '90000' );
	$sold   = comp_product( 'BSC18 agotado', '30000', 'outofstock' );
	$hidden = comp_product( 'BSC18 borrador', '30000' );
	$hidden->set_status( 'draft' );
	$hidden->save();
	$variable = new WC_Product_Variable();
	$variable->set_name( 'BSC18 variable' );
	$variable->set_status( 'publish' );
	$variable->save();
	$created = array( $source, $a, $b, $c, $sold, $hidden, $variable );

	$rules = array(
		array( 'producto' => 'BSC18-BASE', 'complemento' => $a->get_id(), 'motivo' => 'Motivo A' ),
		array( 'producto' => $source->get_id(), 'complemento' => $sold->get_id(), 'motivo' => 'Agotado' ),
		array( 'producto' => $source->get_id(), 'complemento' => $hidden->get_id(), 'motivo' => 'Borrador' ),
		array( 'producto' => $source->get_id(), 'complemento' => $variable->get_id(), 'motivo' => 'Variable' ),
		array( 'producto' => $source->get_id(), 'complemento' => $source->get_id(), 'motivo' => 'Duplicado' ),
		array( 'producto' => $source->get_id(), 'complemento' => 'NO-EXISTE', 'motivo' => 'SKU inexistente' ),
		array( 'producto' => $source->get_id(), 'complemento' => $b->get_id(), 'motivo' => 'Motivo B' ),
		array( 'producto' => $source->get_id(), 'complemento' => $c->get_id(), 'motivo' => 'Motivo C' ),
		array( 'producto' => 999999, 'complemento' => $c->get_id(), 'motivo' => 'Otra fuente' ),
	);
	$config = array( 'minimo' => 2, 'maximo' => 4, 'reglas' => $rules );
	add_filter( 'bsc_complementary_config', static function () use ( &$config ) { return $config; } );

	// Interruptor apagado por defecto: ni HTML.
	comp_check( false === bsc_complementary_enabled(), 'Apagado por defecto' );
	ob_start();
	bsc_render_complementary( 'product', array( $source->get_id() ) );
	comp_check( '' === ob_get_clean(), 'Apagado no pinta nada' );

	$settings['bsc_complementary_enabled'] = 1;
	WC()->cart = new WC_Cart();
	$result = bsc_complementary_suggestions( array( $source->get_id() ) );
	$names  = comp_names( $result );
	comp_check( array( 'BSC18 A barato', 'BSC18 B grande', 'BSC18 C medio' ) === $names, 'Excluye agotado, borrador, variable, duplicado e inexistente' );
	comp_check( ! in_array( 'BSC18 base', $names, true ), 'Nunca se sugiere el propio producto' );

	// Bolsa vacía: no hay mensaje de envío.
	comp_check( array() === $result['shipping'], 'Sin bolsa no hay mensaje de envío gratis' );

	ob_start();
	bsc_render_complementary( 'product', array( $source->get_id() ) );
	$html = ob_get_clean();
	comp_check( str_contains( $html, 'Complétalo con' ) && str_contains( $html, 'Motivo A' ) && 3 === substr_count( $html, 'bsc__button-add-to-cart' ), 'Pinta título, motivo y un botón por producto' );
	comp_check( 3 === substr_count( $html, 'loading="lazy"' ), 'Imágenes diferidas' );
	comp_check( str_contains( $html, 'bsc-ga4-complements-product' ) && str_contains( $html, 'complementarios' ), 'Lista GA4 «complementarios»' );
	comp_check( ! str_contains( $html, 'agotado' ) && ! str_contains( $html, 'Borrador' ), 'Agotado y oculto nunca aparecen' );

	// Mínimo: con una sola sugerencia no se pinta.
	$config['reglas'] = array_slice( $rules, 0, 1 );
	comp_check( array() === bsc_complementary_suggestions( array( $source->get_id() ) )['items'], 'Menos del mínimo no se muestra' );
	$config['reglas'] = $rules;
	$config['maximo'] = 2;
	comp_check( 2 === count( bsc_complementary_suggestions( array( $source->get_id() ) )['items'] ), 'Respeta el máximo' );
	$config['maximo'] = 9;
	comp_check( 4 >= count( bsc_complementary_suggestions( array( $source->get_id() ) )['items'] ), 'El máximo nunca pasa de 4' );
	$config['maximo'] = 4;

	// Bolsa con el producto base (50.000): faltan 250.000. Solo B (260.000) cierra la diferencia y va primero.
	WC()->cart->add_to_cart( $source->get_id(), 1 );
	WC()->cart->calculate_totals();
	$result = bsc_complementary_suggestions( array( $source->get_id() ) );
	comp_check( 'BSC18 B grande' === comp_names( $result )[0] && 3 === count( $result['items'] ), 'Prioriza lo que lleva al envío gratis sin ocultar el resto' );
	comp_check( ! empty( $result['shipping']['message'] ) && str_contains( $result['shipping']['message'], 'Te faltan' ) && str_contains( $result['shipping']['message'], '250.000' ), 'Mensaje «Te faltan $X para el envío gratis»' );
	ob_start();
	bsc_render_complementary( 'bag' );
	comp_check( str_contains( ob_get_clean(), 'Te faltan' ), 'La bolsa muestra el mensaje' );

	// Un complemento ya en la bolsa no se repite.
	WC()->cart->add_to_cart( $a->get_id(), 1 );
	WC()->cart->calculate_totals();
	comp_check( ! in_array( 'BSC18 A barato', comp_names( bsc_complementary_suggestions( array( $source->get_id() ) ) ), true ), 'No repite lo que ya está en la bolsa' );

	// Con envío gratis alcanzado no hay mensaje de faltante.
	WC()->cart->add_to_cart( $b->get_id(), 1 );
	WC()->cart->calculate_totals();
	comp_check( '' === bsc_complementary_shipping_message(), 'Sin mensaje de faltante con envío gratis' );

	// Un complemento que se agota durante la visita desaparece.
	WC()->cart->empty_cart( false );
	$c->set_stock_status( 'outofstock' );
	$c->save();
	comp_check( ! in_array( 'BSC18 C medio', comp_names( bsc_complementary_suggestions( array( $source->get_id() ) ) ), true ), 'Agotado después desaparece' );

	// El archivo de reglas real se carga y trae reglas vacías por defecto.
	remove_all_filters( 'bsc_complementary_config' );
	$real = bsc_complementary_config();
	comp_check( 2 === $real['minimo'] && 4 === $real['maximo'] && array() === $real['reglas'], 'Archivo de reglas real vacío y válido' );
} finally {
	WC()->cart = $old_cart;
	foreach ( $created as $product ) {
		if ( $product->get_id() ) {
			wp_delete_post( $product->get_id(), true );
		}
	}
}
echo "OK\n";
