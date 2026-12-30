<?php
/**
 * Cierre conversacional con aprobación explícita (SALE08).
 *
 * Recorre `ConfirmSelection` y `AssistCheckout` con las acciones reales de cotizar (`QuoteCart`), preparar y compartir
 * (`PrepareLink`, `ShareLink`, `LinkRules`), el `GroundingGuard` y la salida a una asesora (`EscapeHatch`) sobre dobles
 * transaccionales en memoria que deshacen lo escrito si la operación falla. Datos sintéticos, sin red ni pagos. Cada
 * escenario crea su propio mundo: la lista corre directa, invertida y repetida, y las firmas deben coincidir.
 *
 * Después repite los casos centrales sobre la base MySQL desechable (`BSC_CHAT_TEST_DB_*`) con los almacenes reales
 * (`ChatStore`, `Db\CartStore`, `Db\UnitOfWork`, `ReplyQueue`) y la acción real `QuoteCart`, y lanza dos procesos con dos
 * conexiones para el mismo «sí», la misma propuesta y el cambio de precio simultáneos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\EscapeHatch;
use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\AssistCheckout;
use BSC\Chat\Application\Sales\ConfirmSelection;
use BSC\Chat\Application\Sales\LinkRules;
use BSC\Chat\Application\Sales\PrepareLink;
use BSC\Chat\Application\Sales\QuoteCart;
use BSC\Chat\Application\Sales\ShareLink;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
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
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\CartStore as DbCartStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork as DbUnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\CartStore;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Checkout;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/** Falla sin imprimir datos de la clienta. */
function sale08_check( bool $ok, string $reason ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $reason );
	}
}

/** Compositor que lee los `.md` reales y exige los marcadores declarados en la plantilla. */
final class Sale08Copy implements ReplyComposer {
	/** Marcadores que el coordinador registrará para cada plantilla. */
	private const MARKERS = array(
		'confirm-selection' => array( 'options' ),
		'handoff'           => array(),
	);

	public function render( string $template, array $variables = array() ): string {
		if ( ! isset( self::MARKERS[ $template ] ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/' . $template . '.md' );
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::MARKERS[ $template ], true ) || ! is_string( $value ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$text = str_replace( '{{' . $name . '}}', $value, $text );
		}
		if ( 1 === preg_match( '/\{\{[a-z_]+\}\}/', (string) preg_replace( '/^@@ .*$/m', '', $text ) ) && array() !== $variables ) {
			throw new InvalidArgumentException( 'missing_placeholder' );
		}
		return $text;
	}
}

/** Catálogo sintético con precio y existencias editables, compartido por el mundo en memoria y por la base desechable. */
trait Sale08Offers {
	/** @var array<int,int> Precio en la unidad menor. */
	public array $price = array(
		1  => 5000000,
		2  => 3000000,
		3  => 8000000,
		31 => 8000000,
		32 => 12000000,
	);
	/** @var array<int,int> Existencias por producto. */
	public array $stock = array(
		1 => 10,
		2 => 10,
		3 => 10,
	);
	/** Oferta de un producto simple o de una presentación. */
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		$labels = array(
			1  => 'Crema Hidratante',
			2  => 'Tónico Suave',
			31 => 'Sérum 30 ml',
			32 => 'Sérum 50 ml',
		);
		$key    = $variation_id ?? $product_id;
		if ( ! in_array( $product_id, array( 1, 2, 3 ), true ) || ( 3 === $product_id && null === $variation_id ) || ( 3 !== $product_id && null !== $variation_id )
			|| ! isset( $labels[ $key ] ) || null !== $variant_key ) {
			return null;
		}
		return new ProductOffer(
			$product_id,
			$variation_id,
			null,
			'web',
			( $this->stock[ $product_id ] ?? 0 ) > 0,
			new Money( $this->price[ $key ], 'COP' ),
			$labels[ $key ],
			'https://example.test/p/' . $key,
			3 === $product_id
		);
	}

	public function can_fulfill( ProductOffer $offer, int $quantity ): bool {
		return $quantity <= ( $this->stock[ $offer->product_id ] ?? 0 );
	}
}

/** Mundo en memoria: hilo, cotización, catálogo, enlaces y reloj, con transacción que se deshace. */
final class Sale08World implements CartStore, Catalog, ConversationStore, UnitOfWork, Clock, Checkout {
	use Sale08Offers;

	public Conversation $thread_state;
	public Identity $recipient;
	public ?Cart $cart        = null;
	public bool $cart_live    = true;
	public DateTimeImmutable $time;
	public AutonomyLevel $level = AutonomyLevel::Drafted;
	/** @var list<Message> */
	public array $messages = array();
	public int $quotes    = 0;
	public int $sends     = 0;
	public int $notices   = 0;
	public int $queued    = 0;
	public int $writes    = 0;
	/** @var array<string,PreparedLink> */
	private array $links = array();
	/** @var array<string,string> */
	private array $tokens = array();
	private int $ids      = 0;

	public function __construct() {
		$this->time         = new DateTimeImmutable( '2026-12-18T12:00:00Z' );
		$this->thread_state = new Conversation( 'thread', 'identity', 1, ConversationState::Bot, null, 5, 1, 0 );
		$this->recipient    = new Identity( 'whatsapp', 'account', 'subject', null, null, 'identity' );
	}

	public function now(): DateTimeImmutable {
		return $this->time;
	}

	public function new_id(): string {
		return 'cart-' . ( ++$this->ids );
	}

	/** Cotización de la prueba con las líneas indicadas, sin pasar por la acción. */
	public function seed( array $lines, int $version = 1 ): Cart {
		$built = array();
		foreach ( $lines as $line ) {
			$offer = $this->find( $line[0], $line[1] ?? null );
			sale08_check( null !== $offer, 'fixture' );
			$built[] = new CartLine( $offer, $line[2] ?? 1 );
		}
		$this->cart = new Cart( 'cart-seed', 'thread', $version, $built );
		return $this->cart;
	}

	/** Agrega un evento interno como lo haría el módulo. */
	public function event( string $body ): void {
		$this->append( 'thread', 1, new Message( $this->thread_state->sequence_no + 1, 'system', 'event', $body, Delivery::Internal ), $this->thread_state->version );
	}

	/** Deja la propuesta de la cotización sembrada: el evento y su texto, ya entregado al canal. */
	public function proposed( int $version = 1, int $age = 0 ): void {
		$t = $this->thread_state;
		$this->event( ConfirmSelection::marker( 'proposed', 'cart-seed', $version, $t->generation, $this->time->getTimestamp() - $age ) );
		$this->append( 'thread', 1, new Message( $this->thread_state->sequence_no + 1, 'bot', 'text', 'Esto es lo que entendí', Delivery::Sent ), $this->thread_state->version );
	}

	/** El canal acepta los mensajes del asistente que seguían pendientes. */
	public function deliver(): void {
		foreach ( $this->messages as $i => $m ) {
			if ( 'bot' === $m->author && Delivery::Pending === $m->delivery ) {
				$this->messages[ $i ] = new Message( $m->sequence_no, $m->author, $m->kind, $m->body, Delivery::Sent, $m->actor_id );
			}
		}
	}

	/** Mensaje de la clienta. */
	public function customer( string $text ): void {
		$this->append( 'thread', 1, new Message( $this->thread_state->sequence_no + 1, 'customer', 'text', $text, Delivery::Received ), $this->thread_state->version );
	}

	/** El hilo vuelve a estar atendido por el asistente. */
	public function reopen(): void {
		$t                  = $this->thread_state;
		$this->thread_state = new Conversation( $t->id, $t->identity_id, $t->team_id, ConversationState::Bot, null, $t->version + 1, $t->generation + 1, $t->sequence_no );
	}

	/** @return list<string> */
	public function bodies( string $author, ?Delivery $delivery = null ): array {
		$out = array();
		foreach ( $this->messages as $message ) {
			// El texto sembrado de la propuesta previa no cuenta como una respuesta del turno.
			if ( 'bot' === $author && 'Esto es lo que entendí' === $message->body ) {
				continue;
			}
			if ( $author === $message->author && ( null === $delivery || $delivery === $message->delivery ) ) {
				$out[] = $message->body;
			}
		}
		return $out;
	}

	/** Firma estable del mundo para comparar repeticiones. */
	public function signature(): string {
		return implode(
			'|',
			array(
				$this->thread_state->state->value,
				(string) $this->thread_state->reason,
				$this->thread_state->version,
				count( $this->messages ),
				$this->quotes,
				$this->sends,
				$this->notices,
				$this->queued,
				null === $this->cart ? '-' : $this->cart->version . ':' . implode( ',', array_map( static fn( CartLine $l ): string => $l->offer->product_id . 'x' . $l->quantity, $this->cart->lines ) ),
			)
		);
	}

	public function run( callable $operation ): mixed {
		$saved = array( $this->thread_state, $this->cart, $this->messages, $this->links, $this->quotes );
		try {
			return $operation();
		} catch ( Throwable $error ) {
			list( $this->thread_state, $this->cart, $this->messages, $this->links, $this->quotes ) = $saved;
			throw $error;
		}
	}

	public function run_or_join( callable $operation ): mixed {
		return $this->run( $operation );
	}

	public function current( string $thread_id ): ?Cart {
		return $this->cart_live ? $this->cart : null;
	}

	public function replace( Cart $cart, int $thread_version, int $cart_version ): void {
		if ( $this->thread_state->version !== $thread_version || ( $this->cart?->version ?? 0 ) !== $cart_version || $cart->version !== $cart_version + 1
			|| ( null !== $this->cart && $this->cart->id !== $cart->id ) ) {
			throw new OperationRejected( 'conflict' );
		}
		++$this->quotes;
		// Cotizar de nuevo invalida los enlaces de la cotización anterior.
		foreach ( $this->links as $id => $link ) {
			$this->links[ $id ] = new PreparedLink( $link->id, $link->binding, $link->expires_at, 'invalid' );
		}
		$this->cart = $cart;
	}

	public function cancel( string $thread_id, int $thread_version, int $cart_version ): Cart {
		throw new RuntimeException( 'not_used' );
	}

	public function order_ids( string $thread_id, int $offset, int $limit ): array {
		return array();
	}

	public function get( string $id, int $team_id ): ?Conversation {
		return 'thread' === $id && 1 === $team_id ? $this->thread_state : null;
	}

	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->thread_state->assert_version( $expected );
		$next = $this->thread_state->next_message();
		if ( $message->sequence_no !== $next->sequence_no ) {
			throw new RuntimeException( 'sequence' );
		}
		$this->messages[]   = $message;
		$this->thread_state = $next;
		++$this->writes;
		return $next;
	}

	public function identity( Identity $identity ): Identity {
		return $this->recipient;
	}

	public function thread( string $identity_id, int $team_id ): Conversation {
		return $this->thread_state;
	}

	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->thread_state->assert_version( $expected );
		$this->thread_state = $thread;
		++$this->writes;
	}

	public function messages( string $id, int $team_id, int $after ): array {
		return array_values( array_filter( $this->messages, static fn( Message $m ): bool => $m->sequence_no > $after ) );
	}

	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}

	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}

	public function context( string $thread_id ): ?LinkContext {
		return 'thread' === $thread_id && $this->cart_live && null !== $this->cart
			? new LinkContext( $this->thread_state, $this->recipient, $this->cart, $this->time->modify( '+30 minutes' ) )
			: null;
	}

	public function prepare( LinkContext $context, SecureLink $link ): void {
		$this->links[ $link->id ]  = new PreparedLink( $link->id, $context->binding(), $link->expires_at, 'active' );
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
}

/** Arma el caso de uso con las piezas reales y los dobles. */
function sale08_assist( Sale08World $world ): AssistCheckout {
	$guard = new GroundingGuard();
	$copy  = new Sale08Copy();
	$hatch = new EscapeHatch( $world, $world, $world, $copy, static fn(): ?array => null, static fn(): mixed => null, static function (): void {}, static function (): void {} );
	$fill  = static fn( ProductOffer $offer, int $quantity ): bool => $world->can_fulfill( $offer, $quantity );
	$pick  = new ConfirmSelection( $world, $world, $world, $world, $fill, static fn( string $text ): bool => $hatch->is_request( $text ) );
	$quote = new QuoteCart( $world, $world, $fill, $world->new_id( ... ) );
	return new AssistCheckout(
		$pick,
		$quote,
		$world,
		$world,
		$copy,
		$world,
		static fn( Conversation $thread ): AutonomyLevel => $world->level,
		static fn( string $draft, array $results ): bool => $guard->check( $draft, $results )['ok'],
		static function () use ( $world ): void {
			++$world->notices;
		},
		static function () use ( $world ): void {
			++$world->sends;
		}
	);
}

/** Un turno de la clienta con el estado actual del hilo. */
function sale08_turn( Sale08World $world, AssistCheckout $assist, string $text, mixed $proposal = null ): array {
	$t = $world->thread_state;
	return $assist->handle( $t->id, $t->team_id, $t->generation, $t->version, $text, $proposal );
}

/** Mundo con la cotización «crema y tónico» y su propuesta pendiente. */
function sale08_pending( bool $marker = true ): Sale08World {
	$world = new Sale08World();
	$world->seed( array( array( 1, null, 1 ), array( 2, null, 1 ) ) );
	if ( $marker ) {
		$world->proposed();
	}
	return $world;
}

/** @return array<string,callable> */
function sale08_scenarios(): array {
	return array(
		// «Quiero dos cremas, sin el tónico»: conserva la selección correcta y la clienta la aprueba.
		'normal'     => static function (): string {
			$world  = sale08_pending();
			$assist = sale08_assist( $world );
			$out    = sale08_turn( $world, $assist, 'quiero dos cremas, sin el tónico', array( 'lines' => array( array( 'ref' => 'l1', 'quantity' => 2 ) ), 'remove' => array( 'l2' ) ) );
			sale08_check( 'proposed' === $out['status'] && 'sent' === $out['delivery'], 'normal: propuesta enviada' );
			sale08_check( 1 === $world->quotes && 2 === $world->cart->version && 1 === count( $world->cart->lines ), 'normal: una cotización nueva' );
			sale08_check( 1 === $world->cart->lines[0]->offer->product_id && 2 === $world->cart->lines[0]->quantity, 'normal: dos cremas, sin tónico' );
			$sent = $world->bodies( 'bot' );
			sale08_check( 1 === count( $sent ) && str_contains( $sent[0], 'Crema Hidratante' ) && str_contains( $sent[0], '$50.000' ) && str_contains( $sent[0], '2 unidades' ), 'normal: texto con nombre y precio del catálogo' );
			sale08_check( ! str_contains( $sent[0], 'Tónico' ) && ! str_contains( $sent[0], '[[' ) && ! str_contains( $sent[0], '{{' ), 'normal: sin tónico y sin marcadores' );
			sale08_check( 0 === $world->queued && ConversationState::Bot === $world->thread_state->state, 'normal: nada de enlaces y el asistente sigue atendiendo' );
			sale08_check( 0 === count( $world->bodies( 'agent' ) ), 'normal: ningún mensaje de asesora' );
			$world->deliver();
			$ok = sale08_turn( $world, $assist, 'Sí, dale' );
			sale08_check( 'approved' === $ok['status'] && 'sent' === $ok['delivery'], 'normal: aprobación' );
			sale08_check( 1 === $world->quotes, 'normal: aprobar no cotiza otra vez' );
			sale08_check( ConversationState::Waiting === $world->thread_state->state && 'checkout_ready' === $world->thread_state->reason, 'normal: pasa a una asesora para el enlace' );
			sale08_check( 0 === $world->queued, 'normal: el asistente no comparte enlaces' );
			return $world->signature();
		},
		// Quitar una línea sin tocar la otra y sin cambiar nada más.
		'remove'     => static function (): string {
			$world  = sale08_pending();
			$assist = sale08_assist( $world );
			$out    = sale08_turn( $world, $assist, 'sin el tónico', array( 'remove' => array( 'l2' ) ) );
			sale08_check( 'proposed' === $out['status'], 'remove: propuesta' );
			sale08_check( 1 === count( $world->cart->lines ) && 1 === $world->cart->lines[0]->offer->product_id && 1 === $world->cart->lines[0]->quantity, 'remove: queda la crema con su cantidad' );
			$empty = sale08_pending();
			$out   = sale08_turn( $empty, sale08_assist( $empty ), 'ninguno', array( 'remove' => array( 'l1', 'l2' ) ) );
			sale08_check( 'clarify' === $out['status'] && 'empty_selection' === $out['reason'] && 0 === $empty->quotes, 'remove: vaciar la selección pide aclarar y no cotiza' );
			return $world->signature() . '/' . $empty->signature();
		},
		// Cambiar cantidad: la otra línea se conserva.
		'quantity'   => static function (): string {
			$world  = sale08_pending();
			$assist = sale08_assist( $world );
			$out    = sale08_turn( $world, $assist, 'tres tónicos', array( 'lines' => array( array( 'ref' => 'p2', 'quantity' => 3 ) ) ) );
			sale08_check( 'proposed' === $out['status'] && 2 === count( $world->cart->lines ), 'quantity: dos líneas' );
			sale08_check( 1 === $world->cart->lines[0]->quantity && 3 === $world->cart->lines[1]->quantity, 'quantity: solo cambia el tónico' );
			foreach ( array( 0, 21, -1, '2', 1.5, null ) as $bad ) {
				$w = sale08_pending();
				$o = sale08_turn( $w, sale08_assist( $w ), 'cantidad', array( 'lines' => array( array( 'ref' => 'l1', 'quantity' => $bad ) ) ) );
				if ( null === $bad ) {
					sale08_check( 'duplicate' === $o['status'] && 0 === $w->quotes, 'quantity: sin cantidad conserva la actual, no cotiza y es una repetición' );
					continue;
				}
				sale08_check( 'clarify' === $o['status'] && 'invalid_quantity' === $o['reason'] && 0 === $w->quotes, 'quantity: cantidad inválida pide aclarar' );
			}
			$short = sale08_pending();
			$short->stock[1] = 1;
			$o = sale08_turn( $short, sale08_assist( $short ), 'cinco cremas', array( 'lines' => array( array( 'ref' => 'l1', 'quantity' => 5 ) ) ) );
			sale08_check( 'clarify' === $o['status'] && 'stock_changed' === $o['reason'] && 0 === $short->quotes, 'quantity: sin existencias para la cantidad pide aclarar' );
			return $world->signature();
		},
		// Variante ambigua y referencias que no son de la oferta vigente.
		'ambiguous'  => static function (): string {
			$world = new Sale08World();
			$world->seed( array( array( 3, 31, 1 ), array( 3, 32, 1 ), array( 1, null, 1 ) ) );
			$world->proposed();
			$assist = sale08_assist( $world );
			$out    = sale08_turn( $world, $assist, 'dos del sérum', array( 'lines' => array( array( 'ref' => 'p3', 'quantity' => 2 ) ) ) );
			sale08_check( 'clarify' === $out['status'] && 'ambiguous_variant' === $out['reason'] && 0 === $world->quotes, 'ambiguous: pide aclarar sin cotizar' );
			$sent = $world->bodies( 'bot' );
			sale08_check( 1 === count( $sent ) && str_contains( $sent[0], 'Sérum 30 ml' ) && str_contains( $sent[0], 'Sérum 50 ml' ) && ! str_contains( $sent[0], 'Crema' ), 'ambiguous: lista solo las presentaciones' );
			$world->reopen();
			$exact = sale08_turn( $world, $assist, 'el de 50', array( 'lines' => array( array( 'ref' => 'l2', 'quantity' => 2 ) ), 'remove' => array( 'l1' ) ) );
			sale08_check( 'proposed' === $exact['status'] && 1 === $world->quotes, 'ambiguous: con la referencia exacta sigue' );
			foreach ( array( 'crema', 'Crema Hidratante', 'p999', 'l9', 'l0', '../l1', '', 'L1' ) as $free ) {
				$w = sale08_pending();
				$o = sale08_turn( $w, sale08_assist( $w ), 'libre', array( 'lines' => array( array( 'ref' => $free, 'quantity' => 1 ) ) ) );
				sale08_check( 'clarify' === $o['status'] && 'unknown_reference' === $o['reason'] && 0 === $w->quotes && 0 === $w->queued, 'ambiguous: una referencia ajena a la oferta no pasa' );
			}
			foreach ( array( 'texto', array(), array( 'lines' => 'l1' ), array( 'lines' => array( 'l1' ) ), array( 'lines' => array( array( 'ref' => 'l1' ), array( 'ref' => 'l1' ) ) ), array( 'lines' => array( array( 'ref' => 'l1' ) ), 'remove' => array( 'l1' ) ) ) as $shape ) {
				$w = sale08_pending();
				$o = sale08_turn( $w, sale08_assist( $w ), 'forma', $shape );
				sale08_check( 'clarify' === $o['status'] && 'invalid_proposal' === $o['reason'] && 0 === $w->quotes, 'ambiguous: forma inválida pide aclarar' );
			}
			return $world->signature();
		},
		// Un «sí» sin propuesta pendiente: aclarar, sin aprobar ni cotizar.
		'nocontext'  => static function (): string {
			$sigs = array();
			foreach ( array( 'empty', 'cart_only', 'stopped' ) as $case ) {
				$world = new Sale08World();
				if ( 'cart_only' === $case ) {
					$world->seed( array( array( 1, null, 1 ) ) );
				}
				if ( 'stopped' === $case ) {
					$world->seed( array( array( 1, null, 1 ) ) );
					$world->proposed();
					$world->event( ConfirmSelection::marker( 'stopped', '', 0 ) );
				}
				$assist = sale08_assist( $world );
				$out    = sale08_turn( $world, $assist, 'Sí' );
				if ( 'empty' === $case ) {
					sale08_check( 'not_applicable' === $out['status'] && 0 === $world->writes, 'nocontext: sin cotización viva no hace nada' );
					$sigs[] = $world->signature();
					continue;
				}
				sale08_check( 'clarify' === $out['status'] && 'no_context' === $out['reason'], 'nocontext: ' . $case . ' pide aclarar' );
				sale08_check( 0 === $world->quotes && 0 === $world->queued && ! str_contains( implode( ' ', $world->bodies( 'system' ) ), 'aprobada' ), 'nocontext: ' . $case . ' no aprueba ni cotiza' );
				$sigs[] = $world->signature();
			}
			// Mensajes que no son una aceptación ni una propuesta no se tocan.
			$world = sale08_pending();
			foreach ( array( 'sí pero con otra', 'no', 'no, sí', 'mejor no, listo', 'cuánto cuesta el envío', 'sí, y además quiero hablar de otro tema' ) as $other ) {
				$before = $world->signature();
				$out    = sale08_turn( $world, sale08_assist( $world ), $other );
				sale08_check( 'not_applicable' === $out['status'] && $before === $world->signature(), 'nocontext: ' . $other . ' no es una aceptación' );
			}
			return implode( '/', $sigs );
		},
		// Oferta vencida.
		'expired'    => static function (): string {
			$world            = sale08_pending();
			$world->cart_live = false;
			$out              = sale08_turn( $world, sale08_assist( $world ), 'sí' );
			sale08_check( 'clarify' === $out['status'] && 'offer_expired' === $out['reason'], 'expired: pide aclarar' );
			sale08_check( 0 === $world->quotes && 0 === $world->queued && ! str_contains( implode( ' ', $world->bodies( 'system' ) ), 'aprobada' ), 'expired: no aprueba' );
			$prop             = sale08_pending();
			$prop->cart_live  = false;
			$out2             = sale08_turn( $prop, sale08_assist( $prop ), 'dos cremas', array( 'lines' => array( array( 'ref' => 'l1', 'quantity' => 2 ) ) ) );
			sale08_check( 'clarify' === $out2['status'] && 'offer_expired' === $out2['reason'] && 0 === $prop->quotes, 'expired: una propuesta sobre una oferta vencida no cotiza' );
			return $world->signature() . '/' . $prop->signature();
		},
		// Cambio de inventario o de precio entre la propuesta y la aceptación.
		'changes'    => static function (): string {
			$world            = sale08_pending();
			$world->stock[2]  = 0;
			$out              = sale08_turn( $world, sale08_assist( $world ), 'sí' );
			sale08_check( 'clarify' === $out['status'] && 'stock_changed' === $out['reason'], 'changes: sin existencias pide aclarar' );
			sale08_check( 0 === $world->quotes && ! str_contains( implode( ' ', $world->bodies( 'system' ) ), 'aprobada' ), 'changes: no aprueba' );
			$sent = $world->bodies( 'bot' );
			sale08_check( 1 === count( $sent ) && str_contains( $sent[0], 'Tónico Suave' ) && ! str_contains( $sent[0], 'Crema' ), 'changes: nombra solo lo que cambió' );
			sale08_check( ConversationState::Waiting === $world->thread_state->state && 'stock_changed' === $world->thread_state->reason && 1 === $world->notices, 'changes: el texto promete una asesora y el hilo pasa a ella con aviso' );

			$priced                = sale08_pending();
			$priced->price[1]      = 6000000;
			$assist                = sale08_assist( $priced );
			$out                   = sale08_turn( $priced, $assist, 'sí' );
			sale08_check( 'proposed' === $out['status'] && 'price_changed' === $out['reason'], 'changes: el precio nuevo se vuelve a proponer' );
			sale08_check( 1 === $priced->quotes && 2 === $priced->cart->version && 6000000 === $priced->cart->lines[0]->offer->price->cents, 'changes: nueva cotización con el precio de hoy' );
			$sent = $priced->bodies( 'bot' );
			sale08_check( 1 === count( $sent ) && str_contains( $sent[0], '$60.000' ) && ! str_contains( $sent[0], '$50.000' ), 'changes: el texto trae el precio nuevo' );
			sale08_check( ! str_contains( implode( ' ', $priced->bodies( 'system' ) ), 'aprobada' ), 'changes: el precio viejo no queda aprobado' );
			$priced->deliver();
			$ok = sale08_turn( $priced, $assist, 'sí' );
			sale08_check( 'approved' === $ok['status'] && 1 === $priced->quotes, 'changes: con el precio visible, la aprobación vale' );

			$gone            = sale08_pending();
			$gone->stock[1]  = 0;
			$gone->stock[2]  = 0;
			$out             = sale08_turn( $gone, sale08_assist( $gone ), 'sí' );
			sale08_check( 'clarify' === $out['status'] && 'stock_changed' === $out['reason'] && 0 === $gone->quotes, 'changes: todo agotado pide aclarar' );
			return $world->signature() . '/' . $priced->signature() . '/' . $gone->signature();
		},
		// Una petición humana detiene la venta.
		'human'      => static function (): string {
			$world  = sale08_pending();
			$assist = sale08_assist( $world );
			$out    = sale08_turn( $world, $assist, 'prefiero hablar con una asesora', array( 'lines' => array( array( 'ref' => 'l1', 'quantity' => 2 ) ) ) );
			sale08_check( 'handoff' === $out['status'] && 'customer_request' === $out['reason'], 'human: deriva' );
			sale08_check( ConversationState::Waiting === $world->thread_state->state && 'customer_request' === $world->thread_state->reason && 1 === $world->notices, 'human: hilo en espera y aviso al equipo' );
			sale08_check( 0 === $world->quotes && 0 === $world->queued && 1 === $world->cart->version, 'human: no cotiza ni comparte' );
			sale08_check( ! str_contains( implode( ' ', $world->bodies( 'system' ) ), 'aprobada' ), 'human: no aprueba' );
			$sent = $world->bodies( 'bot' );
			sale08_check( 1 === count( $sent ) && ! str_contains( $sent[0], '$' ), 'human: un aviso de traspaso sin precios' );
			// Si el hilo vuelve al asistente, la venta detenida ya no tiene propuesta pendiente.
			$world->reopen();
			$late = sale08_turn( $world, $assist, 'sí' );
			sale08_check( 'clarify' === $late['status'] && 'no_context' === $late['reason'] && 0 === $world->quotes, 'human: un sí posterior no revive la venta' );
			return $world->signature();
		},
		// Aceptación repetida: sin otra cotización, otro marcador, otro mensaje ni otro enlace.
		'repeat'     => static function (): string {
			$world  = sale08_pending();
			$assist = sale08_assist( $world );
			$stale  = $world->thread_state;
			$first  = sale08_turn( $world, $assist, 'sí' );
			sale08_check( 'approved' === $first['status'], 'repeat: primera aprobación' );
			$after = $world->signature();
			$old   = $assist->handle( $stale->id, $stale->team_id, $stale->generation, $stale->version, 'sí' );
			sale08_check( 'discarded' === $old['status'] && $after === $world->signature(), 'repeat: el mismo turno repetido se descarta sin efectos' );
			$world->reopen();
			$bots   = count( $world->bodies( 'bot' ) );
			$second = sale08_turn( $world, $assist, 'sí' );
			// VENTA01: el sí repetido ya no se descarta en silencio; responde una vez que ya quedó aprobado, sin otro efecto.
			sale08_check( 'duplicate' === $second['status'] && $bots + 1 === count( $world->bodies( 'bot' ) ) && 0 === $world->quotes && 0 === $world->queued, 'repeat: un sí repetido solo responde que ya quedó aprobado' );
			$again = $world->signature();
			$worth = sale08_turn( $world, $assist, 'dale, listo' );
			sale08_check( 'duplicate' === $worth['status'] && $again === $world->signature(), 'repeat: otra forma de aceptar tampoco' );
			sale08_check( 1 === count( array_filter( $world->bodies( 'system' ), static fn( string $b ): bool => str_contains( $b, 'aprobada' ) ) ), 'repeat: una sola aprobación registrada' );
			sale08_check( 0 === $world->quotes && 0 === $world->queued, 'repeat: ni cotización ni enlace' );

			// La misma propuesta dos veces: una cotización, un marcador y un texto; la segunda no escribe nada.
			$twice  = sale08_pending();
			$helper = sale08_assist( $twice );
			$p      = array( 'lines' => array( array( 'ref' => 'l1', 'quantity' => 2 ) ) );
			$one    = sale08_turn( $twice, $helper, 'dos cremas', $p );
			$twice->deliver();
			// Las líneas ya son las pedidas: las referencias siguen siendo las de la oferta vigente.
			$two = sale08_turn( $twice, $helper, 'dos cremas', $p );
			sale08_check( 'proposed' === $one['status'] && 'duplicate' === $two['status'], 'repeat: la propuesta repetida es un duplicado' );
			sale08_check( 1 === $twice->quotes && 2 === $twice->cart->version && 1 === count( $twice->bodies( 'bot' ) ), 'repeat: una sola cotización nueva y un solo texto' );
			sale08_check( 1 === count( array_filter( $twice->bodies( 'system' ), static fn( string $b ): bool => str_contains( $b, 'v2' ) ) ), 'repeat: un solo marcador de propuesta' );
			return $world->signature() . '/' . $twice->signature();
		},
		// El «sí» responde a la propuesta solo si la clienta pudo verla y nada la dejó atrás.
		'pending'    => static function (): string {
			$sigs = array();
			$deny = static function ( Sale08World $w, string $why, string $text = 'sí' ) use ( &$sigs ): void {
				$quotes = $w->quotes;
				$out    = sale08_turn( $w, sale08_assist( $w ), $text );
				sale08_check( 'clarify' === $out['status'] && 'no_context' === $out['reason'], 'pending: ' . $why . ' (' . $out['status'] . '/' . $out['reason'] . ')' );
				sale08_check( $quotes === $w->quotes && 0 === $w->queued && ! str_contains( implode( ' ', $w->bodies( 'system' ) ), 'aprobada' ), 'pending: ' . $why . ' no aprueba' );
				$sigs[] = $w->signature();
			};
			// A: otra pregunta del asistente después de la propuesta.
			$a = sale08_pending();
			$a->append( 'thread', 1, new Message( $a->thread_state->sequence_no + 1, 'bot', 'text', '¿Quieres que te arme la rutina completa?', Delivery::Sent ), $a->thread_state->version );
			$deny( $a, 'otra pregunta del asistente' );
			// B: una asesora escribió o dejó una nota.
			$b = sale08_pending();
			$b->append( 'thread', 1, new Message( $b->thread_state->sequence_no + 1, 'agent', 'note', 'nota interna', Delivery::Internal ), $b->thread_state->version );
			$deny( $b, 'nota de la asesora', 'ok gracias' );
			$b2 = sale08_pending();
			$b2->append( 'thread', 1, new Message( $b2->thread_state->sequence_no + 1, 'agent', 'text', 'Hola, soy Ana', Delivery::Sent, 7 ), $b2->thread_state->version );
			$deny( $b2, 'mensaje de la asesora' );
			// El hilo cambió de estado (reapertura).
			$r = sale08_pending();
			$r->reopen();
			$deny( $r, 'hilo reabierto' );
			// C: con autonomía de sugerencia nada salió, así que no hay propuesta pendiente aunque el hilo se reabra.
			$c        = sale08_pending( false );
			$c->level = AutonomyLevel::Suggest;
			$prop     = sale08_turn( $c, sale08_assist( $c ), 'dos cremas', array( 'lines' => array( array( 'ref' => 'l1', 'quantity' => 2 ) ) ) );
			sale08_check( 'proposed' === $prop['status'] && 'suggested' === $prop['delivery'] && array() === $c->bodies( 'bot' ), 'pending: la sugerencia no sale' );
			sale08_check( 0 === count( array_filter( $c->bodies( 'system' ), static fn( string $x ): bool => str_starts_with( $x, 'Propuesta' ) ) ), 'pending: sin evento de propuesta' );
			$c->reopen();
			$c->level = AutonomyLevel::Drafted;
			$deny( $c, 'propuesta que la clienta nunca vio' );
			// El texto de la propuesta no se entregó.
			$u = new Sale08World();
			$u->seed( array( array( 1, null, 1 ), array( 2, null, 1 ) ) );
			$u->event( ConfirmSelection::marker( 'proposed', 'cart-seed', 1, $u->thread_state->generation, $u->time->getTimestamp() ) );
			$u->append( 'thread', 1, new Message( $u->thread_state->sequence_no + 1, 'bot', 'text', 'Esto es lo que entendí', Delivery::Pending ), $u->thread_state->version );
			$deny( $u, 'texto sin entregar' );
			// Ventana de tiempo.
			$old = new Sale08World();
			$old->seed( array( array( 1, null, 1 ) ) );
			$old->proposed( 1, ConfirmSelection::MAX_AGE + 1 );
			$deny( $old, 'propuesta de hace más de dos horas' );
			$fresh = new Sale08World();
			$fresh->seed( array( array( 1, null, 1 ) ) );
			$fresh->proposed( 1, ConfirmSelection::MAX_AGE - 60 );
			$ok = sale08_turn( $fresh, sale08_assist( $fresh ), 'sí' );
			sale08_check( 'approved' === $ok['status'], 'pending: dentro de la ventana sí vale' );
			$sigs[] = $fresh->signature();
			// Un «sí» sin cotización viva ni propuesta abierta no se toca; con la propuesta abierta y la cotización vencida se aclara.
			foreach ( array( 'sí', 'ok', 'dale' ) as $word ) {
				$none = new Sale08World();
				$out  = sale08_turn( $none, sale08_assist( $none ), $word );
				sale08_check( 'not_applicable' === $out['status'] && 0 === $none->writes, 'pending: «' . $word . '» sin cotización no hace nada' );
			}
			return implode( '/', $sigs );
		},
		// Propuesta repetida: reenvío si no se entregó, silencio si se entregó y una asesora a la segunda repetición.
		'resend'     => static function (): string {
			$same = array( 'lines' => array( array( 'ref' => 'l1', 'quantity' => 1 ) ) );
			$w    = sale08_pending();
			$w->customer( 'lo mismo' );
			$before = $w->signature();
			$out    = sale08_turn( $w, sale08_assist( $w ), 'lo mismo', $same );
			sale08_check( 'duplicate' === $out['status'] && $before === $w->signature(), 'resend: entregada, la primera repetición no escribe' );
			$w->customer( 'lo mismo otra vez' );
			$out = sale08_turn( $w, sale08_assist( $w ), 'lo mismo otra vez', $same );
			sale08_check( 'handoff' === $out['status'] && 'repeated_proposal' === $out['reason'], 'resend: la segunda repetición pasa a una asesora' );
			sale08_check( ConversationState::Waiting === $w->thread_state->state && 'repeated_proposal' === $w->thread_state->reason && 1 === $w->notices && 0 === $w->quotes, 'resend: hilo con la asesora, con aviso y sin cotizar' );
			// Sin entregar: se reenvía el texto con su evento nuevo, sin cotizar otra vez.
			$u = new Sale08World();
			$u->seed( array( array( 1, null, 1 ), array( 2, null, 1 ) ) );
			$u->event( ConfirmSelection::marker( 'proposed', 'cart-seed', 1, $u->thread_state->generation, $u->time->getTimestamp() ) );
			$u->append( 'thread', 1, new Message( $u->thread_state->sequence_no + 1, 'bot', 'text', 'Esto es lo que entendí', Delivery::Failed ), $u->thread_state->version );
			$res = sale08_turn( $u, sale08_assist( $u ), 'lo mismo', array( 'lines' => array( array( 'ref' => 'l1', 'quantity' => 1 ), array( 'ref' => 'l2', 'quantity' => 1 ) ) ) );
			sale08_check( 'proposed' === $res['status'] && 'sent' === $res['delivery'] && 0 === $u->quotes, 'resend: reenvía el texto sin cotizar otra vez' );
			sale08_check( 1 === count( $u->bodies( 'bot', Delivery::Pending ) ), 'resend: un mensaje nuevo' );
			$u->deliver();
			$again = sale08_turn( $u, sale08_assist( $u ), 'sí' );
			sale08_check( 'approved' === $again['status'], 'resend: el texto reenviado y entregado deja pendiente la propuesta' );
			return $w->signature() . '/' . $u->signature();
		},
		// Aceptación sobre una cotización distinta de la propuesta.
		'version'    => static function (): string {
			$world = sale08_pending();
			// Una asesora recotizó después de la propuesta: la versión de la oferta ya no es la que la clienta vio.
			$world->cart = new Cart( 'cart-seed', 'thread', 2, array( new CartLine( $world->find( 1 ), 3 ) ) );
			$out         = sale08_turn( $world, sale08_assist( $world ), 'sí' );
			sale08_check( 'clarify' === $out['status'] && 'version_changed' === $out['reason'], 'version: pide aclarar' );
			sale08_check( 0 === $world->quotes && ! str_contains( implode( ' ', $world->bodies( 'system' ) ), 'aprobada' ), 'version: no aprueba' );
			$sent = $world->bodies( 'bot' );
			sale08_check( 1 === count( $sent ) && str_contains( $sent[0], '3 unidades' ), 'version: muestra lo que hay ahora' );
			$other = sale08_pending();
			$other->cart = new Cart( 'cart-other', 'thread', 1, array( new CartLine( $other->find( 1 ), 1 ) ) );
			$o2 = sale08_turn( $other, sale08_assist( $other ), 'sí' );
			sale08_check( 'clarify' === $o2['status'] && 'version_changed' === $o2['reason'], 'version: una cotización de otro identificador tampoco' );
			// Una carrera: el hilo cambió entre la lectura y la escritura.
			$race   = sale08_pending();
			$assist = sale08_assist( $race );
			$t      = $race->thread_state;
			$race->event( 'Nota interna' );
			$out3 = $assist->handle( $t->id, $t->team_id, $t->generation, $t->version, 'sí' );
			sale08_check( 'discarded' === $out3['status'] && 0 === $race->quotes, 'version: un turno calculado con un hilo anterior se descarta' );
			return $world->signature() . '/' . $other->signature() . '/' . $race->signature();
		},
		// Modo supervisado: el asistente no envía nada ni comparte; la asesora confirma.
		'supervised' => static function (): string {
			$world        = sale08_pending();
			$world->level = AutonomyLevel::Suggest;
			$assist       = sale08_assist( $world );
			$out          = sale08_turn( $world, $assist, 'dos cremas, sin tónico', array( 'lines' => array( array( 'ref' => 'l1', 'quantity' => 2 ) ), 'remove' => array( 'l2' ) ) );
			sale08_check( 'proposed' === $out['status'] && 'suggested' === $out['delivery'], 'supervised: sugerencia, no envío' );
			sale08_check( array() === $world->bodies( 'bot' ) && 0 === $world->sends && 0 === count( $world->bodies( 'agent' ) ), 'supervised: nada sale a la clienta ni se firma como asesora' );
			$notes = $world->bodies( 'system', Delivery::Internal );
			sale08_check( 1 === count( array_filter( $notes, static fn( string $b ): bool => str_starts_with( $b, 'Sugerencia:' ) && str_contains( $b, 'Crema Hidratante' ) ) ), 'supervised: borrador interno con la selección' );
			sale08_check( ConversationState::Waiting === $world->thread_state->state && 'assistant_suggestion' === $world->thread_state->reason && 1 === $world->notices, 'supervised: la asesora recibe el hilo' );
			sale08_check( 1 === $world->quotes && 2 === $world->cart->lines[0]->quantity, 'supervised: la selección queda cotizada para la asesora' );

			// La asesora toma el hilo, prepara y confirma el envío con las acciones existentes.
			$world->thread_state = $world->thread_state->take( 7 );
			$rules   = new LinkRules( $world, $world, static fn( ProductOffer $o, int $q ): bool => $world->can_fulfill( $o, $q ), static fn( int $actor, LinkContext $ctx ): bool => 7 === $actor );
			$prepare = new PrepareLink( $world, $world, $rules, $world, static fn(): string => '00000000-0000-4000-8000-000000000008' );
			$share   = new ShareLink( $world, $world, $world, $rules, $world );
			$actor   = new Actor( 7, 1, array( 'bsc_chat_sell' ) );
			$t       = $world->thread_state;
			$preview = $prepare->handle( $actor, 'thread', $t->version, $world->cart->version );
			sale08_check( 0 === $world->queued, 'supervised: preparar no envía' );
			$receipt = $share->handle( $actor, 'thread', $t->version, $world->cart->version, $preview->id );
			sale08_check( 1 === $world->queued && is_int( $receipt['sequence'] ), 'supervised: la asesora confirma un envío' );
			$rejected = false;
			try {
				$t2 = $world->thread_state;
				$share->handle( $actor, 'thread', $t2->version, $world->cart->version, $preview->id );
			} catch ( OperationRejected $error ) {
				$rejected = 'conflict' === $error->reason;
			}
			sale08_check( $rejected && 1 === $world->queued && 1 === $world->quotes, 'supervised: repetir el envío no crea otro' );

			// Aprobación en modo supervisado: queda como borrador y selección internos.
			$ok          = sale08_pending();
			$ok->level   = AutonomyLevel::Suggest;
			$res         = sale08_turn( $ok, sale08_assist( $ok ), 'sí' );
			sale08_check( 'approved' === $res['status'] && 'suggested' === $res['delivery'] && array() === $ok->bodies( 'bot' ) && 0 === $ok->sends, 'supervised: aprobar tampoco envía' );
			sale08_check( 'checkout_ready' === $ok->thread_state->reason, 'supervised: pasa a la asesora para el enlace' );
			$body = implode( "\n", $ok->bodies( 'system' ) );
			sale08_check( str_contains( $body, 'Crema Hidratante' ) && str_contains( $body, 'Tónico Suave' ) && str_contains( $body, '$50.000' ), 'supervised: la asesora ve la selección completa' );

			// Una aclaración también queda como sugerencia.
			$ask        = new Sale08World();
			$ask->level = AutonomyLevel::Suggest;
			$ask->seed( array( array( 1, null, 1 ) ) );
			$res2       = sale08_turn( $ask, sale08_assist( $ask ), 'sí' );
			sale08_check( 'clarify' === $res2['status'] && 'suggested' === $res2['delivery'] && array() === $ask->bodies( 'bot' ), 'supervised: aclarar tampoco envía' );
			return $world->signature() . '/' . $ok->signature() . '/' . $ask->signature();
		},
		// Ningún texto sale con datos ajenos a los marcadores y todos pasan por el guardia real.
		'copy'       => static function (): string {
			$guard = new GroundingGuard();
			$world = new Sale08World();
			$all   = array();
			$cases = array(
				array( 'ask', '' ),
				array( 'approved', '' ),
				array( 'expired', '' ),
			);
			$copy  = new Sale08Copy();
			foreach ( $cases as $case ) {
				$text = $copy->render( 'confirm-selection', array( 'options' => '' ) );
				sale08_check( 1 === preg_match( '/^@@ ' . $case[0] . '\R(.*?)(?=^@@ |\z)/ms', $text, $m ), 'copy: sección ' . $case[0] );
				$r = $guard->check( trim( $m[1] ), array() );
				sale08_check( $r['ok'], 'copy: ' . $case[0] . ' pasa el guardia (' . implode( ',', $r['violations'] ) . ')' );
				$all[] = $case[0];
			}
			$items = array();
			foreach ( array( 'l1' => 1, 'l2' => 2 ) as $ref => $id ) {
				$offer   = $world->find( $id );
				$items[] = array(
					'ref'         => $ref,
					'kind'        => 'product',
					'label'       => $offer->label,
					'price_cents' => $offer->price->cents,
					'available'   => true,
					'text'        => null,
					'source'      => null,
					'url'         => $offer->url,
					'entry_id'    => null,
					'product_id'  => $id,
				);
			}
			$detail = "- 2 unidades de [[name:l1]] a [[price:l1]] cada una\n- 1 unidad de [[name:l2]] a [[price:l2]] cada una";
			foreach ( array( 'confirm', 'repriced', 'ask_options', 'ambiguous', 'outdated', 'stock' ) as $section ) {
				$text = $copy->render( 'confirm-selection', array( 'options' => 'stock' === $section ? "- [[name:l1]]\n- [[name:l2]]" : $detail ) );
				sale08_check( 1 === preg_match( '/^@@ ' . $section . '\R(.*?)(?=^@@ |\z)/ms', $text, $m ), 'copy: sección ' . $section );
				$r = $guard->check( trim( $m[1] ), array( array( 'items' => $items ) ) );
				sale08_check( $r['ok'], 'copy: ' . $section . ' pasa el guardia (' . implode( ',', $r['violations'] ) . ')' );
				$all[] = $section;
			}
			// El guardia sí rechaza una promesa de precio escrita a mano en una sección.
			$bad = $guard->check( 'Te lo dejo en $50.000 con envío gratis.', array( array( 'items' => $items ) ) );
			sale08_check( ! $bad['ok'], 'copy: el guardia rechaza precios a mano' );
			return implode( ',', $all );
		},
		// Un fallo a mitad del turno no deja residuos.
		'rollback'   => static function (): string {
			$world  = sale08_pending();
			$before = $world->signature();
			$assist = new AssistCheckout(
				new ConfirmSelection( $world, $world, $world, $world, static fn( ProductOffer $o, int $q ): bool => $world->can_fulfill( $o, $q ), static fn(): bool => false ),
				new QuoteCart( $world, $world, static fn( ProductOffer $o, int $q ): bool => $world->can_fulfill( $o, $q ), $world->new_id( ... ) ),
				$world,
				$world,
				new Sale08Copy(),
				$world,
				static fn(): AutonomyLevel => AutonomyLevel::Drafted,
				static fn(): bool => false,
				static function (): void {},
				static function (): void {}
			);
			$out = sale08_turn( $world, $assist, 'dos cremas', array( 'lines' => array( array( 'ref' => 'l1', 'quantity' => 2 ) ) ) );
			sale08_check( 'failed' === $out['status'], 'rollback: un texto rechazado por el guardia falla' );
			sale08_check( $before === $world->signature(), 'rollback: la cotización y los mensajes se deshacen' );
			sale08_check( 1 === $world->cart->version && 2 === count( $world->cart->lines ) && 1 === $world->cart->lines[0]->quantity, 'rollback: la cotización original sigue intacta' );
			return $world->signature();
		},
	);
}

// ------------------------------------------------------------------ base MySQL desechable

/** @param mixed $data Datos. @param int $flags Opciones. @param int $depth Profundidad. */
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

/** Superficie mínima de wpdb sobre una conexión real. Registra cada sentencia. */
final class Sale08Db {
	public string $last_error = '';
	/** @var list<string> */
	public array $log = array();

	/** @param mysqli $connection Conexión aislada. @param string $prefix Prefijo exclusivo. */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** @param string $sql Plantilla con %s y %d. @param string|int ...$args Valores. */
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
	}

	/** @param string $sql Sentencia. */
	public function query( string $sql ): int|bool {
		$this->log[]      = $sql;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( $r instanceof mysqli_result ) {
			$r->free();
			return true;
		}
		return true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r;
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$this->log[]      = $sql;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	/** @param string $sql Consulta. @param string $format Formato. @return array<string,mixed>|null */
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}

	/** @param string $sql Consulta. @return list<string> */
	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): string => (string) reset( $row ), $this->get_results( $sql ) );
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}
class_alias( Sale08Db::class, 'wpdb' );

/** Catálogo editable de la base desechable. */
final class Sale08Shop implements Catalog {
	use Sale08Offers;
}

/** Reloj real en UTC. */
final class Sale08Now implements Clock {
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}
}

/** @return string UUID v4 sintético. */
function s8_uuid(): string {
	$b    = random_bytes( 16 );
	$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
	$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
	return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
}

/** @param bool $ok Condición. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function s8_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Pila real sobre una conexión: almacenes y acciones reales, catálogo y guardia sintéticos.
 *
 * @param mysqli $conn Conexión.
 * @param string $prefix Prefijo.
 * @return array<string,mixed>
 */
function s8_env( mysqli $conn, string $prefix ): array {
	$db     = new Sale08Db( $conn, $prefix );
	$work   = new DbUnitOfWork( $db );
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$audit  = new AuditStore( $db, $work );
	$chat   = new ChatStore( $db, $work, $crypto, $audit );
	$queue  = new ReplyQueue( $db, $work );
	$shop   = new Sale08Shop();
	$clock  = new Sale08Now();
	$copy   = new Sale08Copy();
	$guard  = new GroundingGuard();
	$flags  = new ArrayObject(
		array(
			'level'  => AutonomyLevel::Drafted,
			'ground' => true,
		)
	);
	$carts  = new DbCartStore(
		$db,
		$work,
		$audit,
		static function ( int $product, ?int $variation, ?string $key ) use ( $shop ): array {
			$offer = $shop->find( $product, $variation, $key );
			return array(
				'label' => $offer?->label ?? 'Producto',
				'url'   => $offer?->url ?? 'https://example.test/p',
			);
		}
	);
	$fill   = static fn( ProductOffer $offer, int $quantity ): bool => $shop->can_fulfill( $offer, $quantity );
	$quote  = new QuoteCart( $shop, $carts, $fill, s8_uuid( ... ) );
	$hatch  = new EscapeHatch( $chat, $work, $clock, $copy, static fn(): ?array => null, static fn(): mixed => null, static function (): void {}, static function (): void {} );
	$pick   = new ConfirmSelection( $carts, $shop, $chat, $clock, $fill, static fn( string $text ): bool => $hatch->is_request( $text ) );
	$assist = new AssistCheckout(
		$pick,
		$quote,
		$chat,
		$work,
		$copy,
		$clock,
		static fn( Conversation $thread ): AutonomyLevel => $flags['level'],
		static fn( string $draft, array $results ): bool => $flags['ground'] && $guard->check( $draft, $results )['ok'],
		static function (): void {},
		static function ( Conversation $thread ) use ( $queue ): void {
			$queue->enqueue_bot( $thread );
		}
	);
	return compact( 'conn', 'prefix', 'db', 'work', 'chat', 'shop', 'flags', 'quote', 'assist', 'carts' );
}

/** @param array<string,mixed> $env Entorno. @param string $sql Consulta escalar. */
function s8_val( array $env, string $sql ): ?string {
	$r   = $env['conn']->query( $sql );
	$row = $r instanceof mysqli_result ? $r->fetch_row() : null;
	return null === $row || null === $row[0] ? null : (string) $row[0];
}

/** @param array<string,mixed> $env Entorno. @param string $table Tabla lógica. */
function s8_t( array $env, string $table ): string {
	return '`' . $env['prefix'] . 'bsc_chat_' . $table . '`';
}

/**
 * Hilo con un mensaje de la clienta y una cotización real de crema y tónico, con su propuesta pendiente.
 *
 * @param array<string,mixed> $env Entorno.
 * @param bool                $marker Si se deja el evento de propuesta.
 * @return array{thread:string,cart:string}
 */
function s8_world( array $env, bool $marker = true, int $age = 0 ): array {
	$chat     = $env['chat'];
	$identity = $chat->identity( new Identity( 'whatsapp', 'acct', 'subject-' . bin2hex( random_bytes( 6 ) ) ) );
	$thread   = $chat->thread( $identity->id, 1 );
	$thread   = $chat->append( $thread->id, 1, new Message( 1, 'customer', 'text', 'Quiero crema y tónico', Delivery::Received ), $thread->version );
	$cart     = $env['quote']->handle(
		$thread->id,
		$thread->version,
		0,
		array(
			array(
				'product_id' => 1,
				'quantity'   => 1,
			),
			array(
				'product_id' => 2,
				'quantity'   => 1,
			),
		)
	);
	if ( $marker ) {
		// El evento de la propuesta y su texto, ya entregado al canal.
		$next = $chat->append( $thread->id, 1, new Message( $thread->sequence_no + 1, 'system', 'event', ConfirmSelection::marker( 'proposed', $cart->id, $cart->version, $thread->generation, time() - $age ), Delivery::Internal ), $thread->version );
		$chat->append( $thread->id, 1, new Message( $next->sequence_no + 1, 'bot', 'text', 'Esto es lo que entendí', Delivery::Sent ), $next->version );
	}
	return array(
		'thread' => $thread->id,
		'cart'   => $cart->id,
	);
}

/** @param array<string,mixed> $env Entorno. @param array{thread:string,cart:string} $w Mundo. @param string $text Mensaje. @param mixed $proposal Propuesta. @return array<string,mixed> */
function s8_turn( array $env, array $w, string $text, mixed $proposal = null ): array {
	$t = $env['chat']->get( $w['thread'], 1 );
	s8_check( null !== $t, 'hilo' );
	return $env['assist']->handle( $t->id, 1, $t->generation, $t->version, $text, $proposal );
}

/** El hilo vuelve a estar atendido por el asistente, con las transiciones del dominio. @param array<string,mixed> $env Entorno. @param array{thread:string,cart:string} $w Mundo. */
function s8_reopen( array $env, array $w ): void {
	$chat = $env['chat'];
	$t    = $chat->get( $w['thread'], 1 );
	if ( ConversationState::Waiting === $t->state ) {
		$chat->save( $t->take( 7 ), $t->version );
		$t = $chat->get( $w['thread'], 1 );
	}
	if ( ConversationState::Human === $t->state ) {
		$chat->save( $t->resume(), $t->version );
		$t = $chat->get( $w['thread'], 1 );
	}
	$chat->save( $t->receive_event(), $t->version );
}

/** El canal acepta los mensajes del asistente que seguían pendientes. @param array<string,mixed> $env Entorno. @param array{thread:string,cart:string} $w Mundo. */
function s8_deliver( array $env, array $w ): void {
	s8_check( true === $env['conn']->query( 'UPDATE ' . s8_t( $env, 'messages' ) . " SET delivery='accepted' WHERE thread_id='{$w['thread']}' AND author='bot' AND delivery='pending'" ), 'entregar: ' . $env['conn']->error );
}

/** @param array<string,mixed> $env Entorno. @param array{thread:string,cart:string} $w Mundo. @param string $author Autor. @return list<string> */
function s8_bodies( array $env, array $w, string $author ): array {
	$out = array();
	foreach ( $env['chat']->messages( $w['thread'], 1, 0 ) as $message ) {
		if ( 'bot' === $author && 'Esto es lo que entendí' === $message->body ) {
			continue;
		}
		if ( $author === $message->author ) {
			$out[] = $message->body;
		}
	}
	return $out;
}

/** @param array<string,mixed> $env Entorno. @param array{thread:string,cart:string} $w Mundo. @param string $needle Texto. @return int Eventos internos que lo contienen. */
function s8_events( array $env, array $w, string $needle ): int {
	return count( array_filter( s8_bodies( $env, $w, 'system' ), static fn( string $b ): bool => str_contains( $b, $needle ) ) );
}

/** @param array<string,mixed> $env Entorno. @param array{thread:string,cart:string} $w Mundo. @return string Versión y líneas de la cotización, leídas de la tabla. */
function s8_cart( array $env, array $w ): string {
	$version = s8_val( $env, 'SELECT version FROM ' . s8_t( $env, 'carts' ) . " WHERE id='{$w['cart']}'" );
	$lines   = s8_val( $env, "SELECT GROUP_CONCAT(CONCAT(product_id,'x',quantity,'@',unit_cents) ORDER BY position_no) FROM " . s8_t( $env, 'lines' ) . " WHERE cart_id='{$w['cart']}'" );
	return 'v' . $version . ':' . $lines;
}

/** @param array<string,mixed> $env Entorno. @param array{thread:string,cart:string} $w Mundo. @return int Trabajos de envío del hilo. */
function s8_jobs( array $env, array $w ): int {
	return (int) s8_val( $env, 'SELECT COUNT(*) FROM ' . s8_t( $env, 'jobs' ) . " WHERE thread_id='{$w['thread']}' AND kind='message.send'" );
}

/** @param array<string,mixed> $env Entorno. @param array{thread:string,cart:string} $w Mundo. @return string Estado y motivo del hilo. */
function s8_state( array $env, array $w ): string {
	$t = $env['chat']->get( $w['thread'], 1 );
	return $t->state->value . '/' . (string) $t->reason;
}

/** @param array<string,mixed> $env Entorno. @param int $mark Posición del registro. @return int Sentencias de escritura emitidas desde la marca. */
function s8_writes( array $env, int $mark ): int {
	return count( array_filter( array_slice( $env['db']->log, $mark ), static fn( string $sql ): bool => 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $sql ) ) );
}

/** @return array<string,mixed> Propuesta de «dos cremas, sin tónico». */
function s8_two_creams(): array {
	return array(
		'lines'  => array(
			array(
				'ref'      => 'l1',
				'quantity' => 2,
			),
		),
		'remove' => array( 'l2' ),
	);
}

/** @return array<string,mixed> La misma petición, citada otra vez contra la oferta ya cotizada (el tónico ya no está). */
function s8_two_creams_again(): array {
	return array(
		'lines' => array(
			array(
				'ref'      => 'l1',
				'quantity' => 2,
			),
		),
	);
}

/** @param array<string,mixed> $env Entorno. */
function s8_normal( array $env ): void {
	$w   = s8_world( $env );
	$out = s8_turn( $env, $w, 'quiero dos cremas, sin el tónico', s8_two_creams() );
	s8_check( 'proposed' === $out['status'] && 'sent' === $out['delivery'], 'db normal: propuesta: ' . $out['status'] . '/' . $out['reason'] );
	s8_check( 'v2:1x2@5000000' === s8_cart( $env, $w ), 'db normal: dos cremas, sin tónico, en la tabla: ' . s8_cart( $env, $w ) );
	s8_check( 1 === s8_events( $env, $w, 'v2' ) && 1 === count( s8_bodies( $env, $w, 'bot' ) ) && 1 === s8_jobs( $env, $w ), 'db normal: un evento, un mensaje y un trabajo' );
	$text = s8_bodies( $env, $w, 'bot' )[0];
	s8_check( str_contains( $text, '$50.000' ) && str_contains( $text, 'Crema Hidratante' ) && ! str_contains( $text, 'Tónico' ), 'db normal: texto con el catálogo' );
	s8_deliver( $env, $w );
	$ok = s8_turn( $env, $w, 'Sí, dale' );
	s8_check( 'approved' === $ok['status'], 'db normal: aprobación: ' . $ok['status'] . '/' . $ok['reason'] );
	s8_check( 'v2:1x2@5000000' === s8_cart( $env, $w ) && 'waiting/checkout_ready' === s8_state( $env, $w ), 'db normal: misma cotización y hilo con la asesora' );
	s8_check( 1 === s8_events( $env, $w, 'aprobada' ) && 2 === count( s8_bodies( $env, $w, 'bot' ) ) && 2 === s8_jobs( $env, $w ), 'db normal: una aprobación y dos envíos en total' );
	s8_check( '0' === s8_val( $env, 'SELECT COUNT(*) FROM ' . s8_t( $env, 'links' ) . " WHERE thread_id='{$w['thread']}'" ), 'db normal: ningún enlace' );
}

/** @param array<string,mixed> $env Entorno. */
function s8_repeat( array $env ): void {
	$w = s8_world( $env );
	s8_turn( $env, $w, 'dos cremas', s8_two_creams() );
	s8_deliver( $env, $w );
	$mark = count( $env['db']->log );
	$dup  = s8_turn( $env, $w, 'dos cremas', s8_two_creams_again() );
	s8_check( 'duplicate' === $dup['status'] && 0 === s8_writes( $env, $mark ), 'db repeat: la propuesta repetida no escribe (' . s8_writes( $env, $mark ) . ')' );
	s8_turn( $env, $w, 'sí' );
	$before = array( s8_cart( $env, $w ), count( s8_bodies( $env, $w, 'system' ) ), count( s8_bodies( $env, $w, 'bot' ) ), s8_jobs( $env, $w ) );
	$stale  = $env['chat']->get( $w['thread'], 1 );
	$late   = $env['assist']->handle( $stale->id, 1, $stale->generation, $stale->version, 'sí' );
	s8_check( 'discarded' === $late['status'], 'db repeat: con el hilo en espera el turno se descarta' );
	s8_reopen( $env, $w );
	$mark = count( $env['db']->log );
	$dup2 = s8_turn( $env, $w, 'sí' );
	// VENTA01: la aceptación repetida responde una vez que ya quedó aprobado (un mensaje y un trabajo), sin otra aprobación.
	s8_check( 'duplicate' === $dup2['status'] && 'sent' === $dup2['delivery'], 'db repeat: la aceptación repetida responde (' . $dup2['status'] . '/' . $dup2['delivery'] . ')' );
	$before[2] += 1;
	$before[3] += 1;
	$mark       = count( $env['db']->log );
	$dup3       = s8_turn( $env, $w, 'dos cremas', s8_two_creams_again() );
	s8_check( 'duplicate' === $dup3['status'] && 0 === s8_writes( $env, $mark ), 'db repeat: la propuesta aprobada repetida no escribe' );
	s8_check( $before === array( s8_cart( $env, $w ), count( s8_bodies( $env, $w, 'system' ) ), count( s8_bodies( $env, $w, 'bot' ) ), s8_jobs( $env, $w ) ), 'db repeat: cotización, eventos, mensajes y trabajos iguales' );
	s8_check( 1 === s8_events( $env, $w, 'aprobada' ), 'db repeat: una sola aprobación' );
}

/** @param array<string,mixed> $env Entorno. */
function s8_version( array $env ): void {
	$w = s8_world( $env );
	$t = $env['chat']->get( $w['thread'], 1 );
	// Una asesora recotiza después de la propuesta con la misma acción de cotizar.
	$env['quote']->handle(
		$t->id,
		$t->version,
		1,
		array(
			array(
				'product_id' => 1,
				'quantity'   => 3,
			),
		)
	);
	$out = s8_turn( $env, $w, 'sí' );
	s8_check( 'clarify' === $out['status'] && 'version_changed' === $out['reason'], 'db version: aclara (' . $out['status'] . '/' . $out['reason'] . ')' );
	s8_check( 'v2:1x3@5000000' === s8_cart( $env, $w ) && 0 === s8_events( $env, $w, 'aprobada' ) && 'bot/' === s8_state( $env, $w ), 'db version: sin aprobación, sin cotizar y el hilo sigue con el asistente' );
	s8_check( 1 === count( s8_bodies( $env, $w, 'bot' ) ) && str_contains( s8_bodies( $env, $w, 'bot' )[0], '3 unidades' ), 'db version: un texto con lo vigente' );
}

/** @param array<string,mixed> $env Entorno. */
function s8_changes( array $env ): void {
	$env['shop']->price[1] = 6000000;
	$w                     = s8_world( $env );
	// La cotización se creó con 60.000; el catálogo cambia después.
	$env['shop']->price[1] = 7000000;
	$out                   = s8_turn( $env, $w, 'sí' );
	$env['shop']->price[1] = 5000000;
	s8_check( 'proposed' === $out['status'] && 'price_changed' === $out['reason'], 'db precio: se vuelve a proponer (' . $out['status'] . '/' . $out['reason'] . ')' );
	s8_check( str_starts_with( s8_cart( $env, $w ), 'v2:1x1@7000000' ) && 0 === s8_events( $env, $w, 'aprobada' ), 'db precio: nueva cotización y sin aprobar' );
	s8_check( str_contains( s8_bodies( $env, $w, 'bot' )[0], '$70.000' ), 'db precio: el texto trae el precio de hoy' );

	$stock                 = s8_world( $env );
	$env['shop']->stock[2] = 0;
	$before                = s8_cart( $env, $stock );
	$out                   = s8_turn( $env, $stock, 'sí' );
	$env['shop']->stock[2] = 10;
	s8_check( 'clarify' === $out['status'] && 'stock_changed' === $out['reason'] && $before === s8_cart( $env, $stock ) && 0 === s8_events( $env, $stock, 'aprobada' ), 'db inventario: aclara sin tocar la cotización' );
	s8_check( 'waiting/stock_changed' === s8_state( $env, $stock ), 'db inventario: el hilo pasa a una asesora, como promete el texto' );

	$gone = s8_world( $env );
	s8_check( true === $env['conn']->query( 'UPDATE ' . s8_t( $env, 'carts' ) . " SET expires_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 MINUTE) WHERE id='{$gone['cart']}'" ), 'db vencida: preparación' );
	$out = s8_turn( $env, $gone, 'sí' );
	s8_check( 'clarify' === $out['status'] && 'offer_expired' === $out['reason'] && 0 === s8_events( $env, $gone, 'aprobada' ), 'db vencida: aclara' );

	$ctx = s8_world( $env, false );
	$out = s8_turn( $env, $ctx, 'sí' );
	s8_check( 'clarify' === $out['status'] && 'no_context' === $out['reason'] && 0 === s8_events( $env, $ctx, 'aprobada' ), 'db sin contexto: aclara' );
}

/** @param array<string,mixed> $env Entorno. */
function s8_pending( array $env ): void {
	$deny = static function ( array $w, string $why, string $text = 'sí' ) use ( $env ): void {
		$out = s8_turn( $env, $w, $text );
		s8_check( 'clarify' === $out['status'] && 'no_context' === $out['reason'], 'db pendiente: ' . $why . ' (' . $out['status'] . '/' . $out['reason'] . ')' );
		s8_check( 0 === s8_events( $env, $w, 'aprobada' ) && 0 < strlen( s8_cart( $env, $w ) ) && str_starts_with( s8_cart( $env, $w ), 'v1:' ), 'db pendiente: ' . $why . ' no aprueba ni cotiza' );
	};
	// A: otra pregunta del asistente después de la propuesta.
	$a = s8_world( $env );
	$t = $env['chat']->get( $a['thread'], 1 );
	$env['chat']->append( $a['thread'], 1, new Message( $t->sequence_no + 1, 'bot', 'text', '¿Quieres que te arme la rutina completa?', Delivery::Sent ), $t->version );
	$deny( $a, 'otra pregunta del asistente' );
	// B: una nota de la asesora, y un mensaje suyo.
	$b = s8_world( $env );
	$t = $env['chat']->get( $b['thread'], 1 );
	$env['chat']->append( $b['thread'], 1, new Message( $t->sequence_no + 1, 'agent', 'note', 'nota interna', Delivery::Internal ), $t->version );
	$deny( $b, 'nota de la asesora', 'ok gracias' );
	// Reapertura del hilo.
	$r = s8_world( $env );
	$env['chat']->save( $env['chat']->get( $r['thread'], 1 )->request_human( 'otro', new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), $env['chat']->get( $r['thread'], 1 )->version );
	s8_reopen( $env, $r );
	$deny( $r, 'hilo reabierto' );
	// C: con autonomía de sugerencia nada sale, así que no queda propuesta pendiente.
	$env['flags']['level'] = AutonomyLevel::Suggest;
	$c                     = s8_world( $env, false );
	$prop                  = s8_turn( $env, $c, 'dos cremas', s8_two_creams() );
	$env['flags']['level'] = AutonomyLevel::Drafted;
	s8_check( 'suggested' === $prop['delivery'] && array() === s8_bodies( $env, $c, 'bot' ) && 0 === s8_events( $env, $c, 'Propuesta' ), 'db pendiente: la sugerencia no sale ni deja evento de propuesta' );
	s8_reopen( $env, $c );
	$out = s8_turn( $env, $c, 'sí' );
	s8_check( 'clarify' === $out['status'] && 'no_context' === $out['reason'] && 0 === s8_events( $env, $c, 'aprobada' ), 'db pendiente: un sí a lo que la clienta nunca vio se aclara' );
	// Texto sin entregar.
	$u = s8_world( $env );
	s8_check( true === $env['conn']->query( 'UPDATE ' . s8_t( $env, 'messages' ) . " SET delivery='pending' WHERE thread_id='{$u['thread']}' AND author='bot'" ), 'db pendiente: preparación' );
	$deny( $u, 'texto sin entregar' );
	// Ventana de tiempo.
	$old = s8_world( $env, true, ConfirmSelection::MAX_AGE + 5 );
	$deny( $old, 'propuesta de hace más de dos horas' );
	// Sin cotización viva ni propuesta, un «sí» no es asunto del cierre.
	$identity = $env['chat']->identity( new Identity( 'whatsapp', 'acct', 'subject-' . bin2hex( random_bytes( 6 ) ) ) );
	$thread   = $env['chat']->thread( $identity->id, 1 );
	$none     = array(
		'thread' => $thread->id,
		'cart'   => 'none',
	);
	$mark     = count( $env['db']->log );
	$out      = s8_turn( $env, $none, 'dale' );
	s8_check( 'not_applicable' === $out['status'] && 0 === s8_writes( $env, $mark ), 'db pendiente: sin cotización no hace nada' );
	// La segunda repetición de la propuesta pasa a una asesora.
	$rep = s8_world( $env );
	$t   = $env['chat']->get( $rep['thread'], 1 );
	$t   = $env['chat']->append( $rep['thread'], 1, new Message( $t->sequence_no + 1, 'customer', 'text', 'lo mismo', Delivery::Received ), $t->version );
	$env['chat']->append( $rep['thread'], 1, new Message( $t->sequence_no + 1, 'customer', 'text', 'lo mismo otra vez', Delivery::Received ), $t->version );
	$same = array(
		'lines' => array(
			array(
				'ref'      => 'l1',
				'quantity' => 1,
			),
		),
	);
	$out  = s8_turn( $env, $rep, 'lo mismo otra vez', $same );
	s8_check( 'handoff' === $out['status'] && 'repeated_proposal' === $out['reason'] && 'waiting/repeated_proposal' === s8_state( $env, $rep ), 'db pendiente: la segunda repetición pasa a una asesora' );
}

/** @param array<string,mixed> $env Entorno. */
function s8_human( array $env ): void {
	$w   = s8_world( $env );
	$out = s8_turn( $env, $w, 'prefiero hablar con una asesora', s8_two_creams() );
	s8_check( 'handoff' === $out['status'] && 'waiting/customer_request' === s8_state( $env, $w ), 'db humano: deriva' );
	s8_check( 'v1:1x1@5000000,2x1@3000000' === s8_cart( $env, $w ) && 0 === s8_events( $env, $w, 'aprobada' ) && 1 === s8_events( $env, $w, 'Venta detenida' ), 'db humano: no cotiza ni aprueba y deja la venta detenida' );
	s8_reopen( $env, $w );
	$late = s8_turn( $env, $w, 'sí' );
	s8_check( 'clarify' === $late['status'] && 'no_context' === $late['reason'], 'db humano: un sí posterior no revive la venta' );
}

/** @param array<string,mixed> $env Entorno. */
function s8_supervised( array $env ): void {
	$env['flags']['level'] = AutonomyLevel::Suggest;
	$w                     = s8_world( $env );
	$out                   = s8_turn( $env, $w, 'dos cremas, sin tónico', s8_two_creams() );
	s8_check( 'proposed' === $out['status'] && 'suggested' === $out['delivery'], 'db supervisado: sugerencia' );
	s8_check( array() === s8_bodies( $env, $w, 'bot' ) && array() === s8_bodies( $env, $w, 'agent' ) && 0 === s8_jobs( $env, $w ), 'db supervisado: nada sale a la clienta' );
	s8_check( 'waiting/assistant_suggestion' === s8_state( $env, $w ) && 1 === s8_events( $env, $w, 'Sugerencia:' ), 'db supervisado: borrador interno y hilo con la asesora' );
}

/** @param array<string,mixed> $env Entorno. */
function s8_rollback( array $env ): void {
	$w                      = s8_world( $env );
	$state                  = static fn(): array => array( s8_cart( $env, $w ), count( s8_bodies( $env, $w, 'system' ) ), s8_jobs( $env, $w ), s8_state( $env, $w ) );
	$before                 = $state();
	$env['flags']['ground'] = false;
	$out                    = s8_turn( $env, $w, 'dos cremas', s8_two_creams() );
	$env['flags']['ground'] = true;
	s8_check( 'failed' === $out['status'], 'db rollback: falla' );
	s8_check( $before === $state(), 'db rollback: cotización, eventos, trabajos y hilo intactos (el texto rechazado llega tras cotizar)' );
}

/** Parte hija: su propia conexión y su pila, espera la señal y atiende el mismo turno. @param mysqli $conn Conexión. @param string $prefix Prefijo. @param array<string,mixed> $job Turno. */
function s8_child( mysqli $conn, string $prefix, array $job ): void {
	$env = s8_env( $conn, $prefix );
	foreach ( (array) ( $job['price'] ?? array() ) as $id => $cents ) {
		$env['shop']->price[ (int) $id ] = (int) $cents;
	}
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	if ( "GO\n" !== fgets( STDIN ) ) {
		fwrite( STDOUT, "RESULT fail nogo\n" );
		return;
	}
	try {
		$out = $env['assist']->handle( (string) $job['thread'], 1, (int) $job['generation'], (int) $job['version'], (string) $job['text'], $job['proposal'] );
		fwrite( STDOUT, 'RESULT ' . $out['status'] . ' ' . $out['reason'] . "\n" );
	} catch ( Throwable $error ) {
		fwrite( STDOUT, 'RESULT crash ' . get_class( $error ) . "\n" );
	}
}

/** @param string $prefix Prefijo. @param array<string,mixed> $job Turno. @return list<string> Línea de resultado de cada hijo. */
function s8_race( string $prefix, array $job ): array {
	$payload = json_encode( $job, JSON_THROW_ON_ERROR );
	$procs   = array();
	for ( $i = 0; $i < 2; ++$i ) {
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, $payload ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		s8_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	foreach ( $procs as $p ) {
		s8_check( "READY\n" === fgets( $p[1][1] ), 'El hijo no quedó listo.' );
	}
	foreach ( $procs as $p ) {
		fwrite( $p[1][0], "GO\n" );
		fflush( $p[1][0] );
	}
	$out = array();
	foreach ( $procs as $p ) {
		$out[] = trim( (string) fgets( $p[1][1] ) );
		fclose( $p[1][0] );
		fclose( $p[1][1] );
		fclose( $p[1][2] );
		proc_close( $p[0] );
	}
	return $out;
}

/** Dos procesos con el mismo turno: un solo efecto. @param array<string,mixed> $env Entorno. @param string $prefix Prefijo. */
function s8_concurrent( array $env, string $prefix ): void {
	for ( $round = 0; $round < 4; ++$round ) {
		// El mismo «sí» a la vez.
		$w   = s8_world( $env );
		$t   = $env['chat']->get( $w['thread'], 1 );
		$out = s8_race(
			$prefix,
			array(
				'thread'     => $w['thread'],
				'generation' => $t->generation,
				'version'    => $t->version,
				'text'       => 'sí',
				'proposal'   => null,
			)
		);
		$won  = array_values( array_filter( $out, static fn( string $l ): bool => str_starts_with( $l, 'RESULT approved' ) ) );
		$lost = array_values( array_filter( $out, static fn( string $l ): bool => 1 === preg_match( '/^RESULT (discarded|conflict|failed|duplicate) /', $l ) ) );
		s8_check( 1 === count( $won ) && 1 === count( $lost ), "sí a la vez, ronda {$round}: una aprobación y un perdedor: " . implode( ' | ', $out ) );
		s8_check( 1 === s8_events( $env, $w, 'aprobada' ) && 'v1:1x1@5000000,2x1@3000000' === s8_cart( $env, $w ) && 'waiting/checkout_ready' === s8_state( $env, $w ), "sí a la vez, ronda {$round}: una aprobación, misma cotización y un solo cambio de estado" );
		s8_check( 1 === count( s8_bodies( $env, $w, 'bot' ) ) && 1 === s8_jobs( $env, $w ), "sí a la vez, ronda {$round}: un mensaje y un trabajo" );

		// El mismo «sí» a la vez con un precio distinto: una sola cotización nueva.
		$p   = s8_world( $env );
		$t   = $env['chat']->get( $p['thread'], 1 );
		$out = s8_race(
			$prefix,
			array(
				'thread'     => $p['thread'],
				'generation' => $t->generation,
				'version'    => $t->version,
				'text'       => 'sí',
				'proposal'   => null,
				'price'      => array( 1 => 6000000 ),
			)
		);
		$won = array_values( array_filter( $out, static fn( string $l ): bool => str_starts_with( $l, 'RESULT proposed' ) ) );
		s8_check( 1 === count( $won ), "precio a la vez, ronda {$round}: una sola propuesta: " . implode( ' | ', $out ) );
		s8_check( str_starts_with( s8_cart( $env, $p ), 'v2:1x1@6000000' ) && 1 === s8_events( $env, $p, 'v2' ) && 0 === s8_events( $env, $p, 'aprobada' ), "precio a la vez, ronda {$round}: versión 2 una vez, un evento y sin aprobar" );

		// La misma propuesta a la vez.
		$q   = s8_world( $env );
		$t   = $env['chat']->get( $q['thread'], 1 );
		$out = s8_race(
			$prefix,
			array(
				'thread'     => $q['thread'],
				'generation' => $t->generation,
				'version'    => $t->version,
				'text'       => 'dos cremas, sin tónico',
				'proposal'   => s8_two_creams(),
			)
		);
		$won = array_values( array_filter( $out, static fn( string $l ): bool => str_starts_with( $l, 'RESULT proposed' ) ) );
		s8_check( 1 === count( $won ), "propuesta a la vez, ronda {$round}: una sola propuesta: " . implode( ' | ', $out ) );
		s8_check( 'v2:1x2@5000000' === s8_cart( $env, $q ) && 1 === s8_events( $env, $q, 'v2' ) && 1 === count( s8_bodies( $env, $q, 'bot' ) ) && 1 === s8_jobs( $env, $q ), "propuesta a la vez, ronda {$round}: versión 2 una vez, un evento, un mensaje y un trabajo" );
	}
	echo "SALE08 dos procesos a la vez (sí, precio distinto y propuesta, 4 rondas).\n";
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "SALE08 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "SALE08 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
$tables   = array( 'identities', 'threads', 'messages', 'reads', 'changes', 'events', 'jobs', 'carts', 'lines', 'links', 'orders' );
try {
	s8_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	if ( $is_child ) {
		s8_child( $conn, $prefix, json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR ) );
	} else {
		$scenarios = sale08_scenarios();
		$first     = array();
		foreach ( $scenarios as $label => $run ) {
			$first[ $label ] = $run();
		}
		foreach ( array_reverse( $scenarios, true ) as $label => $run ) {
			sale08_check( $first[ $label ] === $run(), 'repetición sin residuos: ' . $label );
		}
		echo 'SALE08 memoria: ' . count( $scenarios ) . " escenarios, directo, invertido y repetido.\n";
		s8_check( '0' === s8_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Prefijo ocupado.' );
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		foreach ( $tables as $table ) {
			s8_check( true === $conn->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_' . $table . ': ' . $conn->error );
			$owned = true;
		}
		$list = array(
			'normal'     => 's8_normal',
			'repeat'     => 's8_repeat',
			'version'    => 's8_version',
			'pending'    => 's8_pending',
			'changes'    => 's8_changes',
			'human'      => 's8_human',
			'supervised' => 's8_supervised',
			'rollback'   => 's8_rollback',
		);
		foreach ( array( 'fwd', 'rev', 'again' ) as $pass_name ) {
			$names = 'rev' === $pass_name ? array_reverse( array_keys( $list ) ) : array_keys( $list );
			foreach ( $names as $label ) {
				$list[ $label ]( s8_env( $conn, $prefix ) );
			}
		}
		s8_concurrent( s8_env( $conn, $prefix ), $prefix );
		echo "SALE08 OK: memoria y base desechable (almacenes reales, repetición y procesos a la vez).\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'SALE08 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( ! $is_child && $owned ) {
		foreach ( $tables as $table ) {
			$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
	}
	$conn->close();
}
exit( $exit );
