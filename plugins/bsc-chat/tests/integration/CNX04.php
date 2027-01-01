<?php
/**
 * CNX04 · Cadena de posventa: pregunta de entrega, incidencia, guía de uso y reseña sobre el mismo pedido.
 *
 * `AskAboutDelivery`, `RecordDeliveryReply`, `OpenIssue`, `Transfer`, `OfferGuide` y `RequestReview` son los reales. El
 * libro de entregas, los hilos y la transacción (con reversión) son dobles en memoria; el SQL lo cubre POS02.
 * La encuesta no entra: `Survey` todavía no tiene hechos conectados a la marca de caso del pedido.
 *
 * @package BSC\Chat\Tests
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
spl_autoload_register(
	static function ( string $class ) use ( $root ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			require_once $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);
require_once $root . '/tests/Fakes/FixedClock.php';

use BSC\Chat\Application\AfterSales\AskAboutDelivery;
use BSC\Chat\Application\AfterSales\OfferGuide;
use BSC\Chat\Application\AfterSales\OpenIssue;
use BSC\Chat\Application\AfterSales\RecordDeliveryReply;
use BSC\Chat\Application\AfterSales\RequestReview;
use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\RichMessage;
use BSC\Chat\Ports\AuditStore;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\DeliveryLedger;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Tests\Fakes\FixedClock;

const C4_THREAD = '44444444-4444-4444-8444-444444444444';
const C4_NOW    = '2027-03-10T14:00:00Z';

function c4_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'CNX04: ' . $message );
	}
}

/** Todo el estado vive en `$db` para que la transacción pueda revertirlo. */
final class C4World implements DeliveryLedger, ConversationStore, UnitOfWork, ContactFacts, ReplyComposer {
	public array $db;
	public bool $audit_down  = false;
	public bool $withdrawn   = false;
	public bool $returned    = false;
	private int $depth       = 0;
	public FixedClock $clock;

	public function __construct( private string $root ) {
		$this->clock = new FixedClock( new DateTimeImmutable( C4_NOW ) );
		$this->db    = array(
			'threads'  => array( C4_THREAD => new Conversation( C4_THREAD, 'identity', 1 ) ),
			'messages' => array(),
			'outbox'   => array(),
			'rows'     => array(),
			'cases'    => array(),
			'marks'    => array(),
			'confirm'  => array(),
			'care'     => array(),
			'codes'    => array(),
		);
	}

	// Transacción.
	public function run( callable $operation ): mixed {
		$before = $this->db;
		++$this->depth;
		try {
			return $operation();
		} catch ( Throwable $error ) {
			$this->db = $before;
			throw $error;
		} finally {
			--$this->depth;
		}
	}
	public function run_or_join( callable $operation ): mixed {
		return $this->depth > 0 ? $operation() : $this->run( $operation );
	}

	// Libro de entregas.
	public function order( int $order_id ): ?array {
		return array(
			'id'                 => $order_id,
			'number'             => (string) $order_id,
			'status'             => 'completed',
			'paid'               => true,
			'customer_id'        => 55,
			'kind'               => 'ship',
			'code'               => $this->db['codes'][ $order_id ] ?? '123456789012',
			'link'               => 'https://www.servientrega.com/rastreo?guia=123456789012',
			'saved_at'           => $this->clock->now()->getTimestamp() - 5 * 86400,
			'mail'               => false,
			'case_open'          => isset( $this->db['marks'][ $order_id ] ),
			'delivery_confirmed' => isset( $this->db['confirm'][ $order_id ] ),
			'thread_mark'        => C4_THREAD,
		);
	}
	public function owner( int $order_id, array $order ): ?array {
		return array(
			'thread_id' => C4_THREAD,
			'team_id'   => 1,
			'channel'   => 'whatsapp',
		);
	}
	public function row( int $order_id, bool $lock = false ): ?array {
		return $this->db['rows'][ $order_id ] ?? null;
	}
	public function ask( int $order_id, string $key, string $thread_id ): string {
		if ( isset( $this->db['rows'][ $order_id ] ) ) {
			return self::SAME;
		}
		$this->db['rows'][ $order_id ] = array( 'state' => self::ASKED, 'thread_id' => $thread_id, 'key' => $key );
		return self::FIRST;
	}
	public function answer( int $order_id, string $state, int $actor_id ): string {
		if ( ! isset( $this->db['rows'][ $order_id ] ) ) {
			return self::MISSING;
		}
		$now = $this->db['rows'][ $order_id ]['state'];
		if ( $now === $state ) {
			return self::SAME;
		}
		if ( self::ISSUE === $now ) {
			return self::CONFLICT;
		}
		$this->db['rows'][ $order_id ]['state'] = $state;
		return self::CHANGED;
	}
	public function claim_case( int $order_id, string $reason, string $thread_id, int $actor_id ): string {
		if ( isset( $this->db['cases'][ $order_id . ':' . $reason ] ) ) {
			return self::SAME;
		}
		$this->db['cases'][ $order_id . ':' . $reason ] = true;
		return self::FIRST;
	}
	public function mark_case( int $order_id, string $reason ): bool {
		$this->db['marks'][ $order_id ] = $reason;
		return true;
	}
	public function confirm( int $order_id, string $origin, int $at ): bool {
		$this->db['confirm'][ $order_id ] ??= array( 'at' => gmdate( 'Y-m-d\TH:i:s\Z', $at ), 'origin' => $origin );
		return true;
	}
	public function confirmation( int $order_id ): ?array {
		return $this->db['confirm'][ $order_id ] ?? null;
	}
	public function note( int $order_id, string $text ): void {}
	public function candidates( int $limit, int $days, Closure $due_of ): array {
		return array();
	}

	// Hilos.
	public function identity( Identity $identity ): Identity {
		throw new LogicException( 'identity' );
	}
	public function thread( string $identity_id, int $team_id ): Conversation {
		throw new LogicException( 'thread' );
	}
	public function get( string $id, int $team_id ): ?Conversation {
		$thread = $this->db['threads'][ $id ] ?? null;
		return null !== $thread && $thread->team_id === $team_id ? $thread : null;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->db['threads'][ $thread->id ]->assert_version( $expected );
		$this->db['threads'][ $thread->id ] = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->db['threads'][ $id ]->assert_version( $expected );
		$this->db['messages'][]      = $message;
		$this->db['threads'][ $id ]  = $this->db['threads'][ $id ]->next_message();
		return $this->db['threads'][ $id ];
	}
	public function messages( string $id, int $team_id, int $after ): array {
		return $this->db['messages'];
	}
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}
	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}

	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		return array( 'authorized' => true, 'withdrawn' => $this->withdrawn, 'purchased' => false, 'issue_open' => false );
	}

	public function render( string $template, array $variables = array() ): string {
		$values = array();
		foreach ( $variables as $name => $value ) {
			$values[ '{{' . $name . '}}' ] = $value;
		}
		return trim( strtr( (string) file_get_contents( $this->root . '/messages/es_CO/' . $template . '.md' ), $values ) );
	}

	// Casos de uso reales.
	private function enabled(): Closure {
		return static fn(): bool => true;
	}
	private function issue(): OpenIssue {
		$audit = new class( $this ) implements AuditStore {
			public function __construct( private C4World $world ) {}
			public function append( Change $change ): void {
				if ( $this->world->audit_down ) {
					$this->world->audit_down = false;
					throw new RuntimeException( 'audit_down' );
				}
			}
		};
		$off      = static fn(): bool => false;
		$transfer = new Transfer( $this, $this, $off, $off, $off, $this->clock, static function (): void {} );
		return new OpenIssue( $this, $transfer, $this, $this, $audit, $this->clock, $this->enabled(), static fn(): string => '' );
	}
	public function asking(): AskAboutDelivery {
		return new AskAboutDelivery(
			$this,
			$this,
			$this,
			$this,
			$this->clock,
			function ( Conversation $thread, RichMessage $question ): void {
				$this->db['outbox'][] = $question->text;
			},
			$this->enabled(),
			static fn(): bool => true,
			static fn(): int => 3
		);
	}
	public function reply(): RecordDeliveryReply {
		return new RecordDeliveryReply(
			$this,
			$this->issue(),
			$this,
			$this,
			$this,
			$this->clock,
			function (): void {
				$this->db['outbox'][] = end( $this->db['messages'] )->body;
			},
			$this->enabled(),
			static fn(): ?string => null
		);
	}
	public function button( int $order_id, string $choice ): string {
		return AskAboutDelivery::question( $order_id, $this->db['rows'][ $order_id ]['key'], '-' )->wire_id( $choice );
	}
	public function guide(): OfferGuide {
		return new OfferGuide(
			$this,
			$this,
			$this,
			$this->clock,
			$this,
			$this->enabled(),
			static fn(): bool => true,
			static fn( int $id ): array => array( 'person' => str_repeat( 'a', 64 ) ),
			fn(): array => array( array( 'product_id' => 11, 'name' => 'Sérum sintético', 'returned' => $this->returned ) ),
			static fn(): array => array( 'routine_step' => 'sérum', 'warnings' => array(), 'complete' => true, 'missing' => array() ),
			fn( int $id ): array => $this->db['care'][ $id ] ?? array(),
			function ( int $id, string $step, ?string $from, ?string $to, string $thread ): bool {
				if ( ( $this->db['care'][ $id ][ $step ]['state'] ?? null ) !== $from ) {
					return false;
				}
				if ( null === $to ) {
					unset( $this->db['care'][ $id ][ $step ] );
				} else {
					$this->db['care'][ $id ][ $step ] = array( 'state' => $to, 'thread_id' => $thread );
				}
				return true;
			},
			static fn(): string => 'opened'
		);
	}
	public function review(): RequestReview {
		$guide = $this->guide();
		$props = new ReflectionObject( $guide );
		return new RequestReview(
			$guide,
			$this->clock,
			$props->getProperty( 'read' )->getValue( $guide ),
			$props->getProperty( 'move' )->getValue( $guide ),
			static fn(): int => 3,
			static fn(): string => 'https://tienda.example.com/resena/1',
			static fn(): bool => true
		);
	}

	/** Mensajes internos del hilo (notas al equipo). */
	public function notes(): int {
		return count( array_filter( $this->db['messages'], static fn( Message $m ): bool => Delivery::Internal === $m->delivery ) );
	}
	public function later(): void {
		$this->clock->set( $this->clock->now()->modify( '+4 days' ) );
	}
}

/** Mundo con el pedido 1234 ya preguntado. */
function c4_world( string $root ): C4World {
	$w = new C4World( $root );
	c4_check( AskAboutDelivery::ASKED === $w->asking()->handle( 1234 ), 'no preguntó por la entrega.' );
	return $w;
}

/** Ni guía ni reseña producen texto para la clienta. */
function c4_silent( C4World $w, string $status, string $reason, string $label ): void {
	foreach ( array( 'guía' => $w->guide()->before_send( 1234 ), 'reseña' => $w->review()->before_send( 1234 ) ) as $kind => $result ) {
		c4_check( $status === $result['status'] && $reason === $result['reason'], $label . ' · ' . $kind . ': ' . $result['status'] . '/' . ( $result['reason'] ?? '' ) );
		c4_check( ! isset( $result['text'] ), $label . ' · ' . $kind . ': no debe haber texto.' );
	}
}

// «No llegó»: una interrupción no deja nada a medias; el reintento y las repeticiones dejan un solo caso.
$w             = c4_world( $root );
$press         = $w->button( 1234, AskAboutDelivery::REPLY_MISSING );
$before        = $w->db;
$w->audit_down = true;
try {
	$w->reply()->handle( 1234, $press, C4_THREAD );
	c4_check( false, 'la interrupción debía propagarse.' );
} catch ( RuntimeException $error ) {
	c4_check( 'audit_down' === $error->getMessage(), 'error inesperado: ' . $error->getMessage() );
}
c4_check( $before == $w->db, 'la interrupción dejó escrituras.' );
c4_check( RecordDeliveryReply::OPENED === $w->reply()->handle( 1234, $press, C4_THREAD ), 'el reintento debía abrir el caso.' );
$sent = count( $w->db['outbox'] );
c4_check( RecordDeliveryReply::DUPLICATE === $w->reply()->handle( 1234, $press, C4_THREAD ), 'la repetición debía ser duplicada.' );
c4_check( 1 === count( $w->db['cases'] ) && 1 === $w->notes() && count( $w->db['outbox'] ) === $sent, 'se duplicó el caso, la nota o el mensaje.' );
c4_check( ConversationState::Waiting === $w->db['threads'][ C4_THREAD ]->state, 'el hilo debía pasar a una asesora.' );
c4_check( RecordDeliveryReply::CASE_OPEN === $w->reply()->handle( 1234, $w->button( 1234, AskAboutDelivery::REPLY_OK ), C4_THREAD ), 'un «todo bien» no cierra el caso.' );
c4_check( array() === $w->db['confirm'] && AskAboutDelivery::SETTLED === $w->asking()->handle( 1234 ), 'confirmó o volvió a preguntar.' );
$w->later();
c4_silent( $w, 'skip', 'unconfirmed', 'sin entrega confirmada' );

// «Sí» solo confirma la entrega consultada: ni otro pedido ni otra guía.
$w = c4_world( $root );
c4_check( AskAboutDelivery::ASKED === $w->asking()->handle( 5678 ), 'no preguntó por el segundo pedido.' );
$ok = $w->button( 1234, AskAboutDelivery::REPLY_OK );
c4_check( RecordDeliveryReply::INVALID === $w->reply()->handle( 5678, $ok, C4_THREAD ), 'el botón de un pedido no vale para otro.' );
$w->db['codes'][1234] = '999999999999';
c4_check( RecordDeliveryReply::STALE === $w->reply()->handle( 1234, $ok, C4_THREAD ), 'una guía nueva deja obsoleto el «sí».' );
c4_check( array() === $w->db['confirm'], 'se confirmó una entrega no consultada.' );

// Novedad después de confirmar: la reseña pendiente y la guía quedan canceladas.
$w = c4_world( $root );
c4_check( RecordDeliveryReply::CONFIRMED === $w->reply()->handle( 1234, $w->button( 1234, AskAboutDelivery::REPLY_OK ), C4_THREAD ), 'no confirmó.' );
c4_check( array( 1234 ) === array_keys( $w->db['confirm'] ), 'confirmó algo más que el pedido consultado.' );
c4_check( RecordDeliveryReply::OPENED === $w->reply()->handle( 1234, $w->button( 1234, AskAboutDelivery::REPLY_ISSUE ), C4_THREAD ), 'no abrió el caso.' );
$w->later();
c4_silent( $w, 'cancel', 'case_open', 'con incidencia' );
c4_check( 'cancelled' === $w->db['care'][1234]['guide']['state'] && 'cancelled' === $w->db['care'][1234]['review']['state'], 'el seguimiento no quedó cancelado.' );

// Baja y devolución impiden la reseña de una entrega confirmada.
foreach ( array( 'withdrawn', 'returned' ) as $flag ) {
	$w = c4_world( $root );
	$w->reply()->handle( 1234, $w->button( 1234, AskAboutDelivery::REPLY_OK ), C4_THREAD );
	$w->later();
	$w->$flag = true;
	c4_silent( $w, 'cancel', $flag, $flag );
}

// Pedir ayuda conserva el hilo, lo pasa a una asesora una sola vez y no abre un caso.
$w = c4_world( $root );
c4_check( RecordDeliveryReply::HANDOFF === $w->reply()->reply_text( 1234, 'necesito que alguien me ayude', C4_THREAD ), 'no pasó a asesora.' );
c4_check( RecordDeliveryReply::HANDOFF === $w->reply()->reply_text( 1234, 'necesito que alguien me ayude', C4_THREAD ), 'la repetición cambió el resultado.' );
c4_check( 1 === count( $w->db['threads'] ) && ConversationState::Waiting === $w->db['threads'][ C4_THREAD ]->state, 'el hilo no quedó en espera.' );
c4_check( 1 === $w->notes() && array() === $w->db['cases'] && array() === $w->db['marks'], 'duplicó la nota o abrió un caso.' );

echo "CNX04 OK\n";
