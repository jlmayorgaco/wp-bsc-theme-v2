<?php
/** Must-use plugin for the disposable checkout fixture. No provider code or credentials. */
if ( ! defined( 'BSC_CHECKOUT_CI' ) || ! BSC_CHECKOUT_CI || 'local' !== wp_get_environment_type() ) {
	exit;
}
add_filter( 'pre_wp_mail', '__return_false' );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline' ) );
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
