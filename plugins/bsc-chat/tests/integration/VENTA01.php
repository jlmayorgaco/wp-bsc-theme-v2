<?php
/**
 * Confirmación inequívoca ligada a una propuesta (VENTA01).
 *
 * Recorre `ProcessTurn`, `AssistCheckout` y `ConfirmSelection` con las acciones reales de cotizar (`QuoteCart`), el
 * `GroundingGuard` y la salida a una asesora (`EscapeHatch`) sobre un mundo transaccional en memoria que deshace lo escrito
 * si la operación falla. Datos sintéticos, sin red ni pagos. Cada escenario crea su propio mundo: la lista corre directa,
 * invertida y repetida, y las firmas deben coincidir.
 *
 * Cubre: la cotización de una compra nueva se escribe dentro de la transacción y solo si el bot aún responde (sin
 * cotización huérfana); la negación nunca abre una compra; un «sí» con pregunta o con un símbolo que no es un visto bueno
 * pide aclarar; tras una negación el «sí» no revive la propuesta; el «sí» repetido responde que ya quedó aprobado una sola
 * vez; la plantilla de compra pasa el hilo a una asesora de verdad.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\ActionRegistry;
use BSC\Chat\Application\Assistant\AutonomyPolicy;
use BSC\Chat\Application\Assistant\EscapeHatch;
use BSC\Chat\Application\Assistant\ProcessTurn;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\AssistCheckout;
use BSC\Chat\Application\Sales\ConfirmSelection;
use BSC\Chat\Application\Sales\QuoteCart;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\HistoryContext;
use BSC\Chat\Ports\CartStore;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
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
function v1_check( bool $ok, string $reason ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $reason );
	}
}

/** Compositor que lee los `.md` reales; con `$strip` quita una sección (plantilla compilada antes de regenerarse). */
final class V1Copy implements ReplyComposer {
	public function __construct( private ?string $strip = null ) {}

	public function render( string $template, array $variables = array() ): string {
		if ( ! in_array( $template, array( 'confirm-selection', 'handoff' ), true ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/' . $template . '.md' );
		if ( null !== $this->strip ) {
			$text = (string) preg_replace( '/^@@ ' . preg_quote( $this->strip, '/' ) . '\R.*?(?=^@@ |\z)/ms', '', $text );
		}
		foreach ( $variables as $name => $value ) {
			$text = str_replace( '{{' . $name . '}}', (string) $value, $text );
		}
		return $text;
	}
}

/** Mundo en memoria: hilo, cotización, catálogo y reloj, con transacción que se deshace. */
final class V1World implements CartStore, Catalog, ConversationStore, UnitOfWork, Clock {
	public Conversation $thread_state;
	public ?Cart $cart        = null;
	public DateTimeImmutable $time;
	public AutonomyLevel $level = AutonomyLevel::Drafted;
	public bool $ground         = true;
	/** @var list<Message> */
	public array $messages = array();
	/** @var array<int,int> */
	public array $stock = array(
		1 => 10,
		2 => 10,
		4 => 0,
	);
	public int $quotes  = 0;
	public int $sends   = 0;
	public int $notices = 0;
	private int $ids    = 0;

	public function __construct() {
		$this->time         = new DateTimeImmutable( '2026-12-18T12:00:00Z' );
		$this->thread_state = new Conversation( 'thread', 'identity', 1, ConversationState::Bot, null, 5, 1, 0 );
	}

	public function now(): DateTimeImmutable {
		return $this->time;
	}

	public function new_id(): string {
		return 'cart-' . ( ++$this->ids );
	}

	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		$labels = array(
			1 => array( 'Crema Hidratante', 5000000 ),
			2 => array( 'Tónico Suave', 3000000 ),
			4 => array( 'Aceite Limpiador', 4000000 ),
		);
		if ( ! isset( $labels[ $product_id ] ) || null !== $variation_id || null !== $variant_key ) {
			return null;
		}
		return new ProductOffer( $product_id, null, null, 'web', ( $this->stock[ $product_id ] ?? 0 ) > 0, new Money( $labels[ $product_id ][1], 'COP' ), $labels[ $product_id ][0], 'https://example.test/p/' . $product_id, false );
	}

	public function can_fulfill( ProductOffer $offer, int $quantity ): bool {
		return $quantity <= ( $this->stock[ $offer->product_id ] ?? 0 );
	}

	/** Cotización sembrada con las líneas `[producto, cantidad]`. */
	public function seed( array $lines, int $version = 1 ): Cart {
		$built = array();
		foreach ( $lines as $line ) {
			$offer = $this->find( $line[0] );
			v1_check( null !== $offer, 'fixture' );
			$built[] = new CartLine( $offer, $line[1] );
		}
		$this->cart = new Cart( 'cart-seed', 'thread', $version, $built );
		return $this->cart;
	}

	/** Evento interno como lo escribiría el módulo. */
	public function event( string $body ): void {
		$this->append( 'thread', 1, new Message( $this->thread_state->sequence_no + 1, 'system', 'event', $body, Delivery::Internal ), $this->thread_state->version );
	}

	/** Propuesta de la cotización sembrada, con su texto ya entregado al canal. */
	public function proposed( int $version = 1 ): void {
		$t = $this->thread_state;
		$this->event( ConfirmSelection::marker( 'proposed', 'cart-seed', $version, $t->generation, $this->time->getTimestamp() ) );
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

	/** Una asesora toma el hilo mientras el turno del asistente seguía en vuelo. */
	public function takeover(): void {
		$this->thread_state = $this->thread_state->request_human( 'customer_request', $this->time );
		$this->thread_state = $this->thread_state->take( 7 );
	}

	/** @return list<string> */
	public function bodies( string $author ): array {
		$out = array();
		foreach ( $this->messages as $message ) {
			if ( 'bot' === $author && 'Esto es lo que entendí' === $message->body ) {
				continue;
			}
			if ( $author === $message->author ) {
				$out[] = $message->body;
			}
		}
		return $out;
	}

	/** Eventos internos que contienen el texto. */
	public function events( string $needle ): int {
		return count( array_filter( $this->bodies( 'system' ), static fn( string $b ): bool => str_contains( $b, $needle ) ) );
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
				null === $this->cart ? '-' : $this->cart->id . ':' . $this->cart->version . ':' . implode( ',', array_map( static fn( CartLine $l ): string => $l->offer->product_id . 'x' . $l->quantity, $this->cart->lines ) ),
			)
		);
	}

	public function run( callable $operation ): mixed {
		$saved = array( $this->thread_state, $this->cart, $this->messages, $this->quotes, $this->sends, $this->notices );
		try {
			return $operation();
		} catch ( Throwable $error ) {
			list( $this->thread_state, $this->cart, $this->messages, $this->quotes, $this->sends, $this->notices ) = $saved;
			throw $error;
		}
	}

	public function run_or_join( callable $operation ): mixed {
		return $this->run( $operation );
	}

	public function current( string $thread_id ): ?Cart {
		return $this->cart;
	}

	public function replace( Cart $cart, int $thread_version, int $cart_version ): void {
		if ( $this->thread_state->version !== $thread_version || ( $this->cart?->version ?? 0 ) !== $cart_version || $cart->version !== $cart_version + 1
			|| ( null !== $this->cart && $this->cart->id !== $cart->id ) ) {
			throw new OperationRejected( 'conflict' );
		}
		++$this->quotes;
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
		return $next;
	}

	public function identity( Identity $identity ): Identity {
		return $identity;
	}

	public function thread( string $identity_id, int $team_id ): Conversation {
		return $this->thread_state;
	}

	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->thread_state->assert_version( $expected );
		$this->thread_state = $thread;
	}

	public function messages( string $id, int $team_id, int $after ): array {
		return array_values( array_filter( $this->messages, static fn( Message $m ): bool => $m->sequence_no > $after ) );
	}

	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}

	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}
}

/** Arma el caso de uso con las piezas reales y los dobles. */
function v1_assist( V1World $world, ?V1Copy $copy = null ): AssistCheckout {
	$guard = new GroundingGuard();
	$copy  = $copy ?? new V1Copy();
	$hatch = v1_hatch( $world, $copy );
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
		static fn( string $draft, array $results ): bool => $world->ground && $guard->check( $draft, $results )['ok'],
		static function () use ( $world ): void {
			++$world->notices;
		},
		static function () use ( $world ): void {
			++$world->sends;
		}
	);
}

function v1_hatch( V1World $world, V1Copy $copy ): EscapeHatch {
	return new EscapeHatch( $world, $world, $world, $copy, static fn(): ?array => null, static fn(): mixed => null, static function (): void {}, static function (): void {} );
}

/** Un turno de la clienta con el estado actual del hilo. */
function v1_turn( V1World $world, AssistCheckout $assist, string $text, mixed $proposal = null ): array {
	$t = $world->thread_state;
	return $assist->handle( $t->id, $t->team_id, $t->generation, $t->version, $text, $proposal );
}

/** Mundo con la cotización «crema y tónico» y su propuesta entregada. */
function v1_pending(): V1World {
	$world = new V1World();
	$world->seed( array( array( 1, 1 ), array( 2, 1 ) ) );
	$world->proposed();
	return $world;
}

/** Propuesta de compra nueva de una crema. */
function v1_seed( int $product = 1 ): array {
	return array(
		'quote' => array(
			array(
				'product_id' => $product,
				'quantity'   => 1,
			),
		),
	);
}

/** El proceso de turno real, con los cierres del módulo y una intención local fija. */
function v1_process( V1World $world, ?Intent $local, ?array $seed, ?V1Copy $copy = null ): ProcessTurn {
	$copy   = $copy ?? new V1Copy();
	$assist = v1_assist( $world, $copy );
	$hatch  = v1_hatch( $world, $copy );
	return new ProcessTurn(
		$world,
		$world,
		$world,
		new HistoryContext(),
		new ActionRegistry(
			array(
				Intent::Buy->value => static fn( SafeContext $c, Conversation $t ): string => '¡Perfecto! Te paso con una asesora para verificar tu elección y continuar con la compra.',
			)
		),
		static fn( SafeContext $c ): ?Intent => $local,
		static fn(): null => null,
		static fn(): bool => true,
		static function () use ( $world ): void {
			++$world->sends;
		},
		static function () use ( $world ): void {
			++$world->notices;
		},
		static function (): void {},
		AutonomyPolicy::fixed( AutonomyLevel::Drafted ),
		static fn(): string => 'whatsapp',
		$hatch,
		null,
		null,
		null,
		null,
		null,
		$assist,
		static fn(): bool => null !== $world->cart,
		static fn( Conversation $t, string $text ): mixed => $seed
	);
}

/** Un mensaje de la clienta recién llegado y procesado por `ProcessTurn` con la revisión de ese momento. */
function v1_arrive( V1World $world, ProcessTurn $turn, string $text ): string {
	$world->customer( $text );
	$t = $world->thread_state;
	return $turn->handle( $t->id, $t->team_id, $t->generation, $t->version, $text );
}

/** @return array<string,callable> */
function v1_scenarios(): array {
	return array(
		// Una compra nueva se cotiza dentro del cierre, se propone y solo entonces vale el «sí».
		'seed'         => static function (): string {
			$world  = new V1World();
			$assist = v1_assist( $world );
			$out    = v1_turn( $world, $assist, 'quiero comprar la crema', v1_seed() );
			v1_check( 'proposed' === $out['status'] && 'sent' === $out['delivery'] && 'new_selection' === $out['reason'], 'seed: propuesta enviada' );
			v1_check( 1 === $world->quotes && null !== $world->cart && 1 === $world->cart->version && 1 === count( $world->cart->lines ), 'seed: una cotización v1 de una línea' );
			v1_check( 1 === $world->events( 'cotización cart-1 v1 g1 t' ), 'seed: la propuesta queda ligada a la cotización y su versión' );
			$sent = $world->bodies( 'bot' );
			v1_check( 1 === count( $sent ) && str_contains( $sent[0], 'Crema Hidratante' ) && str_contains( $sent[0], '$50.000' ), 'seed: texto con nombre y precio del catálogo' );
			v1_check( ConversationState::Bot === $world->thread_state->state && 0 === $world->events( 'aprobada' ), 'seed: sin aprobación todavía' );
			// Sin entregar, el «sí» no le responde a nada que la clienta haya visto.
			$world->customer( 'sí' );
			$early = v1_turn( $world, $assist, 'sí' );
			v1_check( 'clarify' === $early['status'] && 'no_context' === $early['reason'] && 0 === $world->events( 'aprobada' ), 'seed: un sí a un texto sin entregar se aclara' );
			return $world->signature();
		},
		// La respuesta retrasada no escribe: ni cotización huérfana ni marca de propuesta.
		'late'         => static function (): string {
			$world  = new V1World();
			$assist = v1_assist( $world );
			$old    = $world->thread_state;
			$world->customer( 'mejor dime el precio' );
			$late = $assist->handle( $old->id, $old->team_id, $old->generation, $old->version, 'quiero comprar la crema', v1_seed() );
			v1_check( 'discarded' === $late['status'] && 0 === $world->quotes && null === $world->cart, 'late: un turno atrasado no cotiza' );
			v1_check( 0 === $world->events( 'Propuesta' ) && array() === $world->bodies( 'bot' ), 'late: sin marca ni mensaje' );
			// Una asesora tomó el hilo mientras tanto.
			$taken = new V1World();
			$old   = $taken->thread_state;
			$taken->takeover();
			$out = v1_assist( $taken )->handle( $old->id, $old->team_id, $old->generation, $old->version, 'quiero comprar la crema', v1_seed() );
			v1_check( 'discarded' === $out['status'] && 0 === $taken->quotes && null === $taken->cart, 'late: con una asesora al mando no queda cotización huérfana' );
			// Misma hora y dos trabajadores con la misma revisión: solo uno escribe.
			$race = new V1World();
			$ids  = $race->thread_state;
			$one  = v1_assist( $race )->handle( $ids->id, $ids->team_id, $ids->generation, $ids->version, 'quiero comprar la crema', v1_seed() );
			$two  = v1_assist( $race )->handle( $ids->id, $ids->team_id, $ids->generation, $ids->version, 'quiero comprar la crema', v1_seed() );
			v1_check( 'proposed' === $one['status'] && 'discarded' === $two['status'], 'late: dos trabajadores, uno propone y el otro descarta' );
			v1_check( 1 === $race->quotes && 1 === $race->events( 'Propuesta' ) && 1 === count( $race->bodies( 'bot' ) ), 'late: una cotización, una propuesta y un mensaje' );
			return $world->signature() . '/' . $taken->signature() . '/' . $race->signature();
		},
		// Una interrupción durante el turno (el guardia rechaza el texto) deshace también la cotización.
		'interrupted'  => static function (): string {
			$world         = new V1World();
			$assist        = v1_assist( $world );
			$world->ground = false;
			$out           = v1_turn( $world, $assist, 'quiero comprar la crema', v1_seed() );
			v1_check( 'failed' === $out['status'] && 0 === $world->quotes && null === $world->cart && array() === $world->messages, 'interrupted: nada queda escrito' );
			$world->ground = true;
			$again         = v1_turn( $world, $assist, 'quiero comprar la crema', v1_seed() );
			v1_check( 'proposed' === $again['status'] && 1 === $world->quotes && 1 === $world->events( 'Propuesta' ), 'interrupted: el reintento propone una sola vez' );
			return $world->signature();
		},
		// Por el proceso real: la propuesta de compra nueva sale por ProcessTurn y el «sí» la aprueba una vez.
		'process'      => static function (): string {
			$world = new V1World();
			$buy   = v1_process( $world, Intent::Buy, v1_seed() );
			$first = v1_arrive( $world, $buy, 'quiero comprar la crema' );
			v1_check( 'pending' === $first && 1 === $world->quotes && 1 === $world->events( 'Propuesta' ) && ConversationState::Bot === $world->thread_state->state, 'process: propuesta pendiente de entrega' );
			$world->deliver();
			$yes = v1_process( $world, null, null );
			v1_check( 'pending' === v1_arrive( $world, $yes, 'sí' ), 'process: el sí se aprueba' );
			v1_check( 1 === $world->events( 'aprobada' ) && 'checkout_ready' === $world->thread_state->reason, 'process: una aprobación y el hilo con la asesora' );
			// Un turno de compra atrasado por el proceso real tampoco escribe.
			$stale = new V1World();
			$old   = $stale->thread_state;
			$stale->customer( 'otra cosa' );
			$out = v1_process( $stale, Intent::Buy, v1_seed() )->handle( $old->id, $old->team_id, $old->generation, $old->version, 'quiero comprar la crema' );
			v1_check( 'discarded' === $out && 0 === $stale->quotes && null === $stale->cart, 'process: el turno atrasado se descarta sin cotización' );
			return $world->signature() . '/' . $stale->signature();
		},
		// Una negación nunca se convierte en compra, aunque el simulador la tome por «comprar».
		'negation'     => static function (): string {
			$sig = array();
			foreach ( array( 'no quiero comprar el aceite', 'No, gracias, no voy a comprar la crema', 'ya no quiero la crema', 'nunca compraría eso', 'Quiero comprar la crema, no el tónico', 'sin la crema, gracias', 'cancela la compra de la crema' ) as $text ) {
				$world = new V1World();
				$out   = v1_turn( $world, v1_assist( $world ), $text, v1_seed() );
				v1_check( 'not_applicable' === $out['status'] && 0 === $world->quotes && null === $world->cart && array() === $world->messages, 'negation: «' . $text . '» no abre una compra' );
				$sig[] = $world->signature();
			}
			foreach ( array( 'quiero comprar la crema', 'me llevo la crema', 'Quiero comprar la crema hidratante' ) as $text ) {
				$world = new V1World();
				$out   = v1_turn( $world, v1_assist( $world ), $text, v1_seed() );
				v1_check( 'proposed' === $out['status'] && 1 === $world->quotes, 'negation: «' . $text . '» sí propone' );
			}
			// Formas inesperadas, sin existencias o con una cotización ya viva: no abren compra.
			$bad = array(
				array( 'quote' => array() ),
				array( 'quote' => 'x' ),
				array( 'quote' => array( array( 'product_id' => '1', 'quantity' => 1 ) ) ),
				array( 'quote' => array( array( 'product_id' => 1, 'quantity' => 0 ) ) ),
				array( 'quote' => array( array( 'product_id' => 1, 'quantity' => 1, 'extra' => 1 ) ) ),
				array( 'quote' => array( array( 'product_id' => 1, 'quantity' => 99 ) ) ),
				array( 'quote' => array( array( 'product_id' => 4, 'quantity' => 1 ) ) ),
				array( 'quote' => array( array( 'product_id' => 1, 'quantity' => 1 ) ), 'lines' => array() ),
			);
			foreach ( $bad as $index => $proposal ) {
				$world = new V1World();
				$out   = v1_turn( $world, v1_assist( $world ), 'quiero comprar', $proposal );
				v1_check( 'not_applicable' === $out['status'] && 0 === $world->quotes && null === $world->cart, 'negation: propuesta inválida ' . $index . ' no cotiza' );
			}
			$live = v1_pending();
			$out  = v1_turn( $live, v1_assist( $live ), 'quiero comprar la crema', v1_seed() );
			v1_check( 'not_applicable' === $out['status'] && 0 === $live->quotes, 'negation: con una cotización viva no se abre otra' );
			return implode( '/', $sig );
		},
		// «¿Sí?», «Dale?», «Sí 👎» y «Sí ❌» piden aclarar: sin aprobación, enlace ni venta.
		'doubtful'     => static function (): string {
			$sig = array();
			foreach ( array( '¿Sí?', 'Dale?', 'Sí 👎', 'Sí ❌', '¿Dale?', 'Listo ❌', 'ok?', 'Sí 😡', 'si?!' ) as $text ) {
				$world = v1_pending();
				$out   = v1_turn( $world, v1_assist( $world ), $text );
				v1_check( 'proposed' === $out['status'] && 'ambiguous_yes' === $out['reason'], 'doubtful: «' . $text . '» pide aclarar (' . $out['status'] . '/' . $out['reason'] . ')' );
				v1_check( 0 === $world->events( 'aprobada' ) && 0 === $world->events( 'detenida' ) && ConversationState::Bot === $world->thread_state->state && 0 === $world->notices && 0 === $world->quotes, 'doubtful: «' . $text . '» no aprueba, no detiene la venta ni pasa el hilo' );
				$sent = $world->bodies( 'bot' );
				v1_check( 1 === count( $sent ) && str_contains( $sent[0], 'Lo confirmo así' ) && str_contains( $sent[0], 'Crema Hidratante' ), 'doubtful: «' . $text . '» recibe la pregunta de confirmación' );
				// La propuesta renovada sigue vigente: un sí limpio después aprueba una sola vez.
				$world->deliver();
				$ok = v1_turn( $world, v1_assist( $world ), 'sí' );
				v1_check( 'approved' === $ok['status'] && 1 === $world->events( 'aprobada' ), 'doubtful: «' . $text . '» y luego un sí limpio aprueba una vez' );
				$sig[] = $world->signature();
			}
			// Sin propuesta entregada o sin cotización.
			$bare = new V1World();
			$bare->seed( array( array( 1, 1 ) ) );
			$out = v1_turn( $bare, v1_assist( $bare ), '¿Sí?' );
			v1_check( 'clarify' === $out['status'] && 'no_context' === $out['reason'] && 0 === $bare->events( 'aprobada' ), 'doubtful: sin propuesta pide aclarar' );
			$none = new V1World();
			$out  = v1_turn( $none, v1_assist( $none ), '¿Sí?' );
			v1_check( 'not_applicable' === $out['status'] && array() === $none->messages, 'doubtful: sin cotización no es asunto de la venta' );
			// La duda de una clienta que ya aprobó no escribe nada.
			$done = v1_pending();
			v1_turn( $done, v1_assist( $done ), 'sí' );
			$done->reopen();
			$count = count( $done->messages );
			$out   = v1_turn( $done, v1_assist( $done ), '¿Sí?' );
			v1_check( 'not_applicable' === $out['status'] && $count === count( $done->messages ) && 1 === $done->events( 'aprobada' ), 'doubtful: tras aprobar, una duda no escribe' );
			return implode( '/', $sig ) . '/' . $bare->signature() . '/' . $done->signature();
		},
		// Corpus de frases: qué cuenta como aceptación, qué como duda y qué como negación.
		'corpus'       => static function (): string {
			$yes = array( 'Sí', 'sí', 'SI', 'Sí.', 'sí!', 'Dale', 'dale, listo', 'Listo!', 'de una', 'claro', 'Sí 👍', 'Sí ✅', 'Ok 👍🏽', 'Sí 🙌', 'okay', 'Perfecto, gracias', 'Sí, por favor', 'confirmo', 'Vale 😊' );
			foreach ( $yes as $text ) {
				v1_check( ConfirmSelection::affirms( $text ) && ! ConfirmSelection::doubtful( $text ), 'corpus: «' . $text . '» es una aceptación' );
			}
			$doubt = array( '¿Sí?', 'Dale?', 'Sí 👎', 'Sí ❌', '¿Dale?', 'ok?', 'Listo ❌', 'Sí 😡', 'si??', '¿listo?', 'Sí 🤔', 'Sí 💩' );
			foreach ( $doubt as $text ) {
				v1_check( ! ConfirmSelection::affirms( $text ) && ConfirmSelection::doubtful( $text ), 'corpus: «' . $text . '» es una duda' );
			}
			$other = array( 'no', 'No, quiero quitar el tónico', 'sí pero más barato', 'sí y manda el link', 'quiero el link', '', '👍', 'sí ' . str_repeat( 'a', 60 ), 'ok ok ok ok ok ok ok ok ok ok ok ok ok ok ok ok ok', 'sí, pero antes dime el envío' );
			foreach ( $other as $text ) {
				v1_check( ! ConfirmSelection::affirms( $text ) && ! ConfirmSelection::doubtful( $text ), 'corpus: «' . $text . '» no es ni aceptación ni duda' );
			}
			$no = array( 'No', 'no gracias', 'No, quiero quitar el tónico', 'no quiero comprar el aceite', 'ya no quiero la crema', 'mejor sin el tónico', 'espera, cambia la cantidad', 'cancela eso', 'aún no', 'nunca', 'olvida el tónico' );
			foreach ( $no as $text ) {
				v1_check( ConfirmSelection::rejects( $text ), 'corpus: «' . $text . '» es una negación' );
			}
			foreach ( array( 'Sí', 'dale, listo', 'Sí 👍', 'ok', 'Perfecto, gracias', 'quiero comprar la crema', 'me llevo la crema y el tónico' ) as $text ) {
				v1_check( ! ConfirmSelection::rejects( $text ), 'corpus: «' . $text . '» no es una negación' );
			}
			return 'corpus';
		},
		// Tras «No, quiero quitar el tónico» un sí aislado no revive la propuesta; la nueva propuesta sí vale, una vez.
		'rejected'     => static function (): string {
			$world  = v1_pending();
			$assist = v1_assist( $world );
			$world->customer( 'No, quiero quitar el tónico' );
			$world->customer( 'sí' );
			$late = v1_turn( $world, $assist, 'sí' );
			v1_check( 'clarify' === $late['status'] && 'no_context' === $late['reason'] && 0 === $world->events( 'aprobada' ), 'rejected: un sí aislado no revive la propuesta' );
			// Con la corrección entendida, la propuesta nueva sí queda vigente.
			$world->customer( 'sin el tónico' );
			$new = v1_turn( $world, $assist, 'sin el tónico', array( 'remove' => array( 'l2' ) ) );
			v1_check( 'proposed' === $new['status'] && 1 === count( $world->cart->lines ) && 2 === $world->cart->version, 'rejected: la corrección propone la selección nueva' );
			$world->deliver();
			$world->customer( 'sí' );
			$ok = v1_turn( $world, $assist, 'sí' );
			v1_check( 'approved' === $ok['status'] && 1 === $world->events( 'aprobada' ) && 1 === $world->quotes, 'rejected: el sí a la propuesta nueva aprueba una vez' );
			// El sí repetido: responde una vez que ya quedó aprobado y después calla.
			$world->reopen();
			$bots = count( $world->bodies( 'bot' ) );
			$one  = v1_turn( $world, $assist, 'sí' );
			v1_check( 'duplicate' === $one['status'] && 'already_approved' === $one['reason'] && 'sent' === $one['delivery'], 'rejected: el sí repetido responde' );
			$reply = $world->bodies( 'bot' );
			v1_check( $bots + 1 === count( $reply ) && str_contains( $reply[ count( $reply ) - 1 ], 'ya quedó aprobada' ), 'rejected: dice que ya quedó aprobado' );
			$after = $world->signature();
			$two   = v1_turn( $world, $assist, 'dale' );
			v1_check( 'duplicate' === $two['status'] && 'none' === $two['delivery'] && $after === $world->signature(), 'rejected: la tercera vez no escribe nada' );
			v1_check( 1 === $world->events( 'aprobada' ) && 1 === $world->quotes, 'rejected: una aprobación y una sola cotización nueva' );
			return $world->signature();
		},
		// La confirmación se liga a la cotización y su versión: otra versión no se aprueba.
		'version'      => static function (): string {
			$world = v1_pending();
			$world->seed( array( array( 1, 2 ), array( 2, 1 ) ), 2 );
			$out = v1_turn( $world, v1_assist( $world ), 'sí' );
			v1_check( 'clarify' === $out['status'] && 'version_changed' === $out['reason'] && 0 === $world->events( 'aprobada' ), 'version: un sí a la versión anterior se aclara' );
			$other = v1_pending();
			$other->cart = new Cart( 'cart-otra', 'thread', 1, $other->cart->lines );
			$out         = v1_turn( $other, v1_assist( $other ), 'sí' );
			v1_check( 'clarify' === $out['status'] && 'version_changed' === $out['reason'] && 0 === $other->events( 'aprobada' ), 'version: un sí a otra cotización se aclara' );
			// Una propuesta vencida no vale.
			$old = v1_pending();
			$old->time = $old->time->modify( '+' . ( ConfirmSelection::MAX_AGE + 1 ) . ' seconds' );
			$out       = v1_turn( $old, v1_assist( $old ), 'sí' );
			v1_check( 'clarify' === $out['status'] && 'no_context' === $out['reason'] && 0 === $old->events( 'aprobada' ), 'version: una propuesta vencida no se aprueba' );
			return $world->signature() . '/' . $other->signature() . '/' . $old->signature();
		},
		// La plantilla de compra dice «te paso con una asesora»: la intención de compra nunca es automática (no está en
		// `AutonomyPolicy::ALLOWED`, ni siquiera con un nivel fijo), así que el texto no sale a la clienta y el hilo
		// pasa de verdad a una asesora con la sugerencia interna.
		'buy_handoff'  => static function (): string {
			$world = new V1World();
			$buy   = v1_process( $world, Intent::Buy, null );
			$out   = v1_arrive( $world, $buy, 'quiero el link de compra' );
			v1_check( 'suggested' === $out, 'buy_handoff: el turno termina como sugerencia (' . $out . ')' );
			v1_check( ConversationState::Waiting === $world->thread_state->state && 'assistant_suggestion' === $world->thread_state->reason && 1 === $world->notices, 'buy_handoff: el hilo queda con una asesora y se avisa al equipo' );
			v1_check( array() === $world->bodies( 'bot' ) && 1 === $world->events( 'Sugerencia: ' ), 'buy_handoff: ningún texto sale a la clienta; queda la sugerencia interna' );
			return $world->signature();
		},
		// Con la plantilla compilada sin la sección nueva, el sí repetido sigue siendo silencioso, no un fallo.
		'old_template' => static function (): string {
			$world  = v1_pending();
			$assist = v1_assist( $world, new V1Copy( 'duplicate' ) );
			v1_turn( $world, $assist, 'sí' );
			$world->reopen();
			$before = $world->signature();
			$out    = v1_turn( $world, $assist, 'sí' );
			v1_check( 'duplicate' === $out['status'] && 'none' === $out['delivery'] && $before === $world->signature(), 'old_template: sin la sección, el sí repetido no escribe' );
			return $world->signature();
		},
		// Con autonomía de sugerencia, nada de esto sale a la clienta.
		'suggest'      => static function (): string {
			$world        = new V1World();
			$world->level = AutonomyLevel::Suggest;
			$out          = v1_turn( $world, v1_assist( $world ), 'quiero comprar la crema', v1_seed() );
			v1_check( 'proposed' === $out['status'] && 'suggested' === $out['delivery'] && 1 === $world->quotes, 'suggest: la propuesta queda como sugerencia' );
			v1_check( array() === $world->bodies( 'bot' ) && 0 === $world->events( 'Propuesta de selección' ) && ConversationState::Waiting === $world->thread_state->state, 'suggest: nada sale a la clienta, sin marca de propuesta y con la asesora' );
			return $world->signature();
		},
	);
}

try {
	$scenarios = v1_scenarios();
	$first     = array();
	foreach ( $scenarios as $label => $run ) {
		$first[ $label ] = $run();
	}
	foreach ( array_reverse( $scenarios, true ) as $label => $run ) {
		v1_check( $first[ $label ] === $run(), 'repetición sin residuos: ' . $label );
	}
	foreach ( $scenarios as $label => $run ) {
		v1_check( $first[ $label ] === $run(), 'repetición directa: ' . $label );
	}
	echo 'VENTA01 OK: ' . count( $scenarios ) . " escenarios, directo, invertido y repetido.\n";
	exit( 0 );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'VENTA01 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	exit( 1 );
}
