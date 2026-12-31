<?php
/**
 * CNX05: informe del chat con ventas atribuidas, demoras y retención, sin datos personales.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Analytics\EpisodePolicy;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/**
 * Tres secciones de solo lectura sobre filas ya seudonimizadas que entregan cierres (no consulta ni escribe nada):
 *
 * - **Ventas** del chat por día de Bogotá y canal con la convención del puente de ventas (BI-01): el cobro cuenta el día de
 *   pago y la devolución el día de la devolución, aunque el pedido sea anterior. Si hay libro del tema, cada día se cuadra:
 *   el chat nunca supera al libro y el resto de la tienda es `libro - chat`.
 * - **Demoras**: primera respuesta útil y resolución, p50, p90 y p95 por canal y franja horaria, separando los episodios
 *   iniciados fuera del horario de servicio. Un episodio sin respuesta cuenta como pendiente, nunca como cero.
 * - **Retención**: recompra a 30, 60 y 90 días de compradoras nuevas atendidas por el chat frente a no atendidas, con
 *   muestra mínima por grupo. Es una asociación: quien escribe al chat ya tiene más intención de compra.
 *
 * Cada cifra lleva su estado: `value`, `zero` (hubo fuente y fue cero), `hidden` (grupo pequeño o complemento), `no_data`
 * (la fuente no existe o el día no está en el libro) y `temporary_failure` (la fuente falló; reintentar no cambia nada
 * porque el informe no escribe). Un grupo con entre 1 y `min_group - 1` casos se oculta y, si queda uno solo oculto, también
 * el menor de sus hermanos; la diferencia `libro - chat` se oculta con la misma regla para que no delate al grupo oculto.
 *
 * La salida no lleva pedidos, compradoras, episodios, hilos, textos ni importes de un grupo pequeño.
 */
final class ChatOutcomesReport {
	public const KIND          = 'chat_outcomes';
	public const CHANNELS      = array( 'instagram', 'whatsapp' );
	public const BANDS         = array(
		'b00' => 0,
		'b06' => 6,
		'b12' => 12,
		'b18' => 18,
	);
	public const WINDOWS       = array( 30, 60, 90 );
	public const MIN_GROUP     = 5;
	public const MIN_SAMPLE    = 30;
	public const ATTENDED_DAYS = 30;
	public const LOOKBACK_DAYS = 365;

	private const ZONE     = 'America/Bogota';
	private const DAY_US   = 86400000000;
	private const BUYER    = '/^[A-Za-z0-9_-]{8,64}$/D';
	private const CURRENCY = '/^[A-Z]{3}$/D';
	private const DAY      = '/^\d{4}-\d{2}-\d{2}$/D';
	private const TIME     = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D';
	private const SAFE     = '/^[A-Za-z0-9_.:\/-]{0,160}$/D';
	private const MONEY    = array( 'orders', 'refunds', 'paid_minor', 'returned_minor', 'net_minor' );

	/** Fuentes. @var array<string,?Closure> */
	private array $sources;

	/**
	 * Recibe las fuentes y el horario de servicio.
	 *
	 * @param callable      $orders `( string $from_utc, string $until_utc ): list<array>` pedidos con cobro verificado:
	 *                              `order_id`, `paid_at`, `currency`, `paid_minor`, `channel` (canal del chat o null) y `buyer`
	 *                              (clave opaca de una cuenta o null).
	 * @param callable      $refunds Igual, devoluciones: `refund_id`, `order_id`, `refunded_at`, `currency`, `amount_minor`, `channel`.
	 * @param callable      $episodes Igual, episodios del chat: `channel`, `started_at`, `first_reply_at`, `resolved_at`, `buyer`.
	 * @param callable|null $ledger `( string $from_day, string $until_day ): array<string,array>` libro del tema por día local
	 *                              (`orders`, `refunds`, `paid_minor`, `returned_minor`) en la moneda del informe, o null sin libro.
	 * @param array         $service_hours Día ISO (1 lunes ... 7 domingo) => `[apertura, cierre]` en horas locales, o null si no se atiende.
	 * @param string        $currency Moneda del libro.
	 * @param int           $min_group Tamaño mínimo de un grupo visible.
	 * @param int           $min_sample Muestra mínima madura para mostrar una tasa de recompra.
	 * @throws InvalidArgumentException Si la configuración no protege a nadie o el horario no es válido.
	 */
	public function __construct(
		callable $orders,
		callable $refunds,
		callable $episodes,
		?callable $ledger,
		private readonly array $service_hours,
		private readonly string $currency = 'COP',
		private readonly int $min_group = self::MIN_GROUP,
		private readonly int $min_sample = self::MIN_SAMPLE
	) {
		if ( $min_group < 2 || $min_group > 1000 || $min_sample < $min_group || $min_sample > 100000 || 1 !== preg_match( self::CURRENCY, $currency ) ) {
			throw new InvalidArgumentException( 'Invalid report configuration.' );
		}
		foreach ( range( 1, 7 ) as $weekday ) {
			$hours = $service_hours[ $weekday ] ?? null;
			if ( null !== $hours && ( ! is_array( $hours ) || ! is_int( $hours[0] ?? null ) || ! is_int( $hours[1] ?? null ) || $hours[0] < 0 || $hours[1] > 24 || $hours[0] >= $hours[1] ) ) {
				throw new InvalidArgumentException( 'Invalid service hours.' );
			}
		}
		$this->sources = array(
			'orders'   => Closure::fromCallable( $orders ),
			'refunds'  => Closure::fromCallable( $refunds ),
			'episodes' => Closure::fromCallable( $episodes ),
			'ledger'   => null === $ledger ? null : Closure::fromCallable( $ledger ),
		);
	}

	/**
	 * Construye el informe.
	 *
	 * @param string $from_day Primer día de Bogotá, inclusivo.
	 * @param string $until_day Último día, exclusivo (máximo 92 días).
	 * @param string $now Instante actual, UTC `Y-m-d H:i:s.u`.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el período o alguna fila no son válidos.
	 */
	public function build( string $from_day, string $until_day, string $now ): array {
		$window = CohortReport::window( $from_day, $until_day, $now );
		$lookup = array(
			'from'  => CohortReport::stamp( $window['from_us'] - self::LOOKBACK_DAYS * self::DAY_US ),
			'until' => CohortReport::stamp( max( $window['until_us'], min( $window['now_us'], $window['until_us'] + max( self::WINDOWS ) * self::DAY_US ) ) ),
		);
		$orders   = $this->fetch( 'orders', $lookup['from'], $lookup['until'] );
		$refunds  = $this->fetch( 'refunds', $lookup['from'], $lookup['until'] );
		$episodes = $this->fetch( 'episodes', CohortReport::stamp( $window['from_us'] - self::ATTENDED_DAYS * self::DAY_US ), $window['until'] );
		$ledger   = null === $this->sources['ledger'] ? null : $this->fetch( 'ledger', $from_day, $until_day );
		$orders   = is_array( $orders ) ? $this->orders( $orders ) : $orders;
		$refunds  = is_array( $refunds ) ? $this->refunds( $refunds ) : $refunds;
		$episodes = is_array( $episodes ) ? $this->episodes( $episodes ) : $episodes;
		$today    = $this->day( CohortReport::stamp( $window['now_us'] ) );
		return array(
			'kind'      => self::KIND,
			'period'    => array(
				'from'     => $from_day,
				'until'    => $until_day,
				'timezone' => self::ZONE,
				'days'     => intdiv( $window['until_us'] - $window['from_us'], self::DAY_US ),
				'partial'  => $until_day > $today,
			),
			'currency'  => $this->currency,
			'channels'  => self::CHANNELS,
			'sales'     => is_array( $orders ) && is_array( $refunds ) ? $this->sales( $window, $orders, $refunds, $ledger ) : self::failed(),
			'delays'    => is_array( $episodes ) ? $this->delays( $window, $episodes ) : self::failed(),
			'retention' => is_array( $orders ) && is_array( $refunds ) && is_array( $episodes ) ? $this->retention( $window, $orders, $refunds, $episodes ) : self::failed(),
			'policy'    => array(
				'min_group'   => $this->min_group,
				'min_sample'  => $this->min_sample,
				'suppression' => 'Un grupo con entre 1 y min_group - 1 casos se oculta; si queda uno solo se oculta también el menor de sus hermanos. La diferencia libro - chat se oculta igual.',
				'ledger'      => 'Cobro el día de pago y devolución el día de la devolución, como el puente de ventas. El chat nunca supera al libro.',
				'delays'      => 'Rango más cercano sobre las muestras de cada grupo. Fuera de horario se informa aparte. Sin respuesta es pendiente, no cero.',
				'causal'      => 'La recompra compara grupos que se eligieron solos: es una asociación, no un efecto del chat.',
				'personal'    => 'Sin pedidos, compradoras, episodios, hilos ni textos. Solo agregados.',
			),
		);
	}

	/**
	 * Exportación CSV agregada: una fila por cifra, con lista cerrada de caracteres y los mismos ocultamientos.
	 *
	 * @param string $from_day Primer día.
	 * @param string $until_day Último día, exclusivo.
	 * @param string $now Instante actual, UTC.
	 * @return array{filename:string,rows:int,csv:string}
	 * @throws InvalidArgumentException Si algún valor podría identificar a una persona.
	 */
	public function export( string $from_day, string $until_day, string $now ): array {
		$report = $this->build( $from_day, $until_day, $now );
		$lines  = array( 'kind,from,until,path,value' );
		$rows   = 0;
		foreach ( array( 'period', 'sales', 'delays', 'retention' ) as $section ) {
			foreach ( self::flatten( $section, $report[ $section ] ) as $path => $value ) {
				$lines[] = implode( ',', array( self::KIND, self::cell( $from_day ), self::cell( $until_day ), self::cell( $path ), self::cell( $value ) ) );
				++$rows;
			}
		}
		return array(
			'filename' => 'bsc-chat-outcomes-' . $from_day . '-' . $until_day . '.csv',
			'rows'     => $rows,
			'csv'      => implode( "\r\n", $lines ) . "\r\n",
		);
	}

	/**
	 * Lee una fuente. Un fallo de almacenamiento es temporal y no se convierte en cero.
	 *
	 * @param string $name Fuente.
	 * @param string $from Inicio.
	 * @param string $until Fin.
	 * @return array<mixed>|string Filas o `temporary_failure`.
	 * @throws InvalidArgumentException Si la fuente no devuelve una lista.
	 */
	private function fetch( string $name, string $from, string $until ): array|string {
		try {
			$rows = ( $this->sources[ $name ] )( $from, $until );
		} catch ( RuntimeException ) {
			return 'temporary_failure';
		}
		if ( ! is_array( $rows ) ) {
			throw new InvalidArgumentException( 'Source out of contract.' );
		}
		return $rows;
	}

	/** Sección que no se pudo leer. */
	private static function failed(): array {
		return array( 'state' => 'temporary_failure' );
	}

	/**
	 * Ventas del chat por día y canal, con cuadre contra el libro.
	 *
	 * @param array<string,mixed>       $window Período.
	 * @param list<array<string,mixed>> $orders Pedidos válidos.
	 * @param list<array<string,mixed>> $refunds Devoluciones válidas.
	 * @param array<mixed>|string|null  $ledger Libro, fallo o null sin libro.
	 * @return array<string,mixed>
	 */
	private function sales( array $window, array $orders, array $refunds, array|string|null $ledger ): array {
		$days  = array();
		$blank = array_fill_keys( self::MONEY, 0 );
		for ( $at = $window['from_us']; $at < $window['until_us']; $at += self::DAY_US ) {
			$days[ $this->day( CohortReport::stamp( $at + 43200000000 ) ) ] = array_fill_keys( self::CHANNELS, $blank );
		}
		$other = 0;
		$add   = function ( string $day, string $channel, array $delta ) use ( &$days ): void {
			foreach ( $delta as $field => $value ) {
				$days[ $day ][ $channel ][ $field ] += $value;
			}
			$days[ $day ][ $channel ]['net_minor'] = $days[ $day ][ $channel ]['paid_minor'] - $days[ $day ][ $channel ]['returned_minor'];
		};
		foreach ( $orders as $order ) {
			$day = $this->day( $order['paid_at'] );
			if ( null === $order['channel'] || ! isset( $days[ $day ] ) ) {
				continue;
			}
			if ( $order['currency'] !== $this->currency ) {
				++$other;
				continue;
			}
			$add( $day, $order['channel'], array( 'orders' => 1, 'paid_minor' => $order['paid_minor'] ) );
		}
		foreach ( $refunds as $refund ) {
			$day = $this->day( $refund['refunded_at'] );
			if ( null === $refund['channel'] || ! isset( $days[ $day ] ) || $refund['currency'] !== $this->currency ) {
				continue;
			}
			$add( $day, $refund['channel'], array( 'refunds' => 1, 'returned_minor' => $refund['amount_minor'] ) );
		}
		$book = is_array( $ledger ) ? array_intersect_key( $this->ledger( $ledger ), $days ) : null;
		// Libro = chat + resto. Un día se oculta entero (chat, canales y resto) si cualquiera de los tres es pequeño; con
		// libro, el complemento se elige por el tamaño del libro para que ninguna resta entre días delate al día oculto.
		$chat  = array();
		$rest  = array();
		$size  = array();
		$force = array();
		foreach ( $days as $day => $channels ) {
			$chat[ $day ] = self::sum( $channels );
			$row          = $book[ $day ] ?? null;
			$size[ $day ] = self::events( $row ?? $chat[ $day ] );
			if ( null !== $row ) {
				$rest[ $day ]  = self::minus( $row, $chat[ $day ] );
				$force[ $day ] = $this->small( self::events( $chat[ $day ] ) ) || $this->small( self::events( $rest[ $day ] ) );
			}
		}
		$hide_day  = $this->protect( $size, $force );
		$hide_book = null === $book ? array() : $this->protect( array_map( self::events( ... ), $book ) );
		$out_days  = array();
		$mismatch  = 0;
		foreach ( $days as $day => $channels ) {
			$row    = $book[ $day ] ?? null;
			$hidden = null !== $hide_day[ $day ];
			$by     = $this->protect( array_map( self::events( ... ), $channels ) );
			$cells  = array();
			foreach ( $channels as $channel => $money ) {
				$cells[] = array( 'key' => $channel ) + $this->money( $money, $hidden || null !== $by[ $channel ] );
			}
			if ( null !== $row && ! self::fits( $chat[ $day ], $row ) ) {
				++$mismatch;
			}
			if ( null === $row && is_array( $ledger ) && self::events( $chat[ $day ] ) > 0 ) {
				++$mismatch; // Venta del chat en un día que el libro no tiene.
			}
			$out_days[] = array(
				'key'      => $day,
				'chat'     => $this->money( $chat[ $day ], $hidden ),
				'channels' => $cells,
				'ledger'   => $this->ledger_cell( $ledger, $row, null !== ( $hide_book[ $day ] ?? null ) ),
				'rest'     => $this->ledger_cell( $ledger, $rest[ $day ] ?? null, $hidden ),
			);
		}
		$total_chat = self::sum( $chat );
		$by_channel = array();
		foreach ( self::CHANNELS as $channel ) {
			$by_channel[ $channel ] = self::sum( array_column( $days, $channel ) );
		}
		$total_book = null === $book ? null : self::sum( $book );
		$total_rest = null === $total_book ? null : self::minus( $total_book, $total_chat );
		$hide_total = $this->small( self::events( $total_chat ) ) || ( null !== $total_rest && $this->small( self::events( $total_rest ) ) );
		$hide_chan  = $this->protect( array_map( self::events( ... ), $by_channel ), $hide_total ? array_fill_keys( self::CHANNELS, true ) : array() );
		$channels   = array();
		foreach ( $by_channel as $channel => $money ) {
			$channels[] = array( 'key' => $channel ) + $this->money( $money, null !== $hide_chan[ $channel ] );
		}
		$chat_net = $total_chat['net_minor'];
		$book_net = $total_book['net_minor'] ?? 0;
		return array(
			'state'          => 'ok',
			'days'           => $out_days,
			'totals'         => array(
				'chat'           => $this->money( $total_chat, $hide_total ),
				'by_channel'     => $channels,
				'ledger'         => $this->ledger_cell( $ledger, $total_book, null !== $total_book && $this->small( self::events( $total_book ) ) ),
				'rest'           => $this->ledger_cell( $ledger, $total_rest, $hide_total ),
				'share_permille' => $hide_total || null === $total_book || $book_net <= 0 ? null : intdiv( 2000 * $chat_net + $book_net, 2 * $book_net ),
			),
			'reconciliation' => array(
				'state'                 => is_string( $ledger ) ? 'temporary_failure' : ( null === $ledger ? 'no_data' : ( 0 === $mismatch ? 'reconciled' : 'mismatch' ) ),
				'mismatch_days'         => is_array( $ledger ) ? $mismatch : null,
				'other_currency_orders' => $this->tally( $other ),
			),
		);
	}

	/**
	 * Valida el libro del tema.
	 *
	 * @param array<mixed> $ledger Filas por día local.
	 * @return array<string,array<string,int>>
	 * @throws InvalidArgumentException Si una fila no es válida.
	 */
	private function ledger( array $ledger ): array {
		$out = array();
		foreach ( $ledger as $day => $row ) {
			if ( ! is_string( $day ) || 1 !== preg_match( self::DAY, $day ) || ! is_array( $row ) ) {
				throw new InvalidArgumentException( 'Invalid ledger.' );
			}
			foreach ( array( 'orders', 'refunds', 'paid_minor', 'returned_minor' ) as $field ) {
				if ( ! is_int( $row[ $field ] ?? null ) || $row[ $field ] < 0 ) {
					throw new InvalidArgumentException( 'Invalid ledger.' );
				}
			}
			$out[ $day ] = array(
				'orders'         => $row['orders'],
				'refunds'        => $row['refunds'],
				'paid_minor'     => $row['paid_minor'],
				'returned_minor' => $row['returned_minor'],
				'net_minor'      => $row['paid_minor'] - $row['returned_minor'],
			);
		}
		return $out;
	}

	/**
	 * Celda del libro o del resto según el estado de la fuente.
	 *
	 * @param array<mixed>|string|null $ledger Fuente.
	 * @param array<string,int>|null   $row Cifras del día.
	 * @param bool                     $hidden Si se oculta.
	 * @return array<string,mixed>
	 */
	private function ledger_cell( array|string|null $ledger, ?array $row, bool $hidden ): array {
		if ( ! is_array( $ledger ) ) {
			return array( 'state' => null === $ledger ? 'no_data' : 'temporary_failure' ) + array_fill_keys( self::MONEY, null );
		}
		if ( null === $row ) {
			return array( 'state' => 'no_data' ) + array_fill_keys( self::MONEY, null );
		}
		return $this->money( $row, $hidden );
	}

	/**
	 * Cifras de dinero con su estado.
	 *
	 * @param array<string,int> $money Cifras.
	 * @param bool              $hidden Si se ocultan.
	 * @return array<string,mixed>
	 */
	private function money( array $money, bool $hidden ): array {
		if ( $hidden ) { // Oculto aunque sea cero: un cero visible permitiría deducir el resto por resta.
			return array( 'state' => 'hidden' ) + array_fill_keys( self::MONEY, null );
		}
		$row = array( 'state' => 0 === self::events( $money ) && 0 === $money['paid_minor'] && 0 === $money['returned_minor'] ? 'zero' : 'value' );
		foreach ( self::MONEY as $field ) {
			$row[ $field ] = $money[ $field ];
		}
		return $row;
	}

	/**
	 * Demoras de primera respuesta y resolución por canal, franja y horario de servicio.
	 *
	 * @param array<string,mixed>       $window Período.
	 * @param list<array<string,mixed>> $episodes Episodios válidos.
	 * @return array<string,mixed>
	 */
	private function delays( array $window, array $episodes ): array {
		$from   = CohortReport::stamp( $window['from_us'] );
		$groups = array();
		foreach ( $episodes as $row ) {
			if ( $row['started_at'] < $from ) {
				continue; // Solo sirvió para la atención previa a una compra.
			}
			$local = $this->local( $row['started_at'] );
			$band  = 'b00';
			foreach ( self::BANDS as $key => $hour ) {
				if ( (int) $local->format( 'G' ) >= $hour ) {
					$band = $key;
				}
			}
			$hours   = $this->service_hours[ (int) $local->format( 'N' ) ] ?? null;
			$minute  = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
			$service = null !== $hours && $minute >= $hours[0] * 60 && $minute < $hours[1] * 60 ? 'in_service' : 'out_of_service';
			$groups[ $row['channel'] ][ $band ][ $service ][] = $row;
		}
		$metrics = array();
		foreach ( array( 'first_response' => 'first_reply_at', 'resolution' => 'resolved_at' ) as $metric => $end ) {
			// Ningún total suma canales ni horarios, así que ahí basta ocultar lo pequeño. Las franjas sí suman el total de su
			// horario: entre ellas se aplica también el complemento.
			$channels = array();
			foreach ( self::CHANNELS as $channel ) {
				$cells = array();
				$split = array();
				foreach ( array( 'in_service', 'out_of_service' ) as $service ) {
					$split[ $service ] = array();
					foreach ( array_keys( self::BANDS ) as $band ) {
						$cells[ $service ][ $band ] = $groups[ $channel ][ $band ][ $service ] ?? array();
						$split[ $service ]          = array_merge( $split[ $service ], $cells[ $service ][ $band ] );
					}
				}
				$hidden = $this->small( count( $split['in_service'] ) + count( $split['out_of_service'] ) );
				$out    = array( 'key' => $channel );
				$hide   = array();
				foreach ( $split as $service => $rows ) {
					$closed           = $hidden || $this->small( count( $rows ) );
					$out[ $service ]  = $this->stat( $rows, $end, $closed );
					$hide[ $service ] = $this->protect( array_map( 'count', $cells[ $service ] ), $closed ? array_fill_keys( array_keys( self::BANDS ), true ) : array() );
				}
				$out['bands'] = array();
				foreach ( array_keys( self::BANDS ) as $band ) {
					$out['bands'][] = array(
						'key'            => $band,
						'in_service'     => $this->stat( $cells['in_service'][ $band ], $end, null !== $hide['in_service'][ $band ] ),
						'out_of_service' => $this->stat( $cells['out_of_service'][ $band ], $end, null !== $hide['out_of_service'][ $band ] ),
					);
				}
				$channels[] = $out;
			}
			$metrics[ $metric ] = $channels;
		}
		return array(
			'state'   => 'ok',
			'bands'   => array_map( static fn( string $key, int $hour ): array => array( 'key' => $key, 'from_hour' => $hour ), array_keys( self::BANDS ), self::BANDS ),
			'metrics' => $metrics,
		);
	}

	/**
	 * Universo, muestras, pendientes y percentiles de un grupo de episodios.
	 *
	 * @param list<array<string,mixed>> $rows Episodios.
	 * @param string                    $end Campo final.
	 * @param bool                      $hidden Si el grupo se oculta.
	 * @return array<string,mixed>
	 */
	private function stat( array $rows, string $end, bool $hidden ): array {
		$n = count( $rows );
		if ( $hidden && $n > 0 ) {
			return array( 'state' => 'hidden', 'n' => null, 'samples' => null, 'pending' => null, 'p50_ms' => null, 'p90_ms' => null, 'p95_ms' => null, 'percentile_reason' => 'small_group' );
		}
		$samples = array();
		foreach ( $rows as $row ) {
			if ( null !== $row[ $end ] ) {
				$samples[] = intdiv( max( 0, EpisodePolicy::micros( $row[ $end ] ) - EpisodePolicy::micros( $row['started_at'] ) ), 1000 );
			}
		}
		sort( $samples );
		$few = count( $samples ) < $this->min_group;
		return array(
			'state'             => 0 === $n ? 'zero' : 'value',
			'n'                 => $n,
			'samples'           => count( $samples ),
			'pending'           => $n - count( $samples ),
			'p50_ms'            => $few ? null : BuildReport::percentile( $samples, 50 ),
			'p90_ms'            => $few ? null : BuildReport::percentile( $samples, 90 ),
			'p95_ms'            => $few ? null : BuildReport::percentile( $samples, 95 ),
			'percentile_reason' => 0 === count( $samples ) ? 'no_samples' : ( $few ? 'few_samples' : null ),
		);
	}

	/**
	 * Recompra de compradoras nuevas atendidas por el chat frente a no atendidas.
	 *
	 * @param array<string,mixed>       $window Período.
	 * @param list<array<string,mixed>> $orders Pedidos.
	 * @param list<array<string,mixed>> $refunds Devoluciones.
	 * @param list<array<string,mixed>> $episodes Episodios.
	 * @return array<string,mixed>
	 */
	private function retention( array $window, array $orders, array $refunds, array $episodes ): array {
		$returned = array();
		foreach ( $refunds as $refund ) {
			$returned[ $refund['order_id'] ] = ( $returned[ $refund['order_id'] ] ?? 0 ) + $refund['amount_minor'];
		}
		$buyers   = array();
		$unlinked = 0;
		foreach ( $orders as $order ) {
			if ( $order['paid_minor'] - ( $returned[ $order['order_id'] ] ?? 0 ) <= 0 ) {
				continue; // Devuelto por completo: ni primera compra ni recompra.
			}
			$at = EpisodePolicy::micros( $order['paid_at'] );
			if ( null === $order['buyer'] ) {
				$unlinked += (int) ( $at >= $window['from_us'] && $at < $window['until_us'] );
				continue;
			}
			$buyers[ $order['buyer'] ][] = array( $at, null !== $order['channel'] );
		}
		$contact = array();
		foreach ( $episodes as $episode ) {
			if ( null !== $episode['buyer'] ) {
				$contact[ $episode['buyer'] ][] = EpisodePolicy::micros( $episode['started_at'] );
			}
		}
		$stats = array();
		foreach ( array( 'chat', 'no_chat' ) as $group ) {
			foreach ( self::WINDOWS as $days ) {
				$stats[ $group ][ $days ] = array( 'mature' => 0, 'repurchased' => 0 );
			}
			$stats[ $group ]['cohort'] = 0;
		}
		foreach ( $buyers as $buyer => $list ) {
			sort( $list );
			$first = $list[0][0];
			if ( $first < $window['from_us'] || $first >= $window['until_us'] ) {
				continue;
			}
			$attended = $list[0][1];
			foreach ( $contact[ $buyer ] ?? array() as $at ) {
				$attended = $attended || ( $at <= $first && $first - $at <= self::ATTENDED_DAYS * self::DAY_US );
			}
			$group = $attended ? 'chat' : 'no_chat';
			++$stats[ $group ]['cohort'];
			foreach ( self::WINDOWS as $days ) {
				$limit = $first + $days * self::DAY_US;
				if ( $limit > $window['now_us'] ) {
					continue; // Ventana sin cumplir: no entra al denominador.
				}
				++$stats[ $group ][ $days ]['mature'];
				foreach ( array_slice( $list, 1 ) as $next ) {
					if ( $next[0] > $first && $next[0] <= $limit ) {
						++$stats[ $group ][ $days ]['repurchased'];
						break;
					}
				}
			}
		}
		$cohort  = $this->protect( array( 'chat' => $stats['chat']['cohort'], 'no_chat' => $stats['no_chat']['cohort'] ) );
		$windows = array();
		foreach ( self::WINDOWS as $days ) {
			$groups = array();
			$rates  = array();
			foreach ( array( 'chat', 'no_chat' ) as $group ) {
				$mature = $stats[ $group ][ $days ]['mature'];
				$rep    = $stats[ $group ][ $days ]['repurchased'];
				$status = 'value';
				if ( null !== $cohort[ $group ] ) {
					$status = 'hidden';
				} elseif ( $mature < $this->min_sample ) {
					$status = 0 === $mature ? 'no_data' : 'insufficient_sample';
				} elseif ( $this->small( $rep ) || $this->small( $mature - $rep ) ) {
					$status = 'hidden';
				}
				$rates[ $group ] = 'value' === $status ? intdiv( 2000 * $rep + $mature, 2 * $mature ) : null;
				$groups[]        = array(
					'key'          => $group,
					'state'        => $status,
					'cohort'       => null === $cohort[ $group ] ? $stats[ $group ]['cohort'] : null,
					'mature'       => 'hidden' === $status ? null : $mature,
					'repurchased'  => 'value' === $status ? $rep : null,
					'rate_permille' => $rates[ $group ],
				);
			}
			$both      = null !== $rates['chat'] && null !== $rates['no_chat'];
			$windows[] = array(
				'key'                 => 'd' . $days,
				'groups'              => $groups,
				'difference_permille' => $both ? $rates['chat'] - $rates['no_chat'] : null,
				'difference_state'    => $both ? 'value' : 'insufficient_sample',
			);
		}
		return array(
			'state'           => 'ok',
			'windows'         => $windows,
			'unlinked_orders' => $this->tally( $unlinked ),
			'causal'          => false,
		);
	}

	/**
	 * Valida pedidos y quita repeticiones idénticas.
	 *
	 * @param array<mixed> $rows Filas crudas.
	 * @return list<array<string,mixed>>
	 * @throws InvalidArgumentException Si una fila no es válida o un pedido repetido difiere.
	 */
	private function orders( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_int( $row['order_id'] ?? null ) || $row['order_id'] < 1 || ! is_int( $row['paid_minor'] ?? null ) || $row['paid_minor'] < 1
				|| ! is_string( $row['currency'] ?? null ) || 1 !== preg_match( self::CURRENCY, $row['currency'] ) ) {
				throw new InvalidArgumentException( 'Invalid order.' );
			}
			$clean = array(
				'order_id'   => $row['order_id'],
				'paid_at'    => self::time( $row['paid_at'] ?? null ),
				'currency'   => $row['currency'],
				'paid_minor' => $row['paid_minor'],
				'channel'    => self::channel( $row['channel'] ?? null ),
				'buyer'      => self::buyer( $row['buyer'] ?? null ),
			);
			if ( isset( $out[ $clean['order_id'] ] ) && $out[ $clean['order_id'] ] !== $clean ) {
				throw new InvalidArgumentException( 'Conflicting order.' );
			}
			$out[ $clean['order_id'] ] = $clean;
		}
		ksort( $out );
		return array_values( $out );
	}

	/**
	 * Valida devoluciones y quita repeticiones idénticas.
	 *
	 * @param array<mixed> $rows Filas crudas.
	 * @return list<array<string,mixed>>
	 * @throws InvalidArgumentException Si una fila no es válida.
	 */
	private function refunds( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_int( $row['refund_id'] ?? null ) || $row['refund_id'] < 1 || ! is_int( $row['order_id'] ?? null ) || $row['order_id'] < 1
				|| ! is_int( $row['amount_minor'] ?? null ) || $row['amount_minor'] < 1 || ! is_string( $row['currency'] ?? null ) || 1 !== preg_match( self::CURRENCY, $row['currency'] ) ) {
				throw new InvalidArgumentException( 'Invalid refund.' );
			}
			$clean = array(
				'refund_id'    => $row['refund_id'],
				'order_id'     => $row['order_id'],
				'refunded_at'  => self::time( $row['refunded_at'] ?? null ),
				'currency'     => $row['currency'],
				'amount_minor' => $row['amount_minor'],
				'channel'      => self::channel( $row['channel'] ?? null ),
			);
			if ( isset( $out[ $clean['refund_id'] ] ) && $out[ $clean['refund_id'] ] !== $clean ) {
				throw new InvalidArgumentException( 'Conflicting refund.' );
			}
			$out[ $clean['refund_id'] ] = $clean;
		}
		ksort( $out );
		return array_values( $out );
	}

	/**
	 * Valida episodios.
	 *
	 * @param array<mixed> $rows Filas crudas.
	 * @return list<array<string,mixed>>
	 * @throws InvalidArgumentException Si una fila no es válida.
	 */
	private function episodes( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || null === self::channel( $row['channel'] ?? null ) ) {
				throw new InvalidArgumentException( 'Invalid episode.' );
			}
			$out[] = array(
				'channel'        => $row['channel'],
				'started_at'     => self::time( $row['started_at'] ?? null ),
				'first_reply_at' => null === ( $row['first_reply_at'] ?? null ) ? null : self::time( $row['first_reply_at'] ),
				'resolved_at'    => null === ( $row['resolved_at'] ?? null ) ? null : self::time( $row['resolved_at'] ),
				'buyer'          => self::buyer( $row['buyer'] ?? null ),
			);
		}
		return $out;
	}

	/**
	 * Instante UTC válido.
	 *
	 * @param mixed $value Valor.
	 * @throws InvalidArgumentException Si no es válido.
	 */
	private static function time( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( 'Invalid UTC timestamp.' );
		}
		EpisodePolicy::micros( $value );
		return $value;
	}

	/**
	 * Canal del chat o null.
	 *
	 * @param mixed $value Valor.
	 * @throws InvalidArgumentException Si no es un canal conocido.
	 */
	private static function channel( mixed $value ): ?string {
		if ( null !== $value && ( ! is_string( $value ) || ! in_array( $value, self::CHANNELS, true ) ) ) {
			throw new InvalidArgumentException( 'Invalid channel.' );
		}
		return $value;
	}

	/**
	 * Clave opaca de compradora o null. Un correo o un teléfono no pasan.
	 *
	 * @param mixed $value Valor.
	 * @throws InvalidArgumentException Si no es una clave opaca.
	 */
	private static function buyer( mixed $value ): ?string {
		if ( null !== $value && ( ! is_string( $value ) || 1 !== preg_match( self::BUYER, $value ) || ctype_digit( $value ) ) ) {
			throw new InvalidArgumentException( 'Invalid buyer key.' );
		}
		return $value;
	}

	/**
	 * Día local de un instante UTC.
	 *
	 * @param string $utc Instante.
	 */
	private function day( string $utc ): string {
		return $this->local( $utc )->format( 'Y-m-d' );
	}

	/**
	 * Hora local de un instante UTC.
	 *
	 * @param string $utc Instante.
	 */
	private function local( string $utc ): DateTimeImmutable {
		return ( new DateTimeImmutable( '@' . intdiv( EpisodePolicy::micros( $utc ), 1000000 ) ) )->setTimezone( new DateTimeZone( self::ZONE ) );
	}

	/**
	 * Suma cifras de dinero.
	 *
	 * @param iterable<array<string,int>> $rows Filas.
	 * @return array<string,int>
	 */
	private static function sum( iterable $rows ): array {
		$out = array_fill_keys( self::MONEY, 0 );
		foreach ( $rows as $row ) {
			foreach ( self::MONEY as $field ) {
				$out[ $field ] += $row[ $field ];
			}
		}
		return $out;
	}

	/**
	 * Libro menos chat.
	 *
	 * @param array<string,int> $book Libro.
	 * @param array<string,int> $chat Chat.
	 * @return array<string,int>
	 */
	private static function minus( array $book, array $chat ): array {
		$out = array();
		foreach ( self::MONEY as $field ) {
			$out[ $field ] = $book[ $field ] - $chat[ $field ];
		}
		return $out;
	}

	/**
	 * Si el chat cabe en el libro del día.
	 *
	 * @param array<string,int> $chat Chat.
	 * @param array<string,int> $book Libro.
	 */
	private static function fits( array $chat, array $book ): bool {
		foreach ( array( 'orders', 'refunds', 'paid_minor', 'returned_minor' ) as $field ) {
			if ( $chat[ $field ] > $book[ $field ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Hechos que identifican a alguien: pedidos cobrados más devoluciones.
	 *
	 * @param array<string,int> $money Cifras.
	 */
	private static function events( array $money ): int {
		return max( 0, $money['orders'] ) + max( 0, $money['refunds'] );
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
	 * Un conteo con su estado.
	 *
	 * @param int $n Conteo.
	 * @return array{state:string,n:?int}
	 */
	private function tally( int $n ): array {
		return array(
			'state' => $this->small( $n ) ? 'hidden' : ( 0 === $n ? 'zero' : 'value' ),
			'n'     => $this->small( $n ) ? null : $n,
		);
	}

	/**
	 * Ocultamiento con complemento, contando también las celdas forzadas.
	 *
	 * @param array<int|string,int>  $counts Conteo por celda.
	 * @param array<int|string,bool> $force Celdas que se ocultan por otra regla.
	 * @return array<int|string,?string> Motivo o null.
	 */
	private function protect( array $counts, array $force = array() ): array {
		$why = CohortReport::guard( $counts, $this->min_group );
		foreach ( $force as $key => $on ) {
			if ( $on && array_key_exists( $key, $why ) && ( $counts[ $key ] ?? 0 ) > 0 ) {
				$why[ $key ] ??= 'forced';
			}
		}
		$hidden = array_keys( array_filter( $why, static fn( ?string $reason ): bool => null !== $reason ) );
		if ( 1 === count( $hidden ) ) {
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
	 * Aplana un árbol a pares ruta y valor; las filas de una lista se nombran por su clave.
	 *
	 * @param string $path Ruta.
	 * @param mixed  $value Valor.
	 * @return array<string,mixed>
	 */
	private static function flatten( string $path, mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array( $path => $value );
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			$name = is_array( $item ) && array_is_list( $value ) && is_string( $item['key'] ?? null ) ? $item['key'] : (string) $key;
			$out += self::flatten( $path . '.' . $name, $item );
		}
		return $out;
	}

	/**
	 * Celda del CSV: números, booleanos, vacíos y textos de lista cerrada.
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
