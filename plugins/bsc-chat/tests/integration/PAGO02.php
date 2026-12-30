<?php
/**
 * Contraentrega, cancelación y pago tardío (PAGO02).
 *
 * `ConfirmCod`, `CodConfirmation` y `CancelCart` reales. El libro del pedido es un adaptador sobre el MySQL desechable (filas,
 * reservas, avisos y salida) con transacciones reales, y los hilos y el reloj son dobles. Tras los escenarios en un proceso, varios
 * procesos reales compiten por lo mismo: preguntar, confirmar, confirmar frente a vencer, reponer y pago tardío.
 *
 * Datos sintéticos. Sin Wompi, sin red, sin mensajes, sin pedidos reales: no hay ningún puerto de reembolso, y la prueba
 * comprueba que nada lo pide. El texto de la ficha dice «reserva»: aquí es la reserva de existencias que acompaña a la confirmación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\CancelCart;
use BSC\Chat\Application\Sales\ConfirmCod;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\CodConfirmation;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\CartStore;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

$root = dirname( __DIR__, 2 );
spl_autoload_register(
	static function ( string $name ) use ( $root ): void {
		if ( str_starts_with( $name, 'BSC\\Chat\\' ) && ! str_starts_with( $name, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $name, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once $root . '/tests/Fakes/FixedClock.php';

const P2_NOW = 1781103600; // 2026-06-10 15:00 UTC.

/**
 * @param bool   $condition Condición.
 * @param string $what Qué se comprueba.
 * @throws RuntimeException Si no se cumple.
 */
function p2_check( bool $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'PAGO02: ' . $what );
	}
}

/** Compositor: lee el archivo de textos tal cual (réplica de `MarkdownReplies`). */
final class P2Copy implements ReplyComposer {
	/** @param string $root Raíz del módulo. */
	public function __construct( private string $root ) {}

	/**
	 * @param string                $template Plantilla.
	 * @param array<string, string> $variables Valores.
	 * @throws InvalidArgumentException Si algo no está autorizado.
	 */
	public function render( string $template, array $variables = array() ): string {
		if ( 'cod-confirm' !== $template || array( 'order' ) !== array_keys( $variables ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = (string) file_get_contents( $this->root . '/messages/es_CO/cod-confirm.md' );
		return trim( strtr( $text, array( '{{order}}' => (string) $variables['order'] ) ) );
	}
}

/** Hilos en memoria (uno por proceso). La transacción real de MySQL la gobierna `P2Work`. */
final class P2Threads implements ConversationStore {
	/** @var array<string,Conversation> */
	public array $threads = array();
	/** @var array<string,list<Message>> */
	public array $messages = array();

	public function identity( Identity $identity ): Identity {
		throw new LogicException( 'unused' );
	}

	public function thread( string $identity_id, int $team_id ): Conversation {
		throw new LogicException( 'unused' );
	}

	public function get( string $id, int $team_id ): ?Conversation {
		return 1 === $team_id ? ( $this->threads[ $id ] ?? null ) : null;
	}

	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->threads[ $thread->id ]->assert_version( $expected );
		$this->threads[ $thread->id ] = $thread;
	}

	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$current = $this->threads[ $id ];
		$current->assert_version( $expected );
		$next                    = $current->next_message();
		$this->threads[ $id ]    = $next;
		$this->messages[ $id ][] = $message;
		return $next;
	}

	public function messages( string $id, int $team_id, int $after ): array {
		return $this->messages[ $id ] ?? array();
	}

	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}

	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}

	/** @param string $thread Hilo. @return list<Message> Visibles para la clienta. */
	public function visible( string $thread ): array {
		return array_values( array_filter( $this->messages[ $thread ] ?? array(), static fn( Message $m ): bool => ! $m->is_internal() ) );
	}

	/** @param string $thread Hilo. @return list<Message> Avisos internos. */
	public function internal( string $thread ): array {
		return array_values( array_filter( $this->messages[ $thread ] ?? array(), static fn( Message $m ): bool => $m->is_internal() ) );
	}
}

/** Transacción real de MySQL; deshace también los hilos en memoria. Reintenta ante interbloqueo. */
final class P2Work implements UnitOfWork {
	/** @param mysqli $db Conexión. @param P2Threads $threads Hilos. */
	public function __construct( private mysqli $db, private P2Threads $threads ) {}

	public function run_or_join( callable $operation ): mixed {
		return $this->run( $operation );
	}

	public function run( callable $operation ): mixed {
		for ( $try = 0; ; ++$try ) {
			$before = array( $this->threads->threads, $this->threads->messages );
			$this->db->query( 'START TRANSACTION' );
			try {
				$result = $operation();
				$this->db->query( 'COMMIT' );
				return $result;
			} catch ( Throwable $error ) {
				$this->db->query( 'ROLLBACK' );
				list( $this->threads->threads, $this->threads->messages ) = $before;
				if ( $error instanceof mysqli_sql_exception && in_array( $error->getCode(), array( 1213, 1205 ), true ) && $try < 5 ) {
					continue;
				}
				throw $error;
			}
		}
	}
}

/** Libro del pedido sobre MySQL, con el contrato de `ConfirmCod`, más la reserva. Cada llamada es una consulta real. */
final class P2Ledger {
	public bool $fail_alert   = false;
	public bool $fail_note    = false;
	public bool $fail_enqueue = false;
	public bool $fail_move    = false;
	public ?int $stock_reads  = 0;

	/** @param mysqli $db Conexión. @param string $p Prefijo. */
	public function __construct( private mysqli $db, private string $p ) {}

	/** @return array<string,string> Nombres de tabla sin prefijo y su definición. */
	public static function schema(): array {
		return array(
			'orders'   => 'id INT NOT NULL PRIMARY KEY, number VARCHAR(12) NOT NULL, status VARCHAR(20) NOT NULL, method VARCHAR(12) NOT NULL, kind VARCHAR(8) NOT NULL, created_at BIGINT NOT NULL, dispatched TINYINT NOT NULL DEFAULT 0, total_cents INT NOT NULL, stock_ok TINYINT NULL, thread CHAR(36) NOT NULL',
			'rows'     => 'order_id INT NOT NULL PRIMARY KEY, state VARCHAR(12) NOT NULL, reason VARCHAR(20) NOT NULL, thread_id CHAR(36) NOT NULL, asked_at BIGINT NOT NULL, origin VARCHAR(16) NOT NULL, actor INT NOT NULL',
			'holds'    => 'order_id INT NOT NULL PRIMARY KEY, state VARCHAR(10) NOT NULL, until_at BIGINT NOT NULL, at BIGINT NOT NULL',
			'log'      => 'id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, order_id INT NOT NULL, kind VARCHAR(12) NOT NULL, detail VARCHAR(120) NOT NULL',
			'releases' => 'cart_id VARCHAR(40) NOT NULL PRIMARY KEY',
		);
	}

	/**
	 * Crea un pedido contraentrega con su hilo.
	 *
	 * @param int                 $id Pedido.
	 * @param array<string,mixed> $o Cambios.
	 */
	public function seed( int $id, array $o = array() ): void {
		$v = $o + array(
			'status'      => 'processing',
			'method'      => 'cod',
			'kind'        => 'ship',
			'created_at'  => P2_NOW,
			'dispatched'  => 0,
			'total_cents' => 250000,
			'stock_ok'    => 'NULL',
			'thread'      => sprintf( '00000000-0000-4000-8000-%012d', $id ),
		);
		$this->q(
			sprintf(
				"INSERT INTO `%sorders` VALUES (%d,'%d','%s','%s','%s',%d,%d,%d,%s,'%s')",
				$this->p,
				$id,
				$id,
				$v['status'],
				$v['method'],
				$v['kind'],
				$v['created_at'],
				$v['dispatched'],
				$v['total_cents'],
				$v['stock_ok'],
				$v['thread']
			)
		);
	}

	/** @param string $sql Consulta. */
	public function q( string $sql ): mysqli_result|bool {
		return $this->db->query( $sql );
	}

	/** @param string $sql Consulta de un valor. */
	public function one( string $sql ): ?string {
		$r   = $this->db->query( $sql );
		$row = $r instanceof mysqli_result ? $r->fetch_row() : null;
		return is_array( $row ) && null !== $row[0] ? (string) $row[0] : null;
	}

	/** @param int $order Pedido. @param string $kind Tipo. @return int Cantidad en el registro. */
	public function count( int $order, string $kind ): int {
		return (int) $this->one( "SELECT COUNT(*) FROM `{$this->p}log` WHERE order_id={$order} AND kind='{$kind}'" );
	}

	/** @param string $kind Tipo. @param int $order Pedido. @param string $detail Detalle. */
	public function log( string $kind, int $order, string $detail = '' ): void {
		$this->q( "INSERT INTO `{$this->p}log` (order_id,kind,detail) VALUES ({$order},'{$kind}','" . $this->db->real_escape_string( $detail ) . "')" );
	}

	/** Funciones del contrato. @return array<string,callable> */
	public function functions(): array {
		return array(
			'order'      => function ( int $id ): ?array {
				$r   = $this->db->query( "SELECT * FROM `{$this->p}orders` WHERE id={$id}" );
				$row = $r instanceof mysqli_result ? $r->fetch_assoc() : null;
				return is_array( $row ) ? array(
					'id'          => (int) $row['id'],
					'number'      => $row['number'],
					'status'      => $row['status'],
					'method'      => $row['method'],
					'kind'        => $row['kind'],
					'created_at'  => (int) $row['created_at'],
					'dispatched'  => '1' === $row['dispatched'],
					'total_cents' => (int) $row['total_cents'],
					'customer_id' => 5,
				) : null;
			},
			'owner'      => function ( int $id, array $order ): ?array {
				$t = $this->one( "SELECT thread FROM `{$this->p}orders` WHERE id={$id}" );
				return null === $t || '' === $t ? null : array(
					'thread_id' => $t,
					'team_id'   => 1,
					'channel'   => 'whatsapp',
				);
			},
			'row'        => function ( int $id, bool $lock = false ): ?array {
				$r   = $this->db->query( "SELECT * FROM `{$this->p}rows` WHERE order_id={$id}" . ( $lock ? ' FOR UPDATE' : '' ) );
				$row = $r instanceof mysqli_result ? $r->fetch_assoc() : null;
				return is_array( $row ) ? array(
					'state'     => $row['state'],
					'reason'    => $row['reason'],
					'thread_id' => $row['thread_id'],
					'asked_at'  => (int) $row['asked_at'],
				) : null;
			},
			'move'       => function ( int $id, ?string $expected, string $state, string $reason, string $thread, string $origin, int $actor, int $at ): bool {
				if ( $this->fail_move ) {
					throw new RuntimeException( 'ledger_down' );
				}
				if ( null === $expected ) {
					$this->q( "INSERT IGNORE INTO `{$this->p}rows` VALUES ({$id},'{$state}','{$reason}','{$thread}',{$at},'{$origin}',{$actor})" );
				} else {
					$asked = CodConfirmation::ASKED === $state ? "asked_at={$at}," : '';
					$this->q( "UPDATE `{$this->p}rows` SET state='{$state}',reason='{$reason}',{$asked}origin='{$origin}',actor={$actor} WHERE order_id={$id} AND state='{$expected}' AND NOT (state='{$state}' AND reason='{$reason}')" );
				}
				return $this->db->affected_rows > 0;
			},
			'mark'       => function ( int $id, string $state, string $reason, string $origin, int $at ): bool {
				$this->log( 'mark', $id, $state . ':' . $reason );
				return true;
			},
			'alert'      => function ( int $id, string $reason ): void {
				if ( $this->fail_alert ) {
					throw new RuntimeException( 'alert_down' );
				}
				$this->log( 'alert', $id, $reason );
			},
			'note'       => function ( int $id, string $text ): void {
				if ( $this->fail_note ) {
					throw new RuntimeException( 'note_down' );
				}
				$this->log( 'note', $id, $text );
			},
			'unasked'    => function ( int $limit, int $days, Closure $due_of ): array {
				$out = array();
				$r   = $this->db->query( "SELECT o.id FROM `{$this->p}orders` o LEFT JOIN `{$this->p}rows` w ON w.order_id=o.id WHERE w.order_id IS NULL ORDER BY o.id" );
				while ( $r instanceof mysqli_result && ( $row = $r->fetch_row() ) ) {
					$order = $this->functions()['order']( (int) $row[0] );
					if ( null !== $order && $due_of( $order ) ) {
						$out[] = (int) $row[0];
					}
				}
				return array_slice( $out, 0, $limit );
			},
			'pending'    => function ( int $limit, Closure $due_of ): array {
				$out = array();
				$r   = $this->db->query( "SELECT order_id,state,asked_at FROM `{$this->p}rows` WHERE state='asked' ORDER BY order_id" );
				while ( $r instanceof mysqli_result && ( $row = $r->fetch_assoc() ) ) {
					if ( $due_of( array( 'state' => $row['state'], 'asked_at' => (int) $row['asked_at'] ) ) ) {
						$out[] = (int) $row['order_id'];
					}
				}
				return array_slice( $out, 0, $limit );
			},
			'hold'       => function ( int $id, string $action, int $until, int $at ): bool {
				if ( CodConfirmation::HOLD_TAKE === $action ) {
					$this->q( "INSERT IGNORE INTO `{$this->p}holds` VALUES ({$id},'held',{$until},{$at})" );
				} else {
					$to = CodConfirmation::HOLD_KEEP === $action ? 'kept' : 'released';
					$this->q( "UPDATE `{$this->p}holds` SET state='{$to}',at={$at} WHERE order_id={$id} AND state='held'" );
				}
				return $this->db->affected_rows > 0;
			},
			'hold_state' => fn( int $id ): ?string => $this->one( "SELECT state FROM `{$this->p}holds` WHERE order_id={$id} FOR UPDATE" ),
			'stock'      => function ( int $id ): ?bool {
				++$this->stock_reads;
				$v = $this->one( "SELECT stock_ok FROM `{$this->p}orders` WHERE id={$id}" );
				return null === $v ? null : '1' === $v;
			},
		);
	}

	/** @param int $id Presupuesto. @return bool True solo la primera vez. */
	public function release( string $cart_id ): bool {
		$this->q( "INSERT IGNORE INTO `{$this->p}releases` VALUES ('" . $this->db->real_escape_string( $cart_id ) . "')" );
		return $this->db->affected_rows > 0;
	}
}

/** Todo lo que el servicio necesita, armado sobre una conexión. */
final class P2Env {
	public P2Ledger $ledger;
	public P2Threads $threads;
	public FixedClock $clock;
	public bool $enabled = true;
	public mixed $hours  = 24;
	public mixed $percent = 30;
	/** @var list<array{0:string,1:?string,2:string}> */
	public array $queue = array();
	/** @var list<string> */
	public array $outbox = array();

	/** @param mysqli $db Conexión. @param string $p Prefijo. @param int $now Reloj. */
	public function __construct( public mysqli $db, public string $p, int $now = P2_NOW ) {
		$this->ledger  = new P2Ledger( $db, $p );
		$this->threads = new P2Threads();
		$this->clock   = new FixedClock( new DateTimeImmutable( '@' . $now ) );
	}

	/** @param int $order Pedido; crea su hilo en memoria. @return string Hilo. */
	public function thread( int $order ): string {
		$id                        = sprintf( '00000000-0000-4000-8000-%012d', $order );
		$this->threads->threads[ $id ]  = new Conversation( $id, 'identity-' . $order, 1 );
		$this->threads->messages[ $id ] = array();
		return $id;
	}

	/** @param int $seconds Segundos. */
	public function advance( int $seconds ): void {
		$this->clock->set( $this->clock->now()->modify( '+' . $seconds . ' seconds' ) );
	}

	/** @param bool $with_hold Si lleva la reserva. */
	public function service( bool $with_hold = true ): ConfirmCod {
		$fns = $this->ledger->functions();
		if ( ! $with_hold ) {
			unset( $fns['hold'], $fns['hold_state'], $fns['stock'] );
		}
		return new ConfirmCod(
			$fns,
			$this->threads,
			new P2Work( $this->db, $this->threads ),
			new P2Copy( dirname( __DIR__, 2 ) ),
			$this->clock,
			function ( Conversation $thread, mixed $question, string $purpose ): void {
				if ( $this->ledger->fail_enqueue ) {
					throw new RuntimeException( 'queue_down' );
				}
				$this->ledger->log( 'out', (int) substr( $thread->id, -12 ), ( null === $question ? '-' : $question->ref ) . ':' . $purpose );
			},
			fn(): bool => $this->enabled,
			fn( string $channel, string $thread, int $team, string $purpose ): bool => 'shipping' === $purpose,
			fn(): mixed => $this->hours,
			fn(): mixed => $this->percent
		);
	}
}

/** Almacén de presupuestos en memoria: la segunda cancelación falla por versión, como el real. */
final class P2Carts implements CartStore {
	/** @var array<string,Cart> */
	public array $carts = array();

	public function current( string $thread_id ): ?Cart {
		return $this->carts[ $thread_id ] ?? null;
	}

	public function replace( Cart $cart, int $thread_version, int $cart_version ): void {
		$this->carts[ $cart->thread_id ] = $cart;
	}

	public function cancel( string $thread_id, int $thread_version, int $cart_version ): Cart {
		$old = $this->current( $thread_id );
		if ( null === $old || $old->version !== $cart_version ) {
			throw new OperationRejected( 'conflict' );
		}
		unset( $this->carts[ $thread_id ] );
		return new Cart( $old->id, $thread_id, $cart_version + 1, $old->lines );
	}

	public function order_ids( string $thread_id, int $offset, int $limit ): array {
		return array();
	}
}

/** @return Cart Presupuesto de una línea. @param string $id Id. @param string $thread Hilo. */
function p2_cart( string $id, string $thread ): Cart {
	$offer = new ProductOffer( 1, null, 'k', 'showroom', true, new Money( 100000, 'COP' ), 'Producto', 'https://bsc.invalid/p' );
	return new Cart( $id, $thread, 1, array( new CartLine( $offer, 1 ) ) );
}

/** Crea las tablas del prefijo. @param mysqli $db Conexión. @param string $p Prefijo. */
function p2_create( mysqli $db, string $p ): void {
	foreach ( P2Ledger::schema() as $name => $def ) {
		$db->query( "DROP TABLE IF EXISTS `{$p}{$name}`" );
		$db->query( "CREATE TABLE `{$p}{$name}` ({$def}) ENGINE=InnoDB" );
	}
}

/** Borra las tablas del prefijo. @param mysqli $db Conexión. @param string $p Prefijo. */
function p2_drop( mysqli $db, string $p ): void {
	foreach ( array_keys( P2Ledger::schema() ) as $name ) {
		$db->query( "DROP TABLE IF EXISTS `{$p}{$name}`" );
	}
}

// ------------------------------------------------------------------ escenarios en un proceso

/** Reglas puras. */
function p2_domain(): string {
	p2_check( CodConfirmation::offered( true, 24 ) && ! CodConfirmation::offered( true, null ) && ! CodConfirmation::offered( true, 0 ) && ! CodConfirmation::offered( false, 24 ) && ! CodConfirmation::offered( 1, 24 ) && ! CodConfirmation::offered( null, 24 ), 'Solo se ofrece con módulo encendido y plazo válido.' );
	p2_check( 75000 === CodConfirmation::deposit_cents( 250000, 30 ) && 0 === CodConfirmation::deposit_cents( 250000, 0 ) && 1 === CodConfirmation::deposit_cents( 3, 30 ) && 225000 === CodConfirmation::deposit_cents( 250000, 90 ), 'Anticipo por porcentaje, redondeado hacia arriba.' );
	foreach ( array( -1, 91, 100, '30', 30.0, null, true, array() ) as $bad ) {
		p2_check( null === CodConfirmation::deposit_cents( 250000, $bad ), 'Anticipo inválido: ' . var_export( $bad, true ) );
	}
	p2_check( null === CodConfirmation::deposit_cents( 0, 30 ) && null === CodConfirmation::deposit_cents( -5, 30 ), 'Sin total no hay anticipo.' );
	p2_check( 1000 + 3600 === CodConfirmation::hold_until( 1000, 3600 ), 'La reserva vence con el plazo.' );
	p2_check( CodConfirmation::hold_allows( null, 'take' ) && ! CodConfirmation::hold_allows( 'held', 'take' ) && CodConfirmation::hold_allows( 'held', 'keep' ) && CodConfirmation::hold_allows( 'held', 'release' ) && ! CodConfirmation::hold_allows( 'kept', 'release' ) && ! CodConfirmation::hold_allows( 'released', 'keep' ) && ! CodConfirmation::hold_allows( null, 'keep' ) && ! CodConfirmation::hold_allows( 'held', 'refund' ), 'Transiciones de la reserva.' );
	p2_check( 'stop_dispatch' === CodConfirmation::late_payment( 'released', false ) && 'stop_dispatch' === CodConfirmation::late_payment( 'released', null ) && 'proceed' === CodConfirmation::late_payment( 'released', true ) && 'proceed' === CodConfirmation::late_payment( 'kept', false ) && 'proceed' === CodConfirmation::late_payment( 'held', false ) && 'proceed' === CodConfirmation::late_payment( null, false ), 'Solo reserva liberada y existencia que no alcanza detiene el despacho.' );
	p2_check( CodConfirmation::valid_reason( 'late_payment' ), 'Motivo cerrado de pago tardío.' );
	return 'dominio';
}

/** Sin configuración no se ofrece contraentrega, y apagado no escribe. */
function p2_unconfigured( mysqli $db, string $p ): string {
	$e = new P2Env( $db, $p );
	$e->ledger->seed( 100 );
	$e->thread( 100 );
	$s = $e->service();
	p2_check( $s->offered(), 'Configurado: se ofrece.' );
	$e->hours = null;
	p2_check( ! $s->offered() && ConfirmCod::NO_WINDOW === $s->handle( 100 ) && array() === $s->sweep(), 'Sin plazo no se ofrece ni se pregunta.' );
	foreach ( array( 0, 169, '24', 24.5, true ) as $bad ) {
		$e->hours = $bad;
		p2_check( ! $s->offered() && ConfirmCod::NO_WINDOW === $s->handle( 100 ), 'Plazo inválido no se ofrece: ' . var_export( $bad, true ) );
	}
	$e->hours   = 24;
	$e->enabled = false;
	p2_check( ! $s->offered() && ConfirmCod::OFF === $s->handle( 100 ) && ConfirmCod::OFF === $s->late_payment( 100 ) && null === $s->deposit_for( 100 ), 'Apagado: nada.' );
	p2_check( 0 === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}rows`" ) + (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}holds`" ) + (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}log`" ), 'Sin configuración no se escribe ni una fila.' );
	$e->enabled = true;
	p2_check( 75000 === $s->deposit_for( 100 ), 'Anticipo del 30 % de 2.500,00.' );
	$e->percent = null;
	p2_check( null === $s->deposit_for( 100 ), 'Sin anticipo configurado no hay cifra.' );
	$e->percent = 95;
	p2_check( null === $s->deposit_for( 100 ), 'Anticipo fuera de rango: no hay cifra.' );
	return 'sin configuración';
}

/** Confirmación duplicada por todos los caminos: una reserva, una marca, un acuse. */
function p2_duplicate_confirm( mysqli $db, string $p ): string {
	$e = new P2Env( $db, $p );
	$e->ledger->seed( 200 );
	$t = $e->thread( 200 );
	$s = $e->service();
	p2_check( ConfirmCod::ASKED === $s->handle( 200 ), 'Se pidió.' );
	p2_check( ConfirmCod::PENDING === $s->handle( 200 ) && ConfirmCod::PENDING === $s->handle( 200 ), 'Repetir no repregunta.' );
	p2_check( 'held' === $e->ledger->one( "SELECT state FROM `{$p}holds` WHERE order_id=200" ) && P2_NOW + 86400 === (int) $e->ledger->one( "SELECT until_at FROM `{$p}holds` WHERE order_id=200" ), 'Reserva tomada hasta el plazo del reloj.' );
	$q = ConfirmCod::question( 200, '-' );
	p2_check( ConfirmCod::CONFIRMED === $s->handle_button( 200, $q->wire_id( 'confirm' ), $t ), 'Confirma por botón.' );
	p2_check( ConfirmCod::DUPLICATE === $s->handle_button( 200, $q->wire_id( 'confirm' ), $t ), 'Duplicado por botón.' );
	p2_check( ConfirmCod::CONFIRMED !== $s->reply_text( 200, 'sí', $t ), 'Duplicado por texto no confirma otra vez.' );
	p2_check( ConfirmCod::DUPLICATE === $s->confirm_by_advisor( 200, 9 ) && ConfirmCod::DUPLICATE === $s->record( 200, 'confirm', 'customer_chat', $t ), 'Duplicado por asesora y por registro.' );
	p2_check( 1 === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}holds` WHERE order_id=200" ) && 'kept' === $e->ledger->one( "SELECT state FROM `{$p}holds` WHERE order_id=200" ), 'Una sola reserva, conservada.' );
	p2_check( 1 === $e->ledger->count( 200, 'mark' ) && 1 === $e->ledger->count( 200, 'note' ) && 2 === $e->ledger->count( 200, 'out' ) && 0 === $e->ledger->count( 200, 'alert' ), 'Una marca, una nota, pregunta más un acuse, sin avisos.' );
	$e->advance( 400 * 3600 );
	p2_check( ConfirmCod::DUPLICATE === $s->handle( 200 ) && 'kept' === $e->ledger->one( "SELECT state FROM `{$p}holds` WHERE order_id=200" ), 'Confirmado no vence ni libera.' );
	return 'confirmación duplicada';
}

/** Vencimiento con reloj controlado: libera una vez; una respuesta tardía no la recupera. */
function p2_expiry( mysqli $db, string $p ): string {
	$e = new P2Env( $db, $p );
	$e->ledger->seed( 300 );
	$t = $e->thread( 300 );
	$s = $e->service();
	$s->handle( 300 );
	$e->advance( 86400 - 1 );
	p2_check( ConfirmCod::PENDING === $s->handle( 300 ) && 'held' === $e->ledger->one( "SELECT state FROM `{$p}holds` WHERE order_id=300" ), 'Un segundo antes del plazo sigue reservada.' );
	$e->advance( 1 );
	p2_check( array( ConfirmCod::REVIEWED => 1 ) === $s->sweep(), 'Al vencer el barrido pasa a revisión.' );
	p2_check( 'released' === $e->ledger->one( "SELECT state FROM `{$p}holds` WHERE order_id=300" ) && array() === $s->sweep() && ConfirmCod::DUPLICATE === $s->handle( 300 ), 'Liberada una vez; repetir no hace nada.' );
	p2_check( 'no_reply' === $e->ledger->one( "SELECT reason FROM `{$p}rows` WHERE order_id=300" ) && 1 === $e->ledger->count( 300, 'alert' ), 'Revisión por falta de respuesta con un aviso.' );
	$late = $s->record( 300, 'confirm', 'customer_chat', $t );
	p2_check( ConfirmCod::LATE === $late && 'released' === $e->ledger->one( "SELECT state FROM `{$p}holds` WHERE order_id=300" ), 'La respuesta tardía no recupera la reserva (' . $late . ').' );
	p2_check( ConfirmCod::CONFIRMED === $s->confirm_by_advisor( 300, 9 ) && 'released' === $e->ledger->one( "SELECT state FROM `{$p}holds` WHERE order_id=300" ), 'La asesora libera el pedido; la reserva liberada no se rehace sola.' );
	return 'vencimiento';
}

/** Pago tardío con existencia agotada: se detiene y se abre caso, sin reembolso ni cancelación. */
function p2_late_payment( mysqli $db, string $p ): string {
	$e = new P2Env( $db, $p );
	$s = $e->service();
	// Reserva liberada y existencia agotada.
	$e->ledger->seed( 400, array( 'stock_ok' => 0 ) );
	$e->thread( 400 );
	$s->handle( 400 );
	$e->advance( 90000 );
	$s->sweep();
	p2_check( ConfirmCod::STOPPED === $s->late_payment( 400 ), 'Pago tardío sin existencia: se detiene.' );
	p2_check( 'late_payment' === $e->ledger->one( "SELECT reason FROM `{$p}rows` WHERE order_id=400" ) && 'review' === $e->ledger->one( "SELECT state FROM `{$p}rows` WHERE order_id=400" ), 'Caso abierto en revisión con su motivo.' );
	p2_check( 1 === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}log` WHERE order_id=400 AND kind='alert' AND detail='late_payment'" ), 'Un aviso por pago tardío.' );
	p2_check( 1 === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}log` WHERE order_id=400 AND kind='note' AND detail LIKE 'Pago tardío%'" ), 'Una nota privada.' );
	p2_check( ConfirmCod::DUPLICATE === $s->late_payment( 400 ) && ConfirmCod::DUPLICATE === $s->late_payment( 400 ), 'Repetir no abre otro caso.' );
	p2_check( 1 === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}log` WHERE order_id=400 AND kind='alert' AND detail='late_payment'" ), 'Sigue un solo aviso.' );
	p2_check( 'processing' === $e->ledger->one( "SELECT status FROM `{$p}orders` WHERE id=400" ) && 0 === $e->ledger->count( 400, 'refund' ), 'El pedido sigue como estaba y no se reembolsó nada.' );
	$internal = $e->threads->internal( '00000000-0000-4000-8000-000000000400' );
	p2_check( 2 === count( $internal ) && str_contains( $internal[1]->body, 'Despacho detenido' ) && str_contains( $internal[1]->body, 'No se devolvió dinero' ), 'El hilo recibe el aviso interno, sin texto a la clienta.' );
	p2_check( 0 === count( array_filter( $e->threads->visible( '00000000-0000-4000-8000-000000000400' ), static fn( Message $m ): bool => str_contains( $m->body, 'pago' ) ) ), 'Nada a la clienta sobre el pago.' );
	// Existencia desconocida: se trata como no alcanza.
	$e->ledger->seed( 401, array( 'stock_ok' => 'NULL' ) );
	$e->thread( 401 );
	$s->handle( 401 );
	$e->advance( 90000 );
	$s->sweep();
	p2_check( ConfirmCod::STOPPED === $s->late_payment( 401 ), 'Existencia sin leer: se detiene y lo decide una persona.' );
	// Existencia que sí alcanza: no se detiene nada.
	$e->ledger->seed( 402, array( 'stock_ok' => 1 ) );
	$e->thread( 402 );
	$s->handle( 402 );
	$e->advance( 90000 );
	$s->sweep();
	$before = (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}log` WHERE order_id=402" );
	p2_check( ConfirmCod::PROCEED === $s->late_payment( 402 ) && $before === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}log` WHERE order_id=402" ), 'Con existencia el pago sigue su camino sin cambios.' );
	// Reserva vigente o conservada: el pago no es tardío.
	$e->ledger->seed( 403, array( 'stock_ok' => 0 ) );
	$t = $e->thread( 403 );
	$s->handle( 403 );
	p2_check( ConfirmCod::PROCEED === $s->late_payment( 403 ), 'Reserva vigente: no es tardío.' );
	$s->record( 403, 'confirm', 'customer_chat', $t );
	p2_check( ConfirmCod::PROCEED === $s->late_payment( 403 ), 'Reserva conservada: no es tardío.' );
	// Pedido sin reserva (no era contraentrega) o inexistente.
	$e->ledger->seed( 404, array( 'method' => 'wompi', 'stock_ok' => 0 ) );
	p2_check( ConfirmCod::PROCEED === $s->late_payment( 404 ) && ConfirmCod::IGNORED === $s->late_payment( 99999 ), 'Sin reserva o sin pedido no se toca.' );
	// Sin las funciones de reserva el servicio no inventa nada.
	p2_check( ConfirmCod::PROCEED === $e->service( false )->late_payment( 400 ), 'Sin reserva configurada: no hace nada.' );
	// Interrupciones: el libro cae y no queda nada a medias; el aviso cae y el caso queda.
	$e->ledger->seed( 405, array( 'stock_ok' => 0 ) );
	$e->thread( 405 );
	$s->handle( 405 );
	$e->advance( 90000 );
	$s->sweep();
	$e->ledger->fail_move = true;
	try {
		$s->late_payment( 405 );
		p2_check( false, 'El libro caído debe lanzar.' );
	} catch ( RuntimeException $error ) {
		p2_check( 'ledger_down' === $error->getMessage(), 'Falla del libro propagada.' );
	}
	p2_check( 'no_reply' === $e->ledger->one( "SELECT reason FROM `{$p}rows` WHERE order_id=405" ), 'Nada a medias tras la falla.' );
	$e->ledger->fail_move  = false;
	$e->ledger->fail_alert = true;
	p2_check( ConfirmCod::STOPPED === $s->late_payment( 405 ) && 'late_payment' === $e->ledger->one( "SELECT reason FROM `{$p}rows` WHERE order_id=405" ), 'Si el aviso falla, el caso queda abierto igual.' );
	p2_check( ConfirmCod::DUPLICATE === $s->late_payment( 405 ), 'Y reintentar no lo duplica.' );
	return 'pago tardío';
}

/** Cancelar dos veces repone una vez, y tras una interrupción se puede reintentar. */
function p2_cancel( mysqli $db, string $p ): string {
	$e      = new P2Env( $db, $p );
	$store  = new P2Carts();
	$cancel = new CancelCart( $store, fn( string $cart_id ): bool => $e->ledger->release( $cart_id ) );
	$store->carts['th'] = p2_cart( 'cart-a', 'th' );
	$done = $cancel->handle( 'th', 1, 1 );
	p2_check( 'cart-a' === $done->id && 1 === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}releases` WHERE cart_id='cart-a'" ), 'Cancelar repone.' );
	try {
		$cancel->handle( 'th', 1, 1 );
		p2_check( false, 'La segunda cancelación debe fallar.' );
	} catch ( OperationRejected $error ) {
		p2_check( 'conflict' === $error->reason, 'La segunda cancelación es un conflicto.' );
	}
	p2_check( 1 === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}releases`" ) && ! $cancel->release( 'cart-a' ), 'Cancelar dos veces repone una vez; reponer a mano tampoco repite.' );
	// Interrupción: la reposición cae tras cancelar.
	$fail   = true;
	$cancel = new CancelCart(
		$store,
		function ( string $cart_id ) use ( $e, &$fail ): bool {
			if ( $fail ) {
				throw new RuntimeException( 'release_down' );
			}
			return $e->ledger->release( $cart_id );
		}
	);
	$store->carts['th2'] = p2_cart( 'cart-b', 'th2' );
	p2_check( 'cart-b' === $cancel->handle( 'th2', 1, 1 )->id && 0 === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}releases` WHERE cart_id='cart-b'" ), 'La cancelación se mantiene aunque la reposición caiga.' );
	$fail = false;
	p2_check( $cancel->release( 'cart-b' ) && ! $cancel->release( 'cart-b' ) && 2 === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}releases`" ), 'El reintento repone una vez.' );
	// Sin reposición configurada: solo cancela.
	$store->carts['th3'] = p2_cart( 'cart-c', 'th3' );
	p2_check( 'cart-c' === ( new CancelCart( $store ) )->handle( 'th3', 1, 1 )->id && ! ( new CancelCart( $store ) )->release( 'cart-c' ), 'Sin reposición configurada solo cancela.' );
	return 'cancelación';
}

/** La pregunta cae a medias: sin fila ni reserva, y reintentar deja una. */
function p2_interruption( mysqli $db, string $p ): string {
	$e = new P2Env( $db, $p );
	$e->ledger->seed( 600 );
	$e->thread( 600 );
	$s = $e->service();
	$e->ledger->fail_enqueue = true;
	try {
		$s->handle( 600 );
		p2_check( false, 'La cola caída debe lanzar.' );
	} catch ( RuntimeException $error ) {
		p2_check( 'queue_down' === $error->getMessage(), 'Falla de la cola propagada.' );
	}
	p2_check( 0 === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}rows` WHERE order_id=600" ) + (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}holds` WHERE order_id=600" ) && 0 === $e->ledger->count( 600, 'out' ), 'Nada a medias: ni fila, ni reserva, ni mensaje.' );
	$e->ledger->fail_enqueue = false;
	p2_check( ConfirmCod::ASKED === $s->handle( 600 ) && 1 === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}holds` WHERE order_id=600" ), 'Reintentar pregunta una vez y deja una reserva.' );
	// Sin las funciones de reserva (reversión) el flujo anterior funciona igual y no toca reservas.
	$e->ledger->seed( 601 );
	$e->thread( 601 );
	$t = sprintf( '00000000-0000-4000-8000-%012d', 601 );
	$r = $e->service( false );
	p2_check( ConfirmCod::ASKED === $r->handle( 601 ) && ConfirmCod::CONFIRMED === $r->record( 601, 'confirm', 'customer_chat', $t ) && 0 === (int) $e->ledger->one( "SELECT COUNT(*) FROM `{$p}holds` WHERE order_id=601" ), 'Sin reserva configurada, el flujo previo queda intacto.' );
	return 'interrupción';
}

// ------------------------------------------------------------------ procesos reales

/** @return mysqli Conexión a la base desechable autorizada. */
function p2_connect(): mysqli {
	$host = (string) getenv( 'BSC_CHAT_TEST_DB_HOST' );
	$port = (int) substr( $host, (int) strrpos( $host, ':' ) + 1 );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:[1-9][0-9]{3,4}$/D', $host ) || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ) ) || 'root' === strtolower( (string) getenv( 'BSC_CHAT_TEST_DB_USER' ) ) || ! extension_loaded( 'mysqli' ) ) {
		fwrite( STDERR, "PAGO02 requiere MySQL desechable autorizado (bash tools/chat-test.sh PAGO02).\n" );
		exit( 1 );
	}
	mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
	return new mysqli( '127.0.0.1', (string) getenv( 'BSC_CHAT_TEST_DB_USER' ), (string) getenv( 'BSC_CHAT_TEST_DB_PASSWORD' ), (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ), $port );
}

/**
 * Trabajo de un hijo: su propia conexión, sus propios hilos y el servicio real.
 *
 * @param string $job Trabajo.
 * @param string $p Prefijo.
 * @param int    $index Número de hijo.
 * @param int    $order Pedido.
 * @param int    $now Reloj.
 */
function p2_child( string $job, string $p, int $index, int $order, int $now ): void {
	$e = new P2Env( p2_connect(), $p, $now );
	$t = $e->thread( $order );
	$s = $e->service();
	echo "READY\n";
	fgets( STDIN );
	$result = match ( $job ) {
		'ask' => $s->handle( $order ),
		'confirm' => $s->record( $order, 'confirm', 'customer_chat', $t ),
		'expiry' => 0 === $index % 2 ? $s->record( $order, 'confirm', 'customer_chat', $t ) : $s->handle( $order ),
		'late' => $s->late_payment( $order ),
		'release' => ( new CancelCart( new P2Carts(), fn( string $c ): bool => $e->ledger->release( $c ) ) )->release( 'cart-race-' . $order ) ? 'released' : 'duplicate',
		default => 'unknown',
	};
	echo 'DONE ' . $result . "\n";
}

/**
 * Lanza varios procesos hijos, los suelta a la vez y devuelve sus resultados.
 *
 * @param string $job Trabajo.
 * @param string $p Prefijo.
 * @param int    $order Pedido.
 * @param int    $now Reloj de los hijos.
 * @param int    $count Cantidad.
 * @param string $thread Hilo de la clienta (pila real).
 * @return list<string> Resultado de cada hijo.
 */
function p2_race( string $job, string $p, int $order, int $now, int $count = 4, string $thread = '' ): array {
	$children = array();
	$errors   = array();
	try {
		for ( $i = 0; $i < $count; ++$i ) {
			$errors[ $i ] = (string) tempnam( sys_get_temp_dir(), 'p2e' );
			$process      = proc_open( array( PHP_BINARY, __FILE__, '--child', $job, $p, (string) $i, (string) $order, (string) $now, $thread ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'file', $errors[ $i ], 'w' ) ), $pipes );
			p2_check( is_resource( $process ), 'no se pudo iniciar el hijo' );
			p2_check( "READY\n" === fgets( $pipes[1] ), 'hijo no preparado: ' . (string) file_get_contents( $errors[ $i ] ) );
			$children[ $i ] = array( $process, $pipes );
		}
		foreach ( $children as [ $process, $pipes ] ) {
			fwrite( $pipes[0], "GO\n" );
			fflush( $pipes[0] );
		}
		$results = array();
		foreach ( $children as $i => [ $process, $pipes ] ) {
			$line = (string) fgets( $pipes[1] );
			p2_check( str_starts_with( $line, 'DONE ' ), 'el hijo no terminó: ' . $line . (string) file_get_contents( $errors[ $i ] ) );
			$results[] = trim( substr( $line, 5 ) );
			foreach ( $pipes as $pipe ) {
				fclose( $pipe );
			}
			p2_check( 0 === proc_close( $process ), 'el hijo falló: ' . (string) file_get_contents( $errors[ $i ] ) );
		}
		sort( $results );
		return $results;
	} finally {
		foreach ( $errors as $file ) {
			@unlink( $file );
		}
	}
}

/**
 * Carreras reales sobre MySQL. Cada una cuenta efectos, no el orden en que llegan.
 *
 * @param mysqli $db Conexión del padre.
 * @param string $p Prefijo.
 */
function p2_concurrency( mysqli $db, string $p ): string {
	$e = new P2Env( $db, $p );
	$c = static fn( string $sql ): int => (int) $e->ledger->one( $sql );

	// Preguntar a la vez: una pregunta, una reserva.
	$e->ledger->seed( 700 );
	$res = p2_race( 'ask', $p, 700, P2_NOW );
	p2_check( 1 === count( array_keys( $res, ConfirmCod::ASKED, true ) ) && array() === array_diff( $res, array( ConfirmCod::ASKED, ConfirmCod::DUPLICATE, ConfirmCod::PENDING ) ), 'Preguntar: una sola pregunta (' . implode( ',', $res ) . ').' );
	p2_check( 1 === $c( "SELECT COUNT(*) FROM `{$p}holds` WHERE order_id=700" ) && 1 === $e->ledger->count( 700, 'out' ) && 1 === $c( "SELECT COUNT(*) FROM `{$p}rows` WHERE order_id=700" ), 'Preguntar: una reserva, un mensaje, una fila.' );

	// Confirmar a la vez: una confirmación, una reserva conservada, un acuse.
	$e->ledger->seed( 710 );
	$e->thread( 710 );
	$e->service()->handle( 710 );
	$res = p2_race( 'confirm', $p, 710, P2_NOW );
	p2_check( 1 === count( array_keys( $res, ConfirmCod::CONFIRMED, true ) ) && array() === array_diff( $res, array( ConfirmCod::CONFIRMED, ConfirmCod::DUPLICATE ) ), 'Confirmar: una sola confirmación (' . implode( ',', $res ) . ').' );
	p2_check( 'kept' === $e->ledger->one( "SELECT state FROM `{$p}holds` WHERE order_id=710" ) && 1 === $c( "SELECT COUNT(*) FROM `{$p}holds` WHERE order_id=710" ) && 1 === $e->ledger->count( 710, 'mark' ) && 1 === $e->ledger->count( 710, 'note' ) && 2 === $e->ledger->count( 710, 'out' ), 'Confirmar: una reserva conservada, una marca, una nota y el acuse (más la pregunta).' );

	// Confirmar frente a vencer: gana una, y la reserva queda de acuerdo con la fila.
	foreach ( array( 720, 721, 722 ) as $order ) {
		$e->ledger->seed( $order );
		$e->thread( $order );
		$e->service()->handle( $order );
		$p2 = p2_race( 'expiry', $p, $order, P2_NOW + 86400 + 5 );
		$row  = $e->ledger->one( "SELECT state FROM `{$p}rows` WHERE order_id={$order}" );
		$hold = $e->ledger->one( "SELECT state FROM `{$p}holds` WHERE order_id={$order}" );
		p2_check( ( 'confirmed' === $row && 'kept' === $hold ) || ( 'review' === $row && 'released' === $hold ), 'Confirmar o vencer: fila y reserva coherentes (' . $row . '/' . $hold . ').' );
		p2_check( 1 === $c( "SELECT COUNT(*) FROM `{$p}holds` WHERE order_id={$order}" ) && 1 === $e->ledger->count( $order, 'mark' ) && ( 'review' !== $row || 1 === $e->ledger->count( $order, 'alert' ) ) && ( 'confirmed' !== $row || 0 === $e->ledger->count( $order, 'alert' ) ), 'Confirmar o vencer: un solo efecto (' . implode( ',', $p2 ) . ').' );
	}

	// Pago tardío a la vez: un caso, un aviso, una nota; nada de reembolso.
	$e->ledger->seed( 730, array( 'stock_ok' => 0 ) );
	$e->thread( 730 );
	$e->service()->handle( 730 );
	$e->advance( 90000 );
	$e->service()->sweep();
	$res = p2_race( 'late', $p, 730, P2_NOW + 90000 );
	p2_check( 1 === count( array_keys( $res, ConfirmCod::STOPPED, true ) ) && array() === array_diff( $res, array( ConfirmCod::STOPPED, ConfirmCod::DUPLICATE ) ), 'Pago tardío: un solo caso (' . implode( ',', $res ) . ').' );
	p2_check( 1 === $c( "SELECT COUNT(*) FROM `{$p}log` WHERE order_id=730 AND kind='alert' AND detail='late_payment'" ) && 1 === $c( "SELECT COUNT(*) FROM `{$p}log` WHERE order_id=730 AND kind='note' AND detail LIKE 'Pago tard%'" ) && 0 === $e->ledger->count( 730, 'refund' ), 'Pago tardío: un aviso, una nota, ningún reembolso.' );

	// Reponer a la vez: una reposición.
	$res = p2_race( 'release', $p, 740, P2_NOW );
	p2_check( array( 'duplicate', 'duplicate', 'duplicate', 'released' ) === $res && 1 === $c( "SELECT COUNT(*) FROM `{$p}releases` WHERE cart_id='cart-race-740'" ), 'Reponer: una sola vez (' . implode( ',', $res ) . ').' );
	return 'carreras';
}

// ------------------------------------------------------------------ pila real (adaptador, tablas, almacenes del chat)

if ( ! function_exists( 'wp_json_encode' ) ) {
	/** @param mixed $data Datos. @param int $flags Opciones. @param int $depth Profundidad. */
	function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $data, $flags, $depth );
	}
}

/** Superficie mínima de wpdb sobre una conexión real, con `rows_affected`. */
final class P2Wpdb {
	public string $last_error = '';
	public int $rows_affected = 0;

	/** @param mysqli $connection Conexión. @param string $prefix Prefijo exclusivo. */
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
		$r                  = $this->connection->query( $sql );
		$this->last_error   = $this->connection->error;
		$this->rows_affected = $this->connection->affected_rows;
		if ( $r instanceof mysqli_result ) {
			$r->free();
			return true;
		}
		return true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r;
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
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
class_alias( P2Wpdb::class, 'wpdb' );

/** Pedido de WooCommerce de prueba: solo lo que leen el adaptador y `Tracking`. */
final class P2Wc {
	/** @var array<string,string> */
	public array $meta = array();
	/** @var list<string> */
	public array $notes = array();
	public string $status;

	/** @param int $id Pedido. @param array<string,mixed> $o Atributos. */
	public function __construct( private int $id, private array $o ) {
		$this->status = (string) ( $o['status'] ?? 'processing' );
		$this->meta   = (array) ( $o['meta'] ?? array() );
	}

	public function get_id(): int {
		return $this->id;
	}

	public function read_meta_data( bool $force = false ): void {}

	public function get_status(): string {
		return $this->status;
	}

	public function get_order_number(): string {
		return (string) $this->id;
	}

	public function get_date_paid(): mixed {
		return null;
	}

	public function get_customer_id(): int {
		return (int) ( $this->o['customer'] ?? 5 );
	}

	/** @return list<object> */
	public function get_shipping_methods(): array {
		return array( new class() {
			public function get_method_id(): string {
				return 'flat_rate';
			}
		} );
	}

	public function get_payment_method(): string {
		return (string) ( $this->o['method'] ?? 'cod' );
	}

	public function get_date_created(): object {
		$at = (int) ( $this->o['created'] ?? P2_NOW );
		return new class( $at ) {
			public function __construct( private int $at ) {}
			public function getTimestamp(): int {
				return $this->at;
			}
		};
	}

	public function get_total(): string {
		return (string) ( ( (int) ( $this->o['total_cents'] ?? 250000 ) ) / 100 );
	}

	public function get_meta( string $key, bool $single = true ): mixed {
		return $this->meta[ $key ] ?? '';
	}

	public function update_meta_data( string $key, string $value ): void {
		$this->meta[ $key ] = $value;
	}

	public function delete_meta_data( string $key ): void {
		unset( $this->meta[ $key ] );
	}

	public function save_meta_data(): void {}

	public function save(): int {
		return $this->id;
	}

	public function add_order_note( string $text, int $customer = 0, bool $author = false ): int {
		$this->notes[] = $text;
		return count( $this->notes );
	}

	/** @return list<object> */
	public function get_items(): array {
		$in = (bool) ( $this->o['in_stock'] ?? true );
		return array( new class( $in ) {
			public function __construct( private bool $in ) {}
			public function get_product(): object {
				return new class( $this->in ) {
					public function __construct( private bool $in ) {}
					public function is_in_stock(): bool {
						return $this->in;
					}
					public function managing_stock(): bool {
						return false;
					}
					public function get_stock_quantity(): ?int {
						return null;
					}
				};
			}
		} );
	}
}

if ( ! function_exists( 'wc_get_order' ) ) {
	/** @param int $id Pedido. */
	function wc_get_order( int $id ): mixed {
		return $GLOBALS['p2_wc'][ $id ] ?? false;
	}
	/** @param array<string,mixed> $args Filtros. @return list<int> */
	function wc_get_orders( array $args ): array {
		$out = array();
		foreach ( (array) ( $GLOBALS['p2_wc'] ?? array() ) as $id => $order ) {
			if ( $order->get_payment_method() === ( $args['payment_method'] ?? $order->get_payment_method() ) && in_array( $order->get_status(), (array) ( $args['status'] ?? array( $order->get_status() ) ), true ) ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}
}

/** @param int $id Pedido. @param array<string,mixed> $o Atributos. */
function p2r_wc( int $id, array $o = array() ): P2Wc {
	return $GLOBALS['p2_wc'][ $id ] = new P2Wc( $id, $o );
}

/**
 * Pila real: almacenes del chat, `Tracking`, `CodConfirmations` y `ConfirmCod` sobre MySQL, con el reloj indicado.
 *
 * @param mysqli $conn Conexión.
 * @param string $prefix Prefijo de tablas (sin `bsc_chat_`).
 * @param int    $now Reloj.
 * @return array<string,mixed>
 */
function p2r_stack( mysqli $conn, string $prefix, int $now ): array {
	$db     = new P2Wpdb( $conn, $prefix );
	$work   = new BSC\Chat\Infrastructure\Db\UnitOfWork( $db );
	$crypto = new BSC\Chat\Infrastructure\Security\Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$audit  = new BSC\Chat\Infrastructure\Db\AuditStore( $db, $work );
	$chat   = new BSC\Chat\Infrastructure\Db\ChatStore( $db, $work, $crypto, $audit );
	$queue  = new BSC\Chat\Infrastructure\Db\ReplyQueue( $db, $work );
	$carts  = new BSC\Chat\Infrastructure\Db\CartStore( $db, $work, $audit, static fn( int $product, ?int $variation, ?string $key ): array => array( 'label' => 'Producto', 'url' => 'https://bsc.invalid/p' ) );
	$track  = new BSC\Chat\Infrastructure\Store\Tracking( $db, $work );
	$store  = new BSC\Chat\Infrastructure\Store\CodConfirmations(
		$db,
		$work,
		$track,
		new BSC\Chat\Infrastructure\Store\WooPaymentReviews(),
		static fn( array $order ): bool => 'dispatched' === BSC\Chat\Application\Sales\OnTracking::stages( $order )['dispatch']
	);
	$clock  = new FixedClock( new DateTimeImmutable( '@' . $now ) );
	$cfg    = new ArrayObject( array( 'hours' => 24, 'on' => true, 'percent' => 30 ) );
	$cod    = new ConfirmCod(
		$store->functions(),
		$chat,
		$work,
		BSC\Chat\Infrastructure\AI\MarkdownReplies::bundled(),
		$clock,
		static function ( Conversation $thread, mixed $question, string $purpose ) use ( $queue ): void {
			$queue->enqueue_bot( $thread );
		},
		static fn(): bool => $cfg['on'],
		static fn( string $channel, string $thread, int $team, string $purpose ): bool => 'web' === $channel && 'shipping' === $purpose,
		static fn(): mixed => $cfg['hours'],
		static fn(): mixed => $cfg['percent']
	);
	$cancel = new CancelCart( $carts, static fn( string $cart_id ): bool => $store->release_cart( $cart_id ) );
	return compact( 'conn', 'prefix', 'db', 'work', 'chat', 'queue', 'carts', 'store', 'clock', 'cfg', 'cod', 'cancel' );
}

/** @param array<string,mixed> $e Pila. @param string $sql Consulta escalar. */
function p2r_val( array $e, string $sql ): ?string {
	$r   = $e['conn']->query( $sql );
	$row = $r instanceof mysqli_result ? $r->fetch_row() : null;
	return null === $row || null === $row[0] ? null : (string) $row[0];
}

/** @param array<string,mixed> $e Pila. @param string $t Tabla lógica. */
function p2r_t( array $e, string $t ): string {
	return '`' . $e['prefix'] . 'bsc_chat_' . $t . '`';
}

/**
 * Hilo web de una clienta verificada (la titularidad por la identidad `account`) con un mensaje suyo.
 *
 * @param array<string,mixed> $e Pila.
 * @param int                 $customer Cliente verificado.
 * @return string Hilo.
 */
function p2r_thread( array $e, int $customer = 5 ): string {
	$chat     = $e['chat'];
	$identity = $chat->identity( new Identity( 'web', 'acct', 'subject-' . bin2hex( random_bytes( 6 ) ) ) );
	$e['conn']->query( 'UPDATE ' . p2r_t( $e, 'identities' ) . " SET customer_id={$customer},verified_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 DAY) WHERE id='{$identity->id}'" );
	$thread = $chat->thread( $identity->id, 1 );
	$chat->append( $thread->id, 1, new Message( 1, 'customer', 'text', 'Hola', BSC\Chat\Domain\Inbox\Delivery::Received ), $thread->version );
	return $thread->id;
}

/** @param array<string,mixed> $e Pila. @param string $thread Hilo. @return list<string> Cuerpos visibles del bot. */
function p2r_bot( array $e, string $thread ): array {
	$out = array();
	foreach ( $e['chat']->messages( $thread, 1, 0 ) as $m ) {
		if ( 'bot' === $m->author ) {
			$out[] = $m->body;
		}
	}
	return $out;
}

/** Crea las tablas del chat y las de PAGO02 con las migraciones reales. @param mysqli $conn Conexión. @param string $prefix Prefijo. */
function p2r_create( mysqli $conn, string $prefix ): void {
	$replace = array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' );
	foreach ( array( '001_tables.php', '024_cod.php' ) as $file ) {
		foreach ( (array) require __DIR__ . '/../../migrations/' . $file as $table => $ddl ) {
			if ( is_string( $ddl ) && ! $conn->query( strtr( $ddl, $replace ) ) ) {
				throw new RuntimeException( 'PAGO02: crear ' . $table . ': ' . $conn->error );
			}
		}
	}
}

/** Borra las tablas del prefijo. @param mysqli $conn Conexión. @param string $prefix Prefijo. */
function p2r_drop( mysqli $conn, string $prefix ): void {
	$r = $conn->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
	foreach ( $r instanceof mysqli_result ? $r->fetch_all() : array() as $row ) {
		$conn->query( 'DROP TABLE IF EXISTS `' . $row[0] . '`' );
	}
}

/**
 * De punta a punta sobre la pila real: preguntar → reserva → confirmar → despacho; vencer → reponer una vez; pago tardío;
 * cancelar con el almacén real de presupuestos.
 *
 * @param mysqli $conn Conexión.
 * @param string $prefix Prefijo.
 * @return string Huella del resultado.
 */
function p2r_flow( mysqli $conn, string $prefix ): string {
	$e   = p2r_stack( $conn, $prefix, P2_NOW );
	$cod = $e['cod'];
	$q   = static fn( string $sql ): int => (int) p2r_val( $e, $sql );
	$H   = p2r_t( $e, 'cod_holds' );
	$R   = p2r_t( $e, 'cod_confirmations' );

	// Preguntar → reserva → confirmar → despacho.
	$t1 = p2r_thread( $e, 5 );
	$w1 = p2r_wc( 8001, array( 'customer' => 5 ) );
	p2_check( $cod->offered() && 75000 === $cod->deposit_for( 8001 ), 'Configurado: se ofrece y el anticipo sale del total.' );
	p2_check( ConfirmCod::ASKED === $cod->handle( 8001 ) && ConfirmCod::PENDING === $cod->handle( 8001 ), 'Pregunta una vez.' );
	p2_check( 1 === $q( "SELECT COUNT(*) FROM {$R} WHERE order_id=8001 AND state='asked'" ) && 'held' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8001" ), 'Fila y reserva tomadas.' );
	p2_check( 1 === count( p2r_bot( $e, $t1 ) ) && 1 === $q( 'SELECT COUNT(*) FROM ' . p2r_t( $e, 'jobs' ) . " WHERE thread_id='{$t1}' AND kind='message.send'" ), 'Un mensaje y un trabajo de envío.' );
	p2_check( ConfirmCod::UNCLEAR === $cod->reply_text( 8001, 'tal vez', $t1 ) && 'asked' === p2r_val( $e, "SELECT state FROM {$R} WHERE order_id=8001" ), 'Un texto confuso no confirma nada.' );
	p2_check( ConfirmCod::NOT_ASKED === $cod->record( 8001, 'confirm', 'customer_chat', '00000000-0000-4000-8000-000000000999' ), 'Otro hilo no confirma.' );
	p2_check( ConfirmCod::CONFIRMED === $cod->reply_text( 8001, 'sí', $t1 ), 'Confirma.' );
	p2_check( ConfirmCod::CONFIRMED !== $cod->reply_text( 8001, 'sí', $t1 ), 'Repetir no confirma otra vez.' );
	p2_check( 'confirmed' === p2r_val( $e, "SELECT state FROM {$R} WHERE order_id=8001" ) && 'kept' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8001" ) && 1 === $q( "SELECT COUNT(*) FROM {$H} WHERE order_id=8001" ), 'Confirmada: reserva conservada, una sola.' );
	p2_check( 'confirmed' === $w1->meta['_bsc_cod_state'] && 'processing' === $w1->status && 1 === count( $w1->notes ), 'Marca privada y una nota; el estado del pedido no cambia.' );
	p2_check( 2 === count( p2r_bot( $e, $t1 ) ), 'Pregunta y un solo acuse.' );
	// Despacho: se guarda la guía y no pasa nada más.
	$w1->meta['_bsc_tracking_code'] = 'AB12CD34';
	$w1->meta['_bsc_tracking_link'] = 'https://www.servientrega.com/rastreo?g=AB12CD34';
	p2_check( ConfirmCod::DUPLICATE === $cod->handle( 8001 ) && 'confirmed' === p2r_val( $e, "SELECT state FROM {$R} WHERE order_id=8001" ) && 'kept' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8001" ), 'Confirmado y despachado: nada cambia.' );
	// Guía guardada sin confirmar: revisión, y la reserva se conserva hasta que una persona decida.
	p2r_thread( $e, 6 );
	$w2 = p2r_wc( 8002, array( 'customer' => 6, 'meta' => array( '_bsc_tracking_code' => 'ZX99YY88', '_bsc_tracking_link' => 'https://www.servientrega.com/rastreo?g=ZX99YY88' ) ) );
	p2_check( ConfirmCod::DISPATCHED === $cod->handle( 8002 ) && 'review' === p2r_val( $e, "SELECT state FROM {$R} WHERE order_id=8002" ) && 'dispatched' === p2r_val( $e, "SELECT reason FROM {$R} WHERE order_id=8002" ), 'Despachada sin confirmar: revisión.' );

	// Vencer → reponer una vez → pago tardío.
	$t3 = p2r_thread( $e, 7 );
	$w3 = p2r_wc( 8003, array( 'customer' => 7, 'in_stock' => false ) );
	p2_check( ConfirmCod::ASKED === $cod->handle( 8003 ), 'Pregunta.' );
	$e['clock']->set( new DateTimeImmutable( '@' . ( P2_NOW + 86400 ) ) );
	p2_check( ConfirmCod::REVIEWED === $cod->handle( 8003 ) && 'released' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8003" ), 'Vence: revisión y reserva liberada.' );
	p2_check( ConfirmCod::DUPLICATE === $cod->handle( 8003 ) && 1 === $q( "SELECT COUNT(*) FROM {$H} WHERE order_id=8003 AND state='released'" ), 'Reponer una sola vez.' );
	$lr = $cod->record( 8003, 'confirm', 'customer_chat', $t3 );
	p2_check( ConfirmCod::LATE === $lr && 'released' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8003" ), 'La respuesta tardía no recupera la reserva (' . $lr . ').' );
	p2_check( ConfirmCod::STOPPED === $cod->late_payment( 8003 ) && 'late_payment' === p2r_val( $e, "SELECT reason FROM {$R} WHERE order_id=8003" ), 'Pago tardío sin existencia: se detiene.' );
	p2_check( ConfirmCod::DUPLICATE === $cod->late_payment( 8003 ), 'Repetir no abre otro caso.' );
	p2_check( 'cod_no_reply|late_payment' === ( $w3->meta[ BSC\Chat\Infrastructure\Store\WooPaymentReviews::META ] ?? '' ) && 'processing' === $w3->status, 'Marca de pagos por revisar (la de PAGO01), sin tocar el pedido.' );
	p2_check( 1 === count( array_filter( $w3->notes, static fn( string $n ): bool => str_contains( $n, 'Pago tardío' ) ) ), 'Una nota del caso.' );
	// Pedido pagado con existencia: no se detiene nada.
	p2r_thread( $e, 8 );
	p2r_wc( 8004, array( 'customer' => 8, 'in_stock' => true ) );
	$cod->handle( 8004 );
	$e['clock']->set( new DateTimeImmutable( '@' . ( P2_NOW + 2 * 86400 ) ) );
	$cod->handle( 8004 );
	p2_check( ConfirmCod::PROCEED === $cod->late_payment( 8004 ) && 'no_reply' === p2r_val( $e, "SELECT reason FROM {$R} WHERE order_id=8004" ), 'Con existencia el pago sigue su camino.' );

	// Sin configuración: no se ofrece, no se pregunta, no se escribe.
	$e['clock']->set( new DateTimeImmutable( '@' . P2_NOW ) );
	$e['cfg']['hours'] = false;
	p2r_thread( $e, 9 );
	p2r_wc( 8005, array( 'customer' => 9 ) );
	p2_check( ! $cod->offered() && ConfirmCod::NO_WINDOW === $cod->handle( 8005 ) && 0 === $q( "SELECT COUNT(*) FROM {$R} WHERE order_id=8005" ) && 0 === $q( "SELECT COUNT(*) FROM {$H} WHERE order_id=8005" ), 'Sin plazo configurado: nada.' );
	$e['cfg']['hours'] = 24;

	// Cancelar con el almacén real: una reposición.
	$t6   = p2r_thread( $e, 10 );
	$th   = $e['chat']->get( $t6, 1 );
	$offer = new ProductOffer( 1, null, 'k', 'showroom', true, new Money( 100000, 'COP' ), 'Producto', 'https://bsc.invalid/p' );
	$cart  = new Cart( '11111111-1111-4111-8111-111111111111', $t6, 1, array( new CartLine( $offer, 1 ) ) );
	$e['carts']->replace( $cart, $th->version, 0 );
	$e['conn']->query( 'INSERT INTO ' . p2r_t( $e, 'orders' ) . " (id,thread_id,cart_id,cart_version,order_id,requires_review,updated_at) VALUES ('22222222-2222-4222-8222-222222222222','{$t6}','{$cart->id}',1,8006,0,UTC_TIMESTAMP(6))" );
	p2r_wc( 8006, array( 'customer' => 10, 'meta' => array( '_bsc_chat_thread_id' => $t6 ) ) );
	p2_check( ConfirmCod::ASKED === $cod->handle( 8006 ) && $cart->id === p2r_val( $e, "SELECT cart_id FROM {$H} WHERE order_id=8006" ), 'La reserva queda atada al presupuesto.' );
	$th = $e['chat']->get( $t6, 1 );
	p2_check( $cart->id === $e['cancel']->handle( $t6, $th->version, 1 )->id && 'released' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8006" ) && 'cancelled' === p2r_val( $e, 'SELECT state FROM ' . p2r_t( $e, 'carts' ) . " WHERE id='{$cart->id}'" ), 'Cancelar con el almacén real repone la reserva.' );
	try {
		$e['cancel']->handle( $t6, $th->version, 1 );
		p2_check( false, 'La segunda cancelación debe fallar.' );
	} catch ( OperationRejected $error ) {
		p2_check( 'conflict' === $error->reason, 'Conflicto en la segunda cancelación.' );
	}
	p2_check( ! $e['cancel']->release( $cart->id ) && 1 === $q( "SELECT COUNT(*) FROM {$H} WHERE order_id=8006 AND state='released'" ), 'Cancelar dos veces repone una vez.' );
	return 'pila real';
}

/** @return mysqli Conexión a la base desechable autorizada, sin excepciones (el adaptador lee `error`). */
function p2r_connect(): mysqli {
	$conn = p2_connect();
	mysqli_report( MYSQLI_REPORT_OFF );
	return $conn;
}

/**
 * Hijo de la carrera sobre la pila real.
 *
 * @param string $job Trabajo.
 * @param string $p Prefijo.
 * @param int    $index Número de hijo.
 * @param int    $order Pedido.
 * @param int    $now Reloj.
 * @param string $thread Hilo de la clienta.
 */
function p2r_child( string $job, string $p, int $index, int $order, int $now, string $thread ): void {
	$e = p2r_stack( p2r_connect(), $p, $now );
	p2r_wc( $order, array( 'customer' => $order - 8100 + 20, 'in_stock' => false ) );
	$cod = $e['cod'];
	echo "READY\n";
	fgets( STDIN );
	$result = match ( $job ) {
		'real_ask' => $cod->handle( $order ),
		'real_confirm' => $cod->reply_text( $order, 'sí', $thread ),
		'real_expiry' => 0 === $index % 2 ? $cod->reply_text( $order, 'sí', $thread ) : $cod->handle( $order ),
		'real_late' => $cod->late_payment( $order ),
		default => 'unknown',
	};
	echo 'DONE ' . $result . "\n";
}

/**
 * Carreras de procesos reales sobre la pila real: el mismo adaptador, las mismas tablas, el mismo almacén de hilos.
 *
 * @param mysqli $conn Conexión del padre.
 * @param string $prefix Prefijo.
 */
function p2r_concurrency( mysqli $conn, string $prefix ): string {
	$e = p2r_stack( $conn, $prefix, P2_NOW );
	$q = static fn( string $sql ): int => (int) p2r_val( $e, $sql );
	$H = p2r_t( $e, 'cod_holds' );
	$R = p2r_t( $e, 'cod_confirmations' );
	$J = p2r_t( $e, 'jobs' );
	$M = p2r_t( $e, 'messages' );
	$new = static function ( int $order ) use ( $e ): string {
		$thread = p2r_thread( $e, $order - 8100 + 20 );
		p2r_wc( $order, array( 'customer' => $order - 8100 + 20, 'in_stock' => false ) );
		return $thread;
	};

	// Preguntar a la vez: una pregunta, una reserva, un envío.
	$t   = $new( 8100 );
	$res = p2_race( 'real_ask', $prefix, 8100, P2_NOW, 4, $t );
	p2_check( 1 === count( array_keys( $res, ConfirmCod::ASKED, true ) ) && array() === array_diff( $res, array( ConfirmCod::ASKED, ConfirmCod::DUPLICATE, ConfirmCod::PENDING ) ), 'Real, preguntar: una sola pregunta (' . implode( ',', $res ) . ').' );
	p2_check( 1 === $q( "SELECT COUNT(*) FROM {$H} WHERE order_id=8100" ) && 1 === count( p2r_bot( $e, $t ) ) && 1 === $q( "SELECT COUNT(*) FROM {$J} WHERE thread_id='{$t}' AND kind='message.send'" ), 'Real, preguntar: una reserva, un mensaje, un envío.' );

	// Confirmar a la vez: una confirmación y un acuse.
	$t = $new( 8101 );
	$e['cod']->handle( 8101 );
	$res = p2_race( 'real_confirm', $prefix, 8101, P2_NOW, 4, $t );
	p2_check( 1 === count( array_keys( $res, ConfirmCod::CONFIRMED, true ) ) && array() === array_diff( $res, array( ConfirmCod::CONFIRMED, ConfirmCod::DUPLICATE, ConfirmCod::NOT_ASKED ) ), 'Real, confirmar: una sola confirmación (' . implode( ',', $res ) . ').' );
	p2_check( 'kept' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8101" ) && 1 === $q( "SELECT COUNT(*) FROM {$H} WHERE order_id=8101" ) && 2 === count( p2r_bot( $e, $t ) ) && 2 === $q( "SELECT COUNT(*) FROM {$J} WHERE thread_id='{$t}' AND kind='message.send'" ), 'Real, confirmar: una reserva conservada y un solo acuse.' );

	// Confirmar frente a vencer.
	foreach ( array( 8102, 8103 ) as $order ) {
		$t = $new( $order );
		$e['cod']->handle( $order );
		p2_race( 'real_expiry', $prefix, $order, P2_NOW + 86400 + 5, 4, $t );
		$row  = p2r_val( $e, "SELECT state FROM {$R} WHERE order_id={$order}" );
		$hold = p2r_val( $e, "SELECT state FROM {$H} WHERE order_id={$order}" );
		p2_check( ( 'confirmed' === $row && 'kept' === $hold ) || ( 'review' === $row && 'released' === $hold ), 'Real, confirmar o vencer: fila y reserva coherentes (' . $row . '/' . $hold . ').' );
		p2_check( 1 === $q( "SELECT COUNT(*) FROM {$H} WHERE order_id={$order}" ), 'Real, confirmar o vencer: una reserva.' );
	}

	// Pago tardío a la vez: un caso.
	$t = $new( 8110 );
	$e['cod']->handle( 8110 );
	$e['clock']->set( new DateTimeImmutable( '@' . ( P2_NOW + 86400 ) ) );
	$e['cod']->handle( 8110 );
	$before = $q( "SELECT COUNT(*) FROM {$M} WHERE thread_id='{$t}' AND author='system'" );
	$res    = p2_race( 'real_late', $prefix, 8110, P2_NOW + 86400, 4, $t );
	p2_check( 1 === count( array_keys( $res, ConfirmCod::STOPPED, true ) ) && array() === array_diff( $res, array( ConfirmCod::STOPPED, ConfirmCod::DUPLICATE ) ), 'Real, pago tardío: un solo caso (' . implode( ',', $res ) . ').' );
	p2_check( 'late_payment' === p2r_val( $e, "SELECT reason FROM {$R} WHERE order_id=8110" ) && $before + 1 === $q( "SELECT COUNT(*) FROM {$M} WHERE thread_id='{$t}' AND author='system'" ), 'Real, pago tardío: una fila y un solo aviso en el hilo.' );
	return 'carreras reales';
}

/**
 * Compuerta de la contraentrega en un proceso aparte con el módulo real y dobles mínimos de WordPress: el filtro de pasarelas se
 * engancha aunque la posventa (y el módulo) estén apagados, y con la compuerta encendida y sin configuración oculta `cod`.
 */
function p2g_child(): void {
	$GLOBALS['p2g'] = array( 'filters' => array(), 'options' => array() );
	eval( 'class WooCommerce {} function add_filter( string $n, callable $c, int $p = 10, int $a = 1 ): bool { $GLOBALS["p2g"]["filters"][ $n ][] = $c; return true; } function get_option( string $n, mixed $d = false ): mixed { return $GLOBALS["p2g"]["options"][ $n ] ?? $d; }' );
	$apply = static function ( array $gateways ): array {
		foreach ( $GLOBALS['p2g']['filters']['woocommerce_available_payment_gateways'] ?? array() as $callback ) {
			$gateways = $callback( $gateways );
		}
		return $gateways;
	};
	$all   = array( 'cod' => 1, 'bacs' => 1 );
	$boot  = static function ( bool $module, string $postsale ): void {
		putenv( 'BSC_CHAT_ENABLED=' . ( $module ? '1' : '0' ) );
		putenv( 'BSC_CHAT_SIMULATE=1' );
		putenv( 'BSC_CHAT_POSTSALE=' . $postsale );
		BSC\Chat\Module::boot();
	};
	$count = static fn(): int => count( $GLOBALS['p2g']['filters']['woocommerce_available_payment_gateways'] ?? array() );
	// Con la opción apagada o ausente no se registra ningún gancho, con el módulo encendido o apagado.
	$GLOBALS['p2g']['options'] = array( 'bsc_chat_cod_gate' => '0' );
	$boot( true, '0' );
	$boot( false, '0' );
	$GLOBALS['p2g']['options'] = array();
	$boot( true, '0' );
	p2_check( 0 === $count(), 'Sin la opción no hay ningún gancho.' );
	// Módulo y posventa apagados, opción encendida: el filtro existe, una sola vez aunque se recargue, y oculta cod.
	$GLOBALS['p2g']['options'] = array( 'bsc_chat_cod_gate' => '1' );
	$boot( false, '0' );
	$boot( true, '0' );
	$boot( false, '0' );
	p2_check( 1 === $count(), 'Con la opción encendida hay un solo gancho aunque se recargue.' );
	p2_check( array( 'bacs' => 1 ) === $apply( $all ), 'Posventa apagada y compuerta encendida: sin cod.' );
	// Si luego se apaga la opción, el filtro decide al ejecutarse y la tienda no cambia.
	$GLOBALS['p2g']['options'] = array( 'bsc_chat_cod_gate' => '0' );
	p2_check( $all === $apply( $all ), 'Opción apagada: la tienda no cambia.' );
	echo "GATE OK\n";
}

/** @return string Resultado de la compuerta en un proceso limpio. */
function p2g_run(): string {
	$process = proc_open( array( PHP_BINARY, __FILE__, '--gate' ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	p2_check( is_resource( $process ), 'no se pudo iniciar la compuerta' );
	fclose( $pipes[0] );
	$out = (string) stream_get_contents( $pipes[1] );
	$err = (string) stream_get_contents( $pipes[2] );
	foreach ( array( $pipes[1], $pipes[2] ) as $pipe ) {
		fclose( $pipe );
	}
	p2_check( 0 === proc_close( $process ) && str_contains( $out, "GATE OK\n" ), 'compuerta: ' . $err . $out );
	return 'compuerta';
}

/**
 * Reposición reintentable y reserva atada al pedido: tres puntos del cierre.
 *
 * @param mysqli $conn Conexión.
 * @param string $prefix Prefijo.
 */
function p2r_retry( mysqli $conn, string $prefix ): string {
	$e   = p2r_stack( $conn, $prefix, P2_NOW );
	$cod = $e['cod'];
	$q   = static fn( string $sql ): int => (int) p2r_val( $e, $sql );
	$H   = p2r_t( $e, 'cod_holds' );
	$offer = new ProductOffer( 1, null, 'k', 'showroom', true, new Money( 100000, 'COP' ), 'Producto', 'https://bsc.invalid/p' );
	$mk  = static function ( int $order, int $customer, string $cart_id, bool $link_before ) use ( $e, $cod, $offer ): array {
		$t    = p2r_thread( $e, $customer );
		$th   = $e['chat']->get( $t, 1 );
		$cart = new Cart( $cart_id, $t, 1, array( new CartLine( $offer, 1 ) ) );
		$e['carts']->replace( $cart, $th->version, 0 );
		p2r_wc( $order, array( 'customer' => $customer, 'meta' => array( '_bsc_chat_thread_id' => $t ) ) );
		$link = static fn() => $e['conn']->query( 'INSERT INTO ' . p2r_t( $e, 'orders' ) . " (id,thread_id,cart_id,cart_version,order_id,requires_review,updated_at) VALUES (UUID(),'{$t}','{$cart_id}',1,{$order},0,UTC_TIMESTAMP(6))" );
		if ( $link_before ) {
			$link();
		}
		p2_check( ConfirmCod::ASKED === $cod->handle( $order ), 'Pregunta.' );
		if ( ! $link_before ) {
			$link();
		}
		return array( $t, $cart );
	};

	// Punto 3: el pedido se enlaza al presupuesto después de preguntar; cart_id queda nulo y cancelar igual libera.
	[ $t1, $c1 ] = $mk( 8201, 31, '33333333-3333-4333-8333-333333333331', false );
	p2_check( null === p2r_val( $e, "SELECT cart_id FROM {$H} WHERE order_id=8201" ) && 'held' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8201" ), 'cart_id quedó nulo y la reserva sigue tomada.' );
	$th = $e['chat']->get( $t1, 1 );
	$e['cancel']->handle( $t1, $th->version, 1 );
	p2_check( 'released' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8201" ), 'Cancelar libera también por el enlace del pedido.' );
	p2_check( ! $e['cancel']->release( $c1->id ) && 1 === $q( "SELECT COUNT(*) FROM {$H} WHERE order_id=8201 AND state='released'" ), 'Y no repone otra vez.' );

	// Punto 2: la reposición cae al cancelar; el reintento del periodic la completa una vez.
	[ $t2, $c2 ] = $mk( 8202, 32, '33333333-3333-4333-8333-333333333332', true );
	[ $t3, $c3 ] = $mk( 8203, 33, '33333333-3333-4333-8333-333333333333', false );
	$broken = new CancelCart( $e['carts'], static function ( string $cart_id ): bool {
		throw new RuntimeException( 'release_down' );
	} );
	foreach ( array( array( $t2, 8202 ), array( $t3, 8203 ) ) as [ $t, $order ] ) {
		$th = $e['chat']->get( $t, 1 );
		$broken->handle( $t, $th->version, 1 );
		p2_check( 'held' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id={$order}" ), 'La reposición cayó: la reserva sigue tomada.' );
	}
	// Una reserva confirmada de un presupuesto cancelado y una de un presupuesto vigente no se tocan.
	[ $t4, $c4 ] = $mk( 8204, 34, '33333333-3333-4333-8333-333333333334', true );
	$e['cod']->record( 8204, 'confirm', 'customer_chat', $t4 );
	$th = $e['chat']->get( $t4, 1 );
	$broken->handle( $t4, $th->version, 1 );
	[ $t5, $c5 ] = $mk( 8205, 35, '33333333-3333-4333-8333-333333333335', true );
	p2_check( 'kept' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8204" ), 'La reserva confirmada sigue conservada.' );
	p2_check( 2 === $e['store']->release_cancelled( 50 ), 'El reintento libera las dos pendientes (una por cart_id, otra por el enlace).' );
	p2_check( 0 === $e['store']->release_cancelled( 50 ) && 'released' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8202" ) && 'released' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8203" ), 'Repetir no repone nada.' );
	p2_check( 'kept' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8204" ) && 'held' === p2r_val( $e, "SELECT state FROM {$H} WHERE order_id=8205" ), 'Confirmada y vigente intactas.' );
	try {
		$e['store']->release_cancelled( 0 );
		p2_check( false, 'Un límite inválido debe fallar.' );
	} catch ( InvalidArgumentException $error ) {
		p2_check( 'invalid_sweep_limit' === $error->getMessage(), 'Límite acotado.' );
	}
	return 'reintento';
}

if ( '--gate' === ( $argv[1] ?? '' ) ) {
	try {
		p2g_child();
		exit( 0 );
	} catch ( Throwable $error ) {
		fwrite( STDERR, 'GATE FALLA: ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . "\n" );
		exit( 1 );
	}
}

if ( '--child' === ( $argv[1] ?? '' ) ) {
	str_starts_with( (string) $argv[2], 'real_' )
		? p2r_child( (string) $argv[2], (string) $argv[3], (int) $argv[4], (int) $argv[5], (int) $argv[6], (string) ( $argv[7] ?? '' ) )
		: p2_child( (string) $argv[2], (string) $argv[3], (int) $argv[4], (int) $argv[5], (int) $argv[6] );
	exit( 0 );
}

try {
	$db        = p2_connect();
	$prefix    = 'p2' . bin2hex( random_bytes( 4 ) ) . '_';
	$scenarios = array( 'p2_unconfigured', 'p2_duplicate_confirm', 'p2_expiry', 'p2_late_payment', 'p2_cancel', 'p2_interruption' );
	$run       = static function ( array $order ) use ( $db, $prefix ): array {
		$out = array( 'dominio' => p2_domain() );
		foreach ( $order as $name ) {
			p2_create( $db, $prefix );
			$out[ $name ] = $name( $db, $prefix );
		}
		return $out;
	};
	try {
		$first  = $run( $scenarios );
		echo "PAGO02 un proceso OK\n";
		// Desde un estado limpio y en orden inverso: el mismo resultado.
		$second = $run( array_reverse( $scenarios ) );
		ksort( $first );
		ksort( $second );
		p2_check( $first === $second, 'Desde un estado limpio y en otro orden, el mismo resultado.' );
		p2_create( $db, $prefix );
		p2_check( 'carreras' === p2_concurrency( $db, $prefix ), 'Carreras reales.' );
		echo "PAGO02 MySQL OK\n";
		$real = 'z' . bin2hex( random_bytes( 4 ) ) . '_';
		$conn = p2r_connect();
		try {
			p2r_create( $conn, $real );
			p2_check( 'pila real' === p2r_flow( $conn, $real ), 'De punta a punta.' );
			echo "PAGO02 pila real OK\n";
			p2r_drop( $conn, $real );
			p2r_create( $conn, $real );
			p2_check( 'reintento' === p2r_retry( $conn, $real ), 'Reintento y enlace.' );
			p2_check( 'compuerta' === p2g_run(), 'Compuerta.' );
			echo "PAGO02 reintento y compuerta OK\n";
			p2r_drop( $conn, $real );
			p2r_create( $conn, $real );
			p2_check( 'carreras reales' === p2r_concurrency( $conn, $real ), 'Carreras reales.' );
			echo "PAGO02 carreras reales OK\n";
		} finally {
			p2r_drop( $conn, $real );
		}
	} finally {
		p2_drop( $db, $prefix );
	}
	echo "OK PAGO02\n";
	exit( 0 );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'PAGO02 FALLA: ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	exit( 1 );
}
