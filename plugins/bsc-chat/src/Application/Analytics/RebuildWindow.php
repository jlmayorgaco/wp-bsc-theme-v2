<?php
/**
 * Recalcula una ventana de días y devuelve la huella de sus reportes.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Analytics\EpisodePolicy;
use InvalidArgumentException;

/**
 * Reprocesa un período afectado por eventos tardíos sin sumar dos veces: concilia cobros, reasigna el crédito de los pedidos
 * y resume el resultado en una huella. La huella depende solo de las cifras agregadas (no de la hora de consulta), así que
 * una caché de reportes puede invalidarse comparando huellas. Es idempotente y no envía nada a terceros.
 *
 * Los pasos de escritura son opcionales y llegan como cierres (Application no importa Infrastructure):
 * `reconcile( from, until, now, apply )` (BI04) y `orders( from, until )`, que devuelve los pedidos pagados con su episodio.
 */
final class RebuildWindow {
	/** Reproceso máximo, en días, igual que el de cobros. */
	public const MAX_DAYS = 92;

	/**
	 * Conciliación de cobros.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $reconcile;

	/**
	 * Pedidos pagados del período.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $orders;

	/**
	 * Recibe las dependencias.
	 *
	 * @param BuildReport            $reports Consultas de reportes.
	 * @param AssignOrderCredit|null $credit Asignación de crédito por pedido.
	 * @param callable|null          $reconcile Conciliación de cobros del período.
	 * @param callable|null          $orders Pedidos pagados del período.
	 */
	public function __construct(
		private readonly BuildReport $reports,
		private readonly ?AssignOrderCredit $credit = null,
		?callable $reconcile = null,
		?callable $orders = null
	) {
		$this->reconcile = null === $reconcile ? null : \Closure::fromCallable( $reconcile );
		$this->orders    = null === $orders ? null : \Closure::fromCallable( $orders );
	}

	/**
	 * Recalcula la ventana. Con `apply = false` solo calcula la huella.
	 *
	 * @param string      $from_day Primer día de Bogotá.
	 * @param string      $until_day Último día, exclusivo.
	 * @param string      $now Instante actual, UTC.
	 * @param bool        $apply Si debe escribir (conciliar y asignar crédito).
	 * @param string|null $previous Huella anterior para saber si cambió.
	 * @return array{from:string,until:string,applied:bool,steps:array<string,mixed>,digest:string,changed:?bool}
	 * @throws InvalidArgumentException Si la ventana no es válida o aún no terminó.
	 */
	public function rebuild( string $from_day, string $until_day, string $now, bool $apply = true, ?string $previous = null ): array {
		$period = $this->reports->period( $from_day, $until_day, $now );
		if ( $period['days'] > self::MAX_DAYS ) {
			throw new InvalidArgumentException( 'Invalid rebuild window.' );
		}
		if ( $apply && EpisodePolicy::micros( $period['until'] ) > EpisodePolicy::micros( $now ) ) {
			throw new InvalidArgumentException( 'The window has not ended.' );
		}
		$steps = array();
		if ( $apply && null !== $this->reconcile ) {
			$steps['reconcile'] = ( $this->reconcile )( $period['from'], $period['until'], $now, true );
		}
		if ( $apply && null !== $this->credit && null !== $this->orders ) {
			$steps['assign'] = $this->credit->assign( ( $this->orders )( $period['from'], $period['until'] ) );
		}
		$data = array();
		foreach ( BuildReport::KINDS as $kind ) {
			$data[ $kind ] = $this->reports->build( $kind, $from_day, $until_day, BuildReport::CHANNELS, $now )['data'];
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$digest = hash( 'sha256', (string) json_encode( array( $period['from'], $period['until'], $data ), JSON_THROW_ON_ERROR ) );
		return array(
			'from'    => $from_day,
			'until'   => $until_day,
			'applied' => $apply,
			'steps'   => $steps,
			'digest'  => $digest,
			'changed' => null === $previous ? null : ! hash_equals( $previous, $digest ),
		);
	}
}
