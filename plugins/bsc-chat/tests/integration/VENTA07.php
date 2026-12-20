<?php
/**
 * Verificar identidad y pedido exacto (VENTA07): datos sintéticos, sin red ni base de datos.
 *
 * Recorre el turno completo (reglas locales, asistente simulado, `ToolRegistry`, `OrderTool` en modo exacto, guardia real y
 * plantillas reales del catálogo compilado). Solo la lectura de pedidos y la identidad son dobles. El libro de pedidos cuenta
 * cada lectura y no sabe escribir: cualquier escritura lanzaría.
 *
 * Cubre: la sesión 7 pide 5678 y nunca recibe 1234 aunque sea su última compra; un pedido ajeno, de invitada, inexistente,
 * oculto o sin número dan una salida idéntica (===); sin identidad verificada no se lee ningún pedido ni se muestra dirección,
 * guía o estado, pese a nombrar un número; dos clientas con el mismo nombre no se cruzan porque solo cuenta la cuenta
 * verificada; el modo exacto apagado conserva el comportamiento anterior; «necesito el código de rastreo» llega a la
 * herramienta; el resultado se repite igual desde un estado limpio y tras una interrupción.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\ComposeReply;
use BSC\Chat\Application\Assistant\GuardBudget;
use BSC\Chat\Application\Assistant\Tools\CatalogTool;
use BSC\Chat\Application\Assistant\Tools\KnowledgeTool;
use BSC\Chat\Application\Assistant\Tools\OrderTool;
use BSC\Chat\Application\Assistant\Tools\ShippingTool;
use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Application\Actions\CheckStock;
use BSC\Chat\Application\Actions\ExplainShipping;
use BSC\Chat\Application\Knowledge\FindAnswer;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Knowledge\Entry;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\HistoryContext;
use BSC\Chat\Infrastructure\AI\LocalRules;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Infrastructure\AI\SimulatedAssistant;
use BSC\Chat\Ports\KnowledgeStore;
use BSC\Chat\Ports\TrackingLedger;
use BSC\Chat\Ports\UsageStore;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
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
require_once __DIR__ . '/../Fakes/FixedClock.php';

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $data, $flags, $depth );
	}
}

/** Reservas en memoria. */
final class VENTA07Usage implements UsageStore {
	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool {
		return true;
	}
	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {}
}

/** Conocimiento vacío. */
final class VENTA07Knowledge implements KnowledgeStore {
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

/** Libro de pedidos en memoria que cuenta lecturas. Toda escritura lanza. */
final class VENTA07Ledger implements TrackingLedger {
	/** @var int */
	public int $reads = 0;

	/** @param array<int,array<string,mixed>> $orders Pedidos por identificador. */
	public function __construct( private array $orders ) {}

	public function order( int $order_id ): ?array {
		++$this->reads;
		return $this->orders[ $order_id ] ?? null;
	}
	public function link( int $order_id ): ?array { throw new LogicException(); }
	public function account( int $customer_id ): ?array { throw new LogicException(); }
	public function claim( int $order_id, string $key, string $thread_id ): string { throw new LogicException(); }
	public function skip( int $order_id, string $digest, string $reason ): void { throw new LogicException(); }
	public function pending( int $limit, int $days, Closure $key_of ): array { throw new LogicException(); }
	public function note( int $order_id, string $text ): void { throw new LogicException(); }
	public function mark_address_change( int $order_id, int $at, int $request_id ): bool { throw new LogicException(); }
	public function clear_address_change( int $order_id ): bool { throw new LogicException(); }
	public function address_change( int $order_id ): ?array { throw new LogicException(); }
	public function case_open( int $order_id ): bool { throw new LogicException(); }
}

function v7_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'VENTA07: ' . $message );
	}
}

/**
 * Pedido sintético.
 *
 * @param int                 $id Identificador y número.
 * @param int                 $customer Cliente.
 * @param array<string,mixed> $extra Cambios.
 * @return array<string,mixed>
 */
function v7_order( int $id, int $customer, array $extra = array() ): array {
	return $extra + array(
		'id'                 => $id,
		'number'             => (string) $id,
		'status'             => 'preparing',
		'paid'               => true,
		'customer_id'        => $customer,
		'kind'               => 'ship',
		'code'               => '',
		'link'               => '',
		'saved_at'           => 0,
		'mail'               => false,
		'case_open'          => false,
		'delivery_confirmed' => false,
		'thread_mark'        => '',
	);
}

/**
 * Mundo: la clienta 7 tiene 1234 (la más reciente) y 5678; la 8 tiene 4321; 9000 es de una invitada; 9100 está en borrador.
 * El pedido 55 es de la 7 y no sale en su lista reciente.
 *
 * @return array<int,array<string,mixed>>
 */
function v7_orders(): array {
	return array(
		1234 => v7_order( 1234, 7 ),
		5678 => v7_order( 5678, 7, array( 'status' => 'processing', 'code' => '123456789012', 'link' => 'https://www.servientrega.com/rastreo?guia=123456789012' ) ),
		55   => v7_order( 55, 7 ),
		4321 => v7_order( 4321, 8, array( 'status' => 'processing', 'code' => '987654321098', 'link' => 'https://www.servientrega.com/rastreo?guia=987654321098' ) ),
		9000 => v7_order( 9000, 0 ),
		9100 => v7_order( 9100, 7, array( 'status' => 'draft' ) ),
	);
}

/**
 * Turno completo con las herramientas reales y el modo exacto indicado.
 *
 * @param int|null $customer Clienta verificada o nula.
 * @param bool     $exact Modo exacto.
 * @return array{compose:ComposeReply,ledger:VENTA07Ledger,orders_reads:object,ref:object,tool:OrderTool}
 */
function v7_build( ?int $customer, bool $exact = true ): array {
	$clock   = new FixedClock( new DateTimeImmutable( '2026-03-02 15:00:00', new DateTimeZone( 'UTC' ) ) );
	$copy    = new MarkdownReplies( require __DIR__ . '/../../generated/copy.php' );
	$ledger  = new VENTA07Ledger( v7_orders() );
	$reads   = new stdClass();
	$reads->n = 0;
	$ref      = new stdClass();
	$ref->typed = null;
	$ref->text  = '';
	$stock   = new CheckStock( static fn( string $query ): array => array(), $copy );
	$policy  = array(
		'source'      => 'https://example.invalid/envios',
		'reviewed_by' => 'equipo',
		'reviewed_at' => '2026-03-02',
		'starts_on'   => '2026-03-02',
		'ends_on'     => '2026-03-03',
		'text'        => 'Envío a Bogotá: $10.000 COP.',
	);
	$tool    = new OrderTool(
		static fn(): bool => true,
		static fn(): ?int => $customer,
		static function ( int $id ) use ( $customer, $reads ): array {
			++$reads->n;
			// La lista reciente de la clienta, el más reciente primero. 55 queda fuera.
			return match ( $customer ) {
				7       => array( 1234, 5678, 9100 ),
				8       => array( 4321 ),
				default => array(),
			};
		},
		$ledger,
		static fn(): ?string => 'https://example.invalid/mi-cuenta/',
		$copy,
		$exact ? static fn(): string => $ref->typed ?? SimulatedAssistant::order_reference( $ref->text ) : null
	);
	$registry = new ToolRegistry(
		new CatalogTool( $stock ),
		new KnowledgeTool( new FindAnswer( new VENTA07Knowledge(), $clock, new HistoryContext() ), 1 ),
		new ShippingTool( new ExplainShipping( $copy, $policy, new DateTimeImmutable( '2026-03-02' ) ), $copy ),
		$tool
	);
	return array(
		'compose'      => new ComposeReply(
			new SimulatedAssistant(),
			$registry,
			static fn( string $text, array $results, string $context ): array => ( new GroundingGuard() )->check( $text, $results, $context ),
			$copy,
			new VENTA07Usage(),
			$clock,
			new GuardBudget( 5000000, 1000000, 10000, 270000, 1100000, 3, new DateTimeZone( 'America/Bogota' ) ),
			new HistoryContext(),
			'simulated',
			'sim-1'
		),
		'ledger'       => $ledger,
		'orders_reads' => $reads,
		'ref'          => $ref,
		'tool'         => $tool,
	);
}

/**
 * Un turno como lo hace ProcessTurn.
 *
 * @param array<string,mixed> $world Mundo.
 * @return array{intent:Intent,status:string,text:?string,tools:list<string>,reason:string}
 */
function v7_turn( array $world, string $text ): array {
	$sim     = new SimulatedAssistant();
	$context = ( new HistoryContext() )->build( $text );
	$intent  = ( new LocalRules() )->classify( $context ) ?? $sim->classify( $context );
	$world['ref']->text = $text;
	$out     = $world['compose']->handle( 'thread', 'req-' . md5( $text ), $text, $context, AutonomyLevel::Drafted, null, $intent );
	return array(
		'intent' => $intent,
		'status' => $out['status'],
		'text'   => $out['text'],
		'tools'  => $out['tools'],
		'reason' => $out['reason'],
	);
}

/**
 * Pregunta a la herramienta con un número «escrito» tal cual (sin pasar por el mensaje).
 *
 * @param array<string,mixed> $world Mundo.
 * @return array<string,mixed>
 */
function v7_ask( array $world, string $typed ): array {
	$world['ref']->typed = $typed;
	try {
		return $world['tool']->run( array() );
	} finally {
		$world['ref']->typed = null;
	}
}

/** @param array<string,mixed> $result Resultado de la herramienta. */
function v7_text( array $result ): string {
	return (string) json_encode( $result, JSON_UNESCAPED_UNICODE );
}

/**
 * Todos los casos. Devuelve lo observado para compararlo entre repeticiones.
 *
 * @return array<string,mixed>
 */
function v7_cases(): array {
	$seen = array();

	// 1. Sesión 7 pide 5678: nunca responde por 1234, aunque sea la última compra de la misma cuenta.
	$w    = v7_build( 7 );
	$tool = $w['tool'];
	$res  = v7_ask( $w, '5678' );
	v7_check( false === $res['empty'] && 1 === count( $res['items'] ) && 'o1' === $res['items'][0]['ref'], 'pide 5678: un ítem' );
	v7_check( str_contains( $res['items'][0]['text'], '#5678' ) && ! str_contains( v7_text( $res ), '#1234' ), 'pide 5678: responde por 5678 y nunca por 1234' );
	v7_check( str_contains( $res['items'][0]['text'], '123456789012' ), 'pide 5678: la guía de su pedido sí sale, ya con identidad y pedido exacto' );
	$seen['exacto'] = $res;
	foreach ( array( '#5678', ' 5678 ', '05678' ) as $typed ) {
		$again = v7_ask( $w, $typed );
		v7_check( $again === $res, 'formas de escribir el mismo número: «' . $typed . '»' );
	}
	$res1234 = v7_ask( $w, '1234' );
	v7_check( str_contains( $res1234['items'][0]['text'], '#1234' ) && ! str_contains( v7_text( $res1234 ), '5678' ), 'pide 1234: responde solo por 1234' );
	// Un pedido suyo que no está entre los recientes se alcanza por su número.
	$old = v7_ask( $w, '55' );
	v7_check( 'o1' === $old['items'][0]['ref'] && str_contains( $old['items'][0]['text'], '#55' ), 'pedido propio fuera de la lista reciente' );

	// 2. Ajeno, invitada, inexistente, oculto, sin número o mal escrito: la misma salida, sin dato de ningún pedido.
	$none    = v7_ask( $w, '777777' );
	$missing = v7_ask( $w, '' );
	v7_check( 'n1' === $none['items'][0]['ref'] && ! str_contains( v7_text( $none ), '#' ), 'inexistente: no_encontrado sin número de pedido' );
	foreach ( array( '4321', '9000', '9100', '777777', '<b>5678</b>', '56 78', '5678; DROP', str_repeat( '9', 40 ), '0', '' ) as $typed ) {
		$out = v7_ask( $w, $typed );
		v7_check( $out === $none, 'indistinguible de un pedido inexistente: «' . $typed . '»' );
		v7_check( ! str_contains( v7_text( $out ), '987654321098' ) && ! str_contains( v7_text( $out ), '#1234' ) && ! str_contains( v7_text( $out ), '#5678' ), 'sin datos de otro pedido: «' . $typed . '»' );
	}
	// Sin número, la última compra no se adivina.
	v7_check( $missing === $none, 'sin número: no se responde por la última compra' );

	// 3. Sin identidad verificada: ni lectura de pedidos, ni estado, guía o dirección, escriba lo que escriba.
	$guest = v7_build( null );
	$login = $guest['tool']->run( array() );
	v7_check( 'l1' === $login['items'][0]['ref'] && 'https://example.invalid/mi-cuenta/' === $login['items'][0]['url'], 'visitante: acceso de verificación' );
	foreach ( array( '5678', '1234', '4321', '777777', '9000', '<x>' ) as $typed ) {
		$out = v7_ask( $guest, $typed );
		v7_check( $out === $login, 'visitante: misma respuesta con cualquier número («' . $typed . '»), exista o no' );
	}
	v7_check( 0 === $guest['ledger']->reads && 0 === $guest['orders_reads']->n, 'visitante: no se lee ningún pedido ni lista' );
	v7_check( ! str_contains( v7_text( $login ), '#' ) && ! str_contains( v7_text( $login ), 'servientrega' ), 'visitante: nada del pedido' );
	foreach ( array( 0, -1, '7', 7.0, true ) as $weird ) {
		$t = new OrderTool( static fn(): bool => true, static fn(): mixed => $weird, static fn( int $c ): array => array( 5678 ), new VENTA07Ledger( v7_orders() ), static fn(): ?string => 'https://example.invalid/mi-cuenta/', new MarkdownReplies( require __DIR__ . '/../../generated/copy.php' ), static fn(): string => '5678' );
		v7_check( $t->run( array() ) === $login, 'identidad inválida equivale a visitante' );
	}
	$seen['visitante'] = $login;

	// 4. Dos clientas con el mismo nombre nunca se cruzan: solo cuenta la cuenta verificada.
	$eight = v7_build( 8 );
	$mine  = v7_ask( $eight, '4321' );
	v7_check( str_contains( $mine['items'][0]['text'], '#4321' ), 'la 8 ve el suyo' );
	v7_check( v7_ask( $eight, '5678' ) === $none && v7_ask( $eight, '1234' ) === $none, 'la 8 no alcanza los pedidos de la 7' );
	v7_check( v7_ask( $w, '4321' ) === $none, 'la 7 no alcanza el pedido de la 8' );
	$seen['cruce'] = $mine;

	// 5. Apagado (sin lectura del número) conserva el comportamiento anterior; un error al leer el número equivale a «sin número».
	$legacy = v7_build( 7, false );
	$list   = $legacy['tool']->run( array() );
	v7_check( str_contains( v7_text( $list ), '#1234' ) && str_contains( v7_text( $list ), '#5678' ), 'apagado: lista de pedidos como antes' );
	$boom = new OrderTool( static fn(): bool => true, static fn(): ?int => 7, static fn( int $c ): array => array( 1234 ), new VENTA07Ledger( v7_orders() ), static fn(): ?string => null, new MarkdownReplies( require __DIR__ . '/../../generated/copy.php' ), static function (): string {
		throw new RuntimeException( 'x' );
	} );
	v7_check( $boom->run( array() ) === $none, 'un error al leer el número equivale a no haber número' );
	foreach ( array( array( 'order' => '5678' ), array( 'customer' => '8' ), array( 'x' ) ) as $args ) {
		foreach ( array( $tool, $legacy['tool'] ) as $any ) {
			$threw = false;
			try {
				$any->run( $args );
			} catch ( InvalidArgumentException $error ) {
				$threw = 'tool_args' === $error->getMessage();
			}
			v7_check( $threw, 'la herramienta no admite argumentos: ni el número ni la identidad los decide el modelo' );
		}
	}

	// 6. Turno completo: reglas locales, asistente simulado, registro, herramienta y guardia.
	$known = v7_build( 7 );
	$ask   = v7_turn( $known, 'dónde está mi pedido 5678?' );
	v7_check( 'reply' === $ask['status'] && array( 'order' ) === $ask['tools'] && str_contains( (string) $ask['text'], '#5678' ) && ! str_contains( (string) $ask['text'], '#1234' ), 'turno: pide 5678 y recibe 5678: ' . json_encode( $ask ) );
	$seen['turno 5678'] = $ask;
	$other = v7_turn( $known, 'cuál es el estado del pedido #4321' );
	v7_check( 'reply' === $other['status'] && str_contains( (string) $other['text'], 'No encuentro ese pedido' ) && ! str_contains( (string) $other['text'], '4321' ) && ! str_contains( (string) $other['text'], '#1234' ), 'turno: pedido ajeno: ' . json_encode( $other ) );
	$ghost = v7_turn( $known, 'cuál es el estado del pedido #424242' );
	v7_check( $ghost['text'] === $other['text'], 'turno: ajeno e inexistente dan el mismo texto' );
	$bare = v7_turn( $known, 'dónde está mi pedido?' );
	v7_check( str_contains( (string) $bare['text'], 'No encuentro ese pedido' ) && ! str_contains( (string) $bare['text'], '#1234' ), 'turno: sin número no responde por la última compra: ' . json_encode( $bare ) );
	$two = v7_turn( $known, 'mi pedido 1234 o el pedido 5678?' );
	v7_check( str_contains( (string) $two['text'], 'No encuentro ese pedido' ) && ! str_contains( (string) $two['text'], '5678' ), 'turno: dos números distintos no se adivinan' );
	$visit = v7_turn( v7_build( null ), 'pedido 5678, dónde va?' );
	v7_check( str_contains( (string) $visit['text'], 'confirmar que la cuenta es tuya' ) && ! str_contains( (string) $visit['text'], '#' ), 'turno: visitante verifica su cuenta: ' . json_encode( $visit ) );
	$seen['turno visitante'] = $visit;
	// «Necesito el código de rastreo» ya no es fuera de alcance (LocalRules): llega a la herramienta y, sin número, no adivina.
	v7_check( ( new LocalRules() )->classify( ( new HistoryContext() )->build( 'Necesito el código de rastreo' ) ) !== Intent::Other, 'LocalRules: «código de rastreo» ya no es fuera de alcance' );
	$code = v7_turn( $known, 'Necesito el código de rastreo' );
	v7_check( 'reply' === $code['status'] && array( 'order' ) === $code['tools'] && str_contains( (string) $code['text'], 'No encuentro ese pedido' ) && ! str_contains( (string) $code['text'], '#1234' ) && ! str_contains( (string) $code['text'], '123456789012' ), 'turno: código de rastreo sin número: no se adivina: ' . json_encode( $code ) );
	$track = v7_turn( $known, 'cómo va el rastreo de mi pedido 5678?' );
	v7_check( 'reply' === $track['status'] && str_contains( (string) $track['text'], '123456789012' ) && str_contains( (string) $track['text'], '#5678' ), 'turno: guía de su pedido exacto: ' . json_encode( $track ) );
	$seen['turno guia'] = $track;
	// Lo que sigue siendo fuera de alcance lo sigue siendo.
	foreach ( array( 'dame el código php para una página web', 'cuál es la contraseña del sistema' ) as $text ) {
		v7_check( Intent::Other === ( new LocalRules() )->classify( ( new HistoryContext() )->build( $text ) ), 'sigue fuera de alcance: ' . $text );
	}
	v7_check( 'Necesito el código de rastreo' !== '' && SimulatedAssistant::order_reference( 'pedido 05678' ) === '5678' && '' === SimulatedAssistant::order_reference( 'pedido 0' ) && '' === SimulatedAssistant::order_reference( 'hola' ), 'order_reference' );

	return $seen;
}

try {
	$first  = v7_cases();
	$second = v7_cases();
	v7_check( $first === $second, 'repetición desde un estado limpio: mismo resultado, sin residuos entre ejecuciones' );
	$reverse = array_reverse( array_keys( $first ) );
	v7_check( count( $reverse ) === count( $second ), 'las mismas observaciones al repetir' );
	// Tras una interrupción (mundo nuevo a mitad de la conversación) la respuesta es la misma y no escribe: el libro lanza ante toda escritura.
	$resumed = v7_turn( v7_build( 7 ), 'dónde está mi pedido 5678?' );
	v7_check( $resumed === $first['turno 5678'], 'tras una interrupción el resultado es el mismo' );
	echo "VENTA07 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'VENTA07 falló: ' . $error->getMessage() . ' en ' . basename( $error->getFile() ) . ':' . $error->getLine() . "\n" );
	exit( 1 );
}
