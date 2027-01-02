<?php
declare(strict_types=1);
namespace BSC\Warehouse;

use PDO;
use RuntimeException;

final class Loader {
	private array $closed = [];
	public function __construct( private Database $db, private Costs $costs ) {}

	/** One cursor pair per page, in the same transaction as the facts. Upper bound is exclusive. */
	public function load( string $from, string $until, callable $page, callable $get, bool $apply, int $size = 100 ): array {
		Inputs::date( $from, 'Y-m-d H:i:s' );
		Inputs::date( $until, 'Y-m-d H:i:s' );
		if ( $from >= $until || $size < 1 || $size > 500 ) {
			throw new RuntimeException( 'rango_invalido' );
		}
		$db = $this->db;
		return $db->exclusive( function () use ( $db, $from, $until, $page, $get, $apply, $size ) {
			$this->closed = array_fill_keys( $db->query( 'SELECT month_key FROM dw_closed' )->fetchAll( PDO::FETCH_COLUMN ), true );
			$cursor = $db->query( "SELECT * FROM dw_cursor WHERE job='orders'" )->fetch( PDO::FETCH_ASSOC );
			$stamp = $from;
			$id = $seen = $skipped = $run = 0;
			$coverage = $db->query( "SELECT * FROM dw_cursor WHERE job='coverage'" )->fetch( PDO::FETCH_ASSOC );
			if ( $apply ) {
				if ( $coverage && ( $from > $coverage['since_utc'] || $until < $coverage['until_utc'] )
					&& $db->query( "SELECT 1 FROM dw_runs WHERE job='inputs' AND state='pending'" )->fetchColumn() ) {
					throw new RuntimeException( 'reconstruir_tras_importacion' );
				}
				if ( $cursor && !$cursor['complete'] ) {
					if ( $from !== $cursor['since_utc'] || $until !== $cursor['until_utc'] ) {
						throw new RuntimeException( 'reanudar_lote_pendiente' );
					}
					$stamp = $cursor['stamp'];
					$id = (int) $cursor['source_id'];
				}
				if ( $coverage && ( $coverage['until_utc'] < $from || $coverage['since_utc'] > $until ) ) {
					throw new RuntimeException( 'intervalo_sin_cubrir' );
				}
				$db->query( "UPDATE dw_runs SET state='interrupted',finished=UTC_TIMESTAMP() WHERE state='running'" );
				$db->query( "INSERT INTO dw_runs(job,started,state) VALUES('orders',UTC_TIMESTAMP(),'running')" );
				$run = (int) $db->pdo->lastInsertId();
				$this->cursor( 'orders', $from, $until, $stamp, $id, false, $run );
			}
			try {
				do {
					$rows = $page( $stamp, $id, $until, $size );
					$batch = [];
					foreach ( $rows as $row ) {
						$next = (int) $row['source_id'];
						if ( $row['stamp'] >= $until || $row['stamp'] < $stamp || ( $row['stamp'] === $stamp && $next <= $id ) ) {
							throw new RuntimeException( 'cursor_invalido' );
						}
						$stamp = $row['stamp'];
						$id = $next;
						$batch[ (int) $row['order_id'] ] = true;
					}
					$changes = [];
					foreach ( array_keys( $batch ) as $orderId ) {
						++$seen;
						if ( Privacy::blocked( $db, $orderId ) ) {
							++$skipped;
							continue;
						}
						$order = $get( $orderId );
						if ( !$order instanceof \WC_Order || (int) $order->get_id() !== $orderId ) {
							throw new RuntimeException( 'revisar_orden_ausente' );
						}
						$bank = $db->query( 'SELECT part,amount,paid_utc FROM dw_bank WHERE order_id=?', [ $orderId ] )->fetchAll( PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC );
						$projection = Projector::project( $order, $bank );
						$projection['events'] = $this->costs->enrich( $projection['events'] );
						$changes[ $orderId ] = $projection;
						$skipped += (int) (bool) $projection['excluded'];
					}
					$last = count( $rows ) < $size;
					if ( $apply ) {
						$db->transaction( function () use ( $changes, $from, $until, $stamp, $id, $last, $run, $coverage, $seen, $skipped ) {
							foreach ( $changes as $orderId => $facts ) {
								$this->replace( $orderId, $facts, $run );
							}
							$this->cursor( 'orders', $from, $until, $stamp, $id, $last, $run );
							if ( $last ) {
								$this->db->query( "UPDATE dw_runs SET state='ok',finished=UTC_TIMESTAMP() WHERE job='inputs' AND state='pending'" );
								$this->cursor( 'coverage', min( $from, $coverage['since_utc'] ?? $from ),
									max( $until, $coverage['until_utc'] ?? $until ), $stamp, $id, true, $run );
								$this->db->query( "UPDATE dw_runs SET state='ok',finished=UTC_TIMESTAMP(),seen=?,skipped=? WHERE id=?", [ $seen, $skipped, $run ] );
							}
						} );
					}
					if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
						wp_cache_flush_runtime();
					}
				} while ( !$last );
			} catch ( \Throwable $e ) {
				if ( $apply ) {
					$db->query( "UPDATE dw_runs SET finished=UTC_TIMESTAMP(),state='failed',seen=?,skipped=?,reason=? WHERE id=?",
						[ $seen, $skipped, Health::code( $e, 'page_failed' ), $run ] );
				}
				throw $e;
			}
			return compact( 'run', 'seen', 'skipped', 'from', 'until', 'apply' );
		} );
	}

	private function cursor( string $job, string $from, string $until, string $stamp, int $id, bool $complete, int $run ): void {
		$this->db->query(
			'INSERT INTO dw_cursor(job,since_utc,until_utc,stamp,source_id,complete,run_id) VALUES(?,?,?,?,?,?,?)
			ON DUPLICATE KEY UPDATE since_utc=VALUES(since_utc),until_utc=VALUES(until_utc),stamp=VALUES(stamp),
			source_id=VALUES(source_id),complete=VALUES(complete),run_id=VALUES(run_id)',
			[ $job, $from, $until, $stamp, $id, (int) $complete, $run ]
		);
	}

	private function replace( int $id, array $facts, int $run ): void {
		$db = $this->db;
		$existing = $db->query( 'SELECT * FROM dw_money WHERE order_id=?', [ $id ] )->fetchAll( PDO::FETCH_ASSOC );
		foreach ( $existing as $old ) {
			$key = $old['event_key'];
			if ( isset( $this->closed[ substr( $old['business_day'], 0, 7 ) ] ) ) {
				unset( $old['run_id'] );
				if ( $old != ( $facts['events'][ $key ]['row'] ?? null ) ) {
					throw new RuntimeException( 'movimiento_en_mes_cerrado' );
				}
				unset( $facts['events'][ $key ] );
			} else {
				$db->query( 'DELETE FROM dw_money WHERE event_key=?', [ $key ] );
			}
		}
		$db->query( 'DELETE FROM dw_excluded WHERE order_id=?', [ $id ] );
		if ( $facts['excluded'] ) {
			$db->insert( 'dw_excluded', [ 'order_id' => $id, 'run_id' => $run ] + $facts['excluded'] );
		}
		foreach ( $facts['events'] as $key => $event ) {
			if ( isset( $this->closed[ substr( $event['row']['business_day'], 0, 7 ) ] ) ) {
				throw new RuntimeException( 'evento_tardio_requiere_revision' );
			}
			$db->insert( 'dw_money', $event['row'] + [ 'run_id' => $run ] );
			foreach ( $event['lines'] as $line ) {
				$db->insert( 'dw_line', [ 'event_key' => $key ] + $line );
			}
		}
	}
}
