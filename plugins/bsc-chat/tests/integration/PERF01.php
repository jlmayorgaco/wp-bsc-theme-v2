<?php
/**
 * Dependencias de WordPress por pantalla (PERF01).
 *
 * Arranca el módulo real con un registro de scripts que resuelve dependencias como WordPress y comprueba: la aplicación
 * solo trae su paquete y las dependencias que declara `app.asset.php`; la paleta de comandos y sus arrastres se retiran
 * solo en la pantalla de la aplicación y solo si ningún script conservado los necesita; en cualquier otra pantalla no
 * hay recursos del chat ni se toca nada; y `app.asset.php` coincide con lo que el paquete compilado usa de verdad.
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

$GLOBALS['perf01'] = array(
	'caps'    => array(),
	'pages'   => array(),
	'filters' => array(),
	'screen'  => null,
	'styles'  => array(),
	'scripts' => null,
);

class WooCommerce {}
/** Registro mínimo con la forma de WP_Scripts: `registered[handle]->deps` y `queue`. */
class WP_Scripts {
	/** @var array<string,object> */
	public array $registered = array();
	/** @var list<string> */
	public array $queue = array();
}
function current_user_can( string $capability ): bool {
	return in_array( $capability, $GLOBALS['perf01']['caps'], true );
}
function add_submenu_page( string $parent, string $title, string $label, string $capability, string $slug, callable $callback ): string|false {
	if ( ! current_user_can( $capability ) ) {
		return false;
	}
	$hook                               = ( '' === $parent ? 'admin_page_' : 'bsc-dashboard_page_' ) . $slug;
	$GLOBALS['perf01']['pages'][ $slug ] = $hook;
	return $hook;
}
function get_plugin_page_hook( string $slug, string $parent ): string {
	return $GLOBALS['perf01']['pages'][ $slug ] ?? '';
}
function add_filter( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['perf01']['filters'][ $name ][] = $callback;
	return true;
}
function add_action( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['perf01']['actions'][ $name ][ $priority ][] = $callback;
	return true;
}
function get_current_screen(): ?object {
	return $GLOBALS['perf01']['screen'];
}
function get_stylesheet_directory_uri(): string {
	return 'https://example.test/theme';
}
function wp_scripts(): WP_Scripts {
	return $GLOBALS['perf01']['scripts'];
}
function wp_enqueue_style( string $handle, string $src, array $deps = array(), string $version = '' ): void {
	$GLOBALS['perf01']['styles'][ $handle ] = $src;
}
function wp_register_script( string $handle, array $deps = array() ): void {
	$GLOBALS['perf01']['scripts']->registered[ $handle ] = (object) array( 'deps' => $deps );
}
function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), string $version = '', bool $footer = false ): void {
	$scripts = $GLOBALS['perf01']['scripts'];
	if ( ! isset( $scripts->registered[ $handle ] ) ) {
		wp_register_script( $handle, $deps );
	}
	if ( ! in_array( $handle, $scripts->queue, true ) ) {
		$scripts->queue[] = $handle;
	}
}
function wp_dequeue_script( string $handle ): void {
	$scripts        = $GLOBALS['perf01']['scripts'];
	$scripts->queue = array_values( array_diff( $scripts->queue, array( $handle ) ) );
}
function wp_deregister_script( string $handle ): void {
	unset( $GLOBALS['perf01']['scripts']->registered[ $handle ] );
}
function rest_url( string $path ): string {
	return 'https://example.test/wp-json/' . $path;
}
function wp_create_nonce( string $action ): string {
	return 'nonce';
}
function admin_url( string $path = '' ): string {
	return 'https://example.test/wp-admin/' . $path;
}

function perf01_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'PERF01: ' . $message );
	}
}

/** Todo lo que WordPress cargaría: la cola y sus dependencias, directas e indirectas. */
function perf01_loaded(): array {
	$scripts = $GLOBALS['perf01']['scripts'];
	$loaded  = array();
	$todo    = $scripts->queue;
	while ( array() !== $todo ) {
		$handle = array_pop( $todo );
		if ( in_array( $handle, $loaded, true ) ) {
			continue;
		}
		perf01_check( isset( $scripts->registered[ $handle ] ), 'Dependencia sin registrar: ' . $handle . ' (WordPress la dejaría fuera en silencio).' );
		$loaded[] = $handle;
		foreach ( $scripts->registered[ $handle ]->deps ?? array() as $dependency ) {
			$todo[] = $dependency;
		}
	}
	sort( $loaded );
	return $loaded;
}

/** Registro con lo que WordPress y WooCommerce colocan en cualquier pantalla de wp-admin. */
function perf01_core(): void {
	$scripts = new WP_Scripts();
	$GLOBALS['perf01']['scripts'] = $scripts;
	foreach ( array(
		'react'                              => array(),
		'react-dom'                          => array( 'react' ),
		'wp-escape-html'                     => array(),
		'wp-element'                         => array( 'react', 'react-dom', 'wp-escape-html' ),
		'wp-i18n'                            => array(),
		'wp-url'                             => array(),
		'wp-private-apis'                    => array(),
		'wp-api-fetch'                       => array( 'wp-i18n', 'wp-private-apis', 'wp-url' ),
		'wp-data'                            => array( 'wp-element' ),
		'wp-core-data'                       => array( 'wp-data', 'wp-api-fetch' ),
		'wp-components'                      => array( 'wp-element', 'wp-core-data' ),
		'wp-commands'                        => array( 'wp-components', 'wp-data' ),
		'wp-core-commands'                   => array( 'wp-commands' ),
		'wp-abilities'                       => array( 'wp-data' ),
		'wc-entities'                        => array( 'wp-core-data' ),
		'wc-admin-command-palette'           => array( 'wp-commands' ),
		'wc-admin-command-palette-analytics' => array( 'wp-commands' ),
		'admin-bar'                          => array(),
		'hoverintent-js'                     => array(),
		'common'                             => array( 'jquery' ),
		'jquery'                             => array(),
	) as $handle => $deps ) {
		wp_register_script( $handle, $deps );
	}
	foreach ( array( 'common', 'admin-bar', 'hoverintent-js', 'wp-core-commands', 'wp-abilities', 'wc-admin-command-palette', 'wc-admin-command-palette-analytics', 'wc-entities' ) as $handle ) {
		wp_enqueue_script( $handle );
	}
}

/**
 * Parte de cero y simula la carga de una pantalla: encola lo de WordPress, ejecuta `admin_enqueue_scripts` en el orden
 * de prioridades y devuelve lo que se cargaría.
 *
 * @param string[] $caps   Permisos de la persona.
 * @param string   $screen `app` o el identificador de otra pantalla de WordPress.
 */
function perf01_load( array $caps, string $screen = 'app', bool $on = true ): array {
	$GLOBALS['perf01']['caps']    = $caps;
	$GLOBALS['perf01']['pages']   = array();
	$GLOBALS['perf01']['filters'] = array();
	$GLOBALS['perf01']['actions'] = array();
	$GLOBALS['perf01']['styles']  = array();
	$GLOBALS['perf01']['screen']  = null;
	unset( $GLOBALS['plugin_page'] );
	putenv( 'BSC_CHAT_ENABLED=' . ( $on ? '1' : '0' ) );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	Module::boot();
	Screens::load();
	Menu::add_menu();
	perf01_core();
	$id                          = 'app' === $screen ? App::hook() : $screen;
	$GLOBALS['perf01']['screen'] = (object) array( 'id' => $id );
	Assets::register();
	// Como do_action: por prioridad, y un gancho añadido durante la ejecución con prioridad mayor también corre.
	$done = array();
	do {
		$ran     = false;
		$actions = $GLOBALS['perf01']['actions']['admin_enqueue_scripts'] ?? array();
		ksort( $actions );
		foreach ( $actions as $priority => $callbacks ) {
			foreach ( $callbacks as $index => $callback ) {
				if ( ! isset( $done[ $priority . ':' . $index ] ) ) {
					$done[ $priority . ':' . $index ] = true;
					$callback();
					$ran = true;
					continue 3;
				}
			}
		}
	} while ( $ran );
	return perf01_loaded();
}

function perf01_scenarios(): array {
	$trimmed = array( 'wp-commands', 'wp-core-commands', 'wp-abilities', 'wc-admin-command-palette', 'wc-admin-command-palette-analytics', 'wc-entities' );
	return array(
		'la aplicación carga su paquete, la barra de WordPress y nada de la paleta' => static function () use ( $trimmed ): void {
			$loaded = perf01_load( Capabilities::ALL );
			perf01_check( in_array( 'bsc-chat-spa', $loaded, true ), 'Falta el paquete de la aplicación.' );
			foreach ( array( 'admin-bar', 'hoverintent-js', 'common', 'jquery' ) as $handle ) {
				perf01_check( in_array( $handle, $loaded, true ), 'Se perdió una dependencia de la barra de WordPress: ' . $handle );
			}
			foreach ( $trimmed as $handle ) {
				perf01_check( ! in_array( $handle, $loaded, true ), 'Sigue cargándose ' . $handle );
			}
			foreach ( array( 'wp-commands', 'wp-components', 'wp-core-data', 'wp-data' ) as $handle ) {
				perf01_check( ! in_array( $handle, $loaded, true ), 'Sigue cargándose lo que arrastraba la paleta: ' . $handle );
			}
			perf01_check( isset( $GLOBALS['perf01']['styles']['bsc-chat-spa'], $GLOBALS['perf01']['styles']['bsc-chat-tokens'] ), 'Faltan las hojas de la aplicación.' );
		},
		'la aplicación recibe todas las dependencias que declara app.asset.php' => static function (): void {
			$loaded = perf01_load( Capabilities::ALL );
			foreach ( App::asset()['dependencies'] as $handle ) {
				perf01_check( in_array( $handle, $loaded, true ), 'Falta la dependencia declarada ' . $handle );
			}
			foreach ( array( 'react', 'react-dom', 'wp-escape-html', 'wp-i18n', 'wp-url', 'wp-private-apis' ) as $handle ) {
				perf01_check( in_array( $handle, $loaded, true ), 'Falta la dependencia indirecta ' . $handle );
			}
		},
		'no se retira nada que un script conservado necesite' => static function (): void {
			// Un plugin ajeno encola un script que depende de la paleta antes del recorte (prioridad 10): se conserva con su dependencia.
			perf01_load( Capabilities::ALL );
			$GLOBALS['perf01']['caps']    = Capabilities::ALL;
			$GLOBALS['perf01']['actions'] = array();
			perf01_core();
			$GLOBALS['perf01']['screen'] = (object) array( 'id' => App::hook() );
			wp_register_script( 'ajeno-usa-comandos', array( 'wp-commands' ) );
			wp_enqueue_script( 'ajeno-usa-comandos' );
			Assets::trim_app();
			$loaded = perf01_loaded();
			perf01_check( in_array( 'wp-commands', $loaded, true ) && isset( $GLOBALS['perf01']['scripts']->registered['wp-commands'] ), 'Se retiró wp-commands pese a que un script conservado lo necesita.' );
			perf01_check( ! in_array( 'wp-core-commands', $loaded, true ), 'wp-core-commands debía retirarse.' );
		},
		'otra pantalla de wp-admin no recibe recursos del chat ni pierde nada' => static function (): void {
			perf01_load( Capabilities::ALL, 'dashboard' );
			$loaded = perf01_loaded();
			perf01_check( ! in_array( 'bsc-chat-spa', $loaded, true ) && array() === $GLOBALS['perf01']['styles'], 'Recursos del chat fuera de su pantalla.' );
			foreach ( array( 'wp-core-commands', 'wp-commands', 'wc-entities', 'wp-abilities', 'wc-admin-command-palette', 'admin-bar' ) as $handle ) {
				perf01_check( in_array( $handle, $loaded, true ), 'Se retiró de otra pantalla: ' . $handle );
			}
		},
		'sin permiso o con el módulo apagado no se carga ni se recorta nada' => static function (): void {
			$loaded = perf01_load( array() );
			perf01_check( ! in_array( 'bsc-chat-spa', $loaded, true ) && in_array( 'wp-core-commands', $loaded, true ), 'Sin permiso no debe cargarse ni recortarse.' );
			$loaded = perf01_load( Capabilities::ALL, 'dashboard', false );
			perf01_check( ! in_array( 'bsc-chat-spa', $loaded, true ) && in_array( 'wp-core-commands', $loaded, true ), 'Con el módulo apagado no existe nada.' );
			perf01_check( array() === ( $GLOBALS['perf01']['actions']['admin_enqueue_scripts'] ?? array() ), 'Con el módulo apagado no se registra ningún gancho.' );
		},
		'desregistrar una dependencia declarada hace fallar la comprobación' => static function (): void {
			perf01_load( Capabilities::ALL );
			wp_deregister_script( 'wp-url' );
			$failed = false;
			try {
				perf01_loaded();
			} catch ( RuntimeException $error ) {
				$failed = str_contains( $error->getMessage(), 'wp-url' );
			}
			perf01_check( $failed, 'Una dependencia declarada sin registrar pasó inadvertida.' );
		},
		'recortar dos veces o tras interrumpirse da el mismo resultado' => static function (): void {
			$first = perf01_load( Capabilities::ALL );
			Assets::trim_app();
			Assets::trim_app();
			perf01_check( $first === perf01_loaded(), 'El recorte no es idempotente.' );
			$count = count( $GLOBALS['perf01']['scripts']->queue );
			Assets::trim_app();
			perf01_check( $count === count( $GLOBALS['perf01']['scripts']->queue ), 'El recorte duplicó o perdió scripts en cola.' );
		},
		'app.asset.php declara exactamente lo que el paquete usa y ninguna dependencia de más' => static function (): void {
			$root  = dirname( __DIR__, 2 );
			$asset = include $root . '/assets/app/app.asset.php';
			$bundle = (string) file_get_contents( $root . '/assets/app/app.js' );
			$used   = array();
			$map    = array(
				'element'      => 'element',
				'apiFetch'     => 'api-fetch',
				'i18n'         => 'i18n',
				'domReady'     => 'dom-ready',
				'a11y'         => 'a11y',
				'url'          => 'url',
				'hooks'        => 'hooks',
				'htmlEntities' => 'html-entities',
				'escapeHtml'   => 'escape-html',
			);
			preg_match_all( '/window\.wp\.([A-Za-z]+)/', $bundle, $found );
			foreach ( array_unique( $found[1] ) as $global ) {
				perf01_check( isset( $map[ $global ] ), 'El paquete usa window.wp.' . $global . ' sin paquete conocido.' );
				$used[] = 'wp-' . $map[ $global ];
			}
			sort( $used );
			$declared = $asset['dependencies'];
			sort( $declared );
			perf01_check( $used === $declared, 'Declarado [' . implode( ',', $declared ) . '] y usado [' . implode( ',', $used ) . '] no coinciden.' );
			// Transformación clásica (createElement): el paquete no usa el runtime JSX, así que no debe declararlo.
			perf01_check( ! str_contains( $bundle, 'jsx-runtime' ) && ! str_contains( $bundle, 'ReactJSXRuntime' ), 'El paquete usa el runtime JSX y no lo declara.' );
			perf01_check( ! in_array( 'react-jsx-runtime', $declared, true ), 'Declara react-jsx-runtime sin usarlo.' );
			// Si hay un WordPress junto al tema, ninguna dependencia declarada ni sus paquetes pide el runtime JSX.
			$core = dirname( $root, 5 ) . '/wp-includes/assets/script-loader-packages.php';
			if ( is_file( $core ) ) {
				$packages = include $core;
				foreach ( $declared as $handle ) {
					$entry = $packages[ substr( $handle, 3 ) . '.js' ] ?? null;
					perf01_check( is_array( $entry ), 'WordPress no conoce ' . $handle );
					perf01_check( ! in_array( 'react-jsx-runtime', $entry['dependencies'], true ), $handle . ' arrastra react-jsx-runtime en esta versión de WordPress.' );
				}
			}
			perf01_check( is_string( $asset['version'] ) && 1 === preg_match( '/^[0-9a-f]{20}$/', $asset['version'] ), 'Versión por hash ausente.' );
		},
	);
}

try {
	$scenarios = perf01_scenarios();
	foreach ( array( $scenarios, array_reverse( $scenarios, true ), $scenarios ) as $pass => $set ) {
		foreach ( $set as $name => $scenario ) {
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $name . ' (pasada ' . ( $pass + 1 ) . '): ' . $error->getMessage(), 0, $error );
			}
		}
	}
	echo "PERF01 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
