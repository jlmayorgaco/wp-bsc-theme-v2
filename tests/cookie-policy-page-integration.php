<?php
/**
 * WooCommerce Local, VEN-09: /cookies/ existe, muestra la tabla con fecha de actualización y el aviso
 * de cookies y el pie enlazan a ella. Solo lectura: no crea páginas, pedidos ni opciones. Sin correo ni red.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) || wp_using_ext_object_cache() ) {
	exit( 2 );
}

$fails = 0;
function check_cookie_page( bool $ok, string $label ): void {
	global $fails;
	if ( ! $ok ) {
		++$fails;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
}

$synthetic_ga = static fn() => 'G-TEST000000';
try {
	wp_set_current_user( 0 );
	$page = get_page_by_path( 'cookies' );
	check_cookie_page( $page instanceof WP_Post && 'publish' === $page->post_status, 'La página /cookies/ existe y está publicada' );
	if ( ! $page instanceof WP_Post ) {
		throw new RuntimeException( 'Sin página /cookies/' );
	}
	$permalink = get_permalink( $page );
	check_cookie_page( '' === trim( (string) $page->post_content ), 'La página no tiene contenido propio: se muestra la tabla de page-cookies.php' );
	$slug = (string) get_page_template_slug( $page->ID );
	check_cookie_page( in_array( $slug, array( '', 'default', 'page-cookies.php' ), true ), 'La página usa la plantilla por slug (page-cookies.php)' );
	check_cookie_page( get_stylesheet_directory() . '/page-cookies.php' === locate_template( array( 'page-cookies.php' ) ), 'La plantilla viene del tema activo' );
	check_cookie_page( untrailingslashit( bsc_get_static_page_url( 'cookies' ) ) === untrailingslashit( $permalink ), 'bsc_get_static_page_url( cookies ) apunta a la página' );
	check_cookie_page( untrailingslashit( home_url( '/cookies/' ) ) === untrailingslashit( $permalink ), 'home_url( /cookies/ ), que usa el pie, es el enlace de la página' );

	// Plantilla completa, como la ve un visitante.
	add_filter( 'pre_option_bsc_ga4_measurement_id', $synthetic_ga );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $page->ID, 'post_type' => 'page' ) );
	$GLOBALS['post']         = $page;
	setup_postdata( $page );
	ob_start();
	include get_stylesheet_directory() . '/page-cookies.php';
	$html = (string) ob_get_clean();
	wp_reset_postdata();

	check_cookie_page( false !== strpos( $html, 'bsc__cookie-table' ), 'La plantilla muestra la tabla de cookies' );
	$months = array( 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre' );
	$ok     = preg_match( '/Última actualización: (\d{1,2}) de (' . implode( '|', $months ) . ') de (\d{4})\./u', $html, $date );
	check_cookie_page( 1 === $ok, 'Tiene fecha de actualización' );
	if ( $ok ) {
		$iso = sprintf( '%04d-%02d-%02d', (int) $date[3], array_search( $date[2], $months, true ) + 1, (int) $date[1] );
		check_cookie_page( checkdate( (int) substr( $iso, 5, 2 ), (int) substr( $iso, 8, 2 ), (int) $date[3] ), "La fecha $iso es válida" );
		check_cookie_page( $iso <= wp_date( 'Y-m-d' ), "La fecha $iso no está en el futuro" );
	}
	foreach ( array( 'wp_woocommerce_session_*', 'bsc_analytics_consent', 'bsc_ep', 'sbjs_*', '_ga, _ga_*', '_fbp, _fbc', 'Wompi' ) as $needle ) {
		check_cookie_page( false !== strpos( $html, esc_html( $needle ) ), "La tabla incluye $needle" );
	}
	preg_match( '~<footer\b.*</footer>~s', $html, $footer );
	$footer = $footer[0] ?? '';
	check_cookie_page( '' !== $footer, 'La página incluye el pie' );
	check_cookie_page( 1 === preg_match( '~<a href="' . preg_quote( esc_url( home_url( '/cookies/' ) ), '~' ) . '"[^>]*>Política de cookies</a>~', $footer ), 'El pie enlaza «Política de cookies» a /cookies/' );
	check_cookie_page( false !== strpos( $footer, 'data-bsc-cookie-open' ), 'El pie tiene el botón «Preferencias de cookies» para cambiar o retirar el permiso' );

	// Aviso de cookies: con GA4 configurado (identificador sintético) se dibuja y enlaza la política.
	ob_start();
	bsc_cookie_preferences_render();
	$notice = (string) ob_get_clean();
	check_cookie_page( false !== strpos( $notice, 'data-bsc-cookie-panel' ), 'El aviso de cookies se dibuja cuando hay medición que pedir' );
	check_cookie_page( 1 === preg_match( '~<a href="' . preg_quote( esc_url( bsc_get_static_page_url( 'cookies' ) ), '~' ) . '">Política de cookies</a>~', $notice ), 'El aviso de cookies enlaza a /cookies/' );
	foreach ( array( 'data-bsc-cookie-accept', 'data-bsc-cookie-reject', 'name="bsc_analytics_consent"' ) as $needle ) {
		check_cookie_page( false !== strpos( $notice, $needle ), "El aviso ofrece $needle" );
	}
	check_cookie_page( false !== strpos( $html, 'data-bsc-cookie-panel' ), 'La página de cookies incluye el aviso en el pie' );

	// Cookies de WooCommerce que no están en la tabla porque esta tienda no las activa.
	check_cookie_page( ! is_active_widget( false, false, 'woocommerce_recently_viewed_products', true ), 'Sin el widget de vistos recientemente: WooCommerce no instala woocommerce_recently_viewed' );
	echo 'INFO Meta for WooCommerce ' . ( function_exists( 'facebook_for_woocommerce' ) ? 'activo' : 'no activo en local: _fbp y _fbc no se instalan aquí' ) . "\n";
} catch ( Throwable $e ) {
	check_cookie_page( false, 'Error: ' . $e->getMessage() );
} finally {
	remove_filter( 'pre_option_bsc_ga4_measurement_id', $synthetic_ga );
	wp_set_current_user( 0 );
}
echo $fails ? "FALLÓ ($fails)\n" : "OK\n";
exit( $fails ? 1 : 0 );
