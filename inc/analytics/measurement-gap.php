<?php
/**
 * MED-07: conciliación diaria de compras entre WooCommerce y cada proveedor de medición.
 *
 * Solo lee. No reenvía eventos, no toca pagos y nunca suma las compras de GA4 con las de Meta:
 * cada proveedor se concilia por separado contra los mismos pedidos pagados.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

const BSC_MEASUREMENT_PROVIDERS   = array( 'ga4' => 'GA4', 'meta' => 'Meta' );
const BSC_MEASUREMENT_RECEIVED    = 'bsc_measurement_received';
const BSC_MEASUREMENT_RESOLUTIONS = 'bsc_measurement_resolutions';
const BSC_MEASUREMENT_HEALTH      = 'bsc_measurement_gap_health';
const BSC_MEASUREMENT_LOOKBACK    = 7;
/** El sitio tenía permiso pero no pudo preparar el envío del servidor (ver `_bsc_ga4_capture`). */
const BSC_MEASUREMENT_BLOCKED     = array( 'no_receipt', 'no_client', 'no_stream', 'storage_error' );

/** Tolerancia, ventana, muestra mínima y responsable. Los valores por defecto son conservadores. */
function bsc_measurement_gap_settings(): array {
	return array(
		'enabled'      => (bool) get_option( 'bsc_measurement_gap_enabled', 0 ),
		'tolerance'    => max( 0, min( 100, (int) get_option( 'bsc_measurement_gap_tolerance', 10 ) ) ),
		'window_hours' => max( 1, min( 72, (int) get_option( 'bsc_measurement_gap_window_hours', 24 ) ) ),
		'min_sample'   => max( 1, (int) get_option( 'bsc_measurement_gap_min_sample', 5 ) ),
		'owner'        => sanitize_text_field( (string) get_option( 'bsc_measurement_gap_owner', '' ) ),
	);
}

/**
 * Estado de un pedido pagado frente a un proveedor.
 *
 * @param array $facts paid_ts, applicable (había permiso aplicable), sent (el sitio envió el evento), copies (envíos registrados
 *                     del mismo pago), blocked (había permiso, pero faltó el comprobante o el identificador para enviarlo).
 */
function bsc_measurement_gap_classify_order( array $facts, int $now, int $window_seconds ): string {
	if ( (int) ( $facts['copies'] ?? 0 ) > 1 ) {
		return 'duplicate';
	}
	if ( ! empty( $facts['sent'] ) ) {
		return 'sent';
	}
	if ( empty( $facts['applicable'] ) && empty( $facts['blocked'] ) ) {
		return 'no_consent';
	}
	if ( $now - (int) $facts['paid_ts'] < $window_seconds ) {
		return 'delayed';
	}
	return empty( $facts['blocked'] ) ? 'missing' : 'blocked';
}

/**
 * Compara lo que el sitio envió con lo que el proveedor reporta recibido ese día.
 *
 * @param array     $c        Contadores del día: paid, no_consent, sent, delayed, missing, duplicate, refunded.
 * @param int|null  $received Compras que el proveedor reporta, o null si nadie las ha cargado.
 */
function bsc_measurement_gap_day_status( array $c, ?int $received, int $tolerance_pct, int $min_sample ): string {
	if ( 0 === (int) $c['paid'] ) {
		return null === $received || 0 === $received ? 'no_traffic' : 'unexpected';
	}
	if ( (int) $c['duplicate'] > 0 ) {
		return 'duplicate';
	}
	$expected = (int) $c['sent'];
	$lost     = (int) $c['missing'] + (int) ( $c['blocked'] ?? 0 );
	if ( null === $received ) {
		return $lost > 0 ? 'missing' : ( (int) $c['paid'] === (int) $c['no_consent'] ? 'no_consent' : 'unverified' );
	}
	if ( (int) $c['paid'] - (int) $c['no_consent'] < $min_sample ) {
		return 'small_sample';
	}
	$margin = (int) floor( $expected * $tolerance_pct / 100 );
	if ( $received > $expected + $margin ) {
		return 'duplicate';
	}
	if ( $received < $expected - $margin || $lost > 0 ) {
		return 'loss';
	}
	return 'ok';
}

function bsc_measurement_gap_status_label( string $status ): string {
	return array(
		'ok'           => 'Dentro de la tolerancia',
		'loss'         => 'Pérdida de señal',
		'missing'      => 'Evento ausente',
		'blocked'      => 'Envío bloqueado sin comprobante o identificador',
		'duplicate'    => 'Posible duplicado',
		'no_consent'   => 'Sin permiso de los clientes',
		'no_traffic'   => 'Sin compras ese día',
		'small_sample' => 'Muestra pequeña',
		'unverified'   => 'Falta cargar lo recibido',
		'unexpected'   => 'Recibido sin compras en la tienda',
	)[ $status ] ?? $status;
}

/** El permiso se guardó al cobrar; el transitorio caduca (Meta: 7 días), así que solo una revocación explícita lo invalida. */
function bsc_measurement_gap_consent_still_valid( string $key ): bool {
	return 'denied' !== get_transient( $key );
}

/** Hechos de un pedido para un proveedor. Lee metadatos que ya guardan los envíos; no consulta a la plataforma. */
function bsc_measurement_gap_order_facts( WC_Order $order, string $provider ): array {
	if ( 'ga4' === $provider ) {
		$context = $order->get_meta( '_bsc_ga4_order_context', true );
		$sent    = 'accepted' === $order->get_meta( '_bsc_ga4_delivered', true );
		$granted = is_array( $context ) && ! empty( $context['consent_key'] ) && bsc_measurement_gap_consent_still_valid( $context['consent_key'] );
		$blocked = ! $granted && in_array( (string) $order->get_meta( '_bsc_ga4_capture', true ), BSC_MEASUREMENT_BLOCKED, true );
	} else {
		$consent = $order->get_meta( '_bsc_meta_purchase_consent', true );
		// CAPI y Pixel comparten event_id: Meta los deduplica, así que cualquiera de los dos recibos cuenta una sola compra.
		$sent    = $order->get_meta( '_meta_purchase_tracked_server', true ) || $order->get_meta( '_meta_purchase_tracked_browser', true );
		$granted = is_array( $consent ) && ! empty( $consent['key'] ) && bsc_measurement_gap_consent_still_valid( $consent['key'] );
		$blocked = false;
	}
	return array(
		'paid_ts'     => $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : 0,
		'applicable'  => $granted,
		'blocked'     => $blocked,
		'sent'        => $sent,
		'copies'      => $sent ? 1 : 0,
		// Los reintentos del envío no se registran como copias: el recibo local es un único indicador por pedido.
		'transaction' => (string) ( $order->get_meta( '_bsc_wompi_approved_id', true ) ?: $order->get_transaction_id() ),
	);
}

function bsc_measurement_gap_empty_day(): array {
	return array_fill_keys( array( 'paid', 'no_consent', 'sent', 'delayed', 'missing', 'blocked', 'duplicate', 'refunded' ), 0 );
}

/** Agrega por día y proveedor. $orders es una lista de WC_Order pagados; testeable con pedidos sintéticos. */
function bsc_measurement_gap_aggregate( iterable $orders, int $now, int $window_seconds ): array {
	$blank = bsc_measurement_gap_empty_day();
	$days  = array();
	$seen  = array();
	foreach ( $orders as $order ) {
		if ( ! $order instanceof WC_Order || ! $order->get_date_paid() ) {
			continue;
		}
		$day      = $order->get_date_paid()->date( 'Y-m-d' );
		$refunded = (bool) $order->get_refunds();
		foreach ( array_keys( BSC_MEASUREMENT_PROVIDERS ) as $provider ) {
			$days[ $provider ][ $day ] ??= $blank;
			$facts                      = bsc_measurement_gap_order_facts( $order, $provider );
			// Dos pedidos enviados con el mismo pago acreditado son la misma compra medida dos veces.
			if ( $facts['sent'] && '' !== $facts['transaction'] ) {
				$facts['copies'] = isset( $seen[ $provider ][ $facts['transaction'] ] ) ? 2 : 1;
				$seen[ $provider ][ $facts['transaction'] ] = true;
			}
			$state = bsc_measurement_gap_classify_order( $facts, $now, $window_seconds );
			++$days[ $provider ][ $day ]['paid'];
			++$days[ $provider ][ $day ][ $state ];
			// Una devolución explica una resta en el proveedor, no una pérdida de señal.
			$days[ $provider ][ $day ]['refunded'] += $refunded ? 1 : 0;
		}
	}
	return $days;
}

function bsc_measurement_gap_report( string $start, string $end, ?int $now = null ): array {
	$settings = bsc_measurement_gap_settings();
	$orders   = array();
	if ( function_exists( 'bsc_metrics_order_records' ) ) {
		foreach ( bsc_metrics_order_records( array( 'type' => 'shop_order', 'date_paid' => $start . '...' . $end ) ) as $order ) {
			if ( $order instanceof WC_Order && bsc_is_wompi_gateway_id( $order->get_payment_method() ) && bsc_analytics_is_checkout_order( $order ) && bsc_analytics_order_is_paid( $order ) ) {
				$orders[] = $order;
			}
		}
	}
	$days     = bsc_measurement_gap_aggregate( $orders, $now ?? time(), $settings['window_hours'] * HOUR_IN_SECONDS );
	$received = get_option( BSC_MEASUREMENT_RECEIVED, array() );
	$received = is_array( $received ) ? $received : array();
	$report   = array();
	foreach ( array_keys( BSC_MEASUREMENT_PROVIDERS ) as $provider ) {
		$rows = $days[ $provider ] ?? array();
		// Los eventos recibidos sin pagos también requieren conciliación.
		foreach ( (array) ( $received[ $provider ] ?? array() ) as $day => $value ) {
			if ( $day >= $start && $day <= $end && is_numeric( $value ) ) {
				$rows[ $day ] ??= bsc_measurement_gap_empty_day();
			}
		}
		krsort( $rows );
		foreach ( $rows as $day => $counts ) {
			$value                        = $received[ $provider ][ $day ] ?? null;
			$value                        = is_numeric( $value ) ? (int) $value : null;
			$report[ $provider ][ $day ] = $counts + array(
				'received' => $value,
				'status'   => bsc_measurement_gap_day_status( $counts, $value, $settings['tolerance'], $settings['min_sample'] ),
			);
		}
	}
	return $report;
}

/** Guarda lo recibido y la resolución. Solo datos agregados y una nota; no cambia pedidos ni reenvía nada. */
function bsc_measurement_gap_record( string $provider, string $day, ?int $received, string $note ): bool {
	$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() );
	if ( ! isset( BSC_MEASUREMENT_PROVIDERS[ $provider ] ) || ! $date || $date->format( 'Y-m-d' ) !== $day ) {
		return false;
	}
	if ( null !== $received ) {
		$store                       = get_option( BSC_MEASUREMENT_RECEIVED, array() );
		$store                       = is_array( $store ) ? $store : array();
		$store[ $provider ][ $day ] = max( 0, $received );
		update_option( BSC_MEASUREMENT_RECEIVED, $store, false );
	}
	if ( '' !== $note ) {
		$store                       = get_option( BSC_MEASUREMENT_RESOLUTIONS, array() );
		$store                       = is_array( $store ) ? $store : array();
		$store[ $provider ][ $day ] = array( 'note' => mb_substr( $note, 0, 300 ), 'user' => get_current_user_id(), 'at' => time() );
		update_option( BSC_MEASUREMENT_RESOLUTIONS, $store, false );
	}
	// La próxima revisión de Salud de la tienda recalcula con la cifra o la resolución nueva.
	delete_option( BSC_MEASUREMENT_HEALTH );
	return true;
}

function bsc_measurement_gap_handle_post(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'No tienes permisos para esta acción.', 'bsc-2-0' ), 403 );
	}
	check_admin_referer( 'bsc_measurement_gap' );
	$raw      = isset( $_POST['received'] ) ? sanitize_text_field( wp_unslash( $_POST['received'] ) ) : '';
	$received = ctype_digit( $raw ) ? (int) $raw : null;
	bsc_measurement_gap_record(
		sanitize_key( wp_unslash( $_POST['provider'] ?? '' ) ),
		sanitize_text_field( wp_unslash( $_POST['day'] ?? '' ) ),
		$received,
		sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) )
	);
	wp_safe_redirect( wp_get_referer() ?: admin_url() );
	exit;
}
add_action( 'admin_post_bsc_measurement_gap', 'bsc_measurement_gap_handle_post' );

function bsc_measurement_gap_render( string $start, string $end ): void {
	$settings = bsc_measurement_gap_settings();
	if ( ! $settings['enabled'] || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$report      = bsc_measurement_gap_report( $start, $end );
	$resolutions = get_option( BSC_MEASUREMENT_RESOLUTIONS, array() );
	$resolutions = is_array( $resolutions ) ? $resolutions : array();
	?>
	<h2>Conciliación de compras con GA4 y Meta</h2>
	<p>Cada proveedor se concilia por separado con los mismos pedidos pagados con Wompi. No se suman las compras de GA4 con las de Meta ni se reenvía ningún evento. Tolerancia <?php echo (int) $settings['tolerance']; ?> %, ventana de espera <?php echo (int) $settings['window_hours']; ?> h, muestra mínima <?php echo (int) $settings['min_sample']; ?> pedidos<?php echo $settings['owner'] ? ', responsable ' . esc_html( $settings['owner'] ) : ''; ?>.</p>
	<?php foreach ( BSC_MEASUREMENT_PROVIDERS as $provider => $label ) : ?>
		<h3><?php echo esc_html( $label ); ?></h3>
		<?php if ( empty( $report[ $provider ] ) ) : ?>
			<p>Sin pedidos pagados en el período.</p>
			<?php continue; ?>
		<?php endif; ?>
		<div class="bsc-growth-admin__channel-scroll" role="region" aria-label="<?php echo esc_attr( 'Conciliación ' . $label ); ?>" tabindex="0">
		<table class="widefat striped"><caption class="screen-reader-text"><?php echo esc_html( 'Compras pagadas y eventos de ' . $label ); ?></caption>
		<thead><tr><th>Día</th><th>Pagados</th><th>Sin permiso</th><th>Enviados</th><th>En espera</th><th>Ausentes</th><th>Bloqueados</th><th>Duplicados</th><th>Con devolución</th><th>Recibidos</th><th>Estado</th><th>Resolución</th></tr></thead>
		<tbody>
		<?php foreach ( $report[ $provider ] as $day => $row ) : ?>
			<tr><th scope="row"><?php echo esc_html( $day ); ?></th>
			<?php foreach ( array( 'paid', 'no_consent', 'sent', 'delayed', 'missing', 'blocked', 'duplicate', 'refunded' ) as $field ) : ?>
				<td><?php echo (int) $row[ $field ]; ?></td>
			<?php endforeach; ?>
			<td><?php echo null === $row['received'] ? '—' : (int) $row['received']; ?></td>
			<td><?php echo esc_html( bsc_measurement_gap_status_label( $row['status'] ) ); ?></td>
			<td><?php echo esc_html( $resolutions[ $provider ][ $day ]['note'] ?? '' ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table></div>
	<?php endforeach; ?>
	<p>Los pedidos con pago reciente pasan a «ausentes» solo cuando vence la ventana de espera. Sin permiso de los clientes no es una falla. Registra lo que muestra el informe del proveedor y cómo se resolvió:</p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'bsc_measurement_gap' ); ?>
		<input type="hidden" name="action" value="bsc_measurement_gap">
		<select name="provider" aria-label="Proveedor"><?php foreach ( BSC_MEASUREMENT_PROVIDERS as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
		<input type="date" name="day" required aria-label="Día">
		<input type="number" name="received" min="0" placeholder="Compras recibidas" aria-label="Compras recibidas">
		<input type="text" name="note" maxlength="300" placeholder="Resolución (opcional)" aria-label="Resolución" class="regular-text">
		<button class="button">Guardar</button>
	</form>
	<?php
}

/**
 * Motivo del aviso para un día y proveedor, o '' si no hay que avisar.
 * Sin permiso o sin compras no es pérdida. La tolerancia es el porcentaje de compras con permiso que puede faltar o duplicarse.
 */
function bsc_measurement_gap_day_alert( array $row, int $tolerance_pct, int $min_sample ): string {
	if ( 0 === (int) $row['paid'] && (int) ( $row['received'] ?? 0 ) > 0 ) {
		return 'unexpected';
	}
	$applicable = (int) $row['paid'] - (int) $row['no_consent'];
	if ( $applicable <= 0 ) {
		return '';
	}
	$allowed = (int) floor( $applicable * $tolerance_pct / 100 );
	if ( (int) $row['duplicate'] > $allowed ) {
		return 'duplicate';
	}
	if ( (int) $row['missing'] + (int) $row['blocked'] > $allowed ) {
		return 'loss';
	}
	// Con la cifra cargada del proveedor se reutiliza la comparación del informe, sin contar dos veces lo local.
	$provider = bsc_measurement_gap_day_status( array_merge( $row, array( 'duplicate' => 0, 'missing' => 0, 'blocked' => 0 ) ), $row['received'] ?? null, $tolerance_pct, $min_sample );
	return null !== ( $row['received'] ?? null ) && in_array( $provider, array( 'loss', 'duplicate' ), true ) ? $provider : '';
}

/**
 * Salud de la tienda: concilia una vez al día los días cerrados (vencida la ventana de espera) de la última semana.
 * Solo lee recibos locales; no llama a GA4 ni a Meta. El aviso lleva días y conteos, nunca datos de clientes.
 * La foto diaria evita que los recálculos cada 15 minutos o los reintentos cambien o repitan el aviso.
 */
function bsc_measurement_gap_health_check( array $cfg = array(), ?int $now = null ): array {
	$settings = bsc_measurement_gap_settings();
	if ( ! $settings['enabled'] ) {
		return bsc_store_health_result( 'measurement_gap', 'disabled', 'La conciliación de medición está apagada en Configuración.' );
	}
	$now    = $now ?? (int) apply_filters( 'bsc_measurement_gap_now', time() );
	$window = $settings['window_hours'] * HOUR_IN_SECONDS;
	$key    = md5( wp_json_encode( array( wp_date( 'Y-m-d', $now ), $settings ) ) );
	$cached = get_option( BSC_MEASUREMENT_HEALTH, array() );
	if ( is_array( $cached ) && ( $cached['key'] ?? '' ) === $key && is_array( $cached['result'] ?? null ) ) {
		return $cached['result'];
	}

	$last        = ( new DateTimeImmutable( '@' . ( $now - $window ) ) )->setTimezone( wp_timezone() )->modify( '-1 day' );
	$first       = $last->modify( '-' . ( BSC_MEASUREMENT_LOOKBACK - 1 ) . ' days' );
	$report      = bsc_measurement_gap_report( $first->format( 'Y-m-d' ), $last->format( 'Y-m-d' ), $now );
	$resolutions = get_option( BSC_MEASUREMENT_RESOLUTIONS, array() );
	$resolutions = is_array( $resolutions ) ? $resolutions : array();
	$items       = array();
	$critical    = false;
	foreach ( BSC_MEASUREMENT_PROVIDERS as $provider => $label ) {
		foreach ( $report[ $provider ] ?? array() as $day => $row ) {
			$reason = isset( $resolutions[ $provider ][ $day ] ) ? '' : bsc_measurement_gap_day_alert( $row, $settings['tolerance'], $settings['min_sample'] );
			if ( '' === $reason ) {
				continue;
			}
			$applicable = (int) $row['paid'] - (int) $row['no_consent'];
			$lost       = (int) $row['missing'] + (int) $row['blocked'];
			if ( 'unexpected' === $reason ) {
				$items[] = sprintf( '%s %s reporta %d compras sin pagos acreditados en la tienda.', $label, $day, (int) $row['received'] );
				continue;
			}
			if ( 'loss' === $reason && null !== $row['received'] && $row['received'] < $row['sent'] && $lost <= floor( $applicable * $settings['tolerance'] / 100 ) ) {
				$items[] = sprintf( '%s %s recibió %d de %d compras enviadas según el registro local.', $label, $day, (int) $row['received'], (int) $row['sent'] );
				$critical = $critical || ( 0 === $row['received'] && $row['sent'] >= $settings['min_sample'] );
				continue;
			}
			$critical   = $critical || ( 'loss' === $reason && $lost >= $applicable && $applicable >= $settings['min_sample'] );
			$items[]    = 'duplicate' === $reason
				? sprintf( '%1$s %2$s: %3$d de %4$d compras con permiso parecen duplicadas%5$s.', $label, $day, max( (int) $row['duplicate'], (int) $row['received'] - (int) $row['sent'] ), $applicable, null === $row['received'] ? '' : sprintf( ' (el proveedor reporta %d)', (int) $row['received'] ) )
				: sprintf( '%1$s %2$s: %3$d de %4$d compras con permiso debieron enviarse y no se enviaron (%5$d sin comprobante o identificador)%6$s. %7$d sin permiso no cuentan como pérdida.', $label, $day, $lost, $applicable, (int) $row['blocked'], null === $row['received'] ? '' : sprintf( '; el proveedor reporta %d', (int) $row['received'] ), (int) $row['no_consent'] );
		}
	}
	$count  = count( $items );
	$result = bsc_store_health_result(
		'measurement_gap',
		$count ? ( $critical ? 'critical' : 'warning' ) : 'ok',
		$count
			? sprintf( '%d diferencias por día y proveedor con una tolerancia del %d %%.', $count, $settings['tolerance'] )
			: sprintf( 'Compras medidas dentro de la tolerancia del %d %% entre el %s y el %s.', $settings['tolerance'], $first->format( 'Y-m-d' ), $last->format( 'Y-m-d' ) ),
		array(
			'count'  => $count,
			'items'  => array_slice( $items, 0, max( 1, (int) ( $cfg['sample_limit'] ?? 10 ) ) ),
			'url'    => admin_url( 'admin.php?page=bsc-conversion' ),
			'action' => 'Ver conciliación y registrar resolución',
		)
	);
	update_option( BSC_MEASUREMENT_HEALTH, array( 'key' => $key, 'result' => $result ), false );
	return $result;
}
