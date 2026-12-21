<?php
/**
 * CAN03: una toma o una pausa entre la redacción del bot y el transporte cancelan el envío, con motivo visible.
 *
 * Camino real: ReplyQueue, MessageDeliveryStore y DeliverMessage contra MySQL desechable, con dos conexiones para la carrera
 * entre «tomar» y el trabajo. Transporte falso, datos sintéticos, sin red.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Inbox\DeliverMessage;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Http\WebChatController;
use BSC\Chat\Infrastructure\Db\EventStore;
use BSC\Chat\Infrastructure\Db\InboxReader;
use BSC\Chat\Infrastructure\Db\MessageDeliveryStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Web\VisitorSession;
use BSC\Chat\Infrastructure\Web\WebChannel;
use BSC\Chat\Infrastructure\Web\WebHold;
use BSC\Chat\Ports\ChannelAdapter;
use BSC\Chat\Ports\ChannelPolicy as ChannelPolicyPort;
use BSC\Chat\Ports\Clock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $name ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
define( 'ARRAY_A', 'ARRAY_A' );
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $data, $flags, $depth ); }

/** Adaptador CLI de una conexión real. */
final class Can03Db {
	public string $last_error = '';
	public function __construct( public mysqli $connection, public string $prefix ) {}
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
	}
	public function query( string $sql ): int|bool {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}
	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
	}
}
class_alias( Can03Db::class, 'wpdb' );

/** Reloj de pared. */
final class Can03Clock implements Clock {
	public function now(): DateTimeImmutable { return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ); }
}

/** Transporte falso con resultado programable. */
final class Can03Adapter implements ChannelAdapter {
	/** @var list<string> */
	public array $bodies = array();
	public Delivery $next = Delivery::Sent;
	/** @var null|callable():void */
	public $during = null;
	public function normalize( array $data ): InboundEvent { throw new LogicException( 'unused' ); }
	public function send( string $account, string $sender, string $body ): DeliveryResult {
		$this->bodies[] = $body;
		if ( null !== $this->during ) {
			( $this->during )();
		}
		return new DeliveryResult( $this->next, Delivery::Sent === $this->next ? 'remote-' . count( $this->bodies ) : null );
	}
}

/** Política que admite la web, como la del módulo, para probar la regla de SUP02. */
final class Can03WebPolicy implements ChannelPolicyPort {
	public function window_seconds( string $channel, string $account ): ?int { return null; }
	public function decide( string $channel, string $account, string $sender, string $purpose, ?string $template, array $grant, array $events ): array {
		return array( 'allowed' => true === $grant['granted'], 'reason' => 'web_session', 'version' => 'web1', 'suggest_review' => false );
	}
}

/** UUID v4. */
function ia16_uuid_can03(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-a' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

function can03_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'CAN03: ' . $message );
	}
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "CAN03 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn   = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
$conn_b = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $conn instanceof mysqli || ! $conn_b instanceof mysqli ) {
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Can03Db( $conn, $prefix );
$db_b   = new Can03Db( $conn_b, $prefix );
$tables = array( 'identities', 'threads', 'messages', 'reads', 'changes', 'events', 'jobs', 'web_sessions', 'web_outbox', 'web_rate' );
$owned  = false;
$exit   = 0;
try {
	$ddl  = require __DIR__ . '/../../migrations/001_tables.php';
	$ddl += require __DIR__ . '/../../migrations/006_web.php';
	foreach ( $tables as $table ) {
		can03_check( true === $db->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'creación de ' . $table );
		$owned = true;
	}
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$work   = new UnitOfWork( $db );
	$audit  = new AuditStore( $db, $work );
	$store  = new ChatStore( $db, $work, $crypto, $audit );
	$queue  = new ReplyQueue( $db, $work );
	// Segunda conexión: la asesora que toma el hilo mientras el trabajador está en curso.
	$work_b  = new UnitOfWork( $db_b );
	$store_b = new ChatStore( $db_b, $work_b, $crypto, new AuditStore( $db_b, $work_b ) );
	$clock   = new Can03Clock();
	$policy  = new ChannelPolicy( $clock, array( 'whatsapp' => array( 'acct' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array() ) ) ) );

	// Hechos como los del módulo: Meta se pausa entero; Web solo calla al bot.
	$paused     = false;
	$web_paused = false;
	$facts      = static function ( Identity $id, Conversation $thread, Message $message, string $purpose ) use ( &$paused, &$web_paused ): array {
		$at = new DateTimeImmutable( '-60 seconds', new DateTimeZone( 'UTC' ) );
		return array(
			'paused' => 'web' === $id->channel ? ( 'bot' === $message->author && $web_paused ) : $paused,
			'grant'  => array( 'channel' => $id->channel, 'account' => $id->account, 'sender' => $id->subject, 'purpose' => 'service', 'granted' => true ),
			'events' => array( array( 'event' => new InboundEvent( $id->channel, $id->account, $id->subject, 'ev-' . $thread->id, 'msg-' . $thread->id, $at ), 'kind' => 'message.text', 'echo' => false, 'private' => true ) ),
		);
	};
	$adapter = new Can03Adapter();
	$allowed = static fn(): bool => true;
	$spy     = null; // Se invoca bajo el bloqueo de la reserva, antes de decidir.
	$mk      = static function ( ChannelPolicyPort $p ) use ( $db, $work, $store, $crypto, $audit, $facts, $clock, $adapter, &$spy ): DeliverMessage {
		return new DeliverMessage(
			new MessageDeliveryStore( $db, $work, $store, $crypto, $audit, $facts ),
			$p,
			$clock,
			static function () use ( &$spy ): bool {
				if ( null !== $spy ) {
					( $spy )();
				}
				return true;
			},
			static fn(): Can03Adapter => $adapter
		);
	};
	$delivery = $mk( $policy );
	$web      = $mk( new Can03WebPolicy() );

	$n = 0;
	/** Hilo con una entrada de la clienta y una respuesta del bot en cola (autor `bot` o `agent`). */
	$scenario = static function ( string $channel = 'whatsapp', string $author = 'bot', ?int $owner = null ) use ( $store, $work, $queue, &$n ): array {
		++$n;
		$account = 'web' === $channel ? 'web-acct' : 'acct';
		$identity = $store->identity( new Identity( $channel, $account, 'subject-' . $n ) );
		$thread   = $store->thread( $identity->id, 1 );
		$thread   = $store->append( $thread->id, 1, new Message( 1, 'customer', 'text', 'hola', Delivery::Received ), $thread->version );
		if ( null !== $owner ) {
			$store->save( $thread->take( $owner ), $thread->version, $owner );
			$thread = $store->get( $thread->id, 1 );
		}
		$work->run(
			static function () use ( $store, $queue, &$thread, $author, $owner ): void {
				$thread = $store->append( $thread->id, 1, new Message( 2, $author, 'text', 'respuesta ' . $author, Delivery::Pending, 'agent' === $author ? $owner : null ), $thread->version );
				'bot' === $author ? $queue->enqueue_bot( $thread ) : $queue->enqueue( $thread );
			}
		);
		return array( $thread, $store->get( $thread->id, 1 ) );
	};
	$lease    = static function ( string $thread_id ) use ( $db, $prefix ): string {
		$job = $db->get_var( $db->prepare( "SELECT id FROM `{$prefix}bsc_chat_jobs` WHERE thread_id=%s AND kind='message.send' ORDER BY created_at DESC,id LIMIT 1", $thread_id ) );
		can03_check( null !== $job, 'trabajo creado' );
		can03_check( 1 === $db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_jobs` SET state='leased',lease_until=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 5 MINUTE) WHERE id=%s", $job ) ), 'reserva' );
		return $job;
	};
	$begin    = static fn( string $job ): callable => static function () use ( $db, $prefix, $job ): void {
		$db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_jobs` SET state='in_flight' WHERE id=%s", $job ) );
	};
	$state_of = static fn( string $thread_id, int $seq ): string => (string) $db->get_var( $db->prepare( "SELECT delivery FROM `{$prefix}bsc_chat_messages` WHERE thread_id=%s AND sequence_no=%d", $thread_id, $seq ) );
	$reasons  = static fn( string $thread_id ): array => array_map(
		static fn( array $r ): string => (string) $r['reason'],
		$db->get_results( $db->prepare( "SELECT reason FROM `{$prefix}bsc_chat_changes` WHERE thread_id=%s AND entity='delivery' AND reason IS NOT NULL ORDER BY change_id", $thread_id ) )
	);
	$sent     = static fn(): int => count( $adapter->bodies );
	/** Toma el hilo como lo haría la asesora desde otra conexión. */
	$take     = static function ( string $thread_id, int $agent ) use ( $store_b ): void {
		$t = $store_b->get( $thread_id, 1 );
		$store_b->save( $t->take( $agent ), $t->version, $agent );
	};

	// 0. Línea base: sin toma ni pausa el bot sale una vez, y repetir el trabajo no duplica.
	list( $thread ) = $scenario();
	$job    = $lease( $thread->id );
	can03_check( 'done' === $delivery->handle( $job, $begin( $job ) ) && 1 === $sent() && 'accepted' === $state_of( $thread->id, 2 ), 'línea base' );
	can03_check( 'done' === $delivery->handle( $job, $begin( $job ) ) && 1 === $sent(), 'duplicado del mismo trabajo no reenvía' );

	// 1. Toma entre la redacción y el envío (comprometida antes de que el trabajo arranque).
	list( $thread ) = $scenario();
	$job            = $lease( $thread->id );
	$take( $thread->id, 12 );
	$before = $sent();
	can03_check( 'done' === $delivery->handle( $job, $begin( $job ) ) && $sent() === $before, 'toma: el bot no sale' );
	can03_check( 'cancelled' === $state_of( $thread->id, 2 ), 'toma: el mensaje queda cancelado y visible, no borrado' );
	can03_check( array( 'human_took_over' ) === $reasons( $thread->id ), 'toma: motivo visible human_took_over' );
	can03_check( 2 === count( $store->messages( $thread->id, 1, 0 ) ), 'toma: el mensaje sigue en el historial' );
	can03_check( 'done' === $delivery->handle( $job, $begin( $job ) ) && $sent() === $before, 'toma: repetir el trabajo tampoco envía' );
	// La asesora lo ve: la lectura de mensajes de la bandeja trae el motivo solo del mensaje cancelado.
	$page = ( new InboxReader( $db, $crypto, 1, 12, array( array( 'channel' => 'whatsapp', 'account' => 'acct' ) ) ) )->messages( 1, $thread->id, null, 10, false );
	can03_check( 2 === count( $page ), 'lectura: dos mensajes' );
	foreach ( $page as $entry ) {
		can03_check( ( 'cancelled' === $entry['message']->delivery->value ) === isset( $entry['cancel_reason'] ) && ( ! isset( $entry['cancel_reason'] ) || 'human_took_over' === $entry['cancel_reason'] ), 'lectura: cancel_reason solo en el cancelado' );
	}

	// 2. Reintento tras la toma: 429 reprograma; la toma llega durante la espera.
	list( $thread ) = $scenario();
	$job            = $lease( $thread->id );
	$adapter->next  = Delivery::Pending;
	$before         = $sent();
	can03_check( 'retry' === $delivery->handle( $job, $begin( $job ) ) && $sent() === $before + 1 && 'pending' === $state_of( $thread->id, 2 ), '429: reprograma con el mensaje pendiente' );
	$adapter->next = Delivery::Sent;
	$take( $thread->id, 12 );
	$job2 = $lease( $thread->id );
	can03_check( 'done' === $delivery->handle( $job2, $begin( $job2 ) ) && $sent() === $before + 1, 'reintento tras la toma: no sale' );
	can03_check( 'cancelled' === $state_of( $thread->id, 2 ) && array( 'human_took_over' ) === $reasons( $thread->id ), 'reintento tras la toma: cancelado con motivo' );

	// 3. Pausa del canal entre la redacción y el envío; reanudar después no revive el mensaje cancelado.
	list( $thread ) = $scenario();
	$job            = $lease( $thread->id );
	$paused         = true;
	$before         = $sent();
	$delivery->handle( $job, $begin( $job ) );
	can03_check( $sent() === $before && 'cancelled' === $state_of( $thread->id, 2 ) && array( 'channel_paused' ) === $reasons( $thread->id ), 'pausa: cancelado con motivo' );
	$paused = false;
	$delivery->handle( $job, $begin( $job ) );
	can03_check( $sent() === $before && 'cancelled' === $state_of( $thread->id, 2 ), 'reanudar no envía lo cancelado' );

	// 4. Desorden: llega una entrada nueva de la clienta antes del envío; la respuesta quedó vieja.
	list( $thread ) = $scenario();
	$job            = $lease( $thread->id );
	$current        = $store->get( $thread->id, 1 );
	$store->append( $thread->id, 1, new Message( 3, 'customer', 'text', 'otra cosa', Delivery::Received ), $current->version );
	$before = $sent();
	$delivery->handle( $job, $begin( $job ) );
	can03_check( $sent() === $before && 'cancelled' === $state_of( $thread->id, 2 ) && array( 'superseded' ) === $reasons( $thread->id ), 'desorden: respuesta vieja cancelada como superseded' );

	// 5. Carrera: el bloqueo de la reserva retiene el hilo; «tomar» desde otra conexión no puede colarse entre la lectura y el envío.
	list( $thread ) = $scenario();
	$job            = $lease( $thread->id );
	$probe          = null;
	$spy            = static function () use ( $db_b, $prefix, $thread, &$probe ): void {
		$r     = $db_b->connection->query( $db_b->prepare( "SELECT id FROM `{$prefix}bsc_chat_threads` WHERE id=%s FOR UPDATE NOWAIT", $thread->id ) );
		$probe = array( false === $r, $db_b->connection->errno );
	};
	$before = $sent();
	can03_check( 'done' === $delivery->handle( $job, $begin( $job ) ), 'carrera: el trabajo termina' );
	$spy = null;
	can03_check( null !== $probe && true === $probe[0] && in_array( $probe[1], array( 3572, 1205 ), true ), 'carrera: el hilo está bloqueado mientras se decide' );
	can03_check( $sent() === $before + 1 && 'accepted' === $state_of( $thread->id, 2 ), 'carrera: sin toma, sale una vez' );

	// 6. Carrera: la toma llega con el transporte ya en curso. El envío ya salió; se registra una sola vez y no hay otro.
	list( $thread ) = $scenario();
	$job            = $lease( $thread->id );
	$adapter->during = static function () use ( $take, $thread ): void { $take( $thread->id, 12 ); };
	$before          = $sent();
	can03_check( 'done' === $delivery->handle( $job, $begin( $job ) ), 'toma durante el transporte: termina' );
	$adapter->during = null;
	can03_check( $sent() === $before + 1 && 'accepted' === $state_of( $thread->id, 2 ), 'toma durante el transporte: un solo envío registrado' );
	can03_check( ConversationState::Human === $store->get( $thread->id, 1 )->state, 'toma durante el transporte: la toma se conserva' );
	$delivery->handle( $job, $begin( $job ) );
	can03_check( $sent() === $before + 1, 'toma durante el transporte: sin duplicado' );

	// 7. Dos trabajadores sobre el mismo mensaje: solo uno entrega.
	list( $thread ) = $scenario();
	$job            = $lease( $thread->id );
	$before         = $sent();
	$worker_b       = null;
	$adapter->during = static function () use ( &$worker_b, $delivery, $job, $begin ): void { $worker_b = $delivery->handle( $job, $begin( $job ) ); };
	$delivery->handle( $job, $begin( $job ) );
	$adapter->during = null;
	can03_check( 'done' === $worker_b && $sent() === $before + 1, 'dos trabajadores: solo uno entrega' );

	// 8. Una persona no se bloquea por la pausa del bot web (SUP02); el bot sí.
	$web_paused = true;
	list( $thread ) = $scenario( 'web', 'agent', 12 );
	$job            = $lease( $thread->id );
	$before         = $sent();
	$web->handle( $job, $begin( $job ) );
	can03_check( $sent() === $before + 1 && 'accepted' === $state_of( $thread->id, 2 ), 'pausa web: la asesora sigue respondiendo' );
	list( $thread ) = $scenario( 'web', 'bot' );
	$job            = $lease( $thread->id );
	$before         = $sent();
	$web->handle( $job, $begin( $job ) );
	can03_check( $sent() === $before && 'cancelled' === $state_of( $thread->id, 2 ) && array( 'channel_paused' ) === $reasons( $thread->id ), 'pausa web: el bot no sale y queda el motivo' );
	$web_paused = false;

	// 9. Pausa de Meta con mensaje de una asesora: se frena (la pausa de Meta es del canal entero).
	list( $thread ) = $scenario( 'whatsapp', 'agent', 12 );
	$job            = $lease( $thread->id );
	$paused         = true;
	$before         = $sent();
	$delivery->handle( $job, $begin( $job ) );
	$paused = false;
	can03_check( $sent() === $before && 'cancelled' === $state_of( $thread->id, 2 ), 'pausa Meta frena también a la persona' );

	// 11. Aviso a la visitante con el bot web pausado o tras una toma sin respuesta (controlador, canal y lectura reales).
	$sessions = new VisitorSession( $db, $crypto, $clock, 'web-acct' );
	$channel  = new WebChannel( $db, $crypto, $clock, 'web-acct' );
	$events   = new EventStore( $db, $work, $crypto );
	// El texto sale del catálogo compilado, como en producción: BSC lo edita en messages/es_CO/web-hold.md.
	define( 'ABSPATH', __DIR__ . '/' );
	$replies  = BSC\Chat\Infrastructure\AI\MarkdownReplies::bundled();
	$hold     = new WebHold( $db, $crypto, 'web-acct', static function () use ( &$web_paused ): bool { return $web_paused; }, static fn(): string => $replies->render( 'web-hold' ) );
	$ctl      = new WebChatController( $sessions, $channel, $events, static fn(): bool => true, static fn(): string => '203.0.113.9', 'web-acct', array(), array( 'https://tienda.test' ), $hold );
	$say      = static function ( string $token, string $text ) use ( $ctl ): array {
		return $ctl->send( 0, array(), array( 'session' => $token, 'key' => ia16_uuid_can03(), 'text' => $text ), array() );
	};
	$texts    = static fn( string $sid ): array => array_column( $channel->replies( $sid, 0 ), 'text' );
	$notice   = $replies->render( 'web-hold' );
	can03_check( trim( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/web-hold.md' ) ) === $notice, 'el aviso sale de messages/es_CO/web-hold.md compilado' );
	can03_check( 1 !== preg_match( '/\d|minuto|hora|d[ií]a|segundo/iu', $notice ), 'el aviso no promete plazos' );

	// 11a. Bot web pausado: un solo aviso por pausa aunque la visitante escriba varias veces.
	$web_paused = true;
	$opened     = $sessions->open();
	$sid        = $sessions->peek( $opened['token'] );
	can03_check( true === $say( $opened['token'], 'Hola' )['accepted'], 'pausa: el mensaje se recibe' );
	$say( $opened['token'], 'Sigo aquí' );
	$say( $opened['token'], 'Una pregunta más' );
	can03_check( array( $notice ) === $texts( $sid ), 'pausa: un solo aviso para tres mensajes' );
	can03_check( 3 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_events`" ), 'pausa: los tres mensajes quedan registrados' );
	// Otra respuesta en la bandeja (aquí, un envío del canal) cierra el episodio: la siguiente pausa puede avisar una vez más. Sin pausa no hay aviso.
	$channel->send( 'web-acct', $sid, 'Otra respuesta' );
	$say( $opened['token'], 'Gracias' );
	can03_check( array( $notice, 'Otra respuesta', $notice ) === $texts( $sid ), 'pausa nueva: aviso nuevo tras otra respuesta' );
	$web_paused = false;
	$say( $opened['token'], 'Ya volvió el bot?' );
	can03_check( 3 === count( $texts( $sid ) ), 'sin pausa ni toma: sin aviso' );
	can03_check( ! $channel->notice( $sid, $notice ) || 4 === count( $texts( $sid ) ), 'notice directo es idempotente tras el aviso' );
	$jobs_before = (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE kind<>'web_ingest'" );
	$web_paused  = true;
	$say( $opened['token'], 'Otra vez' );
	$web_paused  = false;
	can03_check( $jobs_before === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE kind<>'web_ingest'" ), 'el aviso no crea trabajos de IA ni de salida' );

	// 11b. Hilo tomado por una asesora que aún no ha respondido: aviso; tras su respuesta, ninguno.
	$opened2 = $sessions->open();
	$sid2    = $sessions->peek( $opened2['token'] );
	$ident   = $store->identity( new Identity( 'web', 'web-acct', $sid2 ) );
	$thr     = $store->thread( $ident->id, 1 );
	$thr     = $store->append( $thr->id, 1, new Message( 1, 'customer', 'text', 'hola', Delivery::Received ), $thr->version );
	$work->run( static function () use ( $store, &$thr ): void { $thr = $store->append( $thr->id, 1, new Message( 2, 'bot', 'text', 'Hola, soy el asistente', Delivery::Sent ), $thr->version ); } );
	can03_check( null === $hold( $sid2 ), 'hilo con el bot: sin aviso' );
	$take( $thr->id, 12 );
	can03_check( $notice === $hold( $sid2 ), 'toma sin respuesta: aviso' );
	$say( $opened2['token'], 'Hola?' );
	$say( $opened2['token'], 'Hola??' );
	can03_check( array( $notice ) === $texts( $sid2 ), 'toma sin respuesta: un solo aviso' );
	$cur = $store->get( $thr->id, 1 );
	$store->append( $thr->id, 1, new Message( 3, 'agent', 'text', 'Ya te ayudo', Delivery::Sent, 12 ), $cur->version );
	can03_check( null === $hold( $sid2 ), 'tras la respuesta de la asesora: sin aviso' );

	// 11c. Pausa activa pero una asesora ya conversa: ningún aviso, por más que la visitante escriba. Al liberarse y pausarse otra vez, vuelve una vez.
	$opened3 = $sessions->open();
	$sid3    = $sessions->peek( $opened3['token'] );
	$id3     = $store->identity( new Identity( 'web', 'web-acct', $sid3 ) );
	$t3      = $store->thread( $id3->id, 1 );
	$t3      = $store->append( $t3->id, 1, new Message( 1, 'customer', 'text', 'hola', Delivery::Received ), $t3->version );
	$work->run( static function () use ( $store, &$t3 ): void { $t3 = $store->append( $t3->id, 1, new Message( 2, 'bot', 'text', 'Hola, soy el asistente', Delivery::Sent ), $t3->version ); } );
	$take( $t3->id, 12 );
	$cur3 = $store->get( $t3->id, 1 );
	$store->append( $t3->id, 1, new Message( 3, 'agent', 'text', 'Ya te ayudo', Delivery::Sent, 12 ), $cur3->version );
	$web_paused = true;
	can03_check( null === $hold( $sid3 ), 'pausa con asesora conversando: sin aviso' );
	$say( $opened3['token'], 'Gracias, una duda' );
	$say( $opened3['token'], 'Sigues ahí?' );
	can03_check( array() === $texts( $sid3 ), 'pausa con asesora conversando: la visitante escribe y no sale aviso' );
	$cur3 = $store_b->get( $t3->id, 1 );
	$store_b->save( $cur3->resume(), $cur3->version, 12 );
	$say( $opened3['token'], 'Hola de nuevo' );
	$say( $opened3['token'], 'Estoy esperando' );
	can03_check( array( $notice ) === $texts( $sid3 ), 'liberada y pausada otra vez: el aviso vuelve una sola vez' );
	$web_paused = false;

	// 12. Cableado: web_controller() del módulo debe construir el controlador con WebHold y el texto del catálogo `web-hold`.
	// Falla mientras Module.php no lo pase: sin él el aviso nunca se activa en producción.
	can03_check( 1 === preg_match( '/function web_controller\(\).*?return \$controller instanceof WebChatController/s', $module_src = (string) file_get_contents( __DIR__ . '/../../src/Module.php' ), $body ) && str_contains( $body[0], 'new WebHold(' ) && str_contains( $body[0], "'web-hold'" ) && str_contains( $body[0], 'web_bot_paused()' ), 'Module::web_controller() no pasa WebHold con web-hold y la pausa web' );

	// 10. Contrato del módulo: el bot web se pausa solo para el bot.
	$module = (string) file_get_contents( __DIR__ . '/../../src/Module.php' );
	can03_check( str_contains( $module, "( 'bot' === \$message->author && self::web_bot_paused() )" ), 'Module conserva la regla SUP02' );

	echo "CAN03 OK (integración): toma, pausa, reintento, carrera, duplicados y desorden.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'CAN03 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' en línea ' . $error->getLine() . "\n" );
	$exit = 1;
} finally {
	if ( $owned ) {
		foreach ( $tables as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
	}
	$conn->close();
	$conn_b->close();
}
exit( $exit );
