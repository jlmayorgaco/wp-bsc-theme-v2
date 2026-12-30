<?php
/** VEN-06 and VEN-11. Synthetic settings only for the current local process. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || 'local' !== wp_get_environment_type() ) {
	exit( 2 );
}
function availability_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}
function capture_info( ?WC_Product $product = null, $options = false ): string {
	ob_start();
	if ( $product ) {
		bsc_render_product_availability( $product, $options );
	} else {
		bsc_render_delivery_information();
	}
	return trim( ob_get_clean() );
}
$settings = array(
	'bsc_stock_hint_threshold' => 3, 'bsc_delivery_days_bogota' => '', 'bsc_delivery_days_national' => '',
	'bsc_delivery_days_san_andres' => '', 'bsc_dispatch_cutoff' => '13:30',
);
foreach ( $settings as $key => $value ) {
	add_filter( 'pre_option_' . $key, static function () use ( &$settings, $key ) { return $settings[ $key ]; } );
}
$product = new WC_Product_Simple();
$product->set_manage_stock( true );
$product->set_stock_quantity( 1 );
$single = capture_info( $product );
availability_check( str_contains( $single, 'Queda 1 unidad' ) && ! str_contains( $single, 'hábiles' ), 'One unit without delivery promises' );
availability_check( '' === capture_info() && '' === capture_info( $product, true ), 'No options chosen or shipping range set' );
$product->set_stock_quantity( 3 );
availability_check( str_contains( capture_info( $product ), 'Quedan 3 unidades' ), 'At the configured limit' );
$settings['bsc_stock_hint_threshold'] = 2;
availability_check( str_contains( capture_info( $product ), 'Disponible para envío' ), 'Changed threshold respected' );
$product->set_stock_quantity( 40 );
availability_check( ! str_contains( capture_info( $product ), '40' ), 'High stock not disclosed' );
$settings['bsc_delivery_days_bogota'] = '1–2';
$settings['bsc_delivery_days_national'] = '3–5';
$info = capture_info();
availability_check( str_contains( $info, '1–2 días hábiles' ) && str_contains( $info, '3–5 días hábiles' ) && ! str_contains( $info, 'Providencia' ), 'Only configured zones' );
availability_check( str_contains( $info, '1:30 p. m.' ) && $info === capture_info( $product, true ), 'Same delivery and cutoff for checkout and product options' );
$old_cart = WC()->cart;
WC()->cart = new class( $product ) {
	public int $qty = 1;
	public function __construct( private WC_Product $product ) {}
	public function needs_shipping(): bool { return true; }
	public function get_cart(): array { return array( array( 'data' => $this->product, 'quantity' => $this->qty ) ); }
};
try {
	ob_start();
	bsc_render_cart_delivery_information();
	availability_check( trim( ob_get_clean() ) === $info && false !== has_action( 'woocommerce_after_cart_totals', 'bsc_render_cart_delivery_information' ), 'Cart and checkout show the same ranges as the product' );
	$product->set_backorders( 'yes' );
	WC()->cart->qty = 41;
	ob_start();
	bsc_render_cart_delivery_information();
	availability_check( '' === ob_get_clean(), 'No standard shipping promise for a backorder' );
	$product->set_backorders( 'no' );
} finally {
	WC()->cart = $old_cart;
}
$settings['bsc_dispatch_cutoff'] = '25:00';
availability_check( ! str_contains( capture_info(), 'despachamos' ), 'Malformed cutoff hidden' );
$product->set_stock_status( 'outofstock' );
availability_check( '' === capture_info( $product ), 'No promise for sold-out products' );
$product->set_stock_status( 'instock' );
$product->set_virtual( true );
availability_check( '' === capture_info( $product ), 'Virtual goods do not show shipping' );
require_once dirname( __DIR__ ) . '/components/header/BSC_MenuNav.class.php';
require_once dirname( __DIR__ ) . '/components/header/header-menu-config.php';
availability_check( wc_get_page_permalink( 'shop' ) === bsc_normalize_header_link( '/product-category/qa-missing-category-12345/' ), 'Missing cover points to the shop' );
$term = get_term_by( 'slug', 'group-skin-care', 'product_cat' );
if ( $term instanceof WP_Term ) {
	$menu = bsc_create_header_menu( array( 'name' => 'QA', 'slug' => 'test', 'menus' => array(
		array( 'slug' => 'links', 'title' => 'Test', 'items' => array(
			array( 'title' => 'Missing', 'link' => '/product-category/qa-missing-category-12345/' ),
			array( 'title' => 'Visible', 'link' => '/product-category/legacy/group-skin-care/?qa=1' ),
		) ),
	) ) );
	$nav = $menu->renderContent();
	availability_check( ! str_contains( $nav, 'Missing' ) && str_contains( $nav, 'Visible' ) && str_contains( $nav, '?qa=1' ) && ! str_contains( $nav, '/legacy/' ), 'Navigation resolves moved categories and skips missing terms' );
}
