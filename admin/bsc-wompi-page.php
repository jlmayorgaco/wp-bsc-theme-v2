<?php
/** Private payment exceptions. Acknowledgment never changes payment, stock or fulfillment. */
defined( 'ABSPATH' ) || exit;

function bsc_wompi_manage(): bool {
	return current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_shop_orders' );
}

add_action( 'admin_menu', static function () {
	if ( bsc_wompi_manage() ) {
		add_submenu_page( 'woocommerce', 'Pagos Wompi', 'Pagos Wompi', 'manage_woocommerce', 'bsc-wompi', 'bsc_wompi_page' );
	}
}, 80 );

function bsc_wompi_attention( array $rows ): array {
	return array_filter( $rows, static fn( $row ) => $row['review'] && ! $row['checked'] );
}

add_action( 'admin_notices', static function () {
	if ( ! bsc_wompi_manage() || wp_doing_ajax() || 'bsc-wompi' === ( $_GET['page'] ?? '' ) ) {
		return;
	}
	$count = count( bsc_wompi_attention( bsc_wompi_inbox_rows() ) );
	if ( $count ) {
		printf( '<div class="notice notice-warning"><p><a href="%s">Wompi · %d operaciones por cotejar en caja</a>. Comprueba los cobros antes de pedir otro pago.</p></div>',
			esc_url( admin_url( 'admin.php?page=bsc-wompi' ) ), (int) $count );
	}
} );

function bsc_wompi_acknowledge( string $id, int $stamp ): bool {
	$key = bsc_wompi_inbox_key();
	$result = BSC_DB_Lock::run( $key, static function () use ( $key, $id, $stamp ) {
		wp_cache_delete( $key, 'options' );
		$rows = bsc_wompi_inbox_rows();
		if ( ! isset( $rows[ $id ] ) || $stamp !== $rows[ $id ]['at'] || ! $rows[ $id ]['review'] || $rows[ $id ]['checked'] ) {
			return false;
		}
		$rows[ $id ]['checked'] = time();
		$rows[ $id ]['checker'] = get_current_user_id();
		return update_option( $key, $rows, false );
	} );
	return true === $result;
}

add_action( 'admin_post_bsc_wompi_cash', static function () {
	if ( ! bsc_wompi_manage() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_die( 'Acceso denegado.', '', array( 'response' => 403 ) );
	}
	$id = is_string( $_POST['tx'] ?? null ) ? wp_unslash( $_POST['tx'] ) : '';
	$stamp = is_string( $_POST['stamp'] ?? null ) ? absint( $_POST['stamp'] ) : 0;
	check_admin_referer( 'bsc_wompi_cash_' . bsc_wompi_environment() . '_' . $id . '_' . $stamp );
	$ok = bsc_wompi_valid_transaction_id( $id ) && bsc_wompi_acknowledge( $id, $stamp );
	wp_safe_redirect( admin_url( 'admin.php?page=bsc-wompi&checked=' . ( $ok ? '1' : '0' ) ) );
	exit;
} );

/** Read an older independent payment by ID without ever reconciling a web order. */
function bsc_wompi_find_external( string $id ): bool {
	if ( ! bsc_wompi_manage() || ! bsc_wompi_valid_transaction_id( $id ) ) {
		return false;
	}
	try {
		$tx = bsc_get_wompi_transaction_for_return( $id );
		return $tx && true === bsc_wompi_route_external( $tx );
	} catch ( Throwable ) {
		return false;
	}
}

add_action( 'admin_post_bsc_wompi_find_external', static function () {
	if ( ! bsc_wompi_manage() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_die( 'Acceso denegado.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'bsc_wompi_find_external_' . bsc_wompi_environment() );
	$id = is_string( $_POST['tx'] ?? null ) ? trim( wp_unslash( $_POST['tx'] ) ) : '';
	$ok = bsc_wompi_find_external( $id );
	wp_safe_redirect( admin_url( 'admin.php?page=bsc-wompi&found=' . ( $ok ? '1' : '0' ) ) );
	exit;
} );

function bsc_wompi_page(): void {
	if ( ! bsc_wompi_manage() ) {
		wp_die( 'Acceso denegado.', '', array( 'response' => 403 ) );
	}
	$rows = array_reverse( bsc_wompi_inbox_rows(), true );
	$review = bsc_wompi_attention( $rows );
	$labels = array(
		'link' => 'Enlace independiente', 'external' => 'Referencia externa sin asignar',
		'unrecorded' => 'Aprobación sin conciliar', 'review' => 'Verificar anulación o doble aprobación', 'web' => 'Pedido web',
	);
	$reasons = array(
		'authentication' => 'Autenticación', 'user_rejected' => 'Rechazo del usuario', 'restricted' => 'Tarjeta restringida',
		'unavailable' => 'Medio no disponible', 'declined' => 'Otro rechazo', 'method_error' => 'Error del medio', 'voided' => 'Anulación',
	);
	$steps = array(
		'checkout' => 'Pedido creado', 'prepared' => 'Pago preparado', 'loading' => 'Conectando',
		'timeout' => 'Tiempo de carga agotado', 'load_error' => 'Fallo al cargar', 'unavailable' => 'Widget no disponible',
		'opening' => 'Abriendo', 'open_error' => 'Fallo al abrir', 'waiting' => 'Esperando en Wompi',
		'closed' => 'Cerrado sin ID', 'return' => 'Retorno', 'web_checkout' => 'Abrió la web de Wompi',
		'check_status' => 'Consulta de estado',
	);
	$checks = array(
		'approved' => 'Aprobado', 'multiple' => 'Varias aprobaciones', 'pending' => 'Pendiente',
		'failed' => 'Intentos sin aprobación', 'empty' => 'Sin operación localizada', 'unknown' => 'Verificación inconclusa',
	);
	$dimensions = array( 'method' => 'Medio', 'bank' => 'Banco informado', 'device' => 'Dispositivo' );
	$devices = array( 'mobile' => 'Móvil', 'desktop' => 'Escritorio' );
	$by = $pending = $orders = $why = array();
	$web_count = $approved = 0;
	$latest = wc_get_orders( array(
		'type' => 'shop_order', 'payment_method' => 'wompi', 'limit' => 100,
		'date_created' => '>=' . ( time() - 30 * DAY_IN_SECONDS ), 'orderby' => 'date', 'order' => 'DESC',
	) );
	foreach ( $latest as $order ) {
		if ( ! $order instanceof WC_Order || ! bsc_analytics_is_checkout_order( $order ) || $order->get_meta( '_bsc_is_showroom_sale', true ) ) {
			continue;
		}
		$stage = $order->get_meta( '_bsc_wompi_browser_stage', true );
		$orders[ $order->get_id() ] = $devices[ $stage['device'] ?? '' ] ?? 'Sin dato';
		if ( ! $order->get_date_paid() ) {
			$key = $stage['step'] ?? $order->get_meta( '_bsc_wompi_receipt_stage', true );
			$pending[] = array( $order, $steps[ $key ] ?? 'Sin señal', $checks[ $order->get_meta( '_bsc_wompi_last_check', true ) ] ?? 'Sin consulta' );
		}
	}
	foreach ( $rows as $row ) {
		if ( 'web' !== $row['channel'] ) {
			continue;
		}
		++$web_count;
		$approved += (int) ( 'APPROVED' === $row['status'] );
		$row['device'] = $orders[ $row['order'] ] ?? 'Sin dato';
		foreach ( $dimensions as $key => $label ) {
			$group = $label . ' · ' . $row[ $key ];
			$by[ $group ][ $row['status'] ] = ( $by[ $group ][ $row['status'] ] ?? 0 ) + 1;
		}
		if ( $row['reason'] ) {
			$why[ $row['reason'] ] = ( $why[ $row['reason'] ] ?? 0 ) + 1;
		}
	}
	?>
	<div class="wrap">
	<h1>Pagos Wompi · <?php echo 'prod' === bsc_wompi_environment() ? 'Producción' : 'Pruebas'; ?></h1>
	<p>Hasta 1.500 transacciones observadas en los últimos 30 días, desde la instalación. Una fila por ID, aunque Wompi repita el aviso. El banco y el dispositivo quedan sin dato cuando no se conocen.</p>
	<?php if ( isset( $_GET['checked'] ) ) : ?>
		<p role="status"><?php echo '1' === $_GET['checked'] ? 'Revisión registrada. No se modificó la venta.' : 'No se pudo registrar. Comprueba el estado actualizado.'; ?></p>
	<?php endif; ?>
	<h2>Por cotejar en caja (<?php echo count( $review ); ?>)</h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'bsc_wompi_find_external_' . bsc_wompi_environment() ); ?>
		<input type="hidden" name="action" value="bsc_wompi_find_external">
		<label>Consultar un pago por enlace anterior <input name="tx" required maxlength="200" autocomplete="off" placeholder="ID de transacción"></label>
		<button class="button">Buscar en Wompi</button>
	</form>
	<?php if ( isset( $_GET['found'] ) ) : ?>
		<p role="status"><?php echo '1' === $_GET['found'] ? 'Pago independiente verificado en la bandeja.' : 'No se pudo verificar como pago independiente. Comprueba el ID y el entorno en Wompi.'; ?></p>
	<?php endif; ?>
	<p>Verifica en <a href="https://comercios.wompi.co/transactions">Transacciones de Wompi</a> el ID, importe y movimiento de caja. Marcar una revisión solo archiva este aviso. No aprueba pedidos ni libera bloqueos.</p>
	<table class="widefat striped"><thead><tr><th>Detectado</th><th>Motivo</th><th>ID de transacción</th><th>Pedido</th><th>Estado</th><th>Valor COP</th><th>Revisión</th></tr></thead><tbody>
	<?php foreach ( $review + array_filter( $rows, static fn( $r ) => $r['checked'] || 'web' !== $r['channel'] ) as $id => $r ) : ?>
		<tr><td><?php echo esc_html( wp_date( 'Y-m-d H:i', $r['at'] ) ); ?></td><td><?php echo esc_html( $labels[ $r['review'] ?: $r['channel'] ] ); ?></td>
		<td><code><?php echo esc_html( $id ); ?></code></td><td><?php echo esc_html( $r['order'] ?: 'Independiente' ); ?></td>
		<td><?php echo esc_html( $r['status'] ); ?></td><td><?php echo esc_html( number_format_i18n( $r['cents'] / 100, 2 ) ); ?></td><td>
		<?php if ( isset( $review[ $id ] ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'bsc_wompi_cash_' . bsc_wompi_environment() . '_' . $id . '_' . $r['at'] ); ?>
				<input type="hidden" name="action" value="bsc_wompi_cash"><input type="hidden" name="tx" value="<?php echo esc_attr( $id ); ?>">
				<input type="hidden" name="stamp" value="<?php echo esc_attr( $r['at'] ); ?>"><button class="button">Ya lo cotejé</button>
			</form>
		<?php else : ?>
			<?php echo esc_html( $r['checked'] ? wp_date( 'Y-m-d H:i', $r['checked'] ) : 'Sin aprobación' ); ?>
		<?php endif; ?>
		</td></tr>
	<?php endforeach; ?>
	</tbody></table>
	<h2>Intentos web · <?php echo esc_html( "$approved aprobados de $web_count" ); ?></h2>
	<p>Son intentos, no pedidos únicos. Cada dimensión vuelve a agrupar los mismos intentos. No sumes las dimensiones.</p>
	<table class="widefat striped"><thead><tr><th>Grupo</th><th>Aprobados</th><th>Rechazados</th><th>Pendientes</th><th>Errores</th><th>Anulados</th></tr></thead><tbody>
	<?php foreach ( $by as $name => $counts ) : ?>
		<tr><th><?php echo esc_html( $name ); ?></th><?php foreach ( array( 'APPROVED', 'DECLINED', 'PENDING', 'ERROR', 'VOIDED' ) as $key ) : ?><td><?php echo (int) ( $counts[ $key ] ?? 0 ); ?></td><?php endforeach; ?></tr>
	<?php endforeach; ?>
	</tbody></table>
	<ul><?php foreach ( $why as $key => $count ) : ?><li><?php echo esc_html( $reasons[ $key ] . ' · ' . $count ); ?></li><?php endforeach; ?></ul>
	<h2>Sin pago registrado · últimos 100 pedidos Wompi</h2>
	<p>La última señal del navegador depende del consentimiento y no determina si hubo un cobro. Las consultas automáticas se programan a los 10 minutos, 4 horas y 24 horas.</p>
	<table class="widefat striped"><thead><tr><th>Pedido</th><th>Estado en WooCommerce</th><th>Última señal</th><th>Consulta por referencia</th></tr></thead><tbody>
	<?php foreach ( $pending as [ $order, $step, $check ] ) : ?>
		<tr><td><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo (int) $order->get_id(); ?></a></td><td><?php echo esc_html( wc_get_order_status_name( $order->get_status() ) ); ?></td>
		<td><?php echo esc_html( $step ); ?></td><td><?php echo esc_html( $check ); ?></td></tr>
	<?php endforeach; ?>
	</tbody></table>
	<p>Recordatorios opcionales por correo · <?php echo bsc_wompi_reminders_enabled() ? 'habilitados con permiso individual' : 'inactivos'; ?></p>
	</div>
	<?php
}
