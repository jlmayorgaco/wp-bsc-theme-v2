<?php
/**
 * SIM01: mundo de ensayo aislado por ejecución.
 *
 * Arranca el camino real (Run + World + almacén) con el reloj controlable de F02, sin WordPress, sin red y sin base de datos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Simulation\Run;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Infrastructure\Simulation\World;
use BSC\Chat\Ports\SimulationStore;
use BSC\Chat\Tests\Fakes\FixedClock;

$root = dirname( __DIR__, 2 );
require_once $root . '/tests/bootstrap.php';
spl_autoload_register(
	static function ( string $class ) use ( $root ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

function check_sim01( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
}

function rejects_sim01( callable $operation, string $reason, string $label ): void {
	try {
		$operation();
	} catch ( OperationRejected $error ) {
		check_sim01( $reason === $error->reason, $label . ' (' . $error->reason . ')' );
		return;
	}
	check_sim01( false, $label . ' (sin rechazo)' );
}

/** Almacén que cuenta las creaciones, para probar que un aborto no deja nada. */
final class CountingStore_sim01 implements SimulationStore {
	public int $creates = 0;
	public function __construct( public SimulationStore $inner ) {}
	public function create( array $run ): bool {
		++$this->creates;
		return $this->inner->create( $run );
	}
	public function find( string $run_id ): ?array {
		return $this->inner->find( $run_id );
	}
	public function restart( string $run_id, int $from, string $now ): ?int {
		return $this->inner->restart( $run_id, $from, $now );
	}
	public function append( string $run_id, int $generation, int $expected_version, array $event, ?string $now ): array {
		return $this->inner->append( $run_id, $generation, $expected_version, $event, $now );
	}
	public function settle( string $run_id, int $generation, string $event_id, array $result ): bool {
		return $this->inner->settle( $run_id, $generation, $event_id, $result );
	}
	public function events( string $run_id, int $after ): array {
		return $this->inner->events( $run_id, $after );
	}
	public function delete( string $run_id ): bool {
		return $this->inner->delete( $run_id );
	}
	public function sweep( string $site, string $now ): int {
		return $this->inner->sweep( $site, $now );
	}
}

// Llaves reales presentes en el entorno: el mundo debe construirse igual y no usarlas ni copiarlas.
$canary = 'canary-real-key-' . bin2hex( random_bytes( 4 ) );
putenv( 'BSC_CHAT_DEEPSEEK_API_KEY=' . $canary );
putenv( 'BSC_CHAT_META_TOKEN=' . $canary );
$_ENV['BSC_CHAT_DEEPSEEK_API_KEY'] = $canary;

$real    = new FixedClock( new DateTimeImmutable( '2026-12-20T12:00:00Z' ) );
$bogota  = new DateTimeZone( 'America/Bogota' );
$start   = new DateTimeImmutable( '2026-12-21 09:00:00', $bogota );
$factory = World::factory();
$store   = new CountingStore_sim01( World::memory_store() );
$start_run = static fn( SimulationStore $s, string $site = 'bsc.test', int $actor = 7, int $seed = 42, int $ttl = 7200 ): Run => Run::start( $s, $factory, $real, $site, $actor, $seed, 'America/Bogota', $start, $ttl );

// 1. Arranque: reloj 09:00 de Bogotá, semilla 42, id opaco, nada interceptado todavía, sin secreto en la vista pública.
$a    = $start_run( $store );
$view = $a->describe();
check_sim01( 1 === preg_match( '/^sim_[0-9a-f]{32}$/D', $a->id() ), 'id opaco' );
check_sim01( '2026-12-21T14:00:00Z' === $view['now'] && 42 === $view['seed'] && 1 === $view['generation'] && 0 === $view['version'], 'reloj 09:00 Bogotá y semilla 42' );
check_sim01( array_keys( $view['effects'] ) === Run::SLOTS && 0 === array_sum( $view['effects'] ), 'nueve adaptadores sin efectos' );
$public = json_encode( $view, JSON_THROW_ON_ERROR );
check_sim01( ! str_contains( $public, 'secret' ) && ! str_contains( $public, $canary ) && ! str_contains( $public, 'sim-token' ) && ! str_contains( $public, 'example.invalid' ), 'vista saneada' );
$b = $start_run( $store );
check_sim01( $a->id() !== $b->id() && substr( $a->id(), 4, 8 ) !== substr( $b->id(), 4, 8 ), 'mismo sitio, actor y semilla: ids distintos' );
check_sim01( $a->slot( 'clock' )->now()->format( DATE_ATOM ) === '2026-12-21T14:00:00+00:00', 'clock UTC' );

// 2. Mismos IDs de pedido y canal en dos ejecuciones: jamás comparten eventos ni pedidos.
$paid = static function ( array $slots, array $event ): array {
	$order = $slots['woo']->place( 'order-1001', array( array( 'sku' => 'CREMA-01', 'qty' => 2, 'price_cop' => 45000 ) ) );
	$slots['meta']->send( 'sim-account', '573005550001', 'Pedido recibido' );
	$slots['mail']->send( 3, 'Aviso', 'Pedido nuevo' );
	$slots['analytics']->put( 'touch_facts', array( 'occurred_at' => '2026-12-21T14:00:00Z' ) );
	$pay = $slots['payments']->charge( 'pay-1001', $order['id'], $order['total_cop'] );
	return array( 'order_id' => $order['id'], 'payment' => $pay['id'] );
};
$data = array( 'order_id' => 1001, 'channel' => 'whatsapp' );
$ra   = $a->submit( 'evt-paid-1', 0, 'customer', 'order_paid', $data, $paid );
check_sim01( 1 === $ra['version'] && false === $ra['replayed'] && 1001 === $ra['result']['order_id'], 'primer evento aplicado' );
check_sim01( 1 === count( $a->events() ) && array() === $b->events(), 'B no ve el evento de A' );
$rb = $b->submit( 'evt-paid-1', 0, 'customer', 'order_paid', $data, $paid );
check_sim01( 1 === $rb['version'] && false === $rb['replayed'], 'misma clave en B no es repetición' );
check_sim01( 1 === count( $a->events() ) && 1 === count( $b->events() ), 'un evento propio en cada una' );
$fx = $a->effects();
check_sim01( 1 === $fx['woo'] && 1 === $fx['meta'] && 1 === $fx['mail'] && 1 === $fx['analytics'] && 1 === $fx['payments'] && 0 === $fx['network'], 'efectos de A por adaptador' );
check_sim01( 1 === $b->effects()['woo'] && 1001 === $a->slot( 'woo' )->find( 1001 )['id'] && $a->slot( 'woo' ) !== $b->slot( 'woo' ), 'mundos distintos con el mismo pedido 1001' );
check_sim01( 'Pedido recibido' === $a->slot( 'meta' )->outbox()[0]['body'], 'Meta falso anota, no envía' );

// 3. Idempotencia y conflictos.
$again = $a->submit( 'evt-paid-1', 0, 'customer', 'order_paid', $data, static fn() => throw new LogicException( 'no debe repetirse' ) );
check_sim01( true === $again['replayed'] && 1001 === $again['result']['order_id'] && 1 === $a->effects()['woo'], 'misma clave y cuerpo: resultado original sin repetir efecto' );
$reordered = $a->submit( 'evt-paid-1', 0, 'customer', 'order_paid', array( 'channel' => 'whatsapp', 'order_id' => 1001 ) );
check_sim01( true === $reordered['replayed'], 'el orden de claves no cambia el cuerpo' );
rejects_sim01( fn() => $a->submit( 'evt-paid-1', 0, 'customer', 'order_paid', array( 'order_id' => 1002 ) ), 'conflict', 'clave con otro cuerpo' );
rejects_sim01( fn() => $a->submit( 'evt-2', 0, 'customer', 'order_paid', $data ), 'conflict', 'versión atrasada' );
foreach ( array(
	array( 'role' => 'owner', 'kind' => 'x', 'data' => array() ),
	array( 'role' => 'customer', 'kind' => 'X!', 'data' => array() ),
	array( 'role' => 'customer', 'kind' => 'advance', 'data' => array() ),
	array( 'role' => 'customer', 'kind' => 'x', 'data' => array( 'to' => 'https://example.com/hook' ) ),
	array( 'role' => 'customer', 'kind' => 'x', 'data' => array( 'file' => '/etc/passwd' ) ),
	array( 'role' => 'customer', 'kind' => 'x', 'data' => array( 'file' => 'C:\\Windows\\win.ini' ) ),
	array( 'role' => 'customer', 'kind' => 'x', 'data' => array( 'file' => '../secreto' ) ),
	array( 'role' => 'customer', 'kind' => 'x', 'data' => array( 'a' => array( 'b' => 'ftp://host/x' ) ) ),
	array( 'role' => 'customer', 'kind' => 'x', 'data' => array( 'blob' => str_repeat( 'a', 5000 ) ) ),
) as $bad ) {
	rejects_sim01( fn() => $a->submit( 'evt-bad', 1, $bad['role'], $bad['kind'], $bad['data'] ), 'invalid_request', 'entrada rechazada ' . $bad['kind'] );
}
rejects_sim01( fn() => $a->submit( 'mal id!', 1, 'customer', 'x', array() ), 'invalid_request', 'event_id inválido' );
check_sim01( 1 === $a->describe()['version'], 'los rechazos no avanzan la versión' );

// 4. Reloj virtual: avanzar es un evento deduplicado y persiste.
$moved = $a->advance( 'adv-1', 1, 30 * 86400 );
check_sim01( 2 === $moved['version'] && '2027-01-20T14:00:00Z' === $a->describe()['now'], 'adelantar un mes' );
$a->advance( 'adv-1', 1, 30 * 86400 );
check_sim01( '2027-01-20T14:00:00Z' === $a->describe()['now'], 'reintento de avance no mueve dos veces' );
rejects_sim01( fn() => $a->advance( 'adv-0', 2, 0 ), 'invalid_request', 'avance cero' );
rejects_sim01( fn() => $a->advance( 'adv-9', 2, 366 * 86400 + 1 ), 'invalid_request', 'avance excesivo' );

// 5. Interrupción: se pierde el proceso, se retoma con un mundo nuevo y la hora guardada, sin repetir efectos.
$id = $a->id();
unset( $a );
$a2 = Run::resume( $store, $factory, $real, $id, 'bsc.test', 7 );
check_sim01( '2027-01-20T14:00:00Z' === $a2->slot( 'clock' )->now()->format( 'Y-m-d\TH:i:s\Z' ) && 2 === $a2->describe()['version'], 'reanuda con hora y versión guardadas' );
check_sim01( 0 === array_sum( $a2->effects() ), 'mundo nuevo, sin efectos heredados' );
$replay = $a2->submit( 'evt-paid-1', 0, 'customer', 'order_paid', $data, static fn() => throw new LogicException( 'efecto duplicado' ) );
check_sim01( true === $replay['replayed'] && false === $replay['pending'] && 1001 === $replay['result']['order_id'] && 0 === array_sum( $a2->effects() ), 'tras la interrupción no se duplican efectos' );
// Evento reclamado pero sin cerrar (caída entre reclamar y aplicar): no se vuelve a ejecutar y queda visible como pendiente.
$claim = array( 'event_id' => 'evt-crash', 'hash' => hash( 'sha256', 'customer|x|[]' ), 'role' => 'customer', 'kind' => 'x', 'at' => '2027-01-20T14:00:00Z', 'data' => array() );
check_sim01( 'stored' === $store->append( $id, 1, 2, $claim, null )['status'], 'reclamo sin cerrar' );
$a3      = Run::resume( $store, $factory, $real, $id, 'bsc.test', 7 );
$pending = $a3->submit( 'evt-crash', 3, 'customer', 'x', array(), static fn() => throw new LogicException( 'efecto duplicado' ) );
check_sim01( true === $pending['replayed'] && true === $pending['pending'] && null === $pending['result'], 'evento interrumpido: pendiente, sin repetir' );
// Un efecto que falla queda cerrado con error y tampoco se repite.
rejects_sim01( fn() => $a3->submit( 'evt-fail', 3, 'customer', 'x', array(), static fn() => throw new RuntimeException( 'detalle interno' ) ), 'effect_failed', 'efecto fallido' );
$failed = $a3->submit( 'evt-fail', 3, 'customer', 'x', array(), static fn() => throw new LogicException( 'efecto duplicado' ) );
check_sim01( true === $failed['replayed'] && 'effect_failed' === $failed['result']['error'] && ! str_contains( json_encode( $failed ), 'detalle interno' ), 'fallo cerrado y saneado' );

// 6. Reiniciar cambia la generación y descarta callbacks y manejadores viejos.
$token = $a3->callback( 'provider_ack', 'msg-1' );
check_sim01( $a3->accept( $token, 'provider_ack', 'msg-1' ) && ! $a3->accept( $token, 'provider_ack', 'msg-2' ) && ! $a3->accept( $token . 'x', 'provider_ack', 'msg-1' ), 'callback vigente y sello ligado al nonce' );
$stale = Run::resume( $store, $factory, $real, $id, 'bsc.test', 7 );
$a3->restart();
$fresh = $a3->describe();
check_sim01( 2 === $fresh['generation'] && 0 === $fresh['version'] && '2026-12-21T14:00:00Z' === $fresh['now'] && 42 === $fresh['seed'], 'nueva generación, hora inicial y misma semilla' );
check_sim01( array() === $a3->events() && 0 === array_sum( $a3->effects() ), 'mundo limpio' );
check_sim01( false === $a3->accept( $token, 'provider_ack', 'msg-1' ), 'callback de la generación anterior descartado' );
check_sim01( false === $stale->accept( $token, 'provider_ack', 'msg-1' ), 'manejador viejo no acepta callbacks' );
rejects_sim01( fn() => $stale->submit( 'evt-late', 0, 'customer', 'x', array() ), 'conflict', 'manejador viejo no escribe' );
$token2 = $a3->callback( 'provider_ack', 'msg-1' );
check_sim01( $token2 !== $token && $a3->accept( $token2, 'provider_ack', 'msg-1' ), 'callback de la nueva generación aceptado' );
$replayed_old = $a3->submit( 'evt-paid-1', 0, 'customer', 'order_paid', $data, $paid );
check_sim01( false === $replayed_old['replayed'] && 1 === $replayed_old['version'], 'tras reiniciar, la clave vieja ya no existe' );
check_sim01( 1 === $b->describe()['generation'] && 1 === count( $b->events() ), 'reiniciar A no toca a B' );

// 7. Ámbito: otro actor, otro sitio o un id malformado no ven nada (sin oráculo de existencia).
rejects_sim01( fn() => Run::resume( $store, $factory, $real, $id, 'bsc.test', 8 ), 'not_found', 'otro actor' );
rejects_sim01( fn() => Run::resume( $store, $factory, $real, $id, 'otro.sitio', 7 ), 'not_found', 'otro sitio' );
rejects_sim01( fn() => Run::resume( $store, $factory, $real, 'sim_' . str_repeat( '0', 32 ), 'bsc.test', 7 ), 'not_found', 'id inexistente' );
rejects_sim01( fn() => Run::resume( $store, $factory, $real, "x' OR 1=1", 'bsc.test', 7 ), 'not_found', 'id malformado' );
foreach ( array( array( 'Sitio X', 7, 42, 'America/Bogota', 7200 ), array( 'bsc.test', 0, 42, 'America/Bogota', 7200 ), array( 'bsc.test', 7, -1, 'America/Bogota', 7200 ), array( 'bsc.test', 7, Run::MAX_SEED + 1, 'America/Bogota', 7200 ), array( 'bsc.test', 7, 42, 'Mars/Base', 7200 ), array( 'bsc.test', 7, 42, 'America/Bogota', 10 ), array( 'bsc.test', 7, 42, 'America/Bogota', 86401 ) ) as $args ) {
	rejects_sim01( fn() => Run::start( $store, $factory, $real, $args[0], $args[1], $args[2], $args[3], $start, $args[4] ), 'invalid_request', 'ámbito inválido' );
}

// 8. Sin adaptador falso, aborta antes de arrancar y no persiste nada.
$full   = $factory( array( 'run_id' => 'sim_' . str_repeat( 'a', 32 ), 'site' => 'bsc.test', 'actor' => 7, 'seed' => 42, 'timezone' => 'America/Bogota', 'generation' => 1, 'start' => '2026-12-21T14:00:00Z', 'now' => '2026-12-21T14:00:00Z' ) );
$before = $store->creates;
$broken = array(
	'falta un hueco'        => static function ( array $scope ) use ( $full ): array {
		unset( $full['payments'] );
		return $full;
	},
	'hueco no simulado'     => static function ( array $scope ) use ( $full ): array {
		$full['mail']['simulated'] = false;
		return $full;
	},
	'hueco sin declaración' => static function ( array $scope ) use ( $full ): array {
		unset( $full['meta']['simulated'] );
		return $full;
	},
	'hueco sin contador'    => static function ( array $scope ) use ( $full ): array {
		unset( $full['ai']['effects'] );
		return $full;
	},
	'hueco desconocido'     => static function ( array $scope ) use ( $full ): array {
		$full['real_http'] = $full['network'];
		return $full;
	},
	'reloj sin set'         => static function ( array $scope ) use ( $full ): array {
		unset( $full['clock']['set'] );
		return $full;
	},
	'adaptador no objeto'   => static function ( array $scope ) use ( $full ): array {
		$full['woo']['adapter'] = 'woo';
		return $full;
	},
	'fábrica que falla'     => static function ( array $scope ): array {
		throw new RuntimeException( 'credenciales reales ausentes' );
	},
	'fábrica vacía'         => static fn( array $scope ): array => array(),
);
foreach ( $broken as $label => $bad_factory ) {
	rejects_sim01( fn() => Run::start( $store, $bad_factory, $real, 'bsc.test', 7, 42, 'America/Bogota', $start ), 'simulation_unavailable', 'aborta: ' . $label );
}
check_sim01( $before === $store->creates, 'el aborto no creó ejecución alguna' );
rejects_sim01( fn() => Run::start( $store, $factory, $real, 'bsc.test', 7, 42, 'America/Bogota', $start, 7200, static fn(): string => 'corto' ), 'simulation_unavailable', 'entropía inválida' );

// 9. Red denegada: un intento detiene la ejecución y borra su mundo; las demás siguen.
$net = $start_run( $store, 'bsc.test', 7, 5 );
rejects_sim01(
	fn() => $net->submit(
		'evt-net',
		0,
		'system',
		'probe',
		array(),
		static function ( array $slots ): array {
			try {
				$slots['network']->request( 'https://api.example.test/pay', array( 'body' => 'x' ) );
			} catch ( RuntimeException ) {
				// El proveedor falso tragó el error, pero el contador no miente.
			}
			return array();
		}
	),
	'isolation_failure',
	'intento de red'
);
check_sim01( null === $store->find( $net->id() ), 'fallo de aislamiento borra el mundo' );
check_sim01( 1 === $b->describe()['version'], 'otras ejecuciones siguen intactas' );

// 10. Terminar borra solo este mundo.
$tmp = $start_run( $store, 'bsc.test', 7, 9 );
$tok = $tmp->callback( 'provider_ack', 'x' );
$tmp->end();
check_sim01( null === $store->find( $tmp->id() ) && null !== $store->find( $b->id() ), 'end borra solo su mundo' );
check_sim01( false === $tmp->accept( $tok, 'provider_ack', 'x' ), 'callback tras terminar descartado' );
rejects_sim01( fn() => $tmp->submit( 'e', 0, 'customer', 'x', array() ), 'not_found', 'escribir tras terminar' );

// 11. Caducidad y barrido por sitio.
$s1 = $start_run( $store, 'sitio.uno', 1, 1, 60 );
$s2 = $start_run( $store, 'sitio.dos', 1, 1, 60 );
$s3 = $start_run( $store, 'sitio.uno', 1, 1, 3600 );
$real->set( new DateTimeImmutable( '2026-12-20T12:02:00Z' ) );
check_sim01( 1 === Run::sweep( $store, $real, 'sitio.uno' ) && null === $store->find( $s1->id() ) && null !== $store->find( $s2->id() ) && null !== $store->find( $s3->id() ), 'barrido acotado al sitio y a lo caducado' );
rejects_sim01( fn() => $s2->describe(), 'expired', 'ejecución caducada' );
check_sim01( null === $store->find( $s2->id() ), 'caducada se borra al tocarla' );
$real->set( new DateTimeImmutable( '2026-12-20T12:00:00Z' ) );

// 12. Semilla (contrato SIM08): función pura, estable entre ejecuciones y generaciones.
check_sim01( Run::draw( 42, 'identities', 3, 0, 1000 ) === Run::draw( 42, 'identities', 3, 0, 1000 ), 'draw repetible' );
check_sim01( Run::draw( 42, 'identities', 3, 0, 1000000 ) !== Run::draw( 43, 'identities', 3, 0, 1000000 ) && Run::draw( 42, 'a', 3, 0, 1000000 ) !== Run::draw( 42, 'b', 3, 0, 1000000 ), 'draw depende de semilla y flujo' );
check_sim01( 6 === Run::draw( 42, 'pin', 0, 6, 6 ) && Run::draw( 42, 'pin', 1, -5, 5 ) >= -5 && Run::draw( 42, 'pin', 1, -5, 5 ) <= 5, 'rangos' );
$ids_a = $a3->slot( 'identities' )->customer( 1 );
$ids_b = $b->slot( 'identities' )->customer( 1 );
$ids_c = $start_run( $store, 'bsc.test', 7, 43 )->slot( 'identities' )->customer( 1 );
check_sim01( $ids_a === $ids_b && $ids_a !== $ids_c, 'identidades: misma semilla, mismas personas; otra semilla, otras' );
check_sim01( str_ends_with( $ids_a['email'], '@example.invalid' ) && str_starts_with( $ids_a['phone'], '57300555' ), 'identidades en rango de ficción' );
rejects_sim01( fn() => Run::draw( 42, 'Bad Stream', 0, 0, 1 ), 'invalid_request', 'flujo inválido' );

// 13. Los adaptadores reales de contrato funcionan sobre el mundo falso.
$meta = $a3->slot( 'meta' );
check_sim01( Delivery::Sent === $meta->send( 'sim-account', '573005550002', 'Hola' )->delivery && 'sim-msg-3' === $meta->send( 'sim-account', '573005550002', 'Hola' )->remote_id, 'Meta falso entrega' );
check_sim01( Delivery::Failed === $meta->send( 'cuenta-real', '573005550002', 'Hola' )->delivery && 3 === count( $meta->outbox() ), 'Meta rechaza cuentas ajenas' );
$pay = $a3->slot( 'payments' );
$p1  = $pay->charge( 'k1', 1001, 90000 );
check_sim01( $p1 === $pay->charge( 'k1', 1001, 90000 ) && 2 === $a3->effects()['payments'], 'cobro idempotente' );
$pay->refund( 'r1', $p1['id'], 30000 );
$pay->refund( 'r1', $p1['id'], 30000 );
check_sim01( 60000 === $pay->net( $p1['id'] ), 'neto tras devolución parcial' );
try {
	$pay->refund( 'r2', $p1['id'], 70000 );
	check_sim01( false, 'devolución mayor al neto' );
} catch ( InvalidArgumentException ) {
	check_sim01( 60000 === $pay->net( $p1['id'] ), 'devolución excesiva no cambia el neto' );
}
check_sim01( true === $a3->slot( 'mail' )->send( 3, 'Aviso', 'Cuerpo' ) && 'equipo3@example.invalid' === $a3->slot( 'mail' )->outbox()[0]['to'], 'correo a bandeja en memoria' );

// 14. Por construcción: ni el mundo ni la ejecución tocan WordPress, red, cron, cookies ni llaves.
foreach ( array( 'wp_mail', 'wp_schedule_event', 'wp_remote_get', 'wp_remote_post', 'wp_set_auth_cookie', 'get_option', 'update_option' ) as $function ) {
	check_sim01( ! function_exists( $function ), "función disponible: $function" );
}
check_sim01( ! isset( $GLOBALS['wpdb'] ), 'sin wpdb' );
foreach ( array( 'src/Application/Simulation/Run.php', 'src/Infrastructure/Simulation/World.php', 'src/Ports/SimulationStore.php' ) as $file ) {
	$code = '';
	foreach ( token_get_all( (string) file_get_contents( $root . '/' . $file ) ) as $token ) {
		if ( ! is_array( $token ) || ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
			$code .= is_array( $token ) ? $token[1] : $token;
		}
	}
	check_sim01( 1 !== preg_match( '/\b(?:wp_mail|wp_schedule\w*|wp_remote\w*|wpdb|curl_\w+|fsockopen|stream_socket\w*|file_get_contents|getenv|setcookie|get_option|update_option|get_transient|set_transient|do_action|apply_filters|\$_ENV|\$_COOKIE|\$_SERVER)\b/', $code ), "referencia prohibida en $file" );
}
$all = json_encode( array( $a3->describe(), $a3->events(), $b->describe() ), JSON_THROW_ON_ERROR );
check_sim01( ! str_contains( $all, $canary ), 'la llave real no aparece en ninguna salida' );

echo "SIM01 OK\n";
