<?php
declare(strict_types=1);

use BSC\Warehouse\Projector;

require_once __DIR__ . '/contract.php';
define( 'ABSPATH', __DIR__ );
require_once __DIR__ . '/../../inc/analytics/orders.php';
require_once __DIR__ . '/../../plugins/bsc-business/warehouse/bootstrap.php';
require_once __DIR__ . '/../../plugins/bsc-business/economics.php';
require_once __DIR__ . '/../../plugins/bsc-business/ledger.php';

function bsc_is_wompi_gateway_id( $id ) { return 'wompi' === $id; }
function sanitize_key( $key ) { return strtolower( $key ); }
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['dw_products'][ $id ][ $key ] ?? ''; }
function get_metadata( $type, $id, $key, $single = false ) { return 'order_item' === $type ? $GLOBALS['dw_items'][ $id ][ $key ] ?? '' : ''; }

class TestItem {
	public array $meta = [];
	public function __construct( public int $product, public int $qty, public string $total ) {}
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function get_quantity() { return $this->qty; }
	public function get_total() { return $this->total; }
	public function get_subtotal() { return $this->total; }
	public function get_product_id() { return $this->product; }
	public function get_variation_id() { return 0; }
}

class WC_Order {
	public array $meta = [ '_bsc_wompi_approved_id' => 'approved' ];
	public array $items = [];
	public array $refunds = [];
	public array $refunded = [];
	public string $method = 'wompi';
	public string $via = 'checkout';
	public string $status = 'processing';
	public string $total = '210000';
	public string $shipping = '10000';
	public string $date = '2026-01-23T12:00Z';
	public function __construct( public int $id ) {
		$this->items[11] = new TestItem( 1, 1, '120000' );
		$this->items[12] = new TestItem( 2, 2, '80000' );
		$this->items[12]->meta['_bsc_workshop_id'] = 42;
	}
	public function get_id() { return $this->id; }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function get_total() { return $this->total; }
	public function get_amount() { return $this->total; }
	public function get_payment_method() { return $this->method; }
	public function get_transaction_id() { return 'approved'; }
	public function get_shipping_total() { return $this->shipping; }
	public function get_total_tax() { return '0'; }
	public function get_items() { return $this->items; }
	public function get_qty_refunded_for_item( $id ) { return -( $this->refunded[ $id ] ?? 0 ); }
	public function get_fees() { return []; }
	public function get_created_via() { return $this->via; }
	public function get_type() { return 'shop_order'; }
	public function get_currency() { return 'COP'; }
	public function get_date_paid() { return new DateTimeImmutable( $this->date ); }
	public function get_date_created() { return $this->get_date_paid(); }
	public function get_refunds() { return $this->refunds; }
	public function is_paid() { return 'processing' === $this->status || 'completed' === $this->status; }
	public function has_status( $status ) { return in_array( $this->status, (array) $status, true ); }
}

function refund_fixture( int $id ): WC_Order {
	$r = new WC_Order( $id );
	$r->total = '20000';
	$r->shipping = '0';
	$r->date = '2026-02-01T05:00:01Z';
	$r->items = [ 71 => new TestItem( 1, 0, '-20000' ) ];
	$r->items[71]->meta['_refunded_item_id'] = 11;
	return $r;
}

$test = new WC_Order( 1 );
$test->total = '0';
dw_check( Projector::project( $test )['excluded']['reason'] === 'free', 'DW-01 gratuito excluido' );
$test->total = '210000';
$test->meta = [];
dw_check( !Projector::project( $test )['events'], 'DW-03 Wompi sin acreditar' );
$test->meta['_bsc_wompi_approved_id'] = 'other';
dw_check( !Projector::project( $test )['events'], 'DW-03 aprobación de otra transacción excluida' );
$test->meta['_bsc_wompi_approved_id'] = 'approved';
$test->status = 'failed';
dw_check( Projector::project( $test )['excluded']['reason'] === 'unverified', 'DW-03 intento fallido con datos contradictorios pendiente de revisión' );
$test->status = 'processing';
$test->refunds = [ refund_fixture( 15 ), refund_fixture( 16 ) ];
$events = Projector::project( $test )['events'];
dw_check( 3 === count( $events ) && isset( $events['1:refund-16'] ) && $events['1:refund-15']['row']['net'] === -2000000, 'DW-03 dos devoluciones con monto igual' );
$r = refund_fixture( 17 );
$r->total = '40000';
$r->items[71] = new TestItem( 2, -1, '-40000' );
$r->items[71]->meta['_refunded_item_id'] = 12;
$test->refunds = [ $r ];
$events = Projector::project( $test )['events'];
dw_check( array_sum( array_column( array_column( $events, 'row' ), 'seats' ) ) === 1 && $events['1:refund-17']['row']['workshops'] === -4000000 && $events['1:sale']['row']['baskets'] === 1, 'DW-04 resuelve plaza por línea original' );
$r->items = [];
dw_check( Projector::project( $test )['events']['1:refund-17']['row']['issues'] === 1, 'DW-04 devolución sin desglose' );
$test = new WC_Order( 2 );
$test->method = 'transferencia';
$test->via = 'admin';
$test->meta = [ '_bsc_is_showroom_sale' => 1 ];
dw_check( !Projector::project( $test )['events'], 'DW-05 transferencia no acreditada' );
$bank = [ 'sale' => [ 'amount' => 21000000, 'paid_utc' => '2026-01-23 12:00:00' ] ];
$physical = Projector::project( $test, $bank )['events']['2:sale']['row'];
dw_check( 'unknown' === $physical['origin'] && 'showroom' === $physical['channel'], 'DW-05 origen no supuesto' );
$test->method = 'abono';
$test->status = 'abono-pendiente';
$test->meta['_bsc_showroom_initial_paid_at'] = strtotime( '2026-01-21T13:00Z' );
$test->meta['_bsc_showroom_initial_paid'] = 50000;
$test->items[11]->meta = [ '_bsc_showroom_deposit_amount' => 50000, '_bsc_showroom_deposit_method' => 'efectivo' ];
$advance = Projector::project( $test );
dw_check( count( $advance['events'] ) === 1 && $advance['events']['2:item-11']['row']['net'] === 0 && $advance['events']['2:item-11']['row']['cash'] === 5000000, 'DW-05 abono sin venta' );
$test->meta['_bsc_showroom_final_payment'] = [ 'amount' => '160000', 'method' => 'tarjeta', 'paid_at' => strtotime( $test->date ) ];
$test->status = 'completed';
$rows = array_column( Projector::project( $test )['events'], 'row' );
$wa = new WC_Order( 3 );
$wa->via = 'bsc-whatsapp';
$chat = Projector::project( $wa )['events']['3:sale']['row'];
dw_check( 'chat' === $chat['channel'] && array_sum( array_column( $rows, 'cash' ) ) === 21000000 &&
	array_sum( array_column( $rows, 'orders' ) ) + $physical['orders'] + $chat['orders'] === 3, 'DW-05 chat, transferencia y abonos sin doble cierre' );

require __DIR__ . '/regressions.php';
