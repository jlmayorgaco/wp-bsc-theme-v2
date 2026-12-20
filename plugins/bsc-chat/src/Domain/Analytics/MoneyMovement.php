<?php
/**
 * Regla pura del libro de cobros, devoluciones y líneas.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Analytics;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Construye movimientos de dinero y hechos de línea sin tocar almacén, red ni WordPress.
 *
 * El importe del pedido vive solo en `movements`. Las líneas (`line.paid`, `line.refunded`) llevan su neto y nunca
 * repiten el total del pedido. Los importes son enteros en unidad menor, con la moneda explícita: nada suma monedas.
 */
final class MoneyMovement {
	public const CURRENCIES     = array( 'COP', 'USD', 'EUR' );
	public const KINDS          = array( 'payment', 'refund', 'chargeback', 'reversal' );
	public const ZONE           = 'America/Bogota';
	public const RETENTION_DAYS = 90;
	private const FORMAT        = 'Y-m-d H:i:s.u';

	/**
	 * Clave estable de un movimiento: tipo, origen y prueba externa. La moneda no entra: la misma prueba con otra
	 * moneda o importe es un conflicto visible, no un segundo movimiento.
	 *
	 * @param string $kind Tipo de movimiento.
	 * @param string $source Pasarela o ámbito de la prueba (`wompi`, `cod`).
	 * @param string $proof Identificador externo.
	 * @throws InvalidArgumentException Si algo no tiene el formato esperado.
	 */
	public static function key( string $kind, string $source, string $proof ): string {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			throw new InvalidArgumentException( 'kind' );
		}
		if ( 1 !== preg_match( '/^[a-z0-9_-]{1,24}$/D', $source ) ) {
			throw new InvalidArgumentException( 'source' );
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9_.:-]{1,64}$/D', $proof ) ) {
			throw new InvalidArgumentException( 'proof' );
		}
		return hash( 'sha256', 'bsc-bi-movement|' . $kind . '|' . $source . '|' . $proof );
	}

	/**
	 * Hecho de `movements`. El pago es positivo; devolución, contracargo y reversión son negativos.
	 *
	 * @param string $kind Tipo.
	 * @param string $source Origen de la prueba.
	 * @param string $proof Prueba externa.
	 * @param int    $order_id Pedido.
	 * @param int    $magnitude_minor Magnitud positiva en unidad menor.
	 * @param string $currency Moneda ISO admitida.
	 * @param string $effective_at Instante en que ocurrió, UTC con microsegundos.
	 * @param string $received_at Instante del registro de origen, UTC. Fijo para que reprocesar no cambie la fila.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Con el campo inválido como mensaje.
	 */
	public static function make( string $kind, string $source, string $proof, int $order_id, int $magnitude_minor, string $currency, string $effective_at, string $received_at ): array {
		$key = self::key( $kind, $source, $proof );
		if ( $order_id < 1 ) {
			throw new InvalidArgumentException( 'order' );
		}
		if ( $magnitude_minor < 1 ) {
			throw new InvalidArgumentException( 'amount' );
		}
		if ( ! in_array( $currency, self::CURRENCIES, true ) ) {
			throw new InvalidArgumentException( 'currency' );
		}
		EpisodePolicy::micros( $effective_at );
		EpisodePolicy::micros( $received_at );
		return array(
			'evidence_key' => $key,
			'order_id'     => $order_id,
			'kind'         => $kind,
			'amount_minor' => 'payment' === $kind ? $magnitude_minor : -$magnitude_minor,
			'currency'     => $currency,
			'effective_at' => $effective_at,
			'received_at'  => $received_at,
		);
	}

	/**
	 * Hecho de línea para `signals`: neto de la línea, nunca el total del pedido.
	 *
	 * @param string $event `paid` o `refunded`.
	 * @param string $scope Identificador estable del origen (pedido o devolución).
	 * @param int    $order_id Pedido.
	 * @param int    $item_id Línea del pedido original.
	 * @param int    $product_id Producto, 0 si no existe.
	 * @param int    $variation_id Variación, 0 si no hay.
	 * @param int    $units Unidades, siempre positivas.
	 * @param int    $net_minor Neto de la línea, positivo.
	 * @param string $currency Moneda.
	 * @param string $at Instante, UTC.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Con el campo inválido como mensaje.
	 */
	public static function line( string $event, string $scope, int $order_id, int $item_id, int $product_id, int $variation_id, int $units, int $net_minor, string $currency, string $at ): array {
		if ( ! in_array( $event, array( 'paid', 'refunded' ), true ) ) {
			throw new InvalidArgumentException( 'event' );
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9_.:-]{1,64}$/D', $scope ) ) {
			throw new InvalidArgumentException( 'scope' );
		}
		if ( $order_id < 1 || $item_id < 0 || $product_id < 0 || $variation_id < 0 ) {
			throw new InvalidArgumentException( 'order' );
		}
		if ( $units < 1 || $net_minor < 0 ) {
			throw new InvalidArgumentException( 'amount' );
		}
		if ( ! in_array( $currency, self::CURRENCIES, true ) ) {
			throw new InvalidArgumentException( 'currency' );
		}
		EpisodePolicy::micros( $at );
		$sign = 'paid' === $event ? 1 : -1;
		return array(
			'event_key'      => hash( 'sha256', 'bsc-bi-line|' . $event . '|' . $scope . '|' . $order_id . '|' . $item_id . '|' . $product_id . '|' . $variation_id ),
			'channel'        => 'web',
			'order_id'       => $order_id,
			'kind'           => 'line.' . $event,
			'actor'          => 'system',
			'product_id'     => $product_id > 0 ? $product_id : null,
			'variation_id'   => $variation_id > 0 ? $variation_id : null,
			'order_item_id'  => $item_id > 0 ? $item_id : null,
			'units_delta'    => $sign * $units,
			'item_net_minor' => $sign * $net_minor,
			'currency'       => $currency,
			'occurred_at'    => $at,
			'received_at'    => $at,
			'expires_at'     => ( new DateTimeImmutable( $at, new DateTimeZone( 'UTC' ) ) )->modify( '+' . self::RETENTION_DAYS . ' days' )->format( self::FORMAT ),
		);
	}

	/**
	 * Día en Bogotá de un instante UTC.
	 *
	 * @param string $utc Instante UTC con microsegundos.
	 * @throws InvalidArgumentException Si la fecha no es válida.
	 */
	public static function day( string $utc ): string {
		EpisodePolicy::micros( $utc );
		return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( self::ZONE ) )->format( 'Y-m-d' );
	}

	/**
	 * Quita repeticiones idénticas y separa los conflictos: la misma clave con otro pedido, importe, moneda o fecha.
	 * Un conflicto no deja pasar ninguna de sus versiones.
	 *
	 * @param array<int,array<string,mixed>> $facts Hechos de `movements`.
	 * @return array{unique:list<array<string,mixed>>,duplicates:int,conflicts:list<array{order_ids:list<int>,kind:string}>}
	 */
	public static function dedupe( array $facts ): array {
		$groups = array();
		foreach ( $facts as $fact ) {
			$groups[ (string) $fact['evidence_key'] ][] = $fact;
		}
		$unique     = array();
		$duplicates = 0;
		$conflicts  = array();
		foreach ( $groups as $group ) {
			$first = $group[0];
			$same  = true;
			foreach ( $group as $fact ) {
				$same = $same && $fact === $first;
			}
			if ( $same ) {
				$unique[]    = $first;
				$duplicates += count( $group ) - 1;
				continue;
			}
			$ids = array_values( array_unique( array_map( static fn( array $f ): int => (int) $f['order_id'], $group ) ) );
			sort( $ids );
			$conflicts[] = array(
				'order_ids' => $ids,
				'kind'      => (string) $first['kind'],
			);
		}
		return array(
			'unique'     => $unique,
			'duplicates' => $duplicates,
			'conflicts'  => $conflicts,
		);
	}

	/**
	 * Separa los movimientos que ya pueden asentarse de las salidas que esperan al cobro.
	 *
	 * Una salida (devolución, contracargo, reversión) queda pendiente si el pedido no tiene cobro en esa moneda,
	 * si el cobro es posterior, o si la suma de salidas superaría lo cobrado hasta ese momento.
	 *
	 * @param array<int,array<string,mixed>> $facts Hechos de `movements` sin repeticiones.
	 * @return array{ready:list<array<string,mixed>>,pending:list<array{fact:array<string,mixed>,reason:string}>}
	 */
	public static function hold( array $facts ): array {
		$by_order = array();
		foreach ( $facts as $fact ) {
			$by_order[ (int) $fact['order_id'] ][] = $fact;
		}
		ksort( $by_order );
		$ready   = array();
		$pending = array();
		foreach ( $by_order as $group ) {
			$payments = array();
			$outflows = array();
			foreach ( $group as $fact ) {
				if ( 'payment' === $fact['kind'] ) {
					$payments[] = $fact;
					$ready[]    = $fact;
				} else {
					$outflows[] = $fact;
				}
			}
			usort( $outflows, static fn( array $a, array $b ): int => array( $a['effective_at'], $a['evidence_key'] ) <=> array( $b['effective_at'], $b['evidence_key'] ) );
			$out = array();
			foreach ( $outflows as $fact ) {
				$currency = (string) $fact['currency'];
				$same     = array_filter( $payments, static fn( array $p ): bool => $p['currency'] === $currency );
				$paid     = array_sum( array_map( static fn( array $p ): int => (int) $p['amount_minor'], array_filter( $same, static fn( array $p ): bool => $p['effective_at'] <= $fact['effective_at'] ) ) );
				$reason   = '';
				if ( ! $same ) {
					$reason = $payments ? 'currency_mismatch' : 'no_payment';
				} elseif ( $paid <= 0 ) {
					$reason = 'before_payment';
				} elseif ( ( $out[ $currency ] ?? 0 ) + abs( (int) $fact['amount_minor'] ) > $paid ) {
					$reason = 'exceeds_payment';
				}
				if ( '' !== $reason ) {
					$pending[] = array(
						'fact'   => $fact,
						'reason' => $reason,
					);
					continue;
				}
				$out[ $currency ] = ( $out[ $currency ] ?? 0 ) + abs( (int) $fact['amount_minor'] );
				$ready[]          = $fact;
			}
		}
		return array(
			'ready'   => $ready,
			'pending' => $pending,
		);
	}

	/**
	 * Cobros, devoluciones y neto por moneda y por día de Bogotá. Nunca mezcla monedas.
	 *
	 * @param array<int,array<string,mixed>> $rows Movimientos tal como los devuelve el almacén.
	 * @return array<string,array{payments:int,refunds:int,net:int,days:array<string,array{payments:int,refunds:int,net:int}>}>
	 * @throws InvalidArgumentException Si una moneda o un tipo no existe.
	 */
	public static function totals( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$currency = (string) $row['currency'];
			$kind     = (string) $row['kind'];
			$amount   = (int) $row['amount_minor'];
			if ( ! in_array( $currency, self::CURRENCIES, true ) || ! in_array( $kind, self::KINDS, true ) || ( 'payment' === $kind ) !== ( $amount > 0 ) || 0 === $amount ) {
				throw new InvalidArgumentException( 'movement' );
			}
			$day                                = self::day( (string) $row['effective_at'] );
			$out[ $currency ]                 ??= array(
				'payments' => 0,
				'refunds'  => 0,
				'net'      => 0,
				'days'     => array(),
			);
			$out[ $currency ]['days'][ $day ] ??= array(
				'payments' => 0,
				'refunds'  => 0,
				'net'      => 0,
			);
			$field                              = $amount > 0 ? 'payments' : 'refunds';
			$out[ $currency ][ $field ]        += abs( $amount );
			$out[ $currency ]['days'][ $day ][ $field ] += abs( $amount );
			$out[ $currency ]['net']                    += $amount;
			$out[ $currency ]['days'][ $day ]['net']    += $amount;
		}
		ksort( $out );
		foreach ( $out as &$currency_totals ) {
			ksort( $currency_totals['days'] );
		}
		return $out;
	}

	/**
	 * Estado de cobro de cada pedido: pagado, abonado o sin cobro. Separa abonos de ventas totalmente cobradas.
	 *
	 * @param array<int,array{total_minor:int,currency:string}> $orders Importe nominal por pedido.
	 * @param array<int,array<string,mixed>>                    $rows Movimientos del almacén.
	 * @return array<string,array{paid_orders:int,partial_orders:int,deposit_minor:int,remaining_minor:int}>
	 */
	public static function orders( array $orders, array $rows ): array {
		$paid = array();
		foreach ( $rows as $row ) {
			if ( (int) $row['amount_minor'] > 0 ) {
				$id          = (int) $row['order_id'];
				$paid[ $id ] = ( $paid[ $id ] ?? 0 ) + (int) $row['amount_minor'];
			}
		}
		$out = array();
		foreach ( $orders as $id => $order ) {
			$sum                = $paid[ (int) $id ] ?? 0;
			$currency           = $order['currency'];
			$out[ $currency ] ??= array(
				'paid_orders'     => 0,
				'partial_orders'  => 0,
				'deposit_minor'   => 0,
				'remaining_minor' => 0,
			);
			if ( $sum >= $order['total_minor'] && $sum > 0 ) {
				++$out[ $currency ]['paid_orders'];
			} elseif ( $sum > 0 ) {
				++$out[ $currency ]['partial_orders'];
				$out[ $currency ]['deposit_minor']   += $sum;
				$out[ $currency ]['remaining_minor'] += $order['total_minor'] - $sum;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Unidades y neto por moneda, día de Bogotá y SKU (variación o, si no hay, producto).
	 *
	 * @param array<int,array<string,mixed>> $rows Hechos de `signals` con `line.paid` o `line.refunded`.
	 * @return array<string,array<string,array<string,array{units:int,net_minor:int}>>>
	 */
	public static function by_day_sku( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! in_array( $row['kind'] ?? '', array( 'line.paid', 'line.refunded' ), true ) ) {
				continue;
			}
			$sku                                        = ! empty( $row['variation_id'] ) ? 'v' . (int) $row['variation_id'] : ( ! empty( $row['product_id'] ) ? 'p' . (int) $row['product_id'] : 'sin-sku' );
			$day                                        = self::day( (string) $row['occurred_at'] );
			$currency                                   = (string) $row['currency'];
			$out[ $currency ][ $day ][ $sku ]         ??= array(
				'units'     => 0,
				'net_minor' => 0,
			);
			$out[ $currency ][ $day ][ $sku ]['units'] += (int) $row['units_delta'];
			$out[ $currency ][ $day ][ $sku ]['net_minor'] += (int) $row['item_net_minor'];
		}
		ksort( $out );
		foreach ( $out as &$days ) {
			ksort( $days );
			foreach ( $days as &$skus ) {
				ksort( $skus );
			}
		}
		return $out;
	}
}
