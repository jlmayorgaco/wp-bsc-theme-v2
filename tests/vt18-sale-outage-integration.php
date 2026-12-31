<?php
/**
 * VT18 (#257): venta y posventa del chat ante cortes de servicio, contra WooCommerce real (HPOS), las tablas del chat y la
 * conciliación Wompi del tema sobre el MySQL local.
 *
 * Extiende SIM06 (dobles en memoria) a los pasos con escrituras reales:
 * A. Pedido del chat a medio crear (`WhatsAppOrder::place` dentro de `UnitOfWork`, como `Module::whatsapp_checkout_turn`) cuando
 *    la conexión a MySQL se corta en cada escritura importante, o MySQL rechaza escrituras que WooCommerce no comprueba. Se compara el número de pedidos,
 *    vínculos, reservas e inventario y se reintenta: un solo pedido y una sola asignación.
 * B. Enlace de Wompi emitido y Wompi caído: el enlace vence sin renovarse, la reserva se libera, otra compradora toma la última
 *    unidad y la aprobación tardía queda en revisión sin sobreventa; la reentrega no duplica nota ni aviso.
 * C. Webhook firmado durante el corte (API de Wompi caída o MySQL caído al conciliar) y después: 503 para que Wompi reintente,
 *    sin pago parcial; al volver, un solo cobro, una nota y una asignación.
 *
 * Solo Local (`BSC_LOCAL_INTEGRATION=1`, host bsc.local). Correo y red bloqueados antes de cargar WordPress; la API de Wompi se
 * intercepta en memoria. Producto, clienta, carritos y pedidos son sintéticos y se borran en `finally`.
 *
 * Uso: bash rt2.sh <worktree> tests/vt18-sale-outage-integration.php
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

if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( "Local test opt-in required.\n" );
}
$GLOBALS['vt18_mail'] = 0;
$GLOBALS['wp_filter'] = $GLOBALS['wp_filter'] ?? array();
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array(
	'function'      => static function () {
		++$GLOBALS['vt18_mail'];
		return true;
	},
	'accepted_args' => 1,
);
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'vt18_network_disabled', 'blocked' ), 'accepted_args' => 3 );
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'bsc.local';
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( "Only bsc.local is allowed.\n" );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
if ( ! class_exists( WhatsAppOrder::class ) || ! class_exists( 'BSC_Order_Stock' ) || ! Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
	exit( "BSC Chat, inventario o HPOS no disponibles.\n" );
}
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX );
// Motivo técnico de la última respuesta del webhook (solo códigos, sin datos).
$GLOBALS['vt18_reason'] = '';
add_filter(
	'woocommerce_logger_log_message',
	static function ( $message, $level, $context ) {
		if ( 'bsc-wompi' === ( $context['source'] ?? '' ) ) {
			$GLOBALS['vt18_reason'] = (string) ( $context['reason'] ?? '' );
		}
		return $message;
	},
	10,
	3
);
add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );

global $wpdb;
$vt18_checks   = 0;
$vt18_failures = array();
function vt18_check( bool $ok, string $label ): void {
	++$GLOBALS['vt18_checks'];
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) {
		$GLOBALS['vt18_failures'][] = $label;
	}
}

/*
 * Corte de MySQL: antes de la siguiente sentencia que coincida, la conexión de la transacción se mata desde ella misma.
 * wpdb se reconecta solo (error 2006) y repite la sentencia, igual que tras un reinicio del servidor o un corte de red.
 */
$GLOBALS['vt18_cut']   = null;
$GLOBALS['vt18_killed'] = 0;
add_filter(
	'query',
	static function ( $sql ) {
		$pattern = $GLOBALS['vt18_cut'];
		if ( null !== $pattern && is_string( $sql ) && preg_match( $pattern, $sql ) ) {
			$GLOBALS['vt18_cut'] = null;
			$dbh                 = $GLOBALS['wpdb']->dbh;
			if ( $dbh instanceof mysqli ) {
				$thread = mysqli_thread_id( $dbh );
				try {
					mysqli_query( $dbh, 'KILL ' . (int) $thread );
				} catch ( Throwable $error ) {
					unset( $error );
				}
				++$GLOBALS['vt18_killed'];
			}
		}
		return $sql;
	},
	PHP_INT_MAX
);

// Caída de una sentencia de escritura (MySQL en solo lectura o tabla bloqueada) mientras el patrón esté armado.
$GLOBALS['vt18_fail_writes'] = null;
add_filter(
	'query',
	static function ( $sql ) {
		$pattern = $GLOBALS['vt18_fail_writes'];
		if ( null !== $pattern && is_string( $sql ) && preg_match( $pattern, $sql ) ) {
			// La sentencia conserva su verbo y falla en MySQL, como una espera de bloqueo agotada o una tabla bloqueada.
			return (string) preg_replace( '/^(\s*(?:INSERT\s+INTO|UPDATE)\s+)`?(\w+)`?/i', '$1`$2_vt18_down`', $sql, 1 );
		}
		return $sql;
	},
	PHP_INT_MAX - 1
);

// API privada de Wompi: transacciones en memoria; `down` simula la caída.
$GLOBALS['vt18_tx']        = array();
$GLOBALS['vt18_wompi_api'] = 'up';
$GLOBALS['vt18_api_calls'] = 0;
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( ! preg_match( '{^https://sandbox\.wompi\.co/v1/transactions/(vt18-[a-zA-Z0-9_-]+)$}D', (string) $url, $match ) || 'GET' !== ( $args['method'] ?? '' ) ) {
			return new WP_Error( 'vt18_network_blocked' );
		}
		++$GLOBALS['vt18_api_calls'];
		if ( 'down' === $GLOBALS['vt18_wompi_api'] ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28' );
		}
		$tx = $GLOBALS['vt18_tx'][ $match[1] ] ?? null;
		return array( 'headers' => array(), 'body' => wp_json_encode( array( 'data' => $tx ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
	},
	PHP_INT_MAX, // Después del bloqueo general: responde solo a Wompi y bloquea todo lo demás.
	3
);

$vt18_settings = class_exists( 'Wompi_Portal_Pagos_Main' ) ? Wompi_Portal_Pagos_Main::$settings : null;
$vt18_secret   = 'vt18-local-' . wp_generate_password( 24, false );
$vt18_inbox    = null;
$vt18_products = array();
$vt18_carts    = array();
$vt18_orders   = array();
$vt18_user     = 0;
$vt18_users    = array();
$vt18_crypto   = new Encryption( 'vt18', array( 'vt18' => random_bytes( 32 ) ), random_bytes( 32 ) );
$vt18_fields   = array( 'name' => 'Ana Prueba', 'city' => 'Medellín, Antioquia', 'address' => 'Calle 10 # 20-30 apto 401' );
$vt18_work     = new UnitOfWork( $wpdb );
$vt18_store    = new WooOrders( $wpdb, $vt18_work );
$vt18_table    = static fn( string $name ): string => $wpdb->prefix . 'bsc_chat_' . $name;

function vt18_product( int $stock ): int {
	$product = new WC_Product_Simple();
	$product->set_name( 'VT18 producto sintético' );
	$product->set_slug( 'vt18-' . wp_generate_uuid4() );
	$product->set_sku( 'VT18-' . wp_generate_uuid4() );
	$product->set_regular_price( 45000 );
	$product->set_status( 'publish' );
	$product->set_catalog_visibility( 'catalog' );
	$product->set_manage_stock( true );
	$product->set_stock_quantity( $stock );
	$product->update_meta_data( '_bsc_vt18_fixture', '1' );
	$id                         = $product->save();
	$GLOBALS['vt18_products'][] = $id;
	// Inventario dual del tema: bodega y tienda, como en REV01.
	update_post_meta( $id, '_stock_bodega', $stock );
	update_post_meta( $id, '_stock_tienda', 0 );
	BSC_Stock::sync_stock_status( $id );
	return $id;
}

function vt18_cart( int $product, int $qty = 1 ): Cart {
	global $wpdb;
	$id     = wp_generate_uuid4();
	$thread = wp_generate_uuid4();
	$offer  = ( new BscCatalog() )->find( $product );
	if ( null === $offer ) {
		throw new RuntimeException( 'offer_missing' );
	}
	$wpdb->insert(
		$GLOBALS['wpdb']->prefix . 'bsc_chat_carts',
		array(
			'id' => $id, 'thread_id' => $thread, 'active_thread_id' => $thread, 'version' => 1, 'state' => 'quoted', 'currency' => 'COP',
			'subtotal_cents' => $offer->price->cents * $qty, 'quote_digest' => random_bytes( 32 ),
			'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 1800 ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ),
		)
	);
	$GLOBALS['vt18_carts'][] = $id;
	return new Cart( $id, $thread, 1, array( new CartLine( $offer, $qty ) ) );
}

function vt18_buyer( int $user ): WhatsAppOrder {
	$buyer = WhatsAppOrder::buyer( '+573001112233', $user, false, $GLOBALS['vt18_crypto'] );
	if ( ! $buyer instanceof WhatsAppOrder ) {
		throw new RuntimeException( 'buyer_unavailable' );
	}
	return $buyer;
}

/** Mismo contrato que `Module::whatsapp_checkout_turn`: el pedido nace dentro de la transacción del turno. */
function vt18_place( WhatsAppOrder $buyer, Cart $cart ): array {
	try {
		$summary = $buyer->price( $cart, $GLOBALS['vt18_fields'] );
		$id                       = $GLOBALS['vt18_work']->run( static fn(): int => BSC_DB_Lock::within_existing_transaction( static fn(): int => $buyer->place( $cart, $GLOBALS['vt18_fields'], $summary, $GLOBALS['vt18_store'], 1 ) ) );
		$GLOBALS['vt18_orders'][] = $id;
		return array( 'id' => $id, 'error' => '' );
	} catch ( Throwable $error ) {
		return array( 'id' => 0, 'error' => $error->getMessage() );
	}
}

/** Estado observable de un carrito: pedidos con su marca, vínculos, estado, reservas e inventario. */
function vt18_state( Cart $cart, int $product ): array {
	global $wpdb;
	wp_cache_flush();
	$orders = array_map( 'intval', wc_get_orders( array( 'limit' => -1, 'return' => 'ids', 'status' => array_keys( wc_get_order_statuses() ), 'meta_key' => OrderLink::MARK_CART, 'meta_value' => $cart->id ) ) );
	foreach ( $orders as $id ) {
		if ( ! in_array( $id, $GLOBALS['vt18_orders'], true ) ) {
			$GLOBALS['vt18_orders'][] = $id;
		}
	}
	$links    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$wpdb->prefix}bsc_chat_orders` WHERE cart_id=%s", $cart->id ) );
	$state    = (string) $wpdb->get_var( $wpdb->prepare( "SELECT state FROM `{$wpdb->prefix}bsc_chat_carts` WHERE id=%s", $cart->id ) );
	$reserved = $orders ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $wpdb->prefix . 'wc_reserved_stock` WHERE order_id IN (' . implode( ',', $orders ) . ')' ) : 0;
	return array( 'orders' => count( $orders ), 'ids' => $orders, 'links' => $links, 'cart' => $state, 'reserved' => $reserved, 'stock' => vt18_stock( $product ) );
}

function vt18_stock( int $product ): int {
	wp_cache_delete( $product, 'post_meta' );
	wp_cache_delete( $product, 'posts' );
	return (int) BSC_Stock::get_total_stock( $product );
}

function vt18_allocated( int $order_id ): int {
	$count = 0;
	$order = wc_get_order( $order_id );
	foreach ( $order ? $order->get_items() : array() as $item ) {
		$item->read_meta_data( true );
		$count += $item->get_meta( '_bsc_stock_allocated_at', true ) && ! $item->get_meta( '_bsc_stock_released', true ) ? 1 : 0;
	}
	return $count;
}

/** Sandbox de Wompi con un secreto efímero, como REV01. */
function vt18_wompi( string $secret ): void {
	Wompi_Portal_Pagos_Main::$settings['testmode']              = 'yes';
	Wompi_Portal_Pagos_Main::$settings['test_event_secret_key'] = $secret;
	if ( 'bsc_wompi_inbox_v1_test' !== bsc_wompi_inbox_key() ) {
		throw new RuntimeException( 'Sandbox required.' );
	}
}

function vt18_tx( WC_Order $order, string $status, string $suffix ): object {
	$id = 'vt18-' . $order->get_id() . $suffix;
	$tx = (object) array( 'id' => $id, 'reference' => (string) $order->get_id(), 'status' => $status, 'amount_in_cents' => (int) round( 100 * (float) $order->get_total() ), 'currency' => 'COP', 'payment_method_type' => 'NEQUI' );
	$GLOBALS['vt18_tx'][ $id ] = $tx;
	return $tx;
}

function vt18_event( object $tx, string $secret ): string {
	$event = (object) array( 'event' => 'transaction.updated', 'environment' => 'test', 'timestamp' => time(), 'data' => (object) array( 'transaction' => $tx ), 'signature' => (object) array( 'properties' => array( 'transaction.id', 'transaction.status', 'transaction.amount_in_cents' ) ) );
	$event->signature->checksum = hash( 'sha256', $tx->id . $tx->status . $tx->amount_in_cents . $event->timestamp . $secret );
	return wp_json_encode( $event );
}

function vt18_notes( int $order_id ): int {
	return count( array_filter( wc_get_order_notes( array( 'order_id' => $order_id, 'limit' => 200 ) ), static fn( $note ) => str_contains( $note->content, 'Pago Wompi verificado' ) ) );
}

/** Avisos programados para el pedido (correo transaccional diferido del tema). */
function vt18_jobs( int $order_id ): int {
	$count = 0;
	foreach ( as_get_scheduled_actions( array( 'hook' => 'bsc_order_email_job', 'per_page' => -1 ), 'OBJECT' ) as $action ) {
		$args   = array_values( $action->get_args() );
		$count += $order_id === (int) ( $args[0] ?? 0 ) ? 1 : 0;
	}
	return $count;
}

/** Reintentos pendientes de la consulta a Wompi para una transacción. */
function vt18_retries( string $tx_id ): array {
	$out = array();
	foreach ( as_get_scheduled_actions( array( 'hook' => 'bsc_wompi_retry_transaction', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ), 'OBJECT' ) as $action ) {
		$args = array_values( $action->get_args() );
		if ( $tx_id === ( $args[0] ?? '' ) ) {
			$out[] = $args;
		}
	}
	return $out;
}

function vt18_brief( array $s ): string {
	unset( $s['ids'] );
	return wp_json_encode( $s );
}

try {
	$vt18_user = wp_insert_user( array( 'user_login' => 'vt18-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password( 40 ), 'user_email' => 'vt18-' . wp_generate_uuid4() . '@example.invalid', 'role' => 'customer' ) );
	if ( is_wp_error( $vt18_user ) ) {
		throw new RuntimeException( 'user_fixture_failed' );
	}
	foreach ( array( 'first_name' => 'Ana', 'last_name' => 'Prueba', 'cedula' => '100200300' ) as $key => $value ) {
		update_user_meta( $vt18_user, 'billing_' . $key, $value );
	}
	$buyer = vt18_buyer( (int) $vt18_user );
	echo 'INFO HPOS activo · aislamiento ' . $wpdb->get_var( 'SELECT @@transaction_isolation' ) . ' · WooCommerce ' . WC_VERSION . PHP_EOL;

	// ---------------------------------------------------------------- A. Pedido del chat a medio crear.
	$p    = preg_quote( $wpdb->prefix, '/' );
	$cuts = array(
		'tras reservar el carrito, al crear el pedido'   => '/^\s*INSERT\s+INTO\s+`?' . $p . 'posts`?\s/i',
		'a media escritura del pedido'                   => '/^\s*INSERT\s+INTO\s+`?' . $p . 'wc_order_addresses`?/i',
		'con el pedido escrito, al vincularlo'           => '/^\s*INSERT\s+INTO\s+`?' . $p . 'bsc_chat_orders`?/i',
		'con el vínculo hecho, al asignar inventario'    => '/^\s*SELECT\s+GET_LOCK\(\s*\'bsc:/i',
		'al descontar la bodega'                         => '/^\s*UPDATE\b.*_stock_bodega/is',
		'en el COMMIT'                                   => '/^\s*COMMIT\s*$/i',
	);
	$faults = array();
	foreach ( $cuts as $label => $pattern ) {
		$faults[ 'corte de MySQL ' . $label ] = array(
			static function () use ( $pattern ): void {
				$GLOBALS['vt18_killed'] = 0;
				$GLOBALS['vt18_cut']    = $pattern;
			},
			static function (): bool {
				$fired               = null === $GLOBALS['vt18_cut'] && 1 === $GLOBALS['vt18_killed'];
				$GLOBALS['vt18_cut'] = null;
				return $fired;
			},
		);
	}
	// MySQL rechaza escrituras sueltas de WooCommerce (espera de bloqueo agotada, tabla bloqueada, disco lleno): WooCommerce
	// no lanza, sigue y el pedido quedaba confirmado sin sus líneas o sin sus marcas.
	$faults['MySQL rechaza las líneas del pedido'] = array(
		static function () use ( $p ): void {
			$GLOBALS['vt18_fail_writes'] = '/^\s*INSERT\s+INTO\s+`?' . $p . 'woocommerce_order_items`?/i';
		},
		static function (): bool {
			$GLOBALS['vt18_fail_writes'] = null;
			return true;
		},
	);
	$faults['MySQL rechaza los metadatos del pedido'] = array(
		static function () use ( $p ): void {
			$GLOBALS['vt18_fail_writes'] = '/^\s*INSERT\s+INTO\s+`?' . $p . 'wc_orders_meta`?/i';
		},
		static function (): bool {
			$GLOBALS['vt18_fail_writes'] = null;
			return true;
		},
	);
	foreach ( $faults as $label => [ $arm, $disarm ] ) {
		$product = vt18_product( 5 );
		$cart    = vt18_cart( $product );
		$before  = vt18_state( $cart, $product );
		$arm();
		$crash = vt18_place( $buyer, $cart );
		$fired = $disarm();
		$after = vt18_state( $cart, $product );
		vt18_check( $fired && 0 === $crash['id'] && '' !== $crash['error'], "A · {$label}: el turno falla y pasa a revisión ({$crash['error']})" );
		vt18_check( 0 === $after['orders'] && 0 === $after['links'] && 0 === $after['reserved'] && $before['stock'] === $after['stock'] && 'quoted' === $after['cart'], "A · {$label}: sin pedido huérfano, vínculo, reserva ni descuento de inventario " . vt18_brief( $after ) );
		$retry = vt18_place( $buyer, $cart );
		$final = vt18_state( $cart, $product );
		vt18_check( $retry['id'] > 0 && 1 === $final['orders'] && array( $retry['id'] ) === $final['ids'] && 1 === $final['links'] && 'ordered' === $final['cart'] && $before['stock'] - 1 === $final['stock'] && 1 === vt18_allocated( $retry['id'] ), "A · {$label}: al reintentar, un pedido, un vínculo y una unidad asignada " . vt18_brief( $final ) );
		$again = vt18_place( $buyer, $cart );
		vt18_check( 0 === $again['id'] && 'cart_conflict' === $again['error'] && 1 === vt18_state( $cart, $product )['orders'] && $before['stock'] - 1 === vt18_stock( $product ), "A · {$label}: un tercer intento del mismo turno no crea otro pedido ({$again['error']})" );
	}

	// Última unidad y dos compradoras: el corte deja la unidad libre, la otra la compra y el reintento no sobrevende.
	$vt18_user2 = wp_insert_user( array( 'user_login' => 'vt18-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password( 40 ), 'user_email' => 'vt18-' . wp_generate_uuid4() . '@example.invalid', 'role' => 'customer' ) );
	if ( is_wp_error( $vt18_user2 ) ) {
		throw new RuntimeException( 'user_fixture_failed' );
	}
	$vt18_users[] = (int) $vt18_user2;
	foreach ( array( 'first_name' => 'Bea', 'last_name' => 'Prueba', 'cedula' => '100200301' ) as $key => $value ) {
		update_user_meta( $vt18_user2, 'billing_' . $key, $value );
	}
	$buyer2 = vt18_buyer( (int) $vt18_user2 );
	$last   = vt18_product( 1 );
	$cart_a = vt18_cart( $last );
	$cart_b = vt18_cart( $last );
	$GLOBALS['vt18_killed'] = 0;
	$GLOBALS['vt18_cut']    = '/^\s*UPDATE\b.*_stock_bodega/is';
	$crash                  = vt18_place( $buyer, $cart_a );
	$GLOBALS['vt18_cut']    = null;
	vt18_check( 0 === $crash['id'] && 1 === vt18_stock( $last ) && 0 === vt18_state( $cart_a, $last )['orders'], 'Última unidad · el corte al descontar deja la unidad libre y sin pedido' );
	$won = vt18_place( $buyer2, $cart_b );
	vt18_check( $won['id'] > 0 && 0 === vt18_stock( $last ) && 1 === vt18_allocated( $won['id'] ), 'Última unidad · la otra compradora la compra' );
	$lost = vt18_place( $buyer, $cart_a );
	$sa   = vt18_state( $cart_a, $last );
	vt18_check( 0 === $lost['id'] && 0 === $sa['orders'] && 0 === $sa['links'] && 'quoted' === $sa['cart'] && 0 === vt18_stock( $last ), "Última unidad · el reintento de la primera no sobrevende ni deja pedido ({$lost['error']})" );

	// ---------------------------------------------------------------- B. Enlace de Wompi emitido y Wompi caído.
	vt18_wompi( $vt18_secret );
	$vt18_inbox = get_option( bsc_wompi_inbox_key(), null );
	$last       = vt18_product( 1 );
	$cart_a     = vt18_cart( $last );
	$first      = vt18_place( $buyer, $cart_a );
	$order      = wc_get_order( $first['id'] );
	$now        = time();
	$link       = $order ? WompiCheckout::message( $first['id'], $cart_a->thread_id, 1, $now, (int) $vt18_user ) : null;
	vt18_check( is_string( $link ) && str_contains( $link, 'https://checkout.wompi.co/p/?' ) && 0 === vt18_stock( $last ), 'B · el pedido del chat reserva la última unidad y emite el enlace de Wompi' );
	// Wompi caído: la clienta no puede pagar. El enlace vence y no se vuelve a mostrar uno vencido.
	$until = (int) wc_get_order( $first['id'] )->get_meta( '_bsc_chat_pay_until' );
	vt18_check( null === WompiCheckout::message( $first['id'], $cart_a->thread_id, 1, $until, (int) $vt18_user ), 'B · con el plazo vencido no se muestra un enlace de pago' );
	// Vence la reserva: el inventario vuelve sin pago.
	$order = wc_get_order( $first['id'] );
	$order->update_meta_data( '_bsc_stock_reservation_expires', time() - 1 );
	$order->save();
	BSC_Order_Stock::expire( $first['id'] );
	wp_cache_flush();
	vt18_check( 1 === vt18_stock( $last ) && 0 === vt18_allocated( $first['id'] ) && ! wc_get_order( $first['id'] )->is_paid(), 'B · la reserva vencida devuelve la unidad sin marcar pago' );
	vt18_check( false === WompiCheckout::renew( $first['id'], $cart_a->thread_id, 1, (int) $vt18_user, time() ) && null === WompiCheckout::message( $first['id'], $cart_a->thread_id, 1, time(), (int) $vt18_user ), 'B · sin reserva no se renueva ni se reemite el enlace' );
	$cart_b = vt18_cart( $last );
	$other  = vt18_place( $buyer2, $cart_b );
	vt18_check( $other['id'] > 0 && 0 === vt18_stock( $last ) && 1 === vt18_allocated( $other['id'] ), 'B · otra compradora toma la unidad liberada' );
	// Wompi vuelve y llega la aprobación tardía del primer pedido.
	$late  = vt18_tx( wc_get_order( $first['id'] ), 'APPROVED', '-late' );
	$mail  = $GLOBALS['vt18_mail'];
	$code  = bsc_wompi_process_webhook( 'POST', vt18_event( $late, $vt18_secret ) );
	$paid  = wc_get_order( $first['id'] );
	vt18_check( 200 === $code && $paid->get_date_paid() && 'on-hold' === $paid->get_status() && '' !== (string) $paid->get_meta( '_bsc_stock_review_required' ), 'B · la aprobación tardía tras liberar el inventario queda en espera con revisión (' . $code . ' ' . $GLOBALS['vt18_reason'] . ', ' . $paid->get_status() . ')' );
	vt18_check( 0 === vt18_stock( $last ) && 0 === vt18_allocated( $first['id'] ) && 1 === vt18_allocated( $other['id'] ), 'B · sin sobreventa: la unidad sigue con la otra compradora' );
	vt18_check( null === WompiCheckout::message( $first['id'], $cart_a->thread_id, 1, time(), (int) $vt18_user ), 'B · el pedido en revisión no vuelve a ofrecer enlace' );
	$notes = vt18_notes( $first['id'] );
	$jobs  = vt18_jobs( $first['id'] );
	$mail  = $GLOBALS['vt18_mail'];
	$code  = bsc_wompi_process_webhook( 'POST', vt18_event( $late, $vt18_secret ) );
	vt18_check( 200 === $code && $notes === vt18_notes( $first['id'] ) && $jobs === vt18_jobs( $first['id'] ) && $mail === $GLOBALS['vt18_mail'] && 'on-hold' === wc_get_order( $first['id'] )->get_status(), 'B · la reentrega de la aprobación no duplica nota, aviso ni correo' );

	// ---------------------------------------------------------------- C. Webhook durante el corte y después.
	$product = vt18_product( 5 );
	$outages = array(
		'API de Wompi caída'             => array(
			static function (): void {
				$GLOBALS['vt18_wompi_api'] = 'down';
			},
			static function (): void {
				$GLOBALS['vt18_wompi_api'] = 'up';
			},
		),
		'MySQL rechaza escribir el pedido' => array(
			static function () use ( $p ): void {
				$GLOBALS['vt18_fail_writes'] = '/^\s*(?:INSERT|UPDATE)\s+(?:INTO\s+)?`?' . $p . 'wc_orders(?:_meta)?`?\s/i';
			},
			static function (): void {
				$GLOBALS['vt18_fail_writes'] = null;
			},
		),
		'corte de MySQL al conciliar'    => array(
			static function () use ( $p ): void {
				$GLOBALS['vt18_killed'] = 0;
				$GLOBALS['vt18_cut']    = '/^\s*UPDATE\s+`?' . $p . 'wc_orders`?\s/i';
			},
			static function (): void {
				$GLOBALS['vt18_cut'] = null;
			},
		),
	);
	foreach ( $outages as $label => [ $down, $up ] ) {
		$cart  = vt18_cart( $product );
		$made  = vt18_place( $buyer, $cart );
		$stock = vt18_stock( $product );
		$tx    = vt18_tx( wc_get_order( $made['id'] ), 'APPROVED', '-' . substr( md5( $label ), 0, 6 ) );
		$body  = vt18_event( $tx, $vt18_secret );
		$jobs  = vt18_jobs( $made['id'] );
		$mail  = $GLOBALS['vt18_mail'];
		$down();
		$during = bsc_wompi_process_webhook( 'POST', $body );
		$up();
		wp_cache_flush();
		$mid = wc_get_order( $made['id'] );
		$seen = array( 'respuesta' => $during, 'motivo' => $GLOBALS['vt18_reason'], 'estado' => $mid->get_status(), 'fecha_pago' => (bool) $mid->get_date_paid(), 'tx' => '' !== (string) $mid->get_transaction_id(), 'notas' => vt18_notes( $made['id'] ), 'avisos' => vt18_jobs( $made['id'] ) - $jobs, 'correos' => $GLOBALS['vt18_mail'] - $mail, 'inventario' => vt18_stock( $product ) - $stock, 'asignadas' => vt18_allocated( $made['id'] ) );
		// Dos resultados aceptables: pide reintento sin cobro, o concilia completo. Nunca un cobro a medias con 200.
		$retry = 200 !== $during && ! $mid->is_paid() && ! $seen['tx'] && 0 === $seen['notas'];
		$whole = 200 === $during && $mid->is_paid() && 'processing' === $seen['estado'] && $tx->id === $mid->get_transaction_id() && 1 === $seen['notas'];
		vt18_check( $made['id'] > 0 && ( $retry || $whole ) && 0 === $seen['correos'] && 0 === $seen['inventario'] && 1 === $seen['asignadas'], "C · {$label}: durante el corte, o pide reintento sin cobro ni nota o concilia completo; sin correo ni movimiento de inventario " . wp_json_encode( $seen ) );
		if ( $retry ) {
			$queued = array() !== vt18_retries( $tx->id );
			// Un aviso que quedó en cola durante el corte no sale mientras el pedido no esté pagado.
			foreach ( as_get_scheduled_actions( array( 'hook' => 'bsc_order_email_job', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ), 'OBJECT' ) as $action ) {
				$args = array_values( $action->get_args() );
				if ( $made['id'] === (int) ( $args[0] ?? 0 ) ) {
					bsc_order_email_job( ...$args );
				}
			}
			vt18_check( $queued && $mail === $GLOBALS['vt18_mail'], "C · {$label}: queda programado el reintento de la consulta a Wompi y ningún aviso en cola sale sin pago" );
		}
		// Reinicio del trabajador: corre el reintento programado y después llega la reentrega de Wompi.
		$worker = 0;
		foreach ( vt18_retries( $tx->id ) as $args ) {
			do_action( 'bsc_wompi_retry_transaction', ...$args );
			++$worker;
		}
		wp_cache_flush();
		$by_worker = wc_get_order( $made['id'] )->is_paid();
		$after     = bsc_wompi_process_webhook( 'POST', $body );
		$paid      = wc_get_order( $made['id'] );
		vt18_check( 200 === $after && $paid->is_paid() && 'processing' === $paid->get_status() && $tx->id === $paid->get_transaction_id(), "C · {$label}: tras el corte el trabajador ({$worker} reintento) o la reentrega de Wompi concilia (" . ( $by_worker ? 'trabajador' : 'webhook' ) . " {$after} {$GLOBALS['vt18_reason']}, {$paid->get_status()})" );
		$notes = vt18_notes( $made['id'] );
		$jobs  = vt18_jobs( $made['id'] );
		$mail  = $GLOBALS['vt18_mail'];
		$again = bsc_wompi_process_webhook( 'POST', $body );
		vt18_check( 200 === $again && 1 === $notes && $notes === vt18_notes( $made['id'] ) && $jobs === vt18_jobs( $made['id'] ) && $mail === $GLOBALS['vt18_mail'] && $stock === vt18_stock( $product ) && 1 === vt18_allocated( $made['id'] ), "C · {$label}: un cobro, una nota y una asignación; la reentrega no duplica avisos" );
	}
} catch ( Throwable $error ) {
	vt18_check( false, 'error inesperado: ' . get_class( $error ) . ' ' . $error->getMessage() );
} finally {
	$GLOBALS['vt18_cut']         = null;
	$GLOBALS['vt18_fail_writes'] = null;
	if ( null !== $vt18_settings ) {
		Wompi_Portal_Pagos_Main::$settings = $vt18_settings;
		$inbox_key = bsc_wompi_inbox_key();
		if ( null === $vt18_inbox ) {
			delete_option( $inbox_key );
		} else {
			update_option( $inbox_key, $vt18_inbox, false );
		}
	}
	foreach ( $vt18_carts as $cart_id ) {
		foreach ( wc_get_orders( array( 'limit' => -1, 'return' => 'ids', 'status' => array_keys( wc_get_order_statuses() ), 'meta_key' => OrderLink::MARK_CART, 'meta_value' => $cart_id ) ) as $id ) {
			if ( ! in_array( (int) $id, $vt18_orders, true ) ) {
				$vt18_orders[] = (int) $id;
			}
		}
	}
	foreach ( array( 'bsc_order_email_job', 'bsc_wompi_retry_transaction' ) as $hook ) {
		foreach ( as_get_scheduled_actions( array( 'hook' => $hook, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ), 'OBJECT' ) as $action ) {
			$args = array_values( $action->get_args() );
			$mine = 'bsc_order_email_job' === $hook ? in_array( (int) ( $args[0] ?? 0 ), $vt18_orders, true ) : isset( $GLOBALS['vt18_tx'][ $args[0] ?? '' ] );
			if ( $mine ) {
				as_unschedule_all_actions( $hook, $action->get_args(), $action->get_group() );
			}
		}
	}
	foreach ( _get_cron_array() ?: array() as $timestamp => $hooks ) {
		foreach ( $hooks as $hook => $events ) {
			foreach ( $events as $event ) {
				$args = (array) $event['args'];
				if ( array_intersect( array_map( 'intval', array_filter( $args, 'is_scalar' ) ), $vt18_orders ) ) {
					wp_unschedule_event( $timestamp, $hook, $event['args'] );
				}
			}
		}
	}
	foreach ( $vt18_orders as $id ) {
		$order = wc_get_order( $id );
		// Un pedido que perdió sus marcas en una escritura rechazada se reconoce por el correo sintético de la clienta.
		if ( $order && ( in_array( (string) $order->get_meta( OrderLink::MARK_CART ), $vt18_carts, true ) || 1 === preg_match( '/^vt18-[0-9a-f-]{36}@example\.invalid$/D', (string) $order->get_billing_email() ) ) ) {
			wc_release_stock_for_order( $order );
			$order->delete( true );
		}
	}
	foreach ( $vt18_carts as $cart_id ) {
		$wpdb->delete( $vt18_table( 'orders' ), array( 'cart_id' => $cart_id ) );
		$wpdb->delete( $vt18_table( 'lines' ), array( 'cart_id' => $cart_id ) );
		$wpdb->delete( $vt18_table( 'carts' ), array( 'id' => $cart_id ) );
	}
	foreach ( $vt18_products as $id ) {
		if ( '1' === get_post_meta( $id, '_bsc_vt18_fixture', true ) ) {
			wc_get_product( $id )?->delete( true );
		}
	}
	if ( $vt18_user > 0 ) {
		$vt18_users[] = (int) $vt18_user;
	}
	foreach ( $vt18_users as $uid ) {
		if ( function_exists( 'bsc_bp_table' ) ) {
			$wpdb->delete( bsc_bp_table(), array( 'user_id' => $uid ) );
		}
		wp_delete_user( $uid );
	}
	$leftover = 0;
	foreach ( $vt18_carts as $cart_id ) {
		$leftover += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$vt18_table( 'carts' )}` WHERE id=%s", $cart_id ) );
		$leftover += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$vt18_table( 'orders' )}` WHERE cart_id=%s", $cart_id ) );
	}
	$leftover += $vt18_orders ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $wpdb->prefix . 'wc_orders` WHERE id IN (' . implode( ',', array_map( 'intval', $vt18_orders ) ) . ')' ) : 0;
	$leftover += $vt18_orders ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $wpdb->prefix . 'wc_reserved_stock` WHERE order_id IN (' . implode( ',', array_map( 'intval', $vt18_orders ) ) . ')' ) : 0;
	foreach ( $vt18_products as $id ) {
		$leftover += get_post( $id ) ? 1 : 0;
	}
	foreach ( $vt18_users as $uid ) {
		$leftover += get_userdata( $uid ) ? 1 : 0;
	}
	vt18_check( 0 === $leftover, 'limpieza: sin pedidos, vínculos, carritos, reservas, productos ni clientas sintéticas' );
}

echo wp_json_encode( array( 'checks' => $vt18_checks, 'failures' => count( $vt18_failures ), 'storage' => 'MySQL/HPOS local', 'api' => 'Wompi interceptado', 'mail_blocked' => $GLOBALS['vt18_mail'] ) ) . PHP_EOL;
exit( $vt18_failures ? 1 : 0 );
