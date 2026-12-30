<?php
/**
 * Recuperación explícita de cobros y devoluciones en un rango de fechas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use Closure;
use InvalidArgumentException;

/**
 * Reconcilia una ventana de hasta 90 días con la misma regla y las mismas claves que el barrido diario, así que repetirla no
 * duplica. Recuperar no es confirmar: esta clase no recibe el aviso de pago ni ningún canal, por lo que no puede escribirle a
 * una clienta. Lo retenido se hace visible con `$observe`. Toda recuperación que escribe deja constancia antes de empezar.
 */
final class RecoverPayments {
	/**
	 * @param ReconcilePayments    $ledger Libro con los lectores reales de pedidos pagados y devueltos.
	 * @param Closure(array):int   $observe Hace visible lo retenido del informe (`ReconcileOrder::observe`). Devuelve cuántos pedidos marcó.
	 * @param Closure(string,string):void $audit Constancia: recibe desde y hasta. Si lanza, no se recupera nada.
	 */
	public function __construct( private readonly ReconcilePayments $ledger, private readonly Closure $observe, private readonly Closure $audit ) {}

	/**
	 * Recupera `[from, until)`.
	 *
	 * @param string $from Inicio UTC inclusivo.
	 * @param string $until Fin UTC exclusivo.
	 * @param string $now Instante actual, UTC.
	 * @param bool   $apply Con `false` solo calcula.
	 * @return array<string,mixed> Conteos sin datos personales. `notified` es siempre cero.
	 * @throws InvalidArgumentException Si la ventana no es válida.
	 */
	public function run( string $from, string $until, string $now, bool $apply = true ): array {
		if ( $apply ) {
			// Primero la ventana válida y luego la constancia: una ventana rechazada no deja rastro de recuperación.
			$this->ledger->reconcile( $from, $until, $now, false );
			( $this->audit )( $from, $until );
		}
		$report  = $this->ledger->reconcile( $from, $until, $now, $apply );
		$flagged = $apply ? (int) ( $this->observe )( $report ) : 0;
		return array(
			'applied'    => $apply,
			'window'     => $report['window'],
			'complete'   => $report['complete'],
			'orders'     => $report['orders'],
			'written'    => $report['written'],
			'duplicates' => $report['duplicates'],
			'pending'    => count( $report['pending'] ),
			'conflicts'  => count( $report['conflicts'] ),
			'unverified' => count( $report['unverified'] ),
			'flagged'    => $flagged,
			'notified'   => 0,
		);
	}
}
