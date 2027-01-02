<?php
/**
 * REV02: acceso REST por rol y autonomía con un mensaje ya encolado, con el módulo real encendido en simulación.
 *
 * Cuentas, roles, mensaje y llaves son sintéticos. Las peticiones pasan por el servidor REST de WordPress con sesión y
 * nonce reales; el transporte es un doble que solo anota. Ningún proveedor ni red.
 *
 * - Anónima, clienta, lectora, asesora y supervisión frente a las mismas rutas: quien no tiene permiso recibe 401, 403 o
 *   404 y ninguna de sus respuestas lleva el texto ni el teléfono centinela.
 * - Sin responsable, la lectora lee el historial; tomado el hilo, solo la responsable y quien puede asignar.
 * - Notas y respuesta son solo de la responsable del hilo: ni la supervisión las usa sin tomarlo.
 * - Las rutas de consentimientos están declaradas pero el módulo no las conecta: 404 para todos los roles (HALLAZGO REV02-N1).
 * - Bajar el nivel de autonomía no retira un mensaje del bot ya encolado (hallazgo REV02-A1, abierto: se documenta como
 *   conducta observada con la línea HALLAZGO, no como criterio superado). La pausa del canal sí lo retiene.
 *
 * Uso: powershell -File tools/test-payment-lab.ps1 -Woo tests/privacy-review-roles-integration.php -Hpos 1
 */
if ( 'cli' !== PHP_SAPI ) { exit( 1 ); }
putenv( 'BSC_CHAT_ENABLED=1' );
putenv( 'BSC_CHAT_SIMULATE=1' );
putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 32 ) ) );
require __DIR__ . '/support/isolated-wp.php';
require_once dirname( __DIR__ ) . '/plugins/bsc-chat/bootstrap.php';

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Module;
use BSC\Chat\Ports\ChannelAdapter;

$GLOBALS['rev02_fail'] = 0;
$GLOBALS['rev02_ok']   = 0;
function rev02_chk( bool $ok, string $label ): void {
	++$GLOBALS[ $ok ? 'rev02_ok' : 'rev02_fail' ];
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
}

Module::boot();
if ( 'simulation' !== Module::mode() ) {
	rev02_chk( false, 'El módulo no quedó en simulación: ' . Module::mode() );
	exit( 1 );
}
wp_set_current_user( get_user_by( 'login', 'lab-admin' )->ID );
$roles = array(
	'rev02_reader' => array( 'bsc_chat_read' ),
	'rev02_agent'  => array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes' ),
	'rev02_super'  => array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_monitor' ),
);
foreach ( array_keys( $roles ) as $role ) {
	add_role( $role, $role, array( 'read' => true ) );
}
Module::install( $roles );

$users = array( 'anónima' => 0 );
foreach ( array( 'clienta' => 'customer', 'lectora' => 'rev02_reader', 'asesora' => 'rev02_agent', 'supervisión' => 'rev02_super' ) as $who => $role ) {
	$login         = 'rev02-' . $role;
	$users[ $who ] = (int) wp_insert_user( array( 'user_login' => $login, 'user_email' => $login . '@example.invalid', 'user_pass' => wp_generate_password( 24 ), 'role' => $role ) );
}

$sentinel = 'Centinela privado rev02 ' . bin2hex( random_bytes( 6 ) );
$note     = 'Nota interna rev02 ' . bin2hex( random_bytes( 6 ) );
$phone    = '57300' . random_int( 1000000, 9999999 );

$sent = new class() implements ChannelAdapter {
	/** @var list<string> */
	public array $bodies = array();
	public function normalize( array $data ): InboundEvent {
		throw new InvalidArgumentException( 'not_used' );
	}
	public function send( string $account, string $sender, string $body ): DeliveryResult {
		$this->bodies[] = $body;
		return new DeliveryResult( Delivery::Sent, 'rev02-' . count( $this->bodies ) );
	}
};
Module::override( 'transport', $sent );

global $wpdb;
$p    = $wpdb->prefix . 'bsc_chat_';
$work = new UnitOfWork( $wpdb );
$chat = new ChatStore( $wpdb, $work, Module::encryption(), new AuditStore( $wpdb, $work ) );

/** Mensaje entrante por el mismo camino que un canal: recepción, trabajo y proceso. */
$receive = static function ( string $text, ?string $from = null ) use ( $wpdb, $p, $phone ): string {
	static $n = 0;
	++$n;
	Module::receive( array( new ChannelEvent( new InboundEvent( 'whatsapp', 'bsc-simulacion-wa', $from ?? $phone, 'rev02-in-' . $n, 'rev02-in-' . $n, new DateTimeImmutable() ), 'message.text', $text, true ) ) );
	foreach ( $wpdb->get_col( "SELECT id FROM `{$p}jobs` WHERE kind='meta_ingest_whatsapp' AND state='pending'" ) as $job ) {
		Module::run_job( (string) $job );
	}
	return (string) $wpdb->get_var( "SELECT id FROM `{$p}threads` LIMIT 1" );
};
$thread = $receive( $sentinel );
rev02_chk( '' !== $thread, 'Fixture: conversación sintética creada por el camino de entrada' );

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
/** @return array{status:int,json:string,data:mixed} */
$call = static function ( string $nonce, string $method, string $path, ?array $body = null, array $query = array() ): array {
	$request = new WP_REST_Request( $method, '/bsc-chat/v1' . $path );
	if ( '' !== $nonce ) {
		$request->set_header( 'X-WP-Nonce', $nonce );
	}
	$request->set_query_params( $query );
	if ( null !== $body ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Idempotency-Key', wp_generate_uuid4() );
		$request->set_body( wp_json_encode( $body ) );
	}
	$response = rest_do_request( $request );
	$data     = rest_get_server()->response_to_data( $response, false );
	return array( 'status' => $response->get_status(), 'json' => (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE ), 'data' => $data );
};

$out = $call( $session( $users['lectora'] ), 'GET', "/threads/{$thread}/messages" );
rev02_chk( 200 === $out['status'] && str_contains( $out['json'], $sentinel ), 'lectora lee el historial de un hilo sin responsable (' . $out['status'] . ')' );

// La asesora toma el hilo y deja una nota interna; sirve de segundo centinela.
$version = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT version FROM `{$p}threads` WHERE id=%s", $thread ) );
$nonce   = $session( $users['asesora'] );
$taken   = $call( $nonce, 'POST', "/threads/{$thread}/take", array( 'version' => $version() ) );
$created = $call( $nonce, 'POST', "/threads/{$thread}/notes", array( 'version' => $version(), 'text' => $note ) );
rev02_chk( 200 === $taken['status'] && 201 === $created['status'], 'Fixture: la asesora toma el hilo y crea una nota por REST (' . $taken['status'] . ', ' . $created['status'] . ')' );

// ------------------------------------------------------------------ Acceso por rol
$routes  = array(
	// nombre => método, ruta, cuerpo, permisos que admiten, centinela que debe ver quien sí puede.
	'historial'      => array( 'GET', "/threads/{$thread}/messages", null, array( 'asesora', 'supervisión' ), $sentinel ),
	'bandeja'        => array( 'GET', '/threads', null, array( 'lectora', 'asesora', 'supervisión' ), '' ),
	'notas'          => array( 'GET', "/threads/{$thread}/notes", null, array( 'asesora' ), $note ),
	'consentimiento' => array( 'GET', "/threads/{$thread}/consents", null, array(), '' ),
	'autonomía'      => array( 'GET', '/autonomy', null, array( 'supervisión' ), '' ),
	'salud'          => array( 'GET', '/health', null, array( 'supervisión' ), '' ),
);
foreach ( $users as $who => $user ) {
	$nonce = $session( $user );
	foreach ( $routes as $name => list( $method, $path, $body, $allowed, $expected ) ) {
		$out = $call( $nonce, $method, $path, $body );
		if ( in_array( $who, $allowed, true ) ) {
			rev02_chk( 200 === $out['status'] && ( '' === $expected || str_contains( $out['json'], $expected ) ), "{$who} puede ver {$name} ({$out['status']})" );
		} else {
			rev02_chk( in_array( $out['status'], array( 401, 403, 404 ), true ) && ! str_contains( $out['json'], $sentinel ) && ! str_contains( $out['json'], $note ) && ! str_contains( $out['json'], substr( $phone, -7 ) ), "{$who} no accede a {$name} y no recibe datos ({$out['status']})" );
		}
	}
}

$out = $call( $session( $users['lectora'] ), 'GET', '/threads' );
rev02_chk( 200 === $out['status'] && ! str_contains( $out['json'], $sentinel ) && ! str_contains( $out['json'], $note ) && ! str_contains( $out['json'], substr( $phone, -7 ) ), 'La bandeja de la lectora no muestra texto ni teléfono del hilo ajeno' );

// Escrituras directas por REST sin el permiso de la pantalla: nada cambia.
$print = static fn(): string => hash( 'sha256', wp_json_encode( array(
	$wpdb->get_results( "SELECT id,version,state FROM `{$p}threads`" ),
	$wpdb->get_var( "SELECT COUNT(*) FROM `{$p}messages`" ),
	$wpdb->get_results( "SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE 'bsc\\_chat\\_ops%'" ),
) ) );
$before = $print();
$writes = array(
	'responder'          => array( "/threads/{$thread}/messages", array( 'version' => $version(), 'text' => 'Respuesta que no debe guardarse' ), array( 'anónima', 'clienta', 'lectora', 'supervisión' ) ),
	'pausar el canal'    => array( '/pause', array( 'channel' => 'whatsapp', 'version' => 1, 'paused' => false ), array( 'anónima', 'clienta', 'lectora', 'asesora' ) ),
	'cambiar autonomía'  => array( '/autonomy/levels', array( 'intent' => 'greeting', 'channel' => 'whatsapp', 'level' => 'drafted', 'version' => 0, 'confirmed' => true ), array( 'anónima', 'clienta', 'lectora', 'asesora' ) ),
);
foreach ( $writes as $name => list( $path, $body, $denied ) ) {
	foreach ( $denied as $who ) {
		$out = $call( $session( $users[ $who ] ), 'POST', $path, $body );
		rev02_chk( in_array( $out['status'], array( 401, 403 ), true ), "{$who} no puede {$name} ({$out['status']})" );
	}
}
rev02_chk( $before === $print(), 'Las escrituras rechazadas no cambian hilos, mensajes ni pausas' );
echo 'HALLAZGO REV02-N1: GET /consents devuelve 404 también a supervisión; PrivacyController no está conectado en Module.' . PHP_EOL;
$out = $call( $session( $users['asesora'] ), 'POST', "/threads/{$thread}/messages", array( 'version' => $version(), 'text' => 'Respuesta de la responsable' ) );
rev02_chk( 202 === $out['status'], 'La responsable del hilo sí puede responder (' . $out['status'] . ')' );

// ------------------------------------------------------------------ Autonomía con un mensaje ya encolado
$super = $users['supervisión'];
$nonce = $session( $super );
$out   = $call( $nonce, 'POST', '/pause', array( 'channel' => 'whatsapp', 'version' => 1, 'paused' => false ) );
rev02_chk( 200 === $out['status'], 'Supervisión reanuda el canal simulado (' . $out['status'] . ' ' . ( 200 === $out['status'] ? '' : $out['json'] ) . ')' );

$second = '57301' . random_int( 1000000, 9999999 );
$receive( 'Hola', $second );
$bot = (string) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$p}threads` WHERE id<>%s", $thread ) );
rev02_chk( '' !== $bot && 'bot' === $wpdb->get_var( $wpdb->prepare( "SELECT state FROM `{$p}threads` WHERE id=%s", $bot ) ), 'Fixture: segunda conversación en manos del bot' );

$autonomy = new BSC\Chat\Infrastructure\Db\AutonomyStore( $wpdb, $work );
$work->run( static function () use ( $autonomy, $super ): void {
	// Fixture: el nivel alto se siembra directamente; subirlo por la pantalla exige una muestra de aceptación.
	$at   = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	$from = $autonomy->lock( 'greeting', 'whatsapp', $at );
	$autonomy->set_level( 'greeting', 'whatsapp', $from, BSC\Chat\Domain\Assistant\AutonomyLevel::Drafted, $super, 'manual', $at );
} );
rev02_chk( BSC\Chat\Domain\Assistant\AutonomyLevel::Drafted === $autonomy->level( 'greeting', 'whatsapp' ), 'Fixture: saludo en nivel redactado' );

/** Deja una respuesta automática pendiente, como la deja un turno del asistente, sin entregarla. */
$queue = static function ( string $text ) use ( $chat, $work, $wpdb, $p, $bot, $second, $receive ): string {
	$thread = $bot;
	$receive( 'Hola ' . bin2hex( random_bytes( 3 ) ), $second ); // Abre la ventana de respuesta.
	$team = (int) $wpdb->get_var( $wpdb->prepare( "SELECT team_id FROM `{$p}threads` WHERE id=%s", $thread ) );
	$work->run( static function () use ( $chat, $work, $wpdb, $thread, $team, $text ): void {
		$current = $chat->get( $thread, $team );
		$next    = $chat->append( $thread, $team, new Message( $current->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $current->version );
		( new ReplyQueue( $wpdb, $work ) )->enqueue_bot( $next );
	} );
	return (string) $wpdb->get_var( "SELECT id FROM `{$p}jobs` WHERE kind='message.send' AND state='pending' ORDER BY created_at DESC LIMIT 1" );
};

$job    = $queue( 'Saludo automático encolado A' );
$nonce  = $session( $super );
$matrix = $call( $nonce, 'GET', '/autonomy' );
$cell   = 0;
$walk   = static function ( $node, string $intent = '' ) use ( &$walk, &$cell ): void {
	if ( ! is_array( $node ) ) {
		return;
	}
	$intent = (string) ( $node['intent'] ?? $intent );
	if ( 'greeting' === $intent && 'whatsapp' === ( $node['channel'] ?? null ) && isset( $node['version'], $node['level'] ) ) {
		$cell = (int) $node['version'];
	}
	foreach ( $node as $child ) {
		$walk( $child, $intent );
	}
};
$walk( $matrix['data'] );
$out = $call( $nonce, 'POST', '/autonomy/levels', array( 'intent' => 'greeting', 'channel' => 'whatsapp', 'level' => 'suggest', 'version' => $cell, 'confirmed' => false ) );
rev02_chk( 200 === $out['status'] && BSC\Chat\Domain\Assistant\AutonomyLevel::Suggest === $autonomy->level( 'greeting', 'whatsapp' ), 'Supervisión baja el nivel a sugerencia con el mensaje en cola (' . $out['status'] . ')' );
$session( 0 ); // El trabajador corre sin sesión, como el programador de tareas.
Module::run_job( $job );
$left = in_array( 'Saludo automático encolado A', $sent->bodies, true );
echo ( $left ? 'HALLAZGO REV02-A1 CONFIRMADO' : 'HALLAZGO REV02-A1 DESCARTADO' ) . ': tras bajar el nivel, el mensaje ya encolado ' . ( $left ? 'salió por el transporte de prueba' : 'no salió' ) . PHP_EOL;

$job   = $queue( 'Saludo automático encolado B' );
$nonce = $session( $super );
$out   = $call( $nonce, 'POST', '/pause', array( 'channel' => 'whatsapp', 'version' => 2, 'paused' => true ) );
rev02_chk( 200 === $out['status'], 'Supervisión pausa el canal con el mensaje en cola (' . $out['status'] . ')' );
$session( 0 );
Module::run_job( $job );
rev02_chk( ! in_array( 'Saludo automático encolado B', $sent->bodies, true ), 'Con el canal en pausa el mensaje encolado no sale' );
Module::run_job( $job );
rev02_chk( ! in_array( 'Saludo automático encolado B', $sent->bodies, true ), 'Repetir el trabajo interrumpido por la pausa tampoco lo envía' );

echo wp_json_encode( array( 'pass' => $GLOBALS['rev02_ok'], 'fail' => $GLOBALS['rev02_fail'], 'transport_calls' => count( $sent->bodies ) ) ) . PHP_EOL;
exit( $GLOBALS['rev02_fail'] ? 1 : 0 );
