<?php
/** Read-only local checks for #323. No options are saved, no links opened. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
require_once get_template_directory() . '/admin/bsc-admin-menu.php';
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
$total = 0;
$check = static function ( bool $ok, string $message ) use ( &$total ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$total;
};
$saved = array();
add_filter( 'pre_option_bsc_whatsapp_number', static fn() => '+57 300 000 0000' );
add_filter( 'pre_option_bsc_whatsapp_messages', static function () use ( &$saved ) {
	return $saved;
} );
$link = static function ( $key ) use ( $check ) {
	$url = bsc_get_whatsapp_url( $key );
	parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $params );
	$check( 'api.whatsapp.com' === wp_parse_url( $url, PHP_URL_HOST ) && '573000000000' === $params['phone'], 'Shared phone' );
	$check( array( 'phone', 'text' ) === array_keys( $params ), 'No injected parameters' );
	return $params['text'];
};
$special = array( 'order', 'encargo', 'talleres' );
$before  = array_map( $link, $special );
$check( 3 === count( array_unique( $before ) ), 'Distinct special links' );
$saved = bsc_clean_whatsapp_messages( array(
	'general' => '¡Hola! ¿Rutina & envío? #1',
	'product' => '<b>Ficha</b> + 20% &phone=123',
	'support' => "Necesito ayuda.\nGracias",
	'order'   => 'invalid override',
) );
$check( '¡Hola! ¿Rutina & envío? #1' === $link( 'general' ), 'Accents and spaces' );
$check( 'Ficha + 20% &phone=123' === $link( 'product' ), 'Escaping' );
$check( "Necesito ayuda.\nGracias" === $link( 'support' ), 'Multiline help' );
$check( $link( 'general' ) === $link( 'unknown' ), 'Unknown context' );
$check( $before === array_map( $link, $special ), 'Preserved special links' );
$check( '+57 300 000 0000' === bsc_get_whatsapp_display(), 'Display format' );
$check( bsc_get_email_whatsapp_url() === bsc_get_whatsapp_url( 'general' ), 'Shared email contact' );
$order = new WC_Order();
ob_start();
require get_template_directory() . '/emails/bsc-order-cancelled.php';
$rendered = html_entity_decode( ob_get_clean(), ENT_QUOTES, 'UTF-8' );
$check( str_contains( $rendered, bsc_get_whatsapp_url( 'order' ) ), 'Order support in cancellation email' );
$check( str_contains( $rendered, bsc_get_whatsapp_url() ), 'Footer uses common contact' );
$saved = array( 'general' => ' ', 'product' => array(), 'support' => '<b></b>' );
$check( bsc_get_whatsapp_messages() === bsc_whatsapp_message_defaults(), 'Empty or malformed settings' );

// Verify permission and nonce guards without submitting a valid settings form.
add_filter( 'wp_die_handler', static function () {
	return static function ( $message ) {
		throw new DomainException( $message );
	};
} );
wp_set_current_user( 0 );
$_SERVER['REQUEST_METHOD']   = 'POST';
$_POST['bsc_settings_nonce'] = 'invalid';
foreach ( array( false, true ) as $allowed ) {
	$grant = static function ( $caps ) use ( $allowed ) {
		$caps['manage_options'] = $allowed;
		return $caps;
	};
	add_filter( 'user_has_cap', $grant );
	try {
		bsc_render_settings_page();
		throw new RuntimeException( 'Unexpected settings access' );
	} catch ( DomainException $e ) {
		$check( str_contains( $e->getMessage(), $allowed ? 'Solicitud' : 'permisos' ), 'Settings guard' );
	}
	remove_filter( 'user_has_cap', $grant );
}
echo "$total checks passed\n";
