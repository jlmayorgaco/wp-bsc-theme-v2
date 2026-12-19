<?php
/**
 * Sección única «Chat BSC» en BSC Admin (ADM21).
 *
 * Emula lo que importa del menú de WordPress (`$submenu`, páginas ocultas con padre vacío, comprobación de acceso por
 * capacidad y filtros de resaltado) y arranca el módulo real con sus descriptores reales. Comprueba que el lateral muestra
 * una sola entrada, que todas las pantallas siguen registradas con su slug, su capacidad y su función de salida, que cada
 * persona ve solo lo suyo, que el lateral resalta Chat BSC en cualquier pantalla y que con el módulo apagado no existe nada.
 * Cada escenario parte de cero y la suite corre en orden directo, inverso y otra vez directo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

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
foreach ( array( 'Ports/TeamAccess', 'Admin/Capabilities', 'Admin/TeamPolicy', 'Application/Data/CommandInput', 'Application/OperationRejected', 'Http/Errors', 'Http/RequestGuard', 'Http/PublicGuard', 'Http/RouteHandler', 'Http/Routes', 'Http/WebChatController', 'Http/WebCartController', 'Admin/Screens', 'Admin/Menu', 'Admin/Assets', 'Infrastructure/Db/Schema', 'Module' ) as $file ) {
	require_once $module . '/src/' . $file . '.php';
}

$GLOBALS['adm21'] = array(
	'caps'     => array(),
	'submenu'  => array(),
	'pages'    => array(),
	'filters'  => array(),
	'styles'   => array(),
	'scripts'  => array(),
	'screen'   => null,
	'calls'    => 0,
);

// Dobles mínimos de WordPress. El módulo solo se enciende si WooCommerce existe.
class WooCommerce {}
function current_user_can( string $capability ): bool {
	return in_array( $capability, $GLOBALS['adm21']['caps'], true );
}
/** Como WordPress: sin permiso no registra nada; con padre vacío la página queda oculta; devuelve el nombre de la página. */
function add_submenu_page( string $parent, string $title, string $label, string $capability, string $slug, callable $callback ): string|false {
	++$GLOBALS['adm21']['calls'];
	if ( ! current_user_can( $capability ) ) {
		return false;
	}
	$GLOBALS['adm21']['submenu'][ $parent ][] = array( $label, $capability, $slug, $title );
	$hook                                      = ( '' === $parent ? 'admin_page_' : 'bsc-dashboard_page_' ) . $slug;
	$GLOBALS['adm21']['pages'][ $slug ]        = array( $hook, $capability, $callback, $title, $label );
	return $hook;
}
function get_plugin_page_hook( string $slug, string $parent ): string {
	return $GLOBALS['adm21']['pages'][ $slug ][0] ?? '';
}
/** Igual que user_can_access_admin_page(): la página debe estar registrada y la capacidad se exige desde `$submenu`. */
function adm21_can_access( string $slug ): bool {
	foreach ( $GLOBALS['adm21']['submenu'] as $entries ) {
		foreach ( $entries as $entry ) {
			if ( $entry[2] === $slug ) {
				return current_user_can( $entry[1] );
			}
		}
	}
	return false;
}
function add_filter( string $name, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['adm21']['filters'][ $name ][] = $callback;
	return true;
}
function adm21_filter( string $name, mixed $value ): mixed {
	foreach ( $GLOBALS['adm21']['filters'][ $name ] ?? array() as $callback ) {
		$value = $callback( $value );
	}
	return $value;
}
function get_current_screen(): ?object {
	return $GLOBALS['adm21']['screen'];
}
function get_stylesheet_directory_uri(): string {
	return 'https://example.test/theme';
}
function wp_enqueue_style( string $handle, string $src, array $deps = array(), string $version = '' ): void {
	$GLOBALS['adm21']['styles'][ $handle ] = array( $src, $deps );
}
function wp_enqueue_script( string $handle, string $src, array $deps = array(), string $version = '', bool $footer = false ): void {
	$GLOBALS['adm21']['scripts'][ $handle ] = array( $src, $deps );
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

function adm21_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'ADM21: ' . $message );
	}
}

/**
 * Parte de cero: módulo en simulación o apagado, permisos dados y menú vacío.
 *
 * @param string[] $caps Permisos de la persona.
 */
function adm21_boot( array $caps, bool $on = true ): void {
	$GLOBALS['adm21']['caps']    = $caps;
	$GLOBALS['adm21']['submenu'] = array();
	$GLOBALS['adm21']['pages']   = array();
	$GLOBALS['adm21']['filters'] = array();
	$GLOBALS['adm21']['styles']  = array();
	$GLOBALS['adm21']['scripts'] = array();
	$GLOBALS['adm21']['screen']  = null;
	$GLOBALS['adm21']['calls']   = 0;
	unset( $GLOBALS['plugin_page'] );
	putenv( 'BSC_CHAT_ENABLED=' . ( $on ? '1' : '0' ) );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	Module::boot();
	Screens::load();
	Menu::add_menu();
}

/** Slugs de todas las pantallas del módulo, propias y declaradas. */
function adm21_all_slugs(): array {
	return array_merge( array( Menu::SLUG, Menu::ASSISTANT, Menu::FOLLOWUPS ), array_keys( Screens::accepted() ) );
}

/** Capacidad que exige cada pantalla. */
function adm21_cap( string $slug ): string {
	return array(
		Menu::SLUG      => Menu::READ,
		Menu::ASSISTANT => Menu::CONFIGURE,
		Menu::FOLLOWUPS => Menu::FOLLOWUP,
	)[ $slug ] ?? Screens::accepted()[ $slug ]['capability'];
}

function adm21_scenarios(): array {
	return array(
		'una sola entrada visible para la administradora' => static function (): void {
			adm21_boot( Capabilities::ALL );
			$visible = $GLOBALS['adm21']['submenu'][ Capabilities::MENU_PARENT ] ?? array();
			adm21_check( 1 === count( $visible ), 'Debe haber una sola entrada bajo BSC y hay ' . count( $visible ) . '.' );
			adm21_check( 'Chat BSC' === $visible[0][0] && 'bsc-chat-home' === $visible[0][2], 'La entrada se llama «Chat BSC» y abre Inicio.' );
			adm21_check( 'bsc-chat-home' === Menu::entry(), 'Menu::entry() informa la pantalla de la entrada.' );
			adm21_check( count( adm21_all_slugs() ) - 1 === count( $GLOBALS['adm21']['submenu'][''] ), 'Las demás pantallas quedan ocultas, con padre vacío.' );
		},
		'todas las pantallas siguen registradas con su slug, permiso y salida' => static function (): void {
			adm21_boot( Capabilities::ALL );
			adm21_check( 13 === count( adm21_all_slugs() ), 'El módulo declara trece pantallas (tres propias y diez descriptores).' );
			foreach ( adm21_all_slugs() as $slug ) {
				adm21_check( isset( $GLOBALS['adm21']['pages'][ $slug ] ), $slug . ' sigue registrada.' );
				adm21_check( adm21_cap( $slug ) === $GLOBALS['adm21']['pages'][ $slug ][1], $slug . ' conserva su capacidad.' );
				adm21_check( is_callable( $GLOBALS['adm21']['pages'][ $slug ][2] ), $slug . ' conserva su función de salida.' );
				adm21_check( '' !== get_plugin_page_hook( $slug, Capabilities::MENU_PARENT ), $slug . ' se resuelve con get_plugin_page_hook().' );
				adm21_check( adm21_can_access( $slug ), $slug . ' abre por admin.php?page= con su permiso.' );
			}
			adm21_check( 'bsc-chat-inbox' === Menu::SLUG && 'bsc-chat-assistant' === Menu::ASSISTANT && 'bsc-chat-followups' === Menu::FOLLOWUPS, 'Los slugs históricos no cambian.' );
			// Una pantalla oculta se encola igual: el hook que devolvió WordPress resuelve su descriptor.
			$GLOBALS['adm21']['screen'] = (object) array( 'id' => $GLOBALS['adm21']['pages']['bsc-chat-knowledge'][0] );
			Assets::enqueue();
			adm21_check( count( array_filter( array_keys( $GLOBALS['adm21']['styles'] ), static fn( string $h ): bool => str_starts_with( $h, 'bsc-chat-knowledge-' ) ) ) === 2, 'Los estilos de una pantalla oculta se encolan igual.' );
			adm21_check( '' !== trim( Assets::body_class( '' ) ), 'La clase de aislamiento sigue en las pantallas ocultas.' );
		},
		'la asesora con solo lectura ve únicamente lo suyo' => static function (): void {
			adm21_boot( array( 'bsc_chat_read' ) );
			$visible = $GLOBALS['adm21']['submenu'][ Capabilities::MENU_PARENT ] ?? array();
			adm21_check( 1 === count( $visible ) && 'bsc-chat-home' === $visible[0][2], 'Una entrada que abre Inicio.' );
			$expected = array_values( array_filter( adm21_all_slugs(), static fn( string $slug ): bool => Menu::READ === adm21_cap( $slug ) ) );
			sort( $expected );
			$registered = array_keys( $GLOBALS['adm21']['pages'] );
			sort( $registered );
			adm21_check( $expected === $registered, 'Solo se registran las pantallas con su permiso: ' . implode( ',', $registered ) );
			foreach ( array( Menu::ASSISTANT, Menu::FOLLOWUPS, 'bsc-chat-knowledge', 'bsc-chat-providers', 'bsc-chat-channels', 'bsc-chat-privacy', 'bsc-chat-team' ) as $slug ) {
				adm21_check( ! adm21_can_access( $slug ), $slug . ' no abre sin su permiso.' );
			}
			adm21_check( array( 'inicio', 'conversaciones', 'automatizaciones' ) === array_keys( Screens::navigation() ), 'Su navegación solo tiene sus secciones.' );
			ob_start();
			Menu::screen( 'bsc-chat-knowledge' );
			adm21_check( '' === ob_get_clean(), 'Aun con la URL directa, la salida sin permiso es vacía.' );
		},
		'sin Inicio la entrada abre la primera pantalla permitida' => static function (): void {
			adm21_boot( array( 'bsc_chat_configure' ) );
			$visible = $GLOBALS['adm21']['submenu'][ Capabilities::MENU_PARENT ] ?? array();
			adm21_check( 1 === count( $visible ) && Menu::ASSISTANT === $visible[0][2] && 'Chat BSC' === $visible[0][0], 'Con solo configurar, la entrada abre Personalidad.' );
			adm21_check( Menu::ASSISTANT === Menu::entry(), 'Menu::entry() coincide.' );
			adm21_boot( array( 'bsc_chat_followup' ) );
			adm21_check( Menu::FOLLOWUPS === ( $GLOBALS['adm21']['submenu'][ Capabilities::MENU_PARENT ][0][2] ?? '' ), 'Con solo seguimiento, abre Seguimiento.' );
		},
		'sin ninguna pantalla permitida no aparece nada' => static function (): void {
			adm21_boot( array( 'bsc_chat_notes' ) );
			adm21_check( array() === $GLOBALS['adm21']['submenu'] && array() === $GLOBALS['adm21']['pages'], 'Sin permisos del módulo no hay entrada ni páginas.' );
			adm21_check( '' === Menu::entry() && array() === $GLOBALS['adm21']['filters'], 'Ni entrada ni filtros de resaltado.' );
			$GLOBALS['plugin_page'] = 'bsc-chat-inbox';
			adm21_check( 'woocommerce' === Menu::parent_file( 'woocommerce' ) && 'x' === Menu::submenu_file( 'x' ), 'Sin entrada el resaltado no toca nada.' );
		},
		'el lateral resalta Chat BSC en cualquier pantalla del módulo' => static function (): void {
			adm21_boot( Capabilities::ALL );
			adm21_check( isset( $GLOBALS['adm21']['filters']['parent_file'], $GLOBALS['adm21']['filters']['submenu_file'] ), 'Se filtran parent_file y submenu_file.' );
			foreach ( adm21_all_slugs() as $slug ) {
				$GLOBALS['plugin_page'] = $slug;
				adm21_check( Capabilities::MENU_PARENT === adm21_filter( 'parent_file', '' ), $slug . ': parent_file resalta BSC.' );
				adm21_check( 'bsc-chat-home' === adm21_filter( 'submenu_file', $slug ), $slug . ': submenu_file resalta Chat BSC.' );
			}
			$GLOBALS['plugin_page'] = 'bsc-orders';
			adm21_check( 'bsc-orders' === adm21_filter( 'parent_file', 'bsc-orders' ) && 'bsc-orders' === adm21_filter( 'submenu_file', 'bsc-orders' ), 'Una pantalla ajena conserva su resaltado.' );
			unset( $GLOBALS['plugin_page'] );
			adm21_check( 'edit.php' === adm21_filter( 'parent_file', 'edit.php' ), 'Fuera de admin.php?page= no se toca.' );
		},
		'con el módulo apagado no aparece ninguna entrada' => static function (): void {
			adm21_boot( Capabilities::ALL, false );
			adm21_check( 'off' === Module::mode(), 'El módulo está apagado.' );
			adm21_check( 0 === $GLOBALS['adm21']['calls'] && array() === $GLOBALS['adm21']['submenu'] && array() === $GLOBALS['adm21']['pages'], 'No se llamó a add_submenu_page.' );
			adm21_check( '' === Menu::entry() && array() === $GLOBALS['adm21']['filters'], 'Sin entrada ni filtros.' );
			$GLOBALS['adm21']['screen'] = (object) array( 'id' => 'admin_page_bsc-chat-home' );
			Assets::enqueue();
			adm21_check( array() === $GLOBALS['adm21']['styles'] && array() === $GLOBALS['adm21']['scripts'], 'Apagado no se encola ningún recurso.' );
			adm21_boot( Capabilities::ALL );
			adm21_check( 'simulation' === Module::mode() && 1 === count( $GLOBALS['adm21']['submenu'][ Capabilities::MENU_PARENT ] ), 'Encendido de nuevo, vuelve la entrada.' );
		},
		'nombres cortos, sin duplicados y en orden lógico' => static function (): void {
			adm21_boot( Capabilities::ALL );
			$labels = static function ( string $section ): array {
				return array_values( array_map( static fn( array $s ): string => $s['label'], Screens::by_section( $section ) ) );
			};
			adm21_check( array( 'Personalidad', 'Conocimiento', 'Guías de venta', 'Autonomía', 'Campo de pruebas' ) === $labels( 'asistente' ), 'Asistente: ' . implode( ' · ', $labels( 'asistente' ) ) );
			adm21_check( array( 'Canales', 'Proveedores', 'Auditoría y privacidad' ) === $labels( 'ajustes' ), 'Ajustes: ' . implode( ' · ', $labels( 'ajustes' ) ) );
			adm21_check( array( 'Seguimiento', 'Acciones internas' ) === $labels( 'automatizaciones' ), 'Automatizaciones: ' . implode( ' · ', $labels( 'automatizaciones' ) ) );
			adm21_check( array( 'Horarios y asignación' ) === $labels( 'equipo' ), 'Equipo.' );
			adm21_check( array( 'Inicio' ) === $labels( 'inicio' ) && array( 'Conversaciones' ) === $labels( 'conversaciones' ), 'Inicio y Conversaciones.' );
			foreach ( Screens::navigation() as $section => $screens ) {
				$names = array_map( static fn( array $s ): string => mb_strtolower( $s['label'], 'UTF-8' ), $screens );
				adm21_check( count( $names ) === count( array_unique( $names ) ), 'Sin etiquetas repetidas en ' . $section . '.' );
				foreach ( $screens as $screen ) {
					adm21_check( mb_strlen( $screen['label'], 'UTF-8' ) <= 24 && ! str_contains( $screen['label'], 'BSC' ), 'Etiqueta corta y sin marca: ' . $screen['label'] );
				}
			}
		},
	);
}

try {
	$scenarios = adm21_scenarios();
	foreach ( array( $scenarios, array_reverse( $scenarios, true ), $scenarios ) as $pass => $set ) {
		foreach ( $set as $name => $scenario ) {
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $name . ' (pasada ' . ( $pass + 1 ) . '): ' . $error->getMessage(), 0, $error );
			}
		}
	}
	echo "ADM21 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
