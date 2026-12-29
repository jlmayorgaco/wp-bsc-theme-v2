<?php
/** Shared validation for the admin form, CSV preview and private automated feeds. */
defined( 'ABSPATH' ) || exit;

final class BSC_Business_Inputs {
	public const TYPES = array(
		'cost' => 'Costo por referencia', 'order' => 'Gastos y conciliación por pedido',
		'rule' => 'Tarifa estimada por canal y medio de pago', 'quote' => 'Cotización de importación', 'budget' => 'Presupuesto de compra',
	);
	public const FIELDS = array(
		'cost' => array( 'cost' => 'costo_puesto_bodega_cop' ),
		'order' => array(
			'freight' => 'guia_cop', 'packing' => 'empaque_cop', 'fee' => 'comision_cop', 'other' => 'otros_cop',
			'tax_back' => 'impuesto_devuelto_cop', 'recovered' => 'costo_recuperado_cop', 'verified' => 'cobro_neto_verificado_cop',
		),
		'rule' => array(
			'freight' => 'guia_cop', 'packing' => 'empaque_cop', 'fee' => 'comision_fija_cop',
			'percent' => 'comision_porcentaje', 'other' => 'otros_cop',
		),
		'quote' => array(
			'supplier' => 'proveedor', 'expires' => 'vigente_hasta', 'cost' => 'precio_origen_unitario',
			'fx' => 'cop_por_moneda_origen', 'logistics' => 'importacion_unitaria_cop',
			'price' => 'venta_unitaria_neta_cop', 'variable' => 'gastos_venta_unitarios_cop',
			'lead' => 'dias_entrega', 'review' => 'dias_entre_compras', 'safety' => 'dias_seguridad',
			'minimum' => 'minimo_unidades', 'pack' => 'multiplo_unidades', 'incoming' => 'en_transito',
			'eta' => 'fecha_llegada', 'monthly' => 'demanda_manual_30_dias',
		),
		'budget' => array( 'amount' => 'presupuesto_cop' ),
	);
	private const MONEY = array( 'cost', 'logistics', 'price', 'variable', 'freight', 'packing', 'fee', 'other', 'tax_back', 'recovered', 'verified', 'amount' );

	public static function headers( string $kind ): array {
		return array_merge( array( 'referencia', 'descripcion', 'desde' ), array_values( self::FIELDS[ $kind ] ) );
	}

	public static function format( string $field, $value ): string {
		if ( null === $value ) {
			return '—';
		}
		return in_array( $field, self::MONEY, true ) ? number_format( $value / 100, 2, ',', '.' ) : (string) $value;
	}

	public static function targets( string $kind, array $finance ): array {
		if ( 'budget' === $kind ) {
			return array( 'COP' => 'Presupuesto total' );
		}
		if ( 'rule' === $kind ) {
			return array_combine( $finance['methods'], $finance['methods'] );
		}
		$out = array();
		if ( 'order' === $kind ) {
			foreach ( $finance['orders'] as $id => $o ) {
				$out[ $id ] = $o['method'] . ' · Cobro ' . $o['paid'] / 100 . ' · Devuelto ' . $o['returned'] / 100;
			}
		} else {
			foreach ( array_keys( $finance['items'] + $finance['inventory'] ) as $ref ) {
				$out[ $ref ] = $finance['inventory'][ $ref ]['name'];
			}
		}
		return $out;
	}

	public static function values( string $kind, string $ref, array $finance, array $book, string $today ): array {
		$history = $book[ $kind ][ $ref ] ?? array();
		$date = 'order' === $kind ? $finance['orders'][ $ref ]['date'] : $today;
		$r = BSC_Business_Ledger::at( $history, $date );
		if ( 'order' === $kind && $r && $r['refund_at_entry'] !== $finance['orders'][ $ref ]['returned'] ) {
			unset( $r['tax_back'], $r['recovered'], $r['verified'] );
		}
		$out = array( 'date' => $r['date'] ?? ( in_array( $kind, array( 'cost', 'rule' ), true ) ? '' : $date ) );
		foreach ( self::FIELDS[ $kind ] as $key => $_ ) {
			$v = $r[ $key ] ?? '';
			$out[ $key ] = '' !== $v && in_array( $key, self::MONEY, true ) ? number_format( $v / 100, 2, '.', '' ) : (string) $v;
		}
		return $out;
	}

	private static function date( string $s, string $label ): string {
		$d = DateTimeImmutable::createFromFormat( '!Y-m-d', $s );
		if ( ! $d || $d->format( 'Y-m-d' ) !== $s || $s < '2000-01-01' ) {
			throw new InvalidArgumentException( $label . ' requiere una fecha AAAA-MM-DD.' );
		}
		return $s;
	}

	private static function number( string $text, int $decimals, float $min, float $max, string $label ): float {
		$pattern = $decimals ? '/^[0-9]+(?:[.,][0-9]{1,' . $decimals . '})?$/D' : '/^[0-9]+$/D';
		$value = (float) str_replace( ',', '.', $text );
		if ( ! preg_match( $pattern, $text ) || $value < $min || $value > $max ) {
			throw new InvalidArgumentException( $label . ' debe estar entre ' . $min . ' y ' . $max . ' sin separadores de miles.' );
		}
		return $value;
	}

	private static function parse( string $kind, string $ref, array $fields, array $finance, string $today ): array {
		$date = self::date( $fields['date'], 'Desde' );
		if ( $date > $today || ( 'order' === $kind && $finance['orders'][ $ref ]['date'] !== $date ) ) {
			throw new InvalidArgumentException( 'Fecha futura o distinta de la de pago.' );
		}
		$data = array();
		foreach ( self::FIELDS[ $kind ] as $key => $label ) {
			$s = $fields[ $key ];
			if ( '' === $s && ( 'order' === $kind || in_array( $key, array( 'monthly', 'eta' ), true ) ) ) {
				$data[ $key ] = null;
			} elseif ( 'supplier' === $key ) {
				if ( '' === $s || strlen( $s ) > 100 || preg_match( '/^[=+@-]|[\x00-\x1f<>]/', $s ) ) {
					throw new InvalidArgumentException( 'Revisa el nombre del proveedor.' );
				}
				$data[ $key ] = $s;
			} elseif ( in_array( $key, array( 'expires', 'eta' ), true ) ) {
				$data[ $key ] = self::date( $s, $label );
			} elseif ( in_array( $key, self::MONEY, true ) ) {
				$min = in_array( $key, array( 'cost', 'price' ), true ) ? 0.01 : 0;
				$data[ $key ] = (int) round( 100 * self::number( $s, 2, $min, 'amount' === $key ? 100000000000 : 1000000000, $label ) );
			} elseif ( 'fx' === $key ) {
				$data[ $key ] = self::number( $s, 6, 0.000001, 100000, $label );
			} elseif ( 'percent' === $key ) {
				$data[ $key ] = self::number( $s, 4, 0, 100, $label );
			} else {
				$min = in_array( $key, array( 'review', 'minimum', 'pack' ), true ) ? 1 : 0;
				$max = in_array( $key, array( 'lead', 'review', 'safety' ), true ) ? 365 : 100000;
				$data[ $key ] = (int) self::number( $s, 0, $min, $max, $label );
			}
		}
		if ( 'order' === $kind ) {
			$o = $finance['orders'][ $ref ];
			$data['refund_at_entry'] = $o['returned'];
			if ( $data['tax_back'] > min( $o['returned'], $o['tax'] ) || ( ! $o['returned'] && $data['recovered'] ) ||
				( null !== $o['cogs'] && $data['recovered'] > $o['cogs'] ) ) {
				throw new InvalidArgumentException( 'El ajuste de devolución excede el impuesto o costo original.' );
			}
		}
		if ( 'quote' === $kind ) {
			if ( $data['expires'] < $date || (bool) $data['incoming'] !== (bool) $data['eta'] ) {
				throw new InvalidArgumentException( 'Revisa vigencia, unidades en tránsito y fecha de llegada.' );
			}
			if ( $data['cost'] * $data['fx'] + $data['logistics'] > 100000000000 ) {
				throw new InvalidArgumentException( 'El costo unitario convertido excede el límite.' );
			}
		}
		return compact( 'kind', 'ref', 'date', 'data' );
	}

	public static function changes( string $kind, iterable $rows, array $finance, array $book, string $today ): array {
		$targets = self::targets( $kind, $finance );
		$seen = array();
		$out = array();
		foreach ( $rows as $index => $row ) {
			if ( ! is_array( $row ) || array_filter( $row, 'is_array' ) ) {
				throw new InvalidArgumentException( 'Fila no válida.' );
			}
			$row = array_map( 'trim', $row );
			if ( ! array_filter( $row, 'strlen' ) ) {
				continue;
			}
			try {
				if ( count( $row ) !== count( self::headers( $kind ) ) ) {
					throw new InvalidArgumentException( 'Número de columnas incorrecto.' );
				}
				$ref = $row[0];
				if ( ! isset( $targets[ $ref ] ) ) {
					throw new InvalidArgumentException( 'Referencia desconocida en el corte actual.' );
				}
				if ( ! array_filter( array_slice( $row, 3 ), 'strlen' ) ) {
					continue;
				}
				$fields = array_combine( array_merge( array( 'date' ), array_keys( self::FIELDS[ $kind ] ) ), array_slice( $row, 2 ) );
				$change = self::parse( $kind, $ref, $fields, $finance, $today );
				$date = $change['date'];
				if ( isset( $seen[ $ref ][ $date ] ) ) {
					throw new InvalidArgumentException( 'Referencia y fecha duplicadas.' );
				}
				$seen[ $ref ][ $date ] = true;
				$before = $book[ $kind ][ $ref ][ $date ] ?? null;
				// A cost CSV does not contain the original invoice breakdown. Preserve it on reimport.
				if ( $before && 'cost' === $kind && $before['cost'] === $change['data']['cost'] ) {
					continue;
				}
				if ( null === $before || wp_json_encode( $before ) !== wp_json_encode( $change['data'] ) ) {
					$out[] = $change;
				}
			} catch ( InvalidArgumentException $e ) {
				throw new InvalidArgumentException( 'Fila ' . ( $index + 2 ) . '. ' . $e->getMessage() );
			}
		}
		return $out;
	}

	/** One closed invoice, one currency. Round only the final unit cost, disclosing the residual. */
	public static function invoice( array $form, array $finance, array $book, string $today ): array {
		$code = trim( $form['code'] ?? '' );
		$currency = strtoupper( trim( $form['currency'] ?? '' ) );
		$basis = $form['basis'] ?? '';
		if ( ! preg_match( '/^[\pL0-9][\pL0-9 ._\/-]{0,79}$/uD', $code ) || ! preg_match( '/^[A-Z]{3}$/D', $currency ) ||
			! in_array( $basis, array( 'units', 'value' ), true ) ) {
			throw new InvalidArgumentException( 'Revisa el código de la factura, la moneda de tres letras y el reparto.' );
		}
		$fx = self::number( $form['fx'] ?? '', 6, 0.000001, 100000, 'La tasa' );
		if ( 'COP' === $currency && 1.0 !== $fx ) {
			throw new InvalidArgumentException( 'Usa tasa 1 si la mercancía ya está en COP.' );
		}
		$subtotal = (int) round( 100 * self::number( $form['subtotal'] ?? '', 2, 0.01, 100000000000, 'El subtotal' ) );
		$shared = (int) round( 100 * self::number( $form['shared'] ?? '', 2, 0, 100000000000, 'Los gastos comunes' ) );
		$lines = array();
		$total = 0;
		$units = 0;
		foreach ( preg_split( '/\R/', $form['lines'] ?? '' ) as $i => $text ) {
			if ( '' === trim( $text ) ) {
				continue;
			}
			$parts = array_map( 'trim', preg_split( '/[;\t]/', $text ) );
			$label = 'Línea ' . ( $i + 1 ) . ' de la factura';
			$ref = $parts[0];
			if ( count( $parts ) !== 3 || ! isset( $finance['inventory'][ $ref ] ) || isset( $lines[ $ref ] ) ) {
				throw new InvalidArgumentException( $label . ' incorrecta. Usa tres columnas y una sola línea por referencia del catálogo.' );
			}
			$qty = (int) self::number( $parts[1], 0, 1, 100000, $label . ' · unidades' );
			$amount = (int) round( 100 * self::number( $parts[2], 2, 0.01, 100000000000, $label . ' · importe' ) );
			$lines[ $ref ] = compact( 'qty', 'amount' );
			$total += $amount;
			$units += $qty;
		}
		if ( $subtotal !== $total ) {
			throw new InvalidArgumentException( 'Las líneas suman ' . self::format( 'cost', $total ) . ' ' . $currency . '. Revisa el subtotal de mercancía antes de repartir los gastos.' );
		}
		$landed = (int) round( $subtotal * $fx ) + $shared;
		$allocated = 0;
		$common = compact( 'code', 'currency', 'basis', 'fx', 'subtotal', 'shared', 'units' );
		$changes = array();
		$rows = array();
		foreach ( $lines as $ref => $line ) {
			$weight = 'units' === $basis ? $line['qty'] / $units : $line['amount'] / $subtotal;
			$unit = (int) round( ( $line['amount'] * $fx + $shared * $weight ) / $line['qty'] );
			$allocated += $unit * $line['qty'];
			$rows[] = array( $ref, '', $form['date'] ?? '', number_format( $unit / 100, 2, '.', '' ) );
		}
		foreach ( self::changes( 'cost', $rows, $finance, array(), $today ) as $change ) {
			$ref = $change['ref'];
			$change['data']['invoice'] = $common + $lines[ $ref ];
			$previous = $book['cost'][ $ref ][ $change['date'] ] ?? null;
			if ( wp_json_encode( $previous ) !== wp_json_encode( $change['data'] ) ) {
				$changes[] = $change;
			}
		}
		return array( 'changes' => $changes, 'invoice' => $common + array( 'landed' => $landed, 'difference' => $allocated - $landed ) );
	}

	public static function csv( $handle, string $kind ): iterable {
		$header = fgets( $handle );
		$header = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header );
		$sep = str_contains( $header, ';' ) ? ';' : ',';
		if ( str_getcsv( trim( $header ), $sep, '"', '' ) !== self::headers( $kind ) ) {
			throw new InvalidArgumentException( 'Encabezado incorrecto. Usa la plantilla de la sección elegida.' );
		}
		$n = 0;
		while ( false !== ( $row = fgetcsv( $handle, 0, $sep, '"', '' ) ) ) {
			if ( ++$n > 10000 || ! preg_match( '//u', implode( '', $row ) ) ) {
				throw new InvalidArgumentException( 'Se admiten hasta 10.000 filas en UTF-8.' );
			}
			yield $row;
		}
		if ( ! feof( $handle ) ) {
			throw new InvalidArgumentException( 'No se pudo leer el archivo completo.' );
		}
	}
}
