<?php
/**
 * Plugin Name: BSC MCP
 * Description: Informes privados de Bubbles Skin Care para Codex y clientes REST. Solo lectura.
 * Version: 1.2.0
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * Update URI: false
 * License: GPL-2.0-or-later
 *
 * @package BSC
 */

namespace BSC\MCP;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.2.0';
const OPTION  = 'bsc_mcp_report_fingerprint';
const ROUTE   = 'bsc-mcp/v1';

if ( is_admin() ) {
	require_once __DIR__ . '/admin.php';
}

// Only load the reporting layer on REST requests.
add_action(
	'rest_api_init',
	static function (): void {
		require_once __DIR__ . '/reports.php';
		require_once __DIR__ . '/mcp.php';
		require_once __DIR__ . '/api.php';
		Api::register();
	}
);

// A subsequent activation must not silently restore access.
register_deactivation_hook(
	__FILE__,
	static function (): void {
		delete_option( OPTION );
	}
);
