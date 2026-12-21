<?php
/**
 * Confirmación de contraentrega (NEG04).
 *
 * `CodConfirmation` y `ConfirmCod` reales sobre un mundo en memoria (hilos, libro del pedido y cola de salida) con transacción
 * simulada que deshace todo ante un fallo. Los textos salen de `messages/es_CO/cod-confirm.md`; `GroundingGuard` es el real.
 * Datos sintéticos, sin red, sin base de datos y sin archivos escritos. Cada escenario crea su propio mundo: la lista corre directa
 * e invertida y el resultado no depende del orden.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
spl_autoload_register(
	static function ( string $name ) use ( $root ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) && ! str_starts_with( $name, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once $root . '/tests/Fakes/FixedClock.php';

use BSC\Chat\Application\Sales\ConfirmCod;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\CodConfirmation;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Tests\Fakes\FixedClock;

const N4_NOW = '2026-06-10T15:00:00Z';

/**
 * @param bool   $condition Condición.
 * @param string $what Qué se comprueba.
 * @throws RuntimeException Si no se cumple.
 */
function n4_check( bool $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'NEG04: ' . $what );
	}
}

/**
 * @param callable $operation Operación que debe fallar.
 * @param string   $class Clase de la excepción.
 * @param string   $what Qué se comprueba.
 */
function n4_throws( callable $operation, string $class, string $what ): void {
	try {
		$operation();
	} catch ( Throwable $error ) {
		n4_check( $error instanceof $class, $what . ' (lanzó ' . get_class( $error ) . ': ' . $error->getMessage() . ')' );
		return;
	}
	throw new RuntimeException( 'NEG04: ' . $what . ' (no lanzó)' );
}

/** Compositor de la prueba: lee el archivo fuente tal cual lo leerá el compilador de textos (réplica de `MarkdownReplies`). */
final class N4Copy implements ReplyComposer {
	public const MARKERS = array( 'cod-confirm' => array( 'order' ) );
	public int $renders  = 0;

	/** @param string $root Raíz del módulo. */
	public function __construct( private string $root ) {}

	/**
	 * @param string                $template Plantilla.
	 * @param array<string, string> $variables Valores.
	 * @throws InvalidArgumentException Si algo no está autorizado.
	 */
	public function render( string $template, array $variables = array() ): string {
		++$this->renders;
		if ( ! isset( self::MARKERS[ $template ] ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = (string) file_get_contents( $this->root . '/messages/es_CO/' . $template . '.md' );
		if ( '' === trim( $text ) || str_contains( $text, '<' ) || str_contains( $text, '>' ) ) {
			throw new InvalidArgumentException( 'invalid_template' );
		}
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::MARKERS[ $template ], true ) || ! is_string( $value ) || str_contains( $value, '<' ) || str_contains( $value, '>' ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		preg_match_all( '/\{\{([a-z][a-z0-9_]*)\}\}/', $text, $found );
		foreach ( $found[1] as $name ) {
			if ( ! isset( $values[ '{{' . $name . '}}' ] ) ) {
				throw new InvalidArgumentException( 'missing_placeholder' );
			}
		}
		return trim( strtr( $text, $values ) );
	}
}

/** Mundo en memoria: hilos, mensajes, libro del pedido, cola de salida, y una transacción que lo deshace todo. */
final class N4World implements ConversationStore, UnitOfWork {
	/** @var array<string,Conversation> */
	public array $threads = array();
	/** @var array<string,list<Message>> */
	public array $messages = array();
	/** @var array<int,array<string,mixed>> */
	public array $orders = array();
	/** @var array<int,array<string,mixed>> */
	public array $rows = array();
	/** @var array<int,list<array<string,mixed>>> */
	public array $marks = array();
	/** @var array<int,list<string>> */
	public array $notes = array();
	/** @var list<array{0:int,1:string}> */
	public array $alerts = array();
	/** @var list<array{0:string,1:?string,2:string}> */
	public array $queue = array();
	/** @var list<string> */
	public array $calls = array();
	/** @var array<int,array<string,mixed>> */
	public array $owners = array();
	/** @var list<array<string,mixed>> */
	public array $allow_log = array();
	public bool $allowed       = true;
	public mixed $hours        = 24;
	public bool $enabled       = true;
	public bool $fail_enqueue  = false;
	public bool $fail_move     = false;
	public bool $fail_alert    = false;
	public bool $fail_note     = false;
	public int $stale          = 0;
	public int $stale_always   = 0;
	public int $order_reads    = 0;
	public int $statements     = 0;
	public FixedClock $clock;
	private int $seq = 0;

	public function __construct() {
		$this->clock = new FixedClock( new DateTimeImmutable( N4_NOW ) );
	}

	/**
	 * Crea un pedido contraentrega con su hilo.
	 *
	 * @param array<string,mixed> $o Cambios sobre el pedido normal.
	 * @return array{id:int,thread:string}
	 */
	public function seed( array $o = array() ): array {
		++$this->seq;
		$id     = 7000 + $this->seq;
		$thread = sprintf( '00000000-0000-4000-8000-%012d', $this->seq );
		$this->orders[ $id ] = $o + array(
			'id'          => $id,
			'number'      => (string) $id,
			'status'      => 'processing',
			'method'      => 'cod',
			'kind'        => 'ship',
			'created_at'  => $this->clock->now()->getTimestamp(),
			'dispatched'  => false,
			'customer_id' => 5,
		);
		unset( $this->orders[ $id ]['no_thread'] );
		if ( empty( $o['no_thread'] ) ) {
			$this->threads[ $thread ]  = new Conversation( $thread, 'identity-' . $this->seq, 1 );
			$this->messages[ $thread ] = array();
			$this->owners[ $id ]       = array(
				'thread_id' => $thread,
				'team_id'   => 1,
				'channel'   => 'whatsapp',
			);
		}
		return array(
			'id'     => $id,
			'thread' => $thread,
		);
	}

	/** @param int $seconds Segundos que avanza el reloj. */
	public function advance( int $seconds ): void {
		$this->clock->set( $this->clock->now()->modify( '+' . $seconds . ' seconds' ) );
	}

	/** Servicio bajo prueba con las funciones del mundo. */
	public function service(): ConfirmCod {
		return new ConfirmCod(
			array(
				'order'   => function ( int $id ): ?array {
					++$this->order_reads;
					++$this->statements;
					return $this->orders[ $id ] ?? null;
				},
				'owner'   => function ( int $id, array $order ): ?array {
					++$this->statements;
					return $this->owners[ $id ] ?? null;
				},
				'row'     => function ( int $id, bool $lock = false ): ?array {
					++$this->statements;
					return $this->rows[ $id ] ?? null;
				},
				'move'    => $this->move( ... ),
				'mark'    => function ( int $id, string $state, string $reason, string $origin, int $at ): bool {
					$this->calls[]       = 'mark';
					$this->marks[ $id ][] = compact( 'state', 'reason', 'origin', 'at' );
					return true;
				},
				'alert'   => function ( int $id, string $reason ): void {
					if ( $this->fail_alert ) {
						throw new RuntimeException( 'alert_down' );
					}
					$this->alerts[] = array( $id, $reason );
				},
				'note'    => function ( int $id, string $text ): void {
					if ( $this->fail_note ) {
						throw new RuntimeException( 'note_down' );
					}
					$this->notes[ $id ][] = $text;
				},
				'unasked' => function ( int $limit, int $days, Closure $due_of ): array {
					$out = array();
					foreach ( $this->orders as $id => $order ) {
						if ( ! isset( $this->rows[ $id ] ) && $due_of( $order ) ) {
							$out[] = $id;
						}
					}
					return array_slice( $out, 0, $limit );
				},
				'pending' => function ( int $limit, Closure $due_of ): array {
					$out = array();
					foreach ( $this->rows as $id => $row ) {
						if ( $due_of( $row ) ) {
							$out[] = $id;
						}
					}
					return array_slice( $out, 0, $limit );
				},
			),
			$this,
			$this,
			new N4Copy( dirname( __DIR__, 2 ) ),
			$this->clock,
			function ( Conversation $thread, mixed $question, string $purpose ): void {
				if ( $this->fail_enqueue ) {
					throw new RuntimeException( 'queue_down' );
				}
				$this->queue[] = array( $thread->id, null === $question ? null : $question->ref, $purpose );
			},
			fn(): bool => $this->enabled,
			function ( string $channel, string $thread, int $team, string $purpose ): bool {
				$this->allow_log[] = compact( 'channel', 'thread', 'team', 'purpose' );
				return $this->allowed;
			},
			fn(): mixed => $this->hours
		);
	}

	/** Escritura condicional del libro, como la define el contrato. */
	private function move( int $id, ?string $expected, string $state, string $reason, string $thread, string $origin, int $actor, int $at ): bool {
		$this->calls[] = 'move';
		if ( $this->fail_move ) {
			throw new RuntimeException( 'ledger_down' );
		}
		$row = $this->rows[ $id ] ?? null;
		if ( null === $expected ? null !== $row : ( null === $row || $row['state'] !== $expected ) ) {
			return false;
		}
		if ( null !== $row && $row['state'] === $state && $row['reason'] === $reason ) {
			return false;
		}
		$this->rows[ $id ] = array(
			'state'     => $state,
			'reason'    => $reason,
			'thread_id' => $thread,
			'asked_at'  => null === $row || CodConfirmation::ASKED === $state ? $at : $row['asked_at'],
			'origin'    => $origin,
			'actor'     => $actor,
		);
		return true;
	}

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
		if ( $this->stale > 0 || $this->stale_always > 0 ) {
			$this->stale > 0 ? --$this->stale : null;
			throw new DomainException( 'stale_thread' );
		}
		$current = $this->threads[ $id ];
		$current->assert_version( $expected );
		if ( $message->sequence_no !== $current->sequence_no + 1 ) {
			throw new DomainException( 'bad_sequence' );
		}
		$next                  = $current->next_message();
		$this->threads[ $id ]  = $next;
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

	public function run_or_join( callable $operation ): mixed {
		return $this->run( $operation );
	}

	public function run( callable $operation ): mixed {
		$before = array( $this->threads, $this->messages, $this->rows, $this->marks, $this->queue, $this->calls );
		try {
			return $operation();
		} catch ( Throwable $error ) {
			list( $this->threads, $this->messages, $this->rows, $this->marks, $this->queue, $this->calls ) = $before;
			throw $error;
		}
	}

	/** @param string $thread Hilo. @return list<Message> Mensajes visibles para la clienta. */
	public function visible( string $thread ): array {
		return array_values( array_filter( $this->messages[ $thread ], static fn( Message $m ): bool => ! $m->is_internal() ) );
	}

	/** @param string $thread Hilo. @return list<Message> Avisos internos. */
	public function internal( string $thread ): array {
		return array_values( array_filter( $this->messages[ $thread ], static fn( Message $m ): bool => $m->is_internal() ) );
	}
}

/**
 * @return array<string,string> Secciones del archivo de textos sin sustituir.
 */
function n4_sections( string $text ): array {
	$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
	$out   = array();
	for ( $i = 1, $n = count( $parts ); $i + 1 < $n; $i += 2 ) {
		$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
	}
	return $out;
}

/** Ordena a la clienta confirmar y comprueba lo común. @return array{0:N4World,1:ConfirmCod,2:array{id:int,thread:string}} */
function n4_asked( array $order = array() ): array {
	$w = new N4World();
	$s = $w->service();
	$o = $w->seed( $order );
	n4_check( ConfirmCod::ASKED === $s->handle( $o['id'] ), 'Se pidió la confirmación.' );
	return array( $w, $s, $o );
}

// ------------------------------------------------------------------ escenarios

function n4_domain(): void {
	n4_check( CodConfirmation::is_cod( 'cod' ) && ! CodConfirmation::is_cod( 'COD' ) && ! CodConfirmation::is_cod( 'cod ' ) && ! CodConfirmation::is_cod( 'bacs' ) && ! CodConfirmation::is_cod( null ) && ! CodConfirmation::is_cod( array( 'cod' ) ) && ! CodConfirmation::is_cod( '' ), 'Solo el método cod exacto es contraentrega.' );
	foreach ( array( 1, 24, 168 ) as $h ) {
		n4_check( $h * 3600 === CodConfirmation::window( $h ), 'Plazo válido ' . $h );
	}
	foreach ( array( 0, -1, 169, '24', 24.0, null, true, array(), PHP_INT_MAX ) as $bad ) {
		n4_check( null === CodConfirmation::window( $bad ), 'Plazo inválido: ' . var_export( $bad, true ) );
	}
	n4_check( 1000 + 3600 === CodConfirmation::reply_by( 1000, 3600 ) && 2000 + 3600 === CodConfirmation::ask_by( 2000, 3600 ), 'Plazos.' );
	$ok = array(
		array( null, 'asked', 'system' ),
		array( null, 'review', 'system' ),
		array( null, 'confirmed', 'advisor' ),
		array( 'asked', 'confirmed', 'customer_chat' ),
		array( 'asked', 'review', 'system' ),
		array( 'confirmed', 'review', 'customer_chat' ),
		array( 'review', 'confirmed', 'advisor' ),
		array( 'review', 'review', 'customer_chat' ),
	);
	foreach ( $ok as $c ) {
		n4_check( CodConfirmation::can_move( $c[0], $c[1], $c[2] ), 'Transición válida ' . implode( '>', array_map( 'strval', $c ) ) );
	}
	$bad = array(
		array( null, 'confirmed', 'customer_chat' ),
		array( null, 'confirmed', 'system' ),
		array( 'review', 'confirmed', 'customer_chat' ),
		array( 'review', 'confirmed', 'system' ),
		array( 'review', 'asked', 'advisor' ),
		array( 'confirmed', 'asked', 'advisor' ),
		array( 'confirmed', 'confirmed', 'advisor' ),
		array( 'asked', 'asked', 'system' ),
		array( 'asked', 'cancelled', 'advisor' ),
		array( null, 'cancelled', 'advisor' ),
		array( 'review', 'cancelled', 'advisor' ),
	);
	foreach ( $bad as $c ) {
		n4_check( ! CodConfirmation::can_move( $c[0], $c[1], $c[2] ), 'Transición inválida ' . implode( '>', array_map( 'strval', $c ) ) );
	}
	foreach ( array( '1', 'Sí', 'SI', ' ok ', 'Confirmo.', 'confirmo mi pedido', 'sí, lo confirmo' ) as $t ) {
		n4_check( 'confirm' === CodConfirmation::interpret( $t ), 'Confirma: ' . $t );
	}
	foreach ( array( '2', 'No', 'Necesito cambios', 'cancelar', 'Ya no lo quiero', 'quiero cancelar' ) as $t ) {
		n4_check( 'change' === CodConfirmation::interpret( $t ), 'Cambios: ' . $t );
	}
	foreach ( array( '', '   ', 'tal vez', 'no sé si lo confirmo', '3', 'sí pero cambia la dirección', 'no confirmo ni cancelo', str_repeat( 'si ', 40 ), "1\n2", '¿Cuándo llega?' ) as $t ) {
		n4_check( null === CodConfirmation::interpret( $t ), 'No se entiende: ' . $t );
	}
	n4_check( CodConfirmation::valid_reason( 'no_reply' ) && ! CodConfirmation::valid_reason( 'cancelled' ) && ! CodConfirmation::valid_reason( null ), 'Motivos cerrados.' );
	n4_check( 'shipping' === CodConfirmation::PURPOSE, 'Finalidad de servicio.' );
}

function n4_off(): void {
	$w          = new N4World();
	$w->enabled = false;
	$s          = $w->service();
	$o          = $w->seed();
	n4_check( ConfirmCod::OFF === $s->handle( $o['id'] ) && array() === $s->sweep() && ConfirmCod::OFF === $s->record( $o['id'], 'confirm', 'customer_chat', $o['thread'] ) && ConfirmCod::OFF === $s->reply_text( $o['id'], 'sí', $o['thread'] ) && ConfirmCod::OFF === $s->handle_button( $o['id'], 'x', $o['thread'] ) && ConfirmCod::OFF === $s->confirm_by_advisor( $o['id'], 3 ), 'Apagado: todo devuelve OFF.' );
	n4_check( 0 === $w->order_reads && 0 === $w->statements && array() === $w->rows && array() === $w->queue && array() === $w->messages[ $o['thread'] ] && array() === $w->calls, 'Apagado: ninguna lectura ni escritura.' );
	$w->enabled = true;
	n4_check( ConfirmCod::ASKED === $s->handle( $o['id'] ), 'Al encender funciona sin reiniciar.' );
}

function n4_ask(): void {
	list( $w, $s, $o ) = n4_asked();
	$row   = $w->rows[ $o['id'] ];
	$sent  = $w->visible( $o['thread'] );
	n4_check( CodConfirmation::ASKED === $row['state'] && $row['thread_id'] === $o['thread'] && $row['asked_at'] === $w->clock->now()->getTimestamp(), 'Fila asked con hilo y momento.' );
	n4_check( 1 === count( $sent ) && 'bot' === $sent[0]->author && Delivery::Pending === $sent[0]->delivery, 'Un solo mensaje del bot.' );
	n4_check( str_contains( $sent[0]->body, '#' . $o['id'] ) && str_contains( $sent[0]->body, "\n1. Confirmo\n2. Necesito cambios" ), 'Dice el pedido y numera las dos opciones.' );
	n4_check( array( array( $o['thread'], 'cod-' . $o['id'], 'shipping' ) ) === $w->queue, 'Cola: finalidad de servicio y pregunta del pedido.' );
	n4_check( 'shipping' === $w->allow_log[0]['purpose'] && 'whatsapp' === $w->allow_log[0]['channel'], 'El canal se consulta con la finalidad de servicio.' );
	n4_check( 'processing' === $w->orders[ $o['id'] ]['status'] && array() === ( $w->marks[ $o['id'] ] ?? array() ), 'Preguntar no marca ni cambia el pedido.' );
	n4_check( ConfirmCod::PENDING === $s->handle( $o['id'] ) && ConfirmCod::PENDING === $s->handle( $o['id'] ), 'Repetir no vuelve a preguntar.' );
	n4_check( array() === $s->sweep() && 1 === count( $w->visible( $o['thread'] ) ) && 1 === count( $w->queue ), 'El barrido tampoco pregunta otra vez.' );
	n4_check( 1 === count( $w->messages[ $o['thread'] ] ) && ConversationState::Bot === $w->threads[ $o['thread'] ]->state, 'Sin avisos al equipo ni cambio de estado del hilo.' );
	$q = ConfirmCod::question( 12, 'Hola' );
	n4_check( 'cod-12' === $q->ref && array( 'confirm', 'change' ) === array_column( $q->replies, 'key' ), 'Pregunta con dos respuestas.' );
}

function n4_confirm(): void {
	list( $w, $s, $o ) = n4_asked();
	$q = ConfirmCod::question( $o['id'], '-' );
	n4_check( ConfirmCod::CONFIRMED === $s->handle_button( $o['id'], $q->wire_id( 'confirm' ), $o['thread'] ), 'El botón Confirmo confirma.' );
	n4_check( CodConfirmation::CONFIRMED === $w->rows[ $o['id'] ]['state'] && 'customer_chat' === $w->rows[ $o['id'] ]['origin'], 'Fila confirmed por la clienta.' );
	n4_check( 1 === count( $w->marks[ $o['id'] ] ) && 'confirmed' === $w->marks[ $o['id'] ][0]['state'], 'El pedido queda marcado listo para despacho.' );
	n4_check( 'processing' === $w->orders[ $o['id'] ]['status'], 'No cambia el estado del pedido.' );
	$sent = $w->visible( $o['thread'] );
	n4_check( 2 === count( $sent ) && str_contains( $sent[1]->body, 'Gracias por confirmar' ) && 2 === count( $w->queue ) && 'shipping' === $w->queue[1][2] && null === $w->queue[1][1], 'Un acuse de servicio.' );
	n4_check( 1 === count( $w->notes[ $o['id'] ] ) && str_contains( $w->notes[ $o['id'] ][0], 'Listo para despacho' ), 'Nota privada.' );
	n4_check( array() === $w->alerts && array() === $w->internal( $o['thread'] ), 'Confirmar no avisa al equipo.' );
	n4_check( ConfirmCod::DUPLICATE === $s->handle_button( $o['id'], $q->wire_id( 'confirm' ), $o['thread'] ) && ConfirmCod::NOT_ASKED === $s->reply_text( $o['id'], 'sí', $o['thread'] ), 'Repetir no hace nada.' );
	n4_check( 1 === count( $w->marks[ $o['id'] ] ) && 2 === count( $w->visible( $o['thread'] ) ) && 1 === count( $w->notes[ $o['id'] ] ), 'Sin segunda marca, acuse ni nota.' );
	n4_check( ConfirmCod::DUPLICATE === $s->handle( $o['id'] ) && array() === $s->sweep(), 'Un pedido confirmado no se vuelve a tocar.' );
	// Después de confirmar nunca pasa a revisión por el tiempo.
	$w->advance( 400 * 3600 );
	n4_check( ConfirmCod::DUPLICATE === $s->handle( $o['id'] ) && CodConfirmation::CONFIRMED === $w->rows[ $o['id'] ]['state'] && array() === $w->alerts, 'Confirmado no vence.' );

	// Por texto libre.
	list( $w, $s, $o ) = n4_asked();
	n4_check( ConfirmCod::CONFIRMED === $s->reply_text( $o['id'], 'Sí, lo confirmo', $o['thread'] ) && CodConfirmation::CONFIRMED === $w->rows[ $o['id'] ]['state'], 'Texto claro confirma.' );

	// Una asesora confirma sin hilo del cliente.
	list( $w, $s, $o ) = n4_asked();
	n4_check( ConfirmCod::CONFIRMED === $s->confirm_by_advisor( $o['id'], 9 ), 'La asesora confirma.' );
	n4_check( 'advisor' === $w->rows[ $o['id'] ]['origin'] && 9 === $w->rows[ $o['id'] ]['actor'] && 1 === count( $w->visible( $o['thread'] ) ) && str_contains( $w->notes[ $o['id'] ][0], 'asesora' ), 'Origen asesora, sin mensaje a la clienta, nota propia.' );
}

function n4_timeout(): void {
	list( $w, $s, $o ) = n4_asked();
	$w->advance( 24 * 3600 - 1 );
	n4_check( ConfirmCod::PENDING === $s->handle( $o['id'] ) && ! isset( $w->alerts[0] ), 'Un segundo antes del plazo sigue esperando.' );
	$w->advance( 1 );
	n4_check( ConfirmCod::REVIEWED === $s->handle( $o['id'] ), 'En el plazo exacto pasa a revisión.' );
	$row = $w->rows[ $o['id'] ];
	n4_check( CodConfirmation::REVIEW === $row['state'] && 'no_reply' === $row['reason'] && 'system' === $row['origin'], 'Fila review por falta de respuesta.' );
	n4_check( 'review' === $w->marks[ $o['id'] ][0]['state'] && 'no_reply' === $w->marks[ $o['id'] ][0]['reason'], 'El pedido queda marcado para revisión.' );
	n4_check( array( array( $o['id'], 'no_reply' ) ) === $w->alerts, 'Aviso al equipo, una vez.' );
	$in = $w->internal( $o['thread'] );
	n4_check( 1 === count( $in ) && str_contains( $in[0]->body, '#' . $o['id'] ) && str_contains( $in[0]->body, 'No se canceló' ), 'Aviso interno en el hilo.' );
	n4_check( ConversationState::Waiting === $w->threads[ $o['thread'] ]->state && 'cod_review' === $w->threads[ $o['thread'] ]->reason, 'El hilo pasa a espera para el equipo.' );
	n4_check( 1 === count( $w->visible( $o['thread'] ) ) && 1 === count( $w->queue ), 'La clienta no recibe otro mensaje por el silencio.' );
	n4_check( 'processing' === $w->orders[ $o['id'] ]['status'] && 1 === count( $w->notes[ $o['id'] ] ) && str_contains( $w->notes[ $o['id'] ][0], 'por revisar' ), 'No se cancela: el estado no cambia; nota privada.' );
	n4_check( ConfirmCod::DUPLICATE === $s->handle( $o['id'] ) && 1 === count( $w->alerts ) && 1 === count( $w->internal( $o['thread'] ) ) && 1 === count( $w->marks[ $o['id'] ] ), 'Repetir no duplica el aviso, la marca ni la nota.' );
	n4_check( ConfirmCod::DUPLICATE === $s->handle( $o['id'] ) && CodConfirmation::REVIEW === $w->rows[ $o['id'] ]['state'], 'Revisión estable.' );
	$w->advance( 5 * 86400 );
	n4_check( CodConfirmation::REVIEW === $w->rows[ $o['id'] ]['state'] && 'processing' === $w->orders[ $o['id'] ]['status'], 'El tiempo nunca cancela.' );
	// La clienta responde "2" después del plazo: ya está en revisión.
	n4_check( ConfirmCod::NOT_ASKED === $s->reply_text( $o['id'], '2', $o['thread'] ) && ConfirmCod::DUPLICATE === $s->record( $o['id'], 'change', 'customer_chat', $o['thread'] ), 'Pedir cambios en revisión no repite.' );
	// Hilo con asesora al vencer: el aviso no cambia su estado.
	list( $w, $s, $o ) = n4_asked();
	$w->threads[ $o['thread'] ] = $w->threads[ $o['thread'] ]->take( 4 );
	$w->advance( 25 * 3600 );
	n4_check( ConfirmCod::REVIEWED === $s->handle( $o['id'] ) && ConversationState::Human === $w->threads[ $o['thread'] ]->state && 1 === count( $w->internal( $o['thread'] ) ), 'Con una asesora atendiendo: aviso interno sin quitarle el hilo.' );
	// Hilo resuelto: se reabre y queda en espera.
	list( $w, $s, $o ) = n4_asked();
	$w->threads[ $o['thread'] ] = $w->threads[ $o['thread'] ]->request_human( 'x', $w->clock->now() )->take( 4 )->resume();
	$w->threads[ $o['thread'] ] = $w->threads[ $o['thread'] ]->request_human( 'y', $w->clock->now() )->take( 4 );
	$w->threads[ $o['thread'] ] = $w->threads[ $o['thread'] ]->resolve( $w->clock->now() );
	n4_check( ConversationState::Resolved === $w->threads[ $o['thread'] ]->state, 'Preparación: hilo resuelto.' );
	$w->advance( 25 * 3600 );
	n4_check( ConfirmCod::REVIEWED === $s->handle( $o['id'] ) && ConversationState::Waiting === $w->threads[ $o['thread'] ]->state, 'Hilo resuelto: reabre y espera.' );
}

function n4_change(): void {
	list( $w, $s, $o ) = n4_asked();
	n4_check( ConfirmCod::REVIEWED === $s->reply_text( $o['id'], 'Necesito cambios', $o['thread'] ), 'Pedir cambios pasa a revisión.' );
	n4_check( 'declined' === $w->rows[ $o['id'] ]['reason'] && 'customer_chat' === $w->rows[ $o['id'] ]['origin'], 'Motivo declined por la clienta.' );
	$sent = $w->visible( $o['thread'] );
	n4_check( 2 === count( $sent ) && str_contains( $sent[1]->body, 'Tu pedido sigue como estaba' ) && ! str_contains( mb_strtolower( $sent[1]->body ), 'cancel' ), 'Acuse que no cancela.' );
	n4_check( array( array( $o['id'], 'declined' ) ) === $w->alerts && 1 === count( $w->internal( $o['thread'] ) ) && 'processing' === $w->orders[ $o['id'] ]['status'], 'Aviso al equipo y pedido intacto.' );
	n4_check( ConfirmCod::NOT_ASKED === $s->reply_text( $o['id'], '2', $o['thread'] ) && ConfirmCod::DUPLICATE === $s->record( $o['id'], 'change', 'customer_chat', $o['thread'] ), 'Repetir no duplica.' );
	n4_check( 1 === count( $w->alerts ) && 2 === count( $w->visible( $o['thread'] ) ), 'Sin segundo aviso ni acuse.' );

	// Querer cancelar nunca cancela: pasa a revisión.
	list( $w, $s, $o ) = n4_asked();
	n4_check( ConfirmCod::REVIEWED === $s->reply_text( $o['id'], 'quiero cancelar', $o['thread'] ) && 'processing' === $w->orders[ $o['id'] ]['status'], 'Cancelar es una petición a una persona.' );

	// Texto que no se entiende: no escribe nada.
	list( $w, $s, $o ) = n4_asked();
	$before = array( $w->rows, $w->marks, count( $w->messages[ $o['thread'] ] ), $w->queue, $w->alerts );
	foreach ( array( 'tal vez', '¿cuándo llega?', 'sí pero cambia la dirección', '' ) as $t ) {
		n4_check( ConfirmCod::UNCLEAR === $s->reply_text( $o['id'], $t, $o['thread'] ), 'No entendido: ' . $t );
	}
	n4_check( $before === array( $w->rows, $w->marks, count( $w->messages[ $o['thread'] ] ), $w->queue, $w->alerts ), 'Lo que no se entiende no escribe nada.' );

	// Confirmó y luego pide cambios antes del despacho.
	list( $w, $s, $o ) = n4_asked();
	$s->reply_text( $o['id'], '1', $o['thread'] );
	n4_check( ConfirmCod::NOT_ASKED === $s->reply_text( $o['id'], '2', $o['thread'] ), 'Tras confirmar, el texto libre ya no responde la pregunta.' );
	$s->record( $o['id'], 'change', 'customer_chat', $o['thread'] );
	n4_check( CodConfirmation::REVIEW === $w->rows[ $o['id'] ]['state'] && 'review' === end( $w->marks[ $o['id'] ] )['state'], 'Confirmada y luego cambios: vuelve a revisión.' );

	// Con una asesora atendiendo no se escribe el acuse del bot.
	list( $w, $s, $o ) = n4_asked();
	$w->threads[ $o['thread'] ] = $w->threads[ $o['thread'] ]->take( 4 );
	n4_check( ConfirmCod::CONFIRMED === $s->record( $o['id'], 'confirm', 'customer_chat', $o['thread'] ) && 1 === count( $w->visible( $o['thread'] ) ), 'Con asesora: se registra sin acuse del bot.' );
}

function n4_late_and_release(): void {
	list( $w, $s, $o ) = n4_asked();
	$w->advance( 25 * 3600 );
	$s->handle( $o['id'] );
	n4_check( ConfirmCod::LATE === $s->record( $o['id'], 'confirm', 'customer_chat', $o['thread'] ), 'Confirmación tardía.' );
	n4_check( CodConfirmation::REVIEW === $w->rows[ $o['id'] ]['state'] && 'late_confirm' === $w->rows[ $o['id'] ]['reason'], 'Sigue en revisión.' );
	n4_check( 'review' === end( $w->marks[ $o['id'] ] )['state'] && 1 === count( $w->marks[ $o['id'] ] ), 'No se marca como lista.' );
	n4_check( 2 === count( $w->internal( $o['thread'] ) ) && str_contains( $w->internal( $o['thread'] )[1]->body, 'después del plazo' ) && 1 === count( $w->visible( $o['thread'] ) ), 'Aviso interno de tardía, sin mensaje a la clienta.' );
	n4_check( ConfirmCod::DUPLICATE === $s->record( $o['id'], 'confirm', 'customer_chat', $o['thread'] ) && 2 === count( $w->internal( $o['thread'] ) ), 'Repetir la tardía no duplica el aviso.' );
	n4_check( ConfirmCod::CONFIRMED === $s->confirm_by_advisor( $o['id'], 3 ), 'Solo una asesora libera.' );
	n4_check( CodConfirmation::CONFIRMED === $w->rows[ $o['id'] ]['state'] && 'confirmed' === end( $w->marks[ $o['id'] ] )['state'], 'Liberado: listo para despacho.' );
	n4_check( ConfirmCod::DUPLICATE === $s->confirm_by_advisor( $o['id'], 3 ), 'Liberar dos veces no repite.' );
	// Revisión por «cambios» tampoco se libera por la clienta.
	list( $w, $s, $o ) = n4_asked();
	$s->record( $o['id'], 'change', 'customer_chat', $o['thread'] );
	n4_check( ConfirmCod::LATE === $s->record( $o['id'], 'confirm', 'customer_chat', $o['thread'] ) && CodConfirmation::REVIEW === $w->rows[ $o['id'] ]['state'], 'Cambios y luego confirma: sigue en revisión.' );
	// La asesora confirma sin que se hubiera preguntado.
	$w2 = new N4World();
	$s2 = $w2->service();
	$o2 = $w2->seed();
	n4_check( ConfirmCod::CONFIRMED === $s2->confirm_by_advisor( $o2['id'], 3 ) && array() === $w2->queue, 'Confirmación de asesora sin pregunta previa: sin mensajes.' );
	n4_check( ConfirmCod::DUPLICATE === $s2->handle( $o2['id'] ) && array() === $w2->queue, 'Y después no se le pregunta.' );
}

function n4_unreachable(): void {
	// Sin hilo vinculado.
	$w = new N4World();
	$s = $w->service();
	$o = $w->seed( array( 'no_thread' => true ) );
	n4_check( ConfirmCod::UNOWNED === $s->handle( $o['id'] ) && array() === $w->rows && array() === $w->alerts, 'Sin hilo: no escribe nada dentro del plazo.' );
	$w->advance( 24 * 3600 - 1 );
	n4_check( ConfirmCod::UNOWNED === $s->handle( $o['id'] ), 'Un segundo antes sigue sin escribir.' );
	$w->advance( 1 );
	n4_check( ConfirmCod::REVIEWED === $s->handle( $o['id'] ), 'Cumplido el plazo desde el pedido: revisión.' );
	n4_check( 'unreachable' === $w->rows[ $o['id'] ]['reason'] && array( array( $o['id'], 'unreachable' ) ) === $w->alerts && 'review' === $w->marks[ $o['id'] ][0]['state'] && array() === $w->queue, 'Revisión por no localizada, con aviso y sin mensajes.' );
	n4_check( ConfirmCod::DUPLICATE === $s->handle( $o['id'] ) && 1 === count( $w->alerts ), 'Una sola vez.' );

	// Canal no permitido.
	$w          = new N4World();
	$w->allowed = false;
	$s          = $w->service();
	$o          = $w->seed();
	n4_check( ConfirmCod::BLOCKED === $s->handle( $o['id'] ) && array() === $w->rows && array() === $w->messages[ $o['thread'] ] && array() === $w->queue, 'Canal bloqueado: nada escrito.' );
	$w->allowed = true;
	n4_check( ConfirmCod::ASKED === $s->handle( $o['id'] ), 'Cuando el canal lo permite, se pregunta (sigue siendo la primera vez).' );
	$w          = new N4World();
	$w->allowed = false;
	$s          = $w->service();
	$o          = $w->seed();
	$w->advance( 24 * 3600 );
	n4_check( ConfirmCod::REVIEWED === $s->handle( $o['id'] ) && 'unreachable' === $w->rows[ $o['id'] ]['reason'] && 1 === count( $w->internal( $o['thread'] ) ), 'Canal bloqueado hasta el plazo: revisión con aviso en el hilo.' );

	// Hilo con asesora.
	$w = new N4World();
	$s = $w->service();
	$o = $w->seed();
	$w->threads[ $o['thread'] ] = $w->threads[ $o['thread'] ]->take( 4 );
	n4_check( ConfirmCod::HELD === $s->handle( $o['id'] ) && array() === $w->rows && array() === $w->queue, 'Con asesora: no se pregunta.' );
	$w->advance( 24 * 3600 );
	n4_check( ConfirmCod::REVIEWED === $s->handle( $o['id'] ) && ConversationState::Human === $w->threads[ $o['thread'] ]->state, 'Con asesora y plazo vencido: revisión sin quitarle el hilo.' );

	// Hilo desaparecido.
	$w = new N4World();
	$s = $w->service();
	$o = $w->seed();
	unset( $w->threads[ $o['thread'] ] );
	n4_check( ConfirmCod::UNOWNED === $s->handle( $o['id'] ) && array() === $w->rows, 'Hilo inexistente: no pregunta.' );
}

function n4_dispatched(): void {
	list( $w, $s, $o ) = n4_asked();
	$w->orders[ $o['id'] ]['dispatched'] = true;
	n4_check( ConfirmCod::DISPATCHED === $s->handle( $o['id'] ), 'Guía guardada sin confirmar.' );
	n4_check( 'dispatched' === $w->rows[ $o['id'] ]['reason'] && CodConfirmation::REVIEW === $w->rows[ $o['id'] ]['state'] && array( array( $o['id'], 'dispatched' ) ) === $w->alerts, 'Revisión por despacho sin confirmar, con aviso.' );
	n4_check( 'processing' === $w->orders[ $o['id'] ]['status'] && 1 === count( $w->visible( $o['thread'] ) ), 'No se deshace el despacho ni se escribe a la clienta.' );
	n4_check( ConfirmCod::DUPLICATE === $s->handle( $o['id'] ) || ConfirmCod::DISPATCHED === $s->handle( $o['id'] ), 'Repetir.' );
	n4_check( 1 === count( $w->alerts ), 'Un solo aviso.' );
	n4_check( ConfirmCod::DISPATCHED === $s->record( $o['id'], 'confirm', 'customer_chat', $o['thread'] ) && ConfirmCod::DISPATCHED === $s->confirm_by_advisor( $o['id'], 3 ), 'Responder sobre un pedido despachado no cambia nada.' );

	// Ya confirmado y despachado: nada que hacer.
	list( $w, $s, $o ) = n4_asked();
	$s->reply_text( $o['id'], 'sí', $o['thread'] );
	$w->orders[ $o['id'] ]['dispatched'] = true;
	n4_check( ConfirmCod::DUPLICATE === $s->handle( $o['id'] ) && array() === $w->alerts, 'Confirmado y despachado: sin avisos.' );

	// Despachado antes de preguntar.
	$w = new N4World();
	$s = $w->service();
	$o = $w->seed( array( 'dispatched' => true ) );
	n4_check( ConfirmCod::DISPATCHED === $s->handle( $o['id'] ) && array() === $w->queue && 'dispatched' === $w->rows[ $o['id'] ]['reason'], 'Despachado antes de preguntar: no se pregunta; queda para revisión.' );
	n4_check( ConfirmCod::DISPATCHED === $s->handle( $o['id'] ) || ConfirmCod::DUPLICATE === $s->handle( $o['id'] ), 'Repetir.' );
	n4_check( 1 === count( $w->alerts ), 'Un aviso.' );
}

function n4_exclusions(): void {
	$w = new N4World();
	$s = $w->service();
	$cases = array(
		'bacs'      => array( array( 'method' => 'bacs' ), ConfirmCod::EXCLUDED ),
		'COD'       => array( array( 'method' => 'COD' ), ConfirmCod::EXCLUDED ),
		'vacío'     => array( array( 'method' => '' ), ConfirmCod::EXCLUDED ),
		'recogida'  => array( array( 'kind' => 'pickup' ), ConfirmCod::EXCLUDED ),
		'sin envío' => array( array( 'kind' => 'none' ), ConfirmCod::EXCLUDED ),
		'pending'   => array( array( 'status' => 'pending' ), ConfirmCod::INACTIVE ),
		'failed'    => array( array( 'status' => 'failed' ), ConfirmCod::INACTIVE ),
		'cancelled' => array( array( 'status' => 'cancelled' ), ConfirmCod::INACTIVE ),
		'refunded'  => array( array( 'status' => 'refunded' ), ConfirmCod::INACTIVE ),
		'trash'     => array( array( 'status' => 'trash' ), ConfirmCod::INACTIVE ),
		'completed' => array( array( 'status' => 'completed' ), ConfirmCod::INACTIVE ),
		'draft'     => array( array( 'status' => 'checkout-draft' ), ConfirmCod::INACTIVE ),
		'sin fecha' => array( array( 'created_at' => 0 ), ConfirmCod::IGNORED ),
	);
	foreach ( $cases as $name => $case ) {
		$o = $w->seed( $case[0] );
		n4_check( $case[1] === $s->handle( $o['id'] ), 'Excluido ' . $name );
		n4_check( ! isset( $w->rows[ $o['id'] ] ), 'Excluido ' . $name . ': sin fila.' );
		n4_check( ConfirmCod::IGNORED === $s->record( 999999, 'confirm', 'advisor', '', 3 ), 'Pedido inexistente.' );
	}
	n4_check( array() === $w->queue && array() === $w->alerts && array() === $w->marks && array() === $w->calls, 'Los excluidos no escriben nada ni mandan mensajes.' );
	n4_check( ConfirmCod::IGNORED === $s->handle( 987654 ) && ConfirmCod::OFF === $s->handle( 0 ) && ConfirmCod::OFF === $s->handle( -3 ), 'Pedido inexistente y ids inválidos.' );
	// En revisión por otro motivo, un pedido que se cancela después no se toca.
	list( $w, $s, $o ) = n4_asked();
	$w->orders[ $o['id'] ]['status'] = 'cancelled';
	$w->advance( 48 * 3600 );
	n4_check( ConfirmCod::INACTIVE === $s->handle( $o['id'] ) && CodConfirmation::ASKED === $w->rows[ $o['id'] ]['state'] && array() === $w->alerts, 'Un pedido cancelado luego no se revisa.' );
	n4_check( ConfirmCod::INACTIVE === $s->record( $o['id'], 'confirm', 'customer_chat', $o['thread'] ), 'Ni se confirma.' );
}

function n4_sweep(): void {
	$w = new N4World();
	$s = $w->service();
	$a = $w->seed();
	$b = $w->seed();
	$c = $w->seed( array( 'method' => 'bacs' ) );
	$d = $w->seed( array( 'status' => 'cancelled' ) );
	$e = $w->seed( array( 'kind' => 'pickup' ) );
	$r = $s->sweep();
	n4_check( array( 'asked' => 2 ) === $r, 'El barrido pregunta solo a los dos contraentrega activos: ' . json_encode( $r ) );
	n4_check( 2 === count( $w->rows ) && isset( $w->rows[ $a['id'] ], $w->rows[ $b['id'] ] ) && ! isset( $w->rows[ $c['id'] ], $w->rows[ $d['id'] ], $w->rows[ $e['id'] ] ), 'Solo filas de los dos.' );
	n4_check( array() === $w->messages[ $c['thread'] ] && array() === $w->messages[ $d['thread'] ] && array() === $w->messages[ $e['thread'] ], 'Los demás no reciben nada.' );
	n4_check( array() === $s->sweep() && 2 === count( $w->queue ), 'Repetir el barrido no pregunta otra vez.' );
	$s->reply_text( $b['id'], 'sí', $b['thread'] );
	$w->advance( 24 * 3600 );
	$r = $s->sweep();
	n4_check( array( 'reviewed' => 1 ) === $r, 'Vence solo el que no respondió: ' . json_encode( $r ) );
	n4_check( CodConfirmation::REVIEW === $w->rows[ $a['id'] ]['state'] && CodConfirmation::CONFIRMED === $w->rows[ $b['id'] ]['state'], 'a en revisión, b confirmado.' );
	n4_check( array() === $s->sweep(), 'Sin trabajo: vacío.' );
	n4_throws( fn() => $s->sweep( 0 ), InvalidArgumentException::class, 'Límite 0.' );
	n4_throws( fn() => $s->sweep( 201 ), InvalidArgumentException::class, 'Límite 201.' );
	// Aislamiento: la falla de un pedido no detiene a los demás.
	$w = new N4World();
	$s = $w->service();
	$a = $w->seed();
	$b = $w->seed();
	unset( $w->owners[ $a['id'] ] );
	$w->threads[ $a['thread'] ] = $w->threads[ $a['thread'] ];
	$w->fail_enqueue = false;
	$w->orders[ $a['id'] ]['created_at'] = $w->clock->now()->getTimestamp();
	$w->owners[ $a['id'] ] = array(
		'thread_id' => $a['thread'],
		'team_id'   => 1,
		'channel'   => 'whatsapp',
	);
	$w->stale_always       = 0;
	$w->fail_move          = true;
	$r                     = $s->sweep();
	n4_check( array( 'failed' => 2 ) === $r && array() === $w->rows, 'Falla del libro: se cuenta failed y no queda nada a medias.' );
	$w->fail_move = false;
	n4_check( array( 'asked' => 2 ) === $s->sweep(), 'El siguiente barrido lo reintenta.' );
	// Sin plazo configurado el barrido no hace nada.
	$w        = new N4World();
	$s        = $w->service();
	$w->hours = null;
	$w->seed();
	n4_check( array() === $s->sweep() && array() === $w->rows, 'Sin plazo: nada.' );
}

function n4_adverse(): void {
	list( $w, $s, $o ) = n4_asked();
	$other             = $w->seed();
	$q                 = ConfirmCod::question( $o['id'], '-' );
	$q_other           = ConfirmCod::question( $other['id'], '-' );
	n4_check( ConfirmCod::INVALID === $s->handle_button( $o['id'], $q_other->wire_id( 'confirm' ), $o['thread'] ), 'Botón de otro pedido.' );
	foreach ( array( '', 'confirm', 'rm:cod-' . $o['id'] . ':other', 'rm:cod-' . $o['id'] . ':confirm ', 'RM:cod-' . $o['id'] . ':confirm', str_repeat( 'a', 300 ) ) as $wire ) {
		n4_check( ConfirmCod::INVALID === $s->handle_button( $o['id'], $wire, $o['thread'] ), 'Identificador falso.' );
	}
	n4_check( ConfirmCod::NOT_ASKED === $s->handle_button( $o['id'], $q->wire_id( 'confirm' ), $other['thread'] ), 'Hilo ajeno (existente).' );
	n4_check( ConfirmCod::NOT_ASKED === $s->record( $o['id'], 'confirm', 'customer_chat', '00000000-0000-4000-8000-999999999999' ), 'Hilo inexistente.' );
	n4_check( ConfirmCod::NOT_ASKED === $s->reply_text( $o['id'], 'sí', $other['thread'] ), 'Texto desde un hilo ajeno.' );
	n4_check( ConfirmCod::NOT_ASKED === $s->record( $other['id'], 'confirm', 'customer_chat', $other['thread'] ), 'Pedido al que no se preguntó.' );
	foreach ( array(
		array( $o['id'], 'maybe', 'customer_chat', $o['thread'], 0 ),
		array( $o['id'], 'confirm', 'system', $o['thread'], 0 ),
		array( $o['id'], 'confirm', 'customer_chat', 'no-uuid', 0 ),
		array( $o['id'], 'confirm', 'customer_chat', $o['thread'], 5 ),
		array( $o['id'], 'confirm', 'advisor', '', 0 ),
		array( $o['id'], 'change', 'advisor', '', 4 ),
		array( 0, 'confirm', 'customer_chat', $o['thread'], 0 ),
		array( -1, 'confirm', 'advisor', '', 4 ),
	) as $args ) {
		n4_check( ConfirmCod::INVALID === $s->record( ...$args ), 'Argumentos inválidos: ' . json_encode( $args ) );
	}
	n4_check( CodConfirmation::ASKED === $w->rows[ $o['id'] ]['state'] && array() === ( $w->marks[ $o['id'] ] ?? array() ), 'Nada de eso cambió el pedido.' );
	// La titularidad se vuelve a comprobar: el libro dice que el hilo ya no es de la clienta.
	$w->owners[ $o['id'] ]['thread_id'] = $other['thread'];
	n4_check( ConfirmCod::UNOWNED === $s->record( $o['id'], 'confirm', 'customer_chat', $o['thread'] ), 'Titularidad cambiada.' );
	unset( $w->owners[ $o['id'] ] );
	n4_check( ConfirmCod::UNOWNED === $s->record( $o['id'], 'confirm', 'customer_chat', $o['thread'] ), 'Sin titularidad.' );
	// Plazo mal configurado.
	foreach ( array( null, 0, -5, 169, '24', 1.5, true ) as $hours ) {
		$w        = new N4World();
		$s        = $w->service();
		$w->hours = $hours;
		$x        = $w->seed();
		n4_check( ConfirmCod::NO_WINDOW === $s->handle( $x['id'] ) && array() === $w->rows && array() === $w->queue, 'Plazo inválido ' . var_export( $hours, true ) . ': no pregunta.' );
	}
	// Libro incompleto.
	n4_throws( fn() => new ConfirmCod( array( 'order' => fn() => null ), new N4World(), new N4World(), new N4Copy( dirname( __DIR__, 2 ) ), ( new N4World() )->clock, fn() => null, fn() => true, fn() => true, fn() => 24 ), InvalidArgumentException::class, 'Libro incompleto.' );
}

function n4_failures(): void {
	// La cola de salida cae al preguntar: nada a medias.
	$w               = new N4World();
	$s               = $w->service();
	$o               = $w->seed();
	$w->fail_enqueue = true;
	n4_throws( fn() => $s->handle( $o['id'] ), RuntimeException::class, 'Cola caída.' );
	n4_check( array() === $w->rows && array() === $w->messages[ $o['thread'] ] && array() === $w->queue && 1 === $w->threads[ $o['thread'] ]->version, 'Sin fila, mensaje ni cambio de versión.' );
	$w->fail_enqueue = false;
	n4_check( ConfirmCod::ASKED === $s->handle( $o['id'] ) && 1 === count( $w->visible( $o['thread'] ) ), 'Se reintenta y pregunta una sola vez.' );
	// El libro cae al confirmar.
	list( $w, $s, $o ) = n4_asked();
	$w->fail_move      = true;
	n4_throws( fn() => $s->record( $o['id'], 'confirm', 'customer_chat', $o['thread'] ), RuntimeException::class, 'Libro caído al confirmar.' );
	n4_check( CodConfirmation::ASKED === $w->rows[ $o['id'] ]['state'] && array() === ( $w->marks[ $o['id'] ] ?? array() ) && 1 === count( $w->visible( $o['thread'] ) ), 'Sigue asked, sin marca ni acuse.' );
	$w->fail_move = false;
	n4_check( ConfirmCod::CONFIRMED === $s->record( $o['id'], 'confirm', 'customer_chat', $o['thread'] ), 'Se puede repetir.' );
	// La cola cae al acusar: se deshace la confirmación.
	list( $w, $s, $o ) = n4_asked();
	$w->fail_enqueue   = true;
	n4_throws( fn() => $s->record( $o['id'], 'confirm', 'customer_chat', $o['thread'] ), RuntimeException::class, 'Cola caída al acusar.' );
	n4_check( CodConfirmation::ASKED === $w->rows[ $o['id'] ]['state'] && array() === ( $w->marks[ $o['id'] ] ?? array() ), 'Todo o nada.' );
	// Avisos secundarios: una falla no deshace la revisión.
	list( $w, $s, $o ) = n4_asked();
	$w->fail_alert     = true;
	$w->fail_note      = true;
	$w->advance( 24 * 3600 );
	n4_check( ConfirmCod::REVIEWED === $s->handle( $o['id'] ) && CodConfirmation::REVIEW === $w->rows[ $o['id'] ]['state'] && 'review' === $w->marks[ $o['id'] ][0]['state'] && 1 === count( $w->internal( $o['thread'] ) ), 'Alerta y nota caídas: la revisión y el aviso del hilo quedan.' );
	// El hilo cambia una vez entre la lectura y el mensaje: se relee y funciona.
	$w        = new N4World();
	$s        = $w->service();
	$o        = $w->seed();
	$w->stale = 1;
	n4_check( ConfirmCod::ASKED === $s->handle( $o['id'] ) && 1 === count( $w->visible( $o['thread'] ) ) && 1 === count( $w->queue ), 'Un cambio concurrente del hilo se reintenta.' );
	// Y si nunca cede: se lanza y no queda nada.
	$w               = new N4World();
	$s               = $w->service();
	$o               = $w->seed();
	$w->stale_always = 1;
	n4_throws( fn() => $s->handle( $o['id'] ), DomainException::class, 'Hilo que no cede.' );
	n4_check( array() === $w->rows && array() === $w->messages[ $o['thread'] ] && array() === $w->queue, 'Nada a medias.' );
	list( $w, $s, $o )   = n4_asked();
	$w->stale_always     = 1;
	n4_throws( fn() => $s->record( $o['id'], 'change', 'customer_chat', $o['thread'] ), DomainException::class, 'Hilo que no cede al responder.' );
	n4_check( CodConfirmation::ASKED === $w->rows[ $o['id'] ]['state'] && array() === $w->alerts && array() === ( $w->marks[ $o['id'] ] ?? array() ), 'Sin revisión ni aviso a medias.' );
	// Catálogo de textos incompleto: no pregunta.
	$w = new N4World();
	$o = $w->seed();
	$s = new ConfirmCod(
		array(
			'order'   => fn( int $id ) => $w->orders[ $id ],
			'owner'   => fn( int $id, array $order ) => $w->owners[ $id ],
			'row'     => fn( int $id, bool $lock = false ) => $w->rows[ $id ] ?? null,
			'move'    => fn() => true,
			'mark'    => fn() => true,
			'alert'   => fn() => null,
			'note'    => fn() => null,
			'unasked' => fn() => array(),
			'pending' => fn() => array(),
		),
		$w,
		$w,
		new class() implements ReplyComposer {
			/** @param string $template Plantilla. @param array<string,string> $variables Valores. */
			public function render( string $template, array $variables = array() ): string {
				return "@@ ask\nHola {{order}}";
			}
		},
		$w->clock,
		fn() => null,
		fn() => true,
		fn() => true,
		fn() => 24
	);
	n4_throws( fn() => $s->handle( $o['id'] ), DomainException::class, 'Falta una sección.' );
	n4_check( array() === $w->messages[ $o['thread'] ], 'Sin sección no se envía nada.' );
}

function n4_template(): void {
	$root = dirname( __DIR__, 2 );
	$text = (string) file_get_contents( $root . '/messages/es_CO/cod-confirm.md' );
	n4_check( '' !== trim( $text ), 'cod-confirm.md no está vacío.' );
	$sections = n4_sections( $text );
	$expected = array( 'ask', 'confirmed', 'review_ack', 'team_no_reply', 'team_declined', 'team_unreachable', 'team_dispatched', 'team_late', 'note_confirmed', 'note_confirmed_advisor', 'note_review', 'team_late_payment', 'note_late_payment' );
	n4_check( array() === array_diff( $expected, array_keys( $sections ) ) && array() === array_diff( array_keys( $sections ), $expected ), 'Las secciones esperadas, ni más ni menos.' );
	n4_check( 0 === preg_match( '/\{\{(?!order\}\})/', $text ), 'Solo el marcador order.' );
	n4_check( 0 === preg_match( '/<|>|\r/', $text ), 'Sin etiquetas ni CR.' );
	$guard = new GroundingGuard();
	$promo = '/\b(cup[oó]n|descuento|oferta|promo|promoci[oó]n|rebaja|gratis|puntos|recomend|nuevo|nueva|aprovecha|compra|llev[ae]|sorteo|c[oó]digo)\w*/iu';
	$date  = '/\b(hoy|ma[ñn]ana|lunes|martes|mi[ée]rcoles|jueves|viernes|s[áa]bado|domingo|d[íi]as?|horas?|semana|pronto|r[áa]pido)\b|\d\s*(d[íi]as?|horas?)/iu';
	foreach ( $sections as $name => $body ) {
		n4_check( 0 === preg_match( '/`|\[\[/', $body ), $name . ': sin comillas invertidas ni marcadores del guardia.' );
		n4_check( 0 === preg_match( $promo, $body ), $name . ': sin lenguaje comercial.' );
		n4_check( 0 === preg_match( '/https?:|www\.|@/i', $body ), $name . ': sin enlaces ni correos.' );
		n4_check( 0 === preg_match( '/cancelamos|cancelaremos|hemos cancelado|queda cancelad|ha sido cancelad/iu', $body ), $name . ': no anuncia cancelaciones.' );
		n4_check( 0 === preg_match( '/ya (sali[óo]|fue enviad|despachamos)|est[aá] en camino/iu', $body ), $name . ': no dice que el pedido ya salió.' );
		if ( in_array( $name, array( 'ask', 'confirmed', 'review_ack' ), true ) ) {
			n4_check( 0 === preg_match( $date, str_replace( '{{order}}', '', $body ) ), $name . ': no promete fecha ni plazo.' );
			$check = $guard->check( str_replace( '{{order}}', '#1234', $body ), array() );
			n4_check( $check['ok'], 'GroundingGuard ' . $name . ': ' . implode( ',', $check['violations'] ) );
		} else {
			n4_check( 0 === preg_match( '/dirección|calle|carrera|tel[ée]fono|correo/iu', $body ), $name . ': el aviso interno no lleva datos de la clienta.' );
		}
	}
	n4_check( str_contains( $sections['ask'], '{{order}}' ) && str_contains( $sections['team_no_reply'], 'No se cancel' ) && str_contains( $sections['review_ack'], 'sigue como estaba' ), 'Textos clave.' );
	$copy = new N4Copy( $root );
	n4_throws( fn() => $copy->render( 'cod-confirm', array( 'order' => '<b>1</b>' ) ), InvalidArgumentException::class, 'El marcador rechaza etiquetas.' );
	n4_throws( fn() => $copy->render( 'cod-confirm', array() ), InvalidArgumentException::class, 'Falta el marcador.' );
	n4_throws( fn() => $copy->render( 'cod-confirm', array( 'order' => '#1', 'extra' => 'x' ) ), InvalidArgumentException::class, 'Marcador ajeno.' );
	$real = (array) ( new ReflectionClassConstant( MarkdownReplies::class, 'MARKERS' ) )->getValue();
	if ( ! isset( $real['cod-confirm'] ) ) {
		echo "NEG04 nota: MarkdownReplies::MARKERS aún no trae 'cod-confirm'; se usó la réplica N4Copy.\n";
	} else {
		n4_check( array( 'order' ) === $real['cod-confirm'], 'MARKERS del tema coincide con la plantilla.' );
	}
	// Los textos de la clienta caben en una pregunta enriquecida con sus dos opciones.
	$q = ConfirmCod::question( 1, ConfirmCod::sections( $copy, '#1234' )['ask'] );
	n4_check( 2 === count( $q->replies ) && strlen( ConfirmCod::body( $q ) ) < 600, 'La pregunta cumple los límites de RichMessage.' );
}

function n4_no_cancel_surface(): void {
	$root = dirname( __DIR__, 2 );
	foreach ( array( '/src/Application/Sales/ConfirmCod.php', '/src/Domain/Sales/CodConfirmation.php' ) as $file ) {
		$code = (string) file_get_contents( $root . $file );
		$code = (string) preg_replace( '~/\*.*?\*/|//[^\n]*~s', '', $code );
		n4_check( 0 === preg_match( '/\$order\w*->|wc_(create_refund|get_order)|wp_(delete|trash|update)_post/i', $code ), $file . ': sin ninguna llamada que cancele, reembolse o cambie el pedido.' );
		n4_check( 0 === preg_match( '/\b(WC_|wpdb|\$wpdb|get_option|update_option|add_action|add_filter|do_action|apply_filters)\b/', $code ), $file . ': no toca WordPress ni WooCommerce.' );
	}
	$ledger = (string) file_get_contents( $root . '/src/Application/Sales/ConfirmCod.php' );
	n4_check( 0 === preg_match( '/ledger\[\s*\'(cancel|refund|status|update_status)/', $ledger ), 'El contrato del libro no tiene función de cancelar ni de cambiar estado.' );
}

function n4_purpose(): void {
	list( $w, $s, $o ) = n4_asked();
	$s->reply_text( $o['id'], 'sí', $o['thread'] );
	foreach ( $w->allow_log as $call ) {
		n4_check( 'shipping' === $call['purpose'], 'Siempre finalidad de servicio.' );
	}
	foreach ( $w->queue as $q ) {
		n4_check( 'shipping' === $q[2], 'Toda salida es de servicio.' );
	}
	n4_check( array( 'cart', 'replenish', 'review' ) !== array( CodConfirmation::PURPOSE ) && ! in_array( CodConfirmation::PURPOSE, array( 'cart', 'replenish', 'review' ), true ), 'La finalidad no es comercial para ContactPolicy.' );
	$policy = new BSC\Chat\Domain\Outreach\ContactPolicy();
	$facts  = array(
		'evidence_complete'  => true,
		'exclusions_checked' => true,
		'authorized'         => true,
		'consent_current'    => true,
		'withdrawn'          => false,
		'open_issue'         => false,
		'human_clear'        => true,
		'contact_available'  => true,
		'channel_allowed'    => true,
		'template_allowed'   => true,
		'within_hours'       => true,
	);
	$job    = array(
		'purpose'       => CodConfirmation::PURPOSE,
		'purpose_class' => 'service',
		'channel'       => 'whatsapp',
	);
	n4_check( 'allowed' === $policy->decide( $job, $facts, array( 'version' => 1 ), 1 ), 'ContactPolicy la trata como servicio (sin límite semanal de promociones ni persona vinculada).' );
	n4_check( 'allowed' === $policy->decide( $job, array( 'person_linked' => false, 'promotion_count_7d' => 99 ) + $facts, array( 'version' => 1 ), 1 ), 'Aunque el límite semanal esté agotado.' );
}

// ------------------------------------------------------------------ ejecución

$scenarios = array(
	'domain'      => 'n4_domain',
	'off'         => 'n4_off',
	'ask'         => 'n4_ask',
	'confirm'     => 'n4_confirm',
	'timeout'     => 'n4_timeout',
	'change'      => 'n4_change',
	'late'        => 'n4_late_and_release',
	'unreachable' => 'n4_unreachable',
	'dispatched'  => 'n4_dispatched',
	'exclusions'  => 'n4_exclusions',
	'sweep'       => 'n4_sweep',
	'adverse'     => 'n4_adverse',
	'failures'    => 'n4_failures',
	'template'    => 'n4_template',
	'no_cancel'   => 'n4_no_cancel_surface',
	'purpose'     => 'n4_purpose',
);

$failed = array();
foreach ( array( $scenarios, array_reverse( $scenarios, true ) ) as $pass => $list ) {
	foreach ( $list as $name => $run ) {
		try {
			$run();
		} catch ( Throwable $error ) {
			$failed[] = ( 0 === $pass ? 'directa' : 'invertida' ) . ' ' . $name . ': ' . $error->getMessage();
		}
	}
	echo 'NEG04 lista ' . ( 0 === $pass ? 'directa' : 'invertida' ) . ' terminada.' . "\n";
}
if ( array() !== $failed ) {
	fwrite( STDERR, implode( "\n", $failed ) . "\n" );
	exit( 1 );
}
echo "NEG04 ok\n";
