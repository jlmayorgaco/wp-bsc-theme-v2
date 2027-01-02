<?php
/**
 * Dobles de WordPress y arranque real de `Module` para la segunda pasada de QA11.
 *
 * Solo lo carga el proceso hijo de QA11 (`BSC_QA11_MODULE=1`): el proceso principal sigue sin ninguna de estas funciones.
 * `Module` decide el modo, construye el controlador y registra las rutas; aquí no se arma ningún objeto del plugin.
 * Cualquier intento de red o de correo lanza una excepción.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Http\SimulationController;
use BSC\Chat\Module;
use BSC\Chat\Ports\Clock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$GLOBALS['qa11_hooks']   = array();
$GLOBALS['qa11_options'] = array();

function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['qa11_hooks'][ $hook ][] = array( $callback, $args );
	return true;
}
function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	return add_action( $hook, $callback, $priority, $args );
}
function qa11_do( string $hook ): void {
	foreach ( $GLOBALS['qa11_hooks'][ $hook ] ?? array() as $entry ) {
		call_user_func( $entry[0] );
	}
}
function wp_get_session_token(): string {
	return 'token';
}
final class WP_Session_Tokens {
	public static function get_instance( int $user ): self {
		return new self();
	}
	public function verify( string $token ): bool {
		return 'token' === $token;
	}
}
function user_can( int $user, string $capability ): bool {
	return in_array( $capability, $GLOBALS['qa11_caps'][ $user ] ?? array(), true );
}
function current_user_can( string $capability ): bool {
	return user_can( (int) $GLOBALS['qa11_user'], $capability );
}
function get_users( array $args ): array {
	return array();
}
function add_submenu_page( string $parent, string $title, string $label, string $capability, string $slug, callable $callback ): string {
	return 'hook_' . $slug;
}
function get_current_screen(): object {
	return (object) array( 'id' => '' );
}
function get_stylesheet_directory_uri(): string {
	return 'https://theme.invalid';
}
function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), string $version = '' ): void {}
function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), string $version = '', bool $footer = false ): void {}
function as_enqueue_async_action( string $hook, array $args = array(), string $group = '', bool $unique = false ): int {
	throw new RuntimeException( 'la simulación no debe encolar trabajos reales: ' . $hook );
}
function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {}
function as_has_scheduled_action( string $hook, ?array $args = null, string $group = '' ): bool {
	return true;
}
function as_schedule_recurring_action( int $when, int $interval, string $hook, array $args = array(), string $group = '' ): int {
	return 1;
}
function get_option( string $name, mixed $default = false ): mixed {
	return $GLOBALS['qa11_options'][ $name ] ?? $default;
}
function update_option( string $name, mixed $value ): bool {
	$GLOBALS['qa11_options'][ $name ] = $value;
	return true;
}
function delete_option( string $name ): bool {
	unset( $GLOBALS['qa11_options'][ $name ] );
	return true;
}
function wp_mail(): never {
	throw new RuntimeException( 'mail_forbidden' );
}
function wp_remote_get(): never {
	throw new RuntimeException( 'network_forbidden' );
}
function wp_remote_post(): never {
	throw new RuntimeException( 'network_forbidden' );
}
function wp_remote_request(): never {
	throw new RuntimeException( 'network_forbidden' );
}
final class WooCommerce {}

/**
 * Primer arranque: instala el módulo en modo simulación. Los siguientes son un «proceso nuevo»: se descartan los servicios
 * memorizados y `rest_api_init` vuelve a construir controlador y rutas.
 *
 * @param object $db    Adaptador `wpdb` sobre MySQL desechable.
 * @param Clock  $clock Reloj fijo de la jornada.
 */
function qa11_module_boot( object $db, Clock $clock ): void {
	static $booted = false;
	$GLOBALS['qa11_routes'] = array();
	if ( ! $booted ) {
		$booted          = true;
		$GLOBALS['wpdb'] = $db;
		foreach ( array( 'BSC_CHAT_SUPERVISE', 'BSC_CHAT_DEEPSEEK_ENABLED', 'BSC_CHAT_META_ENABLED', 'BSC_CHAT_WEB_ENABLED', 'BSC_CHAT_WHATSAPP_ACCOUNT', 'BSC_CHAT_INSTAGRAM_ACCOUNT' ) as $variable ) {
			putenv( $variable );
		}
		putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 48 ) ) );
		require dirname( __DIR__, 2 ) . '/index.php';
		Module::install();
		putenv( 'BSC_CHAT_ENABLED=1' );
		putenv( 'BSC_CHAT_SIMULATE=1' );
		putenv( 'BSC_CHAT_SIMULATION_RUNS=1' );
		qa11_do( 'after_setup_theme' );
		qa11_check( 'simulation' === Module::mode(), 'Module en modo simulación (' . Module::mode() . ')' );
		Module::override( 'clock', $clock );
	} else {
		( new ReflectionProperty( Module::class, 'services' ) )->setValue( null, array() );
	}
	qa11_do( 'rest_api_init' );
	qa11_check( isset( $GLOBALS['qa11_routes']['POST /simulation/runs'] ), 'Module registra las rutas de simulación' );
	qa11_check( Module::resolve( SimulationController::class ) instanceof SimulationController, 'Module::resolve entrega el controlador de simulación' );
}
