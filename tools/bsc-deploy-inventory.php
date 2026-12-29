<?php
/**
 * Read-only deployment facts for the BSC theme. Run with WP-CLI eval-file.
 * Never include connection strings, hostnames, paths, cron arguments or option values.
 */
if ( 'cli' !== PHP_SAPI || ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

( static function () {
	global $wpdb, $wp_version;

	$plugins = array(
		'woocommerce' => 'woocommerce/woocommerce.php',
		'wompi'       => 'wompi-portal-de-pagos/wompi-portal-de-pagos.php',
		'locations'   => 'wc-departamentos-y-ciudades-colombia/main.php',
		'catalog'     => 'wp-bsc-plugin-v1/wcbscapf.php',
	);
	$active  = (array) get_option( 'active_plugins', array() );
	$network = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
	$report  = array();
	foreach ( $plugins as $name => $file ) {
		$path    = WP_PLUGIN_DIR . '/' . $file;
		$headers = is_readable( $path ) ? get_file_data( $path, array( 'version' => 'Version' ) ) : array();
		$version = $headers['version'] ?? '';
		$report[ $name ] = array(
			'active'  => in_array( $file, $active, true ) || isset( $network[ $file ] ),
			'version' => preg_match( '/^\d+(?:\.\d+){1,4}(?:[-+][a-z0-9.-]+)?$/iD', $version ) ? $version : null,
		);
	}

	// Read the schedule directly. Do not run jobs or migrate the cron option.
	$cron = get_option( 'cron', array() );
	$late = 0;
	$now  = time();
	foreach ( (array) $cron as $when => $jobs ) {
		if ( is_numeric( $when ) && (int) $when < $now - 900 && is_array( $jobs ) ) {
			foreach ( $jobs as $instances ) {
				$late += is_array( $instances ) ? count( $instances ) : 0;
			}
		}
	}

	$extensions = array();
	foreach ( array( 'curl', 'intl', 'mbstring', 'mysqli', 'openssl', 'sodium' ) as $extension ) {
		$extensions[ $extension ] = extension_loaded( $extension );
	}
	$data = array(
		'wordpress'             => $wp_version,
		'php_cli'               => PHP_VERSION,
		'database_version'      => $wpdb->db_version(),
		'plugins'               => $report,
		'hpos'                  => 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' ),
		'currency_cop'          => 'COP' === get_option( 'woocommerce_currency' ),
		'pretty_permalinks'     => '' !== (string) get_option( 'permalink_structure' ),
		'wp_cache'              => defined( 'WP_CACHE' ) && WP_CACHE,
		'object_cache'          => (bool) wp_using_ext_object_cache(),
		'wp_cron_disabled'      => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		'wp_cron_late_over_15m' => $late,
		'extensions'            => $extensions,
	);
	echo wp_json_encode( $data, JSON_PRETTY_PRINT ) . PHP_EOL;
} )();
