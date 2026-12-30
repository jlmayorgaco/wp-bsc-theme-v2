<?php
/** Offline policy regression using synthetic identities only; never contacts or loads WooCommerce. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/inc/recovery-simulation.php';

$now = 1800000000;
$orders = array(
	array( 'id' => 'order-pending', 'customer_id' => 7, 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => true, 'fingerprint' => 'items-a' ),
	array( 'id' => 'order-approved', 'customer_id' => 8, 'status' => 'processing', 'needs_payment' => true, 'payment_approved' => true, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'order-uncertain', 'customer_id' => 9, 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => true, 'transaction_id' => 'synthetic-tx' ),
	array( 'id' => 'order-on-hold', 'customer_id' => 15, 'status' => 'on-hold', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'order-invalid', 'customer_id' => 10, 'status' => 'failed', 'needs_payment' => false, 'valid' => false, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'order-no-consent', 'customer_id' => 11, 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => false ),
	array( 'id' => 'order-copy', 'customer_id' => 7, 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => true, 'fingerprint' => 'items-a' ),
);
$carts = array(
	array( 'id' => 'cart-order-overlap', 'customer_id' => 7, 'idle_hours' => 12, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'cart-eligible', 'customer_id' => 12, 'idle_hours' => 12, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'cart-duplicate', 'customer_id' => 12, 'idle_hours' => 13, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'cart-no-consent', 'customer_id' => 13, 'idle_hours' => 12, 'valid' => true, 'email_valid' => true, 'consent' => false ),
	array( 'id' => 'cart-too-new', 'customer_id' => 14, 'idle_hours' => 2, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'cart-already-reminded', 'customer_id' => 16, 'idle_hours' => 12, 'valid' => true, 'email_valid' => true, 'consent' => true, 'reminded' => true ),
	array( 'id' => 'cart-malformed', 'customer_id' => 17, 'idle_hours' => '12', 'valid' => true, 'email_valid' => true, 'consent' => 'yes' ),
	array( 'id' => 'cart-opted-out', 'customer_id' => 18, 'idle_hours' => 12, 'valid' => true, 'email_valid' => true, 'consent' => true, 'unsubscribed' => true ),
	'not-an-object',
);
$report = bsc_recovery_simulate( $carts, $orders, $now );
$by_id = array_column( $report['decisions'], 'decision', 'id' );
$later_paid = array_replace( $orders[1], array( 'customer_id' => 7 ) );
$collision = bsc_recovery_simulate( array( $carts[0] ), array( $orders[0], $later_paid ), $now );
$reminded = bsc_recovery_simulate( array(), array( $orders[0] + array( 'reminded' => true ) ), $now );
$checks = array(
	'a later approval suppresses both streams for the same identity' => 0 === $collision['eligible_orders'] && 0 === $collision['eligible_carts'],
	'frequency limit applies to orders' => 1 === ( $reminded['excluded']['frequency_limit'] ?? 0 ),
	'simulation never contacts' => 0 === $report['contacts_sent'],
	'one eligible order wins over a matching cart' => 1 === $report['eligible_orders'] && 'pending_order_exists' === $by_id['cart-order-overlap'],
	'approved payments are excluded' => 'payment_approved' === $by_id['order-approved'],
	'uncertain transactions are excluded' => 'payment_uncertain' === $by_id['order-uncertain'],
	'on hold orders are treated as uncertain' => 'payment_uncertain' === $by_id['order-on-hold'],
	'invalid orders are excluded' => 'invalid_order' === $by_id['order-invalid'],
	'missing consent excludes an order' => 'no_consent' === $by_id['order-no-consent'],
	'duplicate order is excluded' => 'duplicate_order' === $by_id['order-copy'],
	'cart consent and inactivity are required' => 'no_consent' === $by_id['cart-no-consent'] && 'not_inactive' === $by_id['cart-too-new'],
	'a reminder cannot exceed its frequency limit' => 'frequency_limit' === $by_id['cart-already-reminded'],
	'malformed and incorrectly typed fixtures fail closed' => 'invalid_candidate' === $by_id['cart-malformed'] && 'invalid_candidate' === $by_id['synthetic'],
	'latest opt-out blocks a contact' => 'unsubscribed' === $by_id['cart-opted-out'],
	'duplicate cart identity is counted once' => 1 === $report['eligible_carts'] && 'duplicate_cart' === $by_id['cart-duplicate'],
	'rows without a channel count as email' => array( 'email' => 2, 'whatsapp' => 0 ) === $report['eligible_by_channel'] && 2 === $report['eligible_people'],
);

// Canales: permiso por canal, una persona reconocida por cuenta, correo o celular y un solo contacto entre canales.
$channel_carts = array(
	// Permiso solo de correo: no alcanza para WhatsApp.
	array( 'id' => 'wa-email-consent-only', 'customer_id' => 30, 'channel' => 'whatsapp', 'phone' => '+57 300 000 0030', 'phone_valid' => true, 'idle_hours' => 12, 'valid' => true, 'consent' => array( 'email' => true ) ),
	// Un booleano se refiere al canal del candidato.
	array( 'id' => 'wa-own-consent', 'customer_id' => 31, 'channel' => 'whatsapp', 'phone' => '3000000031', 'phone_valid' => true, 'idle_hours' => 12, 'valid' => true, 'consent' => true ),
	// La misma persona (cuenta 31) por correo: duplicado entre canales.
	array( 'id' => 'email-same-person', 'customer_id' => 31, 'email' => 'p31@example.test', 'email_valid' => true, 'idle_hours' => 12, 'valid' => true, 'consent' => true ),
	// Persona enlazada solo por celular con una bolsa por correo de otra fila.
	array( 'id' => 'email-linked-by-phone', 'email' => 'p32@example.test', 'phone' => '300-000-0032', 'email_valid' => true, 'idle_hours' => 12, 'valid' => true, 'consent' => array( 'email' => true, 'whatsapp' => true ) ),
	array( 'id' => 'wa-linked-by-phone', 'channel' => 'whatsapp', 'phone' => '(300) 000 0032', 'phone_valid' => true, 'idle_hours' => 12, 'valid' => true, 'consent' => array( 'whatsapp' => true ) ),
	// Baja por WhatsApp de una persona que también tiene bolsa por correo: se suprime en ambos.
	array( 'id' => 'email-before-optout', 'email' => 'p33@example.test', 'phone' => '3000000033', 'email_valid' => true, 'idle_hours' => 12, 'valid' => true, 'consent' => true ),
	array( 'id' => 'wa-optout', 'channel' => 'whatsapp', 'phone' => '3000000033', 'phone_valid' => true, 'idle_hours' => 12, 'valid' => true, 'consent' => true, 'unsubscribed' => true ),
	// Bolsa por WhatsApp de quien ya tiene un pedido pendiente por correo, enlazada por correo.
	array( 'id' => 'wa-has-order', 'channel' => 'whatsapp', 'email' => 'p34@example.test', 'phone' => '3000000034', 'phone_valid' => true, 'idle_hours' => 12, 'valid' => true, 'consent' => true ),
	// WhatsApp sin celular usable.
	array( 'id' => 'wa-bad-phone', 'customer_id' => 35, 'channel' => 'whatsapp', 'phone_valid' => false, 'idle_hours' => 12, 'valid' => true, 'consent' => true ),
	// Formas inválidas fallan cerradas.
	array( 'id' => 'sms-unknown-channel', 'customer_id' => 36, 'channel' => 'sms', 'email_valid' => true, 'idle_hours' => 12, 'valid' => true, 'consent' => true ),
	array( 'id' => 'consent-unknown-channel', 'customer_id' => 37, 'email_valid' => true, 'idle_hours' => 12, 'valid' => true, 'consent' => array( 'sms' => true ) ),
	array( 'id' => 'wa-missing-phone-flag', 'customer_id' => 38, 'channel' => 'whatsapp', 'phone' => '3000000038', 'idle_hours' => 12, 'valid' => true, 'consent' => true ),
);
$channel_orders = array(
	array( 'id' => 'order-email-p34', 'email' => 'P34@example.test', 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	// Pago incierto por WhatsApp de la persona 39 suprime su pedido por correo.
	array( 'id' => 'order-email-p39', 'customer_id' => 39, 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'order-wa-p39-uncertain', 'customer_id' => 39, 'channel' => 'whatsapp', 'phone' => '3000000039', 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'phone_valid' => true, 'consent' => true, 'uncertain' => true ),
	// Dos pedidos pendientes de una persona por canales distintos: un solo contacto.
	array( 'id' => 'order-email-p40', 'customer_id' => 40, 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'email_valid' => true, 'consent' => true ),
	array( 'id' => 'order-wa-p40', 'customer_id' => 40, 'channel' => 'whatsapp', 'phone' => '3000000040', 'status' => 'pending', 'needs_payment' => true, 'valid' => true, 'phone_valid' => true, 'consent' => true ),
);
$multi = bsc_recovery_simulate( $channel_carts, $channel_orders, $now );
$by = array_column( $multi['decisions'], 'decision', 'id' );
$reversed = bsc_recovery_simulate( array_reverse( $channel_carts ), array_reverse( $channel_orders ), $now );
$checks += array(
	'email consent never covers WhatsApp' => 'no_consent' === $by['wa-email-consent-only'],
	'a boolean consent applies to the candidate channel' => 'eligible' === $by['wa-own-consent'],
	'the same account on another channel is one contact' => 'duplicate_channel' === $by['email-same-person'],
	'people linked only by phone are one contact' => 'eligible' === $by['email-linked-by-phone'] && 'duplicate_channel' === $by['wa-linked-by-phone'],
	'an opt-out on one channel suppresses the other' => 'suppressed_identity' === $by['email-before-optout'] && 'unsubscribed' === $by['wa-optout'],
	'a pending order on email wins over a WhatsApp cart' => 'eligible' === $by['order-email-p34'] && 'pending_order_exists' === $by['wa-has-order'],
	'an uncertain payment on WhatsApp suppresses the email order' => 'suppressed_identity' === $by['order-email-p39'] && 'payment_uncertain' === $by['order-wa-p39-uncertain'],
	'two pending orders across channels are one contact' => 'eligible' === $by['order-email-p40'] && 'duplicate_channel' === $by['order-wa-p40'],
	'WhatsApp needs a usable phone' => 'invalid_contact' === $by['wa-bad-phone'],
	'unknown channels and malformed consent fail closed' => 'invalid_candidate' === $by['sms-unknown-channel'] && 'invalid_candidate' === $by['consent-unknown-channel'] && 'invalid_candidate' === $by['wa-missing-phone-flag'],
	'aggregates count each person once and split by channel' => 4 === $multi['eligible_people'] && 2 === $multi['eligible_orders'] && 2 === $multi['eligible_carts'] && array( 'email' => 3, 'whatsapp' => 1 ) === $multi['eligible_by_channel'],
	'cross-channel totals do not depend on batch order' => $multi['eligible_people'] === $reversed['eligible_people'] && $multi['excluded']['duplicate_channel'] === $reversed['excluded']['duplicate_channel'],
	'cross-channel simulation never contacts' => 0 === $multi['contacts_sent'],
);
foreach ( $checks as $label => $passed ) {
	if ( ! $passed ) {
		fwrite( STDERR, "FAIL $label\n" );
		exit( 1 );
	}
	echo "PASS $label\n";
}
