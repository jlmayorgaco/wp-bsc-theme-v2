<?php
declare(strict_types=1);
namespace BSC\Warehouse;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** DW-09. Local, read-only cut health. Codes, dates and counts only: no orders, people or references. */
final class Health {
	/** Day the published cut must reach. The nightly run has until 06:00 in Bogotá. */
	public static function expected( DateTimeImmutable $now ): string {
		return $now->modify( $now->format( 'H' ) >= 6 ? '-1 day' : '-2 days' )->format( 'Y-m-d' );
	}

	/** Stable code of a failure. Arbitrary exception text never reaches the database or the console. */
	public static function code( \Throwable $e, string $fallback ): string {
		return preg_match( '/^[a-z_0-9]{3,64}$/D', $e->getMessage() ) ? $e->getMessage() : $fallback;
	}

	/**
	 * `healthy` keeps its previous meaning. `level` is `error` when the cut is stale, broken or unreconciled,
	 * `aviso` when it is current but costs or a month close are still pending, and `ok` otherwise.
	 */
	public static function status( Database $db, DateTimeImmutable $now ): array {
		$pub = $db->query( 'SELECT * FROM dw_publication WHERE id=1' )->fetch( PDO::FETCH_ASSOC );
		// source_id stays in the table for resuming: it is the ID of an order or refund and never leaves here.
		$cursor = $db->query( "SELECT since_utc,until_utc,stamp,complete,run_id FROM dw_cursor WHERE job='orders'" )->fetch( PDO::FETCH_ASSOC );
		$run = $db->query( 'SELECT *,TIMESTAMPDIFF(SECOND,started,finished) seconds FROM dw_runs ORDER BY id DESC LIMIT 1' )->fetch( PDO::FETCH_ASSOC );
		$expected = self::expected( $now );
		$stock = $db->query( 'SELECT MAX(business_day) FROM dw_stock' )->fetchColumn();
		$reload = (bool) $db->query( "SELECT 1 FROM dw_runs WHERE job='inputs' AND state='pending' LIMIT 1" )->fetchColumn();
		$healthy = $pub && $pub['through_day'] >= $expected && $stock >= $expected && !$reload &&
			$cursor && $cursor['complete'] && 'ok' === ( $run['state'] ?? null );

		$alerts = [];
		$add = static function ( string $code, string $level, array $detail = [] ) use ( &$alerts ): void {
			$alerts[] = compact( 'code', 'level' ) + $detail;
		};
		$utc = static fn( string $time ) => max( 0, $now->getTimestamp() - ( new DateTimeImmutable( $time, new DateTimeZone( 'UTC' ) ) )->getTimestamp() );
		$today = new DateTimeImmutable( $now->format( 'Y-m-d' ), new DateTimeZone( 'UTC' ) );
		$days = static fn( string $day ) => (int) ( new DateTimeImmutable( $day, new DateTimeZone( 'UTC' ) ) )->diff( $today )->format( '%r%a' );

		// Delay.
		if ( !$pub ) {
			$add( 'sin_corte', 'error' );
		} elseif ( $pub['through_day'] < $expected ) {
			$add( 'corte_atrasado', 'error', [ 'through' => $pub['through_day'], 'expected' => $expected,
				'days' => $days( $pub['through_day'] ) - $days( $expected ), 'seconds' => $utc( $pub['published'] ) ] );
		}
		if ( !$stock || $stock < $expected ) {
			$add( 'stock_atrasado', 'error', [ 'through' => $stock ?: null, 'expected' => $expected ] );
		}

		// Queue. The named lock tells a running process apart from one that died.
		$busy = $db->busy();
		$since = static fn( $id ) => $db->query( 'SELECT job,started,reason FROM dw_runs WHERE id=?', [ $id ] )->fetch( PDO::FETCH_ASSOC );
		if ( $cursor && !$cursor['complete'] ) {
			$batch = $since( $cursor['run_id'] );
			$add( $busy ? 'carga_en_curso' : 'carga_interrumpida', 'error', [ 'seconds' => $batch ? $utc( $batch['started'] ) : null ] );
		} elseif ( $run && 'running' === $run['state'] ) {
			$add( $busy ? 'proceso_en_curso' : 'proceso_interrumpido', 'error', [ 'job' => $run['job'], 'seconds' => $utc( $run['started'] ) ] );
		}
		if ( $run && 'failed' === $run['state'] ) {
			$add( 'ultimo_lote_fallido', 'error', [ 'job' => $run['job'], 'reason' => $run['reason'], 'seconds' => $utc( $run['finished'] ) ] );
		}
		if ( $reload ) {
			$oldest = $db->query( "SELECT COUNT(*) batches,MIN(started) started FROM dw_runs WHERE job='inputs' AND state='pending'" )->fetch( PDO::FETCH_ASSOC );
			$add( 'importacion_sin_recalcular', 'error', [ 'batches' => (int) $oldest['batches'], 'seconds' => $utc( $oldest['started'] ) ] );
		}
		if ( $pub && $pub['issues'] ) {
			$add( 'pendientes_conciliacion', 'error', [ 'count' => (int) $pub['issues'] ] );
		}

		// Warnings over the published cut: unknown costs and complete months nobody closed.
		if ( $pub ) {
			$missing = $db->query( 'SELECT COALESCE(SUM(missing),0) count,MIN(business_day) first FROM dw_daily WHERE missing>0' )->fetch( PDO::FETCH_ASSOC );
			if ( $missing['count'] ) {
				$add( 'costos_faltantes', 'aviso', [ 'count' => (int) $missing['count'], 'since' => $missing['first'], 'days' => $days( $missing['first'] ) ] );
			}
			$open = $db->query( "SELECT DISTINCT DATE_FORMAT(d.business_day,'%Y-%m') month_key FROM dw_daily d
				WHERE NOT EXISTS (SELECT 1 FROM dw_closed c WHERE c.month_key=DATE_FORMAT(d.business_day,'%Y-%m'))
				ORDER BY month_key" )->fetchAll( PDO::FETCH_COLUMN );
			foreach ( $open as $month ) {
				$start = $month . '-01';
				$end = ( new DateTimeImmutable( $start ) )->format( 'Y-m-t' );
				if ( $start >= $pub['from_day'] && $end <= $pub['through_day'] ) {
					$add( 'mes_sin_cerrar', 'aviso', [ 'month' => $month, 'days' => $days( $end ) ] );
				}
			}
		}

		$duration = $db->query( "SELECT job,state,TIMESTAMPDIFF(SECOND,started,COALESCE(finished,UTC_TIMESTAMP())) seconds
			FROM dw_runs WHERE id IN (SELECT MAX(id) FROM dw_runs WHERE job IN ('orders','publish') GROUP BY job) ORDER BY job" )->fetchAll( PDO::FETCH_ASSOC );
		$levels = array_column( $alerts, 'level' );
		$level = in_array( 'error', $levels, true ) ? 'error' : ( $levels ? 'aviso' : 'ok' );
		return compact( 'healthy', 'level', 'alerts', 'pub', 'cursor', 'run', 'duration', 'stock', 'reload' );
	}
}
