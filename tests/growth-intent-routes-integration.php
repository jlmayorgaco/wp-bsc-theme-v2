<?php
/** CAP-03: high-intent routes. Synthetic products are created and deleted; options are faked in memory. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
$ok = 0;
$bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};

$fake = array( 'bsc_growth_routes_enabled' => 0, 'bsc_growth_routes_notify_enabled' => 1, 'bsc_growth_route_protectores_solares_terms' => 'cap03-test-cat' );
foreach ( array_keys( $fake ) as $name ) {
	add_filter( 'pre_option_' . $name, static function () use ( &$fake, $name ) { return $fake[ $name ]; } );
}
$created = array();
$term = wp_insert_term( 'CAP03 test', 'product_cat', array( 'slug' => 'cap03-test-cat' ) );
try {
	$make = function ( string $name, string $stock, string $price, string $type = 'simple' ) use ( &$created ) {
		$p = 'variable' === $type ? new WC_Product_Variable() : new WC_Product_Simple();
		$p->set_name( $name );
		$p->set_status( 'publish' );
		$p->set_regular_price( $price );
		$p->set_stock_status( $stock );
		$p->set_category_ids( array( (int) get_term_by( 'slug', 'cap03-test-cat', 'product_cat' )->term_id ) );
		$id = $p->save();
		$created[] = $id;
		return $id;
	};
	$in    = $make( 'CAP03 disponible', 'instock', '40000' );
	$out   = $make( 'CAP03 agotado', 'outofstock', '50000' );
	$var   = $make( 'CAP03 segundo', 'instock', '30000' );

	$c( isset( BSC_Growth_Intent_Routes::routes()['protectores-solares'], BSC_Growth_Intent_Routes::routes()['piel-grasa'] ), 'two routes defined' );
	$c( 0 === (int) get_option( 'bsc_growth_routes_enabled', 0 ) && ! BSC_Growth_Intent_Routes::enabled(), 'routes are off by default' );
	$c( array( 'cap03-test-cat' ) === BSC_Growth_Intent_Routes::term_slugs( 'protectores-solares' ), 'products come from owner terms' );
	$c( array( 'sk-tipo-piel-grasa' ) === BSC_Growth_Intent_Routes::term_slugs( 'piel-grasa' ), 'default term is editable data, not an ID' );

	$ctx = BSC_Growth_Intent_Routes::context( 'protectores-solares' );
	$ids = wp_list_pluck( $ctx['products'], 'id' );
	$c( in_array( $in, $ids, true ), 'available product listed' );
	$c( ! in_array( $out, $ids, true ), 'sold-out product not in the buy list' );
	$c( in_array( $out, wp_list_pluck( $ctx['sold_out'], 'id' ), true ), 'sold-out product offered with notice' );
	$c( str_contains( BSC_Growth_Intent_Routes::notify_url( $ctx['sold_out'][0] ), 'api.whatsapp.com' ), 'notice link goes to WhatsApp' );
	$c( str_contains( $ctx['whatsapp_url'], 'api.whatsapp.com/send?phone=' ), 'advice link goes to WhatsApp' );
	$c( 3 === count( $ctx['faq'] ) && str_contains( $ctx['faq'][2][1], '300' ), 'short FAQ with free shipping threshold' );

	$fake['bsc_growth_route_protectores_solares_terms'] = '';
	$c( array() === BSC_Growth_Intent_Routes::context( 'protectores-solares' )['products'], 'no terms means no products' );
	$fake['bsc_growth_route_protectores_solares_terms'] = 'cap03-test-cat';

	// Template output while enabled.
	$fake['bsc_growth_routes_enabled'] = 1;
	set_query_var( BSC_Growth_Intent_Routes::QUERY_VAR, 'protectores-solares' );
	ob_start();
	include BSC_Growth_Plugin::path( 'templates/intent-route.php' );
	$html = ob_get_clean();
	$c( str_contains( $html, 'data-product_id="' . $in . '"' ), 'direct add-to-bag button for available product' );
	$c( ! str_contains( $html, 'data-product_id="' . $out . '"' ), 'no add-to-bag for sold-out product' );
	$c( str_contains( $html, 'Avísame cuando vuelva' ) && str_contains( $html, 'Preguntas frecuentes' ), 'notice link and FAQ rendered' );
	$c( ! preg_match( '/curar|tratamiento médico|diagn/i', $html ), 'no medical claims in output' );
	$c( ! str_contains( $html, ' sty' . 'le=' ), 'no inline styles' );

	// Robots: closed while off.
	$fake['bsc_growth_routes_enabled'] = 0;
	$robots = BSC_Growth_Intent_Routes::robots( array( 'index' => true, 'follow' => true ) );
	$c( ! empty( $robots['noindex'] ), 'noindex while switch is off' );
	$c( BSC_Growth_Intent_Routes::template_include( 'x.php' ) === 'x.php', 'template not served while off' );
	$fake['bsc_growth_routes_enabled'] = 1;
	$robots = BSC_Growth_Intent_Routes::robots( array( 'index' => true, 'follow' => true ) );
	$c( empty( $robots['noindex'] ), 'indexable when on and with products' );
	$c( str_ends_with( BSC_Growth_Intent_Routes::template_include( 'x.php' ), 'templates/intent-route.php' ), 'template served when on' );
	set_query_var( BSC_Growth_Intent_Routes::QUERY_VAR, 'no-existe' );
	$c( '' === BSC_Growth_Intent_Routes::current_key(), 'unknown route has no key' );
	set_query_var( BSC_Growth_Intent_Routes::QUERY_VAR, 'protectores-solares' );

	// Kit budget: a custom kit above the cap is hidden, below it is shown when everything is in stock.
	$kit_id = wp_insert_post( array( 'post_type' => BSC_Growth_Bundle_Repository::POST_TYPE, 'post_status' => 'publish', 'post_title' => 'CAP03 kit' ) );
	$created_posts = array( $kit_id );
	update_post_meta( $kit_id, BSC_Growth_Bundle_Repository::META_NEEDS, 'protector-solar' );
	update_post_meta( $kit_id, BSC_Growth_Bundle_Repository::META_PRODUCT_IDS, $in . ',' . $var );
	$kits = BSC_Growth_Intent_Routes::context( 'protectores-solares' )['kits'];
	$c( 1 === count( array_filter( $kits, fn( $k ) => 'CAP03 kit' === $k['title'] ) ), 'kit under the cap shown' );
	update_post_meta( $kit_id, BSC_Growth_Bundle_Repository::META_PRODUCT_IDS, $in . ',' . $out );
	$c( 0 === count( array_filter( BSC_Growth_Intent_Routes::context( 'protectores-solares' )['kits'], fn( $k ) => 'CAP03 kit' === $k['title'] ) ), 'kit with a sold-out product hidden' );
	update_post_meta( $kit_id, BSC_Growth_Bundle_Repository::META_PRODUCT_IDS, $in . ',' . $var );
	$fake['bsc_growth_routes_kit_max_price'] = 60000;
	add_filter( 'pre_option_bsc_growth_routes_kit_max_price', static function () use ( &$fake ) { return $fake['bsc_growth_routes_kit_max_price']; } );
	$c( 0 === count( array_filter( BSC_Growth_Intent_Routes::context( 'protectores-solares' )['kits'], fn( $k ) => 'CAP03 kit' === $k['title'] ) ), 'kit over the cap hidden' );
} finally {
	foreach ( $created as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $created_posts ?? array() as $id ) {
		wp_delete_post( $id, true );
	}
	$t = get_term_by( 'slug', 'cap03-test-cat', 'product_cat' );
	if ( $t ) {
		wp_delete_term( $t->term_id, 'product_cat' );
	}
}
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
