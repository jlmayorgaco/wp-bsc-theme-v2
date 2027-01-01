<?php
/**
 * UX14 · Manifiesto, worker servido desde wp-admin y limpieza al cerrar sesión.
 *
 * Autónoma: sin WordPress, sin base y sin red. Usa las clases reales del módulo; solo se sustituyen las funciones de
 * WordPress. El comportamiento de la caché del worker se prueba ejecutándolo en tests/e2e/smoke/bsc-chat-ux14.spec.js.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );

use BSC\Chat\Admin\Manifest;
use BSC\Chat\Module;

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			require_once dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);

$GLOBALS['ux14_caps']  = array( 'bsc_chat_read' );
$GLOBALS['ux14_hooks'] = array();

function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['ux14_hooks'][] = $hook;
	return true;
}
function current_user_can( string $capability ): bool {
	return in_array( $capability, $GLOBALS['ux14_caps'], true );
}
function admin_url( string $path = '' ): string {
	return 'https://example.invalid/wp-admin/' . $path;
}
function site_url( string $path = '' ): string {
	return 'https://example.invalid' . $path;
}
function get_stylesheet_directory_uri(): string {
	return 'https://example.invalid/wp-content/themes/bsc';
}
function get_site_icon_url( int $size ): string {
	return 512 === $size ? 'https://example.invalid/wp-content/uploads/icono-512.png' : '';
}

function ux14_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
function ux14_output( callable $print ): string {
	ob_start();
	$print();
	return (string) ob_get_clean();
}

$mode = new ReflectionProperty( Module::class, 'mode' );

// Apagado por defecto: ni ganchos ni respuestas.
Manifest::register();
ux14_check( array() === $GLOBALS['ux14_hooks'] && ! Manifest::allowed(), 'apagado no ofrece instalación' );

$mode->setValue( null, 'simulation' );
Manifest::register();
ux14_check( array( 'wp_ajax_bsc_chat_worker', 'wp_ajax_bsc_chat_manifest', 'admin_head', 'login_footer' ) === $GLOBALS['ux14_hooks'], 'solo ganchos con sesión y de acceso' );
ux14_check( Manifest::allowed(), 'quien lee conversaciones puede instalar' );
$GLOBALS['ux14_caps'] = array();
ux14_check( ! Manifest::allowed(), 'permiso retirado: sin worker ni manifiesto' );
$GLOBALS['ux14_caps'] = array( 'bsc_chat_read' );

// Manifiesto: abre la aplicación dentro de wp-admin y no guarda nada.
$manifest = Manifest::manifest();
$app      = 'https://example.invalid/wp-admin/admin.php?page=bsc-chat';
ux14_check( $app === $manifest['start_url'] && $app === $manifest['id'], 'el icono abre la aplicación' );
ux14_check( str_starts_with( $manifest['start_url'], $manifest['scope'] ) && str_starts_with( 'https://example.invalid/wp-login.php', $manifest['scope'] ), 'el acceso de WordPress queda dentro de la ventana' );
ux14_check( 'standalone' === $manifest['display'] && 2 === count( $manifest['icons'] ) && '512x512' === $manifest['icons'][1]['sizes'], 'iconos disponibles' );
$icon = $manifest['icons'][0];
ux14_check( 'image/svg+xml' === $icon['type'] && 'any' === $icon['sizes'] && str_starts_with( $icon['src'], 'data:image/svg+xml,' ), 'icono propio incluido en el manifiesto' );
$svg = rawurldecode( substr( $icon['src'], strlen( 'data:image/svg+xml,' ) ) );
ux14_check( str_starts_with( $svg, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512"' ) && str_ends_with( $svg, '</svg>' ), 'el icono es un SVG completo' );
ux14_check( 0 === preg_match( '/<script|<foreignObject|href=|url\(|\son[a-z]+=/i', $svg ), 'el icono no ejecuta ni pide recursos' );

// Worker: configuración sin datos personales ni claves, y el mismo prefijo de caché que se borra al salir.
$source = Manifest::worker_source();
ux14_check( str_starts_with( $source, "'use strict';\nself.BSC_CHAT_WORKER = " ), 'configuración antes del código' );
$line   = explode( "\n", $source )[1];
$config = json_decode( rtrim( substr( $line, strlen( 'self.BSC_CHAT_WORKER = ' ) ), ';' ), true, 4, JSON_THROW_ON_ERROR );
ux14_check( array( 'assets', 'inbox' ) === array_keys( $config ), 'solo carpeta de recursos y bandeja' );
ux14_check( 'https://example.invalid/wp-content/themes/bsc/plugins/bsc-chat/assets/' === $config['assets'] && $app . '#/conversaciones' === $config['inbox'], 'direcciones del módulo' );
ux14_check( str_contains( $source, "const PREFIX = '" . Manifest::CACHE_PREFIX . "';" ), 'prefijo compartido con la limpieza' );
ux14_check( ! str_contains( $source, 'nonce' ) && ! str_contains( $source, 'wp-json' ), 'sin nonce ni REST' );

// Tras cerrar sesión se limpia; en el acceso normal no se escribe nada.
$_GET = array();
ux14_check( '' === ux14_output( array( Manifest::class, 'signed_out' ) ), 'sin cierre no hay script' );
$_GET    = array( 'loggedout' => 'true' );
$cleanup = ux14_output( array( Manifest::class, 'signed_out' ) );
$notify = (string) file_get_contents( __DIR__ . '/../../assets/js/notify.js' );
ux14_check( str_contains( $notify, "const KEPT = '" . Manifest::ENDPOINT_KEY . "';" ), 'clave del extremo compartida con la limpieza' );
foreach ( array( Manifest::CACHE_PREFIX, Manifest::ENDPOINT_KEY, 'localStorage.removeItem', 'caches.delete','unsubscribe()', 'notice.close()', 'page=bsc-chat' ) as $piece ) {
	ux14_check( str_contains( $cleanup, $piece ), 'limpieza al salir: ' . $piece );
}

echo "UX14 ok\n";
