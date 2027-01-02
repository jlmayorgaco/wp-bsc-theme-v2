<?php
/**
 * REV01: el pedido creado desde el chat (`WhatsAppOrder::place`) con las tablas reales del chat, cortes y reintentos.
 *
 * Usa carrito, identidad, hilo, vínculo de pedido, cola de respuestas y confirmación de pago reales, más WooCommerce,
 * inventario del tema y la conciliación Wompi del tema. El turno repite la transacción de
 * `Module::whatsapp_checkout_turn` (bloqueo por hilo, `place` dentro de la transacción del chat, mensaje y entrega).
 * Cada corte ocurre en un proceso PHP independiente. Wompi no se consulta: el evento se firma con el secreto sintético
 * del laboratorio y todo HTTP está bloqueado.
 *
 * Escenarios:
 * A. Corte antes del COMMIT: no queda pedido, reserva, mensaje ni entrega; tres reintentos dejan exactamente uno.
 * B. Corte después del COMMIT y antes del acuse: tres reintentos no crean otro pedido, reserva ni mensaje.
 * C. Pago aprobado con corte tras persistirlo y tres reentregas: un cobro. Aviso de pago cortado antes de su COMMIT y
 *    tres reintentos más el barrido: un solo aviso.
 *
 * Uso: powershell -File tools/test-payment-lab.ps1 -Woo tests/rev01-whatsapp-order-integration.php -Hpos 1 (y -Hpos 0).
 */
if ( 'cli' !== PHP_SAPI ) { exit( 1 ); }
$rev01_worker = 'worker' === ( $argv[1] ?? '' );
require __DIR__ . '/support/isolated-wp.php';

use BSC\Chat\Application\Sales\OnPaid;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\CartStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\BscCatalog;
use BSC\Chat\Infrastructure\Store\WhatsAppOrder;
use BSC\Chat\Infrastructure\Store\WooOrders;
use BSC\Chat\Infrastructure\Store\WooPaid;

const REV01_TEAM   = 2;
const REV01_SENDER = '573001234567';
const REV01_FIELDS = array( 'name' => 'Persona Ficticia', 'city' => 'Medellín', 'address' => 'Calle 1 # 2-3', 'email' => 'rev01-pedido@example.invalid' );

spl_autoload_register(
	static function ( string $name ): void {
		if ( str_starts_with( $name, 'BSC\\Chat\\' ) ) {
			$file = dirname( __DIR__ ) . '/plugins/bsc-chat/src/' . str_replace( '\\', '/', substr( $name, 9 ) ) . '.php';
			if ( is_file( $file ) ) { require_once $file; }
		}
	}
);
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );

/** Los mismos puertos que arma el módulo, con llaves sintéticas. */
function rev01_wiring(): array {
	global $wpdb;
	static $wired = null;
	if ( null !== $wired ) { return $wired; }
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'r', 32 ) ), str_repeat( 'h', 32 ) );
	$work   = new UnitOfWork( $wpdb );
	$audit  = new AuditStore( $wpdb, $work );
	$chat   = new ChatStore( $wpdb, $work, $crypto, $audit );
	$carts  = new CartStore(
		$wpdb, $work, $audit,
		static function ( int $product, ?int $variation, ?string $key ): array {
			$offer = ( new BscCatalog() )->find( $product, $variation, $key );
			return array( 'label' => $offer ? $offer->label : 'Retirado', 'url' => (string) get_permalink( $product ) );
		}
	);
	$orders  = new WooOrders( $wpdb, $work );
	$replies = new ReplyQueue( $wpdb, $work );
	$paid    = new OnPaid(
		new WooPaid( $wpdb, $work ), $orders, $chat, $work, MarkdownReplies::bundled(),
		static function ( $thread ) use ( $replies ): void {
			if ( ! empty( $GLOBALS['rev01_cut_notice'] ) ) {
				$replies->enqueue_bot( $thread );
				exit( 6 ); // Aviso y entrega escritos, transacción sin confirmar.
			}
			$replies->enqueue_bot( $thread );
		},
		static fn(): bool => true, static fn(): string => wp_generate_uuid4()
	);
	return $wired = compact( 'crypto', 'work', 'chat', 'carts', 'orders', 'replies', 'paid' );
}

/**
 * El turno que cierra la compra: misma transacción y mismo orden que `Module::whatsapp_checkout_turn`.
 *
 * @return array{result:string,order:int}
 */
function rev01_turn( string $thread_id, Cart $cart, int $customer, string $cut = '' ): array {
	[ 'crypto' => $crypto, 'work' => $work, 'chat' => $chat, 'orders' => $orders, 'replies' => $replies ] = rev01_wiring();
	$buyer = WhatsAppOrder::buyer( REV01_SENDER, $customer, false, $crypto );
	if ( null === $buyer ) { throw new RuntimeException( 'Comprador no disponible.' ); }
	$summary = $buyer->price( $cart, REV01_FIELDS );
	try {
		$order = $work->run(
			static function () use ( $work, $chat, $orders, $replies, $buyer, $summary, $thread_id, $cart, $cut ): int {
				$work->lock( 'wa_checkout:' . $thread_id );
				$current = $chat->get( $thread_id, REV01_TEAM );
				$id      = BSC_DB_Lock::within_existing_transaction(
					static fn(): int => $buyer->place( $cart, REV01_FIELDS, $summary, $orders, $current->generation )
				);
				$next = $chat->append( $thread_id, REV01_TEAM, new Message( $current->sequence_no + 1, 'bot', 'link', 'wompi-' . $id, Delivery::Pending ), $current->version );
				$replies->enqueue_bot( $next );
				if ( 'before_commit' === $cut ) {
					echo wp_json_encode( array( 'order' => $id ) ) . PHP_EOL;
					exit( 3 );
				}
				return $id;
			}
		);
	} catch ( RuntimeException $error ) {
		return array( 'result' => $error->getMessage(), 'order' => 0 );
	}
	if ( 'after_commit' === $cut ) {
		echo wp_json_encode( array( 'order' => $order ) ) . PHP_EOL;
		exit( 4 ); // Persistido; el proceso muere antes de dar el acuse.
	}
	return array( 'result' => 'created', 'order' => $order );
}

function rev01_webhook_body( int $order_id ): array {
	$order  = wc_get_order( $order_id );
	$secret = (string) get_option( 'woocommerce_wompi_settings' )['test_event_secret_key'];
	$tx     = (object) array( 'id' => 'rev01-wa-' . $order_id, 'reference' => (string) $order_id, 'status' => 'APPROVED', 'amount_in_cents' => (int) round( 100 * (float) $order->get_total() ), 'currency' => 'COP', 'payment_method_type' => 'NEQUI' );
	$event  = (object) array( 'event' => 'transaction.updated', 'environment' => 'test', 'timestamp' => time(), 'data' => (object) array( 'transaction' => $tx ), 'signature' => (object) array( 'properties' => array( 'transaction.id', 'transaction.status', 'transaction.amount_in_cents' ) ) );
	$event->signature->checksum = hash( 'sha256', $tx->id . $tx->status . $tx->amount_in_cents . $event->timestamp . $secret );
	return array( 'tx' => $tx, 'body' => wp_json_encode( $event ) );
}

/** La consulta privada de Wompi se responde en memoria; cualquier otra petición falla. */
function rev01_answer_wompi( object $tx ): void {
	add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( $tx ) {
		if ( 'https://sandbox.wompi.co/v1/transactions/' . $tx->id !== $url || 'GET' !== $args['method'] ) {
			return new WP_Error( 'rev01_network_blocked' );
		}
		return array( 'headers' => array(), 'body' => wp_json_encode( array( 'data' => $tx ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
	}, PHP_INT_MAX, 3 );
}

/** Como en producción: el aviso cuelga de la verificación del tema. */
function rev01_hook_notice(): void {
	add_action( 'bsc_wompi_payment_verified', static function ( int $id ): void {
		rev01_wiring()['paid']->handle( $id );
	}, 20, 1 );
}

// ------------------------------------------------------------------ proceso hijo
if ( $rev01_worker ) {
	$spec = json_decode( (string) file_get_contents( (string) ( $argv[2] ?? '' ) ), true, 32, JSON_THROW_ON_ERROR );
	if ( 'turn' === $spec['kind'] ) {
		$cart = rev01_wiring()['carts']->current( $spec['thread'] );
		if ( null === $cart ) { exit( 5 ); }
		$out = rev01_turn( $spec['thread'], $cart, (int) $spec['customer'], $spec['cut'] );
		echo wp_json_encode( $out ) . PHP_EOL;
		exit( 0 );
	}
	if ( 'webhook' === $spec['kind'] ) {
		rev01_answer_wompi( (object) $spec['tx'] );
		add_action( 'woocommerce_payment_complete', static function () { exit( 7 ); }, PHP_INT_MAX );
		bsc_wompi_process_webhook( 'POST', $spec['body'] );
		exit( 0 );
	}
	if ( 'notice' === $spec['kind'] ) {
		$GLOBALS['rev01_cut_notice'] = true;
		rev01_wiring()['paid']->handle( (int) $spec['order'] );
		exit( 0 );
	}
	exit( 8 );
}

// ------------------------------------------------------------------ proceso principal
$rev01_checks   = 0;
$rev01_failures = array();
$rev01_tmp      = rtrim( (string) ( getenv( 'BSC_TEST_TMP' ) ?: sys_get_temp_dir() ), '/\\' ) . '/rev01-wa-' . wp_generate_password( 10, false, false );
mkdir( $rev01_tmp );

function rev01_check( bool $passed, string $message ): void {
	++$GLOBALS['rev01_checks'];
	echo ( $passed ? 'PASS ' : 'FAIL ' ) . $message . PHP_EOL;
	if ( ! $passed ) { $GLOBALS['rev01_failures'][] = $message; }
}
function rev01_child( array $spec ): array {
	static $n = 0;
	$file = $GLOBALS['rev01_tmp'] . '/spec-' . ( ++$n ) . '.json';
	file_put_contents( $file, wp_json_encode( $spec ) );
	$cmd = array( PHP_BINARY );
	if ( php_ini_loaded_file() ) { array_push( $cmd, '-c', php_ini_loaded_file() ); }
	array_push( $cmd, __FILE__, 'worker', $file );
	$proc = proc_open( $cmd, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'file', $file . '.err', 'w' ) ), $pipes, null, getenv() );
	if ( ! is_resource( $proc ) ) { throw new RuntimeException( 'Could not start worker.' ); }
	fclose( $pipes[0] );
	$text = (string) stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	$exit = proc_close( $proc );
	wp_cache_flush(); // Lo que escribió el hijo no está en la caché de este proceso.
	$json = null;
	foreach ( array_reverse( preg_split( '/\R/', trim( $text ) ) ) as $line ) {
		if ( str_starts_with( $line, '{' ) ) { $json = json_decode( $line, true ); break; }
	}
	return array( 'exit' => $exit, 'data' => $json );
}

/** Estado observable de un hilo y de la tienda. */
function rev01_state( string $thread, int $product ): array {
	global $wpdb;
	wp_cache_flush();
	$p     = $wpdb->prefix . 'bsc_chat_';
	$count = static fn( string $sql ): int => (int) $wpdb->get_var( $wpdb->prepare( $sql, $thread ) );
	$ids   = wc_get_orders( array( 'limit' => -1, 'return' => 'ids', 'meta_key' => '_bsc_chat_thread_id', 'meta_value' => $thread ) );
	$allocated = 0;
	foreach ( $ids as $id ) {
		foreach ( wc_get_order( $id )->get_items() as $item ) {
			$item->read_meta_data( true );
			$allocated += $item->get_meta( '_bsc_stock_allocated_at', true ) && ! $item->get_meta( '_bsc_stock_released', true ) ? (int) $item->get_quantity() : 0;
		}
	}
	return array(
		'orders'   => count( $ids ),
		'links'    => $count( "SELECT COUNT(*) FROM `{$p}orders` WHERE thread_id=%s" ),
		'stock'    => BSC_Stock::get_total_stock( $product ),
		'reserved' => $allocated,
		'messages' => $count( "SELECT COUNT(*) FROM `{$p}messages` WHERE thread_id=%s AND author='bot'" ),
		'jobs'     => $count( "SELECT COUNT(*) FROM `{$p}jobs` WHERE thread_id=%s AND kind='message.send'" ),
	);
}

/** Persona verificada, conversación y cotización nuevas. */
function rev01_fixture(): array {
	[ 'chat' => $chat, 'carts' => $carts ] = rev01_wiring();
	static $n = 0;
	++$n;
	$customer = wp_insert_user( array( 'user_login' => 'rev01-wa-' . $n, 'user_pass' => wp_generate_password( 32 ), 'user_email' => 'rev01-wa-' . $n . '@example.invalid', 'role' => 'customer' ) );
	if ( is_wp_error( $customer ) ) { throw new RuntimeException( 'No se pudo crear la persona.' ); }
	foreach ( array( 'first_name' => 'Persona', 'last_name' => 'Ficticia', 'country' => 'CO', 'state' => 'Antioquia', 'city' => 'Medellín', 'address_1' => 'Calle 1 # 2-3', 'cedula' => '100000' . $n ) as $key => $value ) {
		update_user_meta( $customer, 'billing_' . $key, $value );
	}
	$product = new WC_Product_Simple();
	$product->set_name( 'REV01 pedido de chat ' . $n );
	$product->set_status( 'publish' );
	$product->set_regular_price( '85000' );
	$product->save();
	$id = $product->get_id();
	update_post_meta( $id, '_stock_bodega', 3 );
	update_post_meta( $id, '_stock_tienda', 0 );
	BSC_Stock::sync_stock_status( $id );
	$identity = $chat->identity( new Identity( 'whatsapp', 'proveedor-1', '5730012345' . str_pad( (string) $n, 2, '0', STR_PAD_LEFT ) ) );
	$thread   = $chat->thread( $identity->id, REV01_TEAM );
	$offer    = ( new BscCatalog() )->find( $id );
	if ( null === $offer ) { throw new RuntimeException( 'El producto no quedó disponible.' ); }
	$carts->replace( new Cart( wp_generate_uuid4(), $thread->id, 1, array( new CartLine( $offer, 1 ) ) ), $thread->version, 0 );
	return array( 'customer' => (int) $customer, 'product' => $id, 'thread' => $thread->id, 'cart' => $carts->current( $thread->id ) );
}

global $wpdb;
( new Schema( $wpdb ) )->migrate();
$zone = new WC_Shipping_Zone();
$zone->set_zone_name( 'REV01 Colombia' );
$zone->add_location( 'CO', 'country' );
$zone->save();
$zone->add_shipping_method( 'flat_rate' );

$empty = array( 'orders' => 0, 'links' => 0, 'stock' => 3, 'reserved' => 0, 'messages' => 0, 'jobs' => 0 );
$one   = array( 'orders' => 1, 'links' => 1, 'stock' => 2, 'reserved' => 1, 'messages' => 1, 'jobs' => 1 );
$same  = static function ( array $expected, array $state, string $message ): void {
	rev01_check( $expected === $state, $message . ' ' . ( $expected === $state ? '' : wp_json_encode( $state ) ) );
};

// A. Corte antes del COMMIT.
$a    = rev01_fixture();
$base = rev01_state( $a['thread'], $a['product'] );
$same( $empty, $base, 'A: punto de partida sin pedido, reserva ni mensaje' );
$child = rev01_child( array( 'kind' => 'turn', 'thread' => $a['thread'], 'customer' => $a['customer'], 'cut' => 'before_commit' ) );
rev01_check( 3 === $child['exit'] && ( $child['data']['order'] ?? 0 ) > 0, 'A: el proceso creó pedido y mensaje y murió antes del COMMIT' );
$same( $empty, rev01_state( $a['thread'], $a['product'] ), 'A: tras el corte no queda pedido, reserva, mensaje ni entrega' );
$results = array();
for ( $i = 0; $i < 3; ++$i ) { $results[] = rev01_turn( $a['thread'], $a['cart'], $a['customer'] )['result']; }
rev01_check( array( 'created', 'cart_conflict', 'cart_conflict' ) === $results, 'A: de tres reintentos solo el primero crea (' . implode( ',', $results ) . ')' );
$same( $one, rev01_state( $a['thread'], $a['product'] ), 'A: un pedido, una reserva, una unidad asignada y un solo mensaje con su entrega' );

// B. Corte después del COMMIT y antes del acuse.
$b        = rev01_fixture();
$after    = $one;
$child    = rev01_child( array( 'kind' => 'turn', 'thread' => $b['thread'], 'customer' => $b['customer'], 'cut' => 'after_commit' ) );
$order_id = (int) ( $child['data']['order'] ?? 0 );
rev01_check( 4 === $child['exit'] && $order_id > 0, 'B: el proceso persistió el pedido y murió sin acuse' );
$same( $after, rev01_state( $b['thread'], $b['product'] ), 'B: el corte deja exactamente un pedido completo' );
$results = array();
for ( $i = 0; $i < 3; ++$i ) { $results[] = rev01_turn( $b['thread'], $b['cart'], $b['customer'] )['result']; }
rev01_check( array( 'cart_conflict', 'cart_conflict', 'cart_conflict' ) === $results, 'B: los tres reintentos se rechazan (' . implode( ',', $results ) . ')' );
$same( $after, rev01_state( $b['thread'], $b['product'] ), 'B: tres reintentos no crean otro pedido, reserva ni mensaje' );
rev01_check( null === rev01_wiring()['carts']->current( $b['thread'] ), 'B: la cotización ya no se ofrece como abierta' );

// C. Pago y aviso del pedido de B.
$event = rev01_webhook_body( $order_id );
$child = rev01_child( array( 'kind' => 'webhook', 'tx' => $event['tx'], 'body' => $event['body'] ) );
rev01_check( 7 === $child['exit'] && wc_get_order( $order_id )->is_paid(), 'C: el pago quedó persistido y el proceso murió antes del acuse' );
$same( $after, rev01_state( $b['thread'], $b['product'] ), 'C: el corte del pago no envía aviso' );
$order = wc_get_order( $order_id );
rev01_check( '' === $order->get_meta( '_bsc_wompi_approved_id' ), 'C: el corte ocurrió antes de la marca de aprobación del tema' );
rev01_answer_wompi( $event['tx'] );
$codes = array();
for ( $i = 0; $i < 3; ++$i ) { $codes[] = (int) bsc_wompi_process_webhook( 'POST', $event['body'] ); }
rev01_check( array( 200, 200, 200 ) === $codes, 'C: las tres reentregas completan la conciliación (' . implode( ',', $codes ) . ')' );
$same( $after, rev01_state( $b['thread'], $b['product'] ), 'C: las reentregas no duplican pedido, asignación ni mensaje' );
$child = rev01_child( array( 'kind' => 'notice', 'order' => $order_id ) );
$key   = static fn(): ?string => $wpdb->get_var( $wpdb->prepare( "SELECT HEX(verified_payment_key) FROM `{$wpdb->prefix}bsc_chat_orders` WHERE order_id=%d", $order_id ) );
rev01_check( 6 === $child['exit'] && null === $key(), 'C: el aviso cortado antes del COMMIT no deja el pago marcado como avisado' );
$same( $after, rev01_state( $b['thread'], $b['product'] ), 'C: el aviso cortado no deja mensaje ni entrega' );
rev01_hook_notice(); // Desde aquí, cada verificación del tema intenta avisar, como con el módulo encendido.
$codes = array();
for ( $i = 0; $i < 3; ++$i ) { $codes[] = (int) bsc_wompi_process_webhook( 'POST', $event['body'] ); }
$outcomes = array();
for ( $i = 0; $i < 3; ++$i ) { $outcomes[] = rev01_wiring()['paid']->handle( $order_id ); }
rev01_wiring()['paid']->sweep();
rev01_check( array( 200, 200, 200 ) === $codes && array( OnPaid::DUPLICATE, OnPaid::DUPLICATE, OnPaid::DUPLICATE ) === $outcomes, 'C: repetir el aviso responde duplicado (' . implode( ',', $outcomes ) . ')' );
$same( array_merge( $after, array( 'messages' => 2, 'jobs' => 2 ) ), rev01_state( $b['thread'], $b['product'] ), 'C: un pedido, una unidad y exactamente un aviso de pago con su entrega' );
$order = wc_get_order( $order_id );
rev01_check( $order->is_paid() && 'rev01-wa-' . $order_id === $order->get_transaction_id() && null !== $key(), 'C: una sola transacción aprobada y aviso registrado' );
$notes    = wc_get_order_notes( array( 'order_id' => $order_id, 'limit' => 200 ) );
$verified = array_filter( $notes, static fn( $note ) => str_contains( $note->content, 'Pago Wompi verificado' ) );
rev01_check( 1 === count( $verified ), 'C: una sola nota de verificación del tema (' . count( $verified ) . ')' );

foreach ( glob( $rev01_tmp . '/*' ) ?: array() as $file ) { unlink( $file ); }
rmdir( $rev01_tmp );
echo wp_json_encode( array( 'checks' => $rev01_checks, 'failures' => $rev01_failures, 'storage' => wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled() ? 'HPOS' : 'posts', 'api' => 'Wompi interceptado' ) ) . PHP_EOL;
exit( $rev01_failures ? 1 : 0 );
