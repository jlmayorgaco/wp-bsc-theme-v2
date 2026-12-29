<?php
/** DW-01. Importes enteros en centésimas de COP. Sin datos de identidad. */
declare(strict_types=1);

namespace BSC\Warehouse;

final class Contract {
	public const VERSION = 1;
	public const ZONE = 'America/Bogota';
	public const METRICS = [
		'products' => 'Productos netos',
		'workshops' => 'Entradas netas',
		'net' => 'Venta comercial neta',
		'shipping' => 'Flete cobrado',
		'tax' => 'Impuestos',
		'fees' => 'Cargos',
		'advances' => 'Variación de anticipos',
		'unassigned' => 'Por asignar',
		'cash' => 'Caja neta',
		'orders' => 'Pedidos reconocidos',
		'baskets' => 'Cestas de producto',
		'seats' => 'Plazas netas',
		'issues' => 'Pendientes',
	];

	public static function cents( $value ): int {
		$text = (string) $value;
		if ( ! preg_match( '/^(-?)(\d{1,13})(?:\.(\d+))?$/D', $text, $m ) ) {
			throw new \InvalidArgumentException( 'importe_invalido' );
		}
		$fraction = str_pad( $m[3] ?? '', 3, '0' );
		$n = (int) $m[2] * 100 + (int) substr( $fraction, 0, 2 ) + (int) ( $fraction[2] >= '5' );
		return '-' === $m[1] ? -$n : $n;
	}

	public static function day( int $timestamp ): string {
		return ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( new \DateTimeZone( self::ZONE ) )->format( 'Y-m-d' );
	}

	/** One recognition, refund or cash-only installment. Line amounts already include discounts. */
	public static function movement( string $kind, int $cash, array $lines, int $shipping = 0, int $tax = 0, int $fees = 0, int $advance = 0 ): array {
		if ( ! in_array( $kind, [ 'sale', 'refund', 'deposit' ], true )
			|| ( 'deposit' === $kind && ( $lines || $cash !== $advance ) )
			|| ( 'refund' === $kind ? $cash >= 0 : $cash < 0 ) ) {
			throw new \InvalidArgumentException( 'movimiento_invalido' );
		}
		$row = array_fill_keys( array_keys( self::METRICS ), 0 );
		foreach ( $lines as $line ) {
			$column = $line['workshop'] ? 'workshops' : 'products';
			$row[ $column ] += $line['net'];
			if ( $line['workshop'] ) {
				$row['seats'] += $line['qty'];
			} elseif ( 'sale' === $kind ) {
				$row['baskets'] = 1;
			}
		}
		$row['orders'] = (int) ( 'sale' === $kind );
		$row['net'] = $row['products'] + $row['workshops'];
		$row['shipping'] = $shipping;
		$row['tax'] = $tax;
		$row['fees'] = $fees;
		$row['advances'] = $advance;
		$row['cash'] = $cash;
		$row['unassigned'] = $cash - $row['net'] - $shipping - $tax - $fees - $advance;
		$row['issues'] = (int) ( 0 !== $row['unassigned'] );
		return $row;
	}

	public static function verify( array $row ): void {
		if ( $row['products'] + $row['workshops'] !== $row['net']
			|| $row['cash'] !== $row['net'] + $row['shipping'] + $row['tax'] + $row['fees'] + $row['advances'] + $row['unassigned'] ) {
			throw new \RuntimeException( 'descuadre' );
		}
	}
}
