<?php
/**
 * Definiciones y cálculo de retorno vinculado por anuncio.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Analytics;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Regla pura que cruza gasto consolidado con cobros netos acreditados.
 *
 * Mantiene separados: cobros (movimientos), líneas, episodios y gasto. El gasto se consolida por anuncio y día antes del cruce,
 * un pedido suma una sola vez en el anuncio ganador, y el valor que reporta Meta nunca se mezcla con el valor interno.
 * Sin datos personales: solo identificadores de anuncio, códigos, canales, importes enteros y fechas.
 */
final class MetricDefinitions {
	public const MODEL    = AttributionPolicy::MODEL;
	public const TIMEZONE = 'America/Bogota';

	/** Días adicionales tras el período de contacto para que llegue el pago. */
	public const GRACE_DAYS = 7;

	/** Tope del período de un informe. */
	public const MAX_SPAN_DAYS = 92;

	private const CURRENCIES = array( 'COP', 'USD', 'EUR' );
	private const ID         = '/^[A-Za-z0-9_-]{1,48}$/D';

	/** Campos del export plano, en orden. Cualquier otro se rechaza. */
	public const EXPORT_FIELDS = array( 'ad_id', 'campaign_id', 'currency', 'spend_minor', 'orders', 'paid_minor', 'refunded_minor', 'net_minor', 'roas_milli', 'roas_reason', 'assists', 'first_source', 'meta_value_minor', 'meta_currency', 'provisional' );

	/**
	 * Catálogo de métricas para el panel: nombre, fórmula, fuente y límites de lectura.
	 *
	 * @return array<string,array{label:string,formula:string,source:string,note:string}>
	 */
	public static function catalog(): array {
		return array(
			'linked_net'    => array(
				'label'   => 'Cobro neto vinculado',
				'formula' => 'cobros verificados − devoluciones vinculadas, de pedidos con crédito a ese anuncio',
				'source'  => 'movements + order_credit',
				'note'    => 'Un pedido suma una vez, en el anuncio ganador. Las ventas sin anuncio quedan fuera del numerador.',
			),
			'spend'         => array(
				'label'   => 'Inversión consolidada',
				'formula' => 'suma de ad_day por anuncio y día, una sola vez, incluidos anuncios sin ventas',
				'source'  => 'ad_day',
				'note'    => 'Sin filas de gasto se muestra «sin dato». Nunca cero implícito.',
			),
			'linked_roas'   => array(
				'label'   => 'ROAS vinculado',
				'formula' => 'cobro neto vinculado ÷ inversión consolidada, misma moneda y misma zona horaria',
				'source'  => 'derivada',
				'note'    => 'Comparado por fecha de contacto con siete días adicionales para el pago. Provisional hasta cerrar esa gracia. No prueba causalidad.',
			),
			'assists'       => array(
				'label'   => 'Asistencias',
				'formula' => 'pedidos donde el anuncio fue un contacto válido pero no el último',
				'source'  => 'touches',
				'note'    => 'Cuenta pedidos, no dinero. No duplica crédito.',
			),
			'first_source'  => array(
				'label'   => 'Primera fuente',
				'formula' => 'pedidos cuyo primer contacto válido fue el anuncio',
				'source'  => 'touches',
				'note'    => 'Cuenta pedidos, no dinero. Es independiente del ganador.',
			),
			'meta_reported' => array(
				'label'   => 'Valor reportado por Meta',
				'formula' => 'valor de compra que informa Meta para el anuncio',
				'source'  => 'Meta',
				'note'    => 'Columna aparte. No se suma ni se concilia con el cobro neto interno.',
			),
		);
	}

	/**
	 * Límites UTC del período de contacto y de la ventana de pago.
	 *
	 * @param string $from_day Primer día de Bogotá, inclusivo (`Y-m-d`).
	 * @param string $until_day Último día de Bogotá, exclusivo.
	 * @return array{from:string,until:string,pay_until:string}
	 * @throws InvalidArgumentException Si el período no es válido.
	 */
	public static function bounds( string $from_day, string $until_day ): array {
		$from  = self::midnight( $from_day );
		$until = self::midnight( $until_day );
		if ( $from >= $until || ( $until - $from ) > self::MAX_SPAN_DAYS * 86400 ) {
			throw new InvalidArgumentException( 'Invalid report period.' );
		}
		return array(
			'from'      => gmdate( 'Y-m-d H:i:s', $from ) . '.000000',
			'until'     => gmdate( 'Y-m-d H:i:s', $until ) . '.000000',
			'pay_until' => gmdate( 'Y-m-d H:i:s', $until + self::GRACE_DAYS * 86400 ) . '.000000',
		);
	}

	/**
	 * Consolida el gasto por anuncio sin duplicar pauta.
	 *
	 * Una fila por cuenta, anuncio y día. La repetición idéntica cuenta una vez; si difiere, gana la sincronización más reciente
	 * (el almacén también reemplaza). Nunca suma totales de campaña con su desglose: solo hay filas de anuncio.
	 *
	 * @param array<int,array<string,mixed>> $rows Filas de `ad_day`.
	 * @return array<string,array{ad_id:string,accounts:list<string>,campaign_id:string,currency:?string,timezone:?string,spend_minor:int,days:int,conflict:?string}>
	 * @throws InvalidArgumentException Si una fila no es válida.
	 */
	public static function spend( array $rows ): array {
		$days = array();
		foreach ( $rows as $row ) {
			$account  = (string) ( $row['account_id'] ?? '' );
			$ad       = (string) ( $row['ad_id'] ?? '' );
			$day      = (string) ( $row['local_day'] ?? '' );
			$currency = (string) ( $row['currency'] ?? '' );
			$spend    = $row['spend_minor'] ?? null;
			if ( 1 !== preg_match( self::ID, $account ) || 1 !== preg_match( self::ID, $ad ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $day )
				|| ! in_array( $currency, self::CURRENCIES, true ) || ! is_numeric( $spend ) || (int) $spend < 0 ) {
				throw new InvalidArgumentException( 'Invalid spend row.' );
			}
			$key = $account . '|' . $ad . '|' . $day;
			if ( isset( $days[ $key ] ) && (string) $days[ $key ]['synced_at'] > (string) ( $row['synced_at'] ?? '' ) ) {
				continue; // Gana la sincronización más reciente.
			}
			$days[ $key ] = array(
				'account'     => $account,
				'ad'          => $ad,
				'campaign'    => (string) ( $row['campaign_id'] ?? '' ),
				'currency'    => $currency,
				'timezone'    => (string) ( $row['timezone_name'] ?? '' ),
				'spend_minor' => (int) $spend,
				'synced_at'   => (string) ( $row['synced_at'] ?? '' ),
			);
		}
		ksort( $days );
		$out = array();
		foreach ( $days as $day ) {
			$ad                                        = $day['ad'];
			$out[ $ad ]                                = $out[ $ad ] ?? array(
				'ad_id'       => $ad,
				'accounts'    => array(),
				'campaign_id' => $day['campaign'],
				'currency'    => $day['currency'],
				'timezone'    => $day['timezone'],
				'spend_minor' => 0,
				'days'        => 0,
				'conflict'    => null,
			);
			$out[ $ad ]['accounts'][ $day['account'] ] = $day['account'];
			if ( $out[ $ad ]['currency'] !== $day['currency'] ) {
				$out[ $ad ]['conflict'] = 'currency_conflict';
			}
			if ( $out[ $ad ]['timezone'] !== $day['timezone'] ) {
				$out[ $ad ]['conflict'] = $out[ $ad ]['conflict'] ?? 'timezone_mismatch';
			}
			$out[ $ad ]['spend_minor'] += $day['spend_minor'];
			++$out[ $ad ]['days'];
		}
		ksort( $out, SORT_STRING );
		foreach ( $out as &$row ) {
			$row['accounts'] = array_values( $row['accounts'] );
			if ( self::TIMEZONE !== $row['timezone'] ) {
				$row['conflict'] = $row['conflict'] ?? 'timezone_mismatch';
			}
			if ( count( $row['accounts'] ) > 1 ) {
				$row['conflict'] = 'ambiguous_account';
			}
		}
		return $out;
	}

	/**
	 * Razón entre cobro y gasto en milésimas, redondeada al más cercano. Sin gasto positivo no hay razón.
	 *
	 * @param int  $net_minor Cobro neto en unidad menor.
	 * @param ?int $spend_minor Gasto en unidad menor, o null si no hay dato.
	 */
	public static function roas( int $net_minor, ?int $spend_minor ): ?int {
		if ( null === $spend_minor || $spend_minor <= 0 ) {
			return null;
		}
		$sign = $net_minor < 0 ? -1 : 1;
		return intdiv( 2 * $net_minor * 1000 + $sign * $spend_minor, 2 * $spend_minor );
	}

	/**
	 * Cruza gasto consolidado con créditos resueltos. Una sola pasada, sin duplicar pauta ni pedidos.
	 *
	 * @param array<string,array<string,mixed>> $spend Resultado de `spend()`.
	 * @param array<int,array<string,mixed>>    $credits Pedidos con anuncio: `order_id`, `ad_id`, `channel`, `paid`, `refunded`, `assists`, `first_ad`.
	 * @param array<int,array<string,mixed>>    $unattributed Pedidos sin anuncio: `order_id`, `reason`, `paid`, `refunded`.
	 * @param array<string,array<string,mixed>> $meta Valor reportado por Meta por anuncio: `value_minor`, `currency`.
	 * @param bool                              $provisional Si la gracia de pago aún no termina.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si un pedido se repite o un dato no es válido.
	 */
	public static function join( array $spend, array $credits, array $unattributed, array $meta, bool $provisional ): array {
		$ads    = array();
		$seen   = array();
		$new_ad = static fn( string $ad ): array => array(
			'ad_id'        => $ad,
			'campaign_id'  => $spend[ $ad ]['campaign_id'] ?? null,
			'account_id'   => $spend[ $ad ]['accounts'][0] ?? null,
			'currency'     => $spend[ $ad ]['currency'] ?? null,
			'spend_minor'  => $spend[ $ad ]['spend_minor'] ?? null,
			'spend_flag'   => $spend[ $ad ]['conflict'] ?? ( isset( $spend[ $ad ] ) ? null : 'no_data' ),
			'orders'       => 0,
			'money'        => array(),
			'assists'      => 0,
			'first_source' => 0,
			'channels'     => array(),
		);
		foreach ( $spend as $ad => $row ) {
			$ads[ (string) $ad ] = $new_ad( (string) $ad );
		}
		foreach ( $credits as $credit ) {
			$id = (int) $credit['order_id'];
			$ad = (string) $credit['ad_id'];
			if ( $id < 1 || isset( $seen[ $id ] ) || 1 !== preg_match( self::ID, $ad ) ) {
				throw new InvalidArgumentException( 'Invalid credit.' );
			}
			$seen[ $id ] = true;
			$ads[ $ad ]  = $ads[ $ad ] ?? $new_ad( $ad );
			++$ads[ $ad ]['orders'];
			self::add_money( $ads[ $ad ]['money'], $credit );
			if ( ! empty( $credit['channel'] ) ) {
				$ads[ $ad ]['channels'][ (string) $credit['channel'] ] = true;
			}
			foreach ( (array) ( $credit['assists'] ?? array() ) as $assist ) {
				$ads[ (string) $assist ] = $ads[ (string) $assist ] ?? $new_ad( (string) $assist );
				++$ads[ (string) $assist ]['assists'];
			}
			if ( isset( $credit['first_ad'] ) && is_string( $credit['first_ad'] ) ) {
				$ads[ $credit['first_ad'] ] = $ads[ $credit['first_ad'] ] ?? $new_ad( $credit['first_ad'] );
				++$ads[ $credit['first_ad'] ]['first_source'];
			}
		}
		$none = array();
		foreach ( $unattributed as $order ) {
			$id = (int) $order['order_id'];
			if ( $id < 1 || isset( $seen[ $id ] ) ) {
				throw new InvalidArgumentException( 'Invalid unattributed order.' );
			}
			$seen[ $id ]               = true;
			$reason                    = (string) $order['reason'];
			$none[ $reason ]['orders'] = ( $none[ $reason ]['orders'] ?? 0 ) + 1;
			$none[ $reason ]['money']  = $none[ $reason ]['money'] ?? array();
			self::add_money( $none[ $reason ]['money'], $order );
		}
		ksort( $ads, SORT_STRING );
		$rows = array();
		foreach ( $ads as $ad => $row ) {
			$rows[] = self::finish( $row, $meta[ (string) $ad ] ?? null );
		}
		ksort( $none );
		return array(
			'ads'          => $rows,
			'campaigns'    => self::campaigns( $rows ),
			'totals'       => self::totals( $rows ),
			'unattributed' => self::unattributed( $none ),
			'provisional'  => $provisional,
		);
	}

	/**
	 * Valida y recorta una fila para exportar: lista cerrada, sin URL, correo, espacios ni campos extra.
	 *
	 * @param array<string,mixed> $row Fila de anuncio del informe.
	 * @param bool                $provisional Estado del informe.
	 * @return array<string,string|int|bool|null>
	 * @throws InvalidArgumentException Si algún valor puede identificar a una persona.
	 */
	public static function export_row( array $row, bool $provisional ): array {
		$flat = array(
			'ad_id'            => $row['ad_id'],
			'campaign_id'      => $row['campaign_id'],
			'currency'         => $row['currency'],
			'spend_minor'      => $row['spend_minor'],
			'orders'           => $row['orders'],
			'paid_minor'       => $row['paid_minor'],
			'refunded_minor'   => $row['refunded_minor'],
			'net_minor'        => $row['net_minor'],
			'roas_milli'       => $row['roas_milli'],
			'roas_reason'      => $row['roas_reason'],
			'assists'          => $row['assists'],
			'first_source'     => $row['first_source'],
			'meta_value_minor' => $row['meta']['value_minor'] ?? null,
			'meta_currency'    => $row['meta']['currency'] ?? null,
			'provisional'      => $provisional,
		);
		foreach ( $flat as $value ) {
			if ( is_string( $value ) && 1 === preg_match( '#://|@|\s#', $value ) ) {
				throw new InvalidArgumentException( 'Sensitive value.' );
			}
		}
		return $flat;
	}

	/**
	 * Acumula cobro y devolución por moneda.
	 *
	 * @param array<string,array{paid:int,refunded:int}> $money Acumulador.
	 * @param array<string,mixed>                        $order Pedido con `paid` y `refunded` por moneda.
	 * @throws InvalidArgumentException Si una moneda o un importe no son válidos.
	 */
	private static function add_money( array &$money, array $order ): void {
		foreach ( array( 'paid', 'refunded' ) as $field ) {
			foreach ( (array) ( $order[ $field ] ?? array() ) as $currency => $amount ) {
				if ( ! in_array( $currency, self::CURRENCIES, true ) || ! is_int( $amount ) || $amount < 0 ) {
					throw new InvalidArgumentException( 'Invalid money.' );
				}
				$money[ $currency ]            = $money[ $currency ] ?? array(
					'paid'     => 0,
					'refunded' => 0,
				);
				$money[ $currency ][ $field ] += $amount;
			}
		}
	}

	/**
	 * Completa una fila: neto, ROAS y su razón, y la columna de Meta aparte.
	 *
	 * @param array<string,mixed>      $row Fila acumulada.
	 * @param array<string,mixed>|null $meta Valor de Meta.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el valor de Meta no es válido.
	 */
	private static function finish( array $row, ?array $meta ): array {
		$currency = $row['currency'];
		$money    = $row['money'];
		if ( null === $currency && 1 === count( $money ) ) {
			$currency = (string) array_key_first( $money );
		}
		$own     = null !== $currency ? ( $money[ $currency ] ?? array(
			'paid'     => 0,
			'refunded' => 0,
		) ) : array(
			'paid'     => 0,
			'refunded' => 0,
		);
		$net     = $own['paid'] - $own['refunded'];
		$foreign = array_diff( array_keys( $money ), null === $currency ? array() : array( $currency ) );
		$reason  = null;
		$spend   = $row['spend_minor'];
		if ( null !== $row['spend_flag'] ) {
			$reason = $row['spend_flag'];
		} elseif ( $foreign ) {
			$reason = 'currency_mismatch';
		} elseif ( 0 === $spend ) {
			$reason = 'zero_spend';
		}
		$roas = null === $reason ? self::roas( $net, $spend ) : null;
		$out  = array(
			'ad_id'          => $row['ad_id'],
			'campaign_id'    => $row['campaign_id'],
			'account_id'     => $row['account_id'],
			'currency'       => $currency,
			'spend_minor'    => 'no_data' === $row['spend_flag'] ? null : $spend,
			'orders'         => $row['orders'],
			'paid_minor'     => $own['paid'],
			'refunded_minor' => $own['refunded'],
			'net_minor'      => $net,
			'roas_milli'     => $roas,
			'roas_reason'    => $reason,
			'assists'        => $row['assists'],
			'first_source'   => $row['first_source'],
			'channels'       => array_keys( $row['channels'] ),
			'meta'           => null,
		);
		sort( $out['channels'], SORT_STRING );
		if ( null !== $meta ) {
			$value = $meta['value_minor'] ?? null;
			$cur   = $meta['currency'] ?? null;
			if ( ! is_int( $value ) || $value < 0 || ! in_array( $cur, self::CURRENCIES, true ) ) {
				throw new InvalidArgumentException( 'Invalid Meta value.' );
			}
			$out['meta'] = array(
				'value_minor' => $value,
				'currency'    => $cur,
				'roas_milli'  => $cur === $currency && null === $row['spend_flag'] ? self::roas( $value, $spend ) : null,
			);
		}
		return $out;
	}

	/**
	 * Campañas: el gasto de cada anuncio entra una vez. Un destino distinto por anuncio oculta el ROAS por canal.
	 *
	 * @param array<int,array<string,mixed>> $rows Filas de anuncio completas.
	 * @return array<string,mixed>
	 */
	private static function campaigns( array $rows ): array {
		$campaigns = array();
		foreach ( $rows as $row ) {
			$campaign = $row['campaign_id'];
			if ( null === $campaign || '' === $campaign ) {
				continue;
			}
			$campaigns[ $campaign ]             = $campaigns[ $campaign ] ?? array(
				'campaign_id' => $campaign,
				'currency'    => $row['currency'],
				'spend_minor' => 0,
				'net_minor'   => 0,
				'orders'      => 0,
				'ads'         => 0,
				'channels'    => array(),
				'complete'    => true,
			);
			$campaigns[ $campaign ]['channels'] = array_merge( $campaigns[ $campaign ]['channels'], $row['channels'] );
			if ( null === $row['roas_reason'] ) {
				$campaigns[ $campaign ]['spend_minor'] += (int) $row['spend_minor'];
				$campaigns[ $campaign ]['net_minor']   += $row['net_minor'];
				$campaigns[ $campaign ]['orders']      += $row['orders'];
				++$campaigns[ $campaign ]['ads'];
			} else {
				$campaigns[ $campaign ]['complete'] = false;
			}
		}
		ksort( $campaigns, SORT_STRING );
		$out      = array();
		$channels = array();
		foreach ( $campaigns as $campaign ) {
			$set     = array_values( array_unique( $campaign['channels'] ) );
			$mixed   = count( $set ) > 1;
			$unknown = array() === $set;
			$reason  = $mixed ? 'mixed_destinations' : ( $unknown ? 'unknown_destination' : null );
			$out[]   = array(
				'campaign_id'    => $campaign['campaign_id'],
				'currency'       => $campaign['currency'],
				'spend_minor'    => $campaign['spend_minor'],
				'net_minor'      => $campaign['net_minor'],
				'orders'         => $campaign['orders'],
				'roas_milli'     => $campaign['ads'] > 0 ? self::roas( $campaign['net_minor'], $campaign['spend_minor'] ) : null,
				'channel'        => null === $reason ? $set[0] : null,
				'channel_hidden' => $reason,
				'complete'       => $campaign['complete'],
			);
			if ( null === $reason && $campaign['ads'] > 0 ) {
				$key                              = $set[0] . '|' . $campaign['currency'];
				$channels[ $key ]                 = $channels[ $key ] ?? array(
					'channel'     => $set[0],
					'currency'    => $campaign['currency'],
					'spend_minor' => 0,
					'net_minor'   => 0,
					'orders'      => 0,
				);
				$channels[ $key ]['spend_minor'] += $campaign['spend_minor'];
				$channels[ $key ]['net_minor']   += $campaign['net_minor'];
				$channels[ $key ]['orders']      += $campaign['orders'];
			}
		}
		ksort( $channels );
		foreach ( $channels as &$channel ) {
			$channel['roas_milli'] = self::roas( $channel['net_minor'], $channel['spend_minor'] );
		}
		return array(
			'rows'     => $out,
			'channels' => array_values( $channels ),
		);
	}

	/**
	 * Totales por moneda. El ROAS usa solo anuncios con base de cálculo; el resto se informa aparte.
	 *
	 * @param array<int,array<string,mixed>> $rows Filas de anuncio.
	 * @return array<string,array<string,mixed>>
	 */
	private static function totals( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$currency = $row['currency'];
			if ( null === $currency ) {
				continue;
			}
			$out[ $currency ]                      = $out[ $currency ] ?? array(
				'spend_minor'             => 0,
				'linked_net_minor'        => 0,
				'linked_orders'           => 0,
				'basis_spend_minor'       => 0,
				'basis_net_minor'         => 0,
				'net_without_basis_minor' => 0,
				'ads_without_spend'       => 0,
				'meta_value_minor'        => 0,
				'roas_milli'              => null,
			);
			$out[ $currency ]['linked_net_minor'] += $row['net_minor'];
			$out[ $currency ]['linked_orders']    += $row['orders'];
			if ( null !== $row['spend_minor'] ) {
				$out[ $currency ]['spend_minor'] += $row['spend_minor'];
			}
			if ( null === $row['roas_reason'] ) {
				$out[ $currency ]['basis_spend_minor'] += (int) $row['spend_minor'];
				$out[ $currency ]['basis_net_minor']   += $row['net_minor'];
			} else {
				$out[ $currency ]['net_without_basis_minor'] += $row['net_minor'];
				if ( 'no_data' === $row['roas_reason'] ) {
					++$out[ $currency ]['ads_without_spend'];
				}
			}
			if ( null !== $row['meta'] && $row['meta']['currency'] === $currency ) {
				$out[ $currency ]['meta_value_minor'] += $row['meta']['value_minor'];
			}
		}
		ksort( $out );
		foreach ( $out as &$total ) {
			$total['roas_milli'] = self::roas( $total['basis_net_minor'], $total['basis_spend_minor'] );
		}
		return $out;
	}

	/**
	 * Resume pedidos sin anuncio por motivo y moneda. No entran al numerador del ROAS.
	 *
	 * @param array<string,array<string,mixed>> $none Acumulador por motivo.
	 * @return array{orders:int,reasons:array<string,int>,net_by_currency:array<string,int>}
	 */
	private static function unattributed( array $none ): array {
		$orders = 0;
		$net    = array();
		$why    = array();
		foreach ( $none as $reason => $group ) {
			$orders        += $group['orders'];
			$why[ $reason ] = $group['orders'];
			foreach ( $group['money'] as $currency => $amount ) {
				$net[ $currency ] = ( $net[ $currency ] ?? 0 ) + $amount['paid'] - $amount['refunded'];
			}
		}
		ksort( $net );
		return array(
			'orders'          => $orders,
			'reasons'         => $why,
			'net_by_currency' => $net,
		);
	}

	/**
	 * Medianoche de Bogotá como segundo UTC.
	 *
	 * @param string $day Fecha `Y-m-d`.
	 * @throws InvalidArgumentException Si no es una fecha real.
	 */
	private static function midnight( string $day ): int {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, new DateTimeZone( self::TIMEZONE ) );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $day || (int) $date->format( 'Y' ) < 2000 ) {
			throw new InvalidArgumentException( 'Invalid report day.' );
		}
		return $date->getTimestamp();
	}
}
