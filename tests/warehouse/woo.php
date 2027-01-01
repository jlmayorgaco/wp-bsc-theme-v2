<?php
/** Optional integration with the local WP/WC libraries. Never load wp-config.php or the active site. */
declare(strict_types=1);

use BSC\Warehouse\{Command,Database,Report};
use Automattic\WooCommerce\Utilities\OrderUtil;

$temp = getenv( 'BSC_DW_WP_TEMP' );
if ( PHP_SAPI !== 'cli' || getenv( 'BSC_DW_HOST' ) !== '127.0.0.1' || getenv( 'BSC_DW_DB' ) !== 'bsc_dw_test'
	|| !getenv( 'BSC_DW_WP_PASSWORD' ) || !$temp || !preg_match( '/^bsc-dw-test-[a-f0-9]{32}$/D', basename( $temp ) ) ) {
	throw new RuntimeException( 'Solo laboratorio' );
}
$stage = $argv[1] ?? '';
$theme = dirname( __DIR__, 2 );
define( 'ABSPATH', str_replace( '\\', '/', dirname( $theme, 3 ) ) . '/' );
define( 'DB_NAME', 'wp_lab' );
define( 'DB_USER', 'wp_lab' );
define( 'DB_PASSWORD', getenv( 'BSC_DW_WP_PASSWORD' ) );
define( 'DB_HOST', '127.0.0.1:' . (int) getenv( 'BSC_DW_PORT' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_INSTALLING', 'install' === $stage );
define( 'WP_CONTENT_DIR', str_replace( '\\', '/', $temp ) );
define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
define( 'DISABLE_WP_CRON', true );
define( 'DISALLOW_FILE_MODS', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_USE_THEMES', false );
define( 'WP_HOME', 'http://bsc.invalid' );
define( 'WP_SITEURL', WP_HOME );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_DEBUG_DISPLAY', true );
$table_prefix = 'lab_';
$_SERVER['HTTP_HOST'] = 'bsc.invalid';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
if ( 'install' === $stage ) {
	mkdir( WP_CONTENT_DIR . '/mu-plugins' );
	mkdir( WP_CONTENT_DIR . '/themes' );
	file_put_contents( WP_CONTENT_DIR . '/mu-plugins/block.php', <<<'PHP'
<?php
add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'flush_rewrite_rules_hard', '__return_false', PHP_INT_MAX );
add_action( 'init', static function () {
	if ( class_exists( 'WC_Install' ) && !get_option( 'woocommerce_version' ) ) {
		if ( '1' === getenv( 'BSC_DW_WP_HPOS' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		}
		WC_Install::install();
	}
}, -100 );
PHP );
}
require ABSPATH . 'wp-settings.php';
if ( 'install' === $stage ) {
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	make_db_current_silent();
	populate_options();
	populate_roles();
	wp_cache_flush();
	update_option( 'timezone_string', 'America/Bogota' );
	update_option( 'woocommerce_currency', 'COP' );
	update_option( 'woocommerce_custom_orders_table_enabled', '1' === getenv( 'BSC_DW_WP_HPOS' ) ? 'yes' : 'no' );
	update_option( 'active_plugins', [ 'woocommerce/woocommerce.php' ] );
	$user = wp_insert_user( [ 'user_login' => 'fixture', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ] );
	if ( is_wp_error( $user ) ) {
		throw new RuntimeException( 'Instalación fallida' );
	}
	exit;
}
if ( !class_exists( 'WC_Install' ) ) {
	throw new RuntimeException( 'Se necesita WooCommerce local' );
}
$operator = wp_set_current_user( 1 );
$operator->add_cap( 'manage_options' );
$operator->add_cap( 'manage_woocommerce' );
$theme = dirname( __DIR__, 2 );
require_once $theme . '/inc/payments/wompi-compat.php';
require_once $theme . '/inc/analytics/orders.php';
require_once $theme . '/plugins/bsc-business/index.php';
require_once $theme . '/plugins/bsc-business/warehouse/bootstrap.php';
require_once $theme . '/includes/class-bsc-db-lock.php';
require_once $theme . '/includes/class-bsc-stock.php';
require_once $theme . '/includes/class-bsc-showroom-deposits.php';
require_once $theme . '/includes/class-bsc-order-stock.php';
// This fixture uses a simple product without matrix variants.
function bsc_get_product_saved_variant_matrix( $id, $include_disabled = false ) { return []; }
if ( in_array( $stage, [ 'web', 'showroom' ], true ) ) {
	require __DIR__ . '/race.php';
	exit;
}
require_once $theme . '/tests/warehouse/contract.php';

echo 'WordPress ' . get_bloginfo( 'version' ) . ' y WooCommerce ' . WC_VERSION . PHP_EOL;
putenv( 'BSC_DW_ENABLED=1' );
putenv( 'BSC_DW_OPERATOR=1' );
putenv( 'BSC_DW_DB=bsc_dw_integration' );
$apply = [ 'apply' => true ];
Command::execute( 'migrate', $apply );
$port = getenv( 'BSC_DW_PORT' );
putenv( 'BSC_DW_PORT=1' );
$product = new WC_Product_Simple();
$product->set_name( 'Prueba temporal' );
$product->set_regular_price( '120000' );
$product->save();
$order = wc_create_order( [ 'created_via' => 'checkout' ] );
$order->set_payment_method( 'wompi' );
$order->add_product( $product, 1 );
$order->calculate_totals();
$order->update_meta_data( '_bsc_wompi_approved_id', 'synthetic' );
$order->save();
$order->payment_complete( 'synthetic' );
$order->set_date_paid( strtotime( '2026-01-15 12:00:00 UTC' ) );
$order->save();
dw_check( $order->is_paid() && $order->get_transaction_id() === 'synthetic', 'DW-02 pedido Woo pagado con DW inaccesible' );
putenv( 'BSC_DW_PORT=' . $port );
$hpos = OrderUtil::custom_orders_table_usage_is_enabled();
dw_check( $hpos === ( '1' === getenv( 'BSC_DW_WP_HPOS' ) ), 'DW-03 adaptador de almacenamiento activo' );
$table = $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts;
$field = $hpos ? 'date_updated_gmt' : 'post_modified_gmt';
$wpdb->update( $table, [ $field => '2026-01-15 12:00:00' ], [ 'ID' => $order->get_id() ] );
$range = [ 'from' => '2026-01-01', 'to' => '2026-01-31' ];
$simulation = Command::execute( 'load', $range );
$load = Command::execute( 'load', $range + $apply );
Command::execute( 'publish', [ 'through' => $range['to'] ] + $apply );
$check = Command::execute( 'check', [ 'month' => '2026-01', 'control' => 'wompi=120000' ] );
dw_check( $simulation['seen'] === 1 && $load['seen'] === 1 && $check['canClose'] && 12000000 === (int) $check['report']['net'],
	'DW-03 Woo CRUD y control Wompi con ' . ( $hpos ? 'HPOS' : 'posts' ) );
Command::execute( 'close', [ 'month' => '2026-01', 'control' => 'wompi=120000' ] + $apply );
$line = array_key_first( $order->get_items() );
$refund = wc_create_refund( [
	'order_id' => $order->get_id(), 'amount' => 20000, 'refund_payment' => false, 'restock_items' => false,
	'line_items' => [ $line => [ 'qty' => 0, 'refund_total' => 20000 ] ],
] );
if ( is_wp_error( $refund ) ) {
	throw new RuntimeException( 'Error creando reembolso' );
}
$refund->set_date_created( strtotime( '2026-02-10 12:00:00 UTC' ) );
$refund->save();
foreach ( [ $refund, $order ] as $record ) {
	$wpdb->update( $table, [ $field => '2026-02-11 12:00:00' ], [ 'ID' => $record->get_id() ] );
}
wp_cache_flush();
Command::execute( 'load', [ 'from' => '2026-02-01', 'to' => '2026-02-28' ] + $apply );
Command::execute( 'publish', [ 'through' => '2026-02-28' ] + $apply );
$feb = Command::execute( 'check', [ 'month' => '2026-02', 'control' => 'wompi=-20000' ] );
dw_check( $feb['canClose'] && (int) $feb['report']['net'] === -2000000, 'DW-04 reembolso Woo posterior a cierre' );

// DW-04. Cesta mixta con una plaza devuelta. Solo para el laboratorio de woo.php.
$seat = new WC_Product_Simple();
$seat->set_name( 'Plaza de taller de prueba' );
$seat->set_virtual( true );
$seat->set_regular_price( '40000' );
$seat->save();
$mixed = wc_create_order( [ 'created_via' => 'checkout' ] );
$mixed->set_payment_method( 'wompi' );
$mixed->add_product( $product, 1 );
$seatLine = $mixed->add_product( $seat, 2 );
$lineItem = $mixed->get_item( $seatLine );
$lineItem->add_meta_data( '_bsc_workshop_id', 42, true );
$lineItem->save();
$mixed->calculate_totals();
$mixed->update_meta_data( '_bsc_wompi_approved_id', 'mixed-lab' );
$mixed->save();
$mixed->payment_complete( 'mixed-lab' );
$mixed->set_date_paid( strtotime( '2026-03-10 12:00:00 UTC' ) );
$mixed->save();
$adjust = wc_create_refund( [
	'order_id' => $mixed->get_id(), 'amount' => 40000, 'refund_payment' => false, 'restock_items' => false,
	'line_items' => [ $seatLine => [ 'qty' => 1, 'refund_total' => 40000 ] ],
] );
if ( is_wp_error( $adjust ) ) {
	throw new RuntimeException( 'Error creando devolución de plaza' );
}
$adjust->set_date_created( strtotime( '2026-03-12 12:00:00 UTC' ) );
$adjust->save();
foreach ( [ $adjust, $mixed ] as $record ) {
	$wpdb->update( $table, [ $field => '2026-03-12 12:00:00' ], [ 'ID' => $record->get_id() ] );
}
wp_cache_flush();
$march = [ 'from' => '2026-03-01', 'to' => '2026-03-31' ];
foreach ( [ 1, 2 ] as $pass ) {
	Command::execute( 'load', $march + $apply );
	Command::execute( 'publish', [ 'through' => $march['to'] ] + $apply );
	$summary = Command::execute( 'check', [ 'month' => '2026-03', 'control' => 'wompi=160000' ] );
	$row = $summary['report'];
	dw_check( $summary['canClose'] && 1 === (int) $row['orders'] && 1 === (int) $row['baskets']
		&& 1 === (int) $row['seats'] && 12000000 === (int) $row['products']
		&& 4000000 === (int) $row['workshops'] && 16000000 === (int) $row['net']
		&& 16000000 === (int) $row['cash'] && 0 === (int) $row['issues'],
		'DW-04 Woo pedido mixto con devolución de plaza, pasada ' . $pass );
}

require_once $theme . '/inc/analytics/metrics.php';
require __DIR__ . '/race.php';
Command::execute( 'sync', $apply );
Command::execute( 'publish', $apply );
dw_check( Command::execute( 'status', [] )['healthy'], 'DW-09 corte al día después de sincronizar' );
$routes = rest_get_server()->get_routes();
dw_check( !preg_grep( '/bsc[-_]dw|warehouse/i', array_keys( $routes ) ), 'DW-10 sin rutas REST del almacén' );

// DW-04. Borrar un producto no reclasifica sus ventas ni detiene la relectura. Va al final porque race.php usa $product.
$january = static fn() => Database::connect( 'WRITER' )->query(
	"SELECT * FROM dw_money WHERE business_day BETWEEN '2026-01-01' AND '2026-01-31' ORDER BY event_key"
)->fetchAll( PDO::FETCH_ASSOC );
$closed = $january();
$product->delete( true );
wp_cache_flush();
$items = wc_get_order( $order->get_id() )->get_items();
dw_check( $closed && 0 === reset( $items )->get_product_id(), 'DW-04 Woo lee 0 como producto de una línea borrada' );
$rebuilt = Command::execute( 'rebuild', $apply );
// El reembolso de febrero sigue abierto: su run_id demuestra que el pedido se volvió a proyectar.
$reread = Database::connect( 'WRITER' )->query( "SELECT run_id,unassigned,issues FROM dw_money WHERE order_id=? AND kind='refund'",
	[ $order->get_id() ] )->fetch( PDO::FETCH_ASSOC );
dw_check( $january() === $closed && (int) $reread['run_id'] === $rebuilt['run'] && 0 === (int) $reread['unassigned']
	&& 0 === (int) $reread['issues'], 'DW-04 relectura con producto borrado conserva enero cerrado' );
file_put_contents( WP_CONTENT_DIR . '/passed', '1' );
