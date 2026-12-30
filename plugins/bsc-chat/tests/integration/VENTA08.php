<?php
/**
 * Envío y perfil opcional en el checkout (VENTA08): datos sintéticos, sin red, sin base de datos y sin escribir en la tienda.
 *
 * Recorre `BindOrder::validate()` (la ruta que `WooOrders::register()` cuelga de `woocommerce_after_checkout_validation`)
 * con un carrito doble que también cumple `CheckoutData`, y `ProfileChoice` con `VerifyCustomer` real y almacenes dobles.
 *
 * Cubre: sin perfil la compra termina (invitada); aceptar solo emite un desafío (una vez) y nunca asocia por coincidencia de
 * correo; cambiar de dirección sin cambiar la tarifa no bloquea; una tarifa distinta pide confirmar el total nuevo una vez;
 * con un pedido pendiente por reutilizar exige revisión; ninguna dirección llega a las llamadas registradas; el fallo de lectura
 * no frena el checkout; todo se repite igual desde un estado limpio y tras una interrupción.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\BindOrder;
use BSC\Chat\Application\Sales\ProfileChoice;
use BSC\Chat\Application\Sales\VerifyCustomer;
use BSC\Chat\Domain\Sales\OrderLink;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Store\WooCheckout;
use BSC\Chat\Admin\PrivacyEraser;
use BSC\Chat\Application\Operations\Retention;
use BSC\Chat\Http\VerificationPage;
use BSC\Chat\Infrastructure\Store\ShippingRelease;
use BSC\Chat\Ports\PrivacyStore;
use BSC\Chat\Infrastructure\Store\WooOrders;
use BSC\Chat\Infrastructure\Store\WooProfile;
use BSC\Chat\Ports\CheckoutData;
use BSC\Chat\Ports\OrderStore;
use BSC\Chat\Ports\StoreCart;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

const V8_ADDRESS = 'Calle 123 numero 45-67 Apto 801';

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function v8_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** @param string $key Clave. @return string UUID v4 sintético. */
function v8_uuid( string $key ): string {
	$h = md5( 'venta08|' . $key );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

/** Carrito doble: solo lo que cambia el envío. La dirección vive aquí dentro y nunca debe salir. */
final class V8Cart implements StoreCart, CheckoutData {
	/** @var array<int,string> */
	public array $calls = array();
	public int $cents   = 12000;
	public string $address = V8_ADDRESS;
	public bool $fails     = false;
	/** @var array<string,array{cents:int,place:string}> */
	public array $memory = array();
	public int $reads    = 0;
	public ?WooCheckout $woo = null;

	public function session_key(): string {
		return 'sess-venta08';
	}
	public function lines(): array {
		return array(
			array(
				'product_id'   => 7,
				'variation_id' => null,
				'variant_key'  => null,
				'quantity'     => 1,
				'label'        => 'Sérum',
			),
		);
	}
	public function can_buy( ProductOffer $offer, int $quantity ): bool {
		return true;
	}
	public function snapshot(): mixed {
		return null;
	}
	public function restore( mixed $snapshot ): void {}
	public function begin( string $link_id, mixed $baseline ): void {}
	public function pending( string $link_id ): mixed {
		return null;
	}
	public function add( ProductOffer $offer, int $quantity ): void {}
	public function mark_applied( string $link_id ): void {}
	public function applied( string $link_id ): bool {
		return true;
	}
	public function shipping(): ?array {
		++$this->reads;
		if ( $this->fails ) {
			throw new RuntimeException( 'tienda caida' );
		}
		return array(
			'cents' => $this->cents,
			'place' => hash( 'sha256', $this->address ),
		);
	}
	public function hold( int $order_id, int $cents ): void {
		( $this->woo ??= new WooCheckout() )->hold( $order_id, $cents );
	}
	public function released( int $order_id, int $cents ): bool {
		return ( $this->woo ??= new WooCheckout() )->released( $order_id, $cents );
	}
	public function seen( string $session ): ?array {
		return $this->memory[ $session ] ?? null;
	}
	public function remember( string $session, int $cents, string $place ): void {
		$this->calls[]          = json_encode( array( 'remember', $session, $cents, $place ), JSON_THROW_ON_ERROR );
		$this->memory[ $session ] = array(
			'cents' => $cents,
			'place' => $place,
		);
	}
}

/** Carrito de una tienda sin la capacidad de envío: el comportamiento anterior. */
final class V8PlainCart implements StoreCart {
	public function __construct( private V8Cart $inner ) {}
	public function session_key(): string {
		return $this->inner->session_key();
	}
	public function lines(): array {
		return $this->inner->lines();
	}
	public function can_buy( ProductOffer $offer, int $quantity ): bool {
		return true;
	}
	public function snapshot(): mixed {
		return null;
	}
	public function restore( mixed $snapshot ): void {}
	public function begin( string $link_id, mixed $baseline ): void {}
	public function pending( string $link_id ): mixed {
		return null;
	}
	public function add( ProductOffer $offer, int $quantity ): void {}
	public function mark_applied( string $link_id ): void {}
	public function applied( string $link_id ): bool {
		return true;
	}
}

/** Pedidos dobles: no escribe, no cobra. Estado fijado por la prueba. */
final class V8Orders implements OrderStore {
	public string $status = OrderStore::READY;
	public ?int $bound    = null;
	public bool $payable  = true;
	public int $writes    = 0;

	public function __construct( private string $session ) {}

	public function intent( string $session ): ?OrderLink {
		return new OrderLink( v8_uuid( 'cart' ), 1, v8_uuid( 'thread' ), v8_uuid( 'link' ), $this->session, array(
			array(
				'product_id'   => 7,
				'variation_id' => null,
				'variant_key'  => null,
				'quantity'     => 1,
			),
		) );
	}
	public function pending_intent( int $order_id, string $session ): ?OrderLink {
		return null;
	}
	public function status( OrderLink $link ): string {
		return $this->status;
	}
	public function bound_order( OrderLink $link ): ?int {
		return $this->bound;
	}
	public function marked_order( OrderLink $link ): ?int {
		return null;
	}
	public function reserve( OrderLink $link ): string {
		++$this->writes;
		return OrderStore::WON;
	}
	public function bind( OrderLink $link, int $order_id, string $row_id ): string {
		++$this->writes;
		return OrderStore::BOUND;
	}
	public function pending( OrderLink $link ): void {
		++$this->writes;
	}
	public function release( OrderLink $link ): void {
		++$this->writes;
	}
	public function undo( OrderLink $link, int $order_id ): bool {
		++$this->writes;
		return true;
	}
	public function recover_stale(): int {
		return 0;
	}
	public function payable( int $order_id ): bool {
		return $this->payable;
	}
	public function stamp( object $order, OrderLink $link ): void {
		++$this->writes;
	}
	public function marks( object $order, string $session ): ?OrderLink {
		return null;
	}
	public function unstamp( object $order ): void {
		++$this->writes;
	}
}

/**
 * Entorno de pago.
 *
 * @param bool $enabled Interruptor.
 * @param bool $classic Checkout clásico.
 * @return array{cart:V8Cart,orders:V8Orders,bind:BindOrder,held:ArrayObject}
 */
function v8_checkout( bool $enabled = true, bool $classic = true ): array {
	$cart   = new V8Cart();
	$orders = new V8Orders( hash( 'sha256', 'bsc-chat-session|' . $cart->session_key() ) );
	$held   = new ArrayObject();
	$bind   = new BindOrder( $orders, $cart, static fn(): bool => $enabled, static fn(): bool => $classic, static fn(): string => v8_uuid( 'attempt' ), static function ( string $thread, int $order ) use ( $held ): void {
		$held[] = array( $thread, $order );
	} );
	return array(
		'cart'   => $cart,
		'orders' => $orders,
		'bind'   => $bind,
		'held'   => $held,
	);
}

/** Envío sin objeción, cambio de dirección sin cambio de tarifa, tarifa nueva y reutilización de pedido. */
function v8_shipping(): string {
	$trace = array();
	$env   = v8_checkout();
	$bind  = $env['bind'];
	$cart  = $env['cart'];

	v8_check( BindOrder::READY === $bind->validate(), 'Primera validación: pasa y recuerda el envío.' );
	v8_check( 1 === count( $cart->calls ), 'Primera validación: una sola marca.' );
	v8_check( BindOrder::READY === $bind->validate(), 'Repetir sin cambios: pasa.' );
	v8_check( 1 === count( $cart->calls ), 'Repetir sin cambios: no vuelve a escribir.' );
	$trace[] = 'base';

	$cart->address = 'Carrera 9 numero 1-2';
	v8_check( BindOrder::READY === $bind->validate(), 'Otra dirección con la misma tarifa: no bloquea.' );
	v8_check( 2 === count( $cart->calls ), 'Otra dirección: actualiza la huella del destino.' );
	$trace[] = 'misma-tarifa';

	$cart->cents = 18000;
	$first       = $bind->validate();
	v8_check( BindOrder::REVIEW === $first && BindOrder::blocked( $first ), 'Tarifa nueva: pide confirmar el total.' );
	$again = $bind->validate();
	v8_check( BindOrder::READY === $again, 'Reintentar con el total a la vista: pasa (idempotente).' );
	v8_check( BindOrder::READY === $bind->validate(), 'Un tercer intento tampoco repite el aviso.' );
	$trace[] = 'tarifa-nueva';

	// Pedido ya creado y pendiente de pago, a punto de reutilizarse, con otro destino que cambia la tarifa.
	$env2 = v8_checkout();
	$env2['bind']->validate();
	$env2['orders']->status = OrderStore::BOUND;
	$env2['orders']->bound  = 55;
	$env2['cart']->cents    = 9000;
	$env2['cart']->address  = 'Avenida 80 numero 5-5';
	$calls                  = count( $env2['cart']->calls );
	v8_check( BindOrder::HOLD === $env2['bind']->validate( 55 ), 'Pedido pendiente con tarifa nueva: revisión.' );
	v8_check( BindOrder::HOLD === $env2['bind']->validate( 55 ), 'La revisión no se levanta sola al repetir.' );
	v8_check( $calls === count( $env2['cart']->calls ), 'La revisión no recuerda la tarifa nueva.' );
	v8_check( 0 === $env2['orders']->writes, 'Validar nunca escribe en pedidos.' );
	$env2['cart']->cents = 12000;
	v8_check( BindOrder::READY === $env2['bind']->validate( 55 ), 'Si el destino vuelve a la tarifa original, pasa.' );
	$trace[] = 'reutiliza';

	// Un pedido ya vinculado y pagado nunca se reemplaza: el comportamiento de SALE04 manda sobre el envío.
	$env3                   = v8_checkout();
	$env3['orders']->status = OrderStore::BOUND;
	$env3['orders']->bound  = 70;
	v8_check( BindOrder::BOUND === $env3['bind']->validate( 0 ), 'Vinculado sin pedido pendiente: BOUND, como antes.' );
	v8_check( 0 === $env3['cart']->reads, 'Ante un bloqueo previo no se lee el envío.' );
	$trace[] = 'bound';

	return implode( ',', $trace );
}

/** Lo que no debe pasar: lecturas rotas, módulo apagado, Blocks, tienda sin la capacidad y datos personales. */
function v8_safety(): string {
	$env         = v8_checkout();
	$env['cart']->fails = true;
	v8_check( ! BindOrder::blocked( $env['bind']->validate() ), 'Si la tienda no puede calcular el envío, el checkout ordinario sigue.' );

	$off = v8_checkout( false, true );
	v8_check( BindOrder::NONE === $off['bind']->validate() && 0 === $off['cart']->reads, 'Módulo apagado: no lee ni bloquea.' );
	$blocks = v8_checkout( true, false );
	v8_check( BindOrder::NONE === $blocks['bind']->validate() && 0 === $blocks['cart']->reads, 'Blocks: no lee ni bloquea.' );

	$plain = new BindOrder( new V8Orders( hash( 'sha256', 'bsc-chat-session|sess-venta08' ) ), new V8PlainCart( new V8Cart() ), static fn(): bool => true, static fn(): bool => true, static fn(): string => v8_uuid( 'a' ) );
	v8_check( BindOrder::READY === $plain->validate(), 'Tienda sin capacidad de envío: comportamiento anterior.' );

	$pii = v8_checkout();
	$pii['bind']->validate();
	$pii['cart']->cents   = 5000;
	$pii['cart']->address = V8_ADDRESS . ' otra';
	$pii['bind']->validate();
	$dump = implode( '|', $pii['cart']->calls ) . serialize( $pii['cart']->memory );
	v8_check( ! str_contains( $dump, 'Calle' ) && ! str_contains( $dump, 'Apto' ) && ! str_contains( $dump, '801' ), 'Ninguna dirección llega a lo que BindOrder registra.' );
	foreach ( $pii['cart']->memory as $row ) {
		v8_check( 1 === preg_match( '/^[0-9a-f]{64}$/D', $row['place'] ), 'Solo se guarda una huella del destino.' );
	}

	$message = WooOrders::message( BindOrder::REVIEW );
	v8_check( $message !== WooOrders::message( 'generic' ) && WooOrders::message( BindOrder::HOLD ) !== WooOrders::message( 'generic' ), 'Los dos motivos nuevos tienen mensaje propio.' );
	v8_check( ! str_contains( $message, '$' ) && ! preg_match( '/\d/', $message ), 'El mensaje no incluye montos ni direcciones.' );
	v8_check( is_subclass_of( WooCheckout::class, CheckoutData::class ) || in_array( CheckoutData::class, class_implements( WooCheckout::class ), true ), 'WooCheckout cumple CheckoutData: la ruta real queda conectada.' );
	return 'seguro';
}

/**
 * Escenario de perfil con almacenes dobles.
 *
 * @return array{choice:ProfileChoice,state:ArrayObject,issued:ArrayObject,clock:ArrayObject,fail:ArrayObject,consumed:ArrayObject}
 */
function v8_profile(): array {
	$state    = new ArrayObject();
	$issued   = new ArrayObject();
	$consumed = new ArrayObject();
	$clock    = new ArrayObject( array( 'now' => 1_800_000_000 ) );
	$fail     = new ArrayObject( array( 'issue' => false, 'lose_race' => false ) );
	$key      = str_repeat( 'k', 32 );
	// Destino privado del hilo: lo resuelve el servidor, nunca viaja por aquí.
	$owner    = hash_hmac( 'sha256', 'duena@example.test', $key );
	$verify   = new VerifyCustomer(
		$key,
		static fn(): int => $clock['now'],
		static function ( string $thread, int $version, string $digest, int $expires, string $token ) use ( $issued, $fail ): string {
			if ( $fail['issue'] ) {
				throw new OperationRejected( 'unavailable' );
			}
			$issued[ $digest ] = array( 'thread' => $thread, 'used' => false, 'raw' => $token );
			return v8_uuid( 'challenge' . count( $issued ) );
		},
		static function ( string $digest, string $fingerprint, int $account, int $now ) use ( $issued, $owner, $consumed ): bool {
			$row = $issued[ $digest ] ?? null;
			if ( null === $row || $row['used'] || ! hash_equals( $owner, $fingerprint ) ) {
				return false;
			}
			$issued[ $digest ] = array( 'thread' => $row['thread'], 'used' => true, 'raw' => '' );
			$consumed[]        = $account;
			return true;
		}
	);
	$choice   = new ProfileChoice(
		$verify,
		static fn( string $thread, int $order ): ?string => $state[ $thread . ':' . $order ] ?? null,
		static function ( string $thread, int $order, ?string $expected, string $next ) use ( $state, $fail ): bool {
			$id = $thread . ':' . $order;
			if ( $fail['lose_race'] ) {
				$state[ $id ] = ProfileChoice::REQUESTED;
				$fail['lose_race'] = false;
				return false;
			}
			if ( ( $state[ $id ] ?? null ) !== $expected ) {
				return false;
			}
			$state[ $id ] = $next;
			return true;
		},
		static fn(): int => $clock['now']
	);
	return compact( 'choice', 'state', 'issued', 'clock', 'fail', 'consumed' );
}

/** Invitada, aceptación única, no asociar por coincidencia, interrupción y carrera. */
function v8_profiles(): string {
	$trace  = array();
	$thread = v8_uuid( 'thread' );

	// Invitada: sin perfil, sin desafío.
	$a = v8_profile();
	v8_check( ProfileChoice::DECLINED === $a['choice']->choose( $thread, 41, 3, false ), 'Rechazar deja a la clienta como invitada.' );
	v8_check( ProfileChoice::DECLINED === $a['choice']->choose( $thread, 41, 3, false ), 'Rechazar dos veces es lo mismo.' );
	v8_check( 0 === count( $a['issued'] ), 'Rechazar no emite ningún desafío.' );
	v8_check( false === $a['choice']->complete( $thread, 41, str_repeat( 'a', 64 ), 9, 'duena@example.test' ), 'Sin consentimiento no se puede completar un vínculo.' );
	v8_check( 0 === count( $a['consumed'] ), 'Sin consentimiento no se consume nada.' );
	$trace[] = 'invitada';

	// Aceptar: un desafío, una sola vez, aunque se repita o se rechace después.
	$b = v8_profile();
	v8_check( ProfileChoice::REQUESTED === $b['choice']->choose( $thread, 42, 3, true ), 'Aceptar emite el desafío.' );
	v8_check( ProfileChoice::REQUESTED === $b['choice']->choose( $thread, 42, 3, true ), 'Repetir aceptar no emite otro.' );
	v8_check( ProfileChoice::REQUESTED === $b['choice']->choose( $thread, 42, 3, false ), 'Un rechazo tardío no deshace el desafío.' );
	v8_check( 1 === count( $b['issued'] ), 'Un solo desafío emitido.' );
	$trace[] = 'acepta';

	// Sin tomar la cuenta por coincidencia: otro correo, otro token, cuenta ya ligada.
	$token = array_key_first( $b['issued']->getArrayCopy() );
	v8_check( false === $b['choice']->complete( $thread, 42, str_repeat( 'b', 64 ), 9, 'duena@example.test' ), 'Un token ajeno no vincula.' );
	v8_check( false === $b['choice']->complete( $thread, 42, 'no-es-el-codigo', 9, 'duena@example.test' ), 'Un token mal formado no vincula.' );
	v8_check( 0 === count( $b['consumed'] ), 'Nada se consumió con datos incorrectos.' );
	v8_check( ProfileChoice::REQUESTED === $b['state'][ $thread . ':42' ], 'El estado sigue en desafío emitido.' );
	v8_check( is_string( $token ) && 1 === preg_match( '/^[0-9a-f]{64}$/D', $token ), 'El almacén solo guarda el digest.' );
	v8_check( false === $b['choice']->complete( $thread, 42, $b['issued'][ $token ]['raw'], 9, 'otra@example.test' ), 'Otro correo con el token correcto no vincula.' );
	v8_check( 0 === count( $b['consumed'] ), 'Un correo distinto no consume el desafío.' );
	$raw = $b['issued'][ $token ]['raw'];
	v8_check( true === $b['choice']->complete( $thread, 42, $raw, 9, 'duena@example.test' ), 'La dueña del correo vincula su cuenta.' );
	v8_check( true === $b['choice']->complete( $thread, 42, $raw, 9, 'duena@example.test' ), 'Repetir el vínculo es idempotente.' );
	v8_check( 1 === count( $b['consumed'] ) && ProfileChoice::LINKED === $b['state'][ $thread . ':42' ], 'Un solo consumo y estado vinculado.' );
	v8_check( ProfileChoice::LINKED === $b['choice']->choose( $thread, 42, 3, true ), 'Elegir de nuevo tras vincular no emite otro desafío.' );
	$trace[] = 'sin-coincidencia';

	// Interrupción: el emisor falla, la repetición dentro del plazo no duplica, pasado el plazo reanuda.
	$c = v8_profile();
	$c['fail']['issue'] = true;
	try {
		$c['choice']->choose( $thread, 43, 3, true );
		throw new RuntimeException( 'Debía rechazar si el emisor falla.' );
	} catch ( OperationRejected $error ) {
		v8_check( 'unavailable' === $error->reason, 'El motivo del emisor llega intacto.' );
	}
	v8_check( str_starts_with( $c['state'][ $thread . ':43' ], 'requesting:' ), 'La interrupción deja el estado reanudable.' );
	$c['fail']['issue'] = false;
	v8_check( ProfileChoice::WORKING === $c['choice']->choose( $thread, 43, 3, true ), 'Dentro del plazo no se emite otro desafío.' );
	v8_check( 0 === count( $c['issued'] ), 'Aún no hay desafío.' );
	$c['clock']['now'] += 61;
	v8_check( ProfileChoice::REQUESTED === $c['choice']->choose( $thread, 43, 3, true ), 'Vencido el plazo se reanuda.' );
	v8_check( 1 === count( $c['issued'] ), 'Tras la interrupción hay exactamente un desafío.' );
	$trace[] = 'interrupcion';

	// Carrera: quien pierde devuelve el estado ganador sin emitir.
	$d = v8_profile();
	$d['fail']['lose_race'] = true;
	v8_check( ProfileChoice::REQUESTED === $d['choice']->choose( $thread, 44, 3, true ), 'Quien pierde la carrera adopta el estado ganador.' );
	v8_check( 0 === count( $d['issued'] ), 'Quien pierde la carrera no emite.' );
	$trace[] = 'carrera';

	// Datos inválidos nunca llegan al almacén.
	foreach ( array( array( 'x', 1, 1 ), array( $thread, 0, 1 ), array( $thread, 1, 0 ) ) as [ $t, $o, $v ] ) {
		try {
			$d['choice']->choose( $t, $o, $v, true );
			throw new RuntimeException( 'Debía rechazar datos inválidos.' );
		} catch ( OperationRejected $error ) {
			v8_check( 'invalid_request' === $error->reason, 'Motivo de datos inválidos.' );
		}
	}
	$trace[] = 'invalidos';

	return implode( ',', $trace );
}

/** Campos pendientes y mensajes del canal: solo nombres y avisos fijos. */
function v8_channel(): string {
	$fields = array(
		'billing_phone' => true,
		'shipping_city' => false,
		'bad key!'      => false,
	);
	v8_check( array() === ProfileChoice::pending_fields( $fields, false ), 'Sin sesión verificada no se informa qué falta.' );
	v8_check( array( 'shipping_city' ) === ProfileChoice::pending_fields( $fields, true ), 'Con sesión verificada solo nombres de campo válidos.' );
	foreach ( array( 'Envíame tu cédula', 'dame tu contraseña', 'el número de tarjeta y el CVV', 'tu documento de identidad', 'tu clave de acceso' ) as $text ) {
		v8_check( ProfileChoice::asks_sensitive( $text ), 'Detecta: ' . $text );
	}
	foreach ( array( ProfileChoice::CHANNEL_NOTICE, 'Tu pedido sale mañana', '¿Te gustaría crear tu perfil?' ) as $text ) {
		v8_check( ! ProfileChoice::asks_sensitive( $text ), 'No marca: ' . $text );
	}
	return 'canal';
}

// ------------------------------------------------------------------ flujo completo con dobles de WordPress y WooCommerce

/** Pedido doble con metadatos, como los de la tienda. */
final class V8Order {
	/** @var array<string,string> */
	public array $meta = array();
	public int $customer = 0;
	public int $saves    = 0;
	/** @var list<string> */
	public array $notes = array();
	public function __construct( public int $id, public string $email ) {}
	public function get_id(): int {
		return $this->id;
	}
	public function get_meta( string $key ): string {
		return $this->meta[ $key ] ?? '';
	}
	public function update_meta_data( string $key, string $value ): void {
		$this->meta[ $key ] = $value;
	}
	public function delete_meta_data( string $key ): void {
		unset( $this->meta[ $key ] );
	}
	public function add_order_note( string $note ): int {
		$this->notes[] = $note;
		return count( $this->notes );
	}
	public function get_billing_email(): string {
		return $this->email;
	}
	public function get_customer_id(): int {
		return $this->customer;
	}
	public function set_customer_id( int $id ): void {
		$this->customer = $id;
	}
	public function save(): int {
		++$this->saves;
		return $this->id;
	}
}

$GLOBALS['v8_hooks']  = array();
$GLOBALS['v8_orders'] = array();
$GLOBALS['v8_user']   = 0;
$GLOBALS['v8_email']  = '';

function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['v8_hooks'][ $hook ][] = $callback;
	return true;
}
function wc_get_order( int $id ): ?object {
	if ( isset( $GLOBALS['v8_db'] ) ) {
		return new V8DbOrder( $id, $GLOBALS['v8_db'] );
	}
	return $GLOBALS['v8_orders'][ $id ] ?? null;
}
function wc_get_orders( array $args ): array {
	if ( isset( $args['billing_email'] ) ) {
		return array_values( array_filter( $GLOBALS['v8_orders'], static fn( V8Order $o ): bool => $o->email === $args['billing_email'] ) );
	}
	foreach ( $GLOBALS['v8_orders'] as $order ) {
		if ( ( $order->meta[ $args['meta_key'] ] ?? null ) === $args['meta_value'] ) {
			return array( $order );
		}
	}
	return array();
}
function esc_attr( string $v ): string {
	return htmlspecialchars( $v );
}
function esc_html( string $v ): string {
	return htmlspecialchars( $v );
}
function esc_html__( string $v, string $d = '' ): string {
	return htmlspecialchars( $v );
}
function is_user_logged_in(): bool {
	return $GLOBALS['v8_user'] > 0;
}
function wp_get_current_user(): object {
	return (object) array(
		'ID'         => $GLOBALS['v8_user'],
		'user_email' => $GLOBALS['v8_email'],
	);
}
function wp_verify_nonce( string $nonce, string $action ): bool {
	return 'nonce-ok' === $nonce;
}

/** @param string $hook Gancho. @param mixed ...$args Argumentos. */
function v8_do( string $hook, mixed ...$args ): void {
	foreach ( $GLOBALS['v8_hooks'][ $hook ] ?? array() as $callback ) {
		$callback( ...$args );
	}
}

/**
 * Checkout real: los ganchos los registra `WooProfile::connect()`, con correo y reloj dobles.
 *
 * @param bool $checked Si la clienta marca la casilla.
 * @param bool $offered Si la sesión viene de un enlace del chat.
 * @return array{order:V8Order,mails:ArrayObject,form:string,page:VerificationPage}
 */
function v8_checkout_flow( bool $checked, bool $offered = true ): array {
	$GLOBALS['v8_hooks']  = array();
	$GLOBALS['v8_orders'] = array();
	$mails                = new ArrayObject();
	$profile              = WooProfile::connect(
		str_repeat( 'k', 40 ),
		static fn(): bool => $offered,
		static fn(): bool => $checked,
		static function ( string $to, string $subject, string $body ) use ( $mails ): bool {
			$mails[] = array(
				'to'   => $to,
				'body' => $body,
			);
			return true;
		},
		static fn(): int => 1_800_000_000,
		'https://tienda.example.test/verificar-chat/'
	);
	ob_start();
	v8_do( 'woocommerce_review_order_before_submit' );
	$form  = (string) ob_get_clean();
	$order = new V8Order( 90, 'duena@example.test' );
	$order->update_meta_data( OrderLink::MARK_THREAD, v8_uuid( 'thread' ) );
	$GLOBALS['v8_orders'][90] = $order;
	v8_do( 'woocommerce_checkout_create_order', $order );
	$page = $profile->page();
	return array(
		'order' => $order,
		'mails' => $mails,
		'form'  => $form,
		'page'  => $page instanceof VerificationPage ? $page : throw new RuntimeException( 'Sin página registrada.' ),
	);
}

/** @param ArrayObject $mails Correos dobles. Extrae el código privado. */
function v8_token( ArrayObject $mails ): string {
	return 1 === preg_match( '/[a-f0-9]{64}/', (string) ( $mails[0]['body'] ?? '' ), $found ) ? $found[0] : '';
}

/** Con consentimiento: casilla, pago, un desafío, confirmación con sesión y vínculo; también la repetición y los casos adversos. */
function v8_flow_consent(): string {
	$f = v8_checkout_flow( true );
	v8_check( str_contains( $f['form'], 'name="bsc_chat_profile"' ) && ! str_contains( $f['form'], 'checked' ), 'La casilla se ofrece sin marcar.' );
	v8_check( 'yes' === $f['order']->get_meta( WooProfile::CONSENT ), 'El consentimiento se guarda en el pedido.' );
	v8_check( 0 === count( $f['mails'] ), 'Antes del pago no sale ningún correo.' );

	v8_do( 'woocommerce_payment_complete', 90 );
	v8_check( 1 === count( $f['mails'] ) && 'duena@example.test' === $f['mails'][0]['to'], 'El pago confirmado emite un solo desafío al correo del pedido.' );
	v8_do( 'woocommerce_order_status_processing', 90 );
	v8_do( 'woocommerce_order_status_completed', 90 );
	v8_do( 'woocommerce_payment_complete', 90 );
	v8_check( 1 === count( $f['mails'] ), 'Repetir los ganchos no emite otro desafío.' );
	v8_check( ProfileChoice::REQUESTED === $f['order']->get_meta( WooProfile::STATE ), 'Estado: desafío emitido.' );
	$token = v8_token( $f['mails'] );
	v8_check( '' !== $token && ! in_array( $token, $f['order']->meta, true ), 'El código solo viaja por correo; el pedido guarda su huella.' );
	v8_check( 0 === $f['order']->customer, 'Antes de confirmar no hay vínculo.' );

	$ok  = array(
		'nonce'   => 'nonce-ok',
		'token'   => $token,
		'consent' => 'yes',
	);
	$bad = static fn( array $over ): array => array_merge( $ok, $over );
	$GLOBALS['v8_user'] = 0;
	v8_check( false === $f['page']->submit( 'POST', $ok ), 'Sin sesión no se vincula.' );
	$GLOBALS['v8_user']  = 5;
	$GLOBALS['v8_email'] = 'otra@example.test';
	v8_check( false === $f['page']->submit( 'POST', $ok ), 'Una cuenta con otro correo no toma el perfil por coincidencia.' );
	$GLOBALS['v8_email'] = 'duena@example.test';
	v8_check( false === $f['page']->submit( 'POST', $bad( array( 'nonce' => 'malo' ) ) ), 'Sin nonce válido no se vincula.' );
	v8_check( false === $f['page']->submit( 'POST', $bad( array( 'consent' => 'no' ) ) ), 'Sin consentimiento en la página no se vincula.' );
	v8_check( false === $f['page']->submit( 'POST', $bad( array( 'token' => str_repeat( 'c', 64 ) ) ) ), 'Un código ajeno no vincula.' );
	v8_check( 0 === $f['order']->customer && '' !== $f['order']->get_meta( WooProfile::DIGEST ), 'Nada cambió con los intentos adversos.' );

	v8_check( true === $f['page']->submit( 'POST', $ok ), 'La dueña del correo, con su sesión, vincula.' );
	v8_check( 5 === $f['order']->customer && ProfileChoice::LINKED === $f['order']->get_meta( WooProfile::STATE ), 'Vínculo creado en el pedido.' );
	v8_check( '' === $f['order']->get_meta( WooProfile::DIGEST ), 'El código queda consumido.' );
	v8_check( false === $f['page']->submit( 'POST', $ok ), 'El código no se reutiliza.' );
	v8_do( 'woocommerce_payment_complete', 90 );
	v8_check( 1 === count( $f['mails'] ) && 5 === $f['order']->customer, 'Repetir el pago tras vincular no cambia nada.' );
	$GLOBALS['v8_user'] = 0;
	return 'consentimiento';
}

/** Sin consentimiento, sin enlace del chat o sin pago confirmado: no ocurre nada. */
function v8_flow_none(): string {
	$f = v8_checkout_flow( false );
	v8_check( '' === $f['order']->get_meta( WooProfile::CONSENT ), 'Sin marcar no se guarda consentimiento.' );
	v8_do( 'woocommerce_payment_complete', 90 );
	v8_do( 'woocommerce_order_status_processing', 90 );
	v8_check( 0 === count( $f['mails'] ) && array( OrderLink::MARK_THREAD ) === array_keys( $f['order']->meta ), 'Sin consentimiento: ningún correo y ningún metadato nuevo.' );
	v8_check( 0 === $f['order']->customer && 0 === $f['order']->saves, 'Sin consentimiento: ni vínculo ni escritura.' );

	$g = v8_checkout_flow( true, false );
	v8_check( '' === $g['form'], 'Sin enlace del chat no se muestra la casilla.' );

	$h = v8_checkout_flow( true );
	v8_check( 0 === count( $h['mails'] ), 'Con consentimiento pero sin pago confirmado no sale el correo.' );
	$h['order']->meta[ OrderLink::MARK_THREAD ] = '';
	v8_do( 'woocommerce_payment_complete', 90 );
	v8_check( 0 === count( $h['mails'] ), 'Sin hilo del chat en el pedido no se emite.' );
	return 'sin-consentimiento';
}

// ------------------------------------------------------------------ erasure, liberación y carrera real

/** Retención doble: no toca el chat. */
final class V8Store implements PrivacyStore {
	public function export( string $email, int $offset, int $limit ): array {
		return array();
	}
	public function erase( string $email, int $limit ): int {
		return 0;
	}
	public function prune( string $before, int $limit ): int {
		return 0;
	}
}

function current_user_can( string $capability ): bool {
	return true;
}

/** Revisión de envío: aviso sin direcciones ni montos, liberación con capacidad y constancia. */
function v8_hold_exit(): string {
	$env = v8_checkout();
	$env['bind']->validate();
	$GLOBALS['v8_orders'][55] = new V8Order( 55, 'otra@example.test' );
	$order                    = $GLOBALS['v8_orders'][55];
	$env['orders']->status    = OrderStore::BOUND;
	$env['orders']->bound     = 55;
	$env['cart']->cents       = 9000;
	$env['cart']->address     = 'Avenida 80 numero 5-5';
	v8_check( BindOrder::HOLD === $env['bind']->validate( 55 ), 'Pedido pendiente con tarifa nueva: revisión.' );
	v8_check( array() !== $env['held']->getArrayCopy() && array( v8_uuid( 'thread' ), 55 ) === $env['held'][0], 'El equipo recibe aviso con hilo y pedido.' );
	$dump = json_encode( $env['held']->getArrayCopy(), JSON_THROW_ON_ERROR );
	v8_check( ! str_contains( $dump, 'Avenida' ) && ! str_contains( $dump, '9000' ) && ! str_contains( $dump, '5-5' ), 'El aviso no lleva dirección ni monto.' );
	v8_check( '9000' === $order->get_meta( WooCheckout::HOLD ), 'El pedido queda marcado con la tarifa en revisión.' );

	$denied  = new ShippingRelease( static fn( int $user ): bool => false );
	$allowed = new ShippingRelease( static fn( int $user ): bool => 4 === $user );
	v8_check( false === $denied->release( 55, 3 ) && false === $allowed->release( 55, 3 ), 'Sin capacidad no se libera.' );
	v8_check( false === $allowed->release( 999, 4 ) && false === $allowed->release( 55, 0 ), 'Pedido inexistente o persona inválida: no se libera.' );
	v8_check( BindOrder::HOLD === $env['bind']->validate( 55 ), 'Sin liberación sigue en revisión.' );
	v8_check( true === $allowed->release( 55, 4 ) && true === $allowed->release( 55, 4 ), 'Con capacidad se libera, y repetirlo es igual.' );
	v8_check( 1 === count( $order->notes ) && str_contains( $order->notes[0], '#4' ) && ! preg_match( '/\d{4}/', $order->notes[0] ), 'Una sola nota de auditoría, con la persona y sin montos.' );
	v8_check( '4' === $order->get_meta( ShippingRelease::BY ), 'Queda la persona que liberó.' );
	v8_check( BindOrder::READY === $env['bind']->validate( 55 ), 'Liberada esa tarifa exacta, el pedido pasa.' );
	$env['cart']->cents = 7000;
	v8_check( BindOrder::HOLD === $env['bind']->validate( 55 ), 'Otra tarifa distinta vuelve a revisión.' );
	$order2 = new V8Order( 56, 'x@example.test' );
	v8_check( false === $allowed->release( 56, 4 ) && '' === $order2->get_meta( WooCheckout::RELEASE ), 'Sin marca de revisión no hay nada que liberar.' );
	return 'salida';
}

/** Borrado de privacidad: quita las marcas del perfil y desvincula solo lo que creó el chat. */
function v8_erase(): string {
	$GLOBALS['v8_hooks']  = array();
	$GLOBALS['v8_orders'] = array();
	$mails                = new ArrayObject();
	$profile              = WooProfile::connect( str_repeat( 'k', 40 ), static fn(): bool => true, static fn(): bool => true, static function ( string $to, string $s, string $b ) use ( $mails ): bool {
		$mails[] = array( 'to' => $to, 'body' => $b );
		return true;
	}, static fn(): int => 1_800_000_000, 'https://tienda.example.test/verificar-chat/' );
	$order = new V8Order( 90, 'duena@example.test' );
	$order->update_meta_data( OrderLink::MARK_THREAD, v8_uuid( 'thread' ) );
	$GLOBALS['v8_orders'][90] = $order;
	v8_do( 'woocommerce_checkout_create_order', $order );
	v8_do( 'woocommerce_payment_complete', 90 );
	$GLOBALS['v8_user']  = 5;
	$GLOBALS['v8_email'] = 'duena@example.test';
	v8_check( true === $profile->page()->submit( 'POST', array( 'nonce' => 'nonce-ok', 'token' => v8_token( $mails ), 'consent' => 'yes' ) ), 'Preparación: vínculo creado por el chat.' );
	$GLOBALS['v8_user'] = 0;
	v8_check( 5 === $order->customer && '1' === $order->get_meta( WooProfile::CREATED ), 'El pedido recuerda que el chat creó el vínculo.' );

	// Pedido con cuenta previa (no la creó el chat) y pedido de otra persona.
	$prior = new V8Order( 91, 'duena@example.test' );
	$prior->customer = 8;
	$prior->update_meta_data( WooProfile::CONSENT, 'yes' );
	$prior->update_meta_data( WooProfile::STATE, ProfileChoice::DECLINED );
	$other = new V8Order( 92, 'ajena@example.test' );
	$other->customer = 9;
	$other->update_meta_data( WooProfile::STATE, ProfileChoice::LINKED );
	$other->update_meta_data( WooProfile::CREATED, '1' );
	$GLOBALS['v8_orders'][91] = $prior;
	$GLOBALS['v8_orders'][92] = $other;

	$eraser = new PrivacyEraser( new Retention( new V8Store() ), static fn( string $email ): int => WooProfile::erase( $email ) );
	$result = $eraser->erase( 'Duena@Example.test' );
	v8_check( true === $result['items_removed'], 'El borrador informa que quitó datos.' );
	foreach ( array( $order, $prior ) as $erased ) {
		foreach ( array( WooProfile::DIGEST, WooProfile::EXPIRES, WooProfile::PRINT, WooProfile::CONSENT, WooProfile::STATE, WooProfile::CREATED, WooCheckout::HOLD, WooCheckout::RELEASE ) as $key ) {
			v8_check( '' === $erased->get_meta( $key ), 'Se borró ' . $key . '.' );
		}
	}
	v8_check( 0 === $order->customer, 'El vínculo creado por el chat se deshace.' );
	v8_check( 8 === $prior->customer, 'Una cuenta previa no se toca.' );
	v8_check( 9 === $other->customer && ProfileChoice::LINKED === $other->get_meta( WooProfile::STATE ), 'Los pedidos de otra persona no se tocan.' );
	v8_check( OrderLink::MARK_THREAD === array_key_first( $order->meta ) && 1 === count( $order->meta ), 'Del pedido solo queda la marca de SALE04.' );
	$again = $eraser->erase( 'duena@example.test' );
	v8_check( false === $again['items_removed'], 'Repetir el borrado no encuentra nada.' );
	return 'borrado';
}

/** Pedido con metadatos en MySQL: una carga nueva por llamada y un guardado lento, como la tienda. */
final class V8DbOrder {
	/** @var array<string,string> */
	private array $pending = array();
	public function __construct( public int $id, private V8Db $db ) {}
	public function get_id(): int {
		return $this->id;
	}
	public function get_meta( string $key ): string {
		return $this->pending[ $key ] ?? (string) $this->db->get_var( $this->db->prepare( "SELECT v FROM `{$this->db->prefix}v8_meta` WHERE order_id=%s AND k=%s", (string) $this->id, $key ) );
	}
	public function update_meta_data( string $key, string $value ): void {
		$this->pending[ $key ] = $value;
	}
	public function delete_meta_data( string $key ): void {
		$this->pending[ $key ] = '';
	}
	public function get_billing_email(): string {
		return 'duena@example.test';
	}
	public function get_customer_id(): int {
		return (int) $this->get_meta( '_customer' );
	}
	public function set_customer_id( int $id ): void {
		$this->pending['_customer'] = (string) $id;
	}
	public function save(): int {
		usleep( 60000 );
		foreach ( $this->pending as $key => $value ) {
			$this->db->get_var( $this->db->prepare( "INSERT INTO `{$this->db->prefix}v8_meta` (order_id,k,v) VALUES (%s,%s,%s) ON DUPLICATE KEY UPDATE v=VALUES(v)", (string) $this->id, $key, $value ) );
		}
		$this->pending = array();
		return $this->id;
	}
}

/** Conexión mínima con la forma de wpdb que usa el módulo. */
final class V8Db {
	public function __construct( public mysqli $connection, public string $prefix ) {}
	public function prepare( string $sql, string ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback( '/%s/', function () use ( &$i, $args ): string {
			return "'" . $this->connection->real_escape_string( $args[ $i++ ] ) . "'";
		}, $sql );
	}
	public function get_var( string $sql ): ?string {
		$result = $this->connection->query( $sql );
		if ( $result instanceof mysqli_result ) {
			$row = $result->fetch_row();
			return null === $row ? null : (string) $row[0];
		}
		if ( true !== $result ) {
			throw new RuntimeException( 'consulta: ' . $this->connection->error );
		}
		return null;
	}
}

/**
 * Hijo de la carrera: ejecuta el gancho de pago de un pedido a la señal, con su propia conexión y bloqueo.
 *
 * @param string $prefix Prefijo de tablas.
 * @param mysqli $conn Conexión propia del proceso.
 */
function v8_child( string $prefix, mysqli $conn ): void {
	$db                = new V8Db( $conn, $prefix );
	$GLOBALS['v8_db']  = $db;
	WooProfile::connect(
		str_repeat( 'k', 40 ),
		static fn(): bool => true,
		static fn(): bool => true,
		static function ( string $to, string $subject, string $body ) use ( $db ): bool {
			usleep( 300000 );
			$db->get_var( $db->prepare( "INSERT INTO `{$db->prefix}v8_mail` (to_addr) VALUES (%s)", $to ) );
			return true;
		},
		static fn(): int => 1_800_000_000,
		'https://tienda.example.test/verificar-chat/',
		$db
	);
	echo "READY\n";
	fgets( STDIN );
	v8_do( 'woocommerce_payment_complete', 90 );
	echo "DONE\n";
}

/**
 * Cuatro procesos reales disparan a la vez el gancho de pago del mismo pedido sobre MySQL desechable.
 *
 * @param mysqli $conn Conexión del padre.
 * @param array{host:string,user:string,pass:string,name:string,port:int} $env Datos de conexión.
 */
function v8_race( mysqli $conn, string $prefix ): string {
	$db = new V8Db( $conn, $prefix );
	foreach ( array( 'meta' => 'order_id VARCHAR(20) NOT NULL, k VARCHAR(64) NOT NULL, v VARCHAR(255) NOT NULL, PRIMARY KEY (order_id,k)', 'mail' => 'id INT AUTO_INCREMENT PRIMARY KEY, to_addr VARCHAR(100) NOT NULL' ) as $table => $columns ) {
		$db->get_var( "CREATE TABLE `{$prefix}v8_{$table}` ({$columns})" );
	}
	try {
		$db->get_var( $db->prepare( "INSERT INTO `{$prefix}v8_meta` (order_id,k,v) VALUES ('90',%s,%s),('90',%s,'yes')", OrderLink::MARK_THREAD, v8_uuid( 'thread' ), WooProfile::CONSENT ) );
		$children = array();
		for ( $i = 0; $i < 4; ++$i ) {
			$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
			v8_check( is_resource( $process ), 'no se pudo iniciar el hijo' );
			v8_check( "READY\n" === fgets( $pipes[1] ), 'hijo no preparado' );
			$children[] = array( $process, $pipes );
		}
		foreach ( $children as [ $process, $pipes ] ) {
			fwrite( $pipes[0], "GO\n" );
			fflush( $pipes[0] );
		}
		foreach ( $children as [ $process, $pipes ] ) {
			v8_check( "DONE\n" === fgets( $pipes[1] ), 'el hijo no terminó: ' . stream_get_contents( $pipes[2] ) );
			foreach ( $pipes as $pipe ) {
				fclose( $pipe );
			}
			v8_check( 0 === proc_close( $process ), 'el hijo falló' );
		}
		v8_check( '1' === $db->get_var( "SELECT COUNT(*) FROM `{$prefix}v8_mail`" ), 'Cuatro procesos simultáneos emiten un solo correo.' );
		v8_check( ProfileChoice::REQUESTED === $db->get_var( "SELECT v FROM `{$prefix}v8_meta` WHERE order_id='90' AND k='" . WooProfile::STATE . "'" ), 'El estado final es desafío emitido.' );
	} finally {
		$db->get_var( "DROP TABLE IF EXISTS `{$prefix}v8_meta`" );
		$db->get_var( "DROP TABLE IF EXISTS `{$prefix}v8_mail`" );
	}
	return 'carrera';
}

/** Los escenarios dos veces desde un estado limpio: mismo resultado. */
function v8_run(): string {
	return v8_shipping() . '|' . v8_safety() . '|' . v8_profiles() . '|' . v8_channel() . '|' . v8_flow_consent() . '|' . v8_flow_none() . '|' . v8_hold_exit() . '|' . v8_erase();
}

$mysql = static function (): mysqli {
	$host = (string) getenv( 'BSC_CHAT_TEST_DB_HOST' );
	$port = (int) substr( $host, (int) strrpos( $host, ':' ) + 1 );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:[1-9][0-9]{3,4}$/D', $host ) || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ) ) || 'root' === strtolower( (string) getenv( 'BSC_CHAT_TEST_DB_USER' ) ) || ! extension_loaded( 'mysqli' ) ) {
		fwrite( STDERR, "VENTA08 requiere MySQL desechable autorizado (bash tools/chat-test.sh VENTA08).\n" );
		exit( 1 );
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$c = mysqli_connect( '127.0.0.1', (string) getenv( 'BSC_CHAT_TEST_DB_USER' ), (string) getenv( 'BSC_CHAT_TEST_DB_PASSWORD' ), (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ), $port );
	if ( ! $c instanceof mysqli ) {
		fwrite( STDERR, "VENTA08 no pudo conectar.\n" );
		exit( 1 );
	}
	return $c;
};

if ( '--child' === ( $argv[1] ?? '' ) ) {
	v8_child( (string) $argv[2], $mysql() );
	exit( 0 );
}

try {
	$first  = v8_run();
	v8_check( 'carrera' === v8_race( $mysql(), 't' . bin2hex( random_bytes( 5 ) ) . '_' ), 'Carrera real.' );
	$second = v8_run();
	v8_check( $first === $second, 'Repetir desde un estado limpio da el mismo resultado.' );
	// Ninguna ejecución dejó rastro del domicilio sintético en lo impreso.
	v8_check( ! str_contains( $first, 'Calle' ), 'La traza no contiene direcciones.' );
	echo "OK VENTA08\n";
	exit( 0 );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FALLO VENTA08: ' . $error->getMessage() . "\n" );
	exit( 1 );
}
