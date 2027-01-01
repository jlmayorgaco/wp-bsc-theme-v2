<?php
/**
 * LOG-03 (#190): un reclamo abierto suspende las promociones por correo de esa persona.
 * Alcance: los filtros del tema. Las promociones por WhatsApp del chat deciden con `_bsc_chat_case_open` y no
 * consultan este estado.
 *
 * El estado se consulta con `bsc_claim_status()` y no guarda nada nuevo: se calcula cada vez a partir de
 * - casos de envío abiertos en sus pedidos (`_bsc_open_claim`, ver inc/shipment-tracking.php), y
 * - solicitudes de reclamo, retracto o garantía del formulario que sigan «Nuevo» o «En seguimiento».
 * Al cerrar el caso o responder la solicitud, la suspensión se levanta sola.
 *
 * El bloqueo de envíos está apagado por defecto (`bsc_claim_promo_hold_enabled`). Encendido, solo puede negar:
 * nunca convierte en permitido un contacto que otra regla rechazó. No toca correos transaccionales, precios,
 * cupones ni puntos; esas reglas no están definidas.
 *
 * @package BSC
 */

defined( 'ABSPATH' ) || exit;

const BSC_CLAIM_HOLD_OPTION = 'bsc_claim_promo_hold_enabled';

function bsc_claim_hold_enabled(): bool {
	return '1' === (string) get_option( BSC_CLAIM_HOLD_OPTION, '0' );
}

/** Tipos del formulario que cuentan como reclamo. Consulta general y petición no suspenden nada. */
function bsc_claim_contact_types(): array {
	return array( 'reclamo', 'retracto', 'garantia' );
}

/** Algún pedido de la cuenta o del correo tiene un caso de envío abierto. */
function bsc_claim_has_open_order_case( int $user_id, array $emails ): bool {
	if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'bsc_shipment_order_has_open_claim' ) ) {
		return false;
	}
	$filters = array();
	if ( $user_id > 0 ) {
		$filters[] = array( 'customer_id' => $user_id );
	}
	foreach ( $emails as $email ) {
		$filters[] = array( 'billing_email' => $email );
	}
	foreach ( $filters as $filter ) {
		$orders = wc_get_orders(
			$filter + array(
				'type'       => 'shop_order',
				'status'     => array_keys( wc_get_order_statuses() ),
				'limit'      => 20,
				'meta_key'   => '_bsc_open_claim', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Acotado por cuenta o correo.
				'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		foreach ( (array) $orders as $order ) {
			if ( $order instanceof WC_Order && bsc_shipment_order_has_open_claim( $order ) ) {
				return true;
			}
		}
	}
	return false;
}

/** Alguno de los correos tiene una solicitud de reclamo, retracto o garantía sin responder. */
function bsc_claim_has_open_request( array $emails ): bool {
	if ( array() === $emails || ! function_exists( 'bsc_contact_get_messages' ) ) {
		return false;
	}
	foreach ( bsc_contact_get_messages() as $row ) {
		if ( in_array( $row['type'], bsc_claim_contact_types(), true )
			&& in_array( $row['status'], array( 'new', 'in_progress' ), true )
			&& in_array( strtolower( $row['email'] ), $emails, true ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Estado consultable de una persona. No devuelve datos personales.
 *
 * @return array{open:bool,suspended:bool,reasons:string[]} `reasons`: shipment_case, contact_request.
 *               `suspended` solo es verdadero si además el bloqueo de envíos está encendido.
 */
function bsc_claim_status( int $user_id = 0, string $email = '' ): array {
	$emails = array( strtolower( trim( $email ) ) );
	if ( $user_id > 0 ) {
		$user = get_userdata( $user_id );
		if ( $user ) {
			$emails[] = strtolower( trim( (string) $user->user_email ) );
		}
	}
	$emails = array_values( array_unique( array_filter( $emails, 'is_email' ) ) );

	$reasons = array();
	if ( bsc_claim_has_open_order_case( $user_id, $emails ) ) {
		$reasons[] = 'shipment_case';
	}
	if ( bsc_claim_has_open_request( $emails ) ) {
		$reasons[] = 'contact_request';
	}
	return array(
		'open'      => array() !== $reasons,
		'suspended' => array() !== $reasons && bsc_claim_hold_enabled(),
		'reasons'   => $reasons,
	);
}

/** Puerta única de contacto (AUT-01): marca `issue_open` en la evidencia que entregue la fuente de permisos. */
function bsc_claim_hold_gate_facts( $facts, $identity = array() ) {
	if ( ! is_array( $facts ) || ! bsc_claim_hold_enabled() ) {
		return $facts;
	}
	$identity = (array) $identity;
	if ( bsc_claim_status( (int) ( $identity['user_id'] ?? 0 ), (string) ( $identity['email'] ?? '' ) )['open'] ) {
		$facts['issue_open'] = true;
	}
	return $facts;
}

/** Recordatorios comerciales (carrito, recompra e inactividad). La negativa es temporal. */
function bsc_claim_hold_reminder( $allowed, $ref = '', $channel = 'email', $kind = '', $subject = array() ) {
	if ( true !== $allowed || ! bsc_claim_hold_enabled() ) {
		return $allowed;
	}
	$subject = (array) $subject;
	if ( ! bsc_claim_status( (int) ( $subject['user_id'] ?? 0 ), (string) ( $subject['email'] ?? '' ) )['open'] ) {
		return $allowed;
	}
	// Quien permitió antes pudo reservar el contacto: se le avisa que no salió.
	do_action( 'bsc_cart_reminder_outcome', (string) $ref, (string) $channel, 'aborted', (string) $kind );
	return 'issue_open';
}

/** Correo de carrito abandonado. */
function bsc_claim_hold_cart( $eligible, $row = array() ) {
	if ( true !== $eligible || ! bsc_claim_hold_enabled() ) {
		return $eligible;
	}
	$row = (array) $row;
	return ! bsc_claim_status( (int) ( $row['customer_id'] ?? 0 ), (string) ( $row['email'] ?? '' ) )['open'];
}

/**
 * Engancha el bloqueo solo cuando está encendido: sin él no se registra ningún filtro, porque otros módulos
 * interpretan la sola presencia de un filtro como «hay una fuente de permisos».
 */
function bsc_claim_hold_register(): void {
	if ( ! bsc_claim_hold_enabled() ) {
		return;
	}
	add_filter( 'bsc_contact_gate_facts', 'bsc_claim_hold_gate_facts', PHP_INT_MAX, 2 );
	add_filter( 'bsc_cart_reminder_allowed', 'bsc_claim_hold_reminder', PHP_INT_MAX, 5 );
	add_filter( 'bsc_abandoned_cart_contact_eligible', 'bsc_claim_hold_cart', PHP_INT_MAX, 2 );
}
add_action( 'init', 'bsc_claim_hold_register', 20 );
