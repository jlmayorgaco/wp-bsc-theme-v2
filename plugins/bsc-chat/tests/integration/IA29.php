<?php
/** IA29: traspaso explícito y respuesta que ya estaba en vuelo. */
declare(strict_types=1);
if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
} );

use BSC\Chat\Application\Assistant\ActionRegistry;
use BSC\Chat\Application\Assistant\EscapeHatch;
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
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;

function check_ia29( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'IA29: ' . $message );
	}
}

$store = new class implements ConversationStore {
	public Conversation $thread;
	public array $messages = array();
	public function identity( Identity $identity ): Identity { throw new LogicException(); }
	public function thread( string $identity_id, int $team_id ): Conversation { return $this->thread; }
	public function get( string $id, int $team_id ): ?Conversation { return $id === $this->thread->id && $team_id === $this->thread->team_id ? $this->thread : null; }
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->thread->assert_version( $expected );
		$this->thread = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->thread->assert_version( $expected );
		$this->messages[] = $message;
		return $this->thread = $this->thread->next_message();
	}
	public function messages( string $id, int $team_id, int $after ): array { return $this->messages; }
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}
	public function read_position( string $id, int $team_id, int $agent_id ): int { return 0; }
};
$store->thread = new Conversation( 'thread', 'identity', 2 );
$work = new class implements UnitOfWork {
	public function run( callable $operation ): mixed { return $operation(); }
	public function run_or_join( callable $operation ): mixed { return $operation(); }
};
$clock = new class implements Clock {
	public function now(): DateTimeImmutable { return new DateTimeImmutable( '2026-01-15T15:00:00Z' ); }
};
$copy = new class implements ReplyComposer {
	public function render( string $template, array $variables = array() ): string {
		return 'bot-disclosure' === $template ? "## handoff\nUna asesora revisará tu consulta." : "## no_time\nTe atenderemos cuando sea posible.";
	}
};
$notifications = 0;
$queued = 0;
$notify = static function () use ( &$notifications ): void { ++$notifications; };
$enqueue = static function () use ( &$queued ): void { ++$queued; };
$hatch = new EscapeHatch( $store, $work, $clock, $copy, static fn() => null, static fn() => null, $enqueue, $notify );
check_ia29( $hatch->is_request( 'Quiero hablar con alguien' ), 'solicitud reconocida' );
check_ia29( ! $hatch->is_request( 'No quiero hablar con alguien' ), 'negación' );
$context = new class implements ContextBuilder {
	public function build( string $text ): SafeContext { return new SafeContext( $text ); }
};
$turn = null;
$classifications = 0;
$classifier = static function () use ( &$turn, $store, &$classifications ) {
	++$classifications;
	$current = $store->thread;
	check_ia29( 'handoff' === $turn->handle( 'thread', 2, $current->generation, $current->version, 'Quiero hablar con alguien' ), 'traspaso durante clasificación' );
	return new class implements BSC\Chat\Ports\IntentClassifier {
		public function classify( SafeContext $context ): Intent { return Intent::Greet; }
	};
};
$turn = new ProcessTurn( $store, $work, $clock, $context, new ActionRegistry(),
	static fn() => null, $classifier, static fn() => true, $enqueue, $notify, static fn() => null,
	false, static fn() => 'web', $hatch );
$result = $turn->handle( 'thread', 2, 1, 1, 'Hola' );
check_ia29( 'discarded' === $result && ConversationState::Waiting === $store->thread->state
	&& EscapeHatch::REASON === $store->thread->reason && 1 === $notifications, 'turno anterior descartado y motivo conservado' );
check_ia29( 1 === $classifications && 0 === $queued && 1 === count( $store->messages )
	&& 'system' === $store->messages[0]->author, 'solo sugerencia privada, sin envío automático: ' . json_encode( array( $classifications, $queued, count( $store->messages ), $store->messages[0]->author ?? null ) ) );
check_ia29( 'discarded' === $turn->handle( 'thread', 2, 1, 1, 'Quiero hablar con alguien' ) && 1 === $notifications, 'sin duplicación' );
$store->thread = $store->thread->take( 7 )->resume();
check_ia29( ConversationState::Bot === $store->thread->state && $store->thread->generation > 1, 'reanudación explícita' );

$store->thread = new Conversation( 'thread', 'identity', 2 );
$manual = new ProcessTurn( $store, $work, $clock, $context, new ActionRegistry(),
	static fn() => null, $classifier, static fn() => true, $enqueue, $notify, static fn() => null,
	false, static fn() => 'web', $hatch, settings: array( 'mode' => 'manual', 'channels' => array() ) );
check_ia29( 'handoff' === $manual->handle( 'thread', 2, 1, 1, 'Quiero hablar con alguien' )
	&& EscapeHatch::REASON === $store->thread->reason, 'motivo en modo manual' );
echo "IA29 OK\n";
