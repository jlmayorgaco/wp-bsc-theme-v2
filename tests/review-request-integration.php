<?php
/**
 * DEM-09: solicitud de reseña tras la entrega. Fixtures sintéticos que se borran al final; ningún correo sale
 * (pre_wp_mail captura el mensaje) y ninguna llamada de red.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
defined( 'DISABLE_WP_CRON' ) || define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

$captured = array();
add_filter(
	'pre_wp_mail',
	static function ( $pre, $args ) use ( &$captured ) {
		if ( str_contains( (string) ( $args['subject'] ?? '' ), 'Cuéntanos' ) ) {
			$captured[] = $args;
		}
		return true;
	},
	PHP_INT_MAX,
	2
);

$ok  = 0;
$bad = 0;
$c   = static function ( bool $r, string $d ) use ( &$ok, &$bad ): void {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? ++$ok : ++$bad;
};

// Options restored at the end.
$saved = array();
foreach ( array( 'bsc_review_request_enabled', 'bsc_review_request_days', 'bsc_reviews_enabled', 'bsc_contact_gate_ledger', 'bsc_contact_gate_log', 'bsc_contact_gate_paused', 'bsc_contact_gate_max_per_window' ) as $key ) {
	$saved[ $key ] = get_option( $key, null );
}

$users    = array();
$orders   = array();
$products = array();

$make_user = static function ( string $tag ) use ( &$users ): int {
	$id = wp_insert_user(
		array(
			'user_login' => 'dem09_' . $tag . '_' . wp_generate_password( 6, false ),
			'user_pass'  => wp_generate_password( 20 ),
			'user_email' => 'dem09-' . $tag . '-' . strtolower( wp_generate_password( 6, false ) ) . '@example.invalid',
			'first_name' => 'Prueba',
			'role'       => 'customer',
		)
	);
	$users[] = (int) $id;
	return (int) $id;
};
$make_product = static function ( string $stock ) use ( &$products ): WC_Product_Simple {
	$p = new WC_Product_Simple();
	$p->set_name( 'Producto DEM09 ' . $stock );
	$p->set_regular_price( '50000' );
	$p->set_manage_stock( false );
	$p->set_stock_status( $stock );
	$p->set_status( 'publish' );
	$p->save();
	$products[] = $p->get_id();
	return $p;
};
$make_order = static function ( int $user_id, array $prods, string $status = 'completed' ) use ( &$orders ): WC_Order {
	$o = new WC_Order();
	$o->set_customer_id( $user_id );
	$o->set_billing_email( 'billing-dem09@example.invalid' );
	foreach ( $prods as $p ) {
		$o->add_product( $p, 1 );
	}
	$o->calculate_totals( false );
	$o->set_status( 'processing' );
	$o->save();
	// Pickup-style order: completing it is the hand-over, so delivery is proven without BSC Chat.
	$o->set_status( $status );
	$o->save();
	$orders[] = $o->get_id();
	return $o;
};
$count_events = static function ( int $order_id ): int {
	$n = 0;
	foreach ( (array) _get_cron_array() as $events ) {
		foreach ( (array) ( $events[ BSC_REVIEW_REQUEST_HOOK ] ?? array() ) as $event ) {
			if ( array( $order_id ) === $event['args'] ) {
				++$n;
			}
		}
	}
	return $n;
};
$fresh = static fn( int $id ): WC_Order => wc_get_order( $id );

try {
	delete_option( 'bsc_review_request_days' );
	update_option( 'bsc_contact_gate_paused', 0 );
	update_option( 'bsc_contact_gate_max_per_window', 1 );
	$consent = true;
	$purpose = 'followup';
	add_filter( 'bsc_abandoned_cart_email_consent', '__return_true' );
	add_filter( 'bsc_contact_gate_sources', static fn() => array( 'fixture' ) );
	add_filter(
		'bsc_contact_gate_facts',
		static function ( $facts, $identity ) use ( &$consent, &$purpose ) {
			if ( ! str_ends_with( $identity['email'], '@example.invalid' ) ) {
				return null;
			}
			return array(
				'consent'           => true === $consent ? array( 'channel' => 'email', 'purpose' => $purpose, 'source' => 'fixture', 'granted_at' => time() - 3600 ) : $consent,
				'withdrawn_at'      => false === $consent ? time() : 0,
				'paid_after_origin' => false,
				'issue_open'        => false,
			);
		},
		10,
		2
	);

	$gone  = $make_product( 'outofstock' );
	$live  = $make_product( 'instock' );
	$buyer = $make_user( 'a' );

	// 1. Apagado por defecto: nada se programa.
	delete_option( 'bsc_review_request_enabled' );
	update_option( 'bsc_reviews_enabled', 1 );
	$c( ! bsc_review_request_enabled(), 'apagado por defecto' );
	$c( 7 === bsc_review_request_days(), 'siete días por defecto' );
	$o_off = $make_order( $buyer, array( $gone ) );
	$c( 0 === $count_events( $o_off->get_id() ) && '' === (string) $fresh( $o_off->get_id() )->get_meta( BSC_REVIEW_REQUEST_SCHEDULED, true ), 'interruptor apagado: no se programa nada' );
	$c( 'off' === bsc_review_request_send( $o_off->get_id() ) && array() === $captured, 'interruptor apagado: el envío directo tampoco sale' );

	// 2. Encendido: se programa una vez, N días después.
	update_option( 'bsc_review_request_enabled', 1 );
	update_option( 'bsc_review_request_days', 3 );
	$o = $make_order( $buyer, array( $gone, $live ) );
	$c( 1 === $count_events( $o->get_id() ), 'encendido: un evento programado al entregar' );
	$when = wp_next_scheduled( BSC_REVIEW_REQUEST_HOOK, array( $o->get_id() ) );
	$c( false !== $when && abs( $when - ( time() + 3 * DAY_IN_SECONDS ) ) < 120, 'se programa a los días configurados' );
	$fresh( $o->get_id() )->save();
	bsc_review_request_maybe_schedule( $o->get_id() );
	$c( 1 === $count_events( $o->get_id() ), 'guardar de nuevo no duplica el evento' );

	// 3. Envío: contenido, sin botón de compra, con producto agotado.
	$c( 'sent' === bsc_review_request_send( $o->get_id() ) && 1 === count( $captured ), 'se envía una vez (capturado, no enviado)' );
	$mail = $captured[0] ?? array( 'to' => '', 'subject' => '', 'message' => '' );
	$to   = is_array( $mail['to'] ) ? implode( ',', $mail['to'] ) : (string) $mail['to'];
	$c( strtolower( get_userdata( $buyer )->user_email ) === strtolower( $to ), 'va al correo de la cuenta autorizada, no al de facturación' );
	$c( str_contains( (string) $mail['subject'], '#' . $o->get_order_number() ), 'el asunto menciona el pedido' );
	$body = (string) $mail['message'];
	$c( str_contains( $body, '#bsc-reviews' ) && str_contains( $body, (string) wp_parse_url( get_permalink( $gone->get_id() ), PHP_URL_PATH ) ), 'enlace de reseña del producto agotado' );
	$c( str_contains( $body, (string) wp_parse_url( get_permalink( $live->get_id() ), PHP_URL_PATH ) ), 'enlace de reseña del producto disponible' );
	$c( ! preg_match( '/add-to-cart|Comprar|Añadir al carrito|Agregar al carrito/iu', $body ), 'sin botón de compra' );
	$c( '' !== (string) $fresh( $o->get_id() )->get_meta( BSC_REVIEW_REQUEST_SENT, true ), 'queda marcado como enviado' );

	// 4. Idempotencia.
	$c( 'sent_before' === bsc_review_request_send( $o->get_id() ) && 1 === count( $captured ), 'un segundo envío no sale' );
	$repeat = $make_order( $buyer, array( $live ) );
	$c( 0 === $count_events( $repeat->get_id() ) && 'consent' === bsc_review_request_send( $repeat->get_id() ) && 1 === count( $captured ), 'otro pedido respeta el tope por persona' );
	$buyer = $make_user( 'b' );

	// 5. Reverificación del estado al enviar.
	foreach ( array( 'cancelled', 'refunded', 'failed' ) as $status ) {
		$x = $make_order( $buyer, array( $live ) );
		$x->set_status( $status );
		$x->save();
		$before = count( $captured );
		$c( 'skipped' === bsc_review_request_send( $x->get_id() ) && count( $captured ) === $before, "pedido $status: no se envía" );
	}
	$y = $make_order( $buyer, array( $live ) );
	$y->set_status( 'processing' );
	$y->save();
	$before = count( $captured );
	$c( 'skipped' === bsc_review_request_send( $y->get_id() ) && count( $captured ) === $before, 'pedido ya no entregado al enviar: no se envía' );

	// Reseñas apagadas entre programar y enviar.
	$z = $make_order( $buyer, array( $live ) );
	update_option( 'bsc_reviews_enabled', 0 );
	$before = count( $captured );
	$c( 'off' === bsc_review_request_send( $z->get_id() ) && count( $captured ) === $before, 'reseñas apagadas: no se envía' );
	update_option( 'bsc_reviews_enabled', 1 );

	// 6. Consentimiento.
	$purpose = 'commercial';
	$promo = $make_order( $buyer, array( $live ) );
	$c( 0 === $count_events( $promo->get_id() ) && 'consent' === bsc_review_request_send( $promo->get_id() ), 'el permiso comercial y el del carrito no autorizan reseñas' );
	$purpose = 'followup';
	$partial = $make_order( $buyer, array( $live ) );
	$refund = wc_create_refund( array( 'order_id' => $partial->get_id(), 'amount' => 1000, 'refund_payment' => false ) );
	$c( $refund instanceof WC_Order_Refund && 'skipped' === bsc_review_request_send( $partial->get_id() ), 'ni siquiera un reembolso parcial permite el envío' );
	$consent = false;
	$n       = $make_order( $buyer, array( $live ) );
	$c( 0 === $count_events( $n->get_id() ), 'sin autorización: no se programa' );
	$before = count( $captured );
	$c( 'consent' === bsc_review_request_send( $n->get_id() ) && count( $captured ) === $before, 'sin autorización: no se envía' );
	$consent = 'yes';
	$c( '' === bsc_review_request_consented_email( $n ), 'una respuesta distinta de true no cuenta' );
	$consent = true;
	$guest   = $make_order( 0, array( $live ) );
	$c( 0 === $count_events( $guest->get_id() ) && 'consent' === bsc_review_request_send( $guest->get_id() ) && count( $captured ) === $before, 'pedido de invitada: sin cuenta no hay autorización' );
	$q       = $make_order( $buyer, array( $live ) );
	$c( 1 === $count_events( $q->get_id() ), 'hay una solicitud real en cola antes de retirar el permiso' );
	update_option( 'bsc_contact_gate_paused', 1 );
	$c( 'consent' === bsc_review_request_send( $q->get_id() ), 'la pausa general detiene un envío ya programado' );
	update_option( 'bsc_contact_gate_paused', 0 );
	$consent = false;
	$before  = count( $captured );
	$c( 'consent' === bsc_review_request_send( $q->get_id() ) && count( $captured ) === $before, 'autorización retirada antes del envío: no sale' );
	$consent = true;
	remove_all_filters( 'bsc_contact_gate_facts' );
	$c( '' === bsc_review_request_consented_email( $q ), 'sin almacén de autorizaciones: no se envía' );
	$c( 1 === count( $captured ), 'solo salió la solicitud autorizada al capturador local' );
} finally {
	if ( isset( $refund ) && $refund instanceof WC_Order_Refund ) {
		$refund->delete( true );
	}
	foreach ( $orders as $id ) {
		wp_clear_scheduled_hook( BSC_REVIEW_REQUEST_HOOK, array( $id ) );
		$o = wc_get_order( $id );
		if ( $o ) {
			$o->delete( true );
		}
	}
	foreach ( $products as $id ) {
		wp_delete_post( $id, true );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $users as $id ) {
		wp_delete_user( $id );
	}
	foreach ( $saved as $key => $value ) {
		null === $value ? delete_option( $key ) : update_option( $key, $value );
	}
}

echo "\n$ok passed, $bad failed\n";
exit( $bad ? 1 : 0 );
