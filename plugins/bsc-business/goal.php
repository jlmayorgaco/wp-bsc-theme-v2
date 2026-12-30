<?php
/** Private sales goal and contribution panel. Pure calculations in hundredths of COP. */
defined( 'ABSPATH' ) || exit;

final class BSC_Business_Goal {
	public const OPTION = 'bsc_business_goal';
	public const OWNERS = 'bsc_business_goal_owners';
	public const MAX = 100000000000;
	public const ACTIONS = array( 'gap' => 'Cerrar la brecha', 'cost' => 'Completar costos', 'discount' => 'Revisar descuentos' );

	/** @return array{kind:string,amount:int} Amount in whole COP. */
	public static function config( $stored ): array {
		$stored = is_array( $stored ) ? $stored : array();
		$kind = 'week' === ( $stored['kind'] ?? '' ) ? 'week' : 'month';
		$amount = (int) ( $stored['amount'] ?? 0 );
		return array( 'kind' => $kind, 'amount' => $amount > 0 && $amount <= self::MAX ? $amount : 0 );
	}

	/** Validates admin input. Returns null when the amount is not a positive whole number of COP. */
	public static function sanitize( $kind, $amount ): ?array {
		$digits = preg_replace( '/[.\s,]/', '', (string) $amount );
		if ( ! is_string( $digits ) || ! preg_match( '/^[1-9]\d{0,11}$/', $digits ) || (int) $digits > self::MAX ) {
			return null;
		}
		return array( 'kind' => 'week' === $kind ? 'week' : 'month', 'amount' => (int) $digits );
	}

	public static function owners( $stored ): array {
		$stored = is_array( $stored ) ? $stored : array();
		$out = array();
		foreach ( array_keys( self::ACTIONS ) as $key ) {
			$value = is_string( $stored[ $key ] ?? null ) ? trim( $stored[ $key ] ) : '';
			$out[ $key ] = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 80 ) : substr( $value, 0, 80 );
		}
		return $out;
	}

	/**
	 * Calendar period (month, or week starting Monday). Data is complete through yesterday,
	 * so $today is the exclusive cutoff and counts as the first remaining day.
	 */
	public static function period( DateTimeImmutable $today, string $kind ): array {
		$today = $today->setTime( 0, 0 );
		if ( 'week' === $kind ) {
			$from = $today->modify( '-' . ( (int) $today->format( 'N' ) - 1 ) . ' days' );
			$end = $from->modify( '+6 days' );
		} else {
			$from = $today->modify( 'first day of this month' );
			$end = $today->modify( 'last day of this month' );
		}
		$total = $from->diff( $end )->days + 1;
		$elapsed = $from->diff( $today )->days;
		return array(
			'kind' => $kind, 'from' => $from->format( 'Y-m-d' ), 'to' => $end->format( 'Y-m-d' ), 'cutoff' => $today->format( 'Y-m-d' ),
			'days' => $total, 'elapsed' => $elapsed, 'remaining' => $total - $elapsed,
		);
	}

	/** Only Wompi-approved paid orders count. Orders without the flag are ignored, never guessed. */
	public static function select( array $orders, array $period ): array {
		$rows = array();
		foreach ( $orders as $id => $o ) {
			if ( empty( $o['wompi'] ) || $o['date'] < $period['from'] || $o['date'] >= $period['cutoff'] ) {
				continue;
			}
			$rows[ $id ] = $o;
		}
		ksort( $rows );
		return $rows;
	}

	/** One row per order. Contribution is null when any cost is missing. */
	public static function row( int $id, array $o ): array {
		$received = $o['paid'] - $o['returned'];
		$known = null !== $o['margin'] && null !== $o['net'];
		$row = array(
			'id' => $id, 'date' => $o['date'], 'channel' => $o['channel'], 'received' => $received,
			'gross' => null, 'discount' => null, 'product' => null, 'freight' => null, 'fee' => null, 'other' => null,
			'contribution' => null, 'missing' => $o['missing'],
		);
		if ( $known ) {
			$row['discount'] = $o['discount'];
			$row['gross'] = $o['net'] + $o['discount'];
			$row['product'] = $o['cogs'] - $o['recovered'];
			$row['freight'] = $o['freight'];
			$row['fee'] = $o['fee'];
			$row['other'] = $o['packing'] + $o['other'];
			$row['contribution'] = $row['gross'] - $row['discount'] - $row['product'] - $row['freight'] - $row['fee'] - $row['other'];
		}
		return $row;
	}

	public static function summarize( array $orders, array $period, int $goal_cop, bool $complete ): array {
		$rows = array();
		foreach ( self::select( $orders, $period ) as $id => $o ) {
			$rows[] = self::row( (int) $id, $o );
		}
		$goal = $goal_cop * 100;
		$received = array_sum( array_column( $rows, 'received' ) );
		$covered = array_filter( $rows, static fn( $r ) => null !== $r['contribution'] );
		$sum = static fn( string $key ): int => (int) array_sum( array_column( $covered, $key ) );
		$gap = $goal > 0 ? max( 0, $goal - $received ) : null;
		$projection = null;
		if ( $complete && $period['elapsed'] >= 3 ) {
			$projection = intdiv( $received * $period['days'], $period['elapsed'] );
		}
		$out = array(
			'period' => $period, 'goal' => $goal, 'orders' => count( $rows ), 'received' => $received, 'rows' => $rows,
			'progress' => $goal > 0 ? $received / $goal : null,
			'gap' => $gap,
			'per_day' => null !== $gap && $period['remaining'] > 0 ? intdiv( $gap + $period['remaining'] - 1, $period['remaining'] ) : null,
			'projection' => $projection,
			'projection_gap' => null !== $projection && $goal > 0 ? $projection - $goal : null,
			'covered_orders' => count( $covered ), 'missing_orders' => count( $rows ) - count( $covered ),
			'covered_received' => (int) array_sum( array_column( $covered, 'received' ) ),
			'complete' => $complete,
		);
		foreach ( array( 'gross', 'discount', 'product', 'freight', 'fee', 'other', 'contribution' ) as $key ) {
			$out['sum'][ $key ] = $sum( $key );
		}
		return $out;
	}

	/** Three suggestions with stable keys so each keeps its owner. Never invents a cost. */
	public static function actions( array $s, array $owners ): array {
		$cop = static fn( int $cents ): string => '$' . number_format( intdiv( $cents, 100 ), 0, ',', '.' );
		$gap = $s['goal'] <= 0 ? 'Define una meta para medir la brecha.'
			: ( ! $s['gap'] ? 'La meta del periodo ya se alcanzó. Protege el stock de lo más vendido.'
				: 'Faltan ' . $cop( $s['gap'] ) . ( $s['per_day'] ? ', unos ' . $cop( $s['per_day'] ) . ' por día en ' . $s['period']['remaining'] . ' días.' : '.' ) );
		$cost = $s['missing_orders']
			? $s['missing_orders'] . ' de ' . $s['orders'] . ' pedidos están sin costo. Carga costos, guías y comisiones para que cuenten en la contribución.'
			: 'Todos los pedidos del periodo tienen costo. Revisa que las guías y comisiones sigan vigentes.';
		$discount = $s['sum']['gross'] > 0
			? 'Los descuentos son el ' . number_format( 100 * $s['sum']['discount'] / $s['sum']['gross'], 1, ',', '.' ) . ' % del ingreso con costo. Comprueba que los cupones activos mantengan la contribución positiva.'
			: 'Aún no hay ingreso con costo para medir el peso de los descuentos.';
		$out = array();
		foreach ( array( 'gap' => $gap, 'cost' => $cost, 'discount' => $discount ) as $key => $text ) {
			$out[ $key ] = array( 'title' => self::ACTIONS[ $key ], 'text' => $text, 'owner' => $owners[ $key ] ?? '' );
		}
		return $out;
	}

	/** Header row, TOTAL row, then one row per order. TOTAL equals the sum of the rows below it. */
	public static function csv( array $s ): array {
		$cols = array( 'received', 'gross', 'discount', 'product', 'freight', 'fee', 'other', 'contribution' );
		$out = array( array( 'pedido', 'fecha_pago', 'canal', 'cobro_neto', 'ingreso_antes_descuentos', 'descuentos', 'costo_producto', 'flete', 'comision_pasarela', 'otros_costos', 'contribucion', 'estado', 'pendientes' ) );
		$total = array( 'TOTAL', $s['period']['from'] . '/' . $s['period']['cutoff'], '' );
		foreach ( $cols as $key ) {
			$total[] = 'received' === $key ? $s['received'] / 100 : $s['sum'][ $key ] / 100;
		}
		$out[] = array_merge( $total, array( $s['missing_orders'] ? 'parcial' : 'completo', $s['missing_orders'] . ' sin costo' ) );
		foreach ( $s['rows'] as $r ) {
			$line = array( $r['id'], $r['date'], $r['channel'] );
			foreach ( $cols as $key ) {
				$line[] = null === $r[ $key ] ? '' : $r[ $key ] / 100;
			}
			$out[] = array_merge( $line, array( null === $r['contribution'] ? 'sin costo' : 'completo', implode( ', ', $r['missing'] ) ) );
		}
		return $out;
	}
}
