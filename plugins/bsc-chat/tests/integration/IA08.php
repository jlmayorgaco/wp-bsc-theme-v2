<?php
/**
 * Turnos sintéticos sin transporte ni base de datos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\ActionRegistry;
use BSC\Chat\Application\Assistant\ProcessTurn;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContextBuilder;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Ports\UnitOfWork;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
final class IA08Store implements ConversationStore {
	public Conversation $thread;
	/** @var list<Message> */
	public array $rows = array();
	public function __construct() {
		$this->thread = new Conversation( 'thread', 'identity', 1 );
	}
	public function identity( Identity $identity ): Identity { throw new LogicException(); }
	public function thread( string $identity_id, int $team_id ): Conversation { return $this->thread; }
	public function get( string $id, int $team_id ): ?Conversation {
		return 'thread' === $id && 1 === $team_id ? $this->thread : null;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->thread->assert_version( $expected );
		$this->thread = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->thread->assert_version( $expected );
		$this->rows[] = $message;
		return $this->thread = $this->thread->next_message();
	}
	/** @return list<Message> */
	public function messages( string $id, int $team_id, int $after ): array { return $this->rows; }
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void { throw new LogicException(); }
	public function read_position( string $id, int $team_id, int $agent_id ): int { return 0; }
}

final class IA08Work implements UnitOfWork {
	/** @template T
	 * @param callable():T $operation Operación.
	 * @return T
	 */
	public function run( callable $operation ): mixed { return $operation(); }
	/** @template T
	 * @param callable():T $operation Operación.
	 * @return T
	 */
	public function run_or_join( callable $operation ): mixed { return $operation(); }
}

function ia08_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

$store = new IA08Store();
$clock = new class implements Clock {
	public function now(): DateTimeImmutable { return new DateTimeImmutable( '2026-12-17T12:00:00Z' ); }
};
$context = new class implements ContextBuilder {
	public function build( string $text ): SafeContext { return new SafeContext( $text ); }
};
$notifications = 0;
$withdrawals = 0;
$calls = 0;
$enabled = true;
$take = false;
$provider = new class( $store, $take, $calls ) implements IntentClassifier {
	public function __construct( private IA08Store $store, private bool &$take, private int &$calls ) {}
	public function classify( SafeContext $context ): Intent {
		++$this->calls;
		if ( $this->take ) {
			$this->store->thread = $this->store->thread->take( 7 );
		}
		return Intent::Explore;
	}
};
$actions = new ActionRegistry( array( 'explore' => static fn( SafeContext $c, Conversation $t ): string => '¿Qué buscas en tu rutina?' ) );
$processor = new ProcessTurn(
	$store, new IA08Work(), $clock, $context, $actions,
	static fn( SafeContext $c ): ?Intent => null,
	static fn( string $id, string $request ): IntentClassifier => $provider,
	static function ( Conversation $t ) use ( &$enabled ): bool { return $enabled; },
	static function ( Conversation $t ): void { throw new LogicException(); },
	static function ( Conversation $t ) use ( &$notifications ): void { ++$notifications; },
	static function ( Conversation $t, string $reason ) use ( &$withdrawals ): void { ++$withdrawals; }
);
ia08_check( 'suggested' === $processor->handle( 'thread', 1, 1, 1, 'Busco una rutina' ), 'suggestion' );
ia08_check( ConversationState::Waiting === $store->thread->state && 1 === count( $store->rows ) && 1 === $notifications, 'persistent handoff' );
ia08_check( 'discarded' === $processor->handle( 'thread', 1, 1, 1, 'Busco una rutina' ) && 1 === $calls, 'duplicate' );
$store->thread = new Conversation( 'thread', 'identity', 1 );
$take = true;
ia08_check( 'discarded' === $processor->handle( 'thread', 1, 1, 1, 'Busco una rutina' ) && 1 === $notifications, 'human takeover' );
ia08_check( 'withdrawn' === $processor->handle( 'thread', 1, 1, 1, 'Quiero darme de baja' ) && 1 === $withdrawals && 2 === $calls, 'opt out while human' );
$store->thread = new Conversation( 'thread', 'identity', 1 );
$enabled = false;
ia08_check( 'discarded' === $processor->handle( 'thread', 1, 1, 1, 'Comprar' ) && 2 === $calls, 'paused' );
$enabled = true;
$take = false;
$missing = new ProcessTurn(
	$store, new IA08Work(), $clock, $context, new ActionRegistry(),
	static fn( SafeContext $c ): ?Intent => Intent::Buy,
	static fn( string $id, string $request ): ?IntentClassifier => null,
	static fn( Conversation $t ): bool => true,
	static function ( Conversation $t ): void { throw new LogicException(); },
	static function ( Conversation $t ) use ( &$notifications ): void { ++$notifications; },
	static function ( Conversation $t, string $reason ): void {}
);
ia08_check( 'handoff' === $missing->handle( 'thread', 1, 1, 1, 'Comprar' ) && 2 === $notifications, 'missing action' );
$store->thread = new Conversation( 'thread', 'identity', 1 );
$queued = 0;
$automatic = new ProcessTurn(
	$store, new IA08Work(), $clock, $context, $actions,
	static fn( SafeContext $c ): Intent => Intent::Explore,
	static fn(): ?IntentClassifier => null,
	static fn(): bool => true,
	static function ( Conversation $t ) use ( &$queued ): void { ++$queued; },
	static function (): void { throw new LogicException(); },
	static function (): void {},
	true
);
ia08_check( 'pending' === $automatic->handle( 'thread', 1, 1, 1, 'Rutina' ), 'automatic' );
ia08_check( 'discarded' === $automatic->handle( 'thread', 1, 1, 1, 'Rutina' ) && 1 === $queued, 'duplicate automatic' );
echo "IA08 OK\n";
