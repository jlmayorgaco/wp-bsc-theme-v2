<?php
/** Private conversion report. Only totals and dates leave the aggregation step. */
defined( 'ABSPATH' ) || exit;

// Only label a timeout when WooCommerce cancelled the order during its actual expiry job.
add_action( 'woocommerce_order_status_changed', static function ( $id, $from, $to, $order ): void {
	if ( ! $order instanceof WC_Order || ! bsc_is_wompi_gateway_id( $order->get_payment_method() ) ) {
		return;
	}
	if ( 'cancelled' === $to && doing_action( 'woocommerce_cancel_unpaid_orders' ) && ! $order->get_date_paid() ) {
		$order->update_meta_data( '_bsc_wompi_timed_out', 'yes' );
		$order->save_meta_data();
	} elseif ( 'cancelled' === $from && $order->get_meta( '_bsc_wompi_timed_out', true ) ) {
		$order->delete_meta_data( '_bsc_wompi_timed_out' );
		$order->save_meta_data();
	}
}, 10, 4 );

function bsc_metrics_wompi_state( WC_Order $order ): string {
	if ( bsc_analytics_order_is_paid( $order ) ) {
		return 'paid';
	}
	if ( 'voided' === $order->get_meta( '_bsc_payment_review_required', true ) ) {
		return 'review';
	}
	if ( $order->has_status( 'failed' ) ) {
		return 'failed';
	}
	if ( $order->has_status( 'cancelled' ) ) {
		return 'yes' === $order->get_meta( '_bsc_wompi_timed_out', true ) ? 'expired' : 'cancelled';
	}
	return $order->has_status( array( 'pending', 'on-hold' ) ) ? 'pending' : 'review';
}

function bsc_metrics_wompi_created( array &$sales, WC_Order $order ): void {
	if ( ! bsc_is_wompi_gateway_id( $order->get_payment_method() ) || 'test' === $order->get_meta( '_bsc_wompi_approved_environment', true ) ) {
		return;
	}
	$date = $order->get_date_created();
	if ( ! $date ) {
		return;
	}
	$day = $date->date( 'Y-m-d' );
	$sales['wompi_daily'][ $day ] ??= array_fill_keys( array( 'total', 'paid', 'pending', 'failed', 'expired', 'cancelled', 'review' ), 0 );
	++$sales['wompi_daily'][ $day ]['total'];
	++$sales['wompi_daily'][ $day ][ bsc_metrics_wompi_state( $order ) ];
}

/** Allowlist of checkout diagnostics. Never publish arbitrary order metadata. */
function bsc_metrics_capture_labels(): array {
	return array(
		'no_consent'    => 'Sin permiso de analítica',
		'revoked'       => 'Permiso retirado',
		'no_receipt'    => 'Sin comprobante de permiso',
		'no_client'     => 'Sin identificador de Google',
		'no_stream'     => 'Falta el flujo de GA4',
		'storage_error' => 'Error al guardar el contexto',
	);
}

/** HTTP acceptance is not evidence that a transaction was included in the GA4 reports. */
function bsc_metrics_delivery_state( $record, WC_Order $order ): string {
	$flag = $record->get_meta( '_bsc_ga4_delivered', true );
	if ( in_array( $flag, array( 'accepted', 'unconfirmed' ), true ) ) {
		return $flag;
	}
	$context = $order->get_meta( '_bsc_ga4_order_context', true );
	if ( ! $context ) {
		$reason = $order->get_meta( '_bsc_ga4_capture', true );
		return is_string( $reason ) && isset( bsc_metrics_capture_labels()[ $reason ] ) ? $reason : 'no_context';
	}
	if ( ! empty( $context['consent_key'] ) && 'denied' === get_transient( $context['consent_key'] ) ) {
		return 'revoked';
	}
	return function_exists( 'bsc_ga4_server_context' ) && bsc_ga4_server_context( $order ) ? 'unverified' : 'ineligible';
}

function bsc_metrics_delivery_totals(): array {
	$counts = array_fill_keys( array( 'accepted', 'unconfirmed', 'no_context', 'ineligible', 'unverified' ), 0 )
		+ array_fill_keys( array_keys( bsc_metrics_capture_labels() ), 0 );
	return array( 'purchase' => $counts, 'refund' => $counts );
}

function bsc_metrics_render_coverage( array $sales ): void {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $sales['ga4_delivery'] ) ) {
		return;
	}
	?>
	<h2>Pagos y devoluciones enviados a GA4</h2>
	<p>Solo pedidos web con pago verificado. La fecha corresponde al pago o a la devolución. Una respuesta HTTP favorable no confirma que Google incluyera la venta en sus informes.</p>
	<?php if ( ! bsc_ga4_get_measurement_id() || '' === bsc_ga4_api_secret() ) : ?>
		<p><strong>Revisar configuración.</strong> Falta el identificador de medición o la credencial de servidor de GA4. Verifica la configuración sin copiar claves al panel.</p>
	<?php endif; ?>
	<div class="bsc-growth-admin__channel-scroll" role="region" aria-label="Envíos a Google Analytics" tabindex="0">
	<table class="widefat striped">
	<caption class="screen-reader-text">Recepción de los eventos de servidor</caption>
	<thead><tr><th>Estado del envío</th><th>Compras</th><th>Devoluciones</th></tr></thead>
	<tbody>
	<?php
	$delivery = $sales['ga4_delivery'];
	$labels   = array(
		'accepted'    => 'HTTP 2xx',
		'unverified'  => 'Sin confirmar',
		'unconfirmed' => 'Respuesta incierta',
		'ineligible'  => 'Sin autorización o configuración vigente',
		'no_context'  => 'Sin contexto ni motivo registrado',
	) + bsc_metrics_capture_labels();
	foreach ( $labels as $state => $label ) :
		?>
		<tr><th scope="row"><?php echo esc_html( $label ); ?></th>
		<td><?php echo (int) ( $delivery['purchase'][ $state ] ?? 0 ); ?></td>
		<td><?php echo (int) ( $delivery['refund'][ $state ] ?? 0 ); ?></td></tr>
	<?php endforeach; ?>
	<tr><th scope="row">Total</th><td><?php echo (int) array_sum( $delivery['purchase'] ); ?></td><td><?php echo (int) array_sum( $delivery['refund'] ); ?></td></tr>
	</tbody></table></div>
	<p>Los pagos anteriores al diagnóstico pueden carecer de motivo. Respeta los permisos retirados o ausentes. Contrasta los envíos sin confirmar con las acciones programadas y las transacciones de GA4.</p>
	<h2>Wompi por fecha de creación</h2>
	<p>Estado actual por pedido web. Los porcentajes usan como base los pedidos del día. Solo se marca como vencida una cancelación automática registrada por WooCommerce.</p>
	<?php
	$days = $sales['wompi_daily'];
	if ( ! $days ) {
		echo '<p>Sin pedidos web de Wompi en el período.</p>';
		return;
	}
	krsort( $days );
	?>
	<div class="bsc-growth-admin__channel-scroll" role="region" aria-label="Pedidos por día" tabindex="0">
	<table class="widefat striped"><caption class="screen-reader-text">Estado actual de los pedidos de Wompi</caption>
	<thead><tr><th>Día</th><th>Creados</th><th>Pagados</th><th>Pendientes</th><th>Fallidos</th><th>Vencidos</th><th>Otras cancelaciones</th><th>Por verificar</th></tr></thead>
	<tbody>
	<?php foreach ( $days as $date => $counts ) : ?>
		<tr><th scope="row"><?php echo esc_html( $date ); ?></th>
		<?php foreach ( array( 'total', 'paid', 'pending', 'failed', 'expired', 'cancelled', 'review' ) as $field ) : ?>
			<td><?php echo (int) $counts[ $field ]; ?>
			<?php if ( in_array( $field, array( 'pending', 'failed' ), true ) && $counts['total'] ) : ?>
				(<?php echo esc_html( number_format_i18n( 100 * $counts[ $field ] / $counts['total'], 1 ) ); ?> %)
			<?php endif; ?></td>
		<?php endforeach; ?>
		</tr>
	<?php endforeach; ?>
	</tbody></table></div>
	<?php
}
