<?php
/** DEM-05: descuento de primera compra. Datos sinteticos (@example.invalid) que se borran al final; sin envios. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
defined( 'DISABLE_WP_CRON' ) || define( 'DISABLE_WP_CRON', true );
$GLOBALS['bsc_mail_to'] = array();
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_wp_mail', static function ( $null, $atts ) { $GLOBALS['bsc_mail_to'][] = wp_json_encode( $atts['to'] ?? '' ); return true; }, PHP_INT_MAX, 2 );
add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
add_filter( 'wp_die_ajax_handler', static fn() => static function () { throw new RuntimeException( 'wp_die' ); }, PHP_INT_MAX );

$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };
function bsc_t_submit( array $post ): array {
	delete_transient( bsc_rate_limit_key( 'newsletter' ) );
	$_POST = $post + array( 'nonce' => wp_create_nonce( 'bsc_ajax_action' ) );
	$_REQUEST = $_POST;
	ob_start();
	try { bsc_newsletter_subscribe(); } catch ( RuntimeException $e ) { /* wp_die tras el JSON */ }
	$json = json_decode( (string) ob_get_clean(), true );
	return is_array( $json ) ? $json : array();
}
function bsc_t_coupons(): array {
	return get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_bsc_fpo' ) );
}
function bsc_t_order( string $email, int $user = 0, string $status = 'processing' ) {
	$o = wc_create_order( array( 'status' => 'pending', 'customer_id' => $user ) );
	$o->set_billing_email( $email );
	$o->set_total( 90000 );
	$o->set_payment_method( 'wompi' );
	$o->set_transaction_id( 'DEM05-' . $o->get_id() );
	$o->update_meta_data( '_bsc_wompi_approved_id', $o->get_transaction_id() );
	$o->set_date_paid( time() );
	$o->save();
	$o->update_status( $status );
	return $o;
}

$orig_flag = get_option( 'bsc_first_purchase_offer_enabled', null );
$orig_subs = get_option( 'bsc_newsletter_subscribers', array() );
$orders = array(); $products = array(); $users = array();
$_SERVER['REMOTE_ADDR'] = '203.0.113.88';
wp_set_current_user( 0 );

try {
	$c( ! bsc_t_coupons(), 'no hay cupones de oferta previos en la base local' );
	if ( $bad ) {
		exit( 2 );
	}

	// 1. Apagado por defecto.
	delete_option( 'bsc_first_purchase_offer_enabled' );
	$c( false === bsc_first_purchase_offer_enabled(), 'apagado por defecto' );
	$c( false === has_action( 'wp_footer', 'bsc_fpo_render_bar' ), 'sin ganchos visibles al arrancar apagado' );
	ob_start(); bsc_fpo_render_inline(); bsc_fpo_render_bar(); $c( '' === trim( ob_get_clean() ), 'apagado: no pinta nada' );
	$r = bsc_t_submit( array( 'email' => 'qa-fpo-off@example.invalid', 'bsc_first_purchase_offer' => 1, 'bsc_fpo_consent' => 1 ) );
	$c( ! empty( $r['success'] ) && empty( $r['data']['coupon'] ) && 0 === count( bsc_t_coupons() ), 'apagado: la Newsletter no crea cupon' );
	$row = array_values( array_filter( bsc_newsletter_get_subscribers(), static fn( $s ) => 'qa-fpo-off@example.invalid' === $s['email'] ) );
	$c( 1 === count( $row ) && 'newsletter-form' === $row[0]['source'], 'apagado: el flujo de la Newsletter queda igual' );

	// 2. Encendido.
	update_option( 'bsc_first_purchase_offer_enabled', 1 );
	$r = bsc_t_submit( array( 'email' => 'qa-fpo-on@example.invalid', 'bsc_first_purchase_offer' => 1 ) );
	$c( empty( $r['success'] ) && 0 === count( bsc_t_coupons() ), 'sin casilla de autorizacion no hay inscripcion ni cupon' );
	$r = bsc_t_submit( array( 'email' => 'qa-fpo-on@example.invalid', 'bsc_first_purchase_offer' => '1', 'bsc_fpo_consent' => 'no' ) );
	$c( empty( $r['success'] ) && 0 === count( bsc_t_coupons() ), 'un valor negativo no equivale a autorización' );
	$c( ! array_filter( bsc_newsletter_get_subscribers(), static fn( $s ) => 'qa-fpo-on@example.invalid' === $s['email'] ), 'sin casilla no se guarda el correo' );
	$GLOBALS['bsc_mail_to'] = array();
	$r = bsc_t_submit( array( 'email' => 'qa-fpo-on@example.invalid', 'bsc_first_purchase_offer' => 1, 'bsc_fpo_consent' => 1 ) );
	$code = (string) ( $r['data']['coupon']['code'] ?? '' );
	$c( ! empty( $r['success'] ) && 0 === strpos( $code, 'BIENVENIDA-' ), 'con autorizacion se muestra el cupon BIENVENIDA-' );
	$c( false !== strpos( (string) $r['data']['message'], $code ), 'el cupon se muestra en pantalla' );
	$c( ! array_filter( $GLOBALS['bsc_mail_to'], static fn( $to ) => false !== strpos( $to, 'qa-fpo-on' ) ), 'el cupon no se envia por correo a la persona' );
	$cp = new WC_Coupon( $code );
	$issued_id = $cp->get_id();
	$c( 'percent' === $cp->get_discount_type() && 10.0 === (float) $cp->get_amount(), 'cupon de porcentaje segun la configuracion' );
	$c( 1 === $cp->get_usage_limit() && 1 === $cp->get_usage_limit_per_user(), 'un solo uso y uno por persona' );
	$c( array( 'qa-fpo-on@example.invalid' ) === $cp->get_email_restrictions(), 'restringido al correo' );
	$days = ( $cp->get_date_expires()->getTimestamp() - time() ) / DAY_IN_SECONDS;
	$c( $days > 14 && $days <= 15.01, 'vence a los 15 dias' );
	$sub = array_values( array_filter( bsc_newsletter_get_subscribers(), static fn( $s ) => 'qa-fpo-on@example.invalid' === $s['email'] ) );
	$c( 1 === count( $sub ) && $sub[0]['consent'] && 'first-purchase-offer' === $sub[0]['source'], 'inscripcion guardada con consentimiento y origen' );

	// 3. Segunda inscripcion del mismo correo: no se duplica ni se vuelve a mostrar.
	$r = bsc_t_submit( array( 'email' => 'QA-FPO-ON@example.invalid', 'bsc_first_purchase_offer' => 1, 'bsc_fpo_consent' => 1 ) );
	$c( 1 === count( bsc_t_coupons() ) && false === strpos( (string) ( $r['data']['message'] ?? '' ), 'BIENVENIDA-' ), 'mismo correo: un solo cupon y no se repite el codigo' );

	// 4. Quien ya compro no recibe cupon.
	$orders[] = bsc_t_order( 'qa-fpo-buyer@example.invalid' );
	wp_cache_flush();
	$r = bsc_t_submit( array( 'email' => 'qa-fpo-buyer@example.invalid', 'bsc_first_purchase_offer' => 1, 'bsc_fpo_consent' => 1 ) );
	$c( ! empty( $r['success'] ) && empty( $r['data']['coupon'] ) && 1 === count( bsc_t_coupons() ), 'con pedido pagado no se emite cupon' );

	// 5. Validacion en el pago.
	$coupon = new WC_Coupon( $code );
	$c( true === apply_filters( 'woocommerce_coupon_is_valid', true, $coupon ), 'cupon valido sin compras previas' );
	$orders[] = bsc_t_order( 'qa-fpo-on@example.invalid' );
	wp_cache_flush();
	$threw = false;
	try { apply_filters( 'woocommerce_coupon_is_valid', true, $coupon ); } catch ( Exception $e ) { $threw = 100 === $e->getCode(); }
	$c( $threw, 'cupon invalido cuando el correo ya tiene un pedido pagado' );
	$c( ! bsc_fpo_has_paid_orders( 'qa-fpo-nuevo@example.invalid' ), 'correo sin pedidos pagados es elegible' );

	// 6. Cuenta con pedidos pagados: no ve la invitacion; sin pedidos si.
	$uid = wp_create_user( 'qa_fpo_user', wp_generate_password(), 'qa-fpo-user@example.invalid' ); $users[] = $uid;
	wp_set_current_user( $uid );
	wp_cache_flush();
	$c( bsc_fpo_should_render(), 'cliente logueado sin compras ve la invitacion' );
	$orders[] = bsc_t_order( 'otro-correo-qa@example.invalid', $uid );
	wp_cache_flush();
	$c( ! bsc_fpo_should_render(), 'cliente logueado con pedido pagado no ve la invitacion' );
	$c( 'ineligible' === bsc_fpo_issue_coupon( 'qa-fpo-alternate@example.invalid' )['status'], 'una cuenta con compras no obtiene el cupón con otro correo' );
	wp_set_current_user( 0 );
	update_option( 'bsc_first_purchase_offer_enabled', 0 );
	$c( ! bsc_fpo_should_render(), 'al apagar vuelve a no mostrarse' );
	update_option( 'bsc_first_purchase_offer_enabled', 1 );

	// 7. Tope del descuento segun el subtotal del carrito.
	wc_load_cart();
	$p = new WC_Product_Simple(); $p->set_name( 'QA fpo' ); $p->set_regular_price( '1000000' ); $p->set_status( 'publish' ); $p->save(); $products[] = $p->get_id();
	WC()->cart->empty_cart();
	WC()->cart->add_to_cart( $p->get_id(), 1 );
	$capped = (float) ( new WC_Coupon( $code ) )->get_amount();
	$c( $capped > 4.9 && $capped <= 5.0, 'tope de 50.000 sobre 1.000.000 baja el porcentaje a 5%' );
	WC()->cart->empty_cart();
	$p2 = new WC_Product_Simple(); $p2->set_name( 'QA fpo barato' ); $p2->set_regular_price( '100000' ); $p2->set_status( 'publish' ); $p2->save(); $products[] = $p2->get_id();
	WC()->cart->add_to_cart( $p2->get_id(), 1 );
	$c( 10.0 === (float) ( new WC_Coupon( $code ) )->get_amount(), 'bajo el tope se mantiene el 10%' );
	WC()->cart->empty_cart();

	// 8. Medicion: solo agregados.
	$m = bsc_fpo_metrics();
	$c( 1 === $m['issued'] && 1 === $m['converted'] && 100.0 === $m['rate'], 'medicion: 1 inscripcion con cupon terminada en compra pagada' );
	$c( ! array_key_exists( 'emails', $m ), 'la medicion no expone correos' );
	$orders[1]->update_status( 'shipped' );
	wp_cache_flush();
	$c( bsc_fpo_has_paid_orders( 'qa-fpo-on@example.invalid' ) && 1 === bsc_fpo_metrics()['converted'], 'el despacho conserva la compra y la exclusión' );
	$orders[1]->set_date_created( time() - DAY_IN_SECONDS );
	$orders[1]->save();
	$c( 1 === bsc_fpo_metrics()['converted'], 'un pedido anterior pagado tras la inscripción cuenta por fecha de pago' );
} catch ( Throwable $e ) {
	$c( false, 'excepcion: ' . $e->getMessage() );
}

// Limpieza.
foreach ( $orders as $o ) { wc_get_order( $o->get_id() )->delete( true ); }
foreach ( $products as $id ) { wp_delete_post( $id, true ); }
if ( ! empty( $issued_id ) ) { wp_delete_post( $issued_id, true ); }
foreach ( $users as $id ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $id ); }
update_option( 'bsc_newsletter_subscribers', $orig_subs, false );
null === $orig_flag ? delete_option( 'bsc_first_purchase_offer_enabled' ) : update_option( 'bsc_first_purchase_offer_enabled', $orig_flag );
echo "Resultado: $ok pasan, $bad fallan" . PHP_EOL;
exit( $bad ? 1 : 0 );
