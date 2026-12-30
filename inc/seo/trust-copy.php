<?php
/** Keep the old site tagline from publishing the founder's tenure as the store's. */
defined( 'ABSPATH' ) || exit;

// Only the two storefront defaults can contain the old claim. Leave editorial text,
// including the founder's first-person quote, and the stored settings untouched.
function bsc_storefront_experience_description( $description ) {
	if ( ! is_string( $description ) || is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return $description;
	}
	return str_replace( '+15 años de experiencia', '+8 años de experiencia', $description );
}
add_filter( 'option_blogdescription', 'bsc_storefront_experience_description' );
add_filter( 'option_bsc_seo_default_description', 'bsc_storefront_experience_description' );

/**
 * Single source of truth for the trust claims shown on home, product page, FAQ, cart and checkout.
 *
 * Plain text, already in final Spanish. Escape on output.
 *
 * @param string $key experience|shipping|payment|originals.
 */
function bsc_trust_copy( string $key ): string {
	switch ( $key ) {
		case 'experience':
			return '+8 años de experiencia';
		case 'shipping':
			$threshold = max( 0, (int) get_option( 'bsc_free_shipping_threshold', 300000 ) );
			return $threshold > 0
				? 'Envío gratis desde ' . bsc_format_cop_shipping_price( $threshold )
				: 'Envío gratis en todas las compras';
		case 'payment':
			return 'Pago seguro con Wompi';
		case 'originals':
			return '100 % originales';
	}

	return '';
}

/** The four trust claims, in display order. */
function bsc_trust_items(): array {
	$items = array();
	foreach ( array( 'experience', 'shipping', 'payment', 'originals' ) as $key ) {
		$items[ $key ] = bsc_trust_copy( $key );
	}

	return $items;
}
