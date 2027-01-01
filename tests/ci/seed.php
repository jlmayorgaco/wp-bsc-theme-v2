<?php
if ( ! defined( 'BSC_CHECKOUT_CI' ) || ! BSC_CHECKOUT_CI || ! defined( 'WP_CLI' ) || 'bsc_checkout_ci' !== DB_NAME ) {
	exit( 1 );
}
foreach ( array(
	'woocommerce_custom_orders_table_enabled' => 'yes',
	'woocommerce_default_country' => 'CO:Cundinamarca',
	'woocommerce_currency' => 'COP',
	'woocommerce_price_num_decimals' => '0',
	'woocommerce_price_thousand_sep' => '.',
	'woocommerce_price_decimal_sep' => ',',
	'woocommerce_enable_guest_checkout' => 'yes',
	'woocommerce_coming_soon' => 'no',
	'timezone_string' => 'America/Bogota',
) as $key => $value ) {
	update_option( $key, $value );
}
WC_Install::create_pages();
foreach ( array( 'checkout', 'cart', 'my-account' ) as $slug ) {
	$page = get_page_by_path( $slug );
	if ( ! $page ) {
		WP_CLI::error( "Falta $slug" );
	}
	$shortcode = str_replace( '-', '_', $slug );
	wp_update_post( array( 'ID' => $page->ID, 'post_content' => "[woocommerce_$shortcode]" ) );
}
update_option( 'WPLANG', 'es_CO' );
$zone = new WC_Shipping_Zone( 0 );
$zone->add_shipping_method( 'flat_rate' );
$skus = array();
foreach ( array( 'prep-cicaronic-toning-essence' => 78900, 'serum-demo-mvp' => 50000 ) as $slug => $price ) {
	$p = new WC_Product_Simple();
	$p->set_name( $slug );
	$p->set_slug( $slug );
	$p->set_sku( $slug );
	$p->set_regular_price( (string) $price );
	$p->set_status( 'publish' );
	$p->update_meta_data( '_stock_bodega', 10 );
	$p->update_meta_data( '_stock_tienda', 0 );
	$p->save();
	BSC_Stock::sync_stock_status( $p->get_id() );
	$skus[] = $slug;
}
update_option( 'bsc_home_favorites', array( 'ultimos_lanzamientos' => implode( ',', $skus ) ) );
