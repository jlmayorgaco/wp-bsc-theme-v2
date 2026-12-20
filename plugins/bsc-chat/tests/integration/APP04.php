<?php
/**
 * Ajustes y Equipo en la aplicación (APP04): redirecciones de las cuatro pantallas PHP y permiso de las claves.
 *
 * Emula lo que importa de WordPress (permisos, cola de acciones, redirección segura) y arranca el módulo real.
 * Comprueba que cada `admin.php?page=bsc-chat-<pantalla>` de Ajustes y Equipo lleva a su ruta, con el permiso de esa pantalla,
 * que otras páginas no se tocan, que `canManageKeys` solo es cierto para quien administra el sitio (y la red en multisitio),
 * que ninguna clave ni secreto viaja en la configuración y que lo compilado coincide con las fuentes. Cada escenario parte
 * de cero y la suite corre en orden directo, inverso y otra vez directo.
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

$GLOBALS['app04'] = array(
	'caps'     => array(),
	'actions'  => array(),
	'redirect' => '',
	'user'     => 0,
);

class WooCommerce {}
function current_user_can( string $capability ): bool {
	return in_array( $capability, $GLOBALS['app04']['caps'], true );
}
function get_current_user_id(): int {
	return $GLOBALS['app04']['user'];
}
function add_submenu_page( string $parent, string $title, string $label, string $capability, string $slug, callable $callback ): string|false {
	return current_user_can( $capability ) ? ( '' === $parent ? 'admin_page_' : 'bsc-dashboard_page_' ) . $slug : false;
}
function add_filter( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	return true;
}
function add_action( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['app04']['actions'][ $name ][] = $callback;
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
	$GLOBALS['app04']['redirect'] = $location;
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

function app04_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'APP04: ' . $message );
	}
}

/**
 * Parte de cero.
 *
 * @param string[] $caps Permisos de la persona.
 * @param bool     $on Módulo encendido.
 */
function app04_boot( array $caps, bool $on = true, int $user = 7 ): void {
	$GLOBALS['app04']['caps']     = $caps;
	$GLOBALS['app04']['actions']  = array();
	$GLOBALS['app04']['redirect'] = '';
	$GLOBALS['app04']['user']     = $user;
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
function app04_visit( array $query ): string {
	$_GET                         = $query;
	$GLOBALS['app04']['redirect'] = '';
	try {
		App::redirect_legacy_settings();
	} catch ( RuntimeException $error ) {
		app04_check( 'redirect' === $error->getMessage(), 'Solo se espera la redirección.' );
	}
	return $GLOBALS['app04']['redirect'];
}


/** Multisitio simulado: `is_multisite()` y `is_super_admin()` leen estos valores. */
function is_multisite(): bool {
	return $GLOBALS['app04']['multisite'] ?? false;
}
function is_super_admin(): bool {
	return $GLOBALS['app04']['super'] ?? false;
}

function app04_scenarios(): array {
	$app    = 'https://example.test/wp-admin/admin.php?page=bsc-chat';
	$routes = array(
		'bsc-chat-channels'  => '/ajustes/canales',
		'bsc-chat-providers' => '/ajustes/proveedores',
		'bsc-chat-privacy'   => '/ajustes/privacidad',
		'bsc-chat-team'      => '/equipo/horarios',
	);
	return array(
		'cada pantalla PHP de Ajustes y Equipo redirige a su ruta' => static function () use ( $app, $routes ): void {
			app04_boot( Capabilities::ALL );
			foreach ( $routes as $page => $route ) {
				app04_check( $app . '#' . $route === app04_visit( array( 'page' => $page ) ), 'La página «' . $page . '» va a ' . $route . '.' );
				app04_check( $app . '#' . $route === App::legacy_settings_target( $page ), 'El destino se calcula sin efectos: ' . $page );
			}
		},
		'otras páginas no se tocan' => static function (): void {
			app04_boot( Capabilities::ALL );
			foreach ( array( 'bsc-chat', 'bsc-chat-home', 'bsc-chat-inbox', 'bsc-chat-followups', 'bsc-chat-knowledge', 'bsc-chat-channels-x', 'bsc-chat-team2', 'otra', '' ) as $page ) {
				app04_check( '' === app04_visit( array( 'page' => $page ) ), 'La página «' . $page . '» no redirige.' );
			}
			app04_check( '' === app04_visit( array() ), 'Sin page no redirige.' );
			app04_check( '' === app04_visit( array( 'page' => array( 'bsc-chat-providers' ) ) ), 'Un page con forma de lista no redirige.' );
			app04_check( '' === App::legacy_settings_target( 'bsc-chat-home' ), 'El destino de otra página es vacío.' );
		},
		'la redirección ignora otros parámetros y no los copia' => static function () use ( $app ): void {
			app04_boot( Capabilities::ALL );
			$target = app04_visit(
				array(
					'page'        => 'bsc-chat-providers',
					'redirect_to' => 'https://evil.test',
					'key'         => 'valor-secreto-123',
				)
			);
			app04_check( $app . '#/ajustes/proveedores' === $target, 'El destino es fijo.' );
			app04_check( ! str_contains( $target, 'secreto' ) && ! str_contains( $target, 'evil' ), 'No copia parámetros.' );
		},
		'cada pantalla exige su propio permiso' => static function (): void {
			// Equipo se abre con bsc_chat_assign; Ajustes, con bsc_chat_configure.
			app04_boot( array( 'bsc_chat_read', 'bsc_chat_assign' ) );
			app04_check( '' !== app04_visit( array( 'page' => 'bsc-chat-team' ) ), 'Con asignar, Equipo redirige.' );
			app04_check( '' === app04_visit( array( 'page' => 'bsc-chat-channels' ) ), 'Con asignar, Canales no redirige.' );
			app04_boot( array( 'bsc_chat_read', 'bsc_chat_configure' ) );
			app04_check( '' !== app04_visit( array( 'page' => 'bsc-chat-privacy' ) ), 'Con configurar, Privacidad redirige.' );
			app04_check( '' === app04_visit( array( 'page' => 'bsc-chat-team' ) ), 'Con configurar sin asignar, Equipo no redirige.' );
			app04_boot( array( 'bsc_chat_read' ) );
			foreach ( array( 'bsc-chat-channels', 'bsc-chat-providers', 'bsc-chat-privacy', 'bsc-chat-team' ) as $page ) {
				app04_check( '' === app04_visit( array( 'page' => $page ) ), 'Sin permiso no redirige: ' . $page );
			}
		},
		'con el módulo apagado no hay redirección' => static function (): void {
			app04_boot( Capabilities::ALL, false );
			app04_check( 'off' === Module::mode(), 'El módulo está apagado.' );
			app04_check( '' === app04_visit( array( 'page' => 'bsc-chat-team' ) ), 'No redirige.' );
		},
		'Menu redirige al montar el menú, sin ganchos nuevos' => static function () use ( $app ): void {
			app04_boot( Capabilities::ALL );
			Menu::register();
			app04_check( array( 'admin_menu' ) === array_keys( $GLOBALS['app04']['actions'] ), 'Menu no engancha nada más que admin_menu (la lista de F01 es exacta).' );
			$_GET = array( 'page' => 'bsc-chat-privacy' );
			try {
				Menu::add_menu();
				app04_check( false, 'Al montar el menú con una pantalla anterior debe redirigir.' );
			} catch ( RuntimeException $error ) {
				app04_check( 'redirect' === $error->getMessage() && $app . '#/ajustes/privacidad' === $GLOBALS['app04']['redirect'], 'Redirige a la aplicación.' );
			}
			$GLOBALS['app04']['redirect'] = '';
			$_GET                         = array( 'page' => 'bsc-chat' );
			Menu::add_menu();
			app04_check( 'bsc-chat' === Menu::entry() && '' === $GLOBALS['app04']['redirect'], 'La aplicación se monta sin redirigir.' );
			app04_boot( array( 'bsc_chat_read' ) );
			$_GET = array( 'page' => 'bsc-chat-team' );
			Menu::add_menu();
			app04_check( '' === $GLOBALS['app04']['redirect'], 'Sin permiso el menú no redirige.' );
		},
		'las rutas de Ajustes y Equipo están permitidas según el permiso' => static function () use ( $routes ): void {
			app04_boot( Capabilities::ALL );
			$tabs = array_column( array_merge( ...array_column( App::config()['sections'], 'tabs' ) ), 'route' );
			foreach ( $routes as $route ) {
				app04_check( in_array( $route, $tabs, true ), 'La ruta ' . $route . ' está permitida.' );
			}
			app04_boot( array( 'bsc_chat_read', 'bsc_chat_assign' ) );
			$tabs = array_column( array_merge( ...array_column( App::config()['sections'], 'tabs' ) ), 'route' );
			app04_check( in_array( '/equipo/horarios', $tabs, true ) && ! in_array( '/ajustes/canales', $tabs, true ), 'Solo ve las rutas que su permiso abre.' );
		},
		'canManageKeys solo para quien administra el sitio y, en multisitio, la red' => static function (): void {
			$all = array_merge( Capabilities::ALL, array( 'manage_options' ) );
			app04_boot( $all );
			app04_check( true === App::config()['canManageKeys'], 'Administradora: puede.' );
			app04_boot( Capabilities::ALL );
			app04_check( false === App::config()['canManageKeys'], 'Con configurar pero sin manage_options: no puede.' );
			app04_boot( $all );
			$GLOBALS['app04']['multisite'] = true;
			app04_check( false === App::config()['canManageKeys'], 'En multisitio sin ser superadministradora: no puede.' );
			$GLOBALS['app04']['super'] = true;
			app04_check( true === App::config()['canManageKeys'], 'En multisitio siendo superadministradora: puede.' );
			$GLOBALS['app04']['multisite'] = false;
			$GLOBALS['app04']['super']     = false;
		},
		'la configuración no trae claves ni secretos' => static function (): void {
			app04_boot( array_merge( Capabilities::ALL, array( 'manage_options' ) ) );
			$json = (string) wp_json_encode( App::config() );
			app04_check( 1 !== preg_match( '/api_?key|password|BSC_CHAT_[A-Z_]*KEY|witness/i', $json ), 'Sin claves en la configuración.' );
		},
		'lo compilado coincide con las fuentes y trae Ajustes y Equipo' => static function (): void {
			$theme = dirname( __DIR__, 4 );
			$js    = (string) file_get_contents( $theme . '/plugins/bsc-chat/assets/app/app.js' );
			foreach ( array( '/ajustes/canales', '/ajustes/proveedores', '/ajustes/privacidad', '/equipo/horarios', 'new-password', 'Sí, generar', 'Sí, borrar', 'Para confirmar, escribe exactamente', 'Cambiaste el correo' ) as $needle ) {
				app04_check( str_contains( $js, $needle ), 'El paquete incluye «' . $needle . '».' );
			}
			app04_check( 1 !== preg_match( '/sk-[a-z0-9]{8}/i', $js ), 'El paquete no lleva claves.' );
			// El campo de clave nunca recibe un valor guardado: ningún `value=` ni `defaultValue` en el campo de contraseña.
			$source = (string) file_get_contents( $theme . '/plugins/bsc-chat/app/src/sections/settings/Providers.jsx' );
			app04_check( 1 === preg_match( '/type="password"/', $source ) && 1 !== preg_match( '/type="password"[^>]*(value=|defaultValue)/s', $source ), 'El campo de clave no es controlado ni recibe valor.' );
			$node = trim( (string) shell_exec( 'node --version 2>&1' ) );
			if ( 1 !== preg_match( '/^v\d+\./', $node ) ) {
				fwrite( STDERR, "APP04: node no está disponible; se omite la recompilación en memoria.\n" );
				return;
			}
			$output = array();
			$status = 0;
			exec( 'node ' . escapeshellarg( $theme . '/tools/check-app-build-sync.js' ) . ' 2>&1', $output, $status );
			app04_check( 0 === $status, 'La recompilación en memoria coincide con lo versionado: ' . implode( ' | ', $output ) );
		},
	);
}

try {
	$scenarios = app04_scenarios();
	foreach ( array( $scenarios, array_reverse( $scenarios, true ), $scenarios ) as $pass => $set ) {
		foreach ( $set as $name => $scenario ) {
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $name . ' (pasada ' . ( $pass + 1 ) . '): ' . $error->getMessage(), 0, $error );
			}
		}
	}
	echo "APP04 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
