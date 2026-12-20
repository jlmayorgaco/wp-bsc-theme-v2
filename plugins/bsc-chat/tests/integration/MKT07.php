<?php
/**
 * MKT07: disparadores por comportamiento.
 *
 * Datos sintéticos y dobles en memoria (agenda, reloj, hechos): no toca MySQL, red ni archivos. Cada escenario arma su propio
 * entorno, así que el orden no importa: se ejecutan en orden normal y en inverso. Al final, la prueba se prueba a sí misma:
 * copia los archivos de producción a un directorio temporal, les inyecta fallos uno a uno y comprueba que esta misma suite
 * (en un proceso hijo) los detecta; el directorio se borra siempre.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root      = dirname( __DIR__, 2 );
$mutant    = getenv( 'MKT07_SRC' );
$mutant    = is_string( $mutant ) && '' !== $mutant ? $mutant : null;
$prod_list = array(
	'Domain/Outreach/Trigger.php',
	'Application/Outreach/EvaluateTriggers.php',
	'Application/Outreach/Triggers/BoughtDaysAgo.php',
	'Application/Outreach/Triggers/AskedNoPurchase.php',
	'Application/Outreach/Triggers/Inactive.php',
	'Application/Outreach/Triggers/PointsExpiring.php',
	'Application/Outreach/Triggers/FirstPurchase.php',
);
spl_autoload_register(
	static function ( string $name ) use ( $root, $mutant, $prod_list ): void {
		$prefix = 'BSC\\Chat\\';
		if ( ! str_starts_with( $name, $prefix ) ) {
			return;
		}
		$relative = str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
		$base     = null !== $mutant && in_array( $relative, $prod_list, true ) ? $mutant : $root . '/src';
		if ( is_file( $base . '/' . $relative ) ) {
			require_once $base . '/' . $relative;
		}
	}
);
require_once $root . '/tests/Fakes/FixedClock.php';
defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' );

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\EvaluateTriggers;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Application\Outreach\Triggers\AskedNoPurchase;
use BSC\Chat\Application\Outreach\Triggers\BoughtDaysAgo;
use BSC\Chat\Application\Outreach\Triggers\FirstPurchase;
use BSC\Chat\Application\Outreach\Triggers\Inactive;
use BSC\Chat\Application\Outreach\Triggers\PointsExpiring;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Outreach\Trigger;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Tests\Fakes\FixedClock;

/** Agenda en memoria, aislada por cuenta, equipo y canal. */
final class Mkt07Store implements FollowupStore {
	/** @var array<string,array<string,mixed>> */
	public array $rows = array();

	/** @var array<string,mixed> */
	public array $facts = array();

	/**
	 * Transacción con reversión.
	 *
	 * @param callable $run Operación.
	 */
	public function transaction( callable $run ): mixed {
		$rows = $this->rows;
		try {
			return $run();
		} catch ( Throwable $error ) {
			$this->rows = $rows;
			throw $error;
		}
	}

	/**
	 * Prefijo del ámbito.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 */
	private function key( array $scope ): string {
		return $scope['account'] . ':' . $scope['team'] . ':' . $scope['channel'] . ':';
	}

	/**
	 * Busca un trabajo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Trabajo.
	 */
	public function find( array $scope, string $id ): ?array {
		return $this->rows[ $this->key( $scope ) . $id ] ?? null;
	}

	/**
	 * Lista trabajos del ámbito.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $query Filtros.
	 */
	public function jobs( array $scope, array $query ): array {
		$items = array();
		foreach ( $this->rows as $key => $row ) {
			if ( str_starts_with( $key, $this->key( $scope ) ) && ( ! isset( $query['status'] ) || $query['status'] === $row['status'] ) ) {
				$items[] = $row;
			}
		}
		return array( 'items' => $items );
	}

	/**
	 * Reglas.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 */
	public function rules( array $scope ): array {
		unset( $scope );
		return array(
			'version'      => 1,
			'cart_enabled' => true,
		);
	}

	/**
	 * Sin uso en esta suite.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $rules Reglas.
	 */
	public function save_rules( array $scope, array $rules ): void {
		unset( $scope, $rules );
	}

	/**
	 * Guarda un trabajo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $job Trabajo.
	 */
	public function save_job( array $scope, array $job ): void {
		$this->rows[ $this->key( $scope ) . $job['id'] ] = $job;
	}

	/**
	 * Busca por clave de comando.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $key Clave.
	 */
	public function by_key( array $scope, string $key ): ?array {
		foreach ( $this->jobs( $scope, array() )['items'] as $job ) {
			if ( $key === $job['command_key'] ) {
				return $job;
			}
		}
		return null;
	}

	/**
	 * Evidencia vigente.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $job Trabajo.
	 */
	public function evidence( array $scope, array $job ): array {
		unset( $scope, $job );
		return $this->facts;
	}
}

/** Disparador que siempre falla. */
final class Mkt07Broken implements Trigger {
	/** Tipo. */
	public function kind(): string {
		return 'broken';
	}

	/**
	 * Falla.
	 *
	 * @param array<string,mixed> $person Persona.
	 * @param int                 $now Instante.
	 * @throws RuntimeException Siempre.
	 */
	public function hits( array $person, int $now ): array {
		unset( $person, $now );
		throw new RuntimeException( 'boom' );
	}
}

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $what Descripción.
 */
function check_mkt07( bool $ok, string $what ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'MKT07: ' . $what );
	}
}

/**
 * Instante UTC de una hora local de Bogotá.
 *
 * @param string $local `Y-m-d H:i`.
 */
function bogota_mkt07( string $local ): int {
	return ( new DateTimeImmutable( $local, new DateTimeZone( 'America/Bogota' ) ) )->getTimestamp();
}

/**
 * Hora local de Bogotá de un instante.
 *
 * @param int $at Instante UTC.
 */
function local_mkt07( int $at ): string {
	return ( new DateTimeImmutable( '@' . $at ) )->setTimezone( new DateTimeZone( 'America/Bogota' ) )->format( 'Y-m-d H:i' );
}

/**
 * Hilo sintético.
 *
 * @param int $n Número.
 */
function thread_mkt07( int $n ): string {
	return sprintf( '00000000-0000-4000-8000-%012d', $n );
}

/**
 * Compra sintética.
 *
 * @param int $order Pedido.
 * @param int $paid_at Instante del pago.
 * @return array{order_id:int,paid_at:int}
 */
function buy_mkt07( int $order, int $paid_at ): array {
	return array(
		'order_id' => $order,
		'paid_at'  => $paid_at,
	);
}

/**
 * Persona sintética con los valores por omisión.
 *
 * @param int                 $n Número de hilo y de cuenta.
 * @param array<string,mixed> $over Cambios.
 * @return array<string,mixed>
 */
function person_mkt07( int $n, array $over = array() ): array {
	return array_merge(
		array(
			'thread_id'       => thread_mkt07( $n ),
			'customer_id'     => 1000 + $n,
			'purchases'       => array(),
			'last_inbound_at' => null,
			'asked'           => null,
			'points'          => null,
			'assigned'        => false,
			'open_issue'      => false,
		),
		$over
	);
}

/**
 * Consulta sintética.
 *
 * @param string $id Identificador.
 * @param int    $at Instante.
 * @return array{id:string,at:int}
 */
function ask_mkt07( string $id, int $at ): array {
	return array(
		'id' => $id,
		'at' => $at,
	);
}

/**
 * Entorno limpio: agenda, reloj, hechos y evaluador.
 *
 * @param int                $now Instante UTC.
 * @param list<Trigger>|null $triggers Disparadores (por omisión los cinco).
 * @return array<string,mixed>
 */
function env_mkt07( int $now, ?array $triggers = null ): array {
	$store  = new Mkt07Store();
	$clock  = new FixedClock( new DateTimeImmutable( '@' . $now ) );
	$agenda = new ScheduleFollowup( $store, $clock, new ContactPolicy() );
	$box    = new ArrayObject( array() );
	return array(
		'store'  => $store,
		'clock'  => $clock,
		'agenda' => $agenda,
		'box'    => $box,
		'scope'  => array(
			'account' => 1,
			'team'    => 1,
			'channel' => 'whatsapp',
		),
		'ev'     => new EvaluateTriggers(
			$store,
			$agenda,
			$clock,
			$triggers ?? array( new BoughtDaysAgo( 30 ), new AskedNoPurchase(), new Inactive( 90 ), new PointsExpiring( 14 ), new FirstPurchase( 2 ) ),
			static fn(): array => $box->getArrayCopy()
		),
	);
}

/**
 * Evalúa con las personas dadas.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<mixed>        $people Personas.
 * @return array<string,mixed>
 */
function run_mkt07( array $env, array $people ): array {
	$env['box']->exchangeArray( $people );
	return $env['ev']->evaluate( $env['scope'] );
}

/**
 * Trabajo de un hilo, disparador y hecho.
 *
 * @param array<string,mixed> $env Entorno.
 * @param int                 $n Hilo.
 * @param string              $kind Disparador.
 * @param string              $fact Hecho.
 */
function job_mkt07( array $env, int $n, string $kind, string $fact ): ?array {
	return $env['store']->find( $env['scope'], EvaluateTriggers::job_id( thread_mkt07( $n ), $kind, $fact ) );
}

/**
 * Comprueba que algo lance la excepción esperada.
 *
 * @param callable $run Operación.
 * @param string   $class Clase.
 * @param string   $reason Motivo (OperationRejected) o mensaje.
 * @param string   $what Descripción.
 */
function throws_mkt07( callable $run, string $class, string $reason, string $what ): void {
	try {
		$run();
	} catch ( Throwable $error ) {
		$got = $error instanceof OperationRejected ? $error->reason : $error->getMessage();
		check_mkt07( $error instanceof $class && $got === $reason, $what . ' (llegó ' . get_class( $error ) . ': ' . $got . ')' );
		return;
	}
	throw new RuntimeException( 'MKT07: no lanzó: ' . $what );
}

$monday = bogota_mkt07( '2026-03-02 10:00' );

$scenarios = array(
	// Una cotización sin compra agenda dentro de la franja; la compra posterior la cancela.
	'quote_then_purchase' => static function () use ( $monday ): void {
		$env    = env_mkt07( $monday + 3600 );
		$person = person_mkt07(
			1,
			array(
				'last_inbound_at' => $monday,
				'asked'           => ask_mkt07( 'q1', $monday - 120 ),
			)
		);
		$first  = run_mkt07( $env, array( $person ) );
		check_mkt07( 1 === $first['scheduled'] && 0 === $first['cancelled'], 'la cotización agenda un contacto' );
		$job = job_mkt07( $env, 1, 'asked_no_purchase', 'asked:q1' );
		check_mkt07( null !== $job && 'scheduled' === $job['status'] && 'replenish' === $job['purpose'], 'queda como borrador en la agenda' );
		$due = strtotime( $job['due_at'] );
		check_mkt07( $due >= $monday + 72000 && $due <= $monday + 82800, 'sale entre 20 y 23 horas después del último mensaje: ' . $job['due_at'] );
		check_mkt07( '2026-03-03 09:00' === local_mkt07( $due ), 'sale a las 9:00 del día siguiente: ' . local_mkt07( $due ) );
		$second = run_mkt07( $env, array( $person ) );
		check_mkt07( 0 === $second['scheduled'] && 1 === $second['existing'], 'el mismo hecho dos veces no agenda otra vez' );
		check_mkt07( 1 === count( $env['store']->jobs( $env['scope'], array() )['items'] ), 'un solo trabajo en la agenda' );
		$person['purchases'] = array( buy_mkt07( 77, $monday + 1800 ) );
		$env['clock']->set( new DateTimeImmutable( '@' . ( $monday + 7200 ) ) );
		$third = run_mkt07( $env, array( $person ) );
		check_mkt07( 1 === $third['cancelled'], 'la compra posterior cancela el contacto' );
		$job = job_mkt07( $env, 1, 'asked_no_purchase', 'asked:q1' );
		check_mkt07( 'cancelled' === $job['status'] && 'commerce_changed' === $job['reason'], 'cancelado con su motivo' );
		$fourth = run_mkt07( $env, array( $person ) );
		check_mkt07( 0 === $fourth['scheduled'] && 0 === $fourth['cancelled'], 'un hecho ya atendido no vuelve a agendarse' );
	},
	// Hilo con asesora: no dispara; si la toma después, cancela.
	'assigned_thread'     => static function () use ( $monday ): void {
		$env  = env_mkt07( $monday + 3600 );
		$base = array(
			'last_inbound_at' => $monday,
			'asked'           => ask_mkt07( 'q2', $monday - 60 ),
		);
		$res  = run_mkt07( $env, array( person_mkt07( 2, $base + array( 'assigned' => true ) ) ) );
		check_mkt07( 0 === $res['scheduled'] && 1 === ( $res['skipped']['assigned'] ?? 0 ), 'con asesora no se agenda' );
		run_mkt07( $env, array( person_mkt07( 2, $base ) ) );
		check_mkt07( null !== job_mkt07( $env, 2, 'asked_no_purchase', 'asked:q2' ), 'sin asesora se agenda' );
		$res = run_mkt07( $env, array( person_mkt07( 2, $base + array( 'assigned' => true ) ) ) );
		$job = job_mkt07( $env, 2, 'asked_no_purchase', 'asked:q2' );
		check_mkt07( 1 === $res['cancelled'] && 'cancelled' === $job['status'] && 'attention_pending' === $job['reason'], 'si la toma una asesora, se cancela' );
	},
	// Reclamo abierto: ningún disparador.
	'open_issue'          => static function () use ( $monday ): void {
		$env    = env_mkt07( $monday + 3600 );
		$person = person_mkt07(
			3,
			array(
				'open_issue'      => true,
				'last_inbound_at' => $monday,
				'asked'           => ask_mkt07( 'q3', $monday - 60 ),
				'purchases'       => array( buy_mkt07( 5, $monday - 29 * 86400 ) ),
				'points'          => array(
					'balance'    => 500,
					'expires_at' => $monday + 10 * 86400,
				),
			)
		);
		$res    = run_mkt07( $env, array( $person ) );
		check_mkt07( 0 === $res['scheduled'] && array() === $env['store']->jobs( $env['scope'], array() )['items'], 'un hilo con reclamo no dispara nada' );
		$person['open_issue'] = false;
		$res                  = run_mkt07( $env, array( $person ) );
		check_mkt07( $res['scheduled'] >= 4, 'sin reclamo los hechos disparan: ' . $res['scheduled'] );
		$person['open_issue'] = true;
		$res                  = run_mkt07( $env, array( $person ) );
		check_mkt07( $res['cancelled'] >= 4, 'un reclamo nuevo cancela lo agendado' );
		check_mkt07( array() === $env['store']->jobs( $env['scope'], array( 'status' => 'scheduled' ) )['items'], 'no queda nada agendado' );
	},
	// Franja y horario de «no compró».
	'asked_window'        => static function (): void {
		$cases = array(
			'23:00 cae toda fuera de horario' => array( '2026-03-02 23:00', '2026-03-02 23:30', null ),
			'19:30 sale a las 15:30'          => array( '2026-03-02 19:30', '2026-03-02 20:00', '2026-03-03 15:30' ),
			'12:00 sale a las 9:00'           => array( '2026-03-02 12:00', '2026-03-02 12:30', '2026-03-03 09:00' ),
			'ya pasó la ventana'              => array( '2026-03-02 12:00', '2026-03-03 12:30', null ),
			'a las 21 h, ahora mismo'         => array( '2026-03-02 12:00', '2026-03-03 09:30', '2026-03-03 09:30' ),
		);
		foreach ( $cases as $label => $case ) {
			$inbound = bogota_mkt07( $case[0] );
			$env     = env_mkt07( bogota_mkt07( $case[1] ) );
			$res     = run_mkt07(
				$env,
				array(
					person_mkt07(
						4,
						array(
							'last_inbound_at' => $inbound,
							'asked'           => ask_mkt07( 'w', $inbound - 30 ),
						)
					),
				)
			);
			$job     = job_mkt07( $env, 4, 'asked_no_purchase', 'asked:w' );
			if ( null === $case[2] ) {
				check_mkt07( 0 === $res['scheduled'] && null === $job, 'no sale: ' . $label );
			} else {
				check_mkt07( 1 === $res['scheduled'] && null !== $job && $case[2] === local_mkt07( strtotime( $job['due_at'] ) ), 'sale a la hora esperada: ' . $label . ' → ' . ( $job['due_at'] ?? 'nada' ) );
			}
		}
	},
	// Compró hace N días.
	'bought_days_ago'     => static function () use ( $monday ): void {
		$env  = env_mkt07( $monday, array( new BoughtDaysAgo( 30 ) ) );
		$paid = $monday - 86400;
		$res  = run_mkt07( $env, array( person_mkt07( 5, array( 'purchases' => array( buy_mkt07( 10, $paid ) ) ) ) ) );
		$job  = job_mkt07( $env, 5, 'bought_days_ago', 'order:10' );
		check_mkt07( 1 === $res['scheduled'] && null !== $job && strtotime( $job['due_at'] ) >= $paid + 30 * 86400, 'agenda para N días después del pago' );
		$res = run_mkt07( $env, array( person_mkt07( 5, array( 'purchases' => array( buy_mkt07( 10, $paid ), buy_mkt07( 11, $monday - 60 ) ) ) ) ) );
		check_mkt07( 1 === $res['cancelled'] && 'cancelled' === job_mkt07( $env, 5, 'bought_days_ago', 'order:10' )['status'], 'una compra posterior cancela el pedido viejo' );
		check_mkt07( null !== job_mkt07( $env, 5, 'bought_days_ago', 'order:11' ), 'el pedido nuevo queda agendado' );
		$env = env_mkt07( $monday, array( new BoughtDaysAgo( 30 ) ) );
		$res = run_mkt07( $env, array( person_mkt07( 6, array( 'purchases' => array( buy_mkt07( 12, $monday - 45 * 86400 ) ) ) ) ) );
		check_mkt07( 0 === $res['scheduled'] && 1 === ( $res['skipped']['expired'] ?? 0 ), 'un hecho vencido hace más de 7 días no se contacta' );
	},
	// Inactividad.
	'inactive'            => static function () use ( $monday ): void {
		$env = env_mkt07( $monday, array( new Inactive( 90 ) ) );
		$res = run_mkt07( $env, array( person_mkt07( 7 ), person_mkt07( 8, array( 'purchases' => array( buy_mkt07( 20, $monday - 10 * 86400 ) ) ) ) ) );
		check_mkt07( 1 === $res['scheduled'] && null === job_mkt07( $env, 7, 'inactive', 'since:20' ), 'quien nunca compró no está inactiva' );
		$job = job_mkt07( $env, 8, 'inactive', 'since:20' );
		check_mkt07( null !== $job && strtotime( $job['due_at'] ) >= $monday + 80 * 86400, 'agenda a los 90 días de la última compra' );
		$res = run_mkt07( $env, array( person_mkt07( 8, array( 'purchases' => array( buy_mkt07( 20, $monday - 10 * 86400 ), buy_mkt07( 21, $monday - 60 ) ) ) ) ) );
		check_mkt07( 1 === $res['cancelled'] && 1 === $res['scheduled'], 'una compra nueva cancela la espera anterior y arma otra' );
		check_mkt07( 'cancelled' === job_mkt07( $env, 8, 'inactive', 'since:20' )['status'], 'la anterior quedó cancelada' );
	},
	// Primera compra.
	'first_purchase'      => static function () use ( $monday ): void {
		$env = env_mkt07( $monday, array( new FirstPurchase( 2 ) ) );
		$one = array( buy_mkt07( 30, $monday - 3600 ) );
		$res = run_mkt07( $env, array( person_mkt07( 9, array( 'purchases' => $one ) ) ) );
		$job = job_mkt07( $env, 9, 'first_purchase', 'first:30' );
		check_mkt07( 1 === $res['scheduled'] && null !== $job && strtotime( $job['due_at'] ) >= $monday - 3600 + 2 * 86400, 'agenda la bienvenida tras el pago' );
		$two = array_merge( $one, array( buy_mkt07( 31, $monday - 60 ) ) );
		$res = run_mkt07( $env, array( person_mkt07( 9, array( 'purchases' => $two ) ) ) );
		check_mkt07( 1 === $res['cancelled'] && 0 === $res['scheduled'], 'con una segunda compra ya no es primera: se cancela' );
		$res = run_mkt07( $env, array( person_mkt07( 10 ) ) );
		check_mkt07( 0 === $res['scheduled'], 'sin compras no hay primera compra' );
	},
	// Puntos por vencer.
	'points_expiring'     => static function () use ( $monday ): void {
		$env    = env_mkt07( $monday, array( new PointsExpiring( 14 ) ) );
		$expiry = $monday + 20 * 86400;
		$res    = run_mkt07(
			$env,
			array(
				person_mkt07(
					11,
					array(
						'points' => array(
							'balance'    => 300,
							'expires_at' => $expiry,
						),
					)
				),
			)
		);
		$job    = job_mkt07( $env, 11, 'points_expiring', 'points:' . $expiry );
		check_mkt07( 1 === $res['scheduled'] && null !== $job && strtotime( $job['due_at'] ) >= $expiry - 14 * 86400, 'avisa N días antes del vencimiento' );
		$res = run_mkt07(
			$env,
			array(
				person_mkt07(
					11,
					array(
						'points' => array(
							'balance'    => 0,
							'expires_at' => $expiry,
						),
					)
				),
			)
		);
		check_mkt07( 1 === $res['cancelled'], 'si canjeó todo, se cancela' );
		$res = run_mkt07(
			$env,
			array(
				person_mkt07(
					12,
					array(
						'points' => array(
							'balance'    => 300,
							'expires_at' => $monday - 60,
						),
					)
				),
				person_mkt07( 13 ),
			)
		);
		check_mkt07( 0 === $res['scheduled'] && 1 === ( $res['skipped']['expired'] ?? 0 ), 'puntos ya vencidos no se avisan' );
	},
	// Datos fuera de contrato y fallos.
	'bad_input'           => static function () use ( $monday ): void {
		$env = env_mkt07( $monday, array( new FirstPurchase( 2 ), new Mkt07Broken() ) );
		$ok  = person_mkt07( 14, array( 'purchases' => array( buy_mkt07( 40, $monday - 60 ) ) ) );
		$res = run_mkt07(
			$env,
			array(
				person_mkt07( 15, array( 'thread_id' => 'no-es-uuid' ) ),
				person_mkt07( 16, array( 'assigned' => 'no' ) ),
				person_mkt07( 17, array( 'purchases' => array( array( 'order_id' => '1', 'paid_at' => 5 ) ) ) ),
				'texto',
				$ok,
			)
		);
		check_mkt07( 4 === ( $res['skipped']['invalid_person'] ?? 0 ), 'personas inválidas se omiten una a una' );
		check_mkt07( 1 === $res['scheduled'] && 1 === ( $res['skipped']['trigger_error'] ?? 0 ), 'un disparador roto no frena a los demás' );
		throws_mkt07(
			static function () use ( $env ): void {
				( new EvaluateTriggers( $env['store'], $env['agenda'], $env['clock'], array(), static fn() => throw new RuntimeException( 'caída' ) ) )->evaluate( $env['scope'] );
			},
			OperationRejected::class,
			'unavailable',
			'una fuente caída no agenda nada'
		);
		throws_mkt07(
			static function () use ( $env ): void {
				( new EvaluateTriggers( $env['store'], $env['agenda'], $env['clock'], array(), static fn() => 'basura' ) )->evaluate( $env['scope'] );
			},
			OperationRejected::class,
			'unavailable',
			'una fuente fuera de contrato no agenda nada'
		);
		$scope            = $env['scope'];
		$scope['channel'] = 'instagram';
		throws_mkt07( static fn() => $env['ev']->evaluate( $scope ), OperationRejected::class, 'invalid_request', 'Instagram no admite contacto comercial' );
		throws_mkt07( static fn() => new EvaluateTriggers( $env['store'], $env['agenda'], $env['clock'], array( new Inactive( 9 ), new Inactive( 10 ) ), static fn() => array() ), InvalidArgumentException::class, 'invalid_triggers', 'tipos repetidos' );
		throws_mkt07( static fn() => new BoughtDaysAgo( 0 ), InvalidArgumentException::class, 'invalid_days', 'días fuera de rango' );
		throws_mkt07( static fn() => new Inactive( 731 ), InvalidArgumentException::class, 'invalid_days', 'inactividad fuera de rango' );
	},
	// Aislamiento y paso por la política de contacto al vencer.
	'scope_and_due'       => static function () use ( $monday ): void {
		$env    = env_mkt07( $monday, array( new FirstPurchase( 2 ) ) );
		$person = person_mkt07( 18, array( 'purchases' => array( buy_mkt07( 50, $monday - 3600 ) ) ) );
		run_mkt07( $env, array( $person ) );
		$other         = $env['scope'];
		$other['team'] = 2;
		check_mkt07( array() === $env['store']->jobs( $other, array() )['items'], 'otro equipo no ve los contactos' );
		$job = job_mkt07( $env, 18, 'first_purchase', 'first:50' );
		$env['clock']->set( new DateTimeImmutable( '@' . ( strtotime( $job['due_at'] ) + 60 ) ) );
		$env['store']->facts = array(
			'evidence_complete'  => true,
			'exclusions_checked' => true,
			'authorized'         => true,
			'consent_current'    => true,
			'withdrawn'          => false,
			'open_issue'         => false,
			'human_clear'        => true,
			'purchased'          => false,
			'stock_available'    => true,
			'contact_available'  => true,
			'channel_allowed'    => true,
			'template_allowed'   => true,
			'within_hours'       => true,
			'person_linked'      => true,
			'promotion_count_7d' => 0,
		);
		$due = $env['agenda']->due( $env['scope'], $job['id'] );
		check_mkt07( 'held' === $due['status'] && 'allowed' === $due['reason'], 'al vencer, la política de contacto lo deja pasar con permiso' );
		$env['store']->facts['withdrawn'] = true;
		$env['store']->rows               = array();
		$env['clock']->set( new DateTimeImmutable( '@' . $monday ) );
		run_mkt07( $env, array( $person ) );
		$env['clock']->set( new DateTimeImmutable( '@' . ( strtotime( $job['due_at'] ) + 60 ) ) );
		$due = $env['agenda']->due( $env['scope'], $job['id'] );
		check_mkt07( 'blocked' === $due['status'] && 'permission_missing' === $due['reason'], 'al vencer, una baja lo bloquea' );
	},
);

/**
 * Ejecuta los escenarios en el orden dado.
 *
 * @param array<string,callable> $all Escenarios.
 * @param list<string>           $order Nombres.
 */
function suite_mkt07( array $all, array $order ): void {
	foreach ( $order as $name ) {
		try {
			$all[ $name ]();
		} catch ( Throwable $error ) {
			throw new RuntimeException( $name . ': ' . $error->getMessage(), 0, $error );
		}
	}
}

$names = array_keys( $scenarios );
suite_mkt07( $scenarios, $names );
suite_mkt07( $scenarios, array_reverse( $names ) ); // Sin dependencia del orden.

if ( null !== $mutant ) {
	echo "MKT07 OK (mutante)\n";
	exit( 0 );
}

// ---------------------------------------------------------------------------
// La prueba se prueba: cada fallo inyectado debe romper esta suite en un proceso hijo.
// ---------------------------------------------------------------------------
$mutations = array(
	'el hecho ya agendado se ignora'            => array( 'Application/Outreach/EvaluateTriggers.php', '$found  = $this->store->find( $scope, $id );', '$found  = null;' ),
	'un reclamo no frena el disparo'            => array( 'Application/Outreach/EvaluateTriggers.php', '$live   = $hit[\'live\'] && ! $issue;', '$live   = $hit[\'live\'];' ),
	'no se cancela lo agendado'                 => array( 'Application/Outreach/EvaluateTriggers.php', 'array( \'scheduled\', \'held\', \'blocked\' ), true ) ) {', 'array( \'nunca\' ), true ) ) {' ),
	'se ignora que el hilo tenga asesora'       => array( 'Application/Outreach/Triggers/AskedNoPurchase.php', 'true === $person[\'assigned\']', 'false' ),
	'franja de 18 h en vez de 20 h'             => array( 'Application/Outreach/Triggers/AskedNoPurchase.php', 'FROM = 72000', 'FROM = 64800' ),
	'se ignora el horario permitido'            => array( 'Application/Outreach/Triggers/AskedNoPurchase.php', 'Campaign::window_start( max( $inbound + self::FROM, $now ) )', 'max( $inbound + self::FROM, $now )' ),
	'la compra posterior no cancela'            => array( 'Application/Outreach/Triggers/AskedNoPurchase.php', '$purchase[\'paid_at\'] >= $asked[\'at\']', '$purchase[\'paid_at\'] > $asked[\'at\'] + 999999' ),
	'la compra repetida no anula el viejo'      => array( 'Application/Outreach/Triggers/BoughtDaysAgo.php', '$purchase[\'paid_at\'] < $last', '$purchase[\'paid_at\'] < 0' ),
	'puntos sin saldo siguen vivos'             => array( 'Application/Outreach/Triggers/PointsExpiring.php', '$person[\'points\'][\'balance\'] < 1', 'false' ),
);
$tmp       = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mkt07-' . bin2hex( random_bytes( 6 ) );
$missed    = array();
try {
	foreach ( $mutations as $label => $mutation ) {
		list( $file, $search, $replace ) = $mutation;
		foreach ( $prod_list as $copy ) {
			$target = $tmp . '/' . $copy;
			if ( ! is_dir( dirname( $target ) ) ) {
				mkdir( dirname( $target ), 0700, true );
			}
			$code = (string) file_get_contents( $root . '/src/' . $copy );
			if ( $copy === $file ) {
				check_mkt07( 1 === substr_count( $code, $search ), 'la mutación «' . $label . '» no encuentra su objetivo una sola vez' );
				$code = str_replace( $search, $replace, $code );
			}
			file_put_contents( $target, $code );
		}
		$process = proc_open(
			array( PHP_BINARY, '-d', 'allow_url_fopen=0', __FILE__ ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			null,
			array( 'MKT07_SRC' => $tmp ) + getenv()
		);
		check_mkt07( is_resource( $process ), 'no se pudo lanzar el proceso hijo' );
		fclose( $pipes[0] );
		stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		if ( 0 === proc_close( $process ) ) {
			$missed[] = $label;
		}
	}
} finally {
	foreach ( $prod_list as $copy ) {
		if ( is_file( $tmp . '/' . $copy ) ) {
			unlink( $tmp . '/' . $copy );
		}
	}
	foreach ( array( '/Application/Outreach/Triggers', '/Application/Outreach', '/Application', '/Domain/Outreach', '/Domain', '' ) as $dir ) {
		if ( is_dir( $tmp . $dir ) ) {
			rmdir( $tmp . $dir );
		}
	}
}
check_mkt07( array() === $missed, 'fallos inyectados que la suite NO detectó: ' . implode( '; ', $missed ) );
check_mkt07( ! file_exists( $tmp ), 'quedaron residuos en ' . $tmp );
echo 'MKT07 OK (' . count( $names ) . ' escenarios en dos órdenes, ' . count( $mutations ) . " fallos inyectados detectados)\n";
