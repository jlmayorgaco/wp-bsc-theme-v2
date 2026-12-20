<?php
/**
 * Equipo, horarios y asignación (ADM11).
 *
 * Reglas del turno y del reparto con almacenes en memoria, descriptores de ruta y pantalla, contrato y
 * migración 010. Con la base desechable configurada, además instala la migración dos veces en MySQL real
 * y ejercita TeamStore sobre ella.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\AutoAssign;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\Shift;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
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

/**
 * Verifica una condición.
 *
 * @param bool   $ok Condición esperada.
 * @param string $message Diagnóstico.
 * @throws RuntimeException Si falla.
 */
function adm11_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Espera un rechazo de negocio con un motivo exacto.
 *
 * @param callable $call Operación.
 * @param string   $reason Motivo esperado.
 */
function adm11_reject( callable $call, string $reason ): void {
	try {
		$call();
	} catch ( OperationRejected $error ) {
		adm11_check( $reason === $error->reason, "Motivo inesperado: {$error->reason}, se esperaba {$reason}" );
		return;
	}
	throw new RuntimeException( "Se esperaba rechazo {$reason}" );
}

const ADM11_TEAM = 7;
const ADM11_T1   = '00000000-0000-4000-8000-000000000001';
const ADM11_T2   = '00000000-0000-4000-8000-000000000002';
const ADM11_T3   = '00000000-0000-4000-8000-000000000003';
const ADM11_T4   = '00000000-0000-4000-8000-000000000004';

/** Hilos en memoria con la escritura condicional por versión del almacén real. */
final class Adm11Threads implements ConversationStore {
	/** @var array<string,Conversation> */
	public array $threads = array();
	/** @var array<string,string> */
	public array $channels = array();
	/** Si se define, se ejecuta una vez justo antes de leer un hilo: simula a otra persona que lo toma. */
	public ?Closure $before_get = null;

	public function identity( Identity $identity ): Identity {
		throw new LogicException();
	}
	public function thread( string $identity_id, int $team_id ): Conversation {
		throw new LogicException();
	}
	public function get( string $id, int $team_id ): ?Conversation {
		if ( null !== $this->before_get ) {
			$hook             = $this->before_get;
			$this->before_get = null;
			$hook( $this );
		}
		$found = $this->threads[ $id ] ?? null;
		return null !== $found && $found->team_id === $team_id ? $found : null;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$current = $this->threads[ $thread->id ] ?? null;
		if ( null === $current || $current->version !== $expected ) {
			throw new DomainException( 'stale_thread' );
		}
		$this->threads[ $thread->id ] = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		throw new LogicException();
	}
	public function messages( string $id, int $team_id, int $after ): array {
		return array();
	}
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}
	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}

	/** Agrega una espera. */
	public function wait( string $id, int $seconds_ago, string $channel, DateTimeImmutable $now ): void {
		$base                  = new Conversation( $id, 'identity-' . $id, ADM11_TEAM );
		$this->threads[ $id ]  = $base->request_human( 'needs_human', $now->modify( '-' . $seconds_ago . ' seconds' ) );
		$this->channels[ $id ] = $channel;
	}
}

/** Transacción con instantánea: ante un error devuelve hilos y avisos al estado anterior. */
final class Adm11Work implements UnitOfWork {
	public function __construct( private Adm11Threads $threads, private Adm11Memory $memory ) {}
	public function run_or_join( callable $operation ): mixed {
		return $this->run( $operation );
	}
	public function run( callable $operation ): mixed {
		$threads = $this->threads->threads;
		$alerts  = $this->memory->alerts;
		try {
			return $operation();
		} catch ( Throwable $error ) {
			$this->threads->threads = $threads;
			$this->memory->alerts   = $alerts;
			throw $error;
		}
	}
}

/** Lo que guardarían TeamStore y el aviso a supervisión. */
final class Adm11Memory {
	/** @var list<Shift> */
	public array $shifts = array();
	public bool $auto_assign = true;
	public int $max_wait = 600;
	/** @var array<int,int> */
	public array $loads = array();
	/** @var array<string,true> */
	public array $alerts = array();
	/** @var list<array{thread:string,waited:int}> */
	public array $notices = array();
	public bool $fail_notice = false;
	/** @var list<string> Canales que nadie atiende. */
	public array $unserved = array();
	/** @var array<int,string> */
	public array $people = array(
		21 => 'Ana',
		22 => 'Bruno',
		23 => 'Carla',
		24 => 'Diego',
	);

	/** Construye el servicio con las dependencias de ensayo. */
	public function service( Adm11Threads $threads, FixedClock $clock ): AutoAssign {
		return new AutoAssign(
			$clock,
			$threads,
			new Adm11Work( $threads, $this ),
			fn( int $team ): array => ADM11_TEAM === $team ? $this->shifts : array(),
			fn( int $team ): array => array(
				'auto_assign' => $this->auto_assign,
				'max_wait'    => $this->max_wait,
			),
			function ( int $team, int $limit ) use ( $threads ): array {
				$rows = array();
				foreach ( $threads->threads as $thread ) {
					if ( $thread->team_id === $team && ConversationState::Waiting === $thread->state && null === $thread->owner_id ) {
						$rows[] = array(
							'id'      => $thread->id,
							'since'   => $thread->waiting_since->getTimestamp(),
							'channel' => $threads->channels[ $thread->id ],
						);
					}
				}
				usort( $rows, static fn( array $a, array $b ): int => array( $a['since'], $a['id'] ) <=> array( $b['since'], $b['id'] ) );
				return array_slice( $rows, 0, $limit );
			},
			function ( int $team ) use ( $threads ): array {
				$loads = $this->loads;
				foreach ( $threads->threads as $thread ) {
					if ( ConversationState::Human === $thread->state && null !== $thread->owner_id ) {
						$loads[ $thread->owner_id ] = ( $loads[ $thread->owner_id ] ?? 0 ) + 1;
					}
				}
				return $loads;
			},
			fn( int $agent, int $team, string $channel ): bool => ! in_array( $channel . ':' . $agent, $this->unserved, true ),
			function ( string $thread, int $team, int $since, int $now ): bool {
				$key = $thread . ':' . $since;
				if ( isset( $this->alerts[ $key ] ) ) {
					return false;
				}
				$this->alerts[ $key ] = true;
				return true;
			},
			function ( int $team, string $thread, int $waited ): void {
				if ( $this->fail_notice ) {
					throw new RuntimeException( 'notice_failed' );
				}
				$this->notices[] = array(
					'thread' => $thread,
					'waited' => $waited,
				);
			},
			function ( int $team, Shift $shift, int $actor, int $now ): void {
				$this->shifts = array_values( array_filter( $this->shifts, static fn( Shift $s ): bool => $s->user_id !== $shift->user_id ) );
				$this->shifts[] = $shift;
			},
			function ( int $team, bool $auto, int $max, int $actor, int $now ): void {
				$this->auto_assign = $auto;
				$this->max_wait    = $max;
			},
			fn( int $team ): array => array_map(
				static fn( int $id, string $name ): array => array(
					'user_id' => $id,
					'name'    => $name,
				),
				array_keys( $this->people ),
				array_values( $this->people )
			)
		);
	}
}

/** Adaptador CLI de la conexión real, con la parte de wpdb que usa TeamStore. */
final class Adm11Connection {
	public string $last_error = '';

	/**
	 * @param mysqli $connection Conexión aislada.
	 * @param string $prefix Prefijo exclusivo.
	 */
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
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r );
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

/** Decorador del historial real: tras leer un hilo, otra conexión puede tomarlo a mano. */
final class Adm11Racing implements ConversationStore {
	public ?Closure $after_get = null;

	public function __construct( private ConversationStore $inner ) {}
	public function identity( Identity $identity ): Identity {
		return $this->inner->identity( $identity );
	}
	public function thread( string $identity_id, int $team_id ): Conversation {
		return $this->inner->thread( $identity_id, $team_id );
	}
	public function get( string $id, int $team_id ): ?Conversation {
		$found = $this->inner->get( $id, $team_id );
		if ( null !== $this->after_get && ( $this->after_get )( $id ) ) {
			$this->after_get = null;
		}
		return $found;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->inner->save( $thread, $expected, $actor_id );
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		return $this->inner->append( $id, $team_id, $message, $expected );
	}
	public function messages( string $id, int $team_id, int $after ): array {
		return $this->inner->messages( $id, $team_id, $after );
	}
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {
		$this->inner->mark_read( $id, $team_id, $agent_id, $sequence );
	}
	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return $this->inner->read_position( $id, $team_id, $agent_id );
	}
}

/** Horario de la semana de ensayo. @return list<Shift> */
function adm11_shifts(): array {
	return array(
		Shift::from_strings( 21, 'America/Bogota', array( '1 09:00-13:00', '1 14:00-18:00' ), true ),
		Shift::from_strings( 22, 'America/Bogota', array( '1 08:00-17:00' ), true ),
		Shift::from_strings( 23, 'America/Bogota', array( '1 00:00-24:00' ), false ),
		Shift::from_strings( 24, 'America/Bogota', array( '2 09:00-17:00' ), true ),
	);
}

/** Lunes 12 de enero de 2026, 09:00 en Bogotá (14:00 UTC). */
function adm11_monday_nine(): DateTimeImmutable {
	return new DateTimeImmutable( '2026-01-12T14:00:00Z' );
}

/**
 * El turno: límites, zona horaria, disponibilidad y validación.
 */
function adm11_shift_rules(): void {
	$ana = Shift::from_strings( 21, 'America/Bogota', array( '1 09:00-13:00', '1 14:00-18:00' ), true );
	adm11_check( $ana->on_duty( new DateTimeImmutable( '2026-01-12T14:00:00Z' ) ), 'El inicio del tramo está en turno (09:00 Bogotá = 14:00 UTC).' );
	adm11_check( ! $ana->on_duty( new DateTimeImmutable( '2026-01-12T13:59:59Z' ) ), 'Un segundo antes no.' );
	adm11_check( $ana->on_duty( new DateTimeImmutable( '2026-01-12T17:59:59Z' ) ), 'Un segundo antes del fin sí.' );
	adm11_check( ! $ana->on_duty( new DateTimeImmutable( '2026-01-12T18:00:00Z' ) ), 'El fin del tramo no está en turno.' );
	adm11_check( ! $ana->on_duty( new DateTimeImmutable( '2026-01-12T18:30:00Z' ) ), 'El hueco del almuerzo no está en turno.' );
	adm11_check( ! $ana->on_duty( new DateTimeImmutable( '2026-01-13T14:00:00Z' ) ), 'El martes no hay tramo.' );
	adm11_check( ! Shift::from_strings( 21, 'America/Bogota', array( '1 09:00-13:00' ), false )->on_duty( adm11_monday_nine() ), 'Sin disponibilidad nadie está en turno.' );
	adm11_check( array( '1 09:00-13:00', '1 14:00-18:00' ) === Shift::from_strings( 21, 'UTC', array( '1 14:00-18:00', '1 09:00-13:00' ), true )->window_strings(), 'Los tramos se devuelven ordenados.' );
	adm11_check( 'America/Bogota' === Shift::from_strings( 5, 'America/Bogota', array(), true )->timezone, 'Un identificador IANA se acepta.' );
	$utc = Shift::from_strings( 5, 'UTC', array( '7 00:00-24:00' ), true );
	adm11_check( $utc->on_duty( new DateTimeImmutable( '2026-01-18T23:59:59Z' ) ), 'El día completo llega hasta las 24:00.' );

	foreach ( array( array( '1 13:00-09:00' ), array( '1 09:00-09:00' ), array( '8 09:00-10:00' ), array( '0 09:00-10:00' ), array( '1 9:00-10:00' ), array( '1 09:00-25:00' ), array( '1 09:60-10:00' ), array( 'x' ), array( '1 09:00-12:00', '1 11:00-14:00' ) ) as $bad ) {
		try {
			Shift::from_strings( 5, 'UTC', $bad, true );
		} catch ( InvalidArgumentException $error ) {
			continue;
		}
		throw new RuntimeException( 'Se esperaba rechazar el tramo ' . implode( ',', $bad ) );
	}
	foreach ( array( 'Marte/Olympus', '', 'UTC+5; DROP', 'EST', 'est', 'GMT+5' ) as $zone ) {
		try {
			Shift::from_strings( 5, $zone, array(), true );
		} catch ( InvalidArgumentException $error ) {
			continue;
		}
		throw new RuntimeException( "Se esperaba rechazar la zona {$zone}" );
	}
	try {
		Shift::from_strings( 5, 'UTC', array_fill( 0, Shift::MAX_WINDOWS + 1, '1 09:00-10:00' ), true );
		throw new RuntimeException( 'Se esperaba rechazar demasiados tramos.' );
	} catch ( InvalidArgumentException $error ) {
		adm11_check( true, 'ok' );
	}
	try {
		Shift::from_strings( 0, 'UTC', array(), true );
		throw new RuntimeException( 'Se esperaba rechazar la persona 0.' );
	} catch ( InvalidArgumentException $error ) {
		adm11_check( true, 'ok' );
	}
}

/**
 * Criterio 1 y adversos del reparto.
 */
function adm11_distribution(): void {
	$now = adm11_monday_nine();

	// Criterio 1: dos asesoras en turno, dos esperas, una cada una. Carla no está disponible, Diego no tiene turno hoy.
	$clock   = new FixedClock( $now );
	$threads = new Adm11Threads();
	$memory  = new Adm11Memory();
	$memory->shifts = adm11_shifts();
	$threads->wait( ADM11_T1, 300, 'whatsapp', $now );
	$threads->wait( ADM11_T2, 120, 'whatsapp', $now );
	$service = $memory->service( $threads, $clock );
	$first   = $service->distribute( ADM11_TEAM );
	$owners  = array( ADM11_T1 => $threads->threads[ ADM11_T1 ]->owner_id, ADM11_T2 => $threads->threads[ ADM11_T2 ]->owner_id );
	adm11_check( ConversationState::Human === $threads->threads[ ADM11_T1 ]->state && ConversationState::Human === $threads->threads[ ADM11_T2 ]->state, 'Las dos esperas quedan atendidas.' );
	adm11_check( 21 === $owners[ ADM11_T1 ] && 22 === $owners[ ADM11_T2 ], 'La espera más antigua va a la primera persona libre y la otra a la segunda: ' . json_encode( $owners ) );
	adm11_check( 2 === count( $first['assigned'] ) && array() === $first['review'] && array() === $first['alerted'], 'El resultado lista dos asignadas y ninguna por revisar.' );
	adm11_check( array() === $memory->notices, 'Nadie avisa a supervisión si se reparte.' );
	$again = $service->distribute( ADM11_TEAM );
	adm11_check( array() === $again['assigned'] && $owners[ ADM11_T1 ] === $threads->threads[ ADM11_T1 ]->owner_id, 'Repetir el reparto no cambia nada.' );

	// Carga: quien ya atiende tres chats recibe después.
	$threads = new Adm11Threads();
	$memory  = new Adm11Memory();
	$memory->shifts = adm11_shifts();
	$memory->loads  = array( 21 => 3 );
	foreach ( array( ADM11_T1 => 400, ADM11_T2 => 300, ADM11_T3 => 200, ADM11_T4 => 100 ) as $id => $ago ) {
		$threads->wait( $id, $ago, 'whatsapp', $now );
	}
	$memory->service( $threads, new FixedClock( $now ) )->distribute( ADM11_TEAM );
	$by = array_count_values( array_map( static fn( Conversation $t ): int => (int) $t->owner_id, $threads->threads ) );
	adm11_check( 3 === ( $by[22] ?? 0 ) && 1 === ( $by[21] ?? 0 ), 'La persona con menos carga recibe primero: ' . json_encode( $by ) );

	// Adverso: el chat lo tomó otra persona entre la lectura y la escritura. Nunca se le quita.
	$threads = new Adm11Threads();
	$memory  = new Adm11Memory();
	$memory->shifts = adm11_shifts();
	$threads->wait( ADM11_T1, 300, 'whatsapp', $now );
	$threads->before_get = static function ( Adm11Threads $store ): void {
		$store->threads[ ADM11_T1 ] = $store->threads[ ADM11_T1 ]->take( 99 );
	};
	$result = $memory->service( $threads, new FixedClock( $now ) )->distribute( ADM11_TEAM );
	adm11_check( 99 === $threads->threads[ ADM11_T1 ]->owner_id && array() === $result['assigned'], 'Un chat ya tomado no se reasigna.' );

	// Adverso: la versión cambió (otra edición) entre la lectura y el guardado.
	$threads = new Adm11Threads();
	$memory  = new Adm11Memory();
	$memory->shifts = adm11_shifts();
	$threads->wait( ADM11_T1, 300, 'whatsapp', $now );
	$threads->before_get = static function ( Adm11Threads $store ): void {
		$store->threads[ ADM11_T1 ] = $store->threads[ ADM11_T1 ]->next_message();
	};
	$result = $memory->service( $threads, new FixedClock( $now ) )->distribute( ADM11_TEAM );
	adm11_check( array() === $result['assigned'] || ConversationState::Human === $threads->threads[ ADM11_T1 ]->state, 'Una versión nueva se relee o se omite, nunca se pisa.' );
	adm11_check( 1 === $threads->threads[ ADM11_T1 ]->sequence_no, 'El mensaje nuevo se conserva.' );

	// Adverso: un fallo al reclamar una espera no detiene a las demás y se cuenta.
	$threads = new Adm11Threads();
	$memory  = new Adm11Memory();
	$memory->shifts = adm11_shifts();
	$threads->wait( ADM11_T1, 300, 'whatsapp', $now );
	$threads->wait( ADM11_T2, 200, 'whatsapp', $now );
	$threads->before_get = static function (): void {
		throw new RuntimeException( 'operation_aborted' );
	};
	$result = $memory->service( $threads, new FixedClock( $now ) )->distribute( ADM11_TEAM );
	adm11_check( 1 === $result['claim_failed'] && array( ADM11_T1 ) === $result['review'] && 1 === count( $result['assigned'] ) && ADM11_T2 === $result['assigned'][0]['thread'], 'Una espera fallida se cuenta y la siguiente se reparte: ' . json_encode( $result ) );

	// Adverso: una persona que no atiende ese canal se omite.
	$threads = new Adm11Threads();
	$memory  = new Adm11Memory();
	$memory->shifts   = adm11_shifts();
	$memory->unserved = array( 'instagram:21' );
	$threads->wait( ADM11_T1, 300, 'instagram', $now );
	$memory->service( $threads, new FixedClock( $now ) )->distribute( ADM11_TEAM );
	adm11_check( 22 === $threads->threads[ ADM11_T1 ]->owner_id, 'Quien no atiende el canal no recibe el chat.' );

	// Sin asignación automática no se reparte, pero el aviso por espera larga sigue.
	$threads = new Adm11Threads();
	$memory  = new Adm11Memory();
	$memory->shifts      = adm11_shifts();
	$memory->auto_assign = false;
	$threads->wait( ADM11_T1, 900, 'whatsapp', $now );
	$result = $memory->service( $threads, new FixedClock( $now ) )->distribute( ADM11_TEAM );
	adm11_check( ConversationState::Waiting === $threads->threads[ ADM11_T1 ]->state && array( ADM11_T1 ) === $result['review'], 'Con el reparto apagado la espera queda por revisar.' );
	adm11_check( array( ADM11_T1 ) === $result['alerted'], 'Y avisa a supervisión al vencer el tiempo.' );
}

/**
 * Criterio 2: sin nadie en turno la espera queda por revisar y el aviso sale una sola vez al vencer.
 */
function adm11_nobody_on_duty(): void {
	// Domingo 11 de enero, 09:00 Bogotá: nadie tiene tramo.
	$sunday  = new DateTimeImmutable( '2026-01-11T14:00:00Z' );
	$clock   = new FixedClock( $sunday );
	$threads = new Adm11Threads();
	$memory  = new Adm11Memory();
	$memory->shifts = adm11_shifts();
	$threads->wait( ADM11_T1, 300, 'whatsapp', $sunday );
	$service = $memory->service( $threads, $clock );

	$early = $service->distribute( ADM11_TEAM );
	adm11_check( ConversationState::Waiting === $threads->threads[ ADM11_T1 ]->state && null === $threads->threads[ ADM11_T1 ]->owner_id, 'Fuera de horario nadie recibe asignación.' );
	adm11_check( array( ADM11_T1 ) === $early['review'] && array() === $early['assigned'], 'La espera queda en Por revisar.' );
	adm11_check( array() === $early['alerted'] && array() === $memory->notices, 'Con 5 minutos de 10 todavía no se avisa.' );

	$clock->set( $sunday->modify( '+301 seconds' ) );
	$late = $service->distribute( ADM11_TEAM );
	adm11_check( array( ADM11_T1 ) === $late['alerted'] && 1 === count( $memory->notices ), 'Al vencer el tiempo máximo sale el aviso.' );
	adm11_check( $memory->notices[0]['waited'] >= 600, 'El aviso lleva el tiempo esperado.' );

	$clock->set( $sunday->modify( '+1500 seconds' ) );
	$service->distribute( ADM11_TEAM );
	adm11_check( 1 === count( $memory->notices ), 'El aviso no se repite en las pasadas siguientes.' );

	// Adverso: un fallo del aviso deshace su registro; la siguiente pasada lo reintenta y no lo pierde.
	$threads = new Adm11Threads();
	$memory  = new Adm11Memory();
	$memory->shifts = adm11_shifts();
	$threads->wait( ADM11_T2, 900, 'whatsapp', $sunday );
	$memory->fail_notice = true;
	$clock               = new FixedClock( $sunday );
	$service             = $memory->service( $threads, $clock );
	$failed              = $service->distribute( ADM11_TEAM );
	adm11_check( array() === $failed['alerted'] && 1 === $failed['notify_failed'] && array() === $memory->alerts, 'Un aviso fallido no queda marcado como enviado.' );
	$memory->fail_notice = false;
	$retry               = $service->distribute( ADM11_TEAM );
	adm11_check( array( ADM11_T2 ) === $retry['alerted'] && 1 === count( $memory->notices ), 'La pasada siguiente lo envía.' );

	// Cuando llega alguien en turno, la espera se reparte aunque ya se hubiera avisado.
	$clock->set( new DateTimeImmutable( '2026-01-12T14:00:00Z' ) );
	$service->distribute( ADM11_TEAM );
	adm11_check( ConversationState::Human === $threads->threads[ ADM11_T2 ]->state, 'Al empezar el turno se asigna la espera pendiente.' );
}

/**
 * Edición del equipo: permiso, miembros, validación y lectura.
 */
function adm11_editing(): void {
	$now     = adm11_monday_nine();
	$threads = new Adm11Threads();
	$memory  = new Adm11Memory();
	$service = $memory->service( $threads, new FixedClock( $now ) );
	$lead    = new Actor( 9, ADM11_TEAM, array( 'bsc_chat_assign' ) );
	$agent   = new Actor( 21, ADM11_TEAM, array( 'bsc_chat_reply' ) );

	$saved = $service->save_shift( $lead, 21, 'America/Bogota', array( '1 09:00-13:00' ), true );
	adm11_check( 21 === $saved['user_id'] && array( '1 09:00-13:00' ) === $saved['windows'] && true === $saved['on_duty'], 'Guardar un horario devuelve a la persona en turno.' );
	adm11_check( 1 === count( $memory->shifts ), 'Guardar reemplaza, no duplica.' );
	$service->save_shift( $lead, 21, 'America/Bogota', array( '2 09:00-13:00' ), true );
	adm11_check( 1 === count( $memory->shifts ) && array( '2 09:00-13:00' ) === $memory->shifts[0]->window_strings(), 'Editar el horario conserva una sola fila por persona.' );

	adm11_reject( fn() => $service->save_shift( $agent, 21, 'UTC', array(), true ), 'forbidden' );
	adm11_reject( fn() => $service->save_shift( $lead, 99, 'UTC', array(), true ), 'invalid_request' );
	adm11_reject( fn() => $service->save_shift( $lead, 21, 'UTC', array( '1 13:00-09:00' ), true ), 'invalid_request' );
	adm11_reject( fn() => $service->save_shift( $lead, 21, 'Marte/Olympus', array(), true ), 'invalid_request' );
	adm11_reject( fn() => $service->roster( $agent ), 'forbidden' );
	adm11_reject( fn() => $service->save_settings( $agent, true, 600 ), 'forbidden' );
	adm11_reject( fn() => $service->save_settings( $lead, true, 59 ), 'invalid_request' );
	adm11_reject( fn() => $service->save_settings( $lead, true, 86401 ), 'invalid_request' );
	adm11_check( 1 === count( $memory->shifts ), 'Los intentos rechazados no escribieron.' );

	$settings = $service->save_settings( $lead, false, 900 );
	adm11_check( false === $settings['auto_assign'] && 900 === $settings['max_wait_seconds'] && false === $memory->auto_assign && 900 === $memory->max_wait, 'Los ajustes se guardan.' );

	// Lectura: todas las personas, también las que no tienen horario; sin datos de clientas.
	$threads->wait( ADM11_T1, 120, 'whatsapp', $now );
	$view = $service->roster( $lead );
	adm11_check( 4 === count( $view['members'] ), 'Aparecen todas las personas asignables.' );
	$by = array_column( $view['members'], null, 'user_id' );
	adm11_check( false === $by[22]['configured'] && false === $by[22]['on_duty'] && array() === $by[22]['windows'], 'Quien no tiene horario figura sin configurar y fuera de turno.' );
	adm11_check( false === $by[21]['on_duty'], 'Ana tiene tramo el martes, hoy lunes no está en turno.' );
	adm11_check( 1 === $view['review']['waiting'] && 120 === $view['review']['oldest_seconds'] && 0 === $view['review']['on_duty'], 'Resumen de espera: una, 120 s, nadie en turno.' );
	adm11_check( array( 'settings', 'members', 'review' ) === array_keys( $view ), 'Lista cerrada de claves.' );
	adm11_check( ! str_contains( json_encode( $view ), ADM11_T1 ), 'La lectura no expone identificadores de chats.' );
}

/**
 * Descriptores, contrato y migración 010.
 */
function adm11_wiring(): void {
	$module = dirname( __DIR__, 2 );
	require_once $module . '/src/Http/RouteDescriptors.php';
	require_once $module . '/src/Infrastructure/DescriptorFiles.php';
	require_once $module . '/src/Http/Routes.php';
	require_once $module . '/src/Admin/Screens.php';
	$found = BSC\Chat\Http\Routes::discover( $module );
	adm11_check( ! isset( $found['rejected']['team.php'] ), 'El descriptor de rutas se acepta: ' . ( $found['rejected']['team.php'] ?? '' ) );
	$ids = array( 'Team_roster', 'Team_shift', 'Team_settings' );
	adm11_check( array() === array_diff( $ids, array_keys( $found['accepted'] ) ), 'Las tres operaciones quedan descubiertas.' );
	foreach ( $ids as $id ) {
		adm11_check( 'bsc_chat_assign' === $found['accepted'][ $id ]['capability'], "{$id} exige asignar." );
	}
	adm11_check( 'GET' === $found['accepted']['Team_roster']['method'] && 'POST' === $found['accepted']['Team_shift']['method'], 'Lectura por GET y escritura por POST.' );

	$contract = (string) file_get_contents( dirname( $module, 2 ) . '/docs/chat-bsc/contratos/ADM11.yaml' );
	foreach ( $ids as $id ) {
		adm11_check( str_contains( $contract, 'operationId: ' . $id ), "El contrato declara {$id}." );
	}
	adm11_check( 1 === preg_match( '/^openapi: 3\.1\.0\r?$/m', $contract ), 'El contrato es OpenAPI 3.1.' );
	foreach ( array( 'wpdb', 'sk-', 'secret', 'token' ) as $leak ) {
		adm11_check( ! str_contains( strtolower( $contract ), $leak ), "El contrato no menciona {$leak}." );
	}

	// APP05: la vista PHP se retiró. La pantalla vive en la aplicación (Equipo) y la navegación exige asignar.
	$screen = BSC\Chat\Admin\Screens::by_section( 'equipo', false )['bsc-chat-team'] ?? null;
	adm11_check( null !== $screen && 'equipo' === $screen['section'] && 'bsc_chat_assign' === $screen['capability'], 'La pantalla vive en Equipo y exige asignar.' );
	adm11_check( ! is_file( $module . '/views/team.php' ) && ! is_file( $module . '/screens/team.php' ), 'La vista PHP retirada no debe existir.' );

	$core = array();
	foreach ( array( '001_tables', '004_preferences', '005_restock' ) as $file ) {
		$core += require $module . '/migrations/' . $file . '.php';
	}
	$migration = Schema::discover_migrations( $module, $core );
	adm11_check( ! isset( $migration['rejected']['010_team.php'] ), 'La migración 010 se acepta: ' . ( $migration['rejected']['010_team.php'] ?? '' ) );
	adm11_check( array() === array_diff( array( 'team_shifts', 'team_settings', 'team_alerts' ), array_keys( $migration['templates'] ) ), 'La migración define sus tres tablas.' );
}

/**
 * Instala la migración dos veces en MySQL desechable y ejercita TeamStore.
 */
function adm11_database(): void {
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
		|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
		echo "ADM11 SALTADO MySQL: sin la configuración de base desechable.\n";
		return;
	}
	define( 'ARRAY_A', 'ARRAY_A' );
	class_alias( Adm11Connection::class, 'wpdb' );
	mysqli_report( MYSQLI_REPORT_OFF );
	$link = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
	adm11_check( $link instanceof mysqli, 'No se pudo conectar a la base desechable.' );
	$prefix  = 't' . bin2hex( random_bytes( 5 ) ) . '_';
	$db      = new Adm11Connection( $link, $prefix );
	$created = array();
	try {
		foreach ( array( '001_tables' => array( 'identities', 'threads', 'messages', 'reads', 'changes' ), '010_team' => array( 'team_shifts', 'team_settings', 'team_alerts' ) ) as $file => $only ) {
			$templates = require dirname( __DIR__, 2 ) . '/migrations/' . $file . '.php';
			for ( $round = 1; $round <= 2; $round++ ) {
				foreach ( $only as $table ) {
					$sql = str_replace( array( '{prefix}', '{charset}', '{collate}' ), array( $prefix, 'utf8mb4', 'utf8mb4_unicode_520_ci' ), $templates[ $table ] );
					$sql = preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $sql, 1 );
					adm11_check( true === $link->query( (string) $sql ), "Instalar {$table} (pasada {$round}): " . $link->error );
					$created[ $table ] = $prefix . 'bsc_chat_' . $table;
				}
			}
		}
		$store = new BSC\Chat\Infrastructure\Db\TeamStore( $db );

		// Horarios: guardar es un upsert por persona y equipo.
		$store->save_shift( 7, Shift::from_strings( 21, 'America/Bogota', array( '1 09:00-13:00' ), true ), 9, 1800000000 );
		$store->save_shift( 7, Shift::from_strings( 21, 'America/Bogota', array( '2 09:00-13:00', '1 09:00-10:00' ), false ), 9, 1800000100 );
		$store->save_shift( 8, Shift::from_strings( 21, 'UTC', array( '3 09:00-13:00' ), true ), 9, 1800000100 );
		$mine = $store->shifts( 7 );
		adm11_check( 1 === count( $mine ) && array( '1 09:00-10:00', '2 09:00-13:00' ) === $mine[0]->window_strings() && false === $mine[0]->available, 'Una fila por persona y equipo, con la última edición.' );
		adm11_check( 1 === count( $store->shifts( 8 ) ) && array() === $store->shifts( 99 ), 'Otro equipo no ve los horarios ajenos.' );

		// Ajustes: valores por defecto y reemplazo.
		adm11_check( array( 'auto_assign' => false, 'max_wait' => 900 ) === $store->settings( 7 ), 'Sin ajustes guardados rige el valor por defecto: reparto apagado y 15 min.' );
		$store->save_settings( 7, true, 300, 9, 1800000200 );
		$store->save_settings( 7, true, 450, 9, 1800000300 );
		adm11_check( array( 'auto_assign' => true, 'max_wait' => 450 ) === $store->settings( 7 ), 'Los ajustes guardados reemplazan al anterior.' );

		// Esperas y carga: solo hilos del equipo, sin dueño, de la más antigua a la más reciente.
		$ident = $created['identities'];
		$thr   = $created['threads'];
		$hex   = static fn( int $n ): string => sprintf( '00000000-0000-4000-8000-%012d', $n );
		foreach ( array( 1 => 'whatsapp', 2 => 'instagram', 3 => 'whatsapp', 4 => 'whatsapp' ) as $n => $channel ) {
			adm11_check( true === $link->query( "INSERT INTO `{$ident}` (id,channel,account_key,subject_key,profile_cipher,created_at) VALUES ('{$hex($n)}','{$channel}',UNHEX(REPEAT('0{$n}',16)),UNHEX(REPEAT('1{$n}',16)),'x','2026-01-01 00:00:00.000000')" ), 'Insertar identidad: ' . $link->error );
		}
		$rows = array(
			array( 1, 7, 'waiting', 'NULL', "'2026-01-12 13:50:00.000000'" ),
			array( 2, 7, 'waiting', 'NULL', "'2026-01-12 13:40:00.000000'" ),
			array( 3, 8, 'waiting', 'NULL', "'2026-01-12 13:30:00.000000'" ),
			array( 4, 7, 'human', '21', 'NULL' ),
		);
		foreach ( $rows as $row ) {
			adm11_check( true === $link->query( "INSERT INTO `{$thr}` (id,identity_id,team_id,state,owner_id,reason,waiting_since,last_activity_at) VALUES ('{$hex($row[0])}','{$hex($row[0])}',{$row[1]},'{$row[2]}',{$row[3]},'needs_human',{$row[4]},'2026-01-12 13:00:00.000000')" ), 'Insertar hilo: ' . $link->error );
		}
		$waiting = $store->waiting( 7, 10 );
		adm11_check( array( $hex( 2 ), $hex( 1 ) ) === array_column( $waiting, 'id' ), 'Las esperas del equipo salen de la más antigua a la más reciente.' );
		adm11_check( array( 'instagram', 'whatsapp' ) === array_column( $waiting, 'channel' ) && 1768225200 === $waiting[0]['since'], 'Con su canal y su inicio en segundos UTC.' );
		adm11_check( 1 === count( $store->waiting( 7, 1 ) ), 'El límite se respeta.' );
		adm11_check( array( 21 => 1 ) === $store->loads( 7 ), 'La carga cuenta los chats atendidos por persona.' );

		// Aviso: se registra una sola vez por espera.
		adm11_check( true === $store->record_alert( $hex( 1 ), 7, 1768225800, 1800000400 ), 'La primera marca registra el aviso.' );
		adm11_check( false === $store->record_alert( $hex( 1 ), 7, 1768225800, 1800000500 ), 'La segunda no.' );
		adm11_check( true === $store->record_alert( $hex( 1 ), 7, 1768229999, 1800000600 ), 'Una espera nueva del mismo chat puede avisar otra vez.' );

		// Carrera real: con UnitOfWork, ChatStore y TeamStore reales, otra conexión toma a mano el primer chat
		// entre la lectura y el guardado. La pasada termina, ese chat conserva a su dueña y los demás se reparten.
		$other = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
		adm11_check( $other instanceof mysqli, 'Segunda conexión.' );
		if ( ! function_exists( 'wp_json_encode' ) ) {
			function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
				return json_encode( $data, $flags, $depth );
			}
		}
		$work   = new BSC\Chat\Infrastructure\Db\UnitOfWork( $db );
		$audit  = new BSC\Chat\Infrastructure\Db\AuditStore( $db, $work );
		$crypto = new BSC\Chat\Infrastructure\Security\Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
		$chat   = new BSC\Chat\Infrastructure\Db\ChatStore( $db, $work, $crypto, $audit );
		$racing = new Adm11Racing( $chat );
		$base   = new DateTimeImmutable( '2026-01-12 14:00:00', new DateTimeZone( 'UTC' ) );
		$mine   = array();
		for ( $i = 1; $i <= 3; $i++ ) {
			$identity = $chat->identity( new Identity( 'whatsapp', 'race', 'subject' . $i ) );
			$thread   = $chat->thread( $identity->id, 9 );
			$chat->save( $thread->request_human( 'needs_human', $base->modify( '-' . ( 1000 - $i ) . ' seconds' ) ), $thread->version );
			$mine[] = $thread->id;
		}
		$store->save_shift( 9, Shift::from_strings( 21, 'America/Bogota', array( '1 09:00-17:00' ), true ), 1, 1 );
		$store->save_shift( 9, Shift::from_strings( 22, 'America/Bogota', array( '1 09:00-17:00' ), true ), 1, 1 );
		$store->save_settings( 9, true, 600, 1, 1 );
		$service = new AutoAssign(
			new FixedClock( $base ),
			$racing,
			$work,
			fn( int $team ): array => $store->shifts( $team ),
			fn( int $team ): array => $store->settings( $team ),
			fn( int $team, int $limit ): array => $store->waiting( $team, $limit ),
			fn( int $team ): array => $store->loads( $team ),
			fn( int $agent, int $team, string $channel ): bool => true,
			fn( string $thread, int $team, int $since, int $now ): bool => $store->record_alert( $thread, $team, $since, $now ),
			static function ( int $team, string $thread, int $waited ): void {},
			fn( int $team, Shift $shift, int $actor, int $now ) => $store->save_shift( $team, $shift, $actor, $now ),
			fn( int $team, bool $auto, int $max, int $actor, int $now ) => $store->save_settings( $team, $auto, $max, $actor, $now ),
			static fn( int $team ): array => array( array( 'user_id' => 21, 'name' => 'A' ), array( 'user_id' => 22, 'name' => 'B' ) )
		);
		$victim              = $mine[0];
		$racing->after_get   = static function ( string $id ) use ( $other, $thr, $victim ): bool {
			if ( $id !== $victim ) {
				return false;
			}
			$other->query( "UPDATE `{$thr}` SET state='human', owner_id=99, waiting_since=NULL, version=version+1 WHERE id='{$id}'" );
			return true;
		};
		$result = $service->distribute( 9 );
		$owners = array();
		foreach ( $mine as $id ) {
			$row            = $link->query( "SELECT state, owner_id FROM `{$thr}` WHERE id='{$id}'" )->fetch_assoc();
			$owners[ $id ] = $row['state'] . ':' . (string) $row['owner_id'];
		}
		adm11_check( 'human:99' === $owners[ $mine[0] ], 'El chat tomado a mano conserva a su dueña: ' . json_encode( $owners ) );
		adm11_check( 2 === count( $result['assigned'] ) && 0 === $result['claim_failed'], 'La pasada sigue y reparte las demás esperas: ' . json_encode( $result ) );
		adm11_check( array( 'human:21', 'human:22' ) === array( $owners[ $mine[1] ], $owners[ $mine[2] ] ) || array( 'human:22', 'human:21' ) === array( $owners[ $mine[1] ], $owners[ $mine[2] ] ), 'Cada asesora recibe una: ' . json_encode( $owners ) );
		// Sin transacción abierta, un ROLLBACK no deshace una escritura ya confirmada.
		$store->record_alert( $mine[1], 9, 1768225200, 1800000000 );
		$link->query( 'ROLLBACK' );
		adm11_check( '1' === (string) $db->get_var( "SELECT COUNT(*) FROM `{$created['team_alerts']}` WHERE thread_id='{$mine[1]}'" ), 'No queda ninguna transacción abierta.' );
		$again = $service->distribute( 9 );
		adm11_check( array() === $again['assigned'], 'Una segunda pasada no cambia nada.' );
	} finally {
		foreach ( $created as $table ) {
			$link->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
	}
	$left = $link->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
	adm11_check( $left instanceof mysqli_result && '0' === (string) $left->fetch_row()[0], 'Sin residuos en la base.' );
}

adm11_shift_rules();
adm11_distribution();
adm11_nobody_on_duty();
adm11_editing();
adm11_wiring();
adm11_database();
echo "ADM11 OK turnos, reparto, aviso a supervisión, edición, rutas, pantalla, contrato y migración superados.\n";
