<?php
/**
 * LOG-02 (#189): guías de PRUEBA desde la bandeja de picking.
 *
 * Solo conecta la pantalla con inc/carrier-labels.php: la autorización de salida, la referencia única por paquete,
 * el candado y la consulta antes de reintentar viven allí. No hay transportadora real. La sección no aparece con la
 * emisión apagada (`bsc_carrier_labels_enabled`) salvo que el pedido ya tenga paquetes registrados.
 *
 * Varios paquetes: bodega declara cuántos son. El contrato todavía no reparte líneas entre paquetes, así que cada
 * guía de prueba describe el bulto autorizado completo.
 *
 * @package BSC
 */
defined( 'ABSPATH' ) || exit;

const BSC_PICKING_PARCEL_COUNT_META = '_bsc_label_parcel_count';

/** El paquete más alto que ya tiene historia con el operador (cotización o solicitud). */
function bsc_picking_parcel_highest( WC_Order $order ): int {
	$used = array_keys( bsc_label_get_parcels( $order ) );
	return array() === $used ? 0 : (int) max( $used );
}

function bsc_picking_parcel_count( WC_Order $order ): int {
	$declared = (int) $order->get_meta( BSC_PICKING_PARCEL_COUNT_META, true );
	return max( 1, min( BSC_LABEL_MAX_PARCELS, max( $declared, bsc_picking_parcel_highest( $order ) ) ) );
}

function bsc_picking_guides_messages(): array {
	return array(
		'guide_parcels_saved'  => array( 'success', 'Número de paquetes guardado.' ),
		'guide_parcels_bad'    => array( 'error', 'Número de paquete no válido. No se puede bajar de un paquete que ya tiene historia.' ),
		'guide_quoted'         => array( 'success', 'Cotización de prueba registrada. No se emitió guía.' ),
		'guide_issued'         => array( 'success', 'Guía de PRUEBA emitida.' ),
		'guide_replayed'       => array( 'success', 'Ese paquete ya tenía guía: no se emitió otra.' ),
		'guide_adopted'        => array( 'success', 'Se recuperó la guía que el operador ya tenía: no se emitió otra.' ),
		'guide_pending'        => array( 'error', 'El operador no respondió y no tiene la referencia. Vuelve a consultar antes de insistir.' ),
		'guide_review'         => array( 'error', 'El paquete quedó en revisión. Confirma con el operador antes de continuar.' ),
		'guide_rejected'       => array( 'error', 'El operador rechazó la guía.' ),
		'guide_resolved'       => array( 'success', 'Revisión resuelta.' ),
		'guide_off'            => array( 'error', 'La emisión de guías está apagada.' ),
		'guide_busy'           => array( 'error', 'Ya hay una solicitud de guía en curso para este pedido.' ),
		'guide_not_authorized' => array( 'error', 'El pedido no tiene salida autorizada vigente para transportadora.' ),
		'guide_error'          => array( 'error', 'No se pudo completar la operación de guía.' ),
	);
}

/** Pasos del formulario de picking que atiende este módulo. */
function bsc_picking_guides_steps(): array {
	return array( 'parcels', 'guide_quote', 'guide_issue', 'guide_resolve' );
}

/** Código de aviso para un error del backend de guías. */
function bsc_picking_guides_error_code( WP_Error $error ): string {
	$map = array(
		'bsc_label_off'            => 'guide_off',
		'bsc_label_busy'           => 'guide_busy',
		'bsc_label_not_authorized' => 'guide_not_authorized',
		'bsc_label_review'         => 'guide_review',
		'bsc_label_parcel'         => 'guide_parcels_bad',
	);
	return $map[ $error->get_error_code() ] ?? 'guide_error';
}

/**
 * Ejecuta un paso de guías. Quien llama verificó el nonce; aquí se vuelve a exigir el permiso.
 *
 * @param array $input Campos del formulario, ya sin barras: parcel, parcel_count, resolution, guide, cost, confirmed.
 */
function bsc_picking_guides_handle( WC_Order $order, string $step, array $input ): string {
	if ( ! bsc_picking_user_can() ) {
		return 'denied';
	}
	if ( ! function_exists( 'bsc_label_issue' ) ) {
		return 'guide_error';
	}
	if ( 'parcels' === $step ) {
		$count = absint( $input['parcel_count'] ?? 0 );
		if ( $count < 1 || $count > BSC_LABEL_MAX_PARCELS || $count < bsc_picking_parcel_highest( $order ) ) {
			return 'guide_parcels_bad';
		}
		if ( ! bsc_label_enabled() || null === bsc_label_parcel_contents( $order ) ) {
			return 'guide_not_authorized';
		}
		$order->update_meta_data( BSC_PICKING_PARCEL_COUNT_META, $count );
		$order->save();
		return 'guide_parcels_saved';
	}

	$parcel = absint( $input['parcel'] ?? 0 );
	if ( $parcel < 1 || $parcel > bsc_picking_parcel_count( $order ) ) {
		return 'guide_parcels_bad';
	}
	if ( 'guide_quote' === $step ) {
		$quote = bsc_label_quote( $order, $parcel );
		return is_wp_error( $quote ) ? bsc_picking_guides_error_code( $quote ) : 'guide_quoted';
	}
	if ( 'guide_issue' === $step ) {
		$result = bsc_label_issue( $order, $parcel, get_current_user_id() );
		return is_wp_error( $result ) ? bsc_picking_guides_error_code( $result ) : 'guide_' . $result['result'];
	}
	if ( 'guide_resolve' === $step ) {
		$action = sanitize_key( (string) ( $input['resolution'] ?? '' ) );
		$cost   = (string) ( $input['cost'] ?? '' );
		// Liberar permite pedir otra guía: exige declarar que se confirmó con el operador.
		if ( empty( $input['confirmed'] ) || ( 'adopt' === $action && ! ctype_digit( $cost ) ) ) {
			return 'guide_error';
		}
		$result = bsc_label_resolve_review( $order, $parcel, $action, sanitize_text_field( (string) ( $input['guide'] ?? '' ) ), (int) $cost );
		if ( is_wp_error( $result ) ) {
			return bsc_picking_guides_error_code( $result );
		}
		$order = bsc_label_fresh_order( (int) $order->get_id() );
		if ( null !== $order ) {
			$user = wp_get_current_user();
			$order->add_order_note( sprintf( 'Revisión de guía del paquete %d resuelta por %s.', $parcel, '' !== (string) $user->display_name ? $user->display_name : 'usuario #' . $user->ID ) );
		}
		return 'guide_resolved';
	}
	return 'guide_error';
}

function bsc_picking_guides_render( WC_Order $order ): string {
	if ( ! function_exists( 'bsc_label_get_parcels' ) ) {
		return '';
	}
	$enabled = bsc_label_enabled();
	$used    = bsc_label_get_parcels( $order );
	if ( array() === $used && ( ! $enabled || ! function_exists( 'bsc_order_ships_by_carrier' ) || ! bsc_order_ships_by_carrier( $order ) ) ) {
		return '';
	}
	$authorized = null !== bsc_label_parcel_contents( $order );
	$count      = bsc_picking_parcel_count( $order );
	$states     = bsc_label_states();
	$html       = '<div class="bsc-picking__guides"><h3>Guías de PRUEBA (sin transportadora real)</h3>';

	if ( ! $enabled ) {
		$html .= '<p>La emisión está apagada: solo se muestra lo ya registrado.</p>';
	} elseif ( ! $authorized ) {
		$html .= '<p>Autoriza la salida para pedir guías.</p>';
	} else {
		$id    = 'bsc-parcels-' . (int) $order->get_id();
		$html .= bsc_picking_post_form(
			$order,
			'parcels',
			'Guardar paquetes',
			'<label for="' . esc_attr( $id ) . '">Número de paquetes</label> <input type="number" id="' . esc_attr( $id ) . '" name="parcel_count" min="' . max( 1, bsc_picking_parcel_highest( $order ) ) . '" max="' . (int) BSC_LABEL_MAX_PARCELS . '" value="' . (int) $count . '" required>'
		);
	}

	$html .= '<table class="widefat striped"><thead><tr><th>Paquete</th><th>Estado</th><th>Guía</th><th>Flete / cotización (COP)</th><th>Acciones</th></tr></thead><tbody>';
	for ( $parcel = 1; $parcel <= $count; $parcel++ ) {
		$data   = bsc_label_get_parcel( $order, $parcel );
		$state  = (string) ( $data['state'] ?? '' );
		$guide  = (string) ( $data['guide'] ?? '' );
		$hidden = '<input type="hidden" name="parcel" value="' . (int) $parcel . '">';
		$money  = 'issued' === $state ? 'Flete: ' . (int) ( $data['cost'] ?? 0 ) : ( isset( $data['quote']['cost'] ) ? 'Cotizado: ' . (int) $data['quote']['cost'] : '—' );
		$action = '';
		if ( 'review' === $state ) {
			$confirm = '<label><input type="checkbox" name="confirmed" value="1" required> Lo confirmé con el operador (referencia ' . esc_html( (string) ( $data['key'] ?? '' ) ) . ')</label> ';
			$action  = bsc_picking_post_form(
				$order,
				'guide_resolve',
				'Registrar la guía del operador',
				$hidden . '<input type="hidden" name="resolution" value="adopt">' . $confirm
					. '<input type="text" name="guide" required aria-label="Número de guía" placeholder="Número de guía">'
					. '<input type="number" name="cost" required min="0" step="1" aria-label="Costo en COP" placeholder="Costo COP">'
			) . bsc_picking_post_form( $order, 'guide_resolve', 'El operador no tiene guía', $hidden . '<input type="hidden" name="resolution" value="release">' . $confirm );
		} elseif ( 'issued' !== $state && $enabled && $authorized ) {
			$action = bsc_picking_post_form( $order, 'guide_quote', 'Cotizar paquete ' . $parcel, $hidden )
				. bsc_picking_post_form( $order, 'guide_issue', ( 'requested' === $state ? 'Consultar y reintentar paquete ' : 'Emitir guía de prueba del paquete ' ) . $parcel, $hidden );
		}
		$html .= '<tr><td>' . (int) $parcel . '</td>'
			. '<td>' . esc_html( $states[ $state ] ?? 'Sin solicitar' ) . '</td>'
			. '<td>' . ( '' !== $guide ? esc_html( $guide ) . ' <strong>PRUEBA</strong>' : '—' ) . '</td>'
			. '<td>' . esc_html( $money ) . '</td>'
			. '<td>' . $action . '</td></tr>';
	}
	return $html . '</tbody></table></div>';
}
