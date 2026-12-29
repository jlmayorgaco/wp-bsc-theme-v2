<?php
/** Reports tab and authenticated, on-demand downloads of the same snapshot. */
defined( 'ABSPATH' ) || exit;

function bsc_business_can_view(): bool {
	return bsc_current_user_has_bsc_page_access( 'bsc-reports' ) && bsc_dashboard_user_can_view_financials();
}

/** Private records require the same permissions as the BSC customer directory. */
function bsc_business_can_see_people(): bool {
	return bsc_business_can_view() && bsc_customers_user_can_manage() && bsc_current_user_has_bsc_page_access( 'bsc-customers' );
}

function bsc_business_private_rows( string $token ): ?array {
	if ( ! bsc_business_can_see_people() ) {
		return null;
	}
	$data = get_option( BSC_BUSINESS_PRIVATE, array() );
	return ( $data['snapshot'] ?? null ) === $token ? $data : null;
}

/** Bounded browser extract. Longer runs use the streaming command on the server. */
function bsc_business_download_movements(): void {
	if ( ! bsc_business_can_see_people() || ! current_user_can( 'edit_shop_orders' ) || ! current_user_can( 'edit_others_shop_orders' ) ) {
		wp_die( 'Sin acceso al detalle de compras.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'bsc_business_movements' );
	$from = sanitize_text_field( wp_unslash( $_POST['from'] ?? '' ) );
	$to = sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) );
	$start = DateTimeImmutable::createFromFormat( '!Y-m-d', $from, wp_timezone() );
	$last = DateTimeImmutable::createFromFormat( '!Y-m-d', $to, wp_timezone() );
	if ( ! $start || ! $last || $from !== $start->format( 'Y-m-d' ) || $to !== $last->format( 'Y-m-d' )
		|| $last < $start || $last >= current_datetime()->setTime( 0, 0 ) || $start->diff( $last )->days >= 90 ) {
		wp_die( 'Elige de 1 a 90 días completos hasta ayer.', '', array( 'response' => 400 ) );
	}
	bsc_business_load();
	nocache_headers();
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Type: application/x-ndjson; charset=UTF-8' );
	header( 'Content-Disposition: attachment; filename="bsc-movimientos-' . sanitize_file_name( $from . '-' . $to ) . '.jsonl"' );
	$out = fopen( 'php://output', 'w' );
	foreach ( BSC_Business_Store::movements( $start, $last->modify( '+1 day' ), random_bytes( 32 ) ) as $row ) {
		fwrite( $out, wp_json_encode( $row, JSON_THROW_ON_ERROR ) . "\n" );
	}
	fclose( $out );
	exit;
}
add_action( 'admin_post_bsc_business_movements', 'bsc_business_download_movements' );

function bsc_business_filter( string $key, array $allowed = array(), string $default = '' ): string {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local navigation.
	$value = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : $default;
	return ! $allowed || isset( $allowed[ $value ] ) ? $value : $default;
}

function bsc_business_download(): void {
	if ( ! bsc_business_can_view() ) {
		wp_die( 'Sin acceso al informe comercial.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'bsc_business_report' );
	$format = sanitize_key( wp_unslash( $_POST['format'] ?? '' ) );
	if ( 'refresh' === $format ) {
		bsc_business_refresh();
		wp_safe_redirect( admin_url( 'admin.php?page=bsc-reports&tab=negocio' ) );
		exit;
	}
	$data = get_option( BSC_BUSINESS_CACHE, array() );
	if ( empty( $data['current'] ) || ! in_array( $format, array( 'csv', 'json' ), true ) ) {
		wp_die( 'Informe no disponible.', '', array( 'response' => 400 ) );
	}

	nocache_headers();
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Disposition: attachment; filename="bsc-negocio-' . sanitize_file_name( $data['current']['to'] ) . '.' . $format . '"' );
	if ( 'json' === $format ) {
		wp_send_json( $data, 200, JSON_UNESCAPED_UNICODE );
	}
	header( 'Content-Type: text/csv; charset=UTF-8' );
	$out = fopen( 'php://output', 'w' );
	fwrite( $out, "\xEF\xBB\xBF" );
	fputcsv( $out, array( 'Desde', 'Hasta', 'Moneda', 'ID producto', 'Producto', 'Precio actual', 'Stock actual', 'En catálogo', 'Disponible', 'Vistas', 'Unidades añadidas', 'Unidades pagadas web', 'Unidades pagadas totales', 'Ventas de líneas antes de devoluciones', 'ID opción 1', 'ID opción 2', 'Categoría', 'Marca', 'Pedidos', 'Pedidos previos', 'Unidades previas', 'Ventas previas', 'Variación en pesos', 'Unidades 84 días', 'Ventas 84 días' ), ',', '"', '' );
	foreach ( $data['products'] as $id => $p ) {
		$matches = $data['opportunities']['options'][ $id ] ?? array();
		$rank = $data['insights']['ranks']['product'][ $id ] ?? array();
		$row = array(
			$data['current']['from'], $data['current']['to'], $data['currency'], (int) $id,
			$p['name'], $p['price'], $p['stock'], $p['listed'] ? 'Sí' : 'No', $p['available'] ? 'Sí' : 'No',
			$p['views'], $p['adds'], $p['web_units'], $p['units'], $p['line_sales'], $matches[0] ?? '', $matches[1] ?? '',
			$p['category'] ?? '', $p['brand'] ?? '', $rank['orders'] ?? 0, $rank['prior_orders'] ?? 0, $rank['prior_units'] ?? 0,
			$rank['prior_sales'] ?? 0, $rank['delta'] ?? 0, $rank['units_84'] ?? 0, $rank['sales_84'] ?? 0,
		);
		fputcsv( $out, bsc_csv_safe_row( $row ), ',', '"', '' );
	}
	fclose( $out );
	exit;
}
add_action( 'admin_post_bsc_business_report', 'bsc_business_download' );

function bsc_reports_tab_negocio(): void {
	if ( ! bsc_business_can_view() ) {
		wp_die( 'Sin acceso al informe comercial.', '', array( 'response' => 403 ) );
	}
	$report = get_option( BSC_BUSINESS_CACHE, array() );
	if ( '1' === getenv( 'BSC_DW_ENABLED' ) && bsc_business_can_manage_finance() ) {
		require_once __DIR__ . '/warehouse/bootstrap.php';
		\BSC\Warehouse\Report::render();
	}
	require __DIR__ . '/view.php';
}
