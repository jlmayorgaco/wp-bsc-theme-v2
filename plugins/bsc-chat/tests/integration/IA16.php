<?php
/**
 * Mensajes multimedia contra MySQL desechable, entrega real y canal simulado.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\HandleMedia;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Inbox\DeliverMessage;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\MediaKind;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\MessageDeliveryStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\ChannelAdapter;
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
// El runner exige una sola suite por ID: las pruebas unitarias se ejecutan aquí primero.
require __DIR__ . '/../Fakes/IA16Media.php';
define( 'ARRAY_A', 'ARRAY_A' );
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $data, $flags, $depth ); }

/** Adaptador CLI de conexión real. */
final class IA16Connection {
	public string $last_error = '';

	/**
	 * @param mysqli $connection Conexión aislada.
	 * @param string $prefix Prefijo exclusivo.
	 */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** @param string $sql Plantilla. @param string|int ...$args Valores. */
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

	/** @param string $sql Consulta. */
	public function query( string $sql ): int|bool {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	/** @param string $sql Consulta. @param string $format Formato. @return array<string,mixed>|null */
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
	}
}
class_alias( IA16Connection::class, 'wpdb' );

/** Reloj mutable. */
final class IA16Clock implements Clock {
	public function now(): DateTimeImmutable { return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ); }
}

/** Canal simulado que cuenta los envíos. */
final class IA16Adapter implements ChannelAdapter {
	/** @var list<string> */
	public array $bodies = array();
	public function normalize( array $data ): InboundEvent { throw new LogicException( 'unused' ); }
	public function send( string $account, string $sender, string $body ): DeliveryResult {
		$this->bodies[] = $body;
		return new DeliveryResult( Delivery::Sent, 'remote-' . count( $this->bodies ) );
	}
}

/**
 * Comprueba una condición del contrato.
 *
 * @param bool   $ok Resultado esperado.
 * @param string $message Condición verificada.
 * @throws RuntimeException Si falla.
 */
function ia16i_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'IA16: ' . $message );
	}
}

/** Genera un UUID v4 en minúsculas. */
function ia16i_uuid(): string {
	$hex = bin2hex( random_bytes( 16 ) );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "IA16 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $conn instanceof mysqli ) {
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new IA16Connection( $conn, $prefix );
$tables = array( 'identities', 'threads', 'messages', 'reads', 'changes', 'events', 'jobs' );
$owned  = false;
$exit   = 0;
try {
	ia16i_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	$ddl = require __DIR__ . '/../../migrations/001_tables.php';
	foreach ( $tables as $table ) {
		ia16i_check( true === $db->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'creación de ' . $table );
		$owned = true;
	}
	$work   = new UnitOfWork( $db );
	$audit  = new AuditStore( $db, $work );
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$store  = new ChatStore( $db, $work, $crypto, $audit );
	$queue  = new ReplyQueue( $db, $work );
	$clock  = new IA16Clock();
	$policy = new ChannelPolicy( $clock, array( 'whatsapp' => array( 'acct' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array() ) ) ) );

	// Hechos del servidor. Los mensajes multimedia ya procesados cuentan como entrada del cliente para la ventana.
	$paused = false;
	$age    = 60;
	$facts  = static function ( Identity $id, Conversation $thread, Message $message, string $purpose ) use ( &$paused, &$age ): array {
		$at = new DateTimeImmutable( '-' . $age . ' seconds', new DateTimeZone( 'UTC' ) );
		return array(
			'paused' => $paused,
			'grant'  => array( 'channel' => 'whatsapp', 'account' => $id->account, 'sender' => $id->subject, 'purpose' => 'service', 'granted' => true ),
			'events' => array( array( 'event' => new InboundEvent( 'whatsapp', $id->account, $id->subject, 'ev-' . $thread->id, 'msg-' . $thread->id, $at ), 'kind' => 'message.text', 'echo' => false, 'private' => true ) ),
		);
	};
	$adapter  = new IA16Adapter();
	$delivery = new DeliverMessage( new MessageDeliveryStore( $db, $work, $store, $crypto, $audit, $facts ), $policy, $clock, static fn(): bool => true, static fn(): IA16Adapter => $adapter );

	$notified = 0;
	$media    = new HandleMedia(
		$store,
		$work,
		$clock,
		static function ( string $key ): string {
			$text = file_get_contents( __DIR__ . '/../../messages/es_CO/' . $key . '.md' );
			ia16i_check( is_string( $text ), 'fuente' );
			return trim( $text );
		},
		static fn(): bool => true,
		static function ( Conversation $t, string $event ) use ( $queue ): void { $queue->enqueue_courtesy( $t, $event ); },
		static function () use ( &$notified ): void { ++$notified; },
		true
	);

	$n = 0;
	/** Crea un hilo con una entrada multimedia del cliente ya procesada. */
	$scenario = static function ( string $event_kind = 'message.unsupported', string $event_state = 'processed' ) use ( $store, $db, $prefix, &$n ): array {
		++$n;
		$identity = $store->identity( new Identity( 'whatsapp', 'acct', 'subject-' . $n ) );
		$thread   = $store->thread( $identity->id, 1 );
		$thread   = $store->append( $thread->id, 1, new Message( 1, 'customer', 'unsupported', 'audio', Delivery::Received ), $thread->version );
		$event    = ia16i_uuid();
		ia16i_check( 1 === $db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_events` (id,dedupe_key,kind,thread_id,state,received_at,occurred_at) VALUES (%s,UNHEX(%s),%s,%s,%s,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", $event, bin2hex( random_bytes( 32 ) ), $event_kind, $thread->id, $event_state ) ), 'evento' );
		return array( $thread, $event );
	};
	/** Simula al trabajador: toma el trabajo de envío del hilo. */
	$lease = static function ( string $thread_id ) use ( $db, $prefix ): string {
		$job = $db->get_var( $db->prepare( "SELECT id FROM `{$prefix}bsc_chat_jobs` WHERE thread_id=%s AND kind='message.send' ORDER BY created_at DESC,id LIMIT 1", $thread_id ) );
		ia16i_check( null !== $job, 'trabajo creado' );
		ia16i_check( 1 === $db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_jobs` SET state='leased',lease_until=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 5 MINUTE) WHERE id=%s", $job ) ), 'reserva' );
		return $job;
	};
	$begin    = static fn( string $job ): callable => static function () use ( $db, $prefix, $job ): void {
		$db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_jobs` SET state='in_flight' WHERE id=%s", $job ) );
	};
	$state_of = static fn( string $thread_id, int $seq ): string => (string) $db->get_var( $db->prepare( "SELECT delivery FROM `{$prefix}bsc_chat_messages` WHERE thread_id=%s AND sequence_no=%d", $thread_id, $seq ) );
	$voice    = trim( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/media-voice.md' ) );

	// Nota de voz: una sola cortesía aprobada y el hilo queda en espera.
	list( $thread, $event ) = $scenario();
	ia16i_check( 'pending' === $media->handle( $thread->id, 1, $thread->generation, $thread->version, MediaKind::Voice, $event ), 'voz pendiente' );
	$waiting = $store->get( $thread->id, 1 );
	ia16i_check( ConversationState::Waiting === $waiting->state && 'media_voice' === $waiting->reason && 1 === $notified, 'voz en espera' );
	ia16i_check( '1' === $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE thread_id=%s AND purpose='courtesy' AND generation=%d", $thread->id, $waiting->generation ) ), 'trabajo de cortesía con la generación nueva' );
	$job = $lease( $thread->id );
	ia16i_check( 'done' === $delivery->handle( $job, $begin( $job ) ), 'entrega' );
	ia16i_check( array( $voice ) === $adapter->bodies && 'accepted' === $state_of( $thread->id, 2 ), 'la clienta recibe exactamente el mensaje aprobado' );
	ia16i_check( ConversationState::Waiting === $store->get( $thread->id, 1 )->state, 'sigue en espera' );
	// Entrega repetida y turno repetido: ningún segundo envío.
	ia16i_check( 'done' === $delivery->handle( $job, $begin( $job ) ) && 1 === count( $adapter->bodies ), 'entrega repetida' );
	ia16i_check( 'discarded' === $media->handle( $thread->id, 1, $thread->generation, $thread->version, MediaKind::Voice, $event ) && 1 === count( $adapter->bodies ), 'turno repetido' );
	// Una segunda cortesía de la misma generación no se envía aunque exista otro evento procesado.
	$other   = ia16i_uuid();
	$db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_events` (id,dedupe_key,kind,thread_id,state,received_at,occurred_at) VALUES (%s,UNHEX(%s),'message.unsupported',%s,'processed',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", $other, bin2hex( random_bytes( 32 ) ), $thread->id ) );
	$again = $store->append( $thread->id, 1, new Message( 3, 'bot', 'text', 'Otra cortesía', Delivery::Pending ), $waiting->version );
	$work->run( static fn() => $queue->enqueue_courtesy( $again, $other ) );
	$job2 = $lease( $thread->id );
	$delivery->handle( $job2, $begin( $job2 ) );
	ia16i_check( 1 === count( $adapter->bodies ) && 'cancelled' === $state_of( $thread->id, 3 ), 'una cortesía por generación' );

	// Ventana cerrada: no se envía.
	list( $thread, $event ) = $scenario();
	ia16i_check( 'pending' === $media->handle( $thread->id, 1, $thread->generation, $thread->version, MediaKind::Image, $event ), 'foto pendiente' );
	$job = $lease( $thread->id );
	$age = 90000;
	$delivery->handle( $job, $begin( $job ) );
	ia16i_check( 1 === count( $adapter->bodies ) && 'cancelled' === $state_of( $thread->id, 2 ) && ConversationState::Waiting === $store->get( $thread->id, 1 )->state, 'ventana cerrada' );
	$age = 60;

	// Pausa del canal: no se envía.
	list( $thread, $event ) = $scenario();
	$media->handle( $thread->id, 1, $thread->generation, $thread->version, MediaKind::Voice, $event );
	$job    = $lease( $thread->id );
	$paused = true;
	$delivery->handle( $job, $begin( $job ) );
	ia16i_check( 1 === count( $adapter->bodies ) && 'cancelled' === $state_of( $thread->id, 2 ), 'pausa' );
	$paused = false;

	// Evento sin procesar: nada se confirma y el hilo sigue con el bot.
	list( $thread, $event ) = $scenario( 'message.unsupported', 'pending' );
	try {
		$media->handle( $thread->id, 1, $thread->generation, $thread->version, MediaKind::Voice, $event );
		throw new LogicException( 'IA16: evento sin procesar aceptado' );
	} catch ( RuntimeException $error ) {
		ia16i_check( 'operation_aborted' === $error->getMessage() || 'reply_enqueue_failed' === $error->getMessage(), 'evento sin procesar' );
	}
	$kept = $store->get( $thread->id, 1 );
	ia16i_check( ConversationState::Bot === $kept->state && 1 === count( $store->messages( $thread->id, 1, 0 ) ), 'sin efectos parciales' );

	// Evento fuera de la lista cerrada: la cortesía se cancela sin enviar.
	list( $thread, $event ) = $scenario( 'status.read' );
	$media->handle( $thread->id, 1, $thread->generation, $thread->version, MediaKind::Voice, $event );
	$job = $lease( $thread->id );
	$delivery->handle( $job, $begin( $job ) );
	ia16i_check( 1 === count( $adapter->bodies ) && 'cancelled' === $state_of( $thread->id, 2 ), 'tipo de evento ajeno' );

	// Evento de otro hilo: tampoco se liga.
	list( $thread, $event )   = $scenario();
	list( $stranger, $alien ) = $scenario();
	try {
		$media->handle( $thread->id, 1, $thread->generation, $thread->version, MediaKind::Voice, $alien );
		throw new LogicException( 'IA16: evento ajeno aceptado' );
	} catch ( RuntimeException $error ) {
		ia16i_check( ConversationState::Bot === $store->get( $thread->id, 1 )->state, 'evento de otro hilo' );
	}

	echo "IA16 OK (integración): cortesía multimedia, ventana, pausa y repetición.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'IA16 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' en línea ' . $error->getLine() . "\n" );
	$exit = 1;
} finally {
	if ( $owned ) {
		foreach ( $tables as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
	}
	$conn->close();
}
exit( $exit );
