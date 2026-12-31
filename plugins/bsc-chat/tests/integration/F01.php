<?php
/**
 * Standalone bootstrap checks. No WordPress, network or database required.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Module;
use BSC\Chat\Infrastructure\Security\Secrets;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
$GLOBALS['bsc_test_hooks'] = array();

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['bsc_test_hooks'][] = array( $hook, $callback, $priority, $args );
}

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['bsc_test_hooks'][] = array( $hook, $callback, $priority, $args );
	return true;
}

function bsc_test_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

try {
	foreach ( array(
		'BSC_CHAT_ENABLED',
		'BSC_CHAT_SIMULATE',
		'BSC_CHAT_SUPERVISE',
		'BSC_CHAT_DEEPSEEK_ENABLED',
		'BSC_CHAT_META_ENABLED',
		'BSC_CHAT_DEEPSEEK_KEY',
		'BSC_CHAT_META_TOKEN',
		'BSC_CHAT_META_APP_SECRET',
		'BSC_CHAT_META_VERIFY_TOKEN',
	) as $name ) {
		putenv( $name );
	}
	$entry = dirname( __DIR__, 2 ) . '/index.php';
	require $entry;
	require $entry;
	Module::register();
	call_user_func( $GLOBALS['bsc_test_hooks'][0][1] );
	bsc_test_check( 'off' === Module::mode(), 'El módulo debe iniciar apagado.' );
	bsc_test_check( 1 === count( $GLOBALS['bsc_test_hooks'] ), 'Registro duplicado.' );
	bsc_test_check( array( 'after_setup_theme', array( Module::class, 'boot' ), 30, 0 ) === $GLOBALS['bsc_test_hooks'][0], 'Hook incorrecto.' );
	putenv( 'BSC_CHAT_ENABLED=1' );
	bsc_test_check( ! Module::configuration()['enabled'], 'Woo ausente debe desactivar el módulo.' );
	// Declare Woo only after checking the missing dependency.
	if ( ! class_exists( 'WooCommerce' ) ) {
		class WooCommerce {}
	}
	Module::boot();
	bsc_test_check( 'supervised' === Module::mode(), 'Falta supervisión por defecto.' );
	putenv( 'BSC_CHAT_SUPERVISE=0' );
	Module::boot();
	bsc_test_check( 'off' === Module::mode(), 'Modo autónomo no habilitado en esta fase.' );
	putenv( 'BSC_CHAT_SUPERVISE=1' );
	putenv( 'BSC_CHAT_DEEPSEEK_ENABLED=1' );
	putenv( 'BSC_CHAT_META_ENABLED=1' );
	$config = Module::configuration();
	bsc_test_check( $config['enabled'] && ! $config['deepseek'] && ! $config['meta'], 'Sin claves debe desactivar integraciones.' );
	bsc_test_check( in_array( 'BSC_CHAT_DEEPSEEK_KEY', $config['missing'], true ), 'Falta diagnóstico.' );
	putenv( 'BSC_CHAT_DEEPSEEK_KEY=synthetic-test-key' );
	putenv( 'BSC_CHAT_META_TOKEN=synthetic-token' );
	putenv( 'BSC_CHAT_META_APP_SECRET=synthetic-secret' );
	putenv( 'BSC_CHAT_META_VERIFY_TOKEN=synthetic-verify' );
	$config = Module::configuration();
	bsc_test_check( $config['deepseek'] && $config['meta'], 'Configuración válida rechazada.' );
	bsc_test_check( ! str_contains( json_encode( $config, JSON_THROW_ON_ERROR ), 'synthetic' ), 'Diagnóstico expone secretos.' );
	bsc_test_check( null === Secrets::get( 'PATH' ), 'Identificador arbitrario permitido.' );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	Module::boot();
	bsc_test_check( 'simulation' === Module::mode(), 'Debe mantenerse en simulación.' );
	$config = Module::configuration();
	bsc_test_check( $config['simulate'] && ! $config['supervise'] && ! $config['deepseek'] && ! $config['meta'], 'Simulación permite conexiones.' );
	putenv( 'BSC_CHAT_SIMULATE=unknown' );
	$config = Module::configuration();
	bsc_test_check( ! $config['enabled'] && in_array( 'BSC_CHAT_SIMULATE', $config['missing'], true ), 'Flag desconocido debe desactivar.' );
	putenv( 'BSC_CHAT_SIMULATE=0' );
	putenv( 'BSC_CHAT_META_ENABLED=invalid' );
	$config = Module::configuration();
	bsc_test_check( ! $config['meta'] && $config['deepseek'], 'Un flag inválido no debe activar el transporte.' );
	// Desde OPS03 el arranque registra los ganchos de ARQUITECTURA §5: esta es la lista exacta, sin duplicados ni extras.
	// Desviaciones de §5 que el código mantiene: `admin_menu` usa prioridad 30 (Menu) y `admin_body_class` aísla la pantalla (Assets).
	$expected = array(
		array( 'after_setup_theme', array( Module::class, 'boot' ), 30, 0 ),
		array( 'admin_menu', array( \BSC\Chat\Admin\Menu::class, 'add_menu' ), 30, 1 ),
		// QA12: en supervisión, la entrega privada de rutinas (ConsultationPdf, cff99c0) cuelga su subida y su descarga. Son
		// cierres: se comparan por nombre, prioridad y argumentos. La descarga sin sesión exige la clave del enlace.
		array( 'wp_ajax_bsc_routine_upload', 'closure', 10, 1 ),
		array( 'admin_post_bsc_routine', 'closure', 10, 1 ),
		array( 'admin_post_nopriv_bsc_routine', 'closure', 10, 1 ),
		array( 'admin_enqueue_scripts', array( \BSC\Chat\Admin\Assets::class, 'enqueue' ), 10, 1 ),
		array( 'admin_body_class', array( \BSC\Chat\Admin\Assets::class, 'body_class' ), 10, 1 ),
		array( 'wp_privacy_personal_data_exporters', array( Module::class, 'privacy_exporters' ), 10, 1 ),
		array( 'wp_privacy_personal_data_erasers', array( Module::class, 'privacy_erasers' ), 10, 1 ),
		array( 'rest_api_init', array( Module::class, 'rest' ), 10, 0 ),
		array( 'action_scheduler_init', array( Module::class, 'schedule' ), 20, 0 ),
		array( 'bsc_chat_job', array( Module::class, 'run_job' ), 10, 1 ),
		array( 'bsc_chat_watchdog', array( Module::class, 'watchdog' ), 10, 0 ),
		array( 'shutdown', array( Module::class, 'flush' ), 10, 0 ),
	);
	// Las banderas de QA12 (canje, vigilancia del envío, registro de recuperación) vienen apagadas: no añaden ningún gancho aquí.
	$seen = array_map( static fn( array $h ): array => array( $h[0], $h[1] instanceof Closure ? 'closure' : $h[1], $h[2], $h[3] ), $GLOBALS['bsc_test_hooks'] );
	bsc_test_check( $expected === $seen, 'Los ganchos registrados no son exactamente los autorizados: ' . json_encode( array_map( static fn( array $h ): string => $h[0], $GLOBALS['bsc_test_hooks'] ) ) );
	echo "F01 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
