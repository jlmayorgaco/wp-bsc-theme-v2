<?php
/**
 * Consultas agregadas de reportes: campañas, servicio, productos, horarios y comentarios.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Analytics\EpisodePolicy;
use BSC\Chat\Domain\Analytics\MetricDefinitions;
use BSC\Chat\Ports\AnalyticsStore;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Cinco reportes de solo lectura, cada uno por separado, sobre los hechos ya asentados. Solo cuentan WhatsApp e Instagram:
 * el total es la suma de ambos canales y nunca se promedian percentiles (se calculan sobre las muestras de cada grupo).
 *
 * Sin datos personales: ningún reporte lleva hilo, episodio, pedido, persona, texto ni token. Un grupo con entre 1 y
 * `min_group - 1` casos se suprime y, si queda un único grupo suprimido, también el más pequeño de sus hermanos, para que
 * el total no lo delate por resta. Cobros, líneas, episodios y gasto vienen de fuentes distintas y no se mezclan.
 */
final class BuildReport {
	public const KINDS     = array( 'campaigns', 'service', 'products', 'hours', 'comments' );
	public const CHANNELS  = array( 'whatsapp', 'instagram' );
	public const PURPOSES  = array( 'purchase', 'support', 'comment', 'other' );
	public const MIN_GROUP = 5;
	/** Pasadas estas horas sin hechos nuevos, el reporte se marca como desactualizado. */
	public const STALE_SECONDS = 21600;

	private const ZONE = 'America/Bogota';
	private const TIME = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D';
	private const SAFE = '/^[A-Za-z0-9_.:\/-]{0,80}$/D';
	/** Claves cuyo valor identifica una fila de una lista al exportar. */
	private const ROW_KEYS = array( 'key', 'ad_id', 'campaign_id', 'sku', 'currency' );

	/**
	 * Recibe las dependencias.
	 *
	 * @param AnalyticsStore    $store Almacén analítico (solo lectura).
	 * @param AssignOrderCredit $roi Retorno vinculado de BI08, fuente del reporte de campañas.
	 * @param int               $min_group Tamaño mínimo de un grupo visible.
	 * @throws InvalidArgumentException Si el mínimo no protege a nadie.
	 */
	public function __construct(
		private readonly AnalyticsStore $store,
		private readonly AssignOrderCredit $roi,
		private readonly int $min_group = self::MIN_GROUP
	) {
		if ( $min_group < 2 || $min_group > 1000 ) {
			throw new InvalidArgumentException( 'Invalid minimum group.' );
		}
	}

	/**
	 * Período de Bogotá validado: máximo 92 días y nunca más allá del día de hoy.
	 *
	 * @param string $from_day Primer día, inclusivo (`Y-m-d`).
	 * @param string $until_day Último día, exclusivo.
	 * @param string $now Instante actual, UTC (`Y-m-d H:i:s.u`).
	 * @return array{from_day:string,until_day:string,from:string,until:string,days:int,partial:bool,complete_until:string,timezone:string}
	 * @throws InvalidArgumentException Si el período es inválido, excesivo o futuro.
	 */
	public function period( string $from_day, string $until_day, string $now ): array {
		$bounds = MetricDefinitions::bounds( $from_day, $until_day );
		$at     = EpisodePolicy::micros( $now );
		$today  = ( new DateTimeImmutable( '@' . intdiv( $at, 1000000 ) ) )->setTimezone( new DateTimeZone( self::ZONE ) )->setTime( 0, 0 );
		$start  = $today->getTimestamp();
		$until  = EpisodePolicy::micros( $bounds['until'] );
		if ( $until > ( $start + 86400 ) * 1000000 ) {
			throw new InvalidArgumentException( 'Report period in the future.' );
		}
		$from = EpisodePolicy::micros( $bounds['from'] );
		return array(
			'from_day'       => $from_day,
			'until_day'      => $until_day,
			'from'           => $bounds['from'],
			'until'          => $bounds['until'],
			'days'           => intdiv( $until - $from, 86400 * 1000000 ),
			'partial'        => $until > $start * 1000000,
			'complete_until' => $until > $start * 1000000 ? gmdate( 'Y-m-d H:i:s', $start ) . '.000000' : $bounds['until'],
			'timezone'       => self::ZONE,
		);
	}

	/**
	 * Construye un reporte.
	 *
	 * @param string            $kind Uno de KINDS.
	 * @param string            $from_day Primer día de Bogotá.
	 * @param string            $until_day Último día de Bogotá, exclusivo.
	 * @param array<int,string> $channels Canales autorizados y pedidos.
	 * @param string            $now Instante actual, UTC.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el tipo, los canales o el período no son válidos.
	 */
	public function build( string $kind, string $from_day, string $until_day, array $channels, string $now ): array {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			throw new InvalidArgumentException( 'Unknown report.' );
		}
		$channels = array_values( array_unique( $channels ) );
		sort( $channels, SORT_STRING );
		if ( ! $channels || array_diff( $channels, self::CHANNELS ) ) {
			throw new InvalidArgumentException( 'Invalid channels.' );
		}
		$period = $this->period( $from_day, $until_day, $now );
		$result = match ( $kind ) {
			'campaigns' => $this->campaigns( $period, $now ),
			'service'   => $this->service( $period, $channels ),
			'products'  => $this->products( $period, $channels ),
			'hours'     => $this->hours( $period, $channels ),
			'comments'  => $this->comments( $period, $channels ),
		};
		$newest = $result['newest'];
		$lag    = null === $newest ? null : max( 0, intdiv( EpisodePolicy::micros( $now ) - EpisodePolicy::micros( $newest ), 1000000 ) );
		return array(
			'kind'      => $kind,
			'period'    => array(
				'from'           => $period['from_day'],
				'until'          => $period['until_day'],
				'timezone'       => $period['timezone'],
				'days'           => $period['days'],
				'partial'        => $period['partial'],
				'complete_until' => $period['complete_until'],
			),
			'channels'  => $channels,
			'policy'    => array(
				'min_group'   => $this->min_group,
				'suppression' => 'Un grupo con entre 1 y min_group - 1 casos se oculta; si queda uno solo se oculta también el menor de sus hermanos.',
				'percentiles' => 'Rango más cercano sobre las muestras de cada grupo. Nunca se promedian percentiles.',
			),
			'freshness' => array(
				'as_of'          => $now,
				'newest_fact_at' => $newest,
				'lag_seconds'    => $lag,
				'stale'          => null === $lag || $lag > self::STALE_SECONDS,
			),
			'data'      => $result['data'],
		) + ( isset( $result['definitions'] ) ? array( 'definitions' => $result['definitions'] ) : array() );
	}

	/**
	 * Exportación agregada plana: una fila por cifra, con lista cerrada de caracteres.
	 *
	 * @param string            $kind Tipo de reporte.
	 * @param string            $from_day Primer día.
	 * @param string            $until_day Último día, exclusivo.
	 * @param array<int,string> $channels Canales.
	 * @param string            $now Instante actual, UTC.
	 * @return array{filename:string,rows:int,csv:string}
	 * @throws InvalidArgumentException Si algún valor podría identificar a una persona.
	 */
	public function export( string $kind, string $from_day, string $until_day, array $channels, string $now ): array {
		$report = $this->build( $kind, $from_day, $until_day, $channels, $now );
		$lines  = array( 'kind,from,until,path,value' );
		$rows   = 0;
		foreach ( array( 'period', 'channels', 'freshness', 'data' ) as $section ) {
			foreach ( self::flatten( $section, $report[ $section ] ) as $path => $value ) {
				$lines[] = implode( ',', array( self::cell( $kind ), self::cell( $from_day ), self::cell( $until_day ), self::cell( $path ), self::cell( $value ) ) );
				++$rows;
			}
		}
		return array(
			'filename' => 'bsc-report-' . $kind . '-' . $from_day . '-' . $until_day . '.csv',
			'rows'     => $rows,
			'csv'      => implode( "\r\n", $lines ) . "\r\n",
		);
	}

	/**
	 * Percentil por rango más cercano sobre muestras ordenadas.
	 *
	 * @param array<int,int> $samples Muestras en milisegundos, ordenadas.
	 * @param int            $percent Percentil de 1 a 100.
	 */
	public static function percentile( array $samples, int $percent ): ?int {
		$n = count( $samples );
		return 0 === $n ? null : $samples[ intdiv( $percent * $n + 99, 100 ) - 1 ];
	}

	/**
	 * Reporte de campañas: retorno vinculado de BI08 con los grupos pequeños suprimidos.
	 *
	 * @param array<string,mixed> $period Período.
	 * @param string              $now Instante actual.
	 * @return array{data:array<string,mixed>,newest:?string,definitions:mixed}
	 */
	private function campaigns( array $period, string $now ): array {
		$report = $this->roi->report( $period['from_day'], $period['until_day'], $now );
		$ads    = array();
		foreach ( $report['ads'] as $row ) {
			$ads[] = array_intersect_key( $row, array_flip( array( 'ad_id', 'campaign_id', 'currency', 'spend_minor', 'orders', 'paid_minor', 'refunded_minor', 'net_minor', 'roas_milli', 'roas_reason', 'assists', 'first_source', 'channels' ) ) );
		}
		$hide = array();
		foreach ( array( 'orders', 'assists', 'first_source' ) as $field ) {
			$hide[ $field ] = $this->protect( array_column( $ads, $field, 'ad_id' ) );
		}
		foreach ( $ads as $index => $row ) {
			$ad = $row['ad_id'];
			foreach ( array( 'assists', 'first_source' ) as $field ) {
				if ( null !== $hide[ $field ][ $ad ] ) {
					$ads[ $index ][ $field ] = null;
				}
			}
			$ads[ $index ]['suppressed'] = null !== $hide['orders'][ $ad ];
			if ( $ads[ $index ]['suppressed'] ) {
				foreach ( array( 'orders', 'paid_minor', 'refunded_minor', 'net_minor', 'roas_milli' ) as $field ) {
					$ads[ $index ][ $field ] = null;
				}
				$ads[ $index ]['roas_reason'] = 'suppressed';
			}
		}
		$rows = $report['campaigns']['rows'];
		$cmap = $this->protect( array_column( $rows, 'orders', 'campaign_id' ) );
		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['suppressed'] = null !== $cmap[ $row['campaign_id'] ];
			if ( $rows[ $index ]['suppressed'] ) {
				$rows[ $index ]['orders']     = null;
				$rows[ $index ]['net_minor']  = null;
				$rows[ $index ]['roas_milli'] = null;
			}
		}
		$totals = array();
		foreach ( $report['totals'] as $currency => $row ) {
			$small = $this->small( $row['linked_orders'] );
			foreach ( array( 'linked_net_minor', 'linked_orders', 'basis_net_minor', 'net_without_basis_minor', 'roas_milli' ) as $field ) {
				$row[ $field ] = $small ? null : $row[ $field ];
			}
			unset( $row['meta_value_minor'] );
			$totals[] = array( 'currency' => $currency ) + $row + array( 'suppressed' => $small );
		}
		$none = $report['unattributed'];
		$flag = $this->small( $none['orders'] );
		$why  = array();
		foreach ( $this->protect( $none['reasons'] ) as $reason => $state ) {
			$why[] = array(
				'key'        => (string) $reason,
				'orders'     => null === $state ? $none['reasons'][ $reason ] : null,
				'suppressed' => null !== $state,
			);
		}
		$method = $report['method'];
		$hidden = $this->small( $method['orders'] );
		$data   = array(
			'ads'          => $ads,
			'campaigns'    => $rows,
			'totals'       => $totals,
			'unattributed' => array(
				'orders'          => $flag ? null : $none['orders'],
				'reasons'         => $why,
				'net_by_currency' => $flag ? null : $none['net_by_currency'],
				'suppressed'      => $flag,
			),
			'provisional'  => $report['provisional'],
			'method'       => array(
				'model'        => $method['model'],
				'window_days'  => $method['window_days'],
				'grace_days'   => $method['grace_days'],
				'comparison'   => $method['comparison'],
				'attributed'   => $hidden ? null : $method['attributed'],
				'orders'       => $hidden ? null : $method['orders'],
				'coverage_pct' => $hidden ? null : $method['coverage_pct'],
			),
		);
		$newest = null;
		foreach ( $this->store->read( 'ad_day', $period['from_day'], $period['until_day'] ) as $row ) {
			$newest = max( (string) $newest, (string) $row['synced_at'] );
		}
		return array(
			'data'        => $data,
			'newest'      => '' === (string) $newest ? null : $newest,
			'definitions' => $method['definitions'],
		);
	}

	/**
	 * Servicio: primeras respuestas útiles, bot, traspaso a asesora y resolución.
	 *
	 * @param array<string,mixed> $period Período.
	 * @param array<int,string>   $channels Canales.
	 * @return array{data:array<string,mixed>,newest:?string}
	 */
	private function service( array $period, array $channels ): array {
		$episodes = $this->episodes( $period['from'], $period['until'], $channels );
		$newest   = null;
		foreach ( $episodes as $row ) {
			$newest = max( (string) $newest, (string) $row['started_at'] );
		}
		$defs    = array(
			'first_useful' => array( 'started_at', 'first_useful_at', false ),
			'bot'          => array( 'started_at', 'first_bot_at', false ),
			'handoff'      => array( 'first_handoff_at', 'first_agent_at', true ),
			'resolution'   => array( 'started_at', 'resolved_at', false ),
		);
		$metrics = array();
		foreach ( $defs as $name => $def ) {
			$groups = array(
				'by_channel' => array_fill_keys( $channels, array() ),
				'by_purpose' => array_fill_keys( self::PURPOSES, array() ),
			);
			foreach ( $episodes as $row ) {
				if ( $def[2] && null === ( $row[ $def[0] ] ?? null ) ) {
					continue;
				}
				$groups['by_channel'][ $row['channel'] ][] = $row;
				$groups['by_purpose'][ $row['purpose'] ][] = $row;
			}
			$all              = array_merge( ...array_values( $groups['by_channel'] ) );
			$metric           = array( 'total' => $this->stat( $all, $def, count( $all ) ) );
			$blank            = array( 'samples', 'pending', 'invalid', 'p50_ms', 'p90_ms', 'percentile_reason' );
			$metric          += array_map(
				fn( array $group ): array => $this->cells( array_map( 'count', $group ), array_map( fn( array $rows ): array => $this->stat( $rows, $def, count( $rows ) ), $group ), $blank ),
				$groups
			);
			$metrics[ $name ] = $metric;
		}
		return array(
			'data'   => array( 'metrics' => $metrics ),
			'newest' => '' === (string) $newest ? null : $newest,
		);
	}

	/**
	 * Estadísticas de un grupo: universo, muestras válidas, pendientes y percentiles.
	 *
	 * @param list<array<string,mixed>>       $rows Episodios del grupo.
	 * @param array{0:string,1:string,2:bool} $def Inicio, fin y si el universo exige inicio.
	 * @param int                             $universe Tamaño del grupo.
	 * @return array<string,mixed>
	 */
	private function stat( array $rows, array $def, int $universe ): array {
		$samples = array();
		$pending = 0;
		$invalid = 0;
		foreach ( $rows as $row ) {
			if ( null === ( $row[ $def[1] ] ?? null ) ) {
				++$pending;
				continue;
			}
			$delta = EpisodePolicy::micros( (string) $row[ $def[1] ] ) - EpisodePolicy::micros( (string) $row[ $def[0] ] );
			if ( $delta < 0 ) {
				++$invalid;
				continue;
			}
			$samples[] = intdiv( $delta, 1000 );
		}
		sort( $samples );
		$few = count( $samples ) < $this->min_group;
		if ( $this->small( $universe ) ) {
			return array(
				'n'                 => null,
				'suppressed'        => true,
				'samples'           => null,
				'pending'           => null,
				'invalid'           => null,
				'p50_ms'            => null,
				'p90_ms'            => null,
				'percentile_reason' => 'small_group',
			);
		}
		return array(
			'n'                 => $universe,
			'suppressed'        => false,
			'samples'           => count( $samples ),
			'pending'           => $pending,
			'invalid'           => $invalid,
			'p50_ms'            => $few ? null : self::percentile( $samples, 50 ),
			'p90_ms'            => $few ? null : self::percentile( $samples, 90 ),
			'percentile_reason' => $few && $universe > 0 ? 'few_samples' : null,
		);
	}

	/**
	 * Productos: demanda por chat y líneas vendidas o devueltas, por SKU (variación o, si no hay, producto).
	 *
	 * @param array<string,mixed> $period Período.
	 * @param array<int,string>   $channels Canales de la demanda. Las líneas vienen de la tienda y no tienen canal de chat.
	 * @return array{data:array<string,mixed>,newest:?string}
	 */
	private function products( array $period, array $channels ): array {
		$skus   = array();
		$totals = array();
		$newest = null;
		$seen   = array();
		foreach ( $this->store->read( 'signals', $period['from'], $period['until'] ) as $index => $row ) {
			$kind = (string) $row['kind'];
			if ( ! in_array( $kind, array( 'line.paid', 'line.refunded', 'product.asked', 'stock.missed' ), true ) ) {
				continue;
			}
			$chat = in_array( $kind, array( 'product.asked', 'stock.missed' ), true );
			if ( $chat && ! in_array( $row['channel'], $channels, true ) ) {
				continue;
			}
			$newest         = max( (string) $newest, (string) $row['occurred_at'] );
			$sku            = ! empty( $row['variation_id'] ) ? 'v' . (int) $row['variation_id'] : ( ! empty( $row['product_id'] ) ? 'p' . (int) $row['product_id'] : 'sin-sku' );
			$skus[ $sku ] ??= array(
				'sold_units'     => 0,
				'refunded_units' => 0,
				'net_units'      => 0,
				'asked'          => 0,
				'missed'         => 0,
				'events'         => 0,
				'money'          => array(),
			);
			if ( $chat ) {
				$once = $kind . '|' . $sku . '|' . ( $row['episode_id'] ?? 'row' . $index );
				if ( isset( $seen[ $once ] ) ) {
					continue;
				}
				$seen[ $once ] = true;
				++$skus[ $sku ][ 'product.asked' === $kind ? 'asked' : 'missed' ];
				++$skus[ $sku ]['events'];
				continue;
			}
			$units    = (int) $row['units_delta'];
			$net      = (int) $row['item_net_minor'];
			$currency = (string) $row['currency'];
			++$skus[ $sku ]['events'];
			$skus[ $sku ]['net_units'] += $units;
			$skus[ $sku ][ 'line.paid' === $kind ? 'sold_units' : 'refunded_units' ] += abs( $units );
			$skus[ $sku ]['money'][ $currency ]                                       = ( $skus[ $sku ]['money'][ $currency ] ?? 0 ) + $net;
			$totals[ $currency ]['net_minor'] = ( $totals[ $currency ]['net_minor'] ?? 0 ) + $net;
			$totals[ $currency ]['net_units'] = ( $totals[ $currency ]['net_units'] ?? 0 ) + $units;
		}
		ksort( $skus, SORT_STRING );
		ksort( $totals, SORT_STRING );
		$why  = $this->protect( array_map( static fn( array $s ): int => $s['events'], $skus ) );
		$rows = array();
		foreach ( $skus as $sku => $row ) {
			$hidden = null !== $why[ $sku ];
			$money  = array();
			foreach ( $row['money'] as $currency => $net ) {
				$money[] = array(
					'currency'  => $currency,
					'net_minor' => $net,
				);
			}
			$rows[] = array(
				'sku'            => (string) $sku,
				'suppressed'     => $hidden,
				'sold_units'     => $hidden ? null : $row['sold_units'],
				'refunded_units' => $hidden ? null : $row['refunded_units'],
				'net_units'      => $hidden ? null : $row['net_units'],
				'asked'          => $hidden ? null : $row['asked'],
				'missed'         => $hidden ? null : $row['missed'],
				'money'          => $hidden ? null : $money,
			);
		}
		$events = array_sum( array_column( $skus, 'events' ) );
		$closed = $this->small( $events );
		$sums   = array();
		foreach ( $totals as $currency => $row ) {
			$sums[] = array( 'currency' => $currency ) + ( $closed ? array(
				'net_minor' => null,
				'net_units' => null,
			) : $row );
		}
		return array(
			'data'   => array(
				'skus'   => $rows,
				'totals' => array(
					'events'     => $closed ? null : $events,
					'suppressed' => $closed,
					'money'      => $sums,
				),
			),
			'newest' => '' === (string) $newest ? null : $newest,
		);
	}

	/**
	 * Horarios: inicios de episodio y pagos por hora y día de la semana de Bogotá, con su denominador.
	 *
	 * Solo cuentan los días completos. Los días de la semana muestran cuántas veces ocurrieron en el período.
	 *
	 * @param array<string,mixed> $period Período.
	 * @param array<int,string>   $channels Canales de los inicios. Los pagos son de la tienda y no tienen canal.
	 * @return array{data:array<string,mixed>,newest:?string}
	 */
	private function hours( array $period, array $channels ): array {
		$days    = array_fill( 1, 7, 0 );
		$total   = 0;
		$cursor  = new DateTimeImmutable( $period['from_day'], new DateTimeZone( self::ZONE ) );
		$last    = EpisodePolicy::micros( $period['complete_until'] );
		$newest  = null;
		$closing = new DateTimeImmutable( '@' . intdiv( $last, 1000000 ) );
		while ( $cursor->getTimestamp() < $closing->getTimestamp() ) {
			++$days[ (int) $cursor->format( 'N' ) ];
			++$total;
			$cursor = $cursor->modify( '+1 day' );
		}
		$starts   = array();
		$payments = array();
		if ( $total > 0 ) {
			foreach ( $this->episodes( $period['from'], $period['complete_until'], $channels ) as $row ) {
				$starts[] = array( $row['started_at'], $row['channel'] );
				$newest   = max( (string) $newest, (string) $row['started_at'] );
			}
			foreach ( $this->store->read( 'movements', $period['from'], $period['complete_until'] ) as $row ) {
				if ( 'payment' === $row['kind'] ) {
					$payments[] = array( $row['effective_at'], 'store' );
					$newest     = max( (string) $newest, (string) $row['received_at'] );
				}
			}
		}
		return array(
			'data'   => array(
				'denominators' => array(
					'days'           => $total,
					'weekday_days'   => array_map(
						static fn( int $weekday, int $n ): array => array(
							'key'  => 'd' . $weekday,
							'days' => $n,
						),
						array_keys( $days ),
						$days
					),
					'partial_weeks'  => 0 !== $total % 7,
					'complete_until' => $period['complete_until'],
				),
				'starts'       => $this->clock( $starts, $days, $total, $channels ),
				'payments'     => $this->clock( $payments, $days, $total, array() ),
			),
			'newest' => '' === (string) $newest ? null : $newest,
		);
	}

	/**
	 * Distribuye hechos por hora y día de la semana de Bogotá.
	 *
	 * @param list<array{0:string,1:string}> $facts Instante UTC y grupo.
	 * @param array<int,int>                 $days Ocurrencias de cada día de la semana.
	 * @param int                            $total Días completos.
	 * @param array<int,string>              $groups Grupos (canales) del desglose.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si un instante no es válido.
	 */
	private function clock( array $facts, array $days, int $total, array $groups ): array {
		$hours    = array_fill_keys( array_map( static fn( int $h ): string => sprintf( 'h%02d', $h ), range( 0, 23 ) ), 0 );
		$weekdays = array_fill_keys( array_map( static fn( int $d ): string => 'd' . $d, range( 1, 7 ) ), 0 );
		$by_group = array_fill_keys( $groups, 0 );
		foreach ( $facts as $fact ) {
			$local = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s.u', $fact[0], new DateTimeZone( 'UTC' ) );
			if ( false === $local ) {
				throw new InvalidArgumentException( 'Invalid UTC timestamp.' );
			}
			$local = $local->setTimezone( new DateTimeZone( self::ZONE ) );
			++$hours[ sprintf( 'h%02d', (int) $local->format( 'G' ) ) ];
			++$weekdays[ 'd' . $local->format( 'N' ) ];
			if ( isset( $by_group[ $fact[1] ] ) ) {
				++$by_group[ $fact[1] ];
			}
		}
		$rate = static fn( int $n, int $per ): ?int => $per > 0 ? intdiv( 2000 * $n + $per, 2 * $per ) : null;
		$by_h = array();
		$by_d = array();
		foreach ( $hours as $key => $n ) {
			$by_h[ $key ] = array( 'per_day_milli' => $rate( $n, $total ) );
		}
		foreach ( $weekdays as $key => $n ) {
			$by_d[ $key ] = array(
				'days'          => $days[ (int) substr( $key, 1 ) ],
				'per_day_milli' => $rate( $n, $days[ (int) substr( $key, 1 ) ] ),
			);
		}
		$out = array( 'total' => $this->tally( count( $facts ) ) );
		if ( $groups ) {
			$out['by_channel'] = $this->cells( $by_group );
		}
		$out['by_hour']    = $this->cells( $hours, $by_h, array( 'per_day_milli' ) );
		$out['by_weekday'] = $this->cells( $weekdays, $by_d, array( 'per_day_milli' ) );
		return $out;
	}

	/**
	 * Comentarios: iniciales, respuestas del equipo y del público, eliminados y temas.
	 *
	 * @param array<string,mixed> $period Período.
	 * @param array<int,string>   $channels Canales.
	 * @return array{data:array<string,mixed>,newest:?string}
	 */
	private function comments( array $period, array $channels ): array {
		$count  = array(
			'created' => array_fill_keys( $channels, 0 ),
			'deleted' => array_fill_keys( $channels, 0 ),
		);
		$reply  = array(
			'team'   => 0,
			'public' => 0,
			'other'  => 0,
		);
		$topics = array();
		$labels = array();
		$newest = null;
		foreach ( $this->store->read( 'signals', $period['from'], $period['until'] ) as $row ) {
			$kind = (string) $row['kind'];
			if ( ! in_array( $kind, array( 'comment.created', 'comment.replied', 'comment.deleted' ), true ) || ! in_array( $row['channel'], $channels, true ) ) {
				continue;
			}
			$newest = max( (string) $newest, (string) $row['occurred_at'] );
			if ( 'comment.replied' === $kind ) {
				++$reply[ match ( $row['actor'] ) {
					'agent', 'bot' => 'team',
					'customer'     => 'public',
					default        => 'other',
				} ];
				continue;
			}
			++$count[ 'comment.created' === $kind ? 'created' : 'deleted' ][ $row['channel'] ];
			if ( 'comment.created' === $kind ) {
				$topic            = (string) ( $row['topic'] ?? 'unclassified' );
				$label            = (string) ( $row['label_source'] ?? 'none' );
				$topics[ $topic ] = ( $topics[ $topic ] ?? 0 ) + 1;
				$labels[ $label ] = ( $labels[ $label ] ?? 0 ) + 1;
			}
		}
		ksort( $topics, SORT_STRING );
		ksort( $labels, SORT_STRING );
		return array(
			'data'   => array(
				'created' => array(
					'total'      => $this->tally( array_sum( $count['created'] ) ),
					'by_channel' => $this->cells( $count['created'] ),
					'by_topic'   => $this->cells( $topics ),
					'by_label'   => $this->cells( $labels ),
				),
				'replies' => $this->cells( $reply ),
				'deleted' => array(
					'total'      => $this->tally( array_sum( $count['deleted'] ) ),
					'by_channel' => $this->cells( $count['deleted'] ),
				),
			),
			'newest' => '' === (string) $newest ? null : $newest,
		);
	}

	/**
	 * Episodios del período, solo de los canales pedidos.
	 *
	 * @param string            $from Inicio UTC.
	 * @param string            $until Fin UTC.
	 * @param array<int,string> $channels Canales.
	 * @return list<array<string,mixed>>
	 */
	private function episodes( string $from, string $until, array $channels ): array {
		$out = array();
		foreach ( $this->store->read( 'episodes', $from, $until ) as $row ) {
			if ( in_array( $row['channel'], $channels, true ) && in_array( $row['purpose'], self::PURPOSES, true ) ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * Si un conteo identifica a pocas personas.
	 *
	 * @param int $n Conteo.
	 */
	private function small( int $n ): bool {
		return $n > 0 && $n < $this->min_group;
	}

	/**
	 * Un total con su supresión.
	 *
	 * @param int $n Conteo.
	 * @return array{n:?int,suppressed:bool}
	 */
	private function tally( int $n ): array {
		return array(
			'n'          => $this->small( $n ) ? null : $n,
			'suppressed' => $this->small( $n ),
		);
	}

	/**
	 * Decide qué celdas se ocultan: las pequeñas y, si queda una sola, la menor de las demás.
	 *
	 * @param array<int|string,int> $counts Conteo por celda.
	 * @return array<int|string,?string> Motivo por celda o null si es visible.
	 */
	private function protect( array $counts ): array {
		$why   = array_fill_keys( array_keys( $counts ), null );
		$small = array();
		foreach ( $counts as $key => $n ) {
			if ( $this->small( $n ) ) {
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
	 * Celdas de un grupo con su conteo y las cifras propias de cada una; las suprimidas no llevan ninguna.
	 *
	 * @param array<int|string,int>                 $counts Conteo por celda.
	 * @param array<int|string,array<string,mixed>> $values Cifras de cada celda visible.
	 * @param array<int,string>                     $blank Claves de las cifras, nulas en celdas ocultas.
	 * @return list<array<string,mixed>>
	 */
	private function cells( array $counts, array $values = array(), array $blank = array() ): array {
		$why = $this->protect( $counts );
		$out = array();
		foreach ( $counts as $key => $n ) {
			$hidden = null !== $why[ $key ];
			$cell   = array(
				'key'        => (string) $key,
				'n'          => $hidden ? null : $n,
				'suppressed' => $hidden,
				'reason'     => $why[ $key ],
			);
			$extra  = $hidden ? array_fill_keys( $blank, null ) + array_diff_key( $values[ $key ] ?? array(), array_flip( $blank ) ) : ( $values[ $key ] ?? array() );
			unset( $extra['n'], $extra['suppressed'] );
			$out[] = $cell + $extra;
		}
		return $out;
	}

	/**
	 * Aplana un árbol a pares ruta y valor. Las filas de una lista se nombran por su clave, no por su posición.
	 *
	 * @param string $path Ruta actual.
	 * @param mixed  $value Valor.
	 * @return array<string,mixed>
	 */
	private static function flatten( string $path, mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array( $path => $value );
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			$name = (string) $key;
			if ( is_array( $item ) && array_is_list( $value ) ) {
				foreach ( self::ROW_KEYS as $field ) {
					if ( isset( $item[ $field ] ) && is_string( $item[ $field ] ) ) {
						$name = $item[ $field ];
						break;
					}
				}
			}
			$out += self::flatten( $path . '.' . $name, $item );
		}
		return $out;
	}

	/**
	 * Escribe una celda del CSV. Solo pasan números, booleanos, vacíos y textos de lista cerrada.
	 *
	 * @param mixed $value Valor.
	 * @throws InvalidArgumentException Si el texto podría contener datos personales.
	 */
	private static function cell( mixed $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( 'Sensitive value.' );
		}
		if ( 1 === preg_match( self::TIME, $value ) ) {
			$value = substr( $value, 0, 10 ) . 'T' . substr( $value, 11, 8 ) . 'Z';
		}
		if ( 1 !== preg_match( self::SAFE, $value ) || str_contains( $value, '//' ) ) {
			throw new InvalidArgumentException( 'Sensitive value.' );
		}
		return 1 === preg_match( '/^[=+\-@]/', $value ) ? "'" . $value : $value;
	}
}
