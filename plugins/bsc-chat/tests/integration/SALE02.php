<?php
/**
 * Pruebas locales de enlaces de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\LinkRules;
use BSC\Chat\Application\Sales\ApprovedCheckout;
use BSC\Chat\Application\Sales\ConfirmSelection;
use BSC\Chat\Application\Sales\PrepareLink;
use BSC\Chat\Application\Sales\ResolveLink;
use BSC\Chat\Application\Sales\ShareLink;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\LinkContext;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\PreparedLink;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\SecureLink;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Checkout;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);

/** Assert a condition without printing private values. */
function sale02_check( bool $ok, string $reason ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $reason );
	}
}

/** Assert a business rejection. */
function sale02_reject( callable $operation ): void {
	try {
		$operation();
	} catch ( OperationRejected $error ) {
		return;
	}
	throw new RuntimeException( 'expected_rejection' );
}

/** Memory doubles for the transactional ports. No external transport. */
final class Sale02Memory implements Checkout, ConversationStore, UnitOfWork, Clock, Catalog {
	public Conversation $thread_state;
	public Identity $recipient;
	public Cart $cart;
	public DateTimeImmutable $time;
	public bool $stock = true;
	public bool $permission = true;
	public int $queued = 0;
	public array $history = array();
	/** @var array<string,PreparedLink> */
	private array $links = array();
	/** @var array<string,string> */
	private array $tokens = array();

	/** Set up a synthetic quote. */
	public function __construct() {
		$this->time = new DateTimeImmutable( '2026-12-18T12:00:00Z' );
		$this->thread_state = new Conversation( 'thread', 'identity', 1, ConversationState::Human, 7, 8, 3, 2 );
		$this->recipient = new Identity( 'whatsapp', 'account', 'subject', null, null, 'identity' );
		$offer = $this->find( 1 );
		if ( null === $offer ) {
			throw new RuntimeException( 'fixture' );
		}
		$this->cart = new Cart( 'cart', 'thread', 2, array( new CartLine( $offer, 2 ) ) );
	}

	public function now(): DateTimeImmutable {
		return $this->time;
	}

	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		return 1 === $product_id ? new ProductOffer( 1, null, null, 'web', $this->stock, new Money( 100, 'COP' ), 'Producto', 'https://example.test/producto' ) : null;
	}

	public function run( callable $operation ): mixed {
		return $operation();
	}

	public function run_or_join( callable $operation ): mixed {
		return $operation();
	}

	public function context( string $thread_id ): ?LinkContext {
		return 'thread' === $thread_id ? new LinkContext( $this->thread_state, $this->recipient, $this->cart, $this->time->modify( '+30 minutes' ) ) : null;
	}

	public function prepare( LinkContext $context, SecureLink $link ): void {
		$this->links[ $link->id ] = new PreparedLink( $link->id, $context->binding(), $link->expires_at, 'active' );
		$this->tokens[ $link->id ] = $link->token();
	}

	public function link( string $id ): ?PreparedLink {
		return $this->links[ $id ] ?? null;
	}

	public function enqueue( LinkContext $context, PreparedLink $link, Conversation $next ): void {
		$this->links[ $link->id ] = new PreparedLink( $link->id, $context->binding( $next->version ), $link->expires_at, 'shared' );
		++$this->queued;
	}

	public function receipt( Conversation $thread ): array {
		return array( 'sequence' => $thread->sequence_no );
	}

	public function reveal( string $id, LinkContext $context ): string {
		return $this->tokens[ $id ];
	}

	public function get( string $id, int $team_id ): ?Conversation {
		return 'thread' === $id && 1 === $team_id ? $this->thread_state : null;
	}

	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->thread_state->assert_version( $expected );
		$this->history[] = $message;
		return $this->thread_state = $this->thread_state->next_message();
	}

	public function identity( Identity $identity ): Identity {
		return $this->recipient;
	}

	public function thread( string $identity_id, int $team_id ): Conversation {
		return $this->thread_state;
	}

	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->thread_state = $thread;
	}

	public function messages( string $id, int $team_id, int $after ): array {
		return array_filter( $this->history, static fn( Message $m ): bool => $m->sequence_no > $after );
	}

	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}

	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}
}

$memory = new Sale02Memory();
$rules = new LinkRules(
	$memory,
	$memory,
	static fn( ProductOffer $offer, int $quantity ): bool => $memory->stock && $quantity <= 2,
	static fn( int $actor, LinkContext $context ): bool => $memory->permission && 7 === $actor
);
$id = '00000000-0000-4000-8000-000000000001';
$prepare = new PrepareLink( $memory, $memory, $rules, $memory, static fn(): string => $id );
$share = new ShareLink( $memory, $memory, $memory, $rules, $memory );
$resolve = new ResolveLink( $memory, $memory, $rules, $memory, 'https://example.test/checkout-link/' );
$actor = new Actor( 7, 1, array( 'bsc_chat_sell' ) );
$preview = $prepare->handle( $actor, 'thread', 8, 2 );
sale02_check( $memory->queued === 0 && ! str_contains( serialize( $preview ), $memory->reveal( $id, $memory->context( 'thread' ) ) ), 'preview_private' );
sale02_reject( static fn() => $share->handle( $actor, 'thread', 7, 2, $id ) );
$before_share = $memory->thread_state;
$memory->thread_state = $before_share->next_message();
sale02_reject( static fn() => $share->handle( $actor, 'thread', 9, 2, $id ) );
$memory->thread_state = $before_share;
$memory->stock = false;
sale02_reject( static fn() => $share->handle( $actor, 'thread', 8, 2, $id ) );
$memory->stock = true;
$memory->permission = false;
sale02_reject( static fn() => $share->handle( $actor, 'thread', 8, 2, $id ) );
$memory->permission = true;
sale02_reject( static fn() => $share->handle( new Actor( 9, 1, array() ), 'thread', 8, 2, $id ) );
$receipt = $share->handle( $actor, 'thread', 8, 2, $id );
sale02_check( 1 === $memory->queued && 3 === $receipt['sequence'], 'one_queued' );
sale02_reject( static fn() => $share->handle( $actor, 'thread', 9, 2, $id ) );
sale02_check( 1 === $memory->queued, 'no_duplicate' );
$message = new Message( 3, 'agent', 'link', $id, Delivery::Pending, 7 );
$delivery = new MessageDeliveryContext( $memory->thread_state, $memory->recipient, $message, 3, 7, false, 'service', array( 'channel' => 'whatsapp', 'account' => 'account', 'sender' => 'subject', 'purpose' => 'service', 'granted' => true ), array() );
$secret = $resolve->handle( $delivery );
sale02_check( str_contains( $secret, $memory->reveal( $id, $memory->context( 'thread' ) ) ), 'authorized_delivery' );
$memory->recipient = new Identity( 'instagram', 'other-account', 'subject', null, null, 'identity' );
sale02_reject( static fn() => $resolve->handle( $delivery ) );
$memory->recipient = $delivery->identity;
$original_cart = $memory->cart;
$memory->cart = new Cart( 'cart', 'thread', 3, array( new CartLine( $original_cart->lines[0]->offer, 1 ) ) );
sale02_reject( static fn() => $resolve->handle( $delivery ) );
$memory->cart = $original_cart;
$original_thread = $memory->thread_state;
$memory->thread_state = $original_thread->assign( 9 );
sale02_reject( static fn() => $resolve->handle( $delivery ) );
sale02_check( null === $resolve->for_delivery( $delivery ), 'blocked_delivery' );
$memory->thread_state = $original_thread;
$memory->thread_state = $original_thread->resolve( $memory->time );
sale02_reject( static fn() => $resolve->handle( $delivery ) );
$memory->thread_state = $original_thread;
$memory->stock = false;
sale02_reject( static fn() => $resolve->handle( $delivery ) );
$memory->stock = true;
$memory->time = $memory->time->modify( '+16 minutes' );
sale02_reject( static fn() => $resolve->handle( $delivery ) );
sale02_check( 1 === $memory->queued, 'still_one' );

foreach ( array( 'web', 'whatsapp', 'instagram' ) as $channel ) {
	$bot = new Sale02Memory();
	$bot->thread_state = new Conversation( 'thread', 'identity', 1 );
	$bot->recipient = new Identity( $channel, 'account', 'subject', null, null, 'identity' );
	$policy = new LinkRules( $bot, $bot, static fn(): bool => $bot->stock, static fn(): bool => false, static fn( string $ch ): bool => $bot->permission && $channel === $ch );
	$auto = new ApprovedCheckout( $bot, $bot, $policy, $bot, static fn(): string => $id );
	$bot->append( 'thread', 1, new Message( 1, 'customer', 'text', 'Sí', Delivery::Received ), 1 );
	sale02_reject( static fn() => $auto->enqueue( $bot->thread_state, $bot->cart ) );
	$confirmed = $bot->append( 'thread', 1, new Message( 2, 'system', 'event', ConfirmSelection::marker( 'approved', 'cart', 2 ), Delivery::Internal ), 2 );
	$auto->enqueue( $confirmed, $bot->cart );
	sale02_reject( static fn() => $auto->enqueue( $confirmed, $bot->cart ) );
	$message = end( $bot->history );
	sale02_check( 1 === $bot->queued && $id === $message->body && 'bot' === $message->author && null === $message->actor_id, 'bot_reference_only' );
	$delivery = new MessageDeliveryContext( $bot->thread_state, $bot->recipient, $message, 1, null, false, 'service', array(), array() );
	$resolve = new ResolveLink( $bot, $bot, $policy, $bot, 'https://example.test/bsc-compra/' );
	$secret = $resolve->handle( $delivery );
	sale02_check( str_contains( $secret, $bot->reveal( $id, $bot->context( 'thread' ) ) ) && ( 'web' === $channel ? str_starts_with( $secret, 'Enlace de compra BSC: ' ) : str_contains( $secret, 'Wompi' ) ), 'private_checkout' );
	$bot->permission = false;
	sale02_check( null === $resolve->for_delivery( $delivery ), 'automatic_mode_revoked' );
	$bot->permission = true;
	$bot->stock = false;
	sale02_check( null === $resolve->for_delivery( $delivery ), 'no_stock_no_link' );
}
echo "SALE02 OK\n";
