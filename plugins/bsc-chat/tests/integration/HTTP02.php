<?php
/**
 * Contrato REST de bandeja sobre datos sintéticos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\Inbox\AddNote;
use BSC\Chat\Application\Inbox\InboxQueries;
use BSC\Chat\Application\Inbox\MarkRead;
use BSC\Chat\Application\Inbox\SendReply;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Http\InboxController;
use BSC\Chat\Http\NotesController;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\Db\UnitOfWork as DbWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\TeamAccess;
use BSC\Chat\Ports\UnitOfWork;

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

// Los descriptores de `routes/` terminan con `exit` sin ABSPATH: sin esta línea la suite salía en verde sin probar nada.
defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' );
$src = dirname( __DIR__, 2 ) . '/src/';
spl_autoload_register( static function ( string $class ) use ( $src ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		require_once $src . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	}
} );

function http02_check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
}
function wp_generate_uuid4(): string {
	$b = bin2hex( random_bytes( 16 ) );
	return substr( $b, 0, 8 ) . '-' . substr( $b, 8, 4 ) . '-' . substr( $b, 12, 4 ) . '-' . substr( $b, 16, 4 ) . '-' . substr( $b, 20 );
}
function wp_json_encode( mixed $value, int $flags = 0 ): string {
	return json_encode( $value, $flags | JSON_THROW_ON_ERROR );
}
function get_current_user_id(): int { return 7; }
function wp_validate_auth_cookie( string $cookie, string $scheme ): int { return $GLOBALS['cookie'] ? 7 : 0; }
function wp_verify_nonce( string $nonce, string $action ): bool { return 'valid' === $nonce && 'wp_rest' === $action; }
function register_rest_route( string $namespace, string $path, array $args ): void {
	$GLOBALS['http02_routes'][ $args['methods'] . ' ' . $path ] = $args;
}
final class Http02Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
}
class_alias( Http02Error::class, 'WP_Error' );
final class Http02Response {
	public function __construct( public array $data, public int $status, public array $headers ) {}
}
class_alias( Http02Response::class, 'WP_REST_Response' );
final class Http02Request {
	public function __construct( public string $method, public array $params, public array $body, public array $query = array(), public string $nonce = '', public string $key = '', public string $path = '' ) {}
	public function get_method(): string { return $this->method; }
	public function get_url_params(): array { return $this->params; }
	public function get_query_params(): array { return $this->query; }
	public function get_body(): string { return 'GET' === $this->method ? '' : json_encode( $this->body, JSON_THROW_ON_ERROR ); }
	public function get_route(): string { return $this->path; }
	public function get_header( string $name ): string {
		return match ( strtolower( $name ) ) {
			'x-wp-nonce' => $this->nonce,
			'idempotency-key' => $this->key,
			'content-type' => 'application/json',
			default => '',
		};
	}
}
class_alias( Http02Request::class, 'WP_REST_Request' );
/** Recibos en memoria para probar la frontera, sin certificar SQL. */
final class Http02Database {
	public string $prefix = 'test_';
	private array $receipts = array();
	public function suppress_errors( bool $value ): bool { return false; }
	public function prepare( string $sql, mixed ...$args ): string {
		return base64_encode( serialize( array( $sql, $args ) ) );
	}
	public function get_var( string $sql ): string { return '123'; }
	public function query( string $sql ): int {
		if ( in_array( $sql, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true ) ) {
			return 1;
		}
		list( $statement, $args ) = unserialize( base64_decode( $sql ), array( 'allowed_classes' => false ) );
		if ( str_starts_with( $statement, 'INSERT' ) ) {
			list( $id, $key, $actor, $digest ) = $args;
			$this->receipts[ $key ] ??= array( 'id' => $id, 'digest' => $digest, 'state' => 'pending', 'payload_cipher' => null );
		} elseif ( str_starts_with( $statement, 'UPDATE' ) ) {
			list( $cipher, $id ) = $args;
			foreach ( $this->receipts as &$row ) {
				if ( $row['id'] === $id ) {
					$row['payload_cipher'] = $cipher;
					$row['state'] = 'complete';
					return 1;
				}
			}
			return 0;
		}
		return 1;
	}
	public function get_row( string $sql, string $format ): ?array {
		list( , $args ) = unserialize( base64_decode( $sql ), array( 'allowed_classes' => false ) );
		return $this->receipts[ $args[0] ] ?? null;
	}
}
class_alias( Http02Database::class, 'wpdb' );
define( 'ARRAY_A', 'ARRAY_A' );
$id = '11111111-1111-1111-1111-111111111111';
$foreign = '22222222-2222-2222-2222-222222222222';
$store = new class( $id, $foreign ) implements ConversationStore {
	public Conversation $thread;
	public array $rows = array();
	public function __construct( public string $id, public string $foreign ) {
		$this->thread = new Conversation( $id, 'identity', 1, ConversationState::Human, 7 );
	}
	public function identity( Identity $identity ): Identity { throw new LogicException(); }
	public function thread( string $identity_id, int $team_id ): Conversation { throw new LogicException(); }
	public function get( string $id, int $team_id ): ?Conversation {
		return $id === $this->id && 1 === $team_id ? $this->thread : null;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->thread->assert_version( $expected );
		$this->thread = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->thread->assert_version( $expected );
		$this->rows[] = array( 'id' => wp_generate_uuid4(), 'message' => $message, 'at' => '2026-01-01T00:00:00Z', 'secret' => 'hidden' );
		return $this->thread = $this->thread->next_message();
	}
	public function messages( string $id, int $team_id, int $after ): array { return array(); }
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}
	public function read_position( string $id, int $team_id, int $agent_id ): int { return 0; }
};
$access = new class implements TeamAccess {
	public array $caps = array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_assign' );
	public function session_active( int $user_id ): bool { return 7 === $user_id; }
	public function member( int $user_id, int $account, int $team, string $channel ): bool { return 3 === $account && 1 === $team && 'whatsapp' === $channel; }
	public function capable( int $user_id, string $capability ): bool { return in_array( $capability, $this->caps, true ); }
};
$policy = new TeamPolicy( $access );
$db = new Http02Database();
$work = new DbWork( $db );
$guard = new RequestGuard( $policy, $db, $work, new Encryption( 'v1', array( 'v1' => str_repeat( 'a', 32 ) ), str_repeat( 'b', 32 ) ) );
$routes = new Routes( $guard );
$queries = new InboxQueries(
	static fn() => array( array( 'thread' => $store->thread, 'channel' => 'whatsapp', 'display_name' => 'Contacto', 'last_at' => '2026-01-01T00:00:00Z', 'verified' => false, 'unread' => 0, 'customer_id' => 555 ) ),
	static function ( int $team, string $id, ?int $before, int $limit, bool $notes ) use ( $store ): array {
		return array_slice( array_values( array_filter( array_reverse( $store->rows ), static fn( array $r ): bool => ( $notes ? $r['message']->is_note() : ! $r['message']->is_internal() ) && ( null === $before || $r['message']->sequence_no < $before ) ) ), 0, $limit );
	},
	static fn() => array(),
	static fn() => array( array( 'id' => 7, 'display_name' => 'Ana', 'secret' => 'hidden' ) ),
	str_repeat( 'k', 32 )
);
$work_port = new class implements UnitOfWork {
	public function run( callable $operation ): mixed { return $operation(); }
	public function run_or_join( callable $operation ): mixed { return $operation(); }
};
$actor = static fn( int $user ): Actor => new Actor( $user, 1, $access->caps );
$scope = static function ( int $user, array $params ) use ( $store, $id ): array {
	if ( isset( $params['thread_id'] ) && $params['thread_id'] !== $id ) {
		throw new BSC\Chat\Http\Errors( 'not_found' );
	}
	return array( 'account' => 3, 'team' => 1, 'channel' => 'whatsapp', 'assignee' => isset( $params['thread_id'] ) ? $store->thread->owner_id : null, 'state' => $store->thread->state->value );
};
$allows = $policy->allows( ... );
$clock = new class implements Clock {
	public function now(): DateTimeImmutable { return new DateTimeImmutable( '2026-01-01T00:00:00Z' ); }
};
$transfer = new Transfer( $store, $work_port, $allows, $policy->can_take( ... ), $policy->can_assign( ... ), $clock, static function (): void {} );
$read = new MarkRead( $queries, static fn( int $team, string $id ) => $store->get( $id, $team ), static function (): void {} );
$reply = new SendReply( $store, $work_port, $allows, static function (): void {} );
$note = new AddNote( $store, $work_port, $allows );
( new InboxController( $routes, $queries, $read, $transfer, $reply, $actor, $scope ) )->bind();
( new NotesController( $routes, $note, $queries, $actor, $scope ) )->bind();
$routes->register();
$GLOBALS['cookie'] = true;

function http02_call( string $route, array $body = array(), array $query = array(), ?string $thread = null, string $nonce = 'valid', ?string $key = null ): WP_REST_Response|WP_Error {
	$method = str_starts_with( $route, 'GET ' ) ? 'GET' : 'POST';
	$params = null === $thread ? array() : array( 'thread_id' => $thread );
	$path = '/bsc-chat/v1/' . str_replace( '(?P<thread_id>[0-9a-fA-F-]{36})', $thread ?? '', substr( $route, 4 ) );
	$request = new Http02Request( $method, $params, $body, $query, $nonce, $key ?? wp_generate_uuid4(), $path );
	$binding = $GLOBALS['http02_routes'][ $route ] ?? null;
	http02_check( null !== $binding, 'missing_route' );
	$permission = $binding['permission_callback']( $request );
	return true === $permission ? $binding['callback']( $request ) : $permission;
}
function http02_ok( WP_REST_Response|WP_Error $response, int $status = 200 ): array {
	http02_check( $response instanceof WP_REST_Response && $response->status === $status && 'no-store' === $response->headers['Cache-Control'], 'response_status' );
	return $response->data;
}
function http02_error( WP_REST_Response|WP_Error $response, string $code ): void {
	http02_check( $response instanceof WP_Error && 'bsc_chat_' . $code === $response->code, 'error_' . $code );
}
http02_check( 14 === count( $GLOBALS['http02_routes'] ), 'route_count' );
$t = '/threads/(?P<thread_id>[0-9a-fA-F-]{36})';
http02_ok( http02_call( 'GET /threads', array(), array( 'limit' => '1' ) ) );
http02_ok( http02_call( 'GET /changes' ) );
http02_check( ! isset( http02_ok( http02_call( 'GET /agents' ) )['items'][0]['secret'] ), 'projection' );
http02_ok( http02_call( 'GET ' . $t, array(), array(), $id ) );
$key = wp_generate_uuid4();
$body = array( 'version' => 1, 'text' => 'Hola' );
$sent = http02_ok( http02_call( 'POST ' . $t . '/messages', $body, array(), $id, 'valid', $key ), 202 );
http02_check( $sent === http02_ok( http02_call( 'POST ' . $t . '/messages', $body, array(), $id, 'valid', $key ), 202 ), 'replay' );
http02_error( http02_call( 'POST ' . $t . '/messages', array( 'version' => 1, 'text' => 'Otro' ), array(), $id, 'valid', $key ), 'conflict' );
http02_ok( http02_call( 'POST ' . $t . '/notes', array( 'version' => 2, 'text' => 'Privado' ), array(), $id ), 201 );
http02_check( 'Hola' === http02_ok( http02_call( 'GET ' . $t . '/messages', array(), array( 'limit' => 1 ), $id ) )['items'][0]['body'], 'public_history' );
http02_check( 'Privado' === http02_ok( http02_call( 'GET ' . $t . '/notes', array(), array(), $id ) )['items'][0]['body'], 'notes' );
http02_ok( http02_call( 'POST ' . $t . '/read', array( 'sequence' => 1 ), array(), $id ) );
http02_error( http02_call( 'GET ' . $t, array(), array(), $foreign ), 'not_found' );
http02_error( http02_call( 'GET ' . $t, array(), array(), $id, '' ), 'unauthenticated' );
$GLOBALS['cookie'] = false;
http02_error( http02_call( 'GET /threads' ), 'unauthenticated' );
$GLOBALS['cookie'] = true;
$access->caps = array( 'bsc_chat_read' );
http02_error( http02_call( 'GET ' . $t . '/notes', array(), array(), $id ), 'forbidden' );
http02_error( http02_call( 'POST ' . $t . '/messages', $body, array(), $id, 'valid', $key ), 'forbidden' );
$access->caps = array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_assign' );
http02_error( http02_call( 'POST ' . $t . '/resolve', array( 'version' => 1 ), array(), $id ), 'conflict' );
http02_error( http02_call( 'POST ' . $t . '/notes', array( 'version' => 3, 'text' => 'x', 'extra' => 1 ), array(), $id ), 'invalid_request' );
http02_ok( http02_call( 'POST ' . $t . '/handoff', array( 'version' => 3, 'reason' => 'review' ), array(), $id ) );
http02_ok( http02_call( 'POST ' . $t . '/take', array( 'version' => 4 ), array(), $id ) );
http02_ok( http02_call( 'POST ' . $t . '/assign', array( 'version' => 5, 'assignee_id' => 7 ), array(), $id ) );
http02_ok( http02_call( 'POST ' . $t . '/resume', array( 'version' => 5 ), array(), $id ) );
http02_ok( http02_call( 'POST ' . $t . '/take', array( 'version' => 6 ), array(), $id ) );
http02_ok( http02_call( 'POST ' . $t . '/resolve', array( 'version' => 7 ), array(), $id ) );
$saved = $store->thread;
$store->thread = new Conversation( $id, 'identity', 1, ConversationState::Human, 8 );
$limited = new Actor( 7, 1, array( 'bsc_chat_read', 'bsc_chat_notes' ) );
http02_check( array() === $queries->list( $limited )['items'], 'unassigned_list' );
try {
	$queries->get( $limited, $id );
	throw new RuntimeException( 'unassigned_detail' );
} catch ( DomainException $error ) {
	http02_check( 'thread_not_found' === $error->getMessage(), 'unassigned_detail' );
}
$store->thread = $saved;
$queries_page = new InboxQueries(
	static fn() => array(
		array( 'thread' => new Conversation( $id, 'a', 1 ), 'channel' => 'whatsapp', 'display_name' => 'A', 'last_at' => '2026-01-01T00:00:00Z', 'unread' => 0, 'verified' => false ),
		array( 'thread' => new Conversation( $foreign, 'b', 1 ), 'channel' => 'whatsapp', 'display_name' => 'B', 'last_at' => '2026-01-01T00:00:00Z', 'unread' => 0, 'verified' => false ),
	),
	static fn() => array(),
	static fn() => array(),
	static fn() => array(),
	str_repeat( 'k', 32 )
);
$page = $queries_page->list( $limited, 1 );
http02_check( isset( $page['next_cursor'] ) && 1 === count( $queries_page->list( $limited, 1, $page['next_cursor'] )['items'] ), 'pagination' );
echo "HTTP02 OK\n";
