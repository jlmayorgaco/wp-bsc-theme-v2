<?php
/**
 * Base de la aplicación de Chat BSC en wp-admin (APP01).
 *
 * Emula lo que importa de WordPress (menú con páginas ocultas, capacidades, pantalla actual, cola de scripts) y arranca
 * el módulo real con sus descriptores reales. Comprueba que la página `bsc-chat` es la única entrada visible y se registra
 * con su capacidad, que las pantallas PHP siguen registradas y ocultas, que con el módulo apagado no existe nada, que la
 * configuración inicial no expone secretos, que los recursos solo se encolan en la aplicación y que lo compilado
 * coincide con las fuentes. Cada escenario parte de cero y la suite corre en orden directo, inverso y otra vez directo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\App;
use BSC\Chat\Admin\Assets;
use BSC\Chat\Admin\Capabilities;
use BSC\Chat\Admin\Menu;
use BSC\Chat\Admin\Screens;
use BSC\Chat\Module;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$module = dirname( __DIR__, 2 );
define( 'ABSPATH', __DIR__ . '/' );
foreach ( array( 'Ports/TeamAccess', 'Admin/Capabilities', 'Admin/TeamPolicy', 'Application/Data/CommandInput', 'Application/OperationRejected', 'Http/Errors', 'Http/RequestGuard', 'Http/PublicGuard', 'Http/RouteHandler', 'Http/Routes', 'Http/WebChatController', 'Http/WebCartController', 'Admin/Screens', 'Admin/App', 'Admin/Menu', 'Admin/Assets', 'Infrastructure/Db/Schema', 'Module' ) as $file ) {
	require_once $module . '/src/' . $file . '.php';
}

$GLOBALS['app01'] = array(
	'caps'    => array(),
	'submenu' => array(),
	'pages'   => array(),
	'filters' => array(),
	'styles'  => array(),
	'scripts' => array(),
	'screen'  => null,
);

// Dobles mínimos de WordPress. El módulo solo se enciende si WooCommerce existe.
class WooCommerce {}
function wp_get_environment_type(): string {
	return $GLOBALS['app01_environment'] ?? 'production';
}
function current_user_can( string $capability ): bool {
	return in_array( $capability, $GLOBALS['app01']['caps'], true );
}
/** Como WordPress: sin permiso no registra nada; con padre vacío la página queda oculta; devuelve el nombre de la página. */
function add_submenu_page( string $parent, string $title, string $label, string $capability, string $slug, callable $callback ): string|false {
	if ( ! current_user_can( $capability ) ) {
		return false;
	}
	$GLOBALS['app01']['submenu'][ $parent ][] = array( $label, $capability, $slug, $title );
	$hook                                      = ( '' === $parent ? 'admin_page_' : 'bsc-dashboard_page_' ) . $slug;
	$GLOBALS['app01']['pages'][ $slug ]        = array( $hook, $capability, $callback, $title, $label );
	return $hook;
}
function add_filter( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['app01']['filters'][ $name ][] = $callback;
	return true;
}
function app01_filter( string $name, mixed $value ): mixed {
	foreach ( $GLOBALS['app01']['filters'][ $name ] ?? array() as $callback ) {
		$value = $callback( $value );
	}
	return $value;
}
function get_current_screen(): ?object {
	return $GLOBALS['app01']['screen'];
}
function get_stylesheet_directory_uri(): string {
	return 'https://example.test/theme';
}
function wp_enqueue_style( string $handle, string $src, array $deps = array(), string $version = '' ): void {
	$GLOBALS['app01']['styles'][ $handle ] = array( $src, $deps, $version );
}
function wp_enqueue_script( string $handle, string $src, array $deps = array(), string $version = '', bool $footer = false ): void {
	$GLOBALS['app01']['scripts'][ $handle ] = array( $src, $deps, $version, $footer );
}
function rest_url( string $path ): string {
	return 'https://example.test/wp-json/' . $path;
}
function wp_create_nonce( string $action ): string {
	return 'nonce-' . $action;
}
function admin_url( string $path = '' ): string {
	return 'https://example.test/wp-admin/' . $path;
}
function wp_login_url( string $redirect = '' ): string {
	return 'https://example.test/wp-login.php?redirect_to=' . rawurlencode( $redirect );
}
function wp_json_encode( mixed $value ): string|false {
	return json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}
function esc_attr( mixed $value ): string {
	return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
}

function app01_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'APP01: ' . $message );
	}
}

/**
 * Parte de cero: módulo en simulación o apagado, permisos dados y menú vacío.
 *
 * @param string[] $caps Permisos de la persona.
 */
function app01_boot( array $caps, bool $on = true ): void {
	$GLOBALS['app01']['caps']    = $caps;
	$GLOBALS['app01']['submenu'] = array();
	$GLOBALS['app01']['pages']   = array();
	$GLOBALS['app01']['filters'] = array();
	$GLOBALS['app01']['styles']  = array();
	$GLOBALS['app01']['scripts'] = array();
	$GLOBALS['app01']['screen']  = null;
	unset( $GLOBALS['plugin_page'] );
	putenv( 'BSC_CHAT_ENABLED=' . ( $on ? '1' : '0' ) );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	Module::boot();
	Screens::load();
	Menu::add_menu();
}

/** Contenido de la página tal como lo imprime WordPress. */
function app01_render(): string {
	ob_start();
	App::render();
	return (string) ob_get_clean();
}

/** Configuración que el navegador recibe en `data-config`. */
function app01_payload( string $html ): array {
	app01_check( 1 === preg_match( '/<div id="bsc-chat-app" class="bsc-chat" data-config="([^"]*)"/', $html, $found ), 'La página monta #bsc-chat-app con data-config.' );
	$data = json_decode( html_entity_decode( $found[1], ENT_QUOTES, 'UTF-8' ), true );
	app01_check( is_array( $data ), 'data-config es JSON válido.' );
	return $data;
}

/** Todas las claves del árbol, para buscar nombres delatores. */
function app01_keys( mixed $value ): array {
	$keys = array();
	if ( is_array( $value ) ) {
		foreach ( $value as $key => $item ) {
			$keys[] = (string) $key;
			$keys   = array_merge( $keys, app01_keys( $item ) );
		}
	}
	return $keys;
}

function app01_scenarios(): array {
	return array(
		'la página bsc-chat es la única entrada visible y se registra con su capacidad' => static function (): void {
			app01_boot( Capabilities::ALL );
			$visible = $GLOBALS['app01']['submenu'][ Capabilities::MENU_PARENT ] ?? array();
			app01_check( 1 === count( $visible ), 'Debe haber una sola entrada bajo BSC y hay ' . count( $visible ) . '.' );
			app01_check( 'Chat BSC' === $visible[0][0] && 'bsc-chat' === $visible[0][2] && 'bsc_chat_read' === $visible[0][1], 'La entrada «Chat BSC» abre la aplicación y exige bsc_chat_read.' );
			app01_check( 'bsc-chat' === Menu::entry() && 'bsc-dashboard_page_bsc-chat' === App::hook(), 'Menu::entry() y App::hook() informan la aplicación.' );
			app01_check( is_callable( $GLOBALS['app01']['pages']['bsc-chat'][2] ), 'La página tiene función de salida.' );
			// APP05: las trece pantallas PHP se retiraron; solo queda la aplicación y las pantallas declaradas por descriptor (ninguna hoy).
			app01_check( array( 'bsc-chat' ) === array_keys( $GLOBALS['app01']['pages'] ) && ! isset( $GLOBALS['app01']['submenu'][''] ), 'Ninguna pantalla PHP retirada sigue registrada.' );
			foreach ( array_keys( Screens::accepted() ) as $slug ) {
				app01_check( isset( $GLOBALS['app01']['pages'][ $slug ] ), $slug . ' sigue registrada y accesible por su URL.' );
			}
			app01_check( 'x' === app01_filter( 'submenu_file', 'x' ), 'Fuera de admin.php?page= no se resalta nada.' );
			// Una página retirada ya no está registrada: no resalta nada.
			$GLOBALS['plugin_page'] = 'bsc-chat-knowledge';
			app01_check( 'x' === app01_filter( 'submenu_file', 'x' ), 'Una página PHP retirada no resalta Chat BSC.' );
			$GLOBALS['plugin_page'] = 'bsc-chat';
			app01_check( Capabilities::MENU_PARENT === app01_filter( 'parent_file', '' ) && 'bsc-chat' === app01_filter( 'submenu_file', 'x' ), 'La aplicación resalta Chat BSC.' );
		},
		'la capacidad de la página es la de la primera pantalla que la persona ve' => static function (): void {
			app01_boot( array( 'bsc_chat_configure' ) );
			app01_check( 'bsc_chat_configure' === App::capability(), 'Con solo configurar, la página exige configurar.' );
			app01_check( 'bsc_chat_configure' === ( $GLOBALS['app01']['submenu'][ Capabilities::MENU_PARENT ][0][1] ?? '' ), 'La entrada se registra con esa capacidad.' );
			app01_check( 'bsc-chat' === Menu::entry(), 'Y es la aplicación.' );
			app01_boot( array( 'bsc_chat_followup' ) );
			app01_check( 'bsc_chat_followup' === App::capability(), 'Con solo seguimiento, la página exige seguimiento.' );
		},
		'sin permisos del módulo no hay página, ni salida ni recursos' => static function (): void {
			app01_boot( array( 'bsc_chat_notes' ) );
			app01_check( array() === $GLOBALS['app01']['submenu'] && array() === $GLOBALS['app01']['pages'], 'No se registra nada.' );
			app01_check( '' === App::hook() && '' === App::capability() && '' === Menu::entry(), 'Sin hook, capacidad ni entrada.' );
			app01_check( '' === app01_render(), 'La salida directa es vacía.' );
			$GLOBALS['app01']['screen'] = (object) array( 'id' => 'bsc-dashboard_page_bsc-chat' );
			Assets::enqueue();
			app01_check( array() === $GLOBALS['app01']['scripts'], 'No se encola nada.' );
		},
		'con el módulo apagado no existe la página' => static function (): void {
			app01_boot( Capabilities::ALL, false );
			app01_check( 'off' === Module::mode(), 'El módulo está apagado.' );
			app01_check( array() === $GLOBALS['app01']['submenu'] && array() === $GLOBALS['app01']['pages'], 'No se llamó a add_submenu_page.' );
			app01_check( '' === App::hook() && '' === Menu::entry() && array() === $GLOBALS['app01']['filters'], 'Sin hook, entrada ni filtros.' );
			app01_check( '' === app01_render(), 'La salida es vacía aunque la persona tenga todos los permisos.' );
			$GLOBALS['app01']['screen'] = (object) array( 'id' => 'bsc-dashboard_page_bsc-chat' );
			Assets::enqueue();
			app01_check( array() === $GLOBALS['app01']['styles'] && array() === $GLOBALS['app01']['scripts'], 'No se encola ningún recurso.' );
			app01_boot( Capabilities::ALL );
			app01_check( 'bsc-chat' === Menu::entry(), 'Encendido de nuevo, vuelve la página.' );
		},
		'la configuración inicial no expone secretos y trae solo lo permitido' => static function (): void {
			$secret = 'sk-app01-ensayo-7c41e9d2';
			putenv( 'BSC_CHAT_DEEPSEEK_KEY=' . $secret );
			putenv( 'BSC_CHAT_META_APP_SECRET=' . $secret . '-meta' );
			putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . $secret . '-cifrado' );
			try {
				app01_boot( Capabilities::ALL );
				$html = app01_render();
				$data = app01_payload( $html );
				app01_check( ! str_contains( $html, 'ensayo-7c41e9d2' ), 'Ninguna clave de ensayo aparece en la página.' );
				app01_check( array() === array_filter( app01_keys( $data ), static fn( string $key ): bool => 1 === preg_match( '/secret|password|token|apikey|api_key|private/i', $key ) ), 'Ninguna clave del JSON delata un secreto.' );
				app01_check( 'simulation' === $data['mode'] && 'nonce-wp_rest' === $data['nonce'] && 'https://example.test/wp-json/bsc-chat/v1/' === $data['restUrl'], 'Modo, nonce de wp_rest y URL REST.' );
				app01_check( true === $data['canConfigure'] && Capabilities::ALL === $data['capabilities'], 'Permisos de la persona.' );
				app01_check( 'https://example.test/wp-admin/admin.php?page=bsc-chat' === $data['appUrl'] && str_contains( $data['loginUrl'], 'wp-login.php' ), 'Dirección de la aplicación y de inicio de sesión.' );
				$keys = array_map( static fn( array $section ): string => $section['key'], $data['sections'] );
				app01_check( array( 'inicio', 'conversaciones', 'campanas', 'automatizaciones', 'asistente', 'informes', 'equipo', 'ajustes' ) === $keys, 'Secciones en el orden de PANEL.md: ' . implode( ',', $keys ) );
				$routes = array();
				foreach ( $data['sections'] as $section ) {
					foreach ( $section['tabs'] as $tab ) {
						app01_check( str_starts_with( $tab['route'], '/' ) && str_contains( $tab['legacyUrl'], 'admin.php?page=' . $tab['slug'] ), 'Cada pestaña lleva su ruta y su URL PHP.' );
						$routes[] = $tab['route'];
					}
				}
				app01_check( 15 === count( $routes ) && count( $routes ) === count( array_unique( $routes ) ), 'Quince rutas, sin repetir.' );
				app01_check( in_array( '/inicio', $routes, true ) && in_array( '/asistente/conocimiento', $routes, true ), 'Rutas esperadas.' );
				app01_check( 1 !== preg_match( '/\\sstyle\\s*=|<style/i', $html ), 'Sin estilos en línea.' );
			} finally {
				putenv( 'BSC_CHAT_DEEPSEEK_KEY' );
				putenv( 'BSC_CHAT_META_APP_SECRET' );
				putenv( 'BSC_CHAT_ENCRYPTION_KEY' );
			}
		},
		'la asesora solo recibe sus secciones; las demás rutas se declaran para negar el acceso' => static function (): void {
			app01_boot( array( 'bsc_chat_read' ) );
			$data = app01_payload( app01_render() );
			$keys = array_map( static fn( array $section ): string => $section['key'], $data['sections'] );
			app01_check( array( 'inicio', 'conversaciones', 'automatizaciones' ) === $keys, 'Solo sus secciones: ' . implode( ',', $keys ) );
			app01_check( false === $data['canConfigure'] && array( 'bsc_chat_read' ) === $data['capabilities'], 'Sin permiso de configurar.' );
			$allowed = array();
			foreach ( $data['sections'] as $section ) {
				foreach ( $section['tabs'] as $tab ) {
					$allowed[] = $tab['route'];
				}
			}
			app01_check( ! in_array( '/asistente/conocimiento', $allowed, true ) && in_array( '/asistente/conocimiento', $data['known'], true ), 'Una ruta sin permiso no se ofrece, pero sí se conoce para mostrar «sin acceso» y no «no existe».' );
			app01_check( ! str_contains( (string) wp_json_encode( $data['sections'] ), 'knowledge' ), 'La sección sin permiso no viaja en la navegación.' );
		},
		'los recursos solo se encolan en la aplicación y llevan lo que dice app.asset.php' => static function (): void {
			app01_boot( Capabilities::ALL );
			$asset = App::asset();
			app01_check( in_array( 'wp-element', $asset['dependencies'], true ) && in_array( 'wp-api-fetch', $asset['dependencies'], true ), 'Depende de wp-element y wp-api-fetch.' );
			app01_check( 1 === preg_match( '/^[a-f0-9]{20}$/', $asset['version'] ), 'La versión es un hash del contenido.' );
			$GLOBALS['app01']['screen'] = (object) array( 'id' => App::hook() );
			$GLOBALS['concatenate_scripts'] = true;
			Assets::enqueue();
			app01_check( true === $GLOBALS['concatenate_scripts'], 'Producción conserva la política de recursos del sitio.' );
			$GLOBALS['app01_environment'] = 'local';
			Assets::enqueue();
			app01_check( false === $GLOBALS['concatenate_scripts'], 'Local usa archivos estáticos de WordPress.' );
			unset( $GLOBALS['app01_environment'], $GLOBALS['concatenate_scripts'] );
			$script = $GLOBALS['app01']['scripts']['bsc-chat-spa'] ?? null;
			$style  = $GLOBALS['app01']['styles']['bsc-chat-spa'] ?? null;
			app01_check( null !== $script && 'https://example.test/theme/plugins/bsc-chat/assets/app/app.js' === $script[0] && $asset['dependencies'] === $script[1] && $asset['version'] === $script[2] && true === $script[3], 'El paquete se encola en el pie con las dependencias y la versión.' );
			app01_check( null !== $style && str_ends_with( $style[0], '/assets/css/app.css' ) && array( 'bsc-chat-tokens' ) === $style[1], 'La hoja se encola después de los tokens.' );
			app01_check( ! str_contains( Assets::body_class( 'wp-admin' ), 'bsc-chat-screen' ), 'La aplicación no oculta el lateral ni la barra de WordPress.' );
			// Una pantalla PHP retirada no se encola ni lleva el paquete.
			$GLOBALS['app01']['styles']  = array();
			$GLOBALS['app01']['scripts'] = array();
			$GLOBALS['app01']['screen']  = (object) array( 'id' => 'bsc-dashboard_page_bsc-chat-knowledge' );
			Assets::enqueue();
			app01_check( array() === $GLOBALS['app01']['scripts'] && array() === $GLOBALS['app01']['styles'], 'Las pantallas PHP retiradas no cargan nada.' );
			// Otra pantalla de wp-admin tampoco.
			$GLOBALS['app01']['scripts'] = array();
			$GLOBALS['app01']['screen']  = (object) array( 'id' => 'toplevel_page_bsc-orders' );
			Assets::enqueue();
			app01_check( array() === $GLOBALS['app01']['scripts'], 'Una pantalla ajena no encola nada.' );
			// Sin permiso en la pantalla de la aplicación: nada.
			$GLOBALS['app01']['caps']    = array( 'bsc_chat_notes' );
			$GLOBALS['app01']['screen']  = (object) array( 'id' => App::hook() );
			$GLOBALS['app01']['scripts'] = array();
			Assets::enqueue();
			app01_check( array() === $GLOBALS['app01']['scripts'], 'Si pierde el permiso, no se encola.' );
		},
		'lo compilado coincide con las fuentes' => static function (): void {
			$theme = dirname( __DIR__, 4 );
			$js    = (string) file_get_contents( $theme . '/plugins/bsc-chat/assets/app/app.js' );
			app01_check( '' !== $js && str_ends_with( $js, "\n" ), 'Existe el paquete compilado.' );
			app01_check( ! str_contains( $js, 'sourceMappingURL=data:' ), 'El mapa de fuentes es un archivo aparte.' );
			$map = json_decode( (string) file_get_contents( $theme . '/plugins/bsc-chat/assets/app/app.js.map' ), true );
			app01_check( is_array( $map ) && 3 === $map['version'] && ! empty( $map['sources'] ), 'Existe el mapa de fuentes.' );
			app01_check( substr( hash( 'sha256', str_replace( "\r\n", "\n", $js ) ), 0, 20 ) === App::asset()['version'], 'La versión de app.asset.php es el hash de app.js.' );
			app01_check( ! preg_match( '/\bapi_?key\b|sk-[a-z0-9]{8}/i', $js ), 'El paquete no lleva claves.' );
			$node = trim( (string) shell_exec( 'node --version 2>&1' ) );
			if ( 1 !== preg_match( '/^v\d+\./', $node ) ) {
				fwrite( STDERR, "APP01: node no está disponible; se omite la recompilación en memoria.\n" );
				return;
			}
			$output = array();
			$status = 0;
			exec( 'node ' . escapeshellarg( $theme . '/tools/check-app-build-sync.js' ) . ' 2>&1', $output, $status );
			app01_check( 0 === $status, 'La recompilación en memoria coincide con lo versionado: ' . implode( ' | ', $output ) );
		},
	);
}

try {
	$scenarios = app01_scenarios();
	foreach ( array( $scenarios, array_reverse( $scenarios, true ), $scenarios ) as $pass => $set ) {
		foreach ( $set as $name => $scenario ) {
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $name . ' (pasada ' . ( $pass + 1 ) . '): ' . $error->getMessage(), 0, $error );
			}
		}
	}
	echo "APP01 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
