<?php
declare(strict_types=1);
namespace BSC\Warehouse;

use PDO;
use RuntimeException;

final class Publisher {
	public function __construct( private Database $db ) {}

	/** Aggregate lines before joining money. Erased orders retain only accounting totals. */
	public static function facts(): string {
		$metrics = implode( ',', array_keys( Contract::METRICS ) );
		return "SELECT m.business_day,m.method,$metrics,
			IF(m.kind='deposit' OR (l.event_key IS NOT NULL AND l.incomplete=0), m.net+m.shipping-COALESCE(l.expenses,0), NULL) margin,
			IF(m.kind<>'deposit' AND (l.event_key IS NULL OR l.incomplete>0),1,0) missing
			FROM dw_money m LEFT JOIN (
				SELECT event_key, SUM(unit_cost*qty+expense-recovered) expenses,
				SUM(unit_cost IS NULL OR expense IS NULL OR recovered IS NULL) incomplete
				FROM dw_line GROUP BY event_key
			) l ON l.event_key=m.event_key";
	}

	public function publish( string $through ): array {
		Inputs::date( $through );
		$db = $this->db;
		return $db->exclusive( function () use ( $db, $through ) {
			$range = $this->coverage();
			$start = Contract::day( strtotime( $range['since_utc'] . ' UTC' ) );
			$last = Contract::day( strtotime( $range['until_utc'] . ' UTC' ) - 86400 );
			$prior = $db->query( 'SELECT through_day FROM dw_publication WHERE id=1' )->fetchColumn();
			if ( $through > $last || $through < $start || $through >= Contract::day( time() ) || ( $prior && $through < $prior ) ) {
				throw new RuntimeException( 'cobertura_incompleta' );
			}
			$db->query( "INSERT INTO dw_runs(job,started,state) VALUES('publish',UTC_TIMESTAMP(),'running')" );
			$run = (int) $db->pdo->lastInsertId();
			try {
				return $db->transaction( function () use ( $db, $run, $start, $through ) {
					$db->query( 'DELETE FROM dw_daily' );
					$names = array_keys( Contract::METRICS );
					$sums = implode( ',', array_map( static fn( $k ) => "SUM(m.$k)", $names ) );
					$facts = self::facts();
					$db->query(
						'INSERT INTO dw_daily(business_day,' . implode( ',', $names ) . ",margin,missing,run_id)
						 SELECT m.business_day,$sums,
						 IF(SUM(m.missing)+SUM(m.issues)=0,SUM(m.margin),NULL),
						 SUM(m.missing),? FROM ($facts UNION ALL SELECT * FROM dw_archive) m
						 WHERE m.business_day BETWEEN ? AND ? GROUP BY m.business_day",
						[ $run, $start, $through ]
					);
					$bad = $db->query(
						"SELECT COUNT(*) FROM dw_money m LEFT JOIN (
						 SELECT event_key,SUM(net) amount,SUM(IF(workshop>0,net,0)) tickets FROM dw_line GROUP BY event_key
						 ) l ON m.event_key=l.event_key WHERE m.net<>COALESCE(l.amount,0) OR m.workshops<>COALESCE(l.tickets,0)
						 OR m.net<>m.workshops+m.products OR m.cash<>m.net+m.shipping+m.tax+m.fees+m.advances+m.unassigned"
					)->fetchColumn();
					if ( $bad ) {
						throw new RuntimeException( 'descuadre_de_lineas' );
					}
					$issues = (int) $db->query( 'SELECT SUM(issues) FROM dw_daily' )->fetchColumn();
					$pending = $this->pending( $start, $through );
					$issues += $pending;
					$days = (int) $db->query( 'SELECT COUNT(*) FROM dw_daily' )->fetchColumn();
					if ( !$days && $db->query( 'SELECT 1 FROM dw_publication' )->fetchColumn() ) {
						throw new RuntimeException( 'corte_vacio' );
					}
					$db->query( 'DELETE FROM dw_publication' );
					$db->query( 'INSERT INTO dw_publication VALUES(1,?,UTC_TIMESTAMP(),?,?,?,?)',
						[ $run, Contract::VERSION, $start, $through, $issues ] );
					$db->query( "UPDATE dw_runs SET state='ok',finished=UTC_TIMESTAMP(),seen=?,skipped=? WHERE id=?", [ $days, $issues, $run ] );
					return compact( 'run', 'start', 'through', 'days', 'issues' );
				} );
			} catch ( \Throwable $e ) {
				$db->query( "UPDATE dw_runs SET state='failed',finished=UTC_TIMESTAMP(),reason=? WHERE id=?",
					[ Health::code( $e, 'publication_failed' ), $run ] );
				throw $e;
			}
		} );
	}

	private function coverage(): array {
		if ( $this->db->query( "SELECT 1 FROM dw_runs WHERE job='inputs' AND state='pending' LIMIT 1" )->fetchColumn() ) {
			throw new RuntimeException( 'reconstruir_tras_importacion' );
		}
		$range = $this->db->query( "SELECT c.* FROM dw_cursor c JOIN dw_cursor p ON p.job='orders' AND p.complete=1
			JOIN dw_runs r ON r.id=p.run_id AND r.state='ok' WHERE c.job='coverage'" )->fetch( PDO::FETCH_ASSOC );
		if ( !$range ) {
			throw new RuntimeException( 'carga_incompleta' );
		}
		return $range;
	}

	private function pending( string $start, string $end ): int {
		$excluded = (int) $this->db->query(
			"SELECT COUNT(*) FROM dw_excluded WHERE reason IN ('bank_conflict','unverified') AND business_day BETWEEN ? AND ?",
			[ $start, $end ]
		)->fetchColumn();
		// An unmatched transfer may have no corresponding order in Woo at all.
		$unmatched = $this->db->query(
			"SELECT COUNT(*) FROM dw_bank b LEFT JOIN dw_money m ON m.event_key=CONCAT(b.order_id,':',b.part)
			 AND m.method='transferencia' AND m.cash=b.amount
			 LEFT JOIN dw_excluded e ON e.order_id=b.order_id AND e.reason IN ('bank_conflict','unverified')
			 AND e.business_day BETWEEN ? AND ?
			 WHERE m.event_key IS NULL AND e.order_id IS NULL AND
			 DATE(DATE_SUB(b.paid_utc,INTERVAL 5 HOUR)) BETWEEN ? AND ?", [ $start, $end, $start, $end ]
		)->fetchColumn();
		return $excluded + (int) $unmatched;
	}

	/** Net bank/treasury totals, in cents per tender. Omit zero recognition rows on prepaid orders. */
	public function reconcile( string $month, ?array $external = null, bool $close = false ): array {
		$start = Inputs::date( $month . '-01' );
		$end = ( new \DateTimeImmutable( $start ) )->format( 'Y-m-t' );
		$db = $this->db;
		return $db->exclusive( function () use ( $db, $start, $end, $month, $external, $close ) {
			$range = $this->coverage();
			$rows = $db->query(
				'SELECT method,SUM(cash) amount FROM (SELECT method,cash,business_day FROM dw_money UNION ALL
				 SELECT method,cash,business_day FROM dw_archive) x WHERE business_day BETWEEN ? AND ? GROUP BY method HAVING SUM(cash)<>0 ORDER BY method',
				[ $start, $end ]
			)->fetchAll( PDO::FETCH_KEY_PAIR );
			$cash = array_map( 'intval', $rows );
			$report = Report::month( $db, $month );
			$excluded = $db->query( 'SELECT reason,currency,COUNT(*) records,SUM(amount) amount FROM dw_excluded WHERE business_day BETWEEN ? AND ? GROUP BY reason,currency',
				[ $start, $end ] )->fetchAll( PDO::FETCH_ASSOC );
			if ( $external ) {
				ksort( $external );
			}
			$pending = $this->pending( $start, $end );
			$canClose = $report && $report['from_day'] <= $start && $report['through_day'] >= $end
				&& !$report['issues'] && !$pending && (int) $report['cash'] === array_sum( $cash )
				&& $cash === $external && $cash && !isset( $cash['unknown'] )
				&& !$db->query( "SELECT 1 FROM dw_runs WHERE job='orders' AND id>? LIMIT 1", [ $report['run_id'] ] )->fetchColumn();
			if ( $close ) {
				if ( !$canClose ) {
					throw new RuntimeException( 'cierre_no_conciliado' );
				}
				$db->query( 'INSERT INTO dw_closed VALUES(?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE month_key=month_key', [ $month, $report['run_id'] ] );
			}
			// DW-08. Whether the month was loaded at all, apart from whether it had anything.
			$records = (bool) $db->query( 'SELECT 1 FROM dw_money WHERE business_day BETWEEN ? AND ?
				UNION ALL SELECT 1 FROM dw_archive WHERE business_day BETWEEN ? AND ?
				UNION ALL SELECT 1 FROM dw_excluded WHERE business_day BETWEEN ? AND ? LIMIT 1',
				[ $start, $end, $start, $end, $start, $end ] )->fetchColumn();
			$period = Report::period( $start, $end, Contract::day( strtotime( $range['since_utc'] . ' UTC' ) ),
				Contract::day( strtotime( $range['until_utc'] . ' UTC' ) - 86400 ), $records );
			return compact( 'month', 'period', 'report', 'cash', 'excluded', 'pending', 'canClose', 'close' );
		} );
	}
}
