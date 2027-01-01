<?php
/**
 * Programa, pausa, reanuda, reprograma, avanza y cancela una campaña.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\ControlGroup;
use BSC\Chat\Ports\CampaignBacklog;
use BSC\Chat\Ports\CampaignEditor;
use BSC\Chat\Ports\CampaignStore;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\FollowupStore;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Cada persona de la audiencia recibe UN trabajo vigente en la agenda de OUT02 ({@see ScheduleFollowup}); nada sale por otro
 * camino. Esa agenda, al vencer, vuelve a leer permiso, baja, incidencia abierta, horario y el tope de promociones en siete días
 * ({@see \BSC\Chat\Domain\Outreach\ContactPolicy}). Esta clase añade lo propio de una campaña:
 *
 *  - Al programar y al reanudar relee, para cada persona, la autorización vigente, las compras y las respuestas desde que se armó
 *    la audiencia: quien pidió la baja, ya no tiene permiso, compró o contestó **queda fuera** (`skipped`, con el motivo).
 *  - Grupo de control (MKT10/MKT14): quien cae en él queda `skipped` con `control_group` y sin trabajo en ningún canal. La
 *    pertenencia se guarda con la persona: sobrevive al reinicio y a un cambio posterior de la proporción.
 *  - Aprobación (`$approval`): presupuesto, tope de personas y plantilla aprobada. Se comprueba al programar, al reanudar y otra
 *    vez antes de evaluar cada trabajo vencido.
 *  - Tope compartido con los correos del tema (`$cap`), además del de la agenda.
 *  - La salida se aplaza al horario permitido (9:00 a 19:00, America/Bogota). Fuera de él no se evalúa nada (`deferred_hours`).
 *    Un trabajo atrasado más de {@see self::STALE_AFTER} segundos no despierta: se cancela con `expired_window`.
 *  - Pausar cancela lo pendiente y deja lo que está en curso para conciliar; reanudar crea un trabajo nuevo y único.
 *  - Repetir {@see self::schedule()} no duplica: la clave del trabajo es estable por campaña y persona.
 *
 * El propósito del trabajo es `replenish` mientras la agenda no tenga uno propio de campaña (decisión pendiente en
 * docs/chat-bsc/evidencia/MKT01.md). `buyers( int $since, ?int $product, ?int $category ): list<int>` es la misma función de
 * compras de {@see BuildAudience}.
 */
final class ScheduleCampaign {
	/** Propósito de agenda con el que se programa (comercial, solo WhatsApp). */
	public const PURPOSE = 'replenish';
	/** Atraso máximo tolerado antes de dar por vencida una salida (72 horas). */
	public const STALE_AFTER = 259200;

	/**
	 * Compras desde un instante.
	 *
	 * @var Closure(int,?int,?int):mixed
	 */
	private Closure $buyers;

	/**
	 * Inyecta las dependencias.
	 *
	 * @param CampaignStore     $store Campañas.
	 * @param FollowupStore     $followups Agenda de OUT02 (lectura y cancelación de trabajos).
	 * @param ScheduleFollowup  $agenda Agenda de OUT02 (alta y reevaluación).
	 * @param Clock             $clock Reloj UTC.
	 * @param callable          $buyers `fn( int $since, ?int $product, ?int $category ): list<int>`.
	 * @param ControlGroup|null $control Reparto del grupo de control; null lo deja apagado.
	 * @param Closure|null      $approval `fn( array $scope, Campaign $campaign, int $recipients ): string` motivo de bloqueo o ''.
	 * @param Closure|null      $cap `fn( array $member ): string` '', `weekly_limit` o `cap_unknown`.
	 */
	public function __construct(
		private readonly CampaignStore $store,
		private readonly FollowupStore $followups,
		private readonly ScheduleFollowup $agenda,
		private readonly Clock $clock,
		callable $buyers,
		private readonly ?ControlGroup $control = null,
		private readonly ?Closure $approval = null,
		private readonly ?Closure $cap = null
	) {
		$this->buyers = Closure::fromCallable( $buyers );
	}

	/**
	 * Agenda un contacto por persona. Idempotente: una campaña ya programada se devuelve tal cual.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $campaign_id Campaña con audiencia armada.
	 * @param int|null                                   $expected_version Versión que vio quien lo pide.
	 * @return array{status:string,scheduled:int,skipped:array<string,int>,due_at:string|null,campaign:array<string,mixed>}
	 * @throws OperationRejected `not_found`, `conflict`, `unavailable`, `send_at_past` o el motivo de la aprobación.
	 */
	public function schedule( array $scope, string $campaign_id, ?int $expected_version = null ): array {
		return $this->store->transaction(
			function () use ( $scope, $campaign_id, $expected_version ): array {
				$campaign = $this->locked( $scope, $campaign_id );
				if ( Campaign::SCHEDULED === $campaign->state ) {
					return $this->summary( $scope, $campaign, 'exists' );
				}
				self::expect( $campaign, $expected_version );
				if ( Campaign::READY !== $campaign->state || null === $campaign->built_at ) {
					throw new OperationRejected( 'conflict' );
				}
				return $this->launch( $scope, $campaign, $this->store->members( $scope, $campaign->id, 'pending' ), '', 'scheduled' );
			}
		);
	}

	/**
	 * Lo que pasaría al programar, sin escribir nada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $campaign_id Campaña con audiencia armada.
	 * @return array{audience:int,excluded:array<string,int>,control:int,recipients:int,blocked:string}
	 * @throws OperationRejected `not_found`, `conflict` o `unavailable`.
	 */
	public function preview( array $scope, string $campaign_id ): array {
		return $this->store->transaction(
			function () use ( $scope, $campaign_id ): array {
				$campaign = $this->locked( $scope, $campaign_id );
				if ( Campaign::READY !== $campaign->state || null === $campaign->built_at ) {
					throw new OperationRejected( 'conflict' );
				}
				$pending  = $this->store->members( $scope, $campaign->id, 'pending' );
				$sorted   = $this->screen( $scope, $campaign, $pending );
				$excluded = array_count_values( array_column( $sorted['out'], 'reason' ) );
				ksort( $excluded );
				return array(
					'audience'   => count( $pending ),
					'excluded'   => $excluded,
					'control'    => $excluded['control_group'] ?? 0,
					'recipients' => count( $sorted['keep'] ),
					'blocked'    => $this->blocked( $scope, $campaign, count( $sorted['keep'] ) ),
				);
			}
		);
	}

	/**
	 * Indica si la clienta quedó en el grupo de control al programar: entonces no recibe ningún canal.
	 *
	 * Punto de conexión para `ChooseChannel`: su compuerta consulta aquí antes de WhatsApp y antes del correo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $campaign_id Campaña.
	 * @param int                                        $customer Cuenta de la tienda.
	 */
	public function held_out( array $scope, string $campaign_id, int $customer ): bool {
		foreach ( $this->store->members( $scope, $campaign_id, 'skipped' ) as $member ) {
			if ( $member['customer_id'] === $customer && 'control_group' === ( $member['reason'] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pausa: cancela los trabajos pendientes y deja para conciliar lo que ya está en curso. Idempotente.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $campaign_id Campaña programada.
	 * @param int|null                                   $expected_version Versión que vio quien lo pide.
	 * @return array{status:string,cancelled_jobs:int,in_flight:int,campaign:array<string,mixed>}
	 * @throws OperationRejected `not_found` o `conflict`.
	 */
	public function pause( array $scope, string $campaign_id, ?int $expected_version = null ): array {
		return $this->store->transaction(
			function () use ( $scope, $campaign_id, $expected_version ): array {
				$campaign = $this->locked( $scope, $campaign_id );
				if ( Campaign::PAUSED === $campaign->state ) {
					return array(
						'status'         => 'paused',
						'cancelled_jobs' => 0,
						'in_flight'      => count( $this->store->members( $scope, $campaign->id, 'scheduled' ) ),
						'campaign'       => $campaign->to_array(),
					);
				}
				self::expect( $campaign, $expected_version );
				$now = $this->clock->now()->getTimestamp();
				try {
					$next = $campaign->paused( $now );
				} catch ( InvalidArgumentException ) {
					throw new OperationRejected( 'conflict' );
				}
				$jobs      = 0;
				$in_flight = 0;
				foreach ( $this->store->members( $scope, $campaign->id, 'scheduled' ) as $member ) {
					$outcome    = $this->stop( $scope, $campaign, $member, 'pending', 'paused', 'campaign_paused', $now );
					$jobs      += 'cancelled' === $outcome ? 1 : 0;
					$in_flight += 'in_flight' === $outcome ? 1 : 0;
				}
				$this->store->update( $next, $campaign->version );
				return array(
					'status'         => 'paused',
					'cancelled_jobs' => $jobs,
					'in_flight'      => $in_flight,
					'campaign'       => $next->to_array(),
				);
			}
		);
	}

	/**
	 * Reanuda: crea un trabajo nuevo solo para quien quedó pendiente al pausar. Lo que estaba en curso no se repite.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $campaign_id Campaña en pausa.
	 * @param int|null                                   $expected_version Versión que vio quien lo pide.
	 * @return array{status:string,scheduled:int,skipped:array<string,int>,due_at:string|null,campaign:array<string,mixed>}
	 * @throws OperationRejected `not_found`, `conflict`, `unavailable`, `send_at_past` o el motivo de la aprobación.
	 */
	public function resume( array $scope, string $campaign_id, ?int $expected_version = null ): array {
		return $this->store->transaction(
			function () use ( $scope, $campaign_id, $expected_version ): array {
				$campaign = $this->locked( $scope, $campaign_id );
				if ( Campaign::SCHEDULED === $campaign->state ) {
					return $this->summary( $scope, $campaign, 'exists' );
				}
				self::expect( $campaign, $expected_version );
				if ( Campaign::PAUSED !== $campaign->state ) {
					throw new OperationRejected( 'conflict' );
				}
				return $this->launch( $scope, $campaign, $this->store->members( $scope, $campaign->id, 'pending' ), ':r' . $campaign->version, 'scheduled' );
			}
		);
	}

	/**
	 * Cambia la salida de una campaña en pausa. Los trabajos se crean al reanudar, así que nunca hay dos vigentes.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $campaign_id Campaña en pausa.
	 * @param int                                        $send_at Salida nueva, UTC.
	 * @param int|null                                   $expected_version Versión que vio quien lo pide.
	 * @return array{status:string,campaign:array<string,mixed>}
	 * @throws OperationRejected `not_found`, `conflict`, `invalid_request` o `unavailable`.
	 */
	public function reschedule( array $scope, string $campaign_id, int $send_at, ?int $expected_version = null ): array {
		if ( ! $this->store instanceof CampaignEditor ) {
			throw new OperationRejected( 'unavailable' );
		}
		$editor = $this->store;
		return $this->store->transaction(
			function () use ( $editor, $scope, $campaign_id, $send_at, $expected_version ): array {
				$campaign = $this->locked( $scope, $campaign_id );
				self::expect( $campaign, $expected_version );
				if ( Campaign::PAUSED !== $campaign->state ) {
					throw new OperationRejected( 'conflict' );
				}
				try {
					$next = $campaign->moved_to( $send_at, $this->clock->now()->getTimestamp() );
				} catch ( InvalidArgumentException ) {
					throw new OperationRejected( 'invalid_request' );
				}
				$editor->revise( $next, $campaign->version );
				return array(
					'status'   => 'paused',
					'campaign' => $next->to_array(),
				);
			}
		);
	}

	/**
	 * Pasada de la tarea periódica: avanza las programadas y concilia las pausadas o canceladas que dejaron envíos en curso. Un
	 * error en una campaña no detiene a las demás.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param Closure                                    $failed `fn(): void`, se llama por cada campaña que no se pudo avanzar.
	 */
	public function sweep( array $scope, Closure $failed ): void {
		$ids = array_map( static fn( Campaign $campaign ): string => $campaign->id, $this->store->list( $scope, Campaign::SCHEDULED, 50 ) );
		if ( $this->store instanceof CampaignBacklog ) {
			$ids = array_merge( $ids, $this->store->unsettled( $scope ) );
		}
		foreach ( $ids as $id ) {
			try {
				$this->advance( $scope, $id );
			} catch ( Throwable ) {
				$failed();
			}
		}
	}

	/**
	 * Avanza una campaña programada: evalúa los trabajos vencidos con el motor de contacto y refleja su resultado. En pausa o
	 * cancelada solo concilia lo que quedó en curso, sin evaluar nada.
	 *
	 * Fuera del horario permitido no evalúa nada. Cierra la campaña cuando nadie queda pendiente.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $campaign_id Campaña.
	 * @return array{status:string,counts:array<string,int>,campaign:array<string,mixed>}
	 * @throws OperationRejected `not_found`.
	 */
	public function advance( array $scope, string $campaign_id ): array {
		return $this->store->transaction(
			function () use ( $scope, $campaign_id ): array {
				$campaign = $this->locked( $scope, $campaign_id );
				$now      = $this->clock->now()->getTimestamp();
				if ( Campaign::PAUSED === $campaign->state || Campaign::CANCELLED === $campaign->state ) {
					foreach ( $this->store->members( $scope, $campaign->id, 'scheduled' ) as $member ) {
						$this->stop( $scope, $campaign, $member, 'cancelled', Campaign::PAUSED === $campaign->state ? 'campaign_paused' : 'campaign_cancelled', 'cancelled_by_operator', $now );
					}
				}
				if ( Campaign::SCHEDULED !== $campaign->state ) {
					return array(
						'status'   => $campaign->state,
						'counts'   => $this->count( $this->store->members( $scope, $campaign->id ) ),
						'campaign' => $campaign->to_array(),
					);
				}
				$in_hours  = Campaign::in_window( $now );
				$scheduled = $this->store->members( $scope, $campaign->id, 'scheduled' );
				$replied   = $this->replied( $scope, $campaign, $scheduled );
				// El tope de personas y el presupuesto se miden sobre toda la audiencia contactable, no sobre lo que falta.
				$recipients = count( array_filter( $this->store->members( $scope, $campaign->id ), static fn( array $member ): bool => 'skipped' !== $member['state'] ) );
				$blocked    = array() === $scheduled ? '' : $this->blocked( $scope, $campaign, $recipients );
				foreach ( $scheduled as $member ) {
					$this->follow( $scope, $campaign, $member, $in_hours, $now, $replied, $blocked );
				}
				$counts = $this->count( $this->store->members( $scope, $campaign->id ) );
				$open   = ( $counts['pending'] ?? 0 ) + ( $counts['scheduled'] ?? 0 );
				if ( 0 === $open ) {
					$campaign = $campaign->completed( $now );
					$this->store->update( $campaign, $campaign->version - 1 );
				}
				return array(
					'status'   => $campaign->state,
					'counts'   => $counts,
					'campaign' => $campaign->to_array(),
				);
			}
		);
	}

	/**
	 * Cancela la campaña y los trabajos aún abiertos de su audiencia. Lo que está en curso queda para conciliar. Idempotente.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $campaign_id Campaña.
	 * @param int|null                                   $expected_version Versión que vio quien lo pide.
	 * @return array{status:string,cancelled_jobs:int,campaign:array<string,mixed>}
	 * @throws OperationRejected `not_found` o `conflict` (ya cerrada).
	 */
	public function cancel( array $scope, string $campaign_id, ?int $expected_version = null ): array {
		return $this->store->transaction(
			function () use ( $scope, $campaign_id, $expected_version ): array {
				$campaign = $this->locked( $scope, $campaign_id );
				if ( Campaign::CANCELLED === $campaign->state ) {
					return array(
						'status'         => 'cancelled',
						'cancelled_jobs' => 0,
						'campaign'       => $campaign->to_array(),
					);
				}
				self::expect( $campaign, $expected_version );
				$now  = $this->clock->now()->getTimestamp();
				$jobs = 0;
				try {
					$next = $campaign->cancelled( $now );
				} catch ( InvalidArgumentException ) {
					throw new OperationRejected( 'conflict' );
				}
				foreach ( $this->store->members( $scope, $campaign->id ) as $member ) {
					if ( 'pending' === $member['state'] ) {
						$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'cancelled', 'campaign_cancelled', $member['job_id'] ?? null, $now );
					} elseif ( 'scheduled' === $member['state'] ) {
						$jobs += 'cancelled' === $this->stop( $scope, $campaign, $member, 'cancelled', 'campaign_cancelled', 'cancelled_by_operator', $now ) ? 1 : 0;
					}
				}
				$this->store->update( $next, $campaign->version );
				return array(
					'status'         => 'cancelled',
					'cancelled_jobs' => $jobs,
					'campaign'       => $next->to_array(),
				);
			}
		);
	}

	/**
	 * Lee la campaña bloqueada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $campaign_id Campaña.
	 * @throws OperationRejected `not_found`.
	 */
	private function locked( array $scope, string $campaign_id ): Campaign {
		return $this->store->find( $scope, $campaign_id, true ) ?? throw new OperationRejected( 'not_found' );
	}

	/**
	 * Exige la versión que vio quien pide el cambio.
	 *
	 * @param Campaign $campaign Campaña bloqueada.
	 * @param int|null $version Versión esperada; null no la exige (procesos internos).
	 * @throws OperationRejected `conflict`.
	 */
	private static function expect( Campaign $campaign, ?int $version ): void {
		if ( null !== $version && $campaign->version !== $version ) {
			throw new OperationRejected( 'conflict' );
		}
	}

	/**
	 * Separa, sin escribir, quién puede recibir de quién queda fuera y por qué.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param Campaign                                   $campaign Campaña con audiencia armada.
	 * @param list<array<string,mixed>>                  $pending Personas por programar.
	 * @return array{keep:list<array<string,mixed>>,out:list<array{identity_id:string,reason:string}>}
	 * @throws OperationRejected `unavailable` si no se puede releer.
	 */
	private function screen( array $scope, Campaign $campaign, array $pending ): array {
		$keep = array();
		$out  = array();
		$ids  = array_column( $pending, 'identity_id' );
		try {
			$allowed   = array_flip( array_column( $this->store->people( $scope, max( 1, count( $pending ) ), null, $ids ), 'identity_id' ) );
			$purchased = array_flip( $this->ids( ( $this->buyers )( (int) $campaign->built_at, null, null ) ) );
			$replied   = $this->replied( $scope, $campaign, $pending );
			if ( null === $replied ) {
				throw new InvalidArgumentException( 'bad_source' );
			}
			foreach ( $pending as $member ) {
				$why = match ( true ) {
					! isset( $allowed[ $member['identity_id'] ] ) => 'permission_missing',
					isset( $purchased[ $member['customer_id'] ] ) => 'purchased',
					isset( $replied[ $member['identity_id'] ] )   => 'replied',
					// Quien ya pasó el reparto y quedó en pausa no se vuelve a sortear.
					'paused' !== ( $member['reason'] ?? null ) && null !== $this->control && $this->control->holds_out( $campaign->id, ControlGroup::customer_key( $member['customer_id'] ) ) => 'control_group',
					default                                       => '',
				};
				if ( '' === $why ) {
					$keep[] = $member;
				} else {
					$out[] = array(
						'identity_id' => $member['identity_id'],
						'reason'      => $why,
					);
				}
			}
		} catch ( Throwable ) {
			throw new OperationRejected( 'unavailable' ); // Sin poder releer, no se contacta a nadie.
		}
		return array(
			'keep' => $keep,
			'out'  => $out,
		);
	}

	/**
	 * Identidades que escribieron después de armarse la audiencia, o null si no se pudo leer.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param Campaign                                   $campaign Campaña.
	 * @param list<array<string,mixed>>                  $members Personas a revisar.
	 * @return array<string,int>|null
	 */
	private function replied( array $scope, Campaign $campaign, array $members ): ?array {
		if ( array() === $members ) {
			return array();
		}
		try {
			$rows = $this->store->people( $scope, count( $members ), (int) $campaign->built_at + 1, array_column( $members, 'identity_id' ) );
		} catch ( Throwable ) {
			return null;
		}
		return array_flip( array_column( $rows, 'identity_id' ) );
	}

	/**
	 * Motivo por el que la campaña no puede salir, o cadena vacía. Un fallo de la comprobación también bloquea.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param Campaign                                   $campaign Campaña.
	 * @param int                                        $recipients Personas que recibirían.
	 */
	private function blocked( array $scope, Campaign $campaign, int $recipients ): string {
		if ( null === $this->approval ) {
			return '';
		}
		try {
			$reason = ( $this->approval )( $scope, $campaign, $recipients );
		} catch ( Throwable ) {
			return 'approval_unavailable';
		}
		return is_string( $reason ) ? $reason : 'approval_unavailable';
	}

	/**
	 * Crea los trabajos y deja la campaña programada. Comprueba todo antes de la primera escritura.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param Campaign                                   $campaign Campaña lista o en pausa.
	 * @param list<array<string,mixed>>                  $pending Personas por programar.
	 * @param string                                     $generation Sufijo de la tanda; vacío en la primera.
	 * @param string                                     $status Estado del resumen.
	 * @return array{status:string,scheduled:int,skipped:array<string,int>,due_at:string|null,campaign:array<string,mixed>}
	 * @throws OperationRejected Si la salida venció o la aprobación la bloquea.
	 */
	private function launch( array $scope, Campaign $campaign, array $pending, string $generation, string $status ): array {
		$now = $this->clock->now()->getTimestamp();
		if ( $campaign->send_at < $now - self::STALE_AFTER ) {
			throw new OperationRejected( 'send_at_past' );
		}
		$due     = Campaign::window_start( max( $campaign->send_at, $now ) );
		$sorted  = $this->screen( $scope, $campaign, $pending );
		$already = array_filter( $this->store->members( $scope, $campaign->id ), static fn( array $member ): bool => in_array( $member['state'], array( 'scheduled', 'sent' ), true ) );
		$blocked = $this->blocked( $scope, $campaign, count( $sorted['keep'] ) + count( $already ) );
		if ( '' !== $blocked ) {
			throw new OperationRejected( $blocked );
		}
		foreach ( $sorted['out'] as $member ) {
			$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'skipped', $member['reason'], null, $now );
		}
		foreach ( $sorted['keep'] as $member ) {
			$this->enqueue( $scope, $campaign, $member, $due, $now, $generation );
		}
		$this->store->update( $campaign->scheduled( $now ), $campaign->version );
		return $this->summary( $scope, $this->store->find( $scope, $campaign->id ) ?? $campaign, $status, gmdate( 'Y-m-d\TH:i:s\Z', $due ) );
	}

	/**
	 * Crea el trabajo de una persona y la marca como programada, o la deja fuera si la agenda lo rechaza.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param Campaign                                   $campaign Campaña.
	 * @param array<string,mixed>                        $member Persona.
	 * @param int                                        $due Salida, UTC.
	 * @param int                                        $now Instante UTC.
	 * @param string                                     $generation Sufijo de la tanda.
	 */
	private function enqueue( array $scope, Campaign $campaign, array $member, int $due, int $now, string $generation ): void {
		$job = array(
			'id'        => PlanReorder::job_id( $member['thread_id'], 'campaign', $campaign->id . $generation ),
			'thread_id' => $member['thread_id'],
			'purpose'   => self::PURPOSE,
			'due_at'    => gmdate( 'Y-m-d\TH:i:s\Z', $due ),
		);
		$key = 'campaign:' . substr( hash( 'sha256', $campaign->id . '|' . $member['identity_id'] . $generation ), 0, 48 );
		try {
			$saved = $this->agenda->handle( $scope, $job, $key );
		} catch ( OperationRejected $rejected ) {
			if ( 'conflict' === $rejected->reason ) {
				$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'scheduled', 'exists', $job['id'], $now );
				return;
			}
			$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'skipped', 'agenda_rejected', null, $now );
			return;
		}
		$closed = 'cancelled' === ( $saved['status'] ?? null );
		$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], $closed ? 'cancelled' : 'scheduled', $closed ? 'cancelled_earlier' : 'draft', $job['id'], $now );
	}

	/**
	 * Detiene el trabajo de una persona programada. Lo enviado se respeta y lo incierto queda para conciliar, nunca se repite.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param Campaign                                   $campaign Campaña.
	 * @param array<string,mixed>                        $member Persona programada.
	 * @param string                                     $state Estado con el que queda si el trabajo se detiene.
	 * @param string                                     $reason Motivo con el que queda la persona.
	 * @param string                                     $cause Causa que se registra en la agenda.
	 * @param int                                        $now Instante UTC.
	 * @return string `cancelled`, `in_flight` o `settled` (ya tenía resultado).
	 */
	private function stop( array $scope, Campaign $campaign, array $member, string $state, string $reason, string $cause, int $now ): string {
		$job_id = $member['job_id'] ?? null;
		$job    = is_string( $job_id ) ? $this->followups->find( $scope, $job_id ) : null;
		$status = (string) ( $job['status'] ?? '' );
		if ( in_array( $status, array( 'sent', 'blocked', 'failed', 'cancelled' ), true ) ) {
			$final = match ( $status ) {
				'sent'    => 'sent',
				'blocked' => 'blocked',
				default   => 'cancelled',
			};
			$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], $final, (string) ( $job['reason'] ?? '' ), $job_id, $now );
			return 'settled';
		}
		if ( 'uncertain' === $status || ( null !== $job && ! PlanReorder::cancel_job( $this->followups, $scope, (string) $job_id, $cause ) ) ) {
			$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'scheduled', 'reconcile', $job_id, $now );
			return 'in_flight';
		}
		// Quien vuelve a `pending` no conserva el trabajo cancelado: al reanudar recibe uno nuevo.
		$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], $state, $reason, 'pending' === $state ? null : $job_id, $now );
		return null === $job ? 'settled' : 'cancelled';
	}

	/**
	 * Refleja en la persona el estado de su trabajo y, si vence, lo evalúa.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param Campaign                                   $campaign Campaña.
	 * @param array<string,mixed>                        $member Persona programada.
	 * @param bool                                       $in_hours Si ahora es horario permitido.
	 * @param int                                        $now Instante UTC.
	 * @param array<string,int>|null                     $replied Identidades que contestaron; null si no se pudo leer.
	 * @param string                                     $blocked Motivo por el que la campaña ya no puede salir.
	 */
	private function follow( array $scope, Campaign $campaign, array $member, bool $in_hours, int $now, ?array $replied, string $blocked ): void {
		$job_id = $member['job_id'] ?? null;
		$job    = is_string( $job_id ) ? $this->followups->find( $scope, $job_id ) : null;
		if ( null === $job ) {
			$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'cancelled', 'job_missing', null, $now );
			return;
		}
		$due = strtotime( (string) ( $job['due_at'] ?? '' ) );
		if ( in_array( $job['status'] ?? null, array( 'scheduled', 'held' ), true ) && false !== $due ) {
			if ( $due < $now - self::STALE_AFTER ) {
				$this->stop( $scope, $campaign, $member, 'cancelled', 'expired_window', 'expired_window', $now );
				return;
			}
			if ( isset( $replied[ $member['identity_id'] ] ) ) {
				$this->stop( $scope, $campaign, $member, 'cancelled', 'replied', 'replied', $now );
				return;
			}
			if ( $due <= $now ) {
				if ( ! $in_hours ) {
					$this->touch( $scope, $campaign, $member, 'deferred_hours', (string) $job_id, $now );
					return;
				}
				if ( '' !== $blocked ) {
					if ( 'approval_unavailable' === $blocked ) {
						$this->touch( $scope, $campaign, $member, $blocked, (string) $job_id, $now );
						return;
					}
					$this->stop( $scope, $campaign, $member, 'cancelled', $blocked, $blocked, $now );
					return;
				}
				$cap = null === $replied ? 'evidence_missing' : $this->capped( $member );
				if ( 'weekly_limit' === $cap ) {
					$this->stop( $scope, $campaign, $member, 'blocked', 'weekly_limit', 'weekly_limit', $now );
					return;
				}
				if ( '' !== $cap ) {
					$this->touch( $scope, $campaign, $member, $cap, (string) $job_id, $now );
					return;
				}
				try {
					$job = $this->agenda->due( $scope, (string) $job_id );
				} catch ( OperationRejected ) {
					return; // Aún no vence o ya no existe: la próxima pasada lo vuelve a mirar.
				}
			}
		}
		$status = (string) ( $job['status'] ?? '' );
		$reason = (string) ( $job['reason'] ?? '' );
		match ( $status ) {
			'sent'            => $this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'sent', $reason, $job_id, $now ),
			'blocked'         => $this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'blocked', $reason, $job_id, $now ),
			'cancelled', 'failed' => $this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'cancelled', $reason, $job_id, $now ),
			default           => $this->touch( $scope, $campaign, $member, $reason, (string) $job_id, $now )
		};
	}

	/**
	 * Tope de contacto compartido con los correos del tema.
	 *
	 * @param array<string,mixed> $member Persona.
	 * @return string '', `weekly_limit` o `cap_unknown`.
	 */
	private function capped( array $member ): string {
		if ( null === $this->cap ) {
			return '';
		}
		try {
			$answer = ( $this->cap )( $member );
		} catch ( Throwable ) {
			return 'cap_unknown';
		}
		return '' === $answer || 'weekly_limit' === $answer ? $answer : 'cap_unknown';
	}

	/**
	 * Anota el motivo vigente de una persona que sigue programada, solo si cambió.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param Campaign                                   $campaign Campaña.
	 * @param array<string,mixed>                        $member Persona.
	 * @param string                                     $reason Motivo actual del trabajo.
	 * @param string                                     $job_id Trabajo.
	 * @param int                                        $now Instante UTC.
	 */
	private function touch( array $scope, Campaign $campaign, array $member, string $reason, string $job_id, int $now ): void {
		if ( (string) ( $member['reason'] ?? '' ) !== $reason ) {
			$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'scheduled', $reason, $job_id, $now );
		}
	}

	/**
	 * Resultado de programar.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param Campaign                                   $campaign Campaña.
	 * @param string                                     $status `scheduled` o `exists`.
	 * @param string|null                                $due_at Salida, si se acaba de calcular.
	 * @return array{status:string,scheduled:int,skipped:array<string,int>,due_at:string|null,campaign:array<string,mixed>}
	 */
	private function summary( array $scope, Campaign $campaign, string $status, ?string $due_at = null ): array {
		$members = $this->store->members( $scope, $campaign->id );
		$skipped = array();
		$sched   = 0;
		foreach ( $members as $member ) {
			if ( 'skipped' === $member['state'] ) {
				$reason             = (string) $member['reason'];
				$skipped[ $reason ] = ( $skipped[ $reason ] ?? 0 ) + 1;
			} else {
				++$sched;
			}
		}
		ksort( $skipped );
		return array(
			'status'    => $status,
			'scheduled' => $sched,
			'skipped'   => $skipped,
			'due_at'    => $due_at,
			'campaign'  => $campaign->to_array(),
		);
	}

	/**
	 * Cuenta personas por estado.
	 *
	 * @param list<array<string,mixed>> $members Personas.
	 * @return array<string,int>
	 */
	private function count( array $members ): array {
		$counts = array();
		foreach ( $members as $member ) {
			$counts[ $member['state'] ] = ( $counts[ $member['state'] ] ?? 0 ) + 1;
		}
		ksort( $counts );
		return $counts;
	}

	/**
	 * Valida una lista de cuentas.
	 *
	 * @param mixed $value Lo que devolvió la fuente.
	 * @return list<int>
	 * @throws InvalidArgumentException Si no es una lista de enteros positivos.
	 */
	private function ids( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( 'bad_source' );
		}
		foreach ( $value as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				throw new InvalidArgumentException( 'bad_source' );
			}
		}
		return array_values( $value );
	}
}
