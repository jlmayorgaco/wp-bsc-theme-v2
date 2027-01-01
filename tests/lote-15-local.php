<?php
/** Lote 15 (DW-05, OPS-03). Synthetic data; no WordPress, database or network. Run: php tests/lote-15-local.php */
declare(strict_types=1);
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

use BSC\Warehouse\{Command, Projector};

// Base DW-05 checks (three closes, advances only in cash, unknown origin) and the order fixtures.
require_once __DIR__ . '/warehouse/orders.php';

$GLOBALS['hooks'] = [];
$GLOBALS['can']   = true;
$GLOBALS['saved'] = null;
function add_action( $hook, $callback, $priority = 10 ) { $GLOBALS['hooks'][ $hook ][] = $callback; }
function current_user_can( $capability, $id = null ) { return $GLOBALS['can']; }
function wp_verify_nonce( $nonce, $action ) { return 'valid' === $nonce; }
function sanitize_text_field( $value ) { return trim( $value ); }
function wp_unslash( $value ) { return $value; }
function wc_get_order( $id ) { return $GLOBALS['saved']; }

class ManualOrder extends WC_Order {
	public int $saves = 0;
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function save() { ++$this->saves; }
}

function manual_order( string $method = '' ): ManualOrder {
	$order         = new ManualOrder( 501 );
	$order->via    = 'admin';
	$order->method = $method;
	$order->meta   = [];
	return $order;
}

// --- Manual orders: declared tender.
require_once __DIR__ . '/../plugins/bsc-business/warehouse/manual.php';
$submit = static function ( ManualOrder $order, array $post ): void {
	$GLOBALS['saved'] = $order;
	$_POST            = $post + [ 'bsc_dw_nonce' => 'valid' ];
	$GLOBALS['hooks']['woocommerce_process_shop_order_meta'][0]( $order->id );
};

$order = manual_order();
$out   = Projector::project( $order );
dw_check( !$out['events'] && 'unverified' === $out['excluded']['reason'], 'DW-05 pedido manual sin medio queda pendiente' );

$submit( $order, [ '_bsc_sale_method' => 'tarjeta' ] );
$row = Projector::project( $order )['events']['501:sale']['row'] ?? [];
dw_check( 'tarjeta' === ( $row['method'] ?? '' ) && 'unknown' === $row['origin'] && 'unknown' === $row['channel'] && 1 === $row['orders'],
	'DW-05 medio declarado cierra una vez sin suponer origen ni canal' );

$submit( $order, [ '_bsc_sale_method' => 'wompi' ] );
dw_check( 'tarjeta' === $order->meta['_bsc_sale_method'], 'DW-05 el formulario no permite declarar una pasarela' );
$GLOBALS['can'] = false;
$submit( $order, [ '_bsc_sale_method' => 'efectivo' ] );
$GLOBALS['can'] = true;
$submit( $order, [ '_bsc_sale_method' => 'efectivo', 'bsc_dw_nonce' => 'bad' ] );
dw_check( 'tarjeta' === $order->meta['_bsc_sale_method'], 'DW-05 sin permiso o nonce no cambia el medio' );

$order = manual_order( 'other' );
$submit( $order, [ '_bsc_sale_method' => 'transferencia' ] );
dw_check( !Projector::project( $order )['events'], 'DW-05 transferencia declarada no sustituye el extracto' );
$credit = [ 'sale' => [ 'amount' => 21000000, 'paid_utc' => '2026-01-23 12:00:00' ] ];
dw_check( 'transferencia' === Projector::project( $order, $credit )['events']['501:sale']['row']['method'], 'DW-05 transferencia declarada cierra al conciliar' );
$short = [ 'sale' => [ 'amount' => 20000000, 'paid_utc' => '2026-01-23 12:00:00' ] ];
dw_check( 'bank_conflict' === Projector::project( $order, $short )['excluded']['reason'], 'DW-05 importe distinto queda en discrepancia' );

$order = manual_order( 'wompi' );
$order->meta['_bsc_sale_method'] = 'efectivo';
dw_check( !Projector::project( $order )['events'], 'DW-05 lo declarado no acredita una pasarela sin aprobación' );
$order = manual_order();
$order->meta = [ '_bsc_sale_method' => 'efectivo', '_bsc_is_showroom_sale' => '1' ];
dw_check( !Projector::project( $order )['events'], 'DW-05 showroom ignora el campo de pedidos manuales' );
$order = manual_order();
$order->via = 'checkout';
$order->meta['_bsc_sale_method'] = 'efectivo';
dw_check( !Projector::project( $order )['events'], 'DW-05 checkout ignora el campo de pedidos manuales' );

// --- Showroom origin without evidence.
require_once __DIR__ . '/../admin/bsc-showroom-page.php';
$previous = getenv( 'BSC_DW_ENABLED' );
putenv( 'BSC_DW_ENABLED' );
$options = bsc_showroom_sale_origins();
dw_check( [ 'whatsapp', 'talleres', 'unknown' ] === array_keys( $options ), 'DW-05 con el DW apagado se puede dejar el origen sin confirmar' );
putenv( 'BSC_DW_ENABLED=1' );
$options = bsc_showroom_sale_origins();
dw_check( isset( $options['showroom'], $options['instagram'], $options['unknown'] ) && 7 === count( $options ), 'DW-05 con el DW activo se conservan los orígenes' );
putenv( false === $previous ? 'BSC_DW_ENABLED' : 'BSC_DW_ENABLED=' . $previous );
$order = manual_order( 'efectivo' );
$order->meta = [ '_bsc_is_showroom_sale' => '1', '_bsc_showroom_origin' => 'unknown' ];
dw_check( 'unknown' === Projector::channel( $order )['origin'] && 'showroom' === Projector::channel( $order )['channel'], 'DW-05 origen sin confirmar se proyecta como desconocido' );

// --- Readable duplicate-reference error without echoing SQL.
$duplicate = new class() extends PDOException {
	public function __construct() {
		parent::__construct( "SQLSTATE[23000]: Duplicate entry 'x' for key 'PRIMARY'" );
		$this->code = '23000';
	}
};
dw_check( 'referencia_o_pago_duplicado' === Command::reason( 'import', $duplicate ), 'DW-05 referencia duplicada con motivo legible' );
dw_check( 'verificar_entorno_y_datos' === Command::reason( 'load', $duplicate ), 'DW-05 otras operaciones no exponen SQL' );
dw_check( 'csv_invalido' === Command::reason( 'import', new InvalidArgumentException( 'csv_invalido' ) ), 'DW-05 conserva los códigos internos' );

// --- OPS-03 review sheet.
require_once __DIR__ . '/../plugins/bsc-business/growth-review.php';
$empty = bsc_growth_review( [ 'type' => 'monthly', 'from' => '2026-02-01', 'to' => '2026-02-28' ] );
dw_check( null === $empty['net_sales_cop'] && null === $empty['gap_cop'] && null === $empty['seat_occupancy'] && null === $empty['inventory_turnover']
	&& null === $empty['contribution_cop'] && null === $empty['team_cost_cop'], 'OPS-03 sin datos no calcula cifras' );
dw_check( array_fill_keys( [ 'decision', 'figure_cop', 'owner', 'date' ], null ) === $empty['minutes'], 'OPS-03 acta en blanco' );
$text = bsc_growth_text( $empty );
dw_check( str_contains( $text, 'Brecha: Sin dato' ) && str_contains( $text, 'Decisión (continuar / repetir / frenar): ________' ), 'OPS-03 salida muestra Sin dato y decisión vacía' );

$input = [
	'type' => 'monthly', 'from' => '2026-02-01', 'to' => '2026-02-28', 'step_cop' => 5000000, 'channels_complete' => true,
	'channels' => [
		'web'      => [ 'sales_cop' => 3000000, 'returned_cop' => 100000, 'contribution_cop' => 900000 ],
		'showroom' => [ 'sales_cop' => 1000000, 'returned_cop' => 0, 'contribution_cop' => -50000 ],
	],
	'workshop_seats_offered' => 20, 'workshop_seats_sold' => 15, 'cost_of_goods_cop' => 1500000, 'average_inventory_cop' => 3000000,
	'working_capital_cop' => -200000, 'team_cost_cop' => 800000,
];
$r = bsc_growth_review( $input );
dw_check( 3900000 === $r['net_sales_cop'] && 1100000 === $r['gap_cop'] && 850000 === $r['contribution_cop'] && 0.025 === $r['return_rate']
	&& 0.75 === $r['seat_occupancy'] && 0.5 === $r['inventory_turnover'] && -200000 === $r['working_capital_cop'], 'OPS-03 calcula con entradas explícitas y sin exigir chat' );
dw_check( null === $r['minutes']['decision'] && null === $r['minutes']['figure_cop'], 'OPS-03 no recomienda aunque tenga datos' );

$partial = $input;
unset( $partial['channels']['showroom']['returned_cop'], $partial['channels']['web']['contribution_cop'] );
$r = bsc_growth_review( $partial );
dw_check( null === $r['net_sales_cop'] && null === $r['gap_cop'] && null === $r['contribution_cop'] && 2900000 === $r['channels']['web']['net_cop'],
	'OPS-03 un dato faltante deja el total sin dato y conserva lo conocido' );
$r = bsc_growth_review( [ 'channels_complete' => false ] + $input );
dw_check( null === $r['net_sales_cop'] && null === $r['gap_cop'], 'OPS-03 cobertura sin declarar no produce totales' );
$weekly = bsc_growth_review( [ 'type' => 'weekly', 'to' => '2026-02-07' ] + $input );
dw_check( 1100000 === $weekly['gap_cop'], 'OPS-03 revisión semanal sobre acumulado del mes sin prorratear' );

foreach ( [
	'periodo'             => [ 'to' => '2026-02-07' ],
	'step_cop'            => [ 'step_cop' => 7000000 ],
	'sales_cop'           => [ 'channels' => [ 'web' => [ 'sales_cop' => '3000000' ] ] ],
	'workshop_seats_sold' => [ 'workshop_seats_sold' => 21 ],
	'from'                => [ 'from' => '2026-02-30' ],
] as $field => $change ) {
	$message = '';
	try {
		bsc_growth_review( $change + $input );
	} catch ( InvalidArgumentException $e ) {
		$message = $e->getMessage();
	}
	dw_check( $field === $message, 'OPS-03 rechaza ' . $field );
}
// A corrected input works after a rejection.
dw_check( 1100000 === bsc_growth_review( $input )['gap_cop'], 'OPS-03 reintento con entrada corregida' );

// Command line: template, exit codes and a file saved with BOM. Runs as a real process when PHP allows it;
// otherwise calls the same command function here and reports what stays unverified.
// Restricted PHP (open_basedir, no writable temp) gets an in-memory file, so the same assertions still run.
class MemoryFile {
	public static ?string $data = null;
	public $context;
	private int $position = 0;
	public function stream_open( $path, $mode ): bool {
		if ( 'w' === $mode[0] ) {
			self::$data = '';
		}
		return null !== self::$data;
	}
	public function stream_write( $bytes ): int {
		self::$data .= $bytes;
		return strlen( $bytes );
	}
	public function stream_read( $length ): string {
		$chunk           = substr( self::$data, $this->position, $length );
		$this->position += strlen( $chunk );
		return $chunk;
	}
	public function stream_eof(): bool { return $this->position >= strlen( self::$data ); }
	public function stream_flush(): bool { return true; }
	public function stream_close(): void {}
	public function stream_stat(): array { return [ 'mode' => 0100444, 'size' => strlen( self::$data ) ]; }
	public function url_stat() { return null === self::$data ? false : $this->stream_stat(); }
	public function unlink(): bool {
		self::$data = null;
		clearstatcache();
		return true;
	}
}
$disk  = @tempnam( sys_get_temp_dir(), 'bsc' );
$spawn = false !== $disk && function_exists( 'proc_open' ); // A subprocess cannot read the in-memory file.
$file  = $disk;
if ( false === $disk ) {
	stream_wrapper_register( 'bscmem', MemoryFile::class );
	$file = 'bscmem://entrada.json';
}
$cli = static function ( string ...$args ) use ( $spawn ): array {
	if ( !$spawn ) {
		$errors = fopen( 'php://memory', 'w+' );
		ob_start();
		try {
			$code = bsc_growth_cli( $args, $errors );
		} finally {
			$out = ob_get_clean();
		}
		rewind( $errors );
		$err = stream_get_contents( $errors );
		fclose( $errors );
		return [ $code, $out, $err ];
	}
	$command = array_merge( [ PHP_BINARY, '-n', __DIR__ . '/../plugins/bsc-business/growth-review.php' ], $args );
	$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
	$out     = stream_get_contents( $pipes[1] );
	$err     = stream_get_contents( $pipes[2] );
	array_map( 'fclose', $pipes );
	return [ proc_close( $process ), $out, $err ];
};
[ $code, $out ] = $cli( '--template' );
dw_check( 0 === $code && bsc_growth_template() === json_decode( $out, true ), 'OPS-03 CLI entrega la plantilla' );
[ $code, $out, $err ] = $cli();
dw_check( 1 === $code && '' === $out && str_contains( $err, 'Uso:' ), 'OPS-03 CLI sin argumentos sale con 1' );
try {
	file_put_contents( $file, '{"type":' );
	[ $code, $out ] = $cli( '--input', $file );
	dw_check( 2 === $code && '' === $out, 'OPS-03 CLI rechaza JSON inválido con 2' );
	file_put_contents( $file, '{"type":"daily"}' );
	[ $code, $out, $err ] = $cli( '--input', $file );
	dw_check( 2 === $code && '' === $out && str_contains( $err, 'Entrada inválida: type' ), 'OPS-03 CLI nombra el campo rechazado' );
	file_put_contents( $file, "\xEF\xBB\xBF" . json_encode( $input ) );
	[ $code, $out ] = $cli( '--input', $file, '--json' );
	$result = json_decode( $out, true );
	dw_check( 0 === $code && 1100000 === ( $result['gap_cop'] ?? null ) && null === $result['minutes']['decision'], 'OPS-03 CLI calcula tras corregir el archivo' );
} finally {
	unlink( $file );
}
[ $code ] = $cli( '--input', $file );
dw_check( 2 === $code, 'OPS-03 CLI archivo ausente sale con 2' );
$unverified = [];
if ( !$spawn ) {
	$unverified[] = 'arranque de growth-review.php como proceso (falta proc_open o archivo temporal)';
}
if ( false === $disk ) {
	$unverified[] = 'lectura de un archivo en disco (sin temporal; se usó memoria)';
}
foreach ( $unverified as $point ) {
	echo "SIN VERIFICAR OPS-03 $point\n";
}
echo 'LOTE 15 local completo' . ( $unverified ? ' con ' . count( $unverified ) . ' punto(s) sin verificar' : '' ) . "\n";
