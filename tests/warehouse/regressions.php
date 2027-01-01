<?php
/** Loaded at the end of orders.php, whose fixtures it reuses. No database, network or WordPress. */
declare(strict_types=1);

use BSC\Warehouse\{Command,Contract,Database,Inventory,Projector};

if ( 'cli' !== PHP_SAPI || !function_exists( 'refund_fixture' ) ) {
	exit;
}

// DW-01. El diccionario versionado coincide con el contrato ejecutable.
$dictionary = require __DIR__ . '/../../plugins/bsc-business/warehouse/dictionary.php';
dw_check( Contract::VERSION === $dictionary['version'] && array_keys( Contract::METRICS ) === array_keys( $dictionary['metrics'] ),
	'DW-01 diccionario con la versión y las métricas del contrato' );
foreach ( $dictionary['examples'] as $name => $example ) {
	if ( isset( $example['excluded'] ) ) {
		$free = new WC_Order( 40 );
		$free->total = '0';
		$result = Projector::project( $free );
		dw_check( !$result['events'] && $example['excluded'] === $result['excluded']['reason'], "DW-01 ejemplo $name" );
		continue;
	}
	$lines = array_map( static fn( $l ) => [ 'workshop' => $l[0], 'qty' => $l[1], 'net' => Contract::cents( $l[2] ) ], $example['lines'] );
	$row = Contract::movement( $example['kind'], Contract::cents( $example['cash'] ), $lines,
		Contract::cents( $example['shipping'] ?? 0 ), Contract::cents( $example['tax'] ?? 0 ), 0, Contract::cents( $example['advance'] ?? 0 ) );
	Contract::verify( $row );
	$expected = array_fill_keys( array_keys( Contract::METRICS ), 0 );
	foreach ( $example['expect'] as $metric => $value ) {
		$expected[ $metric ] = in_array( $metric, [ 'orders', 'baskets', 'seats', 'issues' ], true ) ? $value : Contract::cents( $value );
	}
	dw_check( $expected === $row, "DW-01 ejemplo $name" );
}

// DW-04. Sin la marca en la línea, un producto de taller no se cuenta como producto ni como plaza.
$GLOBALS['dw_products'][2]['_bsc_workshop_id'] = 42;
$manual = new WC_Order( 41 );
unset( $manual->items[12]->meta['_bsc_workshop_id'] );
$manual->refunds = [ refund_fixture( 45 ) ];
$manual->refunds[0]->total = '40000';
$manual->refunds[0]->items = [ 71 => new TestItem( 2, -1, '-40000' ) ];
$manual->refunds[0]->items[71]->meta['_refunded_item_id'] = 12;
$events = Projector::project( $manual )['events'];
$sale = $events['41:sale'];
dw_check( -1 === $sale['lines'][12]['workshop'] && 12000000 === $sale['row']['products'] && 0 === $sale['row']['workshops']
	&& 0 === $sale['row']['seats'] && 8000000 === $sale['row']['unassigned'] && 1 === $sale['row']['issues']
	&& 21000000 === $sale['row']['cash'], 'DW-04 línea ambigua queda sin clasificar sin alterar la caja' );
$back = $events['41:refund-45']['row'];
dw_check( 0 === $back['net'] && 0 === $back['seats'] && -4000000 === $back['unassigned'] && 1 === $back['issues'],
	'DW-04 devolución de línea ambigua sigue sin clasificar' );
$manual->refunds = [];
$manual->items[12]->total = '0';
$manual->total = '130000';
$free_line = Projector::project( $manual )['events']['41:sale']['row'];
dw_check( 0 === $free_line['unassigned'] && 1 === $free_line['issues'], 'DW-04 línea ambigua sin valor también se revisa' );
unset( $GLOBALS['dw_products'] );
$orphan = new WC_Order( 42 );
$orphan->items[11]->product = 0;
dw_check( -1 === Projector::project( $orphan )['events']['42:sale']['lines'][11]['workshop'], 'DW-04 línea sin ID de producto queda sin clasificar' );
$GLOBALS['dw_items'][11]['_product_id'] = 1;
$deleted = Projector::project( $orphan )['events']['42:sale'];
dw_check( 0 === $deleted['lines'][11]['workshop'] && 12000000 === $deleted['row']['products'] && 0 === $deleted['row']['unassigned']
	&& 0 === $deleted['row']['issues'], 'DW-04 producto borrado conserva su clasificación' );
unset( $GLOBALS['dw_items'] );

// DW-07. Una reserva vencida sigue descontada hasta que se libera. Lo reembolsado no es demanda pendiente.
$held = new WC_Order( 43 );
$held->status = 'pending';
$held->meta['_bsc_stock_reservation_expires'] = 1;
$held->items[11]->meta = [ '_bsc_stock_allocated_at' => 1, '_bsc_stock_bodega_qty' => 2, '_bsc_stock_restored_bodega' => 1 ];
$held->items[12]->meta = [ '_bsc_stock_source' => 'encargo' ];
$held->refunded = [ 12 => 1 ];
$holds = Inventory::holds( [ $held ] );
dw_check( 1 === $holds['P1']['bodega'] && 0 === $holds['P1']['tienda'], 'DW-07 reserva vencida sin liberar, neta de lo repuesto' );
dw_check( 1 === $holds['P2']['backorders'], 'DW-07 encargo neto del reembolso parcial' );
$held->items[11]->meta['_bsc_stock_released'] = 1;
$held->refunded = [ 12 => 2 ];
$holds = Inventory::holds( [ $held ] );
dw_check( !isset( $holds['P1'] ) && 0 === $holds['P2']['backorders'], 'DW-07 liberación y encargo totalmente reembolsado' );

// DW-02. Inerte por defecto: sin activación no hay acciones y la base de la tienda se rechaza.
$saved = [ 'BSC_DW_ENABLED' => getenv( 'BSC_DW_ENABLED' ), 'BSC_DW_DB' => getenv( 'BSC_DW_DB' ) ];
putenv( 'BSC_DW_ENABLED' );
putenv( 'BSC_DW_DB=wordpress' );
$denied = [];
foreach ( [
	static fn() => Command::execute( 'migrate', [ 'apply' => true ] ),
	static fn() => Database::connect( 'WRITER' ),
] as $attempt ) {
	try {
		$attempt();
	} catch ( RuntimeException $e ) {
		$denied[] = $e->getMessage();
	}
}
foreach ( $saved as $name => $value ) {
	putenv( false === $value ? $name : "$name=$value" );
}
dw_check( [ 'acceso_denegado', 'configuracion_aislada_requerida' ] === $denied, 'DW-02 inerte por defecto y base de tienda rechazada' );
