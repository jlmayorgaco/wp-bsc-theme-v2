<?php
declare(strict_types=1);
use BSC\Warehouse\Inventory;
require_once __DIR__ . '/finance.php';
$order = new WC_Order( 21 );
$order->status = 'pending';
$order->items[11]->meta = [ '_bsc_stock_allocated_at' => 1, '_bsc_stock_tienda_qty' => 1 ];
$order->items[12]->meta['_bsc_stock_source'] = 'encargo';
$holds = Inventory::holds( [ $order ] );
$stock = [ 'P1' => [ 'warehouse' => 0, 'store' => 0 ] ];
$now = strtotime( '2026-01-18 23:00 UTC' );
$n = Inventory::save( $db, $now, $stock, $holds, [] );
dw_check( 0 === Inventory::save( $db, $now, $stock, [], [] ), 'DW-07 primera observación del día inmutable' );
dw_check( !$db->query( "SELECT 1 FROM dw_stock WHERE business_day < '2026-01-18'" )->fetchColumn(), 'DW-07 sin fabricar histórico' );
$site = $db->query( "SELECT * FROM dw_stock WHERE location='tienda' AND business_day='2026-01-18'" )->fetch( PDO::FETCH_ASSOC );
dw_check( $site['available'] === 0 && $site['reserved'] === 1 && $holds['P2']['backorders'] === 2, 'DW-07 reserva de última unidad y encargo separado' );
$order->items[11]->meta['_bsc_stock_released'] = 1;
dw_check( !isset( Inventory::holds( [ $order ] )['P1'] ), 'DW-07 liberación' );
$signals = [ 'P1' => [ 'views' => 6, 'unavailable_requests' => 2, 'batch' => 'A-1', 'expiry' => '2027-02-01' ] ];
Inventory::save( $db, $now + 86400, $stock, [], $signals );
$signal = $db->query( "SELECT * FROM dw_stock WHERE location='signal' AND business_day='2026-01-19'" )->fetch( PDO::FETCH_ASSOC );
dw_check( $signal['views'] === 6 && $signal['unavailable_requests'] === 2 && $signal['batch'] === 'A-1' && $signal['expiry'] === '2027-02-01',
	'DW-07 señales por SKU, lote y vencimiento sin multiplicar por sede' );
