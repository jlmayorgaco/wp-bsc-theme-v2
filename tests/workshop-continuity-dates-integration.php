<?php
/**
 * RET-02: continuity per workshop date (HPOS). Synthetic orders, deleted afterwards.
 *
 * Checks that an order with an entry and products does not double the revenue per
 * customer, that cost per attendee and margin per date are shown, that later sales
 * stay apart from the day's sale, that immature windows are not counted as zero
 * and that bookings without a link are declared apart.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
// Block mail and network before WordPress loads anything.
$GLOBALS['wp_filter'] = $GLOBALS['wp_filter'] ?? array();
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 1 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };

$c( class_exists( 'Automattic\WooCommerce\Utilities\OrderUtil' ) && Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'HPOS is the order store' );

// 1. Pure per-date calculation.
$d   = DAY_IN_SECONDS;
$now = 1000 * $d;
$dates = array(
	'1:a' => array( 'title' => 'T', 'start' => $now - 100 * $d, 'seats' => 4, 'unlinked_seats' => 1, 'entry' => 200, 'same_order_goods' => 30, 'cost' => 100, 'keys' => array( 'x', 'y', 'x' ) ),
	'1:b' => array( 'title' => 'T', 'start' => $now - 10 * $d, 'seats' => 2, 'unlinked_seats' => 0, 'entry' => 100, 'same_order_goods' => 0, 'cost' => null, 'keys' => array( 'z' ) ),
);
$buys = array(
	array( 'key' => 'x', 'ts' => $now - 100 * $d - 60, 'order_id' => 1, 'amount' => 30 ), // the entry order itself
	array( 'key' => 'x', 'ts' => $now - 60 * $d, 'order_id' => 2, 'amount' => 40 ),
	array( 'key' => 'y', 'ts' => $now - 20 * $d, 'order_id' => 3, 'amount' => 9 ),       // another booking order of y
	array( 'key' => 'z', 'ts' => $now - 5 * $d, 'order_id' => 4, 'amount' => 70 ),
);
$own = array( 'x' => array( 1 ), 'y' => array( 5, 3 ), 'z' => array( 6 ) );
$p = bsc_workshops_continuity_dates( $dates, $buys, $own, $now, 2 );
$c( array( '1:a', '1:b' ) === array_keys( $p ), 'dates sorted by start' );
$c( 2 === $p['1:a']['people'] && 25 === $p['1:a']['cost_per_attendee'] && 100 === $p['1:a']['margin'], 'pure: people once, cost per attendee and margin' );
$c( 1 === $p['1:a']['later_buyers'] && 40 === $p['1:a']['later_revenue'] && 1 === $p['1:a']['later_orders'], 'pure: booking orders never count as later sales' );
$c( false === $p['1:b']['mature'] && null === $p['1:b']['later_revenue'], 'pure: immature window is null, not zero' );
$c( null === $p['1:b']['cost_per_attendee'] && null === $p['1:b']['margin'], 'pure: no cost recorded means no margin' );
$q = bsc_workshops_continuity_dates( $dates, $buys, $own, $now, 3 );
$c( false === $q['1:a']['sufficient'] && null === $q['1:a']['later_revenue'] && 25 === $q['1:a']['cost_per_attendee'], 'pure: small sample hides later sales only' );

// 2. Synthetic WooCommerce orders.
global $wpdb;
$table = bsc_workshops_table();
$tag   = 'ret02d-' . wp_generate_password( 8, false );
$made_orders = array(); $made_posts = array();
$min = static fn() => 1;
add_filter( 'bsc_workshops_continuity_min_sample', $min );
$before = bsc_workshops_continuity_report( 12, time() );
$prev_user = get_current_user_id();
try {
	$product = new WC_Product_Simple();
	$product->set_name( 'Prueba ' . $tag ); $product->set_regular_price( '1000' ); $product->set_status( 'private' ); $product->save();
	$made_posts[] = $product->get_id();
	$old = time() - 100 * $d;
	$new = time() - 10 * $d;
	$post = wp_insert_post( array( 'post_type' => 'bsc_workshop', 'post_title' => 'Taller ' . $tag, 'post_status' => 'private' ) );
	$made_posts[] = $post;
	update_post_meta( $post, '_bsc_workshop_settings', array( 'price' => 50000, 'slots' => array(
		'old' => array( 'label' => 'a', 'capacity' => 20, 'start' => $old, 'open' => false ),
		'new' => array( 'label' => 'b', 'capacity' => 20, 'start' => $new, 'open' => false ),
	) ) );
	$totals = array();
	$mk = function ( string $email, int $paid_ts, array $workshop, array $goods ) use ( &$made_orders, &$totals, $product, $post, $table, $wpdb ) {
		$o = wc_create_order( array( 'customer_id' => 0 ) );
		$o->set_billing_email( $email );
		$o->set_payment_method( 'bsc_test' );
		if ( $workshop ) {
			$i = new WC_Order_Item_Product(); $i->set_product( $product ); $i->set_quantity( $workshop['seats'] ); $i->set_subtotal( 50000 * $workshop['seats'] ); $i->set_total( 50000 * $workshop['seats'] );
			$i->add_meta_data( '_bsc_workshop_id', $post, true ); $i->add_meta_data( '_bsc_workshop_slot', $workshop['slot'], true ); $o->add_item( $i );
		}
		foreach ( $goods as $amount ) {
			$i = new WC_Order_Item_Product(); $i->set_product( $product ); $i->set_quantity( 1 ); $i->set_subtotal( $amount ); $i->set_total( $amount ); $o->add_item( $i );
		}
		$o->set_total( array_sum( $goods ) + 50000 * ( $workshop['seats'] ?? 0 ) );
		$o->set_status( 'completed' );
		$o->set_date_paid( $paid_ts );
		$o->save();
		$made_orders[] = $o->get_id();
		$totals[ $email ] = ( $totals[ $email ] ?? 0 ) + (int) $o->get_total();
		if ( $workshop ) {
			$wpdb->insert( $table, array( 'workshop_id' => $post, 'slot_key' => $workshop['slot'], 'order_id' => $o->get_id(), 'email_hash' => hash( 'sha256', 'order:' . $o->get_id() ),
				'name' => 'Prueba', 'email' => $email, 'seats' => $workshop['seats'], 'amount' => 50000 * $workshop['seats'], 'status' => 'confirmed', 'created_at' => time() ) );
		}
		return $o;
	};
	$e = static fn( $n ) => $n . '.' . $tag . '@example.invalid';
	// a: entry + product in one order, buys again 40 days later. b: two seats, never again.
	// u: no email and no account. c: recent date, buys 5 days later (window not mature).
	// x: old date, buys 30 days later, then books the new date in an order with a product.
	$mk( $e( 'a' ), $old - 3 * $d, array( 'slot' => 'old', 'seats' => 1 ), array( 20000 ) );
	$mk( $e( 'a' ), $old + 40 * $d, array(), array( 30000 ) );
	$mk( $e( 'b' ), $old - 3 * $d, array( 'slot' => 'old', 'seats' => 2 ), array() );
	$mk( '', $old - 3 * $d, array( 'slot' => 'old', 'seats' => 1 ), array() );
	$mk( $e( 'c' ), $new - 2 * $d, array( 'slot' => 'new', 'seats' => 1 ), array( 10000 ) );
	$mk( $e( 'c' ), $new + 5 * $d, array(), array( 10000 ) );
	$mk( $e( 'x' ), $old - 3 * $d, array( 'slot' => 'old', 'seats' => 1 ), array() );
	$mk( $e( 'x' ), $old + 30 * $d, array(), array( 7000 ) );
	$mk( $e( 'x' ), $old + 85 * $d, array( 'slot' => 'new', 'seats' => 1 ), array( 5000 ) );

	$c( true === bsc_workshops_continuity_save_cost( $post, 'old', '120000' ), 'cost of a date saved' );
	$c( false === bsc_workshops_continuity_save_cost( $post, 'nope', '1' ) && false === bsc_workshops_continuity_save_cost( $post, 'new', '-5' ) && false === bsc_workshops_continuity_save_cost( $product->get_id(), 'old', '1' ), 'unknown date, negative cost or non-workshop rejected' );

	$after = bsc_workshops_continuity_report( 12, time() );
	$od = $after['dates'][ $post . ':old' ] ?? null;
	$nd = $after['dates'][ $post . ':new' ] ?? null;
	$c( is_array( $od ) && is_array( $nd ), 'both past dates listed' );
	$c( 5 === $od['seats'] && 3 === $od['people'] && 1 === $od['unlinked_seats'], 'old date: 5 paid seats, 3 linked people, 1 unlinked seat declared' );
	$c( 250000 === $od['entry'] && 20000 === $od['same_order_goods'], 'old date: entry and same-order products apart' );
	$c( 120000 === $od['cost'] && 24000 === $od['cost_per_attendee'] && 130000 === $od['margin'], 'old date: cost per attendee and margin' );
	$c( true === $od['mature'] && 2 === $od['later_buyers'] && 2 === $od['later_orders'] && 37000 === $od['later_revenue'], 'old date: later sales exclude the entry order and the new booking order' );
	$c( false === $nd['mature'] && null === $nd['later_revenue'] && null === $nd['later_buyers'], 'new date: immature window, not zero' );
	$c( 2 === $nd['seats'] && 100000 === $nd['entry'] && 15000 === $nd['same_order_goods'] && null === $nd['cost_per_attendee'] && null === $nd['margin'], 'new date: no cost recorded, no margin invented' );

	$ta = $after['cohorts']['taller']; $tb = $before['cohorts']['taller'];
	$delta = static fn( $k ) => $ta[ $k ] - $tb[ $k ];
	$c( 4 === $delta( 'people' ), 'people a, b, c, x counted once each' );
	$c( 300000 === $delta( 'entry' ) && 35000 === $delta( 'same_order_goods' ), 'cohort: entry and same-order products summed once per order' );
	$w = static fn( $r, $k ) => $r['windows'][90][ $k ];
	$c( 3 === $w( $ta, 'eligible' ) - $w( $tb, 'eligible' ) && 1 === $w( $ta, 'immature' ) - $w( $tb, 'immature' ), '90 days: c is immature, not counted as a non-buyer' );
	$later = $w( $ta, 'revenue' ) - $w( $tb, 'revenue' );
	$c( 37000 === $later && 2 === $w( $ta, 'orders' ) - $w( $tb, 'orders' ), '90 days: the second booking order of x is not a later sale' );
	$mature_total = $totals[ $e( 'a' ) ] + $totals[ $e( 'b' ) ] + $totals[ $e( 'x' ) ];
	$c( $mature_total === 300000 + 35000 + $later - 60000, 'revenue per customer equals their orders, nothing counted twice' );
	$c( 1 === $after['unlinked']['bookings'] - $before['unlinked']['bookings'] && 1 === $after['unlinked']['seats'] - $before['unlinked']['seats'], 'unlinked booking declared apart' );
	$c( 0 === $after['cohorts']['base']['people'] - $before['cohorts']['base']['people'], 'attendees never enter the comparison group' );

	$rows = bsc_workshops_continuity_csv_rows( $after );
	$flat = wp_json_encode( $rows );
	$date_rows = array_values( array_filter( $rows, static fn( $r ) => 'fecha_taller' === $r[0] && false !== strpos( $r[1], $tag ) ) );
	$c( 2 === count( $date_rows ), 'CSV has one row per synthetic date' );
	$c( 'ventana inmadura' === $date_rows[1][9] && 24000 === (int) $date_rows[0][10] && false !== strpos( $date_rows[0][11], 'margen 130000' ), 'CSV: immature marked, cost per attendee and margin' );
	$c( false === strpos( $flat, 'example.invalid' ), 'CSV carries no personal data' );
	$c( count( array_unique( array_map( 'count', $rows ) ) ) === 1, 'CSV rows are rectangular' );

	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	if ( $admins ) {
		wp_set_current_user( (int) $admins[0] );
	}
	if ( ! function_exists( 'bsc_business_can_view' ) ) {
		// Admin screens are not loaded from the CLI; same rule as plugins/bsc-business/admin.php for an administrator.
		function bsc_business_can_view(): bool { return current_user_can( 'manage_woocommerce' ); }
	}
	if ( bsc_business_can_view() ) {
		ob_start();
		bsc_reports_tab_continuidad_talleres();
		$html = (string) ob_get_clean();
		$c( false !== strpos( $html, 'Costo por asistente' ) && false !== strpos( $html, 'ventana inmadura' ) && false !== strpos( $html, 'bsc_workshops_continuity_cost' ), 'admin tab shows the per-date table and the cost form' );
		$c( false === strpos( $html, 'example.invalid' ), 'admin tab carries no personal data' );
	} else {
		$c( true, 'admin tab render skipped: no local user with report access' );
	}
	$c( true === bsc_workshops_continuity_save_cost( $post, 'old', '' ) && '' === get_post_meta( $post, '_bsc_workshop_date_costs', true ), 'empty cost clears the record' );
} finally {
	wp_set_current_user( $prev_user );
	remove_filter( 'bsc_workshops_continuity_min_sample', $min );
	foreach ( $made_orders as $id ) {
		$wpdb->delete( $table, array( 'order_id' => $id ) );
		$o = wc_get_order( $id );
		if ( $o ) { $o->delete( true ); }
	}
	foreach ( $made_posts as $id ) { wp_delete_post( $id, true ); }
}
$left_meta   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_value LIKE %s", '%' . $wpdb->esc_like( $tag ) . '%' ) );
$left_orders = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE billing_email LIKE %s", '%' . $wpdb->esc_like( $tag ) . '%' ) );
$left_rows   = $made_orders ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE order_id IN (" . implode( ',', array_map( 'intval', $made_orders ) ) . ')' ) : 0;
$left_posts  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", '%' . $wpdb->esc_like( $tag ) . '%' ) );
$c( 0 === $left_meta + $left_orders + $left_rows + $left_posts, 'synthetic data deleted' );
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
