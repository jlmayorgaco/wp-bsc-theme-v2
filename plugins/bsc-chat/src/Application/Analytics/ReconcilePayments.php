<?php
/**
 * Concilia cobros, devoluciones y líneas de la tienda con el libro analítico.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Analytics\EpisodePolicy;
use BSC\Chat\Domain\Analytics\MoneyMovement;
use BSC\Chat\Ports\AnalyticsStore;
use InvalidArgumentException;
use RuntimeException;

/**
 * Reconstruye en lectura hasta 90 días y asienta solo hechos con prueba externa. No envía Pixel, GA4 ni mensajes:
 * su única salida es `movements` y `signals`, y su única entrada son los cierres que lee la tienda.
 *
 * Contrato del pedido (lo produce `WooOrderReader`): `order_id`, `currency`, `total_minor`, `source`, `paid`,
 * `paid_at`, `proof`, `approved_minor`, `lines[]` y `refunds[]`. Nada con datos personales.
 */
final class ReconcilePayments {
	private const MAX_DAYS = 90;
	private const CONFLICT = 'Conflicting analytics fact.';

	/**
	 * Recibe el almacén y los lectores paginados.
	 *
	 * @param AnalyticsStore                          $store Almacén analítico.
	 * @param callable(string,string,int):list<array> $paid Pedidos con fecha de pago en el período, página 1..n.
	 * @param callable(string,string,int):list<array> $refunded Pedidos con una devolución en el período, página 1..n.
	 * @param int                                     $max_pages Tope de páginas por lector.
	 */
	public function __construct(
		private readonly AnalyticsStore $store,
		private $paid,
		private $refunded,
		private readonly int $max_pages = 50
	) {}

	/**
	 * Reprocesa un período UTC `[from, until)` de hasta 90 días hacia atrás. Idempotente.
	 *
	 * @param string $from Inicio inclusivo.
	 * @param string $until Fin exclusivo.
	 * @param string $now Instante actual, UTC.
	 * @param bool   $apply Con `false` calcula y no escribe.
	 * @return array<string,mixed> Informe: escritos, pendientes, conflictos, sin verificar y diferencias sin asignar.
	 * @throws InvalidArgumentException Si el período no es válido o excede 90 días.
	 */
	public function reconcile( string $from, string $until, string $now, bool $apply = true ): array {
		$start = EpisodePolicy::micros( $from );
		$end   = EpisodePolicy::micros( $until );
		$clock = EpisodePolicy::micros( $now );
		$span  = self::MAX_DAYS * 86400 * 1000000;
		if ( $start >= $end || $end > $clock || $clock - $start > $span ) {
			throw new InvalidArgumentException( 'window' );
		}
		$report = $this->blank( array( $from, $until ) );
		$orders = $this->collect( $from, $until, $report );
		return $this->settle( $orders, $from, $until, $apply, $report );
	}

	/**
	 * Concilia un solo pedido (cobro y todas sus devoluciones) sin ventana de fechas: la ruta del evento verificado de Wompi y
	 * de la devolución. Con la misma regla y las mismas claves que `reconcile()`, así que repetirla, cruzarla con el barrido
	 * diario o correrla en dos procesos deja un solo asiento por prueba externa.
	 *
	 * @param array<string,mixed> $order Pedido normalizado (contrato de la clase).
	 * @param bool                $apply Con `false` calcula y no escribe.
	 * @return array<string,mixed> Informe con la misma forma que `reconcile()`.
	 */
	public function reconcile_order( array $order, bool $apply = true ): array {
		$id     = (int) ( $order['order_id'] ?? 0 );
		$report = $this->blank( array( '', '' ) );
		if ( $id < 1 ) {
			$report['rejected'][] = array(
				'order_id' => 0,
				'reason'   => 'order',
			);
			return $report;
		}
		$report['orders'] = 1;
		return $this->settle( array( $id => $order ), null, null, $apply, $report );
	}

	/**
	 * Informe vacío.
	 *
	 * @param array{0:string,1:string} $window Ventana del informe.
	 * @return array<string,mixed>
	 */
	private function blank( array $window ): array {
		return array(
			'window'     => $window,
			'complete'   => true,
			'orders'     => 0,
			'notices'    => 0,
			'sales'      => 0,
			'written'    => array(
				'movements' => 0,
				'lines'     => 0,
			),
			'duplicates' => 0,
			'pending'    => array(),
			'conflicts'  => array(),
			'unverified' => array(),
			'rejected'   => array(),
			'unassigned' => array(),
		);
	}

	/**
	 * Construye, deduplica, retiene y asienta los hechos de los pedidos. Sin ventana (`null`) asienta todo lo que pasa la retención.
	 *
	 * @param array<int,array<string,mixed>> $orders Pedidos por identificador.
	 * @param string|null                    $from Inicio inclusivo o null.
	 * @param string|null                    $until Fin exclusivo o null.
	 * @param bool                           $apply Escribir o solo contar.
	 * @param array<string,mixed>            $report Informe en curso.
	 * @return array<string,mixed>
	 */
	private function settle( array $orders, ?string $from, ?string $until, bool $apply, array $report ): array {
		$built = array();
		$facts  = array();
		foreach ( $orders as $id => $order ) {
			$built[ $id ] = $this->build( $order, $report );
			array_push( $facts, ...$built[ $id ]['facts'] );
		}
		$unique = MoneyMovement::dedupe( $facts );
		foreach ( $unique['conflicts'] as $conflict ) {
			$report['conflicts'][] = array(
				'reason'    => 'same_proof_different_fact',
				'kind'      => $conflict['kind'],
				'order_ids' => $conflict['order_ids'],
			);
		}
		$report['duplicates'] += $unique['duplicates'] + $report['notices'];
		$held                  = MoneyMovement::hold( $unique['unique'] );
		$ready                 = array();
		foreach ( $held['ready'] as $fact ) {
			$ready[ $fact['evidence_key'] ] = true;
		}
		foreach ( $held['pending'] as $item ) {
			$fact                = $item['fact'];
			$report['pending'][] = array(
				'order_id'     => $fact['order_id'],
				'kind'         => $fact['kind'],
				'amount_minor' => $fact['amount_minor'],
				'currency'     => $fact['currency'],
				'effective_at' => $fact['effective_at'],
				'reason'       => $item['reason'],
			);
		}
		$sold = array();
		foreach ( $held['ready'] as $fact ) {
			if ( ! $this->inside( $fact['effective_at'], $from, $until ) ) {
				continue;
			}
			if ( $this->write( 'movements', $fact, $apply, $report ) && 'payment' === $fact['kind'] ) {
				$sold[ $fact['order_id'] ] = true;
			}
		}
		$report['sales'] = count( $sold );
		foreach ( $built as $parts ) {
			foreach ( $parts['lines'] as $line ) {
				if ( ( null === $line['gate'] || isset( $ready[ $line['gate'] ] ) ) && $this->inside( $line['fact']['occurred_at'], $from, $until ) ) {
					$this->write( 'signals', $line['fact'], $apply, $report );
				}
			}
		}
		foreach ( array( 'pending', 'conflicts', 'unverified', 'rejected', 'unassigned' ) as $list ) {
			// Orden estable del informe; no es salida web.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			usort( $report[ $list ], static fn( array $a, array $b ): int => strcmp( (string) json_encode( $a ), (string) json_encode( $b ) ) );
		}
		return $report;
	}

	/**
	 * Lo que el libro ya asentó en un período: cobros por moneda y día, y líneas por día y SKU.
	 *
	 * @param string $from Inicio UTC inclusivo.
	 * @param string $until Fin UTC exclusivo.
	 * @return array{money:array<string,mixed>,lines:array<string,mixed>}
	 */
	public function ledger( string $from, string $until ): array {
		$lines = array_filter(
			$this->store->read( 'signals', $from, $until ),
			static fn( array $row ): bool => in_array( $row['kind'] ?? '', array( 'line.paid', 'line.refunded' ), true )
		);
		return array(
			'money' => MoneyMovement::totals( $this->store->read( 'movements', $from, $until ) ),
			'lines' => MoneyMovement::by_day_sku( array_values( $lines ) ),
		);
	}

	/**
	 * Lee todas las páginas de ambos lectores. Un mismo pedido cuenta una vez; repetirlo es un aviso.
	 *
	 * @param string              $from Inicio.
	 * @param string              $until Fin.
	 * @param array<string,mixed> $report Informe en curso.
	 * @return array<int,array<string,mixed>>
	 */
	private function collect( string $from, string $until, array &$report ): array {
		$orders  = array();
		$skipped = array();
		foreach ( array( $this->paid, $this->refunded ) as $reader ) {
			for ( $page = 1; ; ++$page ) {
				if ( $page > $this->max_pages ) {
					$report['complete'] = false;
					break;
				}
				$rows = $reader( $from, $until, $page );
				if ( ! $rows ) {
					break;
				}
				foreach ( $rows as $order ) {
					$id = (int) ( $order['order_id'] ?? 0 );
					if ( $id < 1 ) {
						$report['rejected'][] = array(
							'order_id' => 0,
							'reason'   => 'order',
						);
						continue;
					}
					if ( isset( $orders[ $id ] ) ) {
						++$report['notices'];
						if ( $orders[ $id ] !== $order && ! isset( $skipped[ $id ] ) ) {
							$skipped[ $id ]        = true;
							$report['conflicts'][] = array(
								'reason'    => 'order_changed_between_reads',
								'kind'      => 'order',
								'order_ids' => array( $id ),
							);
						}
						continue;
					}
					$orders[ $id ] = $order;
					++$report['orders'];
				}
			}
		}
		foreach ( array_keys( $skipped ) as $id ) {
			unset( $orders[ $id ] );
		}
		ksort( $orders );
		return $orders;
	}

	/**
	 * Convierte un pedido en hechos de dinero y de línea. No escribe nada.
	 *
	 * @param array<string,mixed> $order Pedido normalizado.
	 * @param array<string,mixed> $report Informe en curso.
	 * @return array{facts:list<array<string,mixed>>,lines:list<array{fact:array<string,mixed>,gate:?string}>}
	 */
	private function build( array $order, array &$report ): array {
		$id     = (int) $order['order_id'];
		$facts  = array();
		$lines  = array();
		if ( isset( $order['unreadable'] ) ) {
			$report['unverified'][] = array(
				'order_id' => $id,
				'reason'   => 'amount_unreadable',
			);
			return array(
				'facts' => array(),
				'lines' => array(),
			);
		}
		$source = (string) ( $order['source'] ?? '' );
		$cur    = (string) ( $order['currency'] ?? '' );
		$total  = (int) ( $order['total_minor'] ?? 0 );
		$pay    = null;
		try {
			if ( ! empty( $order['paid'] ) ) {
				if ( ! is_string( $order['proof'] ?? null ) || '' === $order['proof'] ) {
					$report['unverified'][] = array(
						'order_id' => $id,
						'reason'   => 'no_external_proof',
					);
				} elseif ( isset( $order['approved_minor'] ) && (int) $order['approved_minor'] !== $total ) {
					$report['conflicts'][] = array(
						'reason'    => 'amount_mismatch',
						'kind'      => 'payment',
						'order_ids' => array( $id ),
					);
				} else {
					$paid_at = (string) $order['paid_at'];
					$pay     = MoneyMovement::make( 'payment', $source, (string) $order['proof'], $id, $total, $cur, $paid_at, $paid_at );
					$facts[] = $pay;
					$net     = 0;
					foreach ( (array) ( $order['lines'] ?? array() ) as $line ) {
						$net    += (int) $line['net_minor'];
						$lines[] = array(
							'fact' => MoneyMovement::line( 'paid', 'order', $id, (int) $line['item_id'], (int) $line['product_id'], (int) $line['variation_id'], (int) $line['qty'], (int) $line['net_minor'], $cur, $paid_at ),
							'gate' => $pay['evidence_key'],
						);
					}
					if ( $total !== $net ) {
						$report['unassigned'][] = array(
							'order_id'     => $id,
							'kind'         => 'order_minus_lines',
							'amount_minor' => $total - $net,
							'currency'     => $cur,
						);
					}
				}
			}
		} catch ( InvalidArgumentException $error ) {
			$pay                  = null;
			$facts                = array();
			$lines                = array();
			$report['rejected'][] = array(
				'order_id' => $id,
				'reason'   => $error->getMessage(),
			);
		}
		foreach ( (array) ( $order['refunds'] ?? array() ) as $refund ) {
			try {
				$proof   = 'r' . (int) $refund['refund_id'];
				$amount  = (int) $refund['amount_minor'];
				$fact    = MoneyMovement::make( 'refund', $source, $proof, $id, $amount, $cur, (string) $refund['at'], (string) $refund['at'] );
				$facts[] = $fact;
				$net     = 0;
				$rlines  = array();
				foreach ( (array) ( $refund['lines'] ?? array() ) as $line ) {
					$net     += abs( (int) $line['net_minor'] );
					$rlines[] = MoneyMovement::line( 'refunded', $proof, $id, (int) $line['parent_item_id'], (int) $line['product_id'], (int) $line['variation_id'], abs( (int) $line['qty'] ), abs( (int) $line['net_minor'] ), $cur, (string) $refund['at'] );
				}
				if ( ! $rlines ) {
					$report['unassigned'][] = array(
						'order_id'     => $id,
						'kind'         => 'refund_without_lines',
						'amount_minor' => -$amount,
						'currency'     => $cur,
					);
				} elseif ( $net > $amount ) {
					$report['unassigned'][] = array(
						'order_id'     => $id,
						'kind'         => 'lines_exceed_refund',
						'amount_minor' => -$amount,
						'currency'     => $cur,
					);
				} else {
					if ( $net < $amount ) {
						$report['unassigned'][] = array(
							'order_id'     => $id,
							'kind'         => 'refund_remainder',
							'amount_minor' => $net - $amount,
							'currency'     => $cur,
						);
					}
					foreach ( $rlines as $line ) {
						$lines[] = array(
							'fact' => $line,
							'gate' => $fact['evidence_key'],
						);
					}
				}
			} catch ( InvalidArgumentException $error ) {
				$report['rejected'][] = array(
					'order_id' => $id,
					'reason'   => $error->getMessage(),
				);
			}
		}
		return array(
			'facts' => $facts,
			'lines' => $lines,
		);
	}

	/**
	 * Escribe un hecho; un conflicto con lo ya guardado se informa y no se reescribe.
	 *
	 * @param string              $table `movements` o `signals`.
	 * @param array<string,mixed> $fact Hecho.
	 * @param bool                $apply Escribir o solo contar.
	 * @param array<string,mixed> $report Informe en curso.
	 * @return bool Si el hecho quedó asentado o se habría asentado.
	 * @throws RuntimeException Si el almacén falla por otra causa.
	 */
	private function write( string $table, array $fact, bool $apply, array &$report ): bool {
		try {
			if ( $apply ) {
				$this->store->put( $table, $fact );
			}
		} catch ( RuntimeException $error ) {
			if ( self::CONFLICT !== $error->getMessage() ) {
				throw $error;
			}
			$report['conflicts'][] = array(
				'reason'    => 'stored_fact_differs',
				'kind'      => (string) ( $fact['kind'] ?? $table ),
				'order_ids' => array( (int) $fact['order_id'] ),
			);
			return false;
		}
		++$report['written'][ 'movements' === $table ? 'movements' : 'lines' ];
		return true;
	}

	/**
	 * Indica si un instante cae dentro de `[from, until)`.
	 *
	 * @param string      $at    Instante.
	 * @param string|null $from  Inicio, o null sin ventana.
	 * @param string|null $until Fin, o null sin ventana.
	 */
	private function inside( string $at, ?string $from, ?string $until ): bool {
		return null === $from || null === $until || ( $at >= $from && $at < $until );
	}
}
