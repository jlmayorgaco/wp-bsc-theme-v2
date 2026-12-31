<?php
/**
 * Compara umbrales de envío gratis con una distribución agregada de carritos, sin WordPress.
 *
 *   php tools/free-shipping-simulate.php --example
 *   php tools/free-shipping-simulate.php --input FILE
 *
 * Nunca escribe opciones ni cambia tarifas. El ejemplo usa como línea base el umbral y las tarifas
 * por defecto del código (inc/shipping-rates.php) y costes de transportista y carritos sintéticos.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}
require_once dirname( __DIR__ ) . '/inc/free-shipping-simulation.php';

/**
 * Umbral y tarifas por defecto tal como los declara el código de la tienda.
 *
 * Sin WordPress, `get_option` se sustituye por una función que devuelve el valor por defecto que
 * le pasa el código, así que estos números salen de inc/shipping-rates.php y no de una copia.
 *
 * @return array{threshold:int,bogota:int,national:int,san_andres:int}
 */
function bsc_free_shipping_cli_code_defaults(): array {
	if ( function_exists( 'get_option' ) ) {
		fwrite( STDERR, "Esta herramienta es offline: ejecútala con php, no dentro de WordPress.\n" );
		exit( 2 );
	}
	$GLOBALS['bsc_free_shipping_cli_defaults'] = array();
	function get_option( $name, $default = false ) {
		$GLOBALS['bsc_free_shipping_cli_defaults'][ $name ] = $default;
		return $default;
	}
	function add_action( ...$args ) {
		return true;
	}
	require_once dirname( __DIR__ ) . '/inc/shipping-rates.php';
	bsc_free_shipping_copy();
	return array(
		'threshold'  => (int) $GLOBALS['bsc_free_shipping_cli_defaults']['bsc_free_shipping_threshold'],
		'bogota'     => bsc_get_bogota_shipping_price(),
		'national'   => bsc_get_other_shipping_price(),
		'san_andres' => bsc_get_san_andres_shipping_price(),
	);
}

/** Distribución sintética de ejemplo con la línea base del código. No es evidencia comercial. */
function bsc_free_shipping_cli_example(): array {
	$code = bsc_free_shipping_cli_code_defaults();
	return array(
		'currency'                 => 'COP',
		'current_threshold_cop'    => $code['threshold'],
		'candidate_thresholds_cop' => array( 200000, 250000, 350000 ),
		'minimum_margin_rate'      => 0.35,
		'zones'                    => array(
			// Lo cobrado sale del código; el coste del transportista es sintético.
			'bogota_cundinamarca' => array( 'charged_shipping_cop' => $code['bogota'], 'carrier_cost_cop' => 9000 ),
			'nacional'            => array( 'charged_shipping_cop' => $code['national'], 'carrier_cost_cop' => 17000 ),
			'san_andres'          => array( 'charged_shipping_cop' => $code['san_andres'], 'carrier_cost_cop' => 42000 ),
		),
		'carts'                    => array(
			array( 'zone' => 'bogota_cundinamarca', 'count' => 40, 'subtotal_cop' => 150000, 'discount_cop' => 0, 'cogs_cop' => 80000 ),
			array( 'zone' => 'bogota_cundinamarca', 'count' => 25, 'subtotal_cop' => 230000, 'discount_cop' => 10000, 'cogs_cop' => 120000 ),
			array( 'zone' => 'bogota_cundinamarca', 'count' => 15, 'subtotal_cop' => 320000, 'discount_cop' => 0, 'cogs_cop' => 170000 ),
			array( 'zone' => 'nacional', 'count' => 30, 'subtotal_cop' => 180000, 'discount_cop' => 0, 'cogs_cop' => 95000 ),
			array( 'zone' => 'nacional', 'count' => 18, 'subtotal_cop' => 270000, 'discount_cop' => 20000, 'cogs_cop' => 145000 ),
			array( 'zone' => 'nacional', 'count' => 10, 'subtotal_cop' => 360000, 'discount_cop' => 0, 'cogs_cop' => 190000 ),
			array( 'zone' => 'san_andres', 'count' => 5, 'subtotal_cop' => 210000, 'discount_cop' => 0, 'cogs_cop' => 110000 ),
			array( 'zone' => 'san_andres', 'count' => 5, 'subtotal_cop' => 310000, 'discount_cop' => 0, 'cogs_cop' => 165000 ),
		),
	);
}

/** Lee un objeto JSON; un archivo ilegible o mal formado falla cerrado. */
function bsc_free_shipping_cli_load( string $path ) {
	if ( ! is_file( $path ) || ! is_readable( $path ) ) {
		fwrite( STDERR, "El archivo no existe o no se puede leer.\n" );
		exit( 2 );
	}
	$data = json_decode( (string) file_get_contents( $path ), true, 16 );
	if ( ! is_array( $data ) ) {
		fwrite( STDERR, "La entrada debe ser un objeto JSON.\n" );
		exit( 2 );
	}
	return $data;
}

$args = array_slice( $argv, 1 );
if ( array( '--example' ) === $args ) {
	$input = bsc_free_shipping_cli_example();
	$label = 'example_synthetic';
} elseif ( 2 === count( $args ) && '--input' === $args[0] ) {
	$input = bsc_free_shipping_cli_load( $args[1] );
	$label = 'input';
} else {
	fwrite( STDERR, "Uso:\n  php tools/free-shipping-simulate.php --example\n  php tools/free-shipping-simulate.php --input FILE\n" );
	exit( 2 );
}

$report = array( 'source' => $label ) + bsc_free_shipping_simulate( $input );
echo json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ) . PHP_EOL;
exit( $report['ok'] ? 0 : 1 );
