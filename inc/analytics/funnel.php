<?php
/**
 * BI-02: embudo propio por sesión con permiso, hasta el pago aprobado.
 *
 * Definiciones:
 * - Sesión con permiso: cookie propia `bsc_ep` (valor aleatorio, 30 min de inactividad). Solo existe
 *   si la persona aceptó la analítica. Sin permiso no se guarda nada.
 * - Episodio: una oportunidad de compra. Es la sesión hasta que el pedido vuelve de Wompi; la
 *   página de gracias borra la cookie y la siguiente visita abre otro episodio.
 * - event_id: hash(episodio | etapa | referencia). La referencia es el pedido en las etapas de pago.
 *   Es la clave que impide contar dos veces recargas, pestañas o reintentos.
 *
 * Solo se guardan contadores por día, dispositivo y campaña reconocida, y marcas seudónimas con vencimiento.
 * Una venta existe únicamente cuando Wompi aprobó el pago y WooCommerce lo acreditó.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

const BSC_FUNNEL_COOKIE        = 'bsc_ep';
const BSC_FUNNEL_IDLE_SECONDS  = 1800;
const BSC_FUNNEL_MARKS_SECONDS = 7 * DAY_IN_SECONDS;
const BSC_FUNNEL_OPTION        = 'bsc_funnel_days';

/** Etapa => array( etiqueta, fuente de la señal, etapa previa de la cadena o '' ). */
function bsc_funnel_stages(): array {
	return array(
		'session'         => array( 'Sesiones con permiso', 'Servidor, con permiso de analítica', '' ),
		'product'         => array( 'Ficha de producto', 'Servidor, con permiso de analítica', 'session' ),
		'cart'            => array( 'Bolsa', 'Servidor, con permiso de analítica', 'product' ),
		'shipping_rate'   => array( 'Tarifa de envío mostrada', 'Servidor, con permiso de analítica', 'cart' ),
		'checkout'        => array( 'Checkout abierto', 'Servidor, con permiso de analítica', 'shipping_rate' ),
		'payment_attempt' => array( 'Pedido creado para pagar con Wompi', 'Servidor, con permiso de analítica', 'checkout' ),
		'error'           => array( 'Error (validación o pago no aprobado)', 'Servidor y estado del pedido', '' ),
		'wompi_return'    => array( 'Regreso de Wompi', 'Navegador al volver, con llave del pedido', 'payment_attempt' ),
		'approved'        => array( 'Pago aprobado y acreditado', 'Proveedor verificado y WooCommerce', 'payment_attempt' ),
	);
}

function bsc_funnel_enabled(): bool {
	return (bool) get_option( 'bsc_funnel_enabled', 1 );
}

/** Tráfico del equipo, automatizaciones y vistas previas no son demanda. */
function bsc_funnel_is_internal(): bool {
	if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || bsc_metrics_is_probable_bot() ) {
		return true;
	}
	$purpose = strtolower( (string) ( $_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared to a fixed word.
	if ( false !== strpos( $purpose, 'prefetch' ) || false !== strpos( $purpose, 'prerender' ) ) {
		return true;
	}
	$internal = is_user_logged_in() && ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'edit_posts' ) );
	return (bool) apply_filters( 'bsc_funnel_internal_traffic', $internal );
}

function bsc_funnel_can_record(): bool {
	return bsc_funnel_enabled() && function_exists( 'bsc_metrics_activity_allowed' ) && bsc_metrics_activity_allowed() && ! bsc_funnel_is_internal();
}

function bsc_funnel_device(): string {
	return wp_is_mobile() ? 'mobile' : 'desktop';
}

/** Identificador del episodio que se guarda: nunca el valor de la cookie. */
function bsc_funnel_episode_key( string $raw ): string {
	return substr( hash_hmac( 'sha256', $raw, wp_salt( 'auth' ) ), 0, 20 );
}

function bsc_funnel_cookie_raw(): string {
	$raw = (string) ( $_COOKIE[ BSC_FUNNEL_COOKIE ] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Validated by pattern below.
	return preg_match( '/^[a-f0-9]{24}$/', $raw ) ? $raw : '';
}

function bsc_funnel_set_cookie( string $raw, int $ttl ): void {
	if ( ! headers_sent() ) {
		setcookie( BSC_FUNNEL_COOKIE, $raw, array( 'expires' => time() + $ttl, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
	}
	if ( $ttl > 0 ) {
		$_COOKIE[ BSC_FUNNEL_COOKIE ] = $raw;
	} else {
		unset( $_COOKIE[ BSC_FUNNEL_COOKIE ] );
	}
}

/** Episodio actual. Con $create abre uno nuevo y cuenta la sesión; sin él, devuelve '' si no existe. */
function bsc_funnel_current_episode( bool $create ): string {
	$raw = bsc_funnel_cookie_raw();
	if ( '' !== $raw ) {
		return bsc_funnel_episode_key( $raw );
	}
	if ( ! $create ) {
		return '';
	}
	$raw = bin2hex( random_bytes( 12 ) );
	bsc_funnel_set_cookie( $raw, BSC_FUNNEL_IDLE_SECONDS );
	$episode = bsc_funnel_episode_key( $raw );
	bsc_funnel_mark( $episode, 'session', '', bsc_funnel_device() );
	return $episode;
}

function bsc_funnel_event_id( string $episode, string $stage, string $ref = '' ): string {
	return substr( hash( 'sha256', $episode . '|' . $stage . '|' . $ref ), 0, 24 );
}

/** Entrada del episodio. No almacenar texto libre de la URL, ni siquiera como nombre de campaña. */
function bsc_funnel_entry(): string {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Match only known campaign links.
	$source   = isset( $_GET['utm_source'] ) ? sanitize_key( wp_unslash( $_GET['utm_source'] ) ) : '';
	$medium   = isset( $_GET['utm_medium'] ) ? sanitize_key( wp_unslash( $_GET['utm_medium'] ) ) : '';
	$campaign = isset( $_GET['utm_campaign'] ) && is_string( $_GET['utm_campaign'] ) ? wp_unslash( $_GET['utm_campaign'] ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	foreach ( bsc_campaign_channel_presets() as $preset ) {
		if ( $source !== $preset['source'] || $medium !== $preset['medium'] ) {
			continue;
		}
		if ( preg_match( '/^[a-z0-9-]{3,60}$/D', $campaign ) && ! bsc_campaign_sensitive_value( 'utm_campaign', $campaign ) ) {
			foreach ( bsc_campaign_links() as $link ) {
				if ( $source === ( $link['source'] ?? '' ) && $medium === ( $link['medium'] ?? '' ) && $campaign === ( $link['campaign'] ?? '' ) ) {
					return $preset['label'] . ' / ' . $campaign;
				}
			}
		}
		return $preset['label'] . ' / Sin campaña reconocida';
	}
	return 'Sin canal reconocido';
}

/** Suma un contador diario sin identificadores y poda según la retención de métricas. */
function bsc_funnel_count( string $stage, string $device, string $entry = 'Sin canal reconocido' ): void {
	$store  = get_option( BSC_FUNNEL_OPTION, array() );
	$store  = is_array( $store ) ? $store : array();
	$date   = current_time( 'Y-m-d' );
	$device = 'mobile' === $device ? 'mobile' : 'desktop';
	$store[ $date ][ $device ][ $stage ] = (int) ( $store[ $date ][ $device ][ $stage ] ?? 0 ) + 1;
	$store[ $date ]['entries'][ $entry ][ $stage ] = (int) ( $store[ $date ]['entries'][ $entry ][ $stage ] ?? 0 ) + 1;
	$cutoff = gmdate( 'Y-m-d', strtotime( '-' . bsc_metrics_retention_days() . ' days', strtotime( $date . ' 12:00:00 UTC' ) ) );
	foreach ( array_keys( $store ) as $day ) {
		if ( (string) $day < $cutoff ) {
			unset( $store[ $day ] );
		}
	}
	update_option( BSC_FUNNEL_OPTION, $store, false );
}

/** Cuenta una etapa una sola vez por event_id. Devuelve si fue nueva. */
function bsc_funnel_mark( string $episode, string $stage, string $ref, string $device, string $order_entry = '' ): bool {
	if ( '' === $episode || ! isset( bsc_funnel_stages()[ $stage ] ) ) {
		return false;
	}
	$id    = bsc_funnel_event_id( $episode, $stage, $ref );
	$key   = 'bsc_fn_' . $episode;
	$marks = get_transient( $key );
	$marks = is_array( $marks ) ? $marks : array();
	if ( isset( $marks[ $id ] ) ) {
		return false;
	}
	$marks['entry'] ??= 'session' === $stage ? bsc_funnel_entry() : ( $order_entry ?: 'Sin canal reconocido' );
	$marks[ $id ] = 1;
	set_transient( $key, $marks, BSC_FUNNEL_MARKS_SECONDS );
	bsc_funnel_count( $stage, $device, $marks['entry'] );
	return true;
}

/**
 * Etapa ligada a un pedido. El pedido recuerda sus marcas: un regreso tardío, con el episodio ya
 * vencido, no vuelve a contarse. Con $once_per_episode el error se cuenta una vez por episodio.
 */
function bsc_funnel_mark_order( WC_Order $order, string $stage, bool $once_per_episode = false ): bool {
	$episode = (string) $order->get_meta( '_bsc_funnel_ep', true );
	if ( '' === $episode ) {
		return false;
	}
	$done = (array) $order->get_meta( '_bsc_funnel_marks', true );
	if ( in_array( $stage, $done, true ) ) {
		return false;
	}
	$device = (string) $order->get_meta( '_bsc_funnel_device', true );
	$new    = bsc_funnel_mark( $episode, $stage, $once_per_episode ? '' : (string) $order->get_id(), $device, (string) $order->get_meta( '_bsc_funnel_entry', true ) );
	$done[] = $stage;
	$order->update_meta_data( '_bsc_funnel_marks', array_values( array_unique( $done ) ) );
	$order->save_meta_data();
	return $new;
}

/** Páginas de la tienda que abren o avanzan un episodio. */
function bsc_funnel_record_page(): void {
	if ( is_admin() || wp_doing_ajax() || ! class_exists( 'WooCommerce' ) || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) || ! bsc_funnel_can_record() ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared to a fixed method.
		return;
	}
	$device = bsc_funnel_device();

	if ( is_wc_endpoint_url( 'order-received' ) ) {
		bsc_funnel_record_return( $device );
		return;
	}
	// Páginas con llaves o datos personales no abren sesiones ni renuevan la cookie.
	if ( bsc_analytics_sensitive_request() || is_wc_endpoint_url( 'order-pay' ) ) {
		return;
	}
	$episode = bsc_funnel_current_episode( true );
	if ( '' === $episode ) {
		return;
	}
	bsc_funnel_set_cookie( bsc_funnel_cookie_raw(), BSC_FUNNEL_IDLE_SECONDS );

	if ( is_product() ) {
		bsc_funnel_mark( $episode, 'product', '', $device );
	} elseif ( is_cart() ) {
		bsc_funnel_mark( $episode, 'cart', '', $device );
	} elseif ( is_checkout() && WC()->cart && ! WC()->cart->is_empty() ) {
		bsc_funnel_mark( $episode, 'checkout', '', $device );
	}
}
add_action( 'wp', 'bsc_funnel_record_page', 32 );

/** Regreso de Wompi: cuenta si trae la llave del pedido y el pedido pertenece a un episodio con permiso. */
function bsc_funnel_record_return( string $device ): void {
	$order_id = absint( get_query_var( 'order-received' ) );
	$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Order key proves possession.
	$returned = isset( $_GET['bsc_wompi_return'] ) || isset( $_GET['bsc_wompi_transaction_id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Route marker only.
	$order    = $order_id > 0 && '' !== $key && $returned ? wc_get_order( $order_id ) : null;
	if ( ! $order instanceof WC_Order || ! hash_equals( $order->get_order_key(), $key ) ) {
		return;
	}
	// El estado de la URL no cuenta: solo que la persona volvió. La venta la acredita el servidor.
	bsc_funnel_mark_order( $order, 'wompi_return' );
	$episode = (string) $order->get_meta( '_bsc_funnel_ep', true );
	if ( '' !== $episode && '' !== bsc_funnel_cookie_raw() && bsc_funnel_episode_key( bsc_funnel_cookie_raw() ) === $episode ) {
		bsc_funnel_set_cookie( '', -DAY_IN_SECONDS );
	}
}

/** Una tarifa de envío se mostró en el checkout. */
function bsc_funnel_record_shipping_rate(): void {
	if ( ! bsc_funnel_can_record() ) {
		return;
	}
	bsc_funnel_mark( bsc_funnel_current_episode( false ), 'shipping_rate', '', bsc_funnel_device() );
}
add_action( 'woocommerce_after_shipping_rate', 'bsc_funnel_record_shipping_rate', 20 );

/** Error de validación antes de crear el pedido. */
function bsc_funnel_record_validation_error( $data, $errors ): void {
	if ( ! $errors instanceof WP_Error || ! $errors->has_errors() || ! bsc_funnel_can_record() ) {
		return;
	}
	bsc_funnel_mark( bsc_funnel_current_episode( false ), 'error', '', bsc_funnel_device() );
}
add_action( 'woocommerce_after_checkout_validation', 'bsc_funnel_record_validation_error', 20, 2 );

/** Pedido creado con Wompi: liga el episodio al pedido y cuenta el intento de pago. */
function bsc_funnel_order_created( $order_or_id ): void {
	$order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( absint( $order_or_id ) );
	if ( ! $order instanceof WC_Order || ! bsc_is_wompi_gateway_id( $order->get_payment_method() ) || ! bsc_funnel_can_record() ) {
		return;
	}
	$episode = bsc_funnel_current_episode( true );
	if ( '' === $episode ) {
		return;
	}
	$order->update_meta_data( '_bsc_funnel_ep', $episode );
	$order->update_meta_data( '_bsc_funnel_device', bsc_funnel_device() );
	$marks = get_transient( 'bsc_fn_' . $episode );
	$order->update_meta_data( '_bsc_funnel_entry', $marks['entry'] ?? 'Sin canal reconocido' );
	$order->save_meta_data();
	bsc_funnel_mark_order( $order, 'payment_attempt' );
}
add_action( 'woocommerce_checkout_order_processed', 'bsc_funnel_order_created', 30 );
add_action( 'woocommerce_store_api_checkout_order_processed', 'bsc_funnel_order_created', 30 );

/** Pago de Wompi no aprobado. */
function bsc_funnel_order_failed( $order_id, $order = null ): void {
	$order = $order instanceof WC_Order ? $order : wc_get_order( absint( $order_id ) );
	if ( $order instanceof WC_Order ) {
		bsc_funnel_mark_order( $order, 'error', true );
	}
}
add_action( 'woocommerce_order_status_failed', 'bsc_funnel_order_failed', 20, 2 );

/** Solo un pago aprobado por Wompi y acreditado en WooCommerce cuenta como venta. */
function bsc_funnel_payment_verified( $order_id ): void {
	$order = wc_get_order( absint( $order_id ) );
	if ( $order instanceof WC_Order && bsc_analytics_order_is_paid( $order ) ) {
		bsc_funnel_mark_order( $order, 'approved' );
	}
}
add_action( 'bsc_wompi_payment_verified', 'bsc_funnel_payment_verified', 95 );

/**
 * Cifras del periodo. $paid_web son los pagos web acreditados por WooCommerce en las mismas fechas.
 *
 * @return array{rows:array,coverage:float,paid_web:int,linked:int}
 */
function bsc_funnel_report( string $start, string $end, int $paid_web ): array {
	$store  = get_option( BSC_FUNNEL_OPTION, array() );
	$totals = array();
	$entries = array();
	foreach ( bsc_funnel_stages() as $stage => $meta ) {
		$totals[ $stage ] = array( 'all' => 0, 'mobile' => 0, 'desktop' => 0 );
	}
	foreach ( is_array( $store ) ? $store : array() as $day => $devices ) {
		if ( (string) $day < $start || (string) $day > $end || ! is_array( $devices ) ) {
			continue;
		}
		foreach ( (array) ( $devices['entries'] ?? array() ) as $entry => $stages ) {
			foreach ( (array) $stages as $stage => $count ) {
				$entries[ $entry ][ $stage ] = ( $entries[ $entry ][ $stage ] ?? 0 ) + (int) $count;
			}
		}
		foreach ( array( 'mobile', 'desktop' ) as $device ) {
			foreach ( (array) ( $devices[ $device ] ?? array() ) as $stage => $count ) {
				if ( isset( $totals[ $stage ] ) ) {
					$totals[ $stage ][ $device ] += (int) $count;
					$totals[ $stage ]['all']     += (int) $count;
				}
			}
		}
	}
	$rows = array();
	foreach ( bsc_funnel_stages() as $stage => $meta ) {
		$prev   = $meta[2];
		$count  = $totals[ $stage ]['all'];
		$before = '' !== $prev ? $totals[ $prev ]['all'] : 0;
		$rows[ $stage ] = array(
			'label'    => $meta[0],
			'source'   => $meta[1],
			'prev'     => $prev,
			'count'    => $count,
			'mobile'   => $totals[ $stage ]['mobile'],
			'desktop'  => $totals[ $stage ]['desktop'],
			'dropped'  => '' !== $prev ? max( 0, $before - $count ) : 0,
			'step_pct' => '' !== $prev ? bsc_metrics_rate( (float) $count, (float) $before ) : null,
			'total_pct' => 'session' !== $stage && 'error' !== $stage ? bsc_metrics_rate( (float) $count, (float) $totals['session']['all'] ) : null,
		);
	}
	$linked = $totals['approved']['all'];
	ksort( $entries );
	return array(
		'entries'  => $entries,
		'rows'     => $rows,
		'linked'   => $linked,
		'paid_web' => $paid_web,
		'coverage' => $paid_web > 0 ? min( 100.0, bsc_metrics_rate( (float) $linked, (float) $paid_web ) ) : 0.0,
	);
}

function bsc_funnel_get_date( $value, string $default ): string {
	$value = is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	$date  = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
	return $date && $date->format( 'Y-m-d' ) === $value ? $value : $default;
}

/** Pestaña de Informes: embudo por etapa con rango de fechas. */
function bsc_reports_tab_embudo(): void {
	$today = current_time( 'Y-m-d' );
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only report filters.
	$start = bsc_funnel_get_date( $_GET['funnel_start'] ?? '', gmdate( 'Y-m-d', strtotime( $today . ' -6 days' ) ) );
	$end   = bsc_funnel_get_date( $_GET['funnel_end'] ?? '', $today );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	if ( $start > $end ) {
		list( $start, $end ) = array( $end, $start );
	}
	$paid_web = 0;
	if ( function_exists( 'bsc_metrics_period_sales' ) ) {
		$paid_web = (int) bsc_metrics_period_sales( $start, $end )['checkout_orders'];
	}
	$report = bsc_funnel_report( $start, $end, $paid_web );

	echo '<h2>Embudo de compra por etapa</h2>';
	echo '<p>Solo cuentan visitas con permiso de analítica, sin el equipo, bots ni vistas previas. Cada etapa se cuenta una vez por sesión, aunque se recargue o se abra en varias pestañas. Una venta es un pago aprobado por Wompi y acreditado en WooCommerce. No se guardan datos personales.</p>';
	echo '<form method="get"><input type="hidden" name="page" value="bsc-reports"><input type="hidden" name="tab" value="embudo">';
	printf( '<label>Desde <input type="date" name="funnel_start" value="%s"></label> ', esc_attr( $start ) );
	printf( '<label>Hasta <input type="date" name="funnel_end" value="%s"></label> ', esc_attr( $end ) );
	echo '<button class="button" type="submit">Aplicar</button></form>';

	echo '<table class="widefat striped"><thead><tr><th>Etapa</th><th>Fuente de la señal</th><th>Sesiones</th><th>Móvil</th><th>Computador</th><th>Salieron</th><th>Del paso anterior</th><th>De las sesiones</th></tr></thead><tbody>';
	foreach ( $report['rows'] as $row ) {
		printf(
			'<tr><td>%s</td><td>%s</td><td>%d</td><td>%d</td><td>%d</td><td>%s</td><td>%s</td><td>%s</td></tr>',
			esc_html( $row['label'] ),
			esc_html( $row['source'] ),
			(int) $row['count'],
			(int) $row['mobile'],
			(int) $row['desktop'],
			'' !== $row['prev'] ? (int) $row['dropped'] : '—',
			null === $row['step_pct'] ? '—' : esc_html( number_format_i18n( $row['step_pct'], 1 ) ) . ' %',
			null === $row['total_pct'] ? '—' : esc_html( number_format_i18n( $row['total_pct'], 1 ) ) . ' %'
		);
	}
	echo '</tbody></table>';
	if ( $report['entries'] ) {
		echo '<h3>Canal y campaña de entrada</h3><p>Se conserva el primer enlace reconocido de cada sesión con permiso. Solo hay desglose desde la incorporación de esta medición. Los pagos se cuentan el día de su aprobación.</p>';
		echo '<div class="bsc-admin-table-wrap"><table class="widefat striped"><thead><tr><th>Canal / campaña</th>';
		foreach ( $report['rows'] as $row ) {
			echo '<th>' . esc_html( $row['label'] ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $report['entries'] as $entry => $counts ) {
			echo '<tr><th scope="row">' . esc_html( $entry ) . '</th>';
			foreach ( array_keys( $report['rows'] ) as $stage ) {
				echo '<td>' . (int) ( $counts[ $stage ] ?? 0 ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}
	printf(
		'<p>Pagos web acreditados por WooCommerce en el periodo: <strong>%d</strong>. Ligados a una sesión con permiso: <strong>%d</strong>. Cobertura de enlace: <strong>%s %%</strong>. El resto compró sin permiso de analítica, desde otro dispositivo o antes de activar esta medición, y no entra al embudo por etapa.</p>',
		(int) $report['paid_web'],
		(int) $report['linked'],
		esc_html( number_format_i18n( $report['coverage'], 1 ) )
	);
	echo '<p>Los pedidos por WhatsApp y los talleres no pasan por este embudo. Los errores son una rama aparte y no restan de la cadena. «Salieron» compara con la etapa anterior y puede ser cero cuando alguien entra directo a la bolsa o al checkout.</p>';
}
