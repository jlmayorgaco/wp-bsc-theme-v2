<?php
/**
 * Asigna crédito por pedido y lo cruza con gasto y cobros para el retorno verificable.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Domain\Analytics\MetricDefinitions;
use BSC\Chat\Ports\AnalyticsStore;
use InvalidArgumentException;
use RuntimeException;

/**
 * Un crédito por pedido y versión de modelo (vía `LinkOrder`) y un informe de retorno que mantiene separados
 * cobros, líneas, episodios y gasto. Solo lee del almacén; la única escritura es `order_credit` al asignar.
 *
 * Sin datos personales: el informe lleva anuncios, campañas, canales, importes enteros y fechas. Nunca episodios ni pedidos.
 */
final class AssignOrderCredit {
	private const FROM = '1000-01-01 00:00:00.000000';
	private const TO   = '9999-12-31 23:59:59.999999';

	/**
	 * Recibe las dependencias.
	 *
	 * @param AnalyticsStore    $store Almacén analítico.
	 * @param AttributionPolicy $policy Misma regla que usa `LinkOrder`.
	 * @param LinkOrder         $link Escribe el crédito de un pedido.
	 */
	public function __construct(
		private readonly AnalyticsStore $store,
		private readonly AttributionPolicy $policy,
		private readonly LinkOrder $link
	) {}

	/**
	 * Asigna el crédito de varios pedidos pagados. Idempotente y sin depender del orden de llegada.
	 *
	 * @param array<int,array{order_id:int,paid_at:string,episode_id:string}> $orders Pedidos con pago verificado.
	 * @return array{orders:int,outcomes:array<string,int>}
	 * @throws InvalidArgumentException Si un pedido se repite con datos distintos o no es válido.
	 */
	public function assign( array $orders ): array {
		$unique = array();
		foreach ( $orders as $order ) {
			$id = $order['order_id'] ?? null;
			if ( ! is_int( $id ) || $id < 1 ) {
				throw new InvalidArgumentException( 'Invalid order.' );
			}
			$row = array(
				'order_id'   => $id,
				'paid_at'    => (string) ( $order['paid_at'] ?? '' ),
				'episode_id' => (string) ( $order['episode_id'] ?? '' ),
			);
			if ( isset( $unique[ $id ] ) && $unique[ $id ] !== $row ) {
				throw new InvalidArgumentException( 'Conflicting order.' );
			}
			$unique[ $id ] = $row;
		}
		ksort( $unique );
		$counts = array();
		foreach ( $unique as $row ) {
			$result                       = $this->link->link( $row['order_id'], $row['paid_at'], $row['episode_id'] );
			$counts[ $result['outcome'] ] = ( $counts[ $result['outcome'] ] ?? 0 ) + 1;
		}
		ksort( $counts );
		return array(
			'orders'   => count( $unique ),
			'outcomes' => $counts,
		);
	}

	/**
	 * Retorno vinculado por anuncio para un período de contacto, con siete días más para el pago.
	 *
	 * El gasto se consolida antes de cruzarlo con las ventas. Los reembolsos vinculados se descuentan. Un pedido sin pago
	 * verificado en el libro, sin anuncio o con el toque ya purgado nunca entra al numerador.
	 *
	 * @param string                            $from_day Primer día de Bogotá, inclusivo.
	 * @param string                            $until_day Último día de Bogotá, exclusivo.
	 * @param string                            $cutoff Fecha de corte UTC: nada posterior cuenta.
	 * @param array<string,array<string,mixed>> $meta Valor de compra que informa Meta por anuncio (`value_minor`, `currency`).
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el período, el corte o los datos no son válidos.
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function report( string $from_day, string $until_day, string $cutoff, array $meta = array() ): array {
		$bounds = MetricDefinitions::bounds( $from_day, $until_day );
		$cut    = AttributionPolicy::micros( $cutoff );
		$from   = AttributionPolicy::micros( $bounds['from'] );
		$until  = AttributionPolicy::micros( $bounds['until'] );
		$pay    = min( AttributionPolicy::micros( $bounds['pay_until'] ), $cut );
		$pay_at = $cut < AttributionPolicy::micros( $bounds['pay_until'] ) ? $cutoff : $bounds['pay_until'];

		$spend   = MetricDefinitions::spend( $this->store->read( 'ad_day', $from_day, $until_day ) );
		$credits = $pay > $from ? $this->store->read( 'order_credit', $bounds['from'], $pay_at, null, null, AttributionPolicy::MODEL ) : array();
		$ledger  = $this->ledger( $bounds['from'], $cutoff, $credits );

		$resolved     = array();
		$unattributed = array();
		$cache        = array();
		usort( $credits, static fn( array $a, array $b ): int => (int) $a['order_id'] <=> (int) $b['order_id'] );
		foreach ( $credits as $credit ) {
			$id         = (int) $credit['order_id'];
			$at         = (string) $credit['assigned_at'];
			$money      = $ledger[ $id ] ?? array(
				'paid'     => array(),
				'refunded' => array(),
			);
			$none       = static fn( string $reason ): array => array(
				'order_id' => $id,
				'reason'   => $reason,
				'paid'     => $money['paid'],
				'refunded' => $money['refunded'],
			);
			$episode_id = (string) ( $credit['episode_id'] ?? '' );
			if ( 'unknown' === ( $credit['evidence'] ?? 'unknown' ) || '' === $episode_id ) {
				if ( AttributionPolicy::micros( $at ) < $until ) {
					$unattributed[] = $none( 'unknown_origin' );
				}
				continue;
			}
			// Un retiro de permiso vale desde ya, aunque el crédito guardado todavía no se haya reasignado.
			if ( ! $this->link->allows( $id, $episode_id ) ) {
				if ( AttributionPolicy::micros( $at ) < $until ) {
					$unattributed[] = $none( 'no_permission' );
				}
				continue;
			}
			if ( ! isset( $cache[ $episode_id ] ) ) {
				$cache[ $episode_id ] = $this->episode( $episode_id );
			}
			$found = $cache[ $episode_id ];
			$won   = $this->policy->assign(
				array(
					'order_id'   => $id,
					'paid_at'    => $at,
					'episode_id' => $episode_id,
				),
				$found['episode'],
				$found['touches']
			);
			if ( 'credited' !== $won['outcome'] || ! is_string( $won['ad'] ) ) {
				if ( AttributionPolicy::micros( $at ) < $until ) {
					$unattributed[] = $none( 'touch_unavailable' );
				}
				continue;
			}
			$contact = $this->contact( $found['touches'], $won['ad'], $at );
			if ( null === $contact || $contact < $from || $contact >= $until ) {
				continue; // Pertenece al período de contacto de otro informe.
			}
			if ( ! $money['paid'] ) {
				$unattributed[] = $none( 'no_ledger_payment' ); // Sin cobro verificado no hay crédito.
				continue;
			}
			$resolved[] = array(
				'order_id' => $id,
				'ad_id'    => $won['ad'],
				'channel'  => (string) ( $found['episode']['channel'] ?? '' ),
				'paid'     => $money['paid'],
				'refunded' => $money['refunded'],
				'assists'  => $won['assists'],
				'first_ad' => $won['first_ad'],
			);
		}
		$provisional      = $cut < AttributionPolicy::micros( $bounds['pay_until'] );
		$report           = MetricDefinitions::join( $spend, $resolved, $unattributed, $meta, $provisional );
		$attributed       = count( $resolved );
		$total            = $attributed + $report['unattributed']['orders'];
		$report['method'] = array(
			'model'        => AttributionPolicy::MODEL,
			'window_days'  => 7,
			'grace_days'   => MetricDefinitions::GRACE_DAYS,
			'timezone'     => MetricDefinitions::TIMEZONE,
			'from'         => $from_day,
			'until'        => $until_day,
			'cutoff'       => $cutoff,
			'comparison'   => 'contact_date',
			'attributed'   => $attributed,
			'orders'       => $total,
			'coverage_pct' => $total > 0 ? intdiv( 100 * $attributed + intdiv( $total, 2 ), $total ) : null,
			'definitions'  => MetricDefinitions::catalog(),
		);
		return $report;
	}

	/**
	 * Filas planas y sin datos personales para exportar, ordenadas por anuncio.
	 *
	 * @param array<string,mixed> $report Resultado de `report()`.
	 * @return list<array<string,string|int|bool|null>>
	 * @throws InvalidArgumentException Si algún valor puede identificar a una persona.
	 */
	public function export( array $report ): array {
		$rows = array();
		foreach ( $report['ads'] as $row ) {
			$rows[] = MetricDefinitions::export_row( $row, (bool) $report['provisional'] );
		}
		return $rows;
	}

	/**
	 * Cobros y devoluciones por pedido y moneda, solo de los pedidos con crédito y hasta el corte.
	 *
	 * @param string                         $from Inicio del período, UTC.
	 * @param string                         $cutoff Corte UTC.
	 * @param array<int,array<string,mixed>> $credits Créditos del período.
	 * @return array<int,array{paid:array<string,int>,refunded:array<string,int>}>
	 */
	private function ledger( string $from, string $cutoff, array $credits ): array {
		$ids = array();
		foreach ( $credits as $credit ) {
			$ids[ (int) $credit['order_id'] ] = true;
		}
		// El pago precede al crédito por segundos, no por días: se lee una semana antes del inicio por seguridad.
		$start = ( new \DateTimeImmutable( $from, new \DateTimeZone( 'UTC' ) ) )->modify( '-7 days' )->format( 'Y-m-d H:i:s.u' );
		if ( ! $ids || $start >= $cutoff ) {
			return array();
		}
		$out = array();
		foreach ( $this->store->read( 'movements', $start, $cutoff ) as $row ) {
			$id = (int) $row['order_id'];
			if ( ! isset( $ids[ $id ] ) ) {
				continue;
			}
			$amount                            = (int) $row['amount_minor'];
			$currency                          = (string) $row['currency'];
			$field                             = $amount > 0 ? 'paid' : 'refunded';
			$out[ $id ]                        = $out[ $id ] ?? array(
				'paid'     => array(),
				'refunded' => array(),
			);
			$out[ $id ][ $field ][ $currency ] = ( $out[ $id ][ $field ][ $currency ] ?? 0 ) + abs( $amount );
		}
		return $out;
	}

	/**
	 * Episodio y toques para recalcular el ganador.
	 *
	 * @param string $episode_id Episodio del pedido.
	 * @return array{episode:?array<string,mixed>,touches:array<int,array<string,mixed>>}
	 */
	private function episode( string $episode_id ): array {
		$episode = null;
		foreach ( $this->store->read( 'episodes', self::FROM, self::TO, $episode_id ) as $row ) {
			if ( ( $row['id'] ?? null ) === $episode_id ) {
				$episode = $row;
			}
		}
		$touches = array();
		foreach ( $this->store->read( 'touches', self::FROM, self::TO, $episode_id ) as $row ) {
			if ( ( $row['episode_id'] ?? null ) === $episode_id ) {
				$touches[] = $row;
			}
		}
		return array(
			'episode' => $episode,
			'touches' => $touches,
		);
	}

	/**
	 * Instante del último contacto del anuncio ganador antes del pago.
	 *
	 * @param array<int,array<string,mixed>> $touches Toques del episodio.
	 * @param string                         $ad Anuncio ganador.
	 * @param string                         $paid_at Pago, UTC.
	 * @return int|null Microsegundos UTC.
	 */
	private function contact( array $touches, string $ad, string $paid_at ): ?int {
		$paid = AttributionPolicy::micros( $paid_at );
		$best = null;
		foreach ( $touches as $touch ) {
			if ( ( $touch['ad_id'] ?? null ) !== $ad ) {
				continue;
			}
			try {
				$at = AttributionPolicy::micros( (string) ( $touch['occurred_at'] ?? '' ) );
			} catch ( InvalidArgumentException ) {
				continue;
			}
			if ( $at <= $paid && ( null === $best || $at > $best ) ) {
				$best = $at;
			}
		}
		return $best;
	}
}
