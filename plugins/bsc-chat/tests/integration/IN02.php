<?php
/**
 * Pruebas de transferencia con puertos en memoria.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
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
	'Domain/Inbox/Message.php',
	'Application/Data/Actor.php',
	'Ports/ConversationStore.php',
	'Ports/UnitOfWork.php',
	'Ports/Clock.php',
	'Application/Inbox/Transfer.php',
) as $file ) {
	require_once $src . $file;
}

function check_transfer( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'assertion_failed' );
	}
}

function expect_transfer_error( callable $operation, string $message ): void {
	try {
		$operation();
	} catch ( Throwable $error ) {
		check_transfer( $message === $error->getMessage() );
		return;
	}
	throw new RuntimeException( 'missing_exception' );
}

$store = new class implements ConversationStore {
	public Conversation $thread;
	public bool $conflict = false;

	public function __construct() {
		$this->thread = new Conversation( 'thread', 'identity', 1, sequence_no: 4 );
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
		if ( $this->conflict ) {
			throw new DomainException( 'stale_thread' );
		}
		$this->thread->assert_version( $expected );
		$this->thread = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		throw new LogicException();
	}
	public function messages( string $id, int $team_id, int $after ): array {
		return array();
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
		$before = $this->store->get( 'thread', 1 );
		try {
			return $operation();
		} catch ( Throwable $error ) {
			$this->store->thread = $before;
			throw $error;
		}
	}
};

$clock = new class implements Clock {
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-01-01T00:00:00Z' );
	}
};

$notices = array();
$fail_notice = false;
$transfer = new Transfer(
	$store,
	$work,
	static fn( int $user, string $cap, int $account, int $team, string $channel, ?int $owner ): bool =>
		1 === $account && 1 === $team && 'whatsapp' === $channel && 'bsc_chat_reply' === $cap && $user === $owner,
	static fn( int $user, int $account, int $team, string $channel, string $state, ?int $owner ): bool =>
		$user > 0 && 1 === $account && 1 === $team && 'whatsapp' === $channel && null === $owner && in_array( $state, array( 'bot', 'waiting' ), true ),
	static fn( int $user, int $target, int $account, int $team, string $channel ): bool =>
		9 === $user && in_array( $target, array( 2, 3 ), true ) && 1 === $account && 1 === $team && 'whatsapp' === $channel,
	$clock,
	static function ( Conversation $thread ) use ( &$notices, &$fail_notice ): void {
		if ( $fail_notice ) {
			throw new RuntimeException( 'notice_failed' );
		}
		$notices[] = $thread->generation;
	}
);

$agent = new Actor( 2, 1, array( 'bsc_chat_reply' ) );
$other = new Actor( 3, 1, array( 'bsc_chat_reply' ) );
$supervisor = new Actor( 9, 1, array( 'bsc_chat_assign' ) );
$original = $store->thread;
$fail_notice = true;
expect_transfer_error( static fn() => $transfer->request( $agent, 'thread', 1, 1, 'whatsapp', 'help' ), 'notice_failed' );
check_transfer( $store->thread === $original );
$fail_notice = false;
$waiting = $transfer->request( $agent, 'thread', 1, 1, 'whatsapp', 'help' );
check_transfer( ConversationState::Waiting === $waiting->state );
check_transfer( $waiting === $transfer->request( $agent, 'thread', $waiting->version, 1, 'whatsapp', 'help' ) );
check_transfer( array( $waiting->generation ) === $notices );
$taken = $transfer->take( $agent, 'thread', $waiting->version, 1, 'whatsapp' );
check_transfer( 2 === $taken->owner_id && 4 === $taken->sequence_no );
check_transfer( ! $taken->accepts_bot_reply( $original->generation, $original->version ) );
expect_transfer_error( static fn() => $transfer->take( $other, 'thread', $waiting->version, 1, 'whatsapp' ), 'stale_thread' );
expect_transfer_error( static fn() => $transfer->resolve( $other, 'thread', $taken->version, 1, 'whatsapp' ), 'forbidden' );
expect_transfer_error( static fn() => $transfer->assign( $supervisor, 'thread', $taken->version, 1, 'whatsapp', 99 ), 'forbidden' );
$assigned = $transfer->assign( $supervisor, 'thread', $taken->version, 1, 'whatsapp', 3 );
check_transfer( 3 === $assigned->owner_id );
expect_transfer_error( static fn() => $transfer->resolve( $other, 'thread', $taken->version, 1, 'whatsapp' ), 'stale_thread' );
$store->conflict = true;
expect_transfer_error( static fn() => $transfer->resolve( $other, 'thread', $assigned->version, 1, 'whatsapp' ), 'stale_thread' );
$store->conflict = false;
$resumed = $transfer->resume( $other, 'thread', $assigned->version, 1, 'whatsapp' );
check_transfer( ! $resumed->accepts_bot_reply( $resumed->generation, $resumed->version ) );
$taken = $transfer->take( $agent, 'thread', $resumed->version, 1, 'whatsapp' );
$resolved = $transfer->resolve( $agent, 'thread', $taken->version, 1, 'whatsapp' );
check_transfer( ConversationState::Resolved === $resolved->state && 4 === $resolved->sequence_no );
echo "IN02 OK\n";
