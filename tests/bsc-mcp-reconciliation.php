<?php
/** Isolated provider stub for BSC-10. No WordPress, credentials or external requests. */
if ( PHP_SAPI !== 'cli' ) {
	exit;
}
define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/plugins/bsc-mcp/reconciliation.php';

final class WC_Order {
	public function __construct( public int $id, public string $tx, public string $pending = '', public bool $verified = false ) {}
	public function get_id() { return $this->id; }
	public function get_date_created() { return new DateTimeImmutable( '-' . $this->id . ' days' ); }
	public function get_transaction_id() { return $this->tx; }
	public function get_currency() { return 'COP'; }
	public function get_total() { return 25000; }
	public function get_meta( $key, $single ) {
		if ( '_bsc_wompi_receipt_stage' === $key ) {
			return match ( $this->id ) { 2 => 'prepared', 15 => 'checkout', default => 'other' };
		}
		return '_bsc_wompi_pending_id' === $key ? $this->pending : ( $this->verified ? $this->tx : '' );
	}
}
final class Wompi_Portal_Pagos_Main {
	public static bool $test = false;
	public static function get_setting( $name ) {
		return 'testmode' === $name ? ( self::$test ? 'yes' : 'no' ) : 'prv_prod_' . 'fixture';
	}
}
function wc_get_order_notes( $args ) {
	return 3 === $args['order_id'] ? array(
		(object) array( 'content' => 'Intento Wompi no aprobado: rejected-3. Estado cambiado.' ),
		(object) array( 'content' => 'Intento Wompi no aprobado: rejected-3' ),
		(object) array( 'content' => 'No consultar este ID: wrong' ),
	) : array();
}
function is_wp_error( $result ) { return false === $result; }
function wp_remote_retrieve_response_code( $result ) { return $result[0]; }
function wp_remote_retrieve_body( $result ) { return $result[1]; }
function wp_safe_remote_get( $url, $args ) {
	global $calls;
	++$calls;
	if ( ! str_starts_with( $url, 'https://production.wompi.co/v1/transactions/' )
		|| ! $args['sslverify'] || $args['redirection'] || $args['timeout'] > 3 || ! isset( $args['headers']['Authorization'] ) ) {
		throw new RuntimeException( 'Invalid gateway request' );
	}
	$id = basename( $url );
	[ $kind, $order ] = explode( '-', $id );
	if ( 'down' === $kind ) { return false; }
	if ( 'denied' === $kind ) { return array( 401, 'private' ); }
	$tx = array(
		'reference' => $order,
		'id' => 'wrong' === $kind ? 'unexpected' : $id,
		'amount_in_cents' => 'amount' === $kind ? 5 : 2500000,
		'currency' => 'currency' === $kind ? 'USD' : 'COP',
		'payment_link_id' => 'link' === $kind ? 'private' : null,
		'status' => match ( $kind ) {
			'rejected' => 'DECLINED',
			'pending' => 'PENDING',
			'void' => 'VOIDED',
			default => 'APPROVED',
		},
		'status_message' => 'Tu banco no pudo autenticar la transacción. private@example.invalid',
	);
	return array( 200, json_encode( array( 'data' => $tx ) ) );
}
$calls = $checks = 0;
$assert = static function ( $result ) use ( &$checks ) {
	if ( ! $result ) { throw new RuntimeException( "Check $checks failed" ); }
	++$checks;
};
$run = static fn( $rows, $page = 1 ) => BSC\MCP\Reconciliation::page(
	$rows, $page, static fn( $o ) => $o->id > 0, static fn( $o ) => $o->verified
);
$rows = array(
	new WC_Order( 0, 'excluded-0' ),
	new WC_Order( 1, 'verified-1', '', true ),
	new WC_Order( 2, '' ),
	new WC_Order( 3, '' ),
	new WC_Order( 4, 'unrecorded-4' ),
	new WC_Order( 5, 'rejected-5', 'pending-5' ),
	new WC_Order( 6, 'approved-6', 'other-6' ),
	new WC_Order( 7, 'amount-7' ),
	new WC_Order( 8, 'down-8' ),
);
$before = serialize( $rows );
$a = $run( $rows );
$assert( 4 === $a['orders'] && 2 === $a['next_page'] && 3 === $calls );
foreach ( array( 'matched_paid', 'no_id', 'declined', 'approved_not_recorded' ) as $name ) {
	$assert( 1 === $a['totals'][ $name ] );
}
$assert( 1 === $a['reasons']['authentication'] );
$assert( 4 === $a['age_groups']['h24']['eligible'] && 1 === $a['age_groups']['h24']['no_id'] && 0 === $a['age_groups']['d7']['eligible'] );
$assert( array( 'checkout' => 0, 'prepared' => 1, 'unknown' => 0 ) === $a['no_id_stages'] );
$assert( ! preg_match( '/private|fixture|verified-1|rejected-3|unrecorded-4/', json_encode( $a ) ) );
$b = $run( $rows, 2 );
$assert( 4 === $b['orders'] && null === $b['next_page'] && 2 === $b['retries'] );
foreach ( array( 'pending', 'multiple_approved', 'mismatch', 'unknown' ) as $name ) {
	$assert( 1 === $b['totals'][ $name ] );
}
$assert( serialize( $rows ) === $before );
$c = $run( array( new WC_Order( 9, 'denied-9' ), new WC_Order( 10, 'wrong-10' ), new WC_Order( 11, 'link-11' ), new WC_Order( 12, 'currency-12' ) ) );
$assert( 3 === $c['incomplete'] && 1 === $c['attempts']['payment_link'] && 1 === $c['totals']['mismatch'] );
$d = $run( array( new WC_Order( 13, 'void-13' ), new WC_Order( 14, 'tx-17' ), new WC_Order( 15, '../../bad' ) ) );
$assert( 1 === $d['totals']['voided'] && 1 === $d['totals']['mismatch'] && 1 === $d['totals']['no_id'] );
$assert( 1 === $d['no_id_stages']['checkout'] );
$assert( 1 === $run( array( new WC_Order( 16, '' ) ) )['no_id_stages']['unknown'] );
Wompi_Portal_Pagos_Main::$test = true;
$n = $calls;
$assert( 3 === $run( $rows )['totals']['unknown'] && $calls === $n );
echo "$checks read-only reconciliation checks passed\n";
