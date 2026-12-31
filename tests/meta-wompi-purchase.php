<?php
/** Exercise verified purchases with the Meta HTTP request intercepted. */
namespace WooCommerce\Facebook\Events {
	class Event {
		public function __construct( public array $data ) {}
	}
}

namespace {
	if ( PHP_SAPI !== 'cli' ) { exit; }
	define( 'ABSPATH', __DIR__ );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS );

	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		$GLOBALS['hooks'][ $hook ][ $priority ][] = array( $callback, $args );
	}
	function add_action( ...$args ) { add_filter( ...$args ); }
	function remove_filter( $hook, $callback, $priority = 10 ) {
		$GLOBALS['hooks'][ $hook ][ $priority ] = array_filter(
			$GLOBALS['hooks'][ $hook ][ $priority ],
			static fn( $item ) => $item[0] !== $callback
		);
	}
	function apply_filters( $hook, $value, ...$args ) {
		$priorities = $GLOBALS['hooks'][ $hook ] ?? array();
		ksort( $priorities );
		foreach ( $priorities as $callbacks ) {
			foreach ( $callbacks as [ $callback, $count ] ) {
				$value = $callback( ...array_slice( array( $value, ...$args ), 0, $count ) );
			}
		}
		return $value;
	}
	function wp_doing_ajax() { return false; }
	function wp_doing_cron() { return $GLOBALS['cron'] ?? false; }
	function is_admin() { return false; }
	function wp_parse_url( $url, $part ) { return parse_url( $url, $part ); }
	function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
	function wp_print_inline_script_tag( $data, $attrs ) { $GLOBALS['browser'] = json_decode( $data, true ); }
	function wp_send_json_success() {}
	function wp_salt( $scheme ) { return 'test-only-key'; }
	function wc_get_checkout_url() { return 'https://shop.example/checkout/'; }
	function wc_get_order( $id ) { return $GLOBALS['orders'][ $id ] ?? null; }
	function wc_get_logger() { return new class { public function warning( $message, $data ) {} }; }
	function bsc_wompi_environment() { return $GLOBALS['environment'] ?? 'prod'; }
	function bsc_is_wompi_gateway_id( $id ) { return 'wompi' === $id; }
	function get_transient( $key ) { return $GLOBALS['consent'][ $key ] ?? false; }
	function set_transient( $key, $value, $ttl ) { $GLOBALS['consent'][ $key ] = $value; return true; }
	function delete_transient( $key ) { unset( $GLOBALS['consent'][ $key ] ); }
	function as_has_scheduled_action( $hook, $args, $group ) { return in_array( $args, $GLOBALS['jobs'], true ); }
	function as_schedule_single_action( $time, $hook, $args, $group, $unique ) { $GLOBALS['jobs'][] = $args; return 1; }
	function facebook_for_woocommerce() { return $GLOBALS['meta']; }

	class WP_Error {
		public function __construct( public string $code, public string $message ) {}
	}
	class BSC_DB_Lock {
		public static function run( $resource, $callback, $timeout = 5 ) {
			if ( ! empty( $GLOBALS['lock_failure'] ) ) {
				throw new RuntimeException( 'Local lock unavailable' );
			}
			return $callback();
		}
	}
	class WC_Product {}
	class WC_Facebookcommerce_Utils {
		public static function get_fb_retailer_id( $product ) { return 'catalog-item-88'; }
	}
	class WC_Order {
		public array $meta = array();
		public string $state = 'pending';
		public string $transaction = '';
		public ?DateTimeImmutable $paid = null;
		public function __construct( public int $id ) {}
		public function get_id() { return $this->id; }
		public function get_payment_method() { return 'wompi'; }
		public function has_status( $statuses ) { return in_array( $this->state, $statuses, true ); }
		public function get_date_paid() { return $this->paid; }
		public function get_transaction_id() { return $this->transaction; }
		public function read_meta_data( $force ) {}
		public function save_meta_data() {}
		public function get_meta( $key, $single = true ) { return $this->meta[ $key ] ?? ''; }
		public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
		public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
		public function get_total() { return '70500'; }
		public function get_currency() { return 'COP'; }
		public function get_customer_ip_address() { return '192.0.2.1'; }
		public function get_customer_user_agent() { return 'shopper browser'; }
		public function get_items() {
			return array( new class {
				public function get_product() { return new WC_Product(); }
				public function get_quantity() { return 2; }
			} );
		}
	}

	function expect_purchase( bool $ok, string $message ): void {
		if ( ! $ok ) {
			throw new RuntimeException( $message );
		}
	}
	function approve_purchase( WC_Order $order ): void {
		$order->transaction = 'verified-' . $order->id;
		$order->state       = 'processing';
		$order->paid        = new DateTimeImmutable();
		$order->update_meta_data( '_bsc_wompi_approved_id', $order->transaction );
	}

	$jobs = $orders = $browser = array();
	$meta = new class {
		public array $events = array();
		public bool $fail = false;
		public function get_connection_handler() { return $this; }
		public function is_connected() { return true; }
		public function get_integration() { return $this; }
		public function get_facebook_pixel_id() { return '2354676272039459'; }
		public function get_api() { return $this; }
		public function send_pixel_events( $pixel, $events ) {
			$data = $events[0]->data;
			$path = 'https://graph.facebook.com/v23.0/' . $pixel . '/events';
			$args = array( 'method' => 'POST', 'body' => json_encode( array( 'data' => array( $data ) ) ) );
			expect_purchase( false === bsc_meta_gate_conversion_requests( false, $args, $path ), 'Verified Purchase must pass the event-specific gate' );
			$other = array_replace( $data, array( 'event_name' => 'PageView' ) );
			$args['body'] = json_encode( array( 'data' => array( $other ) ) );
			expect_purchase( bsc_meta_gate_conversion_requests( false, $args, $path ) instanceof WP_Error, 'Queued Purchase must not authorize other events' );
			$this->events[] = $data;
			return new class( $this->fail ? 0 : 1 ) {
				public function __construct( public int $events_received ) {}
				public function has_api_error() { return false; }
			};
		}
	};
	require dirname( __DIR__ ) . '/inc/analytics/consent.php';
	require dirname( __DIR__ ) . '/inc/analytics/meta-purchase.php';

	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_COOKIE = array();
	$order = $orders[1] = new WC_Order( 1 );
	bsc_meta_capture_purchase_consent( $order );
	approve_purchase( $order );
	bsc_meta_queue_wompi_purchase( 1 );
	expect_purchase( ! $jobs, 'An approved order without advertising consent must not be reported' );

	$_COOKIE = array(
		'bsc_meta_consent'          => 'granted',
		'bsc_meta_purchase_consent' => str_repeat( 'a', 32 ),
		'_fbp'                      => 'fb.1.1700000000000.123',
	);
	$buyer_cookies = $_COOKIE;
	$order = $orders[2] = new WC_Order( 2 );
	bsc_meta_capture_purchase_consent( $order );
	bsc_meta_queue_wompi_purchase( 2 );
	expect_purchase( ! $jobs, 'A pending order must not queue Purchase' );
	approve_purchase( $order );

	$_COOKIE = array();
	$cron = true;
	bsc_meta_queue_wompi_purchase( 2 );
	bsc_meta_queue_wompi_purchase( 2 );
	expect_purchase( array( array( 2, 0 ) ) === $jobs, 'Verified Wompi callback must queue once without browser cookies' );
	$meta->fail = true;
	bsc_meta_send_wompi_purchase( 2, 0 );
	expect_purchase( ! $order->get_meta( BSC_META_PURCHASE_SENT ) && array( 2, 1 ) === end( $jobs ), 'Missing API acknowledgement must be retried' );
	$meta->fail = false;
	bsc_meta_send_wompi_purchase( 2, 1 );
	bsc_meta_send_wompi_purchase( 2, 1 );
	expect_purchase( $order->get_meta( BSC_META_PURCHASE_SENT ) && 2 === count( $meta->events ), 'Only confirmed delivery should mark the order sent' );
	expect_purchase( $meta->events[0]['event_id'] === $meta->events[1]['event_id'], 'Retry must reuse the original event ID' );

	$cron = false;
	$_COOKIE = $buyer_cookies;
	$_GET[ BSC_META_PRIVATE_VIEW ] = '1';
	$_GET['key'] = 'local-order-key';
	$headers = apply_filters( 'wp_headers', array() );
	expect_purchase( ! bsc_meta_tracking_allowed() && 'no-referrer' === $headers['Referrer-Policy'], 'A private order URL cannot load Pixel or become a referrer' );
	bsc_meta_render_wompi_purchase( 2 );
	bsc_meta_resume_wompi_purchase();
	expect_purchase( ! $browser, 'Do not emit browser Purchase on a private confirmation URL' );
	unset( $_GET['key'] );
	$_GET['s'] = 'sample@example.test';
	expect_purchase( ! bsc_meta_tracking_allowed(), 'Search terms containing contact details must not load Pixel' );
	unset( $_GET['s'] );
	$_COOKIE['bsc_meta_purchase_consent'] = str_repeat( 'b', 32 );
	bsc_meta_resume_wompi_purchase();
	expect_purchase( ! $browser, 'Another browser cannot resume the purchase' );
	$_COOKIE = $buyer_cookies;
	bsc_meta_resume_wompi_purchase();
	expect_purchase( $browser['event_id'] === $meta->events[1]['event_id'] && json_encode( $browser['data'] ) === json_encode( $meta->events[1]['custom_data'] ), 'Browser and CAPI must share event ID, amount and catalog data' );
	expect_purchase( array( 'catalog-item-88' ) === $browser['data']['content_ids'], 'Catalog IDs must come from Meta for WooCommerce' );
	$browser = array();
	bsc_meta_resume_wompi_purchase();
	expect_purchase( ! $browser, 'A further navigation cannot repeat the resumed event' );
	$_GET['key'] = 'local-order-key';
	bsc_meta_render_wompi_purchase( 2 );
	unset( $_GET['key'] );
	bsc_meta_resume_wompi_purchase();
	expect_purchase( ! $browser && $order->get_meta( '_meta_purchase_tracked_browser' ), 'Reloading the confirmation cannot hand the browser a second Purchase' );
	$plugin = $meta;
	$meta = null;
	bsc_meta_render_wompi_purchase( 2 );
	expect_purchase( ! $browser, 'Unavailable Meta integration must not interrupt the confirmation page' );
	$meta = $plugin;
	$order->update_meta_data( '_bsc_payment_review_required', 'voided' );
	expect_purchase( null === bsc_meta_confirmed_purchase( 2 ), 'Do not send a queued purchase after a verified void' );
	$order->update_meta_data( '_bsc_payment_review_required', '' );
	$order->update_meta_data( '_bsc_wompi_approved_environment', 'test' );
	expect_purchase( null === bsc_meta_confirmed_purchase( 2 ), 'A sandbox payment stays excluded even after the gateway is switched back to production' );

	$retry = new WC_Order( 5 );
	bsc_meta_capture_purchase_consent( $retry );
	expect_purchase( bsc_meta_purchase_has_consent( $retry ), 'Original checkout consent stored' );
	$lock_failure = true;
	bsc_meta_capture_purchase_consent( $retry );
	$lock_failure = false;
	expect_purchase( ! bsc_meta_purchase_has_consent( $retry ), 'Consent storage failure clears stale consent and allows the checkout retry' );

	$order = $orders[3] = new WC_Order( 3 );
	bsc_meta_capture_purchase_consent( $order );
	approve_purchase( $order );
	bsc_meta_queue_wompi_purchase( 3 );
	$_GET['key'] = 'local-order-key';
	bsc_meta_render_wompi_purchase( 3 );
	unset( $_GET['key'] );
	$_COOKIE['bsc_meta_consent'] = 'denied';
	$_SERVER['REQUEST_METHOD'] = 'POST';
	bsc_meta_revoke_purchase_consent();
	expect_purchase( false === get_transient( 'bsc_return_' . bsc_meta_purchase_consent_key() ), 'Revocation removes the waiting browser event' );
	$_COOKIE = array();
	$cron = true;
	bsc_meta_send_wompi_purchase( 3, 0 );
	expect_purchase( 2 === count( $meta->events ), 'Revocation before delivery must block the queued event' );

	$environment = 'test';
	$_COOKIE = $buyer_cookies;
	$order = $orders[4] = new WC_Order( 4 );
	bsc_meta_capture_purchase_consent( $order );
	expect_purchase( ! bsc_meta_purchase_has_consent( $order ), 'Sandbox orders must not gain eligibility for production conversion tracking' );
	echo "Meta Purchase checks passed.\n";
}
