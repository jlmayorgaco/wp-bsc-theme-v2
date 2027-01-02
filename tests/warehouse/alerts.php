<?php
/**
 * DW-09. A batch cut off in its second page, the next cron cycle, two publishers at once, a killed publisher
 * and the status codes with their exit codes. Every command runs in its own PHP process.
 */
declare(strict_types=1);

use BSC\Warehouse\{Database, Schema};

require __DIR__ . '/lab.php';

$db = dw_lab_db( 'alerts', true );
$zone = new DateTimeZone( 'America/Bogota' );
$now = new DateTimeImmutable( 'now', $zone );
$start = $now->modify( 'first day of last month' )->setTime( 0, 0 );
$month = $start->format( 'Y-m' );
$monthEnd = $start->modify( 'last day of this month' )->format( 'Y-m-d' );
$utc = static fn( DateTimeImmutable $at ) => $at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
$iso = static fn( DateTimeImmutable $at ) => str_replace( ' ', 'T', $utc( $at ) ) . 'Z';
$day = static fn( string $offset ) => $now->modify( $offset )->format( 'Y-m-d' );
$spec = static fn( int $id, DateTimeImmutable $modified, DateTimeImmutable $paid ) => [ 'id' => $id, 'stamp' => $utc( $modified ), 'paid' => $iso( $paid ) ];
$orders = static function ( array $list ): void {
	dw_lab_save( 'orders-alerts.json', $list );
};
$stock = static function () use ( $db, $day, $utc, $now ): void {
	$db->query( 'INSERT IGNORE INTO dw_stock(business_day,sku,location,available,captured_utc) VALUES(?,?,?,?,?)', [ $day( 'now' ), 'P1', 'bodega', 1, $utc( $now ) ] );
};
$codes = static fn( array $result ) => array_column( $result['json']['alerts'] ?? [], 'code' );
$alert = static function ( array $result, string $code ): array {
	foreach ( $result['json']['alerts'] ?? [] as $row ) {
		if ( $row['code'] === $code ) {
			return $row;
		}
	}
	return [];
};
$facts = static fn() => $db->query( 'SELECT COUNT(*) n,COUNT(DISTINCT event_key) unique_keys,SUM(cash) cash FROM dw_money' )->fetch( PDO::FETCH_ASSOC );
$cut = static fn() => [
	$db->query( 'SELECT * FROM dw_publication' )->fetchAll( PDO::FETCH_ASSOC ),
	$db->query( 'SELECT * FROM dw_daily ORDER BY business_day' )->fetchAll( PDO::FETCH_ASSOC ),
];
$runs = static fn() => (int) $db->query( "SELECT COUNT(*) FROM dw_runs WHERE job='publish' AND state='ok'" )->fetchColumn();

$empty = dw_lab_cli( [ 'status' ] );
dw_check( 1 === $empty['exit'] && [ 'sin_corte', 'stock_atrasado' ] === $codes( $empty ), 'DW-09 sin corte: códigos y salida 1' );

// Older orders, loaded and published up to five days ago.
$list = [];
foreach ( [ 1, 2, 3 ] as $id ) {
	$list[] = $spec( $id, $start->modify( '+2 days noon' ), $start->modify( '+1 day noon' ) );
}
$orders( $list );
$from = $start->modify( '-10 days' )->format( 'Y-m-d' );
$load = dw_lab_cli( [ 'load', "--from=$from", '--to=' . $day( '-5 days' ), '--apply' ] );
$publish = dw_lab_cli( [ 'publish', '--through=' . $day( '-5 days' ), '--apply' ] );
dw_check( 0 === $load['exit'] && 0 === $publish['exit'], 'DW-09 carga inicial y primer corte' );
$late = dw_lab_cli( [ 'status' ] );
$row = $alert( $late, 'corte_atrasado' );
dw_check( 1 === $late['exit'] && $row['through'] === $day( '-5 days' ) && $row['days'] >= 3 && isset( $row['seconds'] ), 'DW-09 retraso con días y duración' );

// 150 late updates: two pages of 100. Some sit on both sides of midnight in Bogota at month end.
// Unmistakable order IDs where the cursor rests: on the 100th change (end of page one) and on the last one.
$pageEnd = 777000109;
$final = 777000159;
for ( $n = 10; $n < 160; ++$n ) {
	$modified = $now->modify( '-2 days' )->modify( '+' . $n . ' seconds' );
	$list[] = $spec( [ 109 => $pageEnd, 159 => $final ][ $n ] ?? $n, $modified, 10 === $n ? $start->modify( 'last day of this month' )->setTime( 23, 59, 59 )
		: ( 11 === $n ? $start->modify( 'first day of next month' )->setTime( 0, 0 ) : $start->modify( '+9 days noon' ) ) );
}
// The cursor really holds that ID in the database, and `status` prints neither the field nor the value.
$hides = static function ( array $result, int $id ) use ( $db ): bool {
	return $id === (int) $db->query( "SELECT source_id FROM dw_cursor WHERE job='orders'" )->fetchColumn()
		&& isset( $result['json']['cursor']['complete'] ) && !str_contains( $result['text'], 'source_id' )
		&& !str_contains( $result['text'], '777000' );
};
$orders( $list );
$prior = $cut();
$seen = [];
$kill = static function ( callable $inspect = null ) use ( $db ): void {
	dw_lab_hold( $db, dw_lab_command( [ 'sync', '--apply' ] ), "SELECT * FROM dw_cursor WHERE job='orders' FOR UPDATE", 'INSERT INTO dw_cursor', true,
		static function ( array $running ) use ( $db, $inspect ): void {
			if ( $inspect ) {
				$inspect();
			}
			dw_lab_kill( $db, $running );
		} );
};
$kill( static function () use ( &$seen ): void {
	$seen = dw_lab_cli( [ 'status' ] );
} );
dw_check( 1 === $seen['exit'] && in_array( 'carga_en_curso', $codes( $seen ), true ), 'DW-09 carga en curso distinguida de una caída' );
$broken = dw_lab_cli( [ 'status' ] );
dw_check( 1 === $broken['exit'] && in_array( 'carga_interrumpida', $codes( $broken ), true ) && isset( $alert( $broken, 'carga_interrumpida' )['seconds'] )
	&& 103 === (int) $facts()['n'], 'DW-09 proceso muerto en la segunda página: 100 hechos nuevos y alerta de cola' );
dw_check( $hides( $seen, $pageEnd ) && $hides( $broken, $pageEnd ), 'DW-09 status con carga en curso o interrumpida no entrega el ID del pedido' );
dw_check( $cut() === $prior, 'DW-09 la carga caída conserva el corte anterior' );

// The next cycle is the real cron script, with `wp` replaced by a shim that starts the worker.
$sh = (string) getenv( 'BSC_DW_SH' );
$script = str_replace( '\\', '/', dirname( __DIR__, 2 ) . '/tools/bsc-dw-cron.sh' );
// Git's sh on Windows ships no zone data and would read America/Bogota as UTC. Run a copy with the fixed offset there.
if ( $sh && '-0500' !== trim( dw_lab_finish( dw_lab_start( [ $sh, '-c', 'TZ=America/Bogota date +%z' ] ) )[1] ) ) {
	file_put_contents( dw_lab_file( 'cron.sh' ), str_replace( 'export TZ=America/Bogota', "export TZ='<-05>5'", file_get_contents( $script ) ) );
	$script = str_replace( '\\', '/', dw_lab_file( 'cron.sh' ) );
	echo "AVISO DW-09 sh sin datos de zona: cron ejecutado desde una copia con desfase fijo -05\n";
}
$cron = static function ( string $job ) use ( $sh, $script ): array {
	$quote = static fn( string $v ) => "'" . str_replace( [ '\\', "'" ], [ '/', "'\\''" ], $v ) . "'";
	$bin = dw_lab_file( 'bin' );
	if ( !is_dir( $bin ) ) {
		mkdir( $bin );
	}
	file_put_contents( "$bin/wp", "#!/bin/sh\nexec " . implode( ' ', array_map( $quote, array_merge( dw_lab_php(), [ __DIR__ . '/worker.php', 'wp' ] ) ) ) . " \"\$@\"\n" );
	chmod( "$bin/wp", 0700 );
	[ $code, $text ] = dw_lab_finish( dw_lab_start( [ $sh, $script, $job ], '', [
		'PATH' => $bin . PATH_SEPARATOR . getenv( 'PATH' ), 'BSC_DW_WP_PATH' => 'laboratorio', 'BSC_DW_WP_USER' => '1',
	] ), 120 );
	return [ 'exit' => $code, 'text' => $text ];
};
$stock();
if ( $sh ) {
	$cycle = $cron( 'sync' );
	dw_check( 0 === $cycle['exit'] && str_contains( $cycle['text'], '"recovered":' ), 'DW-09 el cron recupera solo el lote cortado' );
} else {
	echo "OMITIDO DW-09 script de cron: definir BSC_DW_SH con un sh con GNU date\n";
	dw_lab_cli( [ 'sync', '--apply' ] );
	dw_lab_cli( [ 'publish', '--apply', '--if-stale' ] );
}
$after = $facts();
dw_check( 153 === (int) $after['n'] && 153 === (int) $after['unique_keys'] && 153 * 21000000 === (int) $after['cash'], 'DW-09 recuperado sin duplicados' );
$published = $db->query( 'SELECT through_day FROM dw_publication' )->fetchColumn();
dw_check( $published === $day( '-1 day' ), 'DW-09 el ciclo siguiente publica el corte que faltó' );
$again = dw_lab_cli( [ 'publish', '--apply', '--if-stale' ] );
dw_check( 0 === $again['exit'] && true === $again['json']['skipped'], 'DW-09 --if-stale no republica un corte al día' );
$sum = static fn( string $where, array $args ) => (int) $db->query( "SELECT COALESCE(SUM(orders),0) FROM dw_daily WHERE $where", $args )->fetchColumn();
dw_check( 'ok' === $db->query( "SELECT state FROM dw_runs WHERE job='orders' ORDER BY id DESC LIMIT 1" )->fetchColumn()
	&& $sum( 'LEFT(business_day,7)=?', [ $month ] ) >= 152 && 1 === $sum( 'business_day=?', [ $monthEnd ] ),
	'DW-09 cierre de mes de Bogotá: 23:59:59 queda en el mes y 00:00 en el siguiente' );

if ( $sh ) {
	$kill();
	$cycle = $cron( 'monthly' );
	dw_check( 0 === $cycle['exit'] && str_contains( $cycle['text'], '"recovered":' ) && 153 === (int) $facts()['n'], 'DW-09 el ciclo mensual también recupera antes de reconstruir' );
	$kill();
	$cycle = $cron( 'nightly' );
	dw_check( 0 === $cycle['exit'] && 153 === (int) $facts()['n'], 'DW-09 el ciclo nocturno recupera, amplía y publica' );
}

// Two real publishers: one holds the batch lock, the other is refused. A single new cut.
$before = $runs();
dw_lab_hold( $db, dw_lab_command( [ 'publish', '--apply' ] ), 'SELECT * FROM dw_publication FOR UPDATE', 'DELETE FROM dw_publication', false,
	static function ( array $running ) use ( $db ): void {
		$second = dw_lab_cli( [ 'publish', '--apply' ] );
		$db->pdo->rollBack();
		[ $code ] = dw_lab_finish( $running );
		dw_check( 0 === $code && 1 === $second['exit'] && str_contains( $second['text'], 'lote_en_curso' ), 'DW-09 segundo proceso rechazado mientras publica el primero' );
	} );
dw_check( $before + 1 === $runs() && 1 === (int) $db->query( 'SELECT COUNT(*) FROM dw_publication' )->fetchColumn(), 'DW-09 dos procesos dejan un solo corte' );

// A publisher killed after rewriting the daily table leaves the previous cut whole.
$prior = $cut();
$db->query( "UPDATE dw_money SET business_day=DATE_ADD(business_day, INTERVAL 1 DAY) WHERE event_key='1:sale'" );
dw_lab_hold( $db, dw_lab_command( [ 'publish', '--apply' ] ), 'SELECT * FROM dw_publication FOR UPDATE', 'DELETE FROM dw_publication', false,
	static function ( array $running ) use ( $db ): void {
		dw_lab_kill( $db, $running );
	} );
$down = dw_lab_cli( [ 'status' ] );
dw_check( $cut() === $prior, 'DW-09 publicación caída conserva el corte anterior' );
dw_check( 1 === $down['exit'] && 'publish' === $alert( $down, 'proceso_interrumpido' )['job'], 'DW-09 publicación caída detectada por código' );
$db->query( "UPDATE dw_money SET business_day=DATE_SUB(business_day, INTERVAL 1 DAY) WHERE event_key='1:sale'" );

$db->query( "UPDATE dw_line SET net=net+1 WHERE event_key='1:sale' AND line_id=11" );
$failed = dw_lab_cli( [ 'publish', '--apply' ] );
$seen = dw_lab_cli( [ 'status' ] );
$row = $alert( $seen, 'ultimo_lote_fallido' );
dw_check( 1 === $failed['exit'] && $cut() === $prior && 'publish' === $row['job'] && 'descuadre_de_lineas' === $row['reason'], 'DW-09 estado con la causa del fallo' );
$db->query( "UPDATE dw_line SET net=net-1 WHERE event_key='1:sale' AND line_id=11" );

// Warnings only: the cut is current, but costs are unknown and last month is still open.
// Rebuild first, so the cursor rests on the last order whichever cron cycles ran above.
dw_lab_cli( [ 'rebuild', '--apply' ] );
dw_lab_cli( [ 'publish', '--apply' ] );
$warn = dw_lab_cli( [ 'status' ] );
dw_check( 3 === $warn['exit'] && 'aviso' === $warn['json']['level'] && [ 'costos_faltantes', 'mes_sin_cerrar' ] === $codes( $warn ),
	'DW-09 solo avisos: salida 3 con costos faltantes y mes sin cerrar' );
dw_check( $alert( $warn, 'costos_faltantes' )['count'] >= 152 && $month === $alert( $warn, 'mes_sin_cerrar' )['month']
	&& $alert( $warn, 'mes_sin_cerrar' )['days'] >= 1 && isset( $warn['json']['duration'][0]['seconds'] ), 'DW-09 conteo, días y duración' );
dw_check( $hides( $warn, $final ), 'DW-09 status con avisos no entrega el ID del pedido' );

$costs = "sku,valid_from,batch,unit_cost_cop\nP1,2025-01-01,L1,50000\n";
$import = dw_lab_cli( [ 'import', '--kind=cost', '--apply' ], $costs );
$queued = dw_lab_cli( [ 'status' ] );
dw_check( 0 === $import['exit'] && 1 === $queued['exit'] && 1 === $alert( $queued, 'importacion_sin_recalcular' )['batches'], 'DW-09 cola: CSV importado sin recalcular' );
$rows = "event_key,freight_cop,packing_cop,commission_cop,service_cop,workshop_cost_cop,recovered_cop\n";
foreach ( $list as $order ) {
	$rows .= "{$order['id']}:sale,0,0,0,0,0,0\n";
}
dw_lab_cli( [ 'import', '--kind=adjustment', '--apply' ], $rows );
dw_lab_cli( [ 'rebuild', '--apply' ] );
dw_lab_cli( [ 'publish', '--apply' ] );
$open = dw_lab_cli( [ 'status' ] );
dw_check( 3 === $open['exit'] && [ 'mes_sin_cerrar' ] === $codes( $open ), 'DW-09 con costos completos solo queda el cierre' );
$cash = (int) $db->query( 'SELECT SUM(cash) FROM dw_money WHERE LEFT(business_day,7)=?', [ $month ] )->fetchColumn();
$close = dw_lab_cli( [ 'close', "--month=$month", '--control=wompi=' . intdiv( $cash, 100 ), '--apply' ] );
$clean = dw_lab_cli( [ 'status' ] );
dw_check( 0 === $close['exit'] && 0 === $clean['exit'] && 'ok' === $clean['json']['level'] && [] === $clean['json']['alerts'], 'DW-09 mes cerrado: estado limpio y salida 0' );
dw_check( $hides( $clean, $final ), 'DW-09 status limpio no entrega el ID del pedido' );
$outputs = $warn['text'] . $queued['text'] . $broken['text'] . $clean['text'];
dw_check( !preg_match( '/"(order_id|source_id|event_key|reference)"/', $outputs ) && !str_contains( $outputs, '777000' ),
	'DW-09 las alertas no incluyen pedidos ni referencias' );

// A source change inside the closed month fails every cycle with its cause, and clears once corrected.
$fixed = $list;
$list[0]['paid'] = $iso( $start->modify( '+3 days noon' ) );
$list[0]['stamp'] = $utc( $now->modify( '-1 hour' ) );
$orders( $list );
$prior = $cut();
$first = dw_lab_cli( [ 'sync', '--apply' ] );
$second = dw_lab_cli( [ 'sync', '--apply' ] );
$seen = dw_lab_cli( [ 'status' ] );
dw_check( 1 === $first['exit'] && 1 === $second['exit'] && str_contains( $second['text'], 'movimiento_en_mes_cerrado' ) && $cut() === $prior
	&& 'movimiento_en_mes_cerrado' === $alert( $seen, 'ultimo_lote_fallido' )['reason'] && in_array( 'carga_interrumpida', $codes( $seen ), true ),
	'DW-09 fallo persistente: misma causa en cada ciclo, corte anterior intacto' );
$fixed[0]['stamp'] = $list[0]['stamp'];
$orders( $fixed );
$healed = dw_lab_cli( [ 'sync', '--apply' ] );
dw_check( 0 === $healed['exit'] && isset( $healed['json']['recovered'] ) && 153 === (int) $facts()['n'], 'DW-09 corregido el origen, el ciclo siguiente se recupera' );
