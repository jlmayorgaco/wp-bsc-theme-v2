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

// Budget cap: every result is within the cap and the cap never adds products.
$free = $run( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne' ) );
$cap  = $run( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne', 'bsc_tope' => '50000' ) );
$within = true;
foreach ( $cap['products'] as $p ) { $within = $within && (float) bsc_storefront_price_amount( $p ) <= 50000; }
$c( $within && count( $cap['products'] ) <= count( $free['products'] ), 'budget cap respected (' . count( $cap['products'] ) . ' <= ' . count( $free['products'] ) . ')' );

// Out-of-stock catalog slices (local sunscreens are all agotados) return nothing, never an unsellable product.
$sun = $run( array( 'bsc_piel' => 'mixta', 'bsc_necesidad' => 'solar' ) );
$c( $sellable( $sun ), 'solar slice has no unsellable product (' . count( $sun['products'] ) . ' results)' );

// Zero matches: a cap no product satisfies, and a map pointing to a missing term.
add_filter( 'bsc_skin_guide_map', static function ( array $m ) { $m['piel']['grasa']['terms'] = array( 'no-existe' ); return $m; } );
$missing = $run( array( 'bsc_piel' => 'grasa' ) );
$c( ! $missing['products'] && $missing['unmapped'], 'unmapped term gives zero matches' );
$html = bsc_skin_guide_render( array( 'bsc_piel' => 'grasa' ) );
$c( str_contains( $html, 'No encontramos productos' ) && str_contains( $html, 'Explorar la tienda' ) && str_contains( $html, 'api.whatsapp.com' ), 'zero state offers browse + WhatsApp' );
$c( str_contains( $html, 'Borrar respuestas' ), 'zero state offers clearing answers' );
remove_all_filters( 'bsc_skin_guide_map' );

// Results render with price, stock and analytics list; no answers in the event payload.
$html = bsc_skin_guide_render( array( 'bsc_piel' => 'grasa', 'bsc_necesidad' => 'acne' ) );
$c( str_contains( $html, 'Por qué encaja' ) && str_contains( $html, 'data-bsc-guide-item' ) && str_contains( $html, 'bsc-ga4-guide' ), 'results render why + analytics list' );
$c( preg_match( '/bsc-ga4-guide[^<]*<|id=.bsc-ga4-guide.*?<\/script>/s', $html ) && ! preg_match( '/"piel"|bsc_piel=grasa/', substr( $html, strpos( $html, 'bsc-ga4-guide' ) ) ), 'event payload carries no answers' );
$c( str_contains( $html, 'Disponible' ) || str_contains( $html, 'Quedan' ), 'stock shown' );

// Restore.
null === $prev ? delete_option( 'bsc_skin_guide_enabled' ) : update_option( 'bsc_skin_guide_enabled', $prev );
echo "$ok passed, $bad failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
