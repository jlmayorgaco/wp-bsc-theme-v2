<?php
/**
 * CNX05 (#245): ventas del chat sobre pedidos HPOS sintéticos y cuadre con el libro del puente de ventas (BI-01).
 * Reloj fijo en 2031, fuera de todo pedido real: las consultas solo ven los pedidos de esta prueba.
 * Sin correo ni red; los hooks de estado se quitan para no encolar avisos. Todo lo creado se borra en finally.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
$GLOBALS['wp_filter'] = $GLOBALS['wp_filter'] ?? array();
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 1 );
// La tienda local cuenta los días en UTC; producción, en Bogotá. Solo este proceso simula la zona de producción.
$GLOBALS['wp_filter']['pre_option_timezone_string'][ PHP_INT_MAX ][] = array( 'function' => static fn() => $GLOBALS['cnx05_zone'] ?? false, 'accepted_args' => 1 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
$chat = dirname( __DIR__ ) . '/plugins/bsc-chat/src/';
foreach ( array( 'Domain/Analytics/EpisodePolicy.php', 'Domain/Analytics/MetricDefinitions.php', 'Application/Analytics/CohortReport.php', 'Application/Analytics/BuildReport.php', 'Application/Analytics/ChatOutcomesReport.php', 'Infrastructure/Store/ChatSalesSource.php' ) as $file ) {
	require_once $chat . $file;
}

use BSC\Chat\Application\Analytics\ChatOutcomesReport;
use BSC\Chat\Infrastructure\Store\ChatSalesSource;

$ok  = 0;
$bad = 0;
$c   = function ( $r, $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};
foreach ( array( 'woocommerce_order_status_changed', 'woocommerce_order_status_processing', 'woocommerce_order_status_pending_to_processing',
	'woocommerce_payment_complete', 'woocommerce_new_order', 'woocommerce_update_order', 'woocommerce_order_refunded', 'woocommerce_refund_created' ) as $hook ) {
	remove_all_actions( $hook );
}

global $wpdb;
$tag    = 'tcnx05' . strtolower( wp_generate_password( 6, false, false ) );
$probe  = new ChatSalesSource( static fn(): ?string => null, str_repeat( 's', 32 ) );
$native = $probe->ledger_available() === ( 'America/Bogota' === wp_timezone()->getName() || '-05:00' === wp_timezone()->getName() );
$GLOBALS['cnx05_zone'] = 'America/Bogota';
$zone   = wp_timezone();
$orders = array();
$users  = array();
$thread = array(); // Marca de hilo sintética => canal.
$make   = function ( string $local, float $total, int $customer = 0, ?string $channel = null ) use ( &$orders, &$thread, $zone, $tag ): WC_Order {
	$when = new DateTimeImmutable( $local, $zone );
	$o    = wc_create_order( array( 'created_via' => 'checkout' ) );
	$orders[] = $o->get_id();
	$o->set_created_via( 'checkout' );
	$o->set_customer_id( $customer );
	$o->set_payment_method( 'bacs' );
	$o->set_currency( 'COP' );
	$o->set_total( $total );
	$o->set_date_created( $when->getTimestamp() );
	$o->set_date_paid( $when->getTimestamp() );
	$o->set_status( 'processing' );
	$o->update_meta_data( '_bsc_test_fixture', $tag );
	if ( null !== $channel ) {
		$mark            = $tag . '-' . count( $thread );
		$thread[ $mark ] = $channel;
		$o->update_meta_data( '_bsc_chat_thread_id', $mark );
	}
	$o->save();
	return wc_get_order( $o->get_id() );
};
$refund = function ( WC_Order $parent, float $amount, string $local ) use ( &$orders, $zone ): void {
	$r = new WC_Order_Refund();
	$r->set_parent_id( $parent->get_id() );
	$r->set_amount( $amount );
	$r->set_total( -$amount );
	$r->set_currency( 'COP' );
	$r->set_date_created( ( new DateTimeImmutable( $local, $zone ) )->getTimestamp() );
	$r->save();
	$orders[] = $r->get_id();
};

try {
	$c( $native, 'Sin hora de Bogotá en la tienda no hay cuadre día a día (el informe lo marcaría sin dato)' );
	$c( 'COP' === get_woocommerce_currency() && 'America/Bogota' === $zone->getName() && $probe->ledger_available(), 'Moneda COP y zona de Bogotá simulada: libro disponible' );
	$id = wp_insert_user( array( 'user_login' => $tag . '_a', 'user_pass' => wp_generate_password( 24 ), 'user_email' => $tag . '-a@example.invalid', 'role' => 'customer' ) );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( 'user_fixture' );
	}
	$users[] = $id;
	// Lunes 3 de febrero de 2031: 5 ventas del chat por WhatsApp, una de ellas a las 23:30, y 6 de la web.
	for ( $i = 0; $i < 4; $i++ ) {
		$make( '2031-02-03 12:00:00', 50000, 0 === $i ? $id : 0, 'whatsapp' );
	}
	$late = $make( '2031-02-03 23:30:00', 50000, 0, 'whatsapp' );
	for ( $i = 0; $i < 6; $i++ ) {
		$make( '2031-02-03 15:00:00', 30000 );
	}
	// Martes: la primera venta del día a las 00:10 y 6 de la web; el miércoles, devolución parcial del pedido de las 23:30.
	$make( '2031-02-04 00:10:00', 30000 );
	for ( $i = 0; $i < 5; $i++ ) {
		$make( '2031-02-04 10:00:00', 30000 );
	}
	$refund( $late, 20000, '2031-02-05 09:00:00' );
	for ( $i = 0; $i < 5; $i++ ) {
		$make( '2031-02-05 10:00:00', 30000 );
	}
	// Una venta de otro hilo cuyo canal no se resuelve: cuenta en el libro y en el resto, nunca en el chat.
	$make( '2031-02-05 11:00:00', 30000, 0, 'desconocido' );
	// Jueves: una sola venta del chat (grupo pequeño) y 5 de la web. Con dos días ocultos no hace falta complemento.
	$make( '2031-02-06 12:00:00', 50000, 0, 'instagram' );
	for ( $i = 0; $i < 5; $i++ ) {
		$make( '2031-02-06 13:00:00', 30000 );
	}

	$source = new ChatSalesSource( static fn( string $mark ): ?string => $thread[ $mark ] ?? null, str_repeat( 's', 32 ) );
	$report = new ChatOutcomesReport(
		array( $source, 'orders' ),
		array( $source, 'refunds' ),
		static fn(): array => array(),
		array( $source, 'ledger' ),
		array_fill( 1, 7, array( 9, 18 ) )
	);
	$data  = $report->build( '2031-02-03', '2031-02-10', '2031-03-01 17:00:00.000000' );
	$sales = $data['sales'];
	$day   = static function ( string $key ) use ( $sales ): array {
		foreach ( $sales['days'] as $row ) {
			if ( $row['key'] === $key ) {
				return $row;
			}
		}
		return array();
	};
	$mon = $day( '2031-02-03' );
	$c( 'reconciled' === $sales['reconciliation']['state'] && 0 === $sales['reconciliation']['mismatch_days'], 'El chat cuadra con el libro del puente de ventas: cero días fuera' );
	$c( 5 === $mon['chat']['orders'] && 25000000 === $mon['chat']['paid_minor'], 'Lunes: 5 ventas del chat (la de las 23:30 incluida) por 250.000 COP' );
	$c( 11 === $mon['ledger']['orders'] && 6 === $mon['rest']['orders'] && 18000000 === $mon['rest']['paid_minor'], 'Lunes: libro 11 pedidos = 5 del chat + 6 del resto' );
	$c( 'zero' === $day( '2031-02-04' )['chat']['state'] && 6 === $day( '2031-02-04' )['ledger']['orders'], 'Martes: chat en cero y la venta de las 00:10 queda en el martes del libro' );
	$wed = $day( '2031-02-05' );
	$c( 'hidden' === $wed['chat']['state'] && 'hidden' === $wed['rest']['state'] && 1 === $wed['ledger']['refunds'] && 2000000 === $wed['ledger']['returned_minor'], 'Miércoles: una devolución del chat es grupo pequeño, chat y resto ocultos, libro visible con la devolución del día' );
	$t = $sales['totals'];
	$c( 7 === $t['chat']['orders'] + $t['chat']['refunds'] && 28000000 === $t['chat']['net_minor'] && 'value' === $t['chat']['state'], 'Total del chat: 6 ventas y 1 devolución, neto 280.000 COP' );
	$c( $t['ledger']['net_minor'] === $t['chat']['net_minor'] + $t['rest']['net_minor'] && 23 === $t['rest']['orders'] && 'hidden' === $day( '2031-02-06' )['chat']['state'] && 6 === $day( '2031-02-06' )['ledger']['orders'], 'Libro = chat + resto; el hilo sin canal cuenta en el resto' );

	// La misma cifra que muestra el puente de ventas para esos días.
	bsc_business_load();
	$days   = BSC_Business_Store::collect( new DateTimeImmutable( '2031-02-03', $zone ), new DateTimeImmutable( '2031-02-10', $zone ) )['days'];
	$bridge = BSC_Business_Analysis::total( $days );
	$c( (int) round( $bridge['net'] * 100 ) === $t['ledger']['net_minor'] && $bridge['orders'] === $t['ledger']['orders'], 'Neto y pedidos del libro = BSC_Business_Analysis::total del puente' );

	$json = (string) wp_json_encode( $data );
	$csv  = $report->export( '2031-02-03', '2031-02-10', '2031-03-01 17:00:00.000000' )['csv'];
	$ids  = implode( '|', array_map( 'intval', array_merge( $orders, $users ) ) );
	$c( ! preg_match( '/@|' . preg_quote( $tag, '/' ) . '|"(' . $ids . ')"|\b(' . $ids . ')\b/', $json . $csv ), 'Informe y CSV sin correos, marcas de hilo ni identificadores de pedidos o cuentas' );
	$buyers = array_filter( array_column( $source->orders( '2031-02-03 05:00:00.000000', '2031-02-04 05:00:00.000000' ), 'buyer' ) );
	$c( 1 === count( $buyers ) && 1 === preg_match( '/^k[0-9a-f]{31}$/', (string) reset( $buyers ) ), 'Solo la compra con cuenta lleva clave opaca; las compras sin cuenta no se unen a nadie' );
} catch ( Throwable $e ) {
	$c( false, 'Excepción ' . get_class( $e ) . ': ' . $e->getMessage() );
} finally {
	foreach ( array_reverse( $orders ) as $id ) {
		$o = wc_get_order( $id );
		if ( $o ) {
			$o->delete( true );
		}
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d", $id ) ) as $note ) {
			wp_delete_comment( (int) $note, true );
		}
	}
	foreach ( $users as $id ) {
		wp_delete_user( $id );
	}
}
$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key = '_bsc_test_fixture' AND meta_value = %s", $tag ) )
	+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $tag ) . '%' ) );
if ( $orders ) {
	$in    = implode( ',', array_map( 'intval', $orders ) );
	$left += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE id IN ($in) OR parent_order_id IN ($in)" )
		+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID IN ($in) OR post_parent IN ($in)" )
		+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID IN ($in)" );
}
$c( 0 === $left, 'Limpieza total de pedidos, devolución y cuenta' );
echo "$ok passed, $bad failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
