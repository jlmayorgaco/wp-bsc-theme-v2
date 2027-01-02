<?php
declare(strict_types=1);
namespace BSC\Warehouse;

use DateTimeImmutable;
use PDO;
use RuntimeException;

/**
 * DW-06. Contrast warehouse costs with figures taken from independent supports. Read-only, to the cent.
 * An unknown cost lowers coverage and leaves the contribution NULL; it is never read as zero.
 */
final class CostControl {
	/** Totals per movement: goods bought, expenses paid, value recovered and resulting contribution. */
	public const HEADER = 'event_key,goods_cop,expenses_cop,recovered_cop,contribution_cop';
	private const FIELDS = [ 'goods', 'expenses', 'recovered', 'contribution' ];

	private static function read( $stream ): array {
		if ( trim( (string) fgets( $stream ) ) !== self::HEADER ) {
			throw new RuntimeException( 'encabezado_invalido' );
		}
		$supports = [];
		while ( false !== ( $values = fgetcsv( $stream, 0, ',', '"', '' ) ) ) {
			if ( count( $supports ) >= 1000 || 5 !== count( $values ) ) {
				throw new RuntimeException( 'csv_invalido' );
			}
			$values = array_map( 'trim', $values );
			$key = array_shift( $values );
			if ( !preg_match( '/^[1-9]\d{0,16}:(sale|refund-\d{1,17})$/D', $key ) || isset( $supports[ $key ] ) ) {
				throw new RuntimeException( 'movimiento_invalido' );
			}
			foreach ( self::FIELDS as $i => $field ) {
				// Only the contribution of a movement may be negative.
				if ( !preg_match( 3 === $i ? '/^-?\d{1,12}(\.\d{1,2})?$/D' : '/^\d{1,12}(\.\d{1,2})?$/D', $values[ $i ] ) ) {
					throw new RuntimeException( 'importe_invalido' );
				}
				$supports[ $key ][ $field ] = Contract::cents( $values[ $i ] );
			}
		}
		if ( !feof( $stream ) || !$supports ) {
			throw new RuntimeException( 'lectura_incompleta' );
		}
		return $supports;
	}

	/** Same contribution formula as the published cut, restricted to one movement or one month. */
	private static function facts( Database $db, string $where, array $args ): array {
		return $db->query( Publisher::facts() . ' WHERE ' . $where, $args )->fetchAll( PDO::FETCH_ASSOC );
	}

	/** All amounts in the result are cents of COP. */
	public static function check( Database $db, $stream, string $month = '' ): array {
		$supports = self::read( $stream );
		$start = '' === $month ? null : Inputs::date( $month . '-01' );
		return $db->exclusive( static function () use ( $db, $supports, $month, $start ) {
			$operations = [];
			$count = [ 'cuadra' => 0, 'difiere' => 0, 'sin_costo' => 0, 'sin_movimiento' => 0, 'retirado' => 0 ];
			foreach ( $supports as $key => $support ) {
				$id = (int) $key;
				$fact = self::facts( $db, "m.event_key=? AND m.kind<>'deposit'", [ $key ] )[0] ?? null;
				$row = [ 'event_key' => $key, 'contribution' => null, 'difference' => null ];
				if ( Privacy::blocked( $db, $id ) ) {
					$row['status'] = 'retirado';
				} elseif ( !$fact ) {
					$row['status'] = 'sin_movimiento';
				} elseif ( $fact['missing'] ) {
					$row['status'] = 'sin_costo';
				} else {
					$sums = $db->query( 'SELECT SUM(unit_cost*qty) goods,SUM(expense) expenses,SUM(recovered) recovered
						FROM dw_line WHERE event_key=?', [ $key ] )->fetch( PDO::FETCH_ASSOC );
					$actual = array_map( 'intval', $sums ) + [ 'contribution' => (int) $fact['margin'] ];
					$difference = [];
					foreach ( self::FIELDS as $field ) {
						if ( $actual[ $field ] !== $support[ $field ] ) {
							$difference[ $field ] = $actual[ $field ] - $support[ $field ];
						}
					}
					$row['contribution'] = $actual['contribution'];
					$row['difference'] = $difference ?: null;
					$row['status'] = $difference ? 'difiere' : 'cuadra';
				}
				++$count[ $row['status'] ];
				$operations[] = $row;
			}
			$report = [
				'ok' => $count['cuadra'] === count( $supports ),
				'checked' => count( $supports ),
				'result' => $count,
				'coverage' => [ 'complete' => $count['cuadra'] + $count['difiere'], 'total' => count( $supports ) ],
				'operations' => $operations,
			];
			if ( $start ) {
				$end = ( new DateTimeImmutable( $start ) )->format( 'Y-m-t' );
				$facts = self::facts( $db, "m.business_day BETWEEN ? AND ? AND m.kind<>'deposit'", [ $start, $end ] );
				$missing = (int) array_sum( array_column( $facts, 'missing' ) );
				$report['month'] = [
					'month' => $month,
					'movements' => count( $facts ),
					'complete' => count( $facts ) - $missing,
					// No movements is not a zero contribution either.
					'contribution' => !$facts || $missing ? null : (int) array_sum( array_column( $facts, 'margin' ) ),
					// Erased orders keep only daily totals, outside this per-movement coverage.
					'archived_detail_excluded' => (bool) $db->query( 'SELECT 1 FROM dw_archive WHERE business_day BETWEEN ? AND ? LIMIT 1',
						[ $start, $end ] )->fetchColumn(),
				];
			}
			return $report;
		} );
	}
}
