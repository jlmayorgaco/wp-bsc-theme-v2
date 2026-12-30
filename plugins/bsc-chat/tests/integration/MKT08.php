<?php
/**
 * MKT08: secuencias de dos pasos.
 *
 * Datos sintéticos y dobles en memoria (agenda, estado, hechos, reloj): sin MySQL, red ni archivos. Cada escenario arma su
 * entorno, así que el orden no importa: se ejecutan en orden normal y en inverso. Al final la prueba se prueba a sí misma: copia
 * los archivos de producción a un directorio temporal, les inyecta fallos uno a uno y comprueba que esta misma suite (en un
 * proceso hijo) los detecta; el directorio se borra siempre.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root      = dirname( __DIR__, 2 );
$mutant    = getenv( 'MKT08_SRC' );
$mutant    = is_string( $mutant ) && '' !== $mutant ? $mutant : null;
$prod_list = array(
	'Domain/Outreach/Sequence.php',
	'Application/Outreach/AdvanceSequence.php',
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
use BSC\Chat\Application\Outreach\AdvanceSequence;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Outreach\Sequence;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Tests\Fakes\FixedClock;

/** Agenda y estado de secuencias en memoria, con reversión conjunta y transacción anidable. */
final class Mkt08Store implements FollowupStore {
	/** @var array<string,array<string,mixed>> */
	public array $jobs = array();
	/** @var array<string,array<string,mixed>> */
	public array $states = array();
	/** @var array<string,mixed> */
	public array $facts = array();
	/** @var int */
	private int $depth = 0;

	public function transaction( callable $run ): mixed {
		$jobs   = $this->jobs;
		$states = $this->states;
		++$this->depth;
		try {
			return $run();
		} catch ( Throwable $error ) {
			if ( 1 === $this->depth ) {
				$this->jobs   = $jobs;
				$this->states = $states;
			}
			throw $error;
		} finally {
			--$this->depth;
		}
	}

	public static function key( array $scope ): string {
		return $scope['account'] . ':' . $scope['team'] . ':' . $scope['channel'] . ':';
	}

	public function find( array $scope, string $id ): ?array {
		return $this->jobs[ self::key( $scope ) . $id ] ?? null;
	}

	public function jobs( array $scope, array $query ): array {
		$items = array();
		foreach ( $this->jobs as $key => $row ) {
			if ( str_starts_with( $key, self::key( $scope ) ) && ( ! isset( $query['status'] ) || $query['status'] === $row['status'] ) ) {
				$items[] = $row;
			}
		}
		return array( 'items' => $items );
	}

	public function rules( array $scope ): array {
		unset( $scope );
		return array(
			'version'      => 1,
			'cart_enabled' => true,
		);
	}

	public function save_rules( array $scope, array $rules ): void {
		unset( $scope, $rules );
	}

	public function save_job( array $scope, array $job ): void {
		$this->jobs[ self::key( $scope ) . $job['id'] ] = $job;
	}

	public function by_key( array $scope, string $key ): ?array {
		foreach ( $this->jobs( $scope, array() )['items'] as $job ) {
			if ( $key === $job['command_key'] ) {
				return $job;
			}
		}
		return null;
	}

	public function evidence( array $scope, array $job ): array {
		unset( $scope, $job );
		return $this->facts;
	}
}

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $what Descripción.
 */
function check_mkt08( bool $ok, string $what ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'MKT08: ' . $what );
	}
}

/**
 * UUID sintético.
 *
 * @param int $n Número.
 */
function uuid_mkt08( int $n ): string {
	return sprintf( '00000000-0000-4000-8000-%012d', $n );
}

/**
 * Instante UTC de una hora local de Bogotá.
 *
 * @param string $local `Y-m-d H:i`.
 */
function bogota_mkt08( string $local ): int {
	return ( new DateTimeImmutable( $local, new DateTimeZone( 'America/Bogota' ) ) )->getTimestamp();
}

/**
 * Hora local de Bogotá de un instante.
 *
 * @param int $at Instante UTC.
 */
function local_mkt08( int $at ): string {
	return ( new DateTimeImmutable( '@' . $at ) )->setTimezone( new DateTimeZone( 'America/Bogota' ) )->format( 'Y-m-d H:i' );
}

/**
 * Entorno limpio. Por omisión, lunes 10:00 de Bogotá.
 *
 * @param string $now Hora local de Bogotá.
 * @param int    $wait Espera de la secuencia.
 * @return array<string,mixed>
 */
function env_mkt08( string $now = '2026-03-02 10:00', int $wait = Sequence::DEFAULT_WAIT ): array {
	$store  = new Mkt08Store();
	$clock  = new FixedClock( new DateTimeImmutable( '@' . bogota_mkt08( $now ) ) );
	$agenda = new ScheduleFollowup( $store, $clock, new ContactPolicy() );
	$box    = new ArrayObject(
		array(
			'purchased_at' => null,
			'replied_at'   => null,
			'opted_out'    => false,
			'open_issue'   => false,
		)
	);
	// Las claves `down` y `broken` simulan una fuente caída o fuera de contrato; no son hechos.
	$flow = new AdvanceSequence(
		$store,
		$clock,
		$agenda,
		new Sequence( $wait ),
		static function () use ( $box ) {
			if ( isset( $box['down'] ) ) {
				throw new RuntimeException( 'fuente caída' );
			}
			if ( isset( $box['broken'] ) ) {
				return $box['broken']['value'];
			}
			return $box->getArrayCopy();
		},
		static fn( array $scope, string $id ): ?array => $store->states[ Mkt08Store::key( $scope ) . $id ] ?? null,
		static function ( array $scope, array $state ) use ( $store ): void {
			$store->states[ Mkt08Store::key( $scope ) . $state['id'] ] = $state;
		}
	);
	$store->facts = array(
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
	return array(
		'store' => $store,
		'clock' => $clock,
		'box'   => $box,
		'flow'  => $flow,
		'id'    => uuid_mkt08( 1 ),
		'scope' => array(
			'account' => 1,
			'team'    => 1,
			'channel' => 'whatsapp',
		),
	);
}

/**
 * Abre la secuencia con el primer mensaje vencido ahora.
 *
 * @param array<string,mixed> $env Entorno.
 * @return array<string,mixed>
 */
function start_mkt08( array $env ): array {
	return $env['flow']->start(
		$env['scope'],
		array(
			'id'        => $env['id'],
			'thread_id' => uuid_mkt08( 2 ),
			'purpose'   => 'replenish',
			'due_at'    => gmdate( 'Y-m-d\\TH:i:s\\Z', $env['clock']->now()->getTimestamp() ),
		)
	);
}

/**
 * Avanza el reloj.
 *
 * @param array<string,mixed> $env Entorno.
 * @param int                 $seconds Segundos.
 */
function advance_mkt08( array $env, int $seconds ): void {
	$env['clock']->set( $env['clock']->now()->modify( '+' . $seconds . ' seconds' ) );
}

/**
 * Pide el siguiente mensaje.
 *
 * @param array<string,mixed> $env Entorno.
 * @return array{status:string,reason:string,step:int,job_id:string}
 */
function next_mkt08( array $env ): array {
	return $env['flow']->before_send( $env['scope'], $env['id'] );
}

/**
 * Pide el siguiente mensaje y, si sale, lo da por enviado.
 *
 * @param array<string,mixed> $env Entorno.
 * @return array{status:string,reason:string,step:int,job_id:string}
 */
function deliver_mkt08( array $env ): array {
	$out = next_mkt08( $env );
	if ( 'send' === $out['status'] ) {
		check_mkt08( 'recorded' === $env['flow']->finished( $env['scope'], $env['id'], 'sent' ), 'el envío se registra' );
	}
	return $out;
}

/**
 * Estado guardado de la secuencia.
 *
 * @param array<string,mixed> $env Entorno.
 * @return array<string,mixed>
 */
function state_mkt08( array $env ): array {
	return $env['store']->states[ Mkt08Store::key( $env['scope'] ) . $env['id'] ];
}

/**
 * Trabajo de agenda de un paso.
 *
 * @param array<string,mixed> $env Entorno.
 * @param int                 $step Paso.
 * @return array<string,mixed>|null
 */
function job_mkt08( array $env, int $step ): ?array {
	return $env['store']->find( $env['scope'], AdvanceSequence::job_id( $env['id'], $step ) );
}

/**
 * Cantidad de trabajos en la agenda.
 *
 * @param array<string,mixed> $env Entorno.
 */
function count_mkt08( array $env ): int {
	return count( $env['store']->jobs( $env['scope'], array() )['items'] );
}

$scenarios = array(
	'sin respuesta: el segundo sale tras la espera y no hay tercero' => static function (): void {
		$env = env_mkt08();
		start_mkt08( $env );
		$first = next_mkt08( $env );
		check_mkt08( 'send' === $first['status'] && 1 === $first['step'], 'el primero sale' );
		check_mkt08( 'in_flight' === next_mkt08( $env )['status'], 'con un envío sin cerrar no sale otro' );
		check_mkt08( 'recorded' === $env['flow']->finished( $env['scope'], $env['id'], 'sent' ), 'el primero se registra' );
		check_mkt08( 'not_held' === $env['flow']->finished( $env['scope'], $env['id'], 'sent' ), 'no se cuenta dos veces' );
		$sent_at = $env['clock']->now()->getTimestamp();
		$second  = job_mkt08( $env, 2 );
		check_mkt08( null !== $second && strtotime( $second['due_at'] ) === $sent_at + Sequence::DEFAULT_WAIT, 'el segundo queda agendado tras la espera' );
		check_mkt08( 'wait' === next_mkt08( $env )['status'], 'antes de la espera no sale' );
		advance_mkt08( $env, Sequence::DEFAULT_WAIT - 1 );
		check_mkt08( 'wait' === next_mkt08( $env )['status'], 'un segundo antes, tampoco' );
		advance_mkt08( $env, 1 );
		$out = next_mkt08( $env );
		check_mkt08( 'send' === $out['status'] && 2 === $out['step'], 'pasada la espera, sale el segundo' );
		check_mkt08( 'recorded' === $env['flow']->finished( $env['scope'], $env['id'], 'sent' ), 'el segundo se registra' );
		check_mkt08( 'done' === state_mkt08( $env )['status'] && 2 === state_mkt08( $env )['sent'], 'la secuencia termina con dos mensajes' );
		for ( $i = 0; $i < 5; ++$i ) {
			advance_mkt08( $env, 10 * 86400 );
			check_mkt08( 'done' === next_mkt08( $env )['status'], 'nunca un tercero' );
		}
		check_mkt08( 'not_held' === $env['flow']->finished( $env['scope'], $env['id'], 'sent' ), 'no hay nada que cerrar' );
		check_mkt08( 2 === count_mkt08( $env ), 'solo dos trabajos en la agenda' );
	},
	'una respuesta entre ambos cancela el segundo' => static function (): void {
		$env = env_mkt08();
		start_mkt08( $env );
		deliver_mkt08( $env );
		advance_mkt08( $env, 86400 );
		$env['box']['replied_at'] = $env['clock']->now()->getTimestamp();
		advance_mkt08( $env, 2 * 86400 );
		$out = next_mkt08( $env );
		check_mkt08( 'stopped' === $out['status'] && 'replied' === $out['reason'], 'la respuesta lo detiene' );
		check_mkt08( 'cancelled' === job_mkt08( $env, 2 )['status'], 'el trabajo del segundo queda cancelado' );
		check_mkt08( 'stopped' === state_mkt08( $env )['status'] && 1 === state_mkt08( $env )['sent'], 'solo salió uno' );
		check_mkt08( 'stopped' === next_mkt08( $env )['status'], 'sigue detenida' );
		$env['box']['replied_at'] = null;
		check_mkt08( 'stopped' === next_mkt08( $env )['status'], 'aunque el hecho desaparezca, no se reanuda' );
	},
	'parada inmediata por aviso externo, sin esperar al vencimiento' => static function (): void {
		$env = env_mkt08();
		start_mkt08( $env );
		deliver_mkt08( $env );
		$state = $env['flow']->stop( $env['scope'], $env['id'], 'replied' );
		check_mkt08( 'stopped' === $state['status'] && 'cancelled' === job_mkt08( $env, 2 )['status'], 'stop cancela el segundo ya' );
		check_mkt08( 'stopped' === $env['flow']->stop( $env['scope'], $env['id'], 'purchased' )['status'] && 'replied' === state_mkt08( $env )['stop_reason'], 'el primer motivo se conserva' );
		check_mkt08( null === $env['flow']->stop( $env['scope'], uuid_mkt08( 99 ), 'replied' ), 'secuencia inexistente' );
		$threw = false;
		try {
			$env['flow']->stop( $env['scope'], $env['id'], 'cansancio' );
		} catch ( OperationRejected ) {
			$threw = true;
		}
		check_mkt08( $threw, 'motivo desconocido' );
		$env = env_mkt08();
		start_mkt08( $env );
		$env['flow']->stop( $env['scope'], $env['id'], 'opted_out' );
		check_mkt08( 'cancelled' === job_mkt08( $env, 1 )['status'] && 'permission_missing' === job_mkt08( $env, 1 )['reason'], 'baja antes del primero: queda cancelado' );
		check_mkt08( 'stopped' === next_mkt08( $env )['status'], 'no sale ninguno' );
	},
	'compra, baja y reclamo detienen; lo anterior al inicio no cuenta' => static function (): void {
		foreach ( array(
			'purchased_at' => 'purchased',
			'opted_out'    => 'opted_out',
			'open_issue'   => 'open_issue',
		) as $fact => $reason ) {
			$env = env_mkt08();
			start_mkt08( $env );
			deliver_mkt08( $env );
			advance_mkt08( $env, 3 * 86400 );
			$env['box'][ $fact ] = 'purchased_at' === $fact ? $env['clock']->now()->getTimestamp() - 60 : true;
			$out                 = next_mkt08( $env );
			check_mkt08( 'stopped' === $out['status'] && $reason === $out['reason'], 'el segundo se detiene por ' . $reason );
			check_mkt08( 'cancelled' === job_mkt08( $env, 2 )['status'], 'trabajo cancelado por ' . $reason );
		}
		$env                        = env_mkt08();
		$env['box']['purchased_at'] = $env['clock']->now()->getTimestamp() - 86400;
		$env['box']['replied_at']   = $env['clock']->now()->getTimestamp() - 3600;
		start_mkt08( $env );
		check_mkt08( 'send' === next_mkt08( $env )['status'], 'compra y respuesta anteriores al inicio no frenan el primero' );
		$env['flow']->finished( $env['scope'], $env['id'], 'sent' );
		advance_mkt08( $env, 3 * 86400 );
		check_mkt08( 'send' === next_mkt08( $env )['status'], 'ni el segundo' );
		$env = env_mkt08();
		start_mkt08( $env );
		advance_mkt08( $env, 60 );
		$env['box']['purchased_at'] = $env['clock']->now()->getTimestamp();
		check_mkt08( 'purchased' === next_mkt08( $env )['reason'], 'comprar antes del primero lo detiene' );
		check_mkt08( null === state_mkt08( $env )['first_sent_at'], 'sin primer envío' );
	},
	'la política de contacto al vencer corta la secuencia' => static function (): void {
		$env = env_mkt08();
		start_mkt08( $env );
		deliver_mkt08( $env );
		advance_mkt08( $env, 3 * 86400 );
		$env['store']->facts['withdrawn'] = true;
		$out                              = next_mkt08( $env );
		check_mkt08( 'stopped' === $out['status'] && 'opted_out' === $out['reason'], 'la agenda bloquea por permiso y la secuencia termina' );
		$env['store']->facts['withdrawn'] = false;
		check_mkt08( 'stopped' === next_mkt08( $env )['status'], 'no hay reintentos tras un bloqueo' );
		$env = env_mkt08();
		start_mkt08( $env );
		$env['store']->facts['promotion_count_7d'] = 1;
		$out                                       = next_mkt08( $env );
		check_mkt08( 'stopped' === $out['status'] && 'blocked' === $out['reason'], 'tope semanal: no sale y no hay segundo' );
		check_mkt08( 0 === state_mkt08( $env )['sent'], 'nada salió' );
	},
	'envío fallido se reintenta; ambiguo cuenta como enviado' => static function (): void {
		$env = env_mkt08();
		start_mkt08( $env );
		check_mkt08( 'send' === next_mkt08( $env )['status'], 'sale' );
		check_mkt08( 'released' === $env['flow']->finished( $env['scope'], $env['id'], 'failed' ), 'fallo inequívoco devuelve la reserva' );
		check_mkt08( 0 === state_mkt08( $env )['sent'] && null === job_mkt08( $env, 2 ), 'nada contado ni segundo agendado' );
		check_mkt08( 'send' === next_mkt08( $env )['status'], 'se reintenta el mismo mensaje' );
		check_mkt08( 'recorded' === $env['flow']->finished( $env['scope'], $env['id'], 'ambiguous' ), 'ambiguo se registra' );
		check_mkt08( 1 === state_mkt08( $env )['sent'] && null !== job_mkt08( $env, 2 ), 'cuenta como enviado' );
		check_mkt08( 'wait' === next_mkt08( $env )['status'], 'no se repite el primero' );
		check_mkt08( 'not_held' === $env['flow']->finished( $env['scope'], $env['id'], 'bogus' ), 'resultado desconocido' );
	},
	'fuente de hechos caída o fuera de contrato: ni se envía ni se detiene' => static function (): void {
		$env = env_mkt08();
		start_mkt08( $env );
		$env['box']['down'] = true;
		check_mkt08( 'error' === next_mkt08( $env )['status'], 'fuente caída' );
		unset( $env['box']['down'] );
		$bad_facts = array(
			null,
			array(),
			array( 'opted_out' => 'no' ),
			array(
				'purchased_at' => 'ayer',
				'replied_at'   => null,
				'opted_out'    => false,
				'open_issue'   => false,
			),
			array(
				'purchased_at' => null,
				'replied_at'   => 0,
				'opted_out'    => false,
				'open_issue'   => false,
			),
		);
		foreach ( $bad_facts as $bad ) {
			$env['box']['broken'] = array( 'value' => $bad );
			check_mkt08( 'error' === next_mkt08( $env )['status'], 'hechos inválidos: ' . json_encode( $bad ) );
		}
		unset( $env['box']['broken'] );
		check_mkt08( 'active' === state_mkt08( $env )['status'] && 0 === state_mkt08( $env )['reserved'], 'nada cambió' );
		check_mkt08( 'send' === next_mkt08( $env )['status'], 'al volver la fuente, sale' );
	},
	'el segundo respeta el horario de contacto' => static function (): void {
		$env = env_mkt08( '2026-03-02 18:30' );
		start_mkt08( $env );
		deliver_mkt08( $env );
		check_mkt08( '2026-03-05 18:30' === local_mkt08( strtotime( job_mkt08( $env, 2 )['due_at'] ) ), 'dentro del horario se respeta la espera exacta' );
		$env = env_mkt08( '2026-03-02 18:30', 86400 + 3 * 3600 );
		start_mkt08( $env );
		deliver_mkt08( $env );
		check_mkt08( '2026-03-04 09:00' === local_mkt08( strtotime( job_mkt08( $env, 2 )['due_at'] ) ), 'una espera que cae a las 21:30 sale a las 9:00 del día siguiente' );
		advance_mkt08( $env, 86400 + 3 * 3600 );
		check_mkt08( 'wait' === next_mkt08( $env )['status'], 'a las 21:30 todavía no' );
		$env['clock']->set( new DateTimeImmutable( '@' . bogota_mkt08( '2026-03-04 09:00' ) ) );
		check_mkt08( 'send' === next_mkt08( $env )['status'], 'a las 9:00 sale' );
	},
	'si se pierde el trabajo del segundo, se repara sin duplicar' => static function (): void {
		$env = env_mkt08();
		start_mkt08( $env );
		deliver_mkt08( $env );
		unset( $env['store']->jobs[ Mkt08Store::key( $env['scope'] ) . AdvanceSequence::job_id( $env['id'], 2 ) ] );
		check_mkt08( 'wait' === next_mkt08( $env )['status'] && null !== job_mkt08( $env, 2 ), 'before_send lo vuelve a agendar' );
		$count = count_mkt08( $env );
		next_mkt08( $env );
		check_mkt08( count_mkt08( $env ) === $count, 'sin duplicados' );
		advance_mkt08( $env, 3 * 86400 );
		check_mkt08( 'send' === next_mkt08( $env )['status'], 'y sale a su hora' );
	},
	'entradas inválidas, inicio repetido, conflicto y aislamiento' => static function (): void {
		$env = env_mkt08();
		$ok  = array(
			'id'        => $env['id'],
			'thread_id' => uuid_mkt08( 2 ),
			'purpose'   => 'replenish',
			'due_at'    => '2026-03-02T15:00:00Z',
		);
		foreach ( array(
			array( 'id' => 'x' ),
			array( 'thread_id' => null ),
			array( 'purpose' => 'payment' ),
			array( 'purpose' => 'shipping' ),
			array( 'due_at' => 'mañana' ),
		) as $bad ) {
			$threw = false;
			try {
				$env['flow']->start( $env['scope'], $bad + $ok );
			} catch ( OperationRejected ) {
				$threw = true;
			}
			check_mkt08( $threw, 'inicio inválido: ' . json_encode( $bad ) );
		}
		check_mkt08( array() === $env['store']->jobs && array() === $env['store']->states, 'nada quedó guardado' );
		$first = $env['flow']->start( $env['scope'], $ok );
		check_mkt08( $first === $env['flow']->start( $env['scope'], $ok ) && 1 === count( $env['store']->jobs ), 'iniciar dos veces no duplica' );
		$threw = false;
		try {
			$env['flow']->start( $env['scope'], array( 'thread_id' => uuid_mkt08( 3 ) ) + $ok );
		} catch ( OperationRejected $e ) {
			$threw = 'conflict' === $e->reason;
		}
		check_mkt08( $threw, 'misma secuencia con otro hilo: conflicto' );
		$other         = $env['scope'];
		$other['team'] = 2;
		check_mkt08( 'none' === $env['flow']->before_send( $other, $env['id'] )['status'], 'otro equipo no la ve' );
		$threw = false;
		try {
			new Sequence( 3600 );
		} catch ( InvalidArgumentException ) {
			$threw = true;
		}
		check_mkt08( $threw, 'una espera menor a 24 h no vale' );
		check_mkt08( false === Sequence::may_send( 2 ) && true === Sequence::may_send( 1 ), 'tope de dos' );
	},
);

/**
 * Ejecuta los escenarios en un orden.
 *
 * @param array<string,callable> $all Escenarios.
 * @param list<string>           $order Nombres.
 */
function suite_mkt08( array $all, array $order ): void {
	foreach ( $order as $name ) {
		try {
			$all[ $name ]();
		} catch ( Throwable $error ) {
			throw new RuntimeException( $name . ': ' . $error->getMessage(), 0, $error );
		}
	}
}

$names = array_keys( $scenarios );
suite_mkt08( $scenarios, $names );
suite_mkt08( $scenarios, array_reverse( $names ) ); // Sin dependencia del orden.

if ( null !== $mutant ) {
	echo "MKT08 OK (mutante)\n";
	exit( 0 );
}

// La prueba se prueba: cada fallo inyectado debe romper esta suite en un proceso hijo.
$mutations = array(
	'cabe un tercer mensaje'                => array( 'Domain/Outreach/Sequence.php', '$sent < self::MAX_MESSAGES', '$sent < 3' ),
	'la respuesta no detiene'               => array( 'Domain/Outreach/Sequence.php', "null !== \$facts['replied_at'] && \$facts['replied_at'] > \$since => 'replied',", "false => 'replied'," ),
	'la compra no detiene'                  => array( 'Domain/Outreach/Sequence.php', "null !== \$facts['purchased_at'] && \$facts['purchased_at'] > \$since => 'purchased',", "false => 'purchased'," ),
	'la baja no detiene'                    => array( 'Domain/Outreach/Sequence.php', "true === \$facts['opted_out'] => 'opted_out',", "false => 'opted_out'," ),
	'el reclamo no detiene'                 => array( 'Domain/Outreach/Sequence.php', "true === \$facts['open_issue'] => 'open_issue',", "false => 'open_issue'," ),
	'lo anterior al inicio también detiene' => array( 'Domain/Outreach/Sequence.php', "\$facts['replied_at'] > \$since", "\$facts['replied_at'] > 0" ),
	'no hay espera entre ambos'             => array( 'Domain/Outreach/Sequence.php', 'return $first_sent_at + $this->wait;', 'return $first_sent_at;' ),
	'el segundo ignora el horario'          => array( 'Application/Outreach/AdvanceSequence.php', 'Campaign::window_start( $this->sequence->second_due( $state[\'first_sent_at\'] ) )', '$this->sequence->second_due( $state[\'first_sent_at\'] )' ),
	'detener no cancela el trabajo'         => array( 'Application/Outreach/AdvanceSequence.php', "if ( null === \$job || ! in_array( \$job['status'] ?? null, array( 'scheduled', 'held', 'blocked' ), true ) ) {", 'if ( true ) {' ),
	'el envío no queda reservado'           => array( 'Application/Outreach/AdvanceSequence.php', "\$state['reserved'] = \$step;", "\$state['reserved'] = 0;" ),
	'el envío ambiguo se repite'            => array( 'Application/Outreach/AdvanceSequence.php', "array( 'failed', 'aborted' ), true ) ) {", "array( 'failed', 'aborted', 'ambiguous' ), true ) ) {" ),
	'no se repara el segundo perdido'       => array( 'Application/Outreach/AdvanceSequence.php', 'if ( 2 === $step ) {', 'if ( false ) {' ),
	'un bloqueo de la agenda no termina'    => array( 'Application/Outreach/AdvanceSequence.php', "if ( 'blocked' === \$job['status'] ) {", 'if ( false ) {' ),
);
$tmp       = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mkt08-' . bin2hex( random_bytes( 6 ) );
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
				check_mkt08( 1 === substr_count( $code, $search ), 'la mutación «' . $label . '» no encuentra su objetivo una sola vez' );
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
			array( 'MKT08_SRC' => $tmp ) + getenv()
		);
		check_mkt08( is_resource( $process ), 'no se pudo lanzar el proceso hijo' );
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
	foreach ( array( '/Application/Outreach', '/Application', '/Domain/Outreach', '/Domain', '' ) as $dir ) {
		if ( is_dir( $tmp . $dir ) ) {
			rmdir( $tmp . $dir );
		}
	}
}
check_mkt08( array() === $missed, 'fallos inyectados que la suite NO detectó: ' . implode( '; ', $missed ) );
check_mkt08( ! file_exists( $tmp ), 'quedaron residuos en ' . $tmp );
echo 'MKT08 OK (' . count( $names ) . ' escenarios en dos órdenes, ' . count( $mutations ) . " fallos inyectados detectados)\n";
