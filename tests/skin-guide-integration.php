<?php
/** WEB-13: skin guide matching, budget, zero matches and switch. Reads only. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
$ok = 0; $bad = 0;
$c  = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };
$run = static fn( array $a ) => bsc_skin_guide_match( bsc_skin_guide_answers( $a ) );
$sellable = static function ( array $m ) {
	foreach ( $m['products'] as $p ) {
		if ( 'instock' !== get_post_meta( $p->get_id(), '_stock_status', true ) || ! $p->is_purchasable() ) { return false; }
	}
	return true;
};

// Whitelist: unknown values and injection are dropped.
$a = bsc_skin_guide_answers( array( 'bsc_piel' => 'x<script>', 'bsc_necesidad' => array( 'a' ), 'bsc_tope' => '999' ) );
$c( '' === $a['piel'] && '' === $a['necesidad'] && 0 === $a['tope'], 'invalid answers dropped' );
$c( ! bsc_skin_guide_has_answers( $a ), 'no answers: no results' );

// Switch: off by default and renders nothing.
$prev = get_option( 'bsc_skin_guide_enabled', null );
delete_option( 'bsc_skin_guide_enabled' );
$c( false === bsc_skin_guide_enabled() && '' === do_shortcode( '[bsc_guia_piel]' ), 'off by default renders nothing' );
update_option( 'bsc_skin_guide_enabled', 1 );
$html = bsc_skin_guide_render( array() );
$c( str_contains( $html, 'Encuentra tu rutina' ) && ! str_contains( $html, 'bsc-skin-guide__results' ), 'on: form without results' );
$c( str_contains( $html, 'diagnóstico' ) && ! str_contains( $html, 'Borrar respuestas' ), 'disclaimer, nothing to clear yet' );

// Combinations.
$combos = array(
	'piel grasa'           => array( 'bsc_piel' => 'grasa' ),
	'piel sensible'        => array( 'bsc_piel' => 'sensible' ),
	'grasa + acne'         => array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne' ),
	'seca + hidratacion'   => array( 'bsc_piel' => 'seca', 'bsc_necesidad' => 'hidratacion' ),
	'normal + manchas'     => array( 'bsc_piel' => 'normal', 'bsc_necesidad' => 'manchas' ),
);
foreach ( $combos as $name => $q ) {
	$m = $run( $q );
	echo "  $name: " . count( $m['products'] ) . ' results' . PHP_EOL;
	$c( count( $m['products'] ) > 0, "$name returns products" );
	$c( $sellable( $m ), "$name only sellable (_stock_status instock)" );
	$all_reasons = true;
	foreach ( $m['products'] as $p ) { $all_reasons = $all_reasons && ! empty( $m['reasons'][ $p->get_id() ] ); }
	$c( $all_reasons, "$name every result explains why" );
}

// Default: no budget filter. The budget is optional and secondary in the form.
$free = $run( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne' ) );
$c( 0 === bsc_skin_guide_answers( array( 'bsc_piel' => 'grasa' ) )['tope'] && ! $free['stretch'] && '' === $free['relaxed'], 'default: no budget, no stretch section, nothing relaxed' );
$html = bsc_skin_guide_render( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne' ) );
$c( str_contains( $html, '<option value="0" selected' ) || str_contains( $html, '<option value="0" >' ) || str_contains( $html, 'Sin tope' ), 'form offers Sin tope' );
$c( str_contains( $html, '<details class="bsc-skin-guide__budget">' ) && ! str_contains( $html, 'estirarte' ), 'budget collapsed by default, no stretch section' );
$sorted = true; $prev = null;
foreach ( $free['products'] as $p ) { $sorted = $sorted && 'instock' === get_post_meta( $p->get_id(), '_stock_status', true ); }
$c( $sorted && count( $free['products'] ) > 1, 'ordered result is all in stock' );
$sales = array_map( static fn( $p ) => $p->get_total_sales(), $free['products'] );
$c( $sales === array_values( $sales ) && $sales[0] >= end( $sales ), 'popularity (total_sales) favours the first result' );

$pr_of = static fn( $p ) => (float) ( bsc_get_product_lowest_available_price( $p )['price'] ?? $p->get_price() );
// Budget chosen: within-cap list + gentle above-cap section (up to +holgura_pct).
$prices = array_map( $pr_of, $free['products'] );
sort( $prices );
$cap = (int) $prices[ (int) floor( count( $prices ) / 3 ) ];
$f_topes = static function ( array $r ) use ( $cap ) { $r['topes'] = array( $cap ); $r['holgura_pct'] = 30; return $r; };
add_filter( 'bsc_skin_guide_rules', $f_topes );
$m = $run( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne', 'bsc_tope' => (string) $cap ) );
$within = true; foreach ( $m['products'] as $p ) { $within = $within && $pr_of( $p ) <= $cap; }
$above = true;  foreach ( $m['stretch'] as $p ) { $pr = $pr_of( $p ); $above = $above && $pr > $cap && $pr <= $cap * 1.3; }
echo '  cap ' . $cap . ': ' . count( $m['products'] ) . ' within, ' . count( $m['stretch'] ) . ' stretch' . PHP_EOL;
$c( $m['products'] && $within, 'budget: results within cap' );
$c( $above, 'budget: stretch section only holds products above cap and up to +30%' );
$html = bsc_skin_guide_render( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne', 'bsc_tope' => (string) $cap ) );
$c( ! $m['stretch'] || str_contains( $html, 'Si puedes estirarte un poco' ), 'budget: gentle section rendered when there are near-cap products' );
$c( str_contains( $html, '<details class="bsc-skin-guide__budget" open>' ), 'budget: details open once chosen' );
// holgura 0 hides the section.
add_filter( 'bsc_skin_guide_rules', static function ( array $r ) { $r['holgura_pct'] = 0; return $r; }, 20 );
$m0 = $run( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne', 'bsc_tope' => (string) $cap ) );
$c( ! $m0['stretch'], 'holgura_pct 0 disables the stretch section' );

// Zero matches inside the budget: relax budget, never an empty page.
add_filter( 'bsc_skin_guide_rules', static function ( array $r ) { $r['topes'] = array( 1000 ); return $r; }, 30 );
$low = $run( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne', 'bsc_tope' => '1000' ) );
$c( $low['products'] && 'presupuesto' === $low['relaxed'] && $sellable( $low ), 'tiny budget: closest matches shown, budget relaxed' );
$html = bsc_skin_guide_render( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne', 'bsc_tope' => '1000' ) );
$c( str_contains( $html, 'estas son las más cercanas' ), 'tiny budget: explains it shows the closest' );
remove_all_filters( 'bsc_skin_guide_rules' );

// Zero matches for the need: relax the need, keep skin type.
add_filter( 'bsc_skin_guide_rules', static function ( array $r ) { $r['necesidad']['acne']['terms'] = array( 'no-existe' ); return $r; } );
$rel = $run( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne' ) );
$c( $rel['products'] && 'necesidad' === $rel['relaxed'] && $sellable( $rel ), 'need without products: falls back to skin type' );
remove_all_filters( 'bsc_skin_guide_rules' );

// Rules file feeds everything: a filter override changes the mapping and the form.
add_filter( 'bsc_skin_guide_rules', static function ( array $r ) { $r['piel']['grasa']['label'] = 'Piel brillante'; return $r; } );
$c( str_contains( bsc_skin_guide_render( array( 'bsc_piel' => 'grasa' ) ), 'Piel brillante' ), 'rules filter overrides labels' );
remove_all_filters( 'bsc_skin_guide_rules' );
$file = require get_theme_file_path( 'inc/skin-guide-rules.php' );
$c( 'sk-necesidad-rojez' === $file['piel']['sensible']['terms'][0] && 30 === $file['holgura_pct'], 'rules file is the source of the mapping' );

// Out-of-stock catalog slices (local sunscreens are all agotados) return nothing, never an unsellable product.
$sun = $run( array( 'bsc_piel' => 'mixta', 'bsc_necesidad' => 'solar' ) );
$c( $sellable( $sun ), 'solar slice has no unsellable product (' . count( $sun['products'] ) . ' results)' );

// Zero matches: a cap no product satisfies, and a map pointing to a missing term.
add_filter( 'bsc_skin_guide_rules', static function ( array $m ) { $m['piel']['grasa']['terms'] = array( 'no-existe' ); return $m; } );
$missing = $run( array( 'bsc_piel' => 'grasa' ) );
$c( ! $missing['products'] && $missing['unmapped'], 'unmapped term gives zero matches' );
$html = bsc_skin_guide_render( array( 'bsc_piel' => 'grasa' ) );
$c( str_contains( $html, 'No encontramos productos' ) && str_contains( $html, 'Explorar la tienda' ) && str_contains( $html, 'api.whatsapp.com' ), 'zero state offers browse + WhatsApp' );
$c( str_contains( $html, 'Borrar respuestas' ), 'zero state offers clearing answers' );
remove_all_filters( 'bsc_skin_guide_rules' );

// Results render with price, stock and analytics list; no answers in the event payload.
$html = bsc_skin_guide_render( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne' ) );
$c( str_contains( $html, 'Por qué encaja' ) && str_contains( $html, 'data-bsc-guide-item' ) && str_contains( $html, 'bsc-ga4-guide' ), 'results render why + analytics list' );
$c( preg_match( '/bsc-ga4-guide[^<]*<|id=.bsc-ga4-guide.*?<\/script>/s', $html ) && ! preg_match( '/"piel"|bsc_piel=grasa/', substr( $html, strpos( $html, 'bsc-ga4-guide' ) ) ), 'event payload carries no answers' );
$c( str_contains( $html, 'Disponible' ) || str_contains( $html, 'Quedan' ), 'stock shown' );

// Restore.
null === $prev ? delete_option( 'bsc_skin_guide_enabled' ) : update_option( 'bsc_skin_guide_enabled', $prev );
echo "$ok passed, $bad failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
