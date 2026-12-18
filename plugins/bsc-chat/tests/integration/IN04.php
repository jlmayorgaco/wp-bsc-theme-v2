<?php
/**
 * Respuestas y notas con almacenamiento sintético.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\AddNote;
use BSC\Chat\Application\Inbox\SendReply;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$src = dirname( __DIR__, 2 ) . '/src/';
foreach ( array(
	'Domain/Inbox/ConversationState.php',
	'Domain/Inbox/Conversation.php',
	'Domain/Inbox/Identity.php',
	'Domain/Inbox/Delivery.php',
	'Domain/Inbox/Message.php',
	'Application/Data/Actor.php',
	'Ports/ConversationStore.php',
	'Ports/UnitOfWork.php',
	'Application/Inbox/SendReply.php',
	'Application/Inbox/AddNote.php',
) as $file ) {
	require_once $src . $file;
}

function check_in04( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'assertion_failed' );
	}
}

function reject_in04( callable $operation, string $reason ): void {
	try {
		$operation();
	} catch ( Throwable $error ) {
		check_in04( $reason === $error->getMessage() );
		return;
	}
	throw new RuntimeException( 'missing_exception' );
}

$store = new class implements ConversationStore {
	public Conversation $thread;
	/** @var list<Message> */
	public array $history = array();
	public function __construct() {
		$this->thread = new Conversation( 'thread', 'identity', 1, ConversationState::Human, 7 );
	}
	public function identity( Identity $identity ): Identity {
		throw new LogicException();
	}
	public function thread( string $identity_id, int $team_id ): Conversation {
		throw new LogicException();
	}
	public function get( string $id, int $team_id ): ?Conversation {
		return 'thread' === $id && 1 === $team_id ? $this->thread : null;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->thread->assert_version( $expected );
		$this->thread = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->thread->assert_version( $expected );
		check_in04( $message->sequence_no === $this->thread->sequence_no + 1 );
		$this->thread    = $this->thread->next_message();
		$this->history[] = $message;
		return $this->thread;
	}
	public function messages( string $id, int $team_id, int $after ): array {
		return $this->history;
	}
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}
	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}
};

$work = new class( $store ) implements UnitOfWork {
	public function __construct( private ConversationStore $store ) {}
	public function run_or_join( callable $operation ): mixed {
		return $this->run( $operation );
	}
	public function run( callable $operation ): mixed {
		$thread  = $this->store->thread;
		$history = $this->store->history;
		try {
			return $operation();
		} catch ( Throwable $error ) {
			$this->store->thread  = $thread;
			$this->store->history = $history;
			throw $error;
		}
	}
};

$jobs = array();
$allows = static fn( int $user, string $cap, int $account, int $team, string $channel, ?int $owner ): bool =>
	$user === $owner && 3 === $account && 1 === $team && 'whatsapp' === $channel
	&& in_array( $cap, array( 'bsc_chat_reply', 'bsc_chat_notes' ), true );
$enqueue = static function ( Conversation $thread ) use ( &$jobs ): void {
	$jobs[] = $thread->sequence_no;
};
$reply = new SendReply( $store, $work, $allows, $enqueue );
$note  = new AddNote( $store, $work, $allows );
$actor = new Actor( 7, 1, array() );
$a     = $reply->handle( $actor, 'thread', 1, 3, 'whatsapp', 'Hola' );
$b     = $note->handle( $actor, 'thread', 2, 3, 'whatsapp', 'Hola' );
check_in04( 'text' === $a->kind && Delivery::Pending === $a->delivery );
check_in04( $b->is_note() && $b->is_internal() && array( 1 ) === $jobs );
reject_in04( static fn() => $note->handle( $actor, 'thread', 1, 3, 'whatsapp', 'Hola' ), 'stale_thread' );
reject_in04( static fn() => $reply->handle( $actor, 'thread', 3, 4, 'whatsapp', 'Hola' ), 'forbidden' );
foreach ( array( '', '<b>Hola</b>', str_repeat( 'a', 2001 ), "\xff", "a\0b" ) as $bad ) {
	reject_in04( static fn() => $note->handle( $actor, 'thread', 3, 3, 'whatsapp', $bad ), 'invalid_text' );
}
$failing = new SendReply( $store, $work, $allows, static function (): void {
	throw new RuntimeException( 'queue_failed' );
} );
reject_in04( static fn() => $failing->handle( $actor, 'thread', 3, 3, 'whatsapp', 'Hola' ), 'queue_failed' );
check_in04( 3 === $store->thread->version && 2 === count( $store->history ) );
$store->thread = $store->thread->assign( 8 );
reject_in04( static fn() => $reply->handle( $actor, 'thread', 3, 3, 'whatsapp', 'Hola' ), 'forbidden' );
check_in04( 4 === $store->thread->version && array( 1 ) === $jobs );
echo "IN04 OK\n";
