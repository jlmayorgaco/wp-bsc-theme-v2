<?php
/**
 * VT11: canje de Bubble Points desde la conversación, sin WordPress.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Loyalty\ChatRedemption;
use BSC\Chat\Application\Sales\WhatsAppCheckout as Checkout;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
spl_autoload_register( static function ( string $name ): void {
	if ( str_starts_with( $name, 'BSC\\Chat\\' ) ) {
		require_once dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $name, 9 ) ) . '.php';
	}
} );

$passed = 0;
$failed = 0;
/**
 * Registra una comprobación.
 *
 * @param bool   $ok Resultado.
 * @param string $label Qué se comprueba.
 */
function vt11_check( bool $ok, string $label ): void {
	global $passed, $failed;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	$ok ? ++$passed : ++$failed;
}

/** Sistema de puntos simulado: saldo, débitos por identificador de solicitud y lecturas. */
final class Vt11Points {
	public bool $on = true;
	public ?int $customer = 7;
	public array $balance = array( 7 => 1200, 8 => 5000 );
	public array $by_request = array();
	public int $reads = 0;
	public int $debits = 0;
	public int $serial = 0;

	public function use_case(): ChatRedemption {
		return new ChatRedemption(
			fn(): bool => $this->on,
			fn(): ?int => $this->customer,
			function ( int $id ): int {
				++$this->reads;
				return $this->balance[ $id ] ?? 0;
			},
			fn(): array => array( array( 'points' => 1000, 'price' => 75000 ), array( 'points' => 1470, 'price' => 110000 ) ),
			function ( int $id, int $points, string $rid, int $expected ): array {
				if ( isset( $this->by_request[ $rid ] ) ) {
					$done = $this->by_request[ $rid ];
					return $done['owner'] === $id && $done['points'] === $points
						? array( 'ok' => true, 'code' => $done['code'], 'cents' => $done['cents'], 'points' => $points, 'balance' => $this->balance[ $id ], 'replay' => true )
						: array( 'ok' => false, 'error' => 'request_conflict' );
				}
				if ( $this->balance[ $id ] !== $expected ) {
					return array( 'ok' => false, 'error' => 'balance_changed' );
				}
				if ( $this->balance[ $id ] < $points ) {
					return array( 'ok' => false, 'error' => 'insufficient_points' );
				}
				$this->balance[ $id ] -= $points;
				++$this->debits;
				$this->by_request[ $rid ] = array( 'owner' => $id, 'points' => $points, 'code' => 'BSC_T' . count( $this->by_request ), 'cents' => 7500000 );
				return array( 'ok' => true, 'code' => $this->by_request[ $rid ]['code'], 'cents' => 7500000, 'points' => $points, 'balance' => $this->balance[ $id ], 'replay' => false );
			},
			fn(): string => sprintf( '00000000-0000-4000-8000-%012d', ++$this->serial )
		);
	}
}

// Intención y aceptación: solo frases explícitas.
vt11_check( 1000 === ChatRedemption::intent( 'Quiero usar 1.000 puntos' ) && 100 === ChatRedemption::intent( 'usar 100 puntos' ) && 1470 === ChatRedemption::intent( 'canjear 1470 bubble puntos' ), 'intención con y sin separador de miles' );
vt11_check( null === ChatRedemption::intent( '¿cuántos puntos tengo?' ) && null === ChatRedemption::intent( 'usar todos mis puntos' ), 'una pregunta no es un pedido de canje' );
vt11_check( ChatRedemption::accepted( 'Acepto canje' ) && ! ChatRedemption::accepted( 'sí' ) && ! ChatRedemption::accepted( 'acepto' ), 'solo «acepto canje» confirma' );

// Apagado por omisión: no se lee nada.
$points = new Vt11Points();
$points->on = false;
$off = $points->use_case()->propose( 1000, 100 );
vt11_check( 'off' === $off['status'] && 0 === $points->reads, 'bandera apagada: sin lectura de saldo' );

// Sin cuenta verificada se ofrece verificación y no se lee el saldo.
$points = new Vt11Points();
$points->customer = null;
$verify = $points->use_case()->propose( 1000, 100 );
vt11_check( 'verify' === $verify['status'] && str_contains( $verify['text'], 'verificación' ) && 0 === $points->reads, 'sin verificación: se ofrece verificar, sin saldo' );

// El chat no decide equivalencias: 100 puntos no es un tramo.
$points = new Vt11Points();
$tiers = $points->use_case()->propose( 100, 100 );
vt11_check( 'tiers' === $tiers['status'] && ! isset( $tiers['offer'] ) && str_contains( $tiers['text'], 'usar 1.000 puntos' ) && str_contains( $tiers['text'], '$75.000' ), '«usar 100 puntos» explica el tramo del programa' );

// Propuesta con saldo anterior, descuento y saldo previsto, del servidor.
$use = $points->use_case();
$offer = $use->propose( 1000, 100 );
vt11_check( 'review' === $offer['status'] && str_contains( $offer['text'], 'Saldo actual · 1.200' ) && str_contains( $offer['text'], '$75.000' ) && str_contains( $offer['text'], 'Saldo previsto · 200' ), 'propuesta: 1.200 → descuento $75.000 → 200' );
vt11_check( 0 === $points->debits && 1200 === $points->balance[7], 'proponer no descuenta nada' );

// Aceptar, reintentar y repetir el mensaje: un solo débito, mismo cupón.
$first = $use->accept( $offer['offer'], 200 );
$again = $use->accept( $offer['offer'], 210 );
vt11_check( 'redeemed' === $first['status'] && 200 === $first['balance'] && ! $first['replay'], 'aceptación explícita canjea' );
vt11_check( 'redeemed' === $again['status'] && $again['code'] === $first['code'] && $again['replay'] && 1 === $points->debits && 200 === $points->balance[7], 'repetición: mismo cupón, un solo débito' );

// Un segundo carrito con otra propuesta compite por el saldo restante.
$second = $use->propose( 1000, 300 );
vt11_check( 'short' === $second['status'] && 1 === $points->debits, 'segundo intento de 1.000 con 200: sin canje' );

// Otra cuenta o una sesión no verificada no pueden aceptar la propuesta.
$points->customer = 8;
$foreign = $use->accept( $offer['offer'], 220 );
$points->customer = null;
$anonymous = $use->accept( $offer['offer'], 220 );
vt11_check( 'verify' === $foreign['status'] && 'verify' === $anonymous['status'] && 5000 === $points->balance[8] && 1 === $points->debits, 'otra cuenta o sin verificar: rechazado' );

// Caducidad y saldo cambiado.
$points = new Vt11Points();
$use = $points->use_case();
$offer = $use->propose( 1000, 100 );
vt11_check( 'expired' === $use->accept( $offer['offer'], 100 + ChatRedemption::TTL + 1 )['status'] && 0 === $points->debits, 'propuesta vencida no canjea' );
$points->balance[7] = 1500;
vt11_check( 'changed' === $use->accept( $offer['offer'], 200 )['status'] && 0 === $points->debits, 'saldo distinto al mostrado no canjea' );
$tampered = $offer['offer'];
$tampered['c'] = 8;
$points->customer = 8;
vt11_check( 'changed' === $use->accept( $tampered, 200 )['status'] && 0 === $points->debits, 'propuesta con otra dueña y otro saldo no canjea' );

// Compra en WhatsApp: el cupón del canje entra al pedido una sola vez.
$thread = new Conversation( 'thread', 'identity', 1 );
$item = new ProductOffer( 18, null, null, 'bodega', true, new Money( 12000000, 'COP' ), 'Protector', 'https://example.org/a' );
$cart = new Cart( 'cart', 'thread', 1, array( new CartLine( $item, 1 ) ) );
$saved = array( 'name' => 'Laura Demo', 'city' => 'Bogotá', 'address' => 'Calle 10 # 20-30' );
/**
 * Recorre la conversación y devuelve la última respuesta.
 *
 * @param list<string> $texts Mensajes de la clienta.
 * @param ChatRedemption|null $use Canje.
 * @param array $seen Cupones recibidos por el cotizador y por el pedido.
 */
function vt11_walk( array $texts, ?ChatRedemption $use, array &$seen, Conversation $thread, Cart $cart, array $saved ): array {
	$rows = array();
	$out = array( 'event' => Checkout::start( $thread, $cart, 100, 'buyer' ), 'text' => Checkout::START );
	foreach ( $texts as $text ) {
		$rows[] = new Message( count( $rows ) + 1, 'system', 'event', $out['event'], Delivery::Internal );
		$rows[] = new Message( count( $rows ) + 1, 'bot', 'text', $out['text'], Delivery::Delivered );
		$rows[] = new Message( count( $rows ) + 1, 'customer', 'text', $text, Delivery::Received );
		$out = Checkout::advance( $thread, $cart, $rows, 110 + count( $rows ), 'buyer', false,
			static function ( array $fields ) use ( &$seen ): array {
				$seen['price'][] = $fields['coupon'] ?? '';
				$discount = isset( $fields['coupon'] ) ? 75000 : 0;
				return array( 'digest' => hash( 'sha256', serialize( $fields ) ), 'text' => 'Descuento · $' . number_format( $discount, 0, ',', '.' ) );
			},
			static function ( array $fields ) use ( &$seen ): int {
				$seen['order'][] = $fields['coupon'] ?? '';
				return 1;
			},
			$saved,
			$use
		);
		if ( ! isset( $out['event'] ) ) {
			break;
		}
	}
	return $out;
}
$points = new Vt11Points();
$seen = array();
$out = vt11_walk( array( 'sí', 'usar guardada', 'usar 1.000 puntos' ), $points->use_case(), $seen, $thread, $cart, $saved );
vt11_check( str_contains( $out['text'], 'Saldo previsto · 200' ) && str_contains( $out['event'], '"rid"' ) && 0 === $points->debits, 'en la revisión, «usar 1.000 puntos» muestra la propuesta sin descontar' );
vt11_check( ! preg_match( '/Laura|Calle|Bogotá/', $out['event'] ), 'el marcador no guarda datos de entrega' );
$seen = array();
$out = vt11_walk( array( 'sí', 'usar guardada', 'usar 1.000 puntos', 'acepto canje', 'acepto canje', 'confirmo el pedido' ), $points->use_case(), $seen, $thread, $cart, $saved );
$code = $seen['order'][0] ?? '';
vt11_check( 1 === ( $out['order'] ?? 0 ) && str_starts_with( $code, 'BSC_T' ) && 1 === count( $seen['order'] ), 'el pedido confirmado lleva el cupón del canje una vez' );
vt11_check( 1 === $points->debits && 200 === $points->balance[7], 'doble «acepto canje»: un solo débito' );
vt11_check( in_array( $code, $seen['price'], true ) && 1 === count( array_unique( array_filter( $seen['price'] ) ) ), 'el cotizador recibe siempre el mismo cupón' );
$seen = array();
$points = new Vt11Points();
$out = vt11_walk( array( 'sí', 'usar guardada', 'usar 1.000 puntos', 'acepto canje', 'usar 1.000 puntos' ), $points->use_case(), $seen, $thread, $cart, $saved );
vt11_check( str_contains( $out['text'] ?? '', 'no se acumulan' ), 'un segundo canje en el mismo pedido se rechaza' );
$seen = array();
$points = new Vt11Points();
$out = vt11_walk( array( 'sí', 'usar guardada', 'usar 1.000 puntos', 'acepto canje', 'quitar cupón', 'confirmo el pedido' ), $points->use_case(), $seen, $thread, $cart, $saved );
vt11_check( array( '' ) === ( $seen['order'] ?? array() ), '«quitar cupón» deja el pedido sin el descuento' );

// Sin el caso de uso, la conversación de compra queda como antes.
$seen = array();
$points = new Vt11Points();
$out = vt11_walk( array( 'sí', 'usar guardada', 'usar 1.000 puntos' ), null, $seen, $thread, $cart, $saved );
vt11_check( isset( $out['event'] ) && ! str_contains( $out['event'], '"bp"' ) && 0 === $points->reads, 'sin canje conectado: «usar puntos» no cambia nada' );

echo "VT11: {$passed} PASS, {$failed} FAIL\n";
exit( $failed > 0 ? 1 : 0 );
