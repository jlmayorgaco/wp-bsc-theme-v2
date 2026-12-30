<?php
declare(strict_types=1);
namespace BSC\Warehouse;

use InvalidArgumentException;
use PDO;

/** Private, exact CSV contracts. No free text, payer names or proof images in the database. */
final class Inputs {
	public const HEADERS = [
		'bank' => 'reference,order_id,part,amount_cop,paid_utc',
		'cost' => 'sku,valid_from,batch,unit_cost_cop',
		'adjustment' => 'event_key,freight_cop,packing_cop,commission_cop,service_cop,workshop_cost_cop,recovered_cop',
	];

	public static function date( string $v, string $format = 'Y-m-d' ): string {
		$d = \DateTimeImmutable::createFromFormat( '!' . $format, $v, new \DateTimeZone( 'UTC' ) );
		if ( !$d || $d->format( $format ) !== $v || $v < '2000-01-01' ) {
			throw new InvalidArgumentException( 'fecha_invalida' );
		}
		return $v;
	}

	private static function amount( string $v ): int {
		if ( !preg_match( '/^\d{1,12}(?:\.\d{1,2})?$/D', $v ) ) {
			throw new InvalidArgumentException( 'importe_invalido' );
		}
		return Contract::cents( $v );
	}

	private static function row( string $kind, array $v ): array {
		if ( 'bank' === $kind ) {
			[ $ref, $id, $part, $amount, $time ] = $v;
			if ( !preg_match( '/^[a-z0-9_-]{3,100}$/iD', $ref ) || !preg_match( '/^[1-9]\d{0,16}$/D', $id )
				|| !preg_match( '/^(sale|final|regular|item-[1-9]\d*)$/D', $part ) || !self::amount( $amount ) ) {
				throw new InvalidArgumentException( 'abono_invalido' );
			}
			return [
				'reference' => hash( 'sha256', strtoupper( $ref ) ), 'order_id' => (int) $id, 'part' => $part,
				'amount' => self::amount( $amount ), 'paid_utc' => self::date( $time, 'Y-m-d H:i:s' ),
			];
		}
		if ( 'cost' === $kind ) {
			[ $sku, $date, $batch, $cost ] = $v;
			if ( !preg_match( '/^P\d+(?:-V\d+|-B[a-z0-9_-]+)?$/D', $sku ) || !preg_match( '/^[a-z0-9_-]{1,64}$/iD', $batch ) ) {
				throw new InvalidArgumentException( 'lote_invalido' );
			}
			return [ 'sku' => $sku, 'valid_from' => self::date( $date ), 'batch' => $batch, 'unit_cost' => self::amount( $cost ) ];
		}
		$key = array_shift( $v );
		if ( !preg_match( '/^[1-9]\d*:(sale|refund-\d+)$/D', $key ) ) {
			throw new InvalidArgumentException( 'movimiento_invalido' );
		}
		return [ 'event_key' => $key ] + array_combine(
			[ 'freight', 'packing', 'commission', 'service', 'workshop_cost', 'recovered' ],
			array_map( [ self::class, 'amount' ], $v )
		);
	}

	/** Corrections must be explicit. A reference cannot migrate to another order or installment. */
	public static function import( Database $db, string $kind, $stream, bool $apply, bool $correct = false ): int {
		if ( !isset( self::HEADERS[ $kind ] ) || trim( (string) fgets( $stream ) ) !== self::HEADERS[ $kind ] ) {
			throw new InvalidArgumentException( 'encabezado_invalido' );
		}
		return $db->exclusive( static function () use ( $db, $kind, $stream, $apply, $correct ) {
			if ( $apply && $db->query( "SELECT 1 FROM dw_cursor WHERE job='orders' AND complete=0" )->fetchColumn() ) {
				throw new \RuntimeException( 'reanudar_lote_pendiente' );
			}
			$db->pdo->beginTransaction();
			try {
				$n = 0;
				$changed = 0;
				$keys = [ 'bank' => [ 'order_id', 'part' ], 'cost' => [ 'sku', 'valid_from' ], 'adjustment' => [ 'event_key' ] ][ $kind ];
				$where = implode( '=? AND ', $keys ) . '=?';
				while ( false !== ( $values = fgetcsv( $stream, 0, ',', '"', '' ) ) ) {
					if ( ++$n > 10000 || count( $values ) !== count( explode( ',', self::HEADERS[ $kind ] ) ) ) {
						throw new InvalidArgumentException( 'csv_invalido' );
					}
					$row = self::row( $kind, array_map( 'trim', $values ) );
					if ( 'cost' !== $kind && Privacy::blocked( $db, (int) ( $row['order_id'] ?? $row['event_key'] ) ) ) {
						throw new InvalidArgumentException( 'registro_retirado' );
					}
					$params = array_map( static fn( $k ) => $row[ $k ], $keys );
					$old = $db->query( "SELECT * FROM dw_$kind WHERE $where", $params )->fetch( PDO::FETCH_ASSOC );
					if ( $old == $row ) {
						continue;
					}
					if ( $old ) {
						if ( !$correct || ( 'bank' === $kind && $old['reference'] !== $row['reference'] ) ) {
							throw new InvalidArgumentException( 'conflicto_de_version' );
						}
						$db->query( "DELETE FROM dw_$kind WHERE $where", $params );
					}
					$db->insert( 'dw_' . $kind, $row );
					++$changed;
				}
				if ( !feof( $stream ) || !$n ) {
					throw new InvalidArgumentException( 'lectura_incompleta' );
				}
				if ( $apply ) {
					// A CSV may affect orders that have not changed in WooCommerce.
					if ( $changed && $db->query( "SELECT 1 FROM dw_cursor WHERE job='coverage'" )->fetchColumn() ) {
						$db->query( "INSERT INTO dw_runs(job,started,state,seen) VALUES('inputs',UTC_TIMESTAMP(),'pending',?)", [ $changed ] );
					}
					$db->pdo->commit();
				} else {
					$db->pdo->rollBack();
				}
				return $n;
			} catch ( \Throwable $e ) {
				if ( $db->pdo->inTransaction() ) {
					$db->pdo->rollBack();
				}
				throw $e;
			}
		} );
	}
}
