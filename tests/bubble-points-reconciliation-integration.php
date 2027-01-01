<?php
/**
 * RET-04 (#195): Bubble Points end-to-end cases against local WooCommerce (HPOS).
 * Guest, account without balance, account with balance, two tabs / double submit,
 * store coupon together with a points coupon, repeated purchase and status changes,
 * partial and total refund, and a reconciliation of the ledger against the orders.
 * Synthetic users (@example.test), product, coupons and orders only; all removed in finally.
 * Run: BSC_LOCAL_INTEGRATION=1 php tests/bubble-points-reconciliation-integration.php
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
add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );

final class BSC_RET04_Reply extends Exception {}
if ( ! function_exists( 'bsc_bp_ajax_redeem_points' ) ) {
	require_once get_stylesheet_directory() . '/plugins/bubble-points/ajax/redeem.php';
}

global $wpdb;
$ok  = 0;
$bad = 0;
$c   = static function ( $result, string $label ) use ( &$ok, &$bad ): void {
	echo ( $result ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	$result ? ++$ok : ++$bad;
};
$table      = bsc_bp_table();
$user_ids   = array();
$order_ids  = array();
$coupon_ids = array();
$product_id = 0;
$tag        = strtolower( wp_generate_password( 6, false, false ) );

$rows = static function ( int $order_id, string $reason ) use ( $wpdb, $table ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE order_id = %d AND reason = %s", $order_id, $reason ) );
};
$user_rows = static function ( int $user_id ) use ( $wpdb, $table ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d", $user_id ) );
};
$order_net = static function ( int $order_id ) use ( $wpdb, $table ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(delta),0) FROM {$table} WHERE order_id = %d", $order_id ) );
};
$new_user = static function ( string $label ) use ( &$user_ids, $tag ): int {
	$id = wp_insert_user( array(
		'user_login' => 'ret04_' . $label . '_' . $tag,
		'user_pass'  => wp_generate_password(),
		'user_email' => 'ret04-' . $label . '-' . $tag . '@example.test',
		'role'       => 'customer',
	) );
	$user_ids[] = (int) $id;
	return (int) $id;
};
// Paid order with the synthetic product (coupons apply to product lines, not fees).
$paid_order = static function ( int $user, int $qty, array $coupons = array(), string $status = 'processing' ) use ( &$order_ids, &$product_id ): WC_Order {
	$o = wc_create_order( array( 'customer_id' => $user ) );
	$order_ids[] = $o->get_id();
	$o->set_currency( 'COP' );
	$o->set_payment_method( 'bacs' );
	$o->set_billing_email( $user ? get_userdata( $user )->user_email : 'ret04-guest@example.test' );
	$o->add_product( wc_get_product( $product_id ), $qty );
	$o->calculate_totals( false );
	foreach ( $coupons as $code ) {
		$o->apply_coupon( $code );
	}
	$o->set_date_paid( time() );
	$o->save();
	$o->update_status( $status );
	return wc_get_order( $o->get_id() );
};
// Call the real AJAX redeem handler; wp_send_json ends in our wp_die handler.
$rate_key = static fn( int $user ): string => 'bsc_rl_bubble_points_redeem_' . md5( $user > 0 ? 'u' . $user : 'ip' . bsc_get_request_ip() );
$redeem   = static function ( int $user, int $points, string $request_id ) use ( $rate_key ): array {
	wp_set_current_user( $user );
	$_POST = $_REQUEST = array(
		'action'     => 'bsc_redeem_points',
		'nonce'      => wp_create_nonce( 'bsc_redeem_points' ),
		'points'     => (string) $points,
		'request_id' => $request_id,
	);
	add_filter( 'wp_doing_ajax', '__return_true' );
	$die = static fn() => static function () { throw new BSC_RET04_Reply(); };
	add_filter( 'wp_die_ajax_handler', $die, PHP_INT_MAX );
	ob_start();
	try {
		bsc_bp_ajax_redeem_points();
	} catch ( BSC_RET04_Reply $e ) {
		unset( $e );
	} finally {
		$body = (string) ob_get_clean();
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $die, PHP_INT_MAX );
		delete_transient( $rate_key( $user ) );
		$_POST = $_REQUEST = array();
	}
	$json = json_decode( $body, true );
	return is_array( $json ) ? $json : array( 'success' => null, 'data' => array( 'message' => $body ) );
};
$user_coupons = static function ( int $user ): array {
	return get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => 'any', 'author' => $user, 'numberposts' => -1, 'fields' => 'ids' ) );
};

try {
	$product = new WC_Product_Simple();
	$product->set_name( 'RET04 producto sintético ' . $tag );
	$product->set_regular_price( '100000' );
	$product->set_virtual( true );
	$product->set_status( 'publish' );
	$product->set_catalog_visibility( 'hidden' );
	$product_id = $product->save();

	// ---------- Guest: informative benefit only, no balance, cannot redeem ----------
	$guest_lines = html_entity_decode( wp_strip_all_tags( implode( ' ', bsc_bp_benefit_lines( 0, 0, 100 ) ) ), ENT_QUOTES, 'UTF-8' );
	$c( str_contains( $guest_lines, '100 Bubble Points' ) && ! str_contains( $guest_lines, 'saldo' ) && ! str_contains( $guest_lines, 'canjear' ), 'guest sees the informative benefit without a balance or redeem option' );
	$coupons_before = (int) wp_count_posts( 'shop_coupon' )->publish;
	$ledger_before  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	$r = $redeem( 0, 1000, wp_generate_uuid4() );
	$c( false === $r['success'] && str_contains( (string) ( $r['data']['message'] ?? '' ), 'iniciar sesión' ), 'guest redeem request is refused (must log in)' );
	$c( $coupons_before === (int) wp_count_posts( 'shop_coupon' )->publish && $ledger_before === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), 'guest request created no coupon and no ledger row' );
	$g = $paid_order( 0, 1 );
	$c( 100 === (int) $g->get_meta( '_bsc_bp_guest_points', true ) && 0 === $order_net( $g->get_id() ), 'paid guest order keeps 100 pending points outside the ledger' );

	// ---------- Account without balance ----------
	$empty = $new_user( 'sinsaldo' );
	$empty_lines = html_entity_decode( wp_strip_all_tags( implode( ' ', bsc_bp_benefit_lines( $empty, 0, 100 ) ) ), ENT_QUOTES, 'UTF-8' );
	$c( str_contains( $empty_lines, 'Todavía no tienes puntos' ) && str_contains( $empty_lines, 'Te faltan 1.000' ), 'account without balance sees the shortfall' );
	$r = $redeem( $empty, 1000, wp_generate_uuid4() );
	$c( false === $r['success'] && str_contains( (string) ( $r['data']['message'] ?? '' ), 'suficientes' ), 'account without balance cannot redeem' );
	$c( 0 === $user_rows( $empty ) && ! $user_coupons( $empty ) && 0 === bsc_bp_get_balance( $empty ), 'refused redeem leaves no coupon, no ledger row, balance 0' );

	// ---------- Account with balance + repeated purchase with status changes ----------
	$uid = $new_user( 'consaldo' );
	$a   = $paid_order( $uid, 10 ); // 1.000.000 COP => 1.000 points.
	do_action( 'woocommerce_payment_complete', $a->get_id() ); // Gateway retry / second callback.
	bsc_bp_award_order_points( $a->get_id(), 'retry' );
	$a = wc_get_order( $a->get_id() );
	$a->update_status( 'completed' );
	$a = wc_get_order( $a->get_id() );
	$a->update_status( 'processing' );
	$c( 1 === $rows( $a->get_id(), 'order_complete' ) && 1000 === $order_net( $a->get_id() ) && 1000 === bsc_bp_get_balance( $uid ), 'one credit of 1.000 despite retries and processing→completed→processing' );
	$c( 0 === $rows( $a->get_id(), 'order_reconcile' ), 'status changes between paid states add no adjustments' );
	$b = $paid_order( $uid, 1 ); // Second purchase, 100.000 COP => 100 points.
	$b = wc_get_order( $b->get_id() );
	$b->update_status( 'completed' );
	$c( 1 === $rows( $b->get_id(), 'order_complete' ) && 100 === $order_net( $b->get_id() ) && 1100 === bsc_bp_get_balance( $uid ), 'repeat purchase gets its own single credit (balance 1.100)' );
	$with_lines = html_entity_decode( wp_strip_all_tags( implode( ' ', bsc_bp_benefit_lines( $uid, 1100, 100 ) ) ), ENT_QUOTES, 'UTF-8' );
	$c( str_contains( $with_lines, '1.100' ) && str_contains( $with_lines, '75.000' ), 'account with balance sees balance and the coupon it can redeem' );

	// ---------- Two tabs / double submit of the same redeem ----------
	$req = wp_generate_uuid4();
	$c( false === $redeem( $uid, -1000, $req )['success'], 'a negative amount cannot be converted to an authorized redemption' );
	$c( false === $redeem( $uid, 1000, str_repeat( 'a', 36 ) )['success'], 'a malformed request id cannot debit a balance' );
	$c( 1100 === bsc_bp_get_balance( $uid ) && ! $user_coupons( $uid ), 'invalid requests leave balance and coupons intact' );
	$r1  = $redeem( $uid, 1000, $req );
	$c( true === $r1['success'] && 75000 === (int) ( $r1['data']['coupon_value'] ?? 0 ) && 100 === (int) ( $r1['data']['balance_left'] ?? -1 ), 'redeem 1.000 points creates a $75.000 coupon and leaves 100' );
	$r2 = $redeem( $uid, 1000, $req ); // Same request sent again (double click / resend).
	$c( true === $r2['success'] && wc_format_coupon_code( (string) ( $r1['data']['coupon_code'] ?? 'a' ) ) === wc_format_coupon_code( (string) ( $r2['data']['coupon_code'] ?? 'b' ) ) && str_contains( (string) $r2['data']['message'], 'ya se completó' ), 'double submit returns the same coupon' );
	$r3 = $redeem( $uid, 1000, wp_generate_uuid4() ); // Second tab with its own request id.
	$changed = $redeem( $uid, 1470, $req );
	$c( false === $changed['success'] && ! isset( $changed['data']['coupon_code'] ), 'the same request id cannot be reused for another tier' );
	$foreign = $redeem( $empty, 1000, $req );
	$c( false === $foreign['success'] && ! isset( $foreign['data']['coupon_code'] ), 'another account cannot retrieve a coupon by replay' );
	$c( false === $r3['success'], 'second tab cannot spend the same points again' );
	$redeem_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND reason = 'redeem'", $uid ) );
	$coupon_ids  = array_merge( $coupon_ids, $user_coupons( $uid ) );
	$c( 1 === $redeem_rows && 1 === count( $user_coupons( $uid ) ) && 100 === bsc_bp_get_balance( $uid ), 'exactly one debit and one coupon; balance 100' );
	$points_code = wc_format_coupon_code( (string) ( $r1['data']['coupon_code'] ?? '' ) );

	// ---------- Store coupon together with the points coupon ----------
	$store = new WC_Coupon();
	$store->set_code( 'ret04-tienda-' . $tag );
	$store->set_discount_type( 'percent' );
	$store->set_amount( 10 );
	$store_id     = $store->save();
	$coupon_ids[] = $store_id;
	wp_set_current_user( $uid );
	wc_load_cart();
	WC()->cart->empty_cart();
	$added = WC()->cart->add_to_cart( $product_id, 2 );
	$c( (bool) $added && 2 === WC()->cart->get_cart_contents_count(), 'cart holds 2 units ($200.000)' );
	$applied_points = WC()->cart->apply_coupon( $points_code );
	wc_clear_notices();
	$applied_store = WC()->cart->apply_coupon( $store->get_code() );
	$store_notice  = wp_json_encode( wc_get_notices( 'error' ) );
	wc_clear_notices();
	$c( $applied_points && ! $applied_store && array( $points_code ) === WC()->cart->get_applied_coupons(), 'cart: the points coupon is individual use and rejects a second coupon' );
	$c( str_contains( (string) $store_notice, $points_code ) && ( false !== stripos( (string) $store_notice, 'conjunction' ) || false !== stripos( (string) $store_notice, 'otros cup' ) || false !== stripos( (string) $store_notice, 'junto' ) ), 'rejection is for individual use, not another reason' );
	WC()->cart->calculate_totals();
	$c( 125000.0 === (float) WC()->cart->get_total( 'edit' ), 'cart total after the $75.000 points coupon is $125.000' );
	WC()->cart->empty_cart();

	$cp = $paid_order( $uid, 2, array( $points_code ) );
	$c( 125000.0 === (float) $cp->get_total() && 75000.0 === (float) $cp->get_discount_total(), 'order with the points coupon totals $125.000' );
	$c( 1 === $rows( $cp->get_id(), 'order_complete' ) && 125 === $order_net( $cp->get_id() ), 'points are earned on the paid total after the discount (125)' );
	$c( 1 === ( new WC_Coupon( $points_code ) )->get_usage_count(), 'points coupon usage recorded once' );
	$tab2 = wc_create_order( array( 'customer_id' => $uid ) );
	$order_ids[] = $tab2->get_id();
	$tab2->set_billing_email( get_userdata( $uid )->user_email );
	$tab2->add_product( wc_get_product( $product_id ), 1 );
	$tab2->calculate_totals( false );
	$c( is_wp_error( $tab2->apply_coupon( $points_code ) ), 'a second order (other tab) cannot reuse the single-use points coupon' );
	$sc = $paid_order( $uid, 1, array( $store->get_code() ) );
	$c( 90000.0 === (float) $sc->get_total() && 90 === $order_net( $sc->get_id() ), 'store coupon alone: $90.000 paid earns 90 points' );

	// ---------- Partial and total refund ----------
	$rf = $paid_order( $uid, 1 ); // 100 points.
	wc_create_refund( array( 'order_id' => $rf->get_id(), 'amount' => 40000, 'reason' => 'RET04 parcial' ) ); // Hook reconciles.
	bsc_bp_reconcile_order_points( $rf->get_id(), false );
	bsc_bp_reconcile_order_points( $rf->get_id(), false );
	$c( 60 === $order_net( $rf->get_id() ) && 1 === $rows( $rf->get_id(), 'order_reconcile' ), 'partial refund of 40% reverses 40 points once (net 60)' );
	wc_create_refund( array( 'order_id' => $rf->get_id(), 'amount' => 60000, 'reason' => 'RET04 total' ) );
	bsc_bp_reconcile_order_points( $rf->get_id(), false );
	$rf = wc_get_order( $rf->get_id() );
	$c( 'refunded' === $rf->get_status() && 0 === $order_net( $rf->get_id() ) && 2 === $rows( $rf->get_id(), 'order_reconcile' ), 'total refund reverses the rest once (net 0, two adjustments in all)' );
	$c( 1 === $rows( $rf->get_id(), 'order_complete' ), 'refunded order still has a single original credit' );

	// ---------- Reconciliation: ledger vs WooCommerce orders ----------
	// Expected balance: 1000 + 100 + 125 + 90 + 0 - 1000 redeemed = 315.
	$rec = bsc_bp_user_totals_reconciliation( $uid );
	$c( $rec['matches'] && 315 === $rec['ledger_balance'] && 315 === $rec['stored_balance'], 'reconciliation matches: balance 315 = ledger = WooCommerce orders - redeemed' );
	$c( 1315 === $rec['expected_earned'] && 1315 === $rec['ledger_earned'] && 1000 === $rec['redeemed'] && 1000 === $rec['coupon_points'], 'earned 1.315 and redeemed 1.000 agree between ledger, orders and coupons' );
	// Paid orders: 1.000.000 + 100.000 + 125.000 + 90.000 + 100.000 (refunded) ; refunds 100.000.
	$c( 1415000.0 === (float) $rec['paid_total'] && 100000.0 === (float) $rec['refunded_total'] && 1315000.0 === (float) $rec['net_paid'], 'paid, refunded and net cash match the WooCommerce orders ($1.315.000 net)' );
	$c( 75000.0 === (float) $rec['points_discount'], 'points discount granted at checkout is $75.000' );
	$legacy = bsc_bp_reconciliation_report( array( 'user_id' => $uid ) );
	$c( ! $legacy['anomalies'], 'existing movement report also shows no anomalies' );
	$empty_rec = bsc_bp_user_totals_reconciliation( $empty );
	$c( $empty_rec['matches'] && 0 === $empty_rec['orders'] && 0 === $empty_rec['ledger_balance'], 'account without balance reconciles at zero' );

	// The reconciliation detects a paid order whose credit is missing, and is read-only.
	remove_action( 'woocommerce_order_status_changed', 'bsc_bp_award_order_points_on_status_change', 20 );
	remove_action( 'woocommerce_payment_complete', 'bsc_bp_award_order_points_on_payment_complete', 20 );
	$miss = $paid_order( $uid, 1 );
	add_action( 'woocommerce_order_status_changed', 'bsc_bp_award_order_points_on_status_change', 20, 4 );
	add_action( 'woocommerce_payment_complete', 'bsc_bp_award_order_points_on_payment_complete', 20, 1 );
	$rows_before = $user_rows( $uid );
	$rec = bsc_bp_user_totals_reconciliation( $uid );
	$c( ! $rec['matches'] && in_array( 'missing_credit', array_column( $rec['mismatches'], 'type' ), true ) && in_array( $miss->get_id(), array_column( $rec['mismatches'], 'order_id' ), true ), 'paid order without its credit is flagged' );
	$c( $rows_before === $user_rows( $uid ) && 315 === bsc_bp_get_balance( $uid ), 'reconciliation did not write to the ledger or balance' );
	bsc_bp_award_order_points( $miss->get_id(), 'repair' );
	$rec = bsc_bp_user_totals_reconciliation( $uid );
	$c( $rec['matches'] && 415 === $rec['stored_balance'], 'after the single award the totals match again (415)' );
	update_user_meta( $uid, 'bsc_bubble_points', 9999 );
	$rec = bsc_bp_user_totals_reconciliation( $uid );
	$c( in_array( 'balance_mismatch', array_column( $rec['mismatches'], 'type' ), true ), 'stored balance that drifted from the ledger is flagged' );
	update_user_meta( $uid, 'bsc_bubble_points', 415 );
} catch ( Throwable $e ) {
	$c( false, 'unexpected error: ' . get_class( $e ) . ' ' . $e->getMessage() );
} finally {
	if ( function_exists( 'WC' ) && WC()->cart ) {
		WC()->cart->empty_cart();
	}
	wp_set_current_user( 0 );
	foreach ( $order_ids as $id ) {
		wp_clear_scheduled_hook( 'bsc_bp_reconcile_order_points', array( $id ) );
		$wpdb->delete( $table, array( 'order_id' => $id ) );
		$ord = wc_get_order( $id );
		if ( $ord ) {
			foreach ( $ord->get_refunds() as $refund ) {
				$refund->delete( true );
			}
			$ord->delete( true );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'wc-admin_import_orders', array( $id ) );
		}
	}
	foreach ( $user_ids as $id ) {
		$coupon_ids = array_merge( $coupon_ids, get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => 'any', 'author' => $id, 'numberposts' => -1, 'fields' => 'ids' ) ) );
	}
	foreach ( array_unique( $coupon_ids ) as $id ) {
		wp_delete_post( (int) $id, true );
	}
	if ( $product_id ) {
		wp_delete_post( $product_id, true );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $user_ids as $id ) {
		$wpdb->delete( $table, array( 'user_id' => $id ) );
		$wpdb->delete( $wpdb->prefix . 'woocommerce_sessions', array( 'session_key' => (string) $id ) );
		delete_transient( $rate_key( $id ) );
		wp_delete_user( $id );
	}
	delete_transient( $rate_key( 0 ) );
}
$left_users  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_email LIKE %s", '%-' . $wpdb->esc_like( $tag ) . '@example.test' ) );
$left_ledger = $user_ids ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE user_id IN (" . implode( ',', array_map( 'intval', $user_ids ) ) . ')' ) : 0;
$left_meta   = $user_ids ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id IN (" . implode( ',', array_map( 'intval', $user_ids ) ) . ')' ) : 0;
$left_orders = 0;
foreach ( $order_ids as $id ) {
	$left_orders += wc_get_order( $id ) ? 1 : 0;
}
$c( 0 === $left_users && 0 === $left_ledger && 0 === $left_meta && 0 === $left_orders && ! get_post( $product_id ) && ! array_filter( array_map( 'get_post', array_unique( $coupon_ids ) ) ), 'synthetic users, metas, ledger rows, orders, coupons and product removed' );
echo "{$ok} passed, {$bad} failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
