<?php
/**
 * LOG-03: estados de envío con historial y casos internos de incidencia.
 *
 * - Historial append-only en el meta `_bsc_shipment_events`. Un evento duplicado se ignora y uno más
 *   antiguo que el estado vigente se guarda como histórico sin mover el estado.
 * - Demora, daño y faltante abren un caso interno con responsable y plazo (`_bsc_shipment_cases`), también
 *   si llegan después de la entrega o con fecha antigua. Un evento sin actor (automático) toma el responsable
 *   por defecto, así el caso nunca queda sin dueño y se atiende a mano desde Pedidos BSC aunque falle el bot.
 * - Solo el comprador verificado (dueño con sesión iniciada, o llave del pedido) ve la guía.
 * - No llama a ninguna transportadora ni envía mensajes: la captura es manual (LOG-02 la alimentará).
 *
 * @package BSC
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/claim-hold.php';

const BSC_SHIPMENT_EVENTS_META = '_bsc_shipment_events';
const BSC_SHIPMENT_STATE_META  = '_bsc_shipment_state';
const BSC_SHIPMENT_CASES_META  = '_bsc_shipment_cases';

/** Estados de envío en español, en orden de avance. */
function bsc_shipment_states(): array {
	return array(
		'guide_created' => 'Guía creada',
		'picked_up'     => 'Recogida',
		'in_transit'    => 'En tránsito',
		'novelty'       => 'Novedad',
		'delivered'     => 'Entregado',
		'returned'      => 'Retorno',
	);
}

/** Estados finales: desde ellos solo se avanza con un evento posterior de otro estado final. */
function bsc_shipment_terminal_states(): array {
	return array( 'delivered', 'returned' );
}

/** Motivos de novedad y tipo de caso que abren. */
function bsc_shipment_case_types(): array {
	return array(
		'delay'   => 'Demora',
		'damage'  => 'Daño',
		'missing' => 'Faltante',
		'other'   => 'Otra novedad',
	);
}

/** Horas de plazo por defecto de un caso. Es una decisión del negocio: ajustable con el filtro. */
function bsc_shipment_case_due_hours(): int {
	return max( 1, (int) apply_filters( 'bsc_shipment_case_due_hours', 48 ) );
}

function bsc_shipment_get_events( WC_Order $order ): array {
	$events = $order->get_meta( BSC_SHIPMENT_EVENTS_META, true );
	return is_array( $events ) ? array_values( $events ) : array();
}

function bsc_shipment_get_cases( WC_Order $order ): array {
	$cases = $order->get_meta( BSC_SHIPMENT_CASES_META, true );
	return is_array( $cases ) ? array_values( $cases ) : array();
}

/** Estado vigente: el del último evento aplicado. Vacío si aún no hay eventos. */
function bsc_shipment_current_state( WC_Order $order ): string {
	$state = (string) $order->get_meta( BSC_SHIPMENT_STATE_META, true );
	return isset( bsc_shipment_states()[ $state ] ) ? $state : '';
}

/**
 * Registra un evento de envío.
 *
 * @param WC_Order $order Pedido.
 * @param string   $state Clave de estado.
 * @param int      $occurred_at Marca de tiempo UTC del evento.
 * @param array    $args note, actor (user id), case_type (solo novedad), owner (user id), due (timestamp).
 * @return array|WP_Error result: appended|duplicate, applied bool, state, case_id.
 */
function bsc_shipment_add_event( WC_Order $order, string $state, int $occurred_at, array $args = array() ) {
	if ( ! isset( bsc_shipment_states()[ $state ] ) ) {
		return new WP_Error( 'bsc_shipment_state', 'Estado de envío no válido.' );
	}
	if ( $occurred_at <= 0 ) {
		return new WP_Error( 'bsc_shipment_time', 'Fecha del evento no válida.' );
	}
	$case_type = (string) ( $args['case_type'] ?? '' );
	if ( 'novelty' === $state ) {
		$case_type = isset( bsc_shipment_case_types()[ $case_type ] ) ? $case_type : 'other';
	} else {
		$case_type = '';
	}
	$actor = (int) ( $args['actor'] ?? 0 );
	$note  = mb_substr( sanitize_textarea_field( (string) ( $args['note'] ?? '' ) ), 0, 500 );

	$events = bsc_shipment_get_events( $order );
	$key    = hash( 'sha256', $order->get_id() . '|' . $state . '|' . $occurred_at . '|' . $case_type );
	foreach ( $events as $existing ) {
		if ( ( $existing['key'] ?? '' ) === $key ) {
			return array( 'result' => 'duplicate', 'applied' => false, 'state' => bsc_shipment_current_state( $order ), 'case_id' => '' );
		}
	}

	// Solo avanza si es más reciente que el evento vigente y no deja un estado final por uno no final.
	$applied = true;
	foreach ( array_reverse( $events ) as $existing ) {
		if ( ! empty( $existing['applied'] ) ) {
			$current_at    = (int) $existing['occurred_at'];
			$current_state = (string) $existing['state'];
			if ( $occurred_at <= $current_at ) {
				$applied = false;
			} elseif ( in_array( $current_state, bsc_shipment_terminal_states(), true ) && ! in_array( $state, bsc_shipment_terminal_states(), true ) ) {
				$applied = false;
			}
			break;
		}
	}

	$events[] = array(
		'key'         => $key,
		'state'       => $state,
		'occurred_at' => $occurred_at,
		'recorded_at' => time(),
		'actor'       => $actor,
		'note'        => $note,
		'case_type'   => $case_type,
		'applied'     => $applied,
	);
	$order->update_meta_data( BSC_SHIPMENT_EVENTS_META, $events );
	if ( $applied ) {
		$order->update_meta_data( BSC_SHIPMENT_STATE_META, $state );
	}
	$order->save_meta_data();

	// Demora, daño y faltante abren caso aunque el evento no mueva el estado: el daño o el faltante suelen
	// reportarse después de la entrega, o llegar con una fecha anterior al evento vigente.
	$case_id = '';
	if ( '' !== $case_type && ( $applied || 'other' !== $case_type ) ) {
		$case_id = bsc_shipment_open_case( $order, $case_type, $args );
	}
	return array( 'result' => 'appended', 'applied' => $applied, 'state' => bsc_shipment_current_state( $order ), 'case_id' => $case_id );
}

/** Usuario que puede atender pedidos desde el admin. */
function bsc_shipment_can_own_case( int $user_id ): bool {
	return $user_id > 0 && get_userdata( $user_id ) && ( user_can( $user_id, 'manage_woocommerce' ) || user_can( $user_id, 'edit_shop_orders' ) || user_can( $user_id, 'manage_options' ) );
}

/**
 * Responsable del caso: el indicado, si no quien registró el evento, si no el responsable por defecto
 * (opción `bsc_shipment_case_default_owner` o filtro) y, como último recurso, el primer gestor de la tienda.
 * Así un evento automático (sin actor, p. ej. del bot o de la transportadora) nunca deja el caso sin dueño.
 */
function bsc_shipment_case_owner( array $args ): int {
	$candidates = array(
		(int) ( $args['owner'] ?? 0 ),
		(int) ( $args['actor'] ?? 0 ),
		(int) apply_filters( 'bsc_shipment_case_default_owner', (int) get_option( 'bsc_shipment_case_default_owner', 0 ) ),
	);
	foreach ( $candidates as $candidate ) {
		if ( bsc_shipment_can_own_case( $candidate ) ) {
			return $candidate;
		}
	}
	$fallback = get_users( array( 'role__in' => array( 'shop_manager', 'administrator' ), 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID' ) );
	return $fallback ? (int) $fallback[0] : 0;
}

/** Lee un meta del pedido; si está vacío, prueba el postmeta (Pedidos BSC guarda la guía con update_post_meta). */
function bsc_shipment_order_meta( WC_Order $order, string $key ): string {
	$value = (string) $order->get_meta( $key, true );
	if ( '' === $value ) {
		$value = (string) get_post_meta( $order->get_id(), $key, true );
	}
	return $value;
}

/** Enlace de seguimiento http(s) con host, o vacío. En la tienda no se carga admin/bsc-orders-page.php. */
function bsc_shipment_safe_link( string $link ): string {
	$link   = trim( $link );
	$scheme = wp_parse_url( $link, PHP_URL_SCHEME );
	$host   = wp_parse_url( $link, PHP_URL_HOST );
	if ( '' === $link || ! is_string( $scheme ) || ! is_string( $host ) || '' === $host || ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) ) {
		return '';
	}
	return esc_url_raw( $link );
}

/** Abre un caso interno con responsable y plazo. No duplica un caso abierto del mismo tipo. */
function bsc_shipment_open_case( WC_Order $order, string $type, array $args = array() ): string {
	$cases = bsc_shipment_get_cases( $order );
	foreach ( $cases as $case ) {
		if ( 'open' === ( $case['status'] ?? '' ) && ( $case['type'] ?? '' ) === $type ) {
			return (string) $case['id'];
		}
	}
	$owner = bsc_shipment_case_owner( $args );
	$due   = (int) ( $args['due'] ?? 0 );
	if ( $due <= 0 ) {
		$due = time() + bsc_shipment_case_due_hours() * HOUR_IN_SECONDS;
	}
	$id      = 'c' . substr( hash( 'sha256', $order->get_id() . '|' . $type . '|' . microtime( true ) ), 0, 12 );
	$cases[] = array(
		'id'        => $id,
		'type'      => $type,
		'status'    => 'open',
		'owner'     => $owner,
		'due'       => $due,
		'opened_at' => time(),
		'closed_at' => 0,
	);
	$order->update_meta_data( BSC_SHIPMENT_CASES_META, $cases );
	$order->update_meta_data( '_bsc_open_claim', '1' );
	$order->save_meta_data();
	$order->add_order_note( sprintf( 'Caso interno abierto: %s (seguimiento de envío).', bsc_shipment_case_types()[ $type ] ?? $type ) );
	return $id;
}

function bsc_shipment_close_case( WC_Order $order, string $case_id ): bool {
	$cases = bsc_shipment_get_cases( $order );
	$found = false;
	$open  = false;
	foreach ( $cases as &$case ) {
		if ( ( $case['id'] ?? '' ) === $case_id && 'open' === ( $case['status'] ?? '' ) ) {
			$case['status']    = 'closed';
			$case['closed_at'] = time();
			$found             = true;
		}
		if ( 'open' === ( $case['status'] ?? '' ) ) {
			$open = true;
		}
	}
	unset( $case );
	if ( ! $found ) {
		return false;
	}
	$order->update_meta_data( BSC_SHIPMENT_CASES_META, $cases );
	$order->update_meta_data( '_bsc_open_claim', $open ? '1' : '' );
	$order->save_meta_data();
	return true;
}

/** Hay un reclamo abierto. La suspensión de promociones por correo que se deriva de él está en inc/claim-hold.php. */
function bsc_shipment_order_has_open_claim( WC_Order $order ): bool {
	foreach ( bsc_shipment_get_cases( $order ) as $case ) {
		if ( 'open' === ( $case['status'] ?? '' ) ) {
			return true;
		}
	}
	return false;
}

/** Comprador verificado: dueño con sesión iniciada o portador de la llave del pedido. */
function bsc_shipment_user_can_view_tracking( WC_Order $order, int $user_id, string $order_key = '' ): bool {
	$customer_id = (int) $order->get_customer_id();
	if ( $user_id > 0 && $customer_id > 0 && $user_id === $customer_id ) {
		return true;
	}
	return '' !== $order_key && hash_equals( (string) $order->get_order_key(), $order_key );
}

/** Panel de seguimiento para el comprador. Devuelve cadena vacía si no está verificado. */
function bsc_shipment_render_customer_panel( WC_Order $order, int $user_id, string $order_key = '' ): string {
	if ( ! bsc_shipment_user_can_view_tracking( $order, $user_id, $order_key ) ) {
		return '';
	}
	$code  = bsc_shipment_order_meta( $order, '_bsc_tracking_code' );
	$link  = bsc_shipment_safe_link( bsc_shipment_order_meta( $order, '_bsc_tracking_link' ) );
	$state = bsc_shipment_current_state( $order );
	if ( '' === $code && '' === $state ) {
		return '';
	}
	$states = bsc_shipment_states();
	$html   = '<section class="bsc-shipment-panel"><h2>Seguimiento de tu envío</h2>';
	if ( '' !== $state ) {
		$html .= '<p>Estado: <strong>' . esc_html( $states[ $state ] ) . '</strong></p>';
	}
	if ( '' !== $code ) {
		$html .= '<p>Guía: <strong>' . esc_html( $code ) . '</strong>';
		if ( '' !== $link ) {
			$html .= ' · <a href="' . esc_url( $link ) . '" target="_blank" rel="noopener noreferrer">Ver seguimiento</a>';
		}
		$html .= '</p>';
	}
	$html .= '</section>';
	return $html;
}

add_action(
	'woocommerce_view_order',
	static function ( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof WC_Order ) {
			echo bsc_shipment_render_customer_panel( $order, get_current_user_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built with esc_* above.
		}
	},
	8
);

/** Resumen y controles de la columna del listado de pedidos (admin). */
function bsc_shipment_render_admin_cell( WC_Order $order ): string {
	$states  = bsc_shipment_states();
	$current = bsc_shipment_current_state( $order );
	$id      = $order->get_id();
	$html    = '<div class="bsc-shipment-cell" data-order-id="' . (int) $id . '">';
	$html   .= '<strong class="bsc-shipment-current">' . esc_html( '' !== $current ? $states[ $current ] : 'Sin eventos' ) . '</strong>';
	$html   .= '<select class="bsc-shipment-state">';
	foreach ( $states as $key => $label ) {
		$html .= '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
	}
	$html .= '</select><select class="bsc-shipment-case-type" title="Motivo de la novedad">';
	foreach ( bsc_shipment_case_types() as $key => $label ) {
		$html .= '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
	}
	$html .= '</select><input type="text" class="bsc-shipment-note" maxlength="500" placeholder="Nota interna">';
	$html .= '<button type="button" class="button bsc-shipment-add">Registrar evento</button>';
	if ( bsc_shipment_order_has_open_claim( $order ) ) {
		$html .= '<div class="bsc-shipment-promo">Reclamo abierto · ' . ( bsc_claim_hold_enabled() ? 'promociones por correo suspendidas' : 'suspensión de promociones por correo apagada' ) . '</div>';
	}
	foreach ( bsc_shipment_get_cases( $order ) as $case ) {
		if ( 'open' !== ( $case['status'] ?? '' ) ) {
			continue;
		}
		$owner = get_userdata( (int) ( $case['owner'] ?? 0 ) );
		$html .= '<div class="bsc-shipment-case">Caso: ' . esc_html( bsc_shipment_case_types()[ $case['type'] ] ?? '' )
			. ' · responsable: ' . esc_html( $owner ? $owner->display_name : 'sin asignar' )
			. ' · plazo: ' . esc_html( wp_date( 'Y-m-d H:i', (int) $case['due'] ) )
			. ' <button type="button" class="button-link bsc-shipment-close-case" data-case-id="' . esc_attr( (string) $case['id'] ) . '">Cerrar</button></div>';
	}
	return $html . '</div>';
}

function bsc_shipment_ajax_authorize(): ?WC_Order {
	check_ajax_referer( 'bsc_admin_orders', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_orders' ) ) {
		wp_send_json_error( array( 'message' => 'Sin permisos' ), 403 );
	}
	$order = wc_get_order( absint( wp_unslash( $_POST['order_id'] ?? 0 ) ) );
	if ( ! $order instanceof WC_Order ) {
		wp_send_json_error( array( 'message' => 'Pedido no encontrado' ) );
	}
	return $order;
}

add_action( 'wp_ajax_bsc_add_shipment_event', 'bsc_ajax_add_shipment_event' );
function bsc_ajax_add_shipment_event(): void {
	$order = bsc_shipment_ajax_authorize();
	$state = sanitize_key( wp_unslash( $_POST['state'] ?? '' ) );
	$when  = time();
	$raw   = sanitize_text_field( wp_unslash( $_POST['occurred_at'] ?? '' ) );
	if ( '' !== $raw ) {
		$parsed = strtotime( $raw . ' ' . wp_timezone_string() );
		$when   = false !== $parsed ? $parsed : 0;
	}
	$result = bsc_shipment_add_event(
		$order,
		$state,
		(int) $when,
		array(
			'note'      => wp_unslash( $_POST['note'] ?? '' ),
			'actor'     => get_current_user_id(),
			'case_type' => sanitize_key( wp_unslash( $_POST['case_type'] ?? '' ) ),
		)
	);
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}
	wp_send_json_success( array( 'html' => bsc_shipment_render_admin_cell( wc_get_order( $order->get_id() ) ) ) + $result );
}

add_action( 'wp_ajax_bsc_close_shipment_case', 'bsc_ajax_close_shipment_case' );
function bsc_ajax_close_shipment_case(): void {
	$order = bsc_shipment_ajax_authorize();
	if ( ! bsc_shipment_close_case( $order, sanitize_text_field( wp_unslash( $_POST['case_id'] ?? '' ) ) ) ) {
		wp_send_json_error( array( 'message' => 'Caso no encontrado o ya cerrado.' ) );
	}
	wp_send_json_success( array( 'html' => bsc_shipment_render_admin_cell( wc_get_order( $order->get_id() ) ) ) );
}
