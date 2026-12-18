<?php
/**
 * Pruebas aisladas de ingreso y procesamiento de ráfagas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Inbox\IngestBatch;
use BSC\Chat\Infrastructure\Meta\EventCodec;
use BSC\Chat\Application\Inbox\ProcessEvent;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\EventStore;
use BSC\Chat\Ports\UnitOfWork;

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

function verify_meta05( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'meta05_assertion_failed' );
	}
}

final class Meta05Events implements EventStore {
	/** @var array<string,string> */
	public array $data = array();
	public bool $fail = false;

	public function record( string $channel, string $account, string $provider_id, string $kind, string $payload, string $job_kind ): string {
		if ( $this->fail ) {
			throw new RuntimeException( 'storage_failed' );
		}
		verify_meta05( 'meta_ingest_' . $channel === $job_kind );
		$key = hash( 'sha256', serialize( array( $channel, $account, $provider_id, $kind ) ) );
		if ( isset( $this->data[ $key ] ) && $this->data[ $key ] !== $payload ) {
			throw new RuntimeException( 'content_conflict' );
		}
		$this->data[ $key ] = $payload;
		return $key;
	}
}

final class Meta05Store implements ConversationStore, UnitOfWork {
	/** @var array<string,Conversation> */
	public array $threads = array();
	/** @var array<string,list<Message>> */
	public array $history = array();
	/** @var array<string,bool> */
	public array $seen = array();
	public int $identities = 0;

	public function run( callable $operation ): mixed {
		$before = array( $this->threads, $this->history, $this->identities, $this->seen );
		try {
			return $operation();
		} catch ( Throwable $error ) {
			[ $this->threads, $this->history, $this->identities, $this->seen ] = $before;
			throw $error;
		}
	}

	public function run_or_join( callable $operation ): mixed {
		return $operation();
	}

	public function identity( Identity $identity ): Identity {
		++$this->identities;
		$id = hash( 'sha256', serialize( array( $identity->channel, $identity->account, $identity->subject ) ) );
		return new Identity( $identity->channel, $identity->account, $identity->subject, null, null, $id );
	}

	public function thread( string $identity_id, int $team_id ): Conversation {
		return $this->threads[ $identity_id ] ??= new Conversation( $identity_id, $identity_id, $team_id );
	}

	public function get( string $id, int $team_id ): ?Conversation {
		$thread = $this->threads[ $id ] ?? null;
		return null !== $thread && $thread->team_id === $team_id ? $thread : null;
	}

	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->threads[ $thread->id ]->assert_version( $expected );
		$this->threads[ $thread->id ] = $thread;
	}

	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$current = $this->get( $id, $team_id ) ?? throw new RuntimeException( 'missing_thread' );
		$current->assert_version( $expected );
		verify_meta05( $message->sequence_no === $current->sequence_no + 1 );
		$this->history[ $id ][] = $message;
		return $this->threads[ $id ] = $current->next_message();
	}

	public function messages( string $id, int $team_id, int $after ): array {
		return null === $this->get( $id, $team_id ) ? array() : array_values( array_filter( $this->history[ $id ] ?? array(), static fn( Message $m ): bool => $m->sequence_no > $after ) );
	}

	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}
	public function read_position( string $id, int $team_id, int $agent_id ): int { return 0; }
}

function meta05_event( string $id, ?string $text, string $account = 'account-a', string $kind = 'message.text', string $time = '2026-01-01T12:00:00Z' ): ChannelEvent {
	return new ChannelEvent( new InboundEvent( 'whatsapp', $account, 'sender-a', $id, $id, new DateTimeImmutable( $time ) ), $kind, $text, 'message.text' === $kind );
}

$events = new Meta05Events();
function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
	return json_encode( $value, $flags );
}
$ingest = new IngestBatch( $events, EventCodec::encode( ... ) );
$a      = meta05_event( 'a', 'Hola' );
$b      = meta05_event( 'b', 'Precio' );
verify_meta05( EventCodec::encode( $a ) === EventCodec::encode( EventCodec::decode( EventCodec::encode( $a ) ) ) );
verify_meta05( $ingest->handle( array( $a, $b ) ) === $ingest->handle( array( $a, $b ) ) );
verify_meta05( count( $events->data ) === 2 );
$ingest->handle( array( meta05_event( 'a', 'Hola', 'account-b' ) ) );
verify_meta05( count( $events->data ) === 3 );
$events->fail = true;
try {
	$ingest->handle( array( $a ) );
	throw new RuntimeException( 'expected_failure' );
} catch ( RuntimeException $error ) {
	verify_meta05( 'storage_failed' === $error->getMessage() );
}
$events->fail = false;

$store   = new Meta05Store();
$turns   = array();
$withdrawals = 0;
$receipts = 0;
$reviews = 0;
$enabled = true;
$fail_turn = false;
$process = new ProcessEvent(
	$store,
	$store,
	static fn( string $channel, string $account ): int => 'account-a' === $account ? 1 : 2,
	static function ( array $batch ) use ( $store ): array {
		$new = array();
		foreach ( $batch as $item ) {
			$key = hash( 'sha256', serialize( array( $item->event->channel, $item->event->account, $item->event->event_id, $item->kind ) ) );
			if ( ! isset( $store->seen[ $key ] ) ) {
				$store->seen[ $key ] = true;
				$new[] = $item;
			}
		}
		return $new;
	},
	static fn( Conversation $thread, ChannelEvent $item ): bool => $item->event->occurred_at >= new DateTimeImmutable( '2026-01-01T00:00:00Z' ),
	static function ( Conversation $thread, Identity $identity ) use ( &$withdrawals ): void { ++$withdrawals; },
	static function ( ChannelEvent $item ) use ( &$receipts ): void { ++$receipts; },
	static function ( Conversation $thread, ChannelEvent $item ) use ( &$reviews ): void { ++$reviews; },
	static function ( Conversation $thread, array $items ) use ( &$turns, &$fail_turn ): void {
		if ( $fail_turn ) {
			throw new RuntimeException( 'turn_failed' );
		}
		$turns[] = array( $thread, $items );
	},
	static function ( string $channel, string $account ) use ( &$enabled ): bool { return $enabled; }
);

$process->handle( array( $a, $b ) );
$process->handle( array( $a, $b ) );
verify_meta05( count( $turns ) === 1 && count( $turns[0][1] ) === 2 );
$thread = $turns[0][0];
verify_meta05( $thread->sequence_no === 2 && $store->messages( $thread->id, 1, 0 )[1]->body === 'Precio' );
$process->handle( array( meta05_event( 'receipt', null, 'account-a', 'status.read' ), meta05_event( 'echo', null, 'account-a', 'message.echo' ) ) );
verify_meta05( 1 === $receipts && 1 === $store->identities && 0 === $reviews );
$owned = $thread->take( 42 );
$store->save( $owned, $thread->version );
$enabled = false;
$process->handle( array( meta05_event( 'opt', 'BAJA' ) ) );
verify_meta05( 1 === $withdrawals && count( $turns ) === 1 );
$current = $store->get( $thread->id, 1 );
verify_meta05( null !== $current && $current->owner_id === 42 && ConversationState::Human === $current->state );
$enabled = true;
$process->handle( array( meta05_event( 'old', 'Quiero asesor', 'account-a', 'message.text', '2025-12-01T00:00:00Z' ) ) );
verify_meta05( 0 === $reviews && count( $turns ) === 1 && $store->get( $thread->id, 1 )?->owner_id === 42 );
$process->handle( array( meta05_event( 'other', 'Hola', 'account-b' ) ) );
verify_meta05( 2 === count( $store->threads ) && 2 === count( $turns ) );
try {
	$process->handle( array( $a, meta05_event( 'other2', 'Hola', 'account-b' ) ) );
	throw new RuntimeException( 'expected_mixed_scope' );
} catch ( InvalidArgumentException $error ) {
	verify_meta05( 'mixed_event_scope' === $error->getMessage() );
}
$fail_turn = true;
$before = $store->threads;
$seen_before = $store->seen;
try {
	$process->handle( array( meta05_event( 'fail', 'Hola', 'account-c' ) ) );
	throw new RuntimeException( 'expected_turn_failure' );
} catch ( RuntimeException $error ) {
	verify_meta05( 'turn_failed' === $error->getMessage() && $before === $store->threads && $seen_before === $store->seen );
}
$fail_turn = false;
$process->handle( array( meta05_event( 'fail', 'Hola', 'account-c' ) ) );
verify_meta05( 3 === count( $turns ) );
echo "META05 OK\n";
