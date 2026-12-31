<?php
/**
 * CAP-05: captación por pieza (fuente, medio, campaña y contenido) hasta la venta neta.
 *
 * - Sesiones: llegadas con permiso de analítica que traen la UTM de una pieza, una vez por
 *   episodio del embudo (`bsc_ep`). Solo contadores por día, pieza y dispositivo. Apagado por
 *   defecto (`bsc_acquisition_sessions_enabled`). Sin interruptor el informe dice «sin dato».
 * - Ventas: pagos acreditados (bsc_analytics_order_is_paid) con la atribución que WooCommerce
 *   guardó con permiso. Neto de devoluciones.
 * - Nueva compradora: primer pago acreditado con la misma cuenta o el mismo correo. Sin cuenta ni
 *   correo cuenta como «sin dato», nunca como nueva.
 * - Margen bruto de mercancía: ventas de línea sin IVA, menos devoluciones, menos costo. Si falta
 *   un costo el margen de la pieza queda «sin dato», nunca cero.
 * - Conversaciones: no hay una señal propia que ligue un chat con una pieza web. Se informan
 *   «sin dato» salvo que otro módulo las aporte por el filtro `bsc_acquisition_conversations`.
 *
 * Ninguna cifra contiene datos personales: solo códigos de campaña y totales.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

const BSC_ACQUISITION_OPTION      = 'bsc_acquisition_days';
const BSC_ACQUISITION_SWITCH      = 'bsc_acquisition_sessions_enabled';
const BSC_ACQUISITION_MIN_SESSIONS = 30;
const BSC_ACQUISITION_MIN_ORDERS   = 5;
const BSC_ACQUISITION_UNREGISTERED = '~';
const BSC_ACQUISITION_NONE         = '-';

function bsc_acquisition_sessions_enabled(): bool {
	return 1 === (int) get_option( BSC_ACQUISITION_SWITCH, 0 );
}

/** Un código UTM admitido: minúsculas, sin rutas, correos ni teléfonos. '' si no sirve. */
function bsc_acquisition_code( $value, string $key ): string {
	if ( ! is_string( $value ) ) {
		return '';
	}
	$value = strtolower( trim( rawurldecode( $value ) ) );
	if ( ! preg_match( '/^[a-z0-9._-]{1,60}$/D', $value ) ) {
		return '';
	}
	return function_exists( 'bsc_campaign_sensitive_value' ) && bsc_campaign_sensitive_value( $key, $value ) ? '' : $value;
}

/**
 * Pieza de una lista de parámetros UTM. Exige fuente y campaña.
 *
 * @param array<string,mixed> $utm Claves source, medium, campaign y content (con o sin prefijo utm_).
 * @return string Clave «fuente|medio|campaña|contenido» o '' si no hay pieza.
 */
function bsc_acquisition_piece_key( array $utm ): string {
	$parts = array();
	foreach ( array( 'source', 'medium', 'campaign', 'content' ) as $name ) {
		$raw            = $utm[ $name ] ?? $utm[ 'utm_' . $name ] ?? '';
		$parts[ $name ] = bsc_acquisition_code( $raw, 'utm_' . $name );
	}
	if ( '' === $parts['source'] || '' === $parts['campaign'] ) {
		return '';
	}
	return implode( '|', $parts );
}

/** @return array<string,array<string,mixed>> Enlaces de campaña registrados, por clave de pieza. */
function bsc_acquisition_registered_pieces(): array {
	$pieces = array();
	foreach ( function_exists( 'bsc_campaign_links' ) ? bsc_campaign_links() : array() as $link ) {
		$key = bsc_acquisition_piece_key( $link );
		if ( '' !== $key && ! isset( $pieces[ $key ] ) ) {
			$pieces[ $key ] = $link;
		}
	}
	return $pieces;
}

/** Pieza registrada, la marca de «no registrada» o '' sin campaña. Limita el tamaño del contador. */
function bsc_acquisition_bucket( string $key, array $registered ): string {
	if ( '' === $key ) {
		return '';
	}
	return isset( $registered[ $key ] ) ? $key : BSC_ACQUISITION_UNREGISTERED;
}

/** Suma una sesión al contador diario y poda según la retención de métricas. */
function bsc_acquisition_count_session( string $bucket, string $device ): void {
	$store  = get_option( BSC_ACQUISITION_OPTION, array() );
	$store  = is_array( $store ) ? $store : array();
	$date   = current_time( 'Y-m-d' );
	$device = 'mobile' === $device ? 'mobile' : 'desktop';
	$store[ $date ][ $bucket ][ $device ] = (int) ( $store[ $date ][ $bucket ][ $device ] ?? 0 ) + 1;
	$days   = function_exists( 'bsc_metrics_retention_days' ) ? bsc_metrics_retention_days() : 120;
	$cutoff = gmdate( 'Y-m-d', strtotime( '-' . $days . ' days', strtotime( $date . ' 12:00:00 UTC' ) ) );
	foreach ( array_keys( $store ) as $day ) {
		if ( (string) $day < $cutoff ) {
			unset( $store[ $day ] );
		}
	}
	update_option( BSC_ACQUISITION_OPTION, $store, false );
}

/**
 * Llegada con UTM. Corre después del embudo, que ya abrió el episodio con permiso.
 * Una pieza cuenta una vez por episodio aunque se recargue o se abra en varias pestañas.
 */
function bsc_acquisition_record_landing(): bool {
	if ( ! bsc_acquisition_sessions_enabled() || is_admin() || wp_doing_ajax()
		|| 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared to a fixed method.
		|| ! function_exists( 'bsc_funnel_can_record' ) || ! bsc_funnel_can_record()
		|| ( function_exists( 'bsc_analytics_sensitive_request' ) && bsc_analytics_sensitive_request() ) ) {
		return false;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Campaign tags are read, validated and only counted.
	$bucket = bsc_acquisition_bucket( bsc_acquisition_piece_key( wp_unslash( $_GET ) ), bsc_acquisition_registered_pieces() );
	$episode = '' !== $bucket ? bsc_funnel_current_episode( false ) : '';
	if ( '' === $episode ) {
		return false;
	}
	$mark  = 'bsc_acq_' . $episode;
	$seen  = get_transient( $mark );
	$seen  = is_array( $seen ) ? $seen : array();
	$id    = substr( hash( 'sha256', $bucket ), 0, 16 );
	if ( isset( $seen[ $id ] ) || count( $seen ) >= 20 ) {
		return false;
	}
	$seen[ $id ] = 1;
	set_transient( $mark, $seen, BSC_FUNNEL_MARKS_SECONDS );
	bsc_acquisition_count_session( $bucket, bsc_funnel_device() );
	return true;
}
add_action( 'wp', 'bsc_acquisition_record_landing', 33 );

/** Identidad seudónima para separar nuevas y recurrentes. '' cuando no hay cuenta ni correo. */
function bsc_acquisition_buyer_identity( WC_Order $order ): string {
	$user = (int) $order->get_customer_id();
	if ( $user > 0 ) {
		return 'u' . $user;
	}
	$email = strtolower( trim( (string) $order->get_billing_email() ) );
	return '' !== $email && is_email( $email ) ? 'e' . substr( hash_hmac( 'sha256', $email, wp_salt( 'auth' ) ), 0, 20 ) : '';
}

/** true si es el primer pago acreditado de esa cuenta o correo, null si no se puede saber. */
function bsc_acquisition_is_first_purchase( WC_Order $order ): ?bool {
	$paid = $order->get_date_paid();
	if ( ! $paid || '' === bsc_acquisition_buyer_identity( $order ) ) {
		return null;
	}
	$base = array(
		'type'    => 'shop_order',
		'limit'   => 20,
		'exclude' => array( $order->get_id() ),
		'date_paid' => '<' . $paid->getTimestamp(),
	);
	$queries = array();
	if ( $order->get_customer_id() > 0 ) {
		$queries[] = $base + array( 'customer_id' => (int) $order->get_customer_id() );
	}
	$email = strtolower( trim( (string) $order->get_billing_email() ) );
	if ( '' !== $email && is_email( $email ) ) {
		$queries[] = $base + array( 'billing_email' => $email );
	}
	foreach ( $queries as $args ) {
		foreach ( wc_get_orders( $args ) as $previous ) {
			if ( $previous instanceof WC_Order && bsc_analytics_order_is_paid( $previous ) ) {
				return false;
			}
		}
	}
	return true;
}

/**
 * Costo unitario conocido de una línea en centésimas de COP, o null.
 * Primero el registro fechado de Análisis comercial; después el costo nativo de WooCommerce.
 */
function bsc_acquisition_line_cost( WC_Order_Item_Product $line, string $date, array $book ): ?int {
	$qty = (int) $line->get_quantity();
	if ( $qty <= 0 ) {
		return null;
	}
	if ( $book && class_exists( 'BSC_Business_Economics' ) && class_exists( 'BSC_Business_Ledger' ) ) {
		$ref   = BSC_Business_Economics::reference( (int) $line->get_product_id(), sanitize_key( (string) $line->get_meta( '_bsc_product_variant_key' ) ), (int) $line->get_variation_id() );
		$known = BSC_Business_Ledger::at( $book['cost'][ $ref ] ?? array(), $date );
		if ( isset( $known['cost'] ) ) {
			return (int) $known['cost'] * $qty;
		}
	}
	if ( 'yes' === get_option( 'woocommerce_feature_cost_of_goods_sold_enabled' ) && method_exists( $line, 'get_cogs_value' ) ) {
		$cost = (float) $line->get_cogs_value();
		if ( $cost > 0 ) {
			return (int) round( $cost * 100 );
		}
	}
	$filtered = apply_filters( 'bsc_acquisition_line_cost', null, $line, $date );
	return is_int( $filtered ) && $filtered >= 0 ? $filtered : null;
}

/** Costos fechados de Análisis comercial, si el módulo y su tabla existen. Nunca lanza. */
function bsc_acquisition_cost_book( string $from ): array {
	if ( ! function_exists( 'bsc_business_load' ) ) {
		return array();
	}
	try {
		bsc_business_load();
		return class_exists( 'BSC_Business_Ledger' ) ? BSC_Business_Ledger::load( $from ) : array();
	} catch ( Throwable $error ) {
		return array();
	}
}

/** Margen bruto de mercancía del pedido en COP, o null si falta algún costo. */
function bsc_acquisition_order_margin( WC_Order $order, array $book ): ?float {
	$date  = $order->get_date_paid() ? $order->get_date_paid()->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
	$sales = 0;
	$cost  = 0;
	$lines = 0;
	foreach ( $order->get_items() as $line ) {
		if ( ! $line instanceof WC_Order_Item_Product ) {
			continue;
		}
		++$lines;
		$known = bsc_acquisition_line_cost( $line, $date, $book );
		if ( null === $known ) {
			return null;
		}
		$sales += (int) round( (float) $line->get_total() * 100 );
		$cost  += $known;
	}
	if ( 0 === $lines ) {
		return null;
	}
	$refunded = (int) round( ( (float) $order->get_total_refunded() - (float) $order->get_total_tax_refunded() - (float) $order->get_total_shipping_refunded() ) * 100 );
	return ( $sales - max( 0, $refunded ) - $cost ) / 100;
}

/** Estado del destino de una pieza registrada: ok, retirar (agotado o sin oferta) o desconocido. */
function bsc_acquisition_destination_state( array $link ): string {
	$url = strtok( (string) ( $link['url'] ?? '' ), '?#' );
	if ( '' === (string) $url ) {
		return 'unknown';
	}
	$post_id = url_to_postid( $url );
	if ( $post_id > 0 && 'product' === get_post_type( $post_id ) ) {
		return function_exists( 'bsc_campaign_product_is_available' ) && bsc_campaign_product_is_available( $post_id ) ? 'ok' : 'retire';
	}
	$base = function_exists( 'wc_get_permalink_structure' ) ? trim( (string) wc_get_permalink_structure()['category_rewrite_slug'], '/' ) : 'product-category';
	$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
	if ( '' !== $base && str_starts_with( $path . '/', $base . '/' ) ) {
		$slug = basename( $path );
		$term = get_term_by( 'slug', $slug, 'product_cat' );
		if ( ! $term instanceof WP_Term ) {
			return 'retire';
		}
		return ! function_exists( 'bsc_catalog_term_has_sellable_products' ) || bsc_catalog_term_has_sellable_products( $term->term_id ) ? 'ok' : 'retire';
	}
	return 'ok';
}

function bsc_acquisition_empty_row( string $key, string $label, array $link = array() ): array {
	$parts = '' !== $key && str_contains( $key, '|' ) ? explode( '|', $key ) : array( '', '', '', '' );
	return array(
		'key'           => $key,
		'label'         => $label,
		'source'        => $parts[0],
		'medium'        => $parts[1],
		'campaign'      => $parts[2],
		'content'       => $parts[3],
		'destination'   => (string) ( $link['destination'] ?? '' ),
		'state'         => $link ? bsc_acquisition_destination_state( $link ) : '',
		'sessions'      => null,
		'mobile'        => null,
		'orders'        => 0,
		'net'           => 0.0,
		'new_buyers'    => 0,
		'returning'     => 0,
		'unknown_buyer' => 0,
		'margin'        => 0.0,
		'margin_missing' => 0,
		'conversations' => null,
		'conversion'    => null,
		'per_session'   => null,
	);
}

/**
 * Informe agregado por pieza en el periodo (fechas del sitio, ambos extremos incluidos).
 *
 * @return array{rows:array<string,array>,paid:int,with_piece:int,sessions_enabled:bool,min_sessions:int,min_orders:int,truncated:bool}
 */
function bsc_acquisition_report( string $start, string $end ): array {
	$registered = bsc_acquisition_registered_pieces();
	$rows       = array();
	foreach ( $registered as $key => $link ) {
		$label        = $link['campaign'] . ( '' !== (string) ( $link['content'] ?? '' ) ? ' · ' . $link['content'] : '' );
		$rows[ $key ] = bsc_acquisition_empty_row( $key, $label, $link );
	}
	$rows[ BSC_ACQUISITION_UNREGISTERED ] = bsc_acquisition_empty_row( BSC_ACQUISITION_UNREGISTERED, 'Campaña sin enlace registrado' );
	$rows[ BSC_ACQUISITION_NONE ]         = bsc_acquisition_empty_row( BSC_ACQUISITION_NONE, 'Sin campaña (directo, orgánico o sin permiso)' );

	// Sesiones: solo con la medición activa. Si empezó dentro del periodo, el total es parcial.
	$enabled = bsc_acquisition_sessions_enabled();
	$since   = (string) get_option( 'bsc_acquisition_sessions_since', '' );
	$store   = get_option( BSC_ACQUISITION_OPTION, array() );
	if ( $enabled ) {
		foreach ( $rows as $key => $row ) {
			if ( BSC_ACQUISITION_NONE !== $key ) {
				$rows[ $key ]['sessions'] = 0;
				$rows[ $key ]['mobile']   = 0;
			}
		}
		foreach ( is_array( $store ) ? $store : array() as $day => $buckets ) {
			if ( (string) $day < $start || (string) $day > $end || ! is_array( $buckets ) ) {
				continue;
			}
			foreach ( $buckets as $bucket => $devices ) {
				$bucket = isset( $rows[ $bucket ] ) ? $bucket : BSC_ACQUISITION_UNREGISTERED;
				$rows[ $bucket ]['mobile']   += (int) ( $devices['mobile'] ?? 0 );
				$rows[ $bucket ]['sessions'] += (int) ( $devices['mobile'] ?? 0 ) + (int) ( $devices['desktop'] ?? 0 );
			}
		}
	}

	$paid       = 0;
	$with_piece = 0;
	$truncated  = false;
	if ( function_exists( 'wc_get_orders' ) && function_exists( 'bsc_analytics_order_is_paid' ) ) {
		$book     = bsc_acquisition_cost_book( $start );
		$from     = new DateTimeImmutable( $start . ' 00:00:00', wp_timezone() );
		$to       = new DateTimeImmutable( $end . ' 23:59:59', wp_timezone() );
		$currency = get_woocommerce_currency();
		$limit    = (int) apply_filters( 'bsc_acquisition_order_limit', 3000 );
		$orders   = wc_get_orders( array(
			'type'      => 'shop_order',
			'limit'     => $limit + 1,
			'orderby'   => 'ID',
			'order'     => 'ASC',
			'date_paid' => $from->getTimestamp() . '...' . $to->getTimestamp(),
		) );
		if ( count( $orders ) > $limit ) {
			$truncated = true;
			$orders    = array_slice( $orders, 0, $limit );
		}
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order || ! bsc_analytics_order_is_paid( $order ) || $currency !== $order->get_currency() ) {
				continue;
			}
			++$paid;
			$meta = static function ( string $name ) use ( $order ): string {
				$value = $order->get_meta( '_wc_order_attribution_utm_' . $name, true );
				return is_string( $value ) ? $value : '';
			};
			$key    = bsc_acquisition_piece_key( array( 'source' => $meta( 'source' ), 'medium' => $meta( 'medium' ), 'campaign' => $meta( 'campaign' ), 'content' => $meta( 'content' ) ) );
			$bucket = '' === $key ? BSC_ACQUISITION_NONE : bsc_acquisition_bucket( $key, $registered );
			if ( BSC_ACQUISITION_NONE !== $bucket ) {
				++$with_piece;
			}
			$row = &$rows[ $bucket ];
			++$row['orders'];
			$row['net'] += max( 0.0, (float) $order->get_total() - (float) $order->get_total_refunded() );
			$first = bsc_acquisition_is_first_purchase( $order );
			if ( null === $first ) {
				++$row['unknown_buyer'];
			} elseif ( $first ) {
				++$row['new_buyers'];
			} else {
				++$row['returning'];
			}
			$margin = bsc_acquisition_order_margin( $order, $book );
			if ( null === $margin ) {
				++$row['margin_missing'];
			} else {
				$row['margin'] += $margin;
			}
			unset( $row );
		}
	}

	$conversations = apply_filters( 'bsc_acquisition_conversations', array(), $start, $end );
	foreach ( $rows as $key => &$row ) {
		if ( is_array( $conversations ) && isset( $conversations[ $key ] ) && is_int( $conversations[ $key ] ) ) {
			$row['conversations'] = max( 0, $conversations[ $key ] );
		}
		if ( $row['margin_missing'] > 0 || 0 === $row['orders'] ) {
			$row['margin'] = null;
		}
		// Muestra mínima: sin suficientes sesiones no hay tasa ni ingreso por sesión.
		if ( null !== $row['sessions'] && $row['sessions'] >= BSC_ACQUISITION_MIN_SESSIONS ) {
			$row['conversion']  = round( 100 * $row['orders'] / $row['sessions'], 1 );
			$row['per_session'] = round( $row['net'] / $row['sessions'], 2 );
		}
	}
	unset( $row );

	return array(
		'rows'             => $rows,
		'paid'             => $paid,
		'with_piece'       => $with_piece,
		'sessions_enabled' => $enabled,
		'sessions_partial' => $enabled && '' !== $since && $since > $start ? $since : '',
		'min_sessions'     => BSC_ACQUISITION_MIN_SESSIONS,
		'min_orders'       => BSC_ACQUISITION_MIN_ORDERS,
		'truncated'        => $truncated,
	);
}

/** Lo que puede ver quien abre Informes. El margen exige el permiso financiero. */
function bsc_acquisition_can_see_margin(): bool {
	return function_exists( 'bsc_dashboard_user_can_view_financials' ) ? bsc_dashboard_user_can_view_financials() : current_user_can( 'manage_options' );
}

/** @return array<int,array<int,string|int|float>> Filas del CSV, sin datos personales. */
function bsc_acquisition_csv_rows( array $report, bool $margin ): array {
	$out   = array();
	$out[] = array_merge(
		array( 'pieza', 'fuente', 'medio', 'campana', 'contenido', 'destino', 'estado_destino', 'sesiones', 'conversaciones', 'pedidos_pagados', 'nuevas', 'recurrentes', 'sin_dato_compradora', 'venta_neta_cop', 'conversion_pct', 'venta_por_sesion_cop' ),
		$margin ? array( 'margen_bruto_cop', 'pedidos_sin_costo' ) : array()
	);
	foreach ( $report['rows'] as $row ) {
		$out[] = array_merge(
			array(
				$row['label'], $row['source'], $row['medium'], $row['campaign'], $row['content'], $row['destination'], $row['state'],
				null === $row['sessions'] ? 'sin dato' : $row['sessions'],
				null === $row['conversations'] ? 'sin dato' : $row['conversations'],
				$row['orders'], $row['new_buyers'], $row['returning'], $row['unknown_buyer'], round( $row['net'], 2 ),
				null === $row['conversion'] ? 'muestra insuficiente' : $row['conversion'],
				null === $row['per_session'] ? 'muestra insuficiente' : $row['per_session'],
			),
			$margin ? array( null === $row['margin'] ? 'sin dato' : round( $row['margin'], 2 ), $row['margin_missing'] ) : array()
		);
	}
	return $out;
}

/** Interruptor y CSV desde la pestaña. */
function bsc_acquisition_handle_admin(): void {
	// phpcs:disable WordPress.Security.NonceVerification -- Checked below before any change or export.
	if ( 'bsc-reports' !== sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) || 'captacion' !== sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) ) ) {
		return;
	}
	if ( ! function_exists( 'bsc_current_user_has_bsc_page_access' ) || ! bsc_current_user_has_bsc_page_access( 'bsc-reports' ) ) {
		return;
	}
	if ( isset( $_POST['bsc_acquisition_switch'] ) && check_admin_referer( 'bsc_acquisition_switch' ) && current_user_can( 'manage_woocommerce' ) ) {
		$on = '1' === sanitize_key( wp_unslash( $_POST['bsc_acquisition_switch'] ) );
		if ( $on && ! bsc_acquisition_sessions_enabled() ) {
			update_option( 'bsc_acquisition_sessions_since', current_time( 'Y-m-d' ), false );
		} elseif ( ! $on ) {
			delete_option( 'bsc_acquisition_sessions_since' );
		}
		update_option( BSC_ACQUISITION_SWITCH, $on ? 1 : 0, false );
		wp_safe_redirect( add_query_arg( array( 'page' => 'bsc-reports', 'tab' => 'captacion' ), admin_url( 'admin.php' ) ) );
		exit;
	}
	if ( isset( $_GET['bsc_acquisition_csv'] ) && check_admin_referer( 'bsc_acquisition_csv' ) ) {
		$today = current_time( 'Y-m-d' );
		$start = bsc_funnel_get_date( $_GET['acq_start'] ?? '', gmdate( 'Y-m-d', strtotime( $today . ' -27 days' ) ) );
		$end   = bsc_funnel_get_date( $_GET['acq_end'] ?? '', $today );
		if ( $start > $end ) {
			list( $start, $end ) = array( $end, $start );
		}
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="bsc-captacion-' . sanitize_file_name( $start . '-' . $end ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		foreach ( bsc_acquisition_csv_rows( bsc_acquisition_report( $start, $end ), bsc_acquisition_can_see_margin() ) as $line ) {
			fputcsv( $out, function_exists( 'bsc_csv_safe_row' ) ? bsc_csv_safe_row( $line ) : $line, ';', '"', '' );
		}
		fclose( $out );
		exit;
	}
	// phpcs:enable WordPress.Security.NonceVerification
}
add_action( 'admin_init', 'bsc_acquisition_handle_admin' );

function bsc_acquisition_money( ?float $value ): string {
	return null === $value ? 'sin dato' : '$' . number_format_i18n( $value, 0 );
}

/** Pestaña de Informes: captación por pieza. */
function bsc_reports_tab_captacion(): void {
	$today = current_time( 'Y-m-d' );
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only report filters.
	$start = bsc_funnel_get_date( $_GET['acq_start'] ?? '', gmdate( 'Y-m-d', strtotime( $today . ' -27 days' ) ) );
	$end   = bsc_funnel_get_date( $_GET['acq_end'] ?? '', $today );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	if ( $start > $end ) {
		list( $start, $end ) = array( $end, $start );
	}
	$report = bsc_acquisition_report( $start, $end );
	$margin = bsc_acquisition_can_see_margin();

	echo '<h2>Captación por pieza</h2>';
	echo '<p>Cada pieza es una combinación de fuente, medio, campaña y contenido creada en Enlaces de campaña. Las ventas son pagos acreditados con la atribución que WooCommerce guardó con permiso, netos de devoluciones. Nueva compradora es el primer pago acreditado con esa cuenta o ese correo. Sin cuenta ni correo figura como «sin dato». No se muestran datos personales.</p>';
	echo '<form method="get"><input type="hidden" name="page" value="bsc-reports"><input type="hidden" name="tab" value="captacion">';
	printf( '<label>Desde <input type="date" name="acq_start" value="%s"></label> ', esc_attr( $start ) );
	printf( '<label>Hasta <input type="date" name="acq_end" value="%s"></label> ', esc_attr( $end ) );
	echo '<button class="button" type="submit">Aplicar</button> ';
	$csv = wp_nonce_url( add_query_arg( array( 'page' => 'bsc-reports', 'tab' => 'captacion', 'acq_start' => $start, 'acq_end' => $end, 'bsc_acquisition_csv' => 1 ), admin_url( 'admin.php' ) ), 'bsc_acquisition_csv' );
	printf( '<a class="button" href="%s">Descargar CSV agregado</a></form>', esc_url( $csv ) );

	echo '<table class="widefat striped"><thead><tr><th>Pieza</th><th>Fuente / medio</th><th>Destino</th><th>Sesiones</th><th>Conversaciones</th><th>Pedidos pagados</th><th>Nuevas</th><th>Recurrentes</th><th>Sin dato</th><th>Venta neta</th><th>Pedidos por sesión</th><th>Venta por sesión</th>';
	echo $margin ? '<th>Margen bruto</th>' : '';
	echo '</tr></thead><tbody>';
	foreach ( $report['rows'] as $row ) {
		$state = 'retire' === $row['state'] ? ' <strong>Retirar: el destino no tiene oferta disponible</strong>' : '';
		printf(
			'<tr><td>%s</td><td>%s</td><td>%s%s</td><td>%s</td><td>%s</td><td>%d</td><td>%d</td><td>%d</td><td>%d</td><td>%s</td><td>%s</td><td>%s</td>',
			esc_html( $row['label'] ),
			esc_html( '' !== $row['source'] ? $row['source'] . ' / ' . $row['medium'] : '—' ),
			esc_html( '' !== $row['destination'] ? $row['destination'] : '—' ),
			wp_kses( $state, array( 'strong' => array() ) ),
			null === $row['sessions'] ? 'sin dato' : (int) $row['sessions'],
			null === $row['conversations'] ? 'sin dato' : (int) $row['conversations'],
			(int) $row['orders'],
			(int) $row['new_buyers'],
			(int) $row['returning'],
			(int) $row['unknown_buyer'],
			esc_html( bsc_acquisition_money( $row['net'] ) ),
			null === $row['conversion'] ? 'muestra insuficiente' : esc_html( number_format_i18n( $row['conversion'], 1 ) ) . ' %',
			null === $row['per_session'] ? 'muestra insuficiente' : esc_html( bsc_acquisition_money( $row['per_session'] ) )
		);
		if ( $margin ) {
			$missing = $row['margin_missing'] ? sprintf( ' (%d sin costo)', (int) $row['margin_missing'] ) : '';
			echo '<td>' . esc_html( bsc_acquisition_money( $row['margin'] ) . $missing ) . '</td>';
		}
		echo '</tr>';
	}
	echo '</tbody></table>';

	printf(
		'<p>Pagos acreditados en el periodo: <strong>%d</strong>. Con campaña: <strong>%d</strong>. Las tasas por sesión aparecen desde %d sesiones de la pieza. Con menos de %d pedidos no compares piezas entre sí.%s</p>',
		(int) $report['paid'],
		(int) $report['with_piece'],
		(int) $report['min_sessions'],
		(int) $report['min_orders'],
		$report['truncated'] ? ' <strong>El periodo supera el límite de pedidos que se leen de una vez; acórtalo.</strong>' : ''
	);
	echo '<p>Conversaciones: no hay una señal propia que ligue un chat con una pieza web, por eso figuran «sin dato». El margen bruto resta el costo de mercancía registrado en Análisis comercial o en WooCommerce. No incluye fletes, comisiones ni inversión publicitaria. Si falta un costo se muestra «sin dato», nunca cero. Sin inversión por pieza no se calcula el costo por compradora.</p>';

	echo '<form method="post">';
	wp_nonce_field( 'bsc_acquisition_switch' );
	if ( $report['sessions_enabled'] ) {
		$partial = '' !== $report['sessions_partial'] ? ' Empezó el ' . $report['sessions_partial'] . ': las sesiones anteriores a esa fecha no están contadas.' : '';
		echo '<p>Medición de sesiones por pieza: <strong>activa</strong>. Solo cuenta visitas con permiso de analítica, una vez por sesión y pieza.' . esc_html( $partial ) . ' <button class="button" name="bsc_acquisition_switch" value="0">Detener</button></p>';
	} else {
		echo '<p>Medición de sesiones por pieza: <strong>apagada</strong>. Las sesiones figuran como «sin dato». <button class="button" name="bsc_acquisition_switch" value="1">Activar</button></p>';
	}
	echo '</form>';
}
