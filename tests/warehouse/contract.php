<?php
declare(strict_types=1);
use BSC\Warehouse\Contract as C;
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
require_once __DIR__ . '/../../plugins/bsc-business/warehouse/Contract.php';

function dw_check( bool $condition, string $name ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $name );
	}
	echo "PASS $name\n";
}

$product = [ 'workshop' => false, 'qty' => 1, 'net' => 12000000, 'discount' => 3000000 ];
$ticket = [ 'workshop' => true, 'qty' => 2, 'net' => 8000000 ];
$paid = C::movement( 'sale', 21000000, [ $product, $ticket ], 1000000 );
C::verify( $paid );
dw_check( $paid['net'] === 20000000 && $paid['cash'] === 21000000 && $paid['orders'] === 1 && $paid['baskets'] === 1 && $paid['seats'] === 2 && !$paid['issues'], 'DW-01 mixto neto, sin duplicar cupón' );
$refund = C::movement( 'refund', -2000000, [ [ 'net' => -2000000, 'qty' => 0, 'workshop' => false ] ] );
dw_check( C::day( strtotime( '2026-02-01T04:59:59Z' ) ) === '2026-01-31' && C::day( strtotime( '2026-02-01T05:00Z' ) ) === '2026-02-01' && -2000000 === $refund['net'] && $paid['net'] === 20000000, 'DW-01 devolución en febrero, enero intacto' );
$advance = C::movement( 'deposit', 5000000, [], 0, 0, 0, 5000000 );
$final = C::movement( 'sale', 8900000, [ $product ], 0, 1900000, 0, -5000000 );
dw_check( !$advance['net'] && !$advance['orders'] && !$final['issues'] && $final['net'] === 12000000, 'DW-01 anticipo e impuesto' );
dw_check( C::cents( '120000.995' ) === 12000100 && C::cents( '-0.09' ) === -9, 'DW-01 precisión monetaria' );
dw_check( C::movement( 'refund', -500, [] )['issues'] === 1, 'DW-01 pendiente sin desglose' );
