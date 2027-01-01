<?php
/**
 * Review request email, sent once after delivery.
 *
 * Variables:
 * - $order (WC_Order)
 * - $customer_name (string)
 * - $products (array of id, name, url)
 *
 * Review links only: no buy button, so products that sold out can still be reviewed.
 */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/bsc-email-design-system.php';

$customer_name    = bsc_email_first_name( (string) ( $customer_name ?? '' ) );
$products         = is_array( $products ?? null ) ? $products : array();
$order_number     = $order instanceof WC_Order ? $order->get_order_number() : '';
$email_title      = '¡ Cuéntanos cómo te fue !';
$email_hero       = 'bsc-email-hero-smile-yellow.png';
$email_hero_width = 210;
$email_preheader  = sprintf( 'Tu opinión sobre el pedido #%s ayuda a otras Bubble Lovers.', $order_number );

require __DIR__ . '/bsc-email-header.php';

bsc_email_render_message(
	sprintf(
		'Hola <strong>%1$s</strong>, ya pasaron unos días desde que recibiste tu pedido <strong>#%2$s</strong>. Si quieres, cuéntanos qué tal te fue con cada producto. Tu opinión llega a nuestro equipo antes de publicarse y ayuda a otras personas a elegir :)',
		esc_html( $customer_name ),
		esc_html( $order_number )
	),
	24,
	18
);

foreach ( $products as $product ) {
	$name = (string) ( $product['name'] ?? '' );
	$url  = (string) ( $product['url'] ?? '' );
	if ( '' === $url ) {
		continue;
	}
	bsc_email_render_button_row(
		array(
			array(
				'url'       => function_exists( 'bsc_email_publicize_url' ) ? bsc_email_publicize_url( $url ) : $url,
				'label'     => 'Opinar sobre ' . $name,
				'variant'   => 'dark',
				'min_width' => 250,
			),
		),
		4,
		8
	);
}

require __DIR__ . '/bsc-email-footer.php';
