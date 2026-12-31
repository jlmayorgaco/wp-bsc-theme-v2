<?php
/**
 * CAP-05 en WooCommerce local: redirecciones de categorías renombradas o movidas y captación por pieza.
 * Datos sintéticos que se borran al final, también si algo falla. Sin correo ni red.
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

$pass = 0;
$fail = 0;
function cap05_check( bool $ok, string $label ): void {
	global $pass, $fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	$ok ? ++$pass : ++$fail;
}

/** Resuelve una ruta como WordPress, sin la acción `wp`, y devuelve el destino del 301 o ''. */
function cap05_route( string $uri ): string {
	$_SERVER['REQUEST_URI']    = $uri;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array();
	parse_str( (string) wp_parse_url( $uri, PHP_URL_QUERY ), $_GET );
	$GLOBALS['wp_query']     = new WP_Query();
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	$GLOBALS['wp']->query_vars = array();
	$GLOBALS['wp']->parse_request();
	$GLOBALS['wp']->query_posts();
	$GLOBALS['wp']->handle_404();
	$GLOBALS['wp']->register_globals();
	$catch = static function ( $location, $status ) {
		throw new RuntimeException( $status . ' ' . $location );
	};
	add_filter( 'wp_redirect', $catch, PHP_INT_MAX, 2 );
	try {
		bsc_category_redirect();
		if ( is_404() ) {
			wp_old_slug_redirect();
		}
		return '';
	} catch ( RuntimeException $redirect ) {
		return $redirect->getMessage();
	} finally {
		remove_filter( 'wp_redirect', $catch, PHP_INT_MAX );
	}
}

$cap       = 'cap05-' . strtolower( wp_generate_password( 6, false, false ) );
$terms     = array();
$products  = array();
$orders    = array();
$options   = array();
$cost_hook = null;
foreach ( array( BSC_CAMPAIGN_LINKS_OPTION, BSC_ACQUISITION_OPTION, BSC_ACQUISITION_SWITCH, 'bsc_acquisition_sessions_since', BSC_FUNNEL_OPTION ) as $name ) {
	$options[ $name ] = get_option( $name, null );
}
$home = home_url( '/' );
$base = bsc_category_base();

try {
	// Redirecciones de categorías.
	$parent = wp_insert_term( 'CAP05 Grupo ' . $cap, 'product_cat', array( 'slug' => $cap . '-grupo' ) );
	$other  = wp_insert_term( 'CAP05 Otro ' . $cap, 'product_cat', array( 'slug' => $cap . '-otro' ) );
	$terms  = array( $parent['term_id'], $other['term_id'] );
	$child  = wp_insert_term( 'CAP05 Hija ' . $cap, 'product_cat', array( 'slug' => $cap . '-vieja', 'parent' => $parent['term_id'] ) );
	$terms[] = $child['term_id'];
	$cid     = (int) $child['term_id'];

	$canonical_old = get_term_link( $cid, 'product_cat' );
	cap05_check( '' === cap05_route( '/' . $base . '/' . $cap . '-grupo/' . $cap . '-vieja/' ), 'la ruta vigente no redirige' );

	wp_update_term( $cid, 'product_cat', array( 'slug' => $cap . '-nueva' ) );
	$link = get_term_link( $cid, 'product_cat' );
	cap05_check( $link !== $canonical_old && array( $cap . '-vieja' ) === get_term_meta( $cid, BSC_TERM_OLD_SLUG_META ), 'renombrar guarda el slug anterior' );

	$r = cap05_route( '/' . $base . '/' . $cap . '-grupo/' . $cap . '-vieja/' );
	cap05_check( '301 ' . $link === $r, 'slug antiguo: 301 al enlace vigente' );
	$r = cap05_route( '/' . $base . '/' . $cap . '-grupo/' . $cap . '-vieja/page/2/?utm_source=instagram&utm_campaign=' . $cap );
	cap05_check( '301 ' . $link . 'page/2/?utm_source=instagram&utm_campaign=' . $cap === $r, 'conserva la página y los parámetros de campaña' );
	cap05_check( '301 ' . $link === cap05_route( '/' . $base . '/' . $cap . '-vieja/' ), 'enlace plano antiguo: un solo salto' );

	$r = cap05_route( '/' . $base . '/' . $cap . '-nueva/' );
	cap05_check( '301 ' . $link === $r, 'enlace plano vigente: 301 a la jerarquía canónica' );
	$r = cap05_route( '/' . $base . '/' . $cap . '-otro/' . $cap . '-nueva/' );
	cap05_check( '301 ' . $link === $r, 'categoría bajo otro padre: 301 a la canónica' );
	cap05_check( '' === cap05_route( (string) wp_parse_url( $link, PHP_URL_PATH ) ), 'el destino no vuelve a redirigir (sin bucle)' );
	cap05_check( '' === cap05_route( (string) wp_parse_url( $link, PHP_URL_PATH ) . 'page/2/' ), 'la página 2 canónica no redirige' );

	// Mover la categoría: el enlace bajo el padre anterior lleva al nuevo, en un salto.
	wp_update_term( $cid, 'product_cat', array( 'parent' => $other['term_id'] ) );
	$moved = get_term_link( $cid, 'product_cat' );
	cap05_check( str_contains( $moved, $cap . '-otro/' ) && '301 ' . $moved === cap05_route( '/' . $base . '/' . $cap . '-grupo/' . $cap . '-nueva/' ), 'categoría movida: el enlace anterior lleva al nuevo padre' );
	cap05_check( '301 ' . $moved === cap05_route( '/' . $base . '/' . $cap . '-grupo/' . $cap . '-vieja/' ), 'slug antiguo tras moverla: directo al destino final, sin cadena' );

	// Segundo cambio: ambos slugs antiguos van directo al vigente.
	wp_update_term( $cid, 'product_cat', array( 'slug' => $cap . '-tercera' ) );
	$third = get_term_link( $cid, 'product_cat' );
	cap05_check( '301 ' . $third === cap05_route( '/' . $base . '/' . $cap . '-vieja/' ) && '301 ' . $third === cap05_route( '/' . $base . '/' . $cap . '-nueva/' ), 'dos renombres: cada slug antiguo salta directo al vigente' );

	// Volver a usar un slug antiguo lo retira de la lista.
	wp_update_term( $cid, 'product_cat', array( 'slug' => $cap . '-vieja' ) );
	$kept = get_term_meta( $cid, BSC_TERM_OLD_SLUG_META );
	cap05_check( ! in_array( $cap . '-vieja', $kept, true ) && in_array( $cap . '-tercera', $kept, true ), 'el slug reutilizado deja de ser antiguo' );
	cap05_check( '' === cap05_route( (string) wp_parse_url( get_term_link( $cid, 'product_cat' ), PHP_URL_PATH ) ), 'el slug reutilizado resuelve sin redirigir' );

	// Otra categoría que toma un slug antiguo gana: no se redirige a la primera.
	$taker   = wp_insert_term( 'CAP05 Toma ' . $cap, 'product_cat', array( 'slug' => $cap . '-tercera' ) );
	$terms[] = $taker['term_id'];
	cap05_check( array() === array_values( array_filter( get_term_meta( $cid, BSC_TERM_OLD_SLUG_META ), static fn( $s ) => $cap . '-tercera' === $s ) ), 'un slug usado por otra categoría deja de apuntar a la anterior' );
	cap05_check( '' === cap05_route( '/' . $base . '/' . $cap . '-tercera/' ), 'la categoría nueva con ese slug se sirve sin redirección' );

	cap05_check( '' === cap05_route( '/' . $base . '/' . $cap . '-inexistente/' ), 'slug desconocido: 404 sin destino genérico' );
	wp_delete_term( $cid, 'product_cat' );
	cap05_check( '' === cap05_route( '/' . $base . '/' . $cap . '-nueva/' ), 'categoría borrada: su slug antiguo no redirige a otra página' );

	// Productos renombrados: WordPress los atiende con _wp_old_slug.
	$renamed = new WC_Product_Simple();
	$renamed->set_name( 'CAP05 Renombrado ' . $cap );
	$renamed->set_slug( $cap . '-ficha-vieja' );
	$renamed->set_regular_price( '10000' );
	$renamed->set_status( 'publish' );
	$renamed->save();
	$products[] = $renamed->get_id();
	wp_update_post( array( 'ID' => $renamed->get_id(), 'post_name' => $cap . '-ficha-nueva' ) );
	$r = cap05_route( '/product/' . $cap . '-ficha-vieja/' );
	cap05_check( '301 ' . get_permalink( $renamed->get_id() ) === $r, 'ficha renombrada: 301 a la vigente (núcleo de WordPress)' );

	// Barrido de solo lectura del catálogo local: ninguna canónica redirige y cada enlace plano salta una vez.
	$all   = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'fields' => 'all' ) );
	$loops = 0;
	$flat  = 0;
	$bad   = 0;
	foreach ( is_array( $all ) ? $all : array() as $cap_term ) {
		if ( ! str_starts_with( $cap_term->slug, 'cap05-' ) && 'uncategorized' !== $cap_term->slug ) {
			$canonical = get_term_link( $cap_term );
			if ( '' !== cap05_route( (string) wp_parse_url( $canonical, PHP_URL_PATH ) ) ) {
				++$loops;
			}
			if ( $cap_term->parent ) {
				++$flat;
				if ( '301 ' . $canonical !== cap05_route( '/' . $base . '/' . $cap_term->slug . '/' ) ) {
					++$bad;
				}
			}
		}
	}
	echo 'INFO categorías revisadas=' . count( (array) $all ) . ' anidadas=' . $flat . PHP_EOL;
	cap05_check( 0 === $loops && 0 === $bad, 'catálogo local: ninguna canónica redirige y cada enlace plano llega en un salto' );

	// Captación por pieza.
	cap05_check( 'instagram|social|' . $cap . '|reel-1' === bsc_acquisition_piece_key( array( 'utm_source' => 'Instagram', 'utm_medium' => 'social', 'utm_campaign' => $cap, 'utm_content' => 'reel-1' ) ), 'pieza normalizada en minúsculas' );
	cap05_check( '' === bsc_acquisition_piece_key( array( 'utm_source' => 'instagram', 'utm_campaign' => 'promo 300 123 4567' ) ), 'una campaña con forma de teléfono no es pieza' );
	cap05_check( '' === bsc_acquisition_piece_key( array( 'utm_source' => 'a@b.co', 'utm_campaign' => $cap ) ) && '' === bsc_acquisition_piece_key( array( 'utm_source' => 'instagram' ) ), 'correo o campaña vacía no son pieza' );

	$with_cost = new WC_Product_Simple();
	$with_cost->set_name( 'CAP05 Con costo ' . $cap );
	$with_cost->set_regular_price( '100000' );
	$with_cost->set_manage_stock( false );
	$with_cost->set_stock_status( 'instock' );
	$with_cost->set_status( 'publish' );
	$with_cost->save();
	$no_cost = new WC_Product_Simple();
	$no_cost->set_name( 'CAP05 Sin costo ' . $cap );
	$no_cost->set_regular_price( '50000' );
	$no_cost->set_status( 'publish' );
	$no_cost->save();
	$products[] = $with_cost->get_id();
	$products[] = $no_cost->get_id();
	$cost_id    = $with_cost->get_id();
	$cost_hook  = static fn( $cost, $line ) => $cost_id === (int) $line->get_product_id() ? 4000000 * (int) $line->get_quantity() : $cost;
	add_filter( 'bsc_acquisition_line_cost', $cost_hook, 10, 2 );

	update_option( BSC_CAMPAIGN_LINKS_OPTION, array(), false );
	$p1 = bsc_campaign_make_link( array( 'channel' => 'instagram', 'campaign' => $cap, 'content' => 'reel-1', 'destination' => 'product', 'destination_value' => (string) $with_cost->get_id() ) );
	$p2 = bsc_campaign_make_link( array( 'channel' => 'tiktok', 'campaign' => $cap, 'content' => 'video-2', 'destination' => 'home' ) );
	cap05_check( is_array( $p1 ) && is_array( $p2 ), 'dos piezas registradas en Enlaces de campaña' );
	bsc_campaign_store_link( $p1 );
	bsc_campaign_store_link( $p2 );
	$k1 = 'instagram|social|' . $cap . '|reel-1';
	$k2 = 'tiktok|social|' . $cap . '|video-2';

	// Sesiones: apagado por defecto, solo con permiso, una vez por episodio y pieza.
	delete_option( BSC_ACQUISITION_SWITCH );
	delete_option( BSC_ACQUISITION_OPTION );
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36';
	$_SERVER['REQUEST_METHOD']  = 'GET';
	$_SERVER['REQUEST_URI']     = '/?utm_source=instagram&utm_medium=social&utm_campaign=' . $cap . '&utm_content=reel-1';
	$_GET                       = array( 'utm_source' => 'instagram', 'utm_medium' => 'social', 'utm_campaign' => $cap, 'utm_content' => 'reel-1' );
	wp_set_current_user( 0 );
	$_COOKIE['bsc_analytics_consent'] = 'granted';
	unset( $_COOKIE[ BSC_FUNNEL_COOKIE ] );
	bsc_funnel_current_episode( true );
	cap05_check( false === bsc_acquisition_record_landing() && array() === (array) get_option( BSC_ACQUISITION_OPTION, array() ), 'interruptor apagado por defecto: no se cuenta nada' );
	update_option( BSC_ACQUISITION_SWITCH, 1, false );
	unset( $_COOKIE['bsc_analytics_consent'] );
	cap05_check( false === bsc_acquisition_record_landing(), 'sin permiso de analítica no se cuenta' );
	$_COOKIE['bsc_analytics_consent'] = 'granted';
	$episodes = array( bsc_funnel_current_episode( false ) );
	cap05_check( true === bsc_acquisition_record_landing() && false === bsc_acquisition_record_landing(), 'misma sesión y pieza: una sola llegada' );
	unset( $_COOKIE[ BSC_FUNNEL_COOKIE ] );
	$episodes[] = bsc_funnel_current_episode( true );
	bsc_acquisition_record_landing();
	$_GET['utm_campaign'] = $cap . '-sin-registro';
	$episodes[]           = bsc_funnel_current_episode( false );
	bsc_acquisition_record_landing();
	$store = (array) get_option( BSC_ACQUISITION_OPTION, array() );
	$today = current_time( 'Y-m-d' );
	cap05_check( 2 === (int) ( $store[ $today ][ $k1 ]['mobile'] ?? 0 ) && 1 === (int) ( $store[ $today ][ BSC_ACQUISITION_UNREGISTERED ]['mobile'] ?? 0 ), 'dos sesiones para la pieza y una en «sin registrar»' );
	cap05_check( ! str_contains( (string) wp_json_encode( $store ), $cap . '-sin-registro' ), 'una campaña no registrada no crea su propia clave' );
	$_GET = array();
	unset( $_COOKIE['bsc_analytics_consent'], $_COOKIE[ BSC_FUNNEL_COOKIE ] );

	// Pedidos sintéticos: pagos acreditados sin transiciones de estado.
	$now  = time();
	$make = static function ( array $utm, WC_Product $product, string $email, int $paid_at, bool $paid = true ) use ( &$orders ): WC_Order {
		$order = new WC_Order();
		$order->set_created_via( 'checkout' );
		$order->set_currency( get_woocommerce_currency() );
		$order->set_payment_method( 'bacs' );
		$order->set_billing_email( $email );
		$order->add_product( $product, 1 );
		$order->calculate_totals( false );
		foreach ( $utm as $k => $v ) {
			$order->update_meta_data( '_wc_order_attribution_utm_' . $k, $v );
		}
		$order->set_status( $paid ? 'processing' : 'pending' );
		if ( $paid ) {
			$order->set_date_paid( $paid_at );
		}
		$order->save();
		$orders[] = $order->get_id();
		return $order;
	};
	$u1 = array( 'source' => 'instagram', 'medium' => 'social', 'campaign' => $cap, 'content' => 'reel-1' );
	$u2 = array( 'source' => 'tiktok', 'medium' => 'social', 'campaign' => $cap, 'content' => 'video-2' );
	$make( $u1, $with_cost, $cap . '-x@example.test', $now - 3 * HOUR_IN_SECONDS );
	$make( $u1, $with_cost, $cap . '-x@example.test', $now - 2 * HOUR_IN_SECONDS );
	$make( $u1, $no_cost, '', $now - HOUR_IN_SECONDS );
	$make( $u1, $with_cost, $cap . '-z@example.test', $now - HOUR_IN_SECONDS, false );
	$o4 = $make( $u2, $with_cost, $cap . '-y@example.test', $now - HOUR_IN_SECONDS );
	$make( array( 'source' => 'instagram', 'medium' => 'social', 'campaign' => $cap . '-sin-registro' ), $with_cost, $cap . '-w@example.test', $now - HOUR_IN_SECONDS );
	$refund = wc_create_refund( array( 'order_id' => $o4->get_id(), 'amount' => 20000, 'reason' => 'CAP05' ) );
	cap05_check( $refund instanceof WC_Order_Refund, 'devolución parcial sintética' );

	$start  = wp_date( 'Y-m-d', $now - 2 * DAY_IN_SECONDS );
	$report = bsc_acquisition_report( $start, $today );
	$r1     = $report['rows'][ $k1 ] ?? array();
	$r2     = $report['rows'][ $k2 ] ?? array();
	cap05_check( 3 === ( $r1['orders'] ?? 0 ) && 250000.0 === (float) ( $r1['net'] ?? 0 ), 'pieza 1: tres pagos acreditados, el pendiente no cuenta' );
	cap05_check( 1 === $r1['new_buyers'] && 1 === $r1['returning'] && 1 === $r1['unknown_buyer'], 'pieza 1: una nueva, una recurrente y una sin dato' );
	cap05_check( null === $r1['margin'] && 1 === $r1['margin_missing'], 'pieza 1: falta un costo, margen sin dato y nunca cero' );
	cap05_check( 2 === $r1['sessions'] && null === $r1['conversion'] && null === $r1['per_session'], 'pieza 1: dos sesiones, muestra insuficiente para tasas' );
	cap05_check( null === $r1['conversations'], 'conversaciones sin dato propio' );
	cap05_check( 1 === $r2['orders'] && 80000.0 === (float) $r2['net'] && 1 === $r2['new_buyers'] && 40000.0 === (float) $r2['margin'], 'pieza 2: neto y margen descuentan la devolución y el costo' );
	cap05_check( 0 === $r2['sessions'], 'pieza 2: cero sesiones medidas, distinto de sin dato' );
	cap05_check( ( $report['rows'][ BSC_ACQUISITION_UNREGISTERED ]['orders'] ?? 0 ) >= 1 && null === $report['rows'][ BSC_ACQUISITION_NONE ]['sessions'], 'campaña sin registro agrupada; sin campaña no inventa sesiones' );
	cap05_check( $report['with_piece'] >= 5 && $report['paid'] >= $report['with_piece'], 'cobertura: pagos con campaña sobre pagos acreditados' );

	// Muestra mínima: con 30 sesiones aparecen las tasas.
	$fake = (array) get_option( BSC_ACQUISITION_OPTION, array() );
	$fake[ $today ][ $k1 ]['desktop'] = BSC_ACQUISITION_MIN_SESSIONS;
	update_option( BSC_ACQUISITION_OPTION, $fake, false );
	$r1 = bsc_acquisition_report( $start, $today )['rows'][ $k1 ];
	cap05_check( 32 === $r1['sessions'] && 9.4 === $r1['conversion'] && 7812.5 === $r1['per_session'], 'con muestra suficiente: pedidos y venta por sesión' );

	delete_option( BSC_ACQUISITION_SWITCH );
	cap05_check( null === bsc_acquisition_report( $start, $today )['rows'][ $k1 ]['sessions'], 'medición apagada: sesiones sin dato' );

	// Ensayo de agotado: la pieza que lleva a un producto agotado se marca para retirar.
	cap05_check( 'ok' === $report['rows'][ $k1 ]['state'], 'destino disponible' );
	$with_cost->set_stock_status( 'outofstock' );
	$with_cost->save();
	$after = bsc_acquisition_report( $start, $today );
	cap05_check( 'retire' === $after['rows'][ $k1 ]['state'] && 'ok' === $after['rows'][ $k2 ]['state'], 'producto agotado: la pieza se marca para retirar' );
	cap05_check( is_string( bsc_campaign_make_link( array( 'channel' => 'instagram', 'campaign' => $cap, 'content' => 'reel-3', 'destination' => 'product', 'destination_value' => (string) $with_cost->get_id() ) ) ), 'no se puede crear otra pieza hacia el agotado' );

	// Informe y CSV sin datos personales.
	$csv  = bsc_acquisition_csv_rows( $after, true );
	$flat = (string) wp_json_encode( $csv );
	cap05_check( count( $csv ) === count( $after['rows'] ) + 1 && ! str_contains( $flat, '@' ) && ! str_contains( $flat, 'example.test' ), 'CSV agregado sin correos' );
	if ( ! function_exists( 'bsc_get_report_tabs' ) ) {
		require_once get_template_directory() . '/admin/bsc-admin-ui.php';
		require_once get_template_directory() . '/admin/bsc-reports-page.php';
	}
	ob_start();
	bsc_reports_tab_captacion();
	$html = (string) ob_get_clean();
	cap05_check( str_contains( $html, $cap . ' · reel-1' ) && str_contains( $html, 'Retirar' ) && str_contains( $html, 'sin dato' ) && ! str_contains( $html, 'example.test' ), 'la pestaña muestra piezas, retiro y sin dato, sin correos' );
	cap05_check( ! str_contains( $html, 'Margen bruto</th>' ), 'sin permiso financiero no se muestra el margen' );
	cap05_check( ! str_contains( $html, 'style="' ), 'la pestaña no usa estilos en línea' );
	cap05_check( isset( bsc_get_report_tabs()['captacion'] ), 'pestaña registrada en Informes' );
} catch ( Throwable $error ) {
	cap05_check( false, 'excepción: ' . get_class( $error ) . ' ' . $error->getMessage() );
} finally {
	if ( $cost_hook ) {
		remove_filter( 'bsc_acquisition_line_cost', $cost_hook, 10 );
	}
	foreach ( $orders as $id ) {
		$order = wc_get_order( $id );
		if ( $order ) {
			foreach ( $order->get_refunds() as $refund ) {
				$refund->delete( true );
			}
			$order->delete( true );
		}
	}
	foreach ( $products as $id ) {
		$product = wc_get_product( $id );
		if ( $product ) {
			$product->delete( true );
		}
	}
	foreach ( $terms as $id ) {
		if ( get_term( (int) $id, 'product_cat' ) ) {
			wp_delete_term( (int) $id, 'product_cat' );
		}
	}
	foreach ( $episodes ?? array() as $episode ) {
		if ( is_string( $episode ) && '' !== $episode ) {
			delete_transient( 'bsc_acq_' . $episode );
			delete_transient( 'bsc_fn_' . $episode );
		}
	}
	foreach ( $options as $name => $value ) {
		if ( null === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value, false );
		}
	}
}
echo "Resumen: $pass PASS, $fail FAIL\n";
exit( $fail ? 1 : 0 );
