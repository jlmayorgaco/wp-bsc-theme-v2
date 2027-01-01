<?php
/**
 * CAP-03: acceptance cases of the two high-intent routes, with synthetic products.
 * No medical claims, nothing forced into the bag, a sold-out option leaves a way out, and the
 * existing GA4 list tells the route apart from the usual path without shopper data.
 * Options are faked in memory; products and the category are deleted in finally.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]      = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
$ok  = 0;
$bad = 0;
$c   = function ( $r, $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};

$cat  = 'cap03b-test-cat';
$fake = array(
	'bsc_growth_routes_enabled'                  => 1,
	'bsc_growth_routes_notify_enabled'           => 0,
	'bsc_growth_routes_kit_max_price'            => 150000,
	'bsc_growth_route_protectores_solares_terms' => $cat,
	'bsc_growth_route_piel_grasa_terms'          => $cat,
);
$real_notify = get_option( 'bsc_growth_routes_notify_enabled', 0 );
foreach ( array_keys( $fake ) as $name ) {
	add_filter( 'pre_option_' . $name, static function () use ( &$fake, $name ) { return $fake[ $name ]; } );
}
$adds = 0;
add_action( 'woocommerce_add_to_cart', static function () use ( &$adds ) { $adds++; } );

// Cosmetic copy only. Word stems, matched as whole words or prefixes, case-insensitive.
$banned = '/\b(cura|curan|curar|cure|curaci\w*|sanaci\w*|trata|tratan|tratar|tratamiento|elimina|eliminan|eliminar|garantiza|garantizado|garantizamos|sana|sanar|m[eé]dic\w*|medicamento|diagn[oó]stic\w*|enfermedad|terap[ií]\w*|cl[ií]nicamente|receta|prescripci[oó]n|milagro\w*|100\s?%)\b/iu';

$render = function ( string $key ): string {
	set_query_var( BSC_Growth_Intent_Routes::QUERY_VAR, $key );
	ob_start();
	include BSC_Growth_Plugin::path( 'templates/intent-route.php' );
	$html = (string) ob_get_clean();

	return preg_match( '#<main[^>]*bsc-intent-route.*?</main>#s', $html, $m ) ? $m[0] : '';
};

$created = array();
wp_insert_term( 'CAP03B test', 'product_cat', array( 'slug' => $cat ) );
try {
	$cat_id = (int) get_term_by( 'slug', $cat, 'product_cat' )->term_id;
	$simple = function ( string $name, string $stock, string $price ) use ( &$created, $cat_id ) {
		$p = new WC_Product_Simple();
		$p->set_name( $name );
		$p->set_status( 'publish' );
		$p->set_regular_price( $price );
		$p->set_stock_status( $stock );
		$p->set_category_ids( array( $cat_id ) );
		$created[] = $p->save();
		return end( $created );
	};
	// A variable product with one option per stock status ('instock' | 'outofstock').
	$variable = function ( string $name, array $options ) use ( &$created, $cat_id ) {
		$attr = new WC_Product_Attribute();
		$attr->set_name( 'Tamaño' );
		$attr->set_options( array_keys( $options ) );
		$attr->set_visible( true );
		$attr->set_variation( true );
		$p = new WC_Product_Variable();
		$p->set_name( $name );
		$p->set_status( 'publish' );
		$p->set_attributes( array( $attr ) );
		$p->set_category_ids( array( $cat_id ) );
		$id        = $p->save();
		$created[] = $id;
		$children  = array();
		foreach ( $options as $option => $stock ) {
			$v = new WC_Product_Variation();
			$v->set_parent_id( $id );
			$v->set_attributes( array( sanitize_title( 'Tamaño' ) => $option ) );
			$v->set_regular_price( '35000' );
			$v->set_stock_status( $stock );
			$v->set_status( 'publish' );
			$children[ $option ] = $v->save();
		}
		WC_Product_Variable::sync( $id );
		wc_delete_product_transients( $id );
		return array( $id, $children );
	};

	$in            = $simple( 'CAP03B disponible', 'instock', '42000' );
	$out           = $simple( 'CAP03B agotado', 'outofstock', '48000' );
	list( $var, $children ) = $variable( 'CAP03B con tamaños', array( '30 ml' => 'instock', '50 ml' => 'outofstock' ) );
	list( $var_out )        = $variable( 'CAP03B todo agotado', array( '30 ml' => 'outofstock', '50 ml' => 'outofstock' ) );

	// 1. Medical claims: neither the route copy nor the rendered page.
	$copy = array();
	$route_defs = BSC_Growth_Intent_Routes::routes();
	array_walk_recursive( $route_defs, static function ( $v ) use ( &$copy ) { $copy[] = (string) $v; } );
	$hits = preg_match_all( $banned, implode( "\n", $copy ), $m ) ? array_unique( $m[0] ) : array();
	$c( array() === $hits, 'route copy has no medical claims' . ( $hits ? ' (' . implode( ', ', $hits ) . ')' : '' ) );

	$adds_before  = $adds;
	$cart_before  = WC()->cart ? WC()->cart->get_cart_contents_count() : null;
	$pages        = array();
	foreach ( array( 'protectores-solares', 'piel-grasa' ) as $key ) {
		$pages[ $key ] = $render( $key );
		$c( '' !== $pages[ $key ], "$key renders" );
		$text = html_entity_decode( wp_strip_all_tags( preg_replace( '#<script\b.*?</script>#s', '', $pages[ $key ] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$hits = preg_match_all( $banned, $text, $m ) ? array_unique( $m[0] ) : array();
		$c( array() === $hits, "$key page has no medical claims" . ( $hits ? ' (' . implode( ', ', $hits ) . ')' : '' ) );
	}

	// 2. Nothing forced: rendering adds nothing, and nothing is preselected.
	$c( $adds === $adds_before, 'rendering both routes adds nothing to the bag' );
	$c( null === $cart_before || WC()->cart->get_cart_contents_count() === $cart_before, 'cart count unchanged after rendering' );
	foreach ( $pages as $key => $main ) {
		$c( ! preg_match( '/\s(checked|selected)\b/i', $main ), "$key has no checked or selected control" );
		$c( ! preg_match( '/<form\b|name="add-to-cart"|[?&](amp;)?add-to-cart=|attribute_/i', $main ), "$key has no form, add-to-cart URL or preset option" );
		$c( ! preg_match( '/<button(?![^>]*type="button")/i', $main ), "$key buttons are plain buttons, not submits" );
		$c( 1 === preg_match_all( '/data-product_id="' . $in . '"/', $main ), "$key adds the available product only on its own button" );
	}
	$js = (string) file_get_contents( BSC_Growth_Plugin::path( 'assets/intent-route.js' ) );
	$c( 1 === substr_count( $js, 'fetch(' ) && str_contains( $js, "addEventListener('click'" ) && ! preg_match( '/DOMContentLoaded|\.click\(\)|dispatchEvent/', $js ), 'kit script adds only after a click' );
	$c( array() === wc_get_product( $var )->get_default_attributes(), 'variable product has no preselected option' );

	// 3. Sold-out option: another option can be chosen; a fully sold-out product leaves a way out.
	$ctx  = BSC_Growth_Intent_Routes::context( 'protectores-solares' );
	$rows = array_column( $ctx['products'], null, 'id' );
	$c( isset( $rows[ $var ] ) && ! $rows[ $var ]['simple'] && $rows[ $var ]['partial'], 'variable with a sold-out option is listed and flagged' );
	$c( isset( $rows[ $in ] ) && ! $rows[ $in ]['partial'], 'simple product is not flagged' );
	$c( ! isset( $rows[ $out ] ) && ! isset( $rows[ $var_out ] ), 'fully sold-out products are not in the buy list' );
	$sold = wp_list_pluck( $ctx['sold_out'], 'id' );
	$c( in_array( $out, $sold, true ) && in_array( $var_out, $sold, true ), 'fully sold-out products are listed apart' );
	$main = $pages['protectores-solares'];
	$c( str_contains( $main, 'Algunas presentaciones están agotadas' ) && str_contains( $main, 'href="' . esc_url( get_permalink( $var ) ) . '">Ver opciones' ), 'partial product links to its page to choose another option' );
	$by_option = array();
	foreach ( wc_get_product( $var )->get_available_variations() as $row ) {
		$by_option[ $row['attributes']['attribute_' . sanitize_title( 'Tamaño' )] ] = $row['is_in_stock'] && $row['is_purchasable'];
	}
	$c( true === ( $by_option['30 ml'] ?? null ) && empty( $by_option['50 ml'] ), 'on the product page the available option is buyable and the sold-out one is not' );

	// 4. Restock notice: off by default with honest copy; on with the request link.
	$c( 0 === (int) $real_notify && ! BSC_Growth_Intent_Routes::notify_enabled(), 'restock notice is off by default' );
	$c( str_contains( $main, 'no tenemos aviso automático de reposición' ) && ! str_contains( $main, 'Avísame' ) && str_contains( $main, 'data-bsc-route-link="ask"' ), 'notice off: honest message and an availability question' );
	$msg = rawurldecode( (string) wp_parse_url( BSC_Growth_Intent_Routes::notify_url( $ctx['sold_out'][0] ), PHP_URL_QUERY ) );
	$c( str_contains( $msg, 'consultar disponibilidad' ) && ! str_contains( $msg, 'avisan' ), 'notice off: WhatsApp text asks, does not promise a notice' );
	$c( str_contains( $ctx['faq'][1][1], 'si va a volver' ) && ! str_contains( $ctx['faq'][1][1], 'aviso' ), 'notice off: FAQ promises no notice' );
	$fake['bsc_growth_routes_notify_enabled'] = 1;
	$on  = $render( 'protectores-solares' );
	$c( str_contains( $on, 'Avísame cuando vuelva' ) && str_contains( $on, 'data-bsc-route-link="notify"' ) && ! str_contains( $on, 'no tenemos aviso automático' ), 'notice on: request link shown' );
	$c( str_contains( BSC_Growth_Intent_Routes::context( 'protectores-solares' )['faq'][1][1], 'pedirnos aviso' ), 'notice on: FAQ offers the notice' );
	$fake['bsc_growth_routes_notify_enabled'] = 0;

	// 5. Measurement: the route list is its own GA4 list, in the catalog shape, with catalog data only.
	$allowed = array( 'item_id', 'item_name', 'price', 'quantity', 'index', 'item_brand', 'item_category', 'item_category2', 'item_category3', 'item_category4', 'item_category5' );
	$lists   = array();
	foreach ( $pages as $key => $main ) {
		$json = preg_match( '#<script[^>]*id="bsc-ga4-page"[^>]*>(.*?)</script>#s', $main, $m ) ? json_decode( $m[1], true ) : null;
		$c( is_array( $json ) && 'view_item_list' === $json['event'], "$key emits view_item_list" );
		$list = $json['ecommerce'] ?? array();
		$lists[ $key ] = $list['item_list_id'] ?? '';
		$c( BSC_Growth_Intent_Routes::list_id( $key ) === $lists[ $key ] && preg_match( '/^ruta_[a-z0-9_]+$/', $lists[ $key ] ), "$key list id is {$lists[ $key ]}" );
		preg_match_all( '/data-bsc-list-item="([^"]+)"/', $main, $cards );
		$c( wp_list_pluck( $list['items'] ?? array(), 'item_id' ) === $cards[1], "$key cards match the list items (select_item works)" );
		$keys = array();
		foreach ( $list['items'] ?? array() as $item ) {
			$keys = array_merge( $keys, array_keys( $item ) );
		}
		$c( array() === array_diff( array_unique( $keys ), $allowed ) && array( 'currency', 'item_list_id', 'item_list_name', 'items' ) === array_keys( $list ), "$key list carries catalog fields only" );
		$phone = function_exists( 'bsc_get_whatsapp_number' ) ? preg_replace( '/\D/', '', (string) bsc_get_whatsapp_number() ) : '';
		$raw   = $m[1] ?? '';
		$c( ! preg_match( '/@|customer|email|user|billing|phone|whatsapp/i', $raw ) && ( '' === $phone || ! str_contains( $raw, $phone ) ), "$key list has no shopper or contact data" );
		$c( ! in_array( (string) $out, wp_list_pluck( $list['items'] ?? array(), 'item_id' ), true ), "$key list leaves out sold-out products" );
	}
	$c( count( array_unique( $lists ) ) === 2 && ! array_intersect( $lists, array( 'catalog', 'search_results', 'complementarios', 'sold_out_alternatives' ) ), 'route lists differ from each other and from the usual path' );
	$ajs = (string) file_get_contents( get_theme_file_path( 'js/analytics.js' ) );
	$c( (bool) preg_match( '/function pushEcommerceEvent\([^)]*\) \{\s*if \(!hasAnalyticsConsent\(\)\) return;/', $ajs ), 'every ecommerce event waits for analytics consent' );
	$c( str_contains( $ajs, "closest('main[data-bsc-route]')" ) && str_contains( $ajs, '/^ruta_[a-z0-9_]+$/' ), 'add_to_cart from a route carries the route list' );
	$c( str_contains( $ajs, '[data-bsc-route-link="notify"]' ), 'restock request on a route is counted as restock intent' );
} finally {
	foreach ( array_reverse( $created ) as $id ) {
		$p = wc_get_product( $id );
		if ( $p ) {
			$p->delete( true );
		}
	}
	$t = get_term_by( 'slug', $cat, 'product_cat' );
	if ( $t ) {
		wp_delete_term( $t->term_id, 'product_cat' );
	}
}
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
