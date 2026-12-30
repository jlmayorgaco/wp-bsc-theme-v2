<?php
/** php -n tests/order-attribution.php. Synthetic fields, no persistence or external requests. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
$checks = 0;
$additional_consent = true;
$inline = array();

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function apply_filters( $key, $value ) { return $value; }
function home_url( $path = '' ) { return 'https://shop.example.test' . $path; }
function wp_parse_url( $url, $type = -1 ) { return parse_url( $url, $type ); }
function wp_slash( $value ) { return $value; }
function wp_unslash( $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( $value ); }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function wp_has_consent( $category ) { return $GLOBALS['additional_consent']; }
function wp_script_is( $name, $state ) { return 'wc-order-attribution' === $name; }
function wc_string_to_bool( $value ) { return (bool) $value; }
function wp_add_inline_script( $name, $script, $when ) { $GLOBALS['inline'][ $when ] = $script; }
function assert_origin( bool $result, string $message ): void {
	if ( ! $result ) {
		throw new RuntimeException( $message );
	}
	echo "PASS $message\n";
	++$GLOBALS['checks'];
}

require dirname( __DIR__ ) . '/inc/analytics/consent.php';
require dirname( __DIR__ ) . '/inc/analytics/ga4.php';
require dirname( __DIR__ ) . '/inc/analytics/metrics.php';

$fields = array(
	'source_type'        => 'utm',
	'utm_medium'         => 'paid_social',
	'utm_source'         => 'instagram',
	'utm_campaign'       => 'catalogo_dic',
	'utm_id'             => '120000000000000001',
	'utm_content'        => 'video_a',
	'utm_term'           => 'piel seca',
	'session_entry'      => home_url( '/shop/?utm_source=instagram&nonce=fixture#fragment' ),
	'referrer'           => 'https://social.example.test/path/?contact=fixture',
	'session_start_time' => '2026-12-29 04:30:00',
	'session_count'      => '3',
	'session_pages'      => '5',
	'user_agent'         => 'unexpected',
);
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Test browser';
$_GET = array();
assert_origin( false === bsc_order_attribution_default( true ) && str_contains( $inline['before'], 'true' ) && isset( $inline['after'] ), 'Shared HTML has tracking off until the browser checks consent' );
assert_origin( false === bsc_order_attribution_default( false ) && str_contains( $inline['before'], 'false' ), 'An upstream veto is preserved' );

final class OrderTrackingRequest {
	public array $data = array();
	public function get_param( $name ) { return $this->data[ $name ]; }
	public function set_param( $name, $value ) { $this->data[ $name ] = $value; }
}
$request = new OrderTrackingRequest();
$namespace = 'woocommerce/order-attribution';
foreach ( array( '', 'denied', 'granted!', array( 'granted' ) ) as $choice ) {
	$_COOKIE = array( 'bsc_analytics_consent' => $choice, 'bsc_meta_consent' => 'granted' );
	assert_origin( ! bsc_ga4_has_consent() && ! bsc_metrics_activity_allowed(), 'No implicit analytics permission from an ad preference or malformed cookie' );
	// Any attempt to read or write metrics storage here fails the standalone test.
	bsc_metrics_record_frontend_context();
	bsc_metrics_record_search( 'protector solar', 4 );
	bsc_metrics_record_add_to_cart_from_hook( 'abc', 345, 2 );
	$_POST = array( 'billing_city' => 'Example', 'payment_method' => 'wompi', 'wc_order_attribution_utm_source' => 'instagram' );
	bsc_filter_checkout_attribution();
	assert_origin( array( 'billing_city' => 'Example', 'payment_method' => 'wompi' ) === $_POST, 'Only attribution fields removed from stale classic checkout' );
	$request->data['extensions'] = array( 'shipping' => array( 'preserved' ), $namespace => $fields );
	bsc_filter_store_attribution( null, $request );
	assert_origin( array( 'shipping' => array( 'preserved' ) ) === $request->data['extensions'], 'Store API retains unrelated extensions' );
}

$_COOKIE = array( 'bsc_analytics_consent' => 'granted', 'bsc_meta_consent' => 'denied' );
assert_origin( bsc_ga4_has_consent() && bsc_metrics_activity_allowed() && ! bsc_meta_has_consent(), 'Analytics independent of Meta' );
$additional_consent = false;
assert_origin( ! bsc_clean_order_attribution( $fields ), 'A separate consent integration can veto attribution' );
$additional_consent = true;
$clean = bsc_clean_order_attribution( $fields );
assert_origin( 'instagram' === $clean['utm_source'] && 'paid_social' === $clean['utm_medium'] && 'video_a' === $clean['utm_content'], 'Campaign and creative match the sample link' );
assert_origin( $fields['utm_id'] === $clean['utm_id'], 'Long platform campaign IDs remain valid' );
assert_origin( home_url( '/shop/' ) === $clean['session_entry'] && 'https://social.example.test/' === $clean['referrer'], 'Entry and referring origin omit credentials, queries and fragments' );
assert_origin( $clean['user_agent'] === $_SERVER['HTTP_USER_AGENT'], 'Posted device details are ignored' );
foreach ( $fields as $key => $value ) {
	$_POST[ 'wc_order_attribution_' . $key ] = $value;
}
bsc_filter_checkout_attribution();
$request->data['extensions'] = array( $namespace => $fields );
bsc_filter_store_attribution( null, $request );
$extension = $request->data['extensions'][ $namespace ];
assert_origin( $_POST['wc_order_attribution_utm_campaign'] === $clean['utm_campaign'] && $clean === array_filter( $extension, static fn( $value ) => '(none)' !== $value ), 'Classic and Store API sanitize the same campaign' );
assert_origin( '(none)' === $extension['utm_creative_format'] && 16 === count( $extension ), 'Absent optional keys use the native empty placeholder' );

foreach ( array(
	'utm_content' => '+57 300 000 0011',
	'utm_term'    => 'person%40example.invalid',
	'utm_source'  => 'https://example.invalid/?key=fixture',
	'utm_medium'  => array( 'x' ),
	'referrer'    => 'https://person:password@example.invalid/',
	'session_entry' => home_url( '/checkout/order-pay/123/?key=example' ),
	'source_type' => 'admin',
	'other'       => 'private',
) as $key => $bad ) {
	assert_origin( ! bsc_clean_order_attribution( array( $key => $bad ) ), "Invalid field ignored: $key" );
}
foreach ( array( 'utm_content' => '+57 300 000 0011', 'utm_term' => 'person%40example.invalid', 's' => '300-000-0011', 'phone' => 'private', 'utm_source' => array( 'private' ) ) as $key => $bad ) {
	$_GET = array( $key => $bad );
	assert_origin( bsc_analytics_sensitive_request(), "Pixel and referrer suppressed: $key" );
}
$_GET = array( 'utm_id' => '120000000000000001', 'utm_source' => 'instagram', 'fbclid' => 'Demo1234567890abc' );
assert_origin( ! bsc_analytics_sensitive_request(), 'Valid social campaign parameters are safe' );

foreach ( array( 'person@example.invalid', 'tel +57 (300) 000 0011', 'user%40example.invalid', 'https://shop.example.test/path/?key=demo' ) as $query ) {
	assert_origin( '' === bsc_metrics_normalize_query( $query ), 'Contact search neither stored nor displayed' );
	bsc_metrics_record_search( $query, 0 );
}
assert_origin( '345' === bsc_metrics_normalize_query( ' 345 ' ) && 'dr melaxin' === bsc_metrics_normalize_query( 'Dr   Melaxin' ), 'Normal product searches remain measurable' );
echo "Order attribution checks passed: $checks\n";
