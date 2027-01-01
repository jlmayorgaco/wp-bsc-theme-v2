<?php
/**
 * BOT-02 (#184): selección, cotización y pedido del bot de WhatsApp contra WooCommerce real (HPOS) y las tablas del chat.
 *
 * Recorre la conversación con `WhatsAppCheckout::advance`, cotiza con `WhatsAppOrder::price` y crea el pedido con
 * `WhatsAppOrder::place` sobre `WooOrders`, igual que `Module::whatsapp_checkout_turn`. Casos:
 * - dos destinos con tarifa distinta: el total cambia y el bot vuelve a pedir confirmación;
 * - cambio de precio entre la cotización y el «confirmo»: no hay pedido hasta una nueva confirmación;
 * - reintento del mismo turno y del mismo cobro: un solo pedido y un solo vínculo pedido-carrito;
 * - importe: lo calcula el servidor; un resumen alterado no crea pedido y el enlace de Wompi cobra lo aprobado.
 *
 * Solo Local (`bot02-local-support.php`): base de loopback, llaves Wompi sintéticas y sin correo ni red.
 * Producto, clienta, carrito y pedidos son sintéticos y se borran en `finally`. No se contacta a Wompi, Meta ni a ningún modelo.
 *
 * Pendiente: compra como invitada (aquí solo clienta verificada).
 */

use BSC\Chat\Application\Sales\WhatsAppCheckout as Checkout;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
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

global $wpdb;
$checks = 0;
$failures = array();
function bot02_check( bool $ok, string $label ): void {
	global $checks, $failures;
	++$checks;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) {
		$failures[] = $label;
	}
}

$product_id = 0;
$user_id = 0;
$cart_id = wp_generate_uuid4();
$thread_id = wp_generate_uuid4();
$order_ids = array();
$cron_before = bot02_cron_keys();
$table =static fn( string $name ): string => $wpdb->prefix . 'bsc_chat_' . $name;
$chat_orders = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table( 'orders' )}` WHERE cart_id=%s", $cart_id ) );
$marked = static fn(): array => array_map( 'intval', wc_get_orders( array( 'limit' => -1, 'return' => 'ids', 'status' => array_keys( wc_get_order_statuses() ), 'meta_key' => OrderLink::MARK_CART, 'meta_value' => $cart_id ) ) );

try {
	$bot02_product = new WC_Product_Simple();
	$bot02_product->set_name( 'BOT02 producto sintético' );
	$bot02_product->set_slug( 'bot02-' . wp_generate_uuid4() );
	$bot02_product->set_sku( 'BOT02-' . wp_generate_uuid4() );
	$bot02_product->set_regular_price( 45000 );
	$bot02_product->set_status( 'publish' );
	$bot02_product->set_catalog_visibility( 'catalog' );
	$product_id = $bot02_product->save();
	// Inventario dual, como en la tienda: la reserva del pedido descuenta de bodega (no usa `wc_reserved_stock`).
	update_post_meta( $product_id, '_stock_bodega', 10 );
	update_post_meta( $product_id, '_stock_tienda', 0 );
	BSC_Stock::sync_stock_status( $product_id );
	$stock = static function () use ( $product_id ): int {
		wp_cache_delete( $product_id, 'post_meta' );
		return BSC_Stock::get_total_stock( $product_id );
	};
	// Filas de metadatos del pedido tal como quedaron en HPOS: clave => veces.
	$meta_rows = static function ( int $id ) use ( $wpdb ): array {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, COUNT(*) AS total FROM `{$wpdb->prefix}wc_orders_meta` WHERE order_id=%d GROUP BY meta_key", $id ), ARRAY_A );
		return array_map( 'intval', array_column( $rows, 'total', 'meta_key' ) );
	};
	$order_meta_check = static function ( int $id, string $step ) use ( $meta_rows ): void {
		$rows = $meta_rows( $id );
		$repeated = array_keys( array_filter( $rows, static fn( int $total ): bool => $total > 1 ) );
		$attribution = array_filter( array_keys( $rows ), static fn( string $key ): bool => str_starts_with( $key, '_wc_order_attribution_' ) );
		bot02_check( 1 === ( $rows['_bsc_chat_approved_cents'] ?? 0 ), $step . ': un solo importe aprobado en HPOS' );
		bot02_check( array() === $repeated, $step . ': sin metadatos repetidos ' . implode( ',', $repeated ) );
		bot02_check( array() === $attribution && 'bsc-whatsapp' === wc_get_order( $id )->get_created_via(), $step . ': el canal es solo created_via, sin atribución web añadida' );
	};

	$created = wp_insert_user( array( 'user_login' => 'bot02-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password( 40 ), 'user_email' => 'bot02-' . wp_generate_uuid4() . '@example.invalid', 'role' => 'customer' ) );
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
	bot02_check( $buyer instanceof WhatsAppOrder && ! $buyer->needs_email(), 'clienta verificada sintética habilitada para comprar por WhatsApp' );
	if ( ! $buyer instanceof WhatsAppOrder ) {
		throw new RuntimeException( 'buyer_unavailable' );
	}

	$offer = ( new BscCatalog() )->find( $product_id );
	bot02_check( null !== $offer && 4500000 === $offer->price->cents, 'la oferta y su precio salen del catálogo de WooCommerce' );
	$cart = new Cart( $cart_id, $thread_id, 1, array( new CartLine( $offer, 2 ) ) );
	$wpdb->insert(
		$table( 'carts' ),
		array(
			'id' => $cart_id, 'thread_id' => $thread_id, 'active_thread_id' => $thread_id, 'version' => 1, 'state' => 'quoted', 'currency' => 'COP',
			'subtotal_cents' => 9000000, 'quote_digest' => random_bytes( 32 ),
			'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 1800 ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ),
		)
	);
	$work = new UnitOfWork( $wpdb );
	$bot02_store = new WooOrders( $wpdb, $work );
	$thread = new Conversation( $thread_id, 'bot02-identity', 1 );

	$bot02_calls = 0;
	$bot02_quotes = array();
	$price = static function ( array $fields ) use ( $buyer, &$cart, &$bot02_quotes ): array {
		$summary = $buyer->price( $cart, $fields );
		$bot02_quotes[] = $summary;
		return $summary;
	};
	$place = static function ( array $fields, array $summary ) use ( $buyer, &$cart, $bot02_store, $work, &$bot02_calls, &$order_ids ): int {
		++$bot02_calls;
		$id = $work->run( static fn(): int => BSC_DB_Lock::within_existing_transaction( static fn(): int => $buyer->place( $cart, $fields, $summary, $bot02_store, 1 ) ) );
		$order_ids[] = $id;
		return $id;
	};

	$bot02_history = array();
	$seq = 0;
	$add = static function ( string $author, string $kind, string $body, Delivery $delivery ) use ( &$bot02_history, &$seq ): void {
		$bot02_history[] = new Message( ++$seq, $author, $kind, $body, $delivery );
	};
	$turn = static function ( string $text, ?array $snapshot = null ) use ( &$bot02_history, &$seq, $add, $thread, &$cart, $buyer, $price, $place ): array {
		$add( 'customer', 'text', $text, Delivery::Received );
		try {
			$out = Checkout::advance( $thread, $cart, $snapshot ?? $bot02_history, time(), $buyer->binding(), $buyer->needs_email(), $price, $place, $buyer->saved_shipping() );
		} catch ( Throwable $error ) {
			// El módulo convierte cualquier excepción del turno en revisión humana.
			return array( 'review' => true, 'error' => $error->getMessage() );
		}
		if ( isset( $out['event'] ) ) {
			$add( 'system', 'event', $out['event'], Delivery::Internal );
		}
		if ( isset( $out['text'] ) ) {
			$add( 'bot', 'text', $out['text'], Delivery::Sent );
		}
		if ( isset( $out['order'] ) ) {
			$add( 'bot', 'link', 'wompi-' . $out['order'], Delivery::Pending );
		}
		return $out;
	};

	$add( 'system', 'event', Checkout::start( $thread, $cart, time(), $buyer->binding() ), Delivery::Internal );
	$add( 'bot', 'text', Checkout::START, Delivery::Sent );
	$out = $turn( 'sí' );
	bot02_check( str_contains( $out['text'] ?? '', 'nombre' ), 'tras la autorización el bot pide los datos de entrega' );

	// Destino 1: Bogotá.
	$bogota = 9000000 + (int) round( bsc_get_bogota_shipping_price() * 100 );
	$other = 9000000 + (int) round( bsc_get_other_shipping_price() * 100 );
	$out = $turn( "Ana Prueba\nBogotá\nCalle 10 # 20-30 apto 401" );
	$first = end( $bot02_quotes );
	bot02_check( is_array( $first ) && $bogota === ( $first['total'] ?? null ) && str_contains( $out['text'] ?? '', 'confirmo el pedido' ), 'destino 1: total del servidor con la tarifa de Bogotá y pedido de confirmación' );
	bot02_check( 0 === $bot02_calls && array() === $marked(), 'destino 1: cotizar no crea pedidos' );

	// Destino 2: otra zona. El total cambia y se exige otra confirmación.
	$out = $turn( 'cambiar ciudad' );
	bot02_check( str_contains( $out['text'] ?? '', 'ciudad' ), 'cambiar la ciudad vuelve a preguntar el destino' );
	$out = $turn( 'Medellín, Antioquia' );
	$second = end( $bot02_quotes );
	bot02_check( $bogota !== $other && $other === ( $second['total'] ?? null ) && ! hash_equals( $first['digest'], $second['digest'] ), 'destino 2: el total cambia con la zona y la huella también' );
	bot02_check( 0 === $bot02_calls && str_contains( $out['text'] ?? '', 'confirmo el pedido' ), 'destino 2: el nuevo total se muestra y se pide confirmación de nuevo' );

	// Un importe dictado por la clienta no se acepta como confirmación ni cambia el cobro.
	$out = $turn( 'confirmo el pedido por 1000 pesos' );
	bot02_check( 0 === $bot02_calls && ! isset( $out['order'] ), 'un importe escrito en el mensaje no confirma ni fija el cobro' );

	// Cambio de precio entre la cotización y el «confirmo».
	$bot02_product = wc_get_product( $product_id );
	$bot02_product->set_regular_price( 47000 );
	$bot02_product->save();
	$cart = new Cart( $cart_id, $thread_id, 1, array( new CartLine( ( new BscCatalog() )->find( $product_id ), 2 ) ) );
	$changed = 9400000 + (int) round( bsc_get_other_shipping_price() * 100 );
	$out = $turn( 'confirmo el pedido' );
	$third = end( $bot02_quotes );
	bot02_check( 0 === $bot02_calls && array() === $marked() && str_starts_with( $out['text'] ?? '', 'Algo cambió' ), 'cambio de precio: sin pedido y el bot avisa que el resumen cambió' );
	bot02_check( $changed === ( $third['total'] ?? null ) && str_contains( $out['text'] ?? '', number_format( $changed / 100, 0, ',', '.' ) ), 'cambio de precio: el nuevo total sale de WooCommerce y se muestra' );

	// Un resumen alterado (importe distinto al del servidor) no llega a pedido y no deja rastros.
	$tampered = $third;
	$tampered['total'] = 100000;
	$error = '';
	try {
		$place( array( 'name' => 'Ana Prueba', 'city' => 'Medellín, Antioquia', 'address' => 'Calle 10 # 20-30 apto 401' ), $tampered );
	} catch ( Throwable $e ) {
		$error = $e->getMessage();
	}
	$state = $wpdb->get_var( $wpdb->prepare( "SELECT state FROM `{$table( 'carts' )}` WHERE id=%s", $cart_id ) );
	bot02_check( 'order_changed' === $error && array() === $marked() && 0 === $chat_orders() && 'quoted' === $state, 'importe alterado: se rechaza, se revierte el pedido y el carrito sigue cotizado' );
	bot02_check( 10 === $stock(), 'importe alterado: existencias intactas en 10' );
	$bot02_calls = 0;

	// Nueva confirmación sobre el total vigente. Restos de atribución de un checkout web no deben llegar al pedido del chat.
	$before = $bot02_history;
	$original_post = $_POST;
	$original_cookie = $_COOKIE;
	$_COOKIE['bsc_analytics_consent'] = 'granted';
	$_POST['wc_order_attribution_source_type'] = 'utm';
	$_POST['wc_order_attribution_utm_source'] = 'instagram';
	try {
		$out = $turn( 'confirmo el pedido' );
	} finally {
		$_POST = $original_post;
		$_COOKIE = $original_cookie;
	}
	$order_id = (int) ( $out['order'] ?? 0 );
	$order = $order_id ? wc_get_order( $order_id ) : null;
	bot02_check( 1 === $bot02_calls && $order instanceof WC_Order && $marked() === array( $order_id ), 'confirmación vigente: un pedido' );
	$cents = $order ? (int) round( 100 * (float) $order->get_total() ) : 0;
	bot02_check( $changed === $cents && $changed === (int) $order->get_meta( '_bsc_chat_approved_cents' ), 'el pedido cobra el total aprobado que calculó el servidor' );
	bot02_check( $second['place']['city'] === $order->get_shipping_city() && $second['place']['state'] === $order->get_shipping_state() && $first['place']['city'] !== $order->get_shipping_city() && 'bsc-whatsapp' === $order->get_created_via(), 'el pedido conserva el segundo destino y el canal' );
	// Dos unidades en el carrito: 10 pasa a 8 con una sola reserva.
	$reserved = static function () use ( $order_id ): array {
		$out = array();
		foreach ( wc_get_order( $order_id )->get_items() as $item ) {
			$item->read_meta_data( true );
			$out[] = array( (int) $item->get_meta( '_bsc_stock_bodega_qty' ), (string) $item->get_meta( '_bsc_stock_allocation_cycle' ), (string) $item->get_meta( '_bsc_stock_released' ) );
		}
		return $out;
	};
	$allocation = $reserved();
	bot02_check( 8 === $stock() && 1 === count( $allocation ) && 2 === $allocation[0][0] && '' !== $allocation[0][1] && '' === $allocation[0][2], 'confirmación: una sola reserva de 2 unidades (10 → 8)' );
	$order_meta_check( $order_id, 'confirmación' );

	// Reintentos: el mismo «confirmo» repetido, un trabajador con historial atrasado y el mismo cobro otra vez.
	$turn( 'confirmo el pedido' );
	bot02_check( null === Checkout::pending( $bot02_history ), 'tras el enlace, un «confirmo» repetido ya no abre la compra' );
	$out = $turn( 'confirmo el pedido', array_merge( $before, array( end( $bot02_history ) ) ) );
	bot02_check( isset( $out['review'] ) && 'cart_conflict' === ( $out['error'] ?? '' ), 'reintento con historial atrasado: el carrito ya pedido lo rechaza' );
	$error = '';
	try {
		$place( array( 'name' => 'Ana Prueba', 'city' => 'Medellín, Antioquia', 'address' => 'Calle 10 # 20-30 apto 401' ), $third );
	} catch ( Throwable $e ) {
		$error = $e->getMessage();
	}
	bot02_check( 'cart_conflict' === $error && $marked() === array( $order_id ), 'reintento del mismo cobro: sin segundo pedido' );
	$links = $wpdb->get_results( $wpdb->prepare( "SELECT order_id, cart_version FROM `{$table( 'orders' )}` WHERE cart_id=%s", $cart_id ), ARRAY_A );
	bot02_check( 1 === count( $links ) && $order_id === (int) $links[0]['order_id'] && 1 === (int) $links[0]['cart_version'], 'una sola atribución pedido-carrito en el chat' );
	$order = wc_get_order( $order_id );
	$order->read_meta_data( true );
	bot02_check( 1 === count( $order->get_meta( OrderLink::MARK_THREAD, false ) ) && $thread_id === $order->get_meta( OrderLink::MARK_THREAD ), 'el pedido lleva una sola marca de hilo' );
	bot02_check( 8 === $stock() && $allocation === $reserved(), 'reintentos: las existencias siguen en 8 con la misma reserva' );
	$order_meta_check( $order_id, 'reintentos' );

	// El enlace de pago usa el total del pedido aunque el catálogo cambie después.
	$bot02_product = wc_get_product( $product_id );
	$bot02_product->set_regular_price( 30000 );
	$bot02_product->save();
	$message = WompiCheckout::message( $order_id, $thread_id, 1, time(), (int) $user_id );
	$query = array();
	if ( is_string( $message ) && preg_match( '~https://checkout\.wompi\.co/p/\?(\S+)~', $message, $match ) ) {
		parse_str( $match[1], $query );
	}
	bot02_check( (string) $changed === ( $query['amount-in-cents'] ?? '' ) && (string) $order_id === ( $query['reference'] ?? '' ), 'el enlace de Wompi cobra el importe aprobado del pedido' );
	bot02_check( null === WompiCheckout::message( $order_id, $thread_id, 1, time(), (int) $user_id + 1 ), 'el enlace no se muestra a otra cuenta' );
} catch ( Throwable $error ) {
	bot02_check( false, 'error inesperado: ' . get_class( $error ) . ' ' . $error->getMessage() );
} finally {
	$leftover = 0;
	// Se reúnen antes de borrar: incluye pedidos marcados que `$place` no llegó a anotar.
	$order_ids = array_values( array_filter( array_unique( array_merge( $order_ids, $marked() ) ), static fn( int $id ): bool => $id > 0 ) );
	foreach ( $order_ids as $id ) {
		$order = wc_get_order( $id );
		// Solo pedidos de este carrito sintético.
		if ( $order && $cart_id === $order->get_meta( OrderLink::MARK_CART ) && 'bsc-whatsapp' === $order->get_created_via() ) {
			wc_release_stock_for_order( $order );
			$order->delete( true );
		}
	}
	$leftover += bot02_unschedule_own_events( $cron_before, $order_ids );
	$wpdb->delete( $table( 'orders' ), array( 'cart_id' => $cart_id ) );
	$wpdb->delete( $table( 'lines' ), array( 'cart_id' => $cart_id ) );
	$wpdb->delete( $table( 'carts' ), array( 'id' => $cart_id ) );
	if ( $product_id ) {
		wc_get_product( $product_id )?->delete( true );
	}
	if ( $user_id ) {
		wp_delete_user( (int) $user_id );
	}
	$bot02_restore_wompi();
	$leftover += count( $marked() ) + $chat_orders();
	$leftover += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table( 'carts' )}` WHERE id=%s", $cart_id ) );
	$leftover += $order_ids ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $wpdb->prefix . 'wc_reserved_stock` WHERE order_id IN (' . implode( ',', array_map( 'intval', $order_ids ) ) . ')' ) : 0;
	bot02_check( 0 === $leftover && ! wc_get_product( $product_id ) && ! get_userdata( (int) $user_id ), 'limpieza: sin pedidos, vínculos, carrito, reservas, producto ni clienta sintética' );
}

echo PHP_EOL . ( $failures ? 'FAIL' : 'PASS' ) . " · {$checks} comprobaciones, " . count( $failures ) . ' fallos' . PHP_EOL;
exit( $failures ? 1 : 0 );
