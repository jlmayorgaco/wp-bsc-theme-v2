<?php
/**
 * CAP-04: seats of a workshop date against real WooCommerce orders (HPOS) on the local site.
 *
 * Two buyers for the last seat (in parallel and in a row), expiry, cancellation, payment with
 * repeated status changes and refunds hold or release a seat exactly once. The per-date report
 * keeps the rest of a mixed basket out of workshop revenue and counts it once.
 *
 * Synthetic workshops, products and guest orders without email; everything is deleted at the end.
 * Mail and network are blocked before WordPress loads.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
$cap04_theme = basename( dirname( __DIR__ ) );
$GLOBALS['wp_filter'] = $GLOBALS['wp_filter'] ?? array();
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'cap04_offline' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]      = array( 'function' => static fn() => true, 'accepted_args' => 0 );
foreach ( array( 'pre_option_stylesheet', 'pre_option_template' ) as $cap04_hook ) {
	$GLOBALS['wp_filter'][ $cap04_hook ][10][] = array( 'function' => static fn() => $cap04_theme, 'accepted_args' => 0 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! function_exists( 'bsc_workshops_sync_order' ) ) {
	exit( 2 );
}

// Child process for the race: wait for the start signal, then try to hold the seat of one order.
if ( 'child' === ( $argv[1] ?? '' ) ) {
	$go = (string) ( $argv[3] ?? '' );
	$until = microtime( true ) + 60;
	while ( ! file_exists( $go ) && microtime( true ) < $until ) {
		usleep( 2000 );
	}
	$r = bsc_workshops_sync_order( (int) $argv[2], 'checkout' );
	echo 'CHILD ' . wp_json_encode( is_wp_error( $r ) ? array( 'ok' => false, 'code' => $r->get_error_code(), 'message' => $r->get_error_message() ) : array( 'ok' => true ) ) . PHP_EOL;
	exit( 0 );
}

global $wpdb;
$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };

// 1. Pure report calculation.
$settings = array( 'price' => 50000, 'slots' => array(
	'a' => array( 'label' => 'A', 'capacity' => 10, 'start' => 2000, 'open' => true ),
	'b' => array( 'label' => 'B', 'capacity' => 5, 'start' => 3000, 'open' => true ),
) );
$rows = array(
	array( 'slot_key' => 'a', 'order_id' => 1, 'seats' => 1, 'amount' => 50000, 'status' => 'confirmed', 'hold_until' => 0 ),
	array( 'slot_key' => 'a', 'order_id' => 2, 'seats' => 2, 'amount' => 90000, 'status' => 'confirmed', 'hold_until' => 0 ),
	array( 'slot_key' => 'b', 'order_id' => 2, 'seats' => 1, 'amount' => 50000, 'status' => 'confirmed', 'hold_until' => 0 ),
	array( 'slot_key' => 'b', 'order_id' => 3, 'seats' => 1, 'amount' => 50000, 'status' => 'pending', 'hold_until' => 1500 ),
	array( 'slot_key' => 'b', 'order_id' => 4, 'seats' => 2, 'amount' => 90000, 'status' => 'pending', 'hold_until' => 900 ), // expired hold
);
$goods = array( 1 => 30000, 2 => 20000 );
$r = bsc_workshops_seats_report_compute( $settings, array( 'kit_cost' => 10000, 'fixed_cost' => 60000 ), $rows, $goods, 1000 );
$a = $r['dates']['a']; $b = $r['dates']['b']; $t = $r['totals'];
$c( 3 === $a['sold'] && 0 === $a['held'] && 7 === $a['free'] && 140000 === $a['revenue'], 'pure: date A seats and entry revenue' );
$c( 90000 === $a['cost'] && 50000 === $a['contribution'] && 2 === $a['breakeven'], 'pure: date A cost, contribution and break-even' );
$c( 1 === $b['sold'] && 1 === $b['held'] && 3 === $b['free'] && -20000 === $b['contribution'], 'pure: date B, expired hold frees its seats' );
$c( 50000 === $t['goods'] && 2 === $t['orders'] && 190000 === $t['revenue'], 'pure: basket goods once per order, outside revenue' );
$u = bsc_workshops_seats_report_compute( $settings, array(), $rows, $goods, 1000 );
$c( null === $u['dates']['a']['contribution'] && null === $u['totals']['contribution'] && null === $u['totals']['cost'], 'pure: no registered cost, no contribution shown' );

// 2. Real orders.
$tag = 'cap04-' . wp_generate_password( 8, false, false );
$table = bsc_workshops_table();
$made_orders = array(); $made_posts = array();
$cron_before = _get_cron_array() ?: array();
$mail_now_before = (bool) wp_next_scheduled( 'bsc_workshops_mail_now' );
$rev_before = get_option( 'bsc_workshops_availability_rev', null );
$as_table = $wpdb->prefix . 'actionscheduler_actions';
$as_max = (int) $wpdb->get_var( "SELECT MAX(action_id) FROM {$as_table}" );
$go = '';
$as_mine = static function () use ( $wpdb, $as_table, $as_max, &$made_orders ): array {
	$found = array();
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT action_id, args FROM {$as_table} WHERE action_id > %d AND status = 'pending'", $as_max ) ) as $action ) {
		$args = json_decode( (string) $action->args, true );
		$flat = is_array( $args ) ? array_map( 'intval', array_filter( array_values( $args ), 'is_scalar' ) ) : array();
		if ( array_intersect( $flat, $made_orders ) ) {
			$found[] = (int) $action->action_id;
		}
	}
	return $found;
};
$future = time() + 20 * DAY_IN_SECONDS;
$cleanup = function () use ( &$made_orders, &$made_posts, &$go, $tag, $table, $wpdb, $cron_before, $mail_now_before, $rev_before, $as_mine ): void {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;
	if ( $go && file_exists( $go ) ) {
		unlink( $go );
	}
	foreach ( $made_orders as $id ) {
		$o = wc_get_order( $id );
		if ( $o && $tag === $o->get_meta( '_bsc_cap04_fixture' ) ) {
			foreach ( $o->get_refunds() as $refund ) {
				$refund->delete( true );
			}
			$o->delete( true );
		}
		$wpdb->delete( $table, array( 'order_id' => $id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_type = 'order_note'", $id ) );
		foreach ( array( 'wc_order_stats', 'wc_order_product_lookup', 'wc_order_tax_lookup', 'wc_order_coupon_lookup' ) as $lookup ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$lookup} WHERE order_id = %d OR order_id IN (SELECT id FROM (SELECT order_id AS id FROM {$wpdb->prefix}wc_order_stats WHERE parent_id = %d) x)", $id, $id ) );
		}
	}
	foreach ( $made_posts as $id ) {
		if ( 'bsc_workshop' === get_post_type( $id ) ) {
			$wpdb->delete( $table, array( 'workshop_id' => $id ) );
		}
		wp_delete_post( $id, true );
	}
	// Cron events created for the fixtures.
	foreach ( _get_cron_array() ?: array() as $ts => $hooks ) {
		foreach ( $hooks as $hook => $events ) {
			foreach ( $events as $sig => $event ) {
				$new  = ! isset( $cron_before[ $ts ][ $hook ][ $sig ] );
				$args = (array) $event['args'];
				$mine = $args && in_array( (int) reset( $args ), $made_orders, true );
				if ( $new && ( $mine || ( 'bsc_workshops_mail_now' === $hook && ! $mail_now_before ) ) ) {
					wp_unschedule_event( $ts, $hook, $args );
				}
			}
		}
	}
	// Action Scheduler jobs created for the fixtures.
	foreach ( $as_mine() as $action_id ) {
		ActionScheduler::store()->delete_action( $action_id );
	}
	if ( null === $rev_before ) {
		delete_option( 'bsc_workshops_availability_rev' );
	} else {
		update_option( 'bsc_workshops_availability_rev', $rev_before, false );
	}
};
// A fatal error skips finally: the shutdown hook still cleans up.
register_shutdown_function( $cleanup );
try {
	$mk_product = function ( string $name ) use ( &$made_posts, $tag ) {
		$p = new WC_Product_Simple();
		$p->set_name( $name . ' ' . $tag ); $p->set_regular_price( '1000' ); $p->set_status( 'private' ); $p->set_virtual( true ); $p->set_manage_stock( false );
		$p->save();
		$made_posts[] = $p->get_id();
		return $p;
	};
	$entry = $mk_product( 'Entrada prueba' );
	$item  = $mk_product( 'Producto prueba' );
	$mk_workshop = function ( array $slots, array $costs = array() ) use ( &$made_posts, $tag, $future ) {
		$id = wp_insert_post( array( 'post_type' => 'bsc_workshop', 'post_title' => 'Taller ' . $tag, 'post_status' => 'publish' ) );
		$made_posts[] = $id;
		update_post_meta( $id, '_bsc_workshop_demo', 1 );
		$data = array();
		foreach ( $slots as $key => $capacity ) {
			$data[ $key ] = array( 'label' => 'Fecha ' . $key, 'capacity' => $capacity, 'start' => $future + count( $data ) * DAY_IN_SECONDS, 'open' => true );
		}
		update_post_meta( $id, '_bsc_workshop_settings', array( 'price' => 50000, 'venue' => '', 'image' => 0, 'slots' => $data ) );
		if ( $costs ) {
			update_post_meta( $id, '_bsc_workshop_costs', $costs );
		}
		return $id;
	};
	// Lines: array( workshop, slot, seats, total ) or array( 0, '', 1, total ) for goods.
	$mk_order = function ( array $lines ) use ( &$made_orders, $entry, $item, $tag ) {
		$o = wc_create_order();
		$o->set_payment_method( 'bacs' );
		$o->set_billing_first_name( 'Prueba' );
		$sum = 0;
		foreach ( $lines as $line ) {
			list( $w, $slot, $seats, $total ) = $line;
			$i = new WC_Order_Item_Product();
			$i->set_product( $w ? $entry : $item ); $i->set_quantity( $seats ); $i->set_subtotal( $total ); $i->set_total( $total );
			if ( $w ) {
				$i->add_meta_data( '_bsc_workshop_id', $w, true );
				$i->add_meta_data( '_bsc_workshop_slot', $slot, true );
			}
			$o->add_item( $i );
			$sum += $total;
		}
		$o->set_total( $sum );
		$o->update_meta_data( '_bsc_cap04_fixture', $tag );
		$o->save();
		$made_orders[] = $o->get_id();
		return $o->get_id();
	};
	$rows_of = static fn( int $order ) => $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d", $order ) );
	$live = static function ( array $orders ) use ( $wpdb, $table ): int {
		$in = implode( ',', array_map( 'intval', $orders ) );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE order_id IN ({$in}) AND status <> 'cancelled'" );
	};
	$used = static function ( int $w, string $slot ): int {
		return (int) ( bsc_workshops_counts( $w )[ $slot ] ?? 0 );
	};
	$pay = static function ( int $id ): void {
		wc_get_order( $id )->payment_complete( 'cap04-' . $id );
	};
	$notes = static function ( int $id ): int {
		$n = 0;
		foreach ( wc_get_order_notes( array( 'order_id' => $id ) ) as $note ) {
			$n += false !== strpos( $note->content, 'Reserva de taller pendiente de revisión' ) ? 1 : 0;
		}
		return $n;
	};

	$w1 = $mk_workshop( array( 'last' => 1, 'exp' => 1, 'pay' => 3 ) );

	// 2a. Two buyers race for the last seat in separate processes.
	$ra = $mk_order( array( array( $w1, 'last', 1, 50000 ) ) );
	$rb = $mk_order( array( array( $w1, 'last', 1, 50000 ) ) );
	$go = get_temp_dir() . 'bsc-' . $tag . '-go';
	$procs = array();
	foreach ( array( $ra, $rb ) as $order_id ) {
		$cmd = array( PHP_BINARY );
		if ( php_ini_loaded_file() ) {
			array_push( $cmd, '-c', php_ini_loaded_file() );
		}
		array_push( $cmd, __FILE__, 'child', (string) $order_id, $go );
		$pipes = array();
		$p = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$procs[] = array( $p, $pipes );
	}
	sleep( 4 ); // Both children load WordPress and wait for the signal.
	touch( $go );
	$results = array();
	foreach ( $procs as list( $p, $pipes ) ) {
		$out = is_resource( $p ) ? stream_get_contents( $pipes[1] ) : '';
		if ( is_resource( $p ) ) {
			stream_get_contents( $pipes[2] );
			fclose( $pipes[1] ); fclose( $pipes[2] ); proc_close( $p );
		}
		$results[] = preg_match( '/^CHILD (.+)$/m', (string) $out, $m ) ? json_decode( $m[1], true ) : null;
	}
	$wins = count( array_filter( $results, static fn( $x ) => ! empty( $x['ok'] ) ) );
	$lost = array_values( array_filter( $results, static fn( $x ) => is_array( $x ) && empty( $x['ok'] ) ) );
	$c( 2 === count( array_filter( $results ) ) && 1 === $wins, 'race: two parallel checkouts, exactly one holds the last seat' );
	$c( isset( $lost[0] ) && 'bsc_workshop_full' === $lost[0]['code'] && false !== strpos( $lost[0]['message'], 'Ya no quedan suficientes cupos' ), 'race: the other gets a clear "no seats" message' );
	$c( 1 === $used( $w1, 'last' ) && 1 === $live( array( $ra, $rb ) ), 'race: one seat used, no oversell' );
	$winner = $rows_of( $ra ) && 'pending' === $rows_of( $ra )[0]->status ? $ra : $rb;
	$loser  = $winner === $ra ? $rb : $ra;

	// 2b. A third buyer in a row gets the same message at checkout.
	$rc = $mk_order( array( array( $w1, 'last', 1, 50000 ) ) );
	$msg = '';
	try {
		bsc_workshops_reserve_checkout( wc_get_order( $rc ) );
	} catch ( Exception $e ) {
		$msg = $e->getMessage();
	}
	$c( false !== strpos( $msg, 'Ya no quedan suficientes cupos' ) && ! $rows_of( $rc ), 'sequential: checkout for a full date is refused with a message and writes nothing' );

	// 2c. The loser pays anyway (e.g. a late bank confirmation): no oversell, staff gets a note.
	$pay( $winner );
	$pay( $loser );
	$c( 'confirmed' === $rows_of( $winner )[0]->status && 1 === $used( $w1, 'last' ) && 1 === $live( array( $ra, $rb, $rc ) ), 'payment: winner confirmed, late payer does not oversell' );
	$c( $notes( $loser ) >= 1 && ! $rows_of( $loser ), 'payment: late payer flagged once for review' );

	// 2d. Expiry releases once; a stale expiry does not touch the next buyer.
	$ed = $mk_order( array( array( $w1, 'exp', 1, 50000 ) ) );
	$c( true === bsc_workshops_sync_order( $ed, 'checkout' ) && 'pending' === $rows_of( $ed )[0]->status && 1 === $used( $w1, 'exp' ), 'expiry: pending order holds the seat' );
	$until = (int) $rows_of( $ed )[0]->hold_until;
	$c( $until > time() && wp_next_scheduled( 'bsc_workshops_expire_order', array( $ed, $until ) ), 'expiry: release scheduled at the hold deadline' );
	$wpdb->update( $table, array( 'hold_until' => time() - 5 ), array( 'order_id' => $ed ) ); // The deadline passes.
	$c( 0 === $used( $w1, 'exp' ), 'expiry: an expired hold no longer counts' );
	do_action( 'bsc_workshops_expire_order', $ed, $until );
	$first = $rows_of( $ed );
	do_action( 'bsc_workshops_expire_order', $ed, $until );
	$second = $rows_of( $ed );
	$c( 1 === count( $second ) && 'cancelled' === $second[0]->status && $first == $second, 'expiry: released once, a second run changes nothing' );
	$ee = $mk_order( array( array( $w1, 'exp', 1, 50000 ) ) );
	$c( true === bsc_workshops_sync_order( $ee, 'checkout' ) && 1 === $used( $w1, 'exp' ), 'expiry: the freed seat can be sold again' );
	$pay( $ed );
	$c( 'cancelled' === $rows_of( $ed )[0]->status && 1 === $used( $w1, 'exp' ) && $notes( $ed ) >= 1, 'expiry: payment after expiry on a resold seat does not oversell' );

	// 2e. Cancelling releases once; repeated status events are no-ops.
	wc_get_order( $ee )->update_status( 'cancelled' );
	$c( 'cancelled' === $rows_of( $ee )[0]->status && 0 === $used( $w1, 'exp' ), 'cancel: pending order cancelled frees the seat' );
	do_action( 'woocommerce_order_status_changed', $ee, 'pending', 'cancelled', wc_get_order( $ee ) );
	do_action( 'bsc_workshops_expire_order', $ee, time() );
	$c( 1 === count( $rows_of( $ee ) ) && 'cancelled' === $rows_of( $ee )[0]->status && 0 === $used( $w1, 'exp' ), 'cancel: repeated events release nothing more' );
	$ef = $mk_order( array( array( $w1, 'exp', 1, 50000 ) ) );
	bsc_workshops_sync_order( $ef, 'checkout' );
	do_action( 'bsc_workshops_expire_order', $ed, $until ); // Stale events of old orders.
	do_action( 'woocommerce_order_status_changed', $ee, 'pending', 'cancelled', wc_get_order( $ee ) );
	$c( 'pending' === $rows_of( $ef )[0]->status && 1 === $used( $w1, 'exp' ), 'cancel: stale events of other orders keep the new hold' );

	// 2f. Confirmation consumes once across repeated status changes.
	$og = $mk_order( array( array( $w1, 'pay', 2, 90000 ) ) );
	bsc_workshops_sync_order( $og, 'checkout' );
	$pay( $og );
	$once = $rows_of( $og );
	$o = wc_get_order( $og );
	$o->update_status( 'completed' );
	do_action( 'woocommerce_payment_complete', $og );
	do_action( 'bsc_workshops_retry_order', $og, 'status' );
	wc_get_order( $og )->update_status( 'processing' );
	$again = $rows_of( $og );
	$c( 1 === count( $again ) && 'confirmed' === $again[0]->status && 2 === (int) $again[0]->seats && 90000 === (int) $again[0]->amount, 'confirm: one confirmed booking with 2 seats and entry amount' );
	$c( 2 === $used( $w1, 'pay' ) && $once[0]->created_at === $again[0]->created_at && $once[0]->id === $again[0]->id, 'confirm: status changes do not consume again' );
	$oh = $mk_order( array( array( $w1, 'pay', 2, 90000 ) ) );
	$c( is_wp_error( bsc_workshops_sync_order( $oh, 'checkout' ) ) && 2 === $used( $w1, 'pay' ), 'confirm: two more seats with one left is refused' );

	// 2g. Full refund releases once.
	$line = array_key_first( wc_get_order( $og )->get_items() );
	wc_create_refund( array( 'order_id' => $og, 'amount' => 90000, 'line_items' => array( $line => array( 'qty' => 2, 'refund_total' => 90000 ) ), 'refund_payment' => false, 'restock_items' => false ) );
	$c( 'refunded' === wc_get_order( $og )->get_status() && 'cancelled' === $rows_of( $og )[0]->status && 0 === $used( $w1, 'pay' ), 'refund: full refund frees both seats' );
	do_action( 'woocommerce_order_refunded', $og, 0 );
	do_action( 'woocommerce_order_status_changed', $og, 'processing', 'refunded', wc_get_order( $og ) );
	$c( 1 === count( $rows_of( $og ) ) && 'cancelled' === $rows_of( $og )[0]->status && 0 === $used( $w1, 'pay' ), 'refund: repeated refund events release nothing more' );

	// 2h. Mixed order: refunding goods keeps the seat; refunding the entry releases it while the order stays open.
	$oi = $mk_order( array( array( $w1, 'pay', 1, 50000 ), array( 0, '', 1, 30000 ) ) );
	bsc_workshops_sync_order( $oi, 'checkout' );
	$pay( $oi );
	$lines = array_keys( wc_get_order( $oi )->get_items() );
	wc_create_refund( array( 'order_id' => $oi, 'amount' => 15000, 'line_items' => array( $lines[1] => array( 'qty' => 0, 'refund_total' => 15000 ) ), 'refund_payment' => false, 'restock_items' => false ) );
	$r1 = $rows_of( $oi )[0];
	$c( 'confirmed' === $r1->status && 50000 === (int) $r1->amount && 1 === $used( $w1, 'pay' ), 'mixed refund: goods refund leaves the seat and entry amount' );
	wc_create_refund( array( 'order_id' => $oi, 'amount' => 50000, 'line_items' => array( $lines[0] => array( 'qty' => 1, 'refund_total' => 50000 ) ), 'refund_payment' => false, 'restock_items' => false ) );
	$c( 'processing' === wc_get_order( $oi )->get_status() && 'cancelled' === $rows_of( $oi )[0]->status && 0 === $used( $w1, 'pay' ), 'mixed refund: entry refund frees the seat, order stays open' );
	do_action( 'woocommerce_order_refunded', $oi, 0 );
	$c( 1 === count( $rows_of( $oi ) ) && 0 === $used( $w1, 'pay' ), 'mixed refund: released once' );

	// 3. Report from real orders.
	$w2 = $mk_workshop( array( 'r1' => 10, 'r2' => 5 ), array( 'kit_cost' => 10000, 'fixed_cost' => 60000 ) );
	$ok_k = $mk_order( array( array( $w2, 'r1', 1, 50000 ), array( 0, '', 1, 30000 ) ) );
	$ok_l = $mk_order( array( array( $w2, 'r1', 2, 90000 ), array( $w2, 'r2', 1, 50000 ), array( 0, '', 1, 20000 ) ) );
	$ok_m = $mk_order( array( array( $w2, 'r2', 1, 50000 ) ) );
	$ok_n = $mk_order( array( array( $w2, 'r1', 1, 50000 ) ) );
	foreach ( array( $ok_k, $ok_l, $ok_m, $ok_n ) as $id ) {
		bsc_workshops_sync_order( $id, 'checkout' );
	}
	$pay( $ok_k ); $pay( $ok_l ); $pay( $ok_n );
	wc_get_order( $ok_n )->update_status( 'cancelled' );
	$rep = bsc_workshops_seats_report( $w2 );
	$d1 = $rep['dates']['r1']; $d2 = $rep['dates']['r2']; $tt = $rep['totals'];
	$c( 3 === $d1['sold'] && 7 === $d1['free'] && 140000 === $d1['revenue'] && 90000 === $d1['cost'] && 50000 === $d1['contribution'], 'report: date 1 sold, free, entry revenue, cost, contribution' );
	$c( 1 === $d2['sold'] && 1 === $d2['held'] && 3 === $d2['free'] && 50000 === $d2['revenue'] && -20000 === $d2['contribution'], 'report: date 2 counts the pending hold apart from sales' );
	$baskets = (int) wc_get_order( $ok_k )->get_total() + (int) wc_get_order( $ok_l )->get_total();
	$c( 190000 === $tt['revenue'] && 50000 === $tt['goods'] && 2 === $tt['orders'] && 2 === $tt['mixed_orders'] && 240000 === $baskets, 'report: entries 190k of 240k in baskets; goods 50k counted once (not 70k)' );
	$c( 160000 === $tt['cost'] && 30000 === $tt['contribution'] && 2 === $d1['breakeven'], 'report: totals cost, contribution and break-even' );
	// The permission guard lives in BSC Admin, which only loads in wp-admin: this CLI run stands in for it.
	if ( ! function_exists( 'bsc_business_can_view' ) ) {
		function bsc_business_can_view(): bool {
			return true;
		}
	}
	require_once ABSPATH . 'wp-admin/includes/template.php';
	ob_start();
	bsc_reports_tab_plazas_talleres();
	$html = (string) ob_get_clean();
	$c( false !== strpos( $html, $tag ) && false !== strpos( $html, '$140.000' ) && false !== strpos( $html, '$50.000</strong>' ), 'report tab renders the synthetic workshop' );
} finally {
	$cleanup();
}

// Nothing synthetic is left.
$ids = $made_orders ? implode( ',', array_map( 'intval', $made_orders ) ) : '0';
$posts = $made_posts ? implode( ',', array_map( 'intval', $made_posts ) ) : '0';
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE id IN ({$ids}) OR parent_order_id IN ({$ids})" )
	+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key = '_bsc_cap04_fixture'" )
	+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE order_id IN ({$ids}) OR workshop_id IN ({$posts})" )
	+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID IN ({$posts})" )
	+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID IN ({$ids})" )
	+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_stats WHERE order_id IN ({$ids}) OR parent_id IN ({$ids})" )
	+ count( $as_mine() );
$cron_left = 0;
foreach ( _get_cron_array() ?: array() as $hooks ) {
	foreach ( $hooks as $events ) {
		foreach ( $events as $event ) {
			$args = (array) $event['args'];
			$cron_left += $args && in_array( (int) reset( $args ), $made_orders, true ) ? 1 : 0;
		}
	}
}
$c( 0 === $left && 0 === $cron_left && count( $made_orders ) > 0, 'synthetic orders, refunds, bookings, posts, notes, jobs and cron events deleted' );
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
