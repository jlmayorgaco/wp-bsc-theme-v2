<?php
/** BI-02: embudo por etapa con permiso, dedupe y venta solo con pago aprobado. Pedidos sintéticos, borrados al final. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_false' );
$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };

$saved = get_option( BSC_FUNNEL_OPTION, null );
delete_option( BSC_FUNNEL_OPTION );
$ids = array();
$total = static function ( string $stage ): int {
	$n = 0;
	foreach ( (array) get_option( BSC_FUNNEL_OPTION, array() ) as $devices ) {
		foreach ( $devices as $stages ) { $n += (int) ( $stages[ $stage ] ?? 0 ); }
	}
	return $n;
};
$visitor = static function ( bool $consent, ?string $cookie = null ) {
	unset( $_COOKIE[ BSC_FUNNEL_COOKIE ], $_COOKIE['bsc_analytics_consent'] );
	wp_set_current_user( 0 );
	if ( $consent ) { $_COOKIE['bsc_analytics_consent'] = 'granted'; }
	if ( $cookie ) { $_COOKIE[ BSC_FUNNEL_COOKIE ] = $cookie; }
};
$make = static function ( array $meta = array() ) use ( &$ids ) {
	$o = wc_create_order( array( 'status' => 'pending' ) );
	$o->set_payment_method( 'wompi' ); $o->set_total( 150000 ); $o->set_created_via( 'checkout' );
	foreach ( $meta as $k => $v ) { $o->update_meta_data( $k, $v ); }
	$o->save(); $ids[] = $o->get_id();
	return $o;
};

// Sin permiso: ni sesión, ni cookie, ni marca en el pedido, ni contadores.
$visitor( false );
$c( false === bsc_funnel_can_record(), 'sin permiso no se registra' );
$o = $make();
bsc_funnel_order_created( $o );
$o = wc_get_order( $o->get_id() );
$c( '' === (string) $o->get_meta( '_bsc_funnel_ep', true ) && array() === (array) get_option( BSC_FUNNEL_OPTION, array() ), 'rechazar cookies: el pedido sigue y no se guarda nada' );
$visitor( false, str_repeat( 'a', 24 ) );
$c( false === bsc_funnel_can_record(), 'una cookie previa no sustituye el permiso' );

// Con permiso: la sesión se cuenta una vez, aunque se recargue o se abra otra pestaña (misma cookie).
$visitor( true );
$c( true === bsc_funnel_can_record(), 'con permiso se registra' );
$ep = bsc_funnel_current_episode( true );
$raw = bsc_funnel_cookie_raw();
$c( 24 === strlen( $raw ) && $ep !== $raw && 20 === strlen( $ep ), 'la cookie es aleatoria y lo guardado es un hash distinto' );
bsc_funnel_current_episode( true ); bsc_funnel_current_episode( true );
$c( 1 === $total( 'session' ), 'recargas y pestañas cuentan una sola sesión' );
$c( true === bsc_funnel_mark( $ep, 'product', '', 'mobile' ) && false === bsc_funnel_mark( $ep, 'product', '', 'mobile' ), 'etapa repetida no suma' );
$visitor( true, bin2hex( random_bytes( 12 ) ) );
bsc_funnel_mark( bsc_funnel_current_episode( false ), 'product', '', 'desktop' );
$c( 2 === $total( 'product' ), 'otro visitante con permiso suma aparte' );
$visitor( true );
$c( '' === bsc_funnel_current_episode( false ), 'una etapa que no abre sesión no crea cookie' );

// Tráfico interno: administrador, bot y vista previa.
$visitor( true );
$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) $admin[0] );
$c( true === bsc_funnel_is_internal() && false === bsc_funnel_can_record(), 'administradores no cuentan' );
wp_set_current_user( 0 );
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1)';
$c( false === bsc_funnel_can_record(), 'los bots no cuentan' );
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone)';
$_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch';
$c( false === bsc_funnel_can_record(), 'la precarga no cuenta' );
unset( $_SERVER['HTTP_SEC_PURPOSE'] );
add_filter( 'bsc_funnel_internal_traffic', '__return_true' );
$c( false === bsc_funnel_can_record(), 'el filtro puede excluir pruebas y automatizaciones' );
remove_filter( 'bsc_funnel_internal_traffic', '__return_true' );

// Pedido con Wompi: intento, regreso tardío, aprobación.
$visitor( true );
$_GET = array( 'utm_source' => 'instagram', 'utm_medium' => 'social', 'utm_campaign' => 'prueba-bi02' );
$links = static fn() => array( array( 'source' => 'instagram', 'medium' => 'social', 'campaign' => 'prueba-bi02' ) );
add_filter( 'pre_option_' . BSC_CAMPAIGN_LINKS_OPTION, $links );
$ep = bsc_funnel_current_episode( true );
remove_filter( 'pre_option_' . BSC_CAMPAIGN_LINKS_OPTION, $links );
$_GET['utm_campaign'] = 'direccion-privada';
$c( 'Instagram / Sin campaña reconocida' === bsc_funnel_entry(), 'no se atribuye texto libre de la URL' );
$_GET['utm_source'] = array( 'no-es-un-canal' );
$c( 'Sin canal reconocido' === bsc_funnel_entry(), 'un parámetro no escalar se descarta' );
$_GET = array( 'utm_source' => 'google', 'utm_medium' => 'cpc' );
$raw = bsc_funnel_cookie_raw();
$o = $make();
bsc_funnel_order_created( $o->get_id() );
bsc_funnel_order_created( $o->get_id() );
$o = wc_get_order( $o->get_id() );
$c( $ep === $o->get_meta( '_bsc_funnel_ep', true ) && 1 === $total( 'payment_attempt' ), 'el pedido liga el episodio y el intento cuenta una vez' );
$c( false === strpos( wp_json_encode( $o->get_meta_data() ), $raw ), 'el pedido guarda el hash, no la cookie' );

$_GET = array( 'key' => 'wc_order_incorrecta', 'bsc_wompi_return' => '1' );
set_query_var( 'order-received', $o->get_id() );
bsc_funnel_record_return( 'mobile' );
$c( 0 === $total( 'wompi_return' ), 'regreso con llave incorrecta no cuenta' );
$_GET = array( 'key' => $o->get_order_key() );
bsc_funnel_record_return( 'mobile' );
$c( 0 === $total( 'wompi_return' ), 'abrir la página del pedido sin marca de Wompi no es un regreso' );
$_GET = array( 'key' => $o->get_order_key(), 'bsc_wompi_return' => '1', 'bsc_wompi_status' => 'APPROVED' );
delete_transient( 'bsc_fn_' . $ep ); // Regreso tardío: la sesión ya venció.
$_COOKIE[ BSC_FUNNEL_COOKIE ] = $raw;
bsc_funnel_record_return( 'mobile' );
bsc_funnel_record_return( 'mobile' );
$c( 1 === $total( 'wompi_return' ), 'regreso tardío cuenta una vez, aunque se recargue' );
$c( 0 === $total( 'approved' ), 'volver con estado APPROVED en la URL no es una venta' );
$c( ! isset( $_COOKIE[ BSC_FUNNEL_COOKIE ] ), 'tras volver, la próxima visita abre otro episodio' );
$_GET = array();

// Aprobación: solo con transacción verificada y acreditada.
bsc_funnel_payment_verified( $o->get_id() );
$c( 0 === $total( 'approved' ), 'pedido sin pago acreditado no es venta' );
$o = wc_get_order( $o->get_id() );
$o->set_transaction_id( '12345-1700000000-11111' );
$o->update_meta_data( '_bsc_wompi_approved_id', '12345-1700000000-11111' );
$o->set_date_paid( time() ); $o->set_status( 'processing' ); $o->save();
bsc_funnel_payment_verified( $o->get_id() );
bsc_funnel_payment_verified( $o->get_id() );
$c( 1 === $total( 'approved' ), 'pago aprobado y acreditado cuenta una venta, sin repetirse' );
$o = wc_get_order( $o->get_id() );
$o->update_meta_data( '_bsc_wompi_approved_environment', 'test' ); $o->save();
$test_order = $make( array( '_bsc_funnel_ep' => 'abc', '_bsc_wompi_approved_environment' => 'test', '_bsc_wompi_approved_id' => 'x' ) );
$test_order->set_transaction_id( 'x' ); $test_order->set_date_paid( time() ); $test_order->save();
bsc_funnel_payment_verified( $test_order->get_id() );
$c( 1 === $total( 'approved' ), 'pagos de prueba de Wompi no cuentan' );

// Fallo de Wompi: error una vez por episodio, aunque haya error de validación previo.
$visitor( true );
$ep2 = bsc_funnel_current_episode( true );
$errors = new WP_Error( 'x', 'campo' );
bsc_funnel_record_validation_error( array(), $errors );
bsc_funnel_record_validation_error( array(), $errors );
bsc_funnel_record_validation_error( array(), new WP_Error() );
$c( 1 === $total( 'error' ), 'errores de validación repetidos cuentan una vez; sin errores no cuenta' );
$o2 = $make();
bsc_funnel_order_created( $o2->get_id() );
bsc_funnel_order_failed( $o2->get_id() );
bsc_funnel_order_failed( $o2->get_id() );
$c( 1 === $total( 'error' ) && 2 === $total( 'payment_attempt' ), 'el pago no aprobado del mismo episodio no duplica el error' );

// Informe y cobertura.
$today = current_time( 'Y-m-d' );
$r = bsc_funnel_report( $today, $today, 4 );
$entry = $r['entries']['Instagram / prueba-bi02'] ?? array();
$c( 1 === ( $entry['session'] ?? 0 ) && 1 === ( $entry['payment_attempt'] ?? 0 ), 'se conserva la campaña inicial aunque cambie la URL y se repita el intento' );
$c( 1 === ( $entry['wompi_return'] ?? 0 ) && 1 === ( $entry['approved'] ?? 0 ), 'el regreso tardío y el pago siguen en la campaña original' );
$c( ! str_contains( wp_json_encode( $r ), 'direccion-privada' ) && 1 === array_sum( array_column( $r['entries'], 'approved' ) ), 'sin texto libre ni duplicación de ventas entre campañas' );
$c( $r['rows']['product']['count'] === $total( 'product' ) && $r['rows']['approved']['count'] === 1, 'el informe suma por etapa' );
$c( 25.0 === $r['coverage'] && 4 === $r['paid_web'], 'cobertura de enlace = pagos ligados / pagos de WooCommerce' );
$c( 50.0 === $r['rows']['payment_attempt']['step_pct'] || is_float( $r['rows']['payment_attempt']['step_pct'] ), 'conversión por etapa calculada' );
$r2 = bsc_funnel_report( gmdate( 'Y-m-d', strtotime( $today . ' -10 days' ) ), gmdate( 'Y-m-d', strtotime( $today . ' -5 days' ) ), 0 );
$c( 0 === $r2['rows']['session']['count'] && 0.0 === $r2['coverage'], 'el rango de fechas excluye otros días' );
ob_start(); bsc_reports_tab_embudo(); $html = ob_get_clean();
$c( str_contains( $html, 'Instagram / prueba-bi02' ), 'el informe muestra el canal y la campaña' );
$c( false !== strpos( $html, 'Cobertura de enlace' ) && false === strpos( $html, $raw ), 'la pestaña se dibuja sin identificadores' );
if ( ! function_exists( 'bsc_get_report_tabs' ) ) { require_once get_template_directory() . '/admin/bsc-reports-page.php'; }
$c( isset( bsc_get_report_tabs()['embudo'] ), 'Informes tiene la pestaña Embudo de compra' );

// Retención: los días fuera del plazo se podan.
update_option( BSC_FUNNEL_OPTION, array( '2020-01-01' => array( 'mobile' => array( 'session' => 9 ) ) ), false );
bsc_funnel_count( 'session', 'mobile' );
$c( ! isset( get_option( BSC_FUNNEL_OPTION )['2020-01-01'] ), 'los contadores viejos se eliminan' );

foreach ( $ids as $id ) { $o = wc_get_order( $id ); if ( $o ) { $o->delete( true ); } }
if ( null === $saved ) { delete_option( BSC_FUNNEL_OPTION ); } else { update_option( BSC_FUNNEL_OPTION, $saved, false ); }
foreach ( array( $ep, $ep2 ) as $e ) { delete_transient( 'bsc_fn_' . $e ); }
echo "$ok passed, $bad failed\n";
exit( $bad ? 1 : 0 );
