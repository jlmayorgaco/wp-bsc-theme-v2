<?php
/** php -n tests/channel-report.php. Deterministic order cohorts, no database or network. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
$checks = 0;
function check_channel( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	++$GLOBALS['checks'];
	echo "PASS $label\n";
}
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function bsc_is_wompi_gateway_id( $method ) { return 'wompi' === $method; }
function get_woocommerce_currency() { return 'COP'; }
function current_user_can( $capability ) { return 'manage_woocommerce' === $capability && ! empty( $GLOBALS['manager'] ); }
function bsc_ga4_get_measurement_id() { return 'G-TEST'; }
function bsc_ga4_api_secret() { return ''; }
function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function number_format_i18n( $number ) { return number_format( $number, 0, ',', '.' ); }
function wp_kses_post( $markup ) { return $markup; }
final class BSC_Growth_Plugin {
	public static function price_html( $value ) { return '$' . number_format_i18n( $value ); }
}
final class WC_Order {
	public string $status = 'pending';
	public array $meta = array();
	public function __construct(
		public string $source, public string $medium, public string $type, public string $device,
		public int $total, public bool $paid, public string $via = 'checkout', public string $currency = 'COP'
	) {}
	public function get_type() { return 'shop_order'; }
	public function get_currency() { return $this->currency; }
	public function get_total() { return $this->total; }
	public function get_created_via() { return $this->via; }
	public function get_date_created() { return new class {
		public function date( $format ) { return '2026-12-01'; }
	}; }
	public function get_date_paid() { return $this->paid ? 1 : null; }
	public function get_payment_method() { return 'wompi'; }
	public function get_transaction_id() { return 'demo'; }
	public function get_items() { return array(); }
	public function has_status( $statuses ) { return in_array( $this->status, (array) $statuses, true ); }
	public function get_meta( $key, $single ) {
		return $this->meta[ $key ] ?? match ( $key ) {
			'_wc_order_attribution_utm_source' => $this->source,
			'_wc_order_attribution_utm_medium' => $this->medium,
			'_wc_order_attribution_device_type' => $this->device,
			'_wc_order_attribution_source_type' => $this->type,
			'_bsc_wompi_approved_id' => $this->paid ? 'demo' : '',
			default => '',
		};
	}
}
final class WC_Order_Refund {
	public function __construct( public int $parent, public int $value ) {}
	public function get_parent_id() { return $this->parent; }
	public function get_amount() { return $this->value; }
	public function get_meta( $key, $single ) { return 1 === $this->parent ? 'accepted' : ''; }
}
function wc_get_orders( $args ) {
	if ( 'shop_order_refund' === $args['type'] ) {
		return array( new WC_Order_Refund( 1, 10000 ), new WC_Order_Refund( 2, 11000 ), new WC_Order_Refund( 4, 5600 ), new WC_Order_Refund( 6, 125 ) );
	}
	$orders = $GLOBALS['orders'];
	// #1 created before the range, #7 paid later. Both matter in different columns.
	unset( $orders[ isset( $args['date_paid'] ) ? 7 : 1 ] );
	return $orders;
}
function wc_get_order( $id ) { return $GLOBALS['orders'][ $id ]; }

require dirname( __DIR__ ) . '/inc/analytics/orders.php';
require dirname( __DIR__ ) . '/inc/analytics/metrics.php';
require dirname( __DIR__ ) . '/plugins/bsc-growth/classes/class-bsc-growth-conversion.php';

foreach ( array(
	array( 'utm', 'instagram', 'paid_social', 'instagram_paid' ),
	array( 'utm', 'ig', 'Social', 'instagram_social' ),
	array( 'utm', 'tiktok', 'social', 'tiktok_social' ),
	array( 'utm', 'tiktok', 'paid_social', 'tiktok_paid' ),
	array( 'referral', 'vm.tiktok.com', 'referral', 'tiktok' ),
	array( 'referral', 'tiktok.com.invalid', 'referral', 'other' ),
	array( 'referral', 'l.instagram.com', 'referral', 'instagram' ),
	array( 'referral', 'Instagram.com', 'paid_social', 'instagram' ),
	array( 'utm', 'creators', 'affiliate', 'creators' ),
	array( 'utm', 'whatsapp', 'messaging', 'whatsapp' ),
	array( 'organic', 'google', 'organic', 'google_search' ),
	array( 'utm', 'google', 'cpc', 'google_paid' ),
	array( 'utm', 'facebook', 'ppc', 'facebook_paid' ),
	array( 'referral', 'facebook.com', 'referral', 'facebook' ),
	array( 'typein', '(direct)', '(none)', 'direct' ),
	array( 'utm', '(not set)', 'paid_social', 'unknown' ),
	array( '', '', '', 'unknown' ),
	array( 'admin', 'instagram', 'cpc', 'unknown' ),
	array( 'referral', 'instagram.com.invalid', 'referral', 'other' ),
) as list( $type, $source, $medium, $group ) ) {
	check_channel( $group === bsc_order_channel( $type, $source, $medium )[0], "Source rule $group" );
}

$orders = array(
	1 => new WC_Order( 'instagram', 'paid_social', 'utm', 'Mobile', 140000, true ),
	2 => new WC_Order( 'l.instagram.com', 'referral', 'referral', 'Mobile', 18000, false ),
	3 => new WC_Order( '', '', '', '', 25000, true, 'store-api' ),
	4 => new WC_Order( 'whatsapp', 'messaging', 'utm', 'Desktop', 90500, true ),
	5 => new WC_Order( 'private@example.invalid', 'campaign', 'utm', 'internal identifier', 125000, true ),
	6 => new WC_Order( 'google', 'cpc', 'utm', 'Desktop', 78000, true, 'admin' ),
	7 => new WC_Order( 'creators', 'affiliate', 'utm', 'Mobile', 30000, true ),
	8 => new WC_Order( 'instagram', 'social', 'utm', 'Mobile', 47000, true ),
	9 => new WC_Order( 'google', 'organic', 'organic', 'Tablet', 45, true, 'checkout', 'USD' ),
);
$orders[1]->meta['_bsc_ga4_delivered'] = 'accepted';
$orders[3]->meta['_bsc_ga4_delivered'] = 'unconfirmed';
$sales = bsc_metrics_period_sales( '2026-12-01', '2026-12-28' );
$day = $sales['wompi_daily']['2026-12-01'];
check_channel( 7 === $day['total'] && 6 === $day['paid'] && 1 === $day['pending'], 'Wompi groups by creation, independently of payment date' );
$coverage = $sales['ga4_delivery'];
check_channel( 1 === $coverage['purchase']['accepted'] && 1 === $coverage['purchase']['unconfirmed'] && 4 === $coverage['purchase']['no_context'], 'Only verified web payments enter coverage' );
check_channel( 1 === $coverage['refund']['accepted'] && 1 === $coverage['refund']['no_context'], 'Refunds use their own delivery receipts' );
$sample = clone $orders[2];
foreach ( array_keys( bsc_metrics_capture_labels() ) as $reason ) {
	$sample->meta['_bsc_ga4_capture'] = $reason;
	check_channel( isset( $coverage['purchase'][ $reason ] ) && $reason === bsc_metrics_delivery_state( $sample, $sample ), 'Distinct GA4 capture reason ' . $reason );
}
$sample->meta['_bsc_ga4_capture'] = 'unexpected-field';
check_channel( 'no_context' === bsc_metrics_delivery_state( $sample, $sample ), 'Never expose unexpected metadata in Google coverage' );
foreach ( array( 'failed', 'cancelled', 'pending', 'on-hold' ) as $status ) {
	$sample->status = $status;
	check_channel( ( 'on-hold' === $status ? 'pending' : $status ) === bsc_metrics_wompi_state( $sample ), 'Status ' . $status );
}
$sample->status = 'cancelled';
$sample->meta['_bsc_wompi_timed_out'] = 'yes';
check_channel( 'expired' === bsc_metrics_wompi_state( $sample ), 'Only documented timeouts count as expired' );
$sample->meta['_bsc_wompi_approved_environment'] = 'test';
bsc_metrics_wompi_created( $sales, $sample );
check_channel( $day === $sales['wompi_daily']['2026-12-01'], 'Sandbox approval excluded' );
$rows = $sales['channels'];
ob_start();
bsc_metrics_render_coverage( $sales );
check_channel( '' === ob_get_clean(), 'Visitors cannot view payment coverage' );
$manager = true;
ob_start();
bsc_metrics_render_coverage( $sales );
$coverage_html = ob_get_clean();
check_channel( str_contains( $coverage_html, '2026-12-01' ) && str_contains( $coverage_html, 'Revisar configuración' ) && str_contains( $coverage_html, 'HTTP 2xx' ), 'Management sees daily totals and missing server configuration' );
check_channel( ! str_contains( $coverage_html, 'private@' ) && ! str_contains( $coverage_html, 'G-TEST' ), 'No raw campaign data or credentials in diagnostic' );
check_channel( 7 === $sales['web_created'] && 7 === array_sum( array_column( $rows, 'created' ) ), 'Creation cohort excludes offline and older orders' );
check_channel( 6 === array_sum( array_column( $rows, 'confirmed' ) ) && 1 === $rows['creators/mobile']['confirmed'] && 0 === $rows['creators/mobile']['payments'], 'A later verified payment remains in its creation cohort' );
check_channel( 6 === $sales['checkout_orders'] && 6 === array_sum( array_column( $rows, 'payments' ) ), 'Dated payment counts reconcile' );
check_channel( 5 === $sales['payments_with_source'] && 1 === $rows['unknown/unknown']['payments'], 'Coverage denominator includes unknown payments' );
check_channel( 0 === $rows['instagram_paid/mobile']['created'] && 1 === $rows['instagram_paid/mobile']['payments'], 'Earlier creation does not inflate current orders' );
check_channel( 0 === $rows['instagram/mobile']['confirmed'] && 0.0 === $rows['instagram/mobile']['refunded'], 'Unpaid referral cannot yield a verified sale or refund' );
check_channel( 5600.0 === $rows['whatsapp/desktop']['refunded'], 'Partial refund uses the original order source' );
check_channel( 0.0 === $rows['google_search/tablet']['gross'], 'Foreign amounts are not summed into COP' );
check_channel( ! isset( $rows['google_paid/desktop'] ), 'Offline refund stays out of the web report' );
check_channel( 411900.0 === $sales['web_net'] && $sales['web_net'] === array_sum( array_column( $rows, 'gross' ) ) - array_sum( array_column( $rows, 'refunded' ) ), 'All web channels reconcile to receipts less refunds' );
check_channel( ! str_contains( json_encode( $rows ), 'private@' ) && ! str_contains( json_encode( $rows ), 'internal identifier' ), 'Raw source and device never enter report rows' );

$render = new ReflectionMethod( BSC_Growth_Conversion::class, 'render_channels' );
ob_start();
$render->invoke( null, $sales );
$html = ob_get_clean();
check_channel( str_contains( $html, '5 de 6 pagos' ) && str_contains( $html, 'Instagram · anuncio' ), 'The report conveys coverage and distinguishes ad clicks' );
check_channel( ! str_contains( $html, 'private@' ) && ! str_contains( $html, 'internal identifier' ), 'No untrusted tracking labels in the page' );
ob_start();
$render->invoke( null, array( 'channels' => array() ) );
check_channel( str_contains( ob_get_clean(), 'No hubo pedidos web' ), 'Zero activity has a readable empty state' );
echo "Channel report checks passed: $checks\n";
