<?php
/**
 * BSC-030: Custom admin menu for BSC store management.
 * Visibility is controlled by WP capability checks on each add_submenu_page() call.
 * For operational roles (bsc_operator / bsc_employee), the native WC menus are hidden.
 */
defined( 'ABSPATH' ) || exit;

require_once get_template_directory() . '/admin/bsc-admin-ui.php';
if ( class_exists( 'BSC_Sale_Backup' ) ) {
	require_once get_template_directory() . '/admin/bsc-sale-recovery-page.php';
}

// Register BSC menu pages
add_action( 'admin_menu', 'bsc_add_admin_menu' );

add_action( 'admin_enqueue_scripts', 'bsc_enqueue_dashboard_assets' );

function bsc_enqueue_dashboard_assets( string $hook ): void {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin routing parameter.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

	if ( ! in_array( $page, array( 'bsc-dashboard', 'bsc-settings' ), true ) ) {
		return;
	}

	$css_path = get_template_directory() . '/admin/bsc-admin-dashboard.css';

	bsc_enqueue_admin_ui_assets();

	wp_enqueue_style(
		'bsc-admin-dashboard',
		get_template_directory_uri() . '/admin/bsc-admin-dashboard.css',
		array( 'bsc-admin-ui' ),
		file_exists( $css_path ) ? (string) filemtime( $css_path ) : '1'
	);
}

function bsc_dashboard_count_orders( array $statuses, array $extra_args = array() ): int {
	$query_args = array_merge(
		array(
			'limit'    => 1,
			'paginate' => true,
			'return'   => 'ids',
		),
		$extra_args
	);

	if ( ! empty( $statuses ) ) {
		$query_args['status'] = $statuses;
	}

	$result = wc_get_orders( $query_args );
	return (int) ( $result->total ?? 0 );
}

function bsc_dashboard_user_can_view_financials(): bool {
	return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
}

function bsc_dashboard_range_options(): array {
	return array(
		'today'  => 'Hoy',
		'7d'     => 'Ultimos 7 dias',
		'30d'    => 'Ultimos 30 dias',
		'custom' => 'Personalizado',
	);
}

function bsc_dashboard_parse_date_input( string $value ): string {
	$value = sanitize_text_field( $value );
	return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
}

function bsc_dashboard_get_range(): array {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only dashboard filter.
	$range_key = isset( $_GET['dashboard_range'] ) ? sanitize_key( wp_unslash( $_GET['dashboard_range'] ) ) : 'today';
	$options   = bsc_dashboard_range_options();

	if ( ! array_key_exists( $range_key, $options ) ) {
		$range_key = 'today';
	}

	$now        = current_datetime();
	$today      = $now->format( 'Y-m-d' );
	$start_date = $today;
	$end_date   = $today;

	if ( '7d' === $range_key ) {
		$start_date = $now->modify( '-6 days' )->format( 'Y-m-d' );
	} elseif ( '30d' === $range_key ) {
		$start_date = $now->modify( '-29 days' )->format( 'Y-m-d' );
	} elseif ( 'custom' === $range_key ) {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only dashboard date filters.
		$custom_start = isset( $_GET['dashboard_start'] ) ? bsc_dashboard_parse_date_input( sanitize_text_field( wp_unslash( $_GET['dashboard_start'] ) ) ) : '';
		$custom_end   = isset( $_GET['dashboard_end'] ) ? bsc_dashboard_parse_date_input( sanitize_text_field( wp_unslash( $_GET['dashboard_end'] ) ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $custom_start && $custom_end && $custom_start <= $custom_end ) {
			$start_date = $custom_start;
			$end_date   = $custom_end;
		} else {
			$range_key = 'today';
		}
	}

	return array(
		'key'         => $range_key,
		'label'       => $options[ $range_key ],
		'start_date'  => $start_date,
		'end_date'    => $end_date,
		'date_after'  => $start_date . ' 00:00:00',
		'date_before' => $end_date . ' 23:59:59',
		'cache_key'   => $range_key . '_' . $start_date . '_' . $end_date,
	);
}

function bsc_dashboard_quick_links(): array {
	$links = array(
		array(
			'page'  => 'bsc-orders',
			'label' => 'Pedidos',
		),
		array(
			'page'  => 'bsc-products',
			'label' => 'Productos',
		),
		array(
			'page'  => 'bsc-showroom',
			'label' => 'Showcase',
		),
		array(
			'page'  => 'bsc-talleres',
			'label' => 'Talleres',
		),
		array(
			'page'  => 'bsc-creators',
			'label' => 'Creators',
		),
		array(
			'page'  => 'bsc-contact',
			'label' => 'Contacto',
		),
		array(
			'page'  => 'bsc-newsletter',
			'label' => 'Newsletter',
		),
		array(
			'page'  => 'bsc-monitoring',
			'label' => 'Monitoreo',
		),
		array(
			'page'  => 'bsc-reports',
			'label' => 'Informes',
		),
	);

	return array_values(
		array_filter(
			$links,
			static fn( array $link ): bool => bsc_current_user_has_bsc_page_access( $link['page'] )
		)
	);
}

function bsc_dashboard_format_percent( float $value ): string {
	return number_format_i18n( $value, 1 ) . '%';
}

function bsc_dashboard_empty_metrics(): array {
	return array(
		'counters'           => function_exists( 'bsc_metrics_empty_counters' ) ? bsc_metrics_empty_counters() : array(),
		'top_products'       => array(),
		'no_result_searches' => array(),
		'abandoned_snapshot' => array(
			'active'    => 0,
			'reminded'  => 0,
			'recovered' => 0,
			'converted' => 0,
		),
	);
}

function bsc_add_admin_menu(): void {
	if ( ! bsc_current_user_has_any_bsc_page_access() ) {
		return;
	}

	// Top-level BSC entry for authorized BSC admin users.
	add_menu_page(
		__( 'BSC Dashboard', 'bsc-2-0' ),
		'BSC',
		'read',
		'bsc-dashboard',
		'bsc_render_dashboard',
		'dashicons-store',
		3
	);

	// BSC-021: Ordered submenu list

	// 1. Pedidos - operator + employee + admin
	if ( bsc_current_user_has_bsc_page_access( 'bsc-orders' ) ) {
		add_submenu_page(
			'bsc-dashboard',
			__( 'Pedidos BSC', 'bsc-2-0' ),
			__( 'Pedidos', 'bsc-2-0' ),
			'read',
			'bsc-orders',
			'bsc_render_orders_page'
		);
	}

	// 2. Productos - admin + employee
	if ( bsc_current_user_has_bsc_page_access( 'bsc-products' ) ) {
		add_submenu_page(
			'bsc-dashboard',
			__( 'Productos BSC', 'bsc-2-0' ),
			__( 'Productos', 'bsc-2-0' ),
			'read',
			'bsc-products',
			'bsc_render_products_page'
		);
	}

	// 3. Informes - admin only
	if ( bsc_current_user_has_bsc_page_access( 'bsc-reports' ) ) {
		add_submenu_page(
			'bsc-dashboard',
			__( 'Informes BSC', 'bsc-2-0' ),
			__( 'Informes', 'bsc-2-0' ),
			'read',
			'bsc-reports',
			'bsc_render_reports_page'
		);
	}

	// 4. Showcase (Venta Presencial) - operator + employee + admin
	if ( bsc_current_user_has_bsc_page_access( 'bsc-showroom' ) ) {
		add_submenu_page(
			'bsc-dashboard',
			__( 'Venta Presencial', 'bsc-2-0' ),
			__( 'Showcase', 'bsc-2-0' ),
			'read',
			'bsc-showroom',
			'bsc_render_showroom_page'
		);
	}

	if ( bsc_current_user_has_bsc_page_access( 'bsc-talleres' ) ) {
		add_submenu_page( 'bsc-dashboard', 'Talleres BSC', 'Talleres', 'read', 'bsc-talleres', 'bsc_workshops_render_admin' );
	}

	// 5. Home Favorites - admin only
	add_submenu_page(
		'bsc-dashboard',
		__( 'Productos Home', 'bsc-2-0' ),
		__( 'Productos Home', 'bsc-2-0' ),
		'manage_options',
		'bsc-home-favorites',
		'bsc_home_favorites_settings_page'  // defined in scripts/script_custom_types.php
	);

	// 6. Hero Slides - links to CPT list (show_in_menu=false on the CPT keeps this clean)
	add_submenu_page(
		'bsc-dashboard',
		__( 'Hero Slides', 'bsc-2-0' ),
		__( 'Hero Slides', 'bsc-2-0' ),
		'manage_options',
		'edit.php?post_type=home_slide',
		''
	);

	// 7. Header Menus - admin only
	add_submenu_page(
		'bsc-dashboard',
		__( 'Header Menus', 'bsc-2-0' ),
		__( 'Header Menus', 'bsc-2-0' ),
		'manage_options',
		'bsc-header-menus',
		'bsc_render_header_menus_page'
	);

	// 8. Bubble Points - callbacks defined in plugins/bubble-points/admin/admin-menu.php
	add_submenu_page(
		'bsc-dashboard',
		__( 'Bubble Points', 'bsc-2-0' ),
		__( 'Bubble Points', 'bsc-2-0' ),
		'manage_woocommerce',
		'bsc-bubble-points',
		'bsc_bp_render_admin_screen'
	);

	// 8. Cupones - WC coupons management
	if ( bsc_current_user_has_bsc_page_access( 'bsc-coupons' ) ) {
		add_submenu_page(
			'bsc-dashboard',
			__( 'Cupones BSC', 'bsc-2-0' ),
			__( 'Cupones', 'bsc-2-0' ),
			'read',
			'bsc-coupons',
			'bsc_render_coupons_page'
		);
	}

	// 9. Bubble Creators - admin / shop manager
	add_submenu_page(
		'bsc-dashboard',
		__( 'Bubble Creators', 'bsc-2-0' ),
		__( 'Creators', 'bsc-2-0' ),
		'manage_woocommerce',
		'bsc-creators',
		'bsc_render_creators_page'
	);

	// Campaign links with measured origin - admin / shop manager
	add_submenu_page(
		'bsc-dashboard',
		__( 'Enlaces de campaña BSC', 'bsc-2-0' ),
		__( 'Enlaces de campaña', 'bsc-2-0' ),
		'manage_woocommerce',
		'bsc-campaign-links',
		'bsc_render_campaign_links_page'
	);

	// 10. Contact messages - admin / shop manager
	add_submenu_page(
		'bsc-dashboard',
		__( 'Contacto BSC', 'bsc-2-0' ),
		__( 'Contacto', 'bsc-2-0' ),
		'manage_woocommerce',
		'bsc-contact',
		'bsc_render_contact_page'
	);

	// 11. Customer directory - administrator only because it contains profile data.
	add_submenu_page(
		'bsc-dashboard',
		__( 'Clientes BSC', 'bsc-2-0' ),
		__( 'Clientes', 'bsc-2-0' ),
		'manage_options',
		'bsc-customers',
		'bsc_render_customers_page'
	);

	// 12. Newsletter leads - admin / shop manager
	add_submenu_page(
		'bsc-dashboard',
		__( 'Newsletter BSC', 'bsc-2-0' ),
		__( 'Newsletter', 'bsc-2-0' ),
		'manage_woocommerce',
		'bsc-newsletter',
		'bsc_render_newsletter_page'
	);

	// 13. Emails - admin only
	add_submenu_page(
		'bsc-dashboard',
		__( 'Emails BSC', 'bsc-2-0' ),
		__( 'Emails', 'bsc-2-0' ),
		'manage_options',
		'bsc-followup-emails',
		'bsc_render_followup_emails_page'
	);

	// 14. Monitoreo post-launch - admin only
	add_submenu_page(
		'bsc-dashboard',
		__( 'Monitoreo BSC', 'bsc-2-0' ),
		__( 'Monitoreo', 'bsc-2-0' ),
		'manage_options',
		'bsc-monitoring',
		'bsc_render_monitoring_page'
	);

	// 15. Control de Acceso - role x page matrix
	add_submenu_page(
		'bsc-dashboard',
		__( 'Control de Acceso', 'bsc-2-0' ),
		__( 'Acceso', 'bsc-2-0' ),
		'manage_options',
		'bsc-access',
		'bsc_render_access_page'
	);

	// 16. Configuracion - admin only (always last)
	add_submenu_page(
		'bsc-dashboard',
		__( 'Configuración BSC', 'bsc-2-0' ),
		__( 'Configuración', 'bsc-2-0' ),
		'manage_options',
		'bsc-settings',
		'bsc_render_settings_page'
	);

	// Hidden pages (no sidebar entry, accessible via direct URL)
	// Product editor - reachable from Productos table
	if ( bsc_current_user_has_bsc_page_access( 'bsc-product-edit' ) ) {
		add_submenu_page(
			null,
			__( 'Editar Producto — BSC', 'bsc-2-0' ),
			__( 'Editar Producto', 'bsc-2-0' ),
			'read',
			'bsc-product-edit',
			'bsc_render_product_edit_page'
		);
	}

	// Bubble Points settings stub
	add_submenu_page(
		null,
		__( 'Bubble Points — Ajustes', 'bsc-2-0' ),
		__( 'Bubble Points Ajustes', 'bsc-2-0' ),
		'manage_woocommerce',
		'bsc-bp-settings',
		'bsc_bp_render_settings_screen'
	);
}

// Hide native WP/WC menus for operational roles
add_action( 'admin_menu', 'bsc_restrict_admin_menus', 999 );

function bsc_restrict_admin_menus(): void {
	$user  = wp_get_current_user();
	$roles = (array) $user->roles;

	// BSC-066: applies to both bsc_operator and bsc_employee
	$is_restricted = in_array( 'bsc_operator', $roles, true )
					|| in_array( 'bsc_employee', $roles, true );

	if ( ! $is_restricted ) {
		return;
	}

	// Native WP/WC menus to hide for operational roles
	$hide = array(
		'index.php',                    // Dashboard WP
		'edit.php',                     // Posts
		'upload.php',                   // Media
		'edit.php?post_type=page',      // Pages
		'edit-comments.php',            // Comments
		'themes.php',                   // Appearance
		'plugins.php',                  // Plugins
		'users.php',                    // Users
		'tools.php',                    // Tools
		'options-general.php',          // Settings
		'woocommerce',                     // WooCommerce native
		'edit.php?post_type=product',      // WC Products native
		'edit.php?post_type=shop_order',   // WC Orders native
		'edit.php?post_type=home_slide',   // BSC CPT (now under BSC menu)
	);

	foreach ( $hide as $slug ) {
		remove_menu_page( $slug );
	}
}

// Include page-specific implementations
require_once get_template_directory() . '/admin/bsc-orders-page.php';
require_once get_template_directory() . '/admin/bsc-picking-page.php';
require_once get_template_directory() . '/admin/bsc-showroom-deposits-page.php';
require_once get_template_directory() . '/admin/bsc-reports-page.php';
require_once get_template_directory() . '/admin/bsc-showroom-page.php';
require_once get_template_directory() . '/admin/bsc-products-page.php';      // BSC-062
require_once get_template_directory() . '/admin/bsc-product-edit-page.php';  // BSC-065
require_once get_template_directory() . '/admin/bsc-coupons-page.php';       // BSC-066
require_once get_template_directory() . '/admin/bsc-header-menus-page.php';
require_once get_template_directory() . '/admin/bsc-creators-page.php';
require_once get_template_directory() . '/admin/bsc-campaign-links-page.php';
require_once get_template_directory() . '/admin/bsc-contact-page.php';
require_once get_template_directory() . '/admin/bsc-customers-page.php';
require_once get_template_directory() . '/admin/bsc-newsletter-page.php';
require_once get_template_directory() . '/admin/bsc-followup-emails-page.php'; // BSC-082
require_once get_template_directory() . '/admin/bsc-monitoring-page.php';
require_once get_template_directory() . '/admin/bsc-access-page.php';        // BSC-066

// Page render functions

function bsc_render_dashboard(): void {
	if ( ! bsc_current_user_has_bsc_page_access( 'bsc-dashboard' ) ) {
		wp_die( esc_html__( 'No tienes permisos para ver esta página.', 'bsc-2-0' ) );
	}

	$range               = bsc_dashboard_get_range();
	$can_view_financials = bsc_dashboard_user_can_view_financials();
	$can_view_metrics    = current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
	$orders_version     = WC_Cache_Helper::get_transient_version( 'orders' );
	$cache_key          = 'bsc_dashboard_kpis_' . md5( $range['cache_key'] . '|' . ( $can_view_financials ? 'finance' : 'ops' ) . '|paid_sales_v3|' . $orders_version );

	$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

	if ( 'POST' === $request_method && isset( $_POST['bsc_dashboard_action'] ) ) {
		if ( ! isset( $_POST['bsc_dashboard_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bsc_dashboard_nonce'] ) ), 'bsc_dashboard_action' ) ) {
			wp_die( esc_html__( 'Solicitud no válida.', 'bsc-2-0' ) );
		}

		$dashboard_action = sanitize_key( wp_unslash( $_POST['bsc_dashboard_action'] ) );

		if ( 'clear_cache' === $dashboard_action ) {
			delete_transient( $cache_key );
			add_settings_error( 'bsc_dashboard', 'cache_cleared', __( 'Cache del dashboard limpiada.', 'bsc-2-0' ), 'updated' );
		}
	}

	$kpis = get_transient( $cache_key );

	if ( false === $kpis ) {
		$range_order_count = bsc_dashboard_count_orders(
			array(),
			array( 'date_created' => $range['start_date'] . '...' . $range['end_date'] )
		);

		$active_orders_meta_query = bsc_unarchived_orders_meta_query();
		$received_count           = bsc_dashboard_count_orders(
			array( 'pending', 'on-hold', 'processing', 'preparing' ),
			array( 'meta_query' => $active_orders_meta_query )
		);
		$shipped_count            = bsc_dashboard_count_orders(
			array( 'shipped', 'completed' ),
			array( 'meta_query' => $active_orders_meta_query )
		);
		$archived_count           = bsc_count_archived_orders();

		$recent_orders = wc_get_orders(
			array(
				'limit'      => 5,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_query' => $active_orders_meta_query,
			)
		);

		$low_threshold = (int) get_option( 'bsc_low_stock_threshold', 3 );
		$low_stock_ids = class_exists( 'BSC_Stock' ) ? BSC_Stock::get_low_stock_products( $low_threshold ) : array();

		$kpis = array(
			'pedidos_periodo' => $range_order_count,
			'recibidos'       => $received_count,
			'enviados'        => $shipped_count,
			'archivados'      => $archived_count,
			'recent_orders'   => array_map(
				fn( $o ) => array(
					'id'     => $o->get_id(),
					'number' => $o->get_order_number(),
					'name'   => $o->get_formatted_billing_full_name(),
					'total'  => (float) $o->get_total(),
					'status' => bsc_simplified_order_status_label( $o ),
					'url'    => $o->get_edit_order_url(),
				),
				$recent_orders
			),
			'low_stock_ids'   => $low_stock_ids,
			'low_threshold'   => $low_threshold,
			'quick_links'     => bsc_dashboard_quick_links(),
			'metrics'         => $can_view_metrics && function_exists( 'bsc_metrics_get_summary' )
				? bsc_metrics_get_summary( $range['start_date'], $range['end_date'] )
				: bsc_dashboard_empty_metrics(),
		);
		set_transient( $cache_key, $kpis, 30 * MINUTE_IN_SECONDS );
	}

	$metrics             = is_array( $kpis['metrics'] ?? null ) ? $kpis['metrics'] : bsc_dashboard_empty_metrics();
	$metric_counters     = array_merge( bsc_dashboard_empty_metrics()['counters'], is_array( $metrics['counters'] ?? null ) ? $metrics['counters'] : array() );
	$sales               = $metrics['sales'] ?? array( 'paid_orders' => 0, 'paid_amount' => 0.0, 'refund_count' => 0, 'refund_amount' => 0.0 );
	$abandoned_snapshot  = is_array( $metrics['abandoned_snapshot'] ?? null ) ? $metrics['abandoned_snapshot'] : bsc_dashboard_empty_metrics()['abandoned_snapshot'];
	$add_to_cart_rate    = function_exists( 'bsc_metrics_rate' ) ? bsc_metrics_rate( (float) $metric_counters['add_to_cart'], (float) $metric_counters['view_item'] ) : 0.0;
	$checkout_conversion = function_exists( 'bsc_metrics_rate' ) ? bsc_metrics_rate( (float) $metric_counters['purchase'], (float) $metric_counters['begin_checkout'] ) : 0.0;
	$low_stock_count     = count( (array) ( $kpis['low_stock_ids'] ?? array() ) );
	$attention_orders    = (int) $kpis['recibidos'];
	?>
	<div class="wrap bsc-admin-dashboard">
		<div class="bsc-admin-page-header">
			<div>
				<span class="bsc-admin-page-header__eyebrow">Centro operativo</span>
				<h1 class="bsc-admin-dashboard__title">BSC Dashboard</h1>
				<p class="bsc-admin-page-header__description">Prioriza pedidos, stock y conversion desde una vista rapida de la operacion.</p>
			</div>
			<div class="bsc-admin-page-header__actions">
				<form method="post" class="bsc-admin-dashboard__refresh-form">
					<?php wp_nonce_field( 'bsc_dashboard_action', 'bsc_dashboard_nonce' ); ?>
					<input type="hidden" name="bsc_dashboard_action" value="clear_cache">
					<button type="submit" class="button">Actualizar datos</button>
				</form>
				<?php if ( bsc_current_user_has_bsc_page_access( 'bsc-orders' ) ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=bsc-orders' ) ); ?>">Ir a pedidos</a>
				<?php endif; ?>
			</div>
		</div>
		<?php settings_errors( 'bsc_dashboard' ); ?>

		<div class="bsc-admin-stat-grid bsc-admin-dashboard__priority-grid">
			<?php if ( bsc_current_user_has_bsc_page_access( 'bsc-orders' ) ) : ?>
				<a class="bsc-admin-stat-card bsc-admin-stat-card--interactive<?php echo esc_attr( $attention_orders > 0 ? ' bsc-admin-stat-card--warning' : '' ); ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=bsc-orders&order_status=wc-processing' ) ); ?>">
					<span class="bsc-admin-stat-card__label">Pedidos recibidos</span>
					<span class="bsc-admin-stat-card__value"><?php echo esc_html( number_format_i18n( $attention_orders ) ); ?></span>
					<span class="bsc-admin-stat-card__help">Listos para revisar, empacar o enviar.</span>
				</a>
			<?php endif; ?>
			<?php if ( bsc_current_user_has_bsc_page_access( 'bsc-products' ) ) : ?>
				<a class="bsc-admin-stat-card bsc-admin-stat-card--interactive<?php echo esc_attr( $low_stock_count > 0 ? ' bsc-admin-stat-card--warning' : '' ); ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=bsc-products' ) ); ?>">
					<span class="bsc-admin-stat-card__label">Stock bajo</span>
					<span class="bsc-admin-stat-card__value"><?php echo esc_html( number_format_i18n( $low_stock_count ) ); ?></span>
					<span class="bsc-admin-stat-card__help">Productos bajo el umbral de bodega.</span>
				</a>
			<?php endif; ?>
			<?php if ( $can_view_metrics ) : ?>
				<div class="bsc-admin-stat-card">
					<span class="bsc-admin-stat-card__label">Busquedas sin resultado</span>
					<span class="bsc-admin-stat-card__value"><?php echo esc_html( number_format_i18n( (int) $metric_counters['search_no_results'] ) ); ?></span>
					<span class="bsc-admin-stat-card__help">Oportunidades de catalogo y sinonimos.</span>
				</div>
			<?php endif; ?>
		</div>

		<form method="get" class="bsc-admin-dashboard__filters bsc-admin-filter-panel">
			<input type="hidden" name="page" value="bsc-dashboard">
			<div class="bsc-admin-field">
				<label for="dashboard_range">Periodo</label>
				<select id="dashboard_range" name="dashboard_range">
					<?php foreach ( bsc_dashboard_range_options() as $range_key => $range_label ) : ?>
						<option value="<?php echo esc_attr( $range_key ); ?>" <?php selected( $range['key'], $range_key ); ?>>
							<?php echo esc_html( $range_label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="bsc-admin-field">
				<label for="dashboard_start">Desde</label>
				<input type="date" id="dashboard_start" name="dashboard_start" value="<?php echo esc_attr( $range['start_date'] ); ?>">
			</div>
			<div class="bsc-admin-field">
				<label for="dashboard_end">Hasta</label>
				<input type="date" id="dashboard_end" name="dashboard_end" value="<?php echo esc_attr( $range['end_date'] ); ?>">
			</div>
			<div class="bsc-admin-filter-panel__actions">
				<button type="submit" class="button button-primary">Aplicar</button>
			</div>
		</form>

		<!-- KPI Cards -->
		<div class="bsc-admin-dashboard__grid">
			<?php if ( $can_view_financials ) : ?>
			<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
				<div class="bsc-admin-dashboard__value"><?php echo wp_kses_post( wc_price( $sales['paid_amount'] - $sales['refund_amount'] ) ); ?></div>
				<div class="bsc-admin-dashboard__label">Cobros menos reembolsos</div>
			</div>
			<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
				<div class="bsc-admin-dashboard__value"><?php echo esc_html( number_format_i18n( $sales['paid_orders'] ) ); ?></div>
				<div class="bsc-admin-dashboard__label">Compras pagadas</div>
			</div>
			<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
				<div class="bsc-admin-dashboard__value"><?php echo wp_kses_post( wc_price( $sales['refund_amount'] ) ); ?></div>
				<div class="bsc-admin-dashboard__label"><?php echo esc_html( sprintf( _n( '%s reembolso', '%s reembolsos', $sales['refund_count'], 'bsc-2-0' ), number_format_i18n( $sales['refund_count'] ) ) ); ?></div>
			</div>
			<?php endif; ?>
			<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
				<div class="bsc-admin-dashboard__value"><?php echo esc_html( $kpis['pedidos_periodo'] ); ?></div>
				<div class="bsc-admin-dashboard__label">Pedidos creados</div>
			</div>
			<div class="bsc-admin-dashboard__card bsc-admin-stat-card<?php echo esc_attr( $kpis['recibidos'] > 0 ? ' bsc-admin-dashboard__card--warning' : '' ); ?>">
				<div class="bsc-admin-dashboard__value"><?php echo esc_html( $kpis['recibidos'] ); ?></div>
				<div class="bsc-admin-dashboard__label">Recibidos</div>
			</div>
			<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
				<div class="bsc-admin-dashboard__value"><?php echo esc_html( $kpis['enviados'] ); ?></div>
				<div class="bsc-admin-dashboard__label">Enviados</div>
			</div>
			<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
				<div class="bsc-admin-dashboard__value"><?php echo esc_html( $kpis['archivados'] ); ?></div>
				<div class="bsc-admin-dashboard__label">Archivados</div>
			</div>
		</div>

		<?php if ( $can_view_metrics ) : ?>
		<section class="bsc-admin-dashboard__metrics" aria-labelledby="bsc-dashboard-ecommerce-metrics">
			<h2 id="bsc-dashboard-ecommerce-metrics" class="bsc-admin-dashboard__section-title">Metricas ecommerce</h2>
			<div class="bsc-admin-dashboard__grid bsc-admin-dashboard__grid--metrics">
				<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
					<div class="bsc-admin-dashboard__value"><?php echo esc_html( number_format_i18n( (int) $metric_counters['view_item'] ) ); ?></div>
					<div class="bsc-admin-dashboard__label">Vistas de producto</div>
				</div>
				<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
					<div class="bsc-admin-dashboard__value"><?php echo esc_html( bsc_dashboard_format_percent( $add_to_cart_rate ) ); ?></div>
					<div class="bsc-admin-dashboard__label">Add-to-cart rate</div>
				</div>
				<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
					<div class="bsc-admin-dashboard__value"><?php echo esc_html( bsc_dashboard_format_percent( $checkout_conversion ) ); ?></div>
					<div class="bsc-admin-dashboard__label">Compras pagadas / inicios de checkout</div>
				</div>
				<div class="bsc-admin-dashboard__card bsc-admin-stat-card<?php echo (int) $metric_counters['search_no_results'] > 0 ? ' bsc-admin-dashboard__card--warning' : ''; ?>">
					<div class="bsc-admin-dashboard__value"><?php echo esc_html( number_format_i18n( (int) $metric_counters['search_no_results'] ) ); ?></div>
					<div class="bsc-admin-dashboard__label">Busquedas sin resultado</div>
				</div>
				<?php if ( function_exists( 'bsc_search_journey_enabled' ) && bsc_search_journey_enabled() ) : ?>
					<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
						<div class="bsc-admin-dashboard__value"><?php echo esc_html( number_format_i18n( (int) ( $metric_counters['search_reformulation'] ?? 0 ) ) . ' / ' . number_format_i18n( (int) ( $metric_counters['search_journey_search'] ?? 0 ) ) ); ?></div>
						<div class="bsc-admin-dashboard__label">Busquedas reformuladas / busquedas (con consentimiento)</div>
					</div>
					<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
						<div class="bsc-admin-dashboard__value"><?php echo esc_html( number_format_i18n( (int) ( $metric_counters['search_to_cart'] ?? 0 ) ) ); ?></div>
						<div class="bsc-admin-dashboard__label">Busquedas que terminan en la bolsa (30 min)</div>
					</div>
				<?php endif; ?>
				<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
					<div class="bsc-admin-dashboard__value"><?php echo esc_html( number_format_i18n( (int) ( $metric_counters['abandoned_cart_recovered_paid'] ?? 0 ) ) ); ?></div>
					<div class="bsc-admin-dashboard__label">Carritos reabiertos con pago verificado</div>
				</div>
				<div class="bsc-admin-dashboard__card bsc-admin-stat-card">
					<div class="bsc-admin-dashboard__value"><?php echo esc_html( number_format_i18n( (int) $abandoned_snapshot['active'] ) ); ?></div>
					<div class="bsc-admin-dashboard__label">Carritos activos</div>
				</div>
			</div>

			<div class="bsc-admin-dashboard__insight-panels">
				<div class="bsc-admin-panel bsc-admin-dashboard__panel">
					<h3 class="bsc-admin-dashboard__panel-title">Productos mas vistos</h3>
					<table class="wp-list-table widefat striped">
						<thead><tr><th>Producto</th><th>Vistas</th><th>Al carrito</th><th>Unidades pagadas</th></tr></thead>
						<tbody>
						<?php foreach ( (array) ( $metrics['top_products'] ?? array() ) as $product_row ) : ?>
							<tr>
								<td>
									<a href="<?php echo esc_url( (string) ( $product_row['edit_url'] ?? '' ) ); ?>">
										<?php echo esc_html( (string) ( $product_row['title'] ?? 'Producto' ) ); ?>
									</a>
								</td>
								<td><?php echo esc_html( number_format_i18n( (int) ( $product_row['views'] ?? 0 ) ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( (int) ( $product_row['add_to_cart'] ?? 0 ) ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( (int) ( $product_row['purchases'] ?? 0 ) ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						<?php if ( empty( $metrics['top_products'] ) ) : ?>
							<tr><td colspan="4" class="bsc-admin-dashboard__empty-row">Sin datos de productos para este periodo.</td></tr>
						<?php endif; ?>
						</tbody>
					</table>
				</div>

				<div class="bsc-admin-panel bsc-admin-dashboard__panel">
					<h3 class="bsc-admin-dashboard__panel-title">Busquedas sin resultado</h3>
					<table class="wp-list-table widefat striped">
						<thead><tr><th>Busqueda</th><th>Veces</th><th>Ultima vez</th></tr></thead>
						<tbody>
						<?php foreach ( (array) ( $metrics['no_result_searches'] ?? array() ) as $search_row ) : ?>
							<tr>
								<td><?php echo esc_html( (string) ( $search_row['query'] ?? '' ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( (int) ( $search_row['no_results'] ?? 0 ) ) ); ?></td>
								<td><?php echo esc_html( (string) ( $search_row['last_at'] ?? '' ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						<?php if ( empty( $metrics['no_result_searches'] ) ) : ?>
							<tr><td colspan="3" class="bsc-admin-dashboard__empty-row">No hay busquedas sin resultado en este periodo.</td></tr>
						<?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>
		</section>
		<?php endif; ?>

		<!-- Bottom panels -->
		<div class="bsc-admin-dashboard__panels">

			<!-- Recent orders -->
			<div class="bsc-admin-panel bsc-admin-dashboard__panel">
				<h2 class="bsc-admin-dashboard__panel-title">Últimos 5 pedidos</h2>
				<table class="wp-list-table widefat striped">
					<thead><tr><th>#</th><th>Cliente</th>
					<?php
					if ( $can_view_financials ) :
						?>
						<th>Total</th><?php endif; ?><th>Estado</th></tr></thead>
					<tbody>
					<?php foreach ($kpis['recent_orders'] as $ro) : ?>
					<tr>
						<td><a href="<?php echo esc_url( $ro['url'] ); ?>">#<?php echo esc_html( $ro['number'] ); ?></a></td>
						<td><?php echo esc_html( $ro['name'] ); ?></td>
						<?php if ( $can_view_financials ) : ?>
						<td><?php echo wp_kses_post( wc_price( $ro['total'] ) ); ?></td>
						<?php endif; ?>
						<td><?php echo esc_html( $ro['status'] ); ?></td>
					</tr>
					<?php endforeach; ?>
					<?php
					if (empty( $kpis['recent_orders'] )) :
						?>
						<tr><td colspan="<?php echo esc_attr( $can_view_financials ? 4 : 3 ); ?>" class="bsc-admin-dashboard__empty-row">Sin pedidos.</td></tr><?php endif; ?>
					</tbody>
				</table>
				<p class="bsc-admin-dashboard__panel-action"><a href="<?php echo esc_url( admin_url( 'admin.php?page=bsc-orders' ) ); ?>" class="button button-primary">Ver todos los pedidos</a></p>
			</div>

			<!-- Low stock alerts -->
			<div class="bsc-admin-panel bsc-admin-dashboard__panel">
				<h2 class="bsc-admin-dashboard__panel-title">Stock bodega bajo (< <?php echo esc_html( $kpis['low_threshold'] ); ?>)</h2>
				<?php if ( ! empty( $kpis['low_stock_ids'] ) ) : ?>
				<table class="wp-list-table widefat striped bsc-admin-dashboard__low-stock-table">
					<thead><tr><th>Producto</th><th>Stock bodega</th><th></th></tr></thead>
					<tbody>
					<?php
					foreach ($kpis['low_stock_ids'] as $pid) :
						$stock_b = (int) get_post_meta( $pid, '_stock_bodega', true );
						?>
					<tr>
						<td><?php echo esc_html( get_the_title( $pid ) ); ?></td>
						<td class="bsc-admin-dashboard__low-stock-value"><?php echo esc_html( $stock_b ); ?></td>
						<td><a href="<?php echo esc_url( admin_url( 'admin.php?page=bsc-product-edit&id=' . $pid ) ); ?>" class="button button-small">Editar</a></td>
					</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php else : ?>
				<p class="bsc-admin-dashboard__low-stock-ok">Todos los productos tienen stock suficiente.</p>
				<?php endif; ?>
			</div>

			<div class="bsc-admin-panel bsc-admin-dashboard__panel">
				<h2 class="bsc-admin-dashboard__panel-title">Accesos rapidos</h2>
				<?php if ( ! empty( $kpis['quick_links'] ) ) : ?>
					<div class="bsc-admin-dashboard__quick-links">
						<?php foreach ($kpis['quick_links'] as $quick_link) : ?>
							<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $quick_link['page'] ) ); ?>">
								<?php echo esc_html( $quick_link['label'] ); ?>
							</a>
						<?php endforeach; ?>
					</div>
				<?php else : ?>
					<p class="bsc-admin-dashboard__empty-row">No hay accesos disponibles para este rol.</p>
				<?php endif; ?>
			</div>
		</div>
	</div>
	<?php
}

// bsc_render_orders_page()  is defined in admin/bsc-orders-page.php
// bsc_render_products_page() is defined in admin/bsc-products-page.php  (BSC-062)
// bsc_render_reports_page() is defined in admin/bsc-reports-page.php
// bsc_render_product_edit_page() is defined in admin/bsc-product-edit-page.php (BSC-065)

// BSC-064: Settings page
function bsc_render_settings_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'No tienes permisos para ver esta página.', 'bsc-2-0' ) );
	}

	// Handle save
	$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

	if ( 'POST' === $request_method && isset( $_POST['bsc_settings_nonce'] ) ) {
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bsc_settings_nonce'] ) ), 'bsc_settings_action' ) ) {
			wp_die( esc_html__( 'Solicitud no válida.', 'bsc-2-0' ) );
		}

		if ( isset( $_POST['bsc_whatsapp_number'] ) && is_string( $_POST['bsc_whatsapp_number'] ) ) {
			$bsc_whatsapp_number = sanitize_text_field( wp_unslash( $_POST['bsc_whatsapp_number'] ) );
			update_option( 'bsc_whatsapp_number', preg_replace( '/[^0-9]/', '', $bsc_whatsapp_number ) );
		}
		if ( isset( $_POST['bsc_whatsapp_messages'] ) && is_array( $_POST['bsc_whatsapp_messages'] ) ) {
			update_option( 'bsc_whatsapp_messages', bsc_clean_whatsapp_messages( wp_unslash( $_POST['bsc_whatsapp_messages'] ) ) );
		}
		update_option( 'bsc_contact_email', sanitize_email( wp_unslash( $_POST['bsc_contact_email'] ?? '' ) ) );
		update_option( 'bsc_creator_email', sanitize_email( wp_unslash( $_POST['bsc_creator_email'] ?? '' ) ) );
		update_option( 'bsc_free_shipping_threshold', max( 0, intval( wp_unslash( $_POST['bsc_free_shipping_threshold'] ?? 300000 ) ) ) );
		$bogota_shipping_price = max( 0, intval( wp_unslash( $_POST['bsc_bogota_shipping_price'] ?? bsc_get_bogota_shipping_price() ) ) );
		$other_shipping_price  = max( 0, intval( wp_unslash( $_POST['bsc_other_shipping_price'] ?? bsc_get_other_shipping_price() ) ) );
		$island_shipping_price = max( 0, intval( wp_unslash( $_POST['bsc_san_andres_shipping_price'] ?? bsc_get_san_andres_shipping_price() ) ) );
		$shipping_price_changed = $bogota_shipping_price !== bsc_get_bogota_shipping_price()
			|| $other_shipping_price !== bsc_get_other_shipping_price()
			|| $island_shipping_price !== bsc_get_san_andres_shipping_price();
		update_option( 'bsc_bogota_shipping_price', $bogota_shipping_price );
		update_option( 'bsc_other_shipping_price', $other_shipping_price );
		update_option( 'bsc_san_andres_shipping_price', $island_shipping_price );
		if ( $shipping_price_changed && class_exists( 'WC_Cache_Helper' ) ) {
			WC_Cache_Helper::get_transient_version( 'shipping', true );
		}
		update_option( 'bsc_bogota_shipping_label', sanitize_text_field( wp_unslash( $_POST['bsc_bogota_shipping_label'] ?? 'Bogotá' ) ) );
		update_option( 'bsc_default_max_products_slider', max( 1, intval( wp_unslash( $_POST['bsc_default_max_products_slider'] ?? 5 ) ) ) );
		update_option( 'bsc_form_data_retention_days', max( 30, intval( wp_unslash( $_POST['bsc_form_data_retention_days'] ?? 730 ) ) ) );
		update_option( 'bsc_email_from_name', sanitize_text_field( wp_unslash( $_POST['bsc_email_from_name'] ?? 'Bubble Skin Care' ) ) );
		update_option( 'bsc_email_from_address', sanitize_email( wp_unslash( $_POST['bsc_email_from_address'] ?? '' ) ) );
		update_option( 'bsc_low_stock_threshold', max( 0, intval( wp_unslash( $_POST['bsc_low_stock_threshold'] ?? 3 ) ) ) );
		update_option( 'bsc_skin_guide_enabled', isset( $_POST['bsc_skin_guide_enabled'] ) ? 1 : 0 );
		update_option( 'bsc_stock_alerts_config', array(
			'enabled'     => isset( $_POST['bsc_stock_alerts_enabled'] ),
			'minimum'     => max( 0, intval( wp_unslash( $_POST['bsc_stock_alerts_minimum'] ?? 3 ) ) ),
			'window_days' => max( 1, min( 30, intval( wp_unslash( $_POST['bsc_stock_alerts_window'] ?? 7 ) ) ) ),
			'views'       => max( 1, intval( wp_unslash( $_POST['bsc_stock_alerts_views'] ?? 10 ) ) ),
			'failed'      => max( 1, intval( wp_unslash( $_POST['bsc_stock_alerts_failed'] ?? 1 ) ) ),
			'searches'    => max( 1, intval( wp_unslash( $_POST['bsc_stock_alerts_searches'] ?? 5 ) ) ),
			'owner'       => sanitize_text_field( wp_unslash( $_POST['bsc_stock_alerts_owner'] ?? 'Compras' ) ),
		) );
		update_option( 'bsc_reviews_enabled', isset( $_POST['bsc_reviews_enabled'] ) ? 1 : 0 );
		update_option( 'bsc_review_request_enabled', isset( $_POST['bsc_review_request_enabled'] ) ? 1 : 0 );
		update_option( 'bsc_review_request_days', max( 1, min( 60, intval( wp_unslash( $_POST['bsc_review_request_days'] ?? 7 ) ) ) ) );
		update_option( 'bsc_complementary_enabled', isset( $_POST['bsc_complementary_enabled'] ) ? 1 : 0 );
		update_option( 'bsc_stock_hint_threshold', max( 0, min( 50, intval( wp_unslash( $_POST['bsc_stock_hint_threshold'] ?? 3 ) ) ) ) );
		foreach ( array( 'bsc_delivery_days_bogota', 'bsc_delivery_days_national', 'bsc_delivery_days_san_andres' ) as $bsc_delivery_option ) {
			// Accept a number or a range such as 1-3; store the range with an en dash.
			$bsc_delivery_days = trim( sanitize_text_field( wp_unslash( $_POST[ $bsc_delivery_option ] ?? '' ) ) );
			$bsc_delivery_days = preg_match( '/^(\d{1,2})(?:\s*[-–a]\s*(\d{1,2}))?$/u', $bsc_delivery_days, $bsc_delivery_match )
				? $bsc_delivery_match[1] . ( isset( $bsc_delivery_match[2] ) ? '–' . $bsc_delivery_match[2] : '' )
				: '';
			update_option( $bsc_delivery_option, $bsc_delivery_days );
		}
		$bsc_dispatch_cutoff = sanitize_text_field( wp_unslash( $_POST['bsc_dispatch_cutoff'] ?? '' ) );
		update_option( 'bsc_dispatch_cutoff', preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $bsc_dispatch_cutoff ) ? $bsc_dispatch_cutoff : '' );
		// Dispatch calendar: dates without dispatch, one per line as AAAA-MM-DD. Empty by default.
		update_option( 'bsc_dispatch_holidays', function_exists( 'bsc_dispatch_holidays_from_text' ) ? implode( "\n", bsc_dispatch_holidays_from_text( sanitize_textarea_field( wp_unslash( $_POST['bsc_dispatch_holidays'] ?? '' ) ) ) ) : '' );
		update_option( 'bsc_offer_schedule_enabled', isset( $_POST['bsc_offer_schedule_enabled'] ) ? 1 : 0 );
		$parking_page_enabled = isset( $_POST['bsc_parking_page_enabled'] ) ? 1 : 0;
		update_option( 'bsc_parking_page_enabled', $parking_page_enabled );
		update_option( 'woocommerce_coming_soon', $parking_page_enabled ? 'yes' : 'no' );
		update_option( 'woocommerce_store_pages_only', 'no' );
		update_option( 'woocommerce_coming_soon_visibility', $parking_page_enabled ? 'coming-soon' : 'live' );
		$ga4_measurement_id = strtoupper( sanitize_text_field( wp_unslash( $_POST['bsc_ga4_measurement_id'] ?? '' ) ) );
		update_option( 'bsc_ga4_measurement_id', preg_match( '/^G-[A-Z0-9]+$/', $ga4_measurement_id ) ? $ga4_measurement_id : '' );
		update_option( 'bsc_measurement_gap_enabled', isset( $_POST['bsc_measurement_gap_enabled'] ) ? 1 : 0 );
		update_option( 'bsc_measurement_gap_tolerance', max( 0, min( 100, intval( wp_unslash( $_POST['bsc_measurement_gap_tolerance'] ?? 10 ) ) ) ) );
		update_option( 'bsc_measurement_gap_window_hours', max( 1, min( 72, intval( wp_unslash( $_POST['bsc_measurement_gap_window_hours'] ?? 24 ) ) ) ) );
		update_option( 'bsc_measurement_gap_min_sample', max( 1, intval( wp_unslash( $_POST['bsc_measurement_gap_min_sample'] ?? 5 ) ) ) );
		update_option( 'bsc_measurement_gap_owner', sanitize_text_field( wp_unslash( $_POST['bsc_measurement_gap_owner'] ?? '' ) ) );
		update_option( 'bsc_seo_default_title', sanitize_text_field( wp_unslash( $_POST['bsc_seo_default_title'] ?? '' ) ) );
		update_option( 'bsc_seo_default_description', sanitize_textarea_field( wp_unslash( $_POST['bsc_seo_default_description'] ?? '' ) ) );
		update_option( 'bsc_seo_default_image_url', esc_url_raw( wp_unslash( $_POST['bsc_seo_default_image_url'] ?? '' ) ) );
		update_option( 'bsc_seo_organization_name', sanitize_text_field( wp_unslash( $_POST['bsc_seo_organization_name'] ?? get_bloginfo( 'name' ) ) ) );
		update_option( 'bsc_seo_instagram_url', esc_url_raw( wp_unslash( $_POST['bsc_seo_instagram_url'] ?? '' ) ) );
		update_option( 'bsc_seo_tiktok_url', esc_url_raw( wp_unslash( $_POST['bsc_seo_tiktok_url'] ?? '' ) ) );
		update_option( 'bsc_merchant_feed_enabled', isset( $_POST['bsc_merchant_feed_enabled'] ) ? 1 : 0 );
		update_option( 'bsc_meta_catalog_enabled', isset( $_POST['bsc_meta_catalog_enabled'] ) ? 1 : 0 );
		update_option( 'bsc_metrics_retention_days', max( 30, min( 365, intval( wp_unslash( $_POST['bsc_metrics_retention_days'] ?? 120 ) ) ) ) );
		update_option( 'bsc_abandoned_cart_enabled', isset( $_POST['bsc_abandoned_cart_enabled'] ) ? 1 : 0 );
		$bsc_routes_were_on = (int) get_option( 'bsc_growth_routes_enabled', 0 );
		update_option( 'bsc_growth_routes_enabled', isset( $_POST['bsc_growth_routes_enabled'] ) ? 1 : 0 );
		update_option( 'bsc_growth_routes_notify_enabled', isset( $_POST['bsc_growth_routes_notify_enabled'] ) ? 1 : 0 );
		update_option( 'bsc_growth_routes_kit_max_price', max( 0, intval( wp_unslash( $_POST['bsc_growth_routes_kit_max_price'] ?? 150000 ) ) ) );
		update_option( 'bsc_growth_routes_product_limit', max( 1, min( 24, intval( wp_unslash( $_POST['bsc_growth_routes_product_limit'] ?? 12 ) ) ) ) );
		foreach ( array( 'bsc_growth_route_protectores_solares_terms', 'bsc_growth_route_piel_grasa_terms' ) as $bsc_route_option ) {
			update_option( $bsc_route_option, sanitize_text_field( wp_unslash( $_POST[ $bsc_route_option ] ?? '' ) ) );
		}
		if ( ! $bsc_routes_were_on && isset( $_POST['bsc_growth_routes_enabled'] ) ) {
			delete_option( 'bsc_growth_routes_rewrite' );
		}
		update_option( 'bsc_abandoned_cart_delay_hours', max( 1, intval( wp_unslash( $_POST['bsc_abandoned_cart_delay_hours'] ?? 4 ) ) ) );
		update_option( 'bsc_first_purchase_offer_enabled', isset( $_POST['bsc_first_purchase_offer_enabled'] ) ? 1 : 0 );
		update_option( 'bsc_repurchase_simulation_enabled', isset( $_POST['bsc_repurchase_simulation_enabled'] ) ? 1 : 0 );
		$gemini_api_key = isset( $_POST['bsc_gemini_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['bsc_gemini_api_key'] ) ) : '';
		if ( '' !== $gemini_api_key ) {
			update_option( 'bsc_gemini_api_key', $gemini_api_key, false );
		}
		if ( isset( $_POST['bsc_gemini_api_key_clear'] ) ) {
			delete_option( 'bsc_gemini_api_key' );
		}
		update_option( 'bsc_gemini_skin_model', sanitize_text_field( wp_unslash( $_POST['bsc_gemini_skin_model'] ?? 'gemini-3.5-flash' ) ), false );
		update_option( 'bsc_gemini_image_model', sanitize_text_field( wp_unslash( $_POST['bsc_gemini_image_model'] ?? 'gemini-2.5-flash-image' ) ), false );
		update_option( 'bsc_gemini_generate_after_image', isset( $_POST['bsc_gemini_generate_after_image'] ) ? 1 : 0, false );

		echo '<div class="notice notice-success is-dismissible"><p>✓ Configuración guardada.</p></div>';
	}

	$parking_page_enabled = function_exists( 'bsc_is_parking_page_enabled' ) ? bsc_is_parking_page_enabled() : false;
	?>
	<div class="wrap">
		<h1>Configuración BSC</h1>
		<form method="post">
			<?php wp_nonce_field( 'bsc_settings_action', 'bsc_settings_nonce' ); ?>
			<table class="form-table">
				<tr><th colspan="2"><h2 class="bsc-admin-settings__section-title">General</h2></th></tr>
				<tr>
					<th><label for="bsc_whatsapp_number">Número de WhatsApp</label></th>
					<td>
						<input type="text" id="bsc_whatsapp_number" name="bsc_whatsapp_number"
							value="<?php echo esc_attr( bsc_get_whatsapp_number() ); ?>"
							class="regular-text" inputmode="numeric">
						<p class="description">Escribe solo números, con el código de país.</p>
					</td>
				</tr>
				<?php
				$whatsapp_labels = array(
					'general' => 'WhatsApp de portada y páginas generales',
					'product' => 'WhatsApp de la ficha de producto',
					'support' => 'WhatsApp de soporte y contacto',
				);
				$whatsapp_messages = bsc_get_whatsapp_messages();
				foreach ( $whatsapp_labels as $context => $label ) :
					?>
					<tr>
						<th><label for="bsc_whatsapp_<?php echo esc_attr( $context ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td>
							<textarea id="bsc_whatsapp_<?php echo esc_attr( $context ); ?>" name="bsc_whatsapp_messages[<?php echo esc_attr( $context ); ?>]" rows="2" class="large-text"><?php echo esc_textarea( $whatsapp_messages[ $context ] ); ?></textarea>
							<p class="description">Deja el campo vacío y guarda para recuperar el mensaje original.</p>
						</td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th><label for="bsc_contact_email">Email de contacto</label></th>
					<td>
						<input type="email" id="bsc_contact_email" name="bsc_contact_email"
							value="<?php echo esc_attr( get_option( 'bsc_contact_email', defined( 'BSC_CONTACT_EMAIL' ) ? BSC_CONTACT_EMAIL : '' ) ); ?>"
							class="regular-text">
					</td>
				</tr>
				<tr>
					<th><label for="bsc_creator_email">Email Bubble Creators</label></th>
					<td>
						<input type="email" id="bsc_creator_email" name="bsc_creator_email"
							value="<?php echo esc_attr( get_option( 'bsc_creator_email', defined( 'BSC_CREATOR_EMAIL' ) ? BSC_CREATOR_EMAIL : '' ) ); ?>"
							class="regular-text">
						<p class="description">Destino exclusivo para solicitudes de Bubble Creators.</p>
					</td>
				</tr>

				<tr><th colspan="2"><h2 class="bsc-admin-settings__section-title bsc-admin-settings__section-title--spaced">Tienda</h2></th></tr>
				<tr>
					<th>Pagina de parqueo</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_parking_page_enabled" value="1" <?php checked( $parking_page_enabled, true ); ?>>
							Mostrar pagina de parqueo a visitantes.
						</label>
						<p class="description">Cuando esta desactivada, produccion queda navegable para clientes. Administradores y Shop Managers pueden entrar aunque este activa.</p>
					</td>
				</tr>
				<tr>
					<th>Ofertas programadas</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_offer_schedule_enabled" value="1" <?php checked( (bool) get_option( 'bsc_offer_schedule_enabled', 0 ) ); ?>>
							Ofertas con fecha programada (pendiente de aprobación de la dueña)
						</label>
						<p class="description">Permite fijar el inicio (hora de Bogotá) de las diapositivas del home y de los cupones, con sugerencias del calendario comercial. La fecha de fin de una diapositiva se respeta siempre: apagado, una promoción vencida igual sale sola de la portada.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_free_shipping_threshold">Umbral de envío gratis (COP)</label></th>
					<td>
						<input type="number" id="bsc_free_shipping_threshold" name="bsc_free_shipping_threshold"
							value="<?php echo esc_attr( get_option( 'bsc_free_shipping_threshold', 300000 ) ); ?>"
							class="regular-text" min="0" step="1000">
						<p class="description">Se oculta el envío gratis si el subtotal (después de descuento) es menor a este valor.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_bogota_shipping_label">Label tarifa Bogotá</label></th>
					<td>
						<input type="text" id="bsc_bogota_shipping_label" name="bsc_bogota_shipping_label"
							value="<?php echo esc_attr( get_option( 'bsc_bogota_shipping_label', 'Bogotá' ) ); ?>"
							class="regular-text">
						<p class="description">Texto que identifica la tarifa de Bogotá en WooCommerce Envíos (debe coincidir con el label de la zona).</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_bogota_shipping_price">Tarifa Bogotá/Cundinamarca (COP)</label></th>
					<td>
						<input type="number" id="bsc_bogota_shipping_price" name="bsc_bogota_shipping_price"
							value="<?php echo esc_attr( bsc_get_bogota_shipping_price() ); ?>"
							class="regular-text" min="0" step="1000">
						<p class="description">Valor aplicado en checkout para pedidos de Bogotá y Cundinamarca.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_other_shipping_price">Tarifa resto del país (COP)</label></th>
					<td>
						<input type="number" id="bsc_other_shipping_price" name="bsc_other_shipping_price"
							value="<?php echo esc_attr( bsc_get_other_shipping_price() ); ?>"
							class="regular-text" min="0" step="1000">
						<p class="description">Excluye Bogotá, Cundinamarca y San Andrés y Providencia.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_san_andres_shipping_price">Tarifa San Andrés y Providencia (COP)</label></th>
					<td>
						<input type="number" id="bsc_san_andres_shipping_price" name="bsc_san_andres_shipping_price"
							value="<?php echo esc_attr( bsc_get_san_andres_shipping_price() ); ?>"
							class="regular-text" min="0" step="1000">
					</td>
				</tr>
				<tr>
					<th><label for="bsc_default_max_products_slider">Productos por slider</label></th>
					<td>
						<input type="number" id="bsc_default_max_products_slider" name="bsc_default_max_products_slider"
							value="<?php echo esc_attr( get_option( 'bsc_default_max_products_slider', 5 ) ); ?>"
							class="small-text" min="1" max="20">
					</td>
				</tr>
				<tr>
					<th><label for="bsc_form_data_retention_days">Retencion datos formularios (dias)</label></th>
					<td>
						<input type="number" id="bsc_form_data_retention_days" name="bsc_form_data_retention_days"
							value="<?php echo esc_attr( function_exists( 'bsc_privacy_get_form_retention_days' ) ? bsc_privacy_get_form_retention_days() : 730 ); ?>"
							class="small-text" min="30" step="30">
						<p class="description">Aplica a mensajes de Contacto, leads de Newsletter y Bubble Creators guardados en el panel.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_low_stock_threshold">Umbral de stock bajo</label></th>
					<td>
						<input type="number" id="bsc_low_stock_threshold" name="bsc_low_stock_threshold"
							value="<?php echo esc_attr( get_option( 'bsc_low_stock_threshold', 3 ) ); ?>"
							class="small-text" min="0">
						<p class="description">Productos con stock bodega menor a este valor aparecen como alerta en el Dashboard.</p>
					</td>
				</tr>

				<tr><th colspan="2"><h2 class="bsc-admin-settings__section-title bsc-admin-settings__section-title--spaced">Ficha de producto</h2></th></tr>
				<tr>
					<th>Guía de piel</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_skin_guide_enabled" value="1" <?php checked( (bool) get_option( 'bsc_skin_guide_enabled', 0 ) ); ?>>
						Activar el shortcode [bsc_guia_piel].
						</label>
						<p class="description">Recorrido opcional por tipo de piel, necesidad y presupuesto. No guarda respuestas. Apagado, el shortcode no muestra nada. Pega [bsc_guia_piel] en una página para publicarlo.</p>
					</td>
				</tr>
				<tr>
					<th>Complétalo con</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_complementary_enabled" value="1" <?php checked( (bool) get_option( 'bsc_complementary_enabled', 0 ) ); ?>>
							Sugerir 2 a 4 productos complementarios en la ficha y en la bolsa.
						</label>
						<p class="description">Solo muestra productos disponibles que elegiste en el archivo inc/product/complement-rules.php. Cada uno se añade con un toque y se puede quitar. Apagado, la tienda no muestra el bloque.</p>
					</td>
				</tr>
				<tr>
					<th>Reseñas y estrellas</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_reviews_enabled" value="1" <?php checked( (bool) get_option( 'bsc_reviews_enabled', 0 ) ); ?>>
							Mostrar opiniones y corazones de valoración en la tienda.
						</label>
						<p class="description">Solo pueden opinar quienes compraron el producto y cada opinión espera tu aprobación en Comentarios. Apagado, la tienda no muestra formularios ni valoraciones.</p>
					</td>
				</tr>
				<tr>
					<th>Pedir reseña después de la entrega</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_review_request_enabled" value="1" <?php checked( (bool) get_option( 'bsc_review_request_enabled', 0 ) ); ?>>
							Pedir reseña después de la entrega (pendiente de aprobación de la dueña).
						</label>
						<p>
							<input type="number" id="bsc_review_request_days" name="bsc_review_request_days" value="<?php echo esc_attr( (string) ( function_exists( 'bsc_review_request_days' ) ? bsc_review_request_days() : 7 ) ); ?>" class="small-text" min="1" max="60">
							días después de la entrega
						</p>
						<p class="description">Un solo correo por pedido, con el enlace a la opinión de cada producto. Solo sale si las reseñas están activadas, el pedido sigue entregado y la cliente autorizó mensajes; nunca a pedidos cancelados o reembolsados. Apagado, no se programa nada.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_stock_hint_threshold">Mostrar «Quedan N» desde</label></th>
					<td>
						<input type="number" id="bsc_stock_hint_threshold" name="bsc_stock_hint_threshold"
							value="<?php echo esc_attr( function_exists( 'bsc_product_stock_hint_threshold' ) ? bsc_product_stock_hint_threshold() : 3 ); ?>"
							class="small-text" min="0" max="50">
						<p class="description">Con esta cantidad o menos la ficha dice cuántas unidades quedan. 0 lo desactiva.</p>
					</td>
				</tr>
				<tr>
					<th>Tiempo de entrega (días hábiles)</th>
					<td>
						<?php foreach ( array( 'bsc_delivery_days_bogota' => 'Bogotá y Cundinamarca', 'bsc_delivery_days_national' => 'Resto del país', 'bsc_delivery_days_san_andres' => 'San Andrés y Providencia' ) as $bsc_delivery_option => $bsc_delivery_zone ) : ?>
							<p>
								<label for="<?php echo esc_attr( $bsc_delivery_option ); ?>"><?php echo esc_html( $bsc_delivery_zone ); ?></label><br>
								<input type="text" id="<?php echo esc_attr( $bsc_delivery_option ); ?>" name="<?php echo esc_attr( $bsc_delivery_option ); ?>"
									value="<?php echo esc_attr( get_option( $bsc_delivery_option, '' ) ); ?>" class="small-text" placeholder="1-3" inputmode="numeric">
							</p>
						<?php endforeach; ?>
						<p class="description">Escribe un número o un rango, por ejemplo 1-3. Vacío no muestra la zona; si todas están vacías la ficha no promete plazos.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_dispatch_cutoff">Hora de corte de despacho</label></th>
					<td>
						<input type="time" id="bsc_dispatch_cutoff" name="bsc_dispatch_cutoff" value="<?php echo esc_attr( get_option( 'bsc_dispatch_cutoff', '' ) ); ?>">
						<p class="description">Pagos antes de esta hora en día hábil salen el mismo día. Vacío no muestra el aviso.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_dispatch_holidays">Días sin despacho</label></th>
					<td>
						<textarea id="bsc_dispatch_holidays" name="bsc_dispatch_holidays" rows="3" class="regular-text" placeholder="2027-01-11"><?php echo esc_textarea( (string) get_option( 'bsc_dispatch_holidays', '' ) ); ?></textarea>
						<p class="description">Festivos o cierres, una fecha por línea (AAAA-MM-DD). Sábados y domingos nunca cuentan. El cotizador de la ficha cuenta los días hábiles desde el despacho: el mismo día si se paga antes de la hora de corte y, sin hora de corte, el siguiente día hábil. Sin plazo para la zona no muestra fecha.</p>
					</td>
				</tr>

				<tr><th colspan="2"><h2 class="bsc-admin-settings__section-title bsc-admin-settings__section-title--spaced">Conversion y analitica</h2></th></tr>
				<tr>
					<th><label for="bsc_seo_default_title">SEO title fallback</label></th>
					<td>
						<input type="text" id="bsc_seo_default_title" name="bsc_seo_default_title"
							value="<?php echo esc_attr( get_option( 'bsc_seo_default_title', get_bloginfo( 'name' ) ) ); ?>"
							class="regular-text">
						<p class="description">Titulo usado en home/Open Graph cuando una pagina no tiene SEO propio.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_seo_default_description">SEO description fallback</label></th>
					<td>
						<textarea id="bsc_seo_default_description" name="bsc_seo_default_description" class="large-text" rows="3"><?php echo esc_textarea( get_option( 'bsc_seo_default_description', get_bloginfo( 'description' ) ) ); ?></textarea>
						<p class="description">Descripcion base para home, redes y paginas sin meta description especifica.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_seo_default_image_url">SEO imagen social fallback</label></th>
					<td>
						<input type="url" id="bsc_seo_default_image_url" name="bsc_seo_default_image_url"
							value="<?php echo esc_attr( get_option( 'bsc_seo_default_image_url', '' ) ); ?>"
							class="regular-text">
						<p class="description">Imagen absoluta para Open Graph/Twitter cuando la pagina o categoria no tenga imagen propia.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_seo_organization_name">Organizacion schema</label></th>
					<td>
						<input type="text" id="bsc_seo_organization_name" name="bsc_seo_organization_name"
							value="<?php echo esc_attr( get_option( 'bsc_seo_organization_name', get_bloginfo( 'name' ) ) ); ?>"
							class="regular-text">
						<p class="description">Nombre usado en Organization JSON-LD.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_seo_instagram_url">Instagram URL</label></th>
					<td>
						<input type="url" id="bsc_seo_instagram_url" name="bsc_seo_instagram_url"
							value="<?php echo esc_attr( get_option( 'bsc_seo_instagram_url', '' ) ); ?>"
							class="regular-text">
					</td>
				</tr>
				<tr>
					<th><label for="bsc_seo_tiktok_url">TikTok URL</label></th>
					<td>
						<input type="url" id="bsc_seo_tiktok_url" name="bsc_seo_tiktok_url"
							value="<?php echo esc_attr( get_option( 'bsc_seo_tiktok_url', '' ) ); ?>"
							class="regular-text">
					</td>
				</tr>
				<tr>
					<th><label for="bsc_ga4_measurement_id">GA4 Measurement ID</label></th>
					<td>
						<input type="text" id="bsc_ga4_measurement_id" name="bsc_ga4_measurement_id"
							value="<?php echo esc_attr( get_option( 'bsc_ga4_measurement_id', '' ) ); ?>"
							class="regular-text" placeholder="G-XXXXXXXXXX">
						<p class="description">Si se deja vacío, los eventos quedan disponibles en dataLayer para GTM.</p>
						<p class="description"><?php echo bsc_ga4_api_secret() !== '' ? 'Envío de pagos y reembolsos al servidor de GA4 configurado.' : 'Define BSC_GA4_API_SECRET en el servidor para enviar pagos y reembolsos mediante Measurement Protocol.'; ?></p>
					</td>
				</tr>
				<tr>
					<th>Alerta de medición</th>
					<td>
						<label><input type="checkbox" name="bsc_measurement_gap_enabled" value="1" <?php checked( (int) get_option( 'bsc_measurement_gap_enabled', 0 ), 1 ); ?>> Mostrar la conciliación diaria de compras con GA4 y Meta en Conversión.</label>
						<p>
							<label for="bsc_measurement_gap_tolerance">Tolerancia (%)</label> <input type="number" id="bsc_measurement_gap_tolerance" name="bsc_measurement_gap_tolerance" min="0" max="100" value="<?php echo esc_attr( get_option( 'bsc_measurement_gap_tolerance', 10 ) ); ?>" class="small-text">
							<label for="bsc_measurement_gap_window_hours">Ventana de espera (h)</label> <input type="number" id="bsc_measurement_gap_window_hours" name="bsc_measurement_gap_window_hours" min="1" max="72" value="<?php echo esc_attr( get_option( 'bsc_measurement_gap_window_hours', 24 ) ); ?>" class="small-text">
							<label for="bsc_measurement_gap_min_sample">Muestra mínima (pedidos)</label> <input type="number" id="bsc_measurement_gap_min_sample" name="bsc_measurement_gap_min_sample" min="1" value="<?php echo esc_attr( get_option( 'bsc_measurement_gap_min_sample', 5 ) ); ?>" class="small-text">
						</p>
						<p><label for="bsc_measurement_gap_owner">Responsable</label> <input type="text" id="bsc_measurement_gap_owner" name="bsc_measurement_gap_owner" value="<?php echo esc_attr( get_option( 'bsc_measurement_gap_owner', '' ) ); ?>" class="regular-text"></p>
						<p class="description">Apagada por defecto. Compara por día y por proveedor, sin sumar GA4 con Meta y sin reenviar eventos.</p>
					</td>
				</tr>
				<tr>
					<th>Google Merchant Center</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_merchant_feed_enabled" value="1" <?php checked( (int) get_option( 'bsc_merchant_feed_enabled', 1 ), 1 ); ?>>
							Publicar feed XML de productos para Merchant Center.
						</label>
						<p class="description">
							URL del feed:
							<code><?php echo esc_html( function_exists( 'bsc_merchant_center_feed_url' ) ? bsc_merchant_center_feed_url() : home_url( '/?feed=bsc-google-merchant' ) ); ?></code>
						</p>
						<p class="description">
							La marca se toma de la categoría de marca, de Marcas de WooCommerce o del atributo de marca de cada producto. Si falta, revisa la ficha antes de anunciarlo.
						</p>
					</td>
				</tr>
				<tr>
					<th>Catálogo para Meta e Instagram</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_meta_catalog_enabled" value="1" <?php checked( (int) get_option( 'bsc_meta_catalog_enabled', 0 ), 1 ); ?>>
							Publicar el catálogo de productos para Meta (Facebook e Instagram).
						</label>
						<p class="description">
							URL del catálogo:
							<code><?php echo esc_html( function_exists( 'bsc_meta_catalog_feed_url' ) ? bsc_meta_catalog_feed_url() : home_url( '/?feed=bsc-meta-catalog' ) ); ?></code>
						</p>
						<p class="description">
							Usa los mismos productos, identificadores y reglas que el feed de Google. Desactivado devuelve error 404. No se envía nada a Meta: pega la URL en Commerce Manager.
						</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_metrics_retention_days">Retencion metricas ecommerce</label></th>
					<td>
						<input type="number" id="bsc_metrics_retention_days" name="bsc_metrics_retention_days"
							value="<?php echo esc_attr( (string) get_option( 'bsc_metrics_retention_days', 120 ) ); ?>"
							class="small-text" min="30" max="365" step="30">
						<p class="description">Dias que se conservan vistas, add-to-cart y busquedas internas para el dashboard.</p>
					</td>
				</tr>
				<tr>
					<th>Alertas de stock</th>
					<td>
						<?php $bsc_sa = function_exists( 'bsc_stock_alerts_config' ) ? bsc_stock_alerts_config() : array( 'enabled' => false, 'minimum' => 3, 'window_days' => 7, 'views' => 10, 'failed' => 1, 'searches' => 5, 'owner' => 'Compras' ); ?>
						<label>
							<input type="checkbox" name="bsc_stock_alerts_enabled" value="1" <?php checked( $bsc_sa['enabled'] ); ?>>
							Revisar el stock dos veces al día y avisar solo al equipo (Informes → Alertas de stock).
						</label>
						<p class="description">No envía mensajes a clientes ni crea órdenes de compra.</p>
						<p>Mínimo de unidades: <input type="number" min="0" name="bsc_stock_alerts_minimum" value="<?php echo esc_attr( (string) $bsc_sa['minimum'] ); ?>" class="small-text">
						Ventana en días: <input type="number" min="1" max="30" name="bsc_stock_alerts_window" value="<?php echo esc_attr( (string) $bsc_sa['window_days'] ); ?>" class="small-text">
						Vistas para marcar demanda: <input type="number" min="1" name="bsc_stock_alerts_views" value="<?php echo esc_attr( (string) $bsc_sa['views'] ); ?>" class="small-text">
						Intentos rechazados: <input type="number" min="1" name="bsc_stock_alerts_failed" value="<?php echo esc_attr( (string) $bsc_sa['failed'] ); ?>" class="small-text">
						Búsquedas sin resultado: <input type="number" min="1" name="bsc_stock_alerts_searches" value="<?php echo esc_attr( (string) $bsc_sa['searches'] ); ?>" class="small-text">
						Responsable: <input type="text" name="bsc_stock_alerts_owner" value="<?php echo esc_attr( $bsc_sa['owner'] ); ?>" class="regular-text"></p>
					</td>
				</tr>
				<tr>
					<th>Carrito abandonado</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_abandoned_cart_enabled" value="1" <?php checked( (int) get_option( 'bsc_abandoned_cart_enabled', 1 ), 1 ); ?>>
							Permitir un recordatorio por correo para cuentas con autorización comprobada.
						</label>
						<p class="description">
							<?php if ( ! function_exists( 'bsc_abandoned_cart_has_provider' ) || ! bsc_abandoned_cart_has_provider() ) : ?>
								Solo se conserva la bolsa en la sesión. Para activar los recordatorios falta conectar la verificación de permisos y el control de contactos con el chat.
							<?php else : ?>
								Se comprueba el permiso al guardar y antes de enviar. Escribir un correo al pagar no activa recordatorios.
							<?php endif; ?>
						</p>
						<p class="bsc-admin-followup__inline-setting">
							<input type="number" min="1" step="1" name="bsc_abandoned_cart_delay_hours"
								value="<?php echo esc_attr( (string) get_option( 'bsc_abandoned_cart_delay_hours', 4 ) ); ?>"
								class="small-text">
							horas después de la última actividad
						</p>
					</td>
				</tr>

				<tr><th colspan="2"><h2 class="bsc-admin-settings__section-title bsc-admin-settings__section-title--spaced">Rutas de alta intención</h2></th></tr>
				<tr>
					<th>Publicar rutas</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_growth_routes_enabled" value="1" <?php checked( (int) get_option( 'bsc_growth_routes_enabled', 0 ), 1 ); ?>>
							Abrir /ruta/protectores-solares/ y /ruta/piel-grasa/ al público.
						</label>
						<p class="description">Mientras esté apagado, las rutas responden "no encontrada" y no se indexan.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_growth_route_protectores_solares_terms">Protectores: categorías o etiquetas</label></th>
					<td>
						<input type="text" id="bsc_growth_route_protectores_solares_terms" name="bsc_growth_route_protectores_solares_terms" class="regular-text"
							value="<?php echo esc_attr( implode( ', ', BSC_Growth_Intent_Routes::term_slugs( 'protectores-solares' ) ) ); ?>">
						<p class="description">Slugs separados por coma. Solo se muestran productos con stock.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_growth_route_piel_grasa_terms">Piel grasa: categorías o etiquetas</label></th>
					<td>
						<input type="text" id="bsc_growth_route_piel_grasa_terms" name="bsc_growth_route_piel_grasa_terms" class="regular-text"
							value="<?php echo esc_attr( implode( ', ', BSC_Growth_Intent_Routes::term_slugs( 'piel-grasa' ) ) ); ?>">
					</td>
				</tr>
				<tr>
					<th><label for="bsc_growth_routes_kit_max_price">Tope de kits (COP)</label></th>
					<td>
						<input type="number" id="bsc_growth_routes_kit_max_price" name="bsc_growth_routes_kit_max_price" class="regular-text" min="0" step="1000"
							value="<?php echo esc_attr( (string) BSC_Growth_Intent_Routes::kit_max_price() ); ?>">
						<p class="description">Los kits salen de Rutinas BSC con la necesidad "protector-solar" o "piel-grasa". Se muestran si todos sus productos tienen stock y suman menos que este valor.</p>
					</td>
				</tr>
				<tr>
					<th>Aviso de reposición en rutas</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_growth_routes_notify_enabled" value="1" <?php checked( (int) get_option( 'bsc_growth_routes_notify_enabled', 0 ), 1 ); ?>>
							Ofrecer "Avísame cuando vuelva" por WhatsApp en los agotados.
						</label>
						<p class="description">Actívalo solo si alguien del equipo responde esos avisos. Apagado, la ruta dice que no hay aviso automático y ofrece preguntar por WhatsApp.</p>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_growth_routes_product_limit">Productos por ruta</label></th>
					<td>
						<input type="number" id="bsc_growth_routes_product_limit" name="bsc_growth_routes_product_limit" class="small-text" min="1" max="24"
							value="<?php echo esc_attr( (string) BSC_Growth_Intent_Routes::product_limit() ); ?>">
					</td>
				</tr>

				<tr>
					<th>Simulación de recompra</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_repurchase_simulation_enabled" value="1" <?php checked( (int) get_option( 'bsc_repurchase_simulation_enabled', 0 ), 1 ); ?>>
							Mostrar en Informes la pestaña «Recompra (simulación)».
						</label>
						<p class="description">Solo lectura y con cifras agregadas: no envía mensajes ni programa contactos. Contactar clientes exige permiso verificable y textos aprobados.</p>
					</td>
				</tr>

				<tr>
					<th>Descuento de primera compra (pendiente de aprobación de la dueña)</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_first_purchase_offer_enabled" value="1" <?php checked( (int) get_option( 'bsc_first_purchase_offer_enabled', 0 ), 1 ); ?>>
							Mostrar la invitación y entregar el cupón al inscribirse en la Newsletter.
						</label>
						<p class="description">Apagado por defecto: no se muestra nada ni se crea ningún cupón. Porcentaje, tope y vigencia se editan en inc/first-purchase-offer-config.php.</p>
					</td>
				</tr>

				<tr>
					<th colspan="2"><h2 class="bsc-admin-settings__section-title bsc-admin-settings__section-title--spaced">AI Skin Quiz</h2></th>
				</tr>
				<tr>
					<th><label for="bsc_gemini_api_key">Gemini API key</label></th>
					<td>
						<input type="password" id="bsc_gemini_api_key" name="bsc_gemini_api_key" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo get_option( 'bsc_gemini_api_key', '' ) ? esc_attr( 'Configurada' ) : esc_attr( 'Sin configurar' ); ?>">
						<p class="description">Tambien se puede definir con la constante <code>BSC_GEMINI_API_KEY</code> o la variable de entorno <code>GEMINI_API_KEY</code>.</p>
						<?php if ( get_option( 'bsc_gemini_api_key', '' ) ) : ?>
							<label>
								<input type="checkbox" name="bsc_gemini_api_key_clear" value="1">
								Borrar API key guardada en WordPress.
							</label>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th><label for="bsc_gemini_skin_model">Modelo analisis piel</label></th>
					<td>
						<input type="text" id="bsc_gemini_skin_model" name="bsc_gemini_skin_model"
							value="<?php echo esc_attr( get_option( 'bsc_gemini_skin_model', 'gemini-3.5-flash' ) ); ?>"
							class="regular-text">
					</td>
				</tr>
				<tr>
					<th><label for="bsc_gemini_image_model">Modelo imagen after</label></th>
					<td>
						<input type="text" id="bsc_gemini_image_model" name="bsc_gemini_image_model"
							value="<?php echo esc_attr( get_option( 'bsc_gemini_image_model', 'gemini-2.5-flash-image' ) ); ?>"
							class="regular-text">
						<p class="description">Gemini procesa imagen como input base64 y puede devolver una simulacion before/after.</p>
					</td>
				</tr>
				<tr>
					<th>After visual</th>
					<td>
						<label>
							<input type="checkbox" name="bsc_gemini_generate_after_image" value="1" <?php checked( (int) get_option( 'bsc_gemini_generate_after_image', 1 ), 1 ); ?>>
							Generar simulacion visual AI para el slider.
						</label>
					</td>
				</tr>

				<tr><th colspan="2"><h2 class="bsc-admin-settings__section-title bsc-admin-settings__section-title--spaced">Emails BSC</h2></th></tr>
				<tr>
					<th><label for="bsc_email_from_name">Nombre del remitente</label></th>
					<td>
						<input type="text" id="bsc_email_from_name" name="bsc_email_from_name"
							value="<?php echo esc_attr( get_option( 'bsc_email_from_name', 'Bubble Skin Care' ) ); ?>"
							class="regular-text">
					</td>
				</tr>
				<tr>
					<th><label for="bsc_email_from_address">Email del remitente</label></th>
					<td>
						<input type="email" id="bsc_email_from_address" name="bsc_email_from_address"
							value="<?php echo esc_attr( get_option( 'bsc_email_from_address', '' ) ); ?>"
							class="regular-text">
					</td>
				</tr>
			</table>

			<?php submit_button( 'Guardar configuración' ); ?>
		</form>
	</div>
	<?php
}
