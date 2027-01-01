<?php
/**
 * WEB-13 (#181): acceptance cases of the skin guide on a synthetic catalog.
 *
 * Creates its own categories and products, points the guide rules at them with the
 * `bsc_skin_guide_rules` filter and removes everything at the end, even on failure.
 * Covers oily skin, sensitive skin, budget cap, zero matches, mixed answers, editing
 * one answer, removing one answer and clearing all answers. No mail, no network.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter'] = $GLOBALS['wp_filter'] ?? array();
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]      = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'local_only', 'Network blocked in tests' ), 'accepted_args' => 1 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
wp_set_current_user( 0 );

$ok  = 0;
$bad = 0;
$c   = static function ( $r, string $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};

$tag      = 'bsc-test-guia-' . strtolower( wp_generate_password( 6, false ) );
$terms    = array();
$products = array();
$prev     = get_option( 'bsc_skin_guide_enabled', null );
$rules_cb = null;

try {
	foreach ( array( 'grasa', 'sensible', 'seca', 'acne', 'hidratacion' ) as $key ) {
		$t = wp_insert_term( "Prueba guía $key $tag", 'product_cat', array( 'slug' => "$tag-$key" ) );
		if ( is_wp_error( $t ) ) {
			throw new RuntimeException( 'Cannot create synthetic category' );
		}
		$terms[ $key ] = (int) $t['term_id'];
	}
	// name => [categories, price, stock status, total sales]. Names are neutral, synthetic and unique.
	$catalog = array(
		'G1' => array( array( 'grasa' ), 40000, 'instock', 10 ),
		'G2' => array( array( 'grasa', 'acne' ), 70000, 'instock', 5 ),
		'G3' => array( array( 'grasa', 'acne' ), 30000, 'outofstock', 50 ), // Agotado y el más barato: nunca debe salir.
		'G4' => array( array( 'grasa' ), 150000, 'instock', 1 ),
		'S1' => array( array( 'sensible' ), 60000, 'instock', 3 ),
		'S2' => array( array( 'sensible', 'acne' ), 90000, 'instock', 2 ),
		'X1' => array( array( 'seca' ), 20000, 'outofstock', 9 ),       // Única opción de piel seca, agotada.
	);
	foreach ( $catalog as $name => list( $cats, $price, $stock, $sales ) ) {
		$p = new WC_Product_Simple();
		$p->set_name( "Producto sintético $name $tag" );
		$p->set_status( 'publish' );
		$p->set_regular_price( (string) $price );
		$p->set_stock_status( $stock );
		$p->set_category_ids( array_map( static fn( $k ) => $terms[ $k ], $cats ) );
		$p->set_total_sales( $sales );
		$products[ $name ] = (int) $p->save();
	}

	$rules_cb = static function ( array $r ) use ( $tag ) {
		$r['piel'] = array(
			'grasa'    => array( 'label' => 'Piel grasa', 'terms' => array( "$tag-grasa" ) ),
			'sensible' => array( 'label' => 'Piel sensible', 'terms' => array( "$tag-sensible" ) ),
			'seca'     => array( 'label' => 'Piel seca', 'terms' => array( "$tag-seca" ) ),
		);
		$r['necesidad'] = array(
			'acne'        => array( 'label' => 'Acné y poros', 'terms' => array( "$tag-acne" ) ),
			'hidratacion' => array( 'label' => 'Hidratación', 'terms' => array( "$tag-hidratacion" ) ),
		);
		$r['topes']       = array( 50000, 80000, 100000 );
		$r['holgura_pct'] = 30;
		return $r;
	};
	add_filter( 'bsc_skin_guide_rules', $rules_cb, 999 );
	update_option( 'bsc_skin_guide_enabled', 1 );

	$names_of = static function ( array $list ) use ( $products ) {
		$flip = array_flip( $products );
		$out  = array_map( static fn( $p ) => $flip[ $p->get_id() ] ?? '?', $list );
		sort( $out );
		return $out;
	};
	$run    = static fn( array $q ) => bsc_skin_guide_match( bsc_skin_guide_answers( $q ) );
	$price  = static fn( WC_Product $p ) => (float) ( bsc_get_product_lowest_available_price( $p )['price'] ?? $p->get_price() );
	$text   = static fn( string $html ) => html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
	$query  = static function ( string $url ) {
		parse_str( (string) wp_parse_url( html_entity_decode( $url ), PHP_URL_QUERY ), $q );
		return $q;
	};
	$link   = static function ( string $html, string $class ) {
		return preg_match( '/class="' . preg_quote( $class, '/' ) . '"[^>]*href="([^"]*)"/', $html, $m ) ? $m[1] : null;
	};
	$medical = '/\b(cura|curan|curar|sana|sanar|trata|tratar|tratamiento|elimina|eliminar|garantiza|garantizado|diagnosticamos)\b/iu';
	$check_clean = static function ( string $name, array $m ) use ( $c, $products ) {
		$ids = array_map( static fn( $p ) => $p->get_id(), array_merge( $m['products'], $m['stretch'] ) );
		$c( ! array_intersect( $ids, array( $products['G3'], $products['X1'] ) ), "$name: agotados never shown" );
		$why = true;
		foreach ( $m['products'] as $p ) {
			$why = $why && ! empty( $m['reasons'][ $p->get_id() ] );
		}
		$c( $why, "$name: every result says why it fits" );
	};

	// 1. Piel grasa.
	$m = $run( array( 'bsc_piel' => 'grasa' ) );
	$c( array( 'G1', 'G2', 'G4' ) === $names_of( $m['products'] ) && '' === $m['relaxed'], 'piel grasa: exactly the oily-skin products in stock' );
	$c( $products['G1'] === $m['products'][0]->get_id(), 'piel grasa: best seller in stock first' );
	$check_clean( 'piel grasa', $m );
	$c( str_contains( implode( ' ', $m['reasons'][ $products['G1'] ] ), 'Piel grasa' ), 'piel grasa: reason names the answer' );

	// 2. Piel sensible.
	$m = $run( array( 'bsc_piel' => 'sensible' ) );
	$c( array( 'S1', 'S2' ) === $names_of( $m['products'] ), 'piel sensible: exactly the sensitive-skin products' );
	$check_clean( 'piel sensible', $m );
	$html = bsc_skin_guide_render( array( 'bsc_piel' => 'sensible' ) );
	$c( ! preg_match( $medical, $text( $html ) ), 'piel sensible: no medical claims in the page' );
	$c( str_contains( $html, 'no un diagnóstico' ) && str_contains( $html, 'profesional de la salud' ), 'piel sensible: orientation disclaimer and referral shown' );

	// 3. Tope de presupuesto: nothing above the cap in the main list, agotado cheaper one excluded.
	foreach ( array( 50000, 80000, 100000 ) as $cap ) {
		$m      = $run( array( 'bsc_piel' => 'grasa', 'bsc_tope' => (string) $cap ) );
		$within = (bool) $m['products'];
		foreach ( $m['products'] as $p ) {
			$within = $within && $price( $p ) <= $cap;
		}
		$above = true;
		foreach ( $m['stretch'] as $p ) {
			$above = $above && $price( $p ) > $cap && $price( $p ) <= $cap * 1.3;
		}
		$c( $within && $above && '' === $m['relaxed'], "tope $cap: main list within cap, optional list only up to +30%" );
		$check_clean( "tope $cap", $m );
	}
	$m = $run( array( 'bsc_piel' => 'grasa', 'bsc_tope' => '50000' ) );
	$c( array( 'G1' ) === $names_of( $m['products'] ) && ! $m['stretch'], 'tope 50000: only G1 (G3 is cheaper but agotado)' );
	$html = bsc_skin_guide_render( array( 'bsc_piel' => 'grasa', 'bsc_tope' => '50000' ) );
	$c( ! str_contains( $html, "G4 $tag" ) && ! str_contains( $html, "G3 $tag" ), 'tope 50000: page does not list above-cap or agotado products' );
	$c( 0 === bsc_skin_guide_answers( array( 'bsc_tope' => '12345' ) )['tope'], 'tope outside the list is ignored' );

	// 4. Cero coincidencias: honest message, useful exits, no forced products.
	foreach ( array( 'seca' => array( 'bsc_piel' => 'seca' ), 'seca + hidratación' => array( 'bsc_piel' => 'seca', 'bsc_necesidad' => 'hidratacion' ) ) as $name => $q ) {
		$m = $run( $q );
		$c( ! $m['products'] && ! $m['stretch'], "cero ($name): no products forced" );
		$html = bsc_skin_guide_render( $q );
		$c( str_contains( $html, 'No encontramos productos disponibles con esa combinación' ) && ! str_contains( $html, 'bsc-skin-guide__list' ), "cero ($name): honest message, no list" );
		$c( str_contains( $html, 'bsc-skin-guide__browse' ) && str_contains( $html, 'api.whatsapp.com' ) && str_contains( $html, 'Borrar respuestas' ), "cero ($name): browse, WhatsApp and clear exits" );
		$c( ! str_contains( $html, 'bsc-ga4-guide' ), "cero ($name): no analytics list without products" );
	}
	$wa = $query( bsc_skin_guide_whatsapp_url( bsc_skin_guide_answers( array( 'bsc_piel' => 'seca' ) ) ) );
	$c( str_contains( $wa['text'] ?? '', 'Piel seca' ) && ! preg_match( '/\d{7,}/', $wa['text'] ?? '' ), 'cero: WhatsApp message carries only the chosen label' );

	// 5. Mixta: sensible + acné + tope; and sensible + need with nothing relaxes honestly.
	$m = $run( array( 'bsc_piel' => 'sensible', 'bsc_necesidad' => 'acne', 'bsc_tope' => '100000' ) );
	$c( array( 'S2' ) === $names_of( $m['products'] ) && '' === $m['relaxed'], 'sensible + acné + tope 100000: only S2' );
	$check_clean( 'sensible + acné + tope', $m );
	$c( 2 === count( $m['reasons'][ $products['S2'] ] ), 'sensible + acné: reason cites both answers' );
	$m = $run( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne' ) );
	$c( array( 'G2' ) === $names_of( $m['products'] ), 'grasa + acné: only G2 (G3 agotado)' );
	$m = $run( array( 'bsc_piel' => 'sensible', 'bsc_necesidad' => 'hidratacion' ) );
	$html = bsc_skin_guide_render( array( 'bsc_piel' => 'sensible', 'bsc_necesidad' => 'hidratacion' ) );
	$c( array( 'S1', 'S2' ) === $names_of( $m['products'] ) && 'necesidad' === $m['relaxed'] && str_contains( $html, 'estos son los más cercanos según tu tipo de piel' ), 'sensible + hidratación: relaxes the need and says so' );

	// Editing and deleting answers. Nothing is stored while rendering.
	$writes = 0;
	$count  = static function () use ( &$writes ) { $writes++; };
	foreach ( array( 'added_option', 'updated_option', 'setted_transient', 'added_user_meta', 'updated_user_meta' ) as $hook ) {
		add_action( $hook, $count );
	}
	$q    = array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne', 'bsc_tope' => '80000' );
	$html = bsc_skin_guide_render( $q );
	$c( preg_match( '/<option value="grasa"\s+selected/', $html ) && preg_match( '/<option value="80000"\s+selected/', $html ), 'edit: form comes back with the answers preselected' );
	$c( 3 === substr_count( $html, 'data-bsc-guide-remove=' ) && str_contains( $html, 'aria-label="Quitar respuesta: Piel grasa"' ), 'edit: each answer has an accessible remove link' );
	$before = $names_of( $run( $q )['products'] );
	$edited = $names_of( $run( array( 'bsc_piel' => 'sensible' ) + $q )['products'] );
	$c( array( 'G2' ) === $before && array( 'S2' ) !== $edited && $before !== $edited, 'edit: changing skin type changes the results' );

	$rm_need = preg_match( '/data-bsc-guide-remove="necesidad" href="([^"]*)"/', $html, $mm ) ? $query( $mm[1] ) : array();
	$c( ! isset( $rm_need['bsc_necesidad'] ) && 'grasa' === ( $rm_need['bsc_piel'] ?? '' ) && '80000' === ( $rm_need['bsc_tope'] ?? '' ), 'remove one: only that answer leaves the URL' );
	$c( array( 'G1', 'G2' ) === $names_of( $run( $rm_need )['products'] ), 'remove one: results widen to the remaining answers' );
	$rm_tope = preg_match( '/data-bsc-guide-remove="tope" href="([^"]*)"/', $html, $mm ) ? $query( $mm[1] ) : array( 'x' );
	$c( ! isset( $rm_tope['bsc_tope'] ) && 2 === count( $rm_tope ), 'remove one: budget can be removed alone' );

	$clear = $link( $html, 'bsc-skin-guide__clear' );
	$cq    = null === $clear ? array( 'x' ) : $query( $clear );
	$c( null !== $clear && ! array_filter( array_keys( $cq ), static fn( $k ) => str_starts_with( $k, 'bsc_' ) ), 'clear: link drops every answer' );
	$_GET  = array();
	$fresh = bsc_skin_guide_render( $cq );
	$c( ! str_contains( $fresh, 'bsc-skin-guide__results' ) && ! str_contains( $fresh, 'bsc-skin-guide__answers' ) && ! str_contains( $fresh, 'Borrar respuestas' ) && ! preg_match( '/<option value="[a-z0-9]+"\s+selected/', $fresh ), 'clear: clean state, nothing preselected' );
	$c( 0 === $writes, 'no options, transients or user meta written while answering (' . $writes . ')' );

	// Analytics: chosen product only, never the answers, and only with consent.
	$html = bsc_skin_guide_render( array( 'bsc_piel' => 'sensible', 'bsc_necesidad' => 'acne' ) );
	$json = preg_match( '/id="bsc-ga4-guide"[^>]*>(.*?)<\/script>/s', $html, $mm ) ? $mm[1] : '';
	$data = json_decode( html_entity_decode( $json ), true );
	// Items carry the product's own catalog categories; the answers (keys, labels, budget) must not appear.
	$c( is_array( $data ) && array( 'currency', 'item_list_id', 'item_list_name', 'items' ) === ( static function ( $k ) { sort( $k ); return $k; } )( array_keys( $data ) )
		&& ! preg_match( '/Piel sensible|Acn\\\\u00e9 y poros|Acné y poros|bsc_piel|bsc_necesidad|bsc_tope|"piel"|"necesidad"/u', $json ), 'analytics payload holds no answers' );
	$js = (string) file_get_contents( get_theme_file_path( 'js/analytics.js' ) );
	$c( str_contains( $html, 'bsc_list=skin_guide' ) && str_contains( $html, 'referrerpolicy="no-referrer"' ), 'la ficha recibe solo el identificador de lista sin respuestas en el referente' );
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone)';
	$_COOKIE['bsc_analytics_consent'] = 'granted';
	$_COOKIE[ BSC_FUNNEL_COOKIE ] = bin2hex( random_bytes( 12 ) );
	$ep = bsc_funnel_current_episode( false );
	$_GET = array( 'bsc_list' => 'skin_guide' );
	$choice = wc_get_product( $products['S2'] );
	bsc_product_list_visit( $choice );
	$_GET = array();
	bsc_product_list_cart( 'sample', $choice->get_id() );
	$event = bsc_cart_event_item( array( 'data' => $choice, 'key' => 'sample', 'product_id' => $choice->get_id() ), 1 );
	$c( 'skin_guide' === ( $event['item_list_id'] ?? '' ), 'la bolsa conserva la selección de guía' );
	$_SERVER['HTTP_REFERER'] = get_term_link( $choice->get_category_ids()[0], 'product_cat' );
	$c( 'catalog' === bsc_product_list_origin( $choice ), 'una categoría propia se reconoce independientemente de la guía' );
	$_SERVER['HTTP_REFERER'] = 'https://example.invalid/otra/';
	$c( '' === bsc_product_list_origin( $choice ), 'no se atribuyen páginas externas a la categoría' );
	delete_transient( 'bsc_pick_' . $ep . '_' . $choice->get_id() );
	delete_transient( 'bsc_line_' . $ep . '_' . md5( 'sample' ) );
	unset( $_COOKIE[ BSC_FUNNEL_COOKIE ], $_COOKIE['bsc_analytics_consent'], $_SERVER['HTTP_REFERER'] );
	$c( (bool) preg_match( '/function pushEcommerceEvent\([^)]*\)\s*\{\s*if \(!hasAnalyticsConsent\(\)\) return;/', $js )
		&& (bool) preg_match( "/data-bsc-guide-item[\\s\\S]{0,400}pushEcommerceEvent\\('select_item'/", $js ), 'guide select_item goes through the consent gate' );
} catch ( Throwable $e ) {
	$c( false, 'unexpected error: ' . $e->getMessage() );
} finally {
	if ( $rules_cb ) {
		remove_filter( 'bsc_skin_guide_rules', $rules_cb, 999 );
	}
	foreach ( $products as $id ) {
		$p = wc_get_product( $id );
		$p && $p->delete( true );
	}
	foreach ( $terms as $id ) {
		wp_delete_term( $id, 'product_cat' );
	}
	null === $prev ? delete_option( 'bsc_skin_guide_enabled' ) : update_option( 'bsc_skin_guide_enabled', $prev );
	$left = get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 's' => $tag, 'fields' => 'ids' ) );
	$c( ! $left && ! get_terms( array( 'taxonomy' => 'product_cat', 'search' => $tag, 'hide_empty' => false, 'fields' => 'ids' ) ), 'cleanup: synthetic products and categories removed' );
}
echo "$ok passed, $bad failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
