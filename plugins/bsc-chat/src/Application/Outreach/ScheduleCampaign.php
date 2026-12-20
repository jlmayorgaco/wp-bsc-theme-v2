<?php
/**
 * Programa, avanza y cancela una campaña.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Ports\CampaignStore;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\FollowupStore;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Cada persona de la audiencia recibe UN trabajo en la agenda de OUT02 ({@see ScheduleFollowup}); nada sale por otro camino.
 * Esa agenda, al vencer, vuelve a leer permiso, baja, incidencia abierta, horario y el tope de promociones en siete días
 * ({@see \BSC\Chat\Domain\Outreach\ContactPolicy}). Esta clase añade lo propio de una campaña:
 *
 *  - Al programar relee, para cada persona, la autorización vigente y las compras desde que se armó la audiencia: quien pidió
 *    la baja, ya no tiene permiso o compró después **queda fuera** (`skipped`, con el motivo) y no recibe trabajo.
 *  - La salida se aplaza al horario permitido (9:00 a 19:00, America/Bogota): una campaña fijada de madrugada sale a las 9:00.
 *    Al avanzar, si la hora actual está fuera del horario, no se evalúa ningún trabajo (`deferred_hours`).
 *  - Repetir {@see self::schedule()} no duplica: la clave del trabajo es estable por campaña y persona.
 *
 * El propósito del trabajo es `replenish` mientras la agenda no tenga uno propio de campaña (decisión pendiente en
 * docs/chat-bsc/evidencia/MKT01.md). `buyers( int $since, ?int $product, ?int $category ): list<int>` es la misma función de
 * compras de {@see BuildAudience}.
 */
final class ScheduleCampaign {
	/** Propósito de agenda con el que se programa (comercial, solo WhatsApp). */
	public const PURPOSE = 'replenish';

	/**
	 * Compras desde un instante.
	 *
	 * @var Closure(int,?int,?int):mixed
	 */
	private Closure $buyers;

	/**
	 * Inyecta las dependencias.
	 *
	 * @param CampaignStore    $store Campañas.
	 * @param FollowupStore    $followups Agenda de OUT02 (lectura y cancelación de trabajos).
	 * @param ScheduleFollowup $agenda Agenda de OUT02 (alta y reevaluación).
	 * @param Clock            $clock Reloj UTC.
	 * @param callable         $buyers `fn( int $since, ?int $product, ?int $category ): list<int>`.
	 */
	public function __construct(
		private readonly CampaignStore $store,
		private readonly FollowupStore $followups,
		private readonly ScheduleFollowup $agenda,
		private readonly Clock $clock,
		callable $buyers
	) {
		$this->buyers = Closure::fromCallable( $buyers );
	}

	/**
	 * Agenda un contacto por persona. Idempotente: una campaña ya programada se devuelve tal cual.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $campaign_id Campaña con audiencia armada.
	 * @return array{status:string,scheduled:int,skipped:array<string,int>,due_at:string|null,campaign:array<string,mixed>}
	 * @throws OperationRejected `not_found`, `conflict` (sin audiencia o ya cerrada) o `unavailable`.
	 */
	public function schedule( array $scope, string $campaign_id ): array {
		return $this->store->transaction(
			function () use ( $scope, $campaign_id ): array {
				$campaign = $this->store->find( $scope, $campaign_id, true );
				if ( null === $campaign ) {
					throw new OperationRejected( 'not_found' );
				}
				if ( Campaign::SCHEDULED === $campaign->state ) {
					return $this->summary( $scope, $campaign, 'exists' );
				}
				if ( Campaign::READY !== $campaign->state || null === $campaign->built_at ) {
					throw new OperationRejected( 'conflict' );
				}
				$now     = $this->clock->now()->getTimestamp();
				$due     = Campaign::window_start( max( $campaign->send_at, $now ) );
				$pending = $this->store->members( $scope, $campaign->id, 'pending' );
				$keep    = array();
				try {
					$allowed   = array_flip( array_column( $this->store->people( $scope, max( 1, count( $pending ) ), null, array_column( $pending, 'identity_id' ) ), 'identity_id' ) );
					$purchased = array_flip( $this->ids( ( $this->buyers )( $campaign->built_at, null, null ) ) );
				} catch ( Throwable ) {
					throw new OperationRejected( 'unavailable' ); // Sin poder releer, no se contacta a nadie.
				}
				foreach ( $pending as $member ) {
					if ( ! isset( $allowed[ $member['identity_id'] ] ) ) {
						$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'skipped', 'permission_missing', null, $now );
					} elseif ( isset( $purchased[ $member['customer_id'] ] ) ) {
						$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'skipped', 'purchased', null, $now );
					} else {
						$keep[] = $member;
					}
				}
				foreach ( $keep as $member ) {
					$this->enqueue( $scope, $campaign, $member, $due, $now );
				}
				$this->store->update( $campaign->scheduled( $now ), $campaign->version );
				return $this->summary( $scope, $this->store->find( $scope, $campaign->id ) ?? $campaign, 'scheduled', gmdate( 'Y-m-d\TH:i:s\Z', $due ) );
			}
		);
	}

	/**
	 * Crea el trabajo de una persona y la marca como programada, o la deja fuera si la agenda lo rechaza.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param Campaign                                   $campaign Campaña.
	 * @param array<string,mixed>                        $member Persona.
	 * @param int                                        $due Salida, UTC.
	 * @param int                                        $now Instante UTC.
	 */
	private function enqueue( array $scope, Campaign $campaign, array $member, int $due, int $now ): void {
		$job = array(
			'id'        => PlanReorder::job_id( $member['thread_id'], 'campaign', $campaign->id ),
			'thread_id' => $member['thread_id'],
			'purpose'   => self::PURPOSE,
			'due_at'    => gmdate( 'Y-m-d\TH:i:s\Z', $due ),
		);
		$key = 'campaign:' . substr( hash( 'sha256', $campaign->id . '|' . $member['identity_id'] ), 0, 48 );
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
	 * Avanza una campaña programada: evalúa los trabajos vencidos con el motor de contacto y refleja su resultado.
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
				$campaign = $this->store->find( $scope, $campaign_id, true );
				if ( null === $campaign ) {
					throw new OperationRejected( 'not_found' );
				}
				if ( Campaign::SCHEDULED !== $campaign->state ) {
					return array(
						'status'   => $campaign->state,
						'counts'   => $this->count( $this->store->members( $scope, $campaign->id ) ),
						'campaign' => $campaign->to_array(),
					);
				}
				$now      = $this->clock->now()->getTimestamp();
				$in_hours = Campaign::in_window( $now );
				foreach ( $this->store->members( $scope, $campaign->id, 'scheduled' ) as $member ) {
					$this->follow( $scope, $campaign, $member, $in_hours, $now );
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
	 * Refleja en la persona el estado de su trabajo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param Campaign                                   $campaign Campaña.
	 * @param array<string,mixed>                        $member Persona programada.
	 * @param bool                                       $in_hours Si ahora es horario permitido.
	 * @param int                                        $now Instante UTC.
	 */
	private function follow( array $scope, Campaign $campaign, array $member, bool $in_hours, int $now ): void {
		$job_id = $member['job_id'] ?? null;
		$job    = is_string( $job_id ) ? $this->followups->find( $scope, $job_id ) : null;
		if ( null === $job ) {
			$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'cancelled', 'job_missing', null, $now );
			return;
		}
		$due = strtotime( (string) ( $job['due_at'] ?? '' ) );
		if ( in_array( $job['status'] ?? null, array( 'scheduled', 'held' ), true ) && false !== $due && $due <= $now ) {
			if ( ! $in_hours ) {
				$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'scheduled', 'deferred_hours', $job_id, $now );
				return;
			}
			try {
				$job = $this->agenda->due( $scope, $job_id );
			} catch ( OperationRejected ) {
				return; // Aún no vence o ya no existe: la próxima pasada lo vuelve a mirar.
			}
		}
		$status = (string) ( $job['status'] ?? '' );
		$reason = (string) ( $job['reason'] ?? '' );
		match ( $status ) {
			'sent'            => $this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'sent', $reason, $job_id, $now ),
			'blocked'         => $this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'blocked', $reason, $job_id, $now ),
			'cancelled', 'failed' => $this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'cancelled', $reason, $job_id, $now ),
			default           => $this->touch( $scope, $campaign, $member, $reason, $job_id, $now )
		};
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
	 * Cancela la campaña y los trabajos aún abiertos de su audiencia. Idempotente.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $campaign_id Campaña.
	 * @return array{status:string,cancelled_jobs:int,campaign:array<string,mixed>}
	 * @throws OperationRejected `not_found` o `conflict` (ya cerrada).
	 */
	public function cancel( array $scope, string $campaign_id ): array {
		return $this->store->transaction(
			function () use ( $scope, $campaign_id ): array {
				$campaign = $this->store->find( $scope, $campaign_id, true );
				if ( null === $campaign ) {
					throw new OperationRejected( 'not_found' );
				}
				if ( Campaign::CANCELLED === $campaign->state ) {
					return array(
						'status'         => 'cancelled',
						'cancelled_jobs' => 0,
						'campaign'       => $campaign->to_array(),
					);
				}
				$now  = $this->clock->now()->getTimestamp();
				$jobs = 0;
				try {
					$next = $campaign->cancelled( $now );
				} catch ( InvalidArgumentException ) {
					throw new OperationRejected( 'conflict' );
				}
				foreach ( $this->store->members( $scope, $campaign->id ) as $member ) {
					if ( ! in_array( $member['state'], array( 'pending', 'scheduled' ), true ) ) {
						continue;
					}
					if ( is_string( $member['job_id'] ?? null ) && PlanReorder::cancel_job( $this->followups, $scope, $member['job_id'], 'cancelled_by_operator' ) ) {
						++$jobs;
					}
					$this->store->mark_member( $scope, $campaign->id, $member['identity_id'], 'cancelled', 'campaign_cancelled', $member['job_id'] ?? null, $now );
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
