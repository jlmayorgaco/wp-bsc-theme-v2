<?php
/**
 * #368: autonomous, assisted and unknown sales on real WooCommerce (HPOS) orders.
 * Synthetic orders and users only; everything created here is deleted in finally. No mail, no network.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
$GLOBALS['wp_filter'] = $GLOBALS['wp_filter'] ?? array();
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 1 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
bsc_business_load();
require_once __DIR__ . '/../plugins/bsc-business/assistance.php';
require_once __DIR__ . '/../plugins/bsc-business/warehouse/Projector.php';

use BSC\Warehouse\Projector;

$ok = 0;
$bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };
$c( class_exists( 'Automattic\WooCommerce\Utilities\OrderUtil' ) && Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'HPOS activo' );

$tag = 't368' . strtolower( wp_generate_password( 6, false, false ) );
$orders = array();
$users = array();
$cron = _get_cron_array() ?: array();
$paid_at = current_datetime()->setTime( 12, 0 )->modify( '-2 days' );
$make = function ( string $via, array $meta = array() ) use ( &$orders, $paid_at, $tag ): WC_Order {
	$o = wc_create_order( array( 'created_via' => $via ) );
	$orders[] = $o->get_id();
	$o->set_created_via( $via );
	$o->set_payment_method( 'bacs' );
	$o->set_total( 10000 );
	$o->set_date_paid( $paid_at->getTimestamp() );
	$o->set_status( 'processing' );
	$o->update_meta_data( '_bsc_test_fixture', $tag );
	foreach ( $meta as $k => $v ) {
		$o->update_meta_data( $k, $v );
	}
	$o->save();
	return wc_get_order( $o->get_id() );
};
$user = function ( string $role ) use ( &$users, $tag ): int {
	$id = wp_insert_user( array(
		'user_login' => $tag . '_' . $role, 'user_pass' => wp_generate_password( 24 ),
		'user_email' => $tag . '-' . $role . '@example.invalid', 'role' => $role,
	) );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( 'user_fixture' );
	}
	$users[] = $id;
	return $id;
};
$type = static fn( int $id ): string => BSC_Business_Assistance::normalize( wc_get_order( $id )->get_meta( BSC_Business_Assistance::META, true ) )['type'];
$rule = static fn( int $id ): int => Projector::channel( wc_get_order( $id ) )['assisted'];
// Simulates the order edit form. The nonce belongs to $nonce_user, the request runs as $as.
$submit = static function ( int $id, int $as, string $kind, $minutes = '', ?int $nonce_user = null ): void {
	wp_set_current_user( $nonce_user ?? $as );
	$nonce = wp_create_nonce( 'bsc_assistance_' . $id );
	wp_set_current_user( $as );
	$_POST = array( 'bsc_assistance_nonce' => $nonce, 'bsc_assistance_type' => $kind, 'bsc_assistance_minutes' => (string) $minutes );
	BSC_Business_Assistance::save( $id );
	$_POST = array();
	wp_set_current_user( 0 );
};

try {
	$manager = $user( 'shop_manager' );
	$customer = $user( 'customer' );
	$editor = $user( 'editor' );

	$web = $make( 'checkout' );
	$clicked = $make( 'checkout', array( '_bsc_sale_origin' => 'whatsapp' ) );
	$solo = $make( 'checkout' );
	$helped = $make( 'checkout' );
	$chat = $make( 'bsc-whatsapp' );
	$showroom = $make( 'admin', array( '_bsc_is_showroom_sale' => '1' ) );
	$c( bsc_analytics_order_is_paid( $web ) && 'web' === BSC_Business_Store::channel( $web ), 'Pedido web sintético pagado y elegible' );

	// 1. Automatic rule: chat and showroom are assisted; a web checkout without review is unknown, never guessed.
	$c( 1 === $rule( $chat->get_id() ) && 'chat' === Projector::channel( $chat )['channel'], 'Chat/WhatsApp cuenta como asistida por regla' );
	$c( 1 === $rule( $showroom->get_id() ) && 'showroom' === Projector::channel( $showroom )['channel'], 'Showroom cuenta como asistida por regla' );
	$c( -1 === $rule( $web->get_id() ) && 'unknown' === $type( $web->get_id() ), 'Web sin revisión queda como origen desconocido' );
	$c( -1 === $rule( $clicked->get_id() ) && 'whatsapp' === Projector::channel( $clicked )['origin'], 'Origen WhatsApp sin conversación confirmada no acredita asistencia' );

	// 2. Permissions: customer, editor, anonymous and a borrowed nonce cannot classify.
	$submit( $web->get_id(), $customer, 'assisted', 5 );
	$submit( $web->get_id(), $editor, 'assisted', 5 );
	$submit( $web->get_id(), 0, 'assisted', 5 );
	$c( ! user_can( $editor, 'manage_woocommerce' ) && 'unknown' === $type( $web->get_id() ), 'Cliente, editor y visitante no pueden corregir' );
	$submit( $web->get_id(), $manager, 'assisted', 5, $customer );
	$wrong = wc_get_order( $web->get_id() );
	$c( 'unknown' === $type( $web->get_id() ) && '' === $wrong->get_meta( BSC_Business_Assistance::LOG, true ), 'Nonce ajeno rechazado y sin registro' );
	$submit( $chat->get_id(), $manager, 'autonomous' );
	$c( 1 === $rule( $chat->get_id() ) && 'unknown' === $type( $chat->get_id() ), 'Pedido de chat no admite revisión web' );

	// 3. Corrections by an authorised user: recorded and prevailing over the automatic rule.
	$submit( $solo->get_id(), $manager, 'autonomous' );
	$submit( $helped->get_id(), $manager, 'assisted', 15 );
	$c( 'autonomous' === $type( $solo->get_id() ) && 0 === $rule( $solo->get_id() ), 'Venta autónoma confirmada prevalece sobre desconocido' );
	$c( 'assisted' === $type( $helped->get_id() ) && 1 === $rule( $helped->get_id() ), 'Venta asistida confirmada prevalece sobre desconocido' );
	$start = time();
	$submit( $solo->get_id(), $manager, 'assisted', 20 );
	$log = wc_get_order( $solo->get_id() )->get_meta( BSC_Business_Assistance::LOG, true );
	$last = end( $log );
	$c( 2 === count( $log ) && $manager === $last['by'] && $last['at'] >= $start && 'autonomous' === $last['from'] && 'assisted' === $last['to'] && 20 === $last['minutes'],
		'Corrección registra quién, cuándo y valor anterior' );
	$c( 1 === $rule( $solo->get_id() ), 'La última corrección manda' );
	$submit( $solo->get_id(), $manager, 'assisted', 20 );
	$c( 2 === count( wc_get_order( $solo->get_id() )->get_meta( BSC_Business_Assistance::LOG, true ) ), 'Guardar sin cambios no duplica el registro' );
	$submit( $solo->get_id(), $manager, 'autonomous' );

	// 4. Totals: each order once, the three types add up to the total.
	$until = current_datetime()->setTime( 0, 0 )->modify( '+1 day' );
	$eco = new BSC_Business_Economics( $until, array( 'cost' => array(), 'order' => array(), 'rule' => array(), 'quote' => array() ), array() );
	$all = array( $web, $clicked, $solo, $helped, $chat, $showroom );
	foreach ( array_merge( $all, array( $helped ) ) as $o ) {
		$o = wc_get_order( $o->get_id() );
		$eco->payment( $o, $paid_at->format( 'Y-m-d' ), BSC_Business_Store::channel( $o ), 0.0 );
	}
	$report = $eco->finish( array(), 0 );
	$help = $report['assistance'];
	$web_orders = array_sum( array_column( array_intersect_key( $report['channels']['web'], array_flip( array( 'actual', 'estimate', 'pending' ) ) ), 'orders' ) );
	$c( 1 === $help['autonomous']['count'] && 1 === $help['assisted']['count'] && 2 === $help['unknown']['count'], 'Corte: 1 autónoma, 1 asistida, 2 desconocidas' );
	$c( 4 === $web_orders && $web_orders === array_sum( array_column( $help, 'count' ) ), 'Tipos web cuadran con pedidos web sin doble conteo' );
	$c( 15 === $help['assisted']['minutes'] && 0 === $help['autonomous']['minutes'] && null === $help['unknown']['minutes'], 'Minutos solo de ayuda confirmada' );
	$kinds = array( 1 => 0, 0 => 0, -1 => 0 );
	foreach ( $all as $o ) {
		++$kinds[ $rule( $o->get_id() ) ];
	}
	$c( array( 1 => 3, 0 => 1, -1 => 2 ) === $kinds && 6 === array_sum( $kinds ), 'Almacén: 3 asistidas, 1 autónoma, 2 desconocidas suman 6 pedidos' );
	$c( ! preg_match( '/@|' . preg_quote( $tag, '/' ) . '/', wp_json_encode( $help ) ), 'El resumen no lleva identificadores' );
} catch ( Throwable $e ) {
	$c( false, 'Excepción ' . get_class( $e ) );
} finally {
	$_POST = array();
	wp_set_current_user( 0 );
	foreach ( $orders as $id ) {
		$o = wc_get_order( $id );
		if ( $o ) {
			$o->delete( true );
		}
		// Status notes are comments, hidden from get_comments(), and survive a forced HPOS delete.
		global $wpdb;
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d", $id ) ) as $note ) {
			wp_delete_comment( (int) $note, true );
		}
	}
	foreach ( $users as $id ) {
		wp_delete_user( $id );
	}
	foreach ( _get_cron_array() ?: array() as $ts => $hooks ) {
		foreach ( $hooks as $hook => $events ) {
			foreach ( $events as $key => $event ) {
				if ( ! isset( $cron[ $ts ][ $hook ][ $key ] ) && array_intersect( array_map( 'strval', $orders ), array_map( 'strval', array_filter( $event['args'], 'is_scalar' ) ) ) ) {
					wp_unschedule_event( $ts, $hook, $event['args'] );
				}
			}
		}
	}
}
global $wpdb;
$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key = '_bsc_test_fixture' AND meta_value = %s", $tag ) )
	+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $tag ) . '%' ) );
if ( $orders ) {
	$in = implode( ',', array_map( 'intval', $orders ) );
	$left += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE id IN ($in) OR parent_order_id IN ($in)" )
		+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID IN ($in) OR post_parent IN ($in)" )
		+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID IN ($in)" );
}
$c( 0 === $left, 'Limpieza total de pedidos y usuarios' );
echo "$ok passed, $bad failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
