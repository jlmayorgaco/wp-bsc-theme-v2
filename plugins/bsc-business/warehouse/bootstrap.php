<?php
/** Load only on the private report page or an enabled WP-CLI invocation. */
defined( 'ABSPATH' ) || exit;
spl_autoload_register( static function ( string $class ): void {
	if ( preg_match( '/^BSC\\\\Warehouse\\\\([A-Za-z]+)$/D', $class, $m ) ) {
		$file = __DIR__ . '/' . $m[1] . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
} );
