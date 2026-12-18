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
	bsc_test_check( 1 === count( $GLOBALS['bsc_test_hooks'] ), 'Se registraron rutas o tareas no autorizadas.' );
	echo "F01 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
