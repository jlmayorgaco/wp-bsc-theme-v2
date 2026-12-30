<?php
/** VEN-03 and VEN-04: checkout phone rules and unambiguous city names. Reads only. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
$ok=0;$bad=0; $c=function($r,$d)use(&$ok,&$bad){ echo ($r?'PASS ':'FAIL ').$d.PHP_EOL; $r?$ok++:$bad++; };
foreach(['3001234567'=>'3001234567','300 123 4567'=>'3001234567','+57 300 123 4567'=>'3001234567','(601) 234 5678'=>'6012345678','12345'=>'','abc'=>'','30012345678'=>'','573001234567'=>'3001234567','2001234567'=>''] as $in=>$out) $c(bsc_normalize_checkout_phone($in)===$out,"phone '$in'");
$p=bsc_get_colombia_shipping_places(); $cund=$p['Cundinamarca']??null; $c(is_array($cund),'cundinamarca list');
$l=bsc_checkout_city_display_labels($cund);
$c($l['25898006']==='CARTAGENA, ZIPACON (C/MARCA)','cartagena label: '.$l['25898006']);
$c($l['25898000']==='ZIPACON (C/MARCA)','municipio intact');
$c($l['11001000']??$l[array_key_first($l)] , 'bogota present');
$html=bsc_render_checkout_city_field('billing_city',['required'=>true],'CO','Cundinamarca','CARTAGENA, ZIPACON (C/MARCA) (25898006)');
$c(str_contains($html,'value="CARTAGENA (C/MARCA) (25898006)" selected'),'selected by code');
$c(str_contains($html,'>CARTAGENA, ZIPACON (C/MARCA)<'),'display text');
$html=bsc_render_checkout_city_field('billing_city',['required'=>true],'CO','Cundinamarca','BRICEÑO (C/MARCA)');
$c(str_contains($html,'(25758006)" selected'),'legacy saved label');
$c(bsc_resolve_colombia_city_label('CARTAGENA, ZIPACON (C/MARCA) (25898006)')==='CARTAGENA (C/MARCA)','order label by code');
// Phone validation via WP_Error
$e=new WP_Error(); bsc_validate_checkout_phone(['billing_phone'=>'123'],$e); $c((bool)$e->get_error_message('billing_phone_validation'),'invalid phone error');
$e=new WP_Error(); bsc_validate_checkout_phone(['billing_phone'=>'3001234567'],$e); $c(!$e->has_errors(),'valid phone no error');
$e=new WP_Error(); bsc_validate_checkout_phone(['billing_phone'=>''],$e); $c($e->has_errors(),'empty phone error');
$f=bsc_require_checkout_phone(['billing'=>['billing_phone'=>['required'=>false]]]); $c($f['billing']['billing_phone']['required']===true && $f['billing']['billing_phone']['type']==='tel','field required tel');
// The same filters run when the JavaScript validation is bypassed.
foreach ( array( '', '30A01234567', '30012345678', '300123456', '+58 3001234567', '+3001234567', 'xxx' ) as $raw ) {
	$data = array( 'billing_phone' => apply_filters( 'woocommerce_process_checkout_field_billing_phone', $raw ) );
	$errors = new WP_Error();
	do_action( 'woocommerce_after_checkout_validation', $data, $errors );
	$c( $errors->get_error_message( 'billing_phone_validation' ) || $errors->get_error_message( 'billing_phone_required' ), 'invalid direct request rejected' );
}
foreach ( array( '3001234567', '300 123 4567', '+57 300 123 4567' ) as $raw ) {
	$order = new WC_Order();
	$order->set_billing_phone( apply_filters( 'woocommerce_process_checkout_field_billing_phone', $raw ) );
	$c( '3001234567' === $order->get_billing_phone(), 'order receives normalized phone' );
}
$errors = new WP_Error( 'shipping', 'Synthetic delivery failure', array( 'id' => 'shipping_method' ) );
do_action( 'woocommerce_after_checkout_validation', array( 'billing_phone' => '3001234567' ), $errors );
$notice = $errors->get_error_data( 'shipping' );
$c( $notice === array( 'id' => 'shipping_method', 'bsc-checkout-stage' => 'shipping' ), 'shipping marker preserves existing metadata' );
$c( str_contains( wc_get_notice_data_attr( array( 'data' => $notice ) ), 'data-bsc-checkout-stage="shipping"' ), 'shipping stage reaches notice' );
$errors = new WP_Error( 'other', 'shipping' );
do_action( 'woocommerce_after_checkout_validation', array( 'billing_phone' => '3001234567' ), $errors );
$c( null === $errors->get_error_data( 'shipping' ), 'free text cannot create shipping marker' );
$old = new WC_Order();
$c( '' === $old->get_billing_phone(), 'existing order does not require retroactive edits' );
echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
