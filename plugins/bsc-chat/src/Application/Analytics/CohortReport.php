<?php
/**
 * Recompra, recencia, frecuencia y neto de clientes vinculados.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Domain\Analytics\EpisodePolicy;
use BSC\Chat\Domain\Analytics\MetricDefinitions;
use BSC\Chat\Ports\AnalyticsStore;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Cohorte de compradores nuevos y su segundo pedido a 30, 60 y 90 días. Solo lectura.
 *
 * - Un comprador es una clave opaca que entrega el vínculo verificado (`$buyers`). Un pedido sin vínculo no se une a nadie:
 *   se cuenta aparte y no entra en ninguna cifra de recompra.
 * - Una ventana solo se evalúa si el primer pedido tiene al menos N días cumplidos al momento de la consulta. Quien no la
 *   completó se informa como inmaduro y no entra en el denominador.
 * - Dos pedidos del mismo episodio son una sola conversión; un segundo pedido del episodio del primero no es recompra.
 * - Cobros, líneas, episodios y gasto no se mezclan: aquí solo se leen cobros netos (`movements`) y el vínculo
 *   pedido-episodio. Las monedas nunca se suman.
 * - La salida no lleva claves de comprador, episodio, pedido, hilo ni texto.
 */
final class CohortReport {
	public const WINDOWS       = array( 30, 60, 90 );
	public const MIN_GROUP     = 5;
	public const LOOKBACK_DAYS = 365;
	public const CHANNELS      = array( 'whatsapp', 'instagram', 'unattributed' );

	private const ZONE = 'America/Bogota';
	private const KEY  = '/^[A-Za-z0-9_-]{8,64}$/D';
	private const DAY  = 86400000000;

	/**
	 * Recibe las dependencias.
	 *
	 * @param AnalyticsStore $store Almacén analítico (solo lectura).
	 * @param Closure        $buyers Recibe una lista de pedidos y devuelve, por pedido, la clave opaca del cliente verificado o null.
	 * @param int            $min_group Tamaño mínimo de un grupo visible.
	 * @throws InvalidArgumentException Si el mínimo no protege a nadie.
	 */
	public function __construct( private readonly AnalyticsStore $store, private readonly Closure $buyers, private readonly int $min_group = self::MIN_GROUP ) {
		if ( $min_group < 2 || $min_group > 1000 ) {
			throw new InvalidArgumentException( 'Invalid minimum group.' );
		}
	}

	/**
	 * Período de Bogotá validado: máximo 92 días y nunca más allá del día de hoy.
	 *
	 * @param string $from_day Primer día, inclusivo.
	 * @param string $until_day Último día, exclusivo.
	 * @param string $now Instante actual, UTC.
	 * @return array{from_day:string,until_day:string,from:string,until:string,from_us:int,until_us:int,now_us:int}
	 * @throws InvalidArgumentException Si el período es inválido o futuro.
	 */
	public static function window( string $from_day, string $until_day, string $now ): array {
		$bounds = MetricDefinitions::bounds( $from_day, $until_day );
		$now_us = EpisodePolicy::micros( $now );
		$today  = ( new DateTimeImmutable( '@' . intdiv( $now_us, 1000000 ) ) )->setTimezone( new DateTimeZone( self::ZONE ) )->setTime( 0, 0 );
		$until  = EpisodePolicy::micros( $bounds['until'] );
		if ( $until > ( $today->getTimestamp() + 86400 ) * 1000000 ) {
			throw new InvalidArgumentException( 'Report period in the future.' );
		}
		return array(
			'from_day'  => $from_day,
			'until_day' => $until_day,
			'from'      => $bounds['from'],
			'until'     => $bounds['until'],
			'from_us'   => EpisodePolicy::micros( $bounds['from'] ),
			'until_us'  => $until,
			'now_us'    => $now_us,
		);
	}

	/**
	 * Instante UTC con microsegundos a partir de microsegundos.
	 *
	 * @param int $us Microsegundos desde la época.
	 */
	public static function stamp( int $us ): string {
		return gmdate( 'Y-m-d H:i:s', intdiv( $us, 1000000 ) ) . '.' . sprintf( '%06d', $us % 1000000 );
	}

	/**
	 * Decide qué celdas se ocultan: las pequeñas y, si queda una sola, la menor de las demás.
	 *
	 * @param array<int|string,int> $counts Conteo por celda.
	 * @param int                   $k Tamaño mínimo visible.
	 * @return array<int|string,?string> Motivo por celda o null si es visible.
	 */
	public static function guard( array $counts, int $k ): array {
		$why   = array_fill_keys( array_keys( $counts ), null );
		$small = array();
		foreach ( $counts as $key => $n ) {
			if ( $n > 0 && $n < $k ) {
				$why[ $key ] = 'small_group';
				$small[]     = $key;
			}
		}
		if ( 1 === count( $small ) ) {
			$best = null;
			foreach ( $counts as $key => $n ) {
				if ( null === $why[ $key ] && $n > 0 && ( null === $best || $n < $counts[ $best ] ) ) {
					$best = $key;
				}
			}
			if ( null !== $best ) {
				$why[ $best ] = 'complement';
			}
		}
		return $why;
	}

	/**
	 * Proporción en milésimas, redondeada al más cercano.
	 *
	 * @param int $part Parte.
	 * @param int $whole Total.
	 */
	public static function milli( int $part, int $whole ): ?int {
		return $whole > 0 ? intdiv( 2000 * $part + $whole, 2 * $whole ) : null;
	}

	/**
	 * Construye la cohorte de compradores nuevos del período.
	 *
	 * @param string $from_day Primer día de Bogotá.
	 * @param string $until_day Último día, exclusivo.
	 * @param string $now Instante actual, UTC.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el período no es válido.
	 */
	public function build( string $from_day, string $until_day, string $now ): array {
		$w       = self::window( $from_day, $until_day, $now );
		$start   = self::stamp( $w['from_us'] - self::LOOKBACK_DAYS * self::DAY );
		$end     = self::stamp( $w['now_us'] + self::DAY );
		$paid    = $this->orders( $start, $end, $w['now_us'] );
		$ids     = array_keys( $paid['orders'] );
		$invalid = 0;
		$links   = $ids ? $this->links( $ids, $invalid ) : array();
		$unit    = $this->units( $start, $end );

		$buyers = array();
		$total  = 0;
		$linked = 0;
		foreach ( $paid['orders'] as $id => $order ) {
			$in_period = $order['at'] >= $w['from_us'] && $order['at'] < $w['until_us'];
			$total    += $in_period ? 1 : 0;
			if ( ! isset( $links[ $id ] ) ) {
				continue;
			}
			$linked                        += $in_period ? 1 : 0;
			$order['unit']                  = $unit['unit'][ $id ] ?? 'o' . $id;
			$order['channel']               = $unit['channel'][ $order['unit'] ] ?? 'unattributed';
			$buyers[ $links[ $id ] ][ $id ] = $order;
		}

		$cohort = array();
		$prior  = 0;
		foreach ( $buyers as $key => $orders ) {
			uasort( $orders, static fn( array $a, array $b ): int => array( $a['at'], $a['id'] ) <=> array( $b['at'], $b['id'] ) );
			$first = reset( $orders );
			if ( $first['at'] < $w['from_us'] ) {
				++$prior;
			} elseif ( $first['at'] < $w['until_us'] ) {
				$cohort[ $key ] = array_values( $orders );
			}
		}
		ksort( $cohort );

		return array(
			'cohort'      => $this->summary( $cohort, $w ),
			'coverage'    => array(
				'orders'          => $total,
				'linked_orders'   => $linked,
				'unlinked_orders' => $total - $linked,
				'linked_milli'    => self::milli( $linked, $total ),
				'prior_buyers'    => $prior,
				'invalid_links'   => $invalid,
				'refunded_orders' => $paid['refunded'],
				'mixed_currency'  => $paid['mixed'],
			),
			'definitions' => array(
				'buyer'      => 'Cliente verificado por el vínculo de identidad. Un pedido sin vínculo no se une a nadie y no entra en la cohorte.',
				'cohort'     => 'Compradores cuyo primer pedido pagado con neto positivo cae en el período. Quien ya había comprado antes se cuenta aparte.',
				'repurchase' => 'Otro pedido pagado, de otro episodio, después del primero y dentro de N días. Dos pedidos de un episodio son una conversión.',
				'maturity'   => 'La ventana de N días solo se evalúa si el primer pedido ya tiene N días cumplidos. Los demás se informan como inmaduros.',
				'net'        => 'Cobros menos devoluciones por moneda, a la fecha de consulta. Las monedas no se suman.',
				'recency'    => 'Días completos desde el último pedido pagado con neto positivo.',
				'frequency'  => 'Episodios distintos con pedido pagado con neto positivo.',
			),
			'freshness'   => array(
				'as_of'               => $now,
				'newest_movement_at'  => $paid['newest'],
				'lag_seconds'         => null === $paid['newest'] ? null : max( 0, intdiv( $w['now_us'] - EpisodePolicy::micros( $paid['newest'] ), 1000000 ) ),
				'lookback_days'       => self::LOOKBACK_DAYS,
				'episodes_expire_day' => 90,
			),
		);
	}

	/**
	 * Pedidos pagados con neto positivo, por pedido, hasta el instante de consulta.
	 *
	 * @param string $start Inicio UTC.
	 * @param string $end Fin UTC.
	 * @param int    $now_us Instante de consulta.
	 * @return array{orders:array<int,array<string,mixed>>,newest:?string,invalid:int,refunded:int,mixed:int}
	 */
	private function orders( string $start, string $end, int $now_us ): array {
		$by     = array();
		$newest = null;
		foreach ( $this->store->read( 'movements', $start, $end ) as $row ) {
			$at = EpisodePolicy::micros( (string) $row['effective_at'] );
			if ( $at > $now_us ) {
				continue;
			}
			$id              = (int) $row['order_id'];
			$by[ $id ]['id'] = $id;
			$by[ $id ]['cur'][ (string) $row['currency'] ] = ( $by[ $id ]['cur'][ (string) $row['currency'] ] ?? 0 ) + (int) $row['amount_minor'];
			if ( 'payment' === $row['kind'] ) {
				$by[ $id ]['at'] = min( $by[ $id ]['at'] ?? $at, $at );
			}
			$newest = max( (string) $newest, (string) ( $row['received_at'] ?? $row['effective_at'] ) );
		}
		$out      = array();
		$refunded = 0;
		$mixed    = 0;
		ksort( $by );
		foreach ( $by as $id => $order ) {
			if ( ! isset( $order['at'] ) ) {
				continue;
			}
			if ( count( $order['cur'] ) > 1 ) {
				++$mixed;
				continue;
			}
			$currency = (string) array_key_first( $order['cur'] );
			$net      = (int) reset( $order['cur'] );
			if ( $net <= 0 ) {
				++$refunded;
				continue;
			}
			$out[ $id ] = array(
				'id'       => $id,
				'at'       => $order['at'],
				'currency' => $currency,
				'net'      => $net,
			);
		}
		return array(
			'orders'   => $out,
			'newest'   => '' === (string) $newest ? null : $newest,
			'invalid'  => 0,
			'refunded' => $refunded,
			'mixed'    => $mixed,
		);
	}

	/**
	 * Cliente verificado por pedido. Lo que no tenga la forma de una clave opaca no vincula.
	 *
	 * @param array<int,int> $ids Pedidos.
	 * @param int            $invalid Recibe cuántos vínculos se descartaron.
	 * @return array<int,string>
	 */
	private function links( array $ids, int &$invalid ): array {
		$out = array();
		foreach ( ( $this->buyers )( $ids ) as $order => $key ) {
			if ( null === $key ) {
				continue;
			}
			if ( ! is_string( $key ) || 1 !== preg_match( self::KEY, $key ) || ! in_array( (int) $order, $ids, true ) ) {
				++$invalid;
				continue;
			}
			$out[ (int) $order ] = $key;
		}
		return $out;
	}

	/**
	 * Episodio de cada pedido y canal de cada episodio.
	 *
	 * @param string $start Inicio UTC.
	 * @param string $end Fin UTC.
	 * @return array{unit:array<int,string>,channel:array<string,string>}
	 */
	private function units( string $start, string $end ): array {
		$channel = array();
		foreach ( $this->store->read( 'episodes', $start, $end ) as $row ) {
			$channel[ 'e' . $row['id'] ] = in_array( $row['channel'], array( 'whatsapp', 'instagram' ), true ) ? (string) $row['channel'] : 'unattributed';
		}
		$unit = array();
		foreach ( $this->store->read( 'signals', $start, $end ) as $row ) {
			if ( 'order.created' === $row['kind'] && null !== $row['order_id'] && null !== $row['episode_id'] ) {
				$unit[ (int) $row['order_id'] ] = 'e' . $row['episode_id'];
			}
		}
		foreach ( $this->store->read( 'order_credit', $start, $end, null, null, AttributionPolicy::MODEL ) as $row ) {
			if ( null !== $row['episode_id'] ) {
				$unit[ (int) $row['order_id'] ] = 'e' . $row['episode_id'];
			}
		}
		return array(
			'unit'    => $unit,
			'channel' => $channel,
		);
	}

	/**
	 * Cifras de la cohorte: recompra, recencia, frecuencia y neto.
	 *
	 * @param array<string,list<array<string,mixed>>> $cohort Pedidos por comprador, en orden.
	 * @param array<string,mixed>                     $w Período.
	 * @return array<string,mixed>
	 */
	private function summary( array $cohort, array $w ): array {
		$k       = $this->min_group;
		$windows = array();
		foreach ( self::WINDOWS as $days ) {
			$span = $days * self::DAY;
			$acc  = array();
			$late = 0;
			foreach ( $cohort as $orders ) {
				$first = $orders[0];
				if ( $first['at'] + $span > $w['now_us'] ) {
					++$late;
					continue;
				}
				$units = array();
				foreach ( array_slice( $orders, 1 ) as $order ) {
					if ( $order['unit'] !== $first['unit'] && $order['at'] > $first['at'] && $order['at'] <= $first['at'] + $span ) {
						$units[ $order['unit'] ] = true;
					}
				}
				foreach ( array( 'all', $first['channel'] ) as $group ) {
					$acc[ $group ]['n']         = ( $acc[ $group ]['n'] ?? 0 ) + 1;
					$acc[ $group ]['repeaters'] = ( $acc[ $group ]['repeaters'] ?? 0 ) + ( $units ? 1 : 0 );
					$acc[ $group ]['conv']      = ( $acc[ $group ]['conv'] ?? 0 ) + count( $units );
				}
			}
			$counts = array();
			foreach ( self::CHANNELS as $channel ) {
				$counts[ $channel ] = $acc[ $channel ]['n'] ?? 0;
			}
			$why = self::guard( $counts, $k );
			$by  = array();
			foreach ( $counts as $channel => $n ) {
				$by[] = array( 'key' => $channel ) + $this->rate( $acc[ $channel ] ?? array(), null === $why[ $channel ] ? null : $why[ $channel ] );
			}
			$windows[] = array(
				'days'       => $days,
				'immature'   => $late > 0 && $late < $k ? null : $late,
				'total'      => $this->rate( $acc['all'] ?? array(), null ),
				'by_channel' => $by,
			);
		}

		$recency   = array_fill_keys( array( 'd0_29', 'd30_59', 'd60_89', 'd90_plus' ), 0 );
		$frequency = array_fill_keys( array( 'one', 'two', 'three_plus' ), 0 );
		$net       = array();
		foreach ( $cohort as $orders ) {
			$days = intdiv( $w['now_us'] - end( $orders )['at'], self::DAY );
			++$recency[ $days < 30 ? 'd0_29' : ( $days < 60 ? 'd30_59' : ( $days < 90 ? 'd60_89' : 'd90_plus' ) ) ];
			$units = array();
			$cur   = array();
			foreach ( $orders as $order ) {
				$units[ $order['unit'] ]   = true;
				$cur[ $order['currency'] ] = ( $cur[ $order['currency'] ] ?? 0 ) + $order['net'];
			}
			$many = count( $units );
			++$frequency[ match ( true ) {
				1 === $many => 'one',
				2 === $many => 'two',
				default => 'three_plus',
			} ];
			foreach ( $cur as $currency => $sum ) {
				$net[ $currency ]['buyers'] = 1 + ( $net[ $currency ]['buyers'] ?? 0 );
				$net[ $currency ]['net']    = ( $net[ $currency ]['net'] ?? 0 ) + $sum;
			}
		}
		ksort( $net );
		$buyers = array();
		foreach ( $net as $currency => $row ) {
			$buyers[ $currency ] = $row['buyers'];
		}
		$why   = self::guard( $buyers, $k );
		$money = array();
		foreach ( $net as $currency => $row ) {
			$hide    = null !== $why[ $currency ];
			$money[] = array(
				'currency'      => (string) $currency,
				'buyers'        => $hide ? null : $row['buyers'],
				'net_minor'     => $hide ? null : $row['net'],
				'avg_net_minor' => $hide ? null : intdiv( $row['net'], $row['buyers'] ),
				'suppressed'    => $hide,
			);
		}
		$size = count( $cohort );
		$hide = $size > 0 && $size < $k;
		return array(
			'buyers'     => $hide ? null : $size,
			'suppressed' => $hide,
			'windows'    => $windows,
			'recency'    => $this->bucket( $recency ),
			'frequency'  => $this->bucket( $frequency ),
			'net'        => $money,
		);
	}

	/**
	 * Cifras de recompra de un grupo con su supresión.
	 *
	 * @param array<string,int> $acc Acumulado: n, repeaters y conv.
	 * @param ?string           $reason Motivo de ocultar la celda, si lo hay.
	 * @return array<string,mixed>
	 */
	private function rate( array $acc, ?string $reason ): array {
		$n    = $acc['n'] ?? 0;
		$rep  = $acc['repeaters'] ?? 0;
		$k    = $this->min_group;
		$cell = ( $n > 0 && $n < $k ) ? 'small_group' : $reason;
		if ( null === $cell && ( ( $rep > 0 && $rep < $k ) || ( $n - $rep > 0 && $n - $rep < $k ) ) ) {
			$cell = 'small_split';
		}
		$hide_n = null !== $reason || ( $n > 0 && $n < $k );
		return array(
			'n'           => $hide_n ? null : $n,
			'repeaters'   => null === $cell ? $rep : null,
			'rate_milli'  => null === $cell ? self::milli( $rep, $n ) : null,
			'conversions' => null === $cell ? ( $acc['conv'] ?? 0 ) : null,
			'suppressed'  => null !== $cell,
			'reason'      => $cell,
		);
	}

	/**
	 * Celdas de una distribución con supresión.
	 *
	 * @param array<string,int> $counts Conteo por celda.
	 * @return list<array<string,mixed>>
	 */
	private function bucket( array $counts ): array {
		$why = self::guard( $counts, $this->min_group );
		$out = array();
		foreach ( $counts as $key => $n ) {
			$out[] = array(
				'key'        => (string) $key,
				'n'          => null === $why[ $key ] ? $n : null,
				'suppressed' => null !== $why[ $key ],
				'reason'     => $why[ $key ],
			);
		}
		return $out;
	}
}
