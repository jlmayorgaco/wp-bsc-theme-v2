<?php
/**
 * Recomendar dentro del presupuesto (VENTA04).
 *
 * Recorre el `ProcessTurn` real con `LocalRules`, `SimulatedAssistant` (clasificador y redactor, con el lector del texto original que
 * le da `Module`), `ComposeReply` con las herramientas reales y el guardia real, sobre un mundo transaccional en memoria que deshace lo
 * escrito si la operación falla. El catálogo, los precios y las existencias salen de la tienda ficticia de SIM08 (`SeedShop`, semilla 42,
 * tamaño `min`, que es la de `tests/fixtures/simulation/seed-42.json`). Sin red, sin pagos y sin datos reales. Cada escenario crea su
 * mundo: la lista corre directa, invertida y repetida.
 *
 * Cubre: el tope se lee del texto («tengo 80 mil», «máximo 100.000», «entre 50 y 70 mil», «hasta 1 palo», «menos de $50.000») con
 * «menos de» estricto y «hasta» inclusivo; un monto ambiguo o en otra moneda se pregunta y no se adivina; el envío incluido, excluido
 * o sin decir; con opciones de 48.000, 50.000 y 62.000 y «menos de $50.000» solo sale 48.000; un presupuesto imposible ofrece lo más
 * cercano diciendo que lo supera y pide permiso para ampliarlo; dos artículos baratos que juntos se pasan no forman selección; un
 * agotado nunca se recomienda; preguntar nunca reserva, cotiza ni avisa; y una interrupción se reintenta sin efectos duplicados.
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
use BSC\Chat\Application\Sales\BudgetMemory;
use BSC\Chat\Application\Sales\WithinBudget;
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

/** Conexión CLI real a la base desechable, solo para probar el cambio de estado de ChatStore. */
final class V4Db {
	public string $last_error = '';

	/** @param mysqli $connection Conexión aislada. @param string $prefix Prefijo exclusivo. */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** @param string $sql Plantilla. @param string|int ...$args Valores. */
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
	}

	/** @param string $sql Consulta. */
	public function query( string $sql ): int|bool {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = 'ARRAY_A' ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
	}
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! class_exists( 'wpdb', false ) ) {
	class_alias( V4Db::class, 'wpdb' );
}

/**
 * Ejecuta `$run( ChatStore, array &$budget )` contra el historial real en una base desechable con prefijo propio.
 * Entrega a ChatStore el mismo aviso de cambio de estado que cablea el módulo: borrar el tope del hilo.
 */
function v4_with_store( Closure $run ): void {
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	v4_check( '1' === getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) && 1 === preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) && 1 === preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) && '' !== $user && 'root' !== strtolower( $user ) && is_string( $pass ) && '' !== $pass && extension_loaded( 'mysqli' ), 'forget: requiere la base MySQL desechable autorizada' );
	mysqli_report( MYSQLI_REPORT_OFF );
	$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
	v4_check( $conn instanceof mysqli, 'forget: sin conexión a la base desechable' );
	$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
	$db     = new V4Db( $conn, $prefix );
	$tables = array( 'identities', 'threads', 'messages', 'reads', 'changes' );
	try {
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		foreach ( $tables as $table ) {
			v4_check( true === $db->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'forget: no se creó la tabla ' . $table );
		}
		$work   = new \BSC\Chat\Infrastructure\Db\UnitOfWork( $db );
		$audit  = new \BSC\Chat\Infrastructure\Db\AuditStore( $db, $work );
		$crypto = new \BSC\Chat\Infrastructure\Security\Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
		$run( $db, $work, $audit, $crypto );
	} finally {
		foreach ( array_reverse( $tables ) as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
		$conn->close();
	}
}

/** Memoria de tope en un arreglo, con el reloj dado. @param array<string,array<string,int>> $rows Filas. */
function v4_memory( array &$rows, int $at = 1000 ): BudgetMemory {
	return new BudgetMemory(
		static function ( string $thread ) use ( &$rows ): mixed {
			return $rows[ $thread ] ?? null;
		},
		static function ( string $thread, ?array $row ) use ( &$rows ): void {
			if ( null === $row ) {
				unset( $rows[ $thread ] );
			} else {
				$rows[ $thread ] = $row;
			}
		},
		static fn(): int => $at
	);
}

/** Falla sin imprimir datos de la clienta. */
function v4_check( bool $ok, string $reason ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $reason );
	}
}

/** Pesos con el formato de la tienda. */
function v4_money( int $pesos ): string {
	return '$' . number_format( $pesos, 0, ',', '.' );
}

/** Compositor de la venta: lee los `.md` reales. */
final class V4Copy implements ReplyComposer {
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
final class V4Usage implements UsageStore {
	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool {
		return true;
	}
	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {}
}

/** Almacén de conocimiento vacío. */
final class V4Knowledge implements KnowledgeStore {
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
final class V4World implements CartStore, Catalog, ConversationStore, UnitOfWork, Clock {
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
	/** Texto original del turno, como `Module::$turn_text`: el contexto del redactor llega con las cifras redactadas. */
	public string $raw = '';
	/** Filas de la memoria del tope por hilo (lo que guardaría la opción transitoria). */
	/** @var array<string,array{cents:int,at:int}> */
	public array $rows = array();
	public ?BudgetMemory $memory = null;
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
function v4_data(): array {
	static $data = null;
	if ( null === $data ) {
		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/simulation/seed-42.json' ), true, 512, JSON_THROW_ON_ERROR );
		$data    = $fixture['min']['data'];
		$built   = SeedShop::generate( (int) $fixture['seed'], new DateTimeImmutable( (string) $fixture['start'] ), (string) $fixture['timezone'], 'min' );
		v4_check( SeedShop::encode( $built['products'] ) === SeedShop::encode( $data['products'] ), 'la fixture de la semilla 42 es la que genera SeedShop' );
	}
	return $data;
}

/** El generador de selecciones con las lecturas del mundo, igual que `Module::simulated_quote`. */
function v4_builder( V4World $world ): BuildSelection {
	return new BuildSelection(
		$world,
		static function ( string $query ) use ( $world ): array {
			$offers = $world->search( $query );
			return array() === $offers ? $world->search( SimulatedAssistant::catalog_alias( $query ) ) : $offers;
		},
		static fn( ProductOffer $offer, int $quantity ): bool => $world->can_fulfill( $offer, $quantity )
	);
}

/** El redactor simulado como lo conecta `Module`: texto original del turno y memoria del tope, con el reloj del mundo. */
function v4_sim( V4World $world ): SimulatedAssistant {
	$world->memory ??= new BudgetMemory(
		static fn( string $thread ): mixed => $world->rows[ $thread ] ?? null,
		static function ( string $thread, ?array $row ) use ( $world ): void {
			if ( null === $row ) {
				unset( $world->rows[ $thread ] );
			} else {
				$world->rows[ $thread ] = $row;
			}
		},
		static fn(): int => $world->now()->getTimestamp()
	);
	return ( new SimulatedAssistant() )->read_turn( static fn(): string => $world->raw )->keep_budget( $world->memory, static fn(): string => 'thread' );
}

/** El proceso de turno real con el asistente simulado, sus herramientas reales y los cierres del módulo. */
function v4_process( V4World $world ): ProcessTurn {
	$copy    = new V4Copy();
	$replies = new MarkdownReplies( require __DIR__ . '/../../generated/copy.php' );
	$guard   = new GroundingGuard();
	$builder = v4_builder( $world );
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
		new KnowledgeTool( new FindAnswer( new V4Knowledge(), $world, new HistoryContext() ), 1 ),
		new ShippingTool( new ExplainShipping( $replies, $policy, new DateTimeImmutable( '2026-12-21' ) ), $replies )
	);
	$compose  = new ComposeReply(
		v4_sim( $world ),
		$registry,
		static fn( string $text, array $results, string $context ): array => $guard->check( $text, $results, $context ),
		$replies,
		new V4Usage(),
		$world,
		new GuardBudget( 5000000, 1000000, 10000, 270000, 1100000, 3, new DateTimeZone( 'America/Bogota' ) ),
		new HistoryContext(),
		'simulated',
		'sim-1'
	);
	$rules      = new LocalRules();
	$simulated  = v4_sim( $world );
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
			// La salida de la respuesta: una interrupción aquí deshace el turno entero (VENTA04).
			if ( $world->fail_send ) {
				$world->fail_send = false;
				throw new RuntimeException( 'interrupted' );
			}
			++$world->sends;
		},
		static function () use ( $world ): void {
			if ( $world->fail_send ) {
				$world->fail_send = false;
				throw new RuntimeException( 'interrupted' );
			}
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
function v4_say( V4World $world, ProcessTurn $turn, string $text ): string {
	// La compra nunca sale sola: una sugerencia o un traspaso dejan el hilo con una asesora, que lo devuelve al asistente antes del siguiente mensaje.
	if ( ConversationState::Bot !== $world->thread_state->state ) {
		$world->reopen();
	}
	$world->customer( $text );
	$world->raw = $text;
	$t   = $world->thread_state;
	$out = $turn->handle( $t->id, $t->team_id, $t->generation, $t->version, $text );
	$world->deliver();
	return $out;
}

/** Nada reservó existencias: preguntar y cotizar solo leen. */
function v4_untouched( V4World $world ): void {
	v4_check( $world->stock === $world->stock_start, 'preguntar o cotizar nunca reserva existencias' );
}

/** Aceite 100 ml (p01), tónico 150 ml (p07), protector 50 ml (p02) y espuma 120 ml (p05): variantes explícitas de la tienda ficticia. */
const V4_ACEITE = 'Dos aceites limpiadores de centella 100 ml';

/** Oferta con la forma del resultado del catálogo. */
function v4_item( string $ref, int $pesos, bool $available = true ): array {
	return array(
		'ref'         => $ref,
		'price_cents' => $pesos * 100,
		'available'   => $available,
	);
}

/** Un mensaje cuyo texto original no llega al redactor: solo ve el contexto con las cifras redactadas. */
function v4_say_masked( V4World $world, ProcessTurn $turn, string $text ): string {
	if ( ConversationState::Bot !== $world->thread_state->state ) {
		$world->reopen();
	}
	$world->customer( $text );
	$world->raw = '';
	$t          = $world->thread_state;
	$out        = $turn->handle( $t->id, $t->team_id, $t->generation, $t->version, $text );
	$world->deliver();
	return $out;
}

/** Recomendar solo lee: ni cotización, ni carrito, ni existencias reservadas. */
function v4_readonly( V4World $world ): void {
	v4_check( 0 === $world->quotes && null === $world->cart && $world->stock === $world->stock_start, 'recomendar nunca cotiza, crea un carrito ni reserva existencias' );
}

/** @return array<string,callable():string> */
function v4_scenarios(): array {
	return array(
		// El monto se lee del texto con «menos de» estricto y «hasta», «máximo» y «tengo» inclusivos.
		'parse'          => static function (): string {
			$table = array(
				array( 'Tengo 80 mil', 'ok', 0, 80000, false, 'unknown' ),
				array( 'máximo 100.000', 'ok', 0, 100000, false, 'unknown' ),
				array( 'Entre 50 y 70 mil', 'ok', 50000, 70000, false, 'unknown' ),
				array( 'entre 70 y 50 mil', 'ok', 50000, 70000, false, 'unknown' ),
				array( 'entre 50.000 y 70.000', 'ok', 50000, 70000, false, 'unknown' ),
				array( 'de 50 a 70 mil', 'ok', 50000, 70000, false, 'unknown' ),
				array( 'hasta 1 palo', 'ok', 0, 1000000, false, 'unknown' ),
				array( 'hasta medio palo', 'ok', 0, 500000, false, 'unknown' ),
				array( 'tengo un palo y medio', 'ok', 0, 1500000, false, 'unknown' ),
				array( 'hasta 1,5 millones', 'ok', 0, 1500000, false, 'unknown' ),
				array( '150 lucas máximo', 'ok', 0, 150000, false, 'unknown' ),
				array( 'hasta 50k', 'ok', 0, 50000, false, 'unknown' ),
				array( 'tengo ochenta mil', 'ok', 0, 80000, false, 'unknown' ),
				array( 'tengo treinta y cinco mil', 'ok', 0, 35000, false, 'unknown' ),
				array( 'un limpiador hasta ciento veinte mil', 'ok', 0, 120000, false, 'unknown' ),
				array( 'menos de $50.000', 'ok', 0, 50000, true, 'unknown' ),
				array( 'por debajo de 50 mil', 'ok', 0, 50000, true, 'unknown' ),
				array( 'hasta $50.000', 'ok', 0, 50000, false, 'unknown' ),
				array( 'con 80 mil qué me recomiendas', 'ok', 0, 80000, false, 'unknown' ),
				array( 'tengo 80 mil con envío incluido', 'ok', 0, 80000, false, 'included' ),
				array( 'tengo 80 mil incluido el envío', 'ok', 0, 80000, false, 'included' ),
				array( 'tengo 80 mil sin envío', 'ok', 0, 80000, false, 'excluded' ),
				array( 'tengo 80 mil, no incluye el envío', 'ok', 0, 80000, false, 'excluded' ),
				array( 'tengo 80 mil y quiero envío gratis', 'ok', 0, 80000, false, 'unknown' ),
				array( 'tengo 80 barras', 'ok', 0, 80000, false, 'unknown' ),
				array( 'máximo 100 barras', 'ok', 0, 100000, false, 'unknown' ),
				array( 'entre 50 y 70 barras', 'ok', 50000, 70000, false, 'unknown' ),
				array( 'tengo ochenta barras', 'ok', 0, 80000, false, 'unknown' ),
				array( 'menos de 50 barras', 'ok', 0, 50000, true, 'unknown' ),
			);
			foreach ( $table as $row ) {
				$out = WithinBudget::parse( $row[0] );
				v4_check( $row[1] === $out['status'] && $row[2] * 100 === $out['low'] && $row[3] * 100 === $out['high'] && $row[4] === $out['strict'] && $row[5] === $out['shipping'], 'parse: «' . $row[0] . '» → ' . $out['status'] . ' ' . $out['low'] . '-' . $out['high'] );
			}
			// Un monto que no se puede fijar se pregunta; nunca se adivina la moneda ni la unidad.
			foreach ( array(
				'tengo 80'                      => 'unit',
				'presupuesto 500'               => 'unit',
				'tengo $80'                     => 'unit',
				'entre 50 y 70'                 => 'unit',
				'tengo 20 dólares'              => 'currency',
				'máximo 100 usd'                => 'currency',
				'hasta 100 mil pesos mexicanos' => 'currency',
				'tengo 50 euros'                => 'currency',
			) as $text => $why ) {
				$out = WithinBudget::parse( $text );
				v4_check( WithinBudget::AMBIGUOUS === $out['status'] && $why === $out['why'] && 0 === $out['high'], 'parse: «' . $text . '» es ambiguo (' . $why . ')' );
			}
			v4_check( WithinBudget::clears( 'sin límite' ) && WithinBudget::clears( 'olvida el presupuesto' ) && WithinBudget::clears( 'Ya no tengo presupuesto' ) && ! WithinBudget::clears( 'tengo 80 mil' ) && ! WithinBudget::clears( 'sin envío' ) && ! WithinBudget::clears( 'quiero un limpiador' ), 'parse: «sin límite» y «olvida el presupuesto» borran el tope; lo demás no' );
			// Lo que no es un tope no se lee como tal.
			foreach ( array( 'quiero 2 tónicos', 'hasta 3 unidades', 'crema de 100 ml', 'mi pedido 123456', 'tengo 2 hijos', 'tengo 3001234567', 'tengo 500 millones', 'dos limpiadores y un tónico', 'envío gratis', 'gracias', '' ) as $text ) {
				v4_check( WithinBudget::NONE === WithinBudget::parse( $text )['status'], 'parse: «' . $text . '» no es un tope' );
			}
			v4_check( WithinBudget::NONE === WithinBudget::parse( str_repeat( 'tengo 80 mil ', 60 ) )['status'], 'parse: un texto enorme no se lee' );
			// La privacidad cambia las cifras por «[número]»: se reconoce la forma, nunca el monto.
			v4_check( WithinBudget::mentions( 'máximo [número]' ) && WithinBudget::mentions( 'tengo [número] mil' ) && WithinBudget::mentions( 'hasta [número] palo' ) && WithinBudget::mentions( 'entre [número] y 70 mil' ), 'parse: la forma de un tope se reconoce con las cifras redactadas' );
			v4_check( ! WithinBudget::mentions( 'quiero [número] tónicos' ) && ! WithinBudget::mentions( 'hasta [número] unidades' ) && ! WithinBudget::mentions( 'hola' ), 'parse: lo que no es un tope tampoco con las cifras redactadas' );
			v4_check( WithinBudget::NONE === WithinBudget::parse( 'máximo [número]' )['status'], 'parse: sin las cifras no hay monto' );
			// El producto es lo que queda sin el monto ni las palabras de tope.
			$strip = array(
				'un limpiador y un tónico, máximo 120 mil'      => 'un limpiador y un tonico',
				'recomiéndame un limpiador, tengo 80 mil con envío' => 'un limpiador',
				'un tónico entre 50 y 70 mil'                   => 'un tonico',
				'dos limpiadores máximo 150 mil'                => 'dos limpiadores',
				'tengo 80 mil'                                  => '',
			);
			foreach ( $strip as $text => $expected ) {
				v4_check( $expected === WithinBudget::strip( $text ), 'strip: «' . $text . '» → «' . WithinBudget::strip( $text ) . '»' );
			}
			return 'parse';
		},
		// «Menos de $50.000» con 48.000, 50.000 y 62.000 solo muestra 48.000; «hasta» admite el límite; un agotado nunca se recomienda.
		'limit'          => static function (): string {
			$engine = new WithinBudget();
			$items  = array( v4_item( 'a', 48000 ), v4_item( 'b', 50000 ), v4_item( 'c', 62000 ), v4_item( 'x', 30000, false ), v4_item( 'z', 0 ) );
			$less   = $engine->select( $items, WithinBudget::parse( 'menos de $50.000' ) );
			v4_check( WithinBudget::OK === $less['status'] && array( 'a' ) === $less['refs'], 'limit: «menos de» solo deja 48.000' );
			$upto = $engine->select( $items, WithinBudget::parse( 'hasta $50.000' ) );
			v4_check( WithinBudget::OK === $upto['status'] && array( 'b', 'a' ) === $upto['refs'], 'limit: «hasta» admite el límite exacto, de mayor a menor' );
			$max = $engine->select( $items, WithinBudget::parse( 'máximo 50.000' ) );
			v4_check( array( 'b', 'a' ) === $max['refs'], 'limit: «máximo» también lo admite' );
			$range = $engine->select( $items, WithinBudget::parse( 'entre 50 y 70 mil' ) );
			v4_check( array( 'c', 'b' ) === $range['refs'], 'limit: un rango admite ambos extremos y deja fuera lo que está por debajo' );
			v4_check( ! in_array( 'x', array_merge( $range['refs'], $upto['refs'], $less['refs'] ), true ) && ! in_array( 'z', $upto['refs'], true ), 'limit: ni un agotado ni un precio nulo se recomiendan' );
			$many = $engine->select( array( v4_item( 'a', 10000 ), v4_item( 'b', 20000 ), v4_item( 'c', 30000 ), v4_item( 'd', 40000 ), v4_item( 'e', 50000 ) ), WithinBudget::parse( 'tengo 100 mil' ) );
			v4_check( array( 'e', 'd', 'c' ) === $many['refs'], 'limit: muestra como mucho tres, las que mejor aprovechan el tope' );
			// Nada cabe: lo más cercano, dicho como lo que es.
			$over = $engine->select( $items, WithinBudget::parse( 'menos de $40.000' ) );
			v4_check( WithinBudget::IMPOSSIBLE === $over['status'] && array() === $over['refs'] && 'a' === $over['nearest'] && 'above' === $over['side'], 'limit: sin opción ofrece lo más cercano, que supera el tope' );
			$under = $engine->select( $items, WithinBudget::parse( 'entre 70 y 90 mil' ) );
			v4_check( WithinBudget::IMPOSSIBLE === $under['status'] && 'c' === $under['nearest'] && 'below' === $under['side'], 'limit: si todo queda por debajo del rango, lo dice' );
			v4_check( WithinBudget::EMPTY === $engine->select( array( v4_item( 'x', 30000, false ) ), WithinBudget::parse( 'tengo 80 mil' ) )['status'] && WithinBudget::EMPTY === $engine->select( array(), WithinBudget::parse( 'tengo 80 mil' ) )['status'], 'limit: sin nada comprable no se inventa una opción' );
			v4_check( WithinBudget::AMBIGUOUS === $engine->select( $items, WithinBudget::parse( 'tengo 80' ) )['status'] && WithinBudget::NONE === $engine->select( $items, WithinBudget::parse( 'hola' ) )['status'], 'limit: un monto ambiguo o ausente no filtra nada' );
			return implode( ',', array_merge( $less['refs'], $upto['refs'], $range['refs'], $many['refs'], array( (string) $over['nearest'], (string) $under['nearest'] ) ) );
		},
		// El envío: si el presupuesto lo incluye hace falta su costo; si no se dijo, se pregunta; si se excluyó, no se pregunta.
		'shipping'       => static function (): string {
			$engine = new WithinBudget();
			$items  = array( v4_item( 'a', 61100 ), v4_item( 'b', 79900 ) );
			$none   = $engine->select( $items, WithinBudget::parse( 'tengo 80 mil con envío incluido' ) );
			v4_check( WithinBudget::OK === $none['status'] && array( 'b', 'a' ) === $none['refs'] && $none['product_only'] && ! $none['ask_shipping'], 'shipping: con el envío incluido y sin su costo se recomienda sobre el precio del producto y se avisa, sin prometer un total' );
			$cost = $engine->select( $items, WithinBudget::parse( 'tengo 80 mil con envío incluido' ), 10000 * 100 );
			v4_check( WithinBudget::OK === $cost['status'] && array( 'a' ) === $cost['refs'] && ! $cost['ask_shipping'] && ! $cost['product_only'] && 7000000 === $cost['window']['high'], 'shipping: con el costo del servidor se resta del tope' );
			$all = $engine->select( $items, WithinBudget::parse( 'tengo 80 mil con envío incluido' ), 90000 * 100 );
			v4_check( WithinBudget::IMPOSSIBLE === $all['status'] && 'a' === $all['nearest'] && 'above' === $all['side'], 'shipping: si el envío solo ya supera el tope, nada cabe' );
			$ask = $engine->select( $items, WithinBudget::parse( 'tengo 80 mil' ) );
			v4_check( WithinBudget::OK === $ask['status'] && $ask['ask_shipping'] && array( 'b', 'a' ) === $ask['refs'], 'shipping: si no se dijo, se muestran las opciones y se pregunta si incluye el envío' );
			$out = $engine->select( $items, WithinBudget::parse( 'tengo 80 mil sin envío' ) );
			v4_check( WithinBudget::OK === $out['status'] && ! $out['ask_shipping'], 'shipping: si se excluyó, no se pregunta' );
			$strict = $engine->select( $items, WithinBudget::parse( 'menos de 80 mil con envío incluido' ), 100 * 100 );
			v4_check( array( 'a' ) === $strict['refs'] && 7989999 === $strict['window']['high'], 'shipping: «menos de» conserva su límite estricto después de restar el envío (79.900 ya no cabe en 79.899,99)' );
			return $none['status'] . $cost['status'] . $all['status'] . $ask['status'];
		},
		// Dos artículos baratos por separado que juntos se pasan no forman selección; se pide permiso para ampliar.
		'combo'          => static function (): string {
			$engine = new WithinBudget();
			$budget = WithinBudget::parse( 'tengo 70 mil' );
			$both   = $engine->combo( array( array( 'qty' => 1, 'items' => array( v4_item( 'a', 40000 ) ) ), array( 'qty' => 1, 'items' => array( v4_item( 'b', 45000 ) ) ) ), $budget );
			v4_check( WithinBudget::IMPOSSIBLE === $both['status'] && $both['each_fits'] && $both['ask_expand'] && array( 'a', 'b' ) === $both['picks'] && 'above' === $both['side'], 'combo: 40.000 y 45.000 caben por separado en 70.000 pero juntos no forman selección' );
			$swap = $engine->combo( array( array( 'qty' => 1, 'items' => array( v4_item( 'a', 40000 ) ) ), array( 'qty' => 1, 'items' => array( v4_item( 'b', 45000 ), v4_item( 'c', 25000 ) ) ) ), $budget );
			v4_check( WithinBudget::OK === $swap['status'] && array( 'a', 'c' ) === $swap['picks'] && ! $swap['ask_expand'], 'combo: con otra presentación que cabe, la ofrece (la que mejor aprovecha el tope)' );
			$exact = $engine->combo( array( array( 'qty' => 1, 'items' => array( v4_item( 'a', 35000 ) ) ), array( 'qty' => 1, 'items' => array( v4_item( 'b', 35000 ) ) ) ), $budget );
			v4_check( WithinBudget::OK === $exact['status'] && array( 'a', 'b' ) === $exact['picks'], 'combo: una suma igual al tope cabe con «tengo»' );
			$strict = $engine->combo( array( array( 'qty' => 1, 'items' => array( v4_item( 'a', 35000 ) ) ), array( 'qty' => 1, 'items' => array( v4_item( 'b', 35000 ) ) ) ), WithinBudget::parse( 'menos de 70 mil' ) );
			v4_check( WithinBudget::IMPOSSIBLE === $strict['status'], 'combo: con «menos de» una suma igual al tope no cabe' );
			$qty = $engine->combo( array( array( 'qty' => 2, 'items' => array( v4_item( 'a', 40000 ) ) ) ), $budget );
			v4_check( WithinBudget::IMPOSSIBLE === $qty['status'] && ! $qty['each_fits'] && $qty['ask_expand'], 'combo: la cantidad cuenta (2 × 40.000 supera 70.000)' );
			$gone = $engine->combo( array( array( 'qty' => 1, 'items' => array( v4_item( 'a', 40000 ) ) ), array( 'qty' => 1, 'items' => array( v4_item( 'b', 10000, false ) ) ) ), $budget );
			v4_check( WithinBudget::EMPTY === $gone['status'] && array() === $gone['picks'], 'combo: una línea sin existencias frena la selección, no se omite' );
			$only = $engine->combo( array( array( 'qty' => 1, 'items' => array( v4_item( 'a', 10000 ) ) ) ), WithinBudget::parse( 'tengo 70 mil incluido el envío' ) );
			v4_check( WithinBudget::OK === $only['status'] && $only['product_only'], 'combo: con el envío incluido y sin costo se avisa que el precio es solo del producto' );
			$again = $engine->combo( array( array( 'qty' => 1, 'items' => array( v4_item( 'a', 40000 ) ) ), array( 'qty' => 1, 'items' => array( v4_item( 'b', 45000 ), v4_item( 'c', 25000 ) ) ) ), $budget );
			v4_check( $again === $swap, 'combo: el mismo caso da el mismo resultado' );
			return implode( ',', array_merge( $both['picks'], $swap['picks'], $exact['picks'] ) );
		},
		// Los temas: el tope se reconoce, también con las cifras redactadas, y lo demás no cambia.
		'topics'         => static function (): string {
			foreach ( array( 'tengo 80 mil', 'Máximo 100.000', 'entre 50 y 70 mil', 'hasta 1 palo', 'un limpiador menos de 50 mil', 'tengo 80 mil con envío', 'un limpiador, tengo 80 mil, ¿incluye el envío?', 'máximo [número]', 'tengo [número] mil' ) as $text ) {
				v4_check( 'budget' === SimulatedAssistant::topic( $text ), 'topics: «' . $text . '» es un tope (' . SimulatedAssistant::topic( $text ) . ')' );
			}
			$expected = array(
				'Dos limpiadores y un tónico'        => 'buy',
				'quiero 2 tónicos'                   => 'buy',
				'hasta 3 unidades'                   => 'unknown',
				'cuánto cuesta el envío'             => 'shipping',
				'quiero una rutina, tengo 100 mil'   => 'routine',
				'tengo 80 mil puntos'                => 'points',
				'mi pedido 12345'                    => 'order',
				'quiero gastar menos'                => 'lower',
				'no quiero comprar, tengo 80 mil'    => 'decline',
			);
			foreach ( $expected as $text => $topic ) {
				v4_check( $topic === SimulatedAssistant::topic( $text ), 'topics: «' . $text . '» sigue siendo ' . $topic . ' (' . SimulatedAssistant::topic( $text ) . ')' );
			}
			$sim = new SimulatedAssistant();
			v4_check( Intent::LowerSpend === $sim->classify( new SafeContext( 'máximo [número]' ) ) && Intent::LowerSpend === $sim->classify( new SafeContext( 'tengo 80 mil' ) ), 'topics: un tope es «gastar dentro de un límite» para el clasificador' );
			return 'topics';
		},
		// El flujo real: «un limpiador, tengo 80 mil» lista solo lo que cabe, con precios de la tienda, y pregunta por el envío.
		'flow_limit'     => static function (): string {
			$world = new V4World( v4_data() );
			$turn  = v4_process( $world );
			$out   = v4_say( $world, $turn, 'un limpiador, tengo 80 mil' );
			$reply = $world->last_bot();
			v4_check( 'handoff' !== $out && 1 === count( $world->replies() ), 'flow_limit: responde una vez (' . $out . ')' );
			foreach ( array( 'Espuma limpiadora de té verde 150 ml cuesta ' . v4_money( 79900 ), 'Espuma limpiadora de té verde 120 ml cuesta ' . v4_money( 63900 ), 'Aceite limpiador de centella 100 ml cuesta ' . v4_money( 61100 ) ) as $line ) {
				v4_check( str_contains( $reply, $line ), 'flow_limit: ofrece «' . $line . '»' );
			}
			v4_check( ! str_contains( $reply, '200 ml' ) && ! str_contains( $reply, v4_money( 103800 ) ), 'flow_limit: no ofrece lo que supera el tope (el aceite de 200 ml)' );
			v4_check( str_contains( $reply, '¿Tu presupuesto incluye el envío?' ) && ! str_contains( $reply, 'ciudad' ) && str_contains( $reply, 'el envío se calcula al finalizar la compra' ) && str_contains( $reply, 'te paso con una asesora' ), 'flow_limit: pregunta si incluye el envío sin prometer calcularlo y ofrece una asesora' );
			v4_check( ! str_contains( $reply, '80' ) && ! str_contains( $reply, 'Total' ), 'flow_limit: no repite el tope ni calcula un total' );
			// «Máximo 100.000» deja el tónico de 79.400 y no el de 107.200.
			$max = new V4World( v4_data() );
			v4_say( $max, v4_process( $max ), 'Un tónico máximo 100.000' );
			v4_check( str_contains( $max->last_bot(), 'Tónico de artemisa 150 ml cuesta ' . v4_money( 79400 ) ) && ! str_contains( $max->last_bot(), '200 ml' ), 'flow_limit: «máximo 100.000» deja el tónico de 150 ml y no el de 200 ml' );
			// Un rango.
			$range = new V4World( v4_data() );
			v4_say( $range, v4_process( $range ), 'un limpiador entre 50 y 70 mil' );
			$text = $range->last_bot();
			v4_check( str_contains( $text, v4_money( 63900 ) ) && str_contains( $text, v4_money( 61100 ) ) && ! str_contains( $text, v4_money( 79900 ) ) && ! str_contains( $text, v4_money( 103800 ) ), 'flow_limit: «entre 50 y 70 mil» deja solo lo que está en el rango' );
			// «Hasta 1 palo» y un producto con una presentación agotada: solo la que hay.
			$palo = new V4World( v4_data() );
			v4_say( $palo, v4_process( $palo ), 'un sérum hasta 1 palo' );
			v4_check( str_contains( $palo->last_bot(), 'Sérum de niacinamida 30 ml cuesta ' . v4_money( 121500 ) ) && ! str_contains( $palo->last_bot(), '50 ml' ), 'flow_limit: «hasta 1 palo» ofrece la presentación que hay, no la agotada' );
			foreach ( array( $world, $max, $range, $palo ) as $each ) {
				v4_readonly( $each );
			}
			return $reply . '|' . $max->last_bot() . '|' . $text . '|' . $palo->last_bot();
		},
		// Una recomendación de producto con tope estricto debe conservar el límite en todo el turno.
		'flow_recommend_budget' => static function (): string {
			$world = new V4World( v4_data() );
			$world->variants['SIM-TAR-02-50ML']['price'] = 48000;
			$world->variants['SIM-TAR-02-70ML']['price'] = 62000;
			$turn = v4_process( $world );
			$out = v4_say( $world, $turn, '¿Me recomiendan protector solar por menos de $50.000?' );
			$reply = $world->last_bot();
			v4_check( 'handoff' !== $out && 1 === count( $world->replies() ), 'recommend_budget: responde sin traspasar' );
			v4_check( str_contains( $reply, 'Protector solar de arroz 50 ml cuesta ' . v4_money( 48000 ) ) && ! str_contains( $reply, v4_money( 62000 ) ), 'recommend_budget: solo recomienda la presentación que cabe' );
			v4_readonly( $world );
			// El precio exactamente igual al límite tampoco cabe con «menos de».
			$none = new V4World( v4_data() );
			$none->variants['SIM-TAR-02-50ML']['price'] = 50000;
			$none->variants['SIM-TAR-02-70ML']['price'] = 62000;
			$out_none = v4_say( $none, v4_process( $none ), '¿Me recomiendan protector solar por menos de $50.000?' );
			$text = $none->last_bot();
			v4_check( 'handoff' !== $out_none && str_contains( $text, 'no encuentro una opción que quepa' ) && str_contains( $text, 'no cumple el límite que pediste' ) && str_contains( $text, '¿Quieres que lo considere' ) && ! str_contains( $text, 'Para tu presupuesto tengo' ), 'recommend_budget: sin opciones válidas pide permiso antes de ampliar' );
			v4_readonly( $none );
			return $reply . '|' . $text;
		},
		// La tienda manda: si el precio cambia o una presentación se agota entre dos preguntas, la recomendación cambia con ella.
		'live_catalog'   => static function (): string {
			$world = new V4World( v4_data() );
			$turn  = v4_process( $world );
			v4_say( $world, $turn, 'un limpiador, tengo 80 mil' );
			v4_check( str_contains( $world->last_bot(), 'Aceite limpiador de centella 100 ml' ) && str_contains( $world->last_bot(), 'té verde 150 ml' ), 'live: al principio entran el aceite de 100 ml y la espuma de 150 ml' );
			$world->variants['SIM-LUM-01-100ML']['price'] = 90000;
			$world->stock['SIM-ZIN-05-150ML']             = 0;
			$world->stock_start                           = $world->stock;
			v4_say( $world, $turn, 'un limpiador, tengo 80 mil' );
			$reply = $world->last_bot();
			v4_check( ! str_contains( $reply, 'Aceite limpiador de centella 100 ml' ) && ! str_contains( $reply, 'té verde 150 ml' ) && str_contains( $reply, 'Espuma limpiadora de té verde 120 ml cuesta ' . v4_money( 63900 ) ), 'live: con el aceite más caro y la espuma de 150 ml agotada solo queda la de 120 ml' );
			v4_readonly( $world );
			return $reply;
		},
		// Un presupuesto imposible ofrece lo más cercano sin mentir y pide permiso.
		'impossible'     => static function (): string {
			$world = new V4World( v4_data() );
			$turn  = v4_process( $world );
			v4_say( $world, $turn, 'un limpiador menos de 30 mil' );
			$reply = $world->last_bot();
			v4_check( str_contains( $reply, 'no encuentro una opción que quepa' ) && str_contains( $reply, 'Aceite limpiador de centella 100 ml, que cuesta ' . v4_money( 61100 ) . ' y supera tu presupuesto' ), 'impossible: ofrece lo más cercano diciendo que supera el tope' );
			v4_check( str_contains( $reply, '¿Quieres que lo considere o prefieres ajustar el presupuesto?' ) && ! str_contains( $reply, 'Para tu presupuesto tengo' ), 'impossible: pide permiso y no lo presenta como si cupiera' );
			v4_check( 1 === count( $world->replies() ), 'impossible: responde una vez' );
			v4_readonly( $world );
			// Todo lo que cabe está agotado: no se inventa nada.
			$empty                           = new V4World( v4_data() );
			$empty->stock['SIM-QUE-03-30ML'] = 0;
			$empty->stock_start              = $empty->stock;
			v4_say( $empty, v4_process( $empty ), 'un sérum hasta 1 palo' );
			v4_check( ! str_contains( $empty->last_bot(), '121.500' ) && ! str_contains( $empty->last_bot(), 'Para tu presupuesto' ), 'impossible: sin existencias no recomienda un agotado' );
			v4_readonly( $empty );
			return $reply . '|' . $empty->last_bot();
		},
		// El envío en la conversación: incluido pide la ciudad; excluido no pregunta; sin decir, pregunta.
		'flow_shipping'  => static function (): string {
			$world = new V4World( v4_data() );
			$turn  = v4_process( $world );
			v4_say( $world, $turn, 'un limpiador, tengo 80 mil con envío incluido' );
			$included = $world->last_bot();
			v4_check( str_contains( $included, 'Espuma limpiadora de té verde 150 ml cuesta ' . v4_money( 79900 ) ) && str_contains( $included, 'el precio es solo del producto y el envío se calcula al finalizar la compra' ) && str_contains( $included, 'te paso con una asesora' ) && ! str_contains( $included, 'ciudad' ) && ! str_contains( $included, '¿Tu presupuesto incluye el envío?' ), 'flow_shipping: con el envío incluido muestra las opciones, aclara que el precio es solo del producto y ofrece una asesora, sin prometer calcular el envío' );
			$other = new V4World( v4_data() );
			v4_say( $other, v4_process( $other ), 'un limpiador, tengo 80 mil sin envío' );
			v4_check( str_contains( $other->last_bot(), 'cuesta' ) && ! str_contains( $other->last_bot(), '¿Tu presupuesto incluye el envío?' ), 'flow_shipping: sin envío no pregunta' );
			v4_readonly( $world );
			v4_readonly( $other );
			return $included . '|' . $other->last_bot();
		},
		// Moneda o unidad ambigua: se pregunta y no se ofrece nada.
		'flow_ambiguous' => static function (): string {
			$out = array();
			foreach ( array( 'un limpiador, tengo 20 dólares', 'un limpiador, tengo 80', 'un limpiador, máximo 100 usd' ) as $say ) {
				$world = new V4World( v4_data() );
				v4_say( $world, v4_process( $world ), $say );
				$reply = $world->last_bot();
				v4_check( str_contains( $reply, 'moneda colombiana' ) && ! str_contains( $reply, 'cuesta' ) && 1 === count( $world->replies() ), 'flow_ambiguous: «' . $say . '» se pregunta (' . $reply . ')' );
				v4_readonly( $world );
				$out[] = $reply;
			}
			// Sin producto: se pide el producto, no se inventa una lista.
			$world = new V4World( v4_data() );
			v4_say( $world, v4_process( $world ), 'tengo 80 mil' );
			v4_check( str_contains( $world->last_bot(), '¿Qué producto o tipo de producto buscas?' ) && ! str_contains( $world->last_bot(), 'cuesta' ), 'flow_ambiguous: sin producto pregunta cuál' );
			v4_readonly( $world );
			// Sin el texto original (cifras redactadas): no se adivina el monto.
			$masked = new V4World( v4_data() );
			v4_say_masked( $masked, v4_process( $masked ), 'un limpiador máximo 100.000' );
			v4_check( str_contains( $masked->last_bot(), 'No alcancé a leer tu presupuesto con seguridad' ) && ! str_contains( $masked->last_bot(), 'cuesta' ), 'flow_ambiguous: con las cifras redactadas pide repetir el tope' );
			v4_readonly( $masked );
			return implode( '|', $out ) . '|' . $world->last_bot() . '|' . $masked->last_bot();
		},
		// Dos productos con un tope: si juntos se pasan no hay selección y se pide permiso; si caben, se ofrece la que mejor aprovecha el tope.
		'flow_combo'     => static function (): string {
			$world = new V4World( v4_data() );
			$turn  = v4_process( $world );
			v4_say( $world, $turn, 'un limpiador y un tónico, máximo 120 mil' );
			$reply = $world->last_bot();
			v4_check( str_contains( $reply, 'Cada producto cabe por separado, pero juntos superan tu presupuesto' ) && str_contains( $reply, '¿Me autorizas a ampliar el presupuesto' ), 'flow_combo: dos artículos baratos que juntos se pasan no forman selección y se pide permiso' );
			v4_check( ! str_contains( $reply, 'En conjunto entran' ) && 0 === $world->quotes && null === $world->cart, 'flow_combo: no la presenta como si cupiera ni abre una cotización' );
			$fits = new V4World( v4_data() );
			v4_say( $fits, v4_process( $fits ), 'un limpiador y un tónico, máximo 160 mil' );
			$text = $fits->last_bot();
			v4_check( str_contains( $text, 'Espuma limpiadora de té verde 150 ml cuesta ' . v4_money( 79900 ) ) && str_contains( $text, 'Tónico de artemisa 150 ml cuesta ' . v4_money( 79400 ) ) && str_contains( $text, 'En conjunto entran en tu presupuesto' ), 'flow_combo: con 160 mil ofrece la pareja que mejor lo aprovecha (79.900 + 79.400)' );
			v4_check( ! str_contains( $text, '107.200' ) && ! str_contains( $text, '103.800' ), 'flow_combo: no ofrece presentaciones que lo pasan' );
			$qty = new V4World( v4_data() );
			v4_say( $qty, v4_process( $qty ), 'dos limpiadores máximo 150 mil' );
			v4_check( str_contains( $qty->last_bot(), 'Con las cantidades que pides, en conjunto entran en tu presupuesto' ) && str_contains( $qty->last_bot(), 'Espuma limpiadora de té verde 120 ml cuesta ' . v4_money( 63900 ) ), 'flow_combo: la cantidad cuenta (2 × 63.900 caben en 150 mil)' );
			$over = new V4World( v4_data() );
			v4_say( $over, v4_process( $over ), 'dos limpiadores máximo 100 mil' );
			v4_check( str_contains( $over->last_bot(), 'no alcanza para todo lo que pides' ) && str_contains( $over->last_bot(), '¿Me autorizas a ampliar' ), 'flow_combo: con 100 mil dos limpiadores no caben y se pide permiso' );
			foreach ( array( $world, $fits, $qty, $over ) as $each ) {
				v4_readonly( $each );
			}
			return $reply . '|' . $text . '|' . $qty->last_bot() . '|' . $over->last_bot();
		},
		// El tope se guarda entre turnos: solo el número, calculado por el servidor, y un tope nuevo reemplaza al anterior.
		'memory'         => static function (): string {
			$world = new V4World( v4_data() );
			$turn  = v4_process( $world );
			v4_check( 'routine' === SimulatedAssistant::topic( '¿qué limpiador me recomiendas?' ), 'memory: la pregunta de seguimiento es una recomendación' );
			v4_say( $world, $turn, 'tengo 80 mil' );
			v4_check( str_contains( $world->last_bot(), '¿Qué producto o tipo de producto buscas?' ), 'memory: sin producto pregunta cuál' );
			v4_check( array( 'thread' ) === array_keys( $world->rows ) && 8000000 === $world->rows['thread']['cents'] && array( 'cents', 'at' ) === array_keys( $world->rows['thread'] ), 'memory: se guardó solo el número del tope, en centavos, con su hora' );
			v4_say( $world, $turn, '¿qué limpiador me recomiendas?' );
			$one = $world->last_bot();
			v4_check( str_contains( $one, 'Para tu presupuesto tengo estas opciones' ) && str_contains( $one, v4_money( 79900 ) ) && str_contains( $one, v4_money( 63900 ) ) && str_contains( $one, v4_money( 61100 ) ) && ! str_contains( $one, v4_money( 103800 ) ), 'memory: el segundo turno usa el tope del primero' );
			// Un tope nuevo reemplaza al anterior.
			v4_say( $world, $turn, 'tengo 65 mil' );
			v4_check( 6500000 === $world->rows['thread']['cents'], 'memory: el tope nuevo reemplaza al anterior' );
			v4_say( $world, $turn, '¿qué limpiador me recomiendas?' );
			$two = $world->last_bot();
			v4_check( str_contains( $two, v4_money( 63900 ) ) && str_contains( $two, v4_money( 61100 ) ) && ! str_contains( $two, v4_money( 79900 ) ), 'memory: la recomendación usa el tope nuevo' );
			// «Menos de» guarda el límite ya sin su borde; un monto ambiguo no se guarda ni borra el vigente.
			v4_say( $world, $turn, 'tengo 80' );
			v4_check( 6500000 === $world->rows['thread']['cents'], 'memory: un monto ambiguo no cambia el tope guardado' );
			v4_say( $world, $turn, 'un limpiador menos de 50 mil' );
			v4_check( 4999999 === $world->rows['thread']['cents'], 'memory: «menos de» guarda un centavo menos que el límite' );
			// «Sin límite» y «olvida el presupuesto» lo borran.
			foreach ( array( 'sin límite', 'olvida el presupuesto' ) as $forget ) {
				v4_say( $world, $turn, 'tengo 80 mil' );
				v4_check( array() !== $world->rows, 'memory: hay tope antes de «' . $forget . '»' );
				v4_say( $world, $turn, $forget );
				v4_check( array() === $world->rows && str_contains( $world->last_bot(), 'ya no uso un tope de presupuesto' ), 'memory: «' . $forget . '» borra el tope' );
				v4_say( $world, $turn, '¿qué limpiador me recomiendas?' );
				v4_check( ! str_contains( $world->last_bot(), 'Para tu presupuesto' ) && ! str_contains( $world->last_bot(), 'supera tu presupuesto' ), 'memory: sin tope guardado la recomendación no filtra' );
			}
			// Una rutina completa sigue su camino aunque haya tope.
			v4_say( $world, $turn, 'tengo 80 mil' );
			v4_say( $world, $turn, 'quiero una rutina para piel grasa' );
			v4_check( ! str_contains( $world->last_bot(), 'Para tu presupuesto' ), 'memory: una rutina no se trata como una lista dentro del tope' );
			v4_readonly( $world );
			return $one . '|' . $two . '|' . json_encode( $world->rows );
		},
		// El tope guardado caduca a las dos horas y la memoria falla en seguro.
		'expiry'         => static function (): string {
			$world = new V4World( v4_data() );
			$turn  = v4_process( $world );
			v4_say( $world, $turn, 'tengo 80 mil' );
			$world->time = $world->time->modify( '+' . ( BudgetMemory::TTL - 1 ) . ' seconds' );
			v4_say( $world, $turn, '¿qué limpiador me recomiendas?' );
			v4_check( str_contains( $world->last_bot(), 'Para tu presupuesto tengo estas opciones' ), 'expiry: a un segundo de las dos horas todavía se usa' );
			$world->time = $world->time->modify( '+2 seconds' );
			v4_say( $world, $turn, '¿qué limpiador me recomiendas?' );
			v4_check( ! str_contains( $world->last_bot(), 'Para tu presupuesto' ) && array() === $world->rows, 'expiry: pasadas las dos horas ya no se usa y se borra' );
			// Un tope vuelto a decir arranca otra vez las dos horas.
			v4_say( $world, $turn, 'tengo 80 mil' );
			$world->time = $world->time->modify( '+3600 seconds' );
			v4_say( $world, $turn, 'tengo 90 mil' );
			$world->time = $world->time->modify( '+5400 seconds' );
			v4_say( $world, $turn, '¿qué limpiador me recomiendas?' );
			v4_check( str_contains( $world->last_bot(), 'Para tu presupuesto tengo estas opciones' ) && 9000000 === $world->rows['thread']['cents'], 'expiry: un tope nuevo reinicia la caducidad' );
			// La memoria sola: una fila rota, vencida o una lectura que falla no inventan un tope.
			$now = 1000000;
			$mem = new BudgetMemory( static fn( string $t ): mixed => 'x', static function ( string $t, ?array $r ): void {}, static fn(): int => $now );
			v4_check( null === $mem->get( 't' ), 'expiry: una fila ilegible no es un tope' );
			$bad = new BudgetMemory( static fn( string $t ): mixed => throw new RuntimeException( 'down' ), static function ( string $t, ?array $r ): void {}, static fn(): int => $now );
			v4_check( null === $bad->get( 't' ), 'expiry: si el almacén falla no hay tope' );
			$rows = array( 't' => array( 'cents' => 5000000, 'at' => $now + 600 ) );
			$fut  = new BudgetMemory( static fn( string $t ): mixed => $rows[ $t ] ?? null, static function ( string $t, ?array $r ) use ( &$rows ): void {
				unset( $rows[ $t ] );
			}, static fn(): int => $now );
			v4_check( null === $fut->get( 't' ) && array() === $rows, 'expiry: una fila con hora futura se descarta' );
			$fut->set( '', 100 );
			v4_check( null === $fut->get( '' ), 'expiry: sin hilo no hay memoria' );
			return 'expiry';
		},
		// Una interrupción antes de entregar se deshace entera; el reintento responde una vez y lo repetido no escribe de nuevo.
		'interrupted'    => static function (): string {
			$world            = new V4World( v4_data() );
			$world->fail_send = true;
			$turn             = v4_process( $world );
			$text             = 'un limpiador, tengo 80 mil';
			$world->customer( $text );
			$world->raw = $text;
			$t          = $world->thread_state;
			$caught     = false;
			try {
				$turn->handle( $t->id, $t->team_id, $t->generation, $t->version, $text );
			} catch ( RuntimeException $error ) {
				$caught = 'interrupted' === $error->getMessage();
			}
			v4_check( $caught && array() === $world->bodies( 'bot' ) && array() === $world->replies() && 0 === $world->quotes && null === $world->cart, 'interrupted: la interrupción deshace el turno y no deja nada de la recomendación' );
			// El mismo evento se reintenta con la misma versión del hilo: responde una sola vez.
			$turn->handle( $t->id, $t->team_id, $t->generation, $t->version, $text );
			$world->deliver();
			$first = $world->last_bot();
			v4_check( 1 === count( $world->replies() ) && str_contains( $first, 'Para tu presupuesto tengo estas opciones' ), 'interrupted: el reintento responde una sola vez' );
			$before = $world->signature();
			$turn->handle( $t->id, $t->team_id, $t->generation, $t->version, $text );
			v4_check( $before === $world->signature(), 'interrupted: repetir el mismo evento no escribe de nuevo' );
			$clean = new V4World( v4_data() );
			v4_say( $clean, v4_process( $clean ), $text );
			v4_check( $clean->last_bot() === $first, 'interrupted: el reintento da lo mismo que un estado limpio' );
			v4_readonly( $world );
			return $world->signature();
		},
		// El tope se olvida cuando el hilo se resuelve o pasa a una asesora, con el historial real y sin tocar otros hilos.
		'forget_state'   => static function (): string {
			$signature = '';
			v4_with_store(
				static function ( $db, $work, $audit, $crypto ) use ( &$signature ): void {
					$rows   = array();
					$memory = v4_memory( $rows );
					$store  = new \BSC\Chat\Infrastructure\Db\ChatStore( $db, $work, $crypto, $audit, static fn( string $thread ) => $memory->clear( $thread ) );
					$a      = $store->thread( $store->identity( new Identity( 'whatsapp', 'acct', 'subject-a' ) )->id, 1 );
					$b      = $store->thread( $store->identity( new Identity( 'whatsapp', 'acct', 'subject-b' ) )->id, 1 );
					$c      = $store->thread( $store->identity( new Identity( 'whatsapp', 'acct', 'subject-c' ) )->id, 1 );
					$now    = new DateTimeImmutable( '2026-01-01 10:00:00', new DateTimeZone( 'UTC' ) );
					foreach ( array( $a, $b, $c ) as $thread ) {
						$memory->set( $thread->id, 8000000 );
					}
					v4_check( 3 === count( $rows ), 'forget_state: arranca con tres topes' );
					// Un mensaje nuevo no cambia el estado: el tope sigue.
					$a = $store->append( $a->id, 1, new Message( 1, 'customer', 'text', 'hola', Delivery::Received ), $a->version );
					v4_check( 8000000 === $memory->get( $a->id ), 'forget_state: un mensaje no borra el tope' );
					// Pasar a una asesora: solo se borra el de ese hilo.
					$waiting = $a->request_human( 'asesora_decide', $now );
					$store->save( $waiting, $a->version );
					v4_check( null === $memory->get( $a->id ) && 8000000 === $memory->get( $b->id ) && 8000000 === $memory->get( $c->id ), 'forget_state: la derivación borra solo el tope de su hilo' );
					// Una persona lo toma y lo resuelve: el hilo B ya no conserva el suyo y C sigue.
					$taken = $b->take( 10 );
					$store->save( $taken, $b->version );
					v4_check( null === $memory->get( $b->id ) && 8000000 === $memory->get( $c->id ), 'forget_state: tomar el hilo borra el tope de ese hilo' );
					$memory->set( $b->id, 5000000 );
					$store->save( $taken->resolve( $now ), $taken->version );
					v4_check( null === $memory->get( $b->id ) && 8000000 === $memory->get( $c->id ), 'forget_state: resolver borra el tope de ese hilo y no el de otro' );
					// Un tope nuevo después de resolver es un tope nuevo: se guarda y vive su propio tiempo.
					$memory->set( $b->id, 3000000 );
					v4_check( 3000000 === $memory->get( $b->id ), 'forget_state: tras resolver se puede guardar un tope nuevo' );
					// Si el aviso falla, el cambio de estado se guarda igual.
					$noisy  = new \BSC\Chat\Infrastructure\Db\ChatStore(
						$db,
						$work,
						$crypto,
						$audit,
						static function ( string $thread ): void {
							throw new RuntimeException( 'fallo del aviso' );
						}
					);
					$fresh  = $noisy->get( $c->id, 1 );
					$noisy->save( $fresh->request_human( 'asesora_decide', $now ), $fresh->version );
					v4_check( ConversationState::Waiting === $noisy->get( $c->id, 1 )->state, 'forget_state: un fallo del aviso no impide el cambio de estado' );
					$signature = 'ok';
				}
			);
			return $signature;
		},
		// La retirada (BAJA01) y el borrado de privacidad olvidan el tope: los dos puntos del módulo lo llaman, uno por hilo.
		'forget_wiring'  => static function (): string {
			$module = (string) file_get_contents( __DIR__ . '/../../src/Module.php' );
			v4_check( 1 === preg_match( '/private static function withdraw\(.*?\): void \{\s*self::forget_budget\( \$thread->id \);/s', $module ), 'forget_wiring: la retirada olvida el tope del hilo antes de cualquier salida' );
			v4_check( 1 === preg_match( '/private static function unlink_identity\(.*?\): void \{\s*foreach \( \$thread_ids as \$thread_id \) \{\s*self::forget_budget\( \$thread_id \);/s', $module ), 'forget_wiring: el borrado de datos olvida el tope de cada hilo de la identidad' );
			v4_check( 1 === preg_match( '/new ChatStore\( self::db\(\), self::work\(\), self::crypto\(\), self::audit\(\), static fn\( string \$thread \) => self::forget_budget\( \$thread \) \)/', $module ), 'forget_wiring: el historial avisa al resolver o pasar a una asesora' );
			v4_check( 1 === preg_match( '/private static function forget_budget\( string \$thread \): void \{\s*self::budget_memory\(\)->clear\( \$thread \);/', $module ), 'forget_wiring: el olvido borra el tope con la misma memoria que lo guarda' );
			$privacy = (string) file_get_contents( __DIR__ . '/../../src/Infrastructure/Db/PrivacyStore.php' );
			v4_check( str_contains( $privacy, '( $this->unlink )( (string) $id,' ), 'forget_wiring: el borrado de datos sigue llamando a unlink_identity con los hilos de la identidad' );
			return 'ok';
		},
		// Dos hilos no se cruzan: guardar, vencer y borrar uno no afecta al otro.
		'forget_two'     => static function (): string {
			$rows   = array();
			$memory = v4_memory( $rows );
			$memory->set( 'hilo-a', 8000000 );
			$memory->set( 'hilo-b', 5000000 );
			v4_check( 8000000 === $memory->get( 'hilo-a' ) && 5000000 === $memory->get( 'hilo-b' ), 'forget_two: cada hilo conserva su tope' );
			$memory->set( 'hilo-a', 3000000 );
			v4_check( 3000000 === $memory->get( 'hilo-a' ) && 5000000 === $memory->get( 'hilo-b' ), 'forget_two: un tope nuevo reemplaza solo al de su hilo' );
			$memory->clear( 'hilo-a' );
			v4_check( null === $memory->get( 'hilo-a' ) && 5000000 === $memory->get( 'hilo-b' ), 'forget_two: olvidar un hilo no toca al otro' );
			$memory->clear( 'hilo-sin-tope' );
			$memory->clear( '' );
			v4_check( null === $memory->get( 'hilo-sin-tope' ) && 5000000 === $memory->get( 'hilo-b' ), 'forget_two: olvidar un hilo sin tope o sin id no hace nada' );
			$late = v4_memory( $rows, 1000 + BudgetMemory::TTL );
			v4_check( null === $late->get( 'hilo-b' ) && array() === $rows, 'forget_two: pasadas las dos horas el tope de cada hilo vence por su cuenta' );
			return json_encode( $rows );
		},
	);
}

try {
	v4_data();
	$scenarios = v4_scenarios();
	$first     = array();
	foreach ( $scenarios as $label => $run ) {
		$first[ $label ] = $run();
	}
	foreach ( array_reverse( $scenarios, true ) as $label => $run ) {
		v4_check( $first[ $label ] === $run(), 'repetición sin residuos: ' . $label );
	}
	foreach ( $scenarios as $label => $run ) {
		v4_check( $first[ $label ] === $run(), 'repetición directa: ' . $label );
	}
	echo 'VENTA04 OK: ' . count( $scenarios ) . " escenarios sobre la tienda ficticia de la semilla 42, directo, invertido y repetido.\n";
	exit( 0 );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'VENTA04 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	exit( 1 );
}
