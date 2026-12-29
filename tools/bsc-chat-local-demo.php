<?php
/**
 * Demo local de BSC Chat (MVP01): pasos del recorrido que no se hacen con el navegador.
 *
 * Solo para el sitio Local (https://bsc.local) y con el mu-plugin `bsc-chat-local.php` encendido. No llama a Wompi, no cobra y
 * los correos quedan bloqueados. Usa el PHP de Local (no hay otro en el equipo); si le falta `mysqli`, se relanza solo con las
 * extensiones que necesita.
 *
 * Uso: php tools/bsc-chat-local-demo.php <subcomando> [argumentos]
 *
 *   preparar          Deja lista a la clienta de prueba (con contraseña aleatoria) y el producto de prueba con stock.
 *   pedido            Crea el pedido pendiente de la última venta del chat (el que saldría del checkout) y lo liga al hilo.
 *   pagar <pedido>    Simula el pago aprobado con un evento sintético. No llama a Wompi.
 *   guia <pedido>     Guarda una guía de Servientrega, como en Pedidos BSC.
 *   entrega           Adelanta el reloj 4 días y corre el barrido: llega la pregunta «¿cómo te fue con tu pedido?».
 *   cookie <admin|clienta>  Cookies de sesión para las pruebas automáticas.
 *   estado [pedido]   Muestra el estado del pedido y de los hilos recientes.
 *   apagar            Apaga la demo (renombra el mu-plugin). `encender` la vuelve a prender.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

const DEMO_LOGIN    = 'con04-clienta';
const DEMO_EMAIL    = 'con04-clienta@example.invalid';
const DEMO_SKU      = 'MVP01-DEMO';

$root = dirname( __DIR__, 4 );
$mu   = $root . '/wp-content/mu-plugins';

// Sin mysqli (el PHP de Local no trae un php.ini en la línea de comandos) se relanza con lo que hace falta.
if ( ! extension_loaded( 'mysqli' ) ) {
	$ext  = dirname( PHP_BINARY ) . DIRECTORY_SEPARATOR . 'ext';
	$cmd  = escapeshellarg( PHP_BINARY ) . ' -d ' . escapeshellarg( 'extension_dir=' . $ext );
	foreach ( array( 'mysqli', 'mbstring', 'openssl', 'curl', 'sodium' ) as $name ) {
		$cmd .= ' -d extension=' . $name;
	}
	$cmd .= ' ' . escapeshellarg( __FILE__ );
	foreach ( array_slice( $argv, 1 ) as $arg ) {
		$cmd .= ' ' . escapeshellarg( $arg );
	}
	passthru( $cmd, $code );
	exit( $code );
}

$step = (string) ( $argv[1] ?? '' );

// `apagar` y `encender` no necesitan WordPress.
if ( 'apagar' === $step || 'encender' === $step ) {
	$on  = $mu . '/bsc-chat-local.php';
	$off = $mu . '/bsc-chat-local.php.apagado';
	if ( 'apagar' === $step ) {
		if ( is_file( $on ) && rename( $on, $off ) ) {
			echo "Demo apagada. El chat ya no aparece en el sitio. Para prenderla: php tools/bsc-chat-local-demo.php encender\n";
		} else {
			echo is_file( $off ) ? "La demo ya estaba apagada.\n" : "No encuentro el mu-plugin bsc-chat-local.php.\n";
		}
	} elseif ( is_file( $off ) && rename( $off, $on ) ) {
		echo "Demo encendida.\n";
	} else {
		echo is_file( $on ) ? "La demo ya estaba encendida.\n" : "No encuentro el mu-plugin apagado.\n";
	}
	exit( 0 );
}

$_SERVER['HTTP_HOST']   = 'bsc.local';
$_SERVER['SERVER_NAME'] = 'bsc.local';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['HTTPS']       = 'on';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define( 'WP_USE_THEMES', false );
require $root . '/wp-load.php';

if ( 'local' !== wp_get_environment_type() || 'bsc.local' !== wp_parse_url( get_option( 'home' ), PHP_URL_HOST ) ) {
	fwrite( STDERR, "La demo se limita a la tienda de ensayo local.\n" );
	exit( 1 );
}

if ( ! class_exists( \BSC\Chat\Module::class ) ) {
	fwrite( STDERR, "El chat está apagado. Prende la demo con: php tools/bsc-chat-local-demo.php encender\n" );
	exit( 1 );
}

use BSC\Chat\Module;

global $wpdb;
$prefix = $wpdb->prefix . 'bsc_chat_';
$call   = static function ( string $name, ...$args ) {
	$method = new ReflectionMethod( Module::class, $name );
	$method->setAccessible( true );
	return $method->invoke( null, ...$args );
};
// En Local la cola corre con las visitas; desde la consola se procesa a mano para que los avisos salgan ya.
$drain = static function (): void {
	try {
		if ( class_exists( 'ActionScheduler_QueueRunner' ) ) {
			\ActionScheduler_QueueRunner::instance()->run( 'BSC local' );
		}
	} catch ( Throwable $error ) {
		fwrite( STDERR, 'Cola: ' . $error->getMessage() . "\n" );
	}
};
$need_order = static function () use ( $argv ): WC_Order {
	$id    = (int) ( $argv[2] ?? 0 );
	$order = $id > 0 ? wc_get_order( $id ) : null;
	if ( ! $order ) {
		fwrite( STDERR, "Indica el número del pedido, por ejemplo: pagar 69670\n" );
		exit( 1 );
	}
	return $order;
};

if ( 'cookie' === $step ) {
	// Cookies de sesión de una persona para las pruebas automáticas (una hora). `cookie admin` o `cookie clienta`.
	$who  = (string) ( $argv[2] ?? 'admin' );
	$user = 'clienta' === $who ? get_user_by( 'login', DEMO_LOGIN ) : ( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0] ?? null );
	if ( ! $user ) {
		fwrite( STDERR, "No hay esa persona.\n" );
		exit( 1 );
	}
	$exp = time() + 3600;
	echo SECURE_AUTH_COOKIE . '=' . wp_generate_auth_cookie( $user->ID, $exp, 'secure_auth' ) . '; ' . LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( $user->ID, $exp, 'logged_in' ) . "\n";
	exit( 0 );
}

if ( 'preparar' === $step ) {
	$demo_password = wp_generate_password( 32, true, false );
	$user = get_user_by( 'login', DEMO_LOGIN );
	if ( ! $user ) {
		$id = wp_insert_user(
			array(
				'user_login'   => DEMO_LOGIN,
				'user_pass'    => $demo_password,
				'user_email'   => DEMO_EMAIL,
				'display_name' => 'Clienta CON04',
				'first_name'   => 'Clienta',
				'last_name'    => 'Prueba CON04',
				'role'         => 'customer',
			)
		);
		if ( is_wp_error( $id ) ) {
			fwrite( STDERR, $id->get_error_message() . "\n" );
			exit( 1 );
		}
		$user = get_user_by( 'id', $id );
	} else {
		// Protege las cuentas reales y las cuentas con permisos de administración.
		if ( DEMO_EMAIL !== $user->user_email || array( 'customer' ) !== array_values( $user->roles ) || user_can( $user, 'manage_options' ) ) {
			fwrite( STDERR, "La cuenta existente no coincide con la clienta de la demo.\n" );
			exit( 1 );
		}
		wp_set_password( $demo_password, $user->ID );
	}
	// Un carrito guardado de otra vuelta haría que el enlace pregunte si se combina con el carrito: se parte de cero.
	delete_user_meta( $user->ID, '_woocommerce_persistent_cart_' . get_current_blog_id() );
	$wpdb->delete( $wpdb->prefix . 'woocommerce_sessions', array( 'session_key' => (string) $user->ID ) );
	$pid = wc_get_product_id_by_sku( DEMO_SKU );
	if ( ! $pid ) {
		$product = new WC_Product_Simple();
		$product->set_name( 'Serum Demo MVP' );
		$product->set_sku( DEMO_SKU );
		$product->set_regular_price( '50000' );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'visible' );
		$product->set_manage_stock( true );
		$pid = $product->save();
	}
	$product = wc_get_product( $pid );
	$product->set_manage_stock( true );
	$product->set_stock_quantity( 20 );
	$product->set_stock_status( 'instock' );
	$product->save();
	echo wp_json_encode(
		array(
			'clienta'    => DEMO_LOGIN,
			'contrasena' => $demo_password,
			'usuario_id' => $user->ID,
			'producto'   => $product->get_name(),
			'producto_id' => $pid,
			'enlace'     => get_permalink( $pid ),
			'stock'      => 20,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
	) . "\n";
	exit( 0 );
}

if ( 'pedido' === $step ) {
	$user = get_user_by( 'login', DEMO_LOGIN );
	if ( ! $user ) {
		fwrite( STDERR, "Falta la clienta de prueba. Corre primero: preparar\n" );
		exit( 1 );
	}
	// La venta más reciente: el hilo con una cotización, y la cotización con sus líneas.
	$cart = $wpdb->get_row( "SELECT c.id, c.thread_id, c.version FROM `{$prefix}carts` c JOIN `{$prefix}threads` t ON t.id=c.thread_id ORDER BY t.last_activity_at DESC, c.updated_at DESC LIMIT 1", ARRAY_A );
	if ( ! is_array( $cart ) ) {
		fwrite( STDERR, "No hay ninguna venta en el chat. Haz primero los pasos 1 a 3 de la guía.\n" );
		exit( 1 );
	}
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT product_id, variation_id, quantity FROM `{$prefix}lines` WHERE cart_id=%s ORDER BY position_no", $cart['id'] ), ARRAY_A );
	$wire = array();
	foreach ( (array) $rows as $row ) {
		$wire[] = array(
			'product_id' => (int) $row['product_id'],
			'quantity'   => (int) $row['quantity'],
		);
	}
	if ( array() === $wire ) {
		fwrite( STDERR, "La cotización no tiene productos.\n" );
		exit( 1 );
	}
	$order = wc_create_order( array( 'customer_id' => $user->ID, 'status' => 'pending' ) );
	foreach ( $wire as $line ) {
		$order->add_product( wc_get_product( $line['product_id'] ), $line['quantity'] );
	}
	foreach ( array( 'billing', 'shipping' ) as $kind ) {
		$order->{"set_{$kind}_first_name"}( 'Clienta' );
		$order->{"set_{$kind}_last_name"}( 'Prueba CON04' );
		$order->{"set_{$kind}_address_1"}( 'Calle 1 # 2-3, Bogotá' );
		$order->{"set_{$kind}_city"}( 'Bogotá' );
		$order->{"set_{$kind}_country"}( 'CO' );
	}
	$order->set_billing_email( DEMO_EMAIL );
	$order->set_billing_phone( '3000000000' );
	$ship = new WC_Order_Item_Shipping();
	$ship->set_method_title( 'Envío Bogotá' );
	$ship->set_method_id( 'flat_rate' );
	$ship->set_total( 10000 );
	$order->add_item( $ship );
	$order->set_payment_method( 'wompi' );
	$order->set_payment_method_title( 'Wompi (demo local, sin cobro)' );
	$order->calculate_totals();
	$link   = new BSC\Chat\Domain\Sales\OrderLink( $cart['id'], (int) $cart['version'], $cart['thread_id'], '', hash( 'sha256', 'mvp01-demo-session' ), $wire, wp_generate_uuid4() );
	$orders = $call( 'order_store' );
	$orders->stamp( $order, $link );
	$order->save();
	$orders->reserve( $link );
	$orders->bind( $link, $order->get_id(), wp_generate_uuid4() );
	$orders->pending( $link );
	echo wp_json_encode(
		array(
			'pedido' => $order->get_id(),
			'total'  => $order->get_total(),
			'hilo'   => $cart['thread_id'],
		),
		JSON_UNESCAPED_UNICODE
	) . "\n";
	exit( 0 );
}

if ( 'pagar' === $step ) {
	$order = $need_order();
	$id    = $order->get_id();
	$tx    = (object) array(
		'id'              => 'mvp01-tx-' . $id,
		'reference'       => (string) $id,
		'status'          => 'APPROVED',
		'amount_in_cents' => (int) round( (float) $order->get_total() * 100 ),
		'currency'        => $order->get_currency(),
	);
	$result = bsc_wompi_reconcile_transaction( $tx );
	$drain();
	$order = wc_get_order( $id );
	echo wp_json_encode(
		array(
			'pedido'    => $id,
			'resultado' => true === $result ? 'aprobado' : ( is_wp_error( $result ) ? $result->get_error_message() : 'otro' ),
			'estado'    => $order->get_status(),
		),
		JSON_UNESCAPED_UNICODE
	) . "\n";
	exit( 0 );
}

if ( 'guia' === $step ) {
	$order = $need_order();
	$id    = $order->get_id();
	$code  = '22' . str_pad( (string) ( $id % 100000000 ), 8, '0', STR_PAD_LEFT );
	$url   = 'https://www.servientrega.com/Rastreo?guia=' . $code;
	update_post_meta( $id, '_bsc_tracking_code', $code );
	update_post_meta( $id, '_bsc_tracking_link', $url );
	if ( ! $order->has_status( 'shipped' ) ) {
		$order->update_status( 'shipped', 'Guía ingresada desde la demo local.' );
	}
	update_post_meta( $id, '_bsc_tracking_saved_at', time() );
	do_action( 'bsc_order_tracking_saved', $id, hash( 'sha256', $code . "\n" . $url ) );
	$drain();
	echo wp_json_encode(
		array(
			'pedido' => $id,
			'guia'   => $code,
			'enlace' => $url,
		),
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
	) . "\n";
	exit( 0 );
}

if ( 'entrega' === $step ) {
	$days  = max( 1, (int) ( $argv[2] ?? 4 ) );
	$clock = new class( $days ) implements BSC\Chat\Ports\Clock {
		/** @param int $days Días que se adelanta el reloj. */
		public function __construct( private int $days ) {}
		/** Ahora, adelantado. */
		public function now(): DateTimeImmutable {
			return new DateTimeImmutable( '+' . $this->days . ' days', new DateTimeZone( 'UTC' ) );
		}
	};
	Module::override( 'clock', $clock );
	$counts = $call( 'ask_delivery' )->sweep( 50 );
	Module::flush();
	Module::override( 'clock', null );
	$drain();
	echo 'Barrido con el reloj ' . $days . ' días adelantado: ' . wp_json_encode( $counts ) . "\n";
	exit( 0 );
}

if ( 'estado' === $step ) {
	$out = array();
	$id  = (int) ( $argv[2] ?? 0 );
	if ( $id > 0 && wc_get_order( $id ) ) {
		$order       = wc_get_order( $id );
		$out['pedido'] = array(
			'estado'  => $order->get_status(),
			'guia'    => (string) get_post_meta( $id, '_bsc_tracking_code', true ),
			'entrega' => (string) $order->get_meta( '_bsc_chat_delivery_confirmed_at', true ),
		);
	}
	$out['hilos'] = $wpdb->get_results( "SELECT id, state, owner_id, sequence_no FROM `{$prefix}threads` ORDER BY last_activity_at DESC LIMIT 3", ARRAY_A );
	echo wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) . "\n";
	exit( 0 );
}

echo "Subcomandos: preparar | pedido | pagar <pedido> | guia <pedido> | entrega | estado [pedido] | apagar | encender\n";
exit( 'ayuda' === $step || '' === $step ? 0 : 1 );
