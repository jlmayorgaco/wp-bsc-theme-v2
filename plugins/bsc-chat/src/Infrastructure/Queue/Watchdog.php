<?php
/**
 * Barrido operativo limitado con señales sin contenido privado.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Queue;

use BSC\Chat\Application\Operations\Reconcile;
use BSC\Chat\Ports\OperationsStore;
use Closure;

/** Recupera trabajo y comunica condiciones que requieren revisión. */
final readonly class Watchdog {
	/**
	 * Señala una incidencia al equipo.
	 *
	 * @var Closure(int,int,string,string):void
	 */
	private Closure $signal;

	/**
	 * Notifica al equipo las incidencias que requieren revisión.
	 *
	 * @param OperationsStore                      $store Estado persistente.
	 * @param Reconcile                            $reconcile Conciliación de incidencias.
	 * @param callable(int,int,string,string):void $signal Emite un código permitido al monitor.
	 */
	public function __construct( private OperationsStore $store, private Reconcile $reconcile, callable $signal ) {
		$this->signal = Closure::fromCallable( $signal );
	}

	/**
	 * Ejecuta un lote por categoría y señala las condiciones pendientes.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @param int    $limit Máximo por lote.
	 */
	public function sweep( int $account, int $team, string $channel, int $limit = 100 ): bool {
		$complete = $this->reconcile->run( $account, $team, $channel, $limit );
		$metrics  = $this->store->metrics( $account, $team, $channel );
		if ( $metrics['review'] || ! $metrics['connected'] || ! $metrics['inbound'] || $metrics['failed_jobs'] > 0 || $metrics['queue_lag_seconds'] > 300 || ! $complete ) {
			$reason = ( ! $metrics['connected'] || ! $metrics['inbound'] ) ? 'channel_unavailable' : ( $metrics['failed_jobs'] > 0 ? 'job_review' : ( $metrics['queue_lag_seconds'] > 300 ? 'queue_stalled' : 'reconciliation_pending' ) );
			( $this->signal )( $account, $team, $channel, $reason );
			return false;
		}
		return true;
	}
}
