<?php
/**
 * REQ-325: permisos, nonces y exportaciones de BSC Admin con usuarios de poco privilegio.
 *
 * Crea usuarios sintéticos (subscriber, editor, shop_manager, bsc_operator), recorre las páginas,
 * los manejadores admin_init, admin_post_* y wp_ajax_* registrados por el tema y comprueba que se
 * deniegan. Las ejecuciones corren dentro de una transacción que se revierte; los usuarios se borran.
 * Uso: BSC_LOCAL_INTEGRATION=1 php tests/admin-permissions-integration.php
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'WP_ADMIN', true );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
require_once ABSPATH . 'wp-admin/includes/admin.php';
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );

class Bsc_Test_Denied extends Exception {}
class Bsc_Test_Redirect extends Exception {}

$ok = 0;
$bad = 0;
$warn = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};

$theme_root = wp_normalize_path( get_template_directory() );
$die = static function ( $message ) {
	throw new Bsc_Test_Denied( is_scalar( $message ) ? (string) $message : 'wp_die' );
};
add_filter( 'wp_die_handler', static fn() => $die, PHP_INT_MAX );
add_filter( 'wp_die_ajax_handler', static fn() => $die, PHP_INT_MAX );
add_filter( 'wp_die_json_handler', static fn() => $die, PHP_INT_MAX );
add_filter( 'wp_redirect', static function ( $location ) {
	throw new Bsc_Test_Redirect( (string) $location );
}, PHP_INT_MAX );

$users = array();
$make_user = function ( string $role ) use ( &$users ) {
	if ( ! get_role( $role ) ) {
		return 0;
	}
	$uid = wp_insert_user(
		array(
			'user_login' => 'req325_' . $role . '_' . wp_generate_password( 6, false ),
			'user_pass'  => wp_generate_password( 20 ),
			'user_email' => 'req325-' . $role . '-' . wp_generate_password( 6, false ) . '@example.invalid',
			'role'       => $role,
		)
	);
	if ( is_wp_error( $uid ) ) {
		return 0;
	}
	$users[ $role ] = (int) $uid;
	return (int) $uid;
};

/** Ejecuta $fn y devuelve array( 'denied' => bool, 'redirect' => ?string, 'output' => string, 'message' => string ). */
$run = function ( callable $fn ): array {
	$res = array( 'denied' => false, 'redirect' => null, 'output' => '', 'message' => '', 'returned' => false );
	ob_start();
	try {
		$fn();
		$res['returned'] = true;
	} catch ( Bsc_Test_Denied $e ) {
		$res['denied']  = true;
		$res['message'] = $e->getMessage();
	} catch ( Bsc_Test_Redirect $e ) {
		$res['redirect'] = $e->getMessage();
	}
	$res['output'] = (string) ob_get_clean();
	return $res;
};

$reset_request = function ( array $get = array(), array $post = array() ) {
	$_GET     = $get;
	$_POST    = $post;
	$_REQUEST = array_merge( $get, $post );
};

$callback_file = function ( $cb ): string {
	try {
		if ( $cb instanceof Closure || is_string( $cb ) ) {
			$r = new ReflectionFunction( $cb );
		} elseif ( is_array( $cb ) ) {
			$r = new ReflectionMethod( $cb[0], $cb[1] );
		} else {
			return '';
		}
		return wp_normalize_path( (string) $r->getFileName() );
	} catch ( Throwable $e ) {
		return '';
	}
};

/** Callbacks del tema enganchados a un hook, en orden de prioridad. */
$theme_callbacks = function ( string $hook, int $max_priority = PHP_INT_MAX ) use ( $theme_root, $callback_file ): array {
	global $wp_filter;
	$out = array();
	if ( empty( $wp_filter[ $hook ] ) ) {
		return $out;
	}
	$cbs = $wp_filter[ $hook ]->callbacks;
	ksort( $cbs );
	foreach ( $cbs as $prio => $list ) {
		if ( $prio > $max_priority ) {
			break;
		}
		foreach ( $list as $item ) {
			$file = $callback_file( $item['function'] );
			if ( str_starts_with( $file, $theme_root ) && ! str_contains( $file, '/plugins/bsc-chat' ) ) {
				$out[] = array( 'cb' => $item['function'], 'args' => (int) $item['accepted_args'], 'file' => $file );
			}
		}
	}
	return $out;
};

global $wpdb;

try {
	foreach ( array( 'subscriber', 'editor', 'shop_manager', 'bsc_operator', 'bsc_employee' ) as $role ) {
		$make_user( $role );
	}
	$admin_ids = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	$admin_id  = (int) $admin_ids[0];
	$low       = array_filter( array( 'subscriber' => $users['subscriber'] ?? 0, 'editor' => $users['editor'] ?? 0 ) );
	$c( count( $low ) === 2, 'usuarios sintéticos subscriber y editor creados' );

	// ---- Registro de menús como administrador ----
	wp_set_current_user( $admin_id );
	$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
	$nonce = wp_create_nonce( 'bsc_reports_clear_cache' );
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET = array( 'bsc_clear_report_cache' => 1, 'bsc_clear_report_cache_nonce' => $nonce );
	$c( ! bsc_reports_clear_cache_requested(), 'un enlace con nonce válido no borra la caché' );
	$_GET = array();
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST['bsc_clear_report_cache_nonce'] = 'invalid';
	$c( ! bsc_reports_clear_cache_requested(), 'se rechaza la limpieza sin nonce válido' );
	$_POST['bsc_clear_report_cache_nonce'] = $nonce;
	$c( bsc_reports_clear_cache_requested(), 'el administrador puede recalcular el informe por POST' );
	wp_set_current_user( $users['subscriber'] );
	$_POST['bsc_clear_report_cache_nonce'] = wp_create_nonce( 'bsc_reports_clear_cache' );
	$c( ! bsc_reports_clear_cache_requested(), 'un suscriptor con nonce propio no puede borrar la caché' );
	unset( $_POST['bsc_clear_report_cache_nonce'] );
	$_SERVER['REQUEST_METHOD'] = $method;
	wp_set_current_user( $admin_id );
	$_GET = array( 'stock_search' => 'qa-no-stock-' . wp_generate_uuid4() );
	ob_start();
	bsc_reports_tab_stock();
	$stock_html = ob_get_clean();
	$_GET = array();
	$c( str_contains( $stock_html, 'No hay productos que coincidan con el filtro.' )
		&& 1 === substr_count( $stock_html, 'id="bsc-stock-search"' ) && wp_check_invalid_utf8( $stock_html ) === $stock_html,
		'informe de stock vacío en UTF-8 con un único campo de búsqueda' );

	// Feed synthetic pages to the actual report loop without creating thousands of database rows.
	$sample = new WC_Order();
	$simulate = static function ( int $total, ?int $cap ) use ( $sample ): array {
		$calls = 0;
		$rows = 0;
		$pages = static function () use ( $sample, &$total, &$calls ): array {
			++$calls;
			$size = min( $total, 100 );
			$total -= $size;
			return array_fill( 0, $size, $sample );
		};
		add_filter( 'woocommerce_order_query', $pages, 999, 0 );
		try {
			$more = bsc_reports_for_each_order( array( 'include' => array( -1 ) ), static function () use ( &$rows ) { ++$rows; }, 100, $cap );
			return array( $rows, $more, $calls );
		} finally {
			remove_filter( 'woocommerce_order_query', $pages, 999 );
		}
	};
	$c( array( 5000, true, 51 ) === $simulate( 5250, 5000 ), 'exportación limitada deja de consultar al detectar el pedido 5001' );
	$c( array( 5000, false, 51 ) === $simulate( 5000, 5000 ), 'un archivo completo de 5000 filas no muestra aviso de recorte' );
	$c( array( 250, false, 3 ) === $simulate( 250, null ), 'el informe sin límite procesa todas las páginas' );
	set_current_screen( 'dashboard' );
	do_action( 'admin_menu' );
	global $submenu;
	$bsc_pages = array();
	foreach ( (array) ( $submenu['bsc-dashboard'] ?? array() ) as $item ) {
		$bsc_pages[ (string) $item[2] ] = $item;
	}
	$bsc_pages['bsc-dashboard'] = array( '', '', 'bsc-dashboard' );
	$slugs = array_values( array_filter( array_keys( $bsc_pages ), static fn( $s ) => str_starts_with( $s, 'bsc-' ) ) );
	$c( count( $slugs ) >= 15, 'páginas BSC registradas: ' . count( $slugs ) );

	// ---- 1. Orden del guard de páginas ----
	$prio = has_action( 'admin_init', 'bsc_guard_restricted_admin_pages' );
	$c( false !== $prio && $prio < 10, 'el guard de páginas BSC corre antes que los manejadores POST/GET (prioridad ' . var_export( $prio, true ) . ')' );

	// ---- 2. Cada página BSC y cada manejador admin_init: denegado a subscriber/editor ----
	$admin_init = $theme_callbacks( 'admin_init', 20 );
	$c( count( $admin_init ) > 10, 'manejadores admin_init del tema: ' . count( $admin_init ) );
	foreach ( $low as $role => $uid ) {
		wp_set_current_user( $uid );
		$all_denied = true;
		$leaks      = array();
		foreach ( $slugs as $slug ) {
			$reset_request( array( 'page' => $slug ), array( 'bsc_dummy_action' => '1' ) );
			$r = $run( function () use ( $admin_init ) {
				foreach ( $admin_init as $h ) {
					call_user_func_array( $h['cb'], array_fill( 0, $h['args'], '' ) );
				}
			} );
			if ( ! $r['denied'] ) {
				$all_denied = false;
				$leaks[]    = $slug;
			}
		}
		$c( $all_denied, "$role: ninguna página BSC pasa la cadena admin_init" . ( $leaks ? ' (' . implode( ',', $leaks ) . ')' : '' ) );
		// Los callbacks de render directos también deniegan.
		$render_leaks = array();
		foreach ( $bsc_pages as $slug => $item ) {
			$cb = $GLOBALS['wp_filter'][ 'toplevel_page_bsc-dashboard' ] ?? null;
			$hookname = get_plugin_page_hook( $slug, 'bsc-dashboard' );
			if ( ! $hookname || empty( $GLOBALS['wp_filter'][ $hookname ] ) ) {
				continue;
			}
			foreach ( $GLOBALS['wp_filter'][ $hookname ]->callbacks as $list ) {
				foreach ( $list as $it ) {
					$file = $callback_file( $it['function'] );
					if ( ! str_starts_with( $file, $theme_root ) || str_contains( $file, 'bsc-chat' ) ) {
						continue;
					}
					$reset_request( array( 'page' => $slug ) );
					$r = $run( static fn() => call_user_func( $it['function'] ) );
					if ( ! $r['denied'] ) {
						$render_leaks[] = $slug;
					}
				}
			}
		}
		$c( array() === $render_leaks, "$role: los render de página BSC deniegan sin imprimir" . ( $render_leaks ? ' (' . implode( ',', array_unique( $render_leaks ) ) . ')' : '' ) );
	}

	// ---- 3. Páginas solo de administrador: shop_manager y operador no las renderizan ----
	$admin_only = array( 'bsc-customers', 'bsc-followup-emails', 'bsc-monitoring', 'bsc-access', 'bsc-settings', 'bsc-header-menus', 'bsc-sale-recovery', 'bsc-skin-quiz', 'bsc-plugin' );
	foreach ( array( 'shop_manager', 'bsc_operator', 'bsc_employee' ) as $role ) {
		if ( empty( $users[ $role ] ) ) {
			continue;
		}
		wp_set_current_user( $users[ $role ] );
		$leaks = array();
		foreach ( $admin_only as $slug ) {
			$hookname = get_plugin_page_hook( $slug, 'bsc-dashboard' );
			if ( ! $hookname || empty( $GLOBALS['wp_filter'][ $hookname ] ) ) {
				continue;
			}
			foreach ( $GLOBALS['wp_filter'][ $hookname ]->callbacks as $list ) {
				foreach ( $list as $it ) {
					$reset_request( array( 'page' => $slug ) );
					$r = $run( static fn() => call_user_func( $it['function'] ) );
					if ( ! $r['denied'] ) {
						$leaks[] = $slug;
					}
				}
			}
		}
		$c( array() === $leaks, "$role: páginas de solo administrador deniegan al renderizar" . ( $leaks ? ' (' . implode( ',', $leaks ) . ')' : '' ) );
	}

	// ---- 4. Operador/empleado: sin KPIs financieros; Picking hereda Pedidos ----
	foreach ( array( 'bsc_operator', 'bsc_employee' ) as $role ) {
		if ( empty( $users[ $role ] ) ) {
			continue;
		}
		wp_set_current_user( $users[ $role ] );
		$c( false === bsc_dashboard_user_can_view_financials(), "$role no ve KPIs financieros del dashboard" );
		$c( true === bsc_current_user_has_bsc_page_access( 'bsc-picking' ), "$role accede a Picking por heredar Pedidos" );
		$c( false === bsc_current_user_has_bsc_page_access( 'bsc-reports' ), "$role no accede a Informes por defecto" );
	}
	foreach ( $low as $role => $uid ) {
		wp_set_current_user( $uid );
		$c( false === bsc_dashboard_user_can_view_financials() && false === bsc_current_user_has_bsc_page_access( 'bsc-dashboard' ), "$role no ve dashboard ni KPIs" );
		$c( false === bsc_current_user_has_bsc_page_access( 'bsc-picking' ), "$role no accede a Picking" );
	}
	wp_set_current_user( $users['shop_manager'] );
	$c( true === bsc_dashboard_user_can_view_financials() && bsc_current_user_has_bsc_page_access( 'bsc-reports' ), 'shop_manager conserva dashboard e informes' );

	// ---- 5. admin_post_* y wp_ajax_* privados: denegados a subscriber/editor ----
	$public_by_design = array(); // sin variante nopriv se asume privada.
	$referer_actions  = array();
	add_action( 'check_ajax_referer', static function ( $action, $result ) use ( &$referer_actions ) {
		$referer_actions[] = array( (string) $action, (bool) $result );
	}, 10, 2 );
	add_action( 'check_admin_referer', static function ( $action, $result ) use ( &$referer_actions ) {
		$referer_actions[] = array( (string) $action, (bool) $result );
	}, 10, 2 );
	$actions = array();
	foreach ( array_keys( $GLOBALS['wp_filter'] ) as $hook ) {
		if ( ! preg_match( '/^(wp_ajax_|admin_post_)(?!nopriv_)(.+)$/', $hook, $m ) ) {
			continue;
		}
		if ( ! empty( $GLOBALS['wp_filter'][ $m[1] . 'nopriv_' . $m[2] ] ) ) {
			continue; // pública por diseño (formularios de tienda).
		}
		if ( ! $theme_callbacks( $hook ) ) {
			continue;
		}
		$actions[ $hook ] = array( 'type' => $m[1], 'name' => $m[2] );
	}
	$customer_actions = array( 'wp_ajax_bsc_redeem_points', 'admin_post_bsc_workshop_register' );
	foreach ( $customer_actions as $name ) {
		unset( $actions[ $name ] );
	}
	// Responden 403 con exit (no se pueden capturar): se prueban por su compuerta.
	$exit_actions = array( 'wp_ajax_bsc_skin_quiz_get_private_image' => array( 'BSC_Growth_Skin_Quiz', 'can_access' ) );
	foreach ( $exit_actions as $name => $gate ) {
		unset( $actions[ $name ] );
		foreach ( $low as $role => $uid ) {
			wp_set_current_user( $uid );
			$c( false === call_user_func( $gate ), "$role: $name queda tras " . implode( '::', $gate ) );
		}
	}
	$c( count( $actions ) >= 40, 'acciones privadas a recorrer: ' . count( $actions ) );
	register_shutdown_function( static function () { if ( ! empty( $GLOBALS['bsc_cur_hook'] ) && empty( $GLOBALS['bsc_done'] ) ) { echo 'ABORTED en ' . $GLOBALS['bsc_cur_hook'] . PHP_EOL; } } );
	$wpdb->query( 'START TRANSACTION' );
	$unattributed = array();
	foreach ( $low as $role => $uid ) {
		wp_set_current_user( $uid );
		$leaks = array();
		foreach ( $actions as $hook => $info ) {
			$is_ajax = 'wp_ajax_' === $info['type'];
			$GLOBALS["bsc_cur_hook"] = $hook;
			add_filter( 'wp_doing_ajax', $is_ajax ? '__return_true' : '__return_false' );
			$nonces = array();
			$final  = null;
			for ( $pass = 0; $pass < 3; $pass++ ) {
				$post = array( 'action' => $info['name'] );
				foreach ( $nonces as $n ) {
					$post['nonce'] = $post['_wpnonce'] = $post['_ajax_nonce'] = wp_create_nonce( $n );
				}
				$reset_request( array( 'action' => $info['name'], 'page' => '' ) + $post, $post );
				$referer_actions = array();
				$final = $run( static fn() => do_action( $hook ) );
				$failed = array_values( array_filter( $referer_actions, static fn( $a ) => ! $a[1] ) );
				if ( ! $failed ) {
					break;
				}
				$nonces[] = $failed[0][0];
			}
			$still_failed_nonce = (bool) array_filter( $referer_actions, static fn( $a ) => ! $a[1] );
			$ajax_json = $final['output'] ? json_decode( $final['output'], true ) : null;
			$success   = is_array( $ajax_json ) && ! empty( $ajax_json['success'] );
			if ( ! $final['denied'] || $success ) {
				$leaks[] = $hook;
			} elseif ( $still_failed_nonce ) {
				$unattributed[ $hook ] = true;
			}
			remove_filter( 'wp_doing_ajax', $is_ajax ? '__return_true' : '__return_false' );
		}
		$c( array() === $leaks, "$role: ninguna acción admin_post/ajax privada se ejecuta" . ( $leaks ? ' (' . implode( ',', $leaks ) . ')' : '' ) );
	}
	$wpdb->query( 'ROLLBACK' );
	wp_cache_flush();
	echo 'INFO acciones donde la denegación llegó por nonce y no se pudo atribuir a capacidad: ' . count( $unattributed ) . ' (' . implode( ',', array_keys( $unattributed ) ) . ')' . PHP_EOL;

	// ---- 6. Guard AJAX por página (productos, showroom, pedidos) ----
	foreach ( $low as $role => $uid ) {
		wp_set_current_user( $uid );
		$leaks = array();
		foreach ( array( 'bsc_update_product_stock', 'bsc_trash_product', 'bsc_register_showroom_sale', 'bsc_update_order_status', 'bsc_save_tracking', 'bsc_add_shipment_event' ) as $a ) {
			if ( bsc_admin_action_allowed( $a, 0 ) ) {
				$leaks[] = $a;
			}
		}
		$c( array() === $leaks, "$role: bsc_admin_action_allowed deniega acciones de página" . ( $leaks ? ' (' . implode( ',', $leaks ) . ')' : '' ) );
	}

	// ---- 7. Exportaciones CSV y vista previa de emails ----
	$exports = array(
		'informe de ventas' => array( array( 'page' => 'bsc-reports', 'bsc_export_csv' => '1', 'bsc_export_nonce' => 'reports_export' ), array() ),
		'informe de devoluciones' => array( array( 'page' => 'bsc-reports', 'bsc_returns_csv' => '1', 'bsc_returns_nonce' => 'returns_export' ), array() ),
		'contacto' => array( array( 'page' => 'bsc-contact', 'bsc_export' => 'contact', '_wpnonce' => 'contact_export' ), array() ),
		'creators' => array( array( 'page' => 'bsc-creators', 'bsc_export' => 'creators', '_wpnonce' => 'creators_export' ), array() ),
		'newsletter' => array( array( 'page' => 'bsc-newsletter', 'bsc_export' => 'newsletter', '_wpnonce' => 'newsletter_export' ), array() ),
		'pedidos en lote' => array( array( 'page' => 'bsc-orders' ), array( 'bsc_bulk_action' => 'export_csv', 'bsc_export_nonce' => 'bulk_export', 'order_ids' => array( 1 ) ) ),
	);
	$nonce_actions = array(
		'reports_export' => 'bsc_reports_export', 'returns_export' => 'bsc_returns_export', 'contact_export' => 'bsc_contact_export',
		'creators_export' => 'bsc_creators_export', 'newsletter_export' => 'bsc_newsletter_export', 'bulk_export' => 'bsc_bulk_export',
	);
	foreach ( $low as $role => $uid ) {
		wp_set_current_user( $uid );
		$leaks = array();
		foreach ( $exports as $label => $spec ) {
			$build = static function ( array $params ) use ( $nonce_actions ) {
				foreach ( $params as $k => $v ) {
					if ( is_string( $v ) && isset( $nonce_actions[ $v ] ) ) {
						$params[ $k ] = wp_create_nonce( $nonce_actions[ $v ] );
					}
				}
				return $params;
			};
			$reset_request( $build( $spec[0] ), $build( $spec[1] ) );
			$r = $run( function () use ( $admin_init ) {
				foreach ( $admin_init as $h ) {
					call_user_func_array( $h['cb'], array_fill( 0, $h['args'], '' ) );
				}
			} );
			if ( ! $r['denied'] || str_contains( $r['output'], 'Fecha' ) ) {
				$leaks[] = $label;
			}
		}
		$c( array() === $leaks, "$role: exportaciones CSV denegadas con nonce válido" . ( $leaks ? ' (' . implode( ',', $leaks ) . ')' : '' ) );
	}

	// Vista previa de emails: solo manage_options y con nonce obligatorio.
	foreach ( array( 'subscriber' => $users['subscriber'], 'editor' => $users['editor'], 'shop_manager' => $users['shop_manager'] ) as $role => $uid ) {
		wp_set_current_user( $uid );
		$slug = 'welcome';
		$reset_request( array( 'template' => $slug, '_wpnonce' => wp_create_nonce( 'bsc_preview_email_' . $slug ) ) );
		$r = $run( 'bsc_render_email_preview_page' );
		$c( $r['denied'] && '' === trim( $r['output'] ), "$role no puede abrir la vista previa de emails" );
	}
	wp_set_current_user( $admin_id );
	$reset_request( array( 'template' => 'welcome' ) );
	$r = $run( 'bsc_render_email_preview_page' );
	$c( $r['denied'] && '' === trim( $r['output'] ), 'administrador sin nonce no abre la vista previa de emails' );
	wp_set_current_user( 0 );
	$reset_request( array( 'template' => 'welcome', '_wpnonce' => 'x' ) );
	$r = $run( 'bsc_render_email_preview_page' );
	$c( $r['denied'], 'visitante no abre la vista previa de emails' );

	// ---- 8. Límites de exportación (admin) ----
	wp_set_current_user( $admin_id );
	$reset_request( array( 'page' => 'bsc-reports', 'bsc_export_csv' => '1', 'bsc_export_nonce' => wp_create_nonce( 'bsc_reports_export' ), 'date_start' => '2020-01-01', 'date_end' => '2026-01-01' ) );
	$r = $run( function () use ( $admin_init ) {
		foreach ( $admin_init as $h ) {
			call_user_func_array( $h['cb'], array_fill( 0, $h['args'], '' ) );
		}
	} );
	$c( $r['denied'] && str_contains( $r['message'], 'rango' ) && '' === trim( $r['output'] ), 'exportación de ventas rechaza rangos de más de ' . bsc_reports_export_max_days() . ' días' );
	$ids = range( 1, BSC_ORDERS_BULK_MAX + 1 );
	$reset_request( array( 'page' => 'bsc-orders' ), array( 'bsc_bulk_action' => 'export_csv', 'bsc_export_nonce' => wp_create_nonce( 'bsc_bulk_export' ), 'order_ids' => $ids ) );
	$r = $run( 'bsc_handle_bulk_export' );
	$c( $r['denied'] && str_contains( $r['message'], 'máximo' ) && '' === trim( $r['output'] ), 'acción en lote de pedidos rechaza más de ' . BSC_ORDERS_BULK_MAX . ' pedidos' );
	$c( "'=cmd" === bsc_csv_safe_value( '=cmd' ), 'bsc_csv_safe_value neutraliza fórmulas' );

	// ---- 9. Control de acceso: shop_manager no cambia la configuración con nonce válido ----
	$before = get_option( 'bsc_access_control', null );
	wp_set_current_user( $users['shop_manager'] );
	$reset_request( array( 'page' => 'bsc-access' ), array( 'bsc_access_nonce' => wp_create_nonce( 'bsc_access_save' ), 'access' => array( 'bsc_operator' => array( 'bsc-reports' ) ) ) );
	$r = $run( 'bsc_handle_access_control_save' );
	$c( $r['denied'] && get_option( 'bsc_access_control', null ) === $before, 'shop_manager no puede guardar el control de acceso' );

	// ---- 10. Cupones: validaciones (transacción revertida) ----
	wp_set_current_user( $admin_id );
	$wpdb->query( 'START TRANSACTION' );
	$base = array( 'bsc_create_coupon_nonce' => wp_create_nonce( 'bsc_create_coupon' ), 'discount_type' => 'percent' );
	$coupon_case = function ( array $post ) use ( $run, $reset_request, $base ) {
		$reset_request( array( 'page' => 'bsc-coupons' ), $post + $base );
		$r = $run( 'bsc_coupons_handle_actions' );
		preg_match( '/bsc_notice=([a-z_]+)/', (string) $r['redirect'], $m );
		return $m[1] ?? '';
	};
	$code = 'req325-' . strtolower( wp_generate_password( 6, false ) );
	$c( 'invalid_percent' === $coupon_case( array( 'coupon_code' => $code, 'coupon_amount' => '150' ) ), 'cupón: porcentaje > 100 rechazado' );
	$c( 'invalid_amount' === $coupon_case( array( 'coupon_code' => $code, 'coupon_amount' => '0' ) ), 'cupón: monto cero rechazado' );
	$c( 'invalid_code' === $coupon_case( array( 'coupon_code' => '', 'coupon_amount' => '10' ) ), 'cupón: código vacío rechazado' );
	$c( 'past_expiry' === $coupon_case( array( 'coupon_code' => $code, 'coupon_amount' => '10', 'expiry_date' => '2020-01-01' ) ), 'cupón: vencimiento pasado rechazado' );
	$c( 'created' === $coupon_case( array( 'coupon_code' => $code, 'coupon_amount' => '10' ) ), 'cupón válido se crea' );
	$c( 'duplicate_code' === $coupon_case( array( 'coupon_code' => $code, 'coupon_amount' => '10' ) ), 'cupón: código duplicado rechazado' );
	$wpdb->query( 'ROLLBACK' );
	wp_cache_flush();
} finally {
	if ( $wpdb ) {
		$wpdb->query( 'ROLLBACK' );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $users as $uid ) {
		wp_delete_user( $uid );
	}
	$left = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE 'req325\\_%'" );
	$c( 0 === (int) $left, 'usuarios sintéticos eliminados' );
}
$GLOBALS['bsc_done'] = 1;
echo "\n$ok passed, $bad failed\n";
exit( $bad ? 1 : 0 );
