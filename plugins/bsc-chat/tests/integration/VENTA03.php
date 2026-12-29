<?php
/**
 * Cotizar varias líneas, variantes y cantidades (VENTA03).
 *
 * Recorre el `ProcessTurn` real con `LocalRules`, `SimulatedAssistant` (clasificador y redactor), `ComposeReply` con las herramientas
 * reales y el guardia real, `AssistCheckout`, `ConfirmSelection`, `QuoteCart` y `BuildSelection`, sobre un mundo transaccional en
 * memoria que deshace lo escrito si la operación falla. El catálogo, los precios y las existencias salen de la tienda ficticia de SIM08
 * (`SeedShop`, semilla 42, tamaño `min`, que es la de `tests/fixtures/simulation/seed-42.json`), con dobles de lectura para ocultar un
 * producto, cambiar un precio o agotar una variante. Sin red, sin pagos y sin datos reales. Cada escenario crea su mundo: la lista corre
 * directa, invertida y repetida.
 *
 * Cubre: «dos limpiadores y un tónico» conserva las dos líneas y pregunta la variante antes de cotizar; la selección completa cotiza dos
 * líneas, tres unidades y una suma exacta calculada por el servidor; «un protector solar suave y dos espumas calmantes» pide la variante
 * que falta; sin existencias suficientes o con una variante agotada no se omite ni se cambia de producto; cantidad cero, negativa o enorme;
 * líneas duplicadas (se suman en un mensaje y manda la última en una ráfaga); producto oculto o que deja de ser público entre la búsqueda y
 * la lectura exacta; precio cambiado entre la propuesta y el «sí»; editar la cantidad o un cambio en ráfaga invalidan lo propuesto o
 * aprobado antes; preguntar nunca reserva existencias; y una interrupción se reintenta sin efectos duplicados.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Actions\CheckStock;
use BSC\Chat\Application\Actions\ExplainShipping;
use BSC\Chat\Application\Assistant\ActionRegistry;
use BSC\Chat\Application\Assistant\AutonomyPolicy;
use BSC\Chat\Application\Assistant\ComposeReply;
use BSC\Chat\Application\Assistant\EscapeHatch;
use BSC\Chat\Application\Assistant\GuardBudget;
use BSC\Chat\Application\Assistant\ProcessTurn;
use BSC\Chat\Application\Assistant\Tools\CatalogTool;
use BSC\Chat\Application\Assistant\Tools\KnowledgeTool;
use BSC\Chat\Application\Assistant\Tools\ShippingTool;
use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Application\Knowledge\FindAnswer;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\AssistCheckout;
use BSC\Chat\Application\Sales\BuildSelection;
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
use BSC\Chat\Domain\Knowledge\Entry;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\HistoryContext;
use BSC\Chat\Infrastructure\AI\LocalRules;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Infrastructure\AI\SimulatedAssistant;
use BSC\Chat\Infrastructure\Simulation\SeedShop;
use BSC\Chat\Ports\CartStore;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Ports\KnowledgeStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Ports\UsageStore;
use BSC\Chat\Domain\Sales\RoutineQuestion;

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

function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

/** Falla sin imprimir datos de la clienta. */
function v3_check( bool $ok, string $reason ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $reason );
	}
}

/** Pesos con el formato de la tienda. */
function v3_money( int $pesos ): string {
	return '$' . number_format( $pesos, 0, ',', '.' );
}

/** Compositor de la venta: lee los `.md` reales. */
final class V3Copy implements ReplyComposer {
	public function render( string $template, array $variables = array() ): string {
		if ( ! in_array( $template, array( 'confirm-selection', 'handoff' ), true ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/' . $template . '.md' );
		foreach ( $variables as $name => $value ) {
			$text = str_replace( '{{' . $name . '}}', (string) $value, $text );
		}
		return $text;
	}
}

/** Reservas de uso en memoria. */
final class V3Usage implements UsageStore {
	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool {
		return true;
	}
	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {}
}

/** Almacén de conocimiento vacío. */
final class V3Knowledge implements KnowledgeStore {
	public function insert( Entry $entry ): int { throw new LogicException(); }
	public function delete_draft( int $team, int $id, int $version ): void { throw new LogicException(); }
	public function unlink_gaps( int $team, int $entry_id ): void { throw new LogicException(); }
	public function purge_gaps( int $before, int $limit ): int { throw new LogicException(); }
	public function update( Entry $entry ): void { throw new LogicException(); }
	public function find( int $team, int $id ): ?Entry { throw new LogicException(); }
	public function entries( int $team, ?string $topic, ?string $stage, int $now, int $after, int $limit ): array { throw new LogicException(); }
	public function live( int $team, int $now ): array { return array(); }
	public function record_gap( int $team, string $key, string $sample, string $topic, int $now ): void {}
	public function gaps( int $team, string $state, int $offset, int $limit ): array { throw new LogicException(); }
	public function gap( int $team, int $id ): ?array { throw new LogicException(); }
	public function close_gap( int $team, int $id, string $state, int $entry_id, int $actor, int $now ): bool { throw new LogicException(); }
}

/**
 * Mundo en memoria: hilo, cotización, catálogo de la tienda ficticia, reloj y contadores, con transacción que se deshace.
 *
 * La oferta de cada variante sale de `SeedShop`: producto `pNN` es el id NN, el SKU es la clave de variante, el precio es `price_cop` y las
 * existencias son `stock_now` (menos de uno es agotado).
 */
final class V3World implements CartStore, Catalog, ConversationStore, UnitOfWork, Clock {
	public Conversation $thread_state;
	public ?Cart $cart        = null;
	public DateTimeImmutable $time;
	public AutonomyLevel $level = AutonomyLevel::Drafted;
	/** @var list<Message> */
	public array $messages = array();
	/** @var array<string,array{pid:int,name:string,size:string,price:int}> */
	public array $variants = array();
	/** @var array<string,int> */
	public array $stock = array();
	/** @var array<string,int> */
	public array $stock_start = array();
	/** @var array<string,bool> Productos que no son públicos (no salen en la búsqueda ni en la lectura exacta). */
	public array $hidden = array();
	/** @var array<string,bool> Productos que la búsqueda aún ve pero la lectura exacta ya no (se ocultaron entre ambas). */
	public array $race = array();
	public int $quotes   = 0;
	public int $notices  = 0;
	public int $sends    = 0;
	public bool $fail_send = false;
	private int $ids     = 0;

	/** @param array<string,mixed> $data Datos de `SeedShop`. */
	public function __construct( array $data ) {
		$this->time         = new DateTimeImmutable( '2026-12-21T14:00:00Z' );
		$this->thread_state = new Conversation( 'thread', 'identity', 1, ConversationState::Bot, null, 5, 1, 0 );
		foreach ( $data['products'] as $product ) {
			foreach ( $product['variants'] as $variant ) {
				$this->variants[ $variant['sku'] ] = array(
					'pid'   => (int) substr( $product['id'], 1 ),
					'name'  => $product['name'],
					'size'  => $variant['size'],
					'price' => $variant['price_cop'],
				);
				$this->stock[ $variant['sku'] ]    = $variant['stock_now'];
			}
		}
		$this->stock_start = $this->stock;
	}

	public function now(): DateTimeImmutable {
		return $this->time;
	}

	public function new_id(): string {
		return 'cart-' . ( ++$this->ids );
	}

	/** Oferta de una variante tal como la leería el catálogo, sin mirar si es pública. */
	private function offer( string $sku ): ProductOffer {
		$row = $this->variants[ $sku ];
		return new ProductOffer( $row['pid'], null, $sku, 'bodega', $this->stock[ $sku ] > 0, new Money( $row['price'] * 100, 'COP' ), $row['name'] . ' ' . $row['size'], 'https://example.test/p/' . $row['pid'], false );
	}

	/** SKU de una oferta de la tienda, o nulo. */
	private function sku_of( int $product_id, ?string $variant_key ): ?string {
		return null !== $variant_key && isset( $this->variants[ $variant_key ] ) && $this->variants[ $variant_key ]['pid'] === $product_id ? $variant_key : null;
	}

	/** Lectura exacta: solo lo público, con existencias y con el precio de este momento. */
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		$sku = $this->sku_of( $product_id, $variant_key );
		if ( null !== $variation_id || null === $sku || isset( $this->hidden[ $sku ] ) || isset( $this->race[ $sku ] ) || $this->stock[ $sku ] < 1 ) {
			return null;
		}
		return $this->offer( $sku );
	}

	/**
	 * Búsqueda por nombre, SKU y tamaño, igual que `BscCatalog::search_with_availability`: incluye lo agotado para mostrarlo.
	 *
	 * @return list<ProductOffer>
	 */
	public function search( string $query ): array {
		$needle = RoutineQuestion::fold( $query );
		$found  = array();
		foreach ( array_keys( $this->variants ) as $sku ) {
			if ( isset( $this->hidden[ $sku ] ) ) {
				continue;
			}
			$offer = $this->offer( $sku );
			if ( str_contains( RoutineQuestion::fold( $offer->label . ' ' . $sku ), $needle ) ) {
				$found[] = $offer;
			}
		}
		return $found;
	}

	public function can_fulfill( ProductOffer $offer, int $quantity ): bool {
		return null !== $offer->variant_key && ( $this->stock[ $offer->variant_key ] ?? 0 ) >= $quantity;
	}

	/** Mensaje de la clienta. */
	public function customer( string $text ): void {
		$this->append( 'thread', 1, new Message( $this->thread_state->sequence_no + 1, 'customer', 'text', $text, Delivery::Received ), $this->thread_state->version );
	}

	/** El canal acepta los mensajes del asistente que seguían pendientes. */
	public function deliver(): void {
		foreach ( $this->messages as $i => $m ) {
			if ( 'bot' === $m->author && Delivery::Pending === $m->delivery ) {
				$this->messages[ $i ] = new Message( $m->sequence_no, $m->author, $m->kind, $m->body, Delivery::Sent, $m->actor_id );
			}
		}
	}

	/** El hilo vuelve a estar atendido por el asistente. */
	public function reopen(): void {
		$t                  = $this->thread_state;
		$this->thread_state = new Conversation( $t->id, $t->identity_id, $t->team_id, ConversationState::Bot, null, $t->version + 1, $t->generation + 1, $t->sequence_no );
	}

	/** @return list<string> */
	public function bodies( string $author ): array {
		$out = array();
		foreach ( $this->messages as $message ) {
			if ( $author === $message->author ) {
				$out[] = $message->body;
			}
		}
		return $out;
	}

	/**
	 * Lo que el asistente respondió o sugirió, en orden: los mensajes salientes y las sugerencias internas para la asesora.
	 *
	 * @return list<string>
	 */
	public function replies(): array {
		$out = array();
		foreach ( $this->messages as $message ) {
			if ( 'bot' === $message->author ) {
				$out[] = $message->body;
			} elseif ( 'system' === $message->author && str_starts_with( $message->body, 'Sugerencia:' ) ) {
				$out[] = trim( substr( $message->body, strlen( 'Sugerencia:' ) ) );
			}
		}
		return $out;
	}

	/** Último texto del asistente, enviado o sugerido. */
	public function last_bot(): string {
		$replies = $this->replies();
		return array() === $replies ? '' : $replies[ count( $replies ) - 1 ];
	}

	/** Eventos internos que contienen el texto. */
	public function events( string $needle ): int {
		return count( array_filter( $this->bodies( 'system' ), static fn( string $b ): bool => str_contains( $b, $needle ) ) );
	}

	/** Contenido de la bolsa para comparar antes y después. */
	public function bag(): string {
		return null === $this->cart ? '-' : $this->cart->id . ':' . $this->cart->version . ':' . implode( ',', array_map( static fn( CartLine $l ): string => $l->offer->product_id . '/' . $l->offer->variant_key . 'x' . $l->quantity . '@' . $l->offer->price->cents, $this->cart->lines ) );
	}

	/** Firma estable del mundo para comparar repeticiones. */
	public function signature(): string {
		return implode( '|', array( $this->thread_state->state->value, (string) $this->thread_state->reason, $this->thread_state->version, count( $this->messages ), $this->quotes, $this->notices, $this->sends, $this->bag(), md5( implode( "\n", array_map( static fn( Message $m ): string => $m->author . ':' . $m->body, $this->messages ) ) ) ) );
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

/** @return array<string,mixed> Datos de la tienda ficticia: la fixture de la semilla 42, que SIM08 comprueba contra `SeedShop::generate`. */
function v3_data(): array {
	static $data = null;
	if ( null === $data ) {
		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/simulation/seed-42.json' ), true, 512, JSON_THROW_ON_ERROR );
		$data    = $fixture['min']['data'];
		$built   = SeedShop::generate( (int) $fixture['seed'], new DateTimeImmutable( (string) $fixture['start'] ), (string) $fixture['timezone'], 'min' );
		v3_check( SeedShop::encode( $built['products'] ) === SeedShop::encode( $data['products'] ), 'la fixture de la semilla 42 es la que genera SeedShop' );
	}
	return $data;
}

/** El generador de selecciones con las lecturas del mundo, igual que `Module::simulated_quote`. */
function v3_builder( V3World $world ): BuildSelection {
	return new BuildSelection(
		$world,
		static function ( string $query ) use ( $world ): array {
			$offers = $world->search( $query );
			return array() === $offers ? $world->search( SimulatedAssistant::catalog_alias( $query ) ) : $offers;
		},
		static fn( ProductOffer $offer, int $quantity ): bool => $world->can_fulfill( $offer, $quantity )
	);
}

/** El proceso de turno real con el asistente simulado, sus herramientas reales y los cierres del módulo. */
function v3_process( V3World $world ): ProcessTurn {
	$copy    = new V3Copy();
	$replies = new MarkdownReplies( require __DIR__ . '/../../generated/copy.php' );
	$guard   = new GroundingGuard();
	$builder = v3_builder( $world );
	$fill    = static fn( ProductOffer $offer, int $quantity ): bool => $world->can_fulfill( $offer, $quantity );
	$hatch   = new EscapeHatch( $world, $world, $world, $copy, static fn(): ?array => null, static fn(): mixed => null, static function (): void {}, static function (): void {} );
	$assist  = new AssistCheckout(
		new ConfirmSelection( $world, $world, $world, $world, $fill, static fn( string $text ): bool => $hatch->is_request( $text ) ),
		new QuoteCart( $world, $world, $fill, $world->new_id( ... ) ),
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
			if ( $world->fail_send ) {
				$world->fail_send = false;
				throw new RuntimeException( 'interrupted' );
			}
			++$world->sends;
		}
	);
	$stock    = new CheckStock(
		static function ( string $query ) use ( $world ): array {
			$offers = $world->search( $query );
			return array() === $offers ? $world->search( SimulatedAssistant::catalog_alias( $query ) ) : $offers;
		},
		$replies
	);
	$policy   = array(
		'source'      => 'https://example.invalid/envios',
		'reviewed_by' => 'equipo',
		'reviewed_at' => '2026-12-21',
		'starts_on'   => '2026-12-21',
		'ends_on'     => '2026-12-22',
		'text'        => 'Envío a Bogotá: $10.000 COP. Al resto del país: $18.000 COP. Envío gratis en compras desde $300.000 COP.',
	);
	$registry = new ToolRegistry(
		new CatalogTool( $stock ),
		new KnowledgeTool( new FindAnswer( new V3Knowledge(), $world, new HistoryContext() ), 1 ),
		new ShippingTool( new ExplainShipping( $replies, $policy, new DateTimeImmutable( '2026-12-21' ) ), $replies )
	);
	$compose  = new ComposeReply(
		new SimulatedAssistant(),
		$registry,
		static fn( string $text, array $results, string $context ): array => $guard->check( $text, $results, $context ),
		$replies,
		new V3Usage(),
		$world,
		new GuardBudget( 5000000, 1000000, 10000, 270000, 1100000, 3, new DateTimeZone( 'America/Bogota' ) ),
		new HistoryContext(),
		'simulated',
		'sim-1'
	);
	$rules      = new LocalRules();
	$simulated  = new SimulatedAssistant();
	return new ProcessTurn(
		$world,
		$world,
		$world,
		new HistoryContext(),
		new ActionRegistry(
			array(
				Intent::Other->value   => static fn( SafeContext $c, Conversation $t ): string => 'Puedo ayudarte con productos y compras de BSC.',
				Intent::Decline->value => static fn( SafeContext $c, Conversation $t ): string => 'Entendido, gracias por consultar con BSC.',
				Intent::Greet->value   => static fn( SafeContext $c, Conversation $t ): string => 'Hola, ¿en qué te ayudo?',
				Intent::Stock->value   => static fn( SafeContext $c, Conversation $t ): string => 'Claro, ¿qué producto buscas?',
				Intent::Buy->value     => static fn( SafeContext $c, Conversation $t ): string => 'Te paso con una asesora para continuar la compra.',
			)
		),
		static fn( SafeContext $c ): ?Intent => $rules->classify( $c ),
		static fn(): IntentClassifier => $simulated,
		static fn(): bool => true,
		static function () use ( $world ): void {
			++$world->sends;
		},
		static function () use ( $world ): void {
			++$world->notices;
		},
		static function (): void {},
		AutonomyPolicy::fixed( AutonomyLevel::Drafted ),
		static fn(): string => 'web',
		$hatch,
		null,
		null,
		$compose,
		null,
		null,
		$assist,
		static fn( string $thread ): bool => null !== $world->cart,
		// La misma propuesta que `Module::simulated_quote`: el cambio de la cotización viva o las líneas de una compra nueva.
		static fn( Conversation $t, string $text ): mixed => $builder->proposal( $world->cart, $text, 'buy' === SimulatedAssistant::topic( $text ) )
	);
}

/** Un mensaje de la clienta recién llegado y procesado con la revisión de ese momento; el canal acepta después lo que salió. */
function v3_say( V3World $world, ProcessTurn $turn, string $text ): string {
	// La compra nunca sale sola: una sugerencia o un traspaso dejan el hilo con una asesora, que lo devuelve al asistente antes del siguiente mensaje.
	if ( ConversationState::Bot !== $world->thread_state->state ) {
		$world->reopen();
	}
	$world->customer( $text );
	$t   = $world->thread_state;
	$out = $turn->handle( $t->id, $t->team_id, $t->generation, $t->version, $text );
	$world->deliver();
	return $out;
}

/** Nada reservó existencias: preguntar y cotizar solo leen. */
function v3_untouched( V3World $world ): void {
	v3_check( $world->stock === $world->stock_start, 'preguntar o cotizar nunca reserva existencias' );
}

/** Aceite 100 ml (p01), tónico 150 ml (p07), protector 50 ml (p02) y espuma 120 ml (p05): variantes explícitas de la tienda ficticia. */
const V3_ACEITE = 'Dos aceites limpiadores de centella 100 ml';
const V3_TONICO = 'un tónico de artemisa 150 ml';

/** @return array<string,callable():string> */
function v3_scenarios(): array {
	$data = v3_data();
	return array(
		// El texto solo aporta cantidades y nombres: se lee igual que lo entiende la clienta.
		'parse'       => static function (): string {
			$lines = BuildSelection::requests( 'Dos limpiadores y un tónico' );
			v3_check( 2 === count( $lines ) && 2 === $lines[0]['quantity'] && 'limpiador' === $lines[0]['singular'] && 1 === $lines[1]['quantity'] && 'tonico' === $lines[1]['singular'], 'parse: dos líneas, cantidades y nombres en singular' );
			v3_check( BuildSelection::is_bare_order( 'Dos limpiadores y un tónico' ) && 'buy' === SimulatedAssistant::topic( 'Dos limpiadores y un tónico' ), 'parse: una lista de cantidades es un pedido' );
			v3_check( ! BuildSelection::is_bare_order( '¿Cuánto cuestan dos limpiadores?' ) && ! BuildSelection::is_bare_order( 'quiero comprar el tónico' ) && ! BuildSelection::is_bare_order( 'sí' ) && ! BuildSelection::is_bare_order( 'dos pedidos' ) && ! BuildSelection::is_bare_order( 'un momento' ) && ! BuildSelection::is_bare_order( 'una duda' ), 'parse: una pregunta o un «sí» no son un pedido' );
			v3_check( 'unknown' === SimulatedAssistant::topic( 'gracias' ) && 'order' === SimulatedAssistant::topic( 'dos pedidos' ), 'parse: el resto de temas no cambia' );
			$quantities = array(
				'cero tónicos'      => 0,
				'-2 tónicos'        => -2,
				'999999 tónicos'    => 999999,
				'2x tónico'         => 2,
				'veinte tónicos'    => 20,
				'tres tónicos'      => 3,
				'el tónico'         => null,
				'una crema y el aceite' => 1,
			);
			foreach ( $quantities as $text => $expected ) {
				$read = BuildSelection::requests( $text );
				v3_check( array() !== $read && $expected === $read[0]['quantity'], 'parse: cantidad de «' . $text . '»' );
			}
			v3_check( 2 === count( BuildSelection::requests( 'una crema y el aceite' ) ) && 1 === count( BuildSelection::requests( "sí\nmejor tres tónicos" ) ), 'parse: un «sí» suelto de una ráfaga no es una línea' );
			v3_check( array() === BuildSelection::requests( '' ) && array() === BuildSelection::requests( str_repeat( 'a', 700 ) ), 'parse: vacío o enorme no se lee' );
			$world = new V3World( v3_data() );
			$build = v3_builder( $world );
			v3_check( 'none' === $build->build( 'no quiero comprar dos aceites limpiadores de centella 100 ml' )['status'], 'parse: una negación no arma selección' );
			v3_check( 'none' === $build->build( 'dos aceites limpiadores de centella 100 ml, estoy embarazada' )['status'], 'parse: el riesgo de salud no arma selección' );
			return 'parse';
		},
		// «Dos limpiadores y un tónico»: ambas líneas se conservan y la variante sin especificar se pregunta antes de cotizar.
		'ambiguous'   => static function (): string {
			$world = new V3World( v3_data() );
			$turn  = v3_process( $world );
			$out   = v3_say( $world, $turn, 'Dos limpiadores y un tónico' );
			$reply = $world->last_bot();
			v3_check( 'suggested' === $out && 0 === $world->quotes && null === $world->cart, 'ambiguous: pregunta antes de cotizar, sin cotización (' . $out . ')' );
			v3_check( str_contains( $reply, 'más de una presentación' ) && str_contains( $reply, 'primer producto' ) && str_contains( $reply, 'segundo producto' ), 'ambiguous: pregunta por las dos líneas' );
			foreach ( array( 'Aceite limpiador de centella 100 ml' => 61100, 'Espuma limpiadora de té verde 120 ml' => 63900, 'Tónico de artemisa 150 ml' => 79400, 'Tónico de artemisa 200 ml' => 107200 ) as $name => $pesos ) {
				v3_check( str_contains( $reply, $name . ' cuesta ' . v3_money( $pesos ) ), 'ambiguous: ofrece «' . $name . '» con el precio de la tienda' );
			}
			v3_check( ! str_contains( $reply, 'Total' ) && 1 === count( $world->replies() ), 'ambiguous: no calcula un total ni responde dos veces' );
			// Un «sí» sin propuesta no cotiza ni aprueba nada.
			$before = $world->quotes;
			v3_say( $world, $turn, 'sí' );
			v3_check( $before === $world->quotes && null === $world->cart && 0 === $world->events( 'aprobada' ), 'ambiguous: un «sí» no elige variante por la clienta' );
			v3_untouched( $world );
			return $world->signature();
		},
		// Con la variante elegida cotiza las dos líneas y tres unidades; la suma la calcula el servidor con los precios de hoy.
		'quote'       => static function (): string {
			$world = new V3World( v3_data() );
			$turn  = v3_process( $world );
			$text  = V3_ACEITE . ' y ' . V3_TONICO;
			$out   = v3_say( $world, $turn, $text );
			v3_check( 'pending' === $out && 1 === $world->quotes && null !== $world->cart && 0 === $world->notices, 'quote: abre la cotización (' . $out . ')' );
			$cart = $world->cart;
			v3_check( 2 === count( $cart->lines ) && 3 === array_sum( array_map( static fn( CartLine $l ): int => $l->quantity, $cart->lines ) ), 'quote: dos líneas y tres unidades' );
			v3_check( 'SIM-LUM-01-100ML' === $cart->lines[0]->offer->variant_key && 2 === $cart->lines[0]->quantity && 'SIM-LUM-07-150ML' === $cart->lines[1]->offer->variant_key && 1 === $cart->lines[1]->quantity, 'quote: la variante exacta de cada línea' );
			$expected = ( 2 * 61100 + 79400 ) * 100;
			$built    = v3_builder( $world )->build( $text );
			v3_check( $expected === $cart->subtotal()->cents && 'quote' === $built['status'] && $expected === $built['total_cents'] && 3 === $built['units'], 'quote: suma exacta ' . v3_money( intdiv( $expected, 100 ) ) . ' calculada por el servidor' );
			$reply = $world->last_bot();
			v3_check( str_contains( $reply, '2 unidades de Aceite limpiador de centella 100 ml a $61.100 cada una' ) && str_contains( $reply, '1 unidad de Tónico de artemisa 150 ml a $79.400 cada una' ), 'quote: el texto lista cantidad y precio de cada línea' );
			v3_check( str_contains( $reply, 'El total es $201.600.' ) && str_contains( $reply, 'El envío se calcula aparte.' ), 'quote: el texto muestra el total exacto del servidor y aclara el envío' );
			// «Sí» aprueba esa versión y pasa a una asesora; repetir no duplica.
			v3_say( $world, $turn, 'sí' );
			v3_check( 1 === $world->events( 'Selección aprobada por la clienta · cotización cart-1 v1' ) && 1 === $world->notices && 1 === $world->quotes, 'quote: el «sí» aprueba la versión propuesta' );
			$before = $world->signature();
			$world->customer( 'sí' );
			$t = $world->thread_state;
			$turn->handle( $t->id, $t->team_id, $t->generation, $t->version, 'sí' );
			v3_check( 1 === $world->events( 'Selección aprobada' ) && 1 === $world->quotes && 1 === $world->notices, 'quote: repetir el «sí» no duplica la aprobación' );
			unset( $before );
			v3_untouched( $world );
			return $world->signature();
		},
		// «Un protector solar suave y dos espumas calmantes»: pide la variante que falta; con las variantes dichas, dos líneas y tres unidades.
		'worded_lines' => static function (): string {
			$world = new V3World( v3_data() );
			$turn  = v3_process( $world );
			$out   = v3_say( $world, $turn, 'Quiero comprar protector solar suave y dos espumas calmantes' );
			$reply = $world->last_bot();
			v3_check( 'suggested' === $out && 0 === $world->quotes && null === $world->cart, 'worded_lines: pide aclarar sin cotizar (' . $out . ')' );
			v3_check( str_contains( $reply, 'Protector solar de arroz 50 ml' ) && str_contains( $reply, 'Espuma limpiadora de té verde 120 ml' ), 'worded_lines: conserva ambos productos' );
			v3_untouched( $world );
			return $world->signature();
		},
		'remove_correction' => static function (): string {
			$world = new V3World( v3_data() );
			$turn  = v3_process( $world );
			v3_say( $world, $turn, V3_ACEITE . ' y ' . V3_TONICO );
			foreach ( array( 'No quiero quitar el tónico', 'No, no quiero quitar el tónico', 'Nunca quiero quitar el tónico', 'No, quiero quitar el tónico y pagar', 'No quiero quitar el aceite' ) as $negative ) {
				v3_check( 'none' === v3_builder( $world )->edit( $world->cart, $negative )['status'], 'correction: rechaza «' . $negative . '»' );
			}
			$out = v3_say( $world, $turn, 'No, quiero quitar el tónico' );
			v3_check( 'pending' === $out && 'cart-1:2:1/SIM-LUM-01-100MLx2@6110000' === $world->bag(), 'correction: quita solo el tónico (' . $out . ')' );
			v3_check( 0 === $world->events( 'Selección aprobada' ) && 1 === $world->events( 'Propuesta de selección · cotización cart-1 v2' ), 'correction: v2 queda pendiente' );
			v3_say( $world, $turn, 'sí' );
			v3_check( 1 === $world->events( 'Selección aprobada por la clienta · cotización cart-1 v2' ) && 0 === $world->events( 'Selección aprobada por la clienta · cotización cart-1 v1' ), 'correction: el sí solo aprueba v2' );
			foreach ( array( 'No quiero quitar el tónico', 'No, no quiero quitar el tónico', 'Nunca quiero quitar el tónico' ) as $negative ) {
				$other = new V3World( v3_data() );
				$again = v3_process( $other );
				v3_say( $other, $again, V3_ACEITE . ' y ' . V3_TONICO );
				$bag = $other->bag();
				v3_say( $other, $again, $negative );
				v3_say( $other, $again, 'sí' );
				v3_check( $bag === $other->bag() && 1 === $other->quotes && 0 === $other->events( 'Selección aprobada' ), 'correction: negación no elimina ni aprueba «' . $negative . '»' );
			}
			return $world->signature();
		},
		'two_lines'   => static function (): string {
			$world = new V3World( v3_data() );
			$turn  = v3_process( $world );
			$out   = v3_say( $world, $turn, 'Un protector solar suave y dos espumas calmantes' );
			$reply = $world->last_bot();
			v3_check( 'suggested' === $out && 0 === $world->quotes && null === $world->cart && str_contains( $reply, 'más de una presentación' ), 'two_lines: pide la variante que falta (' . $out . ')' );
			v3_check( str_contains( $reply, 'Protector solar de arroz 50 ml cuesta $74.800' ) && str_contains( $reply, 'Protector solar de arroz 70 ml cuesta $97.300' ) && str_contains( $reply, 'Espuma limpiadora de té verde 120 ml cuesta $63.900' ), 'two_lines: ofrece las presentaciones de la tienda' );
			$out = v3_say( $world, $turn, 'Un protector solar de arroz 50 ml y dos espumas limpiadoras de té verde 120 ml' );
			v3_check( 'pending' === $out && 1 === $world->quotes && null !== $world->cart, 'two_lines: cotiza con las variantes dichas (' . $out . ')' );
			$cart = $world->cart;
			v3_check( 2 === count( $cart->lines ) && 3 === array_sum( array_map( static fn( CartLine $l ): int => $l->quantity, $cart->lines ) ), 'two_lines: dos líneas y tres unidades' );
			v3_check( ( 74800 + 2 * 63900 ) * 100 === $cart->subtotal()->cents, 'two_lines: suma exacta' );
			v3_untouched( $world );
			return $world->signature();
		},
		// Sin existencias suficientes o con la variante agotada no se omite una línea ni se cambia de producto.
		'stock'       => static function (): string {
			$world = new V3World( v3_data() );
			$build = v3_builder( $world );
			$text  = 'Un tónico de artemisa 150 ml y cuatro sérums de niacinamida 30 ml';
			$out   = $build->build( $text );
			v3_check( 'clarify' === $out['status'] && 'insufficient_stock' === $out['reason'] && 2 === count( $out['items'] ) && 'ok' === $out['items'][0]['status'] && 'insufficient_stock' === $out['items'][1]['status'], 'stock: la línea sin existencias frena toda la propuesta, sin omitirla' );
			$turn  = v3_process( $world );
			$reply = '';
			v3_say( $world, $turn, $text );
			$reply = $world->last_bot();
			v3_check( 0 === $world->quotes && null === $world->cart && str_contains( $reply, 'Tónico de artemisa 150 ml' ) && str_contains( $reply, 'Sérum de niacinamida 30 ml' ), 'stock: no cotiza una parte ni calla una línea' );
			v3_check( ! str_contains( $reply, 'Esencia' ) && ! str_contains( $reply, 'Ampolla' ) && ! str_contains( $reply, 'niacinamida 50 ml' ), 'stock: no ofrece otro producto en su lugar' );
			// Con las existencias justas sí cotiza: la cantidad es la que manda.
			$exact = $build->build( 'Un tónico de artemisa 150 ml y tres sérums de niacinamida 30 ml' );
			v3_check( 'quote' === $exact['status'] && 4 === $exact['units'], 'stock: con las existencias justas cotiza' );
			// Agotada: la única variante agotada no se cambia por otra.
			$sold = $build->build( 'Dos parches para imperfecciones de propóleo 24 un' );
			v3_check( 'unavailable' === $sold['reason'] && 'unavailable' === $sold['items'][0]['status'], 'stock: una variante agotada no se cotiza' );
			// Con otra variante disponible cerca, la clienta elige; el servidor no lo hace por ella.
			$near = $build->build( 'Dos parches para imperfecciones de propóleo' );
			v3_check( 'ambiguous_variant' === $near['reason'] && 'ambiguous_variant' === $near['items'][0]['status'] && 2 === count( $near['items'][0]['options'] ), 'stock: ni agotada ni disponible se elige sola' );
			$turn2 = v3_process( $world );
			v3_say( $world, $turn2, 'Dos parches para imperfecciones de propóleo 24 un' );
			v3_check( str_contains( $world->last_bot(), 'Parches para imperfecciones de propóleo 24 un está agotado' ) && 0 === $world->quotes && null === $world->cart, 'stock: lo agotado se dice y no se cotiza otra presentación en su lugar' );
			// Cambiar de marca: la misma frase no salta a otra marca cuando una está agotada.
			$brand = $build->build( 'Una mascarilla de tela de ácido hialurónico pack x5' );
			v3_check( 'clarify' === $brand['status'] && 'unavailable' === $brand['reason'], 'stock: no se cambia de variante por una agotada' );
			v3_untouched( $world );
			return $world->signature();
		},
		// Cantidad cero, negativa o enorme: se aclara; nunca se recorta ni se cotiza.
		'quantities'  => static function (): string {
			$world = new V3World( v3_data() );
			$build = v3_builder( $world );
			foreach ( array( 'Cero tónicos de artemisa 150 ml', '-2 tónicos de artemisa 150 ml', '999999 tónicos de artemisa 150 ml', 'Veintiuno tónicos de artemisa 150 ml' ) as $text ) {
				$out = $build->build( $text );
				v3_check( in_array( $out['status'], array( 'clarify', 'none' ), true ) && 'quote' !== $out['status'], 'quantities: «' . $text . '» no cotiza' );
			}
			foreach ( array( 'Cero tónicos de artemisa 150 ml', '-2 tónicos de artemisa 150 ml', '999999 tónicos de artemisa 150 ml' ) as $text ) {
				$out = $build->build( $text );
				v3_check( 'clarify' === $out['status'] && 'invalid_quantity' === $out['reason'], 'quantities: «' . $text . '» pide aclarar la cantidad' );
			}
			// Suma que excede el máximo por línea aunque cada parte sea válida.
			$sum = $build->build( 'Veinte aceites limpiadores de centella 200 ml y un aceite limpiador de centella 200 ml' );
			v3_check( 'clarify' === $sum['status'] && 'invalid_quantity' === $sum['reason'], 'quantities: la suma de duplicados respeta el máximo' );
			$max = $build->build( 'Veinte aceites limpiadores de centella 200 ml' );
			v3_check( 'quote' === $max['status'] && 20 === $max['units'], 'quantities: el máximo exacto sí cotiza' );
			$turn = v3_process( $world );
			// Una cantidad enorme no cotiza: queda como sugerencia o pasa a una asesora.
			foreach ( array( '500 tónicos de artemisa 150 ml', '999999 tónicos de artemisa 150 ml' ) as $huge ) {
				$other = new V3World( v3_data() );
				$out   = v3_say( $other, v3_process( $other ), $huge );
				v3_check( in_array( $out, array( 'handoff', 'suggested' ), true ) && 0 === $other->quotes && null === $other->cart, 'quantities: «' . $huge . '» no cotiza por el flujo real (' . $out . ')' );
			}
			// Cantidad cero: se responde una vez con lo que hay y se pide la cantidad; no cotiza.
			v3_say( $world, $turn, 'Cero tónicos de artemisa 150 ml' );
			v3_check( 0 === $world->quotes && null === $world->cart && 1 === count( $world->replies() ) && str_contains( $world->last_bot(), 'cantidades' ), 'quantities: cero pide la cantidad y no cotiza' );
			v3_untouched( $world );
			return $world->signature();
		},
		// Líneas duplicadas: se suman dentro de un mensaje y en una ráfaga manda la última cantidad; nunca dos líneas iguales.
		'duplicates'  => static function (): string {
			$world = new V3World( v3_data() );
			$build = v3_builder( $world );
			$one   = $build->build( 'Dos tónicos de artemisa 150 ml y un tónico de artemisa 150 ml' );
			v3_check( 'quote' === $one['status'] && 1 === count( $one['lines'] ) && 3 === $one['lines'][0]['quantity'] && 3 === $one['units'], 'duplicates: en un mensaje se suman en una sola línea' );
			$burst = $build->build( "Dos tónicos de artemisa 150 ml\nTres tónicos de artemisa 150 ml" );
			v3_check( 'quote' === $burst['status'] && 1 === count( $burst['lines'] ) && 3 === $burst['lines'][0]['quantity'], 'duplicates: en una ráfaga manda la última cantidad' );
			$turn = v3_process( $world );
			v3_say( $world, $turn, 'Dos tónicos de artemisa 150 ml y un tónico de artemisa 150 ml' );
			v3_check( 1 === $world->quotes && 1 === count( $world->cart->lines ) && 3 === $world->cart->lines[0]->quantity, 'duplicates: por el flujo real queda una línea de tres' );
			v3_untouched( $world );
			return $world->signature();
		},
		// Producto oculto o en borrador: ni se busca ni se cotiza; si deja de ser público entre la búsqueda y la lectura exacta, se aclara.
		'hidden'      => static function (): string {
			$world                             = new V3World( v3_data() );
			$world->hidden['SIM-ZIN-11-10G']   = true;
			$build                             = v3_builder( $world );
			$text                              = 'Un bálsamo labial de miel 10 g y dos aceites limpiadores de centella 100 ml';
			$out                               = $build->build( $text );
			v3_check( 'clarify' === $out['status'] && 'not_found' === $out['reason'] && 'not_found' === $out['items'][0]['status'] && 'ok' === $out['items'][1]['status'], 'hidden: un producto oculto no se cotiza ni se calla' );
			// Ocultar una variante no cambia a la clienta a otra: si queda otra presentación se le pregunta.
			$world->hidden['SIM-LUM-07-150ML'] = true;
			$near                              = $build->build( 'Un tónico de artemisa 150 ml' );
			v3_check( 'clarify' === $near['status'] && 'ambiguous_variant' === $near['reason'], 'hidden: no se cambia de variante en silencio' );
			unset( $world->hidden['SIM-ZIN-11-10G'], $world->hidden['SIM-LUM-07-150ML'] );
			$world->race['SIM-ZIN-11-10G'] = true;
			$gone                          = $build->build( 'Un bálsamo labial de miel 10 g' );
			v3_check( 'clarify' === $gone['status'] && 'gone' === $gone['reason'], 'hidden: si se oculta entre la búsqueda y la lectura exacta, se aclara' );
			$turn = v3_process( $world );
			v3_say( $world, $turn, $text );
			v3_check( 0 === $world->quotes && null === $world->cart, 'hidden: por el flujo real no cotiza ni una parte' );
			v3_untouched( $world );
			return $world->signature();
		},
		// Precio cambiado entre la propuesta y el «sí»: no se aprueba el precio viejo; se propone otra vez con el de hoy.
		'price'       => static function (): string {
			$world = new V3World( v3_data() );
			$turn  = v3_process( $world );
			v3_say( $world, $turn, V3_ACEITE . ' y ' . V3_TONICO );
			v3_check( 1 === $world->quotes && ( 2 * 61100 + 79400 ) * 100 === $world->cart->subtotal()->cents, 'price: propuesta inicial' );
			$world->variants['SIM-LUM-07-150ML']['price'] = 85000;
			v3_say( $world, $turn, 'sí' );
			v3_check( 0 === $world->events( 'Selección aprobada' ) && 2 === $world->quotes && 2 === $world->cart->version, 'price: el «sí» no aprueba el precio viejo; vuelve a cotizar' );
			v3_check( ( 2 * 61100 + 85000 ) * 100 === $world->cart->subtotal()->cents && str_contains( $world->last_bot(), '$85.000' ) && str_contains( $world->last_bot(), 'precio' ) && str_contains( $world->last_bot(), 'El total es $207.200.' ), 'price: la nueva propuesta usa el precio y el total de hoy' );
			v3_say( $world, $turn, 'sí' );
			v3_check( 1 === $world->events( 'Selección aprobada por la clienta · cotización cart-1 v2' ) && 0 === $world->events( 'Selección aprobada por la clienta · cotización cart-1 v1' ), 'price: solo se aprueba la versión con el precio de hoy' );
			v3_untouched( $world );
			return $world->signature();
		},
		// Editar una cantidad invalida lo aprobado antes y un cambio en ráfaga invalida la propuesta anterior.
		'add'         => static function (): string {
			$world = new V3World( v3_data() );
			$turn = v3_process( $world );
			v3_check( BuildSelection::requested( 'Quisiera una cotización de ' . V3_ACEITE ), 'cotización por texto' );
			v3_check( ! BuildSelection::requested( 'No quiero comprar ' . V3_ACEITE ) && ! BuildSelection::requested( 'Quiero saber el precio' ), 'consulta sin acción' );
			v3_say( $world, $turn, V3_ACEITE );
			v3_say( $world, $turn, 'Agrega ' . V3_TONICO );
			v3_check( 2 === $world->quotes && 2 === count( $world->current( 'thread' )->lines ), 'agregar conserva las líneas existentes' );
			v3_say( $world, $turn, 'Agrega ' . V3_TONICO );
			v3_check( 3 === $world->quotes && 2 === $world->current( 'thread' )->lines[1]->quantity, 'agregar suma unidades' );
			v3_say( $world, $turn, 'Cotiza mi carrito' );
			v3_check( 3 === $world->quotes && 2 === $world->events( 'Propuesta de selección · cotización cart-1 v3' ), 'consultar el total vigente sin duplicar la cotización' );
			v3_say( $world, $turn, 'Confirmo la cotización' );
			v3_check( 1 === $world->events( 'Selección aprobada por la clienta · cotización cart-1 v3' ), 'aprobación de la última versión' );
			return $world->bag();
		},
		'edit'        => static function (): string {
			$world = new V3World( v3_data() );
			$turn  = v3_process( $world );
			v3_say( $world, $turn, V3_ACEITE . ' y ' . V3_TONICO );
			v3_say( $world, $turn, 'sí' );
			v3_check( 1 === $world->events( 'Selección aprobada por la clienta · cotización cart-1 v1' ), 'edit: la versión uno quedó aprobada' );
			$world->reopen();
			v3_say( $world, $turn, 'mejor tres aceites limpiadores de centella 100 ml' );
			v3_check( 2 === $world->quotes && 'cart-1:2:1/SIM-LUM-01-100MLx3@6110000,7/SIM-LUM-07-150MLx1@7940000' === $world->bag(), 'edit: editar la cantidad sube la versión y conserva la otra línea (' . $world->bag() . ')' );
			v3_check( 1 === $world->events( 'Propuesta de selección · cotización cart-1 v2' ) && str_contains( $world->last_bot(), '3 unidades de Aceite limpiador de centella 100 ml' ), 'edit: la nueva versión se propone antes de aprobar' );
			$state = ( new ConfirmSelection( $world, $world, $world, $world, static fn(): bool => true, static fn(): bool => false ) )->state( $world->thread_state );
			v3_check( null !== $state && 'proposed' === $state['kind'] && 2 === $state['version'] && $state['valid'], 'edit: lo último es una propuesta de la versión nueva, no la aprobación anterior' );
			v3_say( $world, $turn, 'sí' );
			v3_check( 1 === $world->events( 'Selección aprobada por la clienta · cotización cart-1 v2' ) && 1 === $world->events( 'Selección aprobada por la clienta · cotización cart-1 v1' ), 'edit: cada aprobación es de su versión' );
			// Quitar una línea.
			$other = new V3World( v3_data() );
			$again = v3_process( $other );
			v3_say( $other, $again, V3_ACEITE . ' y ' . V3_TONICO );
			v3_say( $other, $again, 'quita el tónico' );
			v3_check( 'cart-1:2:1/SIM-LUM-01-100MLx2@6110000' === $other->bag(), 'edit: quitar una línea sube la versión (' . $other->bag() . ')' );
			// Ráfaga: un «sí» y un cambio llegan juntos; manda el cambio y el «sí» no aprueba la versión vieja.
			$burst = new V3World( v3_data() );
			$third = v3_process( $burst );
			v3_say( $burst, $third, V3_ACEITE . ' y ' . V3_TONICO );
			v3_say( $burst, $third, "sí\nmejor tres tónicos de artemisa 150 ml" );
			v3_check( 0 === $burst->events( 'Selección aprobada' ) && 2 === $burst->quotes && 'cart-1:2:1/SIM-LUM-01-100MLx2@6110000,7/SIM-LUM-07-150MLx3@7940000' === $burst->bag(), 'edit: la ráfaga invalida la propuesta anterior (' . $burst->bag() . ')' );
			v3_say( $burst, $third, 'sí' );
			v3_check( 1 === $burst->events( 'Selección aprobada por la clienta · cotización cart-1 v2' ), 'edit: el «sí» posterior aprueba solo la versión nueva' );
			// Una referencia dudosa no cambia nada.
			$quiet = new V3World( v3_data() );
			$last  = v3_process( $quiet );
			v3_say( $quiet, $last, V3_ACEITE . ' y ' . V3_TONICO );
			$bag = $quiet->bag();
			v3_say( $quiet, $last, 'mejor tres cremas' );
			v3_check( $bag === $quiet->bag() && 1 === $quiet->quotes, 'edit: lo que no es una línea de la cotización no la cambia' );
			v3_untouched( $world );
			return $world->signature() . '/' . $other->signature() . '/' . $burst->signature() . '/' . $quiet->signature();
		},
		// El total sale del servidor: el guardia acepta su marcador y sigue bloqueando un total o un precio escrito por el modelo.
		'total_guard' => static function (): string {
			$guard = new GroundingGuard();
			$item  = array( 'ref' => 'l1', 'kind' => 'product', 'label' => 'Tónico de artemisa 150 ml', 'price_cents' => 7940000, 'available' => true, 'url' => null );
			$total = array( 'ref' => 'cart', 'kind' => 'total', 'label' => 'Total', 'price_cents' => 20160000 );
			$line  = '- 1 unidad de [[name:l1]] a [[price:l1]] cada una';
			v3_check( $guard->check( $line . "\nEl total es [[total:cart]].", array( array( 'items' => array( $item, $total ) ) ) )['ok'], 'total_guard: acepta el marcador del servidor' );
			v3_check( ! $guard->check( $line . "\nEl total es $201.600.", array( array( 'items' => array( $item, $total ) ) ) )['ok'], 'total_guard: un total escrito a mano se bloquea' );
			v3_check( ! $guard->check( $line . "\nEl total es [[total:cart]].", array( array( 'items' => array( $item ) ) ) )['ok'], 'total_guard: sin total del servidor el marcador no vale' );
			v3_check( ! $guard->check( $line . "\nEl total es [[total:cart]].", array( array( 'items' => array( $item, array_merge( $total, array( 'kind' => 'knowledge', 'text' => 'x' ) ) ) ) ) )['ok'], 'total_guard: un resultado de otra herramienta no se hace pasar por total' );
			return 'total_guard';
		},
		// «Ampolla» es un producto salvo que la clienta la padezca; «quiero» con cantidad y producto es una compra.
		'wording'     => static function (): string {
			$world = new V3World( v3_data() );
			$turn  = v3_process( $world );
			$out   = v3_say( $world, $turn, 'Una ampolla de ginseng y dos tónicos' );
			v3_check( 'suggested' === $out && 0 === $world->quotes && str_contains( $world->last_bot(), 'Ampolla de ginseng 30 ml cuesta $171.500' ) && str_contains( $world->last_bot(), 'Tónico de artemisa 150 ml' ), 'wording: una ampolla de ginseng es un producto: se pregunta la variante del tónico (' . $out . ')' );
			v3_say( $world, $turn, 'Una ampolla de ginseng y dos tónicos de artemisa 150 ml' );
			v3_check( 1 === $world->quotes && 2 === count( $world->cart->lines ) && ( 171500 + 2 * 79400 ) * 100 === $world->cart->subtotal()->cents && str_contains( $world->last_bot(), 'El total es $330.300.' ), 'wording: cotiza la ampolla y los tónicos con su total' );
			foreach ( array( 'Tengo ampollas, quiero dos tónicos de artemisa 150 ml', 'Me salieron ampollas, quiero dos tónicos de artemisa 150 ml' ) as $risk ) {
				$other = new V3World( v3_data() );
				$out   = v3_say( $other, v3_process( $other ), $risk );
				v3_check( 'handoff' === $out && 0 === $other->quotes && null === $other->cart, 'wording: «' . $risk . '» sigue siendo riesgo (' . $out . ')' );
			}
			foreach ( array( 'Quiero dos tónicos de artemisa 150 ml', 'quiero 3 aceites limpiadores de centella 200 ml', 'quisiera dos tónicos de artemisa 150 ml y un aceite limpiador de centella 100 ml' ) as $want ) {
				$buy = new V3World( v3_data() );
				$out = v3_say( $buy, v3_process( $buy ), $want );
				v3_check( 'buy' === SimulatedAssistant::topic( $want ) && 'pending' === $out && 1 === $buy->quotes, 'wording: «' . $want . '» es una compra (' . $out . ')' );
			}
			$ask = new V3World( v3_data() );
			$out = v3_say( $ask, v3_process( $ask ), 'quiero 3 limpiadores' );
			v3_check( 'buy' === SimulatedAssistant::topic( 'quiero 3 limpiadores' ) && 'suggested' === $out && 0 === $ask->quotes && str_contains( $ask->last_bot(), 'más de una presentación' ), 'wording: «quiero 3 limpiadores» pregunta la variante (' . $out . ')' );
			foreach ( array( 'quiero saber', 'quiero información', 'quiero hablar con alguien', 'quiero saber cuánto cuestan dos tónicos', 'quiero un momento' ) as $other_text ) {
				v3_check( 'buy' !== SimulatedAssistant::topic( $other_text ), 'wording: «' . $other_text . '» no es una compra' );
			}
			v3_untouched( $world );
			return $world->signature();
		},
		// Con el tope de herramientas, una línea sin revisar se dice con honestidad; no se confunde con «no hay coincidencia».
		'budget'      => static function (): string {
			$world = new V3World( v3_data() );
			$turn  = v3_process( $world );
			$out   = v3_say( $world, $turn, 'Un tónico de artemisa 150 ml, dos zzzz qqqq y tres yyyy wwww' );
			$reply = $world->last_bot();
			v3_check( 'suggested' === $out && 0 === $world->quotes && str_contains( $reply, 'Tónico de artemisa 150 ml cuesta $79.400' ), 'budget: lo revisado se muestra (' . $out . ')' );
			v3_check( str_contains( $reply, 'No alcancé a revisar alguno de los productos' ) && ! str_contains( $reply, 'no encuentro coincidencia' ), 'budget: lo no revisado no se llama «sin coincidencia»' );
			v3_untouched( $world );
			return $world->signature();
		},
		// Una interrupción antes de entregar se deshace entera; el reintento cotiza una sola vez.
		'interrupted' => static function (): string {
			$world            = new V3World( v3_data() );
			$world->fail_send = true;
			$turn             = v3_process( $world );
			$text             = V3_ACEITE . ' y ' . V3_TONICO;
			v3_say( $world, $turn, $text );
			v3_check( 0 === $world->quotes && null === $world->cart && array() === $world->bodies( 'bot' ), 'interrupted: nada de la cotización queda escrito' );
			$world->reopen();
			v3_say( $world, $turn, $text );
			v3_check( 1 === $world->quotes && null !== $world->cart && 2 === count( $world->cart->lines ) && 1 === count( $world->bodies( 'bot' ) ), 'interrupted: el reintento cotiza una sola vez' );
			$before = $world->signature();
			$t      = $world->thread_state;
			$turn->handle( $t->id, $t->team_id, $t->generation - 1, $t->version, $text );
			v3_check( $before === $world->signature(), 'interrupted: repetir el evento viejo no escribe de nuevo' );
			v3_untouched( $world );
			return $world->signature();
		},
	);
}

try {
	v3_data();
	$scenarios = v3_scenarios();
	$first     = array();
	foreach ( $scenarios as $label => $run ) {
		$first[ $label ] = $run();
	}
	foreach ( array_reverse( $scenarios, true ) as $label => $run ) {
		v3_check( $first[ $label ] === $run(), 'repetición sin residuos: ' . $label );
	}
	foreach ( $scenarios as $label => $run ) {
		v3_check( $first[ $label ] === $run(), 'repetición directa: ' . $label );
	}
	echo 'VENTA03 OK: ' . count( $scenarios ) . " escenarios sobre la tienda ficticia de la semilla 42, directo, invertido y repetido.\n";
	exit( 0 );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'VENTA03 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	exit( 1 );
}
