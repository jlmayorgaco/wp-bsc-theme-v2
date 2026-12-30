<?php
/**
 * Evalúa los disparadores por comportamiento y agenda o cancela contactos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\Trigger;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\FollowupStore;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Para cada persona y cada disparador pide los hechos y los lleva a la agenda de OUT02 ({@see ScheduleFollowup}); nada sale por otro
 * camino. Al vencer, esa agenda vuelve a aplicar permiso, baja, incidencia, horario y el tope semanal.
 *
 *  - Un hecho, un trabajo: el identificador del trabajo y su clave salen de (hilo, disparador, hecho). Evaluar otra vez el mismo
 *    hecho no agenda nada; y un hecho ya atendido (aunque se cancelara) no se vuelve a agendar.
 *  - Un hilo con reclamo abierto nunca dispara, y cancela lo que estuviera agendado para él.
 *  - Un hecho que dejó de valer (compró, se cerró la ventana, se canjearon los puntos) cancela su trabajo si aún no salió.
 *  - Una persona con datos fuera de contrato se omite entera (`invalid_person`); un disparador que falla se omite para esa persona
 *    (`trigger_error`). Ante la duda no se contacta.
 *
 * `people( array $scope, int $now ): list<array>` lo conecta el módulo; cada persona trae `thread_id`, `customer_id`, `purchases`
 * (`order_id`, `paid_at`; solo pagos confirmados), `last_inbound_at`, `asked` (`id`, `at`), `points` (`balance`, `expires_at`),
 * `assigned` y `open_issue` (ver {@see Trigger}). Solo WhatsApp: Instagram no admite contacto comercial.
 */
final class EvaluateTriggers {
	/** Personas máximas por pasada; si la fuente trae más, no se evalúa (hay que acotarla). */
	public const MAX_PEOPLE = 5000;

	/**
	 * Hechos por persona.
	 *
	 * @var Closure(array,int):mixed
	 */
	private Closure $people;

	/**
	 * Disparadores por tipo.
	 *
	 * @var array<string,Trigger>
	 */
	private array $triggers = array();

	/**
	 * Inyecta las dependencias.
	 *
	 * @param FollowupStore    $store Agenda (lectura y cancelación).
	 * @param ScheduleFollowup $agenda Agenda (alta).
	 * @param Clock            $clock Reloj UTC.
	 * @param Trigger[]        $triggers Disparadores activos, de tipos distintos.
	 * @param callable         $people `fn( array $scope, int $now ): list<array>`.
	 * @throws InvalidArgumentException Si algo no es un disparador o un tipo se repite.
	 */
	public function __construct(
		private readonly FollowupStore $store,
		private readonly ScheduleFollowup $agenda,
		private readonly Clock $clock,
		array $triggers,
		callable $people
	) {
		foreach ( $triggers as $trigger ) {
			if ( ! $trigger instanceof Trigger || isset( $this->triggers[ $trigger->kind() ] ) ) {
				throw new InvalidArgumentException( 'invalid_triggers' );
			}
			$this->triggers[ $trigger->kind() ] = $trigger;
		}
		$this->people = Closure::fromCallable( $people );
	}

	/**
	 * Evalúa a todas las personas del ámbito. Repetirlo es seguro.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @return array{scheduled:int,cancelled:int,existing:int,skipped:array<string,int>}
	 * @throws OperationRejected `invalid_request` (canal) o `unavailable` (fuente caída o fuera de contrato).
	 */
	public function evaluate( array $scope ): array {
		if ( 'whatsapp' !== $scope['channel'] ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$now = $this->clock->now()->getTimestamp();
		try {
			$people = ( $this->people )( $scope, $now );
		} catch ( Throwable ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( ! is_array( $people ) || count( $people ) > self::MAX_PEOPLE ) {
			throw new OperationRejected( 'unavailable' );
		}
		$result = array(
			'scheduled' => 0,
			'cancelled' => 0,
			'existing'  => 0,
			'skipped'   => array(),
		);
		foreach ( $people as $raw ) {
			$person = is_array( $raw ) ? self::person( $raw ) : null;
			if ( null === $person ) {
				self::skip( $result, 'invalid_person' );
				continue;
			}
			foreach ( $this->triggers as $trigger ) {
				try {
					$hits = $trigger->hits( $person, $now );
				} catch ( Throwable ) {
					self::skip( $result, 'trigger_error' );
					continue;
				}
				foreach ( $hits as $hit ) {
					$this->apply( $scope, $person['thread_id'], $trigger->kind(), $hit, $person['open_issue'], $result );
				}
			}
		}
		return $result;
	}

	/**
	 * Lleva un hecho a la agenda.
	 *
	 * @param array{account:int,team:int,channel:string}                                $scope Ámbito.
	 * @param string                                                                    $thread Hilo.
	 * @param string                                                                    $kind Disparador.
	 * @param array{fact:string,live:bool,due_at:int,reason:string}                     $hit Hecho.
	 * @param bool                                                                      $issue Hay un reclamo abierto.
	 * @param array{scheduled:int,cancelled:int,existing:int,skipped:array<string,int>} $result Contadores.
	 */
	private function apply( array $scope, string $thread, string $kind, array $hit, bool $issue, array &$result ): void {
		$live   = $hit['live'] && ! $issue;
		$reason = $issue ? 'open_issue' : $hit['reason'];
		$id     = self::job_id( $thread, $kind, $hit['fact'] );
		$found  = $this->store->find( $scope, $id );
		if ( null !== $found ) {
			if ( ! $live && $this->cancel( $scope, $id, $reason ) ) {
				++$result['cancelled'];
			} else {
				++$result['existing'];
			}
			return;
		}
		if ( ! $live ) {
			self::skip( $result, '' === $reason ? 'not_live' : $reason );
			return;
		}
		$job = array(
			'id'        => $id,
			'thread_id' => $thread,
			'purpose'   => 'replenish',
			'due_at'    => gmdate( 'Y-m-d\TH:i:s\Z', $hit['due_at'] ),
		);
		$key = 'trigger:' . substr( hash( 'sha256', $scope['account'] . '|' . $scope['team'] . '|' . $thread . '|' . $kind . '|' . $hit['fact'] ), 0, 48 );
		try {
			$this->agenda->handle( $scope, $job, $key );
			++$result['scheduled'];
		} catch ( OperationRejected $rejected ) {
			self::skip( $result, 'conflict' === $rejected->reason ? 'exists' : 'agenda_rejected' );
		}
	}

	/**
	 * Cancela el trabajo si todavía no salió.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Trabajo.
	 * @param string                                     $reason Motivo del hecho.
	 * @return bool Si lo canceló ahora.
	 */
	private function cancel( array $scope, string $id, string $reason ): bool {
		return (bool) $this->store->transaction(
			function () use ( $scope, $id, $reason ): bool {
				$job = $this->store->find( $scope, $id );
				if ( null === $job || ! in_array( $job['status'] ?? null, array( 'scheduled', 'held', 'blocked' ), true ) ) {
					return false;
				}
				$job['status'] = 'cancelled';
				$job['reason'] = match ( $reason ) {
					'open_issue', 'assigned' => 'attention_pending',
					'purchased', 'purchased_again', 'no_points' => 'commerce_changed',
					default => 'expired',
				};
				$job['version'] = (int) $job['version'] + 1;
				$this->store->save_job( $scope, $job );
				return true;
			}
		);
	}

	/**
	 * Valida y normaliza una persona; null si algo está fuera de contrato.
	 *
	 * @param array<mixed> $raw Lo que devolvió la fuente.
	 * @return array<string,mixed>|null
	 */
	private static function person( array $raw ): ?array {
		$thread = $raw['thread_id'] ?? null;
		if ( ! is_string( $thread ) || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $thread )
			|| ! is_int( $raw['customer_id'] ?? null ) || $raw['customer_id'] < 1
			|| ! is_bool( $raw['assigned'] ?? null ) || ! is_bool( $raw['open_issue'] ?? null )
			|| ! is_array( $raw['purchases'] ?? null ) || count( $raw['purchases'] ) > 500 ) {
			return null;
		}
		$inbound = $raw['last_inbound_at'] ?? null;
		if ( null !== $inbound && ( ! is_int( $inbound ) || $inbound < 1 ) ) {
			return null;
		}
		$purchases = array();
		foreach ( $raw['purchases'] as $purchase ) {
			if ( ! is_array( $purchase ) || ! is_int( $purchase['order_id'] ?? null ) || $purchase['order_id'] < 1
				|| ! is_int( $purchase['paid_at'] ?? null ) || $purchase['paid_at'] < 1 ) {
				return null;
			}
			$purchases[ $purchase['order_id'] ] = array(
				'order_id' => $purchase['order_id'],
				'paid_at'  => $purchase['paid_at'],
			);
		}
		$purchases = array_values( $purchases );
		usort( $purchases, static fn( array $a, array $b ): int => array( $a['paid_at'], $a['order_id'] ) <=> array( $b['paid_at'], $b['order_id'] ) );
		$asked = $raw['asked'] ?? null;
		if ( null !== $asked && ( ! is_array( $asked ) || ! is_string( $asked['id'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $asked['id'] )
			|| ! is_int( $asked['at'] ?? null ) || $asked['at'] < 1 ) ) {
			return null;
		}
		$points = $raw['points'] ?? null;
		if ( null !== $points && ( ! is_array( $points ) || ! is_int( $points['balance'] ?? null ) || $points['balance'] < 0
			|| ! is_int( $points['expires_at'] ?? null ) || $points['expires_at'] < 1 ) ) {
			return null;
		}
		return array(
			'thread_id'       => $thread,
			'customer_id'     => $raw['customer_id'],
			'purchases'       => $purchases,
			'last_inbound_at' => $inbound,
			'asked'           => null === $asked ? null : array(
				'id' => $asked['id'],
				'at' => $asked['at'],
			),
			'points'          => null === $points ? null : array(
				'balance'    => $points['balance'],
				'expires_at' => $points['expires_at'],
			),
			'assigned'        => $raw['assigned'],
			'open_issue'      => $raw['open_issue'],
		);
	}

	/**
	 * Identificador del trabajo, estable por hilo, disparador y hecho.
	 *
	 * @param string $thread Hilo.
	 * @param string $kind Disparador.
	 * @param string $fact Hecho.
	 */
	public static function job_id( string $thread, string $kind, string $fact ): string {
		$h = hash( 'sha256', 'trigger|' . $thread . '|' . $kind . '|' . $fact );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}

	/**
	 * Cuenta un motivo de omisión.
	 *
	 * @param array{scheduled:int,cancelled:int,existing:int,skipped:array<string,int>} $result Contadores.
	 * @param string                                                                    $reason Motivo.
	 */
	private static function skip( array &$result, string $reason ): void {
		$result['skipped'][ $reason ] = ( $result['skipped'][ $reason ] ?? 0 ) + 1;
	}
}
