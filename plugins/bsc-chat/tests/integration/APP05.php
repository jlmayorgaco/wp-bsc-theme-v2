<?php
/**
 * Automatizaciones en la aplicación y retiro de las vistas PHP (APP05).
 *
 * Emula lo que importa de WordPress (permisos, registro de páginas, redirección segura) y arranca el módulo real.
 * Comprueba que cada `admin.php?page=bsc-chat-*` anterior (las trece pantallas PHP retiradas) lleva a su ruta de la aplicación
 * con el permiso de esa pantalla, que ninguna se registra, que no queda vista, descriptor, JS ni CSS de ellas, que la
 * navegación ofrece Seguimiento y Acciones internas dentro de la aplicación y que lo compilado coincide con las fuentes.
 * Cada escenario parte de cero y la suite corre en orden directo, inverso y otra vez directo.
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

$GLOBALS['app05'] = array(
	'caps'     => array(),
	'actions'  => array(),
	'redirect' => '',
	'user'     => 0,
	'pages'    => array(),
	'screen'   => null,
	'styles'   => array(),
	'scripts'  => array(),
);

class WooCommerce {}
function current_user_can( string $capability ): bool {
	return in_array( $capability, $GLOBALS['app05']['caps'], true );
}
function get_current_user_id(): int {
	return $GLOBALS['app05']['user'];
}
/** Como WordPress: sin permiso no registra la página; devuelve el identificador de pantalla. */
function add_submenu_page( string $parent, string $title, string $label, string $capability, string $slug, callable $callback ): string|false {
	if ( ! current_user_can( $capability ) ) {
		return false;
	}
	$GLOBALS['app05']['pages'][] = $slug;
	return ( '' === $parent ? 'admin_page_' : 'bsc-dashboard_page_' ) . $slug;
}
function add_filter( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	return true;
}
function add_action( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['app05']['actions'][ $name ][] = $callback;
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
	$GLOBALS['app05']['redirect'] = $location;
	throw new RuntimeException( 'redirect' );
}
function get_current_screen(): ?object {
	return $GLOBALS['app05']['screen'];
}
function get_stylesheet_directory_uri(): string {
	return 'https://example.test/theme';
}
function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), string $version = '' ): void {
	$GLOBALS['app05']['styles'][ $handle ] = $src;
}
function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), string $version = '', bool $footer = false ): void {
	$GLOBALS['app05']['scripts'][ $handle ] = $src;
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
function get_terms( array $args ): array {
	return array();
}

function app05_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'APP05: ' . $message );
	}
}

/**
 * Parte de cero.
 *
 * @param string[] $caps Permisos de la persona.
 * @param bool     $on Módulo encendido.
 * @param bool     $menu Monta el menú (puede redirigir si $_GET apunta a una página anterior).
 */
function app05_boot( array $caps, bool $on = true, bool $menu = true ): void {
	$GLOBALS['app05']['caps']     = $caps;
	$GLOBALS['app05']['actions']  = array();
	$GLOBALS['app05']['redirect'] = '';
	$GLOBALS['app05']['user']     = 7;
	$GLOBALS['app05']['pages']    = array();
	$GLOBALS['app05']['screen']   = null;
	$GLOBALS['app05']['styles']   = array();
	$GLOBALS['app05']['scripts']  = array();
	$_GET                         = array();
	putenv( 'BSC_CHAT_ENABLED=' . ( $on ? '1' : '0' ) );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	Module::boot();
	Screens::load();
	if ( $menu ) {
		Menu::add_menu();
	}
}

/**
 * Pide una página de wp-admin a través de `Menu::add_menu()` (donde viven las redirecciones) y devuelve a dónde redirige,
 * o vacío si no redirige.
 *
 * @param array<string,string> $query Parámetros de la URL.
 */
function app05_visit( array $query ): string {
	$_GET                         = $query;
	$GLOBALS['app05']['redirect'] = '';
	$GLOBALS['app05']['pages']    = array();
	try {
		Menu::add_menu();
	} catch ( RuntimeException $error ) {
		app05_check( 'redirect' === $error->getMessage(), 'Solo se espera la redirección.' );
	}
	return $GLOBALS['app05']['redirect'];
}

/** Las trece pantallas PHP retiradas: página, ruta de la aplicación y permiso que exigía. */
function app05_retired(): array {
	return array(
		'bsc-chat-home'       => array( '/inicio', 'bsc_chat_read' ),
		'bsc-chat-inbox'      => array( '/conversaciones', 'bsc_chat_read' ),
		'bsc-chat-assistant'  => array( '/asistente/personalidad', 'bsc_chat_configure' ),
		'bsc-chat-knowledge'  => array( '/asistente/conocimiento', 'bsc_chat_configure' ),
		'bsc-chat-playbook'   => array( '/asistente/guias', 'bsc_chat_configure' ),
		'bsc-chat-autonomy'   => array( '/asistente/autonomia', 'bsc_chat_configure' ),
		'bsc-chat-playground' => array( '/asistente/pruebas', 'bsc_chat_configure' ),
		'bsc-chat-followups'  => array( '/automatizaciones/seguimiento', 'bsc_chat_followup' ),
		'bsc-chat-extensions' => array( '/automatizaciones/acciones', 'bsc_chat_read' ),
		'bsc-chat-channels'   => array( '/ajustes/canales', 'bsc_chat_configure' ),
		'bsc-chat-providers'  => array( '/ajustes/proveedores', 'bsc_chat_configure' ),
		'bsc-chat-privacy'    => array( '/ajustes/privacidad', 'bsc_chat_configure' ),
		'bsc-chat-team'       => array( '/equipo/horarios', 'bsc_chat_assign' ),
	);
}

function app05_scenarios(): array {
	$app = 'https://example.test/wp-admin/admin.php?page=bsc-chat';
	return array(
		'cada pantalla PHP retirada redirige a su ruta de la aplicación' => static function () use ( $app ): void {
			app05_boot( Capabilities::ALL, true, false );
			foreach ( app05_retired() as $page => $data ) {
				app05_check( $app . '#' . $data[0] === app05_visit( array( 'page' => $page ) ), 'La página «' . $page . '» va a ' . $data[0] . '.' );
			}
		},
		'Seguimiento, Acciones internas e Inicio calculan su destino sin efectos' => static function () use ( $app ): void {
			app05_boot( Capabilities::ALL, true, false );
			app05_check( $app . '#/automatizaciones/seguimiento' === App::legacy_automations_target( 'bsc-chat-followups' ), 'Seguimiento.' );
			app05_check( $app . '#/automatizaciones/acciones' === App::legacy_automations_target( 'bsc-chat-extensions' ), 'Acciones internas.' );
			app05_check( $app . '#/inicio' === App::legacy_automations_target( 'bsc-chat-home' ), 'Inicio.' );
			foreach ( array( 'bsc-chat-inbox', 'bsc-chat-team', 'bsc-chat', 'bsc-chat-followups-x', 'otra', '' ) as $page ) {
				app05_check( '' === App::legacy_automations_target( $page ), 'Otra página no tiene destino aquí: «' . $page . '».' );
			}
		},
		'la bandeja conserva el hilo y ningún otro parámetro viaja' => static function () use ( $app ): void {
			app05_boot( Capabilities::ALL, true, false );
			app05_check( $app . '#/conversaciones/abc-123' === app05_visit( array( 'page' => 'bsc-chat-inbox', 'thread' => 'abc-123' ) ), 'El hilo seguro se conserva.' );
			$target = app05_visit( array( 'page' => 'bsc-chat-followups', 'redirect_to' => 'https://evil.test', 'key' => 'valor-secreto-123', 'thread' => 'abc' ) );
			app05_check( $app . '#/automatizaciones/seguimiento' === $target, 'El destino de Seguimiento es fijo.' );
			app05_check( ! str_contains( $target, 'evil' ) && ! str_contains( $target, 'secreto' ), 'No copia parámetros.' );
			app05_check( $app . '#/conversaciones' === app05_visit( array( 'page' => 'bsc-chat-inbox', 'thread' => '../x' ) ), 'Un hilo con forma insegura se descarta.' );
		},
		'otras páginas no se tocan' => static function (): void {
			app05_boot( Capabilities::ALL, true, false );
			foreach ( array( 'bsc-chat', 'bsc-chat-followups-x', 'bsc-chat-extensions2', 'bsc-chat-demo', 'otra', '' ) as $page ) {
				app05_check( '' === app05_visit( array( 'page' => $page ) ), 'La página «' . $page . '» no redirige.' );
			}
			app05_check( '' === app05_visit( array() ), 'Sin page no redirige.' );
			app05_check( '' === app05_visit( array( 'page' => array( 'bsc-chat-followups' ) ) ), 'Un page con forma de lista no redirige.' );
		},
		'cada pantalla exige su propio permiso y sin él no redirige ni abre' => static function (): void {
			foreach ( app05_retired() as $page => $data ) {
				app05_boot( array_diff( Capabilities::ALL, array( $data[1] ) ), true, false );
				app05_check( '' === app05_visit( array( 'page' => $page ) ), 'Sin ' . $data[1] . ' no redirige: ' . $page );
				app05_check( ! in_array( $page, $GLOBALS['app05']['pages'], true ), 'Sin permiso la página retirada no queda registrada: ' . $page );
			}
			app05_boot( array( 'bsc_chat_notes' ), true, false );
			foreach ( array_keys( app05_retired() ) as $page ) {
				app05_check( '' === app05_visit( array( 'page' => $page ) ), 'Sin ningún permiso del módulo no redirige: ' . $page );
			}
			app05_boot( array( 'bsc_chat_followup' ), true, false );
			app05_check( '' !== app05_visit( array( 'page' => 'bsc-chat-followups' ) ), 'Con seguimiento, Seguimiento redirige.' );
			app05_check( '' === app05_visit( array( 'page' => 'bsc-chat-extensions' ) ), 'Con solo seguimiento, Acciones internas no redirige.' );
		},
		'con el módulo apagado no hay redirección' => static function (): void {
			app05_boot( Capabilities::ALL, false, false );
			app05_check( 'off' === Module::mode(), 'El módulo está apagado.' );
			foreach ( array_keys( app05_retired() ) as $page ) {
				app05_check( '' === app05_visit( array( 'page' => $page ) ), 'No redirige: ' . $page );
			}
		},
		'Menu redirige al montar el menú, sin ganchos nuevos, y solo registra la aplicación' => static function (): void {
			app05_boot( Capabilities::ALL, true, false );
			Menu::register();
			app05_check( array( 'admin_menu' ) === array_keys( $GLOBALS['app05']['actions'] ), 'Menu no engancha nada más que admin_menu (la lista de F01 es exacta).' );
			$GLOBALS['app05']['pages'] = array();
			Menu::add_menu();
			app05_check( array( 'bsc-chat' ) === $GLOBALS['app05']['pages'] && 'bsc-chat' === Menu::entry(), 'Solo se registra la aplicación; ninguna vista PHP.' );
		},
		'ninguna pantalla retirada se registra ni se encola, aunque la persona lo pueda todo' => static function (): void {
			app05_boot( Capabilities::ALL );
			foreach ( array_keys( app05_retired() ) as $page ) {
				app05_check( ! in_array( $page, $GLOBALS['app05']['pages'], true ), 'No se registra: ' . $page );
				$GLOBALS['app05']['screen'] = (object) array( 'id' => 'admin_page_' . $page );
				Assets::enqueue();
				app05_check( array() === $GLOBALS['app05']['styles'] && array() === $GLOBALS['app05']['scripts'], 'No encola nada: ' . $page );
				app05_check( '' === trim( Assets::body_class( '' ) ), 'No pone la clase de aislamiento: ' . $page );
			}
			app05_check( array() === Screens::accepted(), 'No queda ningún descriptor de pantalla PHP.' );
		},
		'no queda vista, descriptor, JS ni CSS de las pantallas retiradas' => static function (): void {
			$module = dirname( __DIR__, 2 );
			$theme  = dirname( __DIR__, 4 );
			$views  = array_map( 'basename', glob( $module . '/views/*.php' ) ?: array() );
			sort( $views );
			app05_check( array( 'cart-review.php', 'verify.php' ) === $views, 'Solo quedan las vistas públicas: ' . implode( ',', $views ) );
			app05_check( array() === ( glob( $module . '/screens/*.php' ) ?: array() ), 'No quedan descriptores en screens/.' );
			foreach ( array( 'app', 'assistant', 'autonomy', 'channels', 'extensions', 'followups', 'home', 'inbox', 'knowledge', 'playbook', 'playground', 'privacy', 'providers', 'team', 'store', 'sync', 'thread', 'navigation' ) as $name ) {
				app05_check( ! is_file( $module . '/assets/js/' . $name . '.js' ), 'Sin assets/js/' . $name . '.js.' );
			}
			foreach ( array( 'assistant', 'autonomy', 'channels', 'extensions', 'followups', 'home', 'knowledge', 'list', 'playbook', 'playground', 'privacy', 'providers', 'responsive', 'team', 'thread' ) as $name ) {
				app05_check( ! is_file( $module . '/assets/css/' . $name . '.css' ) && ! is_file( $module . '/assets/css/' . $name . '.css.map' ), 'Sin assets/css/' . $name . '.css.' );
				app05_check( ! is_file( $theme . '/sass/plugins/bsc-chat/assets/css/' . $name . '.scss' ), 'Sin su fuente Sass: ' . $name . '.scss.' );
			}
			$assets = (string) file_get_contents( $module . '/src/Admin/Assets.php' ) . (string) file_get_contents( $module . '/src/Admin/Menu.php' );
			foreach ( array( 'followups.js', 'followups.css', 'inbox.css', 'assistant.js', 'views/followups.php', 'views/inbox.php', 'views/assistant.php', 'followups_hook', 'assistant_hook' ) as $needle ) {
				app05_check( ! str_contains( $assets, $needle ), 'Menu y Assets ya no mencionan «' . $needle . '».' );
			}
		},
		'la navegación ofrece Seguimiento y Acciones internas dentro de la aplicación' => static function (): void {
			app05_boot( Capabilities::ALL );
			$config = App::config();
			$tabs   = array_merge( ...array_column( $config['sections'], 'tabs' ) );
			$routes = array_column( $tabs, 'route', 'slug' );
			foreach ( app05_retired() as $page => $data ) {
				app05_check( ( $routes[ $page ] ?? '' ) === $data[0], 'La navegación trae ' . $page . ' en ' . $data[0] . '.' );
			}
			app05_check( 15 === count( $routes ) && 15 === count( $config['known'] ), 'Quince pestañas y quince rutas conocidas (con Campañas y Reportes).' );
			$automations = array_values( array_filter( $config['sections'], static fn( array $s ): bool => 'automatizaciones' === $s['key'] ) )[0] ?? array();
			app05_check( array( 'Seguimiento', 'Acciones internas' ) === array_column( $automations['tabs'] ?? array(), 'label' ), 'Automatizaciones: Seguimiento y Acciones internas.' );
			app05_boot( array( 'bsc_chat_followup' ) );
			$tabs = array_column( array_merge( ...array_column( App::config()['sections'], 'tabs' ) ), 'route' );
			app05_check( array( '/campanas', '/automatizaciones/seguimiento' ) === $tabs, 'Con solo seguimiento ve Campañas y Seguimiento.' );
			app05_check( false === App::config()['canConfigure'], 'Sin configurar no se ofrecen las reglas de envío.' );
			app05_boot( array( 'bsc_chat_followup', 'bsc_chat_configure' ) );
			app05_check( true === App::config()['canConfigure'], 'Con configurar se ofrecen las reglas de envío.' );
		},
		'las pantallas retiradas no se pueden volver a declarar por descriptor' => static function (): void {
			$root = sys_get_temp_dir() . '/app05-' . bin2hex( random_bytes( 4 ) );
			mkdir( $root . '/screens', 0777, true );
			mkdir( $root . '/views', 0777, true );
			file_put_contents( $root . '/views/x.php', "<?php\n" );
			$body = "<?php\nreturn array( 'title' => 'X', 'section' => 'informes', 'capability' => 'bsc_chat_read', 'view' => 'views/x.php', 'assets' => array() );\n";
			foreach ( array( 'home', 'inbox', 'followups', 'extensions', 'team' ) as $name ) {
				file_put_contents( $root . '/screens/' . $name . '.php', $body );
			}
			file_put_contents( $root . '/screens/informe.php', $body );
			$found = Screens::discover( $root );
			array_map( 'unlink', glob( $root . '/screens/*.php' ) ?: array() );
			unlink( $root . '/views/x.php' );
			rmdir( $root . '/screens' );
			rmdir( $root . '/views' );
			rmdir( $root );
			app05_check( array( 'bsc-chat-informe' ) === array_keys( $found['accepted'] ), 'Solo se acepta el nombre libre: ' . implode( ',', array_keys( $found['accepted'] ) ) );
			app05_check( 5 === count( $found['rejected'] ), 'Los cinco nombres retirados se rechazan.' );
		},
		'lo compilado coincide con las fuentes y trae Seguimiento y Acciones internas' => static function (): void {
			$theme = dirname( __DIR__, 4 );
			$js    = (string) file_get_contents( $theme . '/plugins/bsc-chat/assets/app/app.js' );
			foreach ( array( '/automatizaciones/seguimiento', '/automatizaciones/acciones', 'Reglas de envío', 'Cancelar seguimiento', 'Confirmar y aplicar', 'Últimas acciones', 'Atención manual' ) as $needle ) {
				app05_check( str_contains( $js, $needle ), 'El paquete incluye «' . $needle . '».' );
			}
			$node = trim( (string) shell_exec( 'node --version 2>&1' ) );
			if ( 1 !== preg_match( '/^v\d+\./', $node ) ) {
				fwrite( STDERR, "APP05: node no está disponible; se omite la recompilación en memoria.\n" );
				return;
			}
			$output = array();
			$status = 0;
			exec( 'node ' . escapeshellarg( $theme . '/tools/check-app-build-sync.js' ) . ' 2>&1', $output, $status );
			app05_check( 0 === $status, 'La recompilación en memoria coincide con lo versionado: ' . implode( ' | ', $output ) );
		},
	);
}

try {
	$scenarios = app05_scenarios();
	foreach ( array( $scenarios, array_reverse( $scenarios, true ), $scenarios ) as $pass => $set ) {
		foreach ( $set as $name => $scenario ) {
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $name . ' (pasada ' . ( $pass + 1 ) . '): ' . $error->getMessage(), 0, $error );
			}
		}
	}
	echo "APP05 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
