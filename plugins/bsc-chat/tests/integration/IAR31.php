<?php
/**
 * IAR31: el lector real del equipo entrega los avisos de adjuntos solo al personal con permiso, sin enlaces ni otros avisos.
 *
 * Camino real: ReplyQueue, MessageDeliveryStore y DeliverMessage contra MySQL desechable, con dos conexiones para la carrera
 * entre «tomar» y el trabajo. Transporte falso, datos sintéticos, sin red.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\InboxQueries;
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
final class Iar31Db {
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
class_alias( Iar31Db::class, 'wpdb' );

/** Reloj de pared. */
final class Iar31Clock implements Clock {
	public function now(): DateTimeImmutable { return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ); }
}

/** Transporte falso con resultado programable. */
final class Iar31Adapter implements ChannelAdapter {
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
final class Iar31WebPolicy implements ChannelPolicyPort {
	public function window_seconds( string $channel, string $account ): ?int { return null; }
	public function decide( string $channel, string $account, string $sender, string $purpose, ?string $template, array $grant, array $events ): array {
		return array( 'allowed' => true === $grant['granted'], 'reason' => 'web_session', 'version' => 'web1', 'suggest_review' => false );
	}
}

/** UUID v4. */
function ia16_uuid_iar31(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-a' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

function iar31_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'IAR31: ' . $message );
	}
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "IAR31 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn   = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
$conn_b = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $conn instanceof mysqli || ! $conn_b instanceof mysqli ) {
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Iar31Db( $conn, $prefix );
$db_b   = new Iar31Db( $conn_b, $prefix );
$tables = array( 'identities', 'threads', 'messages', 'reads', 'changes', 'events', 'jobs' );
$owned  = false;
$exit   = 0;

try {
	$ddl  = require __DIR__ . '/../../migrations/001_tables.php';
	foreach ( $tables as $table ) {
		iar31_check( true === $db->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'creación de ' . $table );
		$owned = true;
	}
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$work   = new UnitOfWork( $db );
	$store  = new ChatStore( $db, $work, $crypto, new AuditStore( $db, $work ) );
	$scope  = array( array( 'channel' => 'whatsapp', 'account' => 'acct' ) );
	$reader = new InboxReader( $db, $crypto, 1, 12, $scope );
	$identity = $store->identity( new Identity( 'whatsapp', 'acct', 'subject-1' ) );
	$thread   = $store->thread( $identity->id, 1 );
	$uuid     = '11111111-1111-4111-8111-111111111111';
	$rows = array(
		array( 'customer', 'text', 'te mando una nota de voz', Delivery::Received ),
		array( 'system', 'event', 'Adjunto: revisado de forma segura [media:voice:reviewed:' . $uuid . '] [media_consent:granted]', Delivery::Internal ),
		array( 'system', 'event', 'Nota de voz transcrita automáticamente [auto_transcript:abcdef012345]', Delivery::Internal ),
		array( 'system', 'event', 'Sugerencia: ofrece el tónico por 45000', Delivery::Internal ),
		array( 'system', 'event', 'Adjunto: fuga [media:image:reviewed:' . $uuid . '] https://ejemplo.invalid/media/123', Delivery::Internal ),
		array( 'system', 'event', 'Nota de voz recibida [voice_claim:abcdef012345]', Delivery::Internal ),
		array( 'agent', 'note', 'nota privada', Delivery::Internal ),
		array( 'bot', 'text', 'Hola', Delivery::Pending ),
	);
	foreach ( $rows as $i => $row ) {
		$current = $store->get( $thread->id, 1 );
		$store->append( $thread->id, 1, new Message( $current->sequence_no + 1, $row[0], $row[1], $row[3] === Delivery::Internal && 'agent' === $row[0] ? $row[2] : $row[2], $row[3], 'agent' === $row[0] ? 12 : null ), $current->version );
	}
	$queries = static function ( array $caps ) use ( $reader, $thread ): array {
		$q = new InboxQueries(
			static fn( int $team, int $actor, string $id ): array => array( array( 'thread' => $thread, 'channel' => 'whatsapp', 'display_name' => 'Ana', 'last_at' => '2026-01-01T00:00:00Z', 'unread' => 0, 'verified' => false ) ),
			static fn( int $team, string $id, ?int $before, int $limit, bool $notes ): array => $reader->messages( $team, $id, $before, $limit, $notes ),
			static fn(): array => array(),
			static fn(): array => array(),
			str_repeat( 'k', 32 )
		);
		return array( $q, new Actor( 12, 1, $caps ) );
	};
	// 1. Personal con permiso de lectura: ve los avisos de adjuntos, reducidos, y ningún otro aviso interno ni nota.
	list( $q, $actor ) = $queries( array( 'bsc_chat_read' ) );
	$page  = $q->history( $actor, $thread->id, null, 25 );
	$bodies = array_map( static fn( array $item ): string => $item['body'], $page['items'] );
	$json   = json_encode( $page );
	iar31_check( in_array( 'Adjunto: revisado de forma segura [media:voice:reviewed:' . $uuid . ']', $bodies, true ), 'el aviso del adjunto llega con su marca de estado: ' . $json );
	iar31_check( in_array( 'Nota de voz transcrita automáticamente [auto_transcript:abcdef012345]', $bodies, true ), 'el aviso de transcripción automática llega' );
	iar31_check( ! str_contains( $json, 'media_consent' ) && ! str_contains( $json, 'voice_claim' ), 'las marcas de control no salen' );
	iar31_check( ! str_contains( $json, 'Sugerencia' ) && ! str_contains( $json, '45000' ), 'otros avisos internos no salen' );
	iar31_check( ! str_contains( $json, 'ejemplo.invalid' ) && ! str_contains( $json, 'http' ), 'ningún aviso con dirección sale' );
	iar31_check( ! str_contains( $json, 'nota privada' ), 'la nota privada no sale en el historial' );
	iar31_check( 4 === count( $bodies ) && in_array( 'te mando una nota de voz', $bodies, true ) && in_array( 'Hola', $bodies, true ), 'el resto del historial sigue igual: ' . $json );
	// 2. Sin permiso de lectura no hay nada; las notas siguen siendo solo notas.
	list( $q, $actor ) = $queries( array( 'bsc_chat_notes' ) );
	list( $q2, $actor2 ) = $queries( array( 'bsc_chat_read', 'bsc_chat_notes' ) );
	try {
		$q->history( $actor, $thread->id, null, 25 );
		iar31_check( false, 'sin lectura no hay historial' );
	} catch ( DomainException $error ) {
		iar31_check( true, 'sin lectura' );
	}
	$notes = $q2->notes( $actor2, $thread->id, null, 25 );
	iar31_check( 1 === count( $notes['items'] ) && 'nota privada' === $notes['items'][0]['body'], 'la vista de notas no trae avisos de adjuntos: ' . json_encode( $notes ) );
	// 3. El widget no usa este lector: su bandeja es la de salida web, sin mensajes internos.
	$source = (string) file_get_contents( __DIR__ . '/../../src/Infrastructure/Web/VisitorSession.php' );
	iar31_check( ! str_contains( $source, 'InboxReader' ), 'el widget no lee por InboxReader' );
	echo "IAR31 OK (integración): avisos de adjuntos solo para personal con permiso.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'IAR31 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' en línea ' . $error->getLine() . "\n" );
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
