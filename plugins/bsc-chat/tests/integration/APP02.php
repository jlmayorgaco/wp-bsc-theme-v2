<?php
/**
 * Conversaciones en la aplicación (APP02): redirección de la bandeja PHP y permisos.
 *
 * Emula lo que importa de WordPress (permisos, cola de acciones, redirección segura) y arranca el módulo real.
 * Comprueba que `admin.php?page=bsc-chat-inbox` lleva a `admin.php?page=bsc-chat#/conversaciones` y conserva `thread`
 * solo si tiene una forma segura, que otra página no se toca, que sin permiso o con el módulo apagado no hay
 * redirección, que la configuración inicial trae el identificador de la persona (sin secretos) y solo las
 * capacidades que tiene, y que lo compilado coincide con las fuentes. Cada escenario parte de cero y la suite corre
 * en orden directo, inverso y otra vez directo.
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
foreach ( array( 'Ports/TeamAccess', 'Admin/Capabilities', 'Admin/TeamPolicy', 'Application/Data/CommandInput', 'Application/OperationRejected', 'Http/Errors', 'Http/RequestGuard', 'Http/PublicGuard', 'Http/RouteHandler', 'Http/Routes', 'Http/WebChatController', 'Http/WebCartController', 'Admin/Screens', 'Admin/App', 'Admin/Menu', 'Admin/Assets', 'Infrastructure/Db/Schema', 'Module' ) as $file ) {
	require_once $module . '/src/' . $file . '.php';
}

$GLOBALS['app02'] = array(
	'caps'     => array(),
	'actions'  => array(),
	'redirect' => '',
	'user'     => 0,
);

class WooCommerce {}
function current_user_can( string $capability ): bool {
	return in_array( $capability, $GLOBALS['app02']['caps'], true );
}
function get_current_user_id(): int {
	return $GLOBALS['app02']['user'];
}
function add_submenu_page( string $parent, string $title, string $label, string $capability, string $slug, callable $callback ): string|false {
	return current_user_can( $capability ) ? ( '' === $parent ? 'admin_page_' : 'bsc-dashboard_page_' ) . $slug : false;
}
function add_filter( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	return true;
}
function add_action( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['app02']['actions'][ $name ][] = $callback;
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
	$GLOBALS['app02']['redirect'] = $location;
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

function app02_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'APP02: ' . $message );
	}
}

/**
 * Parte de cero.
 *
 * @param string[] $caps Permisos de la persona.
 * @param bool     $on Módulo encendido.
 */
function app02_boot( array $caps, bool $on = true, int $user = 7 ): void {
	$GLOBALS['app02']['caps']     = $caps;
	$GLOBALS['app02']['actions']  = array();
	$GLOBALS['app02']['redirect'] = '';
	$GLOBALS['app02']['user']     = $user;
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
function app02_visit( array $query ): string {
	$_GET                         = $query;
	$GLOBALS['app02']['redirect'] = '';
	try {
		App::redirect_legacy_inbox();
	} catch ( RuntimeException $error ) {
		app02_check( 'redirect' === $error->getMessage(), 'Solo se espera la redirección.' );
	}
	return $GLOBALS['app02']['redirect'];
}

function app02_scenarios(): array {
	$app     = 'https://example.test/wp-admin/admin.php?page=bsc-chat';
	$app_url = $app;
	return array(
		'la bandeja PHP redirige a la aplicación' => static function () use ( $app ): void {
			app02_boot( Capabilities::ALL );
			app02_check( $app . '#/conversaciones' === app02_visit( array( 'page' => 'bsc-chat-inbox' ) ), 'Sin thread va a la lista.' );
			app02_check( $app . '#/conversaciones' === App::legacy_inbox_target( 'bsc-chat-inbox' ), 'El destino se calcula sin efectos.' );
		},
		'conserva el thread solo con una forma segura' => static function () use ( $app ): void {
			app02_boot( Capabilities::ALL );
			$uuid = '123e4567-e89b-42d3-a456-426614174000';
			app02_check( $app . '#/conversaciones/' . $uuid === app02_visit( array( 'page' => 'bsc-chat-inbox', 'thread' => $uuid ) ), 'Un identificador válido se conserva.' );
			app02_check( $app . '#/conversaciones/demo-0' === app02_visit( array( 'page' => 'bsc-chat-inbox', 'thread' => 'demo-0' ) ), 'También el de la demostración.' );
			foreach ( array( '../x', '<script>alert(1)</script>', 'a b', 'a#b', 'a/b', 'a?b=1', str_repeat( 'a', 65 ), '' ) as $evil ) {
				app02_check( $app . '#/conversaciones' === app02_visit( array( 'page' => 'bsc-chat-inbox', 'thread' => $evil ) ), 'Un thread inseguro se descarta: ' . $evil );
			}
			app02_check( $app . '#/conversaciones' === app02_visit( array( 'page' => 'bsc-chat-inbox', 'thread' => array( 'x' ) ) ), 'Un thread con forma de lista se descarta.' );
		},
		'otras páginas no se tocan' => static function (): void {
			app02_boot( Capabilities::ALL );
			foreach ( array( 'bsc-chat', 'bsc-chat-home', 'bsc-chat-knowledge', 'bsc-chat-inbox-x', 'otra', '' ) as $page ) {
				app02_check( '' === app02_visit( array( 'page' => $page ) ), 'La página «' . $page . '» no redirige.' );
			}
			app02_check( '' === app02_visit( array() ), 'Sin page no redirige.' );
			app02_check( '' === App::legacy_inbox_target( 'bsc-chat-home', 'x' ), 'El destino de otra página es vacío.' );
		},
		'sin permiso para ver la bandeja no hay redirección' => static function (): void {
			app02_boot( array( 'bsc_chat_configure' ) );
			app02_check( '' === app02_visit( array( 'page' => 'bsc-chat-inbox' ) ), 'Quien no puede leer conversaciones no se redirige: WordPress responde con su aviso de permiso.' );
			app02_boot( array() );
			app02_check( '' === app02_visit( array( 'page' => 'bsc-chat-inbox' ) ), 'Sin permisos del módulo tampoco.' );
			app02_boot( array( 'bsc_chat_reply', 'bsc_chat_notes' ) );
			app02_check( '' === app02_visit( array( 'page' => 'bsc-chat-inbox' ) ), 'Responder sin leer no abre la bandeja.' );
		},
		'con el módulo apagado no hay redirección' => static function (): void {
			app02_boot( Capabilities::ALL, false );
			app02_check( 'off' === Module::mode(), 'El módulo está apagado.' );
			app02_check( '' === app02_visit( array( 'page' => 'bsc-chat-inbox' ) ), 'No redirige.' );
					},
		'Menu redirige al montar el menú, sin ganchos nuevos' => static function () use ( $app_url ): void {
			app02_boot( Capabilities::ALL );
			Menu::register();
			app02_check( array( 'admin_menu' ) === array_keys( $GLOBALS['app02']['actions'] ), 'Menu no engancha nada más que admin_menu (la lista de F01 es exacta).' );
			$_GET = array( 'page' => 'bsc-chat-inbox', 'thread' => 'demo-1' );
			try {
				Menu::add_menu();
				app02_check( false, 'Al montar el menú con la bandeja anterior debe redirigir.' );
			} catch ( RuntimeException $error ) {
				app02_check( 'redirect' === $error->getMessage() && $app_url . '#/conversaciones/demo-1' === $GLOBALS['app02']['redirect'], 'Redirige a la aplicación con el thread.' );
			}
			$_GET = array( 'page' => 'bsc-chat' );
			Menu::add_menu();
			app02_check( 'bsc-chat' === Menu::entry(), 'La aplicación se monta sin redirigir.' );
			app02_boot( array( 'bsc_chat_configure' ) );
			$_GET = array( 'page' => 'bsc-chat-inbox' );
			Menu::add_menu();
			app02_check( '' === $GLOBALS['app02']['redirect'], 'Sin permiso de lectura el menú no redirige.' );
		},
		'la configuración trae la persona y solo sus capacidades' => static function (): void {
			app02_boot( array( 'bsc_chat_read', 'bsc_chat_reply' ), true, 42 );
			$config = App::config();
			app02_check( 42 === $config['userId'], 'El identificador de la persona viaja como número.' );
			app02_check( array( 'bsc_chat_read', 'bsc_chat_reply' ) === $config['capabilities'], 'Solo las capacidades que tiene.' );
			$routes = array();
			foreach ( $config['sections'] as $section ) {
				foreach ( $section['tabs'] as $tab ) {
					$routes[] = $tab['route'];
				}
			}
			app02_check( in_array( '/conversaciones', $routes, true ), 'La ruta /conversaciones está permitida.' );
			app02_check( ! in_array( '/asistente/conocimiento', $routes, true ), 'Las que no tiene no aparecen.' );
			$json = (string) wp_json_encode( $config );
			app02_check( 1 !== preg_match( '/secret|token|api_?key|password/i', $json ), 'Sin secretos en la configuración.' );
			app02_boot( array( 'bsc_chat_read' ), true, 0 );
			app02_check( 0 === App::config()['userId'], 'Sin sesión, 0.' );
		},
		'lo compilado coincide con las fuentes y trae Conversaciones' => static function (): void {
			$theme = dirname( __DIR__, 4 );
			$js    = (string) file_get_contents( $theme . '/plugins/bsc-chat/assets/app/app.js' );
			app02_check( str_contains( $js, '/conversaciones' ) && str_contains( $js, 'Abrir demostración' ), 'El paquete incluye la sección Conversaciones.' );
			app02_check( 1 !== preg_match( '/\bapi_?key\b|sk-[a-z0-9]{8}/i', $js ), 'El paquete no lleva claves.' );
			$node = trim( (string) shell_exec( 'node --version 2>&1' ) );
			if ( 1 !== preg_match( '/^v\d+\./', $node ) ) {
				fwrite( STDERR, "APP02: node no está disponible; se omite la recompilación en memoria.\n" );
				return;
			}
			$output = array();
			$status = 0;
			exec( 'node ' . escapeshellarg( $theme . '/tools/check-app-build-sync.js' ) . ' 2>&1', $output, $status );
			app02_check( 0 === $status, 'La recompilación en memoria coincide con lo versionado: ' . implode( ' | ', $output ) );
		},
	);
}

try {
	$scenarios = app02_scenarios();
	foreach ( array( $scenarios, array_reverse( $scenarios, true ), $scenarios ) as $pass => $set ) {
		foreach ( $set as $name => $scenario ) {
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $name . ' (pasada ' . ( $pass + 1 ) . '): ' . $error->getMessage(), 0, $error );
			}
		}
	}
	echo "APP02 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
