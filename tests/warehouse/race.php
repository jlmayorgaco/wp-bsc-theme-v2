<?php
/** Both workers share the lab WP database but have independent PHP and DB sessions. */
( defined( 'DB_NAME' ) && 'wp_lab' === DB_NAME && 'cli' === PHP_SAPI ) || exit;
use BSC\Warehouse\{Command,Database};

if ( 'exercise' !== $stage ) {
	[ $productId, $webId ] = get_option( 'race_fixture' );
	file_put_contents( WP_CONTENT_DIR . '/' . $stage . '.ready', '1' );
	$until = time() + 20;
	while ( !file_exists( WP_CONTENT_DIR . '/start' ) && time() < $until ) {
		usleep( 10000 );
	}
	if ( !file_exists( WP_CONTENT_DIR . '/start' ) ) {
		throw new RuntimeException( 'Barrera vencida' );
	}
	$result = 'web' === $stage ? BSC_Order_Stock::allocate( $webId, false ) :
		BSC_Order_Stock::showroom( [ [ 'id' => $productId, 'qty' => 1, 'source' => 'tienda' ] ], 'efectivo', 'Efectivo',
			[ 'name' => 'Prueba', 'email' => '', 'phone' => '', 'origin' => 'showroom' ], 'fixture-1' );
	$out = is_wp_error( $result ) ? $result->get_error_code() : ( 'web' === $stage ? $webId : $result->get_id() );
	file_put_contents( WP_CONTENT_DIR . '/' . $stage . '.result', (string) $out );
	return;
}

$productId = $product->get_id();
update_post_meta( $productId, '_stock_bodega', 0 );
update_post_meta( $productId, '_stock_tienda', 1 );
$pending = wc_create_order( [ 'created_via' => 'checkout' ] );
$pending->add_product( $product, 1 );
$pending->calculate_totals();
$webId = $pending->get_id();
update_option( 'race_fixture', [ $productId, $webId ] );

$workers = [];
putenv( 'BSC_DW_DB=bsc_dw_test' );
$cmd = [ PHP_BINARY ];
if ( 'Windows' === PHP_OS_FAMILY ) {
	$cmd = array_merge( $cmd, [ '-n', '-d', 'extension_dir=' . ini_get( 'extension_dir' ), '-d', 'extension=mysqli', '-d', 'extension=mbstring' ] );
}
foreach ( [ 'web', 'showroom' ] as $channel ) {
	$workers[ $channel ] = proc_open( array_merge( $cmd, [ __DIR__ . '/woo.php', $channel ] ), [], $pipes, null, null, [ 'bypass_shell' => true ] );
}
$until = time() + 20;
putenv( 'BSC_DW_DB=bsc_dw_integration' );
while ( time() < $until && ( !file_exists( WP_CONTENT_DIR . '/web.ready' ) || !file_exists( WP_CONTENT_DIR . '/showroom.ready' ) ) ) {
	usleep( 10000 );
}
file_put_contents( WP_CONTENT_DIR . '/start', '1' );
$results = [];
foreach ( $workers as $channel => $worker ) {
	if ( proc_close( $worker ) || !file_exists( WP_CONTENT_DIR . '/' . $channel . '.result' ) ) {
		throw new RuntimeException( 'Prueba interrumpida ' . $channel );
	}
	$results[ $channel ] = file_get_contents( WP_CONTENT_DIR . '/' . $channel . '.result' );
}
wp_cache_flush();
$success = array_filter( $results, 'is_numeric' );
dw_check( count( $success ) === 1 && in_array( 'bsc_stock_shortage', $results, true ) &&
	BSC_Stock::get_stock( $productId )['tienda'] === 0, 'DW-07 una sola asignación web y showroom simultáneos' );
$snapshot = Command::execute( 'stock', [ 'apply' => true ] );
$stockRow = Database::connect( 'WRITER' )->query( "SELECT * FROM dw_stock WHERE sku=? AND location='tienda'", [ 'P' . $productId ] )->fetch( PDO::FETCH_ASSOC );
dw_check( $snapshot['locations'] > 0 && $stockRow['available'] === 0 && $stockRow['reserved'] === (int) isset( $success['web'] ),
	'DW-07 fotografía de la última unidad sin doble descuento' );
if ( isset( $success['web'] ) ) {
	BSC_Order_Stock::release( $webId, 'prueba', false );
} else {
	$won = wc_get_order( (int) $success['showroom'] );
	$line = array_key_first( $won->get_items() );
	$proof = [ 'order_id' => $won->get_id(), 'restock_items' => true, 'line_items' => [ $line => [ 'qty' => 1 ] ] ];
	BSC_Order_Stock::refund( 123, $proof );
	BSC_Order_Stock::refund( 123, $proof );
}
dw_check( BSC_Stock::get_stock( $productId )['tienda'] === 1, 'DW-07 unidad recuperada tras la carrera' );
BSC_Order_Stock::allocate( $webId, false );
BSC_Order_Stock::release( $webId, 'prueba', false );
BSC_Order_Stock::release( $webId, 'prueba', false );
dw_check( BSC_Stock::get_stock( $productId )['tienda'] === 1, 'DW-07 liberación repetida sin crear unidades' );
$sale = BSC_Order_Stock::showroom( [ [ 'id' => $productId, 'qty' => 1, 'source' => 'tienda' ] ], 'efectivo', 'Efectivo',
	[ 'name' => 'Prueba', 'email' => '', 'phone' => '', 'origin' => 'showroom' ], 'fixture-refund' );
dw_check( $sale instanceof WC_Order && BSC_Stock::get_stock( $productId )['tienda'] === 0, 'DW-07 venta presencial posterior' );
$proof = [ 'order_id' => $sale->get_id(), 'restock_items' => true, 'line_items' => [ array_key_first( $sale->get_items() ) => [ 'qty' => 1 ] ] ];
BSC_Order_Stock::refund( 124, $proof );
BSC_Order_Stock::refund( 124, $proof );
dw_check( BSC_Stock::get_stock( $productId )['tienda'] === 1, 'DW-07 reposición por devolución exactamente una vez' );
