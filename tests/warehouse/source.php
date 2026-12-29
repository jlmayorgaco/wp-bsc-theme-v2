<?php
declare(strict_types=1);
use BSC\Warehouse\Database;

require __DIR__ . '/contract.php';
define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );
require_once __DIR__ . '/../../plugins/bsc-business/warehouse/bootstrap.php';
require_once __DIR__ . '/../../plugins/bsc-business/store.php';
if ( getenv( 'BSC_DW_HOST' ) !== '127.0.0.1' || getenv( 'BSC_DW_DB' ) !== 'bsc_dw_test' ) {
	throw new RuntimeException( 'Solo laboratorio' );
}

final class TestStorage {
	public static bool $hpos;
	public static function custom_orders_table_usage_is_enabled(): bool {
		return self::$hpos;
	}
}
class_alias( TestStorage::class, 'Automattic\WooCommerce\Utilities\OrderUtil' );
$db = Database::connect( 'MIGRATOR' );
$wpdb = new class( $db->pdo ) {
	public string $prefix = 'sample_';
	public string $posts = 'sample_posts';
	public string $last_error = '';
	public function __construct( public PDO $pdo ) {}
	public function prepare( $sql, ...$params ) {
		return vsprintf( $sql, array_map( fn( $v ) => is_int( $v ) ? $v : $this->pdo->quote( $v ), $params ) );
	}
	public function get_results( $sql, $output ) {
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC );
	}
};
foreach ( [ true, false ] as $hpos ) {
	TestStorage::$hpos = $hpos;
	[ $table, $type, $parent, $stamp ] = $hpos ?
		[ 'sample_wc_orders', 'type', 'parent_order_id', 'date_updated_gmt' ] :
		[ 'sample_posts', 'post_type', 'post_parent', 'post_modified_gmt' ];
	$db->query( "CREATE TABLE $table (id BIGINT PRIMARY KEY, $type VARCHAR(40), $parent BIGINT, $stamp DATETIME)" );
	$db->query( "INSERT INTO $table VALUES (10,'shop_order',0,'2026-01-15'),(11,'shop_order',0,'2026-01-15'),
		(15,'shop_order_refund',10,'2026-01-16'),(20,'product',0,'2026-01-16'),(21,'shop_order',0,'2026-01-17')" );
	$end = '2026-01-17 00:00:00';
	$first = BSC_Business_Store::changes( '2026-01-15 00:00:00', 0, $end, 1 );
	$rest = BSC_Business_Store::changes( $first[0]['stamp'], $first[0]['source_id'], $end, 10 );
	dw_check( count( $first ) === 1 && $first[0]['source_id'] === 10 &&
		array_column( $rest, 'source_id' ) === [ 11, 15 ] && $rest[1]['order_id'] === 10, "DW-03 cursor SQL y padre en $table" );
}
