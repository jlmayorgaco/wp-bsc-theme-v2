<?php
/**
 * BI08: atribución y retorno verificable.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Analytics\AssignOrderCredit;
use BSC\Chat\Application\Analytics\LinkOrder;
use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Domain\Analytics\MetricDefinitions;
use BSC\Chat\Domain\Analytics\MoneyMovement;
use BSC\Chat\Infrastructure\Analytics\TouchReader;
use BSC\Chat\Ports\AnalyticsStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $message Descripción.
 */
function check_bi08( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "BI08 FALLA: {$message}\n" );
		exit( 1 );
	}
}

/**
 * Ejecuta algo que debe lanzar la excepción indicada.
 *
 * @param string   $class Clase esperada.
 * @param callable $run Operación.
 */
function raises_bi08( string $class, callable $run ): bool {
	try {
		$run();
	} catch ( Throwable $error ) {
		return $error instanceof $class;
	}
	return false;
}

/** Almacén en memoria con la semántica del real: ventanas por columna de tiempo, hechos inmutables y reemplazos. */
class Bi08Store implements AnalyticsStore {
	private const TIME   = array(
		'episodes'     => 'started_at',
		'touches'      => 'occurred_at',
		'order_credit' => 'assigned_at',
		'movements'    => 'effective_at',
		'ad_day'       => 'local_day',
	);
	private const KEYS   = array(
		'episodes'     => array( 'id' ),
		'touches'      => array( 'touch_key' ),
		'order_credit' => array( 'order_id', 'model_version' ),
		'movements'    => array( 'evidence_key' ),
		'ad_day'       => array( 'account_id', 'ad_id', 'local_day' ),
	);
	/** @var array<string,array<string,array<string,mixed>>> */
	public array $rows = array();

	public function put( string $table, array $fact ): void {
		$key = implode( '|', array_map( static fn( string $f ) => (string) $fact[ $f ], self::KEYS[ $table ] ) );
		if ( ! in_array( $table, array( 'order_credit', 'ad_day' ), true ) && isset( $this->rows[ $table ][ $key ] ) && $this->rows[ $table ][ $key ] !== $fact ) {
			throw new RuntimeException( 'Conflicting analytics fact.' );
		}
		$this->rows[ $table ][ $key ] = $fact;
	}

	public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array {
		if ( $from >= $until || ( 'order_credit' === $table ) !== ( null !== $model_version ) ) {
			throw new InvalidArgumentException( 'Invalid analytics filters.' );
		}
		$time = self::TIME[ $table ];
		$out  = array();
		foreach ( $this->rows[ $table ] ?? array() as $row ) {
			if ( $row[ $time ] < $from || $row[ $time ] >= $until ) {
				continue;
			}
			if ( null !== $episode_id && ( $row['episode_id'] ?? $row['id'] ?? null ) !== $episode_id ) {
				continue;
			}
			if ( null !== $model_version && $row['model_version'] !== $model_version ) {
				continue;
			}
			unset( $row['touch_key'], $row['session_key'], $row['receipt_ref'], $row['evidence_key'] );
			$out[] = $row;
		}
		usort( $out, static fn( array $a, array $b ): int => $a[ $time ] <=> $b[ $time ] );
		return $out;
	}

	public function purge( string $now ): void {
		$this->rows = array();
	}
}

/**
 * Identificador de episodio determinista.
 *
 * @param int $n Número.
 */
function uuid_bi08( int $n ): string {
	return sprintf( '%08x-0000-4000-8000-%012x', $n, $n );
}

/**
 * Arma el almacén y la asignación.
 *
 * @param AnalyticsStore $store Almacén.
 * @param list<string>   $accounts Cuentas autorizadas.
 */
function assigner_bi08( AnalyticsStore $store, array $accounts = array( '10987654321' ) ): AssignOrderCredit {
	$reader = new TouchReader( $store );
	$policy = new AttributionPolicy( $accounts );
	return new AssignOrderCredit( $store, $policy, new LinkOrder( $store, $policy, $reader->for_episode( ... ), $reader->episode( ... ), $reader->credits( ... ) ) );
}

/**
 * Siembra una venta: episodio, toques y cobro. Devuelve el pedido para asignar.
 *
 * @param AnalyticsStore                  $store Almacén.
 * @param int                             $order Pedido.
 * @param list<array{0:string,1:string}>  $touches Pares anuncio y hora de contacto.
 * @param string                          $paid_at Pago, UTC.
 * @param int                             $amount Cobro en unidad menor.
 * @param string                          $channel Canal del episodio.
 * @param string                          $currency Moneda.
 * @return array{order_id:int,paid_at:string,episode_id:string}
 */
function sale_bi08( AnalyticsStore $store, int $order, array $touches, string $paid_at, int $amount, string $channel = 'whatsapp', string $currency = 'COP' ): array {
	$episode = uuid_bi08( $order );
	$store->put(
		'episodes',
		array(
			'id'         => $episode,
			'thread_id'  => uuid_bi08( 900000 + $order ),
			'channel'    => $channel,
			'purpose'    => 'purchase',
			'started_at' => '2026-12-01 00:00:00.000000',
			'expires_at' => '2027-06-01 00:00:00.000000',
		)
	);
	foreach ( $touches as $index => $touch ) {
		$store->put(
			'touches',
			array(
				'touch_key'     => hash( 'sha256', "t{$order}-{$index}-{$touch[0]}-{$touch[1]}" ),
				'episode_id'    => $episode,
				'evidence'      => 'referral',
				'account_id'    => '10987654321',
				'ad_id'         => $touch[0],
				'campaign_code' => null,
				'occurred_at'   => $touch[1],
				'expires_at'    => '2027-06-01 00:00:00.000000',
			)
		);
	}
	if ( $amount > 0 ) {
		$store->put( 'movements', MoneyMovement::make( 'payment', 'wompi', "P{$order}", $order, $amount, $currency, $paid_at, $paid_at ) );
	}
	return array(
		'order_id'   => $order,
		'paid_at'    => $paid_at,
		'episode_id' => $episode,
	);
}

/**
 * Siembra un reembolso.
 *
 * @param AnalyticsStore $store Almacén.
 * @param int            $order Pedido.
 * @param int            $amount Magnitud.
 * @param string         $at Momento, UTC.
 */
function refund_bi08( AnalyticsStore $store, int $order, int $amount, string $at ): void {
	$store->put( 'movements', MoneyMovement::make( 'refund', 'wompi', "R{$order}", $order, $amount, 'COP', $at, $at ) );
}

/**
 * Siembra una fila de gasto.
 *
 * @param AnalyticsStore      $store Almacén.
 * @param string              $ad Anuncio.
 * @param string              $day Día local.
 * @param int                 $minor Gasto.
 * @param array<string,mixed> $over Sustituciones.
 */
function spend_bi08( AnalyticsStore $store, string $ad, string $day, int $minor, array $over = array() ): void {
	$store->put(
		'ad_day',
		array_merge(
			array(
				'account_id'    => '10987654321',
				'ad_id'         => $ad,
				'local_day'     => $day,
				'timezone_name' => 'America/Bogota',
				'currency'      => 'COP',
				'adset_id'      => 's1',
				'campaign_id'   => 'c1',
				'impressions'   => 1000,
				'clicks'        => 50,
				'spend_minor'   => $minor,
				'synced_at'     => '2026-12-20 00:00:00.000000',
			),
			$over
		)
	);
}

/**
 * Busca una fila de anuncio del informe.
 *
 * @param array<string,mixed> $report Informe.
 * @param string              $ad Anuncio.
 * @return array<string,mixed>|null
 */
function ad_bi08( array $report, string $ad ): ?array {
	foreach ( $report['ads'] as $row ) {
		if ( $row['ad_id'] === $ad ) {
			return $row;
		}
	}
	return null;
}

const FROM_BI08   = '2026-12-15';
const UNTIL_BI08  = '2026-12-18';
const CUTOFF_BI08 = '2026-12-28 00:00:00.000000';

/**
 * Convierte una fecha ISO del fixture de BI01 a UTC con microsegundos.
 *
 * @param string $iso Fecha `...Z`.
 */
function utc_bi08( string $iso ): string {
	return ( new DateTimeImmutable( $iso ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
}

// ===== 1. Fixture de BI01: dos anuncios para un pago, reembolsos vinculados, inversión sin venta. =====
$data = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/analytics/ledger.json' ), true, 512, JSON_THROW_ON_ERROR );
$ids  = array(
	'O2' => 2,
	'O3' => 3,
);
$seen = array();
$fx   = new Bi08Store();
foreach ( $data['events'] as $event ) {
	if ( ! in_array( $event['kind'], array( 'payment', 'refund' ), true ) || isset( $seen[ $event['id'] ] ) ) {
		continue; // Visita a gracias, abonos de showroom y avisos repetidos no son movimientos del libro.
	}
	$seen[ $event['id'] ] = true;
	$fx->put( 'movements', MoneyMovement::make( $event['kind'], $event['method'], $event['id'], $ids[ $event['order'] ], $event['amount'], $data['currency'], utc_bi08( $event['at'] ), utc_bi08( $event['at'] ) ) );
}
$paid2 = utc_bi08( '2026-12-18T04:30:00Z' );
$paid3 = utc_bi08( '2026-12-18T05:10:00Z' );
// O2: dos anuncios válidos, gana el último (111); 222 es asistencia y 000555 la primera fuente. O3: un anuncio, reembolsado por completo.
$orders_fx = array();
foreach ( array( sale_bi08( $fx, 2, array( array( '555', '2026-12-15 09:00:00.000000' ), array( '222', '2026-12-16 09:00:00.000000' ), array( '111', '2026-12-16 15:00:00.000000' ) ), $paid2, 0 ), sale_bi08( $fx, 3, array( array( '333', '2026-12-17 12:00:00.000000' ) ), $paid3, 0 ) ) as $order ) {
	$orders_fx[] = $order;
}
// Pedido 7: fuera del fixture, sin anuncio. Su cobro va a «sin atribuir».
$orders_fx[] = sale_bi08( $fx, 7, array(), '2026-12-17 20:00:00.000000', 1000000 );
$spend_fx    = array(
	'111' => array( 2000000, 2000000 ),
	'222' => array( 500000, 500000 ),
	'333' => array( 3000000, 0 ),
	'444' => array( 500000, 0 ),
	'555' => array( 0, 0 ),
);
foreach ( $spend_fx as $ad => $days ) {
	foreach ( $days as $i => $minor ) {
		if ( $minor > 0 ) {
			spend_bi08( $fx, (string) $ad, '2026-12-' . ( 16 + $i ), $minor, array( 'campaign_id' => 'c-' . $ad ) );
		}
	}
}
$assign = assigner_bi08( $fx );
$res    = $assign->assign( $orders_fx );
check_bi08( 3 === $res['orders'] && array(
	'credited' => 2,
	'lost'     => 1,
) === $res['outcomes'], 'asignación de tres pedidos: ' . json_encode( $res ) );
$rep = $assign->report( FROM_BI08, UNTIL_BI08, CUTOFF_BI08 );
$a1  = ad_bi08( $rep, '111' );
check_bi08( null !== $a1 && 1 === $a1['orders'] && 10000000 === $a1['paid_minor'] && 2000000 === $a1['refunded_minor'] && 8000000 === $a1['net_minor'], 'el reembolso vinculado se descuenta: ' . json_encode( $a1 ) );
check_bi08( 4000000 === $a1['spend_minor'] && 2000 === $a1['roas_milli'] && null === $a1['roas_reason'], 'ROAS del anuncio ganador 8M/4M' );
$a2 = ad_bi08( $rep, '222' );
check_bi08( 0 === $a2['orders'] && 0 === $a2['net_minor'] && 1 === $a2['assists'] && 1000000 === $a2['spend_minor'] && 0 === $a2['roas_milli'], 'la asistencia no duplica crédito ni dinero' );
$a5 = ad_bi08( $rep, '555' );
check_bi08( 1 === $a5['first_source'] && 0 === $a5['orders'] && 0 === $a5['net_minor'] && null === $a5['spend_minor'] && 'no_data' === $a5['roas_reason'] && null === $a5['roas_milli'], 'primera fuente separada del ganador y gasto sin dato' );
$a3 = ad_bi08( $rep, '333' );
check_bi08( 1 === $a3['orders'] && 6000000 === $a3['paid_minor'] && 6000000 === $a3['refunded_minor'] && 0 === $a3['net_minor'] && 0 === $a3['roas_milli'], 'pedido totalmente reembolsado: neto cero, ROAS cero' );
$a4 = ad_bi08( $rep, '444' );
check_bi08( 0 === $a4['orders'] && 500000 === $a4['spend_minor'] && 0 === $a4['roas_milli'], 'inversión sin venta aparece con ROAS cero' );
$sum_net = array_sum( array_column( $rep['ads'], 'net_minor' ) );
check_bi08( 8000000 === $sum_net, 'dos anuncios para un pago suman un solo cobro: ' . $sum_net );
// Cuadre con el fixture de BI01: lo que cobró y devolvió el libro de O2 y O3, más el pedido 7, se reparte sin pérdida ni duplicado.
$ledger_rows = array_filter( $fx->read( 'movements', '2026-12-01 00:00:00.000000', '2026-12-31 00:00:00.000000' ), static fn( array $m ): bool => in_array( (int) $m['order_id'], array( 2, 3, 7 ), true ) );
$ledger      = MoneyMovement::totals( array_values( $ledger_rows ) )['COP'];
check_bi08( 17000000 === $ledger['payments'] && $data['expected']['refunds']['2026-12-19'] === $ledger['refunds'] && 9000000 === $ledger['net'], 'libro de BI04/BI01 para esos pedidos' );
$tot = $rep['totals']['COP'];
check_bi08( 8000000 === $tot['linked_net_minor'] && 1000000 === $rep['unattributed']['net_by_currency']['COP'], 'atribuido + sin atribuir' );
check_bi08( $ledger['net'] === $tot['linked_net_minor'] + $rep['unattributed']['net_by_currency']['COP'], 'el retorno concilia con el libro: ' . json_encode( $rep['unattributed'] ) );
check_bi08( 1 === $rep['unattributed']['orders'] && array( 'unknown_origin' => 1 ) === $rep['unattributed']['reasons'], 'pedido sin anuncio fuera del numerador' );
check_bi08( 8500000 === $tot['spend_minor'] && 8500000 === array_sum( array_column( $rep['ads'], 'spend_minor' ) ), 'gasto consolidado incluye anuncios sin ventas' );
check_bi08( 941 === $tot['roas_milli'] && 0 === $tot['ads_without_spend'] && 8500000 === $tot['basis_spend_minor'], 'ROAS total usa solo anuncios con gasto: ' . json_encode( $tot ) );
check_bi08( false === $rep['provisional'] && 'contact_date' === $rep['method']['comparison'] && 3 === $rep['method']['orders'] && 2 === $rep['method']['attributed'] && 67 === $rep['method']['coverage_pct'], 'método y cobertura: ' . json_encode( $rep['method']['coverage_pct'] ) );
check_bi08( array( 'linked_net', 'spend', 'linked_roas', 'assists', 'first_source', 'meta_reported' ) === array_keys( $rep['method']['definitions'] ), 'definiciones publicadas' );

// Repetir y reordenar no cambia nada.
$before = $fx->rows['order_credit'];
$assign->assign( array_reverse( $orders_fx ) );
$assign->assign( $orders_fx );
check_bi08( $before === $fx->rows['order_credit'] && 3 === count( $fx->rows['order_credit'] ), 'asignar es idempotente y no depende del orden' );
check_bi08( $rep === $assign->report( FROM_BI08, UNTIL_BI08, CUTOFF_BI08 ), 'informe repetible' );

// Provisional: el corte cae antes de cerrar los siete días de gracia. Los cobros posteriores al corte no cuentan.
$early = $assign->report( FROM_BI08, UNTIL_BI08, '2026-12-19 12:00:00.000000' );
check_bi08( true === $early['provisional'] && 10000000 === ad_bi08( $early, '111' )['paid_minor'] && 0 === ad_bi08( $early, '111' )['refunded_minor'] && 10000000 === ad_bi08( $early, '111' )['net_minor'], 'corte previo al reembolso y provisional: ' . json_encode( ad_bi08( $early, '111' ) ) );
$before_pay = $assign->report( FROM_BI08, UNTIL_BI08, '2026-12-18 03:00:00.000000' );
check_bi08( 0 === $before_pay['method']['attributed'] && 0 === ad_bi08( $before_pay, '111' )['orders'], 'un pago posterior al corte no cuenta' );

// Valor de Meta en columna propia: no cambia el interno.
$with_meta = $assign->report(
	FROM_BI08,
	UNTIL_BI08,
	CUTOFF_BI08,
	array(
		'111' => array(
			'value_minor' => 99999999,
			'currency'    => 'COP',
		),
	)
);
$m1 = ad_bi08( $with_meta, '111' );
check_bi08( 8000000 === $m1['net_minor'] && 2000 === $m1['roas_milli'] && 99999999 === $m1['meta']['value_minor'] && 25000 === $m1['meta']['roas_milli'], 'Meta separado del valor interno' );
check_bi08( $tot['linked_net_minor'] === $with_meta['totals']['COP']['linked_net_minor'] && 99999999 === $with_meta['totals']['COP']['meta_value_minor'] && $tot['roas_milli'] === $with_meta['totals']['COP']['roas_milli'], 'Meta no entra en los totales internos' );
check_bi08( raises_bi08( InvalidArgumentException::class, fn() => $assign->report( FROM_BI08, UNTIL_BI08, CUTOFF_BI08, array( '111' => array( 'value_minor' => -1, 'currency' => 'COP' ) ) ) ), 'valor de Meta inválido' );

// Exportación: lista cerrada, sin datos personales.
$export = $assign->export( $rep );
check_bi08( count( $export ) === count( $rep['ads'] ) && MetricDefinitions::EXPORT_FIELDS === array_keys( $export[0] ), 'export con lista cerrada' );
$flat = json_encode( array( $export, $rep ), JSON_THROW_ON_ERROR );
check_bi08( 0 === preg_match( '/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}/', $flat ) && ! str_contains( $flat, '@' ) && ! str_contains( $flat, '://' ), 'sin episodios, correos ni URL en informe y export' );
foreach ( array( 'ad_id', 'campaign_id' ) as $field ) {
	$leak          = $rep['ads'][0];
	$leak[ $field ] = 'ana@example.com';
	check_bi08( raises_bi08( InvalidArgumentException::class, fn() => MetricDefinitions::export_row( $leak, false ) ), "export rechaza correo en {$field}" );
}

// ===== 2. Gasto consolidado: sin duplicar pauta. =====
$dup = MetricDefinitions::spend(
	array(
		array( 'account_id' => 'a1', 'ad_id' => '9', 'local_day' => '2026-12-16', 'timezone_name' => 'America/Bogota', 'currency' => 'COP', 'campaign_id' => 'c', 'spend_minor' => 100, 'synced_at' => '2026-12-17 00:00:00.000000' ),
		array( 'account_id' => 'a1', 'ad_id' => '9', 'local_day' => '2026-12-16', 'timezone_name' => 'America/Bogota', 'currency' => 'COP', 'campaign_id' => 'c', 'spend_minor' => 100, 'synced_at' => '2026-12-17 00:00:00.000000' ),
		array( 'account_id' => 'a1', 'ad_id' => '9', 'local_day' => '2026-12-17', 'timezone_name' => 'America/Bogota', 'currency' => 'COP', 'campaign_id' => 'c', 'spend_minor' => 30, 'synced_at' => '2026-12-17 00:00:00.000000' ),
		array( 'account_id' => 'a1', 'ad_id' => '9', 'local_day' => '2026-12-17', 'timezone_name' => 'America/Bogota', 'currency' => 'COP', 'campaign_id' => 'c', 'spend_minor' => 50, 'synced_at' => '2026-12-18 00:00:00.000000' ),
		array( 'account_id' => 'a1', 'ad_id' => '9', 'local_day' => '2026-12-17', 'timezone_name' => 'America/Bogota', 'currency' => 'COP', 'campaign_id' => 'c', 'spend_minor' => 1, 'synced_at' => '2026-12-16 00:00:00.000000' ),
	)
);
check_bi08( 150 === $dup['9']['spend_minor'] && 2 === $dup['9']['days'] && null === $dup['9']['conflict'], 'repetidos cuentan una vez y gana la sincronización más reciente: ' . json_encode( $dup ) );
$bad_rows = array(
	'moneda'  => array( 'currency' => 'GBP' ),
	'negativo' => array( 'spend_minor' => -1 ),
	'anuncio' => array( 'ad_id' => 'https://x.co' ),
);
foreach ( $bad_rows as $name => $over ) {
	$row = array_merge( array( 'account_id' => 'a1', 'ad_id' => '9', 'local_day' => '2026-12-16', 'timezone_name' => 'America/Bogota', 'currency' => 'COP', 'campaign_id' => 'c', 'spend_minor' => 1, 'synced_at' => '2026-12-17 00:00:00.000000' ), $over );
	check_bi08( raises_bi08( InvalidArgumentException::class, fn() => MetricDefinitions::spend( array( $row ) ) ), "gasto con {$name} inválido" );
}
check_bi08( 1500 === MetricDefinitions::roas( 3, 2 ) && -1500 === MetricDefinitions::roas( -3, 2 ) && 0 === MetricDefinitions::roas( 0, 5 ) && null === MetricDefinitions::roas( 5, 0 ) && null === MetricDefinitions::roas( 5, null ), 'razón en milésimas' );

// ===== 3. Casos adversos con su propio mundo. =====
$run = static function ( callable $seed, array $meta = array(), string $until = UNTIL_BI08, string $cutoff = CUTOFF_BI08 ): array {
	$store = new Bi08Store();
	$orders = $seed( $store );
	$op     = assigner_bi08( $store );
	$op->assign( $orders );
	return array( $op->report( FROM_BI08, $until, $cutoff, $meta ), $store, $op );
};

// 3a. Gasto no disponible: sin dato, nunca cero. Gasto cero: sin razón calculable.
[ $r ] = $run( static fn( $s ) => array( sale_bi08( $s, 11, array( array( '700', '2026-12-16 09:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 500000 ) ) );
$row = ad_bi08( $r, '700' );
check_bi08( null === $row['spend_minor'] && null === $row['roas_milli'] && 'no_data' === $row['roas_reason'] && 500000 === $row['net_minor'], 'gasto no disponible muestra sin dato' );
check_bi08( null === $r['totals']['COP']['roas_milli'] && 1 === $r['totals']['COP']['ads_without_spend'] && 500000 === $r['totals']['COP']['net_without_basis_minor'], 'sin base de gasto no hay ROAS total y el neto se informa aparte' );
[ $r ] = $run(
	static function ( $s ) {
		spend_bi08( $s, '700', '2026-12-16', 0 );
		return array( sale_bi08( $s, 11, array( array( '700', '2026-12-16 09:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 500000 ) );
	}
);
check_bi08( 'zero_spend' === ad_bi08( $r, '700' )['roas_reason'] && null === ad_bi08( $r, '700' )['roas_milli'], 'gasto cero no divide' );

// 3b. Superar la ventana de siete días no atribuye.
[ $r ] = $run(
	static function ( $s ) {
		spend_bi08( $s, '700', '2026-12-15', 100000 );
		return array( sale_bi08( $s, 12, array( array( '700', '2026-12-08 11:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 500000 ) );
	}
);
check_bi08( 0 === ad_bi08( $r, '700' )['orders'] && 0 === ad_bi08( $r, '700' )['net_minor'] && 1 === $r['unattributed']['orders'], 'pago a más de siete días del contacto no se atribuye: ' . json_encode( $r['unattributed'] ) );

// 3c. Campaña mixta: el gasto cuenta una vez y el ROAS por canal se oculta.
[ $r ] = $run(
	static function ( $s ) {
		spend_bi08( $s, '801', '2026-12-16', 1000000, array( 'campaign_id' => 'mix' ) );
		spend_bi08( $s, '802', '2026-12-16', 2000000, array( 'campaign_id' => 'mix' ) );
		spend_bi08( $s, '803', '2026-12-16', 500000, array( 'campaign_id' => 'solo' ) );
		return array(
			sale_bi08( $s, 21, array( array( '801', '2026-12-16 09:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 3000000, 'whatsapp' ),
			sale_bi08( $s, 22, array( array( '802', '2026-12-16 09:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 1000000, 'instagram' ),
			sale_bi08( $s, 23, array( array( '803', '2026-12-16 09:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 1000000, 'whatsapp' ),
		);
	}
);
$campaigns = array_column( $r['campaigns']['rows'], null, 'campaign_id' );
check_bi08( 3000000 === $campaigns['mix']['spend_minor'] && 4000000 === $campaigns['mix']['net_minor'] && 1333 === $campaigns['mix']['roas_milli'], 'campaña mixta: gasto de cada anuncio una sola vez' );
check_bi08( 'mixed_destinations' === $campaigns['mix']['channel_hidden'] && null === $campaigns['mix']['channel'], 'campaña mixta oculta el canal' );
check_bi08( 1 === count( $r['campaigns']['channels'] ) && 'whatsapp' === $r['campaigns']['channels'][0]['channel'] && 500000 === $r['campaigns']['channels'][0]['spend_minor'] && 2000 === $r['campaigns']['channels'][0]['roas_milli'], 'ROAS por canal solo con campañas de un destino: ' . json_encode( $r['campaigns']['channels'] ) );
check_bi08( 3500000 === $r['totals']['COP']['spend_minor'] && array_sum( array_column( $r['ads'], 'spend_minor' ) ) === $r['totals']['COP']['spend_minor'], 'total de gasto = suma de anuncios, sin repetir campaña' );

// 3d. Moneda, zona horaria y cuenta ambigua no se cruzan.
[ $r ] = $run(
	static function ( $s ) {
		spend_bi08( $s, '701', '2026-12-16', 100, array( 'currency' => 'USD' ) );
		spend_bi08( $s, '702', '2026-12-16', 100000, array( 'timezone_name' => 'America/New_York' ) );
		spend_bi08( $s, '703', '2026-12-16', 100000, array( 'account_id' => 'otra-cuenta' ) );
		spend_bi08( $s, '703', '2026-12-16', 100000 );
		return array(
			sale_bi08( $s, 31, array( array( '701', '2026-12-16 09:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 500000 ),
			sale_bi08( $s, 32, array( array( '702', '2026-12-16 10:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 500000 ),
			sale_bi08( $s, 33, array( array( '703', '2026-12-16 11:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 500000 ),
		);
	}
);
check_bi08( 'currency_mismatch' === ad_bi08( $r, '701' )['roas_reason'] && null === ad_bi08( $r, '701' )['roas_milli'], 'dólares contra pesos no se cruzan' );
check_bi08( 'timezone_mismatch' === ad_bi08( $r, '702' )['roas_reason'] && null === ad_bi08( $r, '702' )['roas_milli'], 'otra zona horaria no se cruza' );
check_bi08( 'ambiguous_account' === ad_bi08( $r, '703' )['roas_reason'] && null === ad_bi08( $r, '703' )['roas_milli'], 'mismo anuncio en dos cuentas no se cruza' );

// 3e. Toque purgado, cobro ausente y contacto fuera del período.
[ $r, $store, $op ] = $run(
	static function ( $s ) {
		spend_bi08( $s, '700', '2026-12-16', 100000 );
		return array(
			sale_bi08( $s, 41, array( array( '700', '2026-12-16 09:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 500000 ),
			sale_bi08( $s, 42, array( array( '700', '2026-12-16 09:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 0 ),
			sale_bi08( $s, 43, array( array( '700', '2026-12-13 09:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 700000 ),
		);
	}
);
check_bi08( 1 === ad_bi08( $r, '700' )['orders'] && 500000 === ad_bi08( $r, '700' )['net_minor'], 'solo el pedido con contacto en el período y cobro cuenta' );
check_bi08( array( 'no_ledger_payment' => 1 ) === $r['unattributed']['reasons'], 'crédito sin cobro verificado queda fuera: ' . json_encode( $r['unattributed'] ) );
$prev = $op->report( '2026-12-12', '2026-12-15', CUTOFF_BI08 );
check_bi08( 1 === ad_bi08( $prev, '700' )['orders'] && 700000 === ad_bi08( $prev, '700' )['net_minor'], 'el pedido pertenece al período de su contacto, no al de su pago' );
foreach ( $store->rows['touches'] as $key => $touch ) {
	unset( $store->rows['touches'][ $key ] ); // El toque se purgó: el crédito conserva la evidencia, pero el anuncio ya no se puede probar.
}
$after = $op->report( FROM_BI08, UNTIL_BI08, CUTOFF_BI08 );
check_bi08( null === ad_bi08( $after, '700' ) || 0 === ad_bi08( $after, '700' )['orders'], 'sin toque no se atribuye el anuncio' );
check_bi08( 3 === $after['unattributed']['orders'] && array( 'touch_unavailable' => 3 ) === $after['unattributed']['reasons'], 'los pedidos con toque purgado se informan aparte: ' . json_encode( $after['unattributed'] ) );

// 3f. Un anuncio con gasto en el período, sin ventas, y un reembolso posterior al corte no resta.
[ $r ] = $run(
	static function ( $s ) {
		spend_bi08( $s, '700', '2026-12-16', 100000 );
		refund_bi08( $s, 51, 200000, '2026-12-29 10:00:00.000000' );
		return array( sale_bi08( $s, 51, array( array( '700', '2026-12-16 09:00:00.000000' ) ), '2026-12-16 12:00:00.000000', 500000 ) );
	}
);
check_bi08( 0 === ad_bi08( $r, '700' )['refunded_minor'] && 500000 === ad_bi08( $r, '700' )['net_minor'], 'un reembolso posterior al corte no se cuenta todavía' );

// 3g. Entradas inválidas.
$op = assigner_bi08( new Bi08Store() );
check_bi08( raises_bi08( InvalidArgumentException::class, fn() => $op->report( UNTIL_BI08, FROM_BI08, CUTOFF_BI08 ) ), 'período invertido' );
check_bi08( raises_bi08( InvalidArgumentException::class, fn() => $op->report( '2026-01-01', '2026-06-01', CUTOFF_BI08 ) ), 'período mayor de 92 días' );
check_bi08( raises_bi08( InvalidArgumentException::class, fn() => $op->report( '2026-02-31', '2026-03-05', CUTOFF_BI08 ) ), 'día imposible' );
check_bi08( raises_bi08( InvalidArgumentException::class, fn() => $op->report( FROM_BI08, UNTIL_BI08, 'ayer' ) ), 'corte inválido' );
check_bi08( raises_bi08( InvalidArgumentException::class, fn() => $op->assign( array( array( 'order_id' => 1, 'paid_at' => CUTOFF_BI08, 'episode_id' => uuid_bi08( 1 ) ), array( 'order_id' => 1, 'paid_at' => '2026-12-27 00:00:00.000000', 'episode_id' => uuid_bi08( 1 ) ) ) ) ), 'pedido repetido con datos distintos' );
check_bi08( raises_bi08( InvalidArgumentException::class, fn() => $op->assign( array( array( 'order_id' => 0, 'paid_at' => CUTOFF_BI08, 'episode_id' => uuid_bi08( 1 ) ) ) ) ), 'pedido inválido' );
check_bi08( raises_bi08( InvalidArgumentException::class, fn() => MetricDefinitions::join( array(), array( array( 'order_id' => 1, 'ad_id' => '1', 'paid' => array( 'COP' => 1 ), 'refunded' => array() ), array( 'order_id' => 1, 'ad_id' => '2', 'paid' => array( 'COP' => 1 ), 'refunded' => array() ) ), array(), array(), false ) ), 'un pedido no puede acreditarse a dos anuncios' );
check_bi08( raises_bi08( InvalidArgumentException::class, fn() => MetricDefinitions::join( array(), array(), array( array( 'order_id' => 1, 'reason' => 'x', 'paid' => array( 'GBP' => 1 ), 'refunded' => array() ) ), array(), false ) ), 'moneda inválida en pedido' );
$empty = $op->report( FROM_BI08, UNTIL_BI08, CUTOFF_BI08 );
check_bi08( array() === $empty['ads'] && array() === $empty['totals'] && null === $empty['method']['coverage_pct'], 'período sin datos' );

// ===== 4. Referencia analytics/demo.php: neto, gasto y ROAS por campaña. =====
$demo = realpath( __DIR__ . '/../../../../tests/bsc-chat-reference/analytics/demo.php' );
check_bi08( is_string( $demo ), 'existe el ejemplo analítico' );
$proc = proc_open( array( PHP_BINARY, $demo ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
check_bi08( is_resource( $proc ), 'se ejecuta el ejemplo analítico' );
$out = (string) stream_get_contents( $pipes[1] );
stream_get_contents( $pipes[2] );
proc_close( $proc );
$example = json_decode( $out, true, 512, JSON_THROW_ON_ERROR )['ALL'];
$dstore  = new Bi08Store();
$dorders = array();
$n       = 1000;
$expect  = array();
$lost    = 0;
foreach ( $example['tables'] as $index => $line ) {
	$ad = (string) ( 5000 + $index );
	if ( null !== $line['campaign'] ) {
		spend_bi08( $dstore, $ad, '2026-12-16', (int) $line['spend'], array( 'campaign_id' => 'k' . $index ) );
		$expect[ $ad ] = $line;
	}
	$base = $line['paid'] > 0 ? intdiv( $line['net'], $line['paid'] ) : 0;
	for ( $i = 0; $i < $line['paid']; $i++ ) {
		++$n;
		$amount    = $base + ( 0 === $i ? $line['net'] - $base * $line['paid'] : 0 );
		$dorders[] = sale_bi08( $dstore, $n, null !== $line['campaign'] ? array( array( $ad, '2026-12-16 09:00:00.000000' ) ) : array(), '2026-12-16 14:00:00.000000', $amount, 'WA' === $line['ch'] ? 'whatsapp' : 'instagram' );
		$lost += null === $line['campaign'] ? $amount : 0;
	}
}
$dop = assigner_bi08( $dstore );
$dop->assign( $dorders );
$drep = $dop->report( FROM_BI08, UNTIL_BI08, CUTOFF_BI08 );
foreach ( $expect as $ad => $line ) {
	$row = ad_bi08( $drep, (string) $ad );
	check_bi08( null !== $row && $row['orders'] === $line['paid'] && $row['net_minor'] === $line['net'] && $row['spend_minor'] === $line['spend'], "demo: {$line['campaign']} neto, pedidos y gasto" );
	check_bi08( abs( $row['roas_milli'] / 1000 - $line['net'] / $line['spend'] ) <= 0.0005 + 1e-9, "demo: ROAS de {$line['campaign']}" );
}
check_bi08( $drep['totals']['COP']['linked_net_minor'] === $example['adNet'] && $drep['totals']['COP']['spend_minor'] === $example['cost'], 'demo: neto vinculado y gasto totales' );
check_bi08( $drep['unattributed']['net_by_currency']['COP'] === $example['total'] - $example['adNet'] && $lost === $drep['unattributed']['net_by_currency']['COP'], 'demo: ventas sin atribuir fuera del numerador' );
$empty_ads = array_filter( $example['tables'], static fn( $line ) => null === $line['campaign'] );
check_bi08( count( $empty_ads ) > 0 && $drep['method']['orders'] === $example['n'], 'demo: pedidos únicos totales' );

echo "BI08 en memoria OK\n";

// ===== 5. MySQL real con prefijo propio. Se omite solo sin base desechable autorizada. =====
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$dbn  = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$usr  = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pwd  = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint ) || (int) $endpoint[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $dbn ) || '' === $usr || 'root' === strtolower( $usr ) || false === $pwd || '' === $pwd || ! extension_loaded( 'mysqli' ) ) {
	echo "BI08 MySQL OMITIDO: falta base desechable autorizada.\n";
	echo "BI08 OK\n";
	exit( 0 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $usr, $pwd, $dbn, (int) $endpoint[1] );
check_bi08( $conn instanceof mysqli, 'conexión MySQL' );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Superficie mínima de wpdb sobre la conexión desechable. */
final class Bi08Db {
	public string $last_error = '';

	public function __construct( private mysqli $conn, public string $prefix ) {}

	public function prepare( string $sql, string ...$values ): string {
		return sprintf( $sql, ...array_map( fn( string $v ): string => "'" . $this->conn->real_escape_string( $v ) . "'", $values ) );
	}

	public function query( string $sql ): bool {
		$result           = $this->conn->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( $result instanceof mysqli_result ) {
			$result->free();
		}
		return false !== $result;
	}

	public function get_results( string $sql, string $format ): array {
		$result           = $this->conn->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}

	public function get_var( string $sql ): ?string {
		$rows  = $this->get_results( $sql, ARRAY_A );
		$value = isset( $rows[0] ) ? reset( $rows[0] ) : null;
		return null === $value ? null : (string) $value;
	}
}
class_alias( Bi08Db::class, 'wpdb' );

$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Bi08Db( $conn, $prefix );
$owned  = false;
$code   = 0;
try {
	check_bi08( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	$owned = true;
	$real  = new BSC\Chat\Infrastructure\Analytics\MySqlAnalyticsStore( $db );
	$real->migrate();
	// El mismo escenario del fixture, en la base real: el informe debe ser idéntico al de memoria.
	foreach ( $fx->rows['movements'] as $movement ) {
		$real->put( 'movements', $movement );
	}
	foreach ( array( 'episodes', 'touches', 'ad_day' ) as $table ) {
		foreach ( $fx->rows[ $table ] as $fact ) {
			$real->put( $table, $fact );
		}
	}
	$real_op = assigner_bi08( $real );
	$real_op->assign( $orders_fx );
	$real_op->assign( array_reverse( $orders_fx ) );
	$real_rep = $real_op->report( FROM_BI08, UNTIL_BI08, CUTOFF_BI08 );
	check_bi08( $rep === $real_rep, 'MySQL: el informe coincide con el de memoria: ' . json_encode( $real_rep['totals'] ) );
	check_bi08( 3 === count( $real->read( 'order_credit', '2026-12-01 00:00:00.000000', '2026-12-31 00:00:00.000000', null, null, AttributionPolicy::MODEL ) ), 'MySQL: un crédito por pedido y modelo' );
	check_bi08( $rep['totals'] === $real_op->report( FROM_BI08, UNTIL_BI08, CUTOFF_BI08 )['totals'], 'MySQL: informe repetible' );
	echo "BI08 MySQL OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'BI08 MySQL falló: ' . $error->getMessage() . "\n" );
	$code = 1;
} finally {
	if ( $owned ) {
		foreach ( array_keys( require __DIR__ . '/../../migrations/003_analytics.php' ) as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_bi_{$table}`" );
		}
	}
	$conn->close();
}
if ( 0 === $code ) {
	echo "BI08 OK\n";
}
exit( $code );
