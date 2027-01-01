<?php
/**
 * LOG-02: cotizar y emitir una guía por paquete sin facturar dos veces.
 *
 * - Apagado por defecto (`bsc_carrier_labels_enabled`). Sin integración real: el cliente HTTP solo acepta hosts reservados
 *   `.invalid`, así que hoy únicamente habla con el proveedor simulado (`bsc_carrier_sandbox_enabled`, también apagado).
 *   La integración con una transportadora real queda pendiente de contrato.
 * - Una referencia estable por pedido, paquete e intento (`BSC-{pedido}-P{paquete}-A{intento}`) viaja como `Idempotency-Key`.
 * - Doble clic o dos solicitudes a la vez: candados por pedido y por paquete (`BSC_DB_Lock`) y el estado `requested` guardado
 *   antes de llamar al proveedor. La segunda solicitud recibe «en curso» o la guía ya emitida; nunca emite otra.
 * - Timeout después de solicitar: se consulta al proveedor por la referencia antes de cualquier reintento. Si existe, se adopta.
 *   Si la consulta no es concluyente, el paquete pasa a revisión y no se reintenta solo.
 * - Solo pasa a guía el bulto autorizado por picking (LOG-01). Las guías no se publican a la clienta ni tocan `_bsc_tracking_code`.
 * - La conciliación compara la factura del operador (dato de entrada) con el costo cargado al paquete y marca diferencias.
 *
 * @package BSC
 */

defined( 'ABSPATH' ) || exit;

const BSC_LABEL_PARCELS_META   = '_bsc_label_parcels';
const BSC_LABEL_FREIGHT_META   = '_bsc_label_freight_cost';
const BSC_LABEL_ENABLED_OPTION = 'bsc_carrier_labels_enabled';
const BSC_LABEL_SANDBOX_OPTION = 'bsc_carrier_sandbox_enabled';
const BSC_LABEL_SANDBOX_STATE  = 'bsc_carrier_sandbox_state';
const BSC_LABEL_SANDBOX_BASE   = 'https://carrier-sandbox.invalid/v1';
const BSC_LABEL_MAX_PARCELS    = 20;

function bsc_label_enabled(): bool {
	return '1' === (string) get_option( BSC_LABEL_ENABLED_OPTION, '0' );
}

/** Base del proveedor. Vacía si no es un host reservado `.invalid` (no hay transportadora real integrada). */
function bsc_label_endpoint(): string {
	$base = (string) apply_filters( 'bsc_carrier_labels_endpoint', BSC_LABEL_SANDBOX_BASE );
	$host = strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) );
	return 'https' === wp_parse_url( $base, PHP_URL_SCHEME ) && str_ends_with( $host, '.invalid' ) ? untrailingslashit( $base ) : '';
}

/** Estados de un paquete. */
function bsc_label_states(): array {
	return array(
		'requested' => 'Solicitada, sin respuesta concluyente',
		'issued'    => 'Guía emitida',
		'review'    => 'En revisión',
		'rejected'  => 'Rechazada por el operador',
		'released'  => 'Revisada: sin guía, se puede pedir de nuevo',
	);
}

function bsc_label_reference( int $order_id, int $parcel, int $attempt ): string {
	return sprintf( 'BSC-%d-P%d-A%d', $order_id, $parcel, max( 1, $attempt ) );
}

function bsc_label_fresh_order( int $order_id ): ?WC_Order {
	wp_cache_delete( $order_id, 'orders' );
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order ) {
		return null;
	}
	$order->read_meta_data( true );
	return $order;
}

function bsc_label_get_parcels( WC_Order $order ): array {
	$all = $order->get_meta( BSC_LABEL_PARCELS_META, true );
	return is_array( $all ) ? $all : array();
}

function bsc_label_get_parcel( WC_Order $order, int $parcel ): array {
	$all = bsc_label_get_parcels( $order );
	return isset( $all[ $parcel ] ) && is_array( $all[ $parcel ] ) ? $all[ $parcel ] : array();
}

function bsc_label_save_parcel( WC_Order $order, int $parcel, array $data, string $note = '' ): void {
	$all            = bsc_label_get_parcels( $order );
	$all[ $parcel ] = $data;
	$order->update_meta_data( BSC_LABEL_PARCELS_META, $all );
	$freight = 0;
	foreach ( $all as $p ) {
		if ( 'issued' === ( $p['state'] ?? '' ) ) {
			$freight += max( 0, (int) ( $p['cost'] ?? 0 ) );
		}
	}
	$order->update_meta_data( BSC_LABEL_FREIGHT_META, $freight );
	if ( '' !== $note ) {
		$order->add_order_note( $note );
	}
	$order->save();
}

/**
 * Líneas del bulto que puede ir a guía, o null.
 *
 * Contrato de LOG-01: `bsc_picking_authorized_parcel()` (PR #390). Mientras no esté en la rama se usa la autorización de salida
 * vigente (`bsc_picking_order_is_released()`) más el envío por transportadora, con las líneas de mercancía.
 */
function bsc_label_parcel_contents( WC_Order $order ): ?array {
	if ( function_exists( 'bsc_picking_authorized_parcel' ) ) {
		$parcel = bsc_picking_authorized_parcel( $order );
		return is_array( $parcel ) && ! empty( $parcel['lines'] ) ? array_values( $parcel['lines'] ) : null;
	}
	if ( ! function_exists( 'bsc_picking_order_is_released' ) || ! function_exists( 'bsc_picking_goods_items' ) || ! function_exists( 'bsc_order_ships_by_carrier' )
		|| ! bsc_order_ships_by_carrier( $order ) || ! bsc_picking_order_is_released( $order ) ) {
		return null;
	}
	$lines = array();
	foreach ( bsc_picking_goods_items( $order ) as $item_id => $item ) {
		$lines[] = array(
			'item_id'  => (int) $item_id,
			'quantity' => (int) $item->get_quantity(),
		);
	}
	return array() === $lines ? null : $lines;
}

/** Datos del paquete para el operador. Solo destino general: sin nombre, teléfono ni dirección hasta tener contrato real. */
function bsc_label_payload( WC_Order $order, array $lines, string $reference ): array {
	$units = 0;
	foreach ( $lines as $line ) {
		$units += max( 0, (int) ( $line['quantity'] ?? 0 ) );
	}
	$city  = '' !== $order->get_shipping_city() ? $order->get_shipping_city() : $order->get_billing_city();
	$state = '' !== $order->get_shipping_state() ? $order->get_shipping_state() : $order->get_billing_state();
	return array(
		'reference'      => $reference,
		'pieces'         => 1,
		'units'          => $units,
		'declared_value' => max( 0, (int) round( (float) $order->get_subtotal() ) ),
		'weight_grams'   => max( 100, (int) $order->get_meta( '_bsc_weight_grams', true ) ),
		'destination'    => array(
			'city'  => (string) $city,
			'state' => (string) $state,
		),
	);
}

/**
 * Llamada HTTP al proveedor.
 *
 * @return array{outcome:string,code:int,data:array}
 */
function bsc_label_http( string $method, string $path, ?array $body = null, string $key = '' ): array {
	$base = bsc_label_endpoint();
	if ( '' === $base ) {
		return array( 'outcome' => 'unconfigured', 'code' => 0, 'data' => array() );
	}
	$args = array(
		'method'      => $method,
		'timeout'     => 15,
		'redirection' => 0,
		'headers'     => array( 'Accept' => 'application/json' ),
	);
	if ( null !== $body ) {
		$args['headers']['Content-Type'] = 'application/json';
		$args['body']                    = wp_json_encode( $body );
	}
	if ( '' !== $key ) {
		$args['headers']['Idempotency-Key'] = $key;
	}
	$response = wp_remote_request( $base . $path, $args );
	if ( is_wp_error( $response ) ) {
		return array( 'outcome' => 'no_response', 'code' => 0, 'data' => array() );
	}
	$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	return array(
		'outcome' => 'response',
		'code'    => (int) wp_remote_retrieve_response_code( $response ),
		'data'    => is_array( $data ) ? $data : array(),
	);
}

/** Guía y costo válidos de una respuesta, o null. */
function bsc_label_read_guide( array $data ): ?array {
	$guide = (string) ( $data['guide'] ?? '' );
	$cost  = $data['cost'] ?? null;
	if ( 1 !== preg_match( '/^[A-Za-z0-9-]{4,40}$/D', $guide ) || ! is_numeric( $cost ) || (int) $cost < 0 ) {
		return null;
	}
	return array( 'guide' => $guide, 'cost' => (int) $cost );
}

/** Emisión: issued | rejected | uncertain. Una respuesta perdida o un 5xx no dicen si se aplicó: es incierta. */
function bsc_label_provider_issue( array $payload, string $key ): array {
	$r = bsc_label_http( 'POST', '/shipments', $payload, $key );
	if ( 'response' === $r['outcome'] && $r['code'] >= 200 && $r['code'] < 300 ) {
		$guide = bsc_label_read_guide( $r['data'] );
		return null === $guide ? array( 'status' => 'uncertain' ) : array( 'status' => 'issued' ) + $guide;
	}
	if ( 'response' === $r['outcome'] && $r['code'] >= 400 && $r['code'] < 500 && 408 !== $r['code'] && 429 !== $r['code'] ) {
		return array( 'status' => 'rejected', 'reason' => sanitize_key( (string) ( $r['data']['error'] ?? 'http_' . $r['code'] ) ) );
	}
	return array( 'status' => 'uncertain' );
}

/** Consulta por referencia: found | not_found | inconclusive. Solo un 404 explícito cuenta como «no existe». */
function bsc_label_provider_lookup( string $key ): array {
	$r = bsc_label_http( 'GET', '/shipments?reference=' . rawurlencode( $key ) );
	if ( 'response' === $r['outcome'] && 200 === $r['code'] ) {
		$guide = bsc_label_read_guide( $r['data'] );
		return null === $guide ? array( 'status' => 'inconclusive' ) : array( 'status' => 'found' ) + $guide;
	}
	if ( 'response' === $r['outcome'] && 404 === $r['code'] ) {
		return array( 'status' => 'not_found' );
	}
	return array( 'status' => 'inconclusive' );
}

function bsc_label_public( array $parcel, string $result ): array {
	return array(
		'result'  => $result,
		'state'   => (string) ( $parcel['state'] ?? '' ),
		'guide'   => (string) ( $parcel['guide'] ?? '' ),
		'cost'    => (int) ( $parcel['cost'] ?? 0 ),
		'key'     => (string) ( $parcel['key'] ?? '' ),
		'attempt' => (int) ( $parcel['attempt'] ?? 0 ),
	);
}

function bsc_label_adopt( WC_Order $order, int $parcel, array $data, array $guide, string $how ): array {
	$data = array_merge(
		$data,
		array(
			'state'     => 'issued',
			'guide'     => $guide['guide'],
			'cost'      => $guide['cost'],
			'issued_at' => time(),
			'how'       => $how,
			'reason'    => '',
			// No hay transportadora real integrada: toda guía registrada aquí es de ensayo.
			'test'      => true,
		)
	);
	bsc_label_save_parcel( $order, $parcel, $data, sprintf( 'Guía de PRUEBA %s del paquete %d registrada (%s). Flete cargado: %d COP.', $guide['guide'], $parcel, $how, $guide['cost'] ) );
	return $data;
}

function bsc_label_to_review( WC_Order $order, int $parcel, array $data, string $reason ): array {
	$data['state']  = 'review';
	$data['reason'] = $reason;
	bsc_label_save_parcel( $order, $parcel, $data, sprintf( 'Guía del paquete %d en revisión: %s. No se reintenta sola; confirma con el operador la referencia %s.', $parcel, $reason, (string) ( $data['key'] ?? '' ) ) );
	return $data;
}

function bsc_label_validate( WC_Order $order, int $parcel ) {
	if ( ! bsc_label_enabled() ) {
		return new WP_Error( 'bsc_label_off', 'La emisión de guías está apagada.' );
	}
	if ( $parcel < 1 || $parcel > BSC_LABEL_MAX_PARCELS || $order->get_id() < 1 ) {
		return new WP_Error( 'bsc_label_parcel', 'Paquete no válido.' );
	}
	if ( '' === bsc_label_endpoint() ) {
		return new WP_Error( 'bsc_label_endpoint', 'No hay un operador de guías configurado.' );
	}
	return true;
}

/**
 * Ejecuta `$callback` sin que otra solicitud escriba las guías del pedido. Todos los paquetes viven en un mismo metadato que
 * se reescribe entero: el candado por pedido evita que un paquete borre el estado de otro. Sin espera.
 *
 * @return mixed|WP_Error
 */
function bsc_label_locked( int $order_id, int $parcel, callable $callback ) {
	$held = array();
	try {
		foreach ( array( 'carrier-label-order:' . $order_id, 'carrier-label:' . $order_id . ':' . $parcel ) as $lock ) {
			if ( ! BSC_DB_Lock::acquire( $lock, 0 ) ) {
				return new WP_Error( 'bsc_label_busy', 'Ya hay una solicitud de guía en curso para este pedido.' );
			}
			$held[] = $lock;
		}
		return $callback();
	} finally {
		foreach ( array_reverse( $held ) as $lock ) {
			BSC_DB_Lock::release( $lock );
		}
	}
}

/**
 * Cotiza el paquete autorizado. No crea guía ni cambia el estado; guarda la última cotización.
 *
 * @return array{cost:int}|WP_Error
 */
function bsc_label_quote( WC_Order $order, int $parcel = 1 ) {
	$valid = bsc_label_validate( $order, $parcel );
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}
	$order_id = (int) $order->get_id();
	return bsc_label_locked( $order_id, $parcel, static function () use ( $order_id, $parcel ) {
		// La copia recibida puede ser anterior a otra emisión: se guarda siempre sobre el pedido releído.
		$order = bsc_label_fresh_order( $order_id );
		if ( null === $order ) {
			return new WP_Error( 'bsc_label_order', 'Pedido no encontrado.' );
		}
		$lines = bsc_label_parcel_contents( $order );
		if ( null === $lines ) {
			return new WP_Error( 'bsc_label_not_authorized', 'El paquete no tiene salida autorizada en picking.' );
		}
		$payload = bsc_label_payload( $order, $lines, bsc_label_reference( $order_id, $parcel, 1 ) );
		unset( $payload['reference'] );
		$r    = bsc_label_http( 'POST', '/quotes', $payload );
		$cost = $r['data']['cost'] ?? null;
		if ( 'response' !== $r['outcome'] || 200 !== $r['code'] || ! is_numeric( $cost ) || (int) $cost < 0 ) {
			return new WP_Error( 'bsc_label_quote', 'El operador no devolvió una cotización.' );
		}
		$data          = bsc_label_get_parcel( $order, $parcel );
		$data['quote'] = array( 'cost' => (int) $cost, 'at' => time() );
		bsc_label_save_parcel( $order, $parcel, $data );
		return array( 'cost' => (int) $cost );
	} );
}

/**
 * Emite la guía de un paquete. Repetible: nunca emite dos guías para el mismo paquete.
 *
 * Resultados: issued (esta llamada), replayed (ya existía), adopted (se encontró tras un timeout o una solicitud previa),
 * pending (timeout y el operador confirma que no la procesó: el siguiente intento consulta de nuevo antes de pedirla),
 * review (no concluyente), rejected. Errores: off, en curso, sin autorización, en revisión.
 *
 * @return array|WP_Error
 */
function bsc_label_issue( WC_Order $order, int $parcel = 1, int $actor = 0 ) {
	$valid = bsc_label_validate( $order, $parcel );
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}
	$order_id = (int) $order->get_id();
	return bsc_label_locked( $order_id, $parcel, static function () use ( $order_id, $parcel, $actor ) {
		$order = bsc_label_fresh_order( $order_id );
		if ( null === $order ) {
			return new WP_Error( 'bsc_label_order', 'Pedido no encontrado.' );
		}
		$data  = bsc_label_get_parcel( $order, $parcel );
		$state = (string) ( $data['state'] ?? '' );
		if ( 'issued' === $state ) {
			return bsc_label_public( $data, 'replayed' );
		}
		if ( 'review' === $state ) {
			return new WP_Error( 'bsc_label_review', 'El paquete está en revisión: resuélvelo antes de pedir otra guía.' );
		}
		if ( 'requested' === $state ) {
			// Una solicitud anterior no terminó: primero se pregunta al operador por esa misma referencia.
			$look = bsc_label_provider_lookup( (string) $data['key'] );
			if ( 'found' === $look['status'] ) {
				return bsc_label_public( bsc_label_adopt( $order, $parcel, $data, $look, 'consulta previa al reintento' ), 'adopted' );
			}
			if ( 'not_found' !== $look['status'] ) {
				return bsc_label_public( bsc_label_to_review( $order, $parcel, $data, 'consulta no concluyente antes de reintentar' ), 'review' );
			}
		}
		$lines = bsc_label_parcel_contents( $order );
		if ( null === $lines ) {
			return new WP_Error( 'bsc_label_not_authorized', 'El paquete no tiene salida autorizada en picking.' );
		}
		if ( 'requested' !== $state ) {
			$attempt = max( 0, (int) ( $data['attempt'] ?? 0 ) ) + 1;
			$data    = array_merge(
				$data,
				array(
					'attempt' => $attempt,
					'key'     => bsc_label_reference( $order_id, $parcel, $attempt ),
					'guide'   => '',
					'cost'    => 0,
					'reason'  => '',
				)
			);
		}
		// La intención queda guardada antes de llamar: si el proceso muere o hay timeout, el siguiente intento consulta primero.
		$data['state']        = 'requested';
		$data['requested_at'] = time();
		$data['actor']        = max( 0, $actor );
		bsc_label_save_parcel( $order, $parcel, $data );

		$res = bsc_label_provider_issue( bsc_label_payload( $order, $lines, (string) $data['key'] ), (string) $data['key'] );
		if ( 'issued' === $res['status'] ) {
			return bsc_label_public( bsc_label_adopt( $order, $parcel, $data, $res, 'emitida' ), 'issued' );
		}
		if ( 'rejected' === $res['status'] ) {
			$data['state']  = 'rejected';
			$data['reason'] = $res['reason'];
			bsc_label_save_parcel( $order, $parcel, $data, sprintf( 'El operador rechazó la guía del paquete %d: %s.', $parcel, $res['reason'] ) );
			return bsc_label_public( $data, 'rejected' );
		}
		// Timeout o respuesta ilegible después de solicitar: consultar antes de cualquier reintento.
		$look = bsc_label_provider_lookup( (string) $data['key'] );
		if ( 'found' === $look['status'] ) {
			return bsc_label_public( bsc_label_adopt( $order, $parcel, $data, $look, 'recuperada tras timeout' ), 'adopted' );
		}
		if ( 'not_found' === $look['status'] ) {
			$order->add_order_note( sprintf( 'Guía del paquete %d: timeout y el operador no tiene la referencia %s. El siguiente intento vuelve a consultar antes de pedirla.', $parcel, (string) $data['key'] ) );
			$order->save();
			return bsc_label_public( $data, 'pending' );
		}
		return bsc_label_public( bsc_label_to_review( $order, $parcel, $data, 'timeout sin respuesta concluyente' ), 'review' );
	} );
}

/**
 * Resuelve un paquete en revisión después de hablar con el operador.
 *
 * @param string $action adopt (registrar la guía que el operador confirma) o release (el operador confirma que no hay guía).
 * @return array|WP_Error
 */
function bsc_label_resolve_review( WC_Order $order, int $parcel, string $action, string $guide = '', int $cost = 0 ) {
	if ( $parcel < 1 || $parcel > BSC_LABEL_MAX_PARCELS ) {
		return new WP_Error( 'bsc_label_parcel', 'Paquete no válido.' );
	}
	$order_id = (int) $order->get_id();
	return bsc_label_locked( $order_id, $parcel, static function () use ( $order_id, $parcel, $action, $guide, $cost ) {
		$order = bsc_label_fresh_order( $order_id );
		$data  = null === $order ? array() : bsc_label_get_parcel( $order, $parcel );
		if ( 'review' !== ( $data['state'] ?? '' ) ) {
			return new WP_Error( 'bsc_label_not_review', 'El paquete no está en revisión.' );
		}
		if ( 'adopt' === $action ) {
			$found = bsc_label_read_guide( array( 'guide' => $guide, 'cost' => $cost ) );
			if ( null === $found ) {
				return new WP_Error( 'bsc_label_guide', 'Guía o costo no válidos.' );
			}
			return bsc_label_public( bsc_label_adopt( $order, $parcel, $data, $found, 'confirmada con el operador' ), 'adopted' );
		}
		if ( 'release' === $action ) {
			$data['state']  = 'released';
			$data['reason'] = '';
			bsc_label_save_parcel( $order, $parcel, $data, sprintf( 'Paquete %d: el operador confirma que la referencia %s no generó guía. Se puede pedir con una referencia nueva.', $parcel, (string) $data['key'] ) );
			return bsc_label_public( $data, 'released' );
		}
		return new WP_Error( 'bsc_label_action', 'Acción no válida.' );
	} );
}

/**
 * Concilia la factura del operador con el flete cargado a cada paquete.
 *
 * @param array $lines Filas de la factura: reference, guide, amount (COP entero).
 * @param int   $tolerance Diferencia aceptada en COP.
 * @return array{lines:array,counts:array<string,int>}
 */
function bsc_label_reconcile_invoice( array $lines, int $tolerance = 0 ): array {
	$out       = array();
	$counts    = array( 'match' => 0, 'amount_diff' => 0, 'guide_mismatch' => 0, 'unknown' => 0, 'duplicate' => 0 );
	$seen      = array();
	$tolerance = max( 0, $tolerance );
	foreach ( $lines as $line ) {
		$ref    = is_array( $line ) ? (string) ( $line['reference'] ?? '' ) : '';
		$guide  = is_array( $line ) ? (string) ( $line['guide'] ?? '' ) : '';
		$amount = is_array( $line ) && is_numeric( $line['amount'] ?? null ) ? (int) $line['amount'] : null;
		$row    = array( 'reference' => $ref, 'guide' => $guide, 'billed' => $amount, 'charged' => null, 'diff' => null );
		if ( isset( $seen[ $ref ] ) ) {
			$row['status'] = 'duplicate';
			++$counts['duplicate'];
			$out[] = $row;
			continue;
		}
		$seen[ $ref ] = true;
		$order        = null;
		$parcel       = 0;
		if ( 1 === preg_match( '/^BSC-(\d+)-P(\d+)-A\d+$/D', $ref, $m ) ) {
			$order  = bsc_label_fresh_order( (int) $m[1] );
			$parcel = (int) $m[2];
		}
		$data = null === $order ? array() : bsc_label_get_parcel( $order, $parcel );
		if ( null === $amount || array() === $data || ( $data['key'] ?? '' ) !== $ref ) {
			$row['status'] = 'unknown';
		} elseif ( 'issued' !== ( $data['state'] ?? '' ) || ( $data['guide'] ?? '' ) !== $guide ) {
			$row['status'] = 'guide_mismatch';
		} else {
			$row['charged'] = (int) $data['cost'];
			$row['diff']    = $amount - (int) $data['cost'];
			$row['status']  = abs( $row['diff'] ) > $tolerance ? 'amount_diff' : 'match';
		}
		++$counts[ $row['status'] ];
		if ( array() !== $data && 'unknown' !== $row['status'] ) {
			$before          = (array) ( $data['invoice'] ?? array() );
			$data['invoice'] = array( 'status' => $row['status'], 'billed' => $amount, 'diff' => $row['diff'], 'guide' => $guide );
			$note            = '';
			if ( 'match' !== $row['status'] && ( ( $before['status'] ?? '' ) !== $row['status'] || ( $before['billed'] ?? null ) !== $amount ) ) {
				$note = 'guide_mismatch' === $row['status']
					? sprintf( 'Factura del operador: la referencia %s trae la guía %s, que no es la registrada en el paquete %d.', $ref, $guide, $parcel )
					: sprintf( 'Factura del operador: paquete %d facturado en %d COP y cargado en %d COP (diferencia %d COP).', $parcel, $amount, (int) $data['cost'], (int) $row['diff'] );
			}
			$data['invoice']['at'] = time();
			bsc_label_save_parcel( $order, $parcel, $data, $note );
		}
		$out[] = $row;
	}
	return array( 'lines' => $out, 'counts' => $counts );
}

add_action( 'wp_ajax_bsc_issue_carrier_label', 'bsc_ajax_issue_carrier_label' );
function bsc_ajax_issue_carrier_label(): void {
	if ( ! function_exists( 'bsc_shipment_ajax_authorize' ) ) {
		wp_send_json_error( array( 'message' => 'No disponible.' ), 500 );
	}
	$order  = bsc_shipment_ajax_authorize();
	$parcel = absint( wp_unslash( $_POST['parcel'] ?? 1 ) );
	$result = bsc_label_issue( $order, $parcel > 0 ? $parcel : 1, get_current_user_id() );
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ), 'bsc_label_busy' === $result->get_error_code() ? 409 : 400 );
	}
	unset( $result['key'] );
	wp_send_json_success( $result );
}

/*
 * Proveedor simulado, solo para ensayo. Apagado por defecto; responde únicamente a carrier-sandbox.invalid y nunca usa la red.
 * Estado en la opción `bsc_carrier_sandbox_state`: shipments, issued (guías facturables creadas), faults (por operación) y
 * idempotent (si respeta Idempotency-Key; por defecto no, para probar que el tema no depende de eso).
 */
function bsc_carrier_sandbox_state(): array {
	// Otro proceso (otra solicitud) puede haberlo cambiado: siempre desde la base.
	wp_cache_delete( BSC_LABEL_SANDBOX_STATE, 'options' );
	$state = get_option( BSC_LABEL_SANDBOX_STATE, array() );
	$state = is_array( $state ) ? $state : array();
	return $state + array( 'shipments' => array(), 'issued' => 0, 'faults' => array(), 'idempotent' => false, 'delay_ms' => 0 );
}

function bsc_carrier_sandbox_respond( int $code, array $body ): array {
	return array(
		'headers'  => array( 'content-type' => 'application/json' ),
		'body'     => (string) wp_json_encode( $body ),
		'response' => array( 'code' => $code, 'message' => '' ),
		'cookies'  => array(),
		'filename' => null,
	);
}

function bsc_carrier_sandbox_http( $pre, $args, $url ) {
	if ( false !== $pre || '1' !== (string) get_option( BSC_LABEL_SANDBOX_OPTION, '0' ) || 'carrier-sandbox.invalid' !== strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) ) ) {
		return $pre;
	}
	$state  = bsc_carrier_sandbox_state();
	$path   = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
	$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$op     = 'POST' === $method && str_ends_with( $path, '/shipments' ) ? 'issue' : ( 'GET' === $method && str_ends_with( $path, '/shipments' ) ? 'lookup' : ( str_ends_with( $path, '/quotes' ) ? 'quote' : '' ) );
	$fault  = '' !== $op && ! empty( $state['faults'][ $op ] ) ? (string) array_shift( $state['faults'][ $op ] ) : '';
	$body   = json_decode( (string) ( $args['body'] ?? '' ), true );
	$body   = is_array( $body ) ? $body : array();
	$cost   = 8000 + 1500 * (int) ceil( max( 100, (int) ( $body['weight_grams'] ?? 100 ) ) / 1000 );
	if ( 'timeout' === $fault || 'timeout_lost' === $fault ) {
		update_option( BSC_LABEL_SANDBOX_STATE, $state, false );
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}
	if ( 'error_500' === $fault ) {
		update_option( BSC_LABEL_SANDBOX_STATE, $state, false );
		return bsc_carrier_sandbox_respond( 500, array( 'error' => 'server_error' ) );
	}
	if ( 'quote' === $op ) {
		update_option( BSC_LABEL_SANDBOX_STATE, $state, false );
		return bsc_carrier_sandbox_respond( 200, array( 'cost' => $cost ) );
	}
	if ( 'lookup' === $op ) {
		update_option( BSC_LABEL_SANDBOX_STATE, $state, false );
		parse_str( (string) wp_parse_url( (string) $url, PHP_URL_QUERY ), $q );
		$found = $state['shipments'][ (string) ( $q['reference'] ?? '' ) ] ?? null;
		return is_array( $found ) ? bsc_carrier_sandbox_respond( 200, $found ) : bsc_carrier_sandbox_respond( 404, array( 'error' => 'not_found' ) );
	}
	if ( 'issue' === $op ) {
		$ref = (string) ( $args['headers']['Idempotency-Key'] ?? '' );
		if ( 'reject' === $fault || '' === $ref ) {
			update_option( BSC_LABEL_SANDBOX_STATE, $state, false );
			return bsc_carrier_sandbox_respond( 422, array( 'error' => 'out_of_coverage' ) );
		}
		if ( $state['delay_ms'] > 0 ) {
			usleep( min( 5000, (int) $state['delay_ms'] ) * 1000 );
		}
		if ( ! empty( $state['idempotent'] ) && isset( $state['shipments'][ $ref ] ) ) {
			update_option( BSC_LABEL_SANDBOX_STATE, $state, false );
			return bsc_carrier_sandbox_respond( 200, $state['shipments'][ $ref ] );
		}
		++$state['issued'];
		$guide                      = array( 'guide' => 'SBX' . strtoupper( substr( hash( 'sha256', $ref . '|' . $state['issued'] ), 0, 10 ) ), 'cost' => $cost, 'reference' => $ref );
		$state['shipments'][ $ref ] = $guide;
		update_option( BSC_LABEL_SANDBOX_STATE, $state, false );
		return 'timeout_applied' === $fault ? new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) : bsc_carrier_sandbox_respond( 201, $guide );
	}
	return bsc_carrier_sandbox_respond( 404, array( 'error' => 'unknown_route' ) );
}
add_filter( 'pre_http_request', 'bsc_carrier_sandbox_http', 10, 3 );
