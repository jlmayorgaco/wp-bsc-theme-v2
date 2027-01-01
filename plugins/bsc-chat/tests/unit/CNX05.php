<?php
/**
 * CNX05: informe del chat con ventas que cuadran con el libro, demoras p50/p90/p95 por canal y franja con fuera de horario
 * aparte, y recompra de atendidas frente a no atendidas con muestra mínima. Permiso, auditoría y CSV con los mismos
 * ocultamientos. Datos sintéticos, reloj fijo, sin WordPress, sin red ni proveedores.
 */
declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
foreach ( array(
	'src/Domain/Analytics/EpisodePolicy.php',
	'src/Domain/Analytics/MetricDefinitions.php',
	'src/Ports/AnalyticsStore.php',
	'src/Ports/Clock.php',
	'src/Application/Analytics/CohortReport.php',
	'src/Application/Analytics/BuildReport.php',
	'src/Application/Analytics/ChatOutcomesReport.php',
	'src/Http/RouteHandler.php',
	'src/Http/Errors.php',
	'src/Http/ChatOutcomesController.php',
	'tests/Fakes/FixedClock.php',
) as $file ) {
	require_once $root . '/' . $file;
}

use BSC\Chat\Application\Analytics\ChatOutcomesReport;
use BSC\Chat\Http\ChatOutcomesController;
use BSC\Chat\Http\Errors;
use BSC\Chat\Tests\Fakes\FixedClock;

$pass = 0;
$fail = 0;
function cnx05_check( string $label, bool $ok ): void {
	global $pass, $fail;
	if ( $ok ) {
		++$pass;
		echo "PASS {$label}\n";
	} else {
		++$fail;
		echo "FAIL {$label}\n";
	}
}
/** Código del error HTTP o del tipo de excepción; null si no lanzó. */
function cnx05_error( callable $fn ): ?string {
	try {
		$fn();
	} catch ( Errors $e ) {
		return ( new ReflectionProperty( Errors::class, 'code_name' ) )->getValue( $e );
	} catch ( Throwable $e ) {
		return get_class( $e );
	}
	return null;
}
/** Busca la fila de una lista por su clave. */
function cnx05_row( array $rows, string $key ): array {
	foreach ( $rows as $row ) {
		if ( ( $row['key'] ?? null ) === $key ) {
			return $row;
		}
	}
	return array();
}
/** Día de Bogotá de un instante UTC. */
function cnx05_day( string $utc ): string {
	return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'America/Bogota' ) )->format( 'Y-m-d' );
}

$hours = array(
	1 => array( 9, 18 ),
	2 => array( 9, 18 ),
	3 => array( 9, 18 ),
	4 => array( 9, 18 ),
	5 => array( 9, 18 ),
	6 => array( 9, 13 ),
	7 => null,
);
$at    = static fn( string $day, string $time ): string => $day . ' ' . $time . '.000000';

// ---------------------------------------------------------------------------------------------------------------------
// Escenario A: una semana (lunes 3 a domingo 9 de febrero de 2031) con cambio de día local y devoluciones posteriores.
// ---------------------------------------------------------------------------------------------------------------------
$orders  = array();
$refunds = array();
$id      = 7770000;
$add     = static function ( string $paid_at, int $cents, ?string $channel, ?string $buyer = null ) use ( &$orders, &$id ): int {
	$orders[] = array(
		'order_id'   => ++$id,
		'paid_at'    => $paid_at,
		'currency'   => 'COP',
		'paid_minor' => $cents,
		'channel'    => $channel,
		'buyer'      => $buyer,
	);
	return $id;
};
for ( $i = 0; $i < 5; $i++ ) {
	$add( $at( '2031-02-03', '17:00:00' ), 5000000, 'whatsapp' );
}
$add( $at( '2031-02-04', '04:30:00' ), 5000000, 'whatsapp' ); // 23:30 del lunes en Bogotá.
for ( $i = 0; $i < 24; $i++ ) {
	$add( $at( '2031-02-03', '17:00:00' ), 3000000, null );
}
$add( $at( '2031-02-04', '17:00:00' ), 4000000, 'whatsapp' );
$add( $at( '2031-02-04', '17:00:00' ), 4000000, 'whatsapp' );
for ( $i = 0; $i < 7; $i++ ) {
	$add( $at( '2031-02-04', '17:00:00' ), 3000000, null );
}
for ( $i = 0; $i < 5; $i++ ) { // Pedidos de enero devueltos en parte el 5 de febrero: la devolución cuenta el día 5.
	$order     = $add( $at( '2031-01-20', '17:00:00' ), 2000000, 'whatsapp' );
	$refunds[] = array(
		'refund_id'    => 8880000 + $i,
		'order_id'     => $order,
		'refunded_at'  => $at( '2031-02-05', '17:00:00' ),
		'currency'     => 'COP',
		'amount_minor' => 1000000,
		'channel'      => 'whatsapp',
	);
}
foreach ( array( '2031-02-05' => 10, '2031-02-06' => 10, '2031-02-07' => 20, '2031-02-08' => 20, '2031-02-09' => 20 ) as $day => $n ) {
	for ( $i = 0; $i < $n; $i++ ) {
		$add( $at( $day, '17:00:00' ), 3000000, null );
	}
}
// Libro independiente con la convención del puente de ventas: cobro el día de pago, devolución el día de la devolución.
$book = static function ( array $orders, array $refunds ): array {
	$out = array();
	for ( $d = new DateTimeImmutable( '2031-02-03' ); $d < new DateTimeImmutable( '2031-02-10' ); $d = $d->modify( '+1 day' ) ) {
		$out[ $d->format( 'Y-m-d' ) ] = array( 'orders' => 0, 'refunds' => 0, 'paid_minor' => 0, 'returned_minor' => 0 );
	}
	foreach ( $orders as $o ) {
		$day = cnx05_day( $o['paid_at'] );
		if ( isset( $out[ $day ] ) ) {
			++$out[ $day ]['orders'];
			$out[ $day ]['paid_minor'] += $o['paid_minor'];
		}
	}
	foreach ( $refunds as $r ) {
		$day = cnx05_day( $r['refunded_at'] );
		if ( isset( $out[ $day ] ) ) {
			++$out[ $day ]['refunds'];
			$out[ $day ]['returned_minor'] += $r['amount_minor'];
		}
	}
	return $out;
};
$ledger   = $book( $orders, $refunds );
$episodes = array();
for ( $i = 1; $i <= 10; $i++ ) { // Lunes 10:00, dentro de horario: respuesta a i minutos, resolución a i horas (2 pendientes).
	$episodes[] = array(
		'channel'        => 'whatsapp',
		'started_at'     => $at( '2031-02-03', '15:00:00' ),
		'first_reply_at' => $at( '2031-02-03', sprintf( '15:%02d:00', $i ) ),
		'resolved_at'    => $i <= 8 ? $at( '2031-02-03', sprintf( '%02d:00:00', 15 + $i ) ) : null,
		'buyer'          => null,
	);
}
for ( $i = 0; $i < 6; $i++ ) { // Lunes 20:00, fuera de horario: respuesta el martes a las 9:00 (13 h).
	$episodes[] = array(
		'channel'        => 'whatsapp',
		'started_at'     => $at( '2031-02-04', '01:00:00' ),
		'first_reply_at' => $at( '2031-02-04', '14:00:00' ),
		'resolved_at'    => null,
		'buyer'          => null,
	);
}
$episodes[] = array( // Martes 7:00, fuera de horario en la franja b06: grupo de uno.
	'channel'        => 'whatsapp',
	'started_at'     => $at( '2031-02-04', '12:00:00' ),
	'first_reply_at' => $at( '2031-02-04', '14:00:00' ),
	'resolved_at'    => null,
	'buyer'          => null,
);
for ( $i = 0; $i < 3; $i++ ) {
	$episodes[] = array(
		'channel'        => 'instagram',
		'started_at'     => $at( '2031-02-03', '16:00:00' ),
		'first_reply_at' => $at( '2031-02-03', '16:01:00' ),
		'resolved_at'    => null,
		'buyer'          => null,
	);
}
$episodes[] = array( // Anterior al período: solo sirve para la atención previa a una compra.
	'channel'        => 'whatsapp',
	'started_at'     => $at( '2031-02-01', '15:00:00' ),
	'first_reply_at' => $at( '2031-02-01', '15:00:01' ),
	'resolved_at'    => null,
	'buyer'          => null,
);

$calls   = array();
$within  = static fn( array $rows, string $field, string $from, string $until ): array => array_values( array_filter( $rows, static fn( array $r ): bool => $r[ $field ] >= $from && $r[ $field ] < $until ) );
$make    = static function ( ?callable $ledger_source, ?array $o = null, ?array $r = null, ?array $e = null, int $min_sample = 10 ) use ( &$calls, $orders, $refunds, $episodes, $hours, $within ): ChatOutcomesReport {
	$o ??= $orders;
	$r ??= $refunds;
	$e ??= $episodes;
	return new ChatOutcomesReport(
		static function ( string $from, string $until ) use ( &$calls, $o, $within ): array {
			$calls[] = 'orders';
			return $within( $o, 'paid_at', $from, $until );
		},
		static function ( string $from, string $until ) use ( &$calls, $r, $within ): array {
			$calls[] = 'refunds';
			return $within( $r, 'refunded_at', $from, $until );
		},
		static function ( string $from, string $until ) use ( &$calls, $e, $within ): array {
			$calls[] = 'episodes';
			return $within( $e, 'started_at', $from, $until );
		},
		$ledger_source,
		$hours,
		'COP',
		5,
		$min_sample
	);
};
$now    = '2031-03-01 17:00:00.000000';
$report = $make( static fn(): array => $ledger );
$a      = $report->build( '2031-02-03', '2031-02-10', $now );
$sales  = $a['sales'];
$day    = static fn( string $key ): array => cnx05_row( $sales['days'], $key );

cnx05_check( 'Período de 7 días de Bogotá completo, sin parcial', 7 === $a['period']['days'] && false === $a['period']['partial'] && 'America/Bogota' === $a['period']['timezone'] );
cnx05_check( 'Cambio de día local: el pago de las 23:30 del lunes cuenta el lunes (6 pedidos), no el martes', 6 === cnx05_row( $day( '2031-02-03' )['channels'], 'whatsapp' )['orders'] && 30000000 === $day( '2031-02-03' )['chat']['paid_minor'] );
cnx05_check( 'Canal sin ventas ese día se distingue como cero, no como oculto', 'zero' === cnx05_row( $day( '2031-02-03' )['channels'], 'instagram' )['state'] && 0 === cnx05_row( $day( '2031-02-03' )['channels'], 'instagram' )['orders'] );
cnx05_check( 'Resto del lunes = libro - chat (24 pedidos, 72.000.000)', 'value' === $day( '2031-02-03' )['rest']['state'] && 24 === $day( '2031-02-03' )['rest']['orders'] && 72000000 === $day( '2031-02-03' )['rest']['paid_minor'] );
cnx05_check( 'Devolución de pedidos de enero cuenta el día de la devolución: neto del chat negativo el 5', 5 === $day( '2031-02-05' )['chat']['refunds'] && 5000000 === $day( '2031-02-05' )['chat']['returned_minor'] && -5000000 === $day( '2031-02-05' )['chat']['net_minor'] );
cnx05_check( 'Pedidos de enero fuera del período no entran en las ventas', 38000000 === $sales['totals']['chat']['paid_minor'] && 8 === $sales['totals']['chat']['orders'] );
$tue = $day( '2031-02-04' );
cnx05_check( 'Día con 2 ventas del chat: chat, canales y resto ocultos; el libro sigue visible', 'hidden' === $tue['chat']['state'] && null === $tue['chat']['paid_minor'] && 'hidden' === $tue['rest']['state'] && null === $tue['rest']['paid_minor'] && 'hidden' === cnx05_row( $tue['channels'], 'whatsapp' )['state'] && 'value' === $tue['ledger']['state'] && 9 === $tue['ledger']['orders'] );
$thu = $day( '2031-02-06' );
cnx05_check( 'Complemento: se oculta también el día más pequeño restante, aunque su chat sea cero', 'hidden' === $thu['chat']['state'] && null === $thu['chat']['orders'] && 'hidden' === $thu['rest']['state'] && 'value' === $thu['ledger']['state'] );
$visible = array_filter( $sales['days'], static fn( array $d ): bool => 'hidden' === $d['chat']['state'] );
cnx05_check( 'Exactamente dos días ocultos: ninguna resta entre días delata al pequeño', 2 === count( $visible ) );
$t = $sales['totals'];
cnx05_check( 'Totales: libro = chat + resto en pedidos, cobros y devoluciones', $t['ledger']['orders'] === $t['chat']['orders'] + $t['rest']['orders'] && $t['ledger']['paid_minor'] === $t['chat']['paid_minor'] + $t['rest']['paid_minor'] && $t['ledger']['returned_minor'] === $t['chat']['returned_minor'] + $t['rest']['returned_minor'] );
cnx05_check( 'Neto del chat 33.000.000 de 366.000.000 netos del libro: 90 por mil', 33000000 === $t['chat']['net_minor'] && 366000000 === $t['ledger']['net_minor'] && 90 === $t['share_permille'] );
$shown = array_sum( array_map( static fn( array $d ): int => (int) $d['chat']['net_minor'], array_filter( $sales['days'], static fn( array $d ): bool => 'hidden' !== $d['chat']['state'] ) ) );
cnx05_check( 'Total menos días visibles solo revela la suma de los dos días ocultos (8.000.000), no cada uno', 25000000 === $shown && 8000000 === $t['chat']['net_minor'] - $shown );
cnx05_check( 'Cuadre con el libro: reconciliado, cero días fuera', 'reconciled' === $sales['reconciliation']['state'] && 0 === $sales['reconciliation']['mismatch_days'] );

$short                          = $ledger;
$short['2031-02-03']['orders']  = 3;
$bad                            = $make( static fn(): array => $short )->build( '2031-02-03', '2031-02-10', $now );
cnx05_check( 'Libro con menos pedidos que el chat: descuadre de un día', 'mismatch' === $bad['sales']['reconciliation']['state'] && 1 === $bad['sales']['reconciliation']['mismatch_days'] );
$gap = $ledger;
unset( $gap['2031-02-03'] );
$miss = $make( static fn(): array => $gap )->build( '2031-02-03', '2031-02-10', $now );
cnx05_check( 'Día ausente del libro: sin dato, y la venta del chat de ese día descuadra', 'no_data' === cnx05_row( $miss['sales']['days'], '2031-02-03' )['ledger']['state'] && 'mismatch' === $miss['sales']['reconciliation']['state'] );
$none = $make( null )->build( '2031-02-03', '2031-02-10', $now );
cnx05_check( 'Sin libro conectado: cuadre y resto sin dato, el chat sigue visible', 'no_data' === $none['sales']['reconciliation']['state'] && 'no_data' === cnx05_row( $none['sales']['days'], '2031-02-03' )['rest']['state'] && 30000000 === cnx05_row( $none['sales']['days'], '2031-02-03' )['chat']['paid_minor'] );
$down = $make( static function (): array {
	throw new RuntimeException( 'ledger_down' );
} )->build( '2031-02-03', '2031-02-10', $now );
cnx05_check( 'Libro caído: fallo temporal, distinto de sin dato y de cero', 'temporary_failure' === $down['sales']['reconciliation']['state'] && 'temporary_failure' === cnx05_row( $down['sales']['days'], '2031-02-03' )['ledger']['state'] && null === $down['sales']['reconciliation']['mismatch_days'] );

// Demoras.
$wa  = cnx05_row( $a['delays']['metrics']['first_response'], 'whatsapp' );
$in  = $wa['in_service'];
cnx05_check( 'Primera respuesta en horario: 10 episodios, p50 5 min, p90 9 min, p95 10 min', 10 === $in['n'] && 300000 === $in['p50_ms'] && 540000 === $in['p90_ms'] && 600000 === $in['p95_ms'] );
cnx05_check( 'Episodio anterior al período no entra en las demoras', 10 === cnx05_row( $wa['bands'], 'b06' )['in_service']['n'] );
cnx05_check( 'Fuera de horario aparte: 7 episodios, p50 13 h, sin mezclarse con el horario de servicio', 7 === $wa['out_of_service']['n'] && 46800000 === $wa['out_of_service']['p50_ms'] );
cnx05_check( 'Franja fuera de horario de 1 caso oculta y la otra franja oculta por complemento', 'hidden' === cnx05_row( $wa['bands'], 'b06' )['out_of_service']['state'] && 'hidden' === cnx05_row( $wa['bands'], 'b18' )['out_of_service']['state'] && null === cnx05_row( $wa['bands'], 'b18' )['out_of_service']['p50_ms'] );
$res = cnx05_row( $a['delays']['metrics']['resolution'], 'whatsapp' );
cnx05_check( 'Resolución: 8 muestras y 2 pendientes, nunca imputadas como cero; p50 4 h, p90 8 h', 8 === $res['in_service']['samples'] && 2 === $res['in_service']['pending'] && 14400000 === $res['in_service']['p50_ms'] && 28800000 === $res['in_service']['p90_ms'] );
cnx05_check( 'Sin muestras de resolución fuera de horario: percentil nulo con motivo', null === $res['out_of_service']['p50_ms'] && 'no_samples' === $res['out_of_service']['percentile_reason'] && 7 === $res['out_of_service']['pending'] );
$ig = cnx05_row( $a['delays']['metrics']['first_response'], 'instagram' );
cnx05_check( 'Canal con 3 episodios oculto entero, sin percentiles', 'hidden' === $ig['in_service']['state'] && null === $ig['in_service']['p50_ms'] && 'hidden' === cnx05_row( $ig['bands'], 'b06' )['in_service']['state'] );
cnx05_check( 'Franjas declaradas: 0, 6, 12 y 18 h', array( 0, 6, 12, 18 ) === array_column( $a['delays']['bands'], 'from_hour' ) );

// Fallos de fuente.
$broken = new ChatOutcomesReport(
	static function (): array {
		throw new RuntimeException( 'db' );
	},
	static fn(): array => array(),
	static fn(): array => $episodes,
	null,
	$hours
);
$b = $broken->build( '2031-02-03', '2031-02-10', $now );
cnx05_check( 'Pedidos caídos: ventas y retención en fallo temporal; demoras siguen', 'temporary_failure' === $b['sales']['state'] && 'temporary_failure' === $b['retention']['state'] && 'ok' === $b['delays']['state'] );
cnx05_check( 'Fuente fuera de contrato no se disfraza de cero', InvalidArgumentException::class === cnx05_error( static fn() => ( new ChatOutcomesReport( static fn() => 'x', static fn(): array => array(), static fn(): array => array(), null, $hours ) )->build( '2031-02-03', '2031-02-10', $now ) ) );
cnx05_check( 'Período futuro o mayor de 92 días rechazado', InvalidArgumentException::class === cnx05_error( static fn() => $report->build( '2031-03-01', '2031-03-05', $now ) ) && InvalidArgumentException::class === cnx05_error( static fn() => $report->build( '2030-01-01', '2030-06-01', $now ) ) );
cnx05_check( 'Configuración que no protege rechazada (grupo 1, muestra menor que grupo, horario inválido)', InvalidArgumentException::class === cnx05_error( static fn() => new ChatOutcomesReport( 'is_array', 'is_array', 'is_array', null, $hours, 'COP', 1 ) ) && InvalidArgumentException::class === cnx05_error( static fn() => new ChatOutcomesReport( 'is_array', 'is_array', 'is_array', null, $hours, 'COP', 5, 3 ) ) && InvalidArgumentException::class === cnx05_error( static fn() => new ChatOutcomesReport( 'is_array', 'is_array', 'is_array', null, array( 1 => array( 18, 9 ) ) ) ) );

// Datos personales.
$phone = $orders;
$phone[0]['buyer'] = '3001234567';
$mail  = $orders;
$mail[0]['buyer']  = 'ana@example.invalid';
cnx05_check( 'Una clave de compradora que es teléfono o correo se rechaza', InvalidArgumentException::class === cnx05_error( static fn() => $make( null, $phone )->build( '2031-02-03', '2031-02-10', $now ) ) && InvalidArgumentException::class === cnx05_error( static fn() => $make( null, $mail )->build( '2031-02-03', '2031-02-10', $now ) ) );
$dupe   = array_merge( $orders, array( $orders[0] ) );
cnx05_check( 'Reintento de la fuente con el mismo pedido no duplica', $a['sales'] === $make( static fn(): array => $ledger, $dupe )->build( '2031-02-03', '2031-02-10', $now )['sales'] );
$clash                 = array_merge( $orders, array( array( 'paid_minor' => 1 ) + $orders[0] ) );
cnx05_check( 'Mismo pedido con importe distinto es un error, no una suma', InvalidArgumentException::class === cnx05_error( static fn() => $make( null, $clash )->build( '2031-02-03', '2031-02-10', $now ) ) );

// ---------------------------------------------------------------------------------------------------------------------
// Escenario B: recompra de compradoras nuevas atendidas por el chat frente a no atendidas.
// ---------------------------------------------------------------------------------------------------------------------
$ro  = array();
$re  = array();
$rid = 9990000;
$key = static fn( string $group, int $n ): string => 'k' . substr( hash( 'sha256', $group . $n ), 0, 31 );
$put = static function ( string $paid_at, ?string $channel, ?string $buyer ) use ( &$ro, &$rid ): void {
	$ro[] = array(
		'order_id'   => ++$rid,
		'paid_at'    => $paid_at,
		'currency'   => 'COP',
		'paid_minor' => 5000000,
		'channel'    => $channel,
		'buyer'      => $buyer,
	);
};
$plus = static fn( int $days ): string => ( new DateTimeImmutable( '2031-02-02 15:00:00', new DateTimeZone( 'UTC' ) ) )->modify( "+{$days} days" )->format( 'Y-m-d H:i:s' ) . '.000000';
for ( $i = 1; $i <= 14; $i++ ) { // Atendidas: 13 compran por el chat y 1 compra en la web tras escribir 3 días antes.
	$put( $plus( 0 ), 14 === $i ? null : 'whatsapp', $key( 'chat', $i ) );
	if ( $i <= 6 ) {
		$put( $plus( 10 ), null, $key( 'chat', $i ) );
	} elseif ( 7 === $i ) {
		$put( $plus( 45 ), null, $key( 'chat', $i ) );
	} elseif ( 8 === $i ) {
		$put( $plus( 80 ), null, $key( 'chat', $i ) );
	}
}
$re[] = array(
	'channel'        => 'whatsapp',
	'started_at'     => $plus( -3 ),
	'first_reply_at' => null,
	'resolved_at'    => null,
	'buyer'          => $key( 'chat', 14 ),
);
for ( $i = 1; $i <= 14; $i++ ) { // No atendidas.
	$put( $plus( 1 ), null, $key( 'web', $i ) );
	if ( $i <= 5 ) {
		$put( $plus( 21 ), null, $key( 'web', $i ) );
	} elseif ( 6 === $i ) {
		$put( $plus( 51 ), null, $key( 'web', $i ) );
	} elseif ( 7 === $i ) {
		$put( $plus( 86 ), null, $key( 'web', $i ) );
	}
}
$put( $plus( -40 ), null, $key( 'old', 1 ) ); // Ya era compradora: no entra en la cohorte.
$put( $plus( 2 ), null, $key( 'old', 1 ) );
for ( $i = 0; $i < 3; $i++ ) {
	$put( $plus( 2 ), null, null ); // Sin cuenta: no se une a nadie.
}
$rmake = static fn( string $now, int $min_sample = 10 ) => $make( null, $ro, array(), $re, $min_sample )->build( '2031-02-01', '2031-02-08', $now );
$r     = $rmake( '2031-06-01 12:00:00.000000' );
$win   = static fn( array $report, string $w, string $g ): array => cnx05_row( cnx05_row( $report['retention']['windows'], $w )['groups'], $g );
cnx05_check( 'Cohorte: 14 atendidas (una por contacto previo al pedido web) y 14 no atendidas; la compradora antigua no entra', 14 === $win( $r, 'd30', 'chat' )['cohort'] && 14 === $win( $r, 'd30', 'no_chat' )['cohort'] );
cnx05_check( 'Recompra a 30/60/90 días de atendidas: 429, 500, 571 por mil', array( 429, 500, 571 ) === array( $win( $r, 'd30', 'chat' )['rate_permille'], $win( $r, 'd60', 'chat' )['rate_permille'], $win( $r, 'd90', 'chat' )['rate_permille'] ) );
cnx05_check( 'Recompra a 30/60/90 días de no atendidas: 357, 429, 500 por mil', array( 357, 429, 500 ) === array( $win( $r, 'd30', 'no_chat' )['rate_permille'], $win( $r, 'd60', 'no_chat' )['rate_permille'], $win( $r, 'd90', 'no_chat' )['rate_permille'] ) );
cnx05_check( 'Diferencia con denominador maduro y aviso de que no es causal', 72 === cnx05_row( $r['retention']['windows'], 'd30' )['difference_permille'] && false === $r['retention']['causal'] && str_contains( $r['policy']['causal'], 'no un efecto' ) );
cnx05_check( 'Pedidos sin cuenta: 3, ocultos por ser grupo pequeño', 'hidden' === $r['retention']['unlinked_orders']['state'] && null === $r['retention']['unlinked_orders']['n'] );
$young = $rmake( '2031-03-20 12:00:00.000000' );
cnx05_check( 'Ventanas sin cumplir no entran al denominador: 30 días con valor, 60 y 90 sin dato', 'value' === $win( $young, 'd30', 'chat' )['state'] && 'no_data' === $win( $young, 'd60', 'chat' )['state'] && 0 === $win( $young, 'd60', 'chat' )['mature'] && null === cnx05_row( $young['retention']['windows'], 'd90' )['difference_permille'] );
$strict = $rmake( '2031-06-01 12:00:00.000000', 30 );
cnx05_check( 'Muestra mínima de 30: sin tasa, sin recompras y sin diferencia', 'insufficient_sample' === $win( $strict, 'd30', 'chat' )['state'] && null === $win( $strict, 'd30', 'chat' )['rate_permille'] && null === $win( $strict, 'd30', 'chat' )['repurchased'] && 'insufficient_sample' === cnx05_row( $strict['retention']['windows'], 'd30' )['difference_state'] );
$web  = array_values( array_filter( $ro, static fn( array $o ): bool => in_array( $o['buyer'], array_map( static fn( int $n ): string => $key( 'web', $n ), range( 1, 14 ) ), true ) ) );
for ( $i = 1; $i <= 3; $i++ ) {
	$web[] = array(
		'order_id'   => 9999990 + $i,
		'paid_at'    => $plus( 3 ),
		'currency'   => 'COP',
		'paid_minor' => 5000000,
		'channel'    => 'instagram',
		'buyer'      => $key( 'tiny', $i ),
	);
}
$tiny = $make( null, $web, array(), array() )->build( '2031-02-01', '2031-02-08', '2031-06-01 12:00:00.000000' );
cnx05_check( 'Grupo atendido de 3 compradoras: oculto, y el otro también por complemento', null === $win( $tiny, 'd30', 'chat' )['cohort'] && 'hidden' === $win( $tiny, 'd30', 'chat' )['state'] && 'hidden' === $win( $tiny, 'd30', 'no_chat' )['state'] && null === $win( $tiny, 'd30', 'no_chat' )['cohort'] );

// Privacidad y CSV.
$json = (string) json_encode( array( $a, $r ) );
cnx05_check( 'El informe no lleva claves de compradora, pedidos, devoluciones ni correos', ! preg_match( '/k[0-9a-f]{31}|777\d{4}|888\d{4}|999\d{4}|@/', $json ) );
$csv  = $report->export( '2031-02-03', '2031-02-10', $now );
$text = $csv['csv'];
cnx05_check( 'CSV con cabecera fija y una fila por cifra', str_starts_with( $text, "kind,from,until,path,value\r\n" ) && substr_count( $text, "\r\n" ) === $csv['rows'] + 1 && 'bsc-chat-outcomes-2031-02-03-2031-02-10.csv' === $csv['filename'] );
cnx05_check( 'CSV oculta lo mismo que la pantalla, también la diferencia libro - chat', str_contains( $text, "sales.days.2031-02-04.chat.state,hidden\r\n" ) && str_contains( $text, "sales.days.2031-02-04.chat.paid_minor,\r\n" ) && str_contains( $text, "sales.days.2031-02-04.rest.paid_minor,\r\n" ) && str_contains( $text, "sales.days.2031-02-06.rest.net_minor,\r\n" ) );
cnx05_check( 'CSV con cifras visibles y estados', str_contains( $text, "sales.days.2031-02-03.chat.paid_minor,30000000\r\n" ) && str_contains( $text, "sales.reconciliation.state,reconciled\r\n" ) && str_contains( $text, "delays.metrics.first_response.whatsapp.in_service.p90_ms,540000\r\n" ) );
cnx05_check( 'CSV sin claves, pedidos ni textos', ! preg_match( '/k[0-9a-f]{31}|777\d{4}|888\d{4}|@/', $text ) );
cnx05_check( 'Reintentar la exportación da los mismos bytes', $text === $report->export( '2031-02-03', '2031-02-10', $now )['csv'] );

// Permiso y auditoría.
$audits  = array();
$fail_on = false;
$clock   = new FixedClock( new DateTimeImmutable( '2031-03-01 17:00:00', new DateTimeZone( 'UTC' ) ) );
$allows  = static fn( int $actor, string $cap, string $channel ): bool => match ( $actor ) {
	1 => true,
	2 => 'whatsapp' === $channel,
	3 => ChatOutcomesController::READ === $cap,
	default => false,
};
$audit   = static function ( int $actor, string $kind, array $filters, int $rows ) use ( &$audits, &$fail_on ): void {
	if ( $fail_on ) {
		throw new RuntimeException( 'audit_down' );
	}
	$audits[] = array( $actor, $kind, $filters, $rows );
};
$http = new ChatOutcomesController( $report, $clock, $allows, $audit, 1, 1 );
$q    = array( 'from' => '2031-02-03', 'until' => '2031-02-10' );
cnx05_check( 'Lectura con permiso en ambos canales', 'reconciled' === $http->get( 1, array(), array(), $q )['sales']['reconciliation']['state'] );
cnx05_check( 'Sin uno de los canales: 403, nunca informe parcial', 'forbidden' === cnx05_error( static fn() => $http->get( 2, array(), array(), $q ) ) && 'forbidden' === cnx05_error( static fn() => $http->scope( 2, array(), array() ) ) && 'forbidden' === cnx05_error( static fn() => $http->get( 9, array(), array(), $q ) ) );
cnx05_check( 'Pregunta libre o parámetro extra rechazado: no hay texto que llegue a una consulta', 'invalid_request' === cnx05_error( static fn() => $http->get( 1, array(), array(), $q + array( 'q' => 'SELECT * FROM wp_users' ) ) ) && 'invalid_request' === cnx05_error( static fn() => $http->get( 1, array(), array(), array( 'from' => "2031-02-03' OR 1=1", 'until' => '2031-02-10' ) ) ) );
cnx05_check( 'Período inválido es 400', 'invalid_request' === cnx05_error( static fn() => $http->get( 1, array(), array(), array( 'from' => '2031-03-01', 'until' => '2031-03-09' ) ) ) );
cnx05_check( 'Exportar sin permiso de configuración: 403 y sin auditoría', 'forbidden' === cnx05_error( static fn() => $http->export( 3, array(), array(), $q ) ) && array() === $audits );
$file = $http->export( 1, array(), array(), $q );
cnx05_check( 'Exportación auditada una vez con período y filas, antes de entregar', 1 === count( $audits ) && array( 1, 'chat_outcomes', $q, $file['rows'] ) === $audits[0] && 'text/csv; charset=utf-8' === $file['content_type'] && $file['csv'] === $text );
$fail_on = true;
cnx05_check( 'Si la auditoría falla no hay archivo', 'unavailable' === cnx05_error( static fn() => $http->export( 1, array(), array(), $q ) ) );
$fail_on = false;
$calls   = array();
$http->get( 1, array(), array(), $q );
cnx05_check( 'Una consulta lee cada fuente una vez y no escribe nada', array( 'orders', 'refunds', 'episodes' ) === $calls );

echo "\nCNX05: {$pass} PASS, {$fail} FAIL\n";
exit( $fail > 0 ? 1 : 0 );
