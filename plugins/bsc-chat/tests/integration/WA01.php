<?php
/** Conversación de WhatsApp sin contactos, compras ni pagos externos. */
declare(strict_types=1);

use BSC\Chat\Application\Assistant\ThreadMemory;
use BSC\Chat\Application\Sales\WhatsAppCheckout as Checkout;
use BSC\Chat\Application\Sales\WhatsAppOptions as Options;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Store\WompiCheckout as Wompi;
use BSC\Chat\Infrastructure\Store\WhatsAppOrder;
use BSC\Chat\Infrastructure\Security\Encryption;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
spl_autoload_register( static function ( string $name ): void {
	if ( str_starts_with( $name, 'BSC\\Chat\\' ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $name, 9 ) ) . '.php';
	}
} );
function wa_check( bool $ok, string $reason ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $reason );
	}
}

// Dobles del checkout de Wompi. Se excluyen tarjetas, claves reales y cualquier acceso HTTP.
function bsc_get_wompi_gateway(): object { return (object) array( 'enabled' => 'yes' ); }
function bsc_wompi_event_secret(): string { return 'events-test-only'; }
function bsc_get_wompi_gateway_public_key(): string { return 'pub_test_local'; }
function bsc_get_wompi_gateway_integrity_key(): string { return 'test_integrity_local'; }
function bsc_wompi_environment(): string { return 'test'; }
function get_woocommerce_currency(): string { return 'COP'; }
function wc_tax_enabled(): bool { return false; }
function get_option( string $key ): string { return 'woocommerce_enable_guest_checkout' === $key ? ( $GLOBALS['guest'] ?? 'yes' ) : ''; }
function apply_filters( string $key, bool $fallback ): bool {
	return 'bsc_chat_whatsapp_consumer_ready' === $key && ! empty( $GLOBALS['issuer'] );
}
function get_userdata( int $customer ): object { return (object) array( 'user_email' => 'demo@example.org' ); }
function is_email( string $email ): bool { return (bool) filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function get_user_meta( int $id, string $key ): string {
	if ( str_starts_with( $key, 'shipping_' ) ) {
		return $GLOBALS['profile'][ $key ] ?? '';
	}
	return array( 'billing_first_name' => 'Laura', 'billing_last_name' => 'Demo', 'billing_cedula' => 5 === $id ? '12345678' : '' )[ $key ] ?? '';
}
function WC(): object {
	return new class {
		public function checkout(): self { return $this; }
		public function get_checkout_fields(): array { return ( $GLOBALS['extra'] ?? array() ) + array( 'billing_cedula' => array( 'required' => true ) ); }
	};
}
function wc_get_order( int $id ): ?WC_Order { return 79 === $id ? $GLOBALS['order'] : null; }
function bsc_normalize_shipping_text( string $value ): string { return strtolower( str_replace( ',', '', $value ) ); }
class WC_Order {
	public array $meta = array(
		'_bsc_chat_thread_id' => 'thread', '_bsc_chat_generation' => 1,
		'_bsc_chat_pay_until' => 1900, '_bsc_stock_reservation_expires' => 2000,
		'_bsc_chat_approved_cents' => 7500000,
	);
	public function get_created_via(): string { return 'bsc-whatsapp'; }
	public function get_customer_id(): int { return 0; }
	public function get_meta( string $key ): mixed { return $this->meta[ $key ] ?? ''; }
	public function get_status(): string { return 'pending'; }
	public function get_transaction_id(): string { return ''; }
	public function get_payment_method(): string { return 'wompi'; }
	public function get_currency(): string { return 'COP'; }
	public function get_date_paid(): ?int { return null; }
	public function needs_payment(): bool { return true; }
	public function get_total(): int { return 75000; }
}

$thread = new Conversation( 'thread', 'identity', 1 );
$first = new ProductOffer( 18, null, null, 'bodega', true, new Money( 3900000, 'COP' ), 'Protector', 'https://example.org/a' );
$second = new ProductOffer( 21, 22, null, 'bodega', true, new Money( 6500000, 'COP' ), 'Crema', 'https://example.org/b' );
$cart = new Cart( 'cart', 'thread', 1, array( new CartLine( $second, 1 ) ) );
$options = array(
	new Message( 1, 'system', 'event', Options::remember( $thread, array( $first, $second ), 1000 ), Delivery::Internal ),
	new Message( 2, 'bot', 'text', 'Protector y crema', Delivery::Delivered ),
	new Message( 3, 'customer', 'text', 'Dame la segunda', Delivery::Received ),
);
$choose = static fn( string $text, int $time = 1100 ) => Options::selection( $thread, null, $text, $time, static fn() => $options );
wa_check( 22 === $choose( 'Dame la segunda' )['quote'][0]['variation_id'], 'perdió la variante' );
wa_check( null === $choose( 'ese' ) && null === $choose( 'el segundo', 2000 ) && null === $choose( 'el primero pero no sé' ), 'elección dudosa' );

$history = array(
	new Message( 1, 'system', 'event', Checkout::start( $thread, $cart, 1000, 'buyer' ), Delivery::Internal ),
	new Message( 2, 'bot', 'text', Checkout::START, Delivery::Sent ),
);
$total = 75000;
$placed = 0;
$price = static function ( array $fields ) use ( &$total ): array {
	if ( isset( $fields['coupon'] ) && 'DEMO10' !== $fields['coupon'] ) {
		return array( 'invalid' => 'coupon' );
	}
	return array( 'text' => "Total $total COP", 'digest' => hash( 'sha256', json_encode( $fields ) . $total ) );
};
$place = static function ( array $fields ) use ( &$placed ): int {
	wa_check( 'Calle 10 # 34-56' === $fields['address'] && 'DEMO10' === $fields['coupon'], 'datos anteriores' );
	++$placed;
	return 79;
};
$send = static function ( string $text, bool $save = true, string $buyer = 'buyer', int $now = 1100 ) use ( &$history, $thread, $cart, $price, $place ): array {
	$rows = $history;
	$rows[] = new Message( count( $rows ) + 1, 'customer', 'text', $text, Delivery::Received );
	$out = Checkout::advance( $thread, $cart, $rows, $now, $buyer, true, $price, $place );
	if ( $save ) {
		if ( isset( $out['event'] ) ) {
			wa_check( ! preg_match( '/Calle|Laura|correo|example|DEMO10/i', $out['event'] ), 'PII en evento' );
			$rows[] = new Message( count( $rows ) + 1, 'system', 'event', $out['event'], Delivery::Internal );
			$rows[] = new Message( count( $rows ) + 1, 'bot', 'text', $out['text'], Delivery::Sent );
		} elseif ( isset( $out['order'] ) ) {
			$rows[] = new Message( count( $rows ) + 1, 'bot', 'link', 'wompi-' . $out['order'], Delivery::Sent );
		} else {
			throw new RuntimeException( 'derivación inesperada' );
		}
		$history = $rows;
	}
	return $out;
};
wa_check( isset( $send( 'No, gracias', false )['review'] ), 'consentimiento' );
$send( 'Sí, autorizo' );
$grouped = $send( "Nombre: Laura Demo\nCiudad: Medellín, Antioquia\nDirección: Calle 10 # 34-56\nCorreo: demo@example.org", false );
wa_check( str_contains( $grouped['text'], 'Total' ), 'datos juntos en un mensaje' );
$send( 'Me llamo Laura Demo' );
$send( 'Medellín, Antioquia' );
wa_check( isset( $send( 'mi cédula es 123456789', false )['review'] ), 'identificador sensible' );
$send( 'Carrera 8 # 44-15' );
$send( 'demo@example.org' );
wa_check( str_contains( $send( 'Cupón MALO' )['text'], 'No pude aplicar' ), 'cupón rechazado' );
$send( 'Cupón DEMO10' );
$send( 'Cambiar dirección' );
$send( 'Calle 10 # 34-56' );
$send( 'Sí' );
wa_check( isset( $send( 'no confirmo', false )['review'] ), 'confirmación negada' );
wa_check( 0 === $placed, 'un sí genérico no crea pedidos' );
wa_check( isset( $send( 'Confirmo el pedido', false, 'otro' )['review'] ), 'cambio de identidad' );
wa_check( isset( $send( 'Confirmo el pedido', false, 'buyer', 2900 )['review'] ), 'cotización vencida' );
$total = 81000;
wa_check( str_contains( $send( 'Confirmo el pedido' )['text'], '81000' ) && ! $placed, 'cambio sin reconfirmación' );
wa_check( 79 === $send( 'Confirmo el pedido' )['order'] && 1 === $placed, 'pedido' );
$history[] = new Message( count( $history ) + 1, 'customer', 'text', 'Confirmo el pedido', Delivery::Received );
wa_check( null === Checkout::pending( $history ), 'pedido duplicado' );
wa_check( ! str_contains( serialize( ThreadMemory::without_checkout( $history ) ), 'Calle' ), 'datos al modelo' );
$places = array( 'A' => array( 'Villa (A)' ), 'B' => array( 'Villa (B)' ) );
wa_check( null === WhatsAppOrder::destination( 'Villa', $places ) && 'B' === WhatsAppOrder::destination( 'Villa, B', $places )['state'], 'municipio ambiguo' );
$crypto = new Encryption( 'v1', array( 'v1' => random_bytes( 32 ) ), random_bytes( 32 ) );
wa_check( null === WhatsAppOrder::buyer( 'otro', 5, false, $crypto ), 'celular inválido' );
putenv( 'BSC_CHAT_WHATSAPP_CONSUMER=0' );
$issuer = true;
wa_check( null === WhatsAppOrder::buyer( '573000000000', null, false, $crypto ), 'invitada sin datos de facturación' );
putenv( 'BSC_CHAT_WHATSAPP_CONSUMER=1' );
$issuer = false;
wa_check( null === WhatsAppOrder::buyer( '573000000000', null, false, $crypto ), 'facturador sin habilitar' );
$issuer = true;
$guest = 'no';
wa_check( null === WhatsAppOrder::buyer( '573000000000', null, false, $crypto ), 'invitadas deshabilitadas en Woo' );
$guest = 'yes';
$extra = array( 'billing_unknown' => array( 'required' => true ) );
wa_check( null === WhatsAppOrder::buyer( '573000000000', null, false, $crypto ), 'no omitir otros requisitos de facturación' );
$extra = array();
$profile = array( 'shipping_first_name'=>'Sol', 'shipping_last_name'=>'Demo', 'shipping_address_1'=>'Calle 10 # 10-10', 'shipping_country'=>'CO', 'shipping_city'=>'Medellín (ANT)', 'shipping_state'=>'Antioquia' );
$visitor = WhatsAppOrder::buyer( '573000000000', null, false, $crypto );
wa_check( $visitor?->checkout()['consumer'] && $visitor->needs_email() && ! $visitor->saved_shipping(), 'invitada sin acceso a perfil' );
$member = WhatsAppOrder::buyer( '573000000000', 5, false, $crypto );
wa_check( ! $member->checkout()['consumer'] && 'Medellín, Antioquia' === $member->saved_shipping()['city'], 'destino verificado' );
$profile['shipping_address_1'] = 'Carrera 1 # 20-15';
wa_check( $member->binding() !== WhatsAppOrder::buyer( '573000000000', 5, false, $crypto )->binding(), 'cambió dirección guardada' );
putenv( 'BSC_CHAT_WHATSAPP_CONSUMER' );
wa_check( null === WhatsAppOrder::buyer( '573000000000', 6, false, $crypto ), 'cuenta sin cédula guardada' );
wa_check( false === WhatsAppOrder::buyer( '573000000000', 5, false, $crypto )?->needs_email(), 'cuenta verificada' );
$order = new WC_Order();
$link = Wompi::message( 79, 'thread', 1, 1000 );
wa_check( null === Wompi::message( 79, 'thread', 1, 1000, 5 ), 'cambio de titular antes de entregar el enlace' );
wa_check( is_string( $link ) && str_contains( $link, 'https://checkout.wompi.co/p/?' ) && ! str_contains( $link, 'test_integrity_local' ), 'enlace de pago' );
parse_str( explode( '?', $link, 2 )[1], $query );
wa_check( '79' === $query['reference'] && '7500000' === $query['amount-in-cents'] && 'COP' === $query['currency'] &&
	hash( 'sha256', '797500000COP1970-01-01T00:31:40.000Ztest_integrity_local' ) === $query['signature:integrity'], 'firma, importe y vencimiento' );
wa_check( null === Wompi::message( 79, 'otro', 1, 1000 ) && null === Wompi::message( 79, 'thread', 2, 1000 ) && null === Wompi::message( 79, 'thread', 1, 1899 ), 'enlace cruzado o vencido' );
foreach ( array( '_bsc_payment_review_required', '_bsc_wompi_pending_id', '_bsc_wompi_approved_id', '_bsc_chat_approved_cents' ) as $key ) {
	$order = new WC_Order();
	$order->meta[ $key ] = '1';
	wa_check( null === Wompi::message( 79, 'thread', 1, 1000 ), 'cobro indebido' );
}
echo "OK WA01\n";
