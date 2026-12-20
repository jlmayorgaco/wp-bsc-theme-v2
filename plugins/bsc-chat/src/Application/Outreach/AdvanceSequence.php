<?php
/**
 * Avanza una secuencia de dos mensajes.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\Sequence;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\FollowupStore;
use Closure;
use Throwable;

/**
 * Cada mensaje es un trabajo de la agenda (OUT02), así que permiso, baja, incidencia, horario y tope semanal se reaplican al
 * vencer. Esta clase solo añade la cuenta (nunca más de dos), la espera y las paradas: compra, respuesta, baja o reclamo.
 *
 * Flujo: `start` agenda el primero; el transporte llama `before_send` y, con `send`, envía y informa con `finished`; al enviar el
 * primero se agenda el segundo para después de la espera (dentro del horario). Un envío ambiguo cuenta como enviado: no se
 * repite. Quien detecta una respuesta, una baja, una compra o un reclamo puede llamar `stop` sin esperar al vencimiento.
 *
 * El estado vive fuera: `$load( scope, id )` devuelve la fila o null y `$save( scope, fila )` la guarda; ambos se ejecutan dentro
 * de la transacción de la agenda. `$facts( scope, thread_id )` devuelve los hechos de {@see Sequence}.
 */
final readonly class AdvanceSequence {
	/**
	 * Lee los hechos de la persona.
	 *
	 * @var Closure
	 */
	private Closure $facts;
	/**
	 * Lee el estado de una secuencia.
	 *
	 * @var Closure
	 */
	private Closure $load;
	/**
	 * Guarda el estado de una secuencia.
	 *
	 * @var Closure
	 */
	private Closure $save;

	/**
	 * Recibe las dependencias.
	 *
	 * @param FollowupStore    $store Agenda (transacción y trabajos).
	 * @param Clock            $clock Reloj UTC.
	 * @param ScheduleFollowup $agenda Agenda de seguimientos.
	 * @param Sequence         $sequence Reglas de la secuencia.
	 * @param callable         $facts Hechos de la persona (ámbito, hilo).
	 * @param callable         $load Lectura del estado (ámbito, id).
	 * @param callable         $save Escritura del estado (ámbito, fila).
	 */
	public function __construct( private FollowupStore $store, private Clock $clock, private ScheduleFollowup $agenda, private Sequence $sequence, callable $facts, callable $load, callable $save ) {
		$this->facts = Closure::fromCallable( $facts );
		$this->load  = Closure::fromCallable( $load );
		$this->save  = Closure::fromCallable( $save );
	}

	/**
	 * Abre la secuencia y agenda el primer mensaje.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param array<string,mixed>                        $request `id` (UUID de la secuencia), `thread_id`, `purpose` (`cart`, `replenish` o `review`) y `due_at` (UTC, `Y-m-d\TH:i:s\Z`).
	 * @return array<string,mixed> Estado de la secuencia.
	 * @throws OperationRejected `invalid_request` o `conflict`.
	 */
	public function start( array $scope, array $request ): array {
		if ( ! is_string( $request['id'] ?? null ) || ! self::uuid( $request['id'] ) || ! is_string( $request['thread_id'] ?? null ) || ! self::uuid( $request['thread_id'] )
			|| ! in_array( $request['purpose'] ?? null, array( 'cart', 'replenish', 'review' ), true )
			|| ! is_string( $request['due_at'] ?? null ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $this->store->transaction(
			function () use ( $scope, $request ): array {
				$state = ( $this->load )( $scope, $request['id'] );
				if ( null !== $state ) {
					if ( $state['thread_id'] !== $request['thread_id'] || $state['purpose'] !== $request['purpose'] ) {
						throw new OperationRejected( 'conflict' );
					}
					return $state;
				}
				$this->schedule( $scope, $request['id'], 1, $request['thread_id'], $request['purpose'], $request['due_at'] );
				$state = array(
					'id'            => $request['id'],
					'thread_id'     => $request['thread_id'],
					'purpose'       => $request['purpose'],
					'status'        => 'active',
					'sent'          => 0,
					'reserved'      => 0,
					'started_at'    => $this->clock->now()->getTimestamp(),
					'first_sent_at' => null,
					'stop_reason'   => null,
				);
				( $this->save )( $scope, $state );
				return $state;
			}
		);
	}

	/**
	 * Última comprobación antes de entregar el mensaje que toca al transporte.
	 *
	 * Estados: `send` (hay `step` y `job_id`), `wait` (aún no vence), `stopped` (con `reason`), `done`, `in_flight` (hay un envío sin
	 * cerrar), `none` (no existe) y `error` (fuente de hechos caída o fuera de contrato: no se envía ni se detiene nada).
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Secuencia.
	 * @return array{status:string,reason:string,step:int,job_id:string}
	 */
	public function before_send( array $scope, string $id ): array {
		return $this->store->transaction(
			function () use ( $scope, $id ): array {
				$state = ( $this->load )( $scope, $id );
				if ( null === $state ) {
					return self::answer( 'none', 'not_found', 0, '' );
				}
				if ( 'active' !== $state['status'] ) {
					return self::answer( 'done' === $state['status'] ? 'done' : 'stopped', (string) $state['stop_reason'], (int) $state['sent'], '' );
				}
				if ( $state['reserved'] > 0 ) {
					return self::answer( 'in_flight', 'reserved', (int) $state['reserved'], '' );
				}
				if ( ! Sequence::may_send( (int) $state['sent'] ) ) {
					return self::answer( 'done', 'limit', (int) $state['sent'], '' );
				}
				$step   = (int) $state['sent'] + 1;
				$job_id = self::job_id( $id, $step );
				try {
					$facts = ( $this->facts )( $scope, $state['thread_id'] );
				} catch ( Throwable ) {
					$facts = null;
				}
				if ( ! is_array( $facts ) || ! Sequence::valid( $facts ) ) {
					return self::answer( 'error', 'facts_unavailable', $step, $job_id );
				}
				$since = 1 === $step ? (int) $state['started_at'] : (int) $state['first_sent_at'];
				$stop  = Sequence::stop_reason( $facts, $since );
				if ( null !== $stop ) {
					$this->halt( $scope, $state, $stop );
					return self::answer( 'stopped', $stop, $step, $job_id );
				}
				if ( 2 === $step ) {
					try {
						$this->ensure_second( $scope, $state );
					} catch ( OperationRejected ) {
						return self::answer( 'error', 'schedule_failed', $step, $job_id );
					}
				}
				try {
					$job = $this->agenda->due( $scope, $job_id );
				} catch ( OperationRejected $rejected ) {
					return 'not_due' === $rejected->reason
						? self::answer( 'wait', 'not_due', $step, $job_id )
						: self::answer( 'none', $rejected->reason, $step, $job_id );
				}
				if ( 'blocked' === $job['status'] ) {
					// En la agenda un bloqueo es definitivo: la secuencia termina aquí y no hay segundo intento.
					$reason = match ( $job['reason'] ) {
						'permission_missing' => 'opted_out',
						'attention_pending' => 'open_issue',
						'commerce_changed' => 'purchased',
						default => 'blocked',
					};
					$this->halt( $scope, $state, $reason );
					return self::answer( 'stopped', $reason, $step, $job_id );
				}
				if ( 'held' !== $job['status'] || 'allowed' !== $job['reason'] ) {
					return self::answer( 'wait', (string) $job['reason'], $step, $job_id );
				}
				$state['reserved'] = $step;
				( $this->save )( $scope, $state );
				return self::answer( 'send', 'allowed', $step, $job_id );
			}
		);
	}

	/**
	 * Cierra el envío con su resultado.
	 *
	 * `sent` y `ambiguous` cuentan como enviado (no se repite); `failed` y `aborted` devuelven la reserva y el mismo mensaje
	 * podrá intentarse de nuevo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Secuencia.
	 * @param string                                     $outcome `sent`, `ambiguous`, `failed` o `aborted`.
	 * @return string `recorded`, `released` o `not_held`.
	 */
	public function finished( array $scope, string $id, string $outcome ): string {
		return $this->store->transaction(
			function () use ( $scope, $id, $outcome ): string {
				$state = ( $this->load )( $scope, $id );
				if ( null === $state || (int) $state['reserved'] < 1 || ! in_array( $outcome, array( 'sent', 'ambiguous', 'failed', 'aborted' ), true ) ) {
					return 'not_held';
				}
				$step              = (int) $state['reserved'];
				$state['reserved'] = 0;
				if ( in_array( $outcome, array( 'failed', 'aborted' ), true ) ) {
					( $this->save )( $scope, $state );
					return 'released';
				}
				$state['sent'] = $step;
				if ( 1 === $step ) {
					$state['first_sent_at'] = $this->clock->now()->getTimestamp();
				}
				if ( ! Sequence::may_send( (int) $state['sent'] ) && 'active' === $state['status'] ) {
					$state['status']      = 'done';
					$state['stop_reason'] = 'completed';
				}
				// Primero queda constancia del envío; el segundo se agenda después y se puede reparar en `before_send`.
				( $this->save )( $scope, $state );
				if ( 'active' === $state['status'] ) {
					try {
						$this->ensure_second( $scope, $state );
					} catch ( OperationRejected ) {
						return 'recorded'; // Queda sin trabajo; `before_send` lo repara.
					}
				}
				return 'recorded';
			}
		);
	}

	/**
	 * Detiene la secuencia sin esperar al vencimiento (respuesta, baja, compra o reclamo).
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado por el servidor.
	 * @param string                                     $id Secuencia.
	 * @param string                                     $reason Uno de {@see Sequence::REASONS}.
	 * @return array<string,mixed>|null Estado resultante, o null si no existe.
	 * @throws OperationRejected `invalid_request` si el motivo es desconocido.
	 */
	public function stop( array $scope, string $id, string $reason ): ?array {
		if ( ! in_array( $reason, Sequence::REASONS, true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $this->store->transaction(
			function () use ( $scope, $id, $reason ): ?array {
				$state = ( $this->load )( $scope, $id );
				if ( null !== $state && 'active' === $state['status'] ) {
					$state = $this->halt( $scope, $state, $reason );
				}
				return $state;
			}
		);
	}

	/**
	 * Termina la secuencia y cancela lo que quede pendiente en la agenda.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $state Estado.
	 * @param string                                     $reason Motivo.
	 * @return array<string,mixed> Estado guardado.
	 */
	private function halt( array $scope, array $state, string $reason ): array {
		foreach ( array( 1, 2 ) as $step ) {
			$job = $this->store->find( $scope, self::job_id( $state['id'], $step ) );
			if ( null === $job || ! in_array( $job['status'] ?? null, array( 'scheduled', 'held', 'blocked' ), true ) ) {
				continue;
			}
			$job['status'] = 'cancelled';
			$job['reason'] = match ( $reason ) {
				'opted_out' => 'permission_missing',
				'purchased' => 'commerce_changed',
				default => 'attention_pending',
			};
			$job['version'] = (int) $job['version'] + 1;
			$this->store->save_job( $scope, $job );
		}
		$state['status']      = 'stopped';
		$state['stop_reason'] = $reason;
		( $this->save )( $scope, $state );
		return $state;
	}

	/**
	 * Asegura que el segundo mensaje tenga su trabajo, con la espera contada desde el envío del primero.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $state Estado con el primero ya enviado.
	 * @throws OperationRejected Si la agenda lo rechaza.
	 */
	private function ensure_second( array $scope, array $state ): void {
		if ( 1 !== (int) $state['sent'] || ! is_int( $state['first_sent_at'] ) ) {
			return;
		}
		$due = Campaign::window_start( $this->sequence->second_due( $state['first_sent_at'] ) );
		$this->schedule( $scope, $state['id'], 2, $state['thread_id'], $state['purpose'], gmdate( 'Y-m-d\\TH:i:s\\Z', $due ) );
	}

	/**
	 * Agenda el trabajo de un paso con clave estable (repetirlo no duplica).
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Secuencia.
	 * @param int                                        $step Paso.
	 * @param string                                     $thread Hilo.
	 * @param string                                     $purpose Propósito de agenda.
	 * @param string                                     $due_at Vencimiento.
	 * @throws OperationRejected Si la agenda lo rechaza.
	 */
	private function schedule( array $scope, string $id, int $step, string $thread, string $purpose, string $due_at ): void {
		$this->agenda->handle(
			$scope,
			array(
				'id'        => self::job_id( $id, $step ),
				'thread_id' => $thread,
				'purpose'   => $purpose,
				'due_at'    => $due_at,
			),
			'sequence:' . $id . ':' . $step
		);
	}

	/**
	 * Identificador del trabajo de un paso.
	 *
	 * @param string $id Secuencia.
	 * @param int    $step Paso, 1 o 2.
	 */
	public static function job_id( string $id, int $step ): string {
		$h = hash( 'sha256', 'sequence|' . $id . '|' . $step );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}

	/**
	 * Arma la respuesta de `before_send`.
	 *
	 * @param string $status Estado.
	 * @param string $reason Motivo.
	 * @param int    $step Paso.
	 * @param string $job_id Trabajo.
	 * @return array{status:string,reason:string,step:int,job_id:string}
	 */
	private static function answer( string $status, string $reason, int $step, string $job_id ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
			'step'   => $step,
			'job_id' => $job_id,
		);
	}

	/**
	 * Comprueba el formato del identificador.
	 *
	 * @param string $id Identificador.
	 */
	private static function uuid( string $id ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id );
	}
}
