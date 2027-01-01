<?php
/** Must-use plugin for the disposable checkout fixture. No provider code or credentials. */
if ( ! defined( 'BSC_CHECKOUT_CI' ) || ! BSC_CHECKOUT_CI || 'local' !== wp_get_environment_type() ) {
	exit;
}
add_filter( 'pre_wp_mail', '__return_false' );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline' ) );

// The PHP suites exercise the plugin interface in memory, with HTTP intercepted.
if ( 'cli' === PHP_SAPI && '1' === getenv( 'BSC_LOCAL_INTEGRATION' ) && 'bsc_checkout_ci' === DB_NAME ) {
	final class Wompi_Portal_Pagos_Main {
		public const FIELD_PAYMENT_METHOD_TYPE = '_qa_method';
		// Dummy values for the Nequi sandbox guard. HTTP stays intercepted in this CLI-only fixture.
		public static array $settings = array(
			'testmode'           => 'yes',
			'test_private_key'   => 'prv_test_fixture',
			'test_public_key'    => 'pub_test_fixture',
			'test_integrity_key' => 'local-only-fixture',
		);
		public static function get_setting( $key, $default = '' ) {
			return self::$settings[ $key ] ?? $default;
		}
	}
	final class Wompi_Portal_Pagos_API {
		public static function instance(): self {
			return new self();
		}
		public function request( $method, $path, $body, $authenticated ) {
			if ( 'GET' !== $method || ! $authenticated || null !== $body || ! preg_match( '#^/transactions/local-qa-[a-zA-Z0-9_-]+$#D', $path ) ) {
				throw new RuntimeException( 'Unexpected provider request' );
			}
			$result = wp_safe_remote_get( 'https://sandbox.wompi.co/v1' . $path, array(
				'headers' => array( 'Authorization' => 'Bearer ' . Wompi_Portal_Pagos_Main::get_setting( 'test_private_key' ) ),
			) );
			return is_wp_error( $result ) ? $result : json_decode( wp_remote_retrieve_body( $result ) );
		}
	}
}
add_filter( 'woocommerce_payment_gateways', static function () {
	return array( new class extends WC_Payment_Gateway {
		public function __construct() {
			$this->id      = 'wompi';
			$this->title   = 'Wompi de ensayo';
			$this->enabled = 'yes';
		}
		public function process_payment( $order_id ) {
			throw new RuntimeException( 'No se permite crear pagos en CI.' );
		}
	} );
} );
add_action( 'woocommerce_before_checkout_process', static function () {
	throw new RuntimeException( 'La prueba debe interceptar el envío.' );
} );
