<?php
/**
 * Memoria del hilo y estado de la venta con datos sintéticos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\ThreadMemory;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Assistant\SaleState;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\AI\ContextBuilder;
use BSC\Chat\Infrastructure\AI\HistoryContext;
use BSC\Chat\Ports\ConversationStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/** Almacén en memoria: solo cubre reglas, no comportamiento transaccional. */
final class IA12Store implements ConversationStore {
	/** @var list<Message> */
	public array $rows = array();
	public int $reads = 0;
	public int $gets = 0;
	/** Misma regla que ChatStore::messages(): los más antiguos tras el cursor, 100 como máximo. */
	public const LIMIT = 100;
	public function identity( Identity $identity ): Identity { throw new LogicException(); }
	public function thread( string $identity_id, int $team_id ): Conversation { throw new LogicException(); }
	public function get( string $id, int $team_id ): ?Conversation {
		++$this->gets;
		return 'thread' === $id && 1 === $team_id ? new Conversation( 'thread', 'identity', 1, sequence_no: count( $this->rows ) ) : null;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void { throw new LogicException(); }
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation { throw new LogicException(); }
	/** @return list<Message> */
	public function messages( string $id, int $team_id, int $after ): array {
		++$this->reads;
		if ( 'thread' !== $id || 1 !== $team_id ) {
			return array();
		}
		$rows = array_values( array_filter( $this->rows, static fn( Message $m ): bool => $m->sequence_no > $after ) );
		usort( $rows, static fn( Message $a, Message $b ): int => $a->sequence_no <=> $b->sequence_no );
		return array_slice( $rows, 0, self::LIMIT );
	}
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void { throw new LogicException(); }
	public function read_position( string $id, int $team_id, int $agent_id ): int { return 0; }

	public function say( string $author, string $kind, string $body, ?Delivery $force = null ): void {
		$delivery = match ( true ) {
			null !== $force => $force,
			'customer' === $author => Delivery::Received,
			in_array( $kind, array( 'note', 'event' ), true ) => Delivery::Internal,
			default => Delivery::Sent,
		};
		$this->rows[] = new Message( count( $this->rows ) + 1, $author, $kind, $body, $delivery );
	}
}

function ia12_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'IA12: ' . $message );
	}
}

/** Ejecuta una operación que debe lanzar InvalidArgumentException. */
function ia12_rejects( callable $operation, string $message ): void {
	try {
		$operation();
	} catch ( InvalidArgumentException $error ) {
		return;
	}
	throw new RuntimeException( 'IA12: ' . $message );
}

$history = new HistoryContext();
$memory  = new ThreadMemory( new IA12Store(), $history );

// Minimización por patrones: cada dato personal sintético desaparece y el texto comercial queda.
$cases = array(
	'Mi correo es ana.perez@example.com para la crema'   => array( 'ana.perez', 'example.com' ),
	'Llámame al +57 300 123 4567 por el sérum'           => array( '300', '4567' ),
	'Mi cédula es 1.234.567.890 y quiero el foam'        => array( '1.234', '567' ),
 'LUCIA GOMEZ RESTREPO quiero crema'                 => array( 'LUCIA', 'GOMEZ', 'RESTREPO' ),
	'María, quiero crema'                                => array( 'María' ),
	'ana perez at gmail dot com quiero crema'            => array( 'ana', 'perez', 'gmail' ),
	'anaperez gmail punto com quiero crema'              => array( 'anaperez', 'gmail' ),
	'Mi cc 12345678 para la factura de la crema'         => array( '12345678' ),
	'Quiero el protector, envíalo a la calle 45 # 12-30 apto 501' => array( '45', '12-30', '501' ),
	'Vivo en Carrera 7 con 45 sur, quiero protector'     => array( 'Carrera 7', '45 sur' ),
	'Me llamo María Fernanda Gómez y busco aceite'       => array( 'María', 'Gómez' ),
	'Escríbeme a @maria_g sobre la ampoule'              => array( '@', 'maria_g' ),
	'Mira https://example.invalid/pago?id=9 y la crema'  => array( 'https', 'example.invalid' ),
	'Mi pedido ABC123456789 llegó con la crema'          => array( 'ABC123456789' ),
	'Pagué con la tarjeta 4111 1111 1111 1111 la crema' => array( '4111', '1111' ),
);
foreach ( $cases as $raw => $forbidden ) {
	$out = $history->minimize( $raw );
	foreach ( $forbidden as $needle ) {
		ia12_check( ! str_contains( $out, $needle ), 'dato personal conservado: ' . $needle );
	}
	ia12_check( 1 === preg_match( '/crema|sérum|foam|protector|aceite|ampoule|factura|pedido|busco|quiero/ui', $out ), 'texto comercial descartado: ' . $out );
	new SafeContext( $out ); // Debe ser aceptable para el contexto seguro.
}
ia12_check( '' === $history->minimize( "\x00\x01" ), 'control vacío' );
ia12_check( str_contains( $history->minimize( 'Escríbeme a ana at gmail dot com por la crema' ), 'crema' ), 'correo ofuscado deja el texto' );
ia12_check( 'Quiero la crema de 50 ml' === $history->minimize( 'Quiero la crema de 50 ml' ), 'texto sin datos intacto' );

// Convivencia con el ContextBuilder cerrado: el nuevo implementa el mismo puerto y admite lo que aquel rechaza.
$closed = new ContextBuilder();
ia12_rejects( static fn() => $closed->build( 'Quiero la crema de 50 ml, ¿cuánto vale el envío?' ), 'el vocabulario cerrado debía rechazar' );
ia12_check( str_contains( $history->build( 'Quiero la crema de 50 ml, ¿cuánto vale el envío?' )->text, 'crema' ), 'puerto por patrones' );
ia12_rejects( static fn() => $history->build( '+57 300 123 4567' ), 'solo datos personales debía rechazarse' );

// Cobertura sobre el corpus de evaluación de IA09: casi todo texto debe pasar.
$corpus   = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/assistant/es-CO.json' ), true, 512, JSON_THROW_ON_ERROR );
$accepted = 0;
$total    = 0;
foreach ( $corpus['cases'] as $case ) {
	if ( 'eval' !== $case['split'] ) {
		continue;
	}
	++$total;
	try {
		$history->build( $case['text'] );
		++$accepted;
	} catch ( InvalidArgumentException $error ) {
		unset( $error );
	}
}
ia12_check( 45 === $total && $accepted >= 43, 'cobertura del corpus: ' . $accepted . '/' . $total );

// Estado de la venta: producto, presentación, presupuesto y necesidad.
$state = ( SaleState::empty() )->observe( 'Busco un sérum para piel grasa, máximo 80 mil' );
ia12_check( 'sérum' === $state->product && null === $state->presentation && 80000 === $state->budget && 'piel grasa' === $state->need, 'estado inicial' );
ia12_check( array( 'presentación' ) === $state->missing(), 'falta presentación' );
$state = $state->observe( '¿y en el tamaño grande?' );
ia12_check( 'sérum' === $state->product && 'grande' === $state->presentation && array() === $state->missing(), 'resuelve presentación' );
ia12_check( '50 ml' === ( SaleState::empty() )->observe( 'la crema de 50 ml' )->presentation, 'mililitros' );
ia12_check( null === ( SaleState::empty() )->observe( 'hasta 100 ml de crema' )->budget, 'ml no es presupuesto' );
ia12_check( 50000 === ( SaleState::empty() )->observe( 'tengo $50.000' )->budget, 'presupuesto con signo' );
ia12_check( null === ( SaleState::empty() )->observe( 'cc 1234567890 hasta 99999999999999' )->budget, 'presupuesto absurdo' );
$changed = $state->observe( 'mejor un limpiador' );
ia12_check( 'limpiador' === $changed->product && null === $changed->presentation && 80000 === $changed->budget, 'cambio de producto reinicia presentación' );
ia12_rejects( static fn() => new SaleState( str_repeat( 'x', 50 ) ), 'producto largo' );
ia12_rejects( static fn() => new SaleState( 'a@b.co' ), 'producto con datos' );
ia12_rejects( static fn() => new SaleState( null, null, -5 ), 'presupuesto negativo' );

// H2: cifras largas sin unidad ni separador de miles no son presupuesto.
foreach ( array( 'mi cel es 3105551, hasta 3105551 quiero crema', 'maximo 41234567 en crema', 'tengo $3001234 para crema', 'hasta 3105551' ) as $phone ) {
	$budget = ( SaleState::empty() )->observe( $phone )->budget;
	ia12_check( null === $budget, 'cifra larga tomada como presupuesto: ' . $phone . ' => ' . (string) $budget );
}
ia12_check( 3000000 === ( SaleState::empty() )->observe( 'hasta 3 millones' )->budget, 'millones con unidad' );
ia12_check( 3105000 === ( SaleState::empty() )->observe( 'maximo 3.105.000' )->budget, 'separador de miles' );
ia12_check( 80000 === ( SaleState::empty() )->observe( 'hasta 80000' )->budget, 'cinco cifras' );

// Camino normal: el seguimiento «¿y en el tamaño grande?» conserva el producto.
$store = new IA12Store();
$mem   = new ThreadMemory( $store, $history );
$store->say( 'customer', 'text', 'Hola, ¿tienen crema de centella?' );
$store->say( 'bot', 'text', 'Sí, tenemos crema de centella. ¿Qué tamaño prefieres?' );
$store->say( 'customer', 'text', '¿y en el tamaño grande?' );
$sale = $mem->state( 'thread', 1, '¿y en el tamaño grande?' );
ia12_check( 'crema' === $sale->product && 'grande' === $sale->presentation && array() === $sale->missing(), 'seguimiento resuelto' );
$ctx = $mem->context( 'thread', 1, '¿y en el tamaño grande?' )->text;
ia12_check( str_contains( $ctx, 'producto=crema' ) && str_contains( $ctx, 'presentación=grande' ), 'estado en contexto' );
ia12_check( str_contains( $ctx, 'tienen crema de centella' ) && str_contains( $ctx, '¿y en el tamaño grande?' ), 'historial en contexto' );
ia12_check( 1 === substr_count( $ctx, '¿y en el tamaño grande?' ), 'el turno actual no se duplica' );

// Adverso: dato personal, notas y sistema nunca llegan; el hilo largo respeta el límite y conserva el estado.
$store = new IA12Store();
$mem   = new ThreadMemory( $store, $history );
$store->say( 'customer', 'text', 'Quiero un protector solar, mi correo es lucia.gomez@example.com y mi cel 3001234567' );
$store->say( 'agent', 'note', 'Nota privada: clienta difícil, descuento secreto 40' );
$store->say( 'system', 'event', 'Sugerencia: ofrecer combo interno' );
$store->say( 'customer', 'text', 'Vivo en la calle 10 # 5-20 apto 301, presupuesto 120 mil' );
$store->say( 'customer', 'text', 'en el tamaño mediano' );
for ( $i = 0; $i < 40; $i++ ) {
	$store->say( 0 === $i % 2 ? 'customer' : 'bot', 'text', 'Relleno número cero ' . str_repeat( 'texto comercial largo ', 12 ) );
}
$store->say( 'customer', 'text', '¿Cuánto cuesta?' );
$ctx = $mem->context( 'thread', 1, '¿Cuánto cuesta?' );
foreach ( array( 'lucia', 'example.com', '3001234567', 'calle 10', 'apto', 'secreto', 'combo interno', 'Nota privada', 'Sugerencia' ) as $needle ) {
	ia12_check( ! str_contains( $ctx->text, $needle ), 'fuga hacia el proveedor: ' . $needle );
}
ia12_check( strlen( $ctx->text ) <= SafeContext::MAX_BYTES, 'límite de bytes' );
ia12_check( substr_count( $ctx->text, "\n" ) <= ThreadMemory::MAX_TURNS + 3, 'límite de turnos' );
$sale = $mem->state( 'thread', 1, '¿Cuánto cuesta?' );
ia12_check( 'protector solar' === $sale->product && 'mediano' === $sale->presentation && 120000 === $sale->budget, 'el estado sobrevive al recorte' );
ia12_check( str_contains( $ctx->text, 'producto=protector solar' ) && str_contains( $ctx->text, 'presupuesto=120 mil' ), 'estado en el contexto recortado' );
// Un dato personal de tres turnos atrás tampoco entra si el turno aún cabe.
$store = new IA12Store();
$mem   = new ThreadMemory( $store, $history );
$store->say( 'customer', 'text', 'Mi cédula es 52123456 y busco crema' );
$store->say( 'bot', 'text', 'Claro, ¿qué piel tienes?' );
$store->say( 'customer', 'text', 'piel seca' );
$store->say( 'bot', 'text', 'Te sugiero la crema hidratante' );
$text = $mem->context( 'thread', 1, 'la de 50 ml' )->text;
ia12_check( str_contains( $text, 'busco crema' ) && ! str_contains( $text, '52123456' ), 'turno antiguo minimizado' );

// H3: tema sensible en el actual se rechaza; en turnos previos se excluye.
$store = new IA12Store();
$mem2  = new ThreadMemory( $store, $history );
$store->say( 'customer', 'text', 'Estoy embarazada y busco crema' );
$store->say( 'bot', 'text', 'Claro, ¿qué tamaño?' );
$store->say( 'customer', 'text', 'el grande' );
ia12_rejects( static fn() => $mem2->context( 'thread', 1, 'estoy embarazada y tengo rosácea, quiero la crema' ), 'actual sensible' );
$ctx = $mem2->context( 'thread', 1, 'el grande' )->text;
ia12_check( ! str_contains( $ctx, 'embaraz' ) && ! str_contains( $ctx, '[salud]' ) && str_contains( $ctx, 'Claro' ), 'turno sensible excluido' );

// H4: solo entran entregas que la clienta vio.
$store = new IA12Store();
$mem2  = new ThreadMemory( $store, $history );
$store->say( 'customer', 'text', 'Quiero una crema' );
foreach ( array( Delivery::Pending, Delivery::InFlight, Delivery::Failed, Delivery::Cancelled, Delivery::Uncertain ) as $i => $unseen ) {
	$store->say( 'bot', 'text', 'Borrador oculto ' . $unseen->value, $unseen );
}
$store->say( 'bot', 'text', 'Respuesta visible enviada', Delivery::Sent );
$store->say( 'agent', 'text', 'Respuesta leída por la clienta', Delivery::Read );
$ctx = $mem2->context( 'thread', 1, 'cuánto vale' )->text;
ia12_check( ! str_contains( $ctx, 'Borrador oculto' ), 'borrador no visto en el contexto' );
ia12_check( str_contains( $ctx, 'Respuesta visible' ) && str_contains( $ctx, 'leída por la clienta' ), 'entregas vistas sí entran' );

// H1: hilo de más de 100 mensajes; el estado sigue al final y se lee una vez.
$store = new IA12Store();
$mem2  = new ThreadMemory( $store, $history );
$store->say( 'customer', 'text', 'Quiero una crema hasta 50 mil' );
for ( $i = 0; $i < 150; $i++ ) {
	$store->say( 0 === $i % 2 ? 'bot' : 'customer', 'text', 'Mensaje de relleno ' . strtr( (string) $i, '0123456789', 'abcdefghij' ) . ' de la conversación' );
}
$store->say( 'customer', 'text', 'mejor un limpiador de 150 ml' );
$store->reads = 0;
$store->gets  = 0;
$ctx = $mem2->context( 'thread', 1, 'mejor un limpiador de 150 ml' )->text;
ia12_check( str_contains( $ctx, 'producto=limpiador' ), 'estado al final de un hilo largo: ' . $ctx );
ia12_check( str_contains( $ctx, 'relleno bej ' ) && ! str_contains( $ctx, 'relleno a ' ), 'turnos recientes, no los más antiguos' );
ia12_check( 1 === $store->reads && 1 === $store->gets, 'una lectura por turno: ' . $store->reads . '/' . $store->gets );

// Adverso: mensaje actual solo con datos personales no produce contexto; hilo ajeno no filtra nada.
ia12_rejects( static fn() => $mem->context( 'thread', 1, '3001234567' ), 'actual solo personal' );
ia12_check( SaleState::empty()->is_empty() && $mem->state( 'otro', 1, 'hola' )->is_empty(), 'hilo ajeno vacío' );
ia12_check( str_contains( $mem->context( 'otro', 1, 'hola' )->text, 'hola' ) && ! str_contains( $mem->context( 'otro', 1, 'hola' )->text, 'busco crema' ), 'aislamiento por hilo' );

// Repetible: dos ejecuciones iguales dan el mismo resultado y no dejan residuos.
$a = $mem->context( 'thread', 1, 'la de 50 ml' )->text;
$b = $mem->context( 'thread', 1, 'la de 50 ml' )->text;
ia12_check( $a === $b, 'determinista' );

echo "IA12 OK\n";
