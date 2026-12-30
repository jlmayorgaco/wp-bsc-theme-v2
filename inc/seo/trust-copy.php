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
