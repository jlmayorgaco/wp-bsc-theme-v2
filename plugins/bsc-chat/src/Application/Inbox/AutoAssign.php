<?php
/**
 * Equipo, horarios y reparto automático de esperas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Inbox\BusinessHours;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Shift;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Define quién atiende y cuándo, y reparte las esperas sin dueño entre quienes están en turno.
 *
 * El reparto toma solo hilos en espera y sin responsable: la escritura es la toma normal del dominio con la
 * versión leída, así que un chat que otra persona tomó entre la lectura y la escritura se omite, nunca se
 * reasigna. Fuera de turno, o con el reparto apagado, la espera queda en Por revisar. Cuando una espera supera
 * el tiempo máximo se avisa a supervisión una sola vez por espera; si el aviso falla, su registro se deshace
 * y la pasada siguiente lo reintenta. Lo ejecuta un trabajo periódico; las lecturas y escrituras de datos
 * llegan como cierres.
 */
final class AutoAssign {
	/** Tiempo máximo mínimo antes de avisar, en segundos. */
	public const MIN_WAIT = 60;

	/** Tiempo máximo antes de avisar, en segundos (un día). */
	public const MAX_WAIT = 86400;

	/** Espera máxima por defecto, en segundos. */
	public const DEFAULT_WAIT = 900;

	/** Zona horaria de quien aún no tiene horario. */
	private const DEFAULT_ZONE = 'America/Bogota';

	/** Esperas que lee cada pasada. */
	private const PASS_LIMIT = 200;

	/**
	 * Recibe el reloj, el historial y los cierres del almacén.
	 *
	 * @param Clock             $clock Reloj UTC.
	 * @param ConversationStore $threads Historial con escritura condicional por versión.
	 * @param UnitOfWork        $work Transacción compartida con los almacenes.
	 * @param Closure           $shifts Horarios del equipo.
	 * @param Closure           $settings Ajustes del equipo.
	 * @param Closure           $waiting Esperas sin responsable, de la más antigua a la más reciente.
	 * @param Closure           $loads Chats atendidos por persona.
	 * @param Closure           $eligible Si la persona atiende ese canal.
	 * @param Closure           $alert Registra el aviso de una espera y dice si fue la primera vez.
	 * @param Closure           $notify Avisa a supervisión.
	 * @param Closure           $store_shift Guarda el horario de una persona.
	 * @param Closure           $store_settings Guarda los ajustes.
	 * @param Closure           $people Personas del equipo que pueden recibir chats.
	 * @phpstan-param Closure(int):list<Shift> $shifts Equipo.
	 * @phpstan-param Closure(int):array{auto_assign:bool,max_wait:int} $settings Equipo.
	 * @phpstan-param Closure(int,int):list<array{id:string,since:int,channel:string}> $waiting Equipo y máximo.
	 * @phpstan-param Closure(int):array<int,int> $loads Equipo.
	 * @phpstan-param Closure(int,int,string):bool $eligible Persona, equipo y canal.
	 * @phpstan-param Closure(string,int,int,int):bool $alert Hilo, equipo, inicio de la espera y ahora.
	 * @phpstan-param Closure(int,string,int):void $notify Equipo, hilo y segundos esperados.
	 * @phpstan-param Closure(int,Shift,int,int):void $store_shift Equipo, horario, quien edita y ahora.
	 * @phpstan-param Closure(int,bool,int,int,int):void $store_settings Equipo, reparto, espera máxima, quien edita y ahora.
	 * @phpstan-param Closure(int):list<array{user_id:int,name:string}> $people Equipo.
	 * @param Closure|null      $holiday Fecha festiva, solo para medir la espera hábil: (DateTimeImmutable) => bool.
	 * @param Closure|null      $closed Día sin atención, en el que nadie está en turno: (DateTimeImmutable) => bool.
	 */
	public function __construct(
		private readonly Clock $clock,
		private readonly ConversationStore $threads,
		private readonly UnitOfWork $work,
		private readonly Closure $shifts,
		private readonly Closure $settings,
		private readonly Closure $waiting,
		private readonly Closure $loads,
		private readonly Closure $eligible,
		private readonly Closure $alert,
		private readonly Closure $notify,
		private readonly Closure $store_shift,
		private readonly Closure $store_settings,
		private readonly Closure $people,
		private readonly ?Closure $holiday = null,
		private readonly ?Closure $closed = null
	) {}

	/**
	 * Reparte las esperas y avisa de las que vencieron.
	 *
	 * @param int $team Equipo.
	 * @return array{assigned:list<array{thread:string,agent:int}>,review:list<string>,alerted:list<string>,notify_failed:int,claim_failed:int}
	 */
	public function distribute( int $team ): array {
		$now      = $this->clock->now();
		$settings = ( $this->settings )( $team );
		$queue    = ( $this->waiting )( $team, self::PASS_LIMIT );
		$assigned = array();
		$left     = array();
		$agents   = $settings['auto_assign'] ? $this->on_duty( $team, $now ) : array();
		$loads    = array() === $agents ? array() : ( $this->loads )( $team );
		$claim_failed = 0;
		foreach ( $queue as $row ) {
			$agent = $this->pick( $agents, $loads, $team, $row['channel'] );
			try {
				$taken = null !== $agent && $this->claim( $row['id'], $team, $agent );
			} catch ( Throwable $error ) {
				// Una espera que falla no detiene a las demás: queda por revisar y se cuenta.
				++$claim_failed;
				$taken = false;
			}
			if ( $taken && null !== $agent ) {
				$loads[ $agent ] = ( $loads[ $agent ] ?? 0 ) + 1;
				$assigned[]      = array(
					'thread' => $row['id'],
					'agent'  => $agent,
				);
				continue;
			}
			$left[] = $row;
		}
		$alerted = array();
		$failed  = 0;
		foreach ( $left as $row ) {
			$waited = $now->getTimestamp() - $row['since'];
			if ( $waited < $settings['max_wait'] ) {
				continue;
			}
			try {
				if ( $this->warn( $team, $row['id'], $row['since'], $waited, $now->getTimestamp() ) ) {
					$alerted[] = $row['id'];
				}
			} catch ( RuntimeException $error ) {
				// El aviso no salió: su registro se deshizo y la pasada siguiente lo reintenta.
				++$failed;
			}
		}
		return array(
			'assigned'      => $assigned,
			'review'        => array_column( $left, 'id' ),
			'alerted'       => $alerted,
			'notify_failed' => $failed,
			'claim_failed'  => $claim_failed,
		);
	}

	/**
	 * Guarda el horario de una persona.
	 *
	 * @param Actor        $actor Supervisión autenticada.
	 * @param int          $user_id Persona del equipo.
	 * @param string       $timezone Zona horaria IANA.
	 * @param list<string> $windows Tramos `D HH:MM-HH:MM`.
	 * @param bool         $available Si recibe chats.
	 * @return array{user_id:int,name:string,timezone:string,available:bool,configured:bool,windows:list<string>,on_duty:bool,load:int}
	 * @throws OperationRejected Si falta permiso, la persona no es del equipo o el horario no es válido.
	 */
	public function save_shift( Actor $actor, int $user_id, string $timezone, array $windows, bool $available ): array {
		$this->authorize( $actor );
		$names = $this->names( $actor->team_id );
		if ( ! isset( $names[ $user_id ] ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		try {
			$shift = Shift::from_strings( $user_id, $timezone, $windows, $available );
		} catch ( InvalidArgumentException $error ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$now = $this->clock->now();
		( $this->store_shift )( $actor->team_id, $shift, $actor->id, $now->getTimestamp() );
		return $this->member( $user_id, $names[ $user_id ], $shift, ( $this->loads )( $actor->team_id )[ $user_id ] ?? 0, $now );
	}

	/**
	 * Guarda el reparto automático y el tiempo máximo de espera.
	 *
	 * @param Actor $actor Supervisión autenticada.
	 * @param bool  $auto_assign Si se reparte solo.
	 * @param int   $max_wait Segundos de espera antes de avisar.
	 * @return array{auto_assign:bool,max_wait_seconds:int}
	 * @throws OperationRejected Si falta permiso o el tiempo está fuera de rango.
	 */
	public function save_settings( Actor $actor, bool $auto_assign, int $max_wait ): array {
		$this->authorize( $actor );
		if ( $max_wait < self::MIN_WAIT || $max_wait > self::MAX_WAIT ) {
			throw new OperationRejected( 'invalid_request' );
		}
		( $this->store_settings )( $actor->team_id, $auto_assign, $max_wait, $actor->id, $this->clock->now()->getTimestamp() );
		return array(
			'auto_assign'      => $auto_assign,
			'max_wait_seconds' => $max_wait,
		);
	}

	/**
	 * Estado del equipo para la pantalla: ajustes, personas con su turno y la espera.
	 *
	 * @param Actor $actor Supervisión autenticada.
	 * @return array{settings:array{auto_assign:bool,max_wait_seconds:int},members:list<array{user_id:int,name:string,timezone:string,available:bool,configured:bool,windows:list<string>,on_duty:bool,load:int}>,review:array{waiting:int,oldest_seconds:int|null,oldest_business_seconds:int|null,on_duty:int}}
	 * @throws OperationRejected Si falta permiso.
	 */
	public function roster( Actor $actor ): array {
		$this->authorize( $actor );
		$team     = $actor->team_id;
		$now      = $this->clock->now();
		$settings = ( $this->settings )( $team );
		$loads    = ( $this->loads )( $team );
		$by_user  = array();
		foreach ( ( $this->shifts )( $team ) as $shift ) {
			$by_user[ $shift->user_id ] = $shift;
		}
		$members = array();
		$on_duty = 0;
		$names   = $this->names( $team );
		foreach ( $names as $id => $name ) {
			$member    = $this->member( $id, $name, $by_user[ $id ] ?? null, $loads[ $id ] ?? 0, $now );
			$on_duty  += $member['on_duty'] ? 1 : 0;
			$members[] = $member;
		}
		$queue = ( $this->waiting )( $team, self::PASS_LIMIT );
		return array(
			'settings' => array(
				'auto_assign'      => $settings['auto_assign'],
				'max_wait_seconds' => $settings['max_wait'],
			),
			'members'  => $members,
			'review'   => array(
				'waiting'                 => count( $queue ),
				'oldest_seconds'          => array() === $queue ? null : max( 0, $now->getTimestamp() - $queue[0]['since'] ),
				// Espera hábil: solo los tramos de quienes siguen en el equipo, sin festivos. La total no cambia.
				'oldest_business_seconds' => array() === $queue ? null : ( new BusinessHours( array_values( array_intersect_key( $by_user, $names ) ), $this->holiday ) )->seconds( $queue[0]['since'], $now->getTimestamp() ),
				'on_duty'                 => $on_duty,
			),
		);
	}

	/**
	 * Exige permiso de asignación en el equipo del actor.
	 *
	 * @param Actor $actor Persona autenticada.
	 * @throws OperationRejected Si no tiene el permiso.
	 */
	private function authorize( Actor $actor ): void {
		if ( ! in_array( 'bsc_chat_assign', $actor->capabilities, true ) ) {
			throw new OperationRejected( 'forbidden' );
		}
	}

	/**
	 * Personas asignables por identificador.
	 *
	 * @param int $team Equipo.
	 * @return array<int,string>
	 */
	private function names( int $team ): array {
		$names = array();
		foreach ( ( $this->people )( $team ) as $person ) {
			$names[ $person['user_id'] ] = $person['name'];
		}
		return $names;
	}

	/**
	 * Personas en turno ahora, por identificador ascendente.
	 *
	 * @param int                $team Equipo.
	 * @param \DateTimeImmutable $now Instante.
	 * @return list<int>
	 */
	private function on_duty( int $team, \DateTimeImmutable $now ): array {
		if ( $this->is_closed( $now ) ) {
			return array();
		}
		$names = $this->names( $team );
		$ids   = array();
		foreach ( ( $this->shifts )( $team ) as $shift ) {
			if ( isset( $names[ $shift->user_id ] ) && $shift->on_duty( $now ) ) {
				$ids[] = $shift->user_id;
			}
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * Elige a quien tiene menos chats y atiende el canal; ante un empate, el identificador menor.
	 *
	 * @param list<int>        $agents En turno.
	 * @param array<int,int>   $loads Chats por persona.
	 * @param int              $team Equipo.
	 * @param string           $channel Canal de la espera.
	 */
	private function pick( array $agents, array $loads, int $team, string $channel ): ?int {
		$best = null;
		foreach ( $agents as $agent ) {
			if ( ! ( $this->eligible )( $agent, $team, $channel ) ) {
				continue;
			}
			if ( null === $best || ( $loads[ $agent ] ?? 0 ) < ( $loads[ $best ] ?? 0 ) ) {
				$best = $agent;
			}
		}
		return $best;
	}

	/**
	 * Toma la espera para la persona si sigue disponible. Nunca quita un chat que ya tiene responsable.
 * Debe llamarse sin una transacción exterior abierta (lo hace el trabajo periódico).
	 *
	 * @param string $id Hilo.
	 * @param int    $team Equipo.
	 * @param int    $agent Persona en turno.
	 * @return bool Si quedó asignada.
	 */
	private function claim( string $id, int $team, int $agent ): bool {
		// Transacción propia por chat: perder la versión revierte solo este intento y se omite el chat.
		// Unirla a una exterior marcaría la pasada entera como abortada al cerrar.
		try {
			return $this->work->run(
				function () use ( $id, $team, $agent ): bool {
					$thread = $this->threads->get( $id, $team );
					if ( ! $thread instanceof Conversation || ConversationState::Waiting !== $thread->state || null !== $thread->owner_id ) {
						return false;
					}
					$this->threads->save( $thread->take( $agent ), $thread->version );
					return true;
				}
			);
		} catch ( DomainException $error ) {
			// Otra escritura ganó entre la lectura y el guardado: el chat ya no está libre.
			return false;
		}
	}

	/**
	 * Registra y envía el aviso en una sola unidad: si el envío falla, el registro se deshace.
	 *
	 * @param int    $team Equipo.
	 * @param string $thread Hilo.
	 * @param int    $since Inicio de la espera.
	 * @param int    $waited Segundos esperados.
	 * @param int    $now Ahora.
	 * @return bool Si era el primer aviso de esta espera.
	 */
	private function warn( int $team, string $thread, int $since, int $waited, int $now ): bool {
		return $this->work->run_or_join(
			function () use ( $team, $thread, $since, $waited, $now ): bool {
				// Tomar el chat cancela el aviso: la lista de esperas pudo leerse antes de la toma.
				try {
					$current = $this->threads->get( $thread, $team );
				} catch ( Throwable $error ) {
					throw new RuntimeException( 'alert_unverified' );
				}
				if ( ! $current instanceof Conversation || ConversationState::Waiting !== $current->state || null !== $current->owner_id ) {
					return false;
				}
				if ( ! ( $this->alert )( $thread, $team, $since, $now ) ) {
					return false;
				}
				( $this->notify )( $team, $thread, $waited );
				return true;
			}
		);
	}

	/**
	 * Proyección pública de una persona.
	 *
	 * @param int                $id Persona.
	 * @param string             $name Nombre visible.
	 * @param Shift|null         $shift Horario, si existe.
	 * @param int                $load Chats que atiende.
	 * @param \DateTimeImmutable $now Instante.
	 * @return array{user_id:int,name:string,timezone:string,available:bool,configured:bool,windows:list<string>,on_duty:bool,load:int}
	 */
	private function member( int $id, string $name, ?Shift $shift, int $load, \DateTimeImmutable $now ): array {
		return array(
			'user_id'    => $id,
			'name'       => $name,
			'timezone'   => $shift?->timezone ?? self::DEFAULT_ZONE,
			'available'  => $shift?->available ?? false,
			'configured' => null !== $shift,
			'windows'    => $shift?->window_strings() ?? array(),
			'on_duty'    => ! $this->is_closed( $now ) && ( $shift?->on_duty( $now ) ?? false ),
			'load'       => $load,
		);
	}

	/**
	 * Si ese instante cae en un día sin atención.
	 *
	 * @param \DateTimeImmutable $at Instante.
	 */
	private function is_closed( \DateTimeImmutable $at ): bool {
		return null !== $this->closed && true === ( $this->closed )( $at->setTimezone( new \DateTimeZone( BusinessHours::ZONE ) ) );
	}
}
