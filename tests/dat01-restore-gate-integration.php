<?php
/**
 * DAT01: con bajas sin aplicar (copia restaurada) no se leen datos del chat, con el módulo real y WordPress conectado.
 *
 * Datos sintéticos. Las lecturas pasan por el servidor REST con sesión y nonce reales; las rutas GET se toman del propio
 * servidor, así una ruta nueva entra sola en la comprobación. Además: ficha de clienta, panel del pedido, PDF de rutina,
 * exportadores de WordPress, chat web, pago de un pedido, reaplicación a medias y registro dañado, perdido o sin carpeta.
 *
 * Uso: powershell -File tools/test-payment-lab.ps1 -Woo tests/dat01-restore-gate-integration.php -Hpos 1
 */
if ( 'cli' !== PHP_SAPI ) { exit( 1 ); }
putenv( 'BSC_CHAT_ENABLED=1' );
putenv( 'BSC_CHAT_SIMULATE=1' );
putenv( 'BSC_CHAT_WEB_ENABLED=1' );
putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 32 ) ) );
$gate_dir = rtrim( str_replace( '\\', '/', (string) ( getenv( 'BSC_TEST_TMP' ) ?: sys_get_temp_dir() ) ), '/' ) . '/dat01-gate-' . bin2hex( random_bytes( 6 ) );
mkdir( $gate_dir );
define( 'BSC_CHAT_ERASURE_REGISTER', $gate_dir . '/bajas.jsonl' );
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
require __DIR__ . '/support/isolated-wp.php';
require_once dirname( __DIR__ ) . '/plugins/bsc-chat/bootstrap.php';

use BSC\Chat\Admin\Capabilities;
use BSC\Chat\Admin\ConsultationPdf;
use BSC\Chat\Admin\CustomerTab;
use BSC\Chat\Admin\OrderLink;
use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Module;

$GLOBALS['gate_fail'] = 0;
$GLOBALS['gate_ok']   = 0;
function gate_chk( bool $ok, string $label ): void {
	++$GLOBALS[ $ok ? 'gate_ok' : 'gate_fail' ];
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
}

Module::boot();
$admin = (int) get_user_by( 'login', 'lab-admin' )->ID;
wp_set_current_user( $admin );
add_role( 'dat01_full', 'dat01_full', array( 'read' => true ) );
Module::install( array( 'dat01_full' => Capabilities::ALL ) );
$staff = (int) wp_insert_user( array( 'user_login' => 'dat01-equipo', 'user_email' => 'dat01-equipo@example.invalid', 'user_pass' => wp_generate_password( 24 ), 'role' => 'dat01_full' ) );
$email    = 'dat01-gate@example.invalid';
$customer = (int) wp_insert_user( array( 'user_login' => 'dat01-gate', 'user_email' => $email, 'user_pass' => wp_generate_password( 24 ), 'role' => 'customer' ) );

global $wpdb;
$p        = $wpdb->prefix . 'bsc_chat_';
$sentinel = 'Centinela privado gate ' . bin2hex( random_bytes( 6 ) );
$note     = 'Nota interna gate ' . bin2hex( random_bytes( 6 ) );
$phone    = '57300' . random_int( 1000000, 9999999 );

$run_jobs = static function () use ( $wpdb, $p ): void {
	foreach ( $wpdb->get_col( "SELECT id FROM `{$p}jobs` WHERE state='pending' AND kind IN ('meta_ingest_whatsapp','web_ingest','message.send') AND due_at<=UTC_TIMESTAMP(6) ORDER BY created_at" ) as $job ) {
		Module::run_job( (string) $job );
	}
};
$receive = static function ( string $from, string $ref, string $text ) use ( $run_jobs ): void {
	Module::receive( array( new ChannelEvent( new InboundEvent( 'whatsapp', 'bsc-simulacion-wa', $from, $ref, $ref, new DateTimeImmutable() ), 'message.text', $text, true ) ) );
	$run_jobs();
};
$receive( $phone, 'gate-in-1', $sentinel );
$thread = (string) $wpdb->get_var( "SELECT id FROM `{$p}threads` LIMIT 1" );

$session = static function ( int $user ): string {
	if ( 0 === $user ) {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		wp_set_current_user( 0 );
		return '';
	}
	$until                       = time() + HOUR_IN_SECONDS;
	$token                       = WP_Session_Tokens::get_instance( $user )->create( $until );
	$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user, $until, 'logged_in', $token );
	wp_set_current_user( $user );
	return wp_create_nonce( 'wp_rest' );
};
/** @return array{status:int,json:string,data:mixed,code:string} */
$call = static function ( string $nonce, string $method, string $route, ?array $body = null, array $query = array() ): array {
	$request = new WP_REST_Request( $method, '/bsc-chat/v1' . $route );
	$request->set_query_params( $query );
	if ( '' !== $nonce ) {
		$request->set_header( 'X-WP-Nonce', $nonce );
	}
	if ( null !== $body ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Idempotency-Key', wp_generate_uuid4() );
		$request->set_body( wp_json_encode( $body ) );
	}
	$response = rest_do_request( $request );
	$data     = rest_get_server()->response_to_data( $response, false );
	return array(
		'status' => $response->get_status(),
		'json'   => (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE ),
		'data'   => $data,
		'code'   => (string) ( is_array( $data ) ? ( $data['code'] ?? '' ) : '' ),
	);
};

// ------------------------------------------------------------------ Datos que una restauración traería de vuelta
$nonce   = $session( $staff );
$version = static fn( string $id ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT version FROM `{$p}threads` WHERE id=%s", $id ) );
$call( $nonce, 'POST', "/threads/{$thread}/take", array( 'version' => $version( $thread ) ) );
$call( $nonce, 'POST', "/threads/{$thread}/notes", array( 'version' => $version( $thread ), 'text' => $note ) );

// Chat web: una sesión, un mensaje de la visitante y una respuesta de la asesora que queda en su bandeja.
$visitor = $call( '', 'POST', '/web/sessions', array( 'page' => '/' ) );
$web     = (string) ( $visitor['data']['session'] ?? '' );
$call( '', 'POST', '/web/messages', array( 'session' => $web, 'key' => wp_generate_uuid4(), 'text' => 'Hola desde la web' ) );
$run_jobs();
$web_thread = (string) $wpdb->get_var( "SELECT t.id FROM `{$p}threads` t INNER JOIN `{$p}identities` i ON i.id=t.identity_id WHERE i.channel='web'" );
$web_reply  = 'Respuesta web gate ' . bin2hex( random_bytes( 6 ) );
$nonce      = $session( $staff );
$call( $nonce, 'POST', "/threads/{$web_thread}/take", array( 'version' => $version( $web_thread ) ) );
$call( $nonce, 'POST', "/threads/{$web_thread}/messages", array( 'version' => $version( $web_thread ), 'text' => $web_reply ) );
$run_jobs();
$poll = static function () use ( $call, $session, &$web ): array {
	$session( 0 );
	$out = $call( '', 'POST', '/web/poll', array( 'session' => $web, 'after' => 0 ) );
	if ( is_array( $out['data'] ) && ! empty( $out['data']['session'] ) ) {
		$web = (string) $out['data']['session'];
	}
	return $out;
};

$wpdb->query( $wpdb->prepare( "UPDATE `{$p}identities` SET customer_id=%d,verified_at=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE", $customer ) );
$order = wc_create_order( array( 'customer_id' => $customer ) );
$order->set_billing_email( $email );
$order->save();
$wpdb->insert( $p . 'orders', array( 'id' => wp_generate_uuid4(), 'thread_id' => $thread, 'cart_id' => wp_generate_uuid4(), 'cart_version' => 1, 'order_id' => $order->get_id(), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );
$pdf = ConsultationPdf::save( "%PDF-1.4\nrutina sintetica\n%%EOF", $thread );

// ------------------------------------------------------------------ Lectores
$session( $staff );
$server = rest_get_server();
$values = array( 'thread_id' => $thread, 'kind' => 'service', 'intent' => 'greeting', 'stage' => 'greeting', 'run_id' => wp_generate_uuid4(), 'campaign_id' => '1', 'entry_id' => '1' );
$gets   = array();
foreach ( $server->get_routes( 'bsc-chat/v1' ) as $pattern => $handlers ) {
	$methods = array();
	foreach ( $handlers as $handler ) {
		$methods += (array) ( $handler['methods'] ?? array() );
	}
	if ( '/bsc-chat/v1' === $pattern || empty( $methods['GET'] ) || str_contains( $pattern, '/webhooks' ) ) {
		continue;
	}
	$gets[] = preg_replace_callback( '/\(\?P<([a-z_]+)>[^)]*\)/', static fn( array $m ): string => $values[ $m[1] ] ?? '1', substr( $pattern, strlen( '/bsc-chat/v1' ) ) );
}
// Consulta válida para las rutas que la exigen: sin ella fallarían por la petición y no probarían nada.
$range   = array( 'from' => gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ), 'until' => gmdate( 'Y-m-d' ) );
$queries = array(
	"/threads/{$thread}/search-order" => array( 'query' => (string) $order->get_order_number() ),
	'/reports/service'                => $range,
	'/reports/service/export'         => $range,
);
$read_all = static function () use ( $gets, $queries, $call, $session, $staff ): array {
	$nonce = $session( $staff );
	$out   = array();
	foreach ( $gets as $route ) {
		$out[ $route ] = $call( $nonce, 'GET', $route, null, $queries[ $route ] ?? array() );
	}
	return $out;
};
$capture = static function ( callable $print ): string {
	ob_start();
	$print();
	return (string) ob_get_clean();
};
$tab        = static function () use ( $capture, $customer, $session, $staff ): string {
	$session( $staff );
	return $capture( static fn() => CustomerTab::print_for( $customer ) );
};
$panel      = static function () use ( $capture, $order, $session, $staff ): string {
	$session( $staff );
	return $capture( static fn() => OrderLink::print_for( $order->get_id() ) );
};
/** La otra mitad del vínculo: de la conversación a sus pedidos. Su fábrica es privada. */
$linked_orders = static function () use ( $session, $staff, $thread ): array {
	$session( $staff );
	return ( new ReflectionMethod( OrderLink::class, 'wordpress' ) )->invoke( null )->orders_of_thread( $thread );
};
/** Mensaje de error de cada exportador del chat, o su salida. @return array<string,string> */
$exporters  = static function () use ( $admin, $email ): array {
	wp_set_current_user( $admin );
	$out = array();
	foreach ( apply_filters( 'wp_privacy_personal_data_exporters', array() ) as $key => $tool ) {
		if ( ! str_starts_with( (string) $key, 'bsc-chat' ) ) {
			continue;
		}
		try {
			$out[ $key ] = (string) wp_json_encode( call_user_func( $tool['callback'], $email, 1 ), JSON_UNESCAPED_UNICODE );
		} catch ( Throwable $error ) {
			$out[ $key ] = 'error:' . $error->getMessage();
		}
	}
	return $out;
};
$closed_panel = 'bajas de privacidad sin aplicar';

$before   = $read_all();
$history  = "/threads/{$thread}/messages";
$critical = array( '/threads', $history, "/threads/{$thread}/notes", "/threads/{$thread}/search-order", '/reports/service', '/reports/service/export', '/audit' );
$baseline = array_filter( $critical, static fn( string $route ): bool => 200 === ( $before[ $route ]['status'] ?? 0 ) );
gate_chk( count( $gets ) > 20 && count( $baseline ) === count( $critical ), 'Sin pendientes: ' . count( $gets ) . ' rutas GET y las lecturas principales responden 200 (faltan: ' . implode( ' ', array_diff( $critical, $baseline ) ) . ')' );
gate_chk( str_contains( $before[ $history ]['json'], $sentinel ) && str_contains( $before[ "/threads/{$thread}/notes" ]['json'], $note ), 'Fixture: el historial y las notas traen los centinelas' );
$out = $poll();
gate_chk( 200 === $out['status'] && str_contains( $out['json'], $web_reply ), 'Fixture: la pestaña web lee su respuesta (' . $out['status'] . ')' );
gate_chk( str_contains( $tab(), $thread ) && str_contains( $panel(), 'WhatsApp' ), 'Fixture: la ficha de clienta y el panel del pedido muestran la conversación' );
gate_chk( 200 === ConsultationPdf::deliver( $pdf )[0], 'Fixture: el PDF de rutina se entrega' );
gate_chk( 1 === count( $linked_orders() ), 'Fixture: la conversación lista su pedido' );
gate_chk( str_contains( implode( '', $exporters() ), $sentinel ), 'Fixture: la exportación de WordPress trae el mensaje' );

// ------------------------------------------------------------------ Baja, copia restaurada
$tables = $wpdb->get_col( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND (TABLE_NAME LIKE %s OR TABLE_NAME LIKE %s)', $wpdb->esc_like( $p ) . '%', $wpdb->esc_like( $wpdb->prefix . 'bsc_bi_' ) . '%' ) );
foreach ( $tables as $table ) {
	$wpdb->query( "CREATE TABLE `bk_{$table}` LIKE `{$table}`" );
	$wpdb->query( "INSERT INTO `bk_{$table}` SELECT * FROM `{$table}`" );
}
wp_set_current_user( $admin );
$erasers = array_filter( apply_filters( 'wp_privacy_personal_data_erasers', array() ), static fn( string $key ): bool => str_starts_with( $key, 'bsc-chat' ), ARRAY_FILTER_USE_KEY );
foreach ( $erasers as $eraser ) {
	$page = 1;
	do {
		$result = call_user_func( $eraser['callback'], $email, $page );
	} while ( empty( $result['done'] ) && ++$page <= 20 );
}
$restore = static function () use ( $wpdb, $tables ): void {
	foreach ( $tables as $table ) {
		$wpdb->query( "DELETE FROM `{$table}`" );
		$wpdb->query( "INSERT INTO `{$table}` SELECT * FROM `bk_{$table}`" );
	}
	wp_cache_flush();
};
$restore();
gate_chk( 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$p}identities` WHERE customer_id=%d AND channel='whatsapp'", $customer ) ), 'La copia restaurada trae de nuevo el vínculo y el chat' );

/** Todas las puertas, cerradas. Se usa con la copia restaurada y con el registro en mal estado. */
$closed = static function ( string $case ) use ( $linked_orders, $read_all, $poll, $tab, $panel, $pdf, $exporters, $history, $critical, $sentinel, $note, $web_reply, $thread, $closed_panel ): void {
	$now   = $read_all();
	$open  = array( '/health', '/providers' );
	$leaks = array_keys( array_filter( $now, static fn( array $out, string $route ): bool => ! in_array( $route, $open, true ) && ( $out['status'] < 400 || str_contains( $out['json'], $sentinel ) || str_contains( $out['json'], $note ) ), ARRAY_FILTER_USE_BOTH ) );
	gate_chk( array() === $leaks, "{$case}: ninguna ruta GET fuera de salud y claves responde con datos (" . implode( ' ', $leaks ) . ')' );
	$wrong = array_filter( $critical, static fn( string $route ): bool => 503 !== $now[ $route ]['status'] || 'bsc_chat_restore_pending' !== $now[ $route ]['code'] );
	gate_chk( array() === $wrong, "{$case}: bandeja, historial, notas, búsqueda, informe, su exportación y auditoría dan 503 restore_pending (" . implode( ' ', array_map( static fn( string $r ): string => $r . '=' . $now[ $r ]['status'], $wrong ) ) . ')' );
	gate_chk( 200 === $now['/health']['status'] && 'bsc_chat_restore_pending' !== $now['/providers']['code'] && 503 !== $now['/providers']['status'], "{$case}: salud y claves no quedan cerradas por la restauración" );
	$out = $poll();
	gate_chk( 503 === $out['status'] && ! str_contains( $out['json'], $web_reply ), "{$case}: la pestaña web no lee respuestas ({$out['status']})" );
	$html = $tab();
	gate_chk( str_contains( $html, $closed_panel ) && ! str_contains( $html, $thread ), "{$case}: la ficha de clienta avisa y no muestra la conversación" );
	$html = $panel();
	gate_chk( str_contains( $html, $closed_panel ) && ! str_contains( $html, 'WhatsApp' ), "{$case}: el panel del pedido avisa y no muestra el hilo" );
	gate_chk( array( 503, null ) === ConsultationPdf::deliver( $pdf ), "{$case}: el PDF guardado no se entrega" );
	gate_chk( array() === $linked_orders(), "{$case}: la conversación no lista sus pedidos" );
	$out = $exporters();
	gate_chk( count( $out ) >= 4 && array() === array_filter( $out, static fn( string $r ): bool => ! str_starts_with( $r, 'error:' ) || str_contains( $r, $sentinel ) ), "{$case}: los " . count( $out ) . ' exportadores del chat fallan sin datos' );
};
$closed( 'Copia restaurada' );

// La misma copia, sin marcas, con el archivo vacío o cortado: lo que queda completo no es el registro entero.
$intact = (string) file_get_contents( BSC_CHAT_ERASURE_REGISTER );
$lines  = explode( "\n", rtrim( $intact, "\n" ) );
$cut    = substr( $intact, 0, -(int) ( strlen( end( $lines ) ) / 2 ) );
$broken = array(
	'Media primera línea'              => substr( $lines[0], 0, (int) ( strlen( $lines[0] ) / 2 ) ),
	'Primera línea sin salto final'    => $lines[0],
	'300 bytes nulos sin salto'        => str_repeat( "\0", 300 ),
	'Archivo de 0 bytes'               => '',
	'Última línea cortada'             => $cut,
);
foreach ( $broken as $case => $content ) {
	file_put_contents( BSC_CHAT_ERASURE_REGISTER, $content );
	$closed( $case );
}
gate_chk( count( $lines ) > 1 && substr_count( $cut, "\n" ) === count( $lines ) - 1, 'Fixture: al cortar la última de ' . count( $lines ) . ' bajas quedan completas las anteriores' );
/** Ejecuta la herramienta de operación. @return array{0:string,1:string} Salida y error. */
$tool = static function () use ( $admin, $capture ): array {
	wp_set_current_user( $admin );
	$error  = '';
	$output = $capture(
		static function () use ( &$error ): void {
			try {
				require dirname( __DIR__ ) . '/plugins/bsc-chat/ops/reapply-erasures.php';
			} catch ( Throwable $thrown ) {
				$error = $thrown->getMessage();
			}
		}
	);
	return array( $output, $error );
};
list( $output, $error ) = $tool(); // El archivo sigue con la última línea cortada.
gate_chk( 'privacy_register_corrupt' === $error && ! str_contains( $output, 'no queda ninguna pendiente' ), "Con la última línea cortada la herramienta falla ({$error})" );
$nonce = $session( $staff );
gate_chk( 503 === $call( $nonce, 'GET', $history )['status'], 'Y las lecturas siguen cerradas después de intentarlo' );
file_put_contents( BSC_CHAT_ERASURE_REGISTER, $intact );
list( $output, $error ) = $tool();
$nonce = $session( $staff );
$out   = $call( $nonce, 'GET', $history );
gate_chk( '' === $error && str_contains( $output, 'no queda ninguna pendiente' ) && 200 === $out['status'] && ! str_contains( $out['json'], $sentinel ), "Repuesto el archivo íntegro, reaplicar abre las lecturas sin lo borrado ({$out['status']} {$error})" );
$restore(); // Otra vez la copia sin marcas para lo que sigue.

// La copia es anterior a la primera baja: no tiene marcas. Si además falta la carpeta, un registro ausente no es uno vacío.
rename( $gate_dir, $gate_dir . '-desmontado' );
$nonce = $session( $staff );
$out   = $call( $nonce, 'GET', $history );
gate_chk( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$p}events` WHERE kind='privacy.erasure'" ) && 503 === $out['status'] && ! str_contains( $out['json'], $sentinel ), 'Sin marcas en la base y sin la carpeta del registro, sigue cerrado (' . $out['status'] . ')' );
rename( $gate_dir . '-desmontado', $gate_dir );

$session( 0 );
$out = $call( '', 'GET', $history );
gate_chk( 401 === $out['status'], 'Quien no tiene sesión sigue recibiendo 401, no el aviso de restauración (' . $out['status'] . ')' );

$messages = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$p}messages`" );
$count    = $messages();
$nonce    = $session( $staff );
$out      = $call( $nonce, 'POST', $history, array( 'version' => $version( $thread ), 'text' => 'No debe salir' ) );
$form     = OrderLink::handle_request( array( 'order' => (string) $order->get_id(), 'version' => (string) $version( $thread ), 'key' => wp_generate_uuid4(), 'text' => 'No debe salir', '_wpnonce' => wp_create_nonce( 'bsc_chat_order_write_' . $order->get_id() ) ) );
gate_chk( 503 === $out['status'] && 'restore_pending' === $form['code'] && $count === $messages(), 'Tampoco se responde al hilo restaurado, ni por REST ni desde el pedido' );

// Lo que no lee conversaciones sigue: pausar, recibir, chat web de entrada y el pago de la tienda.
$health  = $call( $nonce, 'GET', '/health' );
$pauses  = (string) wp_json_encode( $health['data'] );
preg_match( '/"version":(\d+)/', $pauses, $found );
$out = $call( $nonce, 'POST', '/pause', array( 'channel' => 'whatsapp', 'version' => (int) ( $found[1] ?? 1 ), 'paused' => true ) );
gate_chk( 200 === $out['status'], 'Con pendientes se puede pausar el canal (' . $out['status'] . ' ' . $out['code'] . ')' );
$session( 0 );
$opened = $call( '', 'POST', '/web/sessions', array( 'page' => '/' ) );
$sent   = $call( '', 'POST', '/web/messages', array( 'session' => (string) ( $opened['data']['session'] ?? '' ), 'key' => wp_generate_uuid4(), 'text' => 'Sigo escribiendo' ) );
gate_chk( $opened['status'] < 300 && $sent['status'] < 300, 'El chat web sigue abriendo sesión y recibiendo (' . $opened['status'] . ', ' . $sent['status'] . ')' );
$held = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$p}events`" );
Module::receive( array( new ChannelEvent( new InboundEvent( 'whatsapp', 'bsc-simulacion-wa', '57301' . random_int( 1000000, 9999999 ), 'gate-in-2', 'gate-in-2', new DateTimeImmutable() ), 'message.text', 'Mensaje nuevo de otra persona', true ) ) );
gate_chk( (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$p}events`" ) > $held, 'Un mensaje nuevo de WhatsApp se sigue guardando' );
$paid = wc_create_order( array( 'customer_id' => $customer ) );
$paid->set_total( 50000 );
$paid->save();
$paid->payment_complete( 'gate-sintetico' );
gate_chk( wc_get_order( $paid->get_id() )->is_paid(), 'El pago de un pedido de la tienda no se bloquea (' . wc_get_order( $paid->get_id() )->get_status() . ')' );

// ------------------------------------------------------------------ Reaplicación a medias
$register = new BSC\Chat\Infrastructure\Db\ErasureRegister( BSC_CHAT_ERASURE_REGISTER );
$pending  = static fn(): array => array_column( $register->pending( $wpdb ), 'scope' );
$all      = $pending();
wp_set_current_user( $admin );
call_user_func( $erasers['bsc-chat']['callback'], 'reaplicar-bajas@example.invalid', 1 ); // Solo las bajas completas.
$half = $pending();
$nonce = $session( $staff );
$out   = $call( $nonce, 'GET', $history );
gate_chk( count( $half ) > 0 && count( $half ) < count( $all ) && 503 === $out['status'], 'A mitad de la reaplicación sigue cerrado: ' . count( $all ) . ' pendientes, quedan ' . count( $half ) . ' (' . $out['status'] . ')' );

// La herramienta de operación (la misma de `wp eval-file`) funciona con todo cerrado y abre al terminar.
wp_set_current_user( $admin );
$capture( static fn() => require dirname( __DIR__ ) . '/plugins/bsc-chat/ops/reapply-erasures.php' );
$after  = $read_all();
// La búsqueda de pedido responde 404 porque la identidad borrada ya no está verificada; nada queda en 503.
$failed = array_filter( $critical, static fn( string $route ): bool => 200 !== $after[ $route ]['status'] && "/threads/{$thread}/search-order" !== $route );
gate_chk( array() === $pending() && array() === $failed && 503 !== $after[ "/threads/{$thread}/search-order" ]['status'], 'Tras reaplicar vuelven las lecturas (' . implode( ' ', array_map( static fn( string $r ): string => $r . '=' . $after[ $r ]['status'], $failed ) ) . ')' );
gate_chk( ! str_contains( implode( '', array_column( $after, 'json' ) ), $sentinel ) && ! str_contains( implode( '', $exporters() ), $sentinel ), 'Lo borrado no aparece en ninguna ruta ni exportación' );
gate_chk( ! str_contains( $tab(), $closed_panel ) && ! str_contains( $panel(), $closed_panel ), 'Las pantallas PHP dejan de avisar' );
echo ( 200 === ConsultationPdf::deliver( $pdf )[0] ? 'HALLAZGO DAT01-PDF CONFIRMADO: el borrado no elimina el PDF de rutina guardado; sigue descargable hasta que caduca (24 h).' : 'HALLAZGO DAT01-PDF DESCARTADO' ) . PHP_EOL;

// ------------------------------------------------------------------ Registro en mal estado
$good  = (string) file_get_contents( BSC_CHAT_ERASURE_REGISTER );
$state = static function ( string $case ) use ( $read_all, $history, $tab, $pdf, $exporters, $closed_panel, $sentinel ): void {
	$now   = $read_all();
	$leaks = array_filter( $now, static fn( array $out, string $route ): bool => ! in_array( $route, array( '/health', '/providers' ), true ) && $out['status'] < 400, ARRAY_FILTER_USE_BOTH );
	$out   = $exporters();
	gate_chk( array() === $leaks && 503 === $now[ $history ]['status'] && str_contains( $tab(), $closed_panel ) && 503 === ConsultationPdf::deliver( $pdf )[0]
		&& array() === array_filter( $out, static fn( string $r ): bool => ! str_starts_with( $r, 'error:' ) ) && 200 === $now['/health']['status'], "{$case}: lecturas cerradas y salud disponible" );
};
file_put_contents( BSC_CHAT_ERASURE_REGISTER, "no es json\n" . $good );
$state( 'Registro dañado' );
file_put_contents( BSC_CHAT_ERASURE_REGISTER, '' );
$state( 'Registro vaciado' );
unlink( BSC_CHAT_ERASURE_REGISTER );
$state( 'Registro eliminado' );
rename( $gate_dir, $gate_dir . '-desmontado' );
$state( 'Carpeta del registro ausente' );
rename( $gate_dir . '-desmontado', $gate_dir );
file_put_contents( BSC_CHAT_ERASURE_REGISTER, $good );
$nonce = $session( $staff );
gate_chk( 200 === $call( $nonce, 'GET', '/threads' )['status'], 'Reparado el registro, la bandeja vuelve' );

unlink( BSC_CHAT_ERASURE_REGISTER );
rmdir( $gate_dir );
echo wp_json_encode( array( 'pass' => $GLOBALS['gate_ok'], 'fail' => $GLOBALS['gate_fail'], 'get_routes' => count( $gets ) ) ) . PHP_EOL;
exit( $GLOBALS['gate_fail'] ? 1 : 0 );
