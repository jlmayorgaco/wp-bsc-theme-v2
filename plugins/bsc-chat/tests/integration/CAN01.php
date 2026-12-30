<?php
/**
 * CAN01: WhatsApp conectado mediante un transporte inyectado. Sin red, sin credenciales reales.
 *
 * Reutiliza el arranque real de QA07 (módulo, rutas, base desechable) y le suma escenarios propios, igual que SEC03. Todo es
 * sintético: la cuenta, el secreto de la app, el token de verificación y el token de acceso son valores de ensayo, y el «HTTP» es
 * un doble que anota cada petición. `wp_remote_post` de QA07 lanza ante cualquier salida a la red.
 *
 * Comprueba:
 * - el arranque registra la ruta pública de WhatsApp (GET y POST) solo con cuenta y claves completas;
 * - el reto responde el valor literal y rechaza modo, token o reto inválidos;
 * - la firma se calcula sobre los bytes originales: sin firma, con otro secreto o con el cuerpo alterado, 403 y nada guardado;
 * - número o cuenta empresarial ajenos, 403 y nada guardado; un campo que no es `messages` se acusa sin guardar nada;
 * - un lote repetido crea un turno y una salida; el texto sale por el transporte HTTP inyectado con el ID del proveedor guardado;
 * - acuses enviados, entregados y leídos fuera de orden no retroceden, y uno que llega antes del ID se aplica después;
 * - 429 y 5xx se reintentan con espera creciente y acaban en fallo; un 4xx de política no se reintenta; un timeout queda incierto;
 * - sin clave, cuenta desconocida o pausa no sale nada; fuera de ventana solo una plantilla aprobada;
 * - el cliente de producción (`GraphHttp`) valida el destino y trata el fallo de red como incierto, probado con un envío falso.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$GLOBALS['can01_passed'] = 0;

use BSC\Chat\Module;

const CAN01_SECRET  = 'can01-app-secret-de-ensayo';
const CAN01_VERIFY  = 'can01-verify-de-ensayo';
const CAN01_TOKEN   = 'can01-token-de-ensayo';
const CAN01_WABA    = 'WABA-CAN01';
const CAN01_PHONE   = 'bsc-simulacion-wa';
const CAN01_DEST    = '1000000001';
const CAN01_SENDER  = '5710000001';

/** Doble de HTTP: anota cada petición y responde lo que el escenario encole. */
final class Can01Http {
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
		return $next ?? self::ok( 'wamid.OUT.' . ++$this->n );
	}

	public static function ok( string $id ): array {
		return array(
			'status' => 200,
			'body'   => array(
				'messaging_product' => 'whatsapp',
				'contacts'          => array( array( 'input' => CAN01_SENDER, 'wa_id' => CAN01_SENDER ) ),
				'messages'          => array( array( 'id' => $id ) ),
			),
		);
	}
}

/** Estado de pausa del canal y cambio por la ruta real (Ops_pause), con el permiso de configuración. */
function can01_pause( bool $paused ): bool {
	$ops   = ( new ReflectionMethod( Module::class, 'ops' ) )->invoke( null );
	$state = $ops->state( 1, 1, 'whatsapp' );
	if ( $paused === $state['paused'] ) {
		return $paused;
	}
	$row = array( 'operation' => 'Ops_pause', 'method' => 'POST', 'path' => '/pause' );
	qa07_ok( qa07_call( $row, QA07_USER['administradora'], 'valid', array( 'channel' => 'whatsapp', 'version' => $state['version'], 'paused' => $paused ), array(), array(), true ), 200, 'pausa de WhatsApp' );
	return $state['paused'];
}

/** Prepara cuenta, claves y cliente falsos, activa la salida de WhatsApp y registra las rutas. Devuelve lo necesario para restaurar. */
function can01_up( array $extra = array(), bool $open = true ): array {
	$GLOBALS['can01_was_paused'] = $open ? can01_pause( false ) : null;
	$http  = new Can01Http();
	$saved = $GLOBALS['routes'];
	Module::override(
		'meta',
		$extra + array(
			'destination'  => CAN01_DEST,
			'waba_id'      => CAN01_WABA,
			'app_secret'   => CAN01_SECRET,
			'verify_token' => CAN01_VERIFY,
			'token'        => CAN01_TOKEN,
			'version'      => 'v22.0',
		)
	);
	Module::override( 'http', $http );
	$GLOBALS['routes'] = array();
	qa07_do( 'rest_api_init' );
	return array( $http, $saved );
}

function can01_down( array $saved ): void {
	if ( null !== ( $GLOBALS['can01_was_paused'] ?? null ) ) {
		can01_pause( $GLOBALS['can01_was_paused'] );
	}
	$GLOBALS['can01_was_paused'] = null;
	Module::override( 'meta', null );
	Module::override( 'http', null );
	$GLOBALS['routes'] = $saved;
	$GLOBALS['wpdb']->query( 'DELETE FROM `' . $GLOBALS['wpdb']->options . "` WHERE option_name='bsc_chat_pending_receipts'" );
}

/** Cuerpo JSON de un lote de WhatsApp. */
function can01_batch( array $messages = array(), array $statuses = array(), string $phone = CAN01_PHONE, string $waba = CAN01_WABA, string $field = 'messages' ): string {
	$value = array(
		'messaging_product' => 'whatsapp',
		'metadata'          => array( 'display_phone_number' => '15550000000', 'phone_number_id' => $phone ),
		'contacts'          => array( array( 'profile' => array( 'name' => 'Clienta de ensayo' ), 'wa_id' => CAN01_SENDER ) ),
	);
	if ( array() !== $messages ) {
		$value['messages'] = $messages;
	}
	if ( array() !== $statuses ) {
		$value['statuses'] = $statuses;
	}
	return (string) json_encode( array( 'object' => 'whatsapp_business_account', 'entry' => array( array( 'id' => $waba, 'changes' => array( array( 'field' => $field, 'value' => $value ) ) ) ) ) );
}

function can01_text( string $id, string $text, int $ago = 5 ): array {
	return array( 'from' => CAN01_SENDER, 'id' => $id, 'timestamp' => (string) ( time() - $ago ), 'type' => 'text', 'text' => array( 'body' => $text ) );
}

function can01_status( string $id, string $status, int $ago = 3, ?string $callback = null ): array {
	return array( 'id' => $id, 'status' => $status, 'timestamp' => (string) ( time() - $ago ), 'recipient_id' => CAN01_SENDER ) + ( null === $callback ? array() : array( 'biz_opaque_callback_data' => $callback ) );
}

/** Acuses aparcados, leídos de la base (el almacén real de Receipts). */
function can01_parked(): array {
	$raw = $GLOBALS['wpdb']->get_var( 'SELECT option_value FROM `' . $GLOBALS['wpdb']->options . "` WHERE option_name='bsc_chat_pending_receipts'" );
	$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
	return is_array( $data ) ? $data : array();
}

function can01_sign( string $raw, string $secret = CAN01_SECRET ): string {
	return 'sha256=' . hash_hmac( 'sha256', $raw, $secret );
}

function can01_post( string $raw, ?string $signature, string $channel = 'whatsapp' ): mixed {
	$route   = $GLOBALS['routes'][ 'POST /webhooks/' . $channel ] ?? null;
	qa07_check( null !== $route, 'ruta POST registrada: ' . $channel );
	$headers = null === $signature ? array() : array( 'x-hub-signature-256' => $signature );
	return $route['callback']( new WP_REST_Request( 'POST', '/bsc-chat/v1/webhooks/' . $channel, array(), array(), array(), '', '', $headers, $raw ) );
}

function can01_send_signed( string $raw ): WP_REST_Response {
	$response = can01_post( $raw, can01_sign( $raw ) );
	qa07_check( $response instanceof WP_REST_Response, 'respuesta REST' );
	return $response;
}

function can01_get( array $query, string $channel = 'whatsapp' ): WP_REST_Response {
	$route = $GLOBALS['routes'][ 'GET /webhooks/' . $channel ] ?? null;
	qa07_check( null !== $route, 'ruta GET registrada: ' . $channel );
	return $route['callback']( new WP_REST_Request( 'GET', '/bsc-chat/v1/webhooks/' . $channel, array(), array(), $query, '', '' ) );
}

/** Lo que WordPress escribiría en el cuerpo de una respuesta de reto. */
function can01_served( WP_REST_Response $response ): string {
	$request = new WP_REST_Request( 'GET', '/bsc-chat/v1/webhooks/whatsapp', array(), array(), array(), '', '' );
	ob_start();
	foreach ( $GLOBALS['hooks']['rest_pre_serve_request'] ?? array() as $entry ) {
		if ( true === call_user_func( $entry[0], false, $response, $request ) ) {
			break;
		}
	}
	return (string) ob_get_clean();
}

function can01_clock(): \BSC\Chat\Ports\Clock {
	require_once dirname( __DIR__ ) . '/Fakes/FixedClock.php';
	return new \BSC\Chat\Tests\Fakes\FixedClock( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
}

function can01_events(): int {
	return qa07_count( 'events' );
}

function can01_thread(): string {
	$id = $GLOBALS['wpdb']->get_var( 'SELECT id FROM `' . qa07_table( 'threads' ) . '` ORDER BY last_activity_at DESC LIMIT 1' );
	qa07_check( is_string( $id ) && '' !== $id, 'hay un hilo' );
	return $id;
}

/** Deja el hilo en manos de una asesora, como hace qa07_thread, para que su respuesta salga por el transporte. */
function can01_claim( string $thread, int $owner ): void {
	qa07_check( false !== $GLOBALS['wpdb']->query( 'UPDATE `' . qa07_table( 'threads' ) . "` SET owner_id={$owner}, state='human', waiting_since=NULL WHERE id='{$thread}'" ), 'tomar el hilo' );
}

function can01_reply( string $thread, int $user, string $text ): mixed {
	$row = array( 'operation' => 'Inbox_send', 'method' => 'POST', 'path' => '/threads/{thread_id}/messages' );
	return qa07_call( $row, $user, 'valid', array( 'version' => qa07_version( $thread ), 'text' => $text ), array(), array( 'thread_id' => $thread ), true );
}

/** Mensajes salientes de una persona o del bot en el hilo, con su estado de entrega. */
function can01_outbound( string $thread ): array {
	return $GLOBALS['wpdb']->get_results( 'SELECT id,author,delivery,(provider_key IS NOT NULL) AS keyed FROM `' . qa07_table( 'messages' ) . "` WHERE thread_id='{$thread}' AND author IN ('agent','bot') ORDER BY sequence_no" );
}

function can01_job( string $message ): array {
	$row = $GLOBALS['wpdb']->get_row( 'SELECT id,state,attempts,last_reason,TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),due_at) AS wait FROM `' . qa07_table( 'jobs' ) . "` WHERE kind='message.send' AND ref_id='{$message}'" );
	qa07_check( is_array( $row ), 'trabajo de envío' );
	return $row;
}

/** Adelanta el trabajo al presente y lo ejecuta con el gancho real. */
function can01_run_due( string $job ): void {
	$GLOBALS['wpdb']->query( 'UPDATE `' . qa07_table( 'jobs' ) . "` SET due_at=UTC_TIMESTAMP(6) - INTERVAL 5 SECOND WHERE id='{$job}' AND state='pending'" );
	qa07_do( 'bsc_chat_job', $job );
}

/** Hilo de WhatsApp creado por el webhook firmado, tomado por la asesora y con la bandeja vaciada. */
function can01_open_thread( Can01Http $http, int $owner ): string {
	qa07_same( can01_send_signed( can01_batch( array( can01_text( 'wamid.IN.' . bin2hex( random_bytes( 4 ) ), 'Hola, ¿tienen el sérum?' ) ) ) )->status, 200, 'ingreso firmado' );
	qa07_drain();
	$thread = can01_thread();
	can01_claim( $thread, $owner );
	return $thread;
}

$GLOBALS['can01_scenarios'] = array(
	// Sin cuenta y claves completas no hay ruta; con ellas, GET y POST de WhatsApp.
	'can01_ruta_y_reto'      => static function (): void {
		$saved = $GLOBALS['routes'];
		$GLOBALS['routes'] = array();
		qa07_do( 'rest_api_init' );
		$bare = array_filter( array_keys( $GLOBALS['routes'] ), static fn( string $key ): bool => str_contains( $key, '/webhooks' ) );
		qa07_same( array_values( $bare ), array(), 'sin configuración de Meta no hay ruta pública' );
		foreach ( array( 'waba_id', 'app_secret', 'verify_token', 'token', 'version' ) as $missing ) {
			Module::override( 'meta', array_diff_key( array( 'waba_id' => CAN01_WABA, 'app_secret' => CAN01_SECRET, 'verify_token' => CAN01_VERIFY, 'token' => CAN01_TOKEN, 'version' => 'v22.0' ), array( $missing => 1 ) ) );
			Module::override( 'http', new Can01Http() );
			$GLOBALS['routes'] = array();
			qa07_do( 'rest_api_init' );
			qa07_check( array() === array_filter( array_keys( $GLOBALS['routes'] ), static fn( string $key ): bool => str_contains( $key, '/webhooks' ) ), 'sin ' . $missing . ' no hay ruta' );
		}
		Module::override( 'meta', null );
		Module::override( 'http', null );
		$GLOBALS['routes'] = $saved;

		[ , $saved ] = can01_up();
		try {
			foreach ( array( 'GET /webhooks/whatsapp', 'POST /webhooks/whatsapp' ) as $key ) {
				qa07_check( isset( $GLOBALS['routes'][ $key ] ), 'registrada: ' . $key );
				qa07_same( '__return_true', $GLOBALS['routes'][ $key ]['permission_callback'], 'ruta pública con autenticación de proveedor: ' . $key );
			}
			$ok = can01_get( array( 'hub.mode' => 'subscribe', 'hub.verify_token' => CAN01_VERIFY, 'hub.challenge' => '1158201444' ) );
			qa07_same( array( $ok->status, $ok->data ), array( 200, '1158201444' ), 'reto válido' );
			qa07_same( can01_served( $ok ), '1158201444', 'el reto sale literal, sin comillas ni envoltorio' );
			// El mismo reto con guiones bajos (así lo entrega PHP a partir de `hub.`).
			qa07_same( can01_get( array( 'hub_mode' => 'subscribe', 'hub_verify_token' => CAN01_VERIFY, 'hub_challenge' => 'abc_123' ) )->status, 200, 'reto con nombres normalizados por PHP' );
			$bad = array(
				'token ajeno'      => array( 'hub.mode' => 'subscribe', 'hub.verify_token' => 'otro', 'hub.challenge' => '1' ),
				'modo inválido'    => array( 'hub.mode' => 'unsubscribe', 'hub.verify_token' => CAN01_VERIFY, 'hub.challenge' => '1' ),
				'sin reto'         => array( 'hub.mode' => 'subscribe', 'hub.verify_token' => CAN01_VERIFY ),
				'reto con marcado' => array( 'hub.mode' => 'subscribe', 'hub.verify_token' => CAN01_VERIFY, 'hub.challenge' => '<script>' ),
				'sin token'        => array( 'hub.mode' => 'subscribe', 'hub.challenge' => '1' ),
			);
			foreach ( $bad as $label => $query ) {
				$response = can01_get( $query );
				qa07_same( array( $response->status, can01_served( $response ) ), array( 403, '' ), 'reto rechazado: ' . $label );
				qa07_check( ! str_contains( (string) json_encode( $response->data ), CAN01_VERIFY ), 'el rechazo no repite el token' );
			}
			// Instagram no está conectado por esta ficha: la ruta existe en el contrato, pero sin cuenta responde 403.
			qa07_same( can01_get( array( 'hub.mode' => 'subscribe', 'hub.verify_token' => CAN01_VERIFY, 'hub.challenge' => '1' ), 'instagram' )->status, 403, 'Instagram sin cuenta' );
		} finally {
			can01_down( $saved );
		}
		++$GLOBALS['can01_passed'];
	},
	// La firma se calcula sobre los bytes recibidos; número y cuenta ajenos no guardan nada.
	'can01_firma_y_ajenos'   => static function (): void {
		[ $http, $saved ] = can01_up();
		try {
			$raw = can01_batch( array( can01_text( 'wamid.IN.firma', 'Hola' ) ) );
			$before = can01_events();
			$signed = can01_sign( $raw );
			$rejected = array(
				'sin cabecera'          => can01_post( $raw, null ),
				'secreto ajeno'         => can01_post( $raw, can01_sign( $raw, 'otro-secreto' ) ),
				'sin prefijo'           => can01_post( $raw, substr( $signed, 7 ) ),
				'hexadecimal en mayúsc.' => can01_post( $raw, 'sha256=' . strtoupper( substr( $signed, 7 ) ) ),
				'un byte de más'        => can01_post( $raw . ' ', $signed ),
				'mismo JSON reformateado' => can01_post( (string) json_encode( json_decode( $raw, true ), JSON_PRETTY_PRINT ), $signed ),
			);
			foreach ( $rejected as $label => $response ) {
				qa07_same( array( $response->status, $response->data ), array( 403, array( 'code' => 'forbidden' ) ), 'firma rechazada: ' . $label );
			}
			qa07_same( can01_events(), $before, 'una firma inválida no guarda nada' );
			// Firma válida sobre los mismos bytes: aceptado y guardado.
			qa07_same( can01_post( $raw, $signed )->status, 200, 'firma válida' );
			qa07_check( can01_events() > $before, 'el evento firmado queda guardado' );
			qa07_check( \BSC\Chat\Infrastructure\Meta\Signature::valid( $raw, $signed, CAN01_SECRET ) && ! \BSC\Chat\Infrastructure\Meta\Signature::valid( $raw, $signed, '' ), 'Signature: válida con secreto, nunca con secreto vacío' );

			// Número y cuenta empresarial ajenos: 403 y nada guardado, incluso con firma válida.
			qa07_reset();
			$before = can01_events();
			foreach ( array(
				'número ajeno'  => can01_batch( array( can01_text( 'wamid.IN.a1', 'Hola' ) ), array(), 'numero-de-otra-cuenta' ),
				'cuenta ajena'  => can01_batch( array( can01_text( 'wamid.IN.a2', 'Hola' ) ), array(), CAN01_PHONE, 'WABA-AJENA' ),
			) as $label => $body ) {
				qa07_same( can01_send_signed( $body )->status, 403, $label );
			}
			$mixed = json_decode( can01_batch( array( can01_text( 'wamid.IN.a3', 'Hola' ) ) ), true );
			$mixed['entry'][0]['changes'][] = json_decode( can01_batch( array( can01_text( 'wamid.IN.a4', 'Hola' ) ), array(), 'numero-de-otra-cuenta' ), true )['entry'][0]['changes'][0];
			qa07_same( can01_send_signed( (string) json_encode( $mixed ) )->status, 403, 'un cambio ajeno invalida todo el lote' );
			qa07_same( can01_events(), $before, 'número o cuenta ajenos no guardan nada, ni siquiera el cambio válido del mismo lote' );

			// Cuerpos mal formados, de otro objeto o demasiado grandes.
			qa07_same( can01_send_signed( '{"object":' )->status, 400, 'JSON inválido firmado' );
			qa07_same( can01_send_signed( (string) json_encode( array( 'object' => 'page', 'entry' => array() ) ) )->status, 400, 'objeto de otra plataforma' );
			qa07_same( can01_send_signed( str_repeat( 'a', 1048577 ) )->status, 413, 'más de 1 MiB' );
			// Un campo que no es `messages` (plantillas, calidad) se acusa sin guardar nada: así Meta no repite sin fin.
			$template_update = (string) json_encode( array( 'object' => 'whatsapp_business_account', 'entry' => array( array( 'id' => CAN01_WABA, 'changes' => array( array( 'field' => 'message_template_status_update', 'value' => array( 'event' => 'APPROVED' ) ) ) ) ) ) );
			qa07_same( array( can01_send_signed( $template_update )->status, can01_events() ), array( 200, $before ), 'otro campo del webhook: acusado y sin guardar' );
			qa07_same( count( $http->calls ), 0, 'ninguna petición de salida durante la recepción' );
		} finally {
			can01_down( $saved );
		}
		++$GLOBALS['can01_passed'];
	},

	// Un fallo de almacenamiento devuelve 503 para que Meta repita el lote.
	'can01_almacenamiento_caido' => static function (): void {
		$saved = $GLOBALS['routes'];
		$GLOBALS['routes'] = array();
		try {
			$adapter = new \BSC\Chat\Infrastructure\Meta\WhatsApp( new \BSC\Chat\Infrastructure\Meta\Transport( 'whatsapp', 'v22.0', array( CAN01_PHONE => array( 'destination' => CAN01_DEST, 'token' => CAN01_TOKEN ) ), can01_clock(), static fn(): array => array() ) );
			$controller = \BSC\Chat\Http\MetaEndpoints::whatsapp( array( 'account' => CAN01_PHONE, 'waba_id' => CAN01_WABA, 'app_secret' => CAN01_SECRET, 'verify_token' => CAN01_VERIFY ), $adapter, static function ( array $events ): void {
				throw new RuntimeException( 'storage_failed' );
			} );
			qa07_check( null !== $controller, 'controlador registrado' );
			$raw      = can01_batch( array( can01_text( 'wamid.IN.caida', 'Hola' ) ) );
			$response = can01_post( $raw, can01_sign( $raw ) );
			qa07_same( array( $response->status, $response->data ), array( 503, array( 'code' => 'unavailable' ) ), 'almacenamiento caído: error recuperable sin detalle' );
			// Configuración incompleta: no hay controlador ni ruta.
			qa07_same( \BSC\Chat\Http\MetaEndpoints::whatsapp( array( 'account' => CAN01_PHONE, 'waba_id' => CAN01_WABA, 'app_secret' => '', 'verify_token' => CAN01_VERIFY ), $adapter, static fn( array $events ) => null ), null, 'sin secreto de la app no hay endpoint' );
		} finally {
			$GLOBALS['routes'] = $saved;
		}
		++$GLOBALS['can01_passed'];
	},

	// Lote repetido o invertido: un turno y una salida. El texto sale por el transporte inyectado con el ID del proveedor guardado.
	'can01_idempotencia_y_salida' => static function (): void {
		[ $http, $saved ] = can01_up();
		try {
			$asesora = QA07_USER['asesora'];
			$one     = can01_batch( array( can01_text( 'wamid.IN.uno', 'Hola, ¿tienen el sérum?', 9 ) ) );
			$two     = can01_batch( array( can01_text( 'wamid.IN.dos', '¿Cuánto cuesta?', 8 ), can01_text( 'wamid.IN.uno', 'Hola, ¿tienen el sérum?', 9 ) ) );
			qa07_same( can01_send_signed( $one )->status, 200, 'primer lote' );
			qa07_drain();
			$thread = can01_thread();
			$turns  = qa07_count( 'jobs', "kind='assistant.turn'" );
			$counts = fn(): array => array( qa07_count( 'threads' ), qa07_count( 'messages', "author='customer'" ), can01_events(), qa07_count( 'jobs', "kind='meta_ingest_whatsapp'" ) );
			qa07_same( array( qa07_count( 'threads' ), qa07_count( 'messages', "author='customer'" ), $turns ), array( 1, 1, 1 ), 'un hilo, un mensaje y un turno' );
			// El mismo lote tres veces y otro con el mensaje repetido y uno nuevo, en cualquier orden.
			foreach ( array( $one, $one, $one ) as $repeat ) {
				qa07_same( can01_send_signed( $repeat )->status, 200, 'lote repetido acusado' );
			}
			qa07_drain();
			qa07_same( array( qa07_count( 'threads' ), qa07_count( 'messages', "author='customer'" ), qa07_count( 'jobs', "kind='assistant.turn'" ) ), array( 1, 1, 1 ), 'el lote repetido no crea hilo, mensaje ni turno' );
			qa07_same( can01_send_signed( $two )->status, 200, 'lote con un mensaje nuevo y uno repetido' );
			qa07_drain();
			qa07_same( array( qa07_count( 'threads' ), qa07_count( 'messages', "author='customer'" ) ), array( 1, 2, ), 'solo el mensaje nuevo se añade' );
			$settled = $counts();
			qa07_same( can01_send_signed( $two )->status, 200, 'el lote invertido otra vez' );
			qa07_drain();
			qa07_same( $counts(), $settled, 'repetir el lote no cambia nada' );

			// Salida: la respuesta de la asesora sale una sola vez por el transporte HTTP inyectado.
			can01_claim( $thread, $asesora );
			qa07_ok( can01_reply( $thread, $asesora, 'Sí, tenemos el sérum. Te cuento.' ), 202, 'respuesta de la asesora' );
			Module::flush();
			qa07_drain();
			qa07_same( count( $http->calls ), 1, 'una sola petición de salida' );
			[ $url, $token, $payload ] = $http->calls[0];
			qa07_same( $url, 'https://graph.facebook.com/v22.0/' . CAN01_DEST . '/messages', 'destino fijo de la cuenta y versión fijada' );
			qa07_same( $token, CAN01_TOKEN, 'el token sale solo como argumento de cabecera' );
			qa07_check( ! str_contains( $url, CAN01_TOKEN ) && ! str_contains( (string) json_encode( $payload ), CAN01_TOKEN ), 'el token no va en la URL ni en el cuerpo' );
			$out = can01_outbound( $thread );
			$job = can01_job( $out[0]['id'] );
			qa07_same( $payload['biz_opaque_callback_data'] ?? null, $job['id'], 'el ID del trabajo viaja como biz_opaque_callback_data para conciliar el acuse' );
			unset( $payload['biz_opaque_callback_data'] );
			qa07_same( $payload, array( 'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => CAN01_SENDER, 'type' => 'text', 'text' => array( 'body' => 'Sí, tenemos el sérum. Te cuento.' ) ), 'cuerpo del envío' );
			qa07_same( array( count( $out ), $out[0]['delivery'], $out[0]['keyed'] ), array( 1, 'accepted', '1' ), 'un mensaje saliente aceptado con el ID del proveedor guardado' );
			$job = can01_job( $out[0]['id'] );
			qa07_same( array( $job['state'], $job['attempts'] ), array( 'done', '1' ), 'trabajo hecho en un intento' );
			// Ejecutar otra vez el mismo trabajo (reentrega de la cola) no reenvía.
			qa07_do( 'bsc_chat_job', $job['id'] );
			Module::flush();
			qa07_drain();
			qa07_same( count( $http->calls ), 1, 'reejecutar el trabajo no duplica la salida' );
		} finally {
			can01_down( $saved );
		}
		++$GLOBALS['can01_passed'];
	},

	// Acuses enviados, entregados y leídos: fuera de orden no retroceden, repetidos no cambian nada, y uno temprano se aplica después.
	'can01_acuses'           => static function (): void {
		[ $http, $saved ] = can01_up();
		try {
			$asesora = QA07_USER['asesora'];
			$thread  = can01_open_thread( $http, $asesora );
			qa07_ok( can01_reply( $thread, $asesora, 'Te escribo con el detalle.' ), 202, 'respuesta' );
			Module::flush();
			qa07_drain();
			$out = can01_outbound( $thread );
			qa07_same( array( count( $out ), $out[0]['delivery'] ), array( 1, 'accepted' ), 'enviado y aceptado' );
			$wamid  = 'wamid.OUT.1';
			$state  = static fn(): string => (string) can01_outbound( $thread )[0]['delivery'];
			// La marca de tiempo se fija una vez: el acuse «repetido» debe ser idéntico aunque pase un segundo entre envíos.
			$now    = time();
			$post   = static function ( string $status, int $ago ) use ( $wamid, $now ): void {
				$ack = array( 'timestamp' => (string) ( $now - $ago ) ) + can01_status( $wamid, $status, $ago );
				qa07_same( can01_send_signed( can01_batch( array(), array( $ack ) ) )->status, 200, 'acuse ' . $status );
				qa07_drain();
			};
			// Orden invertido: leído, entregado, enviado.
			$post( 'read', 1 );
			qa07_same( $state(), 'read', 'leído' );
			$post( 'delivered', 2 );
			qa07_same( $state(), 'read', 'un entregado tardío no retrocede un leído' );
			$post( 'sent', 3 );
			qa07_same( $state(), 'read', 'un enviado tardío no retrocede un leído' );
			// El mismo acuse repetido (mismo ID, estado y marca de tiempo) no se procesa dos veces.
			$events = can01_events();
			$post( 'read', 1 );
			qa07_same( can01_events(), $events, 'un acuse repetido no se vuelve a guardar' );
			// Un fallo posterior a una aceptación no la deshace: la regla del dominio no retrocede.
			$post( 'failed', 0 );
			qa07_same( $state(), 'read', 'un fallido tardío no retrocede un leído' );
			qa07_same( count( $http->calls ), 1, 'los acuses nunca disparan una salida' );

			// Entregado primero y leído después, ambos desde «aceptado».
			qa07_ok( can01_reply( $thread, $asesora, 'Segundo mensaje.' ), 202, 'segunda respuesta' );
			Module::flush();
			qa07_drain();
			$second = static fn(): string => (string) can01_outbound( $thread )[1]['delivery'];
			qa07_same( $second(), 'accepted', 'segundo mensaje aceptado' );
			qa07_same( can01_send_signed( can01_batch( array(), array( can01_status( 'wamid.OUT.2', 'delivered', 2 ) ) ) )->status, 200, 'entregado' );
			qa07_drain();
			qa07_same( $second(), 'delivered', 'entregado' );
			qa07_same( can01_send_signed( can01_batch( array(), array( can01_status( 'wamid.OUT.2', 'sent', 3 ) ) ) )->status, 200, 'enviado tardío' );
			qa07_drain();
			qa07_same( $second(), 'delivered', 'enviado tardío no retrocede un entregado' );

			// Un acuse que llega antes de que el envío guarde su ID se aparca y se aplica cuando el ID existe.
			qa07_same( can01_send_signed( can01_batch( array(), array( can01_status( 'wamid.OUT.temprano', 'read', 1 ) ) ) )->status, 200, 'acuse temprano' );
			qa07_drain();
			qa07_same( count( can01_parked() ), 1, 'el acuse sin mensaje queda aparcado' );
			$http->queue[] = Can01Http::ok( 'wamid.OUT.temprano' );
			qa07_ok( can01_reply( $thread, $asesora, 'Tercer mensaje.' ), 202, 'tercera respuesta' );
			Module::flush();
			qa07_drain();
			qa07_same( (string) can01_outbound( $thread )[2]['delivery'], 'read', 'el acuse aparcado se aplica al guardarse el ID' );
			qa07_same( count( can01_parked() ), 0, 'nada queda aparcado' );
			// Estados que el módulo no conoce no rompen ni se aplican.
			qa07_same( can01_send_signed( can01_batch( array(), array( can01_status( 'wamid.OUT.1', 'deleted', 0 ) ) ) )->status, 200, 'estado desconocido acusado' );
			qa07_drain();
			qa07_same( $state(), 'read', 'un estado desconocido no cambia nada' );
		} finally {
			can01_down( $saved );
		}
		++$GLOBALS['can01_passed'];
	},


	// Recepción interrumpida: el lote guardado y no procesado se completa una sola vez, aunque Meta lo reenvíe.
	'can01_interrupcion'     => static function (): void {
		[ $http, $saved ] = can01_up();
		try {
			$raw = can01_batch( array( can01_text( 'wamid.IN.corte', 'Hola' ), can01_text( 'wamid.IN.corte2', 'Sigo aquí', 4 ) ) );
			qa07_same( can01_send_signed( $raw )->status, 200, 'lote acusado tras guardarlo' );
			// «Corte»: el trabajo de procesamiento no llegó a correr. Nada se perdió y todavía no hay hilo.
			$pending = qa07_count( 'jobs', "kind='meta_ingest_whatsapp' AND state='pending'" );
			qa07_same( array( qa07_count( 'threads' ), $pending ), array( 0, 2 ), 'guardado y sin procesar' );
			$GLOBALS['queue'] = array();
			// Meta no vio el acuse a tiempo y repite el lote: no se duplica el trabajo.
			qa07_same( can01_send_signed( $raw )->status, 200, 'reenvío del lote' );
			qa07_same( qa07_count( 'jobs', "kind='meta_ingest_whatsapp'" ), 2, 'el reenvío no añade trabajos' );
			// La recuperación vuelve a planificar lo pendiente y lo procesa una vez.
			Module::flush();
			qa07_drain();
			qa07_same( array( qa07_count( 'threads' ), qa07_count( 'messages', "author='customer'" ), qa07_count( 'jobs', "kind='meta_ingest_whatsapp' AND state='done'" ) ), array( 1, 2, 2 ), 'un hilo, dos mensajes, dos trabajos hechos' );
			qa07_same( count( $http->calls ), 0, 'recibir no envía nada' );
			qa07_same( can01_send_signed( $raw )->status, 200, 'reenvío tras procesar' );
			Module::flush();
			qa07_drain();
			qa07_same( array( qa07_count( 'threads' ), qa07_count( 'messages', "author='customer'" ) ), array( 1, 2 ), 'nada se duplica después' );
		} finally {
			can01_down( $saved );
		}
		++$GLOBALS['can01_passed'];
	},

	// 429 y 5xx se reintentan con espera creciente; un 4xx de política no; un timeout deja el envío incierto y no se repite.
	'can01_errores_del_proveedor' => static function (): void {
		[ $http, $saved ] = can01_up();
		try {
			$asesora = QA07_USER['asesora'];
			$thread  = can01_open_thread( $http, $asesora );
			$fail    = static fn( int $status, array $body = array() ): array => array( 'status' => $status, 'body' => $body );
			$send    = static function ( string $text ) use ( $thread, $asesora ): array {
				$before = count( can01_outbound( $thread ) );
				qa07_ok( can01_reply( $thread, $asesora, $text ), 202, 'respuesta: ' . $text );
				Module::flush();
				qa07_drain();
				$out = can01_outbound( $thread );
				qa07_same( count( $out ), $before + 1, 'un mensaje nuevo' );
				return $out[ $before ];
			};
			$wait   = static fn( array $job, int $seconds ): bool => abs( (int) $job['wait'] - $seconds ) <= 3;
			$near   = static fn( string $id ): array => can01_job( $id );

			// 429, luego un código de tasa, luego éxito: espera de 30 s y de 120 s, un solo mensaje entregado.
			$http->queue = array( $fail( 429, array( 'error' => array( 'code' => 80007 ) ) ), $fail( 400, array( 'error' => array( 'code' => 131056 ) ) ), Can01Http::ok( 'wamid.RETRY.1' ) );
			$m1  = $send( 'Mensaje con reintentos' );
			$job = $near( $m1['id'] );
			qa07_same( array( $m1['delivery'], $job['state'], $job['attempts'] ), array( 'pending', 'pending', '1' ), 'tras el 429: pendiente de reintento' );
			qa07_check( $wait( $job, 30 ), 'primera espera de 30 s: ' . $job['wait'] );
			can01_run_due( $job['id'] );
			$job = $near( $m1['id'] );
			qa07_same( array( $job['state'], $job['attempts'] ), array( 'pending', '2' ), 'tras el código de tasa: segundo reintento' );
			qa07_check( $wait( $job, 120 ), 'segunda espera de 120 s: ' . $job['wait'] );
			can01_run_due( $job['id'] );
			$out = can01_outbound( $thread );
			qa07_same( array( $out[0]['delivery'], $out[0]['keyed'], count( $http->calls ), $near( $m1['id'] )['state'] ), array( 'accepted', '1', 3, 'done' ), 'al tercer intento sale una sola vez' );
			qa07_same( array_column( array_map( static fn( array $call ): array => array( 'to' => $call[2]['to'] ), $http->calls ), 'to' ), array( CAN01_SENDER, CAN01_SENDER, CAN01_SENDER ), 'todos los intentos al mismo destino' );

			// 429 persistente: espera creciente (30, 120, 600) y fallo definitivo al cuarto intento, sin más peticiones. El mensaje
			// queda «fallido» (no «pendiente»), que la bandeja distingue, y la asesora lo repite con un envío nuevo.
			$http->calls = array();
			$http->queue = array( $fail( 429 ), $fail( 429 ), $fail( 429 ), $fail( 429 ), Can01Http::ok( 'wamid.NUNCA' ) );
			$m2   = $send( 'Mensaje con proveedor saturado' );
			$seen = array();
			for ( $try = 1; $try <= 3; $try++ ) {
				$job    = $near( $m2['id'] );
				$seen[] = array( $job['state'], (int) $job['attempts'], (int) round( (int) $job['wait'], -1 ) );
				can01_run_due( $job['id'] );
			}
			$job = $near( $m2['id'] );
			qa07_same( array( $job['state'], (int) $job['attempts'], count( $http->calls ) ), array( 'failed', 4, 4 ), 'cuarto intento fallido: definitivo' );
			qa07_same( array_column( $seen, 2 ), array( 30, 120, 600 ), 'esperas crecientes 30, 120 y 600 s' );
			qa07_same( can01_outbound( $thread )[1]['delivery'], 'failed', 'agotados los intentos el mensaje queda fallido, no pendiente' );
			qa07_do( 'bsc_chat_job', $job['id'] );
			qa07_same( count( $http->calls ), 4, 'un trabajo fallido no vuelve a salir' );
			// Reintento de la asesora con el mecanismo existente: un envío nuevo, que sale una vez.
			$http->queue = array( Can01Http::ok( 'wamid.REINTENTO' ) );
			$again = $send( 'Mensaje con proveedor saturado' );
			qa07_same( array( $again['delivery'], $again['keyed'], count( $http->calls ) ), array( 'accepted', '1', 5 ), 'la asesora repite el mensaje fallido y sale una vez' );
			qa07_same( can01_outbound( $thread )[1]['delivery'], 'failed', 'el fallido original se conserva como registro' );

			// Un 5xx NO se repite a ciegas (la Cloud API no tiene idempotencia): incierto, con cuerpo o sin él.
			foreach ( array( '500 sin cuerpo' => $fail( 500 ), '502 con cuerpo' => $fail( 502, array( 'error' => array( 'code' => 1 ) ) ), '503 ilegible' => $fail( 503, array( 'x' => 'y' ) ), '504' => $fail( 504 ) ) as $label => $outcome ) {
				$http->calls = array();
				$http->queue = array( $outcome, Can01Http::ok( 'wamid.NUNCA5' ) );
				$m   = $send( 'Mensaje 5xx ' . $label );
				$job = $near( $m['id'] );
				qa07_same( array( $m['delivery'], $job['state'], count( $http->calls ) ), array( 'uncertain', 'uncertain', 1 ), '5xx incierto sin reintento: ' . $label );
				qa07_do( 'bsc_chat_job', $job['id'] );
				Module::flush();
				qa07_drain();
				qa07_same( count( $http->calls ), 1, 'un 5xx no se repite solo: ' . $label );
			}
			// Un código de tasa dentro de un 5xx no cuenta como rechazo claro: sigue incierto.
			$http->calls = array();
			$http->queue = array( $fail( 500, array( 'error' => array( 'code' => 130429 ) ) ) );
			qa07_same( $send( 'Mensaje 500 con código de tasa' )['delivery'], 'uncertain', 'un 500 es incierto aunque traiga un código de tasa' );

			// 4xx de política: ventana de 24 h, plantilla, token o destinatario. Un intento y fallo definitivo.
			foreach ( array( 'ventana de 24 h' => array( 400, 131047 ), 'plantilla pausada' => array( 400, 132015 ), 'token revocado' => array( 401, 190 ), 'sin permiso' => array( 403, 200 ), 'destinatario inválido' => array( 400, 131026 ) ) as $label => $case ) {
				$http->calls = array();
				$http->queue = array( $fail( $case[0], array( 'error' => array( 'code' => $case[1] ) ) ), Can01Http::ok( 'wamid.NUNCA2' ) );
				$m   = $send( 'Mensaje 4xx ' . $label );
				$job = $near( $m['id'] );
				qa07_same( array( $m['delivery'], $job['state'], count( $http->calls ) ), array( 'failed', 'failed', 1 ), '4xx de política sin reintento: ' . $label );
				qa07_same( count( $GLOBALS['queue'] ), 0, 'nada vuelve a la cola: ' . $label );
			}

			// Un código de tasa dentro de un 400 sí es transitorio.
			$http->calls = array();
			$http->queue = array( $fail( 400, array( 'error' => array( 'code' => 130429 ) ) ), Can01Http::ok( 'wamid.TASA' ) );
			$m   = $send( 'Mensaje con límite de tasa' );
			$job = $near( $m['id'] );
			qa07_same( array( $m['delivery'], $job['state'] ), array( 'pending', 'pending' ), 'código 130429: reintento' );

			// Timeout o respuesta ilegible: incierto. Nadie sabe si salió, así que no se repite.
			foreach ( array( 'timeout' => new RuntimeException( 'timeout' ), 'cuerpo ilegible' => array( 'status' => 200, 'body' => array() ), 'estado 408' => $fail( 408 ) ) as $label => $outcome ) {
				$http->calls = array();
				$http->queue = array( $outcome, Can01Http::ok( 'wamid.NUNCA3' ) );
				$m   = $send( 'Mensaje incierto ' . $label );
				$job = $near( $m['id'] );
				qa07_same( array( $m['delivery'], $job['state'], count( $http->calls ) ), array( 'uncertain', 'uncertain', 1 ), 'incierto sin reenvío: ' . $label );
				qa07_do( 'bsc_chat_job', $job['id'] );
				Module::flush();
				qa07_drain();
				qa07_same( count( $http->calls ), 1, 'un incierto no se repite solo: ' . $label );
			}
		} finally {
			can01_down( $saved );
		}
		++$GLOBALS['can01_passed'];
	},

	// Sin pausa levantada, sin clave o con la cuenta desconocida no sale nada. Fuera de ventana solo sale una plantilla aprobada.
	'can01_cortes_y_politicas' => static function (): void {
		[ $http, $saved ] = can01_up( array(), false );
		try {
			$asesora = QA07_USER['asesora'];
			$thread  = can01_open_thread( $http, $asesora );
			$reply   = static function ( string $text ) use ( $thread, $asesora ): array {
				qa07_ok( can01_reply( $thread, $asesora, $text ), 202, 'respuesta aceptada para envío: ' . $text );
				Module::flush();
				qa07_drain();
				$out = can01_outbound( $thread );
				return $out[ count( $out ) - 1 ];
			};
			// 1. Canal en pausa (así arranca): el mensaje se cancela y no sale.
			$paused = $reply( 'Con el canal en pausa' );
			qa07_same( array( $paused['delivery'], count( $http->calls ) ), array( 'cancelled', 0 ), 'pausa: cancelado y sin petición' );
			// 2. Sin pausa pero sin token: no hay transporte de Meta. (En simulación el resto cae al transporte simulado; el corte de
			// la salida real, sin clave, se comprueba en el escenario supervisado.)
			$GLOBALS['can01_was_paused'] = can01_pause( false );
			Module::override( 'meta', array( 'destination' => CAN01_DEST, 'waba_id' => CAN01_WABA, 'app_secret' => CAN01_SECRET, 'verify_token' => CAN01_VERIFY, 'version' => 'v22.0' ) );
			qa07_same( array( ( new ReflectionMethod( Module::class, 'meta_config' ) )->invoke( null ), ( new ReflectionMethod( Module::class, 'meta_transport' ) )->invoke( null ) ), array( null, null ), 'sin token no hay configuración ni transporte de Meta' );
			// 3. Sin cliente HTTP (el adaptador real no está conectado): tampoco sale.
			Module::override( 'meta', array( 'destination' => CAN01_DEST, 'waba_id' => CAN01_WABA, 'app_secret' => CAN01_SECRET, 'verify_token' => CAN01_VERIFY, 'token' => CAN01_TOKEN, 'version' => 'v22.0' ) );
			Module::override( 'http', null );
			$none = ( new ReflectionMethod( Module::class, 'meta_transport' ) )->invoke( null );
			qa07_same( $none, null, 'sin cliente HTTP no hay transporte de Meta' );
			// 4. Con todo completo sale, y con otra cuenta configurada en el hilo no: el transporte solo conoce su cuenta.
			Module::override( 'http', $http );
			$ok = $reply( 'Con todo en orden' );
			qa07_same( array( $ok['delivery'], count( $http->calls ) ), array( 'accepted', 1 ), 'con cuenta, clave, cliente y canal activo: sale' );
			$transport = ( new ReflectionMethod( Module::class, 'meta_transport' ) )->invoke( null );
			qa07_check( $transport instanceof \BSC\Chat\Infrastructure\Meta\Transport && ! $transport->supports( 'whatsapp', 'cuenta-desconocida' ) && ! $transport->supports( 'instagram', CAN01_PHONE ), 'el transporte rechaza cuentas y canales desconocidos' );
			qa07_same( $transport->send( 'cuenta-desconocida', CAN01_SENDER, 'Hola' )->delivery, \BSC\Chat\Domain\Inbox\Delivery::Failed, 'cuenta desconocida: fallo sin petición' );
			qa07_same( count( $http->calls ), 1, 'cuenta desconocida no llega a la red' );

			// 5. Fuera de la ventana de 24 h el texto libre ya lo rechaza el servidor (SEC03); aquí, la política de plantillas.
			$clock  = new \BSC\Chat\Tests\Fakes\FixedClock( new DateTimeImmutable( '2026-01-02 10:00:00', new DateTimeZone( 'UTC' ) ) );
			$first  = new DateTimeImmutable( '2026-01-01 10:00:00', new DateTimeZone( 'UTC' ) );
			$policy = new \BSC\Chat\Infrastructure\Meta\ChannelPolicy( $clock, array( 'whatsapp' => array( CAN01_PHONE => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array( 'order' => array( 'pedido_confirmado' ) ) ) ) ) );
			$grant  = static fn( string $purpose ): array => array( 'channel' => 'whatsapp', 'account' => CAN01_PHONE, 'sender' => CAN01_SENDER, 'purpose' => $purpose, 'granted' => true );
			$events = array( array( 'event' => new \BSC\Chat\Application\Data\InboundEvent( 'whatsapp', CAN01_PHONE, CAN01_SENDER, 'e1', 'm1', $first ), 'kind' => 'message.text', 'echo' => false, 'private' => true ) );
			$text   = $policy->decide( 'whatsapp', CAN01_PHONE, CAN01_SENDER, 'service', null, $grant( 'service' ), $events );
			qa07_same( array( $text['allowed'], $text['reason'] ), array( false, 'window_closed' ), 'texto libre con 24 h cumplidas: bloqueado' );
			$unapproved = $policy->decide( 'whatsapp', CAN01_PHONE, CAN01_SENDER, 'order', 'otra_plantilla', $grant( 'order' ), $events );
			qa07_same( array( $unapproved['allowed'], $unapproved['reason'] ), array( false, 'template_not_approved' ), 'plantilla no aprobada: bloqueada' );
			$wrong = $policy->decide( 'whatsapp', CAN01_PHONE, CAN01_SENDER, 'marketing', 'pedido_confirmado', $grant( 'marketing' ), $events );
			qa07_same( $wrong['allowed'], false, 'una plantilla de pedido no vale para otra finalidad' );
			$approved = $policy->decide( 'whatsapp', CAN01_PHONE, CAN01_SENDER, 'order', 'pedido_confirmado', $grant( 'order' ), $events );
			qa07_same( array( $approved['allowed'], $approved['reason'] ), array( true, 'template_approved' ), 'plantilla aprobada: permitida con la ventana cerrada' );
			$no_consent = $policy->decide( 'whatsapp', CAN01_PHONE, CAN01_SENDER, 'order', 'pedido_confirmado', array( 'granted' => false ) + $grant( 'order' ), $events );
			qa07_same( $no_consent['allowed'], false, 'sin permiso de contacto tampoco sale la plantilla' );
			// El transporte solo envía plantillas de su lista cerrada, con el idioma aprobado.
			$sender = new \BSC\Chat\Infrastructure\Meta\TemplateSender( $transport, array( 'pedido_confirmado' => 'es_CO' ) );
			qa07_same( $sender->send_template( CAN01_PHONE, CAN01_SENDER, 'otra_plantilla' )->delivery, \BSC\Chat\Domain\Inbox\Delivery::Failed, 'plantilla fuera de la lista: fallo' );
			qa07_same( count( $http->calls ), 1, 'una plantilla fuera de la lista no genera petición' );
			$sent = $sender->send_template( CAN01_PHONE, CAN01_SENDER, 'pedido_confirmado' );
			qa07_same( $sent->delivery, \BSC\Chat\Domain\Inbox\Delivery::Sent, 'plantilla aprobada: sale' );
			qa07_same( $http->calls[1][2], array( 'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => CAN01_SENDER, 'type' => 'template', 'template' => array( 'name' => 'pedido_confirmado', 'language' => array( 'code' => 'es_CO' ) ) ), 'cuerpo de la plantilla estática' );
		} finally {
			can01_down( $saved );
		}
		++$GLOBALS['can01_passed'];
	},

	// El cliente de producción valida el destino, manda el token solo en la cabecera y trata un fallo de red como incierto. Sin red: envío falso.
	'can01_cliente_graph'    => static function (): void {
		$seen  = array();
		$reply = array( 'response' => array( 'code' => 200 ), 'body' => '{"messaging_product":"whatsapp","messages":[{"id":"wamid.X"}]}' );
		$http  = new \BSC\Chat\Infrastructure\Meta\GraphHttp(
			static function ( string $url, array $args ) use ( &$seen, &$reply ): mixed {
				$seen[] = array( $url, $args );
				return $reply;
			}
		);
		$url = 'https://graph.facebook.com/v22.0/' . CAN01_DEST . '/messages';
		$out = $http( $url, CAN01_TOKEN, array( 'to' => CAN01_SENDER, 'text' => array( 'body' => 'Hola, ¿qué tal?' ) ) );
		qa07_same( array( $out['status'], $out['body']['messages'][0]['id'] ), array( 200, 'wamid.X' ), 'respuesta decodificada' );
		[ $sent_url, $args ] = $seen[0];
		qa07_same( $sent_url, $url, 'URL tal cual' );
		qa07_same( $args['headers']['Authorization'], 'Bearer ' . CAN01_TOKEN, 'token en la cabecera' );
		qa07_check( ! str_contains( $sent_url, CAN01_TOKEN ) && ! str_contains( $args['body'], CAN01_TOKEN ), 'token fuera de la URL y del cuerpo' );
		qa07_same( array( $args['redirection'], $args['sslverify'], $args['timeout'] ), array( 0, true, 10 ), 'sin redirecciones, con TLS y con tiempo máximo' );
		qa07_check( str_contains( $args['body'], 'Hola, ¿qué tal?' ), 'el cuerpo conserva los acentos' );
		foreach ( array( 'http://graph.facebook.com/v22.0/1/messages', 'https://graph.facebook.com.evil.test/v22.0/1/messages', 'https://evil.test/https://graph.facebook.com/v22.0/1/messages', 'https://graph.facebook.com/v22.0/1/messages?x=1', 'https://graph.facebook.com/v22.0/../1/messages', 'https://graph.facebook.com/v22.0/1/media' ) as $bad ) {
			try {
				$http( $bad, CAN01_TOKEN, array() );
				qa07_check( false, 'URL aceptada: ' . $bad );
			} catch ( InvalidArgumentException $error ) {
				qa07_same( $error->getMessage(), 'invalid_graph_request', 'URL rechazada: ' . $bad );
			}
		}
		foreach ( array( '', "con espacio", "salto\n" ) as $token ) {
			try {
				$http( $url, $token, array() );
				qa07_check( false, 'token aceptado' );
			} catch ( InvalidArgumentException $error ) {
				qa07_same( $error->getMessage(), 'invalid_graph_request', 'token inválido rechazado' );
			}
		}
		qa07_same( count( $seen ), 1, 'ninguna petición inválida llegó al envío' );
		// Fallo de red (WP_Error), cuerpo enorme o respuesta sin código: excepción, que el transporte vuelve «incierto».
		foreach ( array( new WP_Error( 'http_request_failed', 'timeout' ), array( 'response' => array( 'code' => 200 ), 'body' => str_repeat( 'a', 70000 ) ), array( 'body' => '{}' ) ) as $broken ) {
			$reply = $broken;
			try {
				$http( $url, CAN01_TOKEN, array() );
				qa07_check( false, 'respuesta rota aceptada' );
			} catch ( RuntimeException $error ) {
				qa07_check( str_starts_with( $error->getMessage(), 'graph_' ), 'respuesta rota: ' . $error->getMessage() );
			}
		}
		$reply = array( 'response' => array( 'code' => 503 ), 'body' => '<html>' );
		qa07_same( $http( $url, CAN01_TOKEN, array() ), array( 'status' => 503, 'body' => array() ), 'un 503 con cuerpo ilegible conserva el estado' );
		// Sin sustituto, el cliente usa la función de WordPress: en las pruebas es el doble que prohíbe la red y el transporte lo deja incierto.
		$real      = new \BSC\Chat\Infrastructure\Meta\GraphHttp();
		$transport = new \BSC\Chat\Infrastructure\Meta\Transport( 'whatsapp', 'v22.0', array( CAN01_PHONE => array( 'destination' => CAN01_DEST, 'token' => CAN01_TOKEN ) ), can01_clock(), Closure::fromCallable( $real ) );
		qa07_same( $transport->send( CAN01_PHONE, CAN01_SENDER, 'Hola' )->delivery, \BSC\Chat\Domain\Inbox\Delivery::Uncertain, 'el cliente real, sin red en pruebas, deja el envío incierto' );
		++$GLOBALS['can01_passed'];
	},

	// Modo supervisado con la configuración del servidor: la ruta sale de las variables de entorno, el cliente real queda detrás de
	// la prohibición de red de las pruebas, y sin clave no se registra ni se envía nada. Todo con valores de ensayo.
	'can01_supervisado'      => static function (): void {
		$names = array( 'BSC_CHAT_SIMULATE', 'BSC_CHAT_META_ENABLED', 'BSC_CHAT_META_TOKEN', 'BSC_CHAT_META_APP_SECRET', 'BSC_CHAT_META_VERIFY_TOKEN', 'BSC_CHAT_WHATSAPP_ACCOUNT', 'BSC_CHAT_WHATSAPP_WABA', 'BSC_CHAT_META_GRAPH_VERSION' );
		$old   = array();
		foreach ( $names as $name ) {
			$old[ $name ] = getenv( $name );
		}
		$set          = static function ( array $values ): void {
			foreach ( $values as $name => $value ) {
				putenv( null === $value ? $name : $name . '=' . $value );
			}
			Module::boot();
		};
		$full = array(
			'BSC_CHAT_SIMULATE'          => '0',
			'BSC_CHAT_META_ENABLED'      => '1',
			'BSC_CHAT_META_TOKEN'        => CAN01_TOKEN,
			'BSC_CHAT_META_APP_SECRET'   => CAN01_SECRET,
			'BSC_CHAT_META_VERIFY_TOKEN' => CAN01_VERIFY,
			'BSC_CHAT_WHATSAPP_ACCOUNT'  => CAN01_DEST,
			'BSC_CHAT_WHATSAPP_WABA'     => CAN01_WABA,
			'BSC_CHAT_META_GRAPH_VERSION' => 'v22.0',
		);
		$routes = static function (): array {
			$GLOBALS['routes'] = array();
			qa07_do( 'rest_api_init' );
			return array_values( array_filter( array_keys( $GLOBALS['routes'] ), static fn( string $key ): bool => str_contains( $key, '/webhooks' ) ) );
		};
		try {
			// Sin ningún dato de Meta (el estado de despliegue): modo supervisado, sin ruta de webhook.
			$set( array_fill_keys( $names, null ) + array( 'BSC_CHAT_SIMULATE' => '0' ) );
			qa07_same( Module::mode(), 'supervised', 'modo supervisado' );
			qa07_same( $routes(), array(), 'sin bandera ni claves de Meta: ninguna ruta pública' );
			// Bandera encendida pero falta una clave: sigue sin ruta.
			foreach ( array( 'BSC_CHAT_META_TOKEN', 'BSC_CHAT_META_APP_SECRET', 'BSC_CHAT_META_VERIFY_TOKEN', 'BSC_CHAT_WHATSAPP_ACCOUNT', 'BSC_CHAT_WHATSAPP_WABA', 'BSC_CHAT_META_GRAPH_VERSION' ) as $missing ) {
				$set( array( $missing => null ) + $full );
				qa07_same( $routes(), array(), 'sin ' . $missing . ' no hay ruta pública' );
			}
			// Todo completo: GET y POST de WhatsApp (y las de Instagram del contrato, inertes).
			$set( $full );
			$found = $routes();
			qa07_check( in_array( 'GET /webhooks/whatsapp', $found, true ) && in_array( 'POST /webhooks/whatsapp', $found, true ), 'ruta de WhatsApp con GET y POST: ' . implode( ',', $found ) );
			qa07_same( can01_get( array( 'hub.mode' => 'subscribe', 'hub.verify_token' => CAN01_VERIFY, 'hub.challenge' => '777' ) )->data, '777', 'reto con el token del servidor' );
			qa07_same( can01_get( array( 'hub.mode' => 'subscribe', 'hub.verify_token' => CAN01_TOKEN, 'hub.challenge' => '777' ) )->status, 403, 'el token de acceso no sirve como token de verificación' );
			$batch = can01_batch( array( can01_text( 'wamid.IN.sup', 'Hola desde el servidor' ) ), array(), CAN01_DEST );
			qa07_same( can01_post( $batch, can01_sign( $batch, CAN01_TOKEN ) )->status, 403, 'el token de acceso no sirve como secreto de la app' );
			qa07_same( can01_send_signed( $batch )->status, 200, 'ingreso firmado con el secreto del servidor' );
			qa07_drain();
			$thread = can01_thread();
			qa07_same( qa07_count( 'messages', "author='customer'" ), 1, 'mensaje recibido' );
			can01_claim( $thread, QA07_USER['asesora'] );
			// El canal real arranca en pausa y NO se puede levantar: la comprobación remota de la conexión no existe todavía (la
			// sondea FIN02), así que el estado observado sigue «sin conectar» y la reanudación se rechaza con 409.
			$ops = ( new ReflectionMethod( Module::class, 'ops' ) )->invoke( null );
			qa07_same( $ops->state( 1, 1, 'whatsapp' )['paused'], true, 'WhatsApp real arranca en pausa' );
			$row = array( 'operation' => 'Ops_pause', 'method' => 'POST', 'path' => '/pause' );
			qa07_error( qa07_call( $row, QA07_USER['administradora'], 'valid', array( 'channel' => 'whatsapp', 'version' => $ops->state( 1, 1, 'whatsapp' )['version'], 'paused' => false ), array(), array(), true ), 'conflict', 409, 'reanudar sin conexión verificada' );
			qa07_ok( can01_reply( $thread, QA07_USER['asesora'], 'Con el canal en pausa' ), 202, 'respuesta aceptada para envío' );
			Module::flush();
			qa07_drain();
			qa07_same( can01_outbound( $thread )[0]['delivery'], 'cancelled', 'en pausa la salida real se cancela antes de intentar nada' );
			// El módulo sí construye el transporte real (cliente de Graph) con la cuenta y las claves del servidor; las pruebas lo cortan
			// porque `wp_remote_post` está prohibido. Nada sale: el envío queda incierto.
			$adapter = ( new ReflectionMethod( Module::class, 'adapter' ) )->invoke( null, 'whatsapp', CAN01_DEST );
			qa07_check( $adapter instanceof \BSC\Chat\Infrastructure\Meta\TemplateSender, 'transporte real construido con la configuración completa' );
			qa07_same( $adapter->send( CAN01_DEST, CAN01_SENDER, 'Hola' )->delivery, \BSC\Chat\Domain\Inbox\Delivery::Uncertain, 'cliente real sin red: incierto' );
			// Se retira el token: ni ruta ni transporte.
			$set( array( 'BSC_CHAT_META_TOKEN' => null ) + $full );
			qa07_same( $routes(), array(), 'sin token se retira la ruta' );
			qa07_same( ( new ReflectionMethod( Module::class, 'adapter' ) )->invoke( null, 'whatsapp', CAN01_DEST ), null, 'sin token no hay transporte: la salida se corta' );
			// Cuenta cambiada: el número anterior ya no es de esta instalación.
			$set( array( 'BSC_CHAT_WHATSAPP_ACCOUNT' => '2000000002' ) + $full );
			$routes();
			$before = can01_events();
			qa07_same( can01_send_signed( can01_batch( array( can01_text( 'wamid.IN.vieja', 'Hola' ) ), array(), CAN01_DEST ) )->status, 403, 'número anterior rechazado' );
			qa07_same( can01_events(), $before, 'nada guardado' );
		} finally {
			foreach ( $old as $name => $value ) {
				putenv( false === $value ? $name : $name . '=' . $value );
			}
			Module::boot();
			qa07_same( Module::mode(), 'simulation', 'de vuelta a la simulación' );
			// El arranque descarta los sustitutos: se restauran los de QA07.
			Module::override( 'transport', $GLOBALS['transport'] );
			Module::override( 'catalog', array( 'messages/es_CO/greeting.md' => array( 'text' => '¡Hola! Soy el asistente de BSC.' ) ) );
			// El arranque reconstruye los servicios: las rutas anteriores quedarían atadas a los viejos. Se registran de nuevo.
			$GLOBALS['routes'] = array();
			qa07_do( 'rest_api_init' );
		}
		++$GLOBALS['can01_passed'];
	},

	// Un envío incierto (timeout, 5xx) se concilia cuando llega el acuse con el ID del trabajo (biz_opaque_callback_data).
	'can01_conciliacion_incierta' => static function (): void {
		[ $http, $saved ] = can01_up();
		try {
			$asesora = QA07_USER['asesora'];
			$thread  = can01_open_thread( $http, $asesora );
			$http->queue = array( new RuntimeException( 'timeout' ), Can01Http::ok( 'wamid.OK.1' ) );
			qa07_ok( can01_reply( $thread, $asesora, 'Mensaje cuyo resultado se pierde' ), 202, 'respuesta' );
			Module::flush();
			qa07_drain();
			qa07_ok( can01_reply( $thread, $asesora, 'Mensaje que sale bien' ), 202, 'segunda respuesta' );
			Module::flush();
			qa07_drain();
			$out    = can01_outbound( $thread );
			$lost   = $out[0];
			$sent   = $out[1];
			$job    = can01_job( $lost['id'] );
			qa07_same( array( $lost['delivery'], $lost['keyed'], $sent['delivery'], $sent['keyed'] ), array( 'uncertain', '0', 'accepted', '1' ), 'uno incierto sin ID y uno aceptado' );
			qa07_same( $http->calls[0][2]['biz_opaque_callback_data'] ?? null, $job['id'], 'el envío incierto llevaba el ID del trabajo' );
			$state = static fn( int $i ): array => array( can01_outbound( $thread )[ $i ]['delivery'], can01_outbound( $thread )[ $i ]['keyed'] );
			// Una referencia desconocida, o la de un mensaje que ya tiene ID de proveedor, no secuestra ningún mensaje: se aparca.
			qa07_same( can01_send_signed( can01_batch( array(), array( can01_status( 'wamid.LATE', 'delivered', 3, '00000000-0000-4000-8000-000000000000' ) ) ) )->status, 200, 'referencia desconocida' );
			qa07_same( can01_send_signed( can01_batch( array(), array( can01_status( 'wamid.OTRO', 'read', 2, can01_job( $sent['id'] )['id'] ) ) ) )->status, 200, 'referencia de un mensaje ya identificado' );
			qa07_drain();
			qa07_same( array( $state( 0 ), $state( 1 ), count( can01_parked() ) ), array( array( 'uncertain', '0' ), array( 'accepted', '1' ), 2 ), 'ninguno cambia y ambos acuses quedan aparcados' );
			// La referencia correcta concilia: el mensaje recibe su ID y el estado del acuse, y ya no se vuelve a enviar.
			qa07_same( can01_send_signed( can01_batch( array(), array( can01_status( 'wamid.LOST', 'delivered', 2, $job['id'] ) ) ) )->status, 200, 'acuse con la referencia del trabajo' );
			qa07_drain();
			qa07_same( $state( 0 ), array( 'delivered', '1' ), 'el incierto se concilia: entregado y con ID de proveedor' );
			qa07_same( can01_send_signed( can01_batch( array(), array( can01_status( 'wamid.LOST', 'read', 1 ) ) ) )->status, 200, 'acuse posterior por ID' );
			qa07_drain();
			qa07_same( $state( 0 ), array( 'read', '1' ), 'los acuses siguientes ya se aplican por el ID guardado' );
			qa07_same( count( $http->calls ), 2, 'conciliar no envía nada' );
		} finally {
			can01_down( $saved );
		}
		++$GLOBALS['can01_passed'];
	},

	// Los acuses aparcados se guardan bajo un bloqueo: dos webhooks simultáneos se turnan y ninguno pierde el suyo.
	'can01_acuses_concurrentes' => static function (): void {
		[ , $saved ] = can01_up();
		$other = null;
		try {
			$receipts = ( new ReflectionMethod( Module::class, 'receipts' ) )->invoke( null );
			$item     = static fn( string $id, string $kind ): \BSC\Chat\Application\Data\ChannelEvent => new \BSC\Chat\Application\Data\ChannelEvent( new \BSC\Chat\Application\Data\InboundEvent( 'whatsapp', CAN01_PHONE, CAN01_SENDER, 'ev-' . $id . $kind, $id, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), $kind );
			qa07_check( $receipts->record( $item( 'wamid.P1', 'status.sent' ) ) && $receipts->record( $item( 'wamid.P2', 'status.read' ) ), 'dos acuses sin mensaje' );
			qa07_same( array_keys( can01_parked() ) === array_unique( array_keys( can01_parked() ) ) ? count( can01_parked() ) : -1, 2, 'dos acuses aparcados, ninguno pisa al otro' );
			// Otra conexión (otro webhook) tiene el bloqueo: este espera y, si no llega, falla de forma recuperable sin tocar lo guardado.
			$other = qa07_mysqli( (string) getenv( 'BSC_CHAT_TEST_DB_HOST' ), (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ), (string) getenv( 'BSC_CHAT_TEST_DB_USER' ), (string) getenv( 'BSC_CHAT_TEST_DB_PASSWORD' ) );
			$name  = 'bsc_' . substr( hash( 'sha256', $GLOBALS['wpdb']->prefix . ':receipts' ), 0, 56 );
			$got   = $other->query( "SELECT GET_LOCK('{$name}', 1)" )->fetch_row()[0];
			qa07_same( (string) $got, '1', 'la otra conexión toma el bloqueo' );
			try {
				$receipts->record( $item( 'wamid.P3', 'status.read' ) );
				qa07_check( false, 'se esperaba un tiempo de espera agotado' );
			} catch ( RuntimeException $error ) {
				qa07_same( $error->getMessage(), 'resource_lock_timeout', 'sin el bloqueo no se escribe' );
			}
			qa07_same( count( can01_parked() ), 2, 'lo aparcado sigue íntegro' );
			$other->query( "SELECT RELEASE_LOCK('{$name}')" );
			qa07_check( $receipts->record( $item( 'wamid.P3', 'status.read' ) ), 'liberado el bloqueo, el acuse se guarda' );
			qa07_same( count( can01_parked() ), 3, 'los tres acuses conservados' );
			// El más avanzado de un mismo ID se conserva aunque llegue otro más antiguo después.
			$receipts->record( $item( 'wamid.P3', 'status.sent' ) );
			qa07_same( array_values( array_unique( array_column( can01_parked(), 'r' ) ) ), array( 'accepted', 'read' ), 'un acuse viejo no pisa uno más avanzado' );
		} finally {
			if ( $other instanceof mysqli ) {
				$other->close();
			}
			can01_down( $saved );
		}
		++$GLOBALS['can01_passed'];
	},
);

// QA07 ejecuta, en ambos órdenes, los escenarios que se le añaden por esta variable (la misma vía que SEC01 y SEC03).
$GLOBALS['sec01_scenarios'] = $GLOBALS['can01_scenarios'];

register_shutdown_function(
	static function (): void {
		if ( 0 === ( $GLOBALS['exit'] ?? 1 ) && 2 * count( $GLOBALS['can01_scenarios'] ) === $GLOBALS['can01_passed'] ) {
			echo 'CAN01 OK: ' . count( $GLOBALS['can01_scenarios'] ) . ' escenarios en ambos órdenes, además de la matriz de QA07' . "\n";
		}
	}
);

require __DIR__ . '/QA07.php';
