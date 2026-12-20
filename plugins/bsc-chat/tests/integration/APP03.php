<?php
/**
 * Asistente en la aplicación (APP03): redirecciones de las cinco pantallas PHP y datos de arranque.
 *
 * Emula lo que importa de WordPress (permisos, cola de acciones, redirección segura) y arranca el módulo real.
 * Comprueba que cada `admin.php?page=bsc-chat-<pantalla>` del Asistente lleva a su ruta `#/asistente/...`, que otras
 * páginas no se tocan, que sin `bsc_chat_configure` o con el módulo apagado no hay redirección, que la configuración
 * trae el catálogo de preguntas y las categorías solo para quien puede configurar, y que lo compilado coincide con
 * las fuentes. Cada escenario parte de cero y la suite corre en orden directo, inverso y otra vez directo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\App;
use BSC\Chat\Admin\Capabilities;
use BSC\Chat\Admin\Menu;
use BSC\Chat\Admin\Screens;
use BSC\Chat\Module;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$module = dirname( __DIR__, 2 );
define( 'ABSPATH', __DIR__ . '/' );
foreach ( array( 'Ports/TeamAccess', 'Admin/Capabilities', 'Admin/TeamPolicy', 'Application/Data/CommandInput', 'Application/OperationRejected', 'Http/Errors', 'Http/RequestGuard', 'Http/PublicGuard', 'Http/RouteHandler', 'Http/Routes', 'Http/WebChatController', 'Http/WebCartController', 'Domain/Assistant/Playbook', 'Admin/Screens', 'Admin/App', 'Admin/Menu', 'Admin/Assets', 'Infrastructure/Db/Schema', 'Module' ) as $file ) {
	require_once $module . '/src/' . $file . '.php';
}

$GLOBALS['app03'] = array(
	'caps'     => array(),
	'actions'  => array(),
	'redirect' => '',
	'user'     => 0,
);

class WooCommerce {}
function current_user_can( string $capability ): bool {
	return in_array( $capability, $GLOBALS['app03']['caps'], true );
}
function get_current_user_id(): int {
	return $GLOBALS['app03']['user'];
}
function add_submenu_page( string $parent, string $title, string $label, string $capability, string $slug, callable $callback ): string|false {
	return current_user_can( $capability ) ? ( '' === $parent ? 'admin_page_' : 'bsc-dashboard_page_' ) . $slug : false;
}
function add_filter( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	return true;
}
function add_action( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['app03']['actions'][ $name ][] = $callback;
	return true;
}
function sanitize_key( string $value ): string {
	return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', $value ) );
}
function sanitize_text_field( string $value ): string {
	return trim( strip_tags( $value ) );
}
function wp_unslash( mixed $value ): mixed {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}
/** Como `wp_safe_redirect`, sin salir: el sitio hace `exit` justo después; aquí se lanza para poder comprobarlo. */
function wp_safe_redirect( string $location ): bool {
	$GLOBALS['app03']['redirect'] = $location;
	throw new RuntimeException( 'redirect' );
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

/** Categorías de la tienda de la prueba (id => nombre), como las devuelve `get_terms( fields => id=>name )`. */
function get_terms( array $args ): array {
	return array(
		12 => 'Cuidado facial',
		7  => 'Marca de prueba',
	);
}

function app03_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'APP03: ' . $message );
	}
}

/**
 * Parte de cero.
 *
 * @param string[] $caps Permisos de la persona.
 * @param bool     $on Módulo encendido.
 */
function app03_boot( array $caps, bool $on = true, int $user = 7 ): void {
	$GLOBALS['app03']['caps']     = $caps;
	$GLOBALS['app03']['actions']  = array();
	$GLOBALS['app03']['redirect'] = '';
	$GLOBALS['app03']['user']     = $user;
	$_GET                         = array();
	putenv( 'BSC_CHAT_ENABLED=' . ( $on ? '1' : '0' ) );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	Module::boot();
	Screens::load();
	Menu::add_menu();
}

/**
 * Pide una página de wp-admin y devuelve a dónde redirige, o vacío si no redirige.
 *
 * @param array<string,string> $query Parámetros de la URL.
 */
function app03_visit( array $query ): string {
	$_GET                         = $query;
	$GLOBALS['app03']['redirect'] = '';
	try {
		App::redirect_legacy_assistant();
	} catch ( RuntimeException $error ) {
		app03_check( 'redirect' === $error->getMessage(), 'Solo se espera la redirección.' );
	}
	return $GLOBALS['app03']['redirect'];
}

function app03_scenarios(): array {
	$app    = 'https://example.test/wp-admin/admin.php?page=bsc-chat';
	$routes = array(
		'bsc-chat-assistant'  => '/asistente/personalidad',
		'bsc-chat-knowledge'  => '/asistente/conocimiento',
		'bsc-chat-playbook'   => '/asistente/guias',
		'bsc-chat-autonomy'   => '/asistente/autonomia',
		'bsc-chat-playground' => '/asistente/pruebas',
	);
	return array(
		'cada pantalla PHP del Asistente redirige a su ruta' => static function () use ( $app, $routes ): void {
			app03_boot( Capabilities::ALL );
			foreach ( $routes as $page => $route ) {
				app03_check( $app . '#' . $route === app03_visit( array( 'page' => $page ) ), 'La página «' . $page . '» va a ' . $route . '.' );
				app03_check( $app . '#' . $route === App::legacy_assistant_target( $page ), 'El destino se calcula sin efectos: ' . $page );
			}
		},
		'otras páginas no se tocan' => static function (): void {
			app03_boot( Capabilities::ALL );
			foreach ( array( 'bsc-chat', 'bsc-chat-home', 'bsc-chat-inbox', 'bsc-chat-followups', 'bsc-chat-channels', 'bsc-chat-assistant-x', 'bsc-chat-knowledge2', 'otra', '' ) as $page ) {
				app03_check( '' === app03_visit( array( 'page' => $page ) ), 'La página «' . $page . '» no redirige.' );
			}
			app03_check( '' === app03_visit( array() ), 'Sin page no redirige.' );
			app03_check( '' === app03_visit( array( 'page' => array( 'bsc-chat-knowledge' ) ) ), 'Un page con forma de lista no redirige.' );
			app03_check( '' === App::legacy_assistant_target( 'bsc-chat-home' ), 'El destino de otra página es vacío.' );
		},
		'la redirección ignora otros parámetros y no los copia' => static function () use ( $app ): void {
			app03_boot( Capabilities::ALL );
			$target = app03_visit( array( 'page' => 'bsc-chat-knowledge', 'redirect_to' => 'https://evil.test', 'thread' => '<script>' ) );
			app03_check( $app . '#/asistente/conocimiento' === $target, 'El destino es fijo.' );
		},
		'sin permiso de configurar no hay redirección' => static function (): void {
			app03_boot( array( 'bsc_chat_read' ) );
			app03_check( '' === app03_visit( array( 'page' => 'bsc-chat-knowledge' ) ), 'Quien solo lee no se redirige: WordPress responde con su aviso de permiso.' );
			app03_boot( array() );
			app03_check( '' === app03_visit( array( 'page' => 'bsc-chat-assistant' ) ), 'Sin permisos del módulo tampoco.' );
		},
		'con el módulo apagado no hay redirección' => static function (): void {
			app03_boot( Capabilities::ALL, false );
			app03_check( 'off' === Module::mode(), 'El módulo está apagado.' );
			app03_check( '' === app03_visit( array( 'page' => 'bsc-chat-autonomy' ) ), 'No redirige.' );
		},
		'Menu redirige al montar el menú, sin ganchos nuevos' => static function () use ( $app ): void {
			app03_boot( Capabilities::ALL );
			Menu::register();
			app03_check( array( 'admin_menu' ) === array_keys( $GLOBALS['app03']['actions'] ), 'Menu no engancha nada más que admin_menu (la lista de F01 es exacta).' );
			$_GET = array( 'page' => 'bsc-chat-playground' );
			try {
				Menu::add_menu();
				app03_check( false, 'Al montar el menú con una pantalla anterior debe redirigir.' );
			} catch ( RuntimeException $error ) {
				app03_check( 'redirect' === $error->getMessage() && $app . '#/asistente/pruebas' === $GLOBALS['app03']['redirect'], 'Redirige a la aplicación.' );
			}
			$GLOBALS['app03']['redirect'] = '';
			$_GET                         = array( 'page' => 'bsc-chat' );
			Menu::add_menu();
			app03_check( 'bsc-chat' === Menu::entry() && '' === $GLOBALS['app03']['redirect'], 'La aplicación se monta sin redirigir.' );
			app03_boot( array( 'bsc_chat_read' ) );
			$_GET = array( 'page' => 'bsc-chat-playbook' );
			Menu::add_menu();
			app03_check( '' === $GLOBALS['app03']['redirect'], 'Sin permiso de configurar el menú no redirige.' );
		},
		'la configuración trae el catálogo y las categorías solo a quien configura' => static function () use ( $routes ): void {
			app03_boot( Capabilities::ALL );
			$config = App::config();
			app03_check( isset( $config['assistant']['asks']['skin_type'] ) && count( $config['assistant']['asks'] ) >= 19, 'Trae el catálogo de preguntas de seguimiento.' );
			app03_check( array( array( 'id' => 12, 'name' => 'Cuidado facial' ), array( 'id' => 7, 'name' => 'Marca de prueba' ) ) === $config['assistant']['terms'], 'Trae las categorías como lista de id y nombre.' );
			$tabs = array();
			foreach ( $config['sections'] as $section ) {
				foreach ( $section['tabs'] as $tab ) {
					$tabs[] = $tab['route'];
				}
			}
			foreach ( $routes as $route ) {
				app03_check( in_array( $route, $tabs, true ), 'La ruta ' . $route . ' está permitida.' );
			}
			app03_boot( array( 'bsc_chat_read' ) );
			$config = App::config();
			app03_check( array() === $config['assistant']['asks'] && array() === $config['assistant']['terms'], 'Sin permiso de configurar no viaja nada.' );
			app03_check( ! in_array( '/asistente/conocimiento', array_column( array_merge( ...array_column( $config['sections'], 'tabs' ) ), 'route' ), true ), 'Las rutas que no tiene no aparecen.' );
			app03_boot( Capabilities::ALL );
			$json = (string) wp_json_encode( App::config() );
			app03_check( 1 !== preg_match( '/secret|token|api_?key|password/i', $json ), 'Sin secretos en la configuración.' );
		},
		'lo compilado coincide con las fuentes y trae el Asistente' => static function (): void {
			$theme = dirname( __DIR__, 4 );
			$js    = (string) file_get_contents( $theme . '/plugins/bsc-chat/assets/app/app.js' );
			foreach ( array( '/asistente/personalidad', '/asistente/conocimiento', '/asistente/guias', '/asistente/autonomia', '/asistente/pruebas', 'Campo de pruebas', 'Pregúntale al asistente', 'Aplicar sobre la versión actual' ) as $needle ) {
				app03_check( str_contains( $js, $needle ), 'El paquete incluye «' . $needle . '».' );
			}
			app03_check( 1 !== preg_match( '/\bapi_?key\b|sk-[a-z0-9]{8}/i', $js ), 'El paquete no lleva claves.' );
			$node = trim( (string) shell_exec( 'node --version 2>&1' ) );
			if ( 1 !== preg_match( '/^v\d+\./', $node ) ) {
				fwrite( STDERR, "APP03: node no está disponible; se omite la recompilación en memoria.\n" );
				return;
			}
			$output = array();
			$status = 0;
			exec( 'node ' . escapeshellarg( $theme . '/tools/check-app-build-sync.js' ) . ' 2>&1', $output, $status );
			app03_check( 0 === $status, 'La recompilación en memoria coincide con lo versionado: ' . implode( ' | ', $output ) );
		},
	);
}

try {
	$scenarios = app03_scenarios();
	foreach ( array( $scenarios, array_reverse( $scenarios, true ), $scenarios ) as $pass => $set ) {
		foreach ( $set as $name => $scenario ) {
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $name . ' (pasada ' . ( $pass + 1 ) . '): ' . $error->getMessage(), 0, $error );
			}
		}
	}
	echo "APP03 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
