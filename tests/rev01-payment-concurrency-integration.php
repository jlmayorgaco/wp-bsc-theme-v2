<?php
/**
 * REV01: revisión independiente de cobros y concurrencia.
 *
 * WooCommerce/HPOS, inventario dual, Bubble Points y conciliación Wompi reales sobre el MySQL local. Cada carrera usa
 * procesos PHP independientes (otra conexión, otra sesión de MySQL) coordinados con archivos, sin esperas por reloj
 * salvo un límite de seguridad. La API privada de Wompi se intercepta y los eventos se firman con un secreto efímero:
 * no hay red, correo ni WhatsApp. Todos los datos son sintéticos y se borran al final, también si algo falla.
 *
 * Escenarios:
 * 1. El mismo evento APPROVED llega dos veces a la vez: un cobro, una asignación, una nota y un abono de puntos.
 * 2. Dos intentos del mismo pedido (APPROVED y DECLINED) se concilian a la vez: el pedido queda pagado sin regresión.
 * 3. Caída del proceso después de persistir el pago y antes del acuse (dos puntos de corte): el reintento no duplica.
 * 4. Un rechazo libera la última unidad, otra compra la toma y llega una aprobación tardía: revisión, sin sobreventa.
 * 5. Pedido del chat (transacción externa, como WhatsAppOrder::place) contra otra compra de la última unidad:
 *    a. variante con instantánea previa (sobreventa por lectura obsoleta), b. producto simple (control),
 *    c. reposición concurrente de una variante (unidad fantasma).
 *
 * Uso local: bash rt2.sh <worktree> tests/rev01-payment-concurrency-integration.php (BSC_LOCAL_INTEGRATION=1, bsc.local).
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) { exit( 1 ); }
$rev01_worker = 'worker' === ( $argv[1] ?? '' );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'qa_offline' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$rev01_theme = (string) getenv( 'BSC_REV01_THEME' );
if ( $rev01_worker && preg_match( '/^[A-Za-z0-9_-]+$/D', $rev01_theme ) ) {
	// El proceso hijo carga el mismo tema que el padre (también un worktree), solo en este proceso.
	foreach ( array( 'pre_option_stylesheet', 'pre_option_template' ) as $rev01_hook ) {
		$GLOBALS['wp_filter'][ $rev01_hook ][10][] = array( 'function' => static fn() => $rev01_theme, 'accepted_args' => 1 );
	}
}
require_once dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) { exit( 1 ); }
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX );
add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );

$GLOBALS['rev01_tx'] = array();
function rev01_wompi( string $secret ): void {
	Wompi_Portal_Pagos_Main::$settings['testmode'] = 'yes';
	Wompi_Portal_Pagos_Main::$settings['test_event_secret_key'] = $secret;
	if ( 'bsc_wompi_inbox_v1_test' !== bsc_wompi_inbox_key() ) { throw new RuntimeException( 'Sandbox required.' ); }
	add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
		if ( ! preg_match( '{^https://sandbox\.wompi\.co/v1/transactions/(rev01-[a-zA-Z0-9_-]+)$}D', $url, $match ) || 'GET' !== $args['method'] ) {
			return new WP_Error( 'rev01_network_blocked' );
		}
		$tx = $GLOBALS['rev01_tx'][ $match[1] ] ?? null;
		return array( 'headers' => array(), 'body' => wp_json_encode( array( 'data' => $tx ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
	}, PHP_INT_MAX, 3 );
}
function rev01_event( object $tx, string $secret ): string {
	$event = (object) array( 'event' => 'transaction.updated', 'environment' => 'test', 'timestamp' => time(), 'data' => (object) array( 'transaction' => $tx ), 'signature' => (object) array( 'properties' => array( 'transaction.id', 'transaction.status', 'transaction.amount_in_cents' ) ) );
	$event->signature->checksum = hash( 'sha256', $tx->id . $tx->status . $tx->amount_in_cents . $event->timestamp . $secret );
	return wp_json_encode( $event );
}
function rev01_touch( string $dir, string $name ): void { file_put_contents( $dir . '/' . $name, '1' ); }
function rev01_wait( string $dir, string $name, float $seconds ): bool {
	$until = microtime( true ) + $seconds;
	while ( ! file_exists( $dir . '/' . $name ) ) {
		if ( microtime( true ) > $until ) { return false; }
		usleep( 5000 );
	}
	return true;
}
function rev01_result( $value ): array {
	return is_wp_error( $value ) ? array( 'ok' => false, 'code' => $value->get_error_code() ) : array( 'ok' => true === $value, 'code' => is_scalar( $value ) ? (string) $value : gettype( $value ) );
}

// ------------------------------------------------------------------ proceso hijo
if ( $rev01_worker ) {
	$spec = json_decode( (string) file_get_contents( (string) ( $argv[2] ?? '' ) ), true, 32, JSON_THROW_ON_ERROR );
	$dir  = $spec['dir'];
	global $wpdb;
	if ( 'webhook' === $spec['kind'] ) {
		rev01_wompi( $spec['secret'] );
		foreach ( $spec['txs'] as $id => $tx ) { $GLOBALS['rev01_tx'][ $id ] = (object) $tx; }
		if ( 'after_payment' === ( $spec['crash'] ?? '' ) ) {
			// El pago, el inventario y los puntos ya están en MySQL; falta la marca del evento y el acuse.
			add_action( 'woocommerce_payment_complete', static function () { exit( 3 ); }, PHP_INT_MAX );
		} elseif ( 'before_ack' === ( $spec['crash'] ?? '' ) ) {
			// La conciliación ya guardó la marca; el proceso muere antes de responder a Wompi.
			add_action( 'bsc_wompi_payment_verified', static function () { exit( 4 ); }, PHP_INT_MAX );
		}
		rev01_touch( $dir, $spec['name'] . '.ready' );
		if ( ! rev01_wait( $dir, 'go', 15 ) ) { exit( 5 ); }
		echo wp_json_encode( array( 'code' => bsc_wompi_process_webhook( 'POST', $spec['body'] ) ) ) . PHP_EOL;
		exit( 0 );
	}
	if ( 'chat-first' === $spec['kind'] ) {
		// Mismo contrato que WhatsAppOrder::place: la asignación corre dentro de la transacción del chat.
		if ( ! empty( $spec['await_before'] ) && ! rev01_wait( $dir, $spec['await_before'], 15 ) ) { exit( 5 ); }
		$wpdb->query( 'START TRANSACTION' );
		$result = BSC_DB_Lock::within_existing_transaction( static fn() => BSC_Order_Stock::allocate( (int) $spec['order'], false ) );
		rev01_touch( $dir, 'first.allocated' );
		if ( ! empty( $spec['await_after'] ) ) {
			// Límite de seguridad: con la corrección el otro proceso espera nuestro COMMIT y nunca llega a escribir antes.
			rev01_wait( $dir, $spec['await_after'], 3 );
		}
		$wpdb->query( true === $result ? 'COMMIT' : 'ROLLBACK' );
		rev01_touch( $dir, 'first.committed' );
		echo wp_json_encode( rev01_result( $result ) ) . PHP_EOL;
		exit( 0 );
	}
	if ( 'chat-second' === $spec['kind'] ) {
		// Otra conversación ya leyó dentro de su transacción (instantánea REPEATABLE READ) antes del COMMIT ajeno.
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d", (int) $spec['product'] ) );
		rev01_touch( $dir, 'second.snapshot' );
		if ( ! rev01_wait( $dir, 'first.committed', 15 ) ) { $wpdb->query( 'ROLLBACK' ); exit( 5 ); }
		$result = BSC_DB_Lock::within_existing_transaction( static fn() => BSC_Order_Stock::allocate( (int) $spec['order'], false ) );
		$wpdb->query( true === $result ? 'COMMIT' : 'ROLLBACK' );
		echo wp_json_encode( rev01_result( $result ) ) . PHP_EOL;
		exit( 0 );
	}
	if ( 'release-second' === $spec['kind'] ) {
		if ( ! rev01_wait( $dir, 'first.allocated', 15 ) ) { exit( 5 ); }
		add_filter( 'query', static function ( $sql ) use ( $dir ) {
			if ( preg_match( '/^\s*UPDATE\s+`?' . preg_quote( $GLOBALS['wpdb']->postmeta, '/' ) . '`?\s+SET/i', $sql ) && str_contains( $sql, '_bsc_variant_matrix' ) ) {
				rev01_touch( $dir, 'second.write' );
			}
			return $sql;
		} );
		$result = BSC_Order_Stock::release( (int) $spec['order'], 'cancelled', true );
		echo wp_json_encode( rev01_result( $result ) ) . PHP_EOL;
		exit( 0 );
	}
	exit( 6 );
}

// ------------------------------------------------------------------ proceso principal
$rev01_checks   = 0;
$rev01_failures = array();
$rev01_orders   = array();
$rev01_products = array();
$rev01_settings = Wompi_Portal_Pagos_Main::$settings;
$rev01_secret   = 'rev01-local-' . wp_generate_password( 24, false );
$rev01_inbox    = null;
$rev01_tmp      = rtrim( (string) ( getenv( 'BSC_TEST_TMP' ) ?: sys_get_temp_dir() ), '/\\' ) . '/rev01-' . wp_generate_password( 10, false, false );
$rev01_user     = 0;

function rev01_check( bool $passed, string $message ): void {
	++$GLOBALS['rev01_checks'];
	echo ( $passed ? 'PASS ' : 'FAIL ' ) . $message . PHP_EOL;
	if ( ! $passed ) { $GLOBALS['rev01_failures'][] = $message; }
}
function rev01_product( int $bodega, bool $variant = false ): array {
	$product = new WC_Product_Simple();
	$product->set_name( 'REV01 fixture ' . wp_generate_password( 6, false ) );
	$product->set_status( 'private' );
	$product->set_regular_price( 10000 );
	$product->update_meta_data( '_bsc_rev01_fixture', '1' );
	$product->save();
	$id = $product->get_id();
	$GLOBALS['rev01_products'][] = $id;
	$key = '';
	if ( $variant ) {
		$errors = array();
		$matrix = bsc_sanitize_product_variant_matrix( array( array( 'color_name' => 'Rojo', 'regular_price' => '10000', 'stock_bodega' => $bodega, 'stock_tienda' => 0, 'enabled' => 1 ) ), $errors );
		if ( true !== BSC_Stock::save_variant_matrix( $id, $matrix ) ) { throw new RuntimeException( 'Variant fixture failed.' ); }
		$key = (string) $matrix[0]['key'];
	} else {
		update_post_meta( $id, '_stock_bodega', $bodega );
		update_post_meta( $id, '_stock_tienda', 0 );
		BSC_Stock::sync_stock_status( $id );
	}
	return array( $id, $key );
}
function rev01_stock( int $product, string $key = '' ): int {
	wp_cache_delete( $product, 'post_meta' );
	if ( '' === $key ) { return BSC_Stock::get_total_stock( $product ); }
	$stock = BSC_Stock::get_variant_stock( $product, $key );
	return $stock['bodega'] + $stock['tienda'];
}
function rev01_order( int $product, string $key = '', bool $reserve = true, int $qty = 1 ): WC_Order {
	$order = wc_create_order( array( 'customer_id' => $GLOBALS['rev01_user'] ) );
	if ( is_wp_error( $order ) ) { throw new RuntimeException( 'Order fixture failed.' ); }
	$GLOBALS['rev01_orders'][] = $order->get_id();
	$order->set_payment_method( 'wompi' );
	$order->set_currency( 'COP' );
	$order->set_created_via( 'checkout' );
	$order->set_billing_email( 'rev01-local@example.invalid' );
	$order->update_meta_data( '_bsc_rev01_fixture', '1' );
	$item_id = $order->add_product( wc_get_product( $product ), $qty );
	if ( '' !== $key ) { wc_add_order_item_meta( $item_id, '_bsc_product_variant_key', $key, true ); }
	$order->calculate_totals();
	$order->save();
	if ( $reserve && true !== BSC_Order_Stock::allocate( $order->get_id(), false ) ) { throw new RuntimeException( 'Reservation fixture failed.' ); }
	return wc_get_order( $order->get_id() );
}
function rev01_tx( WC_Order $order, string $status, string $suffix = '' ): object {
	$id = 'rev01-' . $order->get_id() . $suffix;
	$tx = (object) array( 'id' => $id, 'reference' => (string) $order->get_id(), 'status' => $status, 'amount_in_cents' => (int) round( 100 * (float) $order->get_total() ), 'currency' => 'COP', 'payment_method_type' => 'NEQUI' );
	$GLOBALS['rev01_tx'][ $id ] = $tx;
	return $tx;
}
function rev01_notes( int $id, string $needle ): int {
	return count( array_filter( wc_get_order_notes( array( 'order_id' => $id, 'limit' => 200 ) ), static fn( $note ) => str_contains( $note->content, $needle ) ) );
}
function rev01_awards( int $order ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . bsc_bp_table() . " WHERE order_id = %d AND reason = 'order_complete'", $order ) );
}
function rev01_allocated( WC_Order $order ): int {
	$count = 0;
	foreach ( wc_get_order( $order->get_id() )->get_items() as $item ) {
		$item->read_meta_data( true );
		$count += $item->get_meta( '_bsc_stock_allocated_at', true ) && ! $item->get_meta( '_bsc_stock_released', true ) ? 1 : 0;
	}
	return $count;
}
/** Lanza procesos hijos con la misma configuración de PHP y el mismo tema que este proceso. */
function rev01_spawn( array $spec ): array {
	static $n = 0;
	$spec['dir'] = $GLOBALS['rev01_tmp'];
	$file = $GLOBALS['rev01_tmp'] . '/spec-' . ( ++$n ) . '.json';
	file_put_contents( $file, wp_json_encode( $spec ) );
	$env = array_merge( getenv(), array( 'BSC_LOCAL_INTEGRATION' => '1', 'BSC_REV01_THEME' => get_stylesheet() ) );
	$cmd = array( PHP_BINARY );
	if ( php_ini_loaded_file() ) { array_push( $cmd, '-c', php_ini_loaded_file() ); }
	array_push( $cmd, __FILE__, 'worker', $file );
	$proc = proc_open( $cmd, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'file', $file . '.err', 'w' ) ), $pipes, null, $env );
	if ( ! is_resource( $proc ) ) { throw new RuntimeException( 'Could not start worker.' ); }
	fclose( $pipes[0] );
	return array( $proc, $pipes[1] );
}
function rev01_join( array $worker ): array {
	[ $proc, $out ] = $worker;
	$text = (string) stream_get_contents( $out );
	fclose( $out );
	$exit = proc_close( $proc );
	wp_cache_flush(); // Lo que escribió el hijo no está en la caché de este proceso.
	$json = null;
	foreach ( array_reverse( preg_split( '/\R/', trim( $text ) ) ) as $line ) {
		if ( str_starts_with( $line, '{' ) ) { $json = json_decode( $line, true ); break; }
	}
	return array( 'exit' => $exit, 'data' => $json );
}
function rev01_reset_barrier(): void {
	foreach ( glob( $GLOBALS['rev01_tmp'] . '/*' ) ?: array() as $file ) {
		if ( ! str_contains( basename( $file ), 'spec-' ) ) { unlink( $file ); }
	}
}
function rev01_webhooks( array $bodies, array $crash = array() ): array {
	rev01_reset_barrier();
	$workers = array();
	foreach ( $bodies as $i => $body ) {
		$workers[] = rev01_spawn( array( 'kind' => 'webhook', 'name' => 'w' . $i, 'secret' => $GLOBALS['rev01_secret'], 'txs' => $GLOBALS['rev01_tx'], 'body' => $body, 'crash' => $crash[ $i ] ?? '' ) );
	}
	foreach ( array_keys( $bodies ) as $i ) {
		if ( ! rev01_wait( $GLOBALS['rev01_tmp'], 'w' . $i . '.ready', 60 ) ) { throw new RuntimeException( 'Worker did not start.' ); }
	}
	rev01_touch( $GLOBALS['rev01_tmp'], 'go' );
	return array_map( 'rev01_join', $workers );
}
function rev01_stock_race( array $first, array $second ): array {
	rev01_reset_barrier();
	$a = rev01_spawn( $first + array( 'kind' => 'chat-first' ) );
	$b = rev01_spawn( $second );
	return array( rev01_join( $a ), rev01_join( $b ) );
}

try {
	if ( ! wp_mkdir_p( $rev01_tmp ) ) { throw new RuntimeException( 'Temp directory unavailable.' ); }
	rev01_wompi( $rev01_secret );
	$rev01_inbox = get_option( bsc_wompi_inbox_key(), null );
	$rev01_user = wp_insert_user( array( 'user_login' => 'rev01-' . wp_generate_password( 10, false, false ), 'user_pass' => wp_generate_password( 32 ), 'user_email' => 'rev01-' . time() . '@example.invalid', 'role' => 'customer' ) );
	if ( is_wp_error( $rev01_user ) ) { throw new RuntimeException( 'User fixture failed.' ); }
	global $wpdb;
	echo 'INFO HPOS ' . ( Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'activo' : 'inactivo' ) . ' · aislamiento ' . $wpdb->get_var( 'SELECT @@transaction_isolation' ) . ' · WooCommerce ' . WC_VERSION . PHP_EOL;
	[ $simple ] = rev01_product( 40 );

	// 1. Duplicado simultáneo del mismo evento aprobado.
	$order = rev01_order( $simple );
	$tx    = rev01_tx( $order, 'APPROVED' );
	$stock = rev01_stock( $simple );
	$body  = rev01_event( $tx, $rev01_secret );
	$runs  = rev01_webhooks( array( $body, $body ) );
	$codes = array_map( static fn( $r ) => $r['data']['code'] ?? $r['exit'], $runs );
	rev01_check( array( 200, 200 ) === $codes, '1 · dos entregas simultáneas del mismo evento responden 200 (' . implode( ',', $codes ) . ')' );
	$paid = wc_get_order( $order->get_id() );
	rev01_check( $paid->is_paid() && $tx->id === $paid->get_transaction_id() && $tx->id === $paid->get_meta( '_bsc_wompi_approved_id' ), '1 · pedido pagado con la transacción aprobada' );
	rev01_check( $stock === rev01_stock( $simple ) && 1 === rev01_allocated( $paid ), '1 · inventario asignado una sola vez' );
	rev01_check( 1 === rev01_notes( $order->get_id(), 'Pago Wompi verificado' ) && 1 === rev01_awards( $order->get_id() ), '1 · una nota de verificación y un abono de puntos' );

	// 2. Aprobación y rechazo de dos intentos del mismo pedido, a la vez.
	$order    = rev01_order( $simple );
	$approved = rev01_tx( $order, 'APPROVED', '-a' );
	$declined = rev01_tx( $order, 'DECLINED', '-b' );
	$stock    = rev01_stock( $simple );
	$runs     = rev01_webhooks( array( rev01_event( $approved, $rev01_secret ), rev01_event( $declined, $rev01_secret ) ) );
	$codes    = array_map( static fn( $r ) => $r['data']['code'] ?? $r['exit'], $runs );
	$paid     = wc_get_order( $order->get_id() );
	rev01_check( array( 200, 200 ) === $codes && $paid->is_paid() && in_array( $paid->get_status(), array( 'processing', 'on-hold' ), true ) && $approved->id === $paid->get_transaction_id(), '2 · el pedido queda pagado con el intento aprobado (' . implode( ',', $codes ) . ', ' . $paid->get_status() . ')' );
	rev01_check( 'processing' === $paid->get_status() && $stock === rev01_stock( $simple ) && 1 === rev01_allocated( $paid ) && 1 === rev01_awards( $order->get_id() ), '2 · una asignación y un abono, sin importar el orden de llegada' );
	rev01_check( 200 === bsc_wompi_process_webhook( 'POST', rev01_event( $declined, $rev01_secret ) ) && 'processing' === wc_get_order( $order->get_id() )->get_status() && $stock === rev01_stock( $simple ), '2 · un rechazo tardío no revierte el pago ni libera inventario' );

	// 3. Caída tras persistir y antes del acuse, en dos puntos de corte.
	foreach ( array( 'after_payment' => 3, 'before_ack' => 4 ) as $cut => $exit_code ) {
		$order = rev01_order( $simple );
		$tx    = rev01_tx( $order, 'APPROVED', '-' . $cut );
		$stock = rev01_stock( $simple );
		$body  = rev01_event( $tx, $rev01_secret );
		$crash = rev01_webhooks( array( $body ), array( $cut ) )[0];
		$after = wc_get_order( $order->get_id() );
		rev01_check( $exit_code === $crash['exit'] && null === $crash['data'] && $after->is_paid(), '3 · ' . $cut . ': el proceso muere sin acuse con el pago ya guardado' );
		$retry = rev01_webhooks( array( $body ) )[0];
		$again = bsc_wompi_process_webhook( 'POST', $body );
		$final = wc_get_order( $order->get_id() );
		rev01_check( 200 === ( $retry['data']['code'] ?? 0 ) && 200 === $again && $tx->id === $final->get_meta( '_bsc_wompi_approved_id' ) && in_array( hash( 'sha256', $tx->id . ':APPROVED' ), (array) $final->get_meta( '_bsc_wompi_events' ), true ), '3 · ' . $cut . ': el reintento de Wompi concilia y deja la marca del evento' );
		rev01_check( $stock === rev01_stock( $simple ) && 1 === rev01_allocated( $final ) && 1 === rev01_awards( $order->get_id() ) && 1 === rev01_notes( $order->get_id(), 'Pago Wompi verificado' ) && $after->get_date_paid()->getTimestamp() === $final->get_date_paid()->getTimestamp() && 'processing' === $final->get_status(), '3 · ' . $cut . ': una venta (misma fecha de pago), una asignación, un abono y una nota (' . wp_json_encode( array( $stock - rev01_stock( $simple ), rev01_allocated( $final ), rev01_awards( $order->get_id() ), rev01_notes( $order->get_id(), 'Pago Wompi verificado' ), $final->get_status() ) ) . ')' );
	}

	// 4. Rechazo, otra compra de la última unidad y aprobación tardía de otro intento.
	[ $last ] = rev01_product( 1 );
	$first = rev01_order( $last );
	rev01_check( 200 === bsc_wompi_process_webhook( 'POST', rev01_event( rev01_tx( $first, 'DECLINED', '-d' ), $rev01_secret ) ) && 'failed' === wc_get_order( $first->get_id() )->get_status() && 1 === rev01_stock( $last ), '4 · el rechazo libera la última unidad' );
	$other = rev01_order( $last );
	rev01_check( 0 === rev01_stock( $last ) && 1 === rev01_allocated( $other ), '4 · otra compra toma la unidad' );
	$late = rev01_tx( $first, 'APPROVED', '-late' );
	rev01_check( 200 === bsc_wompi_process_webhook( 'POST', rev01_event( $late, $rev01_secret ) ), '4 · la aprobación tardía se concilia (el cobro existe)' );
	$first = wc_get_order( $first->get_id() );
	rev01_check( $first->get_date_paid() && 'on-hold' === $first->get_status() && '' !== (string) $first->get_meta( '_bsc_stock_review_required' ) && $late->id === $first->get_transaction_id(), '4 · el pedido tardío queda en espera con revisión de inventario (' . $first->get_status() . ')' );
	rev01_check( 0 === rev01_stock( $last ) && 0 === rev01_allocated( $first ) && 1 === rev01_allocated( $other ), '4 · sin sobreventa: la unidad sigue con la otra compra' );

	// 5a. Pedido del chat (2 u.) contra otra conversación (1 u.) con instantánea previa; la variante tiene 2 u.
	// Cantidades distintas: con la misma cantidad la escritura obsoleta coincide con la vigente y MySQL la rechaza por azar.
	[ $variant, $key ] = rev01_product( 2, true );
	$chat  = rev01_order( $variant, $key, false, 2 );
	$rival = rev01_order( $variant, $key, false, 1 );
	[ $a, $b ] = rev01_stock_race(
		array( 'order' => $chat->get_id(), 'await_before' => 'second.snapshot' ),
		array( 'kind' => 'chat-second', 'order' => $rival->get_id(), 'product' => $variant )
	);
	$left = rev01_stock( $variant, $key );
	rev01_check( true === ( $a['data']['ok'] ?? null ) && false === ( $b['data']['ok'] ?? null ) && 1 === rev01_allocated( $chat ) && 0 === rev01_allocated( $rival ) && 0 === $left, '5a · variante: dos transacciones del chat no venden 3 de 2 unidades (segunda ' . wp_json_encode( $b['data'] ) . ', saldo ' . $left . ', esperado 0)' );

	// 5b. Control con producto simple: el decremento condicional ya protege la última unidad.
	[ $plain ] = rev01_product( 1 );
	$chat  = rev01_order( $plain, '', false );
	$rival = rev01_order( $plain, '', false );
	[ $a, $b ] = rev01_stock_race(
		array( 'order' => $chat->get_id(), 'await_before' => 'second.snapshot' ),
		array( 'kind' => 'chat-second', 'order' => $rival->get_id(), 'product' => $plain )
	);
	$sold = rev01_allocated( $chat ) + rev01_allocated( $rival );
	rev01_check( true === ( $a['data']['ok'] ?? null ) && false === ( $b['data']['ok'] ?? null ) && 1 === $sold && 0 === rev01_stock( $plain ), '5b · simple: una sola asignación de la última unidad (asignadas ' . $sold . ')' );

	// 5c. Reposición de otra orden mientras el chat asigna, sin haber confirmado aún.
	[ $variant, $key ] = rev01_product( 2, true );
	$returned = rev01_order( $variant, $key );
	$chat     = rev01_order( $variant, $key, false );
	[ $a, $b ] = rev01_stock_race(
		array( 'order' => $chat->get_id(), 'await_after' => 'second.write' ),
		array( 'kind' => 'release-second', 'order' => $returned->get_id() )
	);
	rev01_check( true === ( $a['data']['ok'] ?? null ) && true === ( $b['data']['ok'] ?? null ) && 1 === rev01_stock( $variant, $key ) && 1 === rev01_allocated( $chat ), '5c · variante: asignar y reponer a la vez conserva el saldo exacto (saldo ' . rev01_stock( $variant, $key ) . ', esperado 1)' );
} catch ( Throwable $error ) {
	rev01_check( false, 'Excepción: ' . get_class( $error ) . ' ' . $error->getMessage() );
} finally {
	Wompi_Portal_Pagos_Main::$settings = $rev01_settings;
	$inbox_key = bsc_wompi_inbox_key();
	if ( null === $rev01_inbox ) {
		delete_option( $inbox_key );
	} else {
		update_option( $inbox_key, $rev01_inbox, false );
	}
	foreach ( array( 'bsc_order_email_job', 'bsc_wompi_retry_transaction' ) as $hook ) {
		foreach ( as_get_scheduled_actions( array( 'hook' => $hook, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ), 'OBJECT' ) as $action ) {
			$args = array_values( $action->get_args() );
			$mine = 'bsc_order_email_job' === $hook ? in_array( (int) ( $args[0] ?? 0 ), $rev01_orders, true ) : isset( $GLOBALS['rev01_tx'][ $args[0] ?? '' ] );
			if ( $mine ) { as_unschedule_all_actions( $hook, $action->get_args(), $action->get_group() ); }
		}
	}
	foreach ( $rev01_orders as $id ) {
		wp_clear_scheduled_hook( 'bsc_expire_stock_reservation', array( $id ) );
		wp_clear_scheduled_hook( 'bsc_nequi_recheck', array( $id, 'test' ) );
		foreach ( array( 600, 4 * HOUR_IN_SECONDS, DAY_IN_SECONDS ) as $delay ) {
			wp_clear_scheduled_hook( 'bsc_wompi_check_order', array( $id, 'test', $delay ) );
		}
		$order = wc_get_order( $id );
		if ( $order && '1' === $order->get_meta( '_bsc_rev01_fixture' ) ) { $order->delete( true ); }
	}
	global $wpdb;
	if ( $rev01_user > 0 ) {
		$wpdb->delete( bsc_bp_table(), array( 'user_id' => $rev01_user ) );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $rev01_user );
	}
	foreach ( $rev01_products as $id ) {
		if ( '1' === get_post_meta( $id, '_bsc_rev01_fixture', true ) ) { wp_delete_post( $id, true ); }
	}
	foreach ( glob( $rev01_tmp . '/*' ) ?: array() as $file ) { unlink( $file ); }
	is_dir( $rev01_tmp ) && rmdir( $rev01_tmp );
}
echo wp_json_encode( array( 'checks' => $rev01_checks, 'failures' => $rev01_failures, 'storage' => 'MySQL/HPOS local', 'api' => 'Wompi interceptado', 'fixture_cleanup' => 'complete' ) ) . PHP_EOL;
exit( $rev01_failures ? 1 : 0 );
