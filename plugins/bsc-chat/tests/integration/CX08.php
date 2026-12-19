<?php
/**
 * Pruebas de la solicitud de calificación al resolver un hilo.
 *
 * Usa puertos en memoria, el Transfer real, la política Meta real y el despachador real.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
spl_autoload_register(
	static function ( string $name ) use ( $root ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) ) {
			require_once $root . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
		}
	}
);
require_once $root . '/tests/Fakes/FixedClock.php';

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Application\Inbox\DeliverMessage;
use BSC\Chat\Application\Inbox\RequestRating;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Application\Inbox\WindowStatus;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\Rating;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Ports\ChannelAdapter;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\MessageDeliveryStore;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Tests\Fakes\FixedClock;

function check_cx08( bool $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'CX08: ' . $what );
	}
}

function throws_cx08( callable $operation, string $class, string $message, string $what ): void {
	try {
		$operation();
	} catch ( Throwable $error ) {
		check_cx08( $error instanceof $class && $message === $error->getMessage(), $what );
		return;
	}
	throw new RuntimeException( 'CX08: sin excepción en ' . $what );
}

/** Estado en memoria del hilo y del registro de calificaciones. */
final class Cx08World implements ConversationStore, UnitOfWork {
	public Conversation $thread;
	/** @var array<string,string> */
	public array $requests = array();
	/** @var array<string,int> */
	public array $answers = array();
	/** @var list<string> */
	public array $queue = array();
	public bool $complaint = false;
	public bool $opted_out = false;
	public bool $fail_enqueue = false;
	public string $channel = 'whatsapp';
	public ?DateTimeImmutable $last_inbound;

	public function __construct( public FixedClock $clock ) {
		$this->thread       = new Conversation( 'thread', 'identity', 1, sequence_no: 3 );
		$this->last_inbound = $clock->now()->modify( '-1 hour' );
	}
	public function identity( Identity $identity ): Identity {
		throw new LogicException( 'unused' );
	}
	public function thread( string $identity_id, int $team_id ): Conversation {
		throw new LogicException( 'unused' );
	}
	public function get( string $id, int $team_id ): ?Conversation {
		return 'thread' === $id && 1 === $team_id ? $this->thread : null;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->thread->assert_version( $expected );
		$this->thread = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		throw new LogicException( 'unused' );
	}
	public function messages( string $id, int $team_id, int $after ): array {
		return array();
	}
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}
	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}
	public function run_or_join( callable $operation ): mixed {
		return $this->run( $operation );
	}
	public function run( callable $operation ): mixed {
		$before = array( $this->thread, $this->requests, $this->answers, $this->queue );
		try {
			return $operation();
		} catch ( Throwable $error ) {
			list( $this->thread, $this->requests, $this->answers, $this->queue ) = $before;
			throw $error;
		}
	}
}

function make_cx08( ?string $now = null ): array {
	$clock  = new FixedClock( new DateTimeImmutable( $now ?? '2026-03-10T12:00:00Z' ) );
	$world  = new Cx08World( $clock );
	$rule   = array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array() );
	$policy = new ChannelPolicy( $clock, array( 'whatsapp' => array( 'a' => $rule ), 'instagram' => array( 'a' => $rule ) ) );
	$rating = new RequestRating(
		$world,
		$world,
		new WindowStatus( $policy, $clock ),
		$clock,
		static fn( Conversation $t ): array => array(
			'channel'        => $world->channel,
			'account'        => 'a',
			'sender'         => 's',
			'last_inbound'   => $world->last_inbound,
			'opted_out'      => $world->opted_out,
			'open_complaint' => $world->complaint,
		),
		static function ( Conversation $t, DateTimeImmutable $at ) use ( $world ): bool {
			if ( isset( $world->requests[ $t->id ] ) ) {
				return false;
			}
			$world->requests[ $t->id ] = $at->format( 'c' );
			return true;
		},
		static function ( Conversation $t ) use ( $world ): void {
			if ( $world->fail_enqueue ) {
				throw new RuntimeException( 'enqueue_failed' );
			}
			$world->queue[] = 'rating';
		},
		static function ( Conversation $t, Rating $r, DateTimeImmutable $at ) use ( $world ): string {
			if ( ! isset( $world->requests[ $t->id ] ) ) {
				return 'not_requested';
			}
			if ( isset( $world->answers[ $t->id ] ) ) {
				return 'duplicate';
			}
			$world->answers[ $t->id ] = $r->score;
			return 'recorded';
		}
	);
	$transfer = new Transfer(
		$world,
		$world,
		static fn( int $u, string $c, int $a, int $tm, string $ch, ?int $o ): bool => $u === $o,
		static fn( int $u, int $a, int $tm, string $ch, string $s, ?int $o ): bool => null === $o,
		static fn(): bool => false,
		$clock,
		static function ( Conversation $t ): void {}
	);
	return array( $world, $rating, $transfer, $clock );
}

/** Lleva el hilo hasta resuelto con el caso de uso real. */
function resolve_cx08( Cx08World $world, Transfer $transfer ): Conversation {
	$agent = new Actor( 2, 1, array( 'bsc_chat_reply' ) );
	$taken = $transfer->take( $agent, 'thread', $world->thread->version, 1, 'whatsapp' );
	return $transfer->resolve( $agent, 'thread', $taken->version, 1, 'whatsapp' );
}

// Dominio: valores cerrados.
foreach ( range( 1, 5 ) as $n ) {
	check_cx08( $n === Rating::from_payload( 'rating:' . $n )->score && 'rating:' . $n === ( new Rating( $n ) )->payload(), 'payload ' . $n );
}
check_cx08( 5 === count( Rating::payloads() ), 'cinco opciones' );
foreach ( array( '', 'rating:0', 'rating:6', 'rating:10', 'rating:-1', 'rating:5 ', "rating:5\n", 'Rating:5', 'rating:', 'rating:5;drop', '5', 'rating:۵' ) as $bad ) {
	throws_cx08( static fn() => Rating::from_payload( $bad ), InvalidArgumentException::class, 'invalid_rating', 'payload inválido ' . json_encode( $bad ) );
}
throws_cx08( static fn() => new Rating( 0 ), InvalidArgumentException::class, 'invalid_rating', 'rango bajo' );
throws_cx08( static fn() => new Rating( 6 ), InvalidArgumentException::class, 'invalid_rating', 'rango alto' );

// Normal: resolver, pedir una vez, registrar la primera respuesta.
list( $world, $rating, $transfer, $clock ) = make_cx08();
check_cx08( 'not_resolved' === $rating->request( 'thread', 1 ), 'hilo sin resolver' );
$resolved = resolve_cx08( $world, $transfer );
check_cx08( ConversationState::Resolved === $resolved->state, 'resuelto con el Transfer real' );
check_cx08( RequestRating::REQUESTED === $rating->request( 'thread', 1 ) && array( 'rating' ) === $world->queue, 'solicitud encolada' );
check_cx08( 'already_requested' === $rating->request( 'thread', 1 ) && 1 === count( $world->queue ), 'una sola solicitud por hilo' );
check_cx08( 'recorded' === $rating->answer( 'thread', 1, 'rating:4' ) && 4 === $world->answers['thread'], 'respuesta registrada' );
check_cx08( 'duplicate' === $rating->answer( 'thread', 1, 'rating:1' ) && 4 === $world->answers['thread'], 'segunda respuesta ignorada' );
check_cx08( 'already_requested' === $rating->request( 'thread', 1 ), 'no se vuelve a pedir tras responder' );

// Adversos: reclamo abierto, contacto no deseado, ventana y canales.
list( $world, $rating, $transfer ) = make_cx08();
resolve_cx08( $world, $transfer );
$world->complaint = true;
check_cx08( 'open_complaint' === $rating->request( 'thread', 1 ) && array() === $world->queue && array() === $world->requests, 'reclamo abierto' );
$world->complaint = false;
$world->opted_out = true;
check_cx08( 'opted_out' === $rating->request( 'thread', 1 ) && array() === $world->queue && array() === $world->requests, 'pidió no ser contactada' );
$world->opted_out = false;
check_cx08( RequestRating::REQUESTED === $rating->request( 'thread', 1 ), 'al cesar el motivo sí se pide' );

foreach ( array( 'whatsapp', 'instagram' ) as $channel ) {
	list( $world, $rating, $transfer, $clock ) = make_cx08();
	resolve_cx08( $world, $transfer );
	$world->channel      = $channel;
	$world->last_inbound = $clock->now()->modify( '-86400 seconds' );
	check_cx08( 'outside_window' === $rating->request( 'thread', 1 ) && array() === $world->queue && array() === $world->requests, $channel . ' a las 24 h exactas' );
	$world->last_inbound = $clock->now()->modify( '-90000 seconds' );
	check_cx08( 'outside_window' === $rating->request( 'thread', 1 ), $channel . ' vencida' );
	$world->last_inbound = null;
	check_cx08( 'outside_window' === $rating->request( 'thread', 1 ), $channel . ' sin mensaje de la clienta' );
	$world->last_inbound = $clock->now()->modify( '-86399 seconds' );
	check_cx08( RequestRating::REQUESTED === $rating->request( 'thread', 1 ), $channel . ' un segundo antes del cierre' );
}
list( $world, $rating, $transfer, $clock ) = make_cx08();
resolve_cx08( $world, $transfer );
$world->channel      = 'web';
$world->last_inbound = null;
check_cx08( RequestRating::REQUESTED === $rating->request( 'thread', 1 ), 'web no tiene ventana' );

// Adversos: la cuenta sin política no se contacta, el hilo ajeno no existe, el envío fallido revierte la reserva.
list( $world, $rating, $transfer ) = make_cx08();
resolve_cx08( $world, $transfer );
throws_cx08( static fn() => $rating->request( 'thread', 2 ), DomainException::class, 'thread_not_found', 'otro equipo' );
throws_cx08( static fn() => $rating->request( 'otro', 1 ), DomainException::class, 'thread_not_found', 'hilo inexistente' );
throws_cx08( static fn() => $rating->answer( 'thread', 2, 'rating:5' ), DomainException::class, 'thread_not_found', 'respuesta de otro equipo' );
$world->fail_enqueue = true;
throws_cx08( static fn() => $rating->request( 'thread', 1 ), RuntimeException::class, 'enqueue_failed', 'falla del envío' );
check_cx08( array() === $world->requests && array() === $world->queue, 'la reserva se revierte con el envío' );
$world->fail_enqueue = false;
check_cx08( RequestRating::REQUESTED === $rating->request( 'thread', 1 ), 'reintento tras el fallo' );

// Adversos de la respuesta: sin solicitud, carga cerrada, resultado fuera de la lista.
list( $world, $rating, $transfer ) = make_cx08();
resolve_cx08( $world, $transfer );
check_cx08( 'not_requested' === $rating->answer( 'thread', 1, 'rating:5' ) && array() === $world->answers, 'respuesta sin solicitud' );
foreach ( array( 'rating:9', "rating:5\n", '' ) as $bad ) {
	throws_cx08( static fn() => $rating->answer( 'thread', 1, $bad ), InvalidArgumentException::class, 'invalid_rating', 'respuesta inválida' );
}
check_cx08( array() === $world->answers, 'nada se guarda con carga inválida' );

// Estados no resueltos: bot, espera y atendido no piden.
list( $world, $rating ) = make_cx08();
foreach ( array( 'bot' => $world->thread, 'waiting' => $world->thread->request_human( 'help', $world->clock->now() ) ) as $label => $thread ) {
	$world->thread = $thread;
	check_cx08( 'not_resolved' === $rating->request( 'thread', 1 ) && array() === $world->queue, $label );
}

/** Canal simulado que cuenta los envíos. */
final class Cx08Adapter implements ChannelAdapter {
	/** @var list<string> */
	public array $bodies = array();
	public function normalize( array $data ): InboundEvent {
		throw new LogicException( 'unused' );
	}
	public function send( string $account, string $sender, string $body ): DeliveryResult {
		$this->bodies[] = $body;
		return new DeliveryResult( Delivery::Sent, 'remote-' . count( $this->bodies ) );
	}
}

// ---------------------------------------------------------------------------
// Persistencia y entrega reales: MySQL desechable, ReplyQueue, MessageDeliveryStore y DeliverMessage.
// ---------------------------------------------------------------------------
define( 'ARRAY_A', 'ARRAY_A' );
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

/** UUID v4 para un trabajo forzado. */
function uuid_cx08(): string {
	$hex = bin2hex( random_bytes( 16 ) );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
}

/** Superficie wpdb mínima sobre una conexión real. */
final class Cx08Connection {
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
class_alias( Cx08Connection::class, 'wpdb' );

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "CX08 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn_a = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
$conn_b = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $conn_a instanceof mysqli || ! $conn_b instanceof mysqli ) {
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$tables = array( 'identities', 'threads', 'messages', 'reads', 'changes', 'events', 'jobs' );
$owned  = false;
$exit   = 0;
$db     = new Cx08Connection( $conn_a, $prefix );
try {
	check_cx08( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	$ddl = require __DIR__ . '/../../migrations/001_tables.php';
	foreach ( $tables as $table ) {
		check_cx08( true === $db->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'creación de ' . $table );
		$owned = true;
	}
	$crypto = new BSC\Chat\Infrastructure\Security\Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$clock  = new class implements BSC\Chat\Ports\Clock {
		public function now(): DateTimeImmutable {
			return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		}
	};
	$policy = new ChannelPolicy( $clock, array( 'whatsapp' => array( 'acct' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array() ) ) ) );
	$text   = trim( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/rating.md' ) );
	check_cx08( '' !== $text && 1 === substr_count( $text, '?' ), 'rating.md: una sola pregunta' );

	$paused  = false;
	$age     = 60;
	$opt_out = false;
	$reasons = array();
	$adapter = new Cx08Adapter();
	/** Pila completa sobre una conexión. */
	$stack = static function ( mysqli $link ) use ( $prefix, $crypto, $clock, $policy, $text, &$paused, &$age, &$opt_out, &$reasons, $adapter ): array {
		$cdb   = new Cx08Connection( $link, $prefix );
		$work  = new BSC\Chat\Infrastructure\Db\UnitOfWork( $cdb );
		$audit = new BSC\Chat\Infrastructure\Db\AuditStore( $cdb, $work );
		$store = new BSC\Chat\Infrastructure\Db\ChatStore( $cdb, $work, $crypto, $audit );
		$queue = new BSC\Chat\Infrastructure\Db\ReplyQueue( $cdb, $work );
		$facts = static function ( Identity $id, Conversation $thread, Message $message, string $purpose ) use ( &$paused, &$age ): array {
			$at = new DateTimeImmutable( '-' . $age . ' seconds', new DateTimeZone( 'UTC' ) );
			return array(
				'paused' => $paused,
				'grant'  => array( 'channel' => 'whatsapp', 'account' => $id->account, 'sender' => $id->subject, 'purpose' => $purpose, 'granted' => true ),
				'events' => array( array( 'event' => new InboundEvent( 'whatsapp', $id->account, $id->subject, 'ev-' . $thread->id, 'msg-' . $thread->id, $at ), 'kind' => 'message.text', 'echo' => false, 'private' => true ) ),
			);
		};
		$delivery = new DeliverMessage( new BSC\Chat\Infrastructure\Db\MessageDeliveryStore( $cdb, $work, $store, $crypto, $audit, $facts ), $policy, $clock, static fn(): bool => true, static fn(): Cx08Adapter => $adapter );
		$transfer = new Transfer(
			$store,
			$work,
			static fn( int $u, string $c, int $a, int $t, string $ch, ?int $o ): bool => $u === $o,
			static fn( int $u, int $a, int $t, string $ch, string $s, ?int $o ): bool => null === $o,
			static fn(): bool => false,
			$clock,
			static function ( Conversation $t ) use ( &$reasons ): void {
				$reasons[ $t->id ][] = (string) $t->reason;
			}
		);
		$rating = new RequestRating(
			$store,
			$work,
			new WindowStatus( $policy, $clock ),
			$clock,
			static function ( Conversation $t ) use ( &$age, &$opt_out, &$reasons ): array {
				return array(
					'channel'        => 'whatsapp',
					'account'        => 'acct',
					'sender'         => 'subject',
					'last_inbound'   => new DateTimeImmutable( '-' . $age . ' seconds', new DateTimeZone( 'UTC' ) ),
					'opted_out'      => $opt_out,
					// Regla de reclamo: el hilo pasó a espera con un motivo de reclamo mientras estuvo abierto.
					'open_complaint' => count( array_filter( $reasons[ $t->id ] ?? array(), array( Rating::class, 'is_complaint_reason' ) ) ) > 0,
				);
			},
			static fn( Conversation $t, DateTimeImmutable $at ): bool => ! $queue->has_rating( $t ),
			static function ( Conversation $t ) use ( $store, $queue, $text ): void {
				$next = $store->append( $t->id, $t->team_id, new Message( $t->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $t->version );
				$queue->enqueue_rating( $next );
			},
			// Registro de prueba: un mensaje interno del sistema; la primera respuesta gana.
			static function ( Conversation $t, Rating $r, DateTimeImmutable $at ) use ( $store, $queue ): string {
				if ( ! $queue->has_rating( $t ) ) {
					return 'not_requested';
				}
				foreach ( $store->messages( $t->id, $t->team_id, 0 ) as $m ) {
					if ( str_starts_with( $m->body, 'Calificación: ' ) ) {
						return 'duplicate';
					}
				}
				$store->append( $t->id, $t->team_id, new Message( $t->sequence_no + 1, 'system', 'event', 'Calificación: ' . $r->score, Delivery::Internal ), $t->version );
				return 'recorded';
			}
		);
		return array( $cdb, $store, $queue, $transfer, $rating, $delivery, $work );
	};
	list( $db, $store, $queue, $transfer, $rating, $delivery, $work ) = $stack( $conn_a );

	/** Hilo con una entrada de la clienta, atendido por la agente 2 y resuelto con el Transfer real. */
	$resolved = static function ( ?string $reason = null ) use ( $store, $transfer ): Conversation {
		static $n = 0;
		++$n;
		$identity = $store->identity( new Identity( 'whatsapp', 'acct', 'subject-' . $n ) );
		$thread   = $store->thread( $identity->id, 1 );
		$thread   = $store->append( $thread->id, 1, new Message( 1, 'customer', 'text', 'hola', Delivery::Received ), $thread->version );
		$agent    = new Actor( 2, 1, array( 'bsc_chat_reply' ) );
		if ( null !== $reason ) {
			$thread = $transfer->request( $agent, $thread->id, $thread->version, 1, 'whatsapp', $reason );
		}
		$thread = $transfer->take( $agent, $thread->id, $thread->version, 1, 'whatsapp' );
		return $transfer->resolve( $agent, $thread->id, $thread->version, 1, 'whatsapp' );
	};
	$lease = static function ( string $thread_id ) use ( $db, $prefix ): string {
		$job = $db->get_var( $db->prepare( "SELECT id FROM `{$prefix}bsc_chat_jobs` WHERE thread_id=%s AND kind='message.send' ORDER BY created_at DESC,id LIMIT 1", $thread_id ) );
		check_cx08( null !== $job, 'trabajo creado' );
		check_cx08( 1 === $db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_jobs` SET state='leased',lease_until=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 5 MINUTE) WHERE id=%s", $job ) ), 'reserva' );
		return $job;
	};
	$begin = static fn( string $job ): callable => static function () use ( $db, $prefix, $job ): void {
		$db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_jobs` SET state='in_flight' WHERE id=%s", $job ) );
	};
	$jobs  = static fn( string $tid ): int => (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE thread_id=%s AND purpose='rating'", $tid ) );
	$state = static fn( string $tid, int $seq ): string => (string) $db->get_var( $db->prepare( "SELECT delivery FROM `{$prefix}bsc_chat_messages` WHERE thread_id=%s AND sequence_no=%d", $tid, $seq ) );

	// Normal: resolver, solicitar, enviar por el despachador real, una sola vez.
	$t = $resolved();
	check_cx08( 'requested' === $rating->request( $t->id, 1 ) && 1 === $jobs( $t->id ), 'solicitud encolada' );
	$job = $lease( $t->id );
	check_cx08( 'done' === $delivery->handle( $job, $begin( $job ) ), 'entrega' );
	check_cx08( array( $text ) === $adapter->bodies && 'accepted' === $state( $t->id, 2 ), 'la clienta recibe la solicitud de calificación' );
	check_cx08( 'done' === $delivery->handle( $job, $begin( $job ) ) && 1 === count( $adapter->bodies ), 'entrega repetida' );
	check_cx08( 'already_requested' === $rating->request( $t->id, 1 ) && 1 === $jobs( $t->id ) && 1 === count( $adapter->bodies ), 'una sola solicitud por hilo' );
	check_cx08( 'recorded' === $rating->answer( $t->id, 1, 'rating:5' ) && 'duplicate' === $rating->answer( $t->id, 1, 'rating:2' ), 'respuesta de un toque registrada una vez' );
	$logged = array_values( array_filter( array_map( static fn( Message $m ): string => $m->body, $store->messages( $t->id, 1, 0 ) ), static fn( string $b ): bool => str_starts_with( $b, 'Calificación: ' ) ) );
	check_cx08( array( 'Calificación: 5' ) === $logged, 'queda en el hilo' );
	// Solo la carga del botón cuenta: texto libre o un dígito suelto no se interpretan.
	foreach ( array( '5', 'muy bien', '5 estrellas', 'rating:5 ' ) as $free ) {
		throws_cx08( static fn() => $rating->answer( $t->id, 1, $free ), InvalidArgumentException::class, 'invalid_rating', 'texto libre ' . $free );
	}

	// Decisiones sobre la base real: reclamo, no contactar, ventana.
	$c = $resolved( 'complaint' );
	check_cx08( 'open_complaint' === $rating->request( $c->id, 1 ) && 0 === $jobs( $c->id ), 'reclamo abierto' );
	$o       = $resolved();
	$opt_out = true;
	check_cx08( 'opted_out' === $rating->request( $o->id, 1 ) && 0 === $jobs( $o->id ), 'no contactar' );
	$opt_out = false;
	$w       = $resolved();
	$age     = 86400;
	check_cx08( 'outside_window' === $rating->request( $w->id, 1 ) && 0 === $jobs( $w->id ), 'fuera de ventana' );
	$age = 60;

	// El despachador real vuelve a verificar: ventana cerrada, pausa, hilo reabierto y mensaje superado.
	$before = count( $adapter->bodies );
	$d1     = $resolved();
	$rating->request( $d1->id, 1 );
	$job = $lease( $d1->id );
	$age = 90000;
	$delivery->handle( $job, $begin( $job ) );
	$age = 60;
	check_cx08( $before === count( $adapter->bodies ) && 'cancelled' === $state( $d1->id, 2 ), 'ventana cerrada al enviar' );
	$d2 = $resolved();
	$rating->request( $d2->id, 1 );
	$job    = $lease( $d2->id );
	$paused = true;
	$delivery->handle( $job, $begin( $job ) );
	$paused = false;
	check_cx08( $before === count( $adapter->bodies ) && 'cancelled' === $state( $d2->id, 2 ), 'pausa' );
	$d3 = $resolved();
	$rating->request( $d3->id, 1 );
	$job     = $lease( $d3->id );
	$current = $store->get( $d3->id, 1 );
	$store->save( $current->reopen(), $current->version );
	$delivery->handle( $job, $begin( $job ) );
	check_cx08( $before === count( $adapter->bodies ) && 'cancelled' === $state( $d3->id, 2 ), 'hilo reabierto: otra generación' );
	$d4 = $resolved();
	$rating->request( $d4->id, 1 );
	$job     = $lease( $d4->id );
	$current = $store->get( $d4->id, 1 );
	$store->append( $d4->id, 1, new Message( $current->sequence_no + 1, 'customer', 'text', 'otra cosa', Delivery::Received ), $current->version );
	$delivery->handle( $job, $begin( $job ) );
	check_cx08( $before === count( $adapter->bodies ) && 'cancelled' === $state( $d4->id, 2 ), 'mensaje superado por otro' );

	// Solo una solicitud sale por hilo aunque se fuerce un segundo trabajo: lo impide la consulta del almacén.
	$e = $resolved();
	$rating->request( $e->id, 1 );
	$job = $lease( $e->id );
	$delivery->handle( $job, $begin( $job ) );
	$sent    = count( $adapter->bodies );
	$current = $store->get( $e->id, 1 );
	$extra   = $store->append( $e->id, 1, new Message( $current->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $current->version );
	$second  = uuid_cx08();
	check_cx08( 1 === $db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_jobs` (id,dedupe_key,thread_id,kind,purpose,ref_id,generation,state,lease_until,due_at,created_at) SELECT %s,UNHEX(%s),t.id,'message.send','rating',m.id,t.generation,'leased',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 5 MINUTE),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM `{$prefix}bsc_chat_messages` m JOIN `{$prefix}bsc_chat_threads` t ON t.id=m.thread_id WHERE t.id=%s AND m.sequence_no=%d", $second, bin2hex( random_bytes( 32 ) ), $e->id, $extra->sequence_no ) ), 'segundo trabajo forzado' );
	$delivery->handle( $second, $begin( $second ) );
	check_cx08( $sent === count( $adapter->bodies ) && 'cancelled' === $state( $e->id, $extra->sequence_no ), 'segunda solicitud del hilo no sale' );

	// La vía de calificación no abre un hueco: otro texto del bot en un hilo resuelto (servicio o cortesía) sigue sin salir.
	foreach ( array( 'service', 'courtesy' ) as $purpose ) {
		$h       = $resolved();
		$current = $store->get( $h->id, 1 );
		$stray   = $store->append( $h->id, 1, new Message( $current->sequence_no + 1, 'bot', 'text', 'respuesta suelta', Delivery::Pending ), $current->version );
		$stray_job = uuid_cx08();
		check_cx08( 1 === $db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_jobs` (id,dedupe_key,thread_id,kind,purpose,ref_id,generation,state,lease_until,due_at,created_at) SELECT %s,UNHEX(%s),t.id,'message.send',%s,m.id,t.generation,'leased',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 5 MINUTE),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM `{$prefix}bsc_chat_messages` m JOIN `{$prefix}bsc_chat_threads` t ON t.id=m.thread_id WHERE t.id=%s AND m.sequence_no=%d", $stray_job, bin2hex( random_bytes( 32 ) ), $purpose, $h->id, $stray->sequence_no ) ), 'trabajo ajeno ' . $purpose );
		$before_stray = count( $adapter->bodies );
		$delivery->handle( $stray_job, $begin( $stray_job ) );
		check_cx08( $before_stray === count( $adapter->bodies ) && 'cancelled' === $state( $h->id, $stray->sequence_no ), 'hilo resuelto: texto del bot con propósito ' . $purpose . ' no sale' );
	}

	// Dos conexiones: la solicitud simultánea no produce otro envío.
	list( $db_b, $store_b, $queue_b, , $rating_b, $delivery_b, $work_b ) = $stack( $conn_b );
	$db_b->query( 'SET SESSION innodb_lock_wait_timeout=1' );
	$r       = $resolved();
	$blocked = null;
	$work->run(
		static function () use ( $rating, $rating_b, $r, &$blocked ): void {
			check_cx08( 'requested' === $rating->request( $r->id, 1 ), 'A solicita' );
			// B intenta lo mismo mientras A no confirma: queda bloqueada por la fila del hilo.
			try {
				$blocked = $rating_b->request( $r->id, 1 );
			} catch ( Throwable $error ) {
				$blocked = 'blocked';
			}
		}
	);
	check_cx08( 'requested' !== $blocked && 1 === $jobs( $r->id ), 'B no pudo solicitar mientras A tenía el hilo' );
	check_cx08( 'already_requested' === $rating_b->request( $r->id, 1 ) && 1 === $jobs( $r->id ), 'B tras la confirmación de A' );
	// Aunque B llegue con el hilo ya actualizado por A, el índice único de la cola rechaza el segundo trabajo.
	$committed = $store_b->get( $r->id, 1 );
	throws_cx08( static fn() => $work_b->run( static fn() => $queue_b->enqueue_rating( $committed ) ), RuntimeException::class, 'reply_enqueue_failed', 'índice único' );
	check_cx08( 1 === $jobs( $r->id ), 'un solo trabajo' );
	$job = $lease( $r->id );
	$delivery->handle( $job, $begin( $job ) );
	$sent = count( $adapter->bodies );
	$delivery_b->handle( $job, $begin( $job ) );
	check_cx08( $sent === count( $adapter->bodies ), 'dos despachadores, un solo envío' );

	echo "CX08 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'CX08 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' en línea ' . $error->getLine() . "\n" );
	$exit = 1;
} finally {
	if ( $owned ) {
		foreach ( $tables as $table ) {
			$conn_a->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
	}
	$conn_a->close();
	$conn_b->close();
}
exit( $exit );
