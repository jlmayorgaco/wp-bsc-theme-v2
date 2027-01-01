<?php
/**
 * DEM-04: códigos de descuento por influencer y su informe de ventas.
 *
 * Se apoya en los cupones de WooCommerce. Un cupón es "de influencer" cuando tiene
 * el meta _bsc_influencer = yes. El informe cuenta solo pedidos con pago aprobado
 * por Wompi y consulta los ítems de cupón del pedido, que funcionan igual con
 * almacenamiento HPOS y con el clásico.
 */
defined( 'ABSPATH' ) || exit;

const BSC_INFLUENCER_MAX_CODES  = 200;
const BSC_INFLUENCER_MAX_ORDERS = 5000;

function bsc_influencer_user_can_manage(): bool {
	return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
}

/** Estados de pedido con pago aprobado (los propios de la tienda incluidos). */
function bsc_influencer_paid_statuses(): array {
	$wanted     = (array) apply_filters( 'bsc_influencer_paid_statuses', array( 'processing', 'preparing', 'shipped', 'completed', 'delivered' ) );
	$registered = array_map( static fn( $key ) => preg_replace( '/^wc-/', '', (string) $key ), array_keys( wc_get_order_statuses() ) );
	return array_values( array_intersect( array_map( 'sanitize_key', $wanted ), $registered ) );
}

function bsc_influencer_clean_handle( string $handle ): string {
	return mb_substr( ltrim( trim( sanitize_text_field( $handle ) ), '@' ), 0, 60 );
}

/** Marca (o desmarca con $name vacío y $on = false) un cupón existente como de influencer. */
function bsc_influencer_mark( WC_Coupon $coupon, string $name, string $handle, bool $on = true ): void {
	if ( $on ) {
		$coupon->update_meta_data( '_bsc_influencer', 'yes' );
		$coupon->update_meta_data( '_bsc_influencer_name', mb_substr( sanitize_text_field( $name ), 0, 100 ) );
		$coupon->update_meta_data( '_bsc_influencer_handle', bsc_influencer_clean_handle( $handle ) );
	} else {
		$coupon->delete_meta_data( '_bsc_influencer' );
		$coupon->delete_meta_data( '_bsc_influencer_name' );
		$coupon->delete_meta_data( '_bsc_influencer_handle' );
	}
	$coupon->save();
}

/**
 * Crea un código de influencer.
 *
 * @param array $args name, handle, code, type (percent|fixed_cart), amount, expiry (Y-m-d), usage_limit, usage_limit_per_user.
 * @return int|WP_Error ID del cupón.
 */
function bsc_influencer_create( array $args ) {
	$code   = wc_format_coupon_code( sanitize_text_field( (string) ( $args['code'] ?? '' ) ) );
	$name   = trim( sanitize_text_field( (string) ( $args['name'] ?? '' ) ) );
	$type   = in_array( $args['type'] ?? '', array( 'percent', 'fixed_cart' ), true ) ? $args['type'] : 'percent';
	$amount = (float) ( $args['amount'] ?? 0 );
	$expiry = trim( (string) ( $args['expiry'] ?? '' ) );

	if ( '' === $name ) {
		return new WP_Error( 'name', 'Escribe el nombre del influencer.' );
	}
	if ( ! preg_match( '/^[a-z0-9_-]{3,40}$/', $code ) ) {
		return new WP_Error( 'code', 'El código debe tener entre 3 y 40 letras, números, guiones o guion bajo.' );
	}
	if ( wc_get_coupon_id_by_code( $code ) ) {
		return new WP_Error( 'exists', 'Ya existe un cupón con ese código.' );
	}
	if ( $amount <= 0 || ( 'percent' === $type && $amount > 100 ) ) {
		return new WP_Error( 'amount', 'El valor del descuento no es válido.' );
	}
	$expires = null;
	if ( '' !== $expiry ) {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $expiry, wp_timezone() );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $expiry ) {
			return new WP_Error( 'expiry', 'La fecha de vigencia no es válida.' );
		}
		$expires = $date->setTime( 23, 59, 59 )->getTimestamp();
	}

	$coupon = new WC_Coupon();
	$coupon->set_code( $code );
	$coupon->set_discount_type( $type );
	$coupon->set_amount( $amount );
	$coupon->set_description( 'Código de influencer: ' . $name );
	if ( $expires ) {
		$coupon->set_date_expires( $expires );
	}
	$coupon->set_usage_limit( absint( $args['usage_limit'] ?? 0 ) );
	$coupon->set_usage_limit_per_user( absint( $args['usage_limit_per_user'] ?? 0 ) );
	$coupon->save();
	if ( ! $coupon->get_id() ) {
		return new WP_Error( 'save', 'No se pudo guardar el cupón.' );
	}
	bsc_influencer_mark( $coupon, $name, (string) ( $args['handle'] ?? '' ) );
	return $coupon->get_id();
}

/** IDs de cupones de influencer. */
function bsc_influencer_coupon_ids(): array {
	return array_map(
		'intval',
		get_posts(
			array(
				'post_type'        => 'shop_coupon',
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page'   => BSC_INFLUENCER_MAX_CODES,
				'fields'           => 'ids',
				'orderby'          => 'ID',
				'order'            => 'DESC',
				'meta_key'         => '_bsc_influencer',
				'meta_value'       => 'yes',
				'suppress_filters' => true,
			)
		)
	);
}

/** Rango Y-m-d a marcas de tiempo (fin de día incluido). Por defecto, últimos 30 días. */
function bsc_influencer_parse_range( string $from, string $to ): array {
	$tz    = wp_timezone();
	$today = new DateTimeImmutable( 'today', $tz );
	$parse = static function ( string $value ) use ( $tz ): ?DateTimeImmutable {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $tz );
		return $date && $date->format( 'Y-m-d' ) === $value ? $date : null;
	};
	$end   = $parse( $to ) ?: $today;
	$start = $parse( $from ) ?: $end->modify( '-29 days' );
	if ( $start > $end ) {
		list( $start, $end ) = array( $end, $start );
	}
	return array(
		'from'    => $start->format( 'Y-m-d' ),
		'to'      => $end->format( 'Y-m-d' ),
		'from_ts' => $start->getTimestamp(),
		'to_ts'   => $end->setTime( 23, 59, 59 )->getTimestamp(),
	);
}

/** IDs de pedidos que usaron un código (ítem de cupón), sin depender del tipo de almacenamiento. */
function bsc_influencer_order_ids_for_code( string $code ): array {
	global $wpdb;
	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT order_id FROM {$wpdb->prefix}woocommerce_order_items WHERE order_item_type = 'coupon' AND order_item_name = %s ORDER BY order_id DESC LIMIT %d",
			wc_format_coupon_code( $code ),
			BSC_INFLUENCER_MAX_ORDERS + 1
		)
	);
	return array_map( 'intval', (array) $ids );
}

/**
 * Totales de un código en un rango: pedidos pagados, ventas, descuento y puntos.
 *
 * @return array{orders:int,revenue:float,discount:float,points:int,truncated:bool}
 */
function bsc_influencer_code_report( string $code, int $from_ts, int $to_ts ): array {
	$code   = wc_format_coupon_code( $code );
	$ids    = bsc_influencer_order_ids_for_code( $code );
	$report = array(
		'orders'    => 0,
		'revenue'   => 0.0,
		'discount'  => 0.0,
		'points'    => 0,
		'truncated' => count( $ids ) > BSC_INFLUENCER_MAX_ORDERS,
	);
	$ids    = array_slice( $ids, 0, BSC_INFLUENCER_MAX_ORDERS );
	$status = bsc_influencer_paid_statuses();
	if ( ! $ids || ! $status ) {
		return $report;
	}

	foreach ( array_chunk( $ids, 200 ) as $chunk ) {
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'post__in'     => $chunk,
				'status'       => $status,
				'limit'        => -1,
				'date_paid'    => $from_ts . '...' . $to_ts,
			)
		);
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order || ! bsc_is_wompi_gateway_id( $order->get_payment_method() ) || ! bsc_analytics_order_is_paid( $order ) ) {
				continue;
			}
			$discount = null;
			foreach ( $order->get_items( 'coupon' ) as $item ) {
				if ( wc_format_coupon_code( $item->get_code() ) === $code ) {
					$discount = (float) ( $discount ?? 0 ) + (float) $item->get_discount() + (float) $item->get_discount_tax();
				}
			}
			if ( null === $discount || ! in_array( $order->get_id(), $chunk, true ) ) {
				continue;
			}
			++$report['orders'];
			$report['discount'] += $discount;
			$report['revenue']  += max( 0.0, (float) $order->get_total() - (float) $order->get_total_refunded() );
			$awarded = (int) $order->get_meta( '_bsc_bp_points_awarded', true );
			if ( $awarded <= 0 ) {
				$awarded = (int) $order->get_meta( '_bsc_bp_guest_points', true );
			}
			$report['points'] += max( 0, $awarded );
		}
	}
	return $report;
}

/** Filas del informe: una por cupón de influencer. */
function bsc_influencer_report_rows( int $from_ts, int $to_ts ): array {
	$rows = array();
	foreach ( bsc_influencer_coupon_ids() as $id ) {
		$coupon = new WC_Coupon( $id );
		$code   = $coupon->get_code();
		if ( '' === $code ) {
			continue;
		}
		$expires = $coupon->get_date_expires();
		$limit   = (int) $coupon->get_usage_limit();
		if ( $expires && $expires->getTimestamp() < time() ) {
			$state = 'Vencido';
		} elseif ( $limit && $coupon->get_usage_count() >= $limit ) {
			$state = 'Agotado';
		} else {
			$state = 'Vigente';
		}
		$rows[] = array_merge(
			array(
				'id'     => $id,
				'code'   => $code,
				'name'   => (string) $coupon->get_meta( '_bsc_influencer_name', true ),
				'handle' => (string) $coupon->get_meta( '_bsc_influencer_handle', true ),
				'state'  => $state,
			),
			bsc_influencer_code_report( $code, $from_ts, $to_ts )
		);
	}
	return $rows;
}

/** Evita que Excel interprete una celda como fórmula. */
function bsc_influencer_csv_cell( $value ) {
	$value = (string) $value;
	return ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) ? "'" . $value : $value;
}

/** Escribe el CSV en un flujo. Sin datos de clientes: solo totales por código. */
function bsc_influencer_write_csv( $out, array $rows, array $range ): void {
	fwrite( $out, "\xEF\xBB\xBF" );
	fputcsv( $out, array( 'Código', 'Influencer', 'Usuario', 'Estado', 'Desde', 'Hasta', 'Pedidos pagados', 'Ventas COP', 'Descuento COP', 'Bubble Points', 'Incompleto' ) );
	foreach ( array_slice( $rows, 0, BSC_INFLUENCER_MAX_CODES ) as $row ) {
		fputcsv(
			$out,
			array(
				bsc_influencer_csv_cell( $row['code'] ),
				bsc_influencer_csv_cell( $row['name'] ),
				bsc_influencer_csv_cell( $row['handle'] ),
				$row['state'],
				$range['from'],
				$range['to'],
				$row['orders'],
				round( $row['revenue'] ),
				round( $row['discount'] ),
				$row['points'],
				$row['truncated'] ? 'sí' : 'no',
			)
		);
	}
}

// ---------------------------------------------------------------------------
// Acciones de admin: crear, marcar, desmarcar y exportar.
// ---------------------------------------------------------------------------
add_action( 'admin_init', 'bsc_influencer_handle_actions' );
function bsc_influencer_handle_actions(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing parameter.
	if ( 'bsc-coupons' !== sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) ) {
		return;
	}
	$back = static function ( string $notice ): void {
		wp_safe_redirect( add_query_arg( array( 'page' => 'bsc-coupons', 'bsc_infl_notice' => $notice ), admin_url( 'admin.php' ) ) );
		exit;
	};

	if ( isset( $_GET['bsc_export'] ) && 'influencers' === sanitize_key( wp_unslash( $_GET['bsc_export'] ) ) ) {
		if ( ! bsc_influencer_user_can_manage() ) {
			wp_die( esc_html__( 'No tienes permisos.', 'bsc-2-0' ), 403 );
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'bsc_influencer_export' ) ) {
			wp_die( esc_html__( 'Solicitud no válida.', 'bsc-2-0' ), 403 );
		}
		$range = bsc_influencer_parse_range( sanitize_text_field( wp_unslash( $_GET['infl_from'] ?? '' ) ), sanitize_text_field( wp_unslash( $_GET['infl_to'] ?? '' ) ) );
		$rows  = bsc_influencer_report_rows( $range['from_ts'], $range['to_ts'] );
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="influencers-' . $range['from'] . '-' . $range['to'] . '.csv"' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );
		$out = fopen( 'php://output', 'w' );
		bsc_influencer_write_csv( $out, $rows, $range );
		fclose( $out );
		exit;
	}

	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['bsc_influencer_action'] ) ) {
		return;
	}
	if ( ! bsc_influencer_user_can_manage() ) {
		wp_die( esc_html__( 'No tienes permisos.', 'bsc-2-0' ), 403 );
	}
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bsc_influencer_nonce'] ?? '' ) ), 'bsc_influencer' ) ) {
		wp_die( esc_html__( 'Nonce inválido.', 'bsc-2-0' ) );
	}
	$post   = wp_unslash( $_POST );
	$action = sanitize_key( $post['bsc_influencer_action'] );

	if ( 'create' === $action ) {
		$result = bsc_influencer_create(
			array(
				'name'                 => $post['infl_name'] ?? '',
				'handle'               => $post['infl_handle'] ?? '',
				'code'                 => $post['infl_code'] ?? '',
				'type'                 => $post['infl_type'] ?? 'percent',
				'amount'               => $post['infl_amount'] ?? 0,
				'expiry'               => $post['infl_expiry'] ?? '',
				'usage_limit'          => $post['infl_limit'] ?? 0,
				'usage_limit_per_user' => $post['infl_limit_user'] ?? 0,
			)
		);
		$back( is_wp_error( $result ) ? 'err_' . $result->get_error_code() : 'created' );
	}

	if ( 'mark' === $action ) {
		$id = wc_get_coupon_id_by_code( wc_format_coupon_code( sanitize_text_field( $post['infl_code'] ?? '' ) ) );
		if ( ! $id || '' === trim( (string) ( $post['infl_name'] ?? '' ) ) ) {
			$back( 'err_mark' );
		}
		bsc_influencer_mark( new WC_Coupon( $id ), (string) $post['infl_name'], (string) ( $post['infl_handle'] ?? '' ) );
		$back( 'marked' );
	}

	if ( 'unmark' === $action ) {
		$id = absint( $post['infl_coupon_id'] ?? 0 );
		if ( $id && 'shop_coupon' === get_post_type( $id ) ) {
			bsc_influencer_mark( new WC_Coupon( $id ), '', '', false );
		}
		$back( 'unmarked' );
	}
}

function bsc_influencer_notice_messages(): array {
	return array(
		'created'    => array( 'success', 'Código de influencer creado.' ),
		'marked'     => array( 'success', 'Cupón marcado como de influencer.' ),
		'unmarked'   => array( 'success', 'El cupón ya no cuenta como de influencer.' ),
		'err_name'   => array( 'error', 'Escribe el nombre del influencer.' ),
		'err_code'   => array( 'error', 'El código debe tener entre 3 y 40 letras, números, guiones o guion bajo.' ),
		'err_exists' => array( 'error', 'Ya existe un cupón con ese código.' ),
		'err_amount' => array( 'error', 'El valor del descuento no es válido.' ),
		'err_expiry' => array( 'error', 'La fecha de vigencia no es válida.' ),
		'err_save'   => array( 'error', 'No se pudo guardar el cupón.' ),
		'err_mark'   => array( 'error', 'Escribe un código existente y el nombre del influencer.' ),
	);
}

/** Panel dentro de la página de cupones. */
function bsc_influencer_render_panel(): void {
	if ( ! bsc_influencer_user_can_manage() ) {
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
	$range  = bsc_influencer_parse_range( sanitize_text_field( wp_unslash( $_GET['infl_from'] ?? '' ) ), sanitize_text_field( wp_unslash( $_GET['infl_to'] ?? '' ) ) );
	$notice = bsc_influencer_notice_messages()[ sanitize_key( wp_unslash( $_GET['bsc_infl_notice'] ?? '' ) ) ] ?? null;
	// phpcs:enable
	$rows   = bsc_influencer_report_rows( $range['from_ts'], $range['to_ts'] );
	$export = wp_nonce_url(
		add_query_arg(
			array(
				'page'       => 'bsc-coupons',
				'bsc_export' => 'influencers',
				'infl_from'  => $range['from'],
				'infl_to'    => $range['to'],
			),
			admin_url( 'admin.php' )
		),
		'bsc_influencer_export'
	);
	$totals = array( 'orders' => 0, 'revenue' => 0.0, 'discount' => 0.0, 'points' => 0 );
	foreach ( $rows as $row ) {
		foreach ( array_keys( $totals ) as $key ) {
			$totals[ $key ] += $row[ $key ];
		}
	}
	$money = static fn( $value ) => '$' . number_format( (float) $value, 0, ',', '.' );
	?>
	<div class="bsc-influencers">
		<h2 class="bsc-admin-coupons__section-title">Códigos de influencer</h2>
		<?php if ( $notice ) : ?>
			<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?> is-dismissible"><p><?php echo esc_html( $notice[1] ); ?></p></div>
		<?php endif; ?>

		<div class="bsc-coupon-create-panel">
			<h3>Crear código rápido</h3>
			<form method="post">
				<?php wp_nonce_field( 'bsc_influencer', 'bsc_influencer_nonce' ); ?>
				<input type="hidden" name="bsc_influencer_action" value="create">
				<div class="bsc-influencers__grid">
					<label>Influencer<input type="text" name="infl_name" maxlength="100" required></label>
					<label>Usuario (@)<input type="text" name="infl_handle" maxlength="60" placeholder="@usuario"></label>
					<label>Código<input type="text" name="infl_code" maxlength="40" required class="bsc-admin-coupons__code-input"></label>
					<label>Tipo
						<select name="infl_type">
							<option value="percent">Porcentaje (%)</option>
							<option value="fixed_cart">Fijo en el carrito ($)</option>
						</select>
					</label>
					<label>Valor<input type="number" name="infl_amount" min="1" step="0.01" required></label>
					<label>Vigente hasta<input type="date" name="infl_expiry"></label>
					<label>Usos totales (0 = sin límite)<input type="number" name="infl_limit" min="0" value="0"></label>
					<label>Usos por persona (0 = sin límite)<input type="number" name="infl_limit_user" min="0" value="0"></label>
				</div>
				<?php submit_button( 'Crear código de influencer', 'primary', 'submit', false ); ?>
			</form>
			<details class="bsc-influencers__mark">
				<summary>Marcar un cupón que ya existe</summary>
				<form method="post">
					<?php wp_nonce_field( 'bsc_influencer', 'bsc_influencer_nonce' ); ?>
					<input type="hidden" name="bsc_influencer_action" value="mark">
					<div class="bsc-influencers__grid">
						<label>Código<input type="text" name="infl_code" maxlength="40" required></label>
						<label>Influencer<input type="text" name="infl_name" maxlength="100" required></label>
						<label>Usuario (@)<input type="text" name="infl_handle" maxlength="60"></label>
					</div>
					<?php submit_button( 'Marcar como influencer', 'secondary', 'submit', false ); ?>
				</form>
			</details>
		</div>

		<h3>Informe por código</h3>
		<form method="get" class="bsc-influencers__range">
			<input type="hidden" name="page" value="bsc-coupons">
			<label>Desde <input type="date" name="infl_from" value="<?php echo esc_attr( $range['from'] ); ?>"></label>
			<label>Hasta <input type="date" name="infl_to" value="<?php echo esc_attr( $range['to'] ); ?>"></label>
			<button type="submit" class="button">Ver informe</button>
			<a class="button" href="<?php echo esc_url( $export ); ?>">Exportar CSV</a>
		</form>
		<p class="description">El rango corresponde a la fecha de pago en la zona horaria de la tienda. Solo se cuentan pagos aprobados por Wompi. Las ventas descuentan las devoluciones. Los puntos de invitados sin cuenta aparecen como pendientes de reclamar.</p>

		<?php if ( ! $rows ) : ?>
			<p class="bsc-admin-coupons__empty">Todavía no hay códigos de influencer.</p>
		<?php else : ?>
		<table class="wp-list-table widefat fixed striped bsc-influencers__table">
			<thead>
				<tr><th>Código</th><th>Influencer</th><th>Estado</th><th>Pedidos pagados</th><th>Ventas</th><th>Descuento otorgado</th><th>Bubble Points</th><th></th></tr>
			</thead>
			<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><strong class="bsc-admin-coupons__code"><?php echo esc_html( $row['code'] ); ?></strong></td>
					<td><?php echo esc_html( $row['name'] ); ?><?php echo $row['handle'] ? ' <span class="bsc-admin-coupons__description">@' . esc_html( $row['handle'] ) . '</span>' : ''; ?></td>
					<td><?php echo esc_html( $row['state'] ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $row['orders'] ) ); ?><?php echo $row['truncated'] ? ' (incompleto)' : ''; ?></td>
					<td><?php echo esc_html( $money( $row['revenue'] ) ); ?></td>
					<td><?php echo esc_html( $money( $row['discount'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $row['points'] ) ); ?></td>
					<td>
						<form method="post">
							<?php wp_nonce_field( 'bsc_influencer', 'bsc_influencer_nonce' ); ?>
							<input type="hidden" name="bsc_influencer_action" value="unmark">
							<input type="hidden" name="infl_coupon_id" value="<?php echo esc_attr( $row['id'] ); ?>">
							<button type="submit" class="button button-small" data-bsc-confirm="¿Quitar este código del informe de influencers? El cupón no se elimina.">Quitar</button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
			<tfoot>
				<tr>
					<th colspan="3">Total del rango</th>
					<th><?php echo esc_html( number_format_i18n( $totals['orders'] ) ); ?></th>
					<th><?php echo esc_html( $money( $totals['revenue'] ) ); ?></th>
					<th><?php echo esc_html( $money( $totals['discount'] ) ); ?></th>
					<th><?php echo esc_html( number_format_i18n( $totals['points'] ) ); ?></th>
					<th></th>
				</tr>
			</tfoot>
		</table>
		<?php endif; ?>
	</div>
	<?php
}
