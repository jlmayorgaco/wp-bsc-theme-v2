<?php
/**
 * WooCommerce local: entradas de campaña (BSC-20). Crea una categoría, productos, cupones y una
 * página sintéticos y los borra al final aunque algo falle. Sin correo, sin red, sin pedidos.
 * Con BSC_CAMPAIGN_LANDING_HTML=<carpeta> guarda el HTML activo y vencido para la prueba de Playwright.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

$passed = 0;
function check_landing( bool $ok, string $label ): void {
	global $passed;
	if ( ! $ok ) {
		echo "FAIL $label\n";
		throw new RuntimeException( $label );
	}
	++$passed;
	echo "PASS $label\n";
}

/** Renderiza la plantilla completa como la vería un visitante en la URL pública. */
function landing_render( int $page_id ): string {
	wp_set_current_user( 0 );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $page_id, 'post_type' => 'page' ) );
	$GLOBALS['post']         = get_post( $page_id );
	setup_postdata( $GLOBALS['post'] );
	foreach ( array( 'wp_enqueue_scripts', 'wp_head', 'wp_footer', 'wp_print_footer_scripts' ) as $done ) {
		unset( $GLOBALS['wp_actions'][ $done ] );
	}
	$GLOBALS['wp_scripts'] = new WP_Scripts();
	$GLOBALS['wp_styles']  = new WP_Styles();
	wp_default_scripts( $GLOBALS['wp_scripts'] );
	wp_default_styles( $GLOBALS['wp_styles'] );
	ob_start();
	include get_template_directory() . '/page-campaign-landing.php';
	return (string) ob_get_clean();
}

function landing_main( string $html ): string {
	return preg_match( '~<main id="primary" class="bsc bsc-campaign".*?</main>~s', $html, $m ) ? $m[0] : '';
}

$suffix    = strtolower( wp_generate_password( 6, false ) );
$created   = array( 'products' => array(), 'coupons' => array(), 'pages' => array(), 'terms' => array(), 'users' => array() );
$html_dir  = (string) getenv( 'BSC_CAMPAIGN_LANDING_HTML' );

$make_product = static function ( string $name, string $price, string $stock, array $cats, string $status = 'publish' ) use ( &$created ): WC_Product_Simple {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_regular_price( $price );
	$product->set_manage_stock( false );
	$product->set_stock_status( $stock );
	$product->set_category_ids( $cats );
	$product->set_status( $status );
	$product->save();
	$created['products'][] = $product->get_id();
	return $product;
};
$make_coupon = static function ( string $code, string $type, string $amount, array $props = array() ) use ( &$created ): WC_Coupon {
	$coupon = new WC_Coupon();
	$coupon->set_code( $code );
	$coupon->set_discount_type( $type );
	$coupon->set_amount( $amount );
	$coupon->set_props( $props );
	$coupon->save();
	$created['coupons'][] = $coupon->get_id();
	return $coupon;
};

try {
	$term = wp_insert_term( 'BSC20 categoría sintética ' . $suffix, 'product_cat', array( 'slug' => 'bsc20-sintetica-' . $suffix ) );
	check_landing( is_array( $term ), 'fixture: categoría sintética creada' );
	$cat = (int) $term['term_id'];
	$created['terms'][] = $cat;

	$a     = $make_product( 'BSC20 Disponible ' . $suffix, '41000', 'instock', array( $cat ) );
	$c     = $make_product( 'BSC20 Alternativa ' . $suffix, '39000', 'instock', array( $cat ) );
	$b     = $make_product( 'BSC20 Agotado con alternativa ' . $suffix, '45000', 'outofstock', array( $cat ) );
	$d     = $make_product( 'BSC20 Agotado sin alternativa ' . $suffix, '47000', 'outofstock', array( $cat ) );
	$draft = $make_product( 'BSC20 Borrador privado ' . $suffix, '49000', 'outofstock', array( $cat ), 'draft' );
	$b->update_meta_data( '_bsc_alternatives', array( $c->get_id() ) );
	$b->save();

	$coupon   = $make_coupon( 'bsc20-' . $suffix, 'percent', '12', array( 'minimum_amount' => '80000', 'date_expires' => time() + 5 * DAY_IN_SECONDS ) );
	$personal = $make_coupon( 'bsc20-personal-' . $suffix, 'percent', '15', array( 'email_restrictions' => array( 'persona@example.invalid' ) ) );
	$expired  = $make_coupon( 'bsc20-vencido-' . $suffix, 'fixed_cart', '10000', array( 'date_expires' => time() - DAY_IN_SECONDS ) );
	$used     = $make_coupon( 'bsc20-usado-' . $suffix, 'fixed_product', '5000', array( 'usage_limit' => 1, 'usage_count' => 1 ) );

	$page_id = wp_insert_post( array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'BSC20 Entrada sintética ' . $suffix,
		'post_name'    => 'bsc20-entrada-' . $suffix,
		'post_content' => '<p>Texto editable de la campaña sintética.</p>',
	) );
	check_landing( $page_id > 0, 'fixture: página de entrada creada' );
	$created['pages'][] = $page_id;
	update_post_meta( $page_id, '_wp_page_template', BSC_CAMPAIGN_LANDING_TEMPLATE );
	$now = time();
	update_post_meta( $page_id, BSC_CL_PRODUCTS_META, array( $a->get_id(), $b->get_id(), $d->get_id(), $draft->get_id() ) );
	update_post_meta( $page_id, BSC_CL_CATEGORY_META, $cat );
	update_post_meta( $page_id, BSC_CL_COUPON_META, $coupon->get_id() );
	update_post_meta( $page_id, BSC_CL_STARTS_META, $now - HOUR_IN_SECONDS );
	update_post_meta( $page_id, BSC_CL_ENDS_META, $now + 2 * DAY_IN_SECONDS );
	check_landing( bsc_campaign_landing_is_page( $page_id ), 'la plantilla «Entrada de campaña» se reconoce' );

	// Ventana: inicio inclusivo, fin exclusivo.
	$config = bsc_campaign_landing_config( $page_id );
	check_landing( 'active' === bsc_campaign_landing_state( $config, $now ), 'estado activo dentro de la ventana' );
	check_landing( 'scheduled' === bsc_campaign_landing_state( $config, $now - 2 * HOUR_IN_SECONDS ), 'estado «aún no empieza» antes del inicio' );
	check_landing( 'ended' === bsc_campaign_landing_state( $config, $config['ends'] ), 'estado terminado justo en el fin' );
	check_landing( 'active' === bsc_campaign_landing_state( array_merge( $config, array( 'starts' => 0, 'ends' => 0 ) ), $now ), 'sin fechas la campaña está activa' );

	// Productos: disponible, alternativa del agotado, nombres agotados públicos y nunca el borrador.
	$result = bsc_campaign_landing_items( $config );
	$ids    = array_map( static fn( $item ) => $item['product']->get_id(), $result['items'] );
	check_landing( array( $a->get_id(), $c->get_id() ) === $ids, 'muestra el disponible y la alternativa revisada del agotado' );
	check_landing( $b->get_name() === $result['items'][1]['replaces'], 'la alternativa dice a qué producto agotado reemplaza' );
	check_landing( in_array( $b->get_name(), $result['sold_out'], true ) && in_array( $d->get_name(), $result['sold_out'], true ), 'avisa de los productos agotados' );
	check_landing( ! in_array( $draft->get_name(), $result['sold_out'], true ) && ! in_array( $draft->get_id(), $ids, true ), 'un borrador nunca se nombra ni se muestra' );
	check_landing( ! $result['from_category'], 'con productos disponibles no se rellena con la categoría' );

	$only_sold = array_merge( $config, array( 'products' => array( $d->get_id() ) ) );
	$fallback  = bsc_campaign_landing_items( $only_sold );
	$fb_ids    = array_map( static fn( $item ) => $item['product']->get_id(), $fallback['items'] );
	check_landing( $fallback['from_category'] && $fb_ids && ! array_diff( $fb_ids, array( $a->get_id(), $c->get_id() ) ), 'todo agotado sin alternativa: propone disponibles de la categoría' );
	check_landing( str_contains( bsc_campaign_landing_fallback_url( $config ), 'bsc20-sintetica-' . $suffix ), 'el destino de respaldo es la categoría con stock' );
	$shop = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : home_url( '/' );
	check_landing( $shop === bsc_campaign_landing_fallback_url( array_merge( $config, array( 'category' => 0 ) ) ), 'sin categoría el respaldo es la tienda' );

	// Oferta: solo lo guardado en WooCommerce.
	$offer = bsc_campaign_landing_offer( $config );
	check_landing( is_array( $offer ) && $coupon->get_code() === $offer['code'], 'anuncia el cupón vigente elegido' );
	check_landing( '12 % de descuento' === $offer['discount'], 'el descuento sale del tipo y valor del cupón: ' . ( $offer['discount'] ?? '' ) );
	check_landing( wp_strip_all_tags( wc_price( 80000 ) ) === $offer['minimum'], 'la compra mínima sale del cupón' );
	foreach ( array( 'personal' => $personal, 'vencido' => $expired, 'sin usos' => $used ) as $why => $other ) {
		check_landing( null === bsc_campaign_landing_offer( array_merge( $config, array( 'coupon' => $other->get_id() ) ) ), "no anuncia un cupón $why" );
	}
	check_landing( null === bsc_campaign_landing_offer( array_merge( $config, array( 'coupon' => $a->get_id() ) ) ), 'un ID que no es cupón no se anuncia' );
	check_landing( ! array_key_exists( $personal->get_id(), bsc_campaign_landing_coupon_choices() ) && array_key_exists( $coupon->get_id(), bsc_campaign_landing_coupon_choices() ), 'el admin no lista cupones personales' );

	// Plantilla activa.
	$html = landing_render( $page_id );
	$main = landing_main( $html );
	check_landing( '' !== $main && str_contains( $main, 'data-bsc-campaign-state="active"' ), 'la plantilla activa renderiza' );
	check_landing( str_contains( $main, 'Texto editable de la campaña sintética.' ) && str_contains( $main, esc_html( get_the_title( $page_id ) ) ), 'muestra el título y el texto editable de la página' );
	check_landing( str_contains( $main, strtoupper( $coupon->get_code() ) ) && str_contains( $main, '12 % de descuento' ), 'muestra el código y el descuento del servidor' );
	preg_match_all( '~<div class="card__price">(.*?)<\/div>~s', $main, $prices );
	check_landing( 2 === count( $prices[1] ) && str_contains( $prices[1][0], number_format( 41000, 0, ',', '.' ) ) && str_contains( $prices[1][1], number_format( 39000, 0, ',', '.' ) ), 'los precios de las tarjetas son los de WooCommerce' );
	check_landing( str_contains( $main, 'Se agotaron:' ) && str_contains( $main, 'Alternativa a ' . esc_html( $b->get_name() ) ), 'avisa del agotado y marca la alternativa' );
	check_landing( ! preg_match( '/\d{1,3}\s?%/', preg_replace( '/12 % de descuento/', '', wp_strip_all_tags( $main ) ) ), 'no aparece ningún porcentaje que no venga del cupón' );
	preg_match_all( '/<img\b[^>]*>/i', $main, $images );
	check_landing( $images[0] && ! array_filter( $images[0], static fn( $tag ) => ! preg_match( '/\bwidth="\d+"/', $tag ) || ! preg_match( '/\bheight="\d+"/', $tag ) ), 'todas las imágenes tienen ancho y alto (' . count( $images[0] ) . ')' );
	check_landing( 1 === preg_match_all( '/loading="eager"/', $main ), 'solo la primera imagen se carga con prioridad' );
	check_landing( ! str_contains( $main, 'style="' ) && ! str_contains( $main, '<script' ), 'sin estilos ni scripts en línea en la plantilla' );
	check_landing( str_contains( $html, '/js/cart.js' ), 'carga el script de compra existente para añadir a la bolsa' );
	check_landing( ! preg_match( '/swiper[^"]*\.js/i', $html ), 'no carga Swiper' );
	check_landing( ! str_contains( $html, 'bsc-tabs-carousel-js-js' ) && ! str_contains( $html, 'bsc_filter_multicheck.js' ), 'no carga los widgets heredados de filtros y carruseles' );
	check_landing( 1 === preg_match( '/<meta name=[\'"]robots[\'"] content=[\'"][^\'"]*noindex/', $html ), 'la cabecera pide noindex' );
	check_landing( bsc_seo_should_noindex(), 'bsc_seo_should_noindex() marca la entrada' );
	check_landing( ! preg_match( '/rel=[\'"]canonical[\'"]/', $html ), 'sin canonical en una página que no se indexa' );
	$attribution = wp_script_is( 'wc-order-attribution', 'enqueued' );
	echo 'INFO atribución de WooCommerce en la página: ' . ( $attribution ? 'sí' : 'no (función apagada en este sitio)' ) . "\n";
	check_landing( ! $attribution || str_contains( $html, '"sensitive_page":""' ), 'la entrada no se marca como página sensible: Sourcebuster puede leer los UTM con permiso' );
	check_landing( bsc_campaign_landing_cache_ttl( 300 ) === 300, 'caché pública de 300 s cuando el próximo límite está lejos' );
	check_landing( 60 === bsc_campaign_landing_cache_ttl( 300, $config['ends'] - 60 ), 'la caché no sobrevive al fin de la campaña' );
	if ( '' !== $html_dir && is_dir( $html_dir ) ) {
		file_put_contents( $html_dir . '/campaign-landing-active.html', $html );
	}
	$active_html = $html;

	// Sitemap y búsqueda.
	$sitemap = apply_filters( 'wp_sitemaps_posts_query_args', array(), 'page' );
	check_landing( in_array( $page_id, $sitemap['post__not_in'] ?? array(), true ), 'fuera del mapa del sitio' );
	check_landing( ! in_array( $page_id, apply_filters( 'wp_sitemaps_posts_query_args', array(), 'product' )['post__not_in'] ?? array(), true ), 'no toca el mapa de productos' );

	// Redirección: solo parámetros de campaña limpios.
	$target = bsc_campaign_landing_redirect_url( 'https://bsc.local/tienda/', array( 'utm_source' => 'instagram', 'utm_campaign' => 'promo 300 123 4567', 'utm_content' => 'reel-1', 'email' => 'x@example.invalid', 'fbclid' => 'abc' ) );
	check_landing( str_contains( $target, 'utm_source=instagram' ) && str_contains( $target, 'utm_content=reel-1' ), 'la redirección conserva los UTM permitidos' );
	check_landing( ! str_contains( $target, 'utm_campaign' ) && ! str_contains( $target, 'email' ) && ! str_contains( $target, 'fbclid' ), 'la redirección descarta celulares, correos y otros parámetros' );

	// Campaña vencida: aviso claro, sin cupón ni texto de campaña, con productos disponibles.
	update_post_meta( $page_id, BSC_CL_ENDS_META, $now - 60 );
	update_post_meta( $page_id, BSC_CL_STARTS_META, $now - DAY_IN_SECONDS );
	update_post_meta( $page_id, BSC_CL_ENDED_TEXT_META, 'Aviso editable de fin sintético.' );
	$html = landing_render( $page_id );
	$main = landing_main( $html );
	check_landing( str_contains( $main, 'data-bsc-campaign-state="ended"' ) && str_contains( $main, 'Esta campaña terminó' ), 'vencida: muestra «Esta campaña terminó»' );
	check_landing( str_contains( $main, 'Aviso editable de fin sintético.' ), 'vencida: usa el aviso editable' );
	check_landing( ! str_contains( $main, strtoupper( $coupon->get_code() ) ) && ! str_contains( $main, 'Texto editable de la campaña' ), 'vencida: no repite el cupón ni el texto de la campaña' );
	check_landing( str_contains( $main, 'bsc__product-card' ) && str_contains( $main, 'bsc20-sintetica-' . $suffix ), 'vencida: propone productos disponibles y la categoría' );
	if ( '' !== $html_dir && is_dir( $html_dir ) ) {
		// get_header() carga una sola vez por proceso: el aviso vencido se monta en la página completa ya renderizada.
		file_put_contents( $html_dir . '/campaign-landing-ended.html', str_replace( landing_main( $active_html ), $main, $active_html ) );
	}

	// Enlaces de campaña: la entrada es un destino medido mientras no haya terminado.
	check_landing( is_string( bsc_campaign_make_link( array( 'channel' => 'instagram', 'campaign' => 'bsc20-prueba', 'destination' => 'landing', 'destination_value' => (string) $page_id ) ) ), 'una entrada terminada no se puede enlazar' );
	update_post_meta( $page_id, BSC_CL_ENDS_META, $now + DAY_IN_SECONDS );
	$link = bsc_campaign_make_link( array( 'channel' => 'instagram', 'campaign' => 'BSC20 Prueba', 'content' => 'historia 1', 'destination' => 'landing', 'destination_value' => (string) $page_id ) );
	check_landing( is_array( $link ) && str_starts_with( $link['url'], (string) get_permalink( $page_id ) ) && str_contains( $link['url'], 'utm_source=instagram' ) && str_contains( $link['url'], 'utm_campaign=bsc20-prueba' ), 'enlace medido hacia la entrada con la convención UTM' );
	check_landing( is_string( bsc_campaign_make_link( array( 'channel' => 'instagram', 'campaign' => 'bsc20-prueba', 'destination' => 'landing', 'destination_value' => (string) $a->get_id() ) ) ), 'un ID que no es entrada se rechaza' );

	// Validación de la caja del admin.
	$clean = bsc_campaign_landing_clean_input( array(
		'bsc_cl_products'     => array( (string) $a->get_id(), (string) $page_id, 'x', (string) $a->get_id() ),
		'bsc_cl_category'     => '999999999',
		'bsc_cl_coupon'       => (string) $personal->get_id(),
		'bsc_cl_starts_at'    => '2027-02-10T10:00',
		'bsc_cl_ends_at'      => '2027-02-09T10:00',
		'bsc_cl_ended_action' => 'redirect',
		'bsc_cl_ended_text'   => '<b>Fin</b>',
	) );
	check_landing( array( $a->get_id() ) === $clean[ BSC_CL_PRODUCTS_META ], 'admin: solo productos reales, sin duplicados' );
	check_landing( 0 === $clean[ BSC_CL_CATEGORY_META ] && 0 === $clean[ BSC_CL_COUPON_META ], 'admin: categoría inexistente y cupón personal se descartan' );
	check_landing( $clean[ BSC_CL_STARTS_META ] > 0 && 0 === $clean[ BSC_CL_ENDS_META ], 'admin: un fin anterior al inicio no cierra la campaña' );
	check_landing( 'redirect' === $clean[ BSC_CL_ENDED_ACTION_META ] && 'Fin' === $clean[ BSC_CL_ENDED_TEXT_META ], 'admin: acción y aviso limpios' );

	$manager = wp_insert_user( array( 'user_login' => 'bsc20_mgr_' . $suffix, 'user_pass' => wp_generate_password(), 'role' => 'shop_manager', 'user_email' => 'bsc20_mgr_' . $suffix . '@example.invalid' ) );
	$created['users'][] = $manager;
	wp_set_current_user( $manager );
	ob_start();
	bsc_campaign_landing_render_box( get_post( $page_id ) );
	$box = (string) ob_get_clean();
	check_landing( str_contains( $box, 'bsc_campaign_landing_nonce' ) && str_contains( $box, 'wc-product-search' ) && str_contains( $box, 'bsc_cl_ends_at' ), 'admin: la caja tiene nonce, buscador de productos y fechas' );
	check_landing( ! str_contains( $box, $personal->get_code() ) && ! str_contains( $box, 'style="' ), 'admin: sin cupones personales ni estilos en línea' );
	wp_set_current_user( 0 );

	// Redirección real para visitantes fuera de la ventana.
	update_post_meta( $page_id, BSC_CL_ENDS_META, $now - 60 );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $page_id, 'post_type' => 'page' ) );
	$redirected = '';
	add_filter( 'wp_redirect', static function ( $location ) use ( &$redirected ) {
		$redirected = (string) $location;
		throw new RuntimeException( 'redirect' );
	}, PHP_INT_MAX );
	$_GET = array( 'utm_source' => 'instagram', 'utm_medium' => 'social' );
	try {
		bsc_campaign_landing_maybe_redirect();
	} catch ( RuntimeException $e ) {
		// El filtro corta antes de enviar cabeceras.
	}
	check_landing( '' === $redirected, 'con «mostrar aviso» el visitante no es redirigido' );
	update_post_meta( $page_id, BSC_CL_ENDED_ACTION_META, 'redirect' );
	try {
		bsc_campaign_landing_maybe_redirect();
	} catch ( RuntimeException $e ) {
		// El filtro corta antes de enviar cabeceras.
	}
	$_GET = array();
	check_landing( str_contains( $redirected, 'bsc20-sintetica-' . $suffix ) && str_contains( $redirected, 'utm_source=instagram' ), 'con «redirigir» va a la categoría conservando los UTM' );
} finally {
	wp_set_current_user( 0 );
	$_GET = array();
	foreach ( $created['pages'] as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $created['coupons'] as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $created['products'] as $id ) {
		$product = wc_get_product( $id );
		if ( $product ) {
			$product->delete( true );
		}
	}
	foreach ( $created['terms'] as $id ) {
		wp_delete_term( $id, 'product_cat' );
	}
	if ( $created['users'] ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $created['users'] as $id ) {
			wp_delete_user( $id );
		}
	}
	clean_post_cache( 0 );
	$left = count( array_filter( array_merge( $created['products'], $created['pages'], $created['coupons'] ), static fn( $id ) => null !== get_post( $id ) ) )
		+ count( array_filter( $created['terms'], static fn( $id ) => null !== get_term( $id, 'product_cat' ) ) );
	echo 'INFO restos sintéticos tras limpiar: ' . $left . "\n";
}
echo "OK $passed\n";
