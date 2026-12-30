<?php
/**
 * Estado de entrega único (POS05).
 *
 * Ejercita el código REAL del tema (`inc/order-status.php`, `emails/bsc-emails.php`) con dobles mínimos de WordPress y
 * WooCommerce, así corre en el ejecutor de F02 sin red ni base. Con `BSC_LOCAL_INTEGRATION=1` y el sitio bsc.local
 * disponible, repite lo esencial con pedidos reales de WooCommerce (HPOS) y los borra al terminar. Nunca envía correo:
 * `wp_mail` es un contador.
 *
 * `BSC_POS05_THEME`: raíz alterna del tema (copia mutada) para comprobar que la suite detecta los fallos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$pos05_root = dirname( __DIR__, 4 );
$real  = '1' === getenv( 'BSC_LOCAL_INTEGRATION' );

$mail_log = array();
// Raíz del tema bajo prueba. `BSC_POS05_THEME` apunta a una copia mutada para comprobar que la suite detecta los fallos.
$under_test = (string) ( getenv( 'BSC_POS05_THEME' ) ?: $pos05_root );

if ( $real ) {
	require dirname( $pos05_root, 3 ) . '/wp-load.php';
	if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
		exit( "Sitio local requerido.\n" );
	}
	add_filter(
		'pre_wp_mail',
		static function ( $pre, $atts ) use ( &$mail_log ) {
			$mail_log[] = (string) ( $atts['subject'] ?? '' );
			return true;
		},
		PHP_INT_MAX,
		2
	);
	remove_all_actions( 'woocommerce_order_status_changed' );
	add_action( 'woocommerce_order_status_changed', 'bsc_handle_order_status_email', 10, 3 );
	remove_all_actions( 'bsc_order_email_job' );
} else {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	$GLOBALS['pos05_options'] = array();
	$GLOBALS['pos05_queue']   = array();

	function add_action( ...$args ): bool {
		return true;
	}
	function add_filter( ...$args ): bool {
		return true;
	}
	function get_option( string $name, $default = false ) {
		return $GLOBALS['pos05_options'][ $name ] ?? $default;
	}
	function get_template_directory(): string {
		return dirname( __DIR__, 4 );
	}
	function sanitize_email( string $v ): string {
		return $v;
	}
	function sanitize_key( string $v ): string {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $v ) );
	}
	function wp_json_encode( $v ) {
		return json_encode( $v );
	}
	function wp_mail( $to, $subject, $body, $headers = array() ): bool {
		$GLOBALS['pos05_mail'][] = (string) $subject;
		return true;
	}
	function wc_get_order( $id ) {
		return $GLOBALS['pos05_orders'][ (int) $id ] ?? false;
	}
	function as_has_scheduled_action( ...$args ): bool {
		return false;
	}
	function as_enqueue_async_action( string $hook, array $args = array(), string $group = '', bool $unique = false ): int {
		$GLOBALS['pos05_queue'][] = array( $args[0], $args[1] );
		return 1;
	}
	final class Pos05Line {
		public function __construct( private string $id ) {}
		public function get_method_id(): string {
			return $this->id;
		}
	}
	final class Pos05Date {
		public function __construct( private int $at ) {}
		public function getTimestamp(): int {
			return $this->at;
		}
	}
	/** Doble de WC_Order con la superficie CRUD que usa el tema. */
	class WC_Order {
		public array $meta  = array();
		public array $notes = array();
		public function __construct( private int $id, private string $status, private array $methods, private int $completed ) {}
		public function get_id(): int {
			return $this->id;
		}
		public function get_status(): string {
			return $this->status;
		}
		public function get_meta( string $key, bool $single = true ) {
			return $this->meta[ $key ] ?? '';
		}
		public function update_meta_data( string $key, $value ): void {
			$this->meta[ $key ] = $value;
		}
		public function save_meta_data(): void {}
		public function read_meta_data( bool $force = false ): void {}
		public function add_order_note( string $note ): void {
			$this->notes[] = $note;
		}
		public function get_shipping_methods(): array {
			return array_map( static fn( string $m ) => new Pos05Line( $m ), $this->methods );
		}
		public function get_date_completed() {
			return $this->completed > 0 ? new Pos05Date( $this->completed ) : null;
		}
		public function get_billing_email(): string {
			return '';
		}
		public function get_user() {
			return null;
		}
		public function get_order_number(): string {
			return (string) $this->id;
		}
	}
	require_once $under_test . '/inc/order-status.php';
	require_once $under_test . '/emails/bsc-emails.php';
}

$checks   = 0;
$failures = array();
function pos05_check( bool $ok, string $label ): void {
	global $checks, $failures;
	++$checks;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) {
		$failures[] = $label;
	}
}

$created = array();
$next_id = 90000;

/**
 * Crea un pedido sintético.
 *
 * @param string $status  Estado.
 * @param array  $meta    Metas.
 * @param array  $methods Métodos de envío (ids).
 * @param int    $done    Instante de completado (0 = ninguno).
 */
function pos05_order( string $status, array $meta = array(), array $methods = array( 'flat_rate' ), int $done = 0 ) {
	global $real, $created, $next_id;
	if ( ! $real ) {
		$order = new WC_Order( ++$next_id, $status, $methods, $done );
		foreach ( $meta as $k => $v ) {
			$order->meta[ $k ] = $v;
		}
		$GLOBALS['pos05_orders'][ $order->get_id() ] = $order;
		return $order;
	}
	$order = wc_create_order();
	$order->set_billing_email( 'pos05-synthetic@example.invalid' );
	foreach ( $methods as $m ) {
		$item = new WC_Order_Item_Shipping();
		$item->set_method_id( $m );
		$item->set_method_title( $m );
		$order->add_item( $item );
	}
	foreach ( $meta as $k => $v ) {
		$order->update_meta_data( $k, $v );
	}
	$order->set_status( $status );
	if ( $done > 0 ) {
		$order->set_date_completed( $done );
	}
	$order->save();
	$created[] = $order->get_id();
	return wc_get_order( $order->get_id() );
}

function pos05_mail_count(): int {
	global $real, $mail_log;
	return $real ? count( $mail_log ) : count( $GLOBALS['pos05_mail'] ?? array() );
}

function pos05_set_activation( int $at ): void {
	global $real;
	if ( $real ) {
		if ( $at > 0 ) {
			update_option( 'bsc_chat_tracking_activated_at', (string) $at, false );
		} else {
			delete_option( 'bsc_chat_tracking_activated_at' );
		}
	} else {
		$GLOBALS['pos05_options']['bsc_chat_tracking_activated_at'] = $at;
	}
}

$original = $real ? get_option( 'bsc_chat_tracking_activated_at', null ) : null;
$now      = time();
$proof    = array( '_bsc_chat_delivery_confirmed_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ) );

try {
	echo ( $real ? 'Modo: WordPress real (bsc.local)' : 'Modo: dobles' ) . PHP_EOL;

	// La clave de la marca es la misma que escribe el chat.
	$tracking_src = (string) file_get_contents( $pos05_root . '/plugins/bsc-chat/src/Infrastructure/Store/Tracking.php' );
	pos05_check( str_contains( $tracking_src, "DELIVERY_META = '" . BSC_ORDER_DELIVERY_META . "'" ), 'la marca de entrega del tema es la del chat' );
	pos05_check( str_contains( $tracking_src, "CASE_META = '" . BSC_ORDER_CASE_META . "'" ), 'la marca de caso del tema es la del chat' );

	// ---------------------------------------------------------------- Con el chat apagado: paridad con el comportamiento previo.
	pos05_set_activation( 0 );
	$old = array();
	foreach ( array( 'pending', 'on-hold', 'processing', 'preparing', 'shipped', 'completed', 'cancelled', 'refunded', 'failed' ) as $st ) {
		$o = pos05_order( $st );
		// Antes: el correo de entregado salía con cualquier `completed` y el panel mostraba lo del mapa.
		$old[ $st ] = 'completed' === $st;
		pos05_check( bsc_order_may_send_delivered_email( $o ) === $old[ $st ], "apagado: correo de entregado en $st = " . ( $old[ $st ] ? 'sí' : 'no' ) );
	}
	pos05_check( 'Enviado' === bsc_get_order_status_display( 'completed' )['label'] && 'Enviado' === bsc_get_order_status_display( 'wc-shipped' )['label'], 'apagado: el panel y la cuenta siguen diciendo Enviado' );
	pos05_check( 'shipped' === bsc_map_order_to_bar( pos05_order( 'completed' ) ), 'apagado: la barra de la cuenta sigue en Enviado' );
	$o = pos05_order( 'completed' );
	pos05_check( 'legacy' === bsc_get_order_delivery_state( $o )['evidence'], 'apagado: completed es evidencia heredada' );
	$before = pos05_mail_count();
	pos05_check( bsc_handle_order_status_email( $o->get_id(), 'processing', 'completed' ) === null, 'apagado: el gancho no falla' );

	// ---------------------------------------------------------------- Con el chat encendido.
	pos05_set_activation( $now - 3600 );

	// Pedido físico enviado: nunca entregado.
	foreach ( array( 'shipped', 'processing', 'preparing' ) as $st ) {
		$s = bsc_get_order_delivery_state( pos05_order( $st ) );
		pos05_check( ! $s['delivered'] && 'in_transit' === $s['state'], "físico $st sin prueba: no entregado" );
	}
	$s = bsc_get_order_delivery_state( pos05_order( 'completed', array(), array( 'flat_rate' ), $now ) );
	pos05_check( ! $s['delivered'] && 'in_transit' === $s['state'], 'físico completed sin prueba: no entregado' );

	// Entregado con evidencia.
	$delivered = pos05_order( 'completed', $proof, array( 'flat_rate' ), $now );
	$s         = bsc_get_order_delivery_state( $delivered );
	pos05_check( $s['delivered'] && 'confirmed' === $s['evidence'], 'físico con prueba: entregado (confirmed)' );
	pos05_check( 'shipped' === bsc_map_order_to_bar( $delivered ), 'la cuenta nunca promete más que Enviado (la barra aún no tiene paso Entregado)' );
	$shipped_with_proof = bsc_get_order_delivery_state( pos05_order( 'shipped', $proof ) );
	pos05_check( $shipped_with_proof['delivered'], 'con prueba, el estado shipped también cuenta como entregado' );

	// Recogida, showroom y taller: completar es la entrega en mano.
	foreach ( array( 'pickup', 'local_pickup' ) as $m ) {
		$s = bsc_get_order_delivery_state( pos05_order( 'completed', array(), array( $m ), $now ) );
		pos05_check( $s['delivered'] && 'handover' === $s['evidence'], "recogida ($m) completada: entregada en mano" );
	}
	$s = bsc_get_order_delivery_state( pos05_order( 'completed', array(), array(), $now ) );
	pos05_check( $s['delivered'] && 'handover' === $s['evidence'], 'taller (sin envío) completado: entregado en mano' );
	$s = bsc_get_order_delivery_state( pos05_order( 'completed', array( '_bsc_is_showroom_sale' => '1' ), array( 'flat_rate' ), $now ) );
	pos05_check( $s['delivered'] && 'handover' === $s['evidence'], 'showroom completado: entregado en mano' );
	$s = bsc_get_order_delivery_state( pos05_order( 'processing', array(), array( 'pickup' ) ) );
	pos05_check( ! $s['delivered'], 'recogida aún sin completar: no entregada' );

	// Pedido histórico (completado antes de encender) conserva su estado.
	$s = bsc_get_order_delivery_state( pos05_order( 'completed', array(), array( 'flat_rate' ), $now - 86400 ) );
	pos05_check( $s['delivered'] && 'legacy' === $s['evidence'], 'histórico anterior a la activación: se conserva' );

	// Caso abierto y estados cancelados: revisión, nunca entregado.
	$s = bsc_get_order_delivery_state( pos05_order( 'completed', $proof + array( '_bsc_chat_case_open' => 'incident' ), array( 'flat_rate' ), $now ) );
	pos05_check( ! $s['delivered'] && $s['review'] && 'review' === $s['state'], 'caso abierto con prueba: revisión, no entregado' );
	$s = bsc_get_order_delivery_state( pos05_order( 'completed', array( '_bsc_chat_case_open' => 'not_arrived' ), array( 'pickup' ), $now ) );
	pos05_check( ! $s['delivered'] && $s['review'], 'caso abierto en recogida: revisión' );
	foreach ( array( 'cancelled', 'refunded', 'failed' ) as $st ) {
		$s = bsc_get_order_delivery_state( pos05_order( $st, $proof ) );
		pos05_check( ! $s['delivered'], "$st con marca: no entregado" );
	}
	pos05_check( bsc_get_order_delivery_state( pos05_order( 'cancelled' ) )['review'], 'cancelado: queda para revisión' );

	// ---------------------------------------------------------------- Correo: panel, cuenta y correo coinciden.
	$mail0 = pos05_mail_count();
	$held  = pos05_order( 'completed', array(), array( 'flat_rate' ), $now );
	pos05_check( true === bsc_deliver_order_email( $held->get_id(), 'completed' ), 'sin prueba: la entrega del correo se resuelve sin error' );
	pos05_check( true === bsc_deliver_order_email( $held->get_id(), 'completed', array( 'force' => true ) ), 'sin prueba: ni siquiera forzado' );
	pos05_check( pos05_mail_count() === $mail0, 'sin prueba: no sale ningún correo de entregado' );
	$held = wc_get_order( $held->get_id() );
	$held_notes = $real ? array_map( static fn( $n ) => (string) $n->content, wc_get_order_notes( array( 'order_id' => $held->get_id() ) ) ) : $held->notes;
	$held_notes = array_values( array_filter( $held_notes, static fn( string $n ): bool => str_contains( $n, 'retenido' ) ) );
	pos05_check( 1 === count( $held_notes ), 'sin prueba: una sola nota interna, sin repetirse' );
	pos05_check( '1' === (string) $held->get_meta( '_bsc_delivered_email_held', true ), 'sin prueba: queda la marca de retenido' );

	$cased = pos05_order( 'completed', $proof + array( '_bsc_chat_case_open' => 'damaged' ), array( 'flat_rate' ), $now );
	bsc_deliver_order_email( $cased->get_id(), 'completed', array( 'force' => true ) );
	pos05_check( pos05_mail_count() === $mail0, 'caso abierto: no sale el correo de entregado' );

	$cancelled = pos05_order( 'cancelled', $proof );
	bsc_deliver_order_email( $cancelled->get_id(), 'completed', array( 'force' => true ) );
	pos05_check( pos05_mail_count() === $mail0, 'cancelado: no sale el correo de entregado' );

	// El gancho de cambio de estado: sin prueba no encola; con prueba sí.
	if ( ! $real ) {
		$GLOBALS['pos05_queue'] = array();
		$h                      = pos05_order( 'completed', array(), array( 'flat_rate' ), $now );
		bsc_handle_order_status_email( $h->get_id(), 'shipped', 'completed' );
		pos05_check( array() === $GLOBALS['pos05_queue'], 'gancho: completed sin prueba no encola correo' );
		$p = pos05_order( 'completed', $proof, array( 'flat_rate' ), $now );
		bsc_handle_order_status_email( $p->get_id(), 'shipped', 'completed' );
		pos05_check( array( array( $p->get_id(), 'completed' ) ) === $GLOBALS['pos05_queue'], 'gancho: completed con prueba encola el correo' );
		$GLOBALS['pos05_queue'] = array();
		$pk = pos05_order( 'completed', array(), array( 'pickup' ), $now );
		bsc_handle_order_status_email( $pk->get_id(), 'processing', 'completed' );
		pos05_check( array( array( $pk->get_id(), 'completed' ) ) === $GLOBALS['pos05_queue'], 'gancho: recogida completada encola el correo' );
		// La confirmación de pago no se rompe: completed desde pendiente sigue siendo «pago recibido».
		$GLOBALS['pos05_queue'] = array();
		$pay = pos05_order( 'completed', array(), array( 'flat_rate' ), $now );
		bsc_handle_order_status_email( $pay->get_id(), 'on-hold', 'completed' );
		pos05_check( array( array( $pay->get_id(), 'processing' ) ) === $GLOBALS['pos05_queue'], 'gancho: pago confirmado desde on-hold sigue siendo processing' );
		$GLOBALS['pos05_queue'] = array();
		bsc_handle_order_status_email( $pay->get_id(), 'cancelled', 'completed' );
		pos05_check( array() === $GLOBALS['pos05_queue'], 'gancho: archivar un cancelado no envía nada' );
	}

	// Camino permitido: llega más allá de la compuerta (sin destinatario en los dobles).
	$ok = pos05_order( 'completed', $proof, array( 'flat_rate' ), $now );
	if ( $real ) {
		$sent = bsc_deliver_order_email( $ok->get_id(), 'completed' );
		pos05_check( $sent && pos05_mail_count() === $mail0 + 1, 'con prueba: sale un correo de entregado (interceptado, no real)' );
		pos05_check( str_contains( (string) end( $mail_log ), 'fue entregado' ), 'con prueba: el asunto es el de entregado' );
	} else {
		pos05_check( false === bsc_deliver_order_email( $ok->get_id(), 'completed' ), 'con prueba: pasa la compuerta (se detiene después, sin destinatario)' );
		pos05_check( array() === $ok->notes, 'con prueba: no deja nota de retenido' );
	}

	// Los otros correos no pasan por la compuerta de entrega.
	$sh = pos05_order( 'shipped', array(), array( 'flat_rate' ) );
	pos05_check( ! bsc_deliver_order_email( $sh->get_id(), 'bogus' ), 'estado desconocido: false como antes' );

	// ---------------------------------------------------------------- Solo se usa la API de pedidos (HPOS).
	$src = (string) file_get_contents( $pos05_root . '/inc/order-status.php' ) . (string) file_get_contents( $pos05_root . '/emails/bsc-emails.php' );
	pos05_check( 1 !== preg_match( '/\b(get|update|delete)_post_meta\s*\(/', $src ), 'el tema no usa *_post_meta para el estado de entrega' );

} finally {
	if ( $real ) {
		foreach ( $created as $id ) {
			$o = wc_get_order( $id );
			if ( $o ) {
				$o->delete( true );
			}
		}
		if ( null === $original ) {
			delete_option( 'bsc_chat_tracking_activated_at' );
		} else {
			update_option( 'bsc_chat_tracking_activated_at', $original, false );
		}
	}
}

echo json_encode( array( 'checks' => $checks, 'failures' => $failures ) ) . PHP_EOL;
exit( $failures ? 1 : 0 );
