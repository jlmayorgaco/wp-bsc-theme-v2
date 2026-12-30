<?php
/**
 * RET-02: workshop continuity report. Uses synthetic orders and deletes them afterwards.
 * Compares the report before and after, because the local database is a copy of production.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };

// 1. Pure calculation.
$now = 1000 * DAY_IN_SECONDS;
$d   = DAY_IN_SECONDS;
$people = array(
	array( 'key' => 'a', 'anchor' => $now - 200 * $d, 'order_id' => 1, 'entry' => 100, 'goods' => 50 ),
	array( 'key' => 'b', 'anchor' => $now - 200 * $d, 'order_id' => 2, 'entry' => 100, 'goods' => 0 ),
	array( 'key' => 'c', 'anchor' => $now - 200 * $d, 'order_id' => 3, 'entry' => 100, 'goods' => 0 ),
	array( 'key' => 'd', 'anchor' => $now - 20 * $d, 'order_id' => 4, 'entry' => 100, 'goods' => 0 ),
);
$buys = array(
	array( 'key' => 'a', 'ts' => $now - 200 * $d - 5, 'order_id' => 1, 'amount' => 999, 'items' => array( 7 => 1 ) ), // booking order itself
	array( 'key' => 'a', 'ts' => $now - 170 * $d, 'order_id' => 10, 'amount' => 300, 'items' => array( 7 => 2 ) ),   // day 30
	array( 'key' => 'a', 'ts' => $now - 120 * $d, 'order_id' => 11, 'amount' => 500, 'items' => array( 8 => 1 ) ),   // day 80
	array( 'key' => 'b', 'ts' => $now - 210 * $d, 'order_id' => 12, 'amount' => 70, 'items' => array( 7 => 1 ) ), // before the workshop
	array( 'key' => 'c', 'ts' => $now - 100 * $d, 'order_id' => 13, 'amount' => 800, 'items' => array( 9 => 1 ) ),   // day 100, outside 90
	array( 'key' => 'd', 'ts' => $now - 10 * $d, 'order_id' => 14, 'amount' => 400, 'items' => array( 7 => 1 ) ),
);
$r = bsc_workshops_continuity_compute( array( 'taller' => $people ), $buys, $now, 3 )['taller'];
$c( 4 === $r['people'] && 400 === $r['entry'] && 50 === $r['same_order_goods'], 'entry and same-order goods are kept apart' );
$w = $r['windows'];
$c( 3 === $w[30]['eligible'] && 1 === $w[30]['immature'], 'immature window excluded at 30 days' );
$c( 1 === $w[30]['buyers'] && 300 === $w[30]['revenue'], '30 days: one buyer, booking order not counted' );
$c( 1 === $w[60]['buyers'] && 300 === $w[60]['revenue'], '60 days' );
$c( 1 === $w[90]['buyers'] && 800 === $w[90]['revenue'] && 2 === $w[90]['orders'], '90 days: day-100 purchase and pre-workshop purchase excluded' );
$c( 33.3 === $w[90]['rate'] && 267 === $w[90]['per_person'], 'rate and per-person revenue' );
$c( array( 7 => 2, 8 => 1 ) === $r['products'], 'products by units' );
$s = bsc_workshops_continuity_compute( array( 'taller' => $people ), $buys, $now, 4 )['taller'];
$c( null === $s['windows'][30]['rate'] && array() === $s['products'], 'small sample hides rate and products' );

// 2. Synthetic orders, report delta.
global $wpdb;
$table = bsc_workshops_table();
$tag   = 'ret02-' . wp_generate_password( 8, false );
$made_orders = array(); $made_posts = array();
$min = static fn() => 1;
add_filter( 'bsc_workshops_continuity_min_sample', $min );
$before = bsc_workshops_continuity_report( 12, time() );
try {
	$product = new WC_Product_Simple();
	$product->set_name( 'Prueba ' . $tag ); $product->set_regular_price( '1000' ); $product->set_status( 'private' ); $product->save();
	$made_posts[] = $product->get_id();
	$start = time() - 120 * DAY_IN_SECONDS;
	$recent = time() - 10 * DAY_IN_SECONDS;
	$future = time() + 10 * DAY_IN_SECONDS;
	$post = wp_insert_post( array( 'post_type' => 'bsc_workshop', 'post_title' => 'Taller ' . $tag, 'post_status' => 'private' ) );
	$made_posts[] = $post;
	update_post_meta( $post, '_bsc_workshop_settings', array( 'price' => 50000, 'slots' => array(
		'old' => array( 'label' => 'a', 'capacity' => 20, 'start' => $start, 'open' => false ),
		'new' => array( 'label' => 'b', 'capacity' => 20, 'start' => $recent, 'open' => false ),
		'fut' => array( 'label' => 'c', 'capacity' => 20, 'start' => $future, 'open' => false ),
	) ) );
	$mk = function ( string $email, int $paid_ts, array $workshop, array $goods ) use ( &$made_orders, $product, $post, $table, $wpdb ) {
		$o = wc_create_order();
		$o->set_billing_email( $email );
		$o->set_payment_method( 'bsc_test' );
		if ( $workshop ) {
			$i = new WC_Order_Item_Product(); $i->set_product( $product ); $i->set_quantity( $workshop['seats'] ); $i->set_total( 50000 * $workshop['seats'] );
			$i->add_meta_data( '_bsc_workshop_id', $post, true ); $i->add_meta_data( '_bsc_workshop_slot', $workshop['slot'], true ); $o->add_item( $i );
		}
		foreach ( $goods as $amount ) {
			$i = new WC_Order_Item_Product(); $i->set_product( $product ); $i->set_quantity( 1 ); $i->set_total( $amount ); $o->add_item( $i );
		}
		$o->set_total( array_sum( $goods ) + 50000 * ( $workshop['seats'] ?? 0 ) );
		$o->set_status( 'completed' );
		$o->set_date_paid( $paid_ts );
		$o->save();
		$made_orders[] = $o->get_id();
		if ( $workshop ) {
			$wpdb->insert( $table, array( 'workshop_id' => $post, 'slot_key' => $workshop['slot'], 'order_id' => $o->get_id(), 'email_hash' => hash( 'sha256', 'order:' . $o->get_id() ),
				'name' => 'Prueba', 'email' => $email, 'seats' => $workshop['seats'], 'amount' => 50000 * $workshop['seats'], 'status' => 'confirmed', 'created_at' => time() ) );
		}
		return $o;
	};
	$e = static fn( $n ) => $n . '.' . $tag . '@example.invalid';
	$d = DAY_IN_SECONDS;
	// Attendees: p1 buys 40 days later, p2 never, p3 buys the same day inside the entry order and 20 days later, p4 recent, p5 future, p6 unlinked.
	$mk( $e( 'p1' ), $start - 3 * $d, array( 'slot' => 'old', 'seats' => 1 ), array() );
	$mk( $e( 'p1' ), $start + 40 * $d, array(), array( 20000 ) );
	$mk( $e( 'p2' ), $start - 3 * $d, array( 'slot' => 'old', 'seats' => 2 ), array() );
	$mk( $e( 'p3' ), $start - 3 * $d, array( 'slot' => 'old', 'seats' => 1 ), array( 15000 ) );
	$mk( $e( 'p3' ), $start + 20 * $d, array(), array( 30000 ) );
	$mk( $e( 'p4' ), $recent - 2 * $d, array( 'slot' => 'new', 'seats' => 1 ), array() );
	$mk( $e( 'p5' ), time() - $d, array( 'slot' => 'fut', 'seats' => 1 ), array() );
	$mk( '', time() - $d, array( 'slot' => 'old', 'seats' => 3 ), array() );
	// Baseline: q1 buys twice (second 50 days later), q2 once.
	$mk( $e( 'q1' ), $start, array(), array( 40000 ) );
	$mk( $e( 'q1' ), $start + 50 * $d, array(), array( 10000 ) );
	$mk( $e( 'q2' ), $start, array(), array( 40000 ) );

	$after = bsc_workshops_continuity_report( 12, time() );
	$t = static fn( $r, $k ) => $r['cohorts']['taller'];
	$delta = static fn( $a, $b ) => $a - $b;
	$ta = $after['cohorts']['taller']; $tb = $before['cohorts']['taller'];
	$c( 4 === $delta( $ta['people'], $tb['people'] ), 'attendees p1 to p4 counted once each' );
	$c( 1 === $delta( $after['unlinked']['bookings'], $before['unlinked']['bookings'] ) && 3 === $delta( $after['unlinked']['seats'], $before['unlinked']['seats'] ), 'unlinked booking declared, not guessed' );
	$c( 1 === $delta( $after['upcoming'], $before['upcoming'] ), 'future workshop excluded' );
	$c( 250000 === $delta( $ta['entry'], $tb['entry'] ) , 'entry revenue counts entry lines only (5 seats at 50k)' );
	$c( 15000 === $delta( $ta['same_order_goods'], $tb['same_order_goods'] ), 'goods inside the entry order kept apart' );
	$wa = $ta['windows']; $wb = $tb['windows'];
	$c( 3 === $delta( $wa[90]['eligible'], $wb[90]['eligible'] ) && 1 === $delta( $wa[90]['immature'], $wb[90]['immature'] ), '90 days: p4 is immature' );
	$c( 2 === $delta( $wa[90]['buyers'], $wb[90]['buyers'] ) && 50000 === $delta( $wa[90]['revenue'], $wb[90]['revenue'] ), '90 days: p1 and p3 bought later; entry orders not double counted' );
	$c( 1 === $delta( $wa[30]['buyers'], $wb[30]['buyers'] ) && 30000 === $delta( $wa[30]['revenue'], $wb[30]['revenue'] ), '30 days: only p3' );
	$ba = $after['cohorts']['base']; $bb = $before['cohorts']['base'];
	$c( 2 === $delta( $ba['people'], $bb['people'] ), 'baseline: two non-attendees' );
	$c( 1 === $delta( $ba['windows'][60]['buyers'], $bb['windows'][60]['buyers'] ) && 10000 === $delta( $ba['windows'][60]['revenue'], $bb['windows'][60]['revenue'] ), 'baseline follow-up at 60 days' );
	$rows = bsc_workshops_continuity_csv_rows( $after );
	$flat = json_encode( $rows );
	$c( false === strpos( $flat, 'example.invalid' ), 'CSV carries no personal data' );
	$c( count( $rows[0] ) === count( $rows[1] ), 'CSV rows are rectangular' );
	remove_filter( 'bsc_workshops_continuity_min_sample', $min );
	$c( 'muestra insuficiente' === bsc_workshops_continuity_csv_rows( bsc_workshops_continuity_report( 12, time() ) )[1][7] || is_numeric( bsc_workshops_continuity_csv_rows( bsc_workshops_continuity_report( 12, time() ) )[1][7] ), 'CSV marks small samples or shows a rate' );
} finally {
	foreach ( $made_orders as $id ) {
		$wpdb->delete( $table, array( 'order_id' => $id ) );
		$o = wc_get_order( $id );
		if ( $o ) { $o->delete( true ); }
	}
	foreach ( $made_posts as $id ) { wp_delete_post( $id, true ); }
}
$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_value LIKE %s", '%' . $wpdb->esc_like( $tag ) . '%' ) );
$c( 0 === $left, 'synthetic data deleted' );
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
