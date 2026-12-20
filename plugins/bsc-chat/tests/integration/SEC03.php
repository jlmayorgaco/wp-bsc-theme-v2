<?php
/**
 * SEC03: responsable y ventana de respuesta reales por hilo, calculados en servidor.
 *
 * Reutiliza el arranque real de QA07 (módulo, rutas, base desechable, matriz de roles) y le suma escenarios propios, igual
 * que SEC01. Reloj fijo del módulo; datos sintéticos; sin red.
 *
 * Comprueba:
 * - cada hilo trae `owner` (id y nombre visible) y `window` (`open|closed|unknown`, `until`) en la lectura individual y en la lista;
 * - la ventana se abre con el último mensaje entrante y cierra a las 24 h: un segundo antes sale texto, en el segundo exacto no;
 * - el servidor rechaza el texto libre fuera de ventana (422 `window_closed`) y no guarda ni encola nada; el reloj del cliente no cuenta;
 * - la nota privada sigue permitida con la ventana cerrada;
 * - el cambio de responsable se refleja en la lectura siguiente, y quien deja de serlo no puede escribir;
 * - sin dato (política ausente o fallo del cálculo) la ventana es `unknown` y la bandeja sigue funcionando; la web no tiene ventana.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$GLOBALS['sec03_passed'] = 0;

/** Hora UTC del mensaje entrante procesado del hilo. */
function sec03_last_inbound( string $thread ): DateTimeImmutable {
	$db = $GLOBALS['wpdb'];
	$at = (string) $db->get_var( 'SELECT CAST(MAX(COALESCE(occurred_at,received_at)) AS CHAR) FROM `' . qa07_table( 'events' ) . "` WHERE thread_id='{$thread}' AND kind='message.text' AND state='processed'" );
	qa07_check( '' !== $at, 'el hilo tiene un mensaje entrante procesado' );
	return new DateTimeImmutable( $at, new DateTimeZone( 'UTC' ) );
}

/** Fija el reloj del módulo a un segundo relativo al último mensaje entrante. */
function sec03_clock( DateTimeImmutable $last, int $seconds ): void {
	require_once dirname( __DIR__ ) . '/Fakes/FixedClock.php';
	\BSC\Chat\Module::override( 'clock', new \BSC\Chat\Tests\Fakes\FixedClock( $last->modify( ( $seconds >= 0 ? '+' : '' ) . $seconds . ' seconds' ) ) );
}

function sec03_get( string $thread, int $user ): array {
	$row = array( 'operation' => 'Inbox_get', 'method' => 'GET', 'path' => '/threads/{thread_id}' );
	return qa07_ok( qa07_call( $row, $user, 'valid', null, array(), array( 'thread_id' => $thread ), true ), 200, 'lectura del hilo' );
}

function sec03_send( string $thread, int $user, string $text ): mixed {
	$row = array( 'operation' => 'Inbox_send', 'method' => 'POST', 'path' => '/threads/{thread_id}/messages' );
	return qa07_call( $row, $user, 'valid', array( 'version' => qa07_version( $thread ), 'text' => $text ), array(), array( 'thread_id' => $thread ), true );
}

function sec03_agent_messages( string $thread ): int {
	return qa07_count( 'messages', "thread_id='{$thread}' AND author='agent'" );
}

$GLOBALS['sec03_scenarios'] = array(
	// El servidor entrega responsable y ventana, y la ventana cierra exactamente a las 24 h.
	'sec03_proyeccion_y_borde'      => static function (): void {
		$t    = qa07_thread( 'sec03-borde', 'Hola, ¿tienen el tónico?', QA07_USER['asesora'] );
		$last = sec03_last_inbound( $t );
		$edge = $last->modify( '+86400 seconds' )->format( 'Y-m-d\TH:i:s\Z' );

		sec03_clock( $last, 60 );
		$open = sec03_get( $t, QA07_USER['asesora'] );
		qa07_same( $open['owner'] ?? null, array( 'id' => QA07_USER['asesora'], 'name' => 'Usuaria ' . QA07_USER['asesora'] ), 'responsable real con nombre visible' );
		qa07_same( array( $open['window']['state'] ?? null, $open['window']['until'] ?? null, $open['window']['can_send'] ?? null ), array( 'open', $edge, 'text' ), 'ventana abierta con su cierre' );
		qa07_same( $open['window_until'] ?? null, $edge, 'window_until compatible con la app anterior' );

		// La lista trae lo mismo que la lectura individual.
		$list_row = array( 'operation' => 'Inbox_list', 'method' => 'GET', 'path' => '/threads' );
		$page     = qa07_ok( qa07_call( $list_row, QA07_USER['asesora'], 'valid', null, array(), array(), true ), 200, 'lista' );
		$found    = array_values( array_filter( $page['items'], static fn( array $item ): bool => $item['id'] === $t ) );
		qa07_same( array( $found[0]['window'] ?? null, $found[0]['owner'] ?? null ), array( $open['window'], $open['owner'] ), 'la lista coincide con la lectura' );

		sec03_clock( $last, 86399 );
		qa07_same( sec03_get( $t, QA07_USER['asesora'] )['window']['state'], 'open', 'un segundo antes de vencer sigue abierta' );
		sec03_clock( $last, 86400 );
		$closed = sec03_get( $t, QA07_USER['asesora'] )['window'];
		qa07_same( array( $closed['state'], $closed['can_send'], $closed['reason'] ), array( 'closed', 'template', 'window_closed' ), 'en el segundo del vencimiento queda cerrada' );
		++$GLOBALS['sec03_passed'];
	},

	// El envío se rechaza en el servidor, antes y después del borde, sin guardar ni encolar nada.
	'sec03_servidor_rechaza_fuera_de_ventana' => static function (): void {
		$user = QA07_USER['asesora'];
		$t    = qa07_thread( 'sec03-envio', 'Quiero un sérum', $user );
		$last = sec03_last_inbound( $t );
		qa07_drain();

		sec03_clock( $last, 86400 );
		$before_jobs = qa07_count( 'jobs' );
		$blocked     = sec03_send( $t, $user, 'Texto fuera de ventana' );
		qa07_error( $blocked, 'window_closed', 422, 'fuera de ventana' );
		qa07_same( array( sec03_agent_messages( $t ), qa07_count( 'jobs' ) ), array( 0, $before_jobs ), 'nada guardado ni encolado' );
		qa07_check( ! str_contains( json_encode( $blocked->data ) . $blocked->message, 'Texto fuera' ), 'el error no repite el texto' );

		// Un segundo antes sí sale; el reloj del cliente no interviene: no hay dato de cliente en la petición.
		sec03_clock( $last, 86399 );
		qa07_ok( sec03_send( $t, $user, 'Texto dentro de ventana' ), 202, 'un segundo antes del vencimiento' );
		qa07_same( sec03_agent_messages( $t ), 1, 'un mensaje guardado' );

		// La nota privada sigue permitida con la ventana cerrada.
		sec03_clock( $last, 90000 );
		qa07_note( $t, $user, 'Nota con la ventana cerrada' );
		qa07_same( qa07_count( 'messages', "thread_id='{$t}' AND kind='note'" ), 1, 'nota guardada con la ventana cerrada' );
		++$GLOBALS['sec03_passed'];
	},

	// Un nuevo mensaje de la clienta reabre la ventana.
	'sec03_nuevo_mensaje_reabre'    => static function (): void {
		$user = QA07_USER['asesora'];
		$t    = qa07_thread( 'sec03-reabre', 'Hola', $user );
		$last = sec03_last_inbound( $t );
		sec03_clock( $last, 90000 );
		qa07_error( sec03_send( $t, $user, 'Tarde' ), 'window_closed', 422, 'cerrada' );
		// La clienta vuelve a escribir (hecho real, por la puerta de entrada del módulo) y el reloj queda 1 h después de eso.
		\BSC\Chat\Module::override( 'clock', null );
		\BSC\Chat\Module::receive( array( new \BSC\Chat\Application\Data\ChannelEvent( new \BSC\Chat\Application\Data\InboundEvent( 'whatsapp', 'bsc-simulacion-wa', 'sec03-reabre', 'evt-sec03-reabre-2', 'm-sec03-reabre-2', new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), 'message.text', 'Sigo aquí', true ) ) );
		qa07_drain();
		qa07_same( sec03_get( $t, $user )['window']['state'], 'open', 'el mensaje entrante reabre la ventana' );
		qa07_ok( sec03_send( $t, $user, 'Ya puedo responder' ), 202, 'envío tras reabrir' );
		++$GLOBALS['sec03_passed'];
	},

	// El responsable se lee del servidor en cada petición; quien deja de serlo no escribe.
	'sec03_cambio_de_responsable'   => static function (): void {
		$a = QA07_USER['asesora'];
		$b = QA07_USER['asesora_b'];
		$t = qa07_thread( 'sec03-dueno', 'Hola', $a );
		qa07_same( sec03_get( $t, $a )['owner']['id'], $a, 'responsable inicial' );
		$GLOBALS['wpdb']->query( 'UPDATE `' . qa07_table( 'threads' ) . "` SET owner_id={$b} WHERE id='{$t}'" );
		qa07_same( sec03_get( $t, $b )['owner'], array( 'id' => $b, 'name' => 'Usuaria ' . $b ), 'responsable nuevo con su nombre' );
		qa07_error( sec03_send( $t, $a, 'Ya no es mía' ), 'forbidden', 403, 'la anterior responsable no escribe' );
		qa07_same( sec03_agent_messages( $t ), 0, 'nada guardado por la anterior responsable' );
		// Un hilo sin responsable no inventa uno.
		$free = qa07_thread( 'sec03-libre', 'Hola', null );
		qa07_check( ! array_key_exists( 'owner', sec03_get( $free, $a ) ), 'sin responsable no hay objeto owner' );
		++$GLOBALS['sec03_passed'];
	},

	// Sin dato la ventana es desconocida y el texto libre no sale; la web no tiene ventana; un fallo no tumba la bandeja.
	'sec03_sin_dato_y_web'          => static function (): void {
		$unknown = \BSC\Chat\Application\Inbox\WindowStatus::public_view( null );
		qa07_same( array( $unknown['state'], $unknown['can_send'] ), array( 'unknown', 'none' ), 'sin estado calculado' );
		$no_policy = \BSC\Chat\Application\Inbox\WindowStatus::public_view( array( 'channel' => 'whatsapp', 'state' => 'closed', 'can_send' => 'none', 'closes_at' => null, 'seconds_left' => 0, 'reason' => 'unknown_policy' ) );
		qa07_same( $no_policy['state'], 'unknown', 'política ausente' );
		$ig = \BSC\Chat\Application\Inbox\WindowStatus::public_view( array( 'channel' => 'instagram', 'state' => 'closed', 'can_send' => 'none', 'closes_at' => '2026-01-01T00:00:00Z', 'seconds_left' => 0, 'reason' => 'window_closed' ) );
		qa07_same( array( $ig['state'], $ig['can_send'] ), array( 'closed', 'none' ), 'Instagram cerrada no ofrece plantilla' );

		// Web: sin ventana ni plantillas; el servidor responde «open» sin cierre.
		$web = \BSC\Chat\Application\Inbox\WindowStatus::public_view( \BSC\Chat\Module::thread_windows( array( 'web-thread' => 'web' ) )['web-thread'] ?? null );
		qa07_same( array( $web['state'], $web['until'], $web['can_send'] ), array( 'open', null, 'text' ), 'la web no tiene ventana' );

		// Hilo de WhatsApp sin mensaje entrante conocido: cerrada (nunca abierta por defecto).
		$t = qa07_thread( 'sec03-sin-dato', 'Hola', QA07_USER['asesora'] );
		$GLOBALS['wpdb']->query( 'DELETE FROM `' . qa07_table( 'events' ) . "` WHERE thread_id='{$t}'" );
		qa07_same( sec03_get( $t, QA07_USER['asesora'] )['window']['state'], 'closed', 'sin mensaje entrante conocido' );
		qa07_error( sec03_send( $t, QA07_USER['asesora'], 'Sin dato' ), 'window_closed', 422, 'sin dato no sale texto libre' );

		// Si el cálculo de ventana o de nombres falla, la bandeja sigue: ventana desconocida y responsable sin nombre.
		$actor   = new \BSC\Chat\Application\Data\Actor( 5, 1, array( 'bsc_chat_read' ) );
		$thread  = new \BSC\Chat\Domain\Inbox\Conversation( qa07_uuid(), qa07_uuid(), 1, \BSC\Chat\Domain\Inbox\ConversationState::Human, 5 );
		$row     = array( 'thread' => $thread, 'channel' => 'whatsapp', 'display_name' => 'Contacto', 'last_at' => '2026-01-01T00:00:00.000000Z', 'unread' => 0, 'verified' => false );
		$queries = new \BSC\Chat\Application\Inbox\InboxQueries(
			static fn( int $team, int $user, ?string $id = null ): array => array( $row ),
			static fn(): array => array(),
			static fn(): array => array(),
			static fn(): array => array(),
			str_repeat( 'k', 32 ),
			static function ( array $channels ): array {
				throw new RuntimeException( 'sin cálculo' );
			},
			static function ( array $ids ): array {
				throw new RuntimeException( 'sin nombres' );
			}
		);
		$item = $queries->get( $actor, $thread->id );
		qa07_same( array( $item['window']['state'], $item['window']['can_send'], $item['owner'] ), array( 'unknown', 'none', array( 'id' => 5, 'name' => '' ) ), 'fallo de cálculo: desconocida y sin nombre, sin tumbar la lectura' );
		++$GLOBALS['sec03_passed'];
	},
);

// QA07 ejecuta, en ambos órdenes, los escenarios que se le añaden por esta variable (la misma vía que SEC01).
$GLOBALS['sec01_scenarios'] = $GLOBALS['sec03_scenarios'];

register_shutdown_function(
	static function (): void {
		if ( 0 === ( $GLOBALS['exit'] ?? 1 ) && 2 * count( $GLOBALS['sec03_scenarios'] ) === $GLOBALS['sec03_passed'] ) {
			echo 'SEC03 OK: ' . count( $GLOBALS['sec03_scenarios'] ) . ' escenarios en ambos órdenes, además de la matriz de QA07' . "\n";
		}
	}
);

require __DIR__ . '/QA07.php';
