<?php
/** Offline sales bridge in COP by channel and effect from aggregate JSON. No network or database access. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/plugins/bsc-business/analysis.php';

function bsc_bridge_cli_usage(): void {
	fwrite( STDERR, "Uso:\n  php tools/bsc-sales-bridge.php --example [--json]\n  php tools/bsc-sales-bridge.php --input ARCHIVO.json [--json]\n\nEntrada: {\"prior\":{\"label\":\"...\",\"channels\":{\"web\":{\"orders\":40,\"sales\":4800000,\"returned\":0,\"sessions\":2000}}},\"current\":{...}}\n" );
}

/** Synthetic aggregates: a falling web channel, a stable showroom, a new channel and a gone channel. */
function bsc_bridge_cli_example(): array {
	return array(
		'prior'   => array(
			'label'    => 'Ventana previa sintética (28 días)',
			'channels' => array(
				'web'      => array( 'orders' => 40, 'sales' => 4800000, 'returned' => 120000, 'sessions' => 2000 ),
				'showroom' => array( 'orders' => 20, 'sales' => 2000000, 'returned' => 0 ),
				'mixto'    => array( 'orders' => 3, 'sales' => 450000, 'returned' => 0 ),
				'talleres' => array( 'orders' => 0, 'sales' => 0, 'returned' => 0 ),
			),
		),
		'current' => array(
			'label'    => 'Ventana actual sintética (28 días)',
			'channels' => array(
				'web'      => array( 'orders' => 30, 'sales' => 3900000, 'returned' => 0, 'sessions' => 2100 ),
				'showroom' => array( 'orders' => 22, 'sales' => 2090000, 'returned' => 50000 ),
				'talleres' => array( 'orders' => 5, 'sales' => 750000, 'returned' => 0 ),
			),
		),
	);
}

function bsc_bridge_cli_load( string $path ): ?array {
	if ( ! is_file( $path ) || ! is_readable( $path ) ) {
		fwrite( STDERR, "El archivo de entrada no existe o no se puede leer.\n" );
		return null;
	}
	$contents = file_get_contents( $path );
	$data = is_string( $contents ) ? json_decode( preg_replace( '/^\xEF\xBB\xBF/', '', $contents ), true ) : null;
	foreach ( array( 'prior', 'current' ) as $period ) {
		if ( ! is_array( $data ) || ! isset( $data[ $period ]['channels'] ) || ! is_array( $data[ $period ]['channels'] ) || ( $data[ $period ]['channels'] && array_is_list( $data[ $period ]['channels'] ) ) ) {
			fwrite( STDERR, "La entrada debe tener prior.channels y current.channels como objetos por canal.\n" );
			return null;
		}
		foreach ( array_keys( $data[ $period ]['channels'] ) as $key ) {
			if ( ! preg_match( '/^[a-z0-9_-]{1,32}$/', (string) $key ) ) {
				fwrite( STDERR, "Nombre de canal inválido: use minúsculas, números, guion o guion bajo.\n" );
				return null;
			}
		}
	}
	return $data;
}

function bsc_bridge_cli_cop( $value ): string {
	if ( null === $value ) {
		return 'sin base';
	}
	return ( $value < 0 ? '-' : '' ) . '$' . number_format( abs( $value ), is_int( $value ) ? 0 : 2, ',', '.' );
}

function bsc_bridge_cli_pct( ?float $value ): string {
	return null === $value ? 'sin base' : sprintf( '%+.1f%%', 100 * $value );
}

function bsc_bridge_cli_text( array $data, array $bridge ): string {
	$status = array( 'continuing' => 'continúa', 'new' => 'nuevo', 'gone' => 'desaparece', 'inactive' => 'sin actividad' );
	$labels = array( 'volume' => 'Volumen', 'mix' => 'Mezcla', 'ticket' => 'Ticket', 'refunds' => 'Devoluciones' );
	$label = static fn( $period ) => is_string( $data[ $period ]['label'] ?? null ) && preg_match( '/^[^\p{Cc}]{1,60}/u', $data[ $period ]['label'], $m ) ? $m[0] : $period;
	$out = 'Puente de ventas netas en COP' . PHP_EOL;
	$out .= 'Previo: ' . $label( 'prior' ) . ' · Actual: ' . $label( 'current' ) . PHP_EOL . PHP_EOL;
	$out .= sprintf( "%-12s %-13s %14s %14s %14s %9s %14s %14s %14s %14s\n", 'Canal', 'Estado', 'Neto previo', 'Neto actual', 'Diferencia', 'Var.', 'Volumen', 'Mezcla', 'Ticket', 'Devoluciones' );
	foreach ( $bridge['channels'] as $key => $ch ) {
		$fx = $ch['effects'];
		$out .= sprintf( "%-12s %-13s %14s %14s %14s %9s %14s %14s %14s %14s\n", $key, $status[ $ch['status'] ], bsc_bridge_cli_cop( $ch['prior']['net'] ), bsc_bridge_cli_cop( $ch['current']['net'] ), bsc_bridge_cli_cop( $ch['change'] ), bsc_bridge_cli_pct( $ch['change_pct'] ), bsc_bridge_cli_cop( $fx['volume'] ), bsc_bridge_cli_cop( $fx['mix'] ), bsc_bridge_cli_cop( $fx['ticket'] ), bsc_bridge_cli_cop( $fx['refunds'] ) );
	}
	$fx = $bridge['effects'];
	$out .= sprintf( "%-12s %-13s %14s %14s %14s %9s %14s %14s %14s %14s\n", 'TOTAL', '', bsc_bridge_cli_cop( $bridge['prior']['net'] ), bsc_bridge_cli_cop( $bridge['current']['net'] ), bsc_bridge_cli_cop( array_sum( $fx ) ), bsc_bridge_cli_pct( $bridge['change_pct'] ), bsc_bridge_cli_cop( $fx['volume'] ), bsc_bridge_cli_cop( $fx['mix'] ), bsc_bridge_cli_cop( $fx['ticket'] ), bsc_bridge_cli_cop( $fx['refunds'] ) );
	$out .= PHP_EOL . 'Diferencia observada: ' . bsc_bridge_cli_cop( $bridge['observed_change'] ) . ' · Suma de efectos: ' . bsc_bridge_cli_cop( array_sum( $fx ) ) . ' · Residuo por redondeo: ' . bsc_bridge_cli_cop( $bridge['residual'] ) . ( $bridge['exact'] ? ' (cierra exacto)' : '' ) . PHP_EOL;
	$out .= 'Mayor efecto: ';
	$ranked = $fx;
	uasort( $ranked, static fn( $x, $y ) => abs( $y ) <=> abs( $x ) );
	$out .= $labels[ array_key_first( $ranked ) ] . ' ' . bsc_bridge_cli_cop( reset( $ranked ) ) . PHP_EOL;
	$funnels = array_filter( $bridge['channels'], static fn( $ch ) => null !== $ch['funnel'] );
	if ( $funnels ) {
		$out .= PHP_EOL . 'Detalle con sesiones (volumen + mezcla = tráfico + conversión):' . PHP_EOL;
		foreach ( $funnels as $key => $ch ) {
			$f = $ch['funnel'];
			$rate = static fn( $r ) => null === $r ? 'sin dato' : sprintf( '%.2f%%', 100 * $r );
			$out .= sprintf( "  %s: tráfico %s · conversión %s (%s → %s) · ticket %s · devoluciones %s\n", $key, bsc_bridge_cli_cop( $f['traffic'] ), bsc_bridge_cli_cop( $f['conversion'] ), $rate( $ch['prior']['conversion'] ), $rate( $ch['current']['conversion'] ), bsc_bridge_cli_cop( $f['ticket'] ), bsc_bridge_cli_cop( $f['refunds'] ) );
		}
	}
	if ( $bridge['missing_sources'] ) {
		$out .= PHP_EOL . 'Fuentes ausentes (canal sin fila cuenta como cero; devoluciones ausentes cuentan como cero; sin sesiones no hay detalle de tráfico):' . PHP_EOL;
		$out .= '  ' . implode( ', ', $bridge['missing_sources'] ) . PHP_EOL;
	}
	$out .= PHP_EOL . 'Volumen: cambio total de pedidos con la participación previa del canal, al ticket previo del canal.' . PHP_EOL;
	$out .= 'Mezcla: cambio de participación del canal en los pedidos, al ticket previo (canal nuevo: toda su venta).' . PHP_EOL;
	$out .= 'Ticket: resto del cambio de ventas con los pedidos actuales. Un puente describe la diferencia; no prueba causas.' . PHP_EOL;
	return $out;
}

$args = array_slice( $argv, 1 );
$json = in_array( '--json', $args, true );
$args = array_values( array_diff( $args, array( '--json' ) ) );
if ( array( '--example' ) === $args ) {
	$data = bsc_bridge_cli_example();
} elseif ( 2 === count( $args ) && '--input' === $args[0] ) {
	$data = bsc_bridge_cli_load( $args[1] );
	if ( null === $data ) {
		exit( 2 );
	}
} elseif ( 1 === count( $args ) && str_starts_with( $args[0], '--input=' ) ) {
	$data = bsc_bridge_cli_load( substr( $args[0], 8 ) );
	if ( null === $data ) {
		exit( 2 );
	}
} else {
	bsc_bridge_cli_usage();
	exit( 1 );
}

try {
	$bridge = BSC_Business_Analysis::bridge( $data['prior']['channels'], $data['current']['channels'] );
} catch ( InvalidArgumentException $e ) {
	fwrite( STDERR, 'Entrada inválida: ' . $e->getMessage() . PHP_EOL );
	exit( 2 );
}
echo $json ? json_encode( $bridge, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ) . PHP_EOL : bsc_bridge_cli_text( $data, $bridge );
