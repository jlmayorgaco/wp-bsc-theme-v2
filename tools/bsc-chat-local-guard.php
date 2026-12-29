<?php
/**
 * WP-CLI --require. Solo para ejecutar el grupo bsc-chat de la demo de LocalWP.
 */
if ( PHP_SAPI !== 'cli' || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

// Se limita a este proceso. No modificar la configuración del sitio ni disparar otras colas.
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
WP_CLI::add_hook(
	'after_wp_load',
	static function (): void {
		if ( 'local' !== wp_get_environment_type() || 'bsc.local' !== wp_parse_url( get_option( 'home' ), PHP_URL_HOST )
			|| ! class_exists( \BSC\Chat\Module::class ) || 'simulation' !== \BSC\Chat\Module::mode() ) {
			WP_CLI::error( 'La cola local solo admite la simulación en bsc.local.' );
		}
		add_filter( 'pre_wp_mail', '__return_false', PHP_INT_MAX );
		add_filter(
			'pre_http_request',
			static fn() => new WP_Error( 'bsc_local_only', 'La cola de simulación no realiza peticiones HTTP.' ),
			PHP_INT_MAX
		);
	}
);
