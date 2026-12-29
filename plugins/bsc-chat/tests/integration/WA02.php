<?php
/** Recuperación local de enlaces Wompi. Sin WordPress ni transporte. */
declare(strict_types=1);

use BSC\Chat\Infrastructure\Store\WompiCheckout as Wompi;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
require_once __DIR__ . '/../../src/Domain/Sales/OrderLink.php';
require_once __DIR__ . '/../../src/Infrastructure/Store/WompiCheckout.php';

final class BSC_DB_Lock {
	public static array $held = array();
	public static function run( string $key, callable $callback ) {
		self::$held[] = $key;
		return $callback();
	}
}
function bsc_get_wompi_gateway(): object { return (object) array( 'enabled' => 'yes' ); }
function bsc_wompi_event_secret(): string { return 'local'; }
function bsc_get_wompi_gateway_public_key(): string { return 'pub_test_local'; }
function bsc_get_wompi_gateway_integrity_key(): string { return 'test_integrity_local'; }
function bsc_wompi_environment(): string { return 'test'; }
function wc_get_order( int $id ): ?WC_Order { return 42 === $id ? $GLOBALS['order'] : null; }
final class WC_Order {
	public array $meta = array(
		'_bsc_chat_thread_id' => 'thread', '_bsc_chat_generation' => 2,
		'_bsc_chat_pay_until' => 1100, '_bsc_stock_reservation_expires' => 1800,
		'_bsc_chat_approved_cents' => 7500000,
	);
	public string $status = 'failed';
	public int $saves = 0;
	public array $items = array();
	public function get_created_via(): string { return 'bsc-whatsapp'; }
	public function get_meta( string $key ): mixed { return $this->meta[ $key ] ?? ''; }
	public function get_status(): string { return $this->status; }
	public function get_transaction_id(): string { return ''; }
	public function get_payment_method(): string { return 'wompi'; }
	public function get_currency(): string { return 'COP'; }
	public function get_date_paid(): ?int { return null; }
	public function needs_payment(): bool { return true; }
	public function get_total(): int { return 75000; }
	public function get_customer_id(): int { return 7; }
	public function read_meta_data( bool $force ): void {}
	public function get_items(): array { return $this->items; }
	public function update_meta_data( string $key, mixed $value ): void { $this->meta[ $key ] = $value; }
	public function save(): int { ++$this->saves; return 42; }
}
function wa02_check( bool $condition, string $label ): void {
	if ( ! $condition ) { throw new RuntimeException( $label ); }
}
$order = new WC_Order();
wa02_check( null === Wompi::message( 42, 'thread', 2, 1000 ) && null === Wompi::message( 42, 'thread', 2, 1000, 8 ), 'acceso vencido o cuenta distinta' );
wa02_check( null !== Wompi::message( 42, 'thread', 2, 1000, 7 ), 'failed con reserva activa' );
wa02_check( null === Wompi::message( 42, 'thread', 2, 1200, 7 ), 'enlace vencido no se materializa' );
wa02_check( ! Wompi::renew( 42, 'thread', 2, 8, 1200 ) && 0 === $order->saves, 'titular incorrecto' );
wa02_check( ! Wompi::renew( 42, 'otro', 2, 7, 1200 ) && ! Wompi::renew( 42, 'thread', 3, 7, 1200 ), 'hilo o generación incorrectos' );
wa02_check( Wompi::renew( 42, 'thread', 2, 7, 1200 ) && 1800 === $order->meta['_bsc_chat_pay_until'] && 1 === $order->saves, 'renovación limitada a reserva' );
$link = Wompi::message( 42, 'thread', 2, 1200, 7 );
wa02_check( is_string( $link ) && str_contains( $link, 'reference=42' ) && str_contains( $link, 'amount-in-cents=7500000' ), 'enlace del mismo pedido' );
wa02_check( Wompi::renew( 42, 'thread', 2, 7, 1201 ) && 1 === $order->saves && $link === Wompi::message( 42, 'thread', 2, 1200, 7 ), 'repetición sin nueva emisión' );
wa02_check( ! Wompi::renew( 42, 'thread', 2, 7, 1790 ), 'no solapar enlace próximo a vencer' );
wa02_check( in_array( 'payment-order:42', BSC_DB_Lock::$held, true ) && in_array( 'stock-order:42', BSC_DB_Lock::$held, true ), 'locks compartidos' );
foreach ( array( '_bsc_wompi_pending_id', '_bsc_wompi_approved_id', '_bsc_payment_review_required', '_bsc_stock_review_required', '_bsc_chat_review', '_bsc_chat_approved_cents', '_bsc_stock_reservation_expires' ) as $key ) {
	$order = new WC_Order();
	$order->meta[ $key ] = '_bsc_chat_approved_cents' === $key || '_bsc_stock_reservation_expires' === $key ? 0 : 'blocked';
	wa02_check( ! Wompi::renew( 42, 'thread', 2, 7, 1200 ) && null === Wompi::message( 42, 'thread', 2, 1000, 7 ) && 0 === $order->saves, $key );
}
$order = new WC_Order();
$order->items = array( new class {
	public function get_meta( string $key ): string { return '_bsc_stock_released' === $key ? 'released' : ''; }
} );
wa02_check( ! Wompi::renew( 42, 'thread', 2, 7, 1200 ) && null === Wompi::message( 42, 'thread', 2, 1000, 7 ), 'reserva parcialmente liberada' );
$order = new WC_Order();
$order->status = 'on-hold';
wa02_check( ! Wompi::renew( 42, 'thread', 2, 7, 1200 ), 'estado no cobrable' );
echo "WA02 correcto\n";
