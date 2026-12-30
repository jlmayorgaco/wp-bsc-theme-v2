<?php
/** WooCommerce Local: la política de privacidad existe, es la página de privacidad de WordPress y muestra lo exigido. Sin correo ni pedidos. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) || wp_using_ext_object_cache() ) {
	exit( 2 );
}
function check_privacy_page( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}
function privacy_html(): string {
	ob_start();
	bsc_render_privacy_policy();
	return (string) ob_get_clean();
}

$existed_before = get_page_by_path( 'privacy' );
$option_before  = get_option( 'wp_page_for_privacy_policy', null );
$created        = null;

try {
	// Un sitio existente: el guard diario no debe impedir crear la página nueva.
	set_transient( 'bsc_pages_checked', true, DAY_IN_SECONDS );
	update_option( 'bsc_default_pages_created', true );
	delete_transient( 'bsc_pages_checked' );
	bsc_create_default_pages_once();
	$page = get_page_by_path( 'privacy' );
	check_privacy_page( $page instanceof WP_Post && 'publish' === $page->post_status, 'La página /privacy/ existe y está publicada' );
	$created = $existed_before ? null : $page->ID;
	check_privacy_page( 'page-privacy.php' === get_page_template_slug( $page->ID ), 'Usa la plantilla page-privacy.php' );
	$first_id = $page->ID;
	delete_transient( 'bsc_pages_checked' );
	bsc_create_default_pages();
	check_privacy_page( get_page_by_path( 'privacy' )->ID === $first_id, 'Volver a correr el bootstrap no duplica la página' );

	// wp_page_for_privacy_policy: se rellena si estaba vacía o apuntaba a algo no publicado.
	update_option( 'wp_page_for_privacy_policy', 0 );
	bsc_create_default_pages();
	check_privacy_page( (int) get_option( 'wp_page_for_privacy_policy' ) === $first_id, 'wp_page_for_privacy_policy apunta a la página' );
	check_privacy_page( get_privacy_policy_url() === get_permalink( $first_id ), 'get_privacy_policy_url() devuelve el enlace de la página' );
	$other = (int) get_option( 'page_on_front' ) ?: $first_id;
	update_option( 'wp_page_for_privacy_policy', $other );
	bsc_create_default_pages();
	check_privacy_page( (int) get_option( 'wp_page_for_privacy_policy' ) === $other, 'No pisa una página de privacidad ya elegida y publicada' );
	update_option( 'wp_page_for_privacy_policy', $first_id );

	// Contenido sin datos legales.
	wp_set_current_user( 0 );
	remove_all_filters( 'bsc_legal_entity' );
	$html = privacy_html();
	foreach ( array( 'derechos', 'Superintendencia de Industria y Comercio', '10 días hábiles', '15 días hábiles', 'Wompi', 'Gemini', 'Ley 1581 de 2012', 'Decreto 1377 de 2013', 'Bubble Points', 'Newsletter', 'Bubble Creators', 'carrito pendiente', 'Google Analytics 4', 'revocar', 'menores' ) as $needle ) {
		check_privacy_page( false !== stripos( $html, $needle ), "Incluye: $needle" );
	}
	preg_match_all( '/href="#([a-z-]+)"/', $html, $anchors );
	check_privacy_page( count( $anchors[1] ) >= 15, 'Tiene índice con anclas' );
	foreach ( $anchors[1] as $anchor ) {
		check_privacy_page( false !== strpos( $html, 'id="' . $anchor . '"' ), 'Ancla existente: ' . $anchor );
	}
	check_privacy_page( false !== strpos( $html, 'prorrogable' ) || false !== strpos( $html, '8 días hábiles' ), 'Incluye prórroga de reclamos' );
	check_privacy_page( false !== strpos( $html, 'Meta Platforms' ) && false !== strpos( $html, 'procedibilidad' ), 'Incluye Meta y requisito de procedibilidad' );
	check_privacy_page( false !== strpos( $html, bsc_get_static_page_url( 'cookies' ) ), 'Enlaza a la política de cookies' );
	check_privacy_page( 1 !== preg_match( '/\[[^\]]*\]/', wp_strip_all_tags( $html ) ), 'Sin marcadores entre corchetes con datos vacíos' );
	check_privacy_page( false === strpos( $html, 'Aviso para administración' ), 'Un visitante no ve el aviso de administración' );
	check_privacy_page( false !== strpos( $html, 'Bubbles Skin Care' ) && false === strpos( $html, 'NIT' ), 'Sin NIT, se identifica por nombre comercial' );
	check_privacy_page( false === stripos( $html, 'Politicas' ) && false === strpos( $html, 'informacion' ), 'Sin palabras sin tilde del texto anterior' );

	// Administrador.
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	check_privacy_page( ! empty( $admins ), 'Hay un administrador local' );
	wp_set_current_user( (int) $admins[0] );
	$admin_html = privacy_html();
	check_privacy_page( false !== strpos( $admin_html, 'Aviso para administración' ) && false !== strpos( $admin_html, 'NIT' ) && false !== strpos( $admin_html, 'razón social' ), 'El administrador ve qué datos legales faltan' );
	wp_set_current_user( 0 );

	// Con datos legales por filtro.
	add_filter(
		'bsc_legal_entity',
		static fn( array $d ) => array_merge(
			$d,
			array(
				'razon_social' => 'Empresa de Prueba S.A.S.',
				'nit'          => '900.000.000-0',
				'direccion'    => 'Calle de Prueba 1, Bogotá',
				'correo_datos' => 'datos@prueba.invalid',
			)
		)
	);
	$full = privacy_html();
	foreach ( array( 'Empresa de Prueba S.A.S.', '900.000.000-0', 'Calle de Prueba 1, Bogotá', 'datos@prueba.invalid' ) as $needle ) {
		check_privacy_page( false !== strpos( $full, $needle ), "Con datos legales muestra: $needle" );
	}
	check_privacy_page( array() === bsc_legal_entity_missing(), 'Ya no falta ningún dato legal' );
	remove_all_filters( 'bsc_legal_entity' );

	// Plantilla completa en la URL pública.
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $first_id, 'post_type' => 'page' ) );
	$GLOBALS['post']         = get_post( $first_id );
	ob_start();
	include get_template_directory() . '/page-privacy.php';
	$page_html = (string) ob_get_clean();
	check_privacy_page( false !== strpos( $page_html, 'Política de' ) && false !== strpos( $page_html, '15 días hábiles' ), 'La plantilla completa renderiza título y plazos' );
	check_privacy_page( false !== strpos( $page_html, 'Política de privacidad' ), 'El pie de página muestra el enlace «Política de privacidad»' );
} finally {
	remove_all_filters( 'bsc_legal_entity' );
	if ( null === $option_before ) {
		delete_option( 'wp_page_for_privacy_policy' );
	}
	// La base local es copia de producción: la página se queda (es deseada). Solo se retira si este test la creó y se pide.
	if ( $created && '1' === getenv( 'BSC_PRIVACY_TEST_CLEANUP' ) ) {
		wp_delete_post( $created, true );
	}
}
echo "OK\n";
