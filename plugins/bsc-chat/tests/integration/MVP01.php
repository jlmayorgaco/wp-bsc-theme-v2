<?php
/**
 * Cierre del MVP simulado (MVP01): intenciones de posventa del asistente simulado, atributos de sesión del widget y permisos
 * de la bolsa y el catálogo.
 *
 * Datos sintéticos, sin red ni base de datos. Lo que depende del sitio se prueba de extremo a extremo con
 * `tests/e2e/smoke/bsc-chat-mvp.spec.js` (BSC_MVP_LIVE=1) contra https://bsc.local.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Infrastructure\AI\SimulatedAssistant;
use BSC\Chat\Storefront\Widget;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $name ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) && ! str_starts_with( $name, 'BSC\\Chat\\Tests\\' ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

// Un WordPress mínimo: lo que el widget llama al imprimir su contenedor.
$GLOBALS['mvp01'] = array(
	'user'    => 0,
	'product' => 0,
	'cat'     => 0,
);
function esc_url( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
}
function rest_url( $path = '' ) {
	return 'https://bsc.local/wp-json/' . $path;
}
function get_template_directory_uri() {
	return 'https://bsc.local/wp-content/themes/wp-bsc-theme-v2';
}
function is_admin() {
	return false;
}
function is_feed() {
	return false;
}
function is_customize_preview() {
	return false;
}
function is_checkout() {
	return false;
}
function is_cart() {
	return false;
}
function is_account_page() {
	return false;
}
function is_checkout_pay_page() {
	return false;
}
function is_order_received_page() {
	return false;
}
function is_wc_endpoint_url( $name = '' ) {
	return false;
}
function is_user_logged_in() {
	return $GLOBALS['mvp01']['user'] > 0;
}
function get_current_user_id() {
	return $GLOBALS['mvp01']['user'];
}
function wp_create_nonce( $action ) {
	return 'nonce' . substr( hash( 'sha256', $action . $GLOBALS['mvp01']['user'] ), 0, 8 );
}
function wp_hash( $data ) {
	return hash( 'sha256', 'sal|' . $data );
}
function is_product() {
	return $GLOBALS['mvp01']['product'] > 0;
}
function is_product_category() {
	return $GLOBALS['mvp01']['cat'] > 0;
}
function get_queried_object_id() {
	return $GLOBALS['mvp01']['product'] > 0 ? $GLOBALS['mvp01']['product'] : $GLOBALS['mvp01']['cat'];
}

$fails = 0;
/**
 * Comprobación con mensaje.
 *
 * @param bool   $ok Resultado.
 * @param string $label Descripción.
 */
function mvp01_check( bool $ok, string $label ): void {
	global $fails;
	if ( ! $ok ) {
		++$fails;
		fwrite( STDERR, 'FALLA: ' . $label . "\n" );
	}
}
/**
 * HTML del contenedor del widget.
 */
function mvp01_render(): string {
	ob_start();
	( new Widget( static fn(): bool => true ) )->render();
	return (string) ob_get_clean();
}

try {
	// 1. Intenciones de posventa del asistente simulado.
	foreach ( array(
		'cambiar la dirección'                                        => 'address',
		'Quiero cambiar la dirección del pedido #123 a Calle 1 # 2-3' => 'address',
		'necesito modificar mi direccion de envio'                    => 'address',
		'me reenvías el link de pago'                                 => 'paylink',
		'¿Me mandas otra vez el enlace de pago?'                      => 'paylink',
		'pásame el link de pago del pedido'                           => 'paylink',
		'Hola'                                                        => '',
		'¿Cuánto cuesta el sérum?'                                    => '',
		'¿cómo pago?'                                                 => '',
		'¿Dónde está mi pedido?'                                      => '',
		'cuál es la dirección de la tienda'                           => '',
		'cambiar la dirección, me salió una alergia'                  => '',
		'quiero devolver mi pedido, cambiar la dirección'             => '',
	) as $text => $expected ) {
		mvp01_check( SimulatedAssistant::postsale( $text ) === $expected, 'intención de «' . $text . '»: ' . SimulatedAssistant::postsale( $text ) );
	}
	mvp01_check( 123 === SimulatedAssistant::order_number( 'cambiar la dirección del pedido #123 a Calle 1' ), 'número de pedido con almohadilla' );
	mvp01_check( 45 === SimulatedAssistant::order_number( 'reenvía el link de pago de la orden 45' ), 'número de pedido de la orden' );
	mvp01_check( 0 === SimulatedAssistant::order_number( 'cambiar la dirección a Calle 10 # 5-20' ), 'sin pedido nombrado' );
	mvp01_check( 'Calle 1 # 2-3, Bogotá' === SimulatedAssistant::new_address( 'Quiero cambiar la dirección del pedido #123 a Calle 1 # 2-3, Bogotá' ), 'dirección tras «a»' );
	mvp01_check( 'Carrera 7 # 32-10, Bogotá' === SimulatedAssistant::new_address( 'cambiar la dirección: Carrera 7 # 32-10, Bogotá' ), 'dirección tras dos puntos' );
	mvp01_check( '' === SimulatedAssistant::new_address( 'cambiar la dirección' ), 'sin dirección: la plantilla aprobada pide escribirla completa' );

	// 2. Widget: la visitante no recibe nada nuevo; la clienta recibe huella, nonce y página.
	$guest = mvp01_render();
	mvp01_check( 1 === preg_match( '/^<div class="bsc-web" data-bsc-web data-rest="[^"]+" data-css="[^"]+"><\/div>\s*$/', $guest ), 'sin sesión el contenedor queda como antes' );
	mvp01_check( ! str_contains( $guest, 'data-viewer' ) && ! str_contains( $guest, 'data-nonce' ), 'la visitante no recibe huella ni nonce' );
	$GLOBALS['mvp01']['user']    = 92;
	$GLOBALS['mvp01']['product'] = 77;
	$me                          = mvp01_render();
	mvp01_check( 1 === preg_match( '/data-viewer="[0-9a-f]{16}"/', $me ) && 1 === preg_match( '/data-nonce="nonce[0-9a-f]{8}"/', $me ), 'la clienta recibe huella y nonce' );
	mvp01_check( str_contains( $me, 'data-kind="product" data-id="77"' ), 'la página de producto viaja con su identificador' );
	mvp01_check( ! str_contains( $me, '92' ), 'el identificador de usuario no sale en el HTML' );
	$GLOBALS['mvp01']['user'] = 93;
	$other                    = mvp01_render();
	preg_match( '/data-viewer="([0-9a-f]{16})"/', $me, $a );
	preg_match( '/data-viewer="([0-9a-f]{16})"/', $other, $b );
	mvp01_check( isset( $a[1], $b[1] ) && $a[1] !== $b[1], 'otra persona tiene otra huella' );
	$GLOBALS['mvp01']['product'] = 0;
	$GLOBALS['mvp01']['cat']     = 12;
	mvp01_check( str_contains( mvp01_render(), 'data-kind="category" data-id="12"' ), 'una categoría viaja como categoría' );
	$GLOBALS['mvp01']['cat'] = 0;
	mvp01_check( ! str_contains( mvp01_render(), 'data-kind' ), 'sin producto ni categoría no se dice página' );

	// 3. widget.js: la cookie y el nonce solo van en /web/context; todo lo demás sigue sin credenciales.
	$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/widget.js' );
	mvp01_check( str_contains( $js, "credentials: signed ? 'same-origin' : 'omit'" ), 'credenciales solo con firma' );
	mvp01_check( str_contains( $js, "this.call('context'," ) && str_contains( $js, 'true);' ), 'llama a /web/context firmado' );
	// VENTA06: el checkout también necesita la cookie de la tienda (el registro de canje se liga a la sesión de WooCommerce).
	// CAN04: /web/continue (consulta y confirmación) usa las mismas guardas que el checkout y también va firmada.
	// CX09: «Agregar a la bolsa» pide la oferta firmada y la agrega (/web/cart/offer y /web/cart/items) y el aviso de ayuda (/web/nudge, con el carrito de la tienda); todas necesitan la cookie.
	// Las llamadas firmadas permitidas son exactamente /web/context, /web/cart/checkout, /web/cart/offer, /web/cart/items, /web/nudge y /web/continue; cualquier otra falla.
	preg_match_all( "/this\.call\('([^']+)',[^\n]*, true\);/", $js, $signed );
	sort( $signed[1] );
	mvp01_check( array( 'cart/checkout', 'cart/checkout', 'cart/items', 'cart/offer', 'context', 'continue', 'continue', 'nudge' ) === $signed[1], 'solo context, checkout, oferta, agregar, aviso y continue van firmadas: ' . implode( ',', $signed[1] ) );
	mvp01_check( 8 === substr_count( $js, ', true);' ), 'ninguna llamada firmada fuera de esa lista' );
	mvp01_check( str_contains( $js, "if (signed && this.nonce) headers['X-WP-Nonce']" ), 'el nonce solo viaja si existe' );
	mvp01_check( str_contains( $js, 'data.viewer' ) && str_contains( $js, 'removeItem(STORE)' ), 'la conversación guardada de otra persona se descarta' );
	mvp01_check( ! str_contains( $js, 'localStorage' ), 'sin localStorage' );

	// 4. Rutas: el catálogo exige vender pero no ser titular de un hilo; la bolsa (SEC01) exige vender y ser la responsable, también al leer.
	$routes = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Http/Routes.php' );
	mvp01_check( ! str_contains( $routes, "'Sales_quote' === \$operation ? 'bsc_chat_read'" ) && 1 === preg_match( "/'Sales_quote'\s*=> array\( 'GET', '\/threads\/\{thread_id\}\/cart', 'bsc_chat_sell'/", $routes ), 'la bolsa se lee con bsc_chat_sell' );
	mvp01_check( str_contains( $routes, "'Sales_search' === \$operation ? \$actor" ), 'el catálogo no exige titularidad' );
	mvp01_check( 1 === preg_match( "/'Sales_replace'\s*=> array\( 'PUT', '\/threads\/\{thread_id\}\/cart', 'bsc_chat_sell'/", $routes ) && 1 === preg_match( "/'Sales_link'\s*=> array\( 'POST', '[^']+', 'bsc_chat_sell'/", $routes ), 'editar y enviar siguen exigiendo vender' );
	mvp01_check( 1 === preg_match( "/'Sales_orders'\s*=> array\( 'GET', '[^']+', 'bsc_chat_orders'/", $routes ), 'los pedidos siguen exigiendo su permiso' );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'MVP01 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	exit( 1 );
}

if ( $fails > 0 ) {
	fwrite( STDERR, "MVP01: {$fails} comprobaciones fallaron.\n" );
	exit( 1 );
}
echo "MVP01 OK: intenciones de posventa, atributos de sesión del widget y permisos de la bolsa y el catálogo.\n";
exit( 0 );
