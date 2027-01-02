<?php
/**
 * DW-10 and DW-09 inside the disposable WooCommerce of woo.php: real roles against CLI, panel and REST,
 * and recovery of a cut-off batch through the real Woo source.
 */
( defined( 'DB_NAME' ) && 'wp_lab' === DB_NAME && 'cli' === PHP_SAPI ) || exit;
use BSC\Warehouse\{Command, Database, Report};

( static function ( string $theme ): void {
	// The real permission helpers live in the theme admin, which resolves its files from the active theme.
	$directory = static fn() => $theme;
	add_filter( 'template_directory', $directory );
	require_once $theme . '/admin/bsc-admin-menu.php';
	remove_filter( 'template_directory', $directory );
	require_once $theme . '/plugins/bsc-business/admin.php';
	require_once $theme . '/plugins/bsc-business/finance-admin.php';
	$rows = static fn() => Database::connect( 'WRITER' )->query( 'SELECT event_key,cash,net FROM dw_money ORDER BY event_key' )->fetchAll( PDO::FETCH_ASSOC );

	// DW-09. Leave the March batch as a dead process would, then run the ordinary cycle.
	$before = $rows();
	Database::connect( 'WRITER' )->query( "UPDATE dw_cursor c JOIN dw_cursor r ON r.job='coverage' SET c.since_utc='2026-03-01 05:00:00',
		c.until_utc='2026-04-01 05:00:00',c.stamp='2026-03-01 05:00:00',c.source_id=0,c.complete=0 WHERE c.job='orders'" );
	$result = Command::execute( 'sync', [ 'apply' => true ] );
	dw_check( isset( $result['recovered'] ) && $before && $rows() === $before, 'DW-09 sync de Woo recupera el lote cortado sin duplicar' );

	// DW-10. The panel reads the database of the base lab, where the reader has its two grants.
	$order = wc_get_orders( [ 'limit' => 1, 'return' => 'ids', 'type' => 'shop_order' ] )[0];
	$panel = static function (): string {
		$database = getenv( 'BSC_DW_DB' );
		putenv( 'BSC_DW_DB=bsc_dw_test' );
		ob_start();
		try {
			Report::render();
		} finally {
			$html = ob_get_clean();
			putenv( "BSC_DW_DB=$database" );
		}
		return $html;
	};
	$die = static fn() => static function () {
		throw new RuntimeException( 'wp_die' );
	};
	add_filter( 'wp_die_handler', $die );
	$rest = static fn( string $path ) => rest_do_request( new WP_REST_Request( 'GET', $path ) )->get_status();
	// The minimal install may run before core roles exist: let WooCommerce register its own roles and capabilities.
	$admin = get_current_user_id();
	WC_Install::create_roles();
	wp_roles()->for_site();
	wp_set_current_user( 0 );
	wp_set_current_user( $admin );
	add_role( 'bsc_employee', 'Empleado de prueba', [ 'read' => true ] );
	dw_check( !array_filter( [ 'subscriber', 'customer', 'editor', 'shop_manager', 'bsc_employee' ], static fn( $role ) => !get_role( $role ) ),
		'DW-10 roles de prueba registrados' );
	// The base lab published January and February 2026 only: the current month is unknown, not zero.
	dw_check( str_contains( $panel(), 'Sin cobertura para ' ), 'DW-10 control positivo: administración ve el almacén; DW-08 el panel dice sin cobertura' );
	dw_check( 200 === $rest( "/wc/v3/orders/$order" ), 'DW-10 control positivo: administración lee el pedido por REST' );
	try {
		foreach ( [ 'subscriber', 'customer', 'editor', 'shop_manager', 'bsc_employee' ] as $role ) {
			$user = wp_insert_user( [ 'user_login' => "lab_$role", 'user_pass' => wp_generate_password(), 'role' => $role ] );
			wp_set_current_user( $user );
			$denied = 0;
			$ops = [ 'status', 'export', 'check', 'load', 'cost-check', 'fingerprint', 'verify-copy', 'restore-check', 'forget' ];
			foreach ( $ops as $op ) {
				try {
					Command::execute( $op, [ 'order' => (string) $order, 'month' => '2026-01', 'apply' => true ] );
				} catch ( RuntimeException $e ) {
					$denied += 'acceso_denegado' === $e->getMessage();
				}
			}
			dw_check( $denied === count( $ops ), "DW-10 $role: CLI delegada denegada en " . count( $ops ) . ' acciones' );
			dw_check( '' === $panel() && !bsc_business_can_manage_finance(), "DW-10 $role: panel sin cifras del almacén" );
			if ( !bsc_business_can_view() ) {
				$died = false;
				try {
					bsc_reports_tab_negocio();
				} catch ( RuntimeException $e ) {
					$died = 'wp_die' === $e->getMessage();
				}
				dw_check( $died, "DW-10 $role: pestaña de negocio rechazada" );
			}
			// Shop managers keep their ordinary Woo order access; the warehouse adds no route of its own.
			if ( 'shop_manager' !== $role ) {
				dw_check( in_array( $rest( "/wc/v3/orders/$order" ), [ 401, 403 ], true ) && in_array( $rest( '/wc/v3/orders' ), [ 401, 403 ], true ),
					"DW-10 $role: REST sin pedidos ni líneas" );
			}
			dw_check( 404 === $rest( '/bsc-dw/v1/export' ), "DW-10 $role: sin ruta REST del almacén" );
		}
	} finally {
		wp_set_current_user( $admin );
		remove_filter( 'wp_die_handler', $die );
	}
} )( $theme );
