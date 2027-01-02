<?php
/**
 * WordPress y WooCommerce aislados para pruebas de cobros y privacidad (DAT01, REV01, REV02).
 *
 * Base `wp_lab` en un MySQL temporal de 127.0.0.1 y carpeta de contenido temporal, ambos creados y borrados por
 * `tools/test-payment-lab.ps1`. No lee `wp-config.php`, no usa la base de la tienda, no envía correo y bloquea todo HTTP.
 * Las bibliotecas (núcleo, WooCommerce y Wompi) solo se leen desde `BSC_LAB_WP_ROOT`; el tema es esta copia.
 *
 * Como programa: `php tests/support/isolated-wp.php install`. Como biblioteca: `require` desde la prueba.
 */
declare(strict_types=1);

$bsc_lab_content = (string) getenv( 'BSC_LAB_CONTENT' );
$bsc_lab_root    = str_replace( '\\', '/', (string) getenv( 'BSC_LAB_WP_ROOT' ) );
$bsc_lab_port    = (int) getenv( 'BSC_LAB_DB_PORT' );
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LAB' ) || $bsc_lab_port < 1024 || ! getenv( 'BSC_LAB_DB_PASSWORD' )
	|| 1 !== preg_match( '/^bsc-lab-content-[a-f0-9]{32}$/D', basename( $bsc_lab_content ) ) || ! is_dir( $bsc_lab_content )
	|| ! is_file( $bsc_lab_root . '/wp-settings.php' ) ) {
	fwrite( STDERR, "Solo dentro del laboratorio: pwsh -File tools/test-payment-lab.ps1 -Woo tests/<prueba>.php\n" );
	exit( 70 );
}
$bsc_lab_install = isset( $argv[1] ) && 'install' === $argv[1] && realpath( $argv[0] ) === __FILE__;

define( 'ABSPATH', rtrim( $bsc_lab_root, '/' ) . '/' );
define( 'DB_NAME', 'wp_lab' );
define( 'DB_USER', 'wp_lab' );
define( 'DB_PASSWORD', (string) getenv( 'BSC_LAB_DB_PASSWORD' ) );
define( 'DB_HOST', '127.0.0.1:' . $bsc_lab_port );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_INSTALLING', $bsc_lab_install );
define( 'WP_CONTENT_DIR', str_replace( '\\', '/', $bsc_lab_content ) );
define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
define( 'DISABLE_WP_CRON', true );
define( 'DISALLOW_FILE_MODS', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_HOME', 'https://bsc.invalid' ); // El catálogo del chat solo ofrece enlaces HTTPS.
define( 'WP_SITEURL', 'https://bsc.invalid' );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $bsc_lab_key ) {
	define( $bsc_lab_key, hash( 'sha256', $bsc_lab_key . getenv( 'BSC_LAB_DB_PASSWORD' ) ) );
}
$table_prefix               = 'lab_';
$_SERVER['HTTP_HOST']       = 'bsc.invalid';
$_SERVER['HTTPS']           = 'on';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['REQUEST_METHOD']  = 'GET';

if ( $bsc_lab_install ) {
	mkdir( WP_CONTENT_DIR . '/mu-plugins' );
	mkdir( WP_CONTENT_DIR . '/themes' );
	file_put_contents( WP_CONTENT_DIR . '/mu-plugins/lab.php', <<<'PHP'
<?php
// Aislamiento: sin red, sin correo, tema servido desde la copia bajo prueba.
add_filter( 'pre_http_request', static fn() => new WP_Error( 'lab_offline' ), PHP_INT_MAX - 1 );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX - 1 );
add_filter( 'flush_rewrite_rules_hard', '__return_false', PHP_INT_MAX );
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX );
$bsc_lab_theme = (string) getenv( 'BSC_LAB_THEME' );
foreach ( array( 'pre_option_template', 'pre_option_stylesheet' ) as $hook ) {
	add_filter( $hook, static fn() => basename( $bsc_lab_theme ) );
}
foreach ( array( 'template_directory', 'stylesheet_directory' ) as $hook ) {
	add_filter( $hook, static fn() => $bsc_lab_theme );
}
add_filter( 'theme_root', static fn() => dirname( $bsc_lab_theme ) );
add_action( 'init', static function () {
	if ( class_exists( 'WC_Install' ) && ! get_option( 'woocommerce_version' ) ) {
		if ( '1' === getenv( 'BSC_LAB_HPOS' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		}
		WC_Install::install();
	}
}, -100 );
PHP );
}
$bsc_lab_theme = str_replace( '\\', '/', dirname( __DIR__, 2 ) );
putenv( 'BSC_LAB_THEME=' . $bsc_lab_theme );
require ABSPATH . 'wp-settings.php';

if ( $bsc_lab_install ) {
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	make_db_current_silent();
	populate_options();
	populate_roles();
	wp_cache_flush();
	$secret = bin2hex( random_bytes( 12 ) );
	update_option( 'timezone_string', 'America/Bogota' );
	update_option( 'woocommerce_currency', 'COP' );
	update_option( 'woocommerce_default_country', 'CO:CO-DC' );
	update_option( 'woocommerce_calc_taxes', 'no' );
	update_option( 'woocommerce_enable_guest_checkout', 'yes' );
	update_option( 'woocommerce_custom_orders_table_enabled', '1' === getenv( 'BSC_LAB_HPOS' ) ? 'yes' : 'no' );
	// Llaves sintéticas con forma de sandbox: sirven para firmar y no abren nada (el HTTP está bloqueado).
	update_option( 'woocommerce_wompi_settings', array(
		'enabled' => 'yes', 'testmode' => 'yes', 'title' => 'Wompi laboratorio',
		'test_public_key' => 'pub_test_lab' . $secret, 'test_private_key' => 'prv_test_lab' . $secret,
		'test_event_secret_key' => 'test_events_lab' . $secret, 'test_integrity_secret_key' => 'test_integrity_lab' . $secret,
		'test_integrity_key' => 'test_integrity_lab' . $secret,
	) );
	$plugins = array( 'woocommerce/woocommerce.php' );
	if ( is_file( WP_PLUGIN_DIR . '/wompi-portal-de-pagos/wompi-portal-de-pagos.php' ) ) {
		$plugins[] = 'wompi-portal-de-pagos/wompi-portal-de-pagos.php';
	}
	update_option( 'active_plugins', $plugins );
	$user = wp_insert_user( array( 'user_login' => 'lab-admin', 'user_pass' => wp_generate_password( 32 ), 'user_email' => 'lab-admin@example.invalid', 'role' => 'administrator' ) );
	if ( is_wp_error( $user ) ) {
		fwrite( STDERR, "Instalación fallida\n" );
		exit( 1 );
	}
	echo 'WordPress ' . get_bloginfo( 'version' ) . " instalado en el laboratorio\n";
	exit( 0 );
}
if ( ! class_exists( 'WooCommerce' ) || get_template_directory() !== $bsc_lab_theme || 'wp_lab' !== DB_NAME ) {
	fwrite( STDERR, "El laboratorio no cargó WooCommerce y el tema de esta copia.\n" );
	exit( 71 );
}
