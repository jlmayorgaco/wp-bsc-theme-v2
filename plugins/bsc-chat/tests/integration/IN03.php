<?php
/**
 * Pruebas de bandeja con dobles en memoria.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\Inbox\InboxQueries;
use BSC\Chat\Application\Inbox\MarkRead;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
foreach ( array( 'Application/Data/Actor', 'Application/Data/Change', 'Domain/Inbox/ConversationState', 'Domain/Inbox/Conversation', 'Domain/Inbox/Delivery', 'Domain/Inbox/Message', 'Application/Inbox/InboxQueries', 'Application/Inbox/MarkRead' ) as $file ) {
	require_once __DIR__ . '/../../src/' . $file . '.php';
}

/** @param bool $ok Condición. @param string $label Caso. */
function in03_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
}

/** @param callable $operation Operación. @param string $type Excepción esperada. */
function in03_reject( callable $operation, string $type ): void {
	try {
		$operation();
	} catch ( Throwable $error ) {
		in03_check( $error instanceof $type, 'exception_type' );
		return;
	}
	throw new RuntimeException( 'expected_rejection' );
}

$now     = new DateTimeImmutable( '2026-01-01T00:00:00Z' );
$public  = new Message( 1, 'customer', 'text', 'Hola', Delivery::Received );
$note    = new Message( 2, 'agent', 'note', 'secreto', Delivery::Internal, 7 );
$event   = new Message( 3, 'system', 'event', 'interno', Delivery::Internal );
$threads = array();
foreach ( array( 'a', 'b', 'c', 'foreign' ) as $id ) {
	$team      = 'foreign' === $id ? 2 : 1;
	$threads[] = array(
		'thread'        => new Conversation( $id, 'identity', $team, ConversationState::Waiting, null, 1, 1, 3, 'handoff', $now ),
		'channel'       => 'whatsapp',
		'display_name'  => $id,
		'preview'       => 'b' === $id ? $note : $public,
		'last_at'       => '2026-01-01T00:00:00Z',
		'verified'      => true,
		'unread'        => 1,
		'read_sequence' => 0,
	);
}
$messages = array(
	array( 'id' => 'm3', 'message' => $event, 'at' => '2026-01-01T00:00:00Z' ),
	array( 'id' => 'm2', 'message' => $note, 'at' => '2026-01-01T00:00:00Z' ),
	array( 'id' => 'm1', 'message' => $public, 'at' => '2026-01-01T00:00:00Z' ),
);
$changes = array( array( 'cursor' => 1, 'change' => new Change( 1, 'thread', 1, $now, 'a' ) ) );
$reads   = array();
$queries = new InboxQueries(
	static function ( int $team, int $actor ) use ( &$threads ): array {
		return $threads;
	},
	static function ( int $team, string $id, ?int $before, int $limit, bool $notes ) use ( &$messages ): array {
		return array_slice(
			array_values( array_filter( $messages, static fn( array $row ): bool => ( $notes ? $row['message']->is_note() : ! $row['message']->is_internal() ) && ( null === $before || $row['message']->sequence_no < $before ) ) ),
			0,
			$limit
		);
	},
	static fn( int $team, int $after, int $limit ): array => array_slice( array_values( array_filter( $changes, static fn( array $row ): bool => $row['cursor'] > $after ) ), 0, $limit ),
	static fn( int $team ): array => array( array( 'id' => 7, 'display_name' => 'Ana' ) ),
	str_repeat( 'k', 32 )
);
$actor = new Actor( 7, 1, array( 'bsc_chat_read', 'bsc_chat_notes', 'bsc_chat_assign' ) );
$other = new Actor( 8, 2, array( 'bsc_chat_read' ) );
$first = $queries->list( $actor, 1 );
in03_check( 'a' === $first['items'][0]['id'] && isset( $first['next_cursor'] ), 'first_page' );
$threads[] = array_merge( $threads[0], array( 'thread' => new Conversation( 'aa', 'identity', 1, ConversationState::Waiting, null, 1, 1, 0, 'handoff', $now->modify( '+1 second' ) ) ) );
$second = $queries->list( $actor, 1, $first['next_cursor'] );
in03_check( 'b' === $second['items'][0]['id'] && ! isset( $second['items'][0]['preview'] ), 'stable_page_private_preview' );
in03_reject( static fn() => $queries->list( $other, 1, $first['next_cursor'] ), InvalidArgumentException::class );
in03_reject( static fn() => $queries->list( $actor, 1, $first['next_cursor'] . 'x' ), InvalidArgumentException::class );
in03_check( array() === $queries->list( $actor, 25, null, null, null, 'secreto' )['items'], 'private_search' );
in03_check( 1 === count( $queries->history( $actor, 'a' )['items'] ), 'public_history' );
in03_check( 'secreto' === $queries->notes( $actor, 'a' )['items'][0]['body'], 'private_notes' );
in03_reject( static fn() => $queries->notes( $other, 'foreign' ), DomainException::class );
in03_reject( static fn() => $queries->get( $actor, 'foreign' ), DomainException::class );
in03_check( 1 === count( $queries->changes( $actor )['items'] ) && 7 === $queries->agents( $actor )['items'][0]['user_id'], 'changes_agents' );
$mark = new MarkRead(
	$queries,
	static fn( int $team, string $id ): ?Conversation => 'a' === $id ? $threads[0]['thread'] : null,
	static function ( int $team, string $id, int $actor, int $sequence ) use ( &$reads ): void {
		$reads[ $actor ] = max( $reads[ $actor ] ?? 0, $sequence );
	}
);
$mark->handle( $actor, 'a', 2 );
$mark->handle( $actor, 'a', 1 );
in03_check( 2 === $reads[7], 'read_monotonic' );
in03_reject( static fn() => $mark->handle( $actor, 'a', 4 ), InvalidArgumentException::class );
in03_reject( static fn() => $mark->handle( $other, 'a', 1 ), DomainException::class );
echo "IN03 OK\n";
