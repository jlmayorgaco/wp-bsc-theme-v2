<?php
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../plugins/bsc-business/assistance.php';
function current_user_can( $cap, $id = 0 ) { return $GLOBALS['allowed'] && ( 'manage_woocommerce' === $cap || ( 'edit_shop_order' === $cap && 1 === $id ) ); }
function wp_unslash( $s ) { return $s; }
function get_current_user_id() { return 7; }
function wp_verify_nonce( $nonce, $action ) { return 'valid' === $nonce && 'bsc_assistance_1' === $action; }
function wc_get_order( $id ) { return $GLOBALS['order']; }
function bsc_analytics_order_is_paid( $o ) { return $o->paid; }
function bsc_analytics_is_checkout_order( $o ) { return $o->web; }
class WC_Order {
	public $meta = array();
	public $paid = true;
	public $web = true;
	public function get_items() { return array(); }
	public function get_meta( $key, $single ) { return $this->meta[ $key ] ?? null; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
	public function save_meta_data() {}
}
function verify_help( bool $check, string $name ): void {
	if ( ! $check ) { throw new RuntimeException( $name ); }
	echo "PASS $name\n";
}
$order = new WC_Order();
$allowed = false;
$_POST = array( 'bsc_assistance_type' => 'assisted', 'bsc_assistance_minutes' => '9', 'bsc_assistance_nonce' => 'valid' );
BSC_Business_Assistance::save( 1 );
verify_help( ! $order->meta, 'Requires order capability' );
$allowed = true;
$_POST['bsc_assistance_nonce'] = 'invalid';
BSC_Business_Assistance::save( 1 );
verify_help( ! $order->meta, 'Requires nonce' );
$_POST['bsc_assistance_nonce'] = 'valid';
foreach ( array( 'web', 'paid' ) as $flag ) {
	$order->$flag = false;
	BSC_Business_Assistance::save( 1 );
	verify_help( ! $order->meta, "Requires $flag" );
	$order->$flag = true;
}
BSC_Business_Assistance::save( 1 );
$help = $order->get_meta( BSC_Business_Assistance::META, true );
verify_help( array( 'type' => 'assisted', 'minutes' => 9 ) === $help, 'Saves only reviewed type and minutes' );
$_POST['bsc_assistance_minutes'] = -3;
BSC_Business_Assistance::save( 1 );
verify_help( $help === $order->get_meta( BSC_Business_Assistance::META, true ), 'Invalid minutes preserve prior record' );
$_POST['bsc_assistance_type'] = 'autonomous';
BSC_Business_Assistance::save( 1 );
$solo = $order->get_meta( BSC_Business_Assistance::META, true );
verify_help( array( 'type' => 'autonomous', 'minutes' => 0 ) === $solo, 'Review replaces earlier classification' );
$_POST['bsc_assistance_type'] = 'unknown';
BSC_Business_Assistance::save( 1 );
verify_help( null === $order->get_meta( BSC_Business_Assistance::META, true ), 'Clears evidence' );
$log = $order->get_meta( BSC_Business_Assistance::LOG, true );
verify_help( 3 === count( $log ) && array( 'unknown', 'assisted', 'autonomous' ) === array_column( $log, 'from' )
	&& array( 7 ) === array_unique( array_column( $log, 'by' ) ) && 9 === $log[1]['from_minutes'], 'Logs who, when and the previous value of each change' );
BSC_Business_Assistance::save( 1 );
verify_help( 3 === count( $order->get_meta( BSC_Business_Assistance::LOG, true ) ), 'Unchanged review adds no log entry' );
$order->meta[ BSC_Business_Assistance::LOG ] = array_fill( 0, 25, array() );
$_POST['bsc_assistance_type'] = 'autonomous';
BSC_Business_Assistance::save( 1 );
verify_help( BSC_Business_Assistance::LOG_SIZE === count( $order->get_meta( BSC_Business_Assistance::LOG, true ) ), 'Log is capped' );
$_POST['bsc_assistance_type'] = 'unknown';
BSC_Business_Assistance::save( 1 );
$base = array( 'channel' => 'web', 'state' => 'actual', 'margin' => 40 );
$one = array( 'id' => 1, 'assistance' => $help ) + $base;
$r = BSC_Business_Assistance::summary( array(
	$one, $one, array( 'id' => 2, 'assistance' => $solo, 'state' => 'estimate' ) + $base,
	array( 'id' => 3, 'state' => 'pending', 'margin' => null ) + $base,
	array( 'id' => 4, 'channel' => 'showroom' ) + $base,
) );
verify_help( 3 === array_sum( array_column( $r, 'count' ) ) && 9 === $r['assisted']['minutes'], 'Unique paid web orders only' );
verify_help( 40 === $r['assisted']['margin'] && null === $r['autonomous']['margin'] && null === $r['unknown']['minutes'] && null === $r['unknown']['margin'], 'Neither inferred profit nor inferred assistance' );
