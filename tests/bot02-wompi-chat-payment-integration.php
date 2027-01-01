<?php
/**
 * BOT-02 (#172): pedido real del chat (`WhatsAppOrder::place`, HPOS) conciliado con el webhook de Wompi.
 *
 * - A: PENDING repetido, APPROVED repetido y un rechazo tardío;
 * - B: DECLINED libera la reserva, un segundo intento aprueba tarde y se repite;
 * - C: API caída (503), API que desmiente el evento y recuperación por el trabajador.
 * En cada pedido: una reserva, un cobro, una nota de verificación, un correo, un OrderLink y un abono de puntos.
 *
 * Solo Local (`bot02-local-support.php`): base de loopback, llaves Wompi sintéticas y sin correo ni red.
 * La API se intercepta. Todo se borra en `finally`.
 *
 * Pendiente: pago y facturación de una compra invitada (aquí solo clienta verificada).
 */

use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\OrderLink;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\BscCatalog;
use BSC\Chat\Infrastructure\Store\WhatsAppOrder;
use BSC\Chat\Infrastructure\Store\WompiCheckout;
use BSC\Chat\Infrastructure\Store\WooOrders;

require __DIR__ . '/bot02-local-support.php';
if ( ! class_exists( WhatsAppOrder::class ) || ! class_exists( 'BSC_Order_Stock' ) || ! Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
	bot02_abort( 'BSC Chat, inventario o HPOS no disponibles.' );
}

add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX );
add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );

global $wpdb;
$checks = 0;
$failures = array();
function bot02w_check( bool $ok, string $label ): void {
	global $checks, $failures;
	++$checks;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) {
		$failures[] = $label;
	}
}

$secret = $bot02_wompi['test_event_secret_key'];
$inbox_key = bsc_wompi_inbox_key();
$inbox_existed = null !== get_option( $inbox_key, null );
$cron_before = bot02_cron_keys();

$transactions = array();
$api_down = false;
$api = static function ( $pre, $args, $url ) use ( &$transactions, &$api_down ) {
	if ( ! preg_match( '{^https://sandbox\.wompi\.co/v1/transactions/(local-qa-[a-zA-Z0-9_-]+)$}D', $url, $match ) || 'GET' !== $args['method'] || $api_down ) {
		return new WP_Error( 'bot02_api_unavailable' );
	}
	return array( 'headers' => array(), 'body' => wp_json_encode( array( 'data' => $transactions[ $match[1] ] ?? null ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
};
add_filter( 'pre_http_request', $api, PHP_INT_MAX, 3 );

$mails = array();
$mail_log = static function ( $pre, $atts = array() ) use ( &$mails ) {
	$mails[] = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $mail_log, PHP_INT_MAX, 2 );

$charges = array();
$charge_log = static function ( $id ) use ( &$charges ): void {
	$charges[ (int) $id ] = ( $charges[ (int) $id ] ?? 0 ) + 1;
};
add_action( 'woocommerce_payment_complete', $charge_log, 1 );

$product_id = 0;
$user_id = 0;
$cart_ids = array();
$order_ids = array();
$email = 'bot02w-' . wp_generate_uuid4() . '@example.invalid';
$table = static fn( string $name ): string => $wpdb->prefix . 'bsc_chat_' . $name;

$transaction = static function ( int $order_id, string $status, string $attempt ) use ( &$transactions ): object {
	$id = 'local-qa-' . $order_id . '-' . $attempt;
	$transactions[ $id ] = (object) array( 'id' => $id, 'reference' => (string) $order_id, 'status' => $status, 'amount_in_cents' => (int) round( 100 * (float) wc_get_order( $order_id )->get_total() ), 'currency' => 'COP', 'payment_method_type' => 'NEQUI' );
	return $transactions[ $id ];
};
$webhook = static function ( object $tx ) use ( $secret ): int {
	$event = (object) array( 'event' => 'transaction.updated', 'environment' => 'test', 'timestamp' => time(), 'data' => (object) array( 'transaction' => $tx ), 'signature' => (object) array( 'properties' => array( 'transaction.id', 'transaction.status', 'transaction.amount_in_cents' ) ) );
	$event->signature->checksum = hash( 'sha256', $tx->id . $tx->status . $tx->amount_in_cents . $event->timestamp . $secret );
	return bsc_wompi_process_webhook( 'POST', wp_json_encode( $event ) );
};
$stock = static function () use ( &$product_id ): int {
	wp_cache_delete( $product_id, 'post_meta' );
	return BSC_Stock::get_total_stock( $product_id );
};
$fresh = static function ( int $id ): WC_Order {
	$order = wc_get_order( $id );
	$order->read_meta_data( true );
	return $order;
};
// Filas del libro de puntos de un pedido.
$points = static function ( int $id ) use ( $wpdb ): array {
	return $wpdb->get_results( $wpdb->prepare( 'SELECT id, user_id, delta, reason FROM ' . bsc_bp_table() . ' WHERE order_id=%d ORDER BY id', $id ), ARRAY_A );
};
$unpaid = static function ( int $id ) use ( $fresh, $points, &$charges ): bool {
	$order = $fresh( $id );
	return ! $order->get_date_paid() && ! $order->is_paid() && '' === (string) $order->get_meta( '_bsc_wompi_approved_id' ) && empty( $charges[ $id ] ) && array() === $points( $id );
};
$notes = static fn( int $id ): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $id, 'limit' => 100 ) ), static fn( $note ): bool => str_contains( $note->content, 'Pago Wompi verificado.' ) ) );

// Correos de pedido en cola, en Action Scheduler o WP-Cron.
$email_jobs = static function ( int $id ): array {
	$jobs = array();
	foreach ( as_get_scheduled_actions( array( 'hook' => 'bsc_order_email_job', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ), 'OBJECT' ) as $action ) {
		$args = array_values( $action->get_args() );
		if ( $id === (int) ( $args[0] ?? 0 ) ) {
			$jobs[] = $args;
		}
	}
	foreach ( _get_cron_array() ?: array() as $hooks ) {
		foreach ( $hooks['bsc_order_email_job'] ?? array() as $event ) {
			if ( $id === (int) ( $event['args'][0] ?? 0 ) ) {
				$jobs[] = array_values( $event['args'] );
			}
		}
	}
	return $jobs;
};
$drop_email_jobs = static function ( array $jobs ): void {
	foreach ( $jobs as $args ) {
		as_unschedule_all_actions( 'bsc_order_email_job', $args, 'bsc-email' );
		wp_clear_scheduled_hook( 'bsc_order_email_job', $args );
	}
};
$order_mails = static function ( int $id, string $subject = '' ) use ( &$mails, $email ): int {
	return count(
		array_filter(
			$mails,
			static fn( array $mail ): bool => in_array( $email, (array) $mail['to'], true ) &&
				1 === preg_match( '/#' . $id . '(?!\d)/', $mail['subject'] . ' ' . $mail['message'] ) &&
				( '' === $subject || str_contains( $mail['subject'], $subject ) )
		)
	);
};

// Despacha la cola, repite el aviso aprobado y comprueba que nada se duplica.
$settled = static function ( string $label, int $id, object $tx, int $expected_stock, bool $only_mail ) use ( $email_jobs, $drop_email_jobs, $order_mails, $webhook, $fresh, $stock, $notes, $points, &$user_id, &$charges, $wpdb, $table ): void {
	$order = $fresh( $id );
	$paid_at = $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : 0;
	bot02w_check( $order->is_paid() && $paid_at > 0 && $tx->id === $order->get_transaction_id(), $label . ': pago verificado con fecha y transacción' );
	$rows = $points( $id );
	$balance = bsc_bp_get_balance( $user_id );
	$earned = bsc_bp_calculate_order_points( $order );
	bot02w_check(
		$earned > 0 && 1 === count( $rows ) && 'order_complete' === $rows[0]['reason'] && $earned === (int) $rows[0]['delta'] && $user_id === (int) $rows[0]['user_id'],
		$label . ': un solo abono de puntos a la clienta del pedido'
	);
	$jobs = $email_jobs( $id );
	bot02w_check( 1 === count( $jobs ), $label . ': un solo correo de pedido en cola' );
	foreach ( $jobs as $args ) {
		bsc_order_email_job( ...$args );
		bsc_order_email_job( ...$args );
	}
	$drop_email_jobs( $jobs );

	sleep( 1 ); // Un segundo cobro cambiaría la fecha.
	$codes = array( $webhook( $tx ), $webhook( $tx ) );
	bsc_wompi_retry_transaction( $tx->id, $id, 0, 'test' );
	$again = $email_jobs( $id );
	foreach ( $again as $args ) {
		bsc_order_email_job( ...$args );
	}
	$drop_email_jobs( $again );

	$order = $fresh( $id );
	bot02w_check( array( 200, 200 ) === $codes && $order->get_date_paid() && $paid_at === $order->get_date_paid()->getTimestamp() && 1 === ( $charges[ $id ] ?? 0 ), $label . ': APPROVED repetido conserva un solo cobro y un solo date_paid' );
	bot02w_check( $rows === $points( $id ) && $balance === bsc_bp_get_balance( $user_id ), $label . ': APPROVED repetido no cambia el saldo ni las filas de puntos' );
	bot02w_check( 1 === $notes( $id ), $label . ': una sola nota de verificación' );
	bot02w_check( 1 === $order_mails( $id, 'pago fue recibido' ) && ( ! $only_mail || 1 === $order_mails( $id ) ), $label . ': un solo correo de pedido a la clienta' );
	bot02w_check( $expected_stock === $stock(), $label . ': existencias descontadas una sola vez (' . $expected_stock . ')' );
	$links = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table( 'orders' )}` WHERE order_id=%d", $id ) );
	bot02w_check( 1 === $links, $label . ': un solo OrderLink' );
};

try {
	$product = new WC_Product_Simple();
	$product->set_name( 'BOT02 pago sintético' );
	$product->set_slug( 'bot02w-' . wp_generate_uuid4() );
	$product->set_sku( 'BOT02W-' . wp_generate_uuid4() );
	$product->set_regular_price( 45000 );
	$product->set_status( 'publish' );
	$product->set_catalog_visibility( 'catalog' );
	$product_id = $product->save();
	update_post_meta( $product_id, '_stock_bodega', 10 );
	update_post_meta( $product_id, '_stock_tienda', 0 );
	BSC_Stock::sync_stock_status( $product_id );

	$created = wp_insert_user( array( 'user_login' => 'bot02w-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password( 40 ), 'user_email' => $email, 'role' => 'customer' ) );
	// Un WP_Error convertido a entero sería la cuenta 1.
	if ( is_wp_error( $created ) ) {
		throw new RuntimeException( 'user_not_created' );
	}
	$user_id = (int) $created;
	foreach ( array( 'first_name' => 'Ana', 'last_name' => 'Prueba', 'cedula' => '100200300' ) as $key => $value ) {
		update_user_meta( $user_id, 'billing_' . $key, $value );
	}
	$crypto = new Encryption( 'bot02', array( 'bot02' => random_bytes( 32 ) ), random_bytes( 32 ) );
	$buyer = WhatsAppOrder::buyer( '+573001112233', (int) $user_id, false, $crypto );
	if ( ! $buyer instanceof WhatsAppOrder ) {
		throw new RuntimeException( 'buyer_unavailable' );
	}
	$work = new UnitOfWork( $wpdb );
	$store = new WooOrders( $wpdb, $work );
	$threads = array();

	// Igual que `Module::whatsapp_checkout_turn`: cotiza y materializa en una transacción.
	$place = static function () use ( &$product_id, &$cart_ids, &$order_ids, &$threads, $buyer, $work, $store, $wpdb, $table ): int {
		$cart_id = wp_generate_uuid4();
		$thread_id = wp_generate_uuid4();
		$cart_ids[] = $cart_id;
		$cart = new Cart( $cart_id, $thread_id, 1, array( new CartLine( ( new BscCatalog() )->find( $product_id ), 2 ) ) );
		$wpdb->insert(
			$table( 'carts' ),
			array(
				'id' => $cart_id, 'thread_id' => $thread_id, 'active_thread_id' => $thread_id, 'version' => 1, 'state' => 'quoted', 'currency' => 'COP',
				'subtotal_cents' => 9000000, 'quote_digest' => random_bytes( 32 ),
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 1800 ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$fields = array( 'name' => 'Ana Prueba', 'city' => 'Bogotá', 'address' => 'Calle 10 # 20-30' );
		$summary = $buyer->price( $cart, $fields );
		$id = $work->run( static fn(): int => BSC_DB_Lock::within_existing_transaction( static fn(): int => $buyer->place( $cart, $fields, $summary, $store, 1 ) ) );
		$order_ids[] = $id;
		$threads[ $id ] = $thread_id;
		return $id;
	};
	$chat_link = static function ( int $id ) use ( &$threads, &$user_id ): ?string {
		return WompiCheckout::message( $id, $threads[ $id ], 1, time(), (int) $user_id );
	};

	// A: PENDING y APPROVED.
	$a = $place();
	bot02w_check( 8 === $stock() && null !== $chat_link( $a ) && $unpaid( $a ), 'A: pedido del chat con reserva, enlace y sin pago' );
	$tx = $transaction( $a, 'PENDING', '1' );
	$codes = array( $webhook( $tx ), $webhook( $tx ) );
	bot02w_check( array( 200, 200 ) === $codes && $unpaid( $a ) && 8 === $stock() && 0 === $notes( $a ), 'A: PENDING repetido no cobra ni mueve existencias' );
	bot02w_check( null === $chat_link( $a ) && array() === $email_jobs( $a ), 'A: con pago incierto no hay segundo enlace ni correo' );
	$tx->status = 'APPROVED';
	bot02w_check( 200 === $webhook( $tx ), 'A: APPROVED confirmado por la API' );
	$settled( 'A', $a, $tx, 8, true );
	$late = $transaction( $a, 'DECLINED', '0' );
	bot02w_check( 200 === $webhook( $late ) && $fresh( $a )->is_paid() && 8 === $stock() && null === $chat_link( $a ), 'A: un rechazo tardío no revierte el pago ni ofrece otro enlace' );

	// B: rechazo, nuevo intento y aprobación tardía.
	$b = $place();
	$declined = $transaction( $b, 'DECLINED', '1' );
	bot02w_check( 6 === $stock() && 200 === $webhook( $declined ) && 'failed' === $fresh( $b )->get_status() && $unpaid( $b ) && 8 === $stock(), 'B: DECLINED libera la reserva una vez' );
	bot02w_check( 200 === $webhook( $declined ) && 8 === $stock() && array() === $email_jobs( $b ), 'B: DECLINED repetido no libera de nuevo ni encola correo' );
	$retry = $transaction( $b, 'APPROVED', '2' );
	bot02w_check( 200 === $webhook( $retry ), 'B: APPROVED tardío del reintento' );
	$settled( 'B', $b, $retry, 6, false );
	bot02w_check( 200 === $webhook( $declined ) && $fresh( $b )->is_paid() && $retry->id === $fresh( $b )->get_transaction_id() && 6 === $stock(), 'B: el rechazo anterior repetido se ignora' );

	// C: API caída y evento que la API desmiente.
	$c = $place();
	$tx = $transaction( $c, 'APPROVED', '1' );
	$api_down = true;
	bot02w_check( 503 === $webhook( $tx ) && $unpaid( $c ) && 4 === $stock() && 0 === $notes( $c ) && array() === $email_jobs( $c ), 'C: API caída responde 503 sin marcar pago' );
	bot02w_check( as_has_scheduled_action( 'bsc_wompi_retry_transaction', array( $tx->id, 0, 0, 'test' ), 'bsc-wompi' ), 'C: queda un reintento en cola' );
	$chat_link( $c );
	bot02w_check( $unpaid( $c ), 'C: consultar el enlace del chat no marca el pago' );
	$api_down = false;
	$claimed = clone $tx;
	$transactions[ $tx->id ]->status = 'PENDING';
	bot02w_check( 200 === $webhook( $claimed ) && $unpaid( $c ), 'C: manda la API, no el estado que trae el evento' );
	$transactions[ $tx->id ]->status = 'APPROVED';
	bsc_wompi_retry_transaction( $tx->id, 0, 0, 'test' );
	$settled( 'C', $c, $transactions[ $tx->id ], 4, true );
} catch ( Throwable $error ) {
	bot02w_check( false, 'error inesperado: ' . get_class( $error ) . ' ' . $error->getMessage() );
} finally {
	remove_filter( 'pre_http_request', $api, PHP_INT_MAX );
	// Solo acciones de los pedidos y transacciones sintéticos.
	foreach ( array( 'bsc_order_email_job', 'bsc_wompi_retry_transaction' ) as $hook ) {
		foreach ( as_get_scheduled_actions( array( 'hook' => $hook, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ), 'OBJECT' ) as $action ) {
			$args = array_values( $action->get_args() );
			$mine = 'bsc_order_email_job' === $hook ? in_array( (int) ( $args[0] ?? 0 ), $order_ids, true ) : isset( $transactions[ $args[0] ?? '' ] );
			if ( $mine ) {
				as_unschedule_all_actions( $hook, $action->get_args(), $action->get_group() );
			}
		}
	}
	foreach ( $order_ids as $id ) {
		$order = wc_get_order( $id );
		if ( $order && in_array( $order->get_meta( OrderLink::MARK_CART ), $cart_ids, true ) ) {
			$order->delete( true );
		}
	}
	$leftover = bot02_unschedule_own_events( $cron_before, $order_ids, array_keys( $transactions ) );
	foreach ( $cart_ids as $cart_id ) {
		foreach ( array( 'orders' => 'cart_id', 'lines' => 'cart_id', 'carts' => 'id' ) as $name => $column ) {
			$wpdb->delete( $table( $name ), array( $column => $cart_id ) );
		}
		$leftover += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table( 'carts' )}` WHERE id=%s", $cart_id ) );
		$leftover += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table( 'orders' )}` WHERE cart_id=%s", $cart_id ) );
	}
	foreach ( $order_ids as $id ) {
		$leftover += wc_get_order( $id ) ? 1 : 0;
	}
	if ( $product_id ) {
		wc_get_product( $product_id )?->delete( true );
	}
	if ( $user_id ) {
		$wpdb->delete( bsc_bp_table(), array( 'user_id' => (int) $user_id ) );
		wp_delete_user( (int) $user_id );
	}
	// Bandeja compartida: bajo su bloqueo y con lectura fresca salen solo las transacciones sintéticas.
	$inbox_clean = BSC_DB_Lock::run( $inbox_key, static function () use ( $inbox_key, $inbox_existed, $transactions ): bool {
		$read = static function () use ( $inbox_key ) {
			wp_cache_delete( $inbox_key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			return get_option( $inbox_key, array() );
		};
		$rows = $read();
		if ( ! is_array( $rows ) ) {
			return false;
		}
		$kept = array_diff_key( $rows, $transactions );
		if ( ! $inbox_existed && ! $kept ) {
			delete_option( $inbox_key );
		} elseif ( count( $kept ) !== count( $rows ) ) {
			update_option( $inbox_key, $kept, false );
		}
		return ! array_intersect_key( (array) $read(), $transactions );
	} );
	bot02w_check( true === $inbox_clean, 'limpieza: la bandeja Wompi queda sin transacciones sintéticas' );
	$bot02_restore_wompi();
	remove_filter( 'pre_wp_mail', $mail_log, PHP_INT_MAX );
	remove_action( 'woocommerce_payment_complete', $charge_log, 1 );
	bot02w_check( 0 === $leftover && ! wc_get_product( $product_id ) && ! get_userdata( (int) $user_id ), 'limpieza: sin pedidos, vínculos, carritos, producto ni clienta sintética' );
}

echo PHP_EOL . ( $failures ? 'FAIL' : 'PASS' ) . " · {$checks} comprobaciones, " . count( $failures ) . ' fallos' . PHP_EOL;
exit( $failures ? 1 : 0 );
