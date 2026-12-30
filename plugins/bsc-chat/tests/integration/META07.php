<?php
/**
 * Pruebas aisladas de entrega con reserva y transporte falsos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $name ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) ) {
			require_once dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
		}
	}
);

use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Application\Inbox\DeliverMessage;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Ports\ChannelAdapter;
use BSC\Chat\Ports\TemplateChannelAdapter;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\MessageDeliveryStore;

function check_meta07( bool $condition, string $case ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'META07: ' . $case );
	}
}

$clock = new class implements Clock {
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-01-02T00:00:00Z' );
	}
};

final class Meta07Store implements MessageDeliveryStore {
	public string $state = 'pending';
	public ?DeliveryResult $result = null;
	public function __construct( public MessageDeliveryContext $context ) {}
	public function start( string $job_id, callable $authorize ): ?MessageDeliveryContext {
		if ( 'job-a' !== $job_id || 'pending' !== $this->state ) {
			return null;
		}
		if ( ! $authorize( $this->context ) ) {
			$this->state = 'cancelled';
			return null;
		}
		$this->state = 'in_flight';
		return $this->context;
	}
	public function record( string $job_id, DeliveryResult $result, DateTimeImmutable $at ): void {
		check_meta07( 'in_flight' === $this->state, 'record reservation' );
		$this->result = $result;
		$this->state = Delivery::Pending === $result->delivery ? 'retry_wait' : $result->delivery->value;
	}
}

final class Meta07Adapter implements TemplateChannelAdapter {
	public int $calls = 0;
	public bool $throws = false;
	public Delivery $delivery = Delivery::Sent;
	public function send_template( string $account, string $sender, string $template ): DeliveryResult {
		++$this->calls;
		return new DeliveryResult( Delivery::Sent, 'template-a' );
	}
	public function normalize( array $data ): InboundEvent {
		throw new LogicException( 'unused' );
	}
	public function send( string $account, string $sender, string $body ): DeliveryResult {
		++$this->calls;
		if ( $this->throws ) {
			throw new RuntimeException( 'private error' );
		}
		return new DeliveryResult( $this->delivery, Delivery::Sent === $this->delivery ? 'remote-a' : null );
	}
}

$identity = new Identity( 'whatsapp', 'account-a', 'sender-a' );
$thread = ( new Conversation( 'thread-a', 'identity-a', 1 ) )->next_message();
$message = new Message( 1, 'bot', 'text', 'synthetic', Delivery::Pending );
$grant = array( 'channel' => 'whatsapp', 'account' => 'account-a', 'sender' => 'sender-a', 'purpose' => 'service', 'granted' => true );
$events = array( array(
	'event' => new InboundEvent( 'whatsapp', 'account-a', 'sender-a', 'event-a', 'message-a', $clock->now()->modify( '-1 hour' ) ),
	'kind' => 'message.text', 'echo' => false, 'private' => true,
) );
$policy = new ChannelPolicy( $clock, array(
	'whatsapp' => array( 'account-a' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array( 'service' => array( 'approved' ) ) ) ),
) );
$make = static function ( array $changes = array() ) use ( $thread, $identity, $message, $grant, $events ): MessageDeliveryContext {
	return new MessageDeliveryContext(
		$changes['thread'] ?? $thread, $changes['identity'] ?? $identity, $changes['message'] ?? $message,
		$changes['generation'] ?? 1, $changes['owner'] ?? null, $changes['paused'] ?? false,
		'service', $changes['grant'] ?? $grant, $changes['events'] ?? $events, $changes['courtesy'] ?? null, $changes['template'] ?? null
	);
};
$adapter = new Meta07Adapter();
$run = static function ( MessageDeliveryContext $context, Meta07Adapter $adapter, bool $allowed = true ) use ( $policy, $clock ): array {
	$store = new Meta07Store( $context );
	$service = new DeliverMessage( $store, $policy, $clock, static fn(): bool => $allowed, static fn() => $adapter );
	$begins = 0;
	$begin = static function () use ( &$begins ): void { ++$begins; };
	$outcome = $service->handle( 'job-a', $begin );
	$service->handle( 'job-a', $begin );
	return array( $outcome, $store, $begins );
};

list( $outcome, $store, $begins ) = $run( $make(), $adapter );
check_meta07( 'done' === $outcome && 1 === $adapter->calls && 1 === $begins && 'remote-a' === $store->result->remote_id, 'accepted once' );

$human = $thread->take( 12 );
$agent = new Message( 1, 'agent', 'text', 'synthetic', Delivery::Pending, 12 );
$cases = array(
	$make( array( 'paused' => true ) ),
	$make( array( 'generation' => 2 ) ),
	$make( array( 'thread' => $human->assign( 13 ), 'message' => $agent, 'generation' => 3, 'owner' => 12 ) ),
	$make( array( 'message' => new Message( 1, 'agent', 'note', 'synthetic', Delivery::Internal, 12 ) ) ),
	$make( array( 'grant' => array( 'granted' => false ) + $grant ) ),
	$make( array( 'identity' => new Identity( 'whatsapp', 'account-b', 'sender-a' ) ) ),
	$make( array( 'events' => array() ) ),
	$make( array( 'thread' => $thread->request_human( 'handoff', $clock->now() ), 'generation' => 2 ) ),
);
foreach ( $cases as $case ) {
	$fake = new Meta07Adapter();
	list( , $store, $begins ) = $run( $case, $fake );
	check_meta07( 0 === $fake->calls && 0 === $begins && 'cancelled' === $store->state, 'denied' );
}
$waiting = $thread->request_human( 'handoff', $clock->now() );
$fake = new Meta07Adapter();
list( $outcome ) = $run( $make( array( 'thread' => $waiting, 'generation' => $waiting->generation, 'courtesy' => 'event-a' ) ), $fake );
check_meta07( 'done' === $outcome && 1 === $fake->calls, 'courtesy' );
$fake = new Meta07Adapter();
list( , , $begins ) = $run( $make(), $fake, false );
check_meta07( 0 === $begins && 0 === $fake->calls, 'authorization revoked' );
$fake = new Meta07Adapter();
$template = new Message( 1, 'bot', 'template', 'approved', Delivery::Pending );
list( $outcome ) = $run( $make( array( 'message' => $template, 'template' => 'approved' ) ), $fake );
check_meta07( 'done' === $outcome && 1 === $fake->calls, 'approved template' );
$fake = new Meta07Adapter();
list( , , $begins ) = $run( $make( array( 'message' => $template, 'template' => 'unapproved' ) ), $fake );
check_meta07( 0 === $begins && 0 === $fake->calls, 'unapproved template' );
$fake = new Meta07Adapter();
$fake->throws = true;
list( $outcome, $store, $begins ) = $run( $make(), $fake );
check_meta07( 'uncertain' === $outcome && 'uncertain' === $store->state && 1 === $fake->calls, 'timeout never repeated' );
$fake = new Meta07Adapter();
$fake->delivery = Delivery::Pending;
list( $outcome, $store ) = $run( $make(), $fake );
check_meta07( 'retry' === $outcome && 1 === $fake->calls, 'explicit rejection' );
check_meta07( Delivery::Read === Delivery::apply_receipt( Delivery::Read, Delivery::Sent ), 'late receipt' );
check_meta07( Delivery::Read === Delivery::apply_receipt( Delivery::Read, Delivery::Read ), 'duplicate receipt' );
echo "META07 OK\n";
