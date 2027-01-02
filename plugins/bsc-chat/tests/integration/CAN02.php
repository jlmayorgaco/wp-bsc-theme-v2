<?php
/**
 * CAN02: Instagram conectado con identidad propia mediante un transporte inyectado. Sin red, sin credenciales reales.
 *
 * Reutiliza el arranque real de QA07 (módulo, rutas, base desechable) y le suma escenarios propios, igual que CAN01. Todo es
 * sintético: la cuenta, los secretos y el token son valores de ensayo, y el «HTTP» es un doble que anota cada petición.
 * `wp_remote_post` de QA07 lanza ante cualquier salida a la red.
 *
 * Comprueba:
 * - el arranque registra la ruta pública de Instagram solo con cuenta, claves y versión completas, junto a la de WhatsApp;
 * - el reto y la firma de Instagram no valen en WhatsApp ni al revés; cuenta ajena, cuerpo alterado o firma ausente, 403 y nada guardado;
 * - la identidad es la cuenta profesional más el IGSID: un alias repetido, otra cuenta o WhatsApp nunca comparten hilo;
 * - un lote repetido o invertido crea un turno; eco, reacción y «visto» no generan respuesta, revisión ni hilo;
 * - adjunto, mención y respuesta a una historia, comentario y mensaje no soportado piden revisión sin guardar ni abrir ninguna URL;
 * - la respuesta sale por el transporte inyectado a `graph.instagram.com` con el IGSID del hilo; 5xx es incierto, 429 se reintenta;
 * - con la ventana de 24 h vencida el servidor rechaza el texto y conserva la nota; sin la etiqueta `HUMAN_AGENT` nada sale;
 * - la etiqueta `HUMAN_AGENT` y la respuesta privada, probadas contra el adaptador con un transporte falso;
 * - una recepción interrumpida se completa una sola vez; un reloj adelantado hace que Meta repita el lote en vez de perderlo.
 * - una respuesta desde la aplicación nativa detiene al bot (turno y salida pendientes), sin duplicar al repetirse; los ecos propios,
 *   también los que ganan la carrera al ID, no lo detienen; una plantilla solo es propia si un enlace del bot la explica;
 *   resuelto sigue resuelto y otro canal no se toca.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$GLOBALS['can02_passed'] = 0;

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Application\Inbox\DeliverMessage;
use BSC\Chat\Application\Inbox\HaltOnNativeReply;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\MessageDeliveryStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Meta\EventCodec;
use BSC\Chat\Infrastructure\Meta\Instagram;
use BSC\Chat\Infrastructure\Meta\Transport;
use BSC\Chat\Module;
use BSC\Chat\Ports\MessageDeliveryStore as DeliveryStorePort;

const CAN02_SECRET  = 'can02-app-secret-de-ensayo';
const CAN02_VERIFY  = 'can02-verify-de-ensayo';
const CAN02_TOKEN   = 'can02-token-de-ensayo';
const CAN02_ACCOUNT = 'bsc-simulacion-ig';
const CAN02_DEST    = '1000000002';
const CAN02_IGSID   = '17841400000001';
const CAN02_OTHER   = '17841400000002';
const CAN02_URL     = 'https://cdn.example.test/adjunto-secreto-xyz';
const CAN02_WA_SECRET = 'can02-wa-secret-de-ensayo';
const CAN02_WA_VERIFY = 'can02-wa-verify-de-ensayo';

/** Doble de HTTP: anota cada petición y responde lo que el escenario encole. */
final class Can02Http {
	/** @var list<array{string,string,array<string,mixed>}> */
	public array $calls = array();
	/** @var list<array<string,mixed>|Throwable> */
	public array $queue = array();
	public int $n       = 0;

	public function __invoke( string $url, string $token, array $payload ): array {
		$this->calls[] = array( $url, $token, $payload );
		$next          = array_shift( $this->queue );
		if ( $next instanceof Throwable ) {
			throw $next;
		}
		if ( $next instanceof Closure ) {
			return $next( $url, $token, $payload );
		}
		return $next ?? self::ok( 'mid.OUT.' . ++$this->n );
	}

	public static function ok( string $id, string $to = CAN02_IGSID ): array {
		return array( 'status' => 200, 'body' => array( 'recipient_id' => $to, 'message_id' => $id ) );
	}
}

/** Conexión real que, dentro de una Fiber, manda cada consulta sin esperarla y cede el turno mientras MySQL la retiene. */
final class Can02FiberLink extends mysqli {
	/** @var list<int> */
	public array $errors = array();

	public function query( string $query, int $result_mode = MYSQLI_STORE_RESULT ): mysqli_result|bool {
		if ( null === Fiber::getCurrent() ) {
			return parent::query( $query, $result_mode );
		}
		parent::query( $query, MYSQLI_ASYNC );
		while ( true ) {
			$read   = array( $this );
			$error  = array( $this );
			$reject = array( $this );
			if ( mysqli_poll( $read, $error, $reject, 0, 300000 ) > 0 ) {
				break;
			}
			Fiber::suspend();
		}
		$result = $this->reap_async_query();
		if ( $this->errno ) {
			$this->errors[] = $this->errno;
		}
		return $result;
	}
}

// El autocargador del módulo aún no está registrado al declarar la clase.
require_once dirname( __DIR__, 2 ) . '/src/Ports/MessageDeliveryStore.php';

/** Almacén de entrega que deja a la prueba decidir cómo se registra el resultado. */
final class Can02Store implements DeliveryStorePort {
	public function __construct( private readonly DeliveryStorePort $store, private readonly Closure $record ) {}

	public function start( string $job_id, callable $authorize ): ?MessageDeliveryContext {
		return $this->store->start( $job_id, $authorize );
	}

	public function record( string $job_id, DeliveryResult $result, DateTimeImmutable $at ): void {
		( $this->record )( $job_id, $result, $at );
	}
}

/** Cambia cómo registra la entrega del módulo. Devuelve la función que la restaura. */
function can02_on_record( Closure $record ): Closure {
	$deliver  = ( new ReflectionMethod( Module::class, 'deliver' ) )->invoke( null );
	$services = new ReflectionProperty( Module::class, 'services' );
	$parts    = array();
	foreach ( array( 'store', 'policy', 'clock', 'allows', 'adapter', 'resolve_link', 'product_card' ) as $name ) {
		$parts[ $name ] = ( new ReflectionProperty( DeliverMessage::class, $name ) )->getValue( $deliver );
	}
	$parts['store'] = new Can02Store( $parts['store'], $record );
	$services->setValue( null, array_merge( $services->getValue(), array( 'deliver' => new DeliverMessage( ...array_values( $parts ) ) ) ) );
	return static fn() => $services->setValue( null, array_merge( $services->getValue(), array( 'deliver' => $deliver ) ) );
}

function can02_pause( bool $paused ): bool {
	$ops   = ( new ReflectionMethod( Module::class, 'ops' ) )->invoke( null );
	$state = $ops->state( 1, 1, 'instagram' );
	if ( $paused === $state['paused'] ) {
		return $paused;
	}
	$row = array( 'operation' => 'Ops_pause', 'method' => 'POST', 'path' => '/pause' );
	qa07_ok( qa07_call( $row, QA07_USER['administradora'], 'valid', array( 'channel' => 'instagram', 'version' => $state['version'], 'paused' => $paused ), array(), array(), true ), 200, 'pausa de Instagram' );
	return $state['paused'];
}

/** Prepara cuenta, claves y cliente falsos, activa la salida de Instagram y registra las rutas. */
function can02_up( array $extra = array(), bool $open = true, bool $whatsapp = false ): array {
	$GLOBALS['can02_was_paused'] = $open ? can02_pause( false ) : null;
	$http  = new Can02Http();
	$saved = $GLOBALS['routes'];
	Module::override(
		'meta_instagram',
		$extra + array(
			'destination'  => CAN02_DEST,
			'app_secret'   => CAN02_SECRET,
			'verify_token' => CAN02_VERIFY,
			'token'        => CAN02_TOKEN,
			'version'      => 'v22.0',
		)
	);
	if ( $whatsapp ) {
		Module::override( 'meta', array( 'destination' => '1000000001', 'waba_id' => 'WABA-CAN02', 'app_secret' => CAN02_WA_SECRET, 'verify_token' => CAN02_WA_VERIFY, 'token' => 'can02-wa-token', 'version' => 'v22.0' ) );
	}
	Module::override( 'http', $http );
	$GLOBALS['routes'] = array();
	qa07_do( 'rest_api_init' );
	return array( $http, $saved );
}

function can02_down( array $saved ): void {
	can02_auto_greeting( false );
	if ( null !== ( $GLOBALS['can02_was_paused'] ?? null ) ) {
		can02_pause( $GLOBALS['can02_was_paused'] );
	}
	$GLOBALS['can02_was_paused'] = null;
	Module::override( 'meta_instagram', null );
	Module::override( 'meta', null );
	Module::override( 'http', null );
	Module::override( 'clock', null );
	$GLOBALS['routes'] = $saved;
	$GLOBALS['wpdb']->query( 'DELETE FROM `' . $GLOBALS['wpdb']->options . "` WHERE option_name='bsc_chat_pending_receipts'" );
}

/** Mensaje directo de la persona a la cuenta. */
function can02_dm( string $mid, string $text, int $ago = 5, string $from = CAN02_IGSID, array $extra = array() ): array {
	return array(
		'sender'    => array( 'id' => $from ),
		'recipient' => array( 'id' => CAN02_ACCOUNT ),
		'timestamp' => ( time() - $ago ) * 1000,
		'message'   => array( 'mid' => $mid, 'text' => $text ) + $extra,
	);
}

/** Hecho de mensajería sin texto: adjunto, eco, reacción, «visto». */
function can02_item( array $item, string $from = CAN02_IGSID, int $ago = 5 ): array {
	return $item + array(
		'sender'    => array( 'id' => $from ),
		'recipient' => array( 'id' => CAN02_ACCOUNT ),
		'timestamp' => ( time() - $ago ) * 1000,
	);
}

function can02_clock_now(): \BSC\Chat\Ports\Clock {
	require_once dirname( __DIR__ ) . '/Fakes/FixedClock.php';
	return new \BSC\Chat\Tests\Fakes\FixedClock( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
}

function can02_echo( string $mid, string $to = CAN02_IGSID, int $ago = 4, string $text = 'Respuesta desde la aplicación nativa' ): array {
	return array(
		'sender'    => array( 'id' => CAN02_ACCOUNT ),
		'recipient' => array( 'id' => $to ),
		'timestamp' => ( time() - $ago ) * 1000,
		'message'   => array( 'mid' => $mid, 'is_echo' => true, 'text' => $text ),
	);
}

function can02_batch( array $messaging = array(), array $changes = array(), string $entry = CAN02_ACCOUNT, string $object = 'instagram' ): string {
	$one = array( 'id' => $entry );
	if ( array() !== $messaging ) {
		$one['messaging'] = $messaging;
	}
	if ( array() !== $changes ) {
		$one['changes'] = $changes;
	}
	return (string) json_encode( array( 'object' => $object, 'entry' => array( $one ) ) );
}

function can02_sign( string $raw, string $secret = CAN02_SECRET ): string {
	return 'sha256=' . hash_hmac( 'sha256', $raw, $secret );
}

function can02_post( string $raw, ?string $signature, string $channel = 'instagram' ): mixed {
	$route = $GLOBALS['routes'][ 'POST /webhooks/' . $channel ] ?? null;
	qa07_check( null !== $route, 'ruta POST registrada: ' . $channel );
	$headers = null === $signature ? array() : array( 'x-hub-signature-256' => $signature );
	return $route['callback']( new WP_REST_Request( 'POST', '/bsc-chat/v1/webhooks/' . $channel, array(), array(), array(), '', '', $headers, $raw ) );
}

function can02_send_signed( string $raw ): WP_REST_Response {
	$response = can02_post( $raw, can02_sign( $raw ) );
	qa07_check( $response instanceof WP_REST_Response, 'respuesta REST' );
	return $response;
}

function can02_get( array $query, string $channel = 'instagram' ): WP_REST_Response {
	$route = $GLOBALS['routes'][ 'GET /webhooks/' . $channel ] ?? null;
	qa07_check( null !== $route, 'ruta GET registrada: ' . $channel );
	return $route['callback']( new WP_REST_Request( 'GET', '/bsc-chat/v1/webhooks/' . $channel, array(), array(), $query, '', '' ) );
}

/** Acuses aparcados, leídos de la base (el almacén real de Receipts). */
function can02_parked(): array {
	$raw  = $GLOBALS['wpdb']->get_var( 'SELECT option_value FROM `' . $GLOBALS['wpdb']->options . "` WHERE option_name='bsc_chat_pending_receipts'" );
	$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
	return is_array( $data ) ? $data : array();
}

/** Entradas del cliente en un hilo, descifradas: tipo y cuerpo. */
function can02_customer_entries( string $thread ): array {
	$crypto = ( new ReflectionMethod( Module::class, 'crypto' ) )->invoke( null );
	$rows   = $GLOBALS['wpdb']->get_results( 'SELECT id,kind,body_cipher FROM `' . qa07_table( 'messages' ) . "` WHERE thread_id='{$thread}' AND author='customer' ORDER BY sequence_no", ARRAY_A );
	return array_map( static fn( array $row ): array => array( $row['kind'], $crypto->decrypt( $row['body_cipher'], 'message:' . $thread . ':' . $row['id'] ) ), is_array( $rows ) ? $rows : array() );
}

function can02_events(): int {
	return qa07_count( 'events' );
}

function can02_identities(): int {
	return qa07_count( 'identities', "channel='instagram'" );
}

function can02_threads(): int {
	return qa07_count( 'threads' );
}

function can02_thread(): string {
	$id = $GLOBALS['wpdb']->get_var( 'SELECT id FROM `' . qa07_table( 'threads' ) . '` ORDER BY last_activity_at DESC LIMIT 1' );
	qa07_check( is_string( $id ) && '' !== $id, 'hay un hilo' );
	return $id;
}

function can02_state( string $thread ): string {
	return (string) $GLOBALS['wpdb']->get_var( 'SELECT state FROM `' . qa07_table( 'threads' ) . "` WHERE id='{$thread}'" );
}

function can02_claim( string $thread, int $owner ): void {
	qa07_check( false !== $GLOBALS['wpdb']->query( 'UPDATE `' . qa07_table( 'threads' ) . "` SET owner_id={$owner}, state='human', waiting_since=NULL WHERE id='{$thread}'" ), 'tomar el hilo' );
}

function can02_reply( string $thread, int $user, string $text ): mixed {
	$row = array( 'operation' => 'Inbox_send', 'method' => 'POST', 'path' => '/threads/{thread_id}/messages' );
	return qa07_call( $row, $user, 'valid', array( 'version' => qa07_version( $thread ), 'text' => $text ), array(), array( 'thread_id' => $thread ), true );
}

function can02_outbound( string $thread ): array {
	return $GLOBALS['wpdb']->get_results( 'SELECT id,author,delivery,(provider_key IS NOT NULL) AS keyed FROM `' . qa07_table( 'messages' ) . "` WHERE thread_id='{$thread}' AND author IN ('agent','bot') ORDER BY sequence_no" );
}

function can02_job( string $message ): array {
	$row = $GLOBALS['wpdb']->get_row( 'SELECT id,state,attempts,last_reason,TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),due_at) AS wait FROM `' . qa07_table( 'jobs' ) . "` WHERE kind='message.send' AND ref_id='{$message}'" );
	qa07_check( is_array( $row ), 'trabajo de envío' );
	return $row;
}

function can02_turns(): int {
	return qa07_count( 'jobs', "kind='assistant.turn'" );
}

/** Eco de plantilla (la forma en que vuelve una tarjeta) con un ID que no está guardado. */
function can02_template_echo( string $mid, string $to, int $at ): array {
	return array(
		'sender'    => array( 'id' => CAN02_ACCOUNT ),
		'recipient' => array( 'id' => $to ),
		'timestamp' => $at * 1000,
		'message'   => array( 'mid' => $mid, 'is_echo' => true, 'attachments' => array( array( 'type' => 'template', 'payload' => array() ) ) ),
	);
}

/** Pone un enlace en el último texto saliente: así queda guardado el mensaje del que sale una tarjeta. */
function can02_give_link( string $thread ): string {
	$out    = can02_outbound( $thread );
	$id     = $out[ count( $out ) - 1 ]['id'];
	$crypto = ( new ReflectionMethod( Module::class, 'crypto' ) )->invoke( null );
	$cipher = $crypto->encrypt( 'Sérum calmante https://bsc.test/producto/serum', 'message:' . $thread . ':' . $id );
	$db     = $GLOBALS['wpdb'];
	qa07_check( false !== $db->query( $db->prepare( 'UPDATE `' . qa07_table( 'messages' ) . '` SET body_cipher=%s WHERE id=%s', $cipher, $id ) ), 'enlace guardado' );
	return $id;
}

/** Hilo de Instagram creado por el webhook firmado, tomado por la asesora. */
function can02_open_thread( int $owner ): string {
	qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.' . bin2hex( random_bytes( 4 ) ), 'Hola, ¿tienen el sérum?' ) ) ) )->status, 200, 'ingreso firmado' );
	qa07_drain();
	$thread = can02_thread();
	can02_claim( $thread, $owner );
	return $thread;
}

/** Transporte y adaptador de Instagram con un cliente que anota las peticiones, sin pasar por el módulo. */
function can02_adapter( Can02Http $http, int $human_agent = 0, ?DateTimeImmutable $now = null ): Instagram {
	require_once dirname( __DIR__ ) . '/Fakes/FixedClock.php';
	$clock = new \BSC\Chat\Tests\Fakes\FixedClock( $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
	return new Instagram( new Transport( 'instagram', 'v22.0', array( CAN02_ACCOUNT => array( 'destination' => CAN02_DEST, 'token' => CAN02_TOKEN ) ), $clock, Closure::fromCallable( $http ) ), $human_agent );
}

/** Hora UTC del último mensaje de texto procesado del hilo. */
function can02_last_inbound( string $thread ): DateTimeImmutable {
	$at = (string) $GLOBALS['wpdb']->get_var( 'SELECT CAST(MAX(COALESCE(occurred_at,received_at)) AS CHAR) FROM `' . qa07_table( 'events' ) . "` WHERE thread_id='{$thread}' AND kind='message.text' AND state='processed'" );
	qa07_check( '' !== $at, 'el hilo tiene un mensaje entrante procesado' );
	return new DateTimeImmutable( $at, new DateTimeZone( 'UTC' ) );
}

function can02_clock( DateTimeImmutable $last, int $seconds ): void {
	require_once dirname( __DIR__ ) . '/Fakes/FixedClock.php';
	Module::override( 'clock', new \BSC\Chat\Tests\Fakes\FixedClock( $last->modify( ( $seconds >= 0 ? '+' : '' ) . $seconds . ' seconds' ) ) );
}

/**
 * El saludo del canal queda en automático: el bot contesta sin revisión, como en un canal activado. Sin el muestreo de uno de cada
 * cinco turnos, que depende del ID aleatorio del hilo. Con `$on` en falso se olvida la política inyectada.
 */
function can02_auto_greeting( bool $on = true ): void {
	$db       = $GLOBALS['wpdb'];
	$work     = ( new ReflectionMethod( Module::class, 'work' ) )->invoke( null );
	$store    = ( new ReflectionMethod( Module::class, 'autonomy_store' ) )->invoke( null );
	$services = new ReflectionProperty( Module::class, 'services' );
	$kept     = array_filter( $services->getValue(), static fn( string $key ): bool => 'autonomy_policy' !== $key && ! str_starts_with( $key, 'process_turn:' ), ARRAY_FILTER_USE_KEY );
	if ( $on ) {
		( new \BSC\Chat\Infrastructure\Db\AutonomyStore( $db, $work ) )->set_level( 'greeting', 'instagram', \BSC\Chat\Domain\Assistant\AutonomyLevel::Suggest, \BSC\Chat\Domain\Assistant\AutonomyLevel::Template, 7, 'CAN02', new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
		$kept['autonomy_policy'] = new \BSC\Chat\Application\Assistant\AutonomyPolicy( $store, ( new ReflectionMethod( Module::class, 'clock' ) )->invoke( null ), sample_every: 0, work: $work );
	}
	$services->setValue( null, $kept );
}

function can02_pending( string $kind ): int {
	return qa07_count( 'jobs', "kind='{$kind}' AND state IN ('pending','queued')" );
}

/** Corre un solo trabajo pendiente de esa clase, para fijar el orden entre el eco y el resto. */
function can02_run_job( string $kind ): string {
	$id = (string) $GLOBALS['wpdb']->get_var( 'SELECT id FROM `' . qa07_table( 'jobs' ) . "` WHERE kind='{$kind}' AND state IN ('pending','queued') ORDER BY created_at DESC LIMIT 1" );
	qa07_check( '' !== $id, 'hay un trabajo pendiente ' . $kind );
	$GLOBALS['wpdb']->query( 'UPDATE `' . qa07_table( 'jobs' ) . "` SET due_at=UTC_TIMESTAMP(6) WHERE id='{$id}'" );
	$GLOBALS['queue'] = array_values( array_diff( $GLOBALS['queue'], array( $id ) ) );
	qa07_do( 'bsc_chat_job', $id );
	return $id;
}

/** Webhook firmado y solo su trabajo de ingreso. */
function can02_deliver_echo( string $raw ): void {
	qa07_same( can02_send_signed( $raw )->status, 200, 'eco acusado' );
	can02_run_job( 'meta_ingest_instagram' );
}

/** @return array<string,mixed> */
function can02_row( string $thread ): array {
	return (array) $GLOBALS['wpdb']->get_row( 'SELECT state,reason,owner_id,version,generation,sequence_no FROM `' . qa07_table( 'threads' ) . "` WHERE id='{$thread}'", ARRAY_A );
}

function can02_transfer( string $action, string $thread, int $user ): void {
	$row = array( 'operation' => 'Inbox_' . $action, 'method' => 'POST', 'path' => '/threads/{thread_id}/' . $action );
	qa07_ok( qa07_call( $row, $user, 'valid', array( 'version' => qa07_version( $thread ) ), array(), array( 'thread_id' => $thread ), true ), 200, 'transición ' . $action );
}

$GLOBALS['can02_scenarios'] = array(
	// Sin cuenta y claves completas no hay conexión; con ellas, GET y POST de Instagram junto a los de WhatsApp.
	'can02_ruta_reto_y_firma'    => static function (): void {
		$saved             = $GLOBALS['routes'];
		$GLOBALS['routes'] = array();
		qa07_do( 'rest_api_init' );
		$has = static fn(): bool => array() !== array_filter( array_keys( $GLOBALS['routes'] ), static fn( string $key ): bool => str_contains( $key, '/webhooks' ) );
		qa07_check( ! $has(), 'sin configuración de Meta no hay ruta pública' );
		$full = array( 'destination' => CAN02_DEST, 'app_secret' => CAN02_SECRET, 'verify_token' => CAN02_VERIFY, 'token' => CAN02_TOKEN, 'version' => 'v22.0' );
		foreach ( array( 'app_secret', 'verify_token', 'token', 'version' ) as $missing ) {
			Module::override( 'meta_instagram', array_diff_key( $full, array( $missing => 1 ) ) );
			Module::override( 'http', new Can02Http() );
			$GLOBALS['routes'] = array();
			qa07_do( 'rest_api_init' );
			qa07_check( ! $has(), 'sin ' . $missing . ' no hay ruta' );
		}
		Module::override( 'meta_instagram', $full );
		Module::override( 'http', null );
		$GLOBALS['routes'] = array();
		qa07_do( 'rest_api_init' );
		qa07_check( ! $has(), 'sin cliente HTTP no hay ruta' );
		Module::override( 'meta_instagram', null );
		$GLOBALS['routes'] = $saved;

		[ $http, $saved ] = can02_up( array(), true, true );
		try {
			foreach ( array( 'GET /webhooks/instagram', 'POST /webhooks/instagram', 'GET /webhooks/whatsapp', 'POST /webhooks/whatsapp' ) as $key ) {
				qa07_same( $GLOBALS['routes'][ $key ]['permission_callback'] ?? null, '__return_true', 'ruta pública con autenticación de proveedor: ' . $key );
			}
			$ok = can02_get( array( 'hub.mode' => 'subscribe', 'hub.verify_token' => CAN02_VERIFY, 'hub.challenge' => '1158201444' ) );
			qa07_same( array( $ok->status, $ok->data ), array( 200, '1158201444' ), 'reto válido de Instagram' );
			qa07_same( can02_get( array( 'hub_mode' => 'subscribe', 'hub_verify_token' => CAN02_VERIFY, 'hub_challenge' => 'abc_123' ) )->status, 200, 'reto con nombres normalizados por PHP' );
			// El token de verificación de un canal no abre el otro.
			qa07_same( can02_get( array( 'hub.mode' => 'subscribe', 'hub.verify_token' => CAN02_WA_VERIFY, 'hub.challenge' => '1' ) )->status, 403, 'token de WhatsApp en la ruta de Instagram' );
			qa07_same( can02_get( array( 'hub.mode' => 'subscribe', 'hub.verify_token' => CAN02_VERIFY, 'hub.challenge' => '1' ), 'whatsapp' )->status, 403, 'token de Instagram en la ruta de WhatsApp' );
			foreach ( array( array( 'hub.mode' => 'unsubscribe', 'hub.verify_token' => CAN02_VERIFY, 'hub.challenge' => '1' ), array( 'hub.mode' => 'subscribe', 'hub.verify_token' => CAN02_VERIFY, 'hub.challenge' => '<script>' ), array( 'hub.mode' => 'subscribe', 'hub.challenge' => '1' ) ) as $query ) {
				$response = can02_get( $query );
				qa07_same( $response->status, 403, 'reto rechazado' );
				qa07_check( ! str_contains( (string) json_encode( $response->data ), CAN02_VERIFY ), 'el rechazo no repite el token' );
			}

			$raw    = can02_batch( array( can02_dm( 'mid.IN.firma', 'Hola' ) ) );
			$before = can02_events();
			$signed = can02_sign( $raw );
			$rejected = array(
				'sin cabecera'            => can02_post( $raw, null ),
				'secreto ajeno'           => can02_post( $raw, can02_sign( $raw, 'otro-secreto' ) ),
				'secreto de WhatsApp'     => can02_post( $raw, can02_sign( $raw, CAN02_WA_SECRET ) ),
				'sin prefijo'             => can02_post( $raw, substr( $signed, 7 ) ),
				'hexadecimal en mayúsc.'  => can02_post( $raw, 'sha256=' . strtoupper( substr( $signed, 7 ) ) ),
				'un byte de más'          => can02_post( $raw . ' ', $signed ),
				'mismo JSON reformateado' => can02_post( (string) json_encode( json_decode( $raw, true ), JSON_PRETTY_PRINT ), $signed ),
			);
			foreach ( $rejected as $label => $response ) {
				qa07_same( array( $response->status, $response->data ), array( 403, array( 'code' => 'forbidden' ) ), 'firma rechazada: ' . $label );
			}
			// Una firma de Instagram tampoco vale en la ruta de WhatsApp.
			qa07_same( can02_post( $raw, $signed, 'whatsapp' )->status, 403, 'firma de Instagram en la ruta de WhatsApp' );
			qa07_same( can02_events(), $before, 'una firma inválida no guarda nada' );

			// Cuenta ajena: 403 y nada guardado, incluso con firma válida y aunque otra entrada del lote sea propia.
			foreach ( array( 'cuenta ajena' => can02_batch( array( can02_dm( 'mid.IN.aj1', 'Hola' ) ), array(), 'otra-cuenta-ig' ) ) as $label => $body ) {
				qa07_same( can02_send_signed( $body )->status, 403, $label );
			}
			$mixed = json_decode( can02_batch( array( can02_dm( 'mid.IN.aj2', 'Hola' ) ) ), true );
			$mixed['entry'][] = array( 'id' => 'otra-cuenta-ig', 'messaging' => array( can02_dm( 'mid.IN.aj3', 'Hola' ) ) );
			qa07_same( can02_send_signed( (string) json_encode( $mixed ) )->status, 403, 'una entrada ajena invalida todo el lote' );
			qa07_same( can02_events(), $before, 'cuenta ajena no guarda nada, ni siquiera la entrada válida del mismo lote' );

			qa07_same( can02_send_signed( '{"object":' )->status, 400, 'JSON inválido firmado' );
			qa07_same( can02_send_signed( (string) json_encode( array( 'object' => 'page', 'entry' => array() ) ) )->status, 400, 'objeto de otra plataforma' );
			qa07_same( can02_send_signed( (string) json_encode( array( 'object' => 'whatsapp_business_account', 'entry' => array( array( 'id' => CAN02_ACCOUNT ) ) ) ) )->status, 400, 'lote de WhatsApp en la ruta de Instagram' );
			qa07_same( can02_send_signed( (string) json_encode( array( 'object' => 'instagram', 'entry' => array() ) ) )->status, 400, 'sin entradas' );
			qa07_same( can02_send_signed( str_repeat( 'a', 1048577 ) )->status, 413, 'más de 1 MiB' );
			qa07_same( can02_events(), $before, 'los lotes mal formados no guardan nada' );

			qa07_same( can02_post( $raw, $signed )->status, 200, 'firma válida' );
			qa07_check( can02_events() > $before, 'el evento firmado queda guardado' );
			qa07_same( count( $http->calls ), 0, 'ninguna petición de salida durante la recepción' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// La identidad es cuenta + IGSID. Un alias repetido, otra cuenta u otro canal con el mismo número nunca comparten hilo.
	'can02_identidad_propia'     => static function (): void {
		[ , $saved ] = can02_up();
		try {
			// El mismo nombre visible en dos IGSID distintos: dos hilos. El IGSID con otro nombre: el mismo hilo.
			$alias = array( 'username' => 'maria_bsc', 'name' => 'María' );
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.i1', 'Hola, soy María', 9, CAN02_IGSID, $alias ), can02_dm( 'mid.IN.i2', 'Hola, soy María también', 8, CAN02_OTHER, $alias ) ) ) )->status, 200, 'dos personas con el mismo alias' );
			qa07_drain();
			qa07_same( array( can02_identities(), can02_threads() ), array( 2, 2 ), 'el alias repetido no fusiona identidades' );
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.i3', 'Ahora con otro nombre', 7, CAN02_IGSID, array( 'username' => 'otro_nombre', 'name' => 'Otra' ) ) ) ) )->status, 200, 'mismo IGSID con otro nombre' );
			qa07_drain();
			qa07_same( array( can02_identities(), can02_threads(), qa07_count( 'messages', "author='customer'" ) ), array( 2, 2, 3 ), 'el mismo IGSID sigue en su hilo aunque cambie de nombre' );

			// Otra cuenta profesional y otro canal con el mismo identificador: identidades e hilos propios.
			$chat = ( new ReflectionMethod( Module::class, 'chat' ) )->invoke( null );
			$base = $GLOBALS['wpdb']->get_var( 'SELECT id FROM `' . qa07_table( 'identities' ) . "` WHERE channel='instagram' ORDER BY created_at LIMIT 1" );
			$ids  = array( $base );
			foreach ( array( array( 'instagram', 'otra-cuenta-ig' ), array( 'whatsapp', CAN02_ACCOUNT ), array( 'whatsapp', 'bsc-simulacion-wa' ) ) as [ $channel, $account ] ) {
				$identity = $chat->identity( new Identity( $channel, $account, CAN02_IGSID ) );
				$thread   = $chat->thread( (string) $identity->id, 1 );
				$ids[]    = $identity->id;
				qa07_check( $thread->id !== '' && $thread->identity_id === $identity->id, 'hilo propio para ' . $channel . '/' . $account );
			}
			qa07_same( count( array_unique( $ids ) ), 4, 'cuenta, canal y IGSID: cuatro identidades distintas' );
			qa07_same( qa07_count( 'threads', "identity_id IN ('" . implode( "','", $ids ) . "')" ), 4, 'cuatro hilos distintos' );
			// Recuperar la identidad de Instagram otra vez devuelve la misma: no hay duplicados.
			qa07_same( $chat->identity( new Identity( 'instagram', CAN02_ACCOUNT, CAN02_IGSID ) )->id, $base, 'la misma cuenta y el mismo IGSID dan la misma identidad' );
			// Un IGSID nunca se deduce del nombre: el envío a un alias, un teléfono o la propia cuenta falla sin red.
			$spy     = new Can02Http();
			$adapter = can02_adapter( $spy );
			foreach ( array( '@maria_bsc', '+573001112233', 'maria bsc', CAN02_ACCOUNT, '', '12345678901234567890123456789012' ) as $bad ) {
				qa07_same( $adapter->send( CAN02_ACCOUNT, $bad, 'Hola' )->delivery, Delivery::Failed, 'destinatario inválido: ' . $bad );
			}
			qa07_same( $adapter->send( 'otra-cuenta-ig', CAN02_IGSID, 'Hola' )->delivery, Delivery::Failed, 'cuenta no configurada' );
			qa07_same( count( $spy->calls ), 0, 'ningún destinatario inválido llega a la red' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// Lote repetido o invertido: un turno. Eco, reacción y «visto» no responden, no piden revisión y no abren hilos.
	'can02_idempotencia_y_eco'   => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			$one = can02_batch( array( can02_dm( 'mid.IN.uno', 'Hola, ¿tienen el sérum?', 9 ) ) );
			$two = can02_batch( array( can02_dm( 'mid.IN.dos', '¿Cuánto cuesta?', 8 ), can02_dm( 'mid.IN.uno', 'Hola, ¿tienen el sérum?', 9 ) ) );
			qa07_same( can02_send_signed( $one )->status, 200, 'primer lote' );
			qa07_drain();
			$thread = can02_thread();
			qa07_same( array( can02_threads(), qa07_count( 'messages', "author='customer'" ), can02_turns() ), array( 1, 1, 1 ), 'un hilo, un mensaje y un turno' );
			foreach ( array( $one, $one, $one ) as $repeat ) {
				qa07_same( can02_send_signed( $repeat )->status, 200, 'lote repetido acusado' );
			}
			qa07_drain();
			qa07_same( array( can02_threads(), qa07_count( 'messages', "author='customer'" ), can02_turns() ), array( 1, 1, 1 ), 'el lote repetido no crea hilo, mensaje ni turno' );
			qa07_same( can02_send_signed( $two )->status, 200, 'lote con uno nuevo y uno repetido' );
			qa07_drain();
			qa07_same( qa07_count( 'messages', "author='customer'" ), 2, 'solo el mensaje nuevo se añade' );
			$settled = array( can02_threads(), can02_events(), qa07_count( 'messages' ), can02_turns() );
			qa07_same( can02_send_signed( $two )->status, 200, 'el lote invertido otra vez' );
			qa07_drain();
			qa07_same( array( can02_threads(), can02_events(), qa07_count( 'messages' ), can02_turns() ), $settled, 'repetir el lote no cambia nada' );
			$state0 = can02_state( $thread );

			// Eco de la aplicación nativa (a la persona del hilo y a otra que nunca escribió): ni respuesta, ni hilo, ni revisión.
			$echoes = can02_batch( array( can02_echo( 'mid.ECO.1' ), can02_echo( 'mid.ECO.2', CAN02_OTHER ) ) );
			qa07_same( can02_send_signed( $echoes )->status, 200, 'eco acusado' );
			qa07_same( can02_send_signed( $echoes )->status, 200, 'eco repetido acusado' );
			qa07_drain();
			qa07_same( array( can02_threads(), can02_identities(), qa07_count( 'messages' ), can02_turns(), can02_state( $thread ), count( $http->calls ), count( can02_parked() ) ), array( 1, 1, 2, 1, $state0, 0, 0 ), 'el eco no genera respuesta, hilo, mensaje, turno, salida ni acuse aparcado' );
			// Un eco que no sale de la cuenta no es un eco: no se acepta.
			$forged = can02_echo( 'mid.ECO.FALSO' );
			$forged['sender']['id'] = CAN02_OTHER;
			qa07_same( can02_send_signed( can02_batch( array( $forged ) ) )->status, 200, 'eco falso acusado' );
			qa07_drain();
			qa07_same( array( can02_identities(), qa07_count( 'messages' ) ), array( 1, 2 ), 'un eco con otro remitente no entra' );

			// Reacción y «visto»: hechos distintos de un mensaje.
			$react = can02_item( array( 'reaction' => array( 'mid' => 'mid.IN.uno', 'action' => 'react', 'reaction' => 'love' ) ) );
			$seen  = can02_item( array( 'read' => array( 'mid' => 'mid.OUT.9' ) ) );
			$ghost = can02_item( array( 'read' => array( 'mid' => 'mid.OUT.8' ) ), '17841400000099' );
			$batch = can02_batch( array( $react, $seen, $ghost ) );
			qa07_same( can02_send_signed( $batch )->status, 200, 'reacción y visto acusados' );
			qa07_same( can02_send_signed( $batch )->status, 200, 'reacción y visto repetidos' );
			qa07_drain();
			qa07_same( array( can02_threads(), can02_identities(), qa07_count( 'messages' ), can02_turns(), can02_state( $thread ), count( can02_outbound( $thread ) ) ), array( 1, 1, 2, 1, $state0, 0 ), 'reacción y visto no responden, no abren hilo ni piden revisión' );
			qa07_same( array( count( $GLOBALS['wpdb']->get_results( 'SELECT kind FROM `' . qa07_table( 'events' ) . "` WHERE kind='status.read'" ) ), count( can02_parked() ) ), array( 2, 2 ), 'cada visto se guarda una vez y, sin mensaje que lo reciba, se aparca como en WhatsApp' );
			qa07_same( count( $http->calls ), 0, 'recibir no envía nada' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// Adjuntos, historias, comentarios y mensajes no soportados: una persona los revisa; ninguna URL se guarda ni se abre.
	'can02_adjuntos_e_historias' => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			$attach = static fn( string $mid, string $type ): array => can02_item( array( 'message' => array( 'mid' => $mid, 'attachments' => array( array( 'type' => $type, 'payload' => array( 'url' => CAN02_URL ) ) ) ) ) );
			$cases  = array(
				'imagen'              => array( $attach( 'mid.IN.img', 'image' ), 'message.attachment', 'image' ),
				'audio'               => array( $attach( 'mid.IN.aud', 'audio' ), 'message.attachment', 'audio' ),
				'tipo desconocido'    => array( $attach( 'mid.IN.raro', 'drone' ), 'message.attachment', 'other' ),
				'mención en historia' => array( $attach( 'mid.IN.men', 'story_mention' ), 'story.mention', 'story_mention' ),
				'respuesta a historia' => array( can02_dm( 'mid.IN.his', '¿Precio?', 5, CAN02_IGSID, array( 'reply_to' => array( 'story' => array( 'id' => 'story1', 'url' => CAN02_URL ) ) ) ), 'story.reply', null ),
				'mensaje no soportado' => array( can02_item( array( 'message' => array( 'mid' => 'mid.IN.nos', 'is_unsupported' => true ) ) ), 'message.unsupported', null ),
			);
			// Lo que el adaptador conserva de cada uno: el tipo, nunca la URL.
			$parser = can02_adapter( new Can02Http() );
			foreach ( $cases as $label => [ $item, $kind, $type ] ) {
				$events = $parser->parse( json_decode( can02_batch( array( $item ) ), true ) );
				qa07_same( count( $events ), 1, 'un hecho: ' . $label );
				$event = $events[0];
				qa07_same( array( $event->kind, $event->opens_turn, $event->needs_review, $event->metadata['attachment_type'] ?? null ), array( $kind, false, true, $type ), 'clasificación: ' . $label );
				$encoded = EventCodec::encode( $event );
				qa07_check( ! str_contains( $encoded, 'cdn.example.test' ) && ! str_contains( $encoded, 'adjunto-secreto' ), 'la URL no se conserva: ' . $label );
				qa07_same( EventCodec::voice_ref( EventCodec::decode( $encoded ) ), null, 'no es una nota de voz con referencia: ' . $label );
			}
			// El mismo hecho, por el camino real: revisión de una persona, sin turno del asistente y sin tocar la red.
			$sender = 17841400000100;
			foreach ( $cases as $label => [ $item ] ) {
				++$sender;
				$item['sender']['id'] = (string) $sender;
				$turns                = can02_turns();
				qa07_same( can02_send_signed( can02_batch( array( $item ) ) )->status, 200, 'acusado: ' . $label );
				qa07_drain();
				qa07_same( can02_turns(), $turns, 'sin turno del asistente: ' . $label );
				qa07_check( 'bot' !== can02_state( can02_thread() ), 'pide revisión de una persona: ' . $label . ' (' . can02_state( can02_thread() ) . ')' );
				qa07_same( can02_send_signed( can02_batch( array( $item ) ) )->status, 200, 'repetido: ' . $label );
				qa07_drain();
			}
			qa07_same( array( can02_threads(), count( $http->calls ) ), array( 6, 0 ), 'un hilo por persona y ninguna petición: la URL del adjunto no se abre' );
			$stored = (string) $GLOBALS['wpdb']->get_var( 'SELECT GROUP_CONCAT(HEX(payload_cipher)) FROM `' . qa07_table( 'events' ) . '`' );
			qa07_check( ! str_contains( strtolower( $stored ), bin2hex( 'adjunto-secreto' ) ), 'la URL no está en el almacén de hechos' );

			// Comentario público: lo revisa una persona; el comentario propio y los campos que no son conversación no hacen nada.
			$comment = static fn( string $id, string $from, string $field = 'comments' ): array => array( 'field' => $field, 'value' => array( 'id' => $id, 'from' => array( 'id' => $from ), 'text' => '¿Envían a Cali?', 'media' => array( 'id' => 'media1' ), 'timestamp' => time() - 30 ) );
			$before  = array( can02_threads(), can02_identities() );
			qa07_same( can02_send_signed( can02_batch( array(), array( $comment( 'c.own', CAN02_ACCOUNT ), $comment( 'c.mention', CAN02_OTHER, 'mentions' ), $comment( 'c.media', CAN02_OTHER, 'media' ) ) ) )->status, 200, 'comentario propio y campos ajenos acusados' );
			qa07_drain();
			qa07_same( array( can02_threads(), can02_identities() ), $before, 'ni el comentario propio ni una mención o publicación abren hilo' );
			qa07_same( can02_send_signed( can02_batch( array(), array( $comment( 'c.1', '17841400000200' ) ) ) )->status, 200, 'comentario de otra persona' );
			qa07_drain();
			qa07_same( array( can02_threads(), can02_turns() ), array( 7, 0 ), 'el comentario abre su hilo sin turno del asistente' );
			qa07_check( 'bot' !== can02_state( can02_thread() ), 'el comentario lo revisa una persona' );
			qa07_same( count( $http->calls ), 0, 'ninguna respuesta pública ni privada salió sola' );

			// Un registro de Instagram con referencia de audio o tipo de adjunto malformado no se reconstruye.
			$bad = json_decode( EventCodec::encode( $parser->parse( json_decode( can02_batch( array( $attach( 'mid.IN.dec', 'image' ) ) ), true ) )[0] ), true );
			$bad['metadata']['audio_ref'] = 'https://cdn.example.test/a.mp3';
			foreach ( array( 'audio_ref de Instagram' => $bad, 'tipo con marcado' => array( 'metadata' => array( 'attachment_type' => '<img>' ) ) + $bad, 'nota de voz de Instagram' => array( 'kind' => 'message.audio' ) + $bad ) as $label => $payload ) {
				try {
					EventCodec::decode( (string) json_encode( $payload ) );
					qa07_check( false, 'se aceptó: ' . $label );
				} catch ( InvalidArgumentException $error ) {
					qa07_same( $error->getMessage(), 'invalid_event_payload', 'rechazado: ' . $label );
				}
			}
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// La respuesta sale por el transporte de Instagram con el IGSID del hilo, una sola vez, y los errores se clasifican.
	'can02_salida_y_errores'     => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			$asesora = QA07_USER['asesora'];
			$thread  = can02_open_thread( $asesora );
			qa07_ok( can02_reply( $thread, $asesora, 'Sí, tenemos el sérum. Te cuento.' ), 202, 'respuesta de la asesora' );
			Module::flush();
			qa07_drain();
			qa07_same( count( $http->calls ), 1, 'una sola petición de salida' );
			[ $url, $token, $payload ] = $http->calls[0];
			qa07_same( $url, 'https://graph.instagram.com/v22.0/' . CAN02_DEST . '/messages', 'host de Instagram, ID de la cuenta y versión fijada' );
			qa07_same( $token, CAN02_TOKEN, 'el token sale solo como argumento de cabecera' );
			qa07_check( ! str_contains( $url, CAN02_TOKEN ) && ! str_contains( (string) json_encode( $payload ), CAN02_TOKEN ), 'el token no va en la URL ni en el cuerpo' );
			qa07_same( $payload, array( 'recipient' => array( 'id' => CAN02_IGSID ), 'message' => array( 'text' => 'Sí, tenemos el sérum. Te cuento.' ) ), 'cuerpo: destinatario IGSID, sin etiqueta ni datos de WhatsApp' );
			$out = can02_outbound( $thread );
			qa07_same( array( count( $out ), $out[0]['delivery'], $out[0]['keyed'] ), array( 1, 'accepted', '1' ), 'un mensaje aceptado con el ID del proveedor guardado' );
			$job = can02_job( $out[0]['id'] );
			qa07_same( array( $job['state'], $job['attempts'] ), array( 'done', '1' ), 'trabajo hecho en un intento' );
			qa07_do( 'bsc_chat_job', $job['id'] );
			Module::flush();
			qa07_drain();
			qa07_same( count( $http->calls ), 1, 'reejecutar el trabajo no duplica la salida' );

			// Errores: 429 reintenta, 5xx y fallo de red quedan inciertos, 4xx de política es definitivo y visible.
			$fail = static fn( int $status, array $body = array() ): array => array( 'status' => $status, 'body' => $body );
			$send = static function ( string $text ) use ( $thread, $asesora ): array {
				$before = count( can02_outbound( $thread ) );
				qa07_ok( can02_reply( $thread, $asesora, $text ), 202, 'respuesta: ' . $text );
				Module::flush();
				qa07_drain();
				$out = can02_outbound( $thread );
				qa07_same( count( $out ), $before + 1, 'un mensaje nuevo' );
				return $out[ $before ];
			};
			$http->calls = array();
			$http->queue = array( $fail( 429 ), Can02Http::ok( 'mid.RETRY.1' ) );
			$m1  = $send( 'Mensaje con reintento' );
			$job = can02_job( $m1['id'] );
			qa07_same( array( $m1['delivery'], $job['state'], $job['attempts'] ), array( 'pending', 'pending', '1' ), '429: pendiente de reintento' );
			qa07_check( abs( (int) $job['wait'] - 30 ) <= 3, 'primera espera de 30 s: ' . $job['wait'] );
			$GLOBALS['wpdb']->query( 'UPDATE `' . qa07_table( 'jobs' ) . "` SET due_at=UTC_TIMESTAMP(6) - INTERVAL 5 SECOND WHERE id='{$job['id']}' AND state='pending'" );
			qa07_do( 'bsc_chat_job', $job['id'] );
			qa07_same( array( can02_outbound( $thread )[1]['delivery'], can02_outbound( $thread )[1]['keyed'], count( $http->calls ) ), array( 'accepted', '1', 2 ), 'al segundo intento sale una sola vez' );
			foreach ( array( '500 sin cuerpo' => $fail( 500 ), '502 con cuerpo' => $fail( 502, array( 'error' => array( 'code' => 1 ) ) ), 'timeout' => new RuntimeException( 'timeout' ), 'cuerpo ilegible' => array( 'status' => 200, 'body' => array() ) ) as $label => $outcome ) {
				$http->calls = array();
				$http->queue = array( $outcome, Can02Http::ok( 'mid.NUNCA' ) );
				$m   = $send( 'Mensaje incierto ' . $label );
				$job = can02_job( $m['id'] );
				qa07_same( array( $m['delivery'], $job['state'], count( $http->calls ) ), array( 'uncertain', 'uncertain', 1 ), 'incierto sin reenvío: ' . $label );
				qa07_do( 'bsc_chat_job', $job['id'] );
				Module::flush();
				qa07_drain();
				qa07_same( count( $http->calls ), 1, 'un incierto no se repite solo: ' . $label );
			}
			foreach ( array( 'ventana (código 10)' => array( 400, 10 ), 'token revocado' => array( 401, 190 ), 'sin permiso' => array( 403, 200 ), 'destinatario inválido' => array( 400, 100 ) ) as $label => $case ) {
				$http->calls = array();
				$http->queue = array( $fail( $case[0], array( 'error' => array( 'code' => $case[1] ) ) ), Can02Http::ok( 'mid.NUNCA2' ) );
				$m   = $send( 'Mensaje 4xx ' . $label );
				$job = can02_job( $m['id'] );
				qa07_same( array( $m['delivery'], $job['state'], count( $http->calls ) ), array( 'failed', 'failed', 1 ), '4xx sin reintento y visible como fallido: ' . $label );
			}

			// Un 4xx en la respuesta privada o la etiqueta no cambia nada de lo anterior; la respuesta de Graph a otro destinatario no se acepta.
			$http->calls = array();
			$http->queue = array( Can02Http::ok( 'mid.OTRO', CAN02_OTHER ) );
			qa07_same( $send( 'Respuesta que nombra a otra persona' )['delivery'], 'uncertain', 'si Graph responde por otro IGSID no se da por enviado' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// Con la ventana de 24 h vencida el servidor rechaza el texto libre y conserva la nota; sin ampliación no sale nada.
	'can02_ventana_y_pausa'      => static function (): void {
		[ $http, $saved ] = can02_up( array(), false );
		try {
			$asesora = QA07_USER['asesora'];
			$thread  = can02_open_thread( $asesora );
			$last    = can02_last_inbound( $thread );
			// Canal en pausa (así arranca): el mensaje se cancela y no sale.
			qa07_ok( can02_reply( $thread, $asesora, 'Con el canal en pausa' ), 202, 'respuesta aceptada para envío' );
			Module::flush();
			qa07_drain();
			qa07_same( array( can02_outbound( $thread )[0]['delivery'], count( $http->calls ) ), array( 'cancelled', 0 ), 'pausa: cancelado y sin petición' );
			$GLOBALS['can02_was_paused'] = can02_pause( false );
			// Ventana abierta: la proyección lo dice y el envío sale.
			can02_clock( $last, 86399 );
			$view = qa07_ok( qa07_call( array( 'operation' => 'Inbox_get', 'method' => 'GET', 'path' => '/threads/{thread_id}' ), $asesora, 'valid', null, array(), array( 'thread_id' => $thread ), true ), 200, 'lectura del hilo' );
			qa07_same( array( $view['window']['state'], $view['window']['can_send'] ), array( 'open', 'text' ), 'a un segundo del vencimiento sigue abierta' );
			qa07_ok( can02_reply( $thread, $asesora, 'Dentro de la ventana' ), 202, 'respuesta dentro de la ventana' );
			Module::flush();
			qa07_drain();
			qa07_same( count( $http->calls ), 1, 'dentro de la ventana sale' );
			// Ventana vencida: 422, nada guardado ni encolado, y la nota interna sigue permitida.
			can02_clock( $last, 86400 );
			$view = qa07_ok( qa07_call( array( 'operation' => 'Inbox_get', 'method' => 'GET', 'path' => '/threads/{thread_id}' ), $asesora, 'valid', null, array(), array( 'thread_id' => $thread ), true ), 200, 'lectura del hilo' );
			qa07_same( array( $view['window']['state'], $view['window']['can_send'], $view['window']['reason'] ), array( 'closed', 'none', 'window_closed' ), 'Instagram sin plantillas: ventana cerrada sin salida' );
			$agent = qa07_count( 'messages', "thread_id='{$thread}' AND author='agent'" );
			qa07_error( can02_reply( $thread, $asesora, 'Fuera de ventana' ), 'window_closed', 422, 'texto libre con la ventana vencida' );
			qa07_same( array( qa07_count( 'messages', "thread_id='{$thread}' AND author='agent'" ), count( $http->calls ) ), array( $agent, 1 ), 'no se guarda ni sale nada' );
			qa07_note( $thread, $asesora, 'Nota con la ventana vencida' );
			qa07_same( qa07_count( 'messages', "thread_id='{$thread}' AND kind='note'" ), 1, 'la nota se conserva' );
			// Un mensaje nuevo de la persona reabre la ventana.
			Module::override( 'clock', null );
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.vuelve', 'Sigo interesada', 2 ) ) ) )->status, 200, 'la persona vuelve a escribir' );
			qa07_drain();
			qa07_ok( can02_reply( $thread, $asesora, 'Ya puedo responder' ), 202, 'respuesta tras reabrir' );
			Module::flush();
			qa07_drain();
			qa07_same( count( $http->calls ), 2, 'con la ventana reabierta sale otra vez' );
			// Sin la ampliación de agente humano habilitada, ni siquiera una persona envía tras las 24 h: nada lleva etiqueta.
			qa07_same( array_filter( array_column( $http->calls, 2 ), static fn( array $payload ): bool => isset( $payload['tag'] ) || isset( $payload['messaging_type'] ) ), array(), 'ninguna petición lleva etiqueta' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// La etiqueta HUMAN_AGENT y la respuesta privada, contra el adaptador con un transporte falso. No están conectadas al flujo de entrega.
	'can02_etiqueta_y_privada'   => static function (): void {
		$now  = new DateTimeImmutable( '2026-03-10 12:00:00', new DateTimeZone( 'UTC' ) );
		$last = static fn( int $ago ): DateTimeImmutable => $now->modify( '-' . $ago . ' seconds' );
		$http = new Can02Http();
		// Apagada por omisión: ni una persona envía con la etiqueta.
		$off = can02_adapter( $http, 0, $now );
		qa07_same( $off->send_human_agent( 'agent', CAN02_ACCOUNT, CAN02_IGSID, 'Hola', $last( 90000 ), $now )->delivery, Delivery::Failed, 'sin política no hay etiqueta' );
		qa07_same( count( $http->calls ), 0, 'apagada: sin petición' );
		try {
			can02_adapter( $http, 604801, $now );
			qa07_check( false, 'se aceptó una ampliación de más de siete días' );
		} catch ( InvalidArgumentException $error ) {
			qa07_same( $error->getMessage(), 'invalid_configuration', 'más de siete días no se admite' );
		}
		$on = can02_adapter( $http, 604800, $now );
		foreach ( array( 'bot', 'system', 'campaign', '' ) as $author ) {
			qa07_same( $on->send_human_agent( $author, CAN02_ACCOUNT, CAN02_IGSID, 'Hola', $last( 90000 ), $now )->delivery, Delivery::Failed, 'solo una persona usa la etiqueta: ' . $author );
		}
		qa07_same( $on->send_human_agent( 'agent', CAN02_ACCOUNT, CAN02_IGSID, 'Hola', $last( 604800 ), $now )->delivery, Delivery::Failed, 'a los siete días ya no' );
		qa07_same( $on->send_human_agent( 'agent', CAN02_ACCOUNT, CAN02_IGSID, 'Hola', $now->modify( '+60 seconds' ), $now )->delivery, Delivery::Failed, 'un mensaje de la persona en el futuro no cuenta' );
		qa07_same( $on->send_human_agent( 'agent', CAN02_ACCOUNT, '@alias', 'Hola', $last( 90000 ), $now )->delivery, Delivery::Failed, 'un alias no es destinatario' );
		qa07_same( count( $http->calls ), 0, 'ningún rechazo llega a la red' );
		$http->queue[] = Can02Http::ok( 'mid.HA.1' );
		$sent = $on->send_human_agent( 'agent', CAN02_ACCOUNT, CAN02_IGSID, 'Te escribo con el detalle.', $last( 90000 ), $now );
		qa07_same( array( $sent->delivery, $sent->remote_id ), array( Delivery::Sent, 'mid.HA.1' ), 'una persona dentro de los siete días: sale' );
		qa07_same( $http->calls[0][2], array( 'recipient' => array( 'id' => CAN02_IGSID ), 'message' => array( 'text' => 'Te escribo con el detalle.' ), 'messaging_type' => 'MESSAGE_TAG', 'tag' => 'HUMAN_AGENT' ), 'cuerpo con la etiqueta' );
		$http->queue[] = array( 'status' => 502, 'body' => array() );
		qa07_same( $on->send_human_agent( 'agent', CAN02_ACCOUNT, CAN02_IGSID, 'Otra vez', $last( 90000 ), $now )->delivery, Delivery::Uncertain, 'un 5xx con etiqueta también es incierto' );

		// Respuesta privada: un comentario de otra persona, una sola vez, dentro de siete días.
		$comment = static function ( string $id, int $ago, string $from = CAN02_OTHER ) use ( $now ): ChannelEvent {
			$events = can02_adapter( new Can02Http(), 0, $now )->parse( json_decode( can02_batch( array(), array( array( 'field' => 'comments', 'value' => array( 'id' => $id, 'from' => array( 'id' => $from ), 'text' => '¿Envían a Cali?', 'timestamp' => $now->getTimestamp() - $ago ) ) ) ), true ) );
			qa07_same( count( $events ), 1, 'comentario normalizado' );
			return $events[0];
		};
		$http->calls = array();
		$fresh       = $comment( 'c.fresh', 3600 );
		$http->queue[] = Can02Http::ok( 'mid.PR.1', CAN02_OTHER );
		$private     = $off->send_private_reply( $fresh, 'Hola, sí enviamos a Cali.', $now );
		qa07_same( array( $private->delivery, $private->remote_id ), array( Delivery::Sent, 'mid.PR.1' ), 'respuesta privada elegible' );
		qa07_same( $http->calls[0][0], 'https://graph.instagram.com/v22.0/' . CAN02_DEST . '/messages', 'mismo punto de salida de la cuenta' );
		qa07_same( $http->calls[0][2], array( 'recipient' => array( 'comment_id' => 'c.fresh' ), 'message' => array( 'text' => 'Hola, sí enviamos a Cali.' ) ), 'el destinatario es el comentario, no un alias' );
		$http->calls = array();
		qa07_same( array( $off->private_reply_open( $comment( 'c.edge', 604799 ), $now ), $off->private_reply_open( $comment( 'c.old', 604800 ), $now ), $off->private_reply_open( new ChannelEvent( new \BSC\Chat\Application\Data\InboundEvent( 'instagram', CAN02_ACCOUNT, CAN02_OTHER, 'c.future', 'c.future', $now->modify( '+60 seconds' ) ), 'comment' ), $now ) ), array( true, false, false ), 'siete días exactos: dentro hasta el último segundo' );
		qa07_same( $off->send_private_reply( $comment( 'c.old', 700000 ), 'Tarde', $now )->delivery, Delivery::Failed, 'fuera de plazo falla' );
		$own = can02_adapter( new Can02Http(), 0, $now )->parse( json_decode( can02_batch( array(), array( array( 'field' => 'comments', 'value' => array( 'id' => 'c.own', 'from' => array( 'id' => CAN02_ACCOUNT ), 'text' => 'Gracias', 'timestamp' => $now->getTimestamp() - 60 ) ) ) ), true ) )[0];
		qa07_same( array( $own->kind, $off->send_private_reply( $own, 'A mí misma', $now )->delivery ), array( 'comment.echo', Delivery::Failed ), 'el comentario propio no se contesta' );
		try {
			can02_adapter( new Can02Http(), 0, $now )->parse( json_decode( can02_batch( array( can02_dm( 'mid.IN.x', 'Hola', 5 ) ) ), true ) );
			qa07_check( false, 'un mensaje con marca futura debe hacer fallar el lote' );
		} catch ( InvalidArgumentException $error ) {
			qa07_same( $error->getMessage(), 'invalid_timestamp', 'con el reloj fijo en 2026-03 un mensaje de hoy es futuro: el lote falla y Meta lo repite' );
		}
		qa07_same( count( $http->calls ), 0, 'ningún rechazo llega a la red' );
		$http->queue[] = array( 'status' => 400, 'body' => array( 'error' => array( 'code' => 10 ) ) );
		qa07_same( $off->send_private_reply( $comment( 'c.dos', 60 ), 'Segunda', $now )->delivery, Delivery::Failed, 'si Meta rechaza la segunda respuesta privada, queda fallida sin reintento' );
		++$GLOBALS['can02_passed'];
	},

	// Recepción interrumpida: el lote guardado y no procesado se completa una sola vez, aunque Meta lo reenvíe.
	'can02_interrupcion'         => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			$raw = can02_batch( array( can02_dm( 'mid.IN.corte', 'Hola', 6 ), can02_dm( 'mid.IN.corte2', 'Sigo aquí', 4 ) ) );
			qa07_same( can02_send_signed( $raw )->status, 200, 'lote acusado tras guardarlo' );
			$pending = qa07_count( 'jobs', "kind='meta_ingest_instagram' AND state='pending'" );
			qa07_same( array( can02_threads(), $pending ), array( 0, 2 ), 'guardado y sin procesar' );
			$GLOBALS['queue'] = array();
			qa07_same( can02_send_signed( $raw )->status, 200, 'reenvío del lote' );
			qa07_same( qa07_count( 'jobs', "kind='meta_ingest_instagram'" ), 2, 'el reenvío no añade trabajos' );
			Module::flush();
			qa07_drain();
			qa07_same( array( can02_threads(), qa07_count( 'messages', "author='customer'" ), qa07_count( 'jobs', "kind='meta_ingest_instagram' AND state='done'" ) ), array( 1, 2, 2 ), 'un hilo, dos mensajes, dos trabajos hechos' );
			qa07_same( can02_send_signed( $raw )->status, 200, 'reenvío tras procesar' );
			Module::flush();
			qa07_drain();
			qa07_same( array( can02_threads(), qa07_count( 'messages', "author='customer'" ) ), array( 1, 2 ), 'nada se duplica después' );
			qa07_same( count( $http->calls ), 0, 'recibir no envía nada' );

			// Un reloj adelantado no hace perder el mensaje: el lote falla (Meta lo repite) y no guarda nada a medias.
			$before = can02_events();
			$future = can02_batch( array( can02_dm( 'mid.IN.futuro', 'Hola desde el futuro', -3600 ) ) );
			$bad    = can02_send_signed( $future );
			qa07_same( array( $bad->status, $bad->data, can02_events() ), array( 400, array( 'code' => 'invalid_batch' ), $before ), 'marca de tiempo futura: se rechaza el lote entero y Meta lo repite' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// El cliente de producción acepta el host de Instagram, manda el token solo en la cabecera y rechaza destinos ajenos. Sin red.
	'can02_cliente_graph'        => static function (): void {
		$seen  = array();
		$reply = array( 'response' => array( 'code' => 200 ), 'body' => '{"recipient_id":"' . CAN02_IGSID . '","message_id":"mid.X"}' );
		$http  = new \BSC\Chat\Infrastructure\Meta\GraphHttp(
			static function ( string $url, array $args ) use ( &$seen, &$reply ): mixed {
				$seen[] = array( $url, $args );
				return $reply;
			}
		);
		$url = 'https://graph.instagram.com/v22.0/' . CAN02_DEST . '/messages';
		$out = $http( $url, CAN02_TOKEN, array( 'recipient' => array( 'id' => CAN02_IGSID ), 'message' => array( 'text' => 'Hola, ¿qué tal?' ) ) );
		qa07_same( array( $out['status'], $out['body']['message_id'] ), array( 200, 'mid.X' ), 'respuesta decodificada' );
		qa07_same( $seen[0][1]['headers']['Authorization'], 'Bearer ' . CAN02_TOKEN, 'token en la cabecera' );
		qa07_check( ! str_contains( $seen[0][0], CAN02_TOKEN ) && ! str_contains( $seen[0][1]['body'], CAN02_TOKEN ), 'token fuera de la URL y del cuerpo' );
		qa07_same( array( $seen[0][1]['redirection'], $seen[0][1]['sslverify'] ), array( 0, true ), 'sin redirecciones y con TLS' );
		foreach ( array( 'http://graph.instagram.com/v22.0/1/messages', 'https://graph.instagram.com.evil.test/v22.0/1/messages', 'https://evil.test/https://graph.instagram.com/v22.0/1/messages', 'https://graph.instagram.com/v22.0/1/messages?access_token=x', 'https://graph.instagram.com/v22.0/@cuenta/messages', CAN02_URL ) as $bad ) {
			try {
				$http( $bad, CAN02_TOKEN, array() );
				qa07_check( false, 'URL aceptada: ' . $bad );
			} catch ( InvalidArgumentException $error ) {
				qa07_same( $error->getMessage(), 'invalid_graph_request', 'URL rechazada: ' . $bad );
			}
		}
		qa07_same( count( $seen ), 1, 'ninguna URL ajena llegó al envío' );
		$reply = array( 'response' => array( 'code' => 200 ), 'body' => 'no es json' );
		qa07_same( $http( $url, CAN02_TOKEN, array() ), array( 'status' => 200, 'body' => array() ), 'un cuerpo ilegible no demuestra nada: lo clasificará el transporte' );
		$boom = new \BSC\Chat\Infrastructure\Meta\GraphHttp( static fn(): mixed => throw new RuntimeException( 'timeout' ) );
		try {
			$boom( $url, CAN02_TOKEN, array() );
			qa07_check( false, 'un fallo de red debe lanzar' );
		} catch ( RuntimeException $error ) {
			qa07_same( $error->getMessage(), 'timeout', 'el fallo de red sube para quedar incierto' );
		}
		++$GLOBALS['can02_passed'];
	},

	// La asesora ve por qué la llamaron: tipo, texto si lo hay y una nota, nunca la URL del medio.
	'can02_entradas_visibles'    => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			$attach  = static fn( string $mid, string $type ): array => can02_item( array( 'message' => array( 'mid' => $mid, 'attachments' => array( array( 'type' => $type, 'payload' => array( 'url' => CAN02_URL ) ) ) ) ) );
			$comment = static fn( string $id, string $from ): array => array( 'field' => 'comments', 'value' => array( 'id' => $id, 'from' => array( 'id' => $from ), 'text' => '¿Envían a Cali?', 'timestamp' => time() - 30 ) );
			$cases   = array(
				'imagen'               => array( $attach( 'mid.V.img', 'image' ), null, array( 'unsupported', 'Imagen.' ) ),
				'video'                => array( $attach( 'mid.V.vid', 'video' ), null, array( 'unsupported', 'Video.' ) ),
				'adjunto desconocido'  => array( $attach( 'mid.V.raro', 'drone' ), null, array( 'unsupported', 'Adjunto.' ) ),
				'mención en historia'  => array( $attach( 'mid.V.men', 'story_mention' ), null, array( 'unsupported', 'Mención en historia.' ) ),
				'respuesta a historia' => array( can02_dm( 'mid.V.his', '¿Precio del tónico?', 5, CAN02_IGSID, array( 'reply_to' => array( 'story' => array( 'id' => 'story1' ) ) ) ), null, array( 'text', 'Respuesta a una historia. «¿Precio del tónico?»' ) ),
				'no soportado'         => array( can02_item( array( 'message' => array( 'mid' => 'mid.V.nos', 'is_unsupported' => true ) ) ), null, array( 'unsupported', 'Mensaje de un tipo que Instagram no entrega.' ) ),
				'comentario'           => array( null, $comment( 'c.v.1', CAN02_IGSID ), array( 'text', 'Comentario público. «¿Envían a Cali?»' ) ),
			);
			$sender  = 17841400000400;
			foreach ( $cases as $label => [ $item, $change, $expect ] ) {
				++$sender;
				if ( null !== $item ) {
					$item['sender']['id'] = (string) $sender;
					$raw                  = can02_batch( array( $item ) );
				} else {
					$change['value']['from']['id'] = (string) $sender;
					$raw                           = can02_batch( array(), array( $change ) );
				}
				qa07_same( can02_send_signed( $raw )->status, 200, 'acusado: ' . $label );
				qa07_drain();
				$thread  = can02_thread();
				$entries = can02_customer_entries( $thread );
				qa07_same( count( $entries ), 1, 'una entrada visible: ' . $label );
				qa07_same( $entries[0][0], $expect[0], 'tipo de la entrada: ' . $label );
				qa07_check( str_starts_with( $entries[0][1], $expect[1] ), 'cuerpo «' . $entries[0][1] . '»: ' . $label );
				qa07_check( ! str_contains( $entries[0][1], 'cdn.example.test' ) && ! str_contains( $entries[0][1], 'http' ), 'sin URL de medios: ' . $label );
				if ( 'unsupported' === $expect[0] ) {
					qa07_check( str_contains( $entries[0][1], 'Ábrelo en Instagram' ), 'con nota para abrirlo en Instagram: ' . $label );
				}
				// Repetir el hecho no añade otra entrada.
				qa07_same( can02_send_signed( $raw )->status, 200, 'repetido: ' . $label );
				qa07_drain();
				qa07_same( count( can02_customer_entries( $thread ) ), 1, 'el hecho repetido no duplica la entrada: ' . $label );
				qa07_check( 'bot' !== can02_state( $thread ), 'sigue pidiendo revisión: ' . $label );
			}
			qa07_same( count( $http->calls ), 0, 'ninguna petición: ningún medio se abrió' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// Una asesora responde 30 h después: con la opción apagada se rechaza; encendida sale con la etiqueta, hasta 7 días y solo una persona.
	'can02_agente_humano_30h'    => static function (): void {
		foreach ( array( false, true ) as $on ) {
			qa07_reset();
			[ $http, $saved ] = can02_up( $on ? array( 'human_agent_seconds' => 604800 ) : array() );
			$name = $on ? 'opción encendida' : 'opción apagada';
			try {
				$asesora = QA07_USER['asesora'];
				$thread  = can02_open_thread( $asesora );
				$last    = can02_last_inbound( $thread );
				$view    = static fn(): array => qa07_ok( qa07_call( array( 'operation' => 'Inbox_get', 'method' => 'GET', 'path' => '/threads/{thread_id}' ), $asesora, 'valid', null, array(), array( 'thread_id' => $thread ), true ), 200, 'lectura del hilo' )['window'];
				// Dentro de las 24 h: texto normal, sin etiqueta, con la opción como esté.
				can02_clock( $last, 82800 );
				qa07_same( array( $view()['state'], $view()['reason'] ), array( 'open', 'window_open' ), 'a 23 h: ventana ordinaria (' . $name . ')' );
				qa07_ok( can02_reply( $thread, $asesora, 'Dentro de las 24 h' ), 202, 'respuesta a 23 h' );
				Module::flush();
				qa07_drain();
				qa07_same( array( count( $http->calls ), isset( $http->calls[0][2]['tag'] ), isset( $http->calls[0][2]['messaging_type'] ) ), array( 1, false, false ), 'a 23 h sale sin etiqueta (' . $name . ')' );
				// A las 30 h.
				can02_clock( $last, 108000 );
				$window = $view();
				$bot_window = Module::thread_windows( array( $thread => 'instagram' ), false )[ $thread ];
				qa07_same( $bot_window['state'], 'closed', 'a 30 h el bot no hereda el permiso de la asesora' );
				if ( $on ) {
					qa07_same( array( $window['state'], $window['can_send'], $window['reason'] ), array( 'open', 'text', 'human_agent' ), 'a 30 h el servidor ofrece la respuesta de agente humano' );
					qa07_ok( can02_reply( $thread, $asesora, 'Te escribo con el detalle.' ), 202, 'respuesta a 30 h' );
					Module::flush();
					qa07_drain();
					qa07_same( count( $http->calls ), 2, 'sale una petición más' );
					qa07_same( $http->calls[1][0], 'https://graph.instagram.com/v22.0/' . CAN02_DEST . '/messages', 'mismo punto de salida de la cuenta' );
					qa07_same( $http->calls[1][2], array( 'recipient' => array( 'id' => CAN02_IGSID ), 'message' => array( 'text' => 'Te escribo con el detalle.' ), 'messaging_type' => 'MESSAGE_TAG', 'tag' => 'HUMAN_AGENT' ), 'cuerpo con la etiqueta' );
					$out = can02_outbound( $thread );
					qa07_same( array( $out[1]['delivery'], $out[1]['keyed'] ), array( 'accepted', '1' ), 'aceptado con el ID del proveedor' );
					// A los 7 días ya no.
					can02_clock( $last, 604800 );
					qa07_same( $view()['state'], 'closed', 'a 7 días la ventana vuelve a cerrar' );
					qa07_error( can02_reply( $thread, $asesora, 'Muy tarde' ), 'window_closed', 422, 'a 7 días' );
					qa07_same( count( $http->calls ), 2, 'nada más sale' );
				} else {
					qa07_same( array( $window['state'], $window['can_send'], $window['reason'] ), array( 'closed', 'none', 'window_closed' ), 'a 30 h sin la opción la ventana está cerrada' );
					qa07_error( can02_reply( $thread, $asesora, 'Fuera de las 24 h' ), 'window_closed', 422, 'a 30 h sin opción' );
					qa07_same( count( $http->calls ), 1, 'no sale nada más' );
				}
			} finally {
				can02_down( $saved );
			}
		}
		// La política por sí sola: solo una persona, solo Instagram, solo servicio, solo hasta 7 días y solo con la opción.
		require_once dirname( __DIR__ ) . '/Fakes/FixedClock.php';
		$now    = new DateTimeImmutable( '2026-03-10 12:00:00', new DateTimeZone( 'UTC' ) );
		$clock  = new \BSC\Chat\Tests\Fakes\FixedClock( $now );
		$rule   = static fn( int $seconds ): array => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array(), 'human_agent_seconds' => $seconds );
		$decide = static function ( int $seconds, string $purpose, bool $human, int $ago, ?string $template = null, string $channel = 'instagram' ) use ( $clock, $rule, $now ): array {
			$account = 'instagram' === $channel ? CAN02_ACCOUNT : 'wa-1';
			$policy  = new \BSC\Chat\Infrastructure\Meta\ChannelPolicy( $clock, array( 'instagram' => array( CAN02_ACCOUNT => $rule( $seconds ) ), 'whatsapp' => array( 'wa-1' => $rule( $seconds ) ) ) );
			$grant   = array( 'channel' => $channel, 'account' => $account, 'sender' => CAN02_IGSID, 'purpose' => $purpose, 'granted' => true, 'human' => $human );
			$events  = array( array( 'event' => new \BSC\Chat\Application\Data\InboundEvent( $channel, $account, CAN02_IGSID, 'e1', 'm1', $now->modify( '-' . $ago . ' seconds' ) ), 'kind' => 'message.text', 'echo' => false, 'private' => true ) );
			return $policy->decide( $channel, $account, CAN02_IGSID, $purpose, $template, $grant, $events );
		};
		qa07_same( $decide( 604800, 'service', true, 108000 )['reason'], 'human_agent', 'persona, 30 h, opción encendida: permitido' );
		qa07_same( $decide( 604800, 'service', true, 604799 )['reason'], 'human_agent', 'persona, un segundo antes de los 7 días: permitido' );
		foreach ( array(
			'respuesta del bot o del sistema' => array( $decide( 604800, 'service', false, 108000 ), 'window_closed' ),
			'opción apagada (0 s)'            => array( $decide( 0, 'service', true, 108000 ), 'window_closed' ),
			'pedido'                          => array( $decide( 604800, 'order', true, 108000 ), 'window_closed' ),
			'campaña'                         => array( $decide( 604800, 'marketing', true, 108000 ), 'window_closed' ),
			'con plantilla'                   => array( $decide( 604800, 'service', true, 108000, 'plantilla' ), 'template_not_approved' ),
			'siete días exactos'              => array( $decide( 604800, 'service', true, 604800 ), 'window_closed' ),
			'ampliación mayor que siete días' => array( $decide( 700000, 'service', true, 650000 ), 'window_closed' ),
			'WhatsApp'                        => array( $decide( 604800, 'service', true, 108000, null, 'whatsapp' ), 'window_closed' ),
		) as $label => [ $decision, $reason ] ) {
			qa07_same( array( $decision['allowed'], $decision['reason'] ), array( false, $reason ), 'bloqueado: ' . $label );
		}
		++$GLOBALS['can02_passed'];
	},

	// Respuesta privada a un comentario: una persona, una sola vez, durante siete días, sin la opción de agente humano.
	'can02_respuesta_privada'    => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			$asesora = QA07_USER['asesora'];
			$comment = static fn( string $id, string $from ): array => array( 'field' => 'comments', 'value' => array( 'id' => $id, 'from' => array( 'id' => $from ), 'text' => '¿Envían a Cali?', 'timestamp' => time() - 30 ) );
			qa07_same( can02_send_signed( can02_batch( array(), array( $comment( 'c.pr.1', CAN02_OTHER ) ) ) )->status, 200, 'comentario' );
			qa07_drain();
			$thread = can02_thread();
			can02_claim( $thread, $asesora );
			$view = static fn( string $id ): array => qa07_ok( qa07_call( array( 'operation' => 'Inbox_get', 'method' => 'GET', 'path' => '/threads/{thread_id}' ), $asesora, 'valid', null, array(), array( 'thread_id' => $id ), true ), 200, 'lectura del hilo' )['window'];
			qa07_same( array( $view( $thread )['state'], $view( $thread )['can_send'], $view( $thread )['reason'] ), array( 'open', 'text', 'private_reply' ), 'el servidor ofrece la respuesta privada' );
			$http->queue[] = Can02Http::ok( 'mid.PR.1', CAN02_OTHER );
			qa07_ok( can02_reply( $thread, $asesora, 'Hola, sí enviamos a Cali.' ), 202, 'respuesta privada' );
			Module::flush();
			qa07_drain();
			qa07_same( count( $http->calls ), 1, 'una sola petición' );
			qa07_same( $http->calls[0][0], 'https://graph.instagram.com/v22.0/' . CAN02_DEST . '/messages', 'punto de salida de la cuenta' );
			qa07_same( $http->calls[0][2], array( 'recipient' => array( 'comment_id' => 'c.pr.1' ), 'message' => array( 'text' => 'Hola, sí enviamos a Cali.' ) ), 'el destinatario es el comentario' );
			$out = can02_outbound( $thread );
			qa07_same( array( count( $out ), $out[0]['delivery'], $out[0]['keyed'] ), array( 1, 'accepted', '1' ), 'aceptada con el ID del proveedor' );
			// Meta admite una sola: la segunda se rechaza en el servidor sin llegar a la red.
			qa07_same( $view( $thread )['state'], 'closed', 'contestado el comentario, la ventana vuelve a cerrar' );
			qa07_error( can02_reply( $thread, $asesora, 'Otra más' ), 'window_closed', 422, 'segunda respuesta privada' );
			qa07_same( count( $http->calls ), 1, 'la segunda no sale' );
			// Si la persona contesta por mensaje directo, la conversación sigue por la ventana ordinaria.
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.PR.dm', 'Gracias, ¿cuánto cuesta el envío?', 2, CAN02_OTHER ) ) ) )->status, 200, 'la persona escribe' );
			qa07_drain();
			qa07_ok( can02_reply( $thread, $asesora, 'Cuesta lo mismo que en Bogotá.' ), 202, 'respuesta normal' );
			Module::flush();
			qa07_drain();
			qa07_same( array( count( $http->calls ), $http->calls[1][2] ), array( 2, array( 'recipient' => array( 'id' => CAN02_OTHER ), 'message' => array( 'text' => 'Cuesta lo mismo que en Bogotá.' ) ) ), 'después sale como mensaje directo al IGSID' );
			// Un comentario de hace más de siete días ya no admite respuesta privada.
			qa07_same( can02_send_signed( can02_batch( array(), array( $comment( 'c.pr.2', '17841400000300' ) ) ) )->status, 200, 'otro comentario' );
			qa07_drain();
			$old = can02_thread();
			can02_claim( $old, $asesora );
			can02_clock( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), 8 * 86400 );
			qa07_error( can02_reply( $old, $asesora, 'Tarde' ), 'window_closed', 422, 'a más de siete días' );
			qa07_same( count( $http->calls ), 2, 'nada más sale' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// «Visto» se aplica como en WhatsApp (sin retroceder ni duplicar) y el eco confirma por mid o por texto un envío incierto.
	'can02_acuses_y_eco'         => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			$asesora = QA07_USER['asesora'];
			$thread  = can02_open_thread( $asesora );
			$send    = static function ( string $text ) use ( $thread, $asesora ): void {
				qa07_ok( can02_reply( $thread, $asesora, $text ), 202, 'respuesta: ' . $text );
				Module::flush();
				qa07_drain();
			};
			$state   = static function ( int $i ) use ( $thread ): array {
				$out = can02_outbound( $thread );
				return array( $out[ $i ]['delivery'], $out[ $i ]['keyed'] );
			};
			$post    = static function ( array $items ): void {
				qa07_same( can02_send_signed( can02_batch( $items ) )->status, 200, 'acuse' );
				qa07_drain();
			};
			$seen    = static fn( string $mid, int $ago = 2 ): array => can02_item( array( 'read' => array( 'mid' => $mid ) ), CAN02_IGSID, $ago );
			$send( 'Primero' );
			qa07_same( $state( 0 ), array( 'accepted', '1' ), 'enviado y aceptado (mid.OUT.1)' );
			$post( array( $seen( 'mid.OUT.1' ) ) );
			qa07_same( $state( 0 ), array( 'read', '1' ), 'visto: leído' );
			$events = can02_events();
			$post( array( $seen( 'mid.OUT.1', 1 ) ) );
			qa07_same( can02_events(), $events, 'un visto repetido no se guarda otra vez' );
			// El eco del mismo mensaje no retrocede el estado.
			$post( array( can02_echo( 'mid.OUT.1', CAN02_IGSID, 1, 'Primero' ) ) );
			qa07_same( $state( 0 ), array( 'read', '1' ), 'el eco de un mensaje ya leído no retrocede' );
			// Un visto que llega antes de que el envío guarde su mid se aparca y se aplica después.
			$post( array( $seen( 'mid.OUT.2', 1 ) ) );
			qa07_same( count( can02_parked() ), 1, 'el visto sin mensaje queda aparcado' );
			$http->queue[] = Can02Http::ok( 'mid.OUT.2' );
			$send( 'Segundo' );
			qa07_same( array( $state( 1 ), count( can02_parked() ) ), array( array( 'read', '1' ), 0 ), 'el visto aparcado se aplica al guardarse el mid' );

			// Envío incierto: el eco con el mismo texto lo confirma, una sola vez y sin reenviar.
			$http->calls = array();
			$http->queue = array( new RuntimeException( 'timeout' ) );
			$send( 'Texto incierto' );
			qa07_same( array( $state( 2 ), count( $http->calls ) ), array( array( 'uncertain', '0' ), 1 ), 'el tiempo agotado deja el envío incierto' );
			$post( array( can02_echo( 'mid.ECO.otro', CAN02_IGSID, 2, 'Una respuesta desde la aplicación nativa' ) ) );
			qa07_same( array( $state( 2 ), count( can02_parked() ) ), array( array( 'uncertain', '0' ), 0 ), 'un eco con otro texto (la aplicación nativa) no confirma nada ni se aparca' );
			$post( array( can02_echo( 'mid.ECO.U', CAN02_IGSID, 1, 'Texto incierto' ) ) );
			qa07_same( $state( 2 ), array( 'accepted', '1' ), 'el eco con el mismo texto confirma el envío y le da su mid' );
			$post( array( $seen( 'mid.ECO.U', 0 ) ) );
			qa07_same( $state( 2 ), array( 'read', '1' ), 'y los acuses siguientes ya se aplican por ese mid' );
			qa07_same( count( $http->calls ), 1, 'conciliar no envía nada' );
			// Dos envíos inciertos con el mismo texto: el eco no adivina cuál es.
			$http->queue = array( new RuntimeException( 'timeout' ), new RuntimeException( 'timeout' ) );
			$send( 'Mismo texto' );
			$send( 'Mismo texto' );
			$post( array( can02_echo( 'mid.ECO.AMB', CAN02_IGSID, 1, 'Mismo texto' ) ) );
			qa07_same( array( $state( 3 ), $state( 4 ) ), array( array( 'uncertain', '0' ), array( 'uncertain', '0' ) ), 'un eco ambiguo no confirma ninguno' );
			qa07_same( count( $http->calls ), 3, 'nada se reenvió' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// Las credenciales de Instagram son propias, con respaldo a las de WhatsApp.
	'can02_credenciales'         => static function (): void {
		foreach ( array( 'meta_ig_token' => 'BSC_CHAT_META_IG_TOKEN', 'meta_ig_app' => 'BSC_CHAT_META_IG_APP_SECRET', 'meta_ig_verify' => 'BSC_CHAT_META_IG_VERIFY_TOKEN' ) as $id => $name ) {
			qa07_same( \BSC\Chat\Infrastructure\Security\Secrets::setting_name( $id ), $name, 'ajuste propio: ' . $id );
			qa07_check( in_array( $id, \BSC\Chat\Infrastructure\Security\Secrets::identifiers(), true ), 'en la lista cerrada: ' . $id );
			qa07_same( \BSC\Chat\Infrastructure\Security\Secrets::get( $id ), null, 'sin valor propio no hay valor (nunca se usa el de WhatsApp): ' . $id );
		}
		putenv( 'BSC_CHAT_META_IG_TOKEN=can02-ig-token-de-ensayo-0123456789' );
		try {
			qa07_same( \BSC\Chat\Infrastructure\Security\Secrets::get( 'meta_ig_token' ), 'can02-ig-token-de-ensayo-0123456789', 'el valor propio se lee de su ajuste' );
			qa07_check( 'can02-ig-token-de-ensayo-0123456789' !== \BSC\Chat\Infrastructure\Security\Secrets::get( 'meta_token' ), 'no pisa el de WhatsApp' );
		} finally {
			putenv( 'BSC_CHAT_META_IG_TOKEN' );
		}
		++$GLOBALS['can02_passed'];
	},

	// Credenciales de Instagram: todas juntas o ninguna, decididas por una función pura y sin respaldo clave a clave.
	'can02_todo_o_nada'          => static function (): void {
		$tok = 'ig-token-de-ensayo-0123456789';
		$app = '0123456789abcdef0123456789abcdef';
		$ver = 'ig-verifica-ensayo';
		$ok  = \BSC\Chat\Infrastructure\Meta\InstagramCredentials::decide( $tok, $app, $ver );
		qa07_same( $ok, array( 'state' => 'complete', 'token' => $tok, 'app_secret' => $app, 'verify_token' => $ver ), 'las tres: se conecta con sus valores' );
		$none = array( 'state' => 'none', 'token' => null, 'app_secret' => null, 'verify_token' => null );
		qa07_same( \BSC\Chat\Infrastructure\Meta\InstagramCredentials::decide( null, null, null ), $none, 'ninguna: no configurado' );
		qa07_same( \BSC\Chat\Infrastructure\Meta\InstagramCredentials::decide( '', '  ', '' ), $none, 'vacías o en blanco cuentan como ausentes' );
		$partial = array( 'state' => 'partial', 'token' => null, 'app_secret' => null, 'verify_token' => null );
		qa07_same( \BSC\Chat\Infrastructure\Meta\InstagramCredentials::decide( $tok, null, null ), $partial, 'solo el token: a medias, no devuelve ni el token' );
		qa07_same( \BSC\Chat\Infrastructure\Meta\InstagramCredentials::decide( null, $app, null ), $partial, 'solo el secreto: a medias' );
		qa07_same( \BSC\Chat\Infrastructure\Meta\InstagramCredentials::decide( null, null, $ver ), $partial, 'solo la verificación: a medias' );
		qa07_same( \BSC\Chat\Infrastructure\Meta\InstagramCredentials::decide( $tok, $app, null ), $partial, 'dos de tres: a medias' );
		// El módulo no completa nada con las claves de WhatsApp: su configuración de Instagram solo lee meta_ig_* .
		$module = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Module.php' );
		$start  = (int) strpos( $module, 'private static function instagram_config' );
		$end    = (int) strpos( $module, 'private static function instagram_adapter', $start );
		$body   = substr( $module, $start, $end - $start );
		qa07_check( $end > $start && str_contains( $body, 'InstagramCredentials' ), 'la configuración usa la función pura' );
		qa07_check( 1 !== preg_match( "/Secrets::get\\( 'meta_(token|app|verify)' \\)/", $body ), 'no lee las claves de WhatsApp como respaldo' );
		++$GLOBALS['can02_passed'];
	},

	// La pantalla de claves y la lista de activación piden las tres claves propias de Instagram, no las de WhatsApp.
	'can02_lista_de_claves'      => static function (): void {
		$valid = array(
			'meta_token'     => 'wa-token-de-ensayo-0123456789',
			'meta_app'       => 'fedcba9876543210fedcba9876543210',
			'meta_verify'    => 'wa-verifica-ensayo',
			'meta_ig_token'  => 'ig-token-de-ensayo-0123456789',
			'meta_ig_app'    => '0123456789abcdef0123456789abcdef',
			'meta_ig_verify' => 'ig-verifica-ensayo',
			'encryption'     => base64_encode( str_repeat( 'k', 32 ) ),
			'instagram_account' => '17841400000001',
		);
		$list = static function ( array $values ): array {
			$checklist = new \BSC\Chat\Application\Operations\ChannelChecklist(
				static fn( string $id ): ?string => $values[ $id ] ?? null,
				static fn( string $id ): ?string => strtoupper( $id ),
				static fn( string $channel ): array => array()
			);
			$channels = $checklist->summarize( 1, 1, array( 'instagram' ) )['channels'];
			return $channels[0]['steps'][0];
		};
		$ids   = static fn( array $step ): array => array_column( $step['settings'], 'id' );
		$state = static fn( array $step ): array => array_column( $step['settings'], 'state', 'id' );
		$full  = $list( $valid );
		qa07_same( $ids( $full ), array( 'instagram_account', 'meta_ig_token', 'meta_ig_app', 'meta_ig_verify', 'encryption' ), 'Instagram pide sus tres claves propias' );
		qa07_same( $full['state'], 'done', 'con las tres propias, la configuración queda cumplida' );
		$only_wa = $valid;
		unset( $only_wa['meta_ig_token'], $only_wa['meta_ig_app'], $only_wa['meta_ig_verify'] );
		$step = $list( $only_wa );
		qa07_same( $step['state'], 'pending', 'con solo las de WhatsApp, Instagram sigue pendiente' );
		qa07_same( $state( $step )['meta_ig_token'], 'missing', 'la clave de WhatsApp no cubre el token de Instagram' );
		$only_token = $valid;
		unset( $only_token['meta_ig_app'], $only_token['meta_ig_verify'] );
		$step = $list( $only_token );
		qa07_same( $step['state'], 'pending', 'solo el token propio: pendiente' );
		qa07_same( $state( $step )['meta_ig_app'], 'missing', 'falta el secreto propio' );
		$bad          = $valid;
		$bad['meta_ig_app'] = 'no-es-hex';
		qa07_same( $state( $list( $bad ) )['meta_ig_app'], 'malformed', 'el secreto propio se valida como el de WhatsApp (32 hex)' );
		// Los tres ajustes viajan por la lista cerrada de la pantalla de claves, en orden, tras los de WhatsApp.
		$providers = \BSC\Chat\Application\Operations\ProviderKeys::PROVIDERS;
		qa07_same( array_slice( $providers, -3 ), array( 'meta_ig_token', 'meta_ig_app', 'meta_ig_verify' ), 'la pantalla de claves los lista' );
		qa07_check( in_array( 'meta_verify', $providers, true ), 'las de WhatsApp siguen' );
		++$GLOBALS['can02_passed'];
	},

	// Un comentario y una respuesta a una historia con marcado HTML se guardan y se pintan como texto, nunca como código.
	'can02_texto_plano_xss'      => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			$payloads = array( '<script>alert(1)</script>', '<img src=x onerror=alert(1)>' );
			$sender   = 17841400000700;
			foreach ( $payloads as $i => $payload ) {
				++$sender;
				$story = can02_dm( 'mid.X.his' . $i, $payload, 5, (string) $sender, array( 'reply_to' => array( 'story' => array( 'id' => 'story1' ) ) ) );
				qa07_same( can02_send_signed( can02_batch( array( $story ) ) )->status, 200, 'respuesta a historia aceptada: ' . $payload );
				qa07_drain();
				$entries = can02_customer_entries( can02_thread() );
				qa07_same( count( $entries ), 1, 'una entrada visible (historia): ' . $payload );
				qa07_same( $entries[0][0], 'text', 'tipo texto (historia): ' . $payload );
				qa07_check( str_contains( $entries[0][1], $payload ), 'el marcado se guarda tal cual, como texto (historia): ' . $payload );
				++$sender;
				$change = array( 'field' => 'comments', 'value' => array( 'id' => 'c.x.' . $i, 'from' => array( 'id' => (string) $sender ), 'text' => $payload, 'timestamp' => time() - 30 ) );
				qa07_same( can02_send_signed( can02_batch( array(), array( $change ) ) )->status, 200, 'comentario aceptado: ' . $payload );
				qa07_drain();
				$entries = can02_customer_entries( can02_thread() );
				qa07_same( count( $entries ), 1, 'una entrada visible (comentario): ' . $payload );
				qa07_check( str_contains( $entries[0][1], $payload ), 'el marcado se guarda tal cual, como texto (comentario): ' . $payload );
			}
			qa07_same( count( $http->calls ), 0, 'ninguna petición saliente' );
			// La pantalla pinta el cuerpo como texto de React, sin HTML en bruto.
			$app = dirname( __DIR__, 2 ) . '/app/src';
			$all = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $app, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $all as $file ) {
				if ( in_array( $file->getExtension(), array( 'jsx', 'js' ), true ) ) {
					qa07_check( ! str_contains( (string) file_get_contents( $file->getPathname() ), 'dangerouslySetInnerHTML' ), 'sin HTML en bruto en la pantalla: ' . $file->getFilename() );
					qa07_check( ! str_contains( (string) file_get_contents( $file->getPathname() ), '.innerHTML' ), 'sin innerHTML en la pantalla: ' . $file->getFilename() );
				}
			}
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// Dos cuentas de Instagram con webhooks intercalados: cada firma, cuenta, evento e identidad es de la suya.
	'can02_dos_cuentas'          => static function (): void {
		$a         = '1000000011';
		$b         = '1000000012';
		$secrets   = array( $a => 'can02-secreto-cuenta-a', $b => 'can02-secreto-cuenta-b' );
		$clock     = can02_clock_now();
		$transport = new Transport( 'instagram', 'v22.0', array( $a => array( 'destination' => $a, 'token' => 'token-a-ensayo' ), $b => array( 'destination' => $b, 'token' => 'token-b-ensayo' ) ), $clock, static fn(): array => array() );
		$got       = array();
		$saved     = $GLOBALS['routes'];
		$GLOBALS['routes'] = array();
		try {
			( new \BSC\Chat\Http\WebhookController(
				array(
					'instagram' => array(
						'adapter'  => new Instagram( $transport ),
						'accounts' => array(
							$a => array( 'verify_token' => 'verify-a-ensayo', 'app_secret' => $secrets[ $a ], 'waba_id' => null ),
							$b => array( 'verify_token' => 'verify-b-ensayo', 'app_secret' => $secrets[ $b ], 'waba_id' => null ),
						),
					),
				),
				static function ( array $events ) use ( &$got ): void {
					foreach ( $events as $event ) {
						$got[] = $event;
					}
				}
			) )->register();
			$batch  = static function ( string $account, string $mid, string $from = CAN02_IGSID ): string {
				return (string) json_encode( array( 'object' => 'instagram', 'entry' => array( array( 'id' => $account, 'messaging' => array( array( 'sender' => array( 'id' => $from ), 'recipient' => array( 'id' => $account ), 'timestamp' => ( time() - 5 ) * 1000, 'message' => array( 'mid' => $mid, 'text' => 'Hola' ) ) ) ) ) ) );
			};
			$signed = static fn( string $raw, string $secret ): mixed => can02_post( $raw, can02_sign( $raw, $secret ) );
			// Intercalados, con el mismo IGSID y el mismo mid en las dos cuentas.
			foreach ( array( array( $a, 'mid.SAME' ), array( $b, 'mid.SAME' ), array( $a, 'mid.A2' ), array( $b, 'mid.B2' ), array( $a, 'mid.SAME' ), array( $b, 'mid.SAME' ) ) as [ $account, $mid ] ) {
				qa07_same( $signed( $batch( $account, $mid ), $secrets[ $account ] )->status, 200, 'webhook de la cuenta ' . substr( $account, -1 ) . ' ' . $mid );
			}
			qa07_same( array_map( static fn( $event ): string => $event->event->account . '/' . $event->event->message_id, $got ), array( $a . '/mid.SAME', $b . '/mid.SAME', $a . '/mid.A2', $b . '/mid.B2', $a . '/mid.SAME', $b . '/mid.SAME' ), 'cada evento lleva la cuenta de su firma, aunque el IGSID y el mid coincidan' );
			// Una firma de una cuenta nunca vale para la otra, ni para un lote que mezcla las dos.
			$count = count( $got );
			qa07_same( $signed( $batch( $b, 'mid.X' ), $secrets[ $a ] )->status, 403, 'entrada de B firmada con el secreto de A' );
			qa07_same( $signed( $batch( $a, 'mid.X' ), $secrets[ $b ] )->status, 403, 'entrada de A firmada con el secreto de B' );
			$mixed            = json_decode( $batch( $a, 'mid.M1' ), true );
			$mixed['entry'][] = json_decode( $batch( $b, 'mid.M2' ), true )['entry'][0];
			qa07_same( $signed( (string) json_encode( $mixed ), $secrets[ $a ] )->status, 403, 'un lote con las dos cuentas firmado por una sola' );
			qa07_same( $signed( $batch( '1000000099', 'mid.X' ), $secrets[ $a ] )->status, 403, 'cuenta no configurada' );
			qa07_same( count( $got ), $count, 'nada de lo rechazado llegó al receptor' );
			// El reto sirve a ambas cuentas del canal.
			foreach ( array( 'verify-a-ensayo', 'verify-b-ensayo' ) as $token ) {
				qa07_same( can02_get( array( 'hub.mode' => 'subscribe', 'hub.verify_token' => $token, 'hub.challenge' => '77' ) )->status, 200, 'reto con ' . $token );
			}
			qa07_same( can02_get( array( 'hub.mode' => 'subscribe', 'hub.verify_token' => 'otro', 'hub.challenge' => '77' ) )->status, 403, 'reto ajeno' );
			// La salida de cada cuenta lleva su ID y su token, y nunca los de la otra.
			$seen = array();
			$out  = new Instagram(
				new Transport(
					'instagram',
					'v22.0',
					array( $a => array( 'destination' => $a, 'token' => 'token-a-ensayo' ), $b => array( 'destination' => $b, 'token' => 'token-b-ensayo' ) ),
					$clock,
					static function ( string $url, string $token, array $payload ) use ( &$seen ): array {
						$seen[] = array( $url, $token );
						return Can02Http::ok( 'mid.OUT.' . count( $seen ) );
					}
				)
			);
			$out->send( $a, CAN02_IGSID, 'Desde A' );
			$out->send( $b, CAN02_IGSID, 'Desde B' );
			qa07_same( $seen, array( array( 'https://graph.instagram.com/v22.0/' . $a . '/messages', 'token-a-ensayo' ), array( 'https://graph.instagram.com/v22.0/' . $b . '/messages', 'token-b-ensayo' ) ), 'cada salida con su cuenta y su token' );
			// Identidades e hilos: el mismo IGSID en A y en B nunca comparten hilo.
			$chat = ( new ReflectionMethod( Module::class, 'chat' ) )->invoke( null );
			$ia   = $chat->identity( new Identity( 'instagram', $a, CAN02_IGSID ) );
			$ib   = $chat->identity( new Identity( 'instagram', $b, CAN02_IGSID ) );
			qa07_check( $ia->id !== $ib->id && $chat->thread( (string) $ia->id, 1 )->id !== $chat->thread( (string) $ib->id, 1 )->id, 'identidad e hilo distintos por cuenta' );
		} finally {
			$GLOBALS['routes'] = $saved;
		}
		++$GLOBALS['can02_passed'];
	},
	// Respuesta de una persona desde la aplicación nativa: el bot se detiene, no sale nada suyo y repetir el eco no hace nada.
	'can02_eco_nativo_detiene'   => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			$asesora = QA07_USER['asesora'];
			can02_auto_greeting();
			// 1. Con un turno pendiente: el eco llega antes de que el bot conteste.
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.turno', 'Hola', 9 ) ) ) )->status, 200, 'entrada' );
			can02_run_job( 'meta_ingest_instagram' );
			$thread = can02_thread();
			qa07_same( array( can02_state( $thread ), can02_pending( 'assistant.turn' ) ), array( 'bot', 1 ), 'turno pendiente del bot' );
			$native = can02_batch( array( can02_echo( 'mid.APP.1' ) ) );
			can02_deliver_echo( $native );
			$halted = can02_row( $thread );
			qa07_same( array( $halted['state'], $halted['reason'] ), array( 'waiting', 'native_reply' ), 'el hilo pasa a espera por la respuesta nativa' );
			qa07_drain();
			qa07_same( array( count( $http->calls ), count( can02_outbound( $thread ) ), qa07_count( 'messages' ) ), array( 0, 0, 1 ), 'el turno pendiente no contesta ni escribe' );
			foreach ( array( $native, $native, $native ) as $repeat ) {
				qa07_same( can02_send_signed( $repeat )->status, 200, 'eco repetido acusado' );
				qa07_drain();
			}
			qa07_same( array( can02_row( $thread ), qa07_count( 'messages' ), count( $http->calls ) ), array( $halted, 1, 0 ), 'repetir el eco no cambia versión, mensajes ni salidas' );

			// 2. Tomado por la asesora: el eco nativo no le quita el hilo ni anula lo suyo.
			can02_transfer( 'take', $thread, $asesora );
			$owned = can02_row( $thread );
			can02_deliver_echo( can02_batch( array( can02_echo( 'mid.APP.2' ) ) ) );
			qa07_same( can02_row( $thread ), $owned, 'con propietaria no cambia nada' );

			// 3. Devuelto al bot: un duplicado del eco viejo no lo frena, y responde una sola vez al mensaje nuevo.
			can02_transfer( 'resume', $thread, $asesora );
			qa07_same( can02_send_signed( $native )->status, 200, 'duplicado tardío acusado' );
			qa07_drain();
			qa07_same( can02_state( $thread ), 'bot', 'el duplicado no deshace la devolución al bot' );
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.despues', 'Hola', 1 ) ) ) )->status, 200, 'mensaje nuevo' );
			can02_run_job( 'meta_ingest_instagram' );
			qa07_same( count( ( new ReflectionMethod( Module::class, 'turns' ) )->invoke( null )->burst( $thread )['ids'] ?? array() ), 1, 'el turno no arrastra lo que atendió la persona' );
			qa07_drain();
			qa07_same( array( count( $http->calls ), can02_state( $thread ) ), array( 1, 'bot' ), 'el bot contesta una vez tras la devolución' );

			// 4. Con la respuesta del bot redactada y sin salir: se cancela, no se envía.
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.otra', 'Hola', 8, CAN02_OTHER ) ) ) )->status, 200, 'otra persona' );
			can02_run_job( 'meta_ingest_instagram' );
			$other = can02_thread();
			can02_run_job( 'assistant.turn' );
			qa07_same( array( array_column( can02_outbound( $other ), 'delivery' ), can02_pending( 'message.send' ) ), array( array( 'pending' ), 1 ), 'respuesta del bot en la cola' );
			can02_deliver_echo( can02_batch( array( can02_echo( 'mid.APP.3', CAN02_OTHER ) ) ) );
			qa07_drain();
			qa07_same( array( array_column( can02_outbound( $other ), 'delivery' ), count( $http->calls ), can02_state( $other ) ), array( array( 'cancelled' ), 1, 'waiting' ), 'la salida pendiente se cancela sin llamar al proveedor' );

			// 5. Un turno que se rindió deja el mensaje sin marcar: al detener se cierra, y tras devolver el hilo no reaparece.
			$third = '17841400000003';
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.rendido', 'Hola', 8, $third ) ) ) )->status, 200, 'tercera persona' );
			can02_run_job( 'meta_ingest_instagram' );
			$lost = can02_thread();
			$GLOBALS['wpdb']->query( 'UPDATE `' . qa07_table( 'jobs' ) . "` SET state='failed' WHERE thread_id='{$lost}' AND kind='assistant.turn'" );
			can02_deliver_echo( can02_batch( array( can02_echo( 'mid.APP.4', $third ) ) ) );
			can02_transfer( 'take', $lost, $asesora );
			can02_transfer( 'resume', $lost, $asesora );
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.rendido2', 'Hola', 1, $third ) ) ) )->status, 200, 'vuelve a escribir' );
			can02_run_job( 'meta_ingest_instagram' );
			qa07_same( count( ( new ReflectionMethod( Module::class, 'turns' ) )->invoke( null )->burst( $lost )['ids'] ?? array() ), 1, 'el mensaje ya atendido no reaparece' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// Los ecos propios no detienen al bot: ID conocido, eco que gana la carrera al ID y envío incierto.
	'can02_eco_propio_y_carrera' => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			can02_auto_greeting();
			$say = static function ( string $mid ): void {
				qa07_same( can02_send_signed( can02_batch( array( can02_dm( $mid, 'Hola', 1 ) ) ) )->status, 200, 'entrada ' . $mid );
				qa07_drain();
			};
			$say( 'mid.IN.a' );
			$thread = can02_thread();
			qa07_same( array( count( $http->calls ), can02_state( $thread ) ), array( 1, 'bot' ), 'el bot contesta solo' );
			$text = (string) $http->calls[0][2]['message']['text'];
			$same = can02_row( $thread );
			can02_deliver_echo( can02_batch( array( can02_echo( 'mid.OUT.1', CAN02_IGSID, 1, $text ) ) ) );
			qa07_same( can02_row( $thread ), $same, 'el eco con ID conocido no detiene' );

			// El eco llega mientras el envío sigue en vuelo, antes de guardar el ID.
			$during = static function ( string $mid, ?string $echoed ) use ( $thread ): Closure {
				return static function ( string $url, string $token, array $payload ) use ( $mid, $echoed, $thread ): array {
					qa07_same( array_column( can02_outbound( $thread ), 'delivery' )[ count( can02_outbound( $thread ) ) - 1 ], 'in_flight', 'el envío está en vuelo' );
					can02_deliver_echo( can02_batch( array( can02_echo( $mid, CAN02_IGSID, 0, $echoed ?? (string) $payload['message']['text'] ) ) ) );
					return Can02Http::ok( 'mid.RACE.' . $mid );
				};
			};
			$http->queue[] = $during( 'propio', null );
			$say( 'mid.IN.b' );
			qa07_same( array( count( $http->calls ), can02_state( $thread ), array_column( can02_outbound( $thread ), 'delivery' ) ), array( 2, 'bot', array( 'accepted', 'accepted' ) ), 'el eco propio adelantado no detiene' );

			// Envío incierto: el eco con su texto lo confirma (CAN02) y no detiene.
			$http->queue[] = new RuntimeException( 'timeout' );
			$say( 'mid.IN.c' );
			qa07_same( array_column( can02_outbound( $thread ), 'delivery' )[2], 'uncertain', 'envío incierto' );
			can02_deliver_echo( can02_batch( array( can02_echo( 'mid.TARDE', CAN02_IGSID, 0, (string) $http->calls[2][2]['message']['text'] ) ) ) );
			qa07_same( array( array_column( can02_outbound( $thread ), 'delivery' )[2], can02_state( $thread ) ), array( 'accepted', 'bot' ), 'conciliado y con el bot' );

			// Otro texto mientras el bot envía: es una persona. Lo que ya salió queda registrado y nada más sale.
			$http->queue[] = $during( 'persona', 'Yo te ayudo con eso' );
			$say( 'mid.IN.d' );
			$row = can02_row( $thread );
			qa07_same( array( count( $http->calls ), $row['state'], $row['reason'], array_column( can02_outbound( $thread ), 'delivery' )[3] ), array( 4, 'waiting', 'native_reply', 'accepted' ), 'la persona detiene aunque haya un envío en vuelo' );
			$say( 'mid.IN.e' );
			qa07_same( count( $http->calls ), 4, 'después el bot no vuelve a contestar' );

			// Una foto enviada desde la aplicación también es una persona.
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.f', 'Hola', 1, CAN02_OTHER ) ) ) )->status, 200, 'otra persona' );
			can02_run_job( 'meta_ingest_instagram' );
			$other = can02_thread();
			$photo = can02_echo( 'mid.APP.foto', CAN02_OTHER );
			$photo['message'] = array( 'mid' => 'mid.APP.foto', 'is_echo' => true, 'attachments' => array( array( 'type' => 'image', 'payload' => array( 'url' => CAN02_URL ) ) ) );
			can02_deliver_echo( can02_batch( array( $photo ) ) );
			qa07_same( array( can02_state( $other ), count( $http->calls ) ), array( 'waiting', 4 ), 'una foto desde la aplicación detiene' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// Una plantilla con ID desconocido solo es propia si un enlace del bot, saliendo o recién aceptado, la explica.
	'can02_eco_plantilla'        => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			can02_auto_greeting();
			$sender = 17841400000500;
			$write  = static function ( string $from ) use ( $http ): void {
				// El doble responde por esta persona; con otro destinatario el envío quedaría incierto.
				$http->queue = array( Can02Http::ok( 'mid.OUT.t' . $from, $from ) );
				qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.t' . $from, 'Hola', 1, $from ) ) ) )->status, 200, 'entrada ' . $from );
			};
			$stops  = static function ( string $thread, string $from, int $at, string $label ) use ( $http ): void {
				$calls = count( $http->calls );
				$raw   = can02_batch( array( can02_template_echo( 'mid.TPL.' . $from, $from, $at ) ) );
				can02_deliver_echo( $raw );
				$row = can02_row( $thread );
				qa07_same( array( $row['state'], $row['reason'] ), array( 'waiting', 'echo_unverified' ), $label . ': detiene' );
				qa07_drain();
				qa07_same( count( $http->calls ), $calls, $label . ': 0 salidas nuevas' );
				qa07_same( can02_send_signed( $raw )->status, 200, $label . ': eco repetido' );
				qa07_drain();
				qa07_same( array( can02_row( $thread ), count( $http->calls ) ), array( $row, $calls ), $label . ': repetirlo no cambia nada' );
			};

			// Sin ningún envío nuestro en el hilo.
			$from = (string) ++$sender;
			$write( $from );
			can02_run_job( 'meta_ingest_instagram' );
			$thread = can02_thread();
			qa07_same( array( can02_state( $thread ), count( can02_outbound( $thread ) ) ), array( 'bot', 0 ), 'aún no hay envíos' );
			$stops( $thread, $from, time(), 'sin envíos previos' );

			// Solo un texto del bot sin enlace.
			$from = (string) ++$sender;
			$write( $from );
			qa07_drain();
			$thread = can02_thread();
			qa07_same( array_column( can02_outbound( $thread ), 'delivery' ), array( 'accepted' ), 'saludo sin enlace aceptado' );
			$stops( $thread, $from, time(), 'texto sin enlace' );

			// Con enlace: el margen se mide a los dos lados de la hora del eco.
			$margin = \BSC\Chat\Domain\Inbox\NativeEcho::TEMPLATE_MARGIN;
			foreach ( array(
				'recién aceptado'                 => array( 'accepted', 0, true ),
				'entregado, dentro del margen'    => array( 'delivered', -( $margin - 10 ), true ),
				'leído, aceptado tras el eco'     => array( 'read', $margin - 10, true ),
				'muy posterior al último enlace'  => array( 'accepted', -3600, false ),
				'justo fuera del margen'          => array( 'accepted', -( $margin + 10 ), false ),
				'eco muy anterior al envío'       => array( 'accepted', $margin + 10, false ),
				'enlace incierto'                 => array( 'uncertain', 0, false ),
			) as $label => [ $delivery, $offset, $own ] ) {
				$from = (string) ++$sender;
				$write( $from );
				qa07_drain();
				$thread = can02_thread();
				$id     = can02_give_link( $thread );
				$at     = time();
				$GLOBALS['wpdb']->query( 'UPDATE `' . qa07_table( 'messages' ) . "` SET delivery='{$delivery}',sent_at='" . gmdate( 'Y-m-d H:i:s', $at + $offset ) . "' WHERE id='{$id}'" );
				if ( ! $own ) {
					$stops( $thread, $from, $at, $label );
					continue;
				}
				$same = can02_row( $thread );
				can02_deliver_echo( can02_batch( array( can02_template_echo( 'mid.TPL.' . $from, $from, $at ) ) ) );
				qa07_same( array( can02_row( $thread ), $same['state'] ), array( $same, 'bot' ), $label . ': es la tarjeta, sigue en bot' );
			}

			// En vuelo: la plantilla llega antes de que se guarde el resultado del envío.
			$from   = (string) ++$sender;
			$during = null;
			$flight = static function () use ( $from, &$during ): array {
				$thread = can02_thread();
				qa07_same( array_column( can02_outbound( $thread ), 'delivery' ), array( 'in_flight' ), 'el envío está en vuelo' );
				can02_give_link( $thread );
				can02_deliver_echo( can02_batch( array( can02_template_echo( 'mid.TPL.' . $from, $from, time() ) ) ) );
				$during = can02_state( $thread );
				return Can02Http::ok( 'mid.OUT.vuelo', $from );
			};
			$write( $from );
			$http->queue = array( $flight );
			qa07_drain();
			$thread = can02_thread();
			qa07_same( array( $during, can02_state( $thread ), array_column( can02_outbound( $thread ), 'delivery' ) ), array( 'bot', 'bot', array( 'accepted' ) ), 'la tarjeta en vuelo no detiene' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// Resuelto sigue resuelto; la siguiente entrada va a una persona. Otro canal con el mismo remitente no se toca.
	'can02_eco_resuelto_y_ambito' => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			$asesora = QA07_USER['asesora'];
			can02_auto_greeting();
			Module::receive( array( qa07_event( CAN02_IGSID, 'wa-mismo-id', 'Hola' ) ) );
			qa07_drain();
			$whatsapp = can02_thread();
			$before   = can02_row( $whatsapp );
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.r1', 'Hola', 9 ) ) ) )->status, 200, 'entrada' );
			can02_run_job( 'meta_ingest_instagram' );
			$thread = (string) $GLOBALS['wpdb']->get_var( 'SELECT t.id FROM `' . qa07_table( 'threads' ) . '` t JOIN `' . qa07_table( 'identities' ) . "` i ON i.id=t.identity_id WHERE i.channel='instagram'" );
			qa07_check( $thread !== $whatsapp, 'dos hilos con el mismo remitente en canales distintos' );
			can02_transfer( 'take', $thread, $asesora );
			qa07_drain();
			can02_transfer( 'resolve', $thread, $asesora );
			$resolved = can02_row( $thread );
			can02_deliver_echo( can02_batch( array( can02_echo( 'mid.APP.viejo', CAN02_IGSID, 3600 ) ) ) );
			qa07_same( can02_row( $thread ), $resolved, 'una respuesta anterior a la resolución no lo marca' );
			sleep( 1 );
			can02_deliver_echo( can02_batch( array( can02_echo( 'mid.APP.nuevo', CAN02_IGSID, 0 ) ) ) );
			$marked = can02_row( $thread );
			qa07_same( array( $marked['state'], $marked['reason'] ), array( 'resolved', 'native_reply' ), 'sigue resuelto y queda marcado' );
			qa07_same( can02_row( $whatsapp ), $before, 'el hilo de WhatsApp no se toca' );
			$turns = can02_turns();
			$calls = count( $http->calls );
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.r2', 'Gracias', 0 ) ) ) )->status, 200, 'la clienta contesta' );
			qa07_drain();
			$row = can02_row( $thread );
			qa07_same( array( $row['state'], $row['reason'], can02_turns(), count( $http->calls ) ), array( 'waiting', 'native_reply', $turns, $calls ), 'la respuesta va a una persona, sin turno ni salida del bot' );
			can02_transfer( 'take', $thread, $asesora );
			can02_transfer( 'resume', $thread, $asesora );
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.r3', 'Hola', 0 ) ) ) )->status, 200, 'mensaje tras devolver' );
			can02_run_job( 'meta_ingest_instagram' );
			$burst = ( new ReflectionMethod( Module::class, 'turns' ) )->invoke( null )->burst( $thread );
			qa07_same( array( $burst['text'] ?? null, count( $burst['ids'] ?? array() ) ), array( 'Hola', 1 ), 'el turno devuelto cubre solo el mensaje nuevo' );
			qa07_drain();
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// El eco propio llega a la vez que la respuesta de la API: tiene el hilo bloqueado cuando `record` intenta registrar el envío.
	'can02_eco_cruce_registro'   => static function (): void {
		[ $http, $saved ] = can02_up();
		$restore          = null;
		$link             = null;
		try {
			can02_auto_greeting();
			preg_match( '/:([0-9]+)$/D', (string) getenv( 'BSC_CHAT_TEST_DB_HOST' ), $port );
			$link   = new Can02FiberLink( '127.0.0.1', (string) getenv( 'BSC_CHAT_TEST_DB_USER' ), (string) getenv( 'BSC_CHAT_TEST_DB_PASSWORD' ), (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ), (int) $port[1] );
			$db     = new Qa07Db( $link, $GLOBALS['wpdb']->prefix );
			$work   = new UnitOfWork( $db );
			$crypto = ( new ReflectionMethod( Module::class, 'crypto' ) )->invoke( null );
			$audit  = new AuditStore( $db, $work );
			$second = new MessageDeliveryStore( $db, $work, new ChatStore( $db, $work, $crypto, $audit ), $crypto, $audit, static fn(): array => array() );

			$halt     = ( new ReflectionMethod( Module::class, 'native_replies' ) )->invoke( null );
			$property = new ReflectionProperty( HaltOnNativeReply::class, 'evidence' );
			$evidence = $property->getValue( $halt );
			$race     = array( 'waited' => false, 'error' => null, 'records' => 0 );
			$restore  = can02_on_record(
				static function ( string $job, DeliveryResult $result, DateTimeImmutable $at ) use ( $second, $http, $halt, $property, $evidence, &$race ): void {
					++$race['records'];
					$record = new Fiber(
						static function () use ( $second, $job, $result, $at, &$race ): void {
							try {
								$second->record( $job, $result, $at );
							} catch ( Throwable $error ) {
								$race['error'] = $error->getMessage();
							}
						}
					);
					// Con el hilo ya bloqueado por el eco y antes de mirar los envíos abiertos.
					$property->setValue(
						$halt,
						static function ( mixed ...$args ) use ( $record, $evidence, &$race ): array {
							$record->start();
							$race['waited'] = $record->isSuspended();
							return $evidence( ...$args );
						}
					);
					can02_deliver_echo( can02_batch( array( can02_echo( 'mid.CRUCE', CAN02_IGSID, 0, (string) $http->calls[0][2]['message']['text'] ) ) ) );
					$property->setValue( $halt, $evidence );
					while ( $record->isSuspended() ) {
						$record->resume();
					}
				}
			);
			$http->queue[] = Can02Http::ok( 'mid.CRUCE' );
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.cruce', 'Hola', 1 ) ) ) )->status, 200, 'entrada' );
			qa07_drain();
			$thread = can02_thread();
			qa07_same( $link->errors, array(), 'sin interbloqueo (1213) en el registro' );
			qa07_same( $race, array( 'waited' => true, 'error' => null, 'records' => 1 ), 'el registro esperó al eco y terminó' );
			$sent = can02_outbound( $thread );
			qa07_same( array( array_column( $sent, 'delivery' ), (int) ( $sent[0]['keyed'] ?? 0 ), can02_state( $thread ), count( $http->calls ) ), array( array( 'accepted' ), 1, 'bot', 1 ), 'aceptado con su ID, con el bot y una sola llamada' );
			qa07_same( qa07_count( 'events', "kind='message.echo' AND state='pending'" ), 0, 'el eco también terminó' );
		} finally {
			if ( null !== $restore ) {
				$restore();
			}
			if ( null !== $link ) {
				$link->close();
			}
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// Un `in_flight` que nadie está enviando no explica el eco: solo la reserva vigente del trabajo lo hace.
	'can02_eco_envio_abandonado' => static function (): void {
		[ $http, $saved ] = can02_up();
		$restore          = null;
		try {
			can02_auto_greeting();
			// El proveedor aceptó, pero el resultado no llegó a guardarse: el mensaje queda en `in_flight`.
			$restore = can02_on_record(
				static function (): void {
					throw new RuntimeException( 'registro perdido' );
				}
			);
			$cases = array(
				'trabajo incierto' => array( CAN02_IGSID, "state='uncertain',lease_id=NULL,lease_until=NULL", 'waiting', 'echo_unverified' ),
				'reserva vencida'  => array( CAN02_OTHER, "state='in_flight',lease_until=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 SECOND)", 'waiting', 'echo_unverified' ),
				'envío en curso'   => array( '17841400000003', "state='in_flight',lease_until=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 60 SECOND)", 'bot', null ),
			);
			$n     = 0;
			foreach ( $cases as $label => [ $sender, $job, $state, $reason ] ) {
				qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.perdido' . ++$n, 'Hola', 1, $sender ) ) ) )->status, 200, 'entrada' );
				qa07_drain();
				$thread = can02_thread();
				$sent   = can02_outbound( $thread );
				qa07_same( array( array_column( $sent, 'delivery' ), count( $http->calls ) ), array( array( 'in_flight' ), $n ), $label . ': quedó en vuelo' );
				$GLOBALS['wpdb']->query( 'UPDATE `' . qa07_table( 'jobs' ) . "` SET {$job} WHERE kind='message.send' AND ref_id='{$sent[0]['id']}'" );
				can02_deliver_echo( can02_batch( array( can02_echo( 'mid.APP.perdido' . $n, $sender, 0, (string) $http->calls[ $n - 1 ][2]['message']['text'] ) ) ) );
				$row = can02_row( $thread );
				qa07_same( array( $row['state'], $row['reason'] ), array( $state, $reason ), $label . ': eco con el mismo texto' );
				qa07_drain();
				qa07_same( count( $http->calls ), $n, $label . ': sin salidas nuevas' );
			}
		} finally {
			if ( null !== $restore ) {
				$restore();
			}
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},

	// Otro trabajador tiene el hilo bloqueado: el eco no se pierde, se reintenta y detiene una sola vez.
	'can02_eco_bloqueo'          => static function (): void {
		[ $http, $saved ] = can02_up();
		try {
			can02_auto_greeting();
			qa07_same( can02_send_signed( can02_batch( array( can02_dm( 'mid.IN.lock', 'Hola', 9 ) ) ) )->status, 200, 'entrada' );
			can02_run_job( 'meta_ingest_instagram' );
			$thread = can02_thread();
			$before = can02_row( $thread );
			$second = qa07_mysqli( (string) getenv( 'BSC_CHAT_TEST_DB_HOST' ), (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ), (string) getenv( 'BSC_CHAT_TEST_DB_USER' ), (string) getenv( 'BSC_CHAT_TEST_DB_PASSWORD' ) );
			$GLOBALS['wpdb']->query( 'SET SESSION innodb_lock_wait_timeout=1' );
			$second->query( 'START TRANSACTION' );
			$second->query( 'SELECT id FROM `' . qa07_table( 'threads' ) . "` WHERE id='{$thread}' FOR UPDATE" )->fetch_all();
			qa07_same( can02_send_signed( can02_batch( array( can02_echo( 'mid.APP.lock' ) ) ) )->status, 200, 'eco' );
			$job = can02_run_job( 'meta_ingest_instagram' );
			$second->query( 'ROLLBACK' );
			$second->close();
			$GLOBALS['wpdb']->query( 'SET SESSION innodb_lock_wait_timeout=50' );
			$state = (string) $GLOBALS['wpdb']->get_var( 'SELECT state FROM `' . qa07_table( 'jobs' ) . "` WHERE id='{$job}'" );
			qa07_same( array( $state, can02_row( $thread ), qa07_count( 'events', "kind='message.echo' AND state='pending'" ) ), array( 'pending', $before, 1 ), 'el intento fallido no deja nada a medias' );
			$GLOBALS['wpdb']->query( 'UPDATE `' . qa07_table( 'jobs' ) . "` SET due_at=UTC_TIMESTAMP(6) WHERE id='{$job}'" );
			qa07_do( 'bsc_chat_job', $job );
			$row = can02_row( $thread );
			qa07_same( array( $row['state'], $row['reason'], (int) $row['generation'] ), array( 'waiting', 'native_reply', (int) $before['generation'] + 1 ), 'el reintento detiene una vez' );
			qa07_drain();
			qa07_same( count( $http->calls ), 0, 'nada salió' );
		} finally {
			can02_down( $saved );
		}
		++$GLOBALS['can02_passed'];
	},
);

// QA07 ejecuta, en ambos órdenes, los escenarios que se le añaden por esta variable (la misma vía que SEC01, SEC03 y CAN01).
$GLOBALS['sec01_scenarios'] = $GLOBALS['can02_scenarios'];

register_shutdown_function(
	static function (): void {
		if ( 0 === ( $GLOBALS['exit'] ?? 1 ) && 2 * count( $GLOBALS['can02_scenarios'] ) === $GLOBALS['can02_passed'] ) {
			echo 'CAN02 OK: ' . count( $GLOBALS['can02_scenarios'] ) . ' escenarios en ambos órdenes, además de la matriz de QA07' . "\n";
		}
	}
);

require __DIR__ . '/QA07.php';
