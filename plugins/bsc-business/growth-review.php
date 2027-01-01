<?php
/**
 * OPS-03: review sheet from explicit aggregates in whole COP. No network, database or WordPress.
 * It never recommends: decision, figure, owner and date stay blank for Direction.
 * CLI only and never loaded by the site, so the guard is the SAPI instead of ABSPATH.
 *
 * Use: php plugins/bsc-business/growth-review.php --template
 *      php plugins/bsc-business/growth-review.php --input ARCHIVO.json [--json]
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

const BSC_GROWTH_STEPS = array( 5000000, 10000000, 15000000, 20000000 );
const BSC_GROWTH_OPTIONAL = array( 'workshop_seats_offered', 'workshop_seats_sold', 'cost_of_goods_cop', 'average_inventory_cop', 'working_capital_cop', 'team_cost_cop' );

function bsc_growth_template(): array {
	return array(
		'type'              => 'monthly',
		'from'              => 'AAAA-MM-01',
		'to'                => 'AAAA-MM-DD',
		'step_cop'          => null,
		'channels_complete' => false,
		'channels'          => array(
			'web'      => array( 'sales_cop' => null, 'returned_cop' => null, 'contribution_cop' => null ),
			'showroom' => array( 'sales_cop' => null, 'returned_cop' => null, 'contribution_cop' => null ),
		),
	) + array_fill_keys( BSC_GROWTH_OPTIONAL, null );
}

/** Null means unknown and stays unknown; a wrong type is an error, never a zero. */
function bsc_growth_int( array $row, string $key, bool $signed = false ): ?int {
	$value = $row[ $key ] ?? null;
	if ( null !== $value && ( ! is_int( $value ) || ( ! $signed && $value < 0 ) ) ) {
		throw new InvalidArgumentException( $key );
	}
	return $value;
}

function bsc_growth_date( $value, string $key ): DateTimeImmutable {
	$date = is_string( $value ) ? DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) ) : false;
	if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
		throw new InvalidArgumentException( $key );
	}
	return $date;
}

/** A total exists only when every part is known. */
function bsc_growth_sum( array $values, bool $complete ): ?int {
	return $complete && $values && ! in_array( null, $values, true ) ? array_sum( $values ) : null;
}

function bsc_growth_review( array $in ): array {
	$type = $in['type'] ?? null;
	if ( 'weekly' !== $type && 'monthly' !== $type ) {
		throw new InvalidArgumentException( 'type' );
	}
	// The ladder is monthly, so both reviews read month-to-date figures. Nothing is prorated.
	$from = bsc_growth_date( $in['from'] ?? null, 'from' );
	$to   = bsc_growth_date( $in['to'] ?? null, 'to' );
	if ( '01' !== $from->format( 'd' ) || $from > $to || $from->format( 'Y-m' ) !== $to->format( 'Y-m' )
		|| ( 'monthly' === $type && $to->format( 'd' ) !== $to->format( 't' ) ) ) {
		throw new InvalidArgumentException( 'periodo' );
	}
	$step = bsc_growth_int( $in, 'step_cop' );
	if ( null !== $step && ! in_array( $step, BSC_GROWTH_STEPS, true ) ) {
		throw new InvalidArgumentException( 'step_cop' );
	}
	$input = $in['channels'] ?? array();
	if ( ! is_array( $input ) || ( $input && array_is_list( $input ) ) ) {
		throw new InvalidArgumentException( 'channels' );
	}
	$channels = array();
	foreach ( $input as $name => $row ) {
		if ( ! preg_match( '/^[a-z0-9_-]{1,32}$/D', (string) $name ) || ! is_array( $row ) ) {
			throw new InvalidArgumentException( 'channels' );
		}
		$sales    = bsc_growth_int( $row, 'sales_cop' );
		$returned = bsc_growth_int( $row, 'returned_cop' );
		$channels[ $name ] = array(
			'sales_cop'        => $sales,
			'returned_cop'     => $returned,
			'net_cop'          => null === $sales || null === $returned ? null : $sales - $returned,
			'contribution_cop' => bsc_growth_int( $row, 'contribution_cop', true ),
		);
	}
	$values = array();
	foreach ( BSC_GROWTH_OPTIONAL as $key ) {
		$values[ $key ] = bsc_growth_int( $in, $key, 'working_capital_cop' === $key );
	}
	if ( null !== $values['workshop_seats_sold'] && null !== $values['workshop_seats_offered']
		&& $values['workshop_seats_sold'] > $values['workshop_seats_offered'] ) {
		throw new InvalidArgumentException( 'workshop_seats_sold' );
	}
	// The preparer must declare that the listed channels cover every sale of the period.
	$complete = true === ( $in['channels_complete'] ?? false );
	$sales    = bsc_growth_sum( array_column( $channels, 'sales_cop' ), $complete );
	$returned = bsc_growth_sum( array_column( $channels, 'returned_cop' ), $complete );
	$net      = bsc_growth_sum( array_column( $channels, 'net_cop' ), $complete );
	$ratio    = static fn( ?int $part, ?int $base ): ?float => null === $part || ! $base ? null : round( $part / $base, 4 );
	return array(
		'type'                => $type,
		'from'                => $from->format( 'Y-m-d' ),
		'to'                  => $to->format( 'Y-m-d' ),
		'step_cop'            => $step,
		'channels'            => $channels,
		'net_sales_cop'       => $net,
		'returned_cop'        => $returned,
		'return_rate'         => $ratio( $returned, $sales ),
		'gap_cop'             => null === $step || null === $net ? null : max( 0, $step - $net ),
		'contribution_cop'    => bsc_growth_sum( array_column( $channels, 'contribution_cop' ), $complete ),
		'seat_occupancy'      => $ratio( $values['workshop_seats_sold'], $values['workshop_seats_offered'] ),
		'inventory_turnover'  => $ratio( $values['cost_of_goods_cop'], $values['average_inventory_cop'] ),
		'working_capital_cop' => $values['working_capital_cop'],
		'team_cost_cop'       => $values['team_cost_cop'],
		'minutes'             => array( 'decision' => null, 'figure_cop' => null, 'owner' => null, 'date' => null ),
		'separate_reviews'    => array( 'full_autonomy' => null, 'fin02' => null ),
	);
}

function bsc_growth_text( array $r ): string {
	$none  = 'Sin dato';
	$cop   = static fn( ?int $v ): string => null === $v ? $none : ( $v < 0 ? '-' : '' ) . '$' . number_format( abs( $v ), 0, ',', '.' );
	$pct   = static fn( ?float $v ): string => null === $v ? $none : number_format( 100 * $v, 1, ',', '.' ) . ' %';
	$lines = array(
		( 'weekly' === $r['type'] ? 'Revisión semanal' : 'Revisión mensual' ) . ' · ' . $r['from'] . ' a ' . $r['to'],
		'Escalón mensual: ' . $cop( $r['step_cop'] ),
		'Venta neta: ' . $cop( $r['net_sales_cop'] ),
		'Brecha: ' . $cop( $r['gap_cop'] ),
		'Devoluciones: ' . $cop( $r['returned_cop'] ) . ' (' . $pct( $r['return_rate'] ) . ')',
		'Contribución: ' . $cop( $r['contribution_cop'] ),
		'Aforo ocupado: ' . $pct( $r['seat_occupancy'] ),
		'Rotación del periodo: ' . ( null === $r['inventory_turnover'] ? $none : number_format( $r['inventory_turnover'], 2, ',', '.' ) ),
		'Capital de trabajo: ' . $cop( $r['working_capital_cop'] ),
		'Costo de equipo: ' . $cop( $r['team_cost_cop'] ),
		'',
		'Por canal (venta neta · devoluciones · contribución)',
	);
	foreach ( $r['channels'] as $name => $c ) {
		$lines[] = '  ' . $name . ': ' . $cop( $c['net_cop'] ) . ' · ' . $cop( $c['returned_cop'] ) . ' · ' . $cop( $c['contribution_cop'] );
	}
	return implode( PHP_EOL, array_merge( $lines, array(
		'',
		'Acta (la completa Dirección)',
		'  Decisión (continuar / repetir / frenar): ________',
		'  Cifra: ________',
		'  Propietario: ________',
		'  Fecha: ________',
		'Revisión aparte de autonomía completa: ________',
		'Revisión aparte de FIN02: ________',
		'Solo se amplían flujos ya aprobados. La venta web o presencial no depende de terminar el chat.',
	) ) ) . PHP_EOL;
}

/** @param resource $err Error stream; injectable so the command can be tested without a subprocess. */
function bsc_growth_cli( array $args, $err = STDERR ): int {
	if ( array( '--template' ) === $args ) {
		echo json_encode( bsc_growth_template(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) . PHP_EOL;
		return 0;
	}
	$json = in_array( '--json', $args, true );
	$args = array_values( array_diff( $args, array( '--json' ) ) );
	if ( 2 !== count( $args ) || '--input' !== $args[0] ) {
		fwrite( $err, 'Uso:php plugins/bsc-business/growth-review.php --template | --input ARCHIVO.json [--json]' . PHP_EOL );
		return 1;
	}
	$raw  = is_file( $args[1] ) && is_readable( $args[1] ) ? file_get_contents( $args[1] ) : false;
	$data = false === $raw ? null : json_decode( preg_replace( '/^\xEF\xBB\xBF/', '', $raw ), true );
	if ( ! is_array( $data ) ) {
		fwrite( $err, 'El archivo no existe, no se puede leer o no es JSON.' . PHP_EOL );
		return 2;
	}
	try {
		$review = bsc_growth_review( $data );
	} catch ( InvalidArgumentException $e ) {
		fwrite( $err, 'Entrada inválida: ' . $e->getMessage() . PHP_EOL );
		return 2;
	}
	echo $json ? json_encode( $review, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) . PHP_EOL : bsc_growth_text( $review );
	return 0;
}

// Run only when invoked directly, so tests can load the calculation.
if ( realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === realpath( __FILE__ ) ) {
	exit( bsc_growth_cli( array_slice( $argv, 1 ) ) );
}
