<?php
/**
 * #367: search destinations when stock is missing and the aggregated search journey.
 * Synthetic products only, deleted at the end. Metrics and cache version live in memory.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

$pass = 0;
$fail = 0;
function t367( bool $ok, string $label ): void {
	global $pass, $fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	$ok ? ++$pass : ++$fail;
}

// Never write the real metrics store or the search cache version.
$memory = array( 'bsc_ecommerce_metrics' => array(), 'bsc_search_cache_version' => 1 );
foreach ( array_keys( $memory ) as $option ) {
	add_filter( 'pre_option_' . $option, static function () use ( &$memory, $option ) {
		return $memory[ $option ];
	}, PHP_INT_MAX );
	add_filter( 'pre_update_option_' . $option, static function ( $value, $old ) use ( &$memory, $option ) {
		$memory[ $option ] = $value;
		return $old;
	}, PHP_INT_MAX, 2 );
}

$cookies_before = $_COOKIE;
$cron_before    = array_keys( (array) _get_cron_array() );
$created        = array();
wp_set_current_user( 0 );

try {
	$make = static function ( string $name, string $sku, int $qty ) use ( &$created ): int {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_status( 'publish' );
		$product->set_sku( $sku );
		$product->set_regular_price( '41000' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $qty );
		$product->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
		$id        = $product->save();
		$created[] = $id;
		return $id;
	};
	$exact    = $make( 'Zqx367 Tonico Nube', 'ZQX367-A', 5 );
	$partial  = $make( 'Zqx367 Tonico Nube Plus', 'ZQX367-A2', 5 );
	$sold     = $make( 'Zqx367 Serum Lunar', 'ZQX367-S', 0 );
	$related  = $make( 'Zqx367 Serum Lunar Noche', 'ZQX367-S2', 4 );
	$other    = $make( 'Zqx367 Bruma Sol', 'ZQX367-U', 3 );
	$only_out = $make( 'Zqx367 Balsamo Rio', 'ZQX367-B', 0 );

	// 1. Exact SKU and exact name outrank partial matches, in the menu and on the full page.
	foreach ( array( 'ZQX367-A', 'zqx367-a', 'Zqx367 Tonico Nube', 'zqx367  tónico nube' ) as $query ) {
		$full = bsc_search_get_product_ids( $query, 24, 1 );
		$menu = bsc_search_get_product_ids( $query, 8, 1, true );
		t367( array( $exact, $partial ) === array_values( array_intersect( $full['ids'], $created ) ) && $menu['ids'] === array_slice( $full['ids'], 0, 8 ), 'Exact match first for ' . $query );
	}
	t367( array( $partial ) === bsc_search_get_product_ids( 'ZQX367-A2', 24, 1 )['ids'], 'A longer SKU still finds only its own product' );

	// 2. Default policy (VEN-13): a sold-out product is never named; the shopper sees related, available products.
	t367( false === apply_filters( 'woocommerce_redirect_single_search_result', true ), 'One result never jumps straight to a product page' );
	$lunar = bsc_search_get_product_ids( 'Zqx367 Serum Lunar', 24, 1 );
	t367( array( $related ) === $lunar['ids'] && empty( $lunar['unavailable'] ), 'Sold-out exact item hidden, related available item listed' );
	$rio = bsc_search_get_product_ids( 'Zqx367 Balsamo Rio', 24, 1 );
	t367( 0 === $rio['total'] && ! $rio['ids'] && empty( $rio['unavailable'] ) && empty( $rio['alternatives'] ), 'Only sold-out match: empty state, no unrelated product' );
	t367( ! array_intersect( array_merge( $lunar['ids'], $rio['ids'] ), array( $other, $exact, $partial, $sold, $only_out ) ), 'No unrelated product fills the gap' );

	// 3. Policy that keeps sold-out items in search: say it is sold out, then show the real matches.
	add_filter( 'bsc_catalog_hide_out_of_stock', '__return_false' );
	$lunar = bsc_search_get_product_ids( 'Zqx367 Serum Lunar', 24, 1 );
	t367( array( $related ) === $lunar['ids'] && array( $sold ) === $lunar['unavailable'] && array() === $lunar['alternatives'], 'Sold-out exact item announced above the available match' );
	ob_start();
	get_template_part( 'components/products/search-unavailable', null, $lunar );
	$html = ob_get_clean();
	t367( str_contains( $html, 'Agotado por ahora' ) && str_contains( $html, 'Zqx367 Serum Lunar' ) && str_contains( $html, 'Otras opciones disponibles' ) && ! str_contains( $html, 'Volver a la tienda' ), 'Notice is honest and introduces the available results' );
	t367( str_contains( $html, esc_url( get_permalink( $sold ) ) ), 'Sold-out notice links to its own page' );
	$rio = bsc_search_get_product_ids( 'Zqx367 Balsamo Rio', 24, 1 );
	t367( ! $rio['ids'] && array( $only_out ) === $rio['unavailable'] && array() === $rio['alternatives'], 'Only sold-out match: notice without invented alternatives' );
	$menu = bsc_search_get_product_ids( 'Zqx367 Serum Lunar', 8, 1, true );
	t367( array( $related ) === $menu['ids'] && ! isset( $menu['unavailable'] ), 'Suggestions menu lists only buyable products' );
	$tonic = bsc_search_get_product_ids( 'Zqx367 Tonico Nube', 24, 1 );
	t367( empty( $tonic['unavailable'] ), 'No sold-out notice when the exact item is available' );
	remove_filter( 'bsc_catalog_hide_out_of_stock', '__return_false' );

	// 4. Every destination is the listed product's own page, and it can be bought.
	$all = array();
	foreach ( array( 'ZQX367-A', 'Zqx367 Tonico Nube', 'Zqx367 Serum Lunar', 'zqx367' ) as $query ) {
		$all = array_merge( $all, bsc_search_get_product_ids( $query, 24, 1 )['ids'], bsc_search_get_product_ids( $query, 8, 1, true )['ids'] );
	}
	$ok = (bool) $all;
	foreach ( array_unique( $all ) as $id ) {
		$product = wc_get_product( $id );
		$ok      = $ok && bsc_search_product_is_eligible( $product ) && get_permalink( $id ) === $product->get_permalink();
	}
	t367( $ok && ! array_intersect( $all, array( $sold, $only_out ) ), 'Every result points to its own buyable page; no sold-out destination' );

	// 5. Search journey: off by default, consent only, daily integers only.
	t367( false === get_option( 'bsc_search_journey_metrics' ) && ! bsc_search_journey_enabled(), 'Journey measurement is off by default' );
	$_COOKIE['bsc_analytics_consent'] = 'granted';
	unset( $_COOKIE[ BSC_SEARCH_JOURNEY_COOKIE ] );
	bsc_search_journey_record_search( 'crema' );
	bsc_search_journey_record_cart();
	t367( array() === $memory['bsc_ecommerce_metrics'] && ! isset( $_COOKIE[ BSC_SEARCH_JOURNEY_COOKIE ] ), 'Disabled: no counter and no browser token' );

	add_filter( 'bsc_search_journey_metrics_enabled', '__return_true' );
	foreach ( array( '', 'denied', 'unknown' ) as $consent ) {
		$_COOKIE['bsc_analytics_consent'] = $consent;
		bsc_search_journey_record_search( 'crema' );
		bsc_search_journey_record_cart();
	}
	t367( array() === $memory['bsc_ecommerce_metrics'] && ! isset( $_COOKIE[ BSC_SEARCH_JOURNEY_COOKIE ] ), 'Without analytics consent nothing is counted' );

	$_COOKIE['bsc_analytics_consent'] = 'granted';
	$queries = array( 'ana.perez@example.test', 'ana.perez@example.test', '3001234567', 'Juan Pérez crema 1029384756' );
	$tokens  = array();
	foreach ( $queries as $query ) {
		bsc_search_journey_record_search( $query );
		$tokens[] = (string) ( $_COOKIE[ BSC_SEARCH_JOURNEY_COOKIE ] ?? '' );
	}
	bsc_search_journey_record_cart();
	bsc_search_journey_record_cart();
	$tokens[] = (string) ( $_COOKIE[ BSC_SEARCH_JOURNEY_COOKIE ] ?? '' );
	bsc_search_journey_record_search( 'crema' );
	bsc_search_journey_record_cart();
	$tokens[] = (string) ( $_COOKIE[ BSC_SEARCH_JOURNEY_COOKIE ] ?? '' );

	$day = $memory['bsc_ecommerce_metrics']['days'][ bsc_metrics_current_date() ] ?? array();
	t367( 4 === (int) ( $day['search_journey_search'] ?? 0 ), 'Reload of the same search is not a new search (4 distinct)' );
	t367( 3 === (int) ( $day['search_reformulation'] ?? 0 ), 'A different search in the same session is a reformulation (3)' );
	t367( 2 === (int) ( $day['search_to_cart'] ?? 0 ), 'One bag step per search, however many items are added (2)' );
	$others = array_diff_key( array_filter( $day ), array_flip( bsc_search_journey_counters() ) );
	t367( ! $others, 'Journey writes no other counter' );

	$stored = $memory['bsc_ecommerce_metrics'];
	t367( array( 'days', 'product_days', 'search_days' ) === array_keys( $stored ) && ! $stored['product_days'] && ! $stored['search_days'], 'No per-query or per-product rows' );
	$scalar = true;
	foreach ( $stored['days'] as $date => $counters ) {
		$scalar = $scalar && preg_match( '/^\d{4}-\d{2}-\d{2}$/D', (string) $date );
		foreach ( $counters as $key => $value ) {
			$scalar = $scalar && preg_match( '/^[a-z_]+$/D', (string) $key ) && is_numeric( $value );
		}
	}
	t367( $scalar, 'Only dates, counter names and numbers are stored' );
	$serialized = strtolower( maybe_serialize( $stored ) );
	$leak       = false;
	foreach ( array( 'ana', 'perez', 'example', '@', '3001234567', '1029384756', 'juan', 'crema' ) as $needle ) {
		$leak = $leak || str_contains( $serialized, $needle );
	}
	foreach ( array_filter( $tokens ) as $token ) {
		$leak = $leak || str_contains( $serialized, substr( $token, 0, 12 ) );
	}
	t367( ! $leak, 'No query text, phone, email, name or browser token in the store' );
	$shape = true;
	foreach ( $tokens as $token ) {
		$shape = $shape && preg_match( '/^[a-f0-9]{12}(?:\.c)?$/D', $token ) && ! preg_match( '/ana|perez|300|crema/', $token );
	}
	t367( $shape && $tokens[0] === $tokens[1] && $tokens[1] !== $tokens[2] && str_ends_with( $tokens[4], '.c' ), 'Browser token is opaque, stable for one search and marked after the bag step' );
	t367( false !== has_action( 'template_redirect', 'bsc_search_journey_on_request' ) && false !== has_action( 'woocommerce_add_to_cart', 'bsc_search_journey_record_cart' ), 'Hooked to full searches and add to cart' );

	$_COOKIE['bsc_analytics_consent'] = 'denied';
	bsc_search_journey_on_request();
	t367( ! isset( $_COOKIE[ BSC_SEARCH_JOURNEY_COOKIE ] ), 'Revoking consent removes the browser token' );
	$_COOKIE['bsc_analytics_consent'] = 'granted';
	$_COOKIE[ BSC_SEARCH_JOURNEY_COOKIE ] = 'crema@x.test';
	$before = $memory['bsc_ecommerce_metrics'];
	bsc_search_journey_record_cart();
	t367( $before === $memory['bsc_ecommerce_metrics'], 'A forged browser value is ignored' );
	remove_filter( 'bsc_search_journey_metrics_enabled', '__return_true' );
} catch ( Throwable $error ) {
	t367( false, 'Unexpected error: ' . get_class( $error ) );
} finally {
	foreach ( $created as $id ) {
		$product = wc_get_product( $id );
		if ( $product ) {
			$product->delete( true );
		}
	}
	foreach ( array_diff( array_keys( (array) _get_cron_array() ), $cron_before ) as $timestamp ) {
		foreach ( (array) ( _get_cron_array()[ $timestamp ] ?? array() ) as $hook => $events ) {
			foreach ( $events as $event ) {
				wp_unschedule_event( $timestamp, $hook, $event['args'] );
			}
		}
	}
	$_COOKIE = $cookies_before;
	$left    = array_filter( $created, static fn( $id ) => null !== get_post( $id ) );
	t367( ! $left, 'Synthetic products removed' );
	t367( false === get_option( 'bsc_search_journey_metrics' ), 'No journey switch left behind' );
}
echo "$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
